<?php
require __DIR__ . '/includes/bootstrap.php';

$page = (string)($_GET['page'] ?? (current_user() ? 'dashboard' : 'login'));
if ($page === 'logout') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        exit('Use the sign-out form to end your session.');
    }
    verify_csrf();
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $cookie = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $cookie['path'], $cookie['domain'], $cookie['secure'], $cookie['httponly']);
    }
    session_destroy();
    header('Location: index.php?page=login');
    exit;
}

if ($page === 'login' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $loginIdentifier = trim((string)($_POST['identifier'] ?? ''));
    $selectedLoginRole = (string)($_POST['role'] ?? '');
    $loginRoles = ['super_admin', 'dojo_admin', 'instructor', 'student_parent'];
    $matches = [];
    if ($loginIdentifier !== '' && in_array($selectedLoginRole, $loginRoles, true)) {
        $stmt = $pdo->prepare('SELECT u.id,u.name,u.username,u.email,u.password_hash,u.status,u.student_id,u.instructor_id,u.branch_id,u.must_change_password,r.code role FROM users u JOIN roles r ON r.id=u.role_id WHERE (u.username=? OR u.email=?) AND r.code=?');
        $stmt->execute([$loginIdentifier, $loginIdentifier, $selectedLoginRole]);
        $matches = $stmt->fetchAll();
    }
    $user = count($matches) === 1 ? $matches[0] : null;
    if ($user && $user['status'] === 'active' && password_verify((string)($_POST['password'] ?? ''), $user['password_hash'])) {
        session_regenerate_id(true);
        unset($user['password_hash']);
        $user['must_change_password'] = (bool)$user['must_change_password'];
        $_SESSION['user'] = $user;
        $_SESSION['last_activity'] = time();
        $pdo->prepare('UPDATE users SET last_login_at=NOW() WHERE id=?')->execute([$user['id']]);
        header('Location: index.php');
        exit;
    }
    $login_error = 'Username/email, password, or selected role is incorrect.';
}

if ($page === 'login' && !current_user()) {
    require __DIR__ . '/views/login.php';
    exit;
}
require_login();

if (!empty(current_user()['must_change_password']) && $page !== 'change-password') {
    header('Location: index.php?page=change-password');
    exit;
}
if ($page === 'change-password') {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        verify_csrf();
        $currentPassword = (string)($_POST['current_password'] ?? '');
        $newPassword = (string)($_POST['new_password'] ?? '');
        $confirmPassword = (string)($_POST['confirm_password'] ?? '');
        $passwordQuery = $pdo->prepare('SELECT password_hash FROM users WHERE id=? AND status="active"');
        $passwordQuery->execute([current_user()['id']]);
        $storedHash = $passwordQuery->fetchColumn();
        if (!$storedHash || !password_verify($currentPassword, (string)$storedHash)) {
            $changeError = 'Current password is incorrect.';
        } elseif (strlen($newPassword) < 6 || !preg_match('/[A-Za-z]/', $newPassword) || !preg_match('/\d/', $newPassword)) {
            $changeError = 'Use at least 6 characters, including a letter and a number.';
        } elseif ($newPassword !== $confirmPassword) {
            $changeError = 'The new passwords do not match.';
        } else {
            $pdo->prepare('UPDATE users SET password_hash=?,must_change_password=0 WHERE id=?')
                ->execute([password_hash($newPassword, PASSWORD_DEFAULT), current_user()['id']]);
            $_SESSION['user']['must_change_password'] = false;
            session_regenerate_id(true);
            flash('Password updated successfully.');
            header('Location: index.php');
            exit;
        }
    }
    require __DIR__ . '/views/change-password.php';
    exit;
}

if (in_array($page, ['student-photo', 'student-document'], true)) {
    $user = current_user();
    $recordId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
    if (!$recordId) {
        http_response_code(404);
        exit('File not found.');
    }
    if ($page === 'student-photo') {
        $statement = $pdo->prepare('SELECT id,photo_path FROM students WHERE id=? AND deleted_at IS NULL');
        $statement->execute([$recordId]);
        $student = $statement->fetch();
        if (!$student || !$student['photo_path'] || !can_access_student($pdo, $user, (int)$student['id'])) {
            http_response_code(404);
            exit('File not found.');
        }
        $storageKey = (string)$student['photo_path'];
        $originalName = 'student-photo';
    } else {
        if (!in_array($user['role'], ['super_admin', 'dojo_admin', 'instructor', 'student_parent'], true)) {
            http_response_code(403);
            exit('You do not have permission to access student documents.');
        }
        $statement = $pdo->prepare('SELECT id,student_id,storage_key,original_name,mime_type FROM student_documents WHERE id=?');
        $statement->execute([$recordId]);
        $document = $statement->fetch();
        if (!$document || !can_access_student($pdo, $user, (int)$document['student_id'])) {
            http_response_code(404);
            exit('File not found.');
        }
        $storageKey = (string)$document['storage_key'];
        $originalName = (string)$document['original_name'];
    }
    try {
        $filePath = student_upload_path($storageKey);
    } catch (RuntimeException $exception) {
        error_log('Danketsu private student file reference rejected: ' . $exception->getMessage());
        http_response_code(404);
        exit('File not found.');
    }
    if (!is_file($filePath) || !is_readable($filePath)) {
        error_log('Danketsu private student file is missing: ' . $storageKey);
        http_response_code(404);
        exit('File not found.');
    }
    $fileInfo = finfo_open(FILEINFO_MIME_TYPE);
    if ($fileInfo === false) {
        http_response_code(503);
        exit('File validation is unavailable on this server.');
    }
    $mimeType = finfo_file($fileInfo, $filePath);
    $allowedMimes = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'];
    if (!is_string($mimeType) || !in_array($mimeType, $allowedMimes, true)) {
        error_log('Danketsu private student file has an unsupported MIME type: ' . $storageKey);
        http_response_code(404);
        exit('File not found.');
    }
    $safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', basename(str_replace('\\', '/', $originalName)));
    if (!is_string($safeName) || $safeName === '') {
        $safeName = 'student-document';
    }
    $download = $page === 'student-document' && ($_GET['download'] ?? '') === '1';
    header('Content-Type: ' . $mimeType);
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    header('Content-Disposition: ' . ($download ? 'attachment' : 'inline') . '; filename="' . $safeName . '"');
    header('Content-Length: ' . (string)filesize($filePath));
    readfile($filePath);
    exit;
}

$routes = ['dashboard', 'profile', 'students', 'users', 'instructors', 'classes', 'attendance', 'grading', 'payments', 'expenses', 'competitions', 'announcements', 'branches'];
if (!in_array($page, $routes, true)) {
    http_response_code(404);
    $page = 'dashboard';
}
$allowedPages = [
    'users' => ['super_admin', 'dojo_admin', 'instructor'],
    'instructors' => ['super_admin', 'dojo_admin'],
    'payments' => ['super_admin', 'dojo_admin', 'student_parent'],
    'expenses' => ['super_admin', 'dojo_admin'],
    'branches' => ['super_admin'],
    'competitions' => ['super_admin', 'dojo_admin', 'instructor', 'student_parent'],
];
if (isset($allowedPages[$page]) && !in_array(current_user()['role'], $allowedPages[$page], true)) {
    http_response_code(403);
    exit('You do not have permission to access this page.');
}

$viewContent = (static function () use ($page, $pdo): string {
    $user = current_user();
    $bufferLevel = ob_get_level();
    ob_start();
    try {
        require __DIR__ . '/views/' . $page . '.php';
        return (string)ob_get_clean();
    } finally {
        if (ob_get_level() > $bufferLevel) {
            ob_end_clean();
        }
    }
})();

require __DIR__ . '/views/layout.php';
