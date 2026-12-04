<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/db.php';

// ドメイン許可判定ヘルパー
function isAllowedEmail(string $email): bool {
    $parts = explode('@', strtolower(trim($email)));
    if (count($parts) !== 2) {
        return false;
    }
    return in_array($parts[1], ALLOWED_DOMAINS, true);
}

// API共通ヘッダーとCORS設定
function initApi(): void {
    header('Content-Type: application/json; charset=utf-8');
    header('Access-Control-Allow-Origin: ' . FRONTEND_ORIGIN);
    header('Access-Control-Allow-Credentials: true');
    header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization');

    if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        http_response_code(200);
        exit;
    }

    if (session_status() === PHP_SESSION_NONE) {
        // セキュリティ強化されたセッションCookie設定
        session_set_cookie_params([
            'lifetime' => 86400 * 7, // 7日間有効
            'path' => '/',
            'httponly' => true,      // JSからのCookie盗難防止
            'samesite' => 'Lax',
        ]);
        session_start();
    }
}

function sendJson(mixed $data, int $status = 200): void {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

// ログイン中のユーザー情報を取得（未ログイン・ドメイン外なら401エラー）
function requireAuth(): array {
    if (!empty($_SESSION['user']) && isAllowedEmail($_SESSION['user']['email'] ?? '')) {
        return $_SESSION['user'];
    }

    if (IS_LOCAL_DEV) {
        $pdo = getDbConnection();
        $stmt = $pdo->query('SELECT id, email, name, avatar_url, role FROM users WHERE id = 1');
        $devUser = $stmt->fetch();
        if ($devUser) {
            $_SESSION['user'] = $devUser;
            return $devUser;
        }
    }

    sendJson(['error' => 'ログインが必要です'], 401);
}