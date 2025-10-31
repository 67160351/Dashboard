<?php
error_reporting(E_ALL); ini_set('display_errors','1');
require __DIR__.'/config_mysqli.php';
echo ($mysqli instanceof mysqli ? 'OK-OBJ ' : 'NO-OBJ ');
echo @($mysqli && $mysqli->ping() ? 'PING-OK' : 'PING-NG');
