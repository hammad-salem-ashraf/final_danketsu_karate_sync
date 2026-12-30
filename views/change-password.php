<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Change password · Danketsu Karatedo</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Manrope:wght@500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.9/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-yEPZ7jP9S0QKiUQ0m3jjsO4ProIW7wvR9gXkI7JOGa2XVsw53Yke2bsdkBbjmmiX" crossorigin="anonymous">
    <link rel="stylesheet" href="assets/css/app.css">
</head>
<body class="login-page">
    <main class="password-card">
        <div class="mobile-brand"><span class="brand-mark small">道</span><span>DANKETSU <b>KARATEDO</b></span></div>
        <span class="eyebrow blue">ACCOUNT SECURITY</span>
        <h1>Choose a new password</h1>
        <p class="muted">Your administrator requires a password update before you continue.</p>
        <?php if (!empty($changeError)): ?><div class="alert alert-danger" role="alert"><?=e($changeError)?></div><?php endif; ?>
        <form method="post">
            <input type="hidden" name="csrf" value="<?=e(csrf_token())?>">
            <label for="currentPassword">Current password</label><input class="form-control" id="currentPassword" type="password" name="current_password" autocomplete="current-password" required>
            <label for="newPassword">New password</label><input class="form-control" id="newPassword" type="password" name="new_password" autocomplete="new-password" minlength="6" required>
            <label for="confirmPassword">Confirm new password</label><input class="form-control" id="confirmPassword" type="password" name="confirm_password" autocomplete="new-password" minlength="6" required>
            <p class="muted">Use at least 6 characters, including a letter and a number.</p>
            <button class="btn btn-primary w-100 mt-3">Update password</button>
        </form>
        <form class="password-signout" method="post" action="index.php?page=logout">
            <input type="hidden" name="csrf" value="<?=e(csrf_token())?>">
            <button class="btn btn-outline-secondary w-100 mt-3">Sign out</button>
        </form>
    </main>
</body>
</html>
