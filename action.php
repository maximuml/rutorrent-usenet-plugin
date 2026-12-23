<?php

require_once(dirname(__FILE__) . "/../../php/xmlrpc.php");
require_once(dirname(__FILE__) . "/../../php/rtorrent.php");
require_once(dirname(__FILE__) . "/../../php/cache.php");
require_once(dirname(__FILE__) . "/../../php/settings.php");
require_once(dirname(__FILE__) . "/../../php/which.php");
require_once(dirname(__FILE__) . '/../_task/task.php');
require_once(dirname(__FILE__) . '/server.php');
eval(FileUtil::getPluginConf('usenet'));

function usenetTaskError($error)
{
    return([ "no" => -1, "pid" => 0, "status" => 255, "log" => [], "errors" => [$error] ]);
}

function usenetTorrentInfo($hash, &$error)
{
    $req = new rXMLRPCRequest([
        new rXMLRPCCommand("d.is_open", $hash),
        new rXMLRPCCommand("d.get_name", $hash),
        new rXMLRPCCommand("d.get_base_path", $hash),
        new rXMLRPCCommand("d.get_complete", $hash),
    ]);
    if (!$req->success()) {
        $error = $req->faultString ?: "Can't query rTorrent";
        return(null);
    }

    $isOpen = intval($req->val[0]) !== 0;
    $name = trim(rXMLRPCRequest::unescapeValue($req->val[1]));
    $source = trim(rXMLRPCRequest::unescapeValue($req->val[2]));
    $complete = intval($req->val[3]) !== 0;

    if ($source === '' && !$isOpen) {
        $openReq = new rXMLRPCRequest([
            new rXMLRPCCommand("d.open", $hash),
            new rXMLRPCCommand("d.get_base_path", $hash),
            new rXMLRPCCommand("d.close", $hash),
        ]);
        if ($openReq->success()) {
            $source = trim(rXMLRPCRequest::unescapeValue($openReq->val[1]));
        }
    }

    return([
        "open" => $isOpen,
        "name" => $name,
        "source" => $source,
        "complete" => $complete,
    ]);
}

function usenetNzbBaseName($name, $hash)
{
    $name = str_replace(['\\', '/'], '_', (string)$name);
    $name = preg_replace('/[\x00-\x1f\x7f]+/u', '_', $name);
    $name = trim((string)$name, " \t.");
    if ($name === '') {
        $name = $hash;
    }
    if (function_exists('mb_strcut')) {
        $name = mb_strcut($name, 0, 120, 'UTF-8');
    } else {
        $name = substr($name, 0, 120);
    }
    $name = trim($name, " \t.");
    return($name === '' ? $hash : $name);
}

function usenetNntpLine($fp)
{
    $line = fgets($fp, 8192);
    if ($line === false) {
        throw new Exception("No response from NNTP server");
    }
    return(trim($line));
}

function usenetNntpWrite($fp, $line)
{
    if (fwrite($fp, $line . "\r\n") === false) {
        throw new Exception("Can't write to NNTP server");
    }
}

function usenetNntpCode($line)
{
    return(substr($line, 0, 3));
}

function usenetNntpStatusSuffix($line)
{
    $code = usenetNntpCode($line);
    return(preg_match('/^\\d{3}$/', $code) ? ' with status ' . $code : '');
}

function usenetTestNntp($configPath)
{
    if (empty($configPath) || !is_file($configPath)) {
        return([ "status" => 1, "message" => "Nyuu config is missing" ]);
    }
    $config = json_decode((string)file_get_contents($configPath), true);
    if (!is_array($config)) {
        return([ "status" => 1, "message" => "Nyuu config is not valid JSON" ]);
    }

    $host = trim((string)($config['host'] ?? ''));
    $port = intval($config['port'] ?? (!empty($config['ssl']) ? 563 : 119));
    if ($host === '' || preg_match('/[\r\n]/', $host) || $port < 1 || $port > 65535) {
        return([ "status" => 1, "message" => "Invalid NNTP host or port" ]);
    }

    $ssl = !empty($config['ssl']);
    $context = stream_context_create([
        'ssl' => [
            'verify_peer' => empty($config['ignore-cert']),
            'verify_peer_name' => empty($config['ignore-cert']),
        ],
    ]);
    $remote = ($ssl ? 'ssl' : 'tcp') . '://' . $host . ':' . $port;

    try {
        $fp = @stream_socket_client($remote, $errno, $errstr, 8, STREAM_CLIENT_CONNECT, $context);
        if (!$fp) {
            throw new Exception("Can't connect to NNTP server: " . ($errstr ?: (string)$errno));
        }
        stream_set_timeout($fp, 8);

        $banner = usenetNntpLine($fp);
        $bannerCode = usenetNntpCode($banner);
        if ($bannerCode !== '200' && $bannerCode !== '201') {
            throw new Exception("Unexpected NNTP banner response");
        }

        $user = trim((string)($config['user'] ?? ''));
        $password = (string)($config['password'] ?? '');
        $credentialsConfigured = $user !== '';
        if ($credentialsConfigured) {
            if (preg_match('/[\r\n]/', $user) || preg_match('/[\r\n]/', $password)) {
                throw new Exception("Invalid NNTP credentials in config");
            }
            usenetNntpWrite($fp, 'AUTHINFO USER ' . $user);
            $response = usenetNntpLine($fp);
            $code = usenetNntpCode($response);
            if ($code === '381') {
                usenetNntpWrite($fp, 'AUTHINFO PASS ' . $password);
                $response = usenetNntpLine($fp);
                $code = usenetNntpCode($response);
            }
            if ($code !== '281') {
                throw new Exception("NNTP authentication failed" . usenetNntpStatusSuffix($response));
            }
        }

        $postCapability = null;
        usenetNntpWrite($fp, 'CAPABILITIES');
        $response = usenetNntpLine($fp);
        if (usenetNntpCode($response) === '101') {
            $postCapability = false;
            while (($line = usenetNntpLine($fp)) !== '.') {
                if (strtoupper(trim(explode(' ', trim($line))[0])) === 'POST') {
                    $postCapability = true;
                }
            }
        }

        $postProbe = null;
        // An article is published only after the terminating dot, so closing
        // after a 340 response is a safe posting-permission probe.
        usenetNntpWrite($fp, 'POST');
        $postResponse = usenetNntpLine($fp);
        $postCode = usenetNntpCode($postResponse);
        if ($postCode === '340') {
            $postProbe = true;
            fclose($fp);
            $fp = null;
        } elseif (in_array($postCode, ['440', '480', '502'], true)) {
            $postProbe = false;
        }
        if (isset($fp) && is_resource($fp)) {
            usenetNntpWrite($fp, 'QUIT');
            fclose($fp);
        }

        $authText = $credentialsConfigured
            ? "NNTP authentication succeeded"
            : "NNTP connection succeeded without credentials";
        if ($postProbe === true) {
            return([ "status" => 0, "message" => $authText . "; server accepts posting" ]);
        }
        if ($postProbe === false) {
            return([ "status" => 1, "message" => $authText . ", but posting was rejected" . usenetNntpStatusSuffix($postResponse) ]);
        }
        if ($bannerCode === '201' || $postCapability === false) {
            return([ "status" => 1, "message" => $authText . ", but the server does not advertise posting" ]);
        }
        if ($postCapability === true) {
            return([ "status" => 0, "message" => $authText . "; posting capability advertised" ]);
        }
        return([ "status" => 0, "message" => $authText . "; posting capability is unknown" ]);
    } catch (Exception $e) {
        if (isset($fp) && is_resource($fp)) {
            fclose($fp);
        }
        return([ "status" => 1, "message" => $e->getMessage() ]);
    }
}

$ret = [];
if (isset($_REQUEST['cmd'])) {
    switch ($_REQUEST['cmd']) {
        case "saveconfig":
            {
                $ret = usenetSaveNyuuConfig($nyuuConfig, dirname(__FILE__) . '/nyuu.dist.json');
                break;
            }
        case "test":
            {
                $ret = usenetTestNntp($nyuuConfig);
                break;
            }
        case "usenet":
            {
                ignore_user_abort(true);
                set_time_limit(0);

                $error = "Invalid parameters";
                $hash = strtolower(trim($_REQUEST['hash'] ?? ''));
                if (!preg_match('/^[0-9a-f]{40}$/', $hash)) {
                    $ret = usenetTaskError($error);
                    break;
                }

                if (empty($nyuuConfig) || !is_file($nyuuConfig)) {
                    $ret = usenetTaskError("Nyuu config is missing: configure usenet plugin first");
                    break;
                }

                $torrentError = '';
                $torrent = usenetTorrentInfo($hash, $torrentError);
                if ($torrent === null) {
                    $ret = usenetTaskError($torrentError);
                    break;
                }
                if (!$torrent["complete"]) {
                    $ret = usenetTaskError("Torrent is not complete");
                    break;
                }

                $source = $torrent["source"];
                $settings = rTorrentSettings::get();
                if ($source === ''
                    || !$settings->correctReportedDirectory($source)
                    || !rTorrent::isInsideTopDirectory($source)
                    || !file_exists($source)) {
                    $ret = usenetTaskError("Torrent data does not exist");
                    break;
                }

                $groups = trim($_REQUEST['groups'] ?? $usenetDefaultGroups);
                if ($groups === '') {
                    $ret = usenetTaskError("Newsgroups are required");
                    break;
                }
                if (!preg_match('/^[A-Za-z0-9.+_-]+(?:,[A-Za-z0-9.+_-]+)*$/', $groups)) {
                    $ret = usenetTaskError("Invalid newsgroups list");
                    break;
                }

                $comment = trim($_REQUEST['comment'] ?? $torrent["name"]);
                if (preg_match('/[\r\n]/', $comment) || strlen($comment) > 300) {
                    $ret = usenetTaskError("Invalid post comment");
                    break;
                }

                $outdir = trim($_REQUEST['outdir'] ?? $usenetDefaultOutdir);
                if ($outdir !== '') {
                    if (!rTorrentSettings::get()->correctDirectory($outdir, true)
                        || !rTorrent::isInsideTopDirectory($outdir)
                        || !is_dir($outdir)) {
                        $ret = usenetTaskError("NZB output directory is invalid");
                        break;
                    }
                    $outdir = rtrim($outdir, '/');
                }

                $par2 = isset($_REQUEST['par2']) && $_REQUEST['par2'] == '1';
                $redundancy = trim($_REQUEST['redundancy'] ?? $usenetPar2Redundancy);
                if (preg_match('/^\d+(?:\.\d+)?$/', $redundancy)) {
                    $redundancy .= '%';
                }
                if (!preg_match('/^\d+(?:\.\d+)?%$/', $redundancy)) {
                    $ret = usenetTaskError("Invalid PAR2 redundancy");
                    break;
                }

                $archive = isset($_REQUEST['archive']) && $_REQUEST['archive'] == '1';
                $archiveVolume = strtoupper(trim($_REQUEST['volume'] ?? $usenetArchiveVolumeSize));
                if (!preg_match('/^[1-9]\d{0,4}[KMG]$/', $archiveVolume)) {
                    $ret = usenetTaskError("Invalid archive volume size");
                    break;
                }
                if ($archive && !findEXE($pathToRar) && !findEXE($pathTo7z)) {
                    $ret = usenetTaskError("Neither rar nor 7z is available");
                    break;
                }

                $task = new rTask([
                    'arg' => $torrent["name"],
                    'requester' => 'usenet',
                    'name' => 'usenet',
                    'hash' => $hash,
                    'groups' => $groups,
                ]);
                $taskDir = $task->makeDirectory();

                $nzbBase = usenetNzbBaseName($comment !== '' ? $comment : $torrent["name"], $hash);
                if ($outdir === '') {
                    $nzbPath = $taskDir . '/result.nzb';
                } else {
                    $nzbPath = null;
                    for ($i = 0; $i < 1000; $i++) {
                        $suffix = $i === 0 ? '' : '-' . $i;
                        $candidate = $outdir . '/' . $nzbBase . $suffix . '.nzb';
                        $reserved = @fopen($candidate, 'x');
                        if ($reserved !== false) {
                            fclose($reserved);
                            $nzbPath = $candidate;
                            break;
                        }
                    }
                    if ($nzbPath === null) {
                        $ret = usenetTaskError("Can't reserve NZB output path");
                        break;
                    }
                }

                $commands = [];
                $commands[] = escapeshellarg(dirname(__FILE__) . '/post.sh')
                    . ' ' . escapeshellarg($taskDir)
                    . ' ' . escapeshellarg($pathToNyuu)
                    . ' ' . escapeshellarg($nyuuConfig)
                    . ' ' . escapeshellarg($source)
                    . ' ' . escapeshellarg($nzbPath)
                    . ' ' . escapeshellarg($groups)
                    . ' ' . escapeshellarg($comment)
                    . ' ' . escapeshellarg($par2 ? '1' : '0')
                    . ' ' . escapeshellarg($pathToParpar)
                    . ' ' . escapeshellarg($redundancy)
                    . ' ' . escapeshellarg($usenetPar2SliceSize)
                    . ' ' . escapeshellarg($usenetPar2Memory)
                    . ' ' . escapeshellarg($archive ? '1' : '0')
                    . ' ' . escapeshellarg($archiveVolume)
                    . ' ' . escapeshellarg($pathToRar)
                    . ' ' . escapeshellarg($pathTo7z)
                    . ' ' . escapeshellarg($nzbBase);

                $ret = $task->start($commands, rTask::FLG_STRIP_LOGS | rTask::FLG_REMOVE_ASCII);
                break;
            }
        case "getnzb":
            {
                $dir = rTask::formatPath($_REQUEST['no'] ?? '');
                $file = $dir . '/result.nzb';
                if (!SendFile::send($file, 'application/x-nzb', basename($file), false)) {
                    header('HTTP/1.0 404 Not Found');
                }
                exit();
            }
    }
}

CachedEcho::send(JSON::safeEncode($ret), "application/json");
