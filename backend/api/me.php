<?php
require_once __DIR__ . '/../lib/response.php';

initApi();
$method = $_SERVER['REQUEST_METHOD'];

// GET: 現在のログインユーザー情報を返す
if ($method === 'GET') {
    $user = requireAuth();
    sendJson(['user' => $user]);
}

// POST: ログアウト処理
if ($method === 'POST') {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'],
            $params['domain'],
            $params['secure'],
            $params['httponly']
        );
    }
    session_destroy();
    sendJson(['message' => 'ログアウトしました']);
}

sendJson(['error' => '許可されていないメソッドです'], 405);