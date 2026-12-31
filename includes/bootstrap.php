<?php
declare(strict_types=1);
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_name('danketsu_session');
    ini_set('session.use_strict_mode', '1');
    $secureCookie = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== '' && strtolower((string)$_SERVER['HTTPS']) !== 'off';
    session_set_cookie_params(['httponly' => true, 'secure' => $secureCookie, 'samesite' => 'Lax']);
    session_start();
}
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/../config/database.php';
function current_user(): ?array { return $_SESSION['user'] ?? null; }
function require_login(): void
{
    global $pdo;
    if (!current_user()) {
        header('Location: index.php?page=login');
        exit;
    }
    if (isset($_SESSION['last_activity']) && time() - (int)$_SESSION['last_activity'] > 1800) {
        $_SESSION = [];
        session_regenerate_id(true);
        header('Location: index.php?page=login');
        exit;
    }
    $statement = $pdo->prepare('SELECT u.id,u.name,u.username,u.email,u.status,u.student_id,u.instructor_id,u.branch_id,u.must_change_password,r.code role FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=?');
    $statement->execute([current_user()['id']]);
    $freshUser = $statement->fetch();
    if (!$freshUser || $freshUser['status'] !== 'active') {
        $_SESSION = [];
        session_regenerate_id(true);
        header('Location: index.php?page=login');
        exit;
    }
    $freshUser['must_change_password'] = (bool)$freshUser['must_change_password'];
    $_SESSION['user'] = $freshUser;
    $_SESSION['last_activity'] = time();
}
function require_roles(array $roles): void { require_login(); if (!in_array(current_user()['role'], $roles, true)) { http_response_code(403); exit('You do not have permission to access this page.'); } }
function csrf_token(): string { return $_SESSION['csrf'] ??= bin2hex(random_bytes(32)); }
function verify_csrf(): void { if (!hash_equals(csrf_token(), (string)($_POST['csrf'] ?? ''))) { http_response_code(419); exit('Form expired. Please refresh and try again.'); } }
