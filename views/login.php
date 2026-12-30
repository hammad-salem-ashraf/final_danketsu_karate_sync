<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Sign in · Danketsu Karatedo</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Manrope:wght@500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.9/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-yEPZ7jP9S0QKiUQ0m3jjsO4ProIW7wvR9gXkI7JOGa2XVsw53Yke2bsdkBbjmmiX" crossorigin="anonymous">
    <link rel="stylesheet" href="assets/css/app.css">
</head>
<body class="login-page">
    <main class="login-shell card">
        <section class="login-art">
            <div class="brand-mark">道</div>
            <div class="art-copy"><span class="eyebrow">DISCIPLINE · RESPECT · GROWTH</span><h1>Built through<br><em>practice.</em></h1><p>A stronger dojo starts with a connected community.</p></div>
            <span class="art-foot">DANKETSU KARATEDO · EST. 2014</span>
        </section>
        <section class="login-form-wrap">
            <div class="login-form">
                <div class="mobile-brand"><span class="brand-mark small">道</span><span>DANKETSU <b>KARATEDO</b></span></div>
                <span class="eyebrow blue">DOJO MANAGEMENT</span>
                <h2>Welcome back</h2>
                <p class="muted">Sign in to continue to your workspace.</p>
                <?php if (!empty($login_error)): ?><div class="alert alert-danger" role="alert"><?=e($login_error)?></div><?php endif; ?>
                <form method="post" action="index.php?page=login">
                    <input type="hidden" name="csrf" value="<?=e(csrf_token())?>">
                    <label for="loginIdentifier">Username or email</label>
                    <input class="form-control mb-3" id="loginIdentifier" name="identifier" type="text" autocomplete="username" required value="<?=e($loginIdentifier ?? '')?>" placeholder="Enter your username or email">
                    <label for="loginRole">Sign in as</label>
                    <select class="form-select mb-3" id="loginRole" name="role" required>
                        <option value="">Choose your role</option>
                        <option value="super_admin" <?=($selectedLoginRole ?? '') === 'super_admin' ? 'selected' : ''?>>Super Administrator</option>
                        <option value="dojo_admin" <?=($selectedLoginRole ?? '') === 'dojo_admin' ? 'selected' : ''?>>Dojo Administrator</option>
                        <option value="instructor" <?=($selectedLoginRole ?? '') === 'instructor' ? 'selected' : ''?>>Instructor / Sensei</option>
                        <option value="student_parent" <?=($selectedLoginRole ?? '') === 'student_parent' ? 'selected' : ''?>>Student / Parent / Guardian</option>
                    </select>
                    <label for="loginPassword">Password</label>
                    <input class="form-control" id="loginPassword" name="password" type="password" autocomplete="current-password" required placeholder="Enter your password">
                    <button class="btn btn-primary w-100 mt-3">Sign in <span>→</span></button>
                </form>
                <div class="login-help">Need account help? Contact your dojo administrator.</div>
                <small class="copyright">© <?=date('Y')?> Danketsu Karatedo</small>
            </div>
        </section>
    </main>
</body>
</html>
