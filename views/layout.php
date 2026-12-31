<?php
$user = current_user();
$items = nav_items($user['role']);
$pages = ['dashboard', 'profile', 'students', 'users', 'instructors', 'classes', 'attendance', 'grading', 'payments', 'expenses', 'competitions', 'announcements', 'branches'];
$active = in_array($page, $pages, true) ? $page : 'dashboard';
$titles = [
    'dashboard' => ['Your dojo, at a glance', 'Here’s what’s happening across your training community.'],
    'profile' => ['My profile', 'Update your account details.'],
    'students' => ['Students', 'Manage student records and membership.'],
    'users' => ['User accounts', 'Create accounts and manage access.'],
    'instructors' => ['Instructors', 'Manage your teaching team.'],
    'classes' => ['Classes & schedule', 'Keep training organized.'],
    'attendance' => ['Attendance', 'Record and review training attendance.'],
    'grading' => ['Grading & belt progress', 'Track exams and promotions.'],
    'payments' => ['Payments', 'Membership income and payment records.'],
    'expenses' => ['Expenses', 'Track dojo operating costs.'],
    'competitions' => ['Competitions & events', 'Prepare for events and celebrate achievements.'],
    'announcements' => ['Announcements', 'Keep your dojo community informed.'],
    'branches' => ['Dojo branches', 'Manage your locations.'],
];
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title><?=e($titles[$active][0])?> · Danketsu</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Manrope:wght@500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.9/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-yEPZ7jP9S0QKiUQ0m3jjsO4ProIW7wvR9gXkI7JOGa2XVsw53Yke2bsdkBbjmmiX" crossorigin="anonymous">
    <link rel="stylesheet" href="assets/css/app.css">
    <link rel="stylesheet" href="assets/css/modules.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
</head>
<body>
    <aside class="sidebar" id="sidebar">
        <a class="brand" href="index.php"><span class="brand-mark small">道</span><span>DANKETSU<small>KARATEDO</small></span></a>
        <div class="side-label">WORKSPACE</div>
        <nav class="nav nav-pills flex-column">
            <?php foreach ($items as [$key, $label, $icon]): ?>
                <a class="nav-link <?=$active === $key ? 'active' : ''?>" href="index.php?page=<?=e($key)?>">
                    <span class="nav-icon"><?=e($icon)?></span><?=e($label)?><?php if ($key === 'announcements'): ?><i class="nav-dot"></i><?php endif; ?>
                </a>
            <?php endforeach; ?>
        </nav>
        <div class="side-bottom">
            <div class="help-card"><div class="help-icon">✦</div><b>Need a hand?</b><p>Contact your dojo administrator for account access and setup help.</p></div>
            <form class="logout-form" method="post" action="index.php?page=logout">
                <input type="hidden" name="csrf" value="<?=e(csrf_token())?>">
                <button class="nav-link" type="submit"><span class="nav-icon">⇥</span>Sign out</button>
            </form>
            <div class="sidebar-foot">DANKETSU KARATEDO <span>·</span> v1.0</div>
        </div>
    </aside>
    <div class="main-wrap">
        <header class="navbar bg-white topbar px-4">
            <button class="menu-toggle" id="menuToggle" aria-label="Toggle navigation">☰</button>
            <nav aria-label="breadcrumb" class="crumb">
                <ol class="breadcrumb mb-0">
                    <li class="breadcrumb-item">Dojo workspace</li>
                    <li class="breadcrumb-item active" aria-current="page"><?=e($titles[$active][0])?></li>
                </ol>
            </nav>
            <div class="top-actions">
                <span class="top-date"><?=date('D, M j')?></span>
                <button class="icon-button" title="Announcements" onclick="location.href='index.php?page=announcements'">♧</button>
                <div class="user-chip"><span class="avatar"><?=e(mb_strtoupper(mb_substr($user['name'], 0, 1)))?></span><span><b><?=e($user['name'])?></b><small><?=e(str_replace('_', ' ', ucfirst($user['role'])))?></small></span><span class="chevron">⌄</span></div>
            </div>
        </header>
        <main class="content">
            <div class="page-heading">
                <div><div class="eyebrow blue">DANKETSU KARATEDO</div><h1><?=e($titles[$active][0])?></h1><p><?=e($titles[$active][1])?></p></div>
                <?php if ($active === 'students' && ($user['role'] === 'super_admin' || ($user['role'] === 'dojo_admin' && !empty($user['branch_id'])))): ?><a class="btn btn-primary" href="index.php?page=students&new=1">＋ Add student</a><?php endif; ?>
            </div>
            <?php $flash = take_flash(); if ($flash): ?><div class="alert alert-<?=$flash[1] === 'error' ? 'danger' : 'success'?> alert-dismissible fade show" role="alert"><?=e($flash[0])?><button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div><?php endif; ?>
            <?=$viewContent?>
        </main>
        <footer class="main-footer"><span>© <?=date('Y')?> Danketsu Karatedo</span><span>DISCIPLINE <i>·</i> RESPECT <i>·</i> GROWTH</span></footer>
    </div>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.9/dist/js/bootstrap.bundle.min.js" integrity="sha384-WyOxWvTyr1QaMPfiPJSv76iReVthorl5uWlFtZPyK0IEB0hGzo9y5Bp9mYanr8Bu" crossorigin="anonymous"></script>
    <script src="assets/js/app.js"></script>
</body>
</html>
