<?php

require_once(dirname(__FILE__) . '/server.php');
eval(FileUtil::getPluginConf($plugin["name"]));

$theSettings->registerPlugin($plugin["name"], $pInfo["perms"]);

$jResult .= "plugin.usenetSettings = " . JSON::safeEncode([
    "groups" => $usenetDefaultGroups,
    "outdir" => $usenetDefaultOutdir,
    "par2" => $usenetDefaultPar2 ? 1 : 0,
    "archive" => $usenetDefaultArchive ? 1 : 0,
    "volume" => $usenetArchiveVolumeSize,
    "redundancy" => $usenetPar2Redundancy,
]) . ";";
$jResult .= "plugin.usenetServer = " . JSON::safeEncode(usenetPublicNyuuConfig($nyuuConfig)) . ";";
