<?php
$role = $user['role'];
$canRecord = $role === 'super_admin' || ($role === 'dojo_admin' && !empty($user['branch_id'])) || $role === 'instructor';
$error = null;
$classesQuery = 'SELECT id,name,branch_id,instructor_id,start_time FROM classes WHERE status="active"';
$classParams = [];
if ($role === 'instructor') {
    $classesQuery .= ' AND instructor_id=?';
    $classParams[] = $user['instructor_id'] ?? 0;
} elseif ($role === 'dojo_admin') {
    $classesQuery .= ' AND branch_id=?';
    $classParams[] = $user['branch_id'] ?? 0;
}
$classesQuery .= ' ORDER BY name';
$classStatement = $pdo->prepare($classesQuery);
$classStatement->execute($classParams);
$classes = $classStatement->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    if (!$canRecord) {
        http_response_code(403);
        exit('You do not have permission to record attendance.');
    }
    $classId = filter_input(INPUT_POST, 'class_id', FILTER_VALIDATE_INT);
    $studentId = filter_input(INPUT_POST, 'student_id', FILTER_VALIDATE_INT);
    $date = trim((string)($_POST['session_date'] ?? ''));
    $status = (string)($_POST['status'] ?? '');
    $validDate = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    $class = null;
    foreach ($classes as $candidate) {
        if ((int)$candidate['id'] === (int)$classId) {
            $class = $candidate;
            break;
        }
    }
    if (!$classId || !$studentId || !$validDate || $validDate->format('Y-m-d') !== $date || !in_array($status, ['present', 'absent', 'late', 'excused'], true)) {
        $error = 'Choose a valid class, student, date, and attendance status.';
    } elseif (!$class) {
        http_response_code(403);
        exit('This class is outside your assigned access.');
    } else {
        $enrollment = $pdo->prepare('SELECT 1 FROM class_students WHERE class_id=? AND student_id=?');
        $enrollment->execute([$classId, $studentId]);
        if (!$enrollment->fetchColumn()) {
            $error = 'The selected student is not enrolled in this class.';
        } else {
            try {
                $pdo->beginTransaction();
                $sessionTime = $class['start_time'] ?: '00:00:00';
                $session = $pdo->prepare('INSERT INTO training_sessions(class_id,session_date,start_time,instructor_id) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)');
                $session->execute([$classId, $date, $sessionTime, $class['instructor_id']]);
                $save = $pdo->prepare('INSERT INTO attendance(student_id,class_id,session_date,status,comments,recorded_by) VALUES(?,?,?,?,?,?) ON DUPLICATE KEY UPDATE status=VALUES(status),comments=VALUES(comments),recorded_by=VALUES(recorded_by)');
                $save->execute([$studentId, $classId, $date, $status, trim((string)($_POST['comments'] ?? '')) ?: null, $user['id']]);
                $pdo->commit();
                flash('Attendance saved.');
                header('Location: index.php?page=attendance');
                exit;
            } catch (PDOException $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Danketsu attendance save failed: ' . $exception->getMessage());
                $error = 'Attendance could not be saved. Please try again.';
            }
        }
    }
}

$where = [];
$params = [];
if ($role === 'student_parent') {
    $where[] = 'a.student_id=?';
    $params[] = $user['student_id'] ?? 0;
} elseif ($role === 'instructor') {
    $where[] = 'c.instructor_id=?';
    $params[] = $user['instructor_id'] ?? 0;
} elseif ($role === 'dojo_admin') {
    $where[] = 'c.branch_id=?';
    $params[] = $user['branch_id'] ?? 0;
}
$query = 'SELECT a.session_date,a.status,a.comments,s.full_name,s.student_code,c.name class_name FROM attendance a JOIN students s ON s.id=a.student_id JOIN classes c ON c.id=a.class_id'
    . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY a.session_date DESC,a.id DESC LIMIT 100';
$statement = $pdo->prepare($query);
$statement->execute($params);
$records = $statement->fetchAll();
$studentsQuery = 'SELECT s.id,s.full_name,s.student_code FROM class_students cs JOIN students s ON s.id=cs.student_id JOIN classes c ON c.id=cs.class_id WHERE s.deleted_at IS NULL';
if ($role === 'instructor') {
    $studentsQuery .= ' AND c.instructor_id=' . (int)($user['instructor_id'] ?? 0);
} elseif ($role === 'dojo_admin') {
    $studentsQuery .= ' AND c.branch_id=' . (int)($user['branch_id'] ?? 0);
}
$studentsQuery .= ' GROUP BY s.id ORDER BY s.full_name';
$students = $pdo->query($studentsQuery)->fetchAll();
?>
<section class="card module-panel">
    <div class="module-toolbar"><div class="module-intro"><span class="stat-icon sky">✓</span><div><b>Training attendance</b><small>One record per student, class, and date</small></div></div><span class="result-count"><?=count($records)?> records</span></div>
    <?php if ($canRecord): ?>
        <details class="add-form" <?=isset($_GET['new']) || $error ? 'open' : ''?>>
            <summary class="btn btn-primary">＋ Record attendance</summary>
            <?php if ($error): ?><div class="alert alert-danger"><?=e($error)?></div><?php endif; ?>
            <form method="post" class="inline-form">
                <input type="hidden" name="csrf" value="<?=e(csrf_token())?>">
                <label>Class<select class="form-select" name="class_id" required><option value="">Select class</option><?php foreach ($classes as $class): ?><option value="<?=e($class['id'])?>"><?=e($class['name'])?></option><?php endforeach; ?></select></label>
                <label>Student<select class="form-select" name="student_id" required><option value="">Select student</option><?php foreach ($students as $student): ?><option value="<?=e($student['id'])?>"><?=e($student['full_name'])?> · <?=e($student['student_code'])?></option><?php endforeach; ?></select></label>
                <label>Training date<input class="form-control" type="date" name="session_date" value="<?=e(date('Y-m-d'))?>" required></label>
                <label>Status<select class="form-select" name="status" required><option value="present">Present</option><option value="absent">Absent</option><option value="late">Late</option><option value="excused">Excused</option></select></label>
                <label>Comment<input class="form-control" name="comments" maxlength="500"></label>
                <button class="btn btn-primary">Save attendance</button>
            </form>
        </details>
    <?php endif; ?>
    <?php if ($records): ?>
        <div class="table-responsive table-scroll"><table class="table table-hover align-middle mb-0"><thead><tr><th>DATE</th><th>STUDENT</th><th>CLASS</th><th>STATUS</th><th>COMMENT</th></tr></thead><tbody>
        <?php foreach ($records as $record): ?><tr><td><?=e(date('M j, Y', strtotime($record['session_date'])))?></td><td><?=e($record['full_name'])?> <span class="mono"><?=e($record['student_code'])?></span></td><td><?=e($record['class_name'])?></td><td><span class="badge rounded-pill <?=e(status_badge_class($record['status']))?>"><?=e(ucfirst($record['status']))?></span></td><td><?=e($record['comments'] ?: '—')?></td></tr><?php endforeach; ?>
        </tbody></table></div>
    <?php else: ?><div class="empty-state"><div class="empty-symbol">✓</div><h3>No attendance records</h3><p>Record a class session to start tracking attendance.</p></div><?php endif; ?>
</section>
