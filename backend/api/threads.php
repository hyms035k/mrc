<?php
require_once __DIR__ . '/../lib/response.php';

initApi();
$user = requireAuth();
$pdo = getDbConnection();
$method = $_SERVER['REQUEST_METHOD'];

// GET: スレッド一覧取得（?client_id=1 の指定があれば絞り込み、なければ全件）
if ($method === 'GET') {
    $clientId = isset($_GET['client_id']) ? (int)$_GET['client_id'] : null;
    $status = $_GET['status'] ?? null; // 'open', 'in_progress', 'waiting', 'closed', 'active'(完了以外)

    $where = ['c.is_active = 1'];
    $params = [':user_id' => $user['id']];

    if ($clientId) {
        $where[] = 't.client_id = :client_id';
        $params[':client_id'] = $clientId;
    }

    if ($status === 'active') {
        $where[] = "t.status != 'closed'";
    } elseif ($status && in_array($status, ['open', 'in_progress', 'waiting', 'closed'], true)) {
        $where[] = 't.status = :status';
        $params[':status'] = $status;
    }

    $whereSql = implode(' AND ', $where);

    $sql = "
        SELECT
            t.id,
            t.client_id,
            c.name AS client_name,
            t.title,
            t.status,
            t.priority,
            t.due_date,
            t.created_at,
            t.updated_at,
            u_creator.name AS creator_name,
            u_assignee.name AS assignee_name,
            CASE
                WHEN t.status != 'closed'
                     AND (tr.last_read_at IS NULL OR t.updated_at > tr.last_read_at)
                THEN 1
                ELSE 0
            END AS is_unread,
            (SELECT COUNT(*) FROM messages m WHERE m.thread_id = t.id) AS message_count
        FROM threads t
        INNER JOIN clients c ON t.client_id = c.id
        INNER JOIN users u_creator ON t.created_by = u_creator.id
        LEFT JOIN users u_assignee ON t.assigned_to = u_assignee.id
        LEFT JOIN thread_reads tr ON t.id = tr.thread_id AND tr.user_id = :user_id
        WHERE {$whereSql}
        ORDER BY is_unread DESC, t.updated_at DESC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $threads = $stmt->fetchAll();

    // 型を綺麗に整形
    foreach ($threads as &$t) {
        $t['id'] = (int)$t['id'];
        $t['client_id'] = (int)$t['client_id'];
        $t['is_unread'] = (bool)$t['is_unread'];
        $t['message_count'] = (int)$t['message_count'];
    }

    sendJson(['threads' => $threads]);
}

// POST: 新規スレッド（依頼）の起票 + 初回メッセージ投稿
if ($method === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);
    $clientId = (int)($input['client_id'] ?? 0);
    $title = trim($input['title'] ?? '');
    $body = trim($input['body'] ?? '');
    $priority = in_array($input['priority'] ?? '', ['normal', 'high'], true) ? $input['priority'] : 'normal';
    $dueDate = !empty($input['due_date']) ? $input['due_date'] : null;

    if ($clientId <= 0 || $title === '' || $body === '') {
        sendJson(['error' => 'クライアント、タイトル、依頼内容は必須です'], 400);
    }

    try {
        $pdo->beginTransaction();

        // 1. スレッド作成
        $stmt = $pdo->prepare("
            INSERT INTO threads (client_id, title, status, priority, due_date, created_by)
            VALUES (:client_id, :title, 'open', :priority, :due_date, :created_by)
        ");
        $stmt->execute([
            ':client_id' => $clientId,
            ':title' => $title,
            ':priority' => $priority,
            ':due_date' => $dueDate,
            ':created_by' => $user['id'],
        ]);
        $threadId = (int)$pdo->lastInsertId();

        // 2. 初回メッセージ登録
        $stmtMsg = $pdo->prepare("
            INSERT INTO messages (thread_id, user_id, message_type, body)
            VALUES (:thread_id, :user_id, 'comment', :body)
        ");
        $stmtMsg->execute([
            ':thread_id' => $threadId,
            ':user_id' => $user['id'],
            ':body' => $body,
        ]);

        // 3. 起票者自身は既読にする
        $stmtRead = $pdo->prepare("
            INSERT INTO thread_reads (user_id, thread_id, last_read_at)
            VALUES (:user_id, :thread_id, NOW())
        ");
        $stmtRead->execute([
            ':user_id' => $user['id'],
            ':thread_id' => $threadId,
        ]);

        $pdo->commit();

        sendJson([
            'message' => '新規スレッドを作成しました',
            'thread_id' => $threadId,
        ], 201);
    } catch (Exception $e) {
        $pdo->rollBack();
        sendJson(['error' => 'スレッド作成に失敗しました'], 500);
    }
}

sendJson(['error' => '許可されていないメソッドです'], 405);