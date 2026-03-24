<?php
header('Content-Type: application/json');
error_reporting(E_ALL);
ini_set('display_errors', 1);

try {
    $cfg = require __DIR__ . '/db_config.php';
    $conn = new mysqli($cfg['host'], $cfg['user'], $cfg['pass'], $cfg['db']);
    if ($conn->connect_error) {
        throw new Exception('DB connect failed: ' . $conn->connect_error);
    }
    $conn->set_charset("utf8mb4");

    $describe = [];
    $res = $conn->query("DESCRIBE schedules");
    if (!$res) {
        throw new Exception('DESCRIBE failed: ' . $conn->error);
    }
    while ($row = $res->fetch_assoc()) {
        $describe[] = $row;
    }

    $countRes = $conn->query("SELECT COUNT(*) AS cnt FROM schedules");
    $countRow = $countRes ? $countRes->fetch_assoc() : ['cnt' => null];

    echo json_encode([
        'success' => true,
        'describe' => $describe,
        'count' => $countRow['cnt']
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage()
    ]);
}
