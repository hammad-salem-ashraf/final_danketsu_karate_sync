<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../config/database.php';

$email = trim((string)(getenv('DANKETSU_ADMIN_EMAIL') ?: ''));
$username = strtolower(trim((string)(getenv('DANKETSU_ADMIN_USERNAME') ?: '')));
$name = trim((string)(getenv('DANKETSU_ADMIN_NAME') ?: ''));
$password = (string)(getenv('DANKETSU_ADMIN_PASSWORD') ?: '');
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !preg_match('/\A[a-z0-9._-]{3,20}\z/', $username) || $name === '' || strlen($password) < 6) {
    fwrite(STDERR, "Set DANKETSU_ADMIN_NAME, DANKETSU_ADMIN_USERNAME (3–20 valid characters), DANKETSU_ADMIN_EMAIL, and DANKETSU_ADMIN_PASSWORD (at least 6 characters).\n");
    exit(1);
}

$lock = $pdo->query("SELECT GET_LOCK('danketsu_initial_super_admin', 10)")->fetchColumn();
if ((int)$lock !== 1) {
    fwrite(STDERR, "Could not obtain the one-time setup lock. Try again shortly.\n");
    exit(1);
}

if ((int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() !== 0) {
    fwrite(STDERR, "Administrator setup is only available before the first account exists.\n");
    $password = '';
    $pdo->query("SELECT RELEASE_LOCK('danketsu_initial_super_admin')");
    exit(1);
}
$roleQuery = $pdo->prepare("SELECT id FROM roles WHERE code='super_admin'");
$roleQuery->execute();
$roleId = $roleQuery->fetchColumn();
if (!$roleId) {
    fwrite(STDERR, "The Super Administrator role is missing. Import the database schema first.\n");
    $password = '';
    $pdo->query("SELECT RELEASE_LOCK('danketsu_initial_super_admin')");
    exit(1);
}

$created = false;
try {
    $insert = $pdo->prepare("INSERT INTO users(role_id,name,username,email,password_hash,status,must_change_password) VALUES(?,?,?,?,?,'active',1)");
    $insert->execute([(int)$roleId, $name, $username, $email, password_hash($password, PASSWORD_DEFAULT)]);
    $created = true;
} catch (PDOException $exception) {
    fwrite(STDERR, "Could not create the initial account. Check the username, email, and database state.\n");
    error_log('Danketsu initial administrator creation failed: ' . $exception->getMessage());
} finally {
    $password = '';
    $pdo->query("SELECT RELEASE_LOCK('danketsu_initial_super_admin')");
}

if (!$created) {
    exit(1);
}
fwrite(STDOUT, "Super Administrator created. Sign in and set a new password.\n");
