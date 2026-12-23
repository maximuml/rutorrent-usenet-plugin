<?php

// Server-side Nyuu configuration. Override this path in conf.local.php if the
// NNTP credentials should live outside the ruTorrent profile directory.
$nyuuConfig = FileUtil::getSettingsPath() . '/usenet/nyuu.json';

$pathToNyuu = 'nyuu';
$pathToParpar = 'parpar';
$pathToRar = 'rar';
$pathTo7z = '7z';

$usenetDefaultGroups = 'alt.binaries.test';
$usenetDefaultOutdir = '';
$usenetDefaultPar2 = true;
$usenetDefaultArchive = true;
$usenetArchiveVolumeSize = '100M';
$usenetPar2Redundancy = '10%';
$usenetPar2SliceSize = '2M';
$usenetPar2Memory = '1G';
