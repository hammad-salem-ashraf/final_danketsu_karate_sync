<?php
declare(strict_types=1);

$settingsFile = __DIR__ . '/settings.php';
if (!is_file($settingsFile)) {
    http_response_code(503);
    exit('Copy config/settings.example.php to config/settings.php and enter your local database settings.');
}
$config = require $settingsFile;
try {
    $pdo = new PDO(
        "mysql:host={$config['db_host']};port={$config['db_port']};dbname={$config['db_name']};charset=utf8mb4",
        $config['db_user'], $config['db_pass'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]
    );
} catch (PDOException $e) {
    http_response_code(503);
    exit('Database unavailable. Check config/settings.php and import database/danketsu_karatedo.sql.');
}
