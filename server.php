<?php

function usenetReadNyuuConfig($configPath)
{
    if (empty($configPath) || !is_file($configPath)) {
        return([]);
    }
    $config = json_decode((string)file_get_contents($configPath), true);
    return(is_array($config) ? $config : []);
}

function usenetPublicNyuuConfig($configPath)
{
    $config = usenetReadNyuuConfig($configPath);
    return([
        "host" => (string)($config['host'] ?? ''),
        "port" => intval($config['port'] ?? 563),
        "ssl" => array_key_exists('ssl', $config) ? (!empty($config['ssl']) ? 1 : 0) : 1,
        "user" => (string)($config['user'] ?? ''),
        "passwordSet" => (string)($config['password'] ?? '') !== '' ? 1 : 0,
        "connections" => intval($config['connections'] ?? 20),
        "articleSize" => (string)($config['article-size'] ?? '700K'),
        "from" => (string)($config['from'] ?? 'ruTorrent <poster@example.com>'),
    ]);
}

function usenetSaveNyuuConfig($configPath, $distPath)
{
    $host = trim((string)($_POST['host'] ?? ''));
    if ($host === '' || strlen($host) > 253 || preg_match('/[\x00-\x20\/\\\\]/', $host)) {
        return([ "status" => 1, "message" => "Invalid NNTP host" ]);
    }

    $port = intval($_POST['port'] ?? 0);
    if ($port < 1 || $port > 65535) {
        return([ "status" => 1, "message" => "Invalid NNTP port" ]);
    }

    $connections = intval($_POST['connections'] ?? 0);
    if ($connections < 1 || $connections > 100) {
        return([ "status" => 1, "message" => "Invalid NNTP connections count" ]);
    }

    $articleSize = strtoupper(trim((string)($_POST['articleSize'] ?? '')));
    if (!preg_match('/^[1-9]\d{0,4}[KMG]?$/', $articleSize)) {
        return([ "status" => 1, "message" => "Invalid NNTP article size" ]);
    }

    $from = trim((string)($_POST['from'] ?? ''));
    if ($from === '' || strlen($from) > 200 || preg_match('/[\r\n]/', $from)) {
        return([ "status" => 1, "message" => "Invalid From header" ]);
    }

    $user = trim((string)($_POST['user'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    if (strlen($user) > 128 || strlen($password) > 256
        || preg_match('/[\r\n]/', $user) || preg_match('/[\r\n]/', $password)) {
        return([ "status" => 1, "message" => "Invalid NNTP credentials" ]);
    }

    $config = usenetReadNyuuConfig($configPath);
    if (!$config) {
        $config = usenetReadNyuuConfig($distPath);
    }
    if (($config['host'] ?? '') === 'news.example.com') {
        unset($config['host']);
    }
    if (($config['user'] ?? '') === 'CHANGE_ME') {
        unset($config['user']);
    }
    if (($config['password'] ?? '') === 'CHANGE_ME') {
        unset($config['password']);
    }

    $previousHost = trim((string)($config['host'] ?? ''));
    $hostChanged = $previousHost !== '' && strcasecmp($previousHost, $host) !== 0;
    $hasPassword = !$hostChanged && (string)($config['password'] ?? '') !== '';
    if ($user !== '' && !$hasPassword && $password === '') {
        $message = $hostChanged
            ? "NNTP password is required when changing the host"
            : "NNTP password is required";
        return([ "status" => 1, "message" => $message ]);
    }

    $config['host'] = $host;
    $config['port'] = $port;
    $config['ssl'] = isset($_POST['ssl']) && $_POST['ssl'] == '1';
    $config['connections'] = $connections;
    $config['article-size'] = $articleSize;
    $config['from'] = $from;
    if ($user === '') {
        unset($config['user'], $config['password']);
    } else {
        $config['user'] = $user;
        if ($password !== '') {
            $config['password'] = $password;
        }
    }

    $json = json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        return([ "status" => 1, "message" => "Can't encode Nyuu config" ]);
    }

    $dir = dirname($configPath);
    if (!is_dir($dir) && !mkdir($dir, 0700, true)) {
        return([ "status" => 1, "message" => "Can't create Nyuu config directory" ]);
    }
    $tmp = tempnam($dir, 'nyuu.');
    if ($tmp === false) {
        return([ "status" => 1, "message" => "Can't create temporary Nyuu config" ]);
    }
    if (file_put_contents($tmp, $json . "\n", LOCK_EX) === false
        || !chmod($tmp, 0600)
        || !rename($tmp, $configPath)) {
        @unlink($tmp);
        return([ "status" => 1, "message" => "Can't write Nyuu config" ]);
    }

    return([
        "status" => 0,
        "message" => "NNTP settings saved",
        "config" => usenetPublicNyuuConfig($configPath),
    ]);
}
