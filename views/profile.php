<?php
$formError = null;
$values = [
    'name' => (string)($user['name'] ?? ''),
    'username' => (string)($user['username'] ?? ''),
    'email' => (string)($user['email'] ?? ''),
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $values = [
        'name' => trim((string)($_POST['name'] ?? '')),
        'username' => strtolower(trim((string)($_POST['username'] ?? ''))),
        'email' => trim((string)($_POST['email'] ?? '')),
    ];

    if ($values['name'] === '' || mb_strlen($values['name']) > 150) {
        $formError = 'Enter your full name (up to 150 characters).';
    } elseif (!preg_match('/\A[a-z0-9._-]{3,20}\z/', $values['username'])) {
        $formError = 'Username must be 3–20 letters, numbers, dots, underscores, or hyphens.';
    } elseif ($values['email'] !== '' && !filter_var($values['email'], FILTER_VALIDATE_EMAIL)) {
        $formError = 'Enter a valid email address or leave it empty.';
    } else {
        $duplicate = $pdo->prepare('SELECT id FROM users WHERE (username=? OR (email IS NOT NULL AND email=?)) AND id<>?');
        $duplicate->execute([$values['username'], $values['email'] === '' ? "\0" : $values['email'], $user['id']]);
        if ($duplicate->fetchColumn()) {
            $formError = 'That username or email is already used by another account.';
        }
    }

    if ($formError === null) {
        try {
            $pdo->prepare('UPDATE users SET name=?,username=?,email=? WHERE id=?')
                ->execute([$values['name'], $values['username'], $values['email'] === '' ? null : $values['email'], $user['id']]);
            $_SESSION['user']['name'] = $values['name'];
            $_SESSION['user']['username'] = $values['username'];
            $_SESSION['user']['email'] = $values['email'] === '' ? null : $values['email'];
            flash('Profile updated successfully.');
            header('Location: index.php?page=profile');
            exit;
        } catch (PDOException $exception) {
            error_log('Danketsu profile update failed: ' . $exception->getMessage());
            $formError = 'Your profile could not be saved. Check for duplicate values and try again.';
        }
    }
}
?>
<section class="card module-panel">
    <div class="module-toolbar">
        <div class="module-intro"><span class="stat-icon sky">◍</span><div><b>Account details</b><small>Signed in as <?=e(str_replace('_', ' ', ucfirst($user['role'])))?></small></div></div>
    </div>
    <?php if ($formError): ?><div class="alert alert-danger"><?=e($formError)?></div><?php endif; ?>
    <form method="post" class="inline-form profile-form">
        <input type="hidden" name="csrf" value="<?=e(csrf_token())?>">
        <label>Full name
            <input class="form-control" name="name" type="text" maxlength="150" value="<?=e($_POST['name'] ?? $values['name'])?>" required>
        </label>
        <label>Username
            <input class="form-control" name="username" type="text" minlength="3" maxlength="20" pattern="[a-zA-Z0-9._-]{3,20}" value="<?=e($_POST['username'] ?? $values['username'])?>" required>
            <small class="text-muted">Used with your role to sign in. 3–20 letters, numbers, dots, underscores, or hyphens.</small>
        </label>
        <label>Email <small class="text-muted">(optional — you can sign in with your username)</small>
            <input class="form-control" name="email" type="email" maxlength="160" value="<?=e($_POST['email'] ?? $values['email'])?>">
        </label>
        <div class="profile-actions">
            <button class="btn btn-primary">Save profile</button>
            <a class="btn btn-outline-secondary" href="index.php?page=change-password">Change password</a>
        </div>
    </form>
</section>
