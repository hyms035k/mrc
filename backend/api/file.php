<?php
require_once __DIR__ . '/../lib/response.php';

// CORS & 認証チェック（未ログインならここで401終了）
header('Access-Control-Allow-Origin: ' . FRONTEND_ORIGIN);
header('Access-Control-Allow-Credentials: true');
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
$user = requireAuth();
$pdo = getDbConnection();

$messageId = (int)($_GET['message_id'] ?? 0);
if ($messageId <= 0) {
    http_response_code(400);
    exit('Invalid request');
}

$stmt = $pdo->prepare("SELECT file_path, file_name, file_mime FROM messages WHERE id = :id AND file_path IS NOT NULL");
$stmt->execute([':id' => $messageId]);
$file = $stmt->fetch();

if (!$file) {
    http_response_code(404);
    exit('File not found');
}

$fullPath = __DIR__ . '/../uploads/' . basename($file['file_path']);
if (!file_exists($fullPath)) {
    http_response_code(404);
    exit('File missing');
}

// 画像はブラウザ内表示（inline）、それ以外はダウンロード（attachment）
$isImage = str_starts_with($file['file_mime'], 'image/');
$disposition = $isImage ? 'inline' : 'attachment';
$encodedName = rawurlencode($file['file_name']);

header('Content-Type: ' . $file['file_mime']);
header('Content-Length: ' . filesize($fullPath));
header("Content-Disposition: {$disposition}; filename*=UTF-8''{$encodedName}");
readfile($fullPath);
exit;