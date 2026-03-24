<?php
$cfg = require __DIR__ . '/db_config.php';
$conn = new mysqli($cfg['host'], $cfg['user'], $cfg['pass'], $cfg['db']);
if ($conn->connect_error) { die('DBERR:' . $conn->connect_error); }
$res = $conn->query('DESCRIBE schedules');
if (!$res) { die('QERR:' . $conn->error); }
while ($row = $res->fetch_assoc()) { echo $row['Field'] . '|' . $row['Type'] . '|' . $row['Null'] . PHP_EOL; }
?>
