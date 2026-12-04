<?php
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../lib/db.php';
require_once __DIR__ . '/../lib/response.php';

if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => 86400 * 7,
        'path' => '/',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

$client = new Google\Client();
$client->setClientId(GOOGLE_CLIENT_ID);
$client->setClientSecret(GOOGLE_CLIENT_SECRET);
$client->setRedirectUri(GOOGLE_REDIRECT_URI);
$client->addScope('email');
$client->addScope('profile');
// Google側のログイン画面でもドメインヒントを出す（UX向上）
if (!empty(ALLOWED_DOMAINS[0])) {
    $client->setHostedDomain(ALLOWED_DOMAINS[0]);
}

// 1. Googleから認証コード（?code=...）付きで戻ってきた場合
if (isset($_GET['code'])) {
    // CSRF対策のstate検証
    if (empty($_GET['state']) || ($_GET['state'] !== ($_SESSION['oauth_state'] ?? ''))) {
        http_response_code(400);
        exit('不正なリクエストです（state不一致）');
    }
    unset($_SESSION['oauth_state']);

    try {
        $token = $client->fetchAccessTokenWithAuthCode($_GET['code']);
        if (isset($token['error'])) {
            throw new Exception($token['error_description'] ?? $token['error']);
        }

        // IDトークンを署名検証してユーザー情報を安全に取得
        $payload = $client->verifyIdToken($token['id_token']);
        if (!$payload) {
            throw new Exception('IDトークンの検証に失敗しました');
        }

        $googleSub = $payload['sub'];
        $email = $payload['email'] ?? '';
        $emailVerified = $payload['email_verified'] ?? false;
        $name = $payload['name'] ?? explode('@', $email)[0];
        $avatarUrl = $payload['picture'] ?? null;

        // メール認証済みかつ許可ドメインか厳密にチェック
        if (!$emailVerified || !isAllowedEmail($email)) {
            session_destroy();
            header('Location: ' . FRONTEND_ORIGIN . '/login?error=unauthorized_domain');
            exit;
        }

        // DBのusersテーブルへ登録または最新情報に更新（UPSERT）
        $pdo = getDbConnection();
        $stmt = $pdo->prepare("
            INSERT INTO users (google_sub, email, name, avatar_url)
            VALUES (:sub, :email, :name, :avatar)
            ON DUPLICATE KEY UPDATE
                email = VALUES(email),
                name = VALUES(name),
                avatar_url = VALUES(avatar_url)
        ");
        $stmt->execute([
            ':sub' => $googleSub,
            ':email' => $email,
            ':name' => $name,
            ':avatar' => $avatarUrl,
        ]);

        // 最新のユーザーレコードを取得してセッションに保存
        $stmtUser = $pdo->prepare('SELECT id, email, name, avatar_url, role FROM users WHERE google_sub = :sub');
        $stmtUser->execute([':sub' => $googleSub]);
        $user = $stmtUser->fetch();

        // セッション固定攻撃対策でIDを再生成
        session_regenerate_id(true);
        $_SESSION['user'] = $user;

        // フロントエンドのダッシュボードへリダイレクト
        header('Location: ' . FRONTEND_ORIGIN . '/');
        exit;
    } catch (Exception $e) {
        http_response_code(500);
        exit('Google認証エラー: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8'));
    }
}

// 2. 初回アクセス時：Googleのログイン画面へリダイレクト
$state = bin2hex(random_bytes(16));
$_SESSION['oauth_state'] = $state;
$client->setState($state);

session_write_close();
header('Location: ' . $client->createAuthUrl());
exit;