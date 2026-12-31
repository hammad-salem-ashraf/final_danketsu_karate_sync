<?php
declare(strict_types=1);
function e(mixed $value): string { return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function flash(string $message, string $type='success'): void { $_SESSION['flash'] = [$message, $type]; }
function take_flash(): ?array { $f = $_SESSION['flash'] ?? null; unset($_SESSION['flash']); return $f; }
function status_badge_class(string $status): string
{
    return match (strtolower($status)) {
        'active', 'present', 'passed', 'paid', 'upcoming' => 'text-bg-success',
        'partial', 'late', 'pending', 'scheduled' => 'text-bg-warning',
        'inactive', 'unpaid', 'cancelled', 'failed', 'suspended', 'overdue' => 'text-bg-danger',
        default => 'text-bg-secondary',
    };
}
function can_access_student(PDO $pdo, array $user, int $studentId, bool $includeArchived = false): bool
{
    $sql = 'SELECT 1 FROM students s WHERE s.id=?';
    if (!$includeArchived) {
        $sql .= ' AND s.deleted_at IS NULL';
    }
    $params = [$studentId];
    if ($user['role'] === 'dojo_admin') {
        if (empty($user['branch_id'])) {
            return false;
        }
        $sql .= ' AND s.branch_id=?';
        $params[] = $user['branch_id'];
    } elseif ($user['role'] === 'instructor') {
        if (empty($user['instructor_id'])) {
            return false;
        }
        $sql .= ' AND EXISTS(SELECT 1 FROM class_students cs JOIN classes c ON c.id=cs.class_id WHERE cs.student_id=s.id AND c.instructor_id=?)';
        $params[] = $user['instructor_id'];
    } elseif ($user['role'] === 'student_parent') {
        if (empty($user['student_id']) || (int)$user['student_id'] !== $studentId) {
            return false;
        }
    } elseif ($user['role'] !== 'super_admin') {
        return false;
    }
    $statement = $pdo->prepare($sql);
    $statement->execute($params);
    return (bool)$statement->fetchColumn();
}
function student_username_for_name(string $fullName, array $takenUsernames): string
{
    $nameParts = preg_split('/\s+/u', trim($fullName), -1, PREG_SPLIT_NO_EMPTY);
    $lastName = $nameParts ? end($nameParts) : '';
    $asciiName = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', (string)$lastName);
    if (!is_string($asciiName)) {
        throw new InvalidArgumentException('The student last name could not be converted to a username.');
    }
    $base = strtolower(preg_replace('/[^A-Za-z0-9._-]/', '', $asciiName) ?? '');
    if ($base === '') {
        throw new InvalidArgumentException('The student last name must contain letters or numbers to create a username.');
    }
    $base = substr($base, 0, 20);
    $taken = [];
    foreach ($takenUsernames as $username) {
        $taken[strtolower((string)$username)] = true;
    }
    for ($number = 1; $number <= 999999; $number++) {
        $suffix = $number === 1 && strlen($base) >= 3 ? '' : (string)$number;
        $minimumSuffixLength = max(0, 3 - strlen($base));
        if (strlen($suffix) < $minimumSuffixLength) {
            $suffix = str_pad($suffix, $minimumSuffixLength, '0', STR_PAD_LEFT);
        }
        $candidate = substr($base, 0, 20 - strlen($suffix)) . $suffix;
        if (strlen($candidate) >= 3 && !isset($taken[$candidate])) {
            return $candidate;
        }
    }
    throw new RuntimeException('A unique username could not be generated for this student.');
}
function student_upload_path(string $storageKey): string
{
    if (!preg_match('/\A[a-f0-9]{48}\.(?:jpg|png|webp|pdf)\z/D', $storageKey)) {
        throw new RuntimeException('The stored file reference is invalid.');
    }
    return dirname(__DIR__) . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'students' . DIRECTORY_SEPARATOR . $storageKey;
}
function store_student_upload(array $file, bool $photoOnly = false): array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $message = match ((int)($file['error'] ?? UPLOAD_ERR_NO_FILE)) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The selected file exceeds the server upload limit.',
            UPLOAD_ERR_PARTIAL => 'The file upload was interrupted. Please try again.',
            UPLOAD_ERR_NO_FILE => 'Choose a file to upload.',
            default => 'The file could not be uploaded. Please try again.',
        };
        throw new RuntimeException($message);
    }
    $temporaryPath = (string)($file['tmp_name'] ?? '');
    $fileSize = (int)($file['size'] ?? 0);
    $maxSize = $photoOnly ? 5 * 1024 * 1024 : 10 * 1024 * 1024;
    if ($temporaryPath === '' || !is_uploaded_file($temporaryPath) || $fileSize < 1 || $fileSize > $maxSize) {
        throw new RuntimeException($photoOnly ? 'Choose an image no larger than 5 MB.' : 'Choose a file no larger than 10 MB.');
    }
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    if ($finfo === false) {
        throw new RuntimeException('File validation is unavailable on this server.');
    }
    $mimeType = finfo_file($finfo, $temporaryPath);
    $extensions = $photoOnly
        ? ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp']
        : ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if (!is_string($mimeType) || !isset($extensions[$mimeType])) {
        throw new RuntimeException($photoOnly
            ? 'Profile photos must be JPEG, PNG, or WebP images.'
            : 'Documents must be PDF, JPEG, PNG, or WebP files.');
    }
    if ($photoOnly) {
        $imageInfo = getimagesize($temporaryPath);
        if ($imageInfo === false || !in_array($imageInfo['mime'] ?? '', ['image/jpeg', 'image/png', 'image/webp'], true)) {
            throw new RuntimeException('The selected profile photo is not a valid image.');
        }
    }
    $originalName = basename(str_replace('\\', '/', (string)($file['name'] ?? '')));
    $originalName = preg_replace('/[\x00-\x1F\x7F]/u', '', $originalName) ?? '';
    $originalName = mb_substr($originalName, 0, 255);
    if ($originalName === '') {
        $originalName = 'upload.' . $extensions[$mimeType];
    }
    $storageKey = bin2hex(random_bytes(24)) . '.' . $extensions[$mimeType];
    $destination = student_upload_path($storageKey);
    $directory = dirname($destination);
    if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
        throw new RuntimeException('The private upload folder could not be created.');
    }
    if (!move_uploaded_file($temporaryPath, $destination)) {
        throw new RuntimeException('The uploaded file could not be stored.');
    }
    return [
        'storage_key' => $storageKey,
        'original_name' => $originalName,
        'mime_type' => $mimeType,
        'byte_size' => $fileSize,
    ];
}
function remove_student_upload(string $storageKey): void
{
    $path = student_upload_path($storageKey);
    if (is_file($path) && !unlink($path)) {
        throw new RuntimeException('The stored file could not be removed.');
    }
}
function nav_items(string $role): array {
    $base = [['dashboard','Overview','◫'],['profile','My profile','◍']];
    if (in_array($role, ['super_admin','dojo_admin'], true)) $base = array_merge($base, [['students','Students','♙'],['users','User accounts','♧'],['instructors','Instructors','◉'],['classes','Classes & schedule','▦'],['attendance','Attendance','✓'],['grading','Grading','⬡'],['payments','Payments','＄'],['expenses','Expenses','↗'],['competitions','Events','☆'],['announcements','Announcements','◌']]);
    elseif ($role === 'instructor') $base = array_merge($base, [['students','My students','♙'],['users','Student accounts','♧'],['classes','My classes','▦'],['attendance','Attendance','✓'],['grading','Grading','⬡'],['competitions','Events','☆']]);
    else $base = array_merge($base, [['students','My profile','♙'],['classes','Training schedule','▦'],['attendance','Attendance','✓'],['grading','Belt progress','⬡'],['payments','Payments','＄'],['announcements','Announcements','◌']]);
    if ($role === 'super_admin') $base[] = ['branches','Dojo branches','⌖'];
    return $base;
}
