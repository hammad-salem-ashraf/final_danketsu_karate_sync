<?php
$role = $user['role'];
$isAdmin = in_array($role, ['super_admin', 'dojo_admin'], true);
$studentWhere = ['s.deleted_at IS NULL'];
$studentParams = [];
if ($role === 'dojo_admin') {
    $studentWhere[] = 's.branch_id=?';
    $studentParams[] = $user['branch_id'] ?? 0;
} elseif ($role === 'instructor') {
    $studentWhere[] = 'EXISTS(SELECT 1 FROM class_students cs JOIN classes c ON c.id=cs.class_id WHERE cs.student_id=s.id AND c.instructor_id=?)';
    $studentParams[] = $user['instructor_id'] ?? 0;
} elseif ($role === 'student_parent') {
    $studentWhere[] = 's.id=?';
    $studentParams[] = $user['student_id'] ?? 0;
}
$studentFilter = implode(' AND ', $studentWhere);
$count = static function (string $sql, array $params = []) use ($pdo): int {
    $statement = $pdo->prepare($sql);
    $statement->execute($params);
    return (int)$statement->fetchColumn();
};
$students = $count('SELECT COUNT(*) FROM students s WHERE ' . $studentFilter, $studentParams);
$active = $count("SELECT COUNT(*) FROM students s WHERE $studentFilter AND s.membership_status='active'", $studentParams);
$instructorParams = $role === 'dojo_admin' ? [$user['branch_id'] ?? 0] : [];
$instructorBranch = $role === 'dojo_admin' ? ' AND i.branch_id=?' : '';
$instructors = $isAdmin ? $count("SELECT COUNT(*) FROM instructors i WHERE i.status='active'$instructorBranch", $instructorParams) : 0;
$branches = $role === 'super_admin' ? $count("SELECT COUNT(*) FROM dojo_branches WHERE status='active'") : 0;

$classScope = [];
$classParams = [];
if ($role === 'instructor') {
    $classScope[] = 'c.instructor_id=?';
    $classParams[] = $user['instructor_id'] ?? 0;
} elseif ($role === 'dojo_admin') {
    $classScope[] = 'c.branch_id=?';
    $classParams[] = $user['branch_id'] ?? 0;
} elseif ($role === 'student_parent') {
    $classScope[] = 'EXISTS(SELECT 1 FROM class_students cs WHERE cs.class_id=c.id AND cs.student_id=?)';
    $classParams[] = $user['student_id'] ?? 0;
}
$classFilter = $classScope ? ' AND ' . implode(' AND ', $classScope) : '';
$sessions = $count('SELECT COUNT(*) FROM training_sessions ts JOIN classes c ON c.id=ts.class_id WHERE ts.session_date=CURDATE()' . $classFilter, $classParams);
$attendance = $count("SELECT COUNT(*) FROM attendance a JOIN classes c ON c.id=a.class_id WHERE a.session_date=CURDATE() AND a.status='present'" . $classFilter, $classParams);

$revenue = 0.0;
$expenses = 0.0;
$outstanding = 0.0;
if ($isAdmin) {
    $financialBranchFilter = $role === 'dojo_admin';
    $revenueSql = "SELECT COALESCE(SUM(p.amount),0) FROM payments p JOIN students s ON s.id=p.student_id WHERE p.status IN ('paid','partial','overdue') AND YEAR(p.payment_date)=YEAR(CURDATE()) AND MONTH(p.payment_date)=MONTH(CURDATE())";
    $outstandingSql = "SELECT COALESCE(SUM(GREATEST(p.amount_due-p.amount,0)),0) FROM payments p JOIN students s ON s.id=p.student_id WHERE p.status IN ('partial','unpaid','overdue')";
    $expenseSql = "SELECT COALESCE(SUM(e.amount),0) FROM expenses e WHERE e.expense_date>=DATE_FORMAT(CURDATE(),'%Y-%m-01') AND e.expense_date<DATE_FORMAT(DATE_ADD(CURDATE(),INTERVAL 1 MONTH),'%Y-%m-01')";
    if ($financialBranchFilter) {
        $revenueSql .= ' AND s.branch_id=?';
        $outstandingSql .= ' AND s.branch_id=?';
        $expenseSql .= ' AND e.branch_id=?';
        $revenueStatement = $pdo->prepare($revenueSql);
        $revenueStatement->execute([$user['branch_id'] ?? 0]);
        $revenue = (float)$revenueStatement->fetchColumn();
        $outstandingStatement = $pdo->prepare($outstandingSql);
        $outstandingStatement->execute([$user['branch_id'] ?? 0]);
        $outstanding = (float)$outstandingStatement->fetchColumn();
        $expenseStatement = $pdo->prepare($expenseSql);
        $expenseStatement->execute([$user['branch_id'] ?? 0]);
        $expenses = (float)$expenseStatement->fetchColumn();
    } else {
        $revenue = (float)$pdo->query($revenueSql)->fetchColumn();
        $outstanding = (float)$pdo->query($outstandingSql)->fetchColumn();
        $expenses = (float)$pdo->query($expenseSql)->fetchColumn();
    }
}

$recent = [];
$belts = [];
$months = array_fill(1, 12, 0);
if ($isAdmin) {
    $recentStatement = $pdo->prepare("SELECT s.student_code,s.full_name,s.belt_rank,s.membership_status,s.created_at FROM students s WHERE $studentFilter ORDER BY s.created_at DESC LIMIT 5");
    $recentStatement->execute($studentParams);
    $recent = $recentStatement->fetchAll();
    $chartStatement = $pdo->prepare("SELECT MONTH(s.created_at) m,COUNT(*) total FROM students s WHERE YEAR(s.created_at)=YEAR(CURDATE()) AND $studentFilter GROUP BY MONTH(s.created_at)");
    $chartStatement->execute($studentParams);
    foreach ($chartStatement->fetchAll() as $chartRow) {
        $months[(int)$chartRow['m']] = (int)$chartRow['total'];
    }
    $beltStatement = $pdo->prepare("SELECT s.belt_rank,COUNT(*) total FROM students s LEFT JOIN belt_ranks br ON br.name=s.belt_rank WHERE $studentFilter GROUP BY s.belt_rank,br.rank_order ORDER BY COALESCE(br.rank_order,999) LIMIT 5");
    $beltStatement->execute($studentParams);
    $belts = $beltStatement->fetchAll();
}
$personalBelt = '—';
if ($role === 'student_parent' && !empty($user['student_id'])) {
    $beltStatement = $pdo->prepare('SELECT belt_rank FROM students WHERE id=? AND deleted_at IS NULL');
    $beltStatement->execute([$user['student_id']]);
    $personalBelt = (string)($beltStatement->fetchColumn() ?: '—');
}
?>
<section class="welcome-banner">
    <div class="welcome-copy"><span class="eyebrow">YOUR DOJO, IN SYNC</span><h2>Oss, <?=e(explode(' ', $user['name'])[0])?> <span>✦</span></h2><p>Small steps on the mat build something strong.<br>Here’s what’s happening in your dojo today.</p><a class="banner-link" href="index.php?page=classes">View training schedule <span>→</span></a></div>
    <div class="banner-art"><div class="sun-disc"></div><div class="mountain mountain-back"></div><div class="mountain mountain-front"></div><div class="banner-line"></div></div><span class="banner-kanji">鍛</span>
</section>
<div class="section-head"><div><h2>Today at the dojo</h2><p>A quick snapshot of your community</p></div><span class="live-pill"><i></i> LIVE OVERVIEW</span></div>
<section class="stats-grid">
    <article class="stat-card"><div class="stat-top"><span class="stat-label">TOTAL STUDENTS</span><span class="stat-icon sky">♙</span></div><strong><?=number_format($students)?></strong><div class="stat-note"><span class="positive">● <?=number_format($active)?> active</span><span>registered members</span></div><div class="stat-bar"><i style="width:74%"></i></div></article>
    <article class="stat-card"><div class="stat-top"><span class="stat-label">INSTRUCTORS</span><span class="stat-icon purple">◉</span></div><strong><?=number_format($instructors)?></strong><div class="stat-note"><span>Teaching team</span><span>across the dojo</span></div><div class="stat-bar purple-bar"><i style="width:56%"></i></div></article>
    <article class="stat-card"><div class="stat-top"><span class="stat-label">SESSIONS TODAY</span><span class="stat-icon mint">◷</span></div><strong><?=number_format($sessions)?></strong><div class="stat-note"><span class="positive">● <?=number_format($attendance)?> present</span><span>students on the mat</span></div><div class="stat-bar mint-bar"><i style="width:65%"></i></div></article>
    <article class="stat-card"><div class="stat-top"><span class="stat-label"><?=$isAdmin ? 'MONTHLY REVENUE' : 'YOUR BELT RANK'?></span><span class="stat-icon gold"><?=$isAdmin ? '＄' : '⬡'?></span></div><strong><?=$isAdmin ? 'RWF ' . number_format($revenue) : e($personalBelt)?></strong><div class="stat-note"><span><?=$isAdmin ? 'Expenses RWF ' . number_format($expenses) : 'Ask your instructor'?></span><span><?=$isAdmin ? 'Outstanding RWF ' . number_format($outstanding) : 'for your current rank'?></span></div><div class="stat-bar gold-bar"><i style="width:48%"></i></div></article>
</section>
<?php if ($isAdmin): ?>
    <section class="dashboard-grid">
        <article class="card chart-panel"><div class="panel-heading"><div><h3>Student community</h3><p>Registration activity through the year</p></div><span class="select-like"><?=date('Y')?></span></div><div class="chart-wrap"><canvas id="studentChart" aria-label="Monthly student registrations"></canvas></div></article>
        <article class="card belt-panel"><div class="panel-heading"><div><h3>Belt journey</h3><p>Students by current rank</p></div><a href="index.php?page=grading" class="text-link">View progress →</a></div>
            <?php if (!$belts): ?><div class="empty-mini"><span>⬡</span><b>Your belt journey starts here</b><p>Student belt ranks will appear as you add members.</p></div>
            <?php else: foreach ($belts as $belt): ?><div class="belt-row"><span class="belt-swatch"></span><span><?=e($belt['belt_rank'] ?: 'Unranked')?></span><b><?=number_format((int)$belt['total'])?></b></div><?php endforeach; endif; ?>
        </article>
    </section>
    <section class="card recent-panel"><div class="panel-heading"><div><h3>Recently joined</h3><p>New members in your community</p></div><a href="index.php?page=students" class="text-link">All students →</a></div>
        <div class="table-responsive table-scroll"><table class="table table-hover align-middle mb-0"><thead><tr><th>STUDENT</th><th>STUDENT ID</th><th>BELT RANK</th><th>JOINED</th><th>STATUS</th></tr></thead><tbody>
        <?php foreach ($recent as $student): ?><tr><td><span class="table-person"><span class="avatar pale"><?=e(mb_strtoupper(mb_substr($student['full_name'], 0, 1)))?></span><b><?=e($student['full_name'])?></b></span></td><td class="mono"><?=e($student['student_code'])?></td><td><span class="badge bg-light text-secondary border"><?=e($student['belt_rank'] ?: 'White Belt')?></span></td><td><?=e(date('M j, Y', strtotime($student['created_at'])))?></td><td><span class="badge rounded-pill <?=e(status_badge_class($student['membership_status']))?>"><?=e(ucfirst($student['membership_status']))?></span></td></tr><?php endforeach; ?>
        <?php if (!$recent): ?><tr><td colspan="5" class="empty-row">No students yet. Add your first member to get started.</td></tr><?php endif; ?>
        </tbody></table></div>
    </section>
    <script>window.studentRegistrations=<?=json_encode(array_values($months), JSON_THROW_ON_ERROR)?>;</script>
<?php else: ?>
    <section class="card quick-panel"><div class="panel-heading"><div><h3>Your training space</h3><p>Pick up where your practice left off.</p></div></div><div class="quick-links">
        <a href="index.php?page=classes"><span>▦</span><b>Training schedule</b><small>See upcoming dojo sessions</small><i>→</i></a>
        <a href="index.php?page=attendance"><span>✓</span><b>Attendance history</b><small>Track your time on the mat</small><i>→</i></a>
        <a href="index.php?page=grading"><span>⬡</span><b>Belt progression</b><small>Follow your karate journey</small><i>→</i></a>
    </div></section>
<?php endif; ?>
