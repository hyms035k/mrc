<?php
echo "PHP環境 起動OK！<br>";

try {
    $pdo = new PDO(
        'mysql:host=db;dbname=local_wp_chat;charset=utf8mb4',
        'hyms035k',
        'Majono1geki!035k'
    );
    echo "MySQLデータベース接続OK！";
} catch (PDOException $e) {
    echo "DB接続エラー: " . $e->getMessage();
}