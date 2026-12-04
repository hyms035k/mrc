<?php
require_once __DIR__ . '/../lib/response.php';

initApi();
$user = requireAuth();
$pdo = getDbConnection();
$method = $_SERVER['REQUEST_METHOD'];

// 既読タイムスタンプを更新する共通関数
function markAsRead(PDO $pdo, int $userId, int $threadId): void {
    $stmt = $pdo->prepare("
        INSERT INTO thread_reads (user_id, thread_id, last_read_at)
        VALUES (:user_id, :thread_id, NOW())
        ON DUPLICATE KEY UPDATE last_read_at = NOW()
    ");
    $stmt->execute([':user_id' => $userId, ':thread_id' => $threadId]);
}

// GET: スレッド詳細 + メッセージ一覧を取得（同時に既読化）
if ($method === 'GET') {
    $threadId = (int)($_GET['thread_id'] ?? 0);
    if ($threadId <= 0) {
        sendJson(['error' => 'thread_id が必要です'], 400);
    }

    // スレッド基本情報
    $stmtThread = $pdo->prepare("
        SELECT t.*, c.name AS client_name, u.name AS creator_name
        FROM threads t
        INNER JOIN clients c ON t.client_id = c.id
        INNER JOIN users u ON t.created_by = u.id
        WHERE t.id = :id
    ");
    $stmtThread->execute([':id' => $threadId]);
    $thread = $stmtThread->fetch();

    if (!$thread) {
        sendJson(['error' => 'スレッドが見つかりません'], 404);
    }

    // メッセージ履歴一覧
    $stmtMsgs = $pdo->prepare("
        SELECT
            m.id,
            m.thread_id,
            m.user_id,
            u.name AS user_name,
            u.avatar_url,
            m.message_type,
            m.body,
            m.file_name,
            m.file_mime,
            m.created_at
        FROM messages m
        INNER JOIN users u ON m.user_id = u.id
        WHERE m.thread_id = :thread_id
        ORDER BY m.created_at ASC, m.id ASC
    ");
    $stmtMsgs->execute([':thread_id' => $threadId]);
    $messages = $stmtMsgs->fetchAll();

    // 開いたユーザーの既読日時を更新
    markAsRead($pdo, (int)$user['id'], $threadId);

    sendJson([
        'thread' => $thread,
        'messages' => $messages,
    ]);
}

// POST: メッセージ投稿（ファイル添付対応） または ステータス変更
if ($method === 'POST') {
    $action = $_POST['action'] ?? 'comment';
    $threadId = (int)($_POST['thread_id'] ?? 0);

    if ($threadId <= 0) {
        sendJson(['error' => 'thread_id が必要です'], 400);
    }

    // パターンA: ステータス変更
    if ($action === 'update_status') {
        $newStatus = $_POST['status'] ?? '';
        $statusLabels = [
            'open' => '未対応',
            'in_progress' => '対応中',
            'waiting' => '確認待ち',
            'closed' => '完了',
        ];

        if (!isset($statusLabels[$newStatus])) {
            sendJson(['error' => '不正なステータスです'], 400);
        }

        $pdo->beginTransaction();
        $stmt = $pdo->prepare("UPDATE threads SET status = :status, updated_at = NOW() WHERE id = :id");
        $stmt->execute([':status' => $newStatus, ':id' => $threadId]);

        $logText = "{$user['name']} さんがステータスを「{$statusLabels[$newStatus]}」に変更しました。";
        $stmtLog = $pdo->prepare("
            INSERT INTO messages (thread_id, user_id, message_type, body)
            VALUES (:thread_id, :user_id, 'system', :body)
        ");
        $stmtLog->execute([
            ':thread_id' => $threadId,
            ':user_id' => $user['id'],
            ':body' => $logText,
        ]);

        markAsRead($pdo, (int)$user['id'], $threadId);
        $pdo->commit();

        sendJson(['message' => 'ステータスを更新しました']);
    }

    // パターンB: 通常メッセージ投稿（テキスト + 任意ファイル添付）
    $body = trim($_POST['body'] ?? '');
    $hasFile = isset($_FILES['file']) && $_FILES['file']['error'] === UPLOAD_ERR_OK;

    if ($body === '' && !$hasFile) {
        sendJson(['error' => 'メッセージまたは添付ファイルを入力してください'], 400);
    }

    $savedFileName = null;
    $originalFileName = null;
    $fileMime = null;

    if ($hasFile) {
        $file = $_FILES['file'];
        // 容量制限（10MBまで）
        if ($file['size'] > 10 * 1024 * 1024) {
            sendJson(['error' => 'ファイルサイズは10MB以下にしてください'], 400);
        }

        // 許可するMIMEタイプ（画像・PDF・Office・ZIP）
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $fileMime = $finfo->file($file['tmp_name']);
        $allowedMimes = [
            'image/jpeg', 'image/png', 'image/gif', 'image/webp',
            'application/pdf', 'application/zip', 'text/plain', 'text/csv',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ];

        if (!in_array($fileMime, $allowedMimes, true)) {
            sendJson(['error' => '許可されていないファイル形式です'], 400);
        }

        // 推測不可能なランダム名で uploads/ に保存
        $ext = pathinfo($file['name'], PATHINFO_EXTENSION);
        $savedFileName = bin2hex(random_bytes(16)) . ($ext ? '.' . strtolower($ext) : '');
        $originalFileName = basename($file['name']);
        $destPath = __DIR__ . '/../uploads/' . $savedFileName;

        if (!move_uploaded_file($file['tmp_name'], $destPath)) {
            sendJson(['error' => 'ファイルの保存に失敗しました'], 500);
        }
    }

    $pdo->beginTransaction();
    $stmt = $pdo->prepare("
        INSERT INTO messages (thread_id, user_id, message_type, body, file_path, file_name, file_mime)
        VALUES (:thread_id, :user_id, 'comment', :body, :file_path, :file_name, :file_mime)
    ");
    $stmt->execute([
        ':thread_id' => $threadId,
        ':user_id' => $user['id'],
        ':body' => $body !== '' ? $body : null,
        ':file_path' => $savedFileName,
        ':file_name' => $originalFileName,
        ':file_mime' => $fileMime,
    ]);

    // スレッドの最終更新日時を更新（これで他のユーザーの未読フラグが立つ）
    $pdo->prepare("UPDATE threads SET updated_at = NOW() WHERE id = :id")->execute([':id' => $threadId]);

    // 投稿者自身は既読にする
    markAsRead($pdo, (int)$user['id'], $threadId);
    $pdo->commit();

    sendJson(['message' => '投稿しました'], 201);
}

sendJson(['error' => '許可されていないメソッドです'], 405);