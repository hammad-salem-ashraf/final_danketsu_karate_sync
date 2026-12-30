<?php
$role = $user['role'];
$admin = $role === 'super_admin' || ($role === 'dojo_admin' && !empty($user['branch_id']));
$canRecord = $admin || $role === 'instructor';
$error = null;
$belts = $pdo->query('SELECT name FROM belt_ranks WHERE active=1 ORDER BY rank_order')->fetchAll(PDO::FETCH_COLUMN);
$beltOrder = array_flip($belts);
$studentsSql = 'SELECT DISTINCT s.id,s.full_name,s.student_code,s.belt_rank,s.branch_id FROM students s WHERE s.deleted_at IS NULL';
$studentsParams = [];
if ($role === 'instructor') {
    $studentsSql .= ' AND EXISTS(SELECT 1 FROM class_students cs JOIN classes c ON c.id=cs.class_id WHERE cs.student_id=s.id AND c.instructor_id=?)';
    $studentsParams[] = $user['instructor_id'] ?? 0;
} elseif ($role === 'dojo_admin') {
    $studentsSql .= ' AND s.branch_id=?';
    $studentsParams[] = $user['branch_id'] ?? 0;
}
$studentsSql .= ' ORDER BY s.full_name';
$studentStatement = $pdo->prepare($studentsSql);
$studentStatement->execute($studentsParams);
$students = $studentStatement->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'create_exam') {
        if (!$admin) {
            http_response_code(403);
            exit('Only administrators may schedule examinations.');
        }
        $name = trim((string)($_POST['name'] ?? ''));
        $examDate = trim((string)($_POST['exam_date'] ?? ''));
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $examDate);
        if ($name === '' || !$date || $date->format('Y-m-d') !== $examDate) {
            $error = 'Enter an examination name and valid date.';
        } else {
            $insert = $pdo->prepare('INSERT INTO grading_examinations(name,exam_date,location,created_by) VALUES(?,?,?,?)');
            $insert->execute([$name, $examDate, trim((string)($_POST['location'] ?? '')) ?: null, $user['id']]);
            flash('Grading examination scheduled.');
            header('Location: index.php?page=grading');
            exit;
        }
    } elseif ($action === 'add_result') {
        if (!$canRecord) {
            http_response_code(403);
            exit('You do not have permission to record grading results.');
        }
        $examId = filter_input(INPUT_POST, 'examination_id', FILTER_VALIDATE_INT);
        $studentId = filter_input(INPUT_POST, 'student_id', FILTER_VALIDATE_INT);
        $examBelt = trim((string)($_POST['exam_belt'] ?? ''));
        $result = (string)($_POST['result'] ?? 'pending');
        $student = null;
        foreach ($students as $candidate) {
            if ((int)$candidate['id'] === (int)$studentId) {
                $student = $candidate;
                break;
            }
        }
        if (!$examId || !$student || !in_array($examBelt, $belts, true) || !in_array($result, ['pending', 'passed', 'failed'], true)) {
            $error = 'Choose a valid examination, assigned student, belt, and result.';
        } elseif (isset($beltOrder[$student['belt_rank']], $beltOrder[$examBelt]) && $beltOrder[$examBelt] <= $beltOrder[$student['belt_rank']]) {
            $error = 'The examination belt must be higher than the student’s current rank.';
        } else {
            try {
                $insert = $pdo->prepare('INSERT INTO grading_results(examination_id,student_id,previous_belt,exam_belt,result,comments) VALUES(?,?,?,?,?,?)');
                $insert->execute([$examId, $studentId, $student['belt_rank'], $examBelt, $result, trim((string)($_POST['comments'] ?? '')) ?: null]);
                flash('Grading result recorded.');
                header('Location: index.php?page=grading');
                exit;
            } catch (PDOException $exception) {
                error_log('Danketsu grading result save failed: ' . $exception->getMessage());
                $error = 'This result could not be saved. Check that the student is not already registered for the examination.';
            }
        }
    } elseif ($action === 'approve') {
        if (!$admin) {
            http_response_code(403);
            exit('Only administrators may approve belt promotions.');
        }
        $resultId = filter_input(INPUT_POST, 'result_id', FILTER_VALIDATE_INT);
        if (!$resultId) {
            $error = 'Select a valid grading result.';
        } else {
            try {
                $pdo->beginTransaction();
                $resultQuery = $pdo->prepare('SELECT gr.*,s.full_name,s.belt_rank current_belt,s.branch_id FROM grading_results gr JOIN students s ON s.id=gr.student_id WHERE gr.id=? FOR UPDATE');
                $resultQuery->execute([$resultId]);
                $grade = $resultQuery->fetch();
                if (!$grade) {
                    throw new DomainException('The grading result was not found.');
                }
                $branchAllowed = $role === 'super_admin' || ($user['branch_id'] && (int)$grade['branch_id'] === (int)$user['branch_id']);
                if ($grade['result'] !== 'passed' || $grade['approved_at'] !== null || !$branchAllowed || $grade['previous_belt'] !== $grade['current_belt']) {
                    throw new DomainException('This grading result is not eligible for approval.');
                }
                $pdo->prepare('UPDATE students SET belt_rank=? WHERE id=?')->execute([$grade['exam_belt'], $grade['student_id']]);
                $pdo->prepare('INSERT INTO belt_history(student_id,previous_belt,new_belt,approved_by,awarded_at,notes) VALUES(?,?,?,?,CURDATE(),?)')
                    ->execute([$grade['student_id'], $grade['current_belt'], $grade['exam_belt'], $user['id'], 'Approved from grading examination']);
                $pdo->prepare('UPDATE grading_results SET approved_by=?,approved_at=NOW() WHERE id=?')->execute([$user['id'], $resultId]);
                $audit = $pdo->prepare('INSERT INTO audit_logs(user_id,action,entity_type,entity_id,details,ip_address) VALUES(?,?,?,?,?,?)');
                $audit->execute([$user['id'], 'belt_promotion_approved', 'grading_result', $resultId, json_encode(['student_id' => $grade['student_id'], 'from' => $grade['current_belt'], 'to' => $grade['exam_belt']], JSON_THROW_ON_ERROR), $_SERVER['REMOTE_ADDR'] ?? null]);
                $pdo->commit();
                flash('Belt promotion approved and history updated.');
                header('Location: index.php?page=grading');
                exit;
            } catch (DomainException $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $error = $exception->getMessage();
            } catch (PDOException $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Danketsu belt promotion failed: ' . $exception->getMessage());
                $error = 'The belt promotion could not be approved.';
            }
        }
    } else {
        http_response_code(400);
        exit('Unknown grading action.');
    }
}

$exams = $pdo->query('SELECT id,name,exam_date,status FROM grading_examinations ORDER BY exam_date DESC')->fetchAll();
$where = [];
$params = [];
if ($role === 'instructor') {
    $where[] = 'EXISTS(SELECT 1 FROM class_students cs JOIN classes c ON c.id=cs.class_id WHERE cs.student_id=s.id AND c.instructor_id=?)';
    $params[] = $user['instructor_id'] ?? 0;
} elseif ($role === 'dojo_admin') {
    $where[] = 's.branch_id=?';
    $params[] = $user['branch_id'] ?? 0;
} elseif ($role === 'student_parent') {
    $where[] = 's.id=?';
    $params[] = $user['student_id'] ?? 0;
}
$listSql = 'SELECT gr.id result_id,ge.name exam_name,ge.exam_date,s.full_name,s.student_code,gr.previous_belt,gr.exam_belt,gr.result,gr.comments,gr.approved_at FROM grading_results gr JOIN grading_examinations ge ON ge.id=gr.examination_id JOIN students s ON s.id=gr.student_id'
    . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY ge.exam_date DESC,gr.id DESC LIMIT 100';
$listStatement = $pdo->prepare($listSql);
$listStatement->execute($params);
$results = $listStatement->fetchAll();
?>
<section class="card module-panel">
    <div class="module-toolbar"><div class="module-intro"><span class="stat-icon purple">⬡</span><div><b>Grading & belt progress</b><small>Examinations, results, and approved belt history</small></div></div><span class="result-count"><?=count($results)?> results</span></div>
    <?php if ($error): ?><div class="alert alert-danger"><?=e($error)?></div><?php endif; ?>
    <?php if ($admin): ?>
        <details class="add-form" <?=isset($_GET['new']) && $_GET['new'] === 'exam' ? 'open' : ''?>><summary class="btn btn-outline-secondary">＋ Schedule examination</summary>
            <form method="post" class="inline-form"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="create_exam">
                <label>Examination name<input class="form-control" name="name" required maxlength="150"></label><label>Date<input class="form-control" type="date" name="exam_date" required></label><label>Location<input class="form-control" name="location" maxlength="150"></label><button class="btn btn-primary">Schedule</button>
            </form>
        </details>
    <?php endif; ?>
    <?php if ($canRecord && $exams && $students && $belts): ?>
        <details class="add-form" <?=isset($_GET['new']) && $_GET['new'] === 'result' ? 'open' : ''?>><summary class="btn btn-primary">＋ Record grading result</summary>
            <form method="post" class="inline-form"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="add_result">
                <label>Examination<select class="form-select" name="examination_id" required><option value="">Select exam</option><?php foreach ($exams as $exam): ?><option value="<?=e($exam['id'])?>"><?=e($exam['name'])?> · <?=e($exam['exam_date'])?></option><?php endforeach; ?></select></label>
                <label>Student<select class="form-select" name="student_id" required><option value="">Select student</option><?php foreach ($students as $student): ?><option value="<?=e($student['id'])?>"><?=e($student['full_name'])?> · <?=e($student['student_code'])?></option><?php endforeach; ?></select></label>
                <label>Exam belt<select class="form-select" name="exam_belt" required><?php foreach ($belts as $belt): ?><option><?=e($belt)?></option><?php endforeach; ?></select></label>
                <label>Result<select class="form-select" name="result"><option value="pending">Pending</option><option value="passed">Passed</option><option value="failed">Failed</option></select></label>
                <label>Comments<input class="form-control" name="comments" maxlength="1000"></label><button class="btn btn-primary">Save result</button>
            </form>
        </details>
    <?php endif; ?>
    <?php if ($results): ?>
        <div class="table-responsive table-scroll"><table class="table table-hover align-middle mb-0"><thead><tr><th>EXAMINATION</th><th>STUDENT</th><th>PREVIOUS BELT</th><th>EXAM BELT</th><th>RESULT</th><th>PROMOTION</th></tr></thead><tbody>
        <?php foreach ($results as $result): ?><tr><td><?=e($result['exam_name'])?><small class="table-sub"><?=e(date('M j, Y', strtotime($result['exam_date'])))?></small></td><td><?=e($result['full_name'])?> <span class="mono"><?=e($result['student_code'])?></span></td><td><?=e($result['previous_belt'] ?: '—')?></td><td><?=e($result['exam_belt'] ?: '—')?></td><td><?=e(ucfirst($result['result']))?></td><td>
            <?php if ($admin && $result['result'] === 'passed' && !$result['approved_at']): ?><form method="post"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="approve"><input type="hidden" name="result_id" value="<?=e($result['result_id'])?>"><button class="btn btn-outline-secondary">Approve promotion</button></form>
            <?php else: ?><?=e($result['approved_at'] ? 'Approved' : '—')?><?php endif; ?>
        </td></tr><?php endforeach; ?>
        </tbody></table></div>
    <?php else: ?><div class="empty-state"><div class="empty-symbol">⬡</div><h3>No grading results</h3><p>Schedule an examination and record student results to see belt progress here.</p></div><?php endif; ?>
</section>
