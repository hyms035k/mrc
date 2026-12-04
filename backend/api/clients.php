<?php
require_once __DIR__ . '/../lib/response.php';

initApi();
$user = requireAuth();
$pdo = getDbConnection();
$method = $_SERVER['REQUEST_METHOD'];

// GET: クライアント一覧と、それぞれの未読スレッド数を取得
if ($method === 'GET') {
    $sql = "
        SELECT
            c.id,
            c.name,
            c.memo,
            c.is_active,
            COUNT(
                CASE
                    WHEN t.id IS NOT NULL
                         AND t.status != 'closed'
                         AND (tr.last_read_at IS NULL OR t.updated_at > tr.last_read_at)
                    THEN 1
                END
            ) AS unread_count
        FROM clients c
        LEFT JOIN threads t ON c.id = t.client_id
        LEFT JOIN thread_reads tr ON t.id = tr.thread_id AND tr.user_id = :user_id
        WHERE c.is_active = 1
        GROUP BY c.id
        ORDER BY c.id ASC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([':user_id' => $user['id']]);
    $clients = $stmt->fetchAll();

    sendJson(['clients' => $clients]);
}

// POST: 新規クライアント登録
if ($method === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);
    $name = trim($input['name'] ?? '');
    $memo = trim($input['memo'] ?? '');

    if ($name === '') {
        sendJson(['error' => 'クライアント名は必須です'], 400);
    }

    $stmt = $pdo->prepare('INSERT INTO clients (name, memo) VALUES (:name, :memo)');
    $stmt->execute([
        ':name' => $name,
        ':memo' => $memo !== '' ? $memo : null,
    ]);

    sendJson([
        'message' => 'クライアントを登録しました',
        'id' => (int)$pdo->lastInsertId(),
    ], 201);
}

sendJson(['error' => '許可されていないメソッドです'], 405);