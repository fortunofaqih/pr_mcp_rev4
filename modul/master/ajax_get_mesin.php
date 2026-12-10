<?php
session_start();
require_once __DIR__ . '/../../config/koneksi.php';
require_once __DIR__ . '/../../auth/check_session.php';

header('Content-Type: application/json; charset=utf-8');

if (($_SESSION['status'] ?? '') !== 'login') {
    echo json_encode(['status' => 'error', 'message' => 'Unauthorized']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['status' => 'error', 'message' => 'Invalid request']);
    exit;
}

$id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($id === false) {
    echo json_encode(['status' => 'error', 'message' => 'ID tidak valid!']);
    exit;
}

try {
    $stmt = mysqli_prepare($koneksi, 'SELECT * FROM master_mesin WHERE id = ? LIMIT 1');
    if (!$stmt) throw new RuntimeException('Prepare gagal');
    mysqli_stmt_bind_param($stmt, 'i', $id);
    if (!mysqli_stmt_execute($stmt)) throw new RuntimeException('Execute gagal');
    $result = mysqli_stmt_get_result($stmt);
    if (!$result) throw new RuntimeException('Result gagal');
    $data = mysqli_fetch_assoc($result);
    mysqli_stmt_close($stmt);

    if ($data) {
        echo json_encode(['status' => 'success', 'data' => $data], JSON_INVALID_UTF8_SUBSTITUTE);
    } else {
        echo json_encode(['status' => 'error', 'message' => 'Data mesin tidak ditemukan!']);
    }
} catch (Throwable $e) {
    error_log('ajax_get_mesin.php: ' . $e->getMessage());
    echo json_encode(['status' => 'error', 'message' => 'Gagal mengambil data mesin.']);
}
