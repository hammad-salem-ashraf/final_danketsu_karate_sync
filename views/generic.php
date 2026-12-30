<?php
$role = $user['role'];
$admin = in_array($role, ['super_admin', 'dojo_admin'], true);
$definitions = [
    'instructors' => [
        'table' => 'instructors', 'columns' => ['instructor_code', 'full_name', 'qualification', 'dan_grade', 'branch_id', 'status'],
        'fields' => [
            ['full_name', 'Full name', 'text', true], ['gender', 'Gender', 'select', false, ['Female', 'Male', 'Other']],
            ['phone', 'Phone', 'tel', false], ['email', 'Email', 'email', false], ['qualification', 'Qualification', 'text', false],
            ['dan_grade', 'Dan grade', 'text', false], ['experience_years', 'Years of experience', 'number', false],
            ['branch_id', 'Branch', 'branch', false],
        ],
    ],
    'classes' => [
        'table' => 'classes', 'columns' => ['name', 'level', 'training_day', 'start_time', 'end_time', 'location', 'instructor_id', 'branch_id', 'capacity', 'status'],
        'fields' => [
            ['name', 'Class name', 'text', true], ['level', 'Training level', 'select', true, ['Beginners', 'Intermediate', 'Advanced', 'Black Belt Training', 'Competition Training']],
            ['training_day', 'Training day', 'select', false, ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday']],
            ['start_time', 'Start time', 'time', false], ['end_time', 'End time', 'time', false], ['location', 'Location', 'text', false],
            ['instructor_id', 'Instructor', 'instructor', false], ['branch_id', 'Branch', 'branch', false], ['capacity', 'Class capacity', 'number', false],
        ],
    ],
    'competitions' => [
        'table' => 'competitions', 'columns' => ['name', 'location', 'event_date', 'category', 'status', 'branch_id'],
        'fields' => [
            ['name', 'Event name', 'text', true], ['location', 'Location', 'text', false], ['event_date', 'Event date', 'date', true],
            ['category', 'Category', 'select', false, ['Kata', 'Kumite', 'Team Kata', 'Team Kumite']],
            ['description', 'Details', 'text', false], ['branch_id', 'Branch', 'branch', false],
        ],
    ],
    'announcements' => [
        'table' => 'announcements', 'columns' => ['title', 'audience', 'publish_at', 'expires_at', 'status', 'branch_id'],
        'fields' => [
            ['title', 'Title', 'text', true], ['body', 'Message', 'textarea', true],
            ['audience', 'Audience', 'select', true, ['all', 'students', 'parents', 'instructors', 'admins']],
            ['publish_at', 'Publish at', 'datetime-local', false], ['expires_at', 'Expires at', 'datetime-local', false], ['branch_id', 'Branch', 'branch', false],
        ],
    ],
    'branches' => [
        'table' => 'dojo_branches', 'columns' => ['name', 'code', 'city', 'phone', 'email', 'status'],
        'fields' => [
            ['name', 'Branch name', 'text', true], ['code', 'Branch code', 'text', true], ['city', 'City', 'text', false],
            ['address', 'Address', 'text', false], ['phone', 'Phone', 'tel', false], ['email', 'Email', 'email', false],
        ],
    ],
];
$definition = $definitions[$page];
$canManage = ($role === 'super_admin' || ($role === 'dojo_admin' && !empty($user['branch_id']))) && ($page !== 'branches' || $role === 'super_admin');
$formError = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    if (!$canManage) {
        http_response_code(403);
        exit('You do not have permission to create records here.');
    }

    $action = (string)($_POST['action'] ?? 'create');
    if ($page === 'classes' && in_array($action, ['assign_student', 'remove_student'], true)) {
        $classId = filter_input(INPUT_POST, 'class_id', FILTER_VALIDATE_INT);
        $studentId = filter_input(INPUT_POST, 'student_id', FILTER_VALIDATE_INT);
        $classStatement = $pdo->prepare('SELECT branch_id FROM classes WHERE id=? AND status="active"' . ($role === 'dojo_admin' ? ' AND branch_id=?' : ''));
        $classParams = [$classId];
        if ($role === 'dojo_admin') {
            $classParams[] = $user['branch_id'] ?? 0;
        }
        $classStatement->execute($classParams);
        $classBranch = $classStatement->fetchColumn();
        $studentStatement = $pdo->prepare('SELECT branch_id FROM students WHERE id=? AND deleted_at IS NULL AND membership_status="active"');
        $studentStatement->execute([$studentId]);
        $studentBranch = $studentStatement->fetchColumn();
        $branchMismatch = $role === 'dojo_admin' && (!$user['branch_id'] || (int)$studentBranch !== (int)$user['branch_id']);
        if (!$classId || !$studentId || $classBranch === false || $studentBranch === false || $branchMismatch || ($classBranch && $studentBranch && (int)$classBranch !== (int)$studentBranch)) {
            $formError = 'Choose an active class and student from a compatible branch.';
        } else {
            try {
                if ($action === 'assign_student') {
                    $pdo->prepare('INSERT INTO class_students(class_id,student_id) VALUES(?,?)')->execute([$classId, $studentId]);
                    flash('Student enrolled in class.');
                } else {
                    $pdo->prepare('DELETE FROM class_students WHERE class_id=? AND student_id=?')->execute([$classId, $studentId]);
                    flash('Student removed from the class roster.');
                }
                header('Location: index.php?page=classes&roster=' . (int)$classId);
                exit;
            } catch (PDOException $exception) {
                error_log('Danketsu class roster change failed: ' . $exception->getMessage());
                $formError = $action === 'assign_student' ? 'Student is already enrolled or the roster could not be updated.' : 'The student could not be removed from this roster.';
            }
        }
    } elseif ($action !== 'create') {
        http_response_code(400);
        exit('Unknown module action.');
    }

    $values = [];
    foreach ($definition['fields'] as $fieldDefinition) {
        [$field, $label, $type, $required] = $fieldDefinition;
        $value = trim((string)($_POST[$field] ?? ''));
        if ($required && $value === '') {
            $formError = $label . ' is required.';
            break;
        }
        if ($value !== '' && $type === 'email' && !filter_var($value, FILTER_VALIDATE_EMAIL)) {
            $formError = 'Enter a valid email address.';
            break;
        }
        if ($value !== '' && $type === 'number' && (!ctype_digit($value) || (int)$value < 0)) {
            $formError = $label . ' must be a non-negative whole number.';
            break;
        }
        if ($value !== '' && in_array($type, ['date', 'datetime-local', 'time'], true)) {
            $format = $type === 'date' ? '!Y-m-d' : ($type === 'datetime-local' ? '!Y-m-d\TH:i' : '!H:i');
            $dateValue = DateTimeImmutable::createFromFormat($format, $value);
            $expectedFormat = ltrim($format, '!');
            if (!$dateValue || $dateValue->format($expectedFormat) !== $value) {
                $formError = 'Enter a valid ' . strtolower($label) . '.';
                break;
            }
        }
        if ($type === 'select' && $value !== '' && !in_array($value, $fieldDefinition[4] ?? [], true)) {
            $formError = 'Choose a valid ' . strtolower($label) . '.';
            break;
        }
        $values[$field] = $value === '' ? null : $value;
    }

    if ($formError === null) {
        if ($page === 'announcements') {
            $values['status'] = 'published';
            $values['created_by'] = $user['id'];
            $values['publish_at'] = $values['publish_at'] ? str_replace('T', ' ', $values['publish_at']) . ':00' : date('Y-m-d H:i:s');
            $values['expires_at'] = $values['expires_at'] ? str_replace('T', ' ', $values['expires_at']) . ':00' : null;
        } elseif ($page === 'competitions') {
            $values['status'] = 'upcoming';
        } elseif ($page === 'instructors') {
            $values['status'] = 'active';
            $values['joined_on'] = date('Y-m-d');
            $values['instructor_code'] = '';
            if ($role === 'dojo_admin') {
                $values['branch_id'] = $user['branch_id'] ?? null;
            }
        } elseif ($page === 'classes') {
            $values['status'] = 'active';
            $values['capacity'] = $values['capacity'] === null ? 30 : (int)$values['capacity'];
            if ($role === 'dojo_admin') {
                $values['branch_id'] = $user['branch_id'] ?? null;
            }
            if ($role === 'instructor') {
                $values['instructor_id'] = $user['instructor_id'];
            }
        } elseif ($page === 'branches') {
            $values['status'] = 'active';
        }
        if (in_array($page, ['competitions', 'announcements'], true) && $role === 'dojo_admin') {
            $values['branch_id'] = $user['branch_id'] ?? null;
        }

        if ($formError === null && !empty($values['branch_id'])) {
            $branchCheck = $pdo->prepare("SELECT 1 FROM dojo_branches WHERE id=? AND status='active'");
            $branchCheck->execute([$values['branch_id']]);
            if (!$branchCheck->fetchColumn()) {
                $formError = 'Choose an active dojo branch.';
            }
        }
        if ($formError === null && $page === 'classes' && !empty($values['instructor_id'])) {
            $instructorCheck = $pdo->prepare("SELECT branch_id FROM instructors WHERE id=? AND status='active'");
            $instructorCheck->execute([$values['instructor_id']]);
            $instructorBranch = $instructorCheck->fetchColumn();
            $classBranch = $values['branch_id'] ?? null;
            if ($instructorBranch === false || ($classBranch && $instructorBranch && (int)$classBranch !== (int)$instructorBranch)) {
                $formError = 'Choose an active instructor assigned to this branch.';
            }
        }

    }

    if ($formError === null) {
        $columns = array_keys($values);
        $sql = 'INSERT INTO `' . $definition['table'] . '` (`' . implode('`,`', $columns) . '`) VALUES (' . implode(',', array_fill(0, count($columns), '?')) . ')';
        try {
            if ($page === 'instructors') {
                $pdo->beginTransaction();
            }
            $pdo->prepare($sql)->execute(array_values($values));
            if ($page === 'instructors') {
                $instructorId = (int)$pdo->lastInsertId();
                $instructorCode = sprintf('DKI-%s-%04d', date('Y'), $instructorId);
                $pdo->prepare('UPDATE instructors SET instructor_code=? WHERE id=?')->execute([$instructorCode, $instructorId]);
                $pdo->commit();
            }
            flash(ucfirst(rtrim(str_replace('_', ' ', $page), 's')) . ' record created.');
            header('Location: index.php?page=' . rawurlencode($page));
            exit;
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Danketsu module insert failed for ' . $page . ': ' . $exception->getMessage());
            $formError = 'The record could not be saved. Check for duplicate values and try again.';
        }
    }
}

$branchSql = "SELECT id, name FROM dojo_branches WHERE status='active'";
$branchParams = [];
if ($role === 'dojo_admin') {
    $branchSql .= ' AND id=?';
    $branchParams[] = $user['branch_id'] ?? 0;
}
$branchSql .= ' ORDER BY name';
$branchStatement = $pdo->prepare($branchSql);
$branchStatement->execute($branchParams);
$branches = $branchStatement->fetchAll();
$instructorSql = "SELECT id, full_name FROM instructors WHERE status='active'";
$instructorParams = [];
if ($role === 'dojo_admin') {
    $instructorSql .= ' AND (branch_id=? OR branch_id IS NULL)';
    $instructorParams[] = $user['branch_id'] ?? 0;
}
$instructorSql .= ' ORDER BY full_name';
$instructorStatement = $pdo->prepare($instructorSql);
$instructorStatement->execute($instructorParams);
$instructors = $instructorStatement->fetchAll();
$columns = $definition['columns'];
$select = array_map(static fn(string $column): string => 'm.`' . $column . '`', $columns);
if ($page === 'classes') {
    array_unshift($select, 'm.id');
}
$from = '`' . $definition['table'] . '` m';
$where = [];
$params = [];

if ($page === 'instructors' && $role === 'dojo_admin') {
    $where[] = 'm.branch_id = ?';
    $params[] = $user['branch_id'] ?? 0;
}
if ($page === 'classes') {
    if ($role === 'instructor') {
        $where[] = 'm.instructor_id = ?';
        $params[] = $user['instructor_id'] ?? 0;
    } elseif ($role === 'student_parent') {
        $from .= ' JOIN class_students cs ON cs.class_id=m.id';
        $where[] = 'cs.student_id = ?';
        $params[] = $user['student_id'] ?? 0;
    } elseif ($role === 'dojo_admin') {
        $where[] = 'm.branch_id = ?';
        $params[] = $user['branch_id'] ?? 0;
    }
}
if ($page === 'competitions' && $role === 'student_parent') {
    $from .= ' JOIN competition_participants cp ON cp.competition_id=m.id';
    $where[] = 'cp.student_id = ?';
    $params[] = $user['student_id'] ?? 0;
} elseif ($page === 'competitions' && $role === 'dojo_admin') {
    $where[] = '(m.branch_id IS NULL OR m.branch_id=?)';
    $params[] = $user['branch_id'] ?? 0;
} elseif ($page === 'competitions' && $role === 'instructor') {
    $where[] = '(m.branch_id IS NULL OR m.branch_id=?)';
    $params[] = $user['branch_id'] ?? 0;
}
if ($page === 'announcements') {
    if ($role === 'student_parent') {
        $where[] = "(m.audience='all' OR m.audience IN ('students','parents'))";
    } else {
        $audience = $role === 'instructor' ? 'instructors' : 'admins';
        $where[] = "(m.audience='all' OR m.audience=?)";
        $params[] = $audience;
    }
    if ($role === 'dojo_admin') {
        $where[] = '(m.branch_id IS NULL OR m.branch_id=?)';
        $params[] = $user['branch_id'] ?? 0;
    } elseif ($role !== 'super_admin') {
        $where[] = '(m.branch_id IS NULL OR m.branch_id=?)';
        $params[] = $user['branch_id'] ?? 0;
    }
    $where[] = "m.status='published' AND m.publish_at<=NOW() AND (m.expires_at IS NULL OR m.expires_at>=NOW())";
}
if ($page === 'branches' && $role !== 'super_admin') {
    http_response_code(403);
    exit('You do not have permission to access branches.');
}
$sql = 'SELECT ' . implode(',', $select) . ' FROM ' . $from . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY m.id DESC LIMIT 100';
$statement = $pdo->prepare($sql);
$statement->execute($params);
$rows = $statement->fetchAll();
$rosterClass = null;
$roster = [];
$studentChoices = [];
if ($page === 'classes') {
    $rosterId = filter_input(INPUT_GET, 'roster', FILTER_VALIDATE_INT);
    foreach ($rows as $row) {
        if ($rosterId && (int)$row['id'] === (int)$rosterId) {
            $rosterClass = $row;
            break;
        }
    }
    if ($rosterClass) {
        $rosterQuery = $pdo->prepare('SELECT s.id,s.full_name,s.student_code,s.belt_rank FROM class_students cs JOIN students s ON s.id=cs.student_id WHERE cs.class_id=? AND s.deleted_at IS NULL ORDER BY s.full_name');
        $rosterQuery->execute([$rosterId]);
        $roster = $rosterQuery->fetchAll();
    }
    $studentQuery = "SELECT id,full_name,student_code,branch_id FROM students WHERE deleted_at IS NULL AND membership_status='active'";
    $studentParams = [];
    if ($role === 'dojo_admin') {
        $studentQuery .= ' AND branch_id=?';
        $studentParams[] = $user['branch_id'] ?? 0;
    }
    $studentQuery .= ' ORDER BY full_name';
    $studentStatement = $pdo->prepare($studentQuery);
    $studentStatement->execute($studentParams);
    $studentChoices = $studentStatement->fetchAll();
}
?>
<section class="card module-panel">
    <div class="module-toolbar">
        <div class="module-intro"><span class="stat-icon sky">◈</span><div><b><?=e(ucfirst(str_replace('_', ' ', $page)))?> records</b><small>Connected to your dojo database</small></div></div>
        <span class="result-count"><?=count($rows)?> records</span>
    </div>
    <?php if ($canManage): ?>
        <details class="add-form" <?=isset($_GET['new']) || $formError ? 'open' : ''?>>
            <summary class="btn btn-primary">＋ Add <?=e(rtrim(str_replace('_', ' ', $page), 's'))?></summary>
            <?php if ($formError): ?><div class="alert alert-danger"><?=e($formError)?></div><?php endif; ?>
            <form method="post" class="inline-form">
                <input type="hidden" name="csrf" value="<?=e(csrf_token())?>">
                <input type="hidden" name="action" value="create">
                <?php foreach ($definition['fields'] as $fieldDefinition): ?>
                    <?php [$field, $label, $type, $required] = $fieldDefinition; ?>
                    <label><?=e($label)?>
                        <?php if ($type === 'select' || $type === 'branch' || $type === 'instructor'): ?>
                            <select class="form-select" name="<?=e($field)?>" <?=$required ? 'required' : ''?>>
                                <option value="">Select…</option>
                                <?php foreach (($type === 'branch' ? $branches : ($type === 'instructor' ? $instructors : ($fieldDefinition[4] ?? []))) as $option): ?>
                                    <?php $optionValue = is_array($option) ? $option['id'] : $option; $optionLabel = is_array($option) ? ($option['name'] ?? $option['full_name']) : $option; ?>
                                    <option value="<?=e($optionValue)?>" <?=((string)($_POST[$field] ?? '') === (string)$optionValue) ? 'selected' : ''?>><?=e($optionLabel)?></option>
                                <?php endforeach; ?>
                            </select>
                        <?php elseif ($type === 'textarea'): ?>
                            <textarea class="form-control" name="<?=e($field)?>" rows="3" <?=$required ? 'required' : ''?>><?=e($_POST[$field] ?? '')?></textarea>
                        <?php else: ?>
                            <input class="form-control" name="<?=e($field)?>" type="<?=e($type)?>" value="<?=e($_POST[$field] ?? '')?>" <?=$required ? 'required' : ''?>>
                        <?php endif; ?>
                    </label>
                <?php endforeach; ?>
                <button class="btn btn-primary">Save record</button>
            </form>
        </details>
    <?php endif; ?>
    <?php if ($page === 'classes' && $admin): ?>
        <details class="add-form" <?=isset($_GET['roster']) || $formError ? 'open' : ''?>><summary class="btn btn-outline-secondary">Manage class roster</summary>
            <?php if ($formError): ?><div class="alert alert-danger"><?=e($formError)?></div><?php endif; ?>
            <form method="post" class="inline-form"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="assign_student">
                <label>Class<select class="form-select" name="class_id" required><?php foreach ($rows as $class): ?><option value="<?=e($class['id'])?>" <?=(int)($rosterClass['id'] ?? 0) === (int)$class['id'] ? 'selected' : ''?>><?=e($class['name'])?></option><?php endforeach; ?></select></label>
                <label>Student<select class="form-select" name="student_id" required><option value="">Select student</option><?php foreach ($studentChoices as $student): ?><option value="<?=e($student['id'])?>"><?=e($student['full_name'])?> · <?=e($student['student_code'])?></option><?php endforeach; ?></select></label>
                <button class="btn btn-primary">Enroll student</button>
            </form>
            <?php if ($rosterClass): ?><div class="table-responsive table-scroll"><table class="table table-hover align-middle mb-0"><thead><tr><th><?=e($rosterClass['name'])?> ROSTER</th><th>BELT</th><th>ACTION</th></tr></thead><tbody><?php foreach ($roster as $student): ?><tr><td><?=e($student['full_name'])?> <span class="mono"><?=e($student['student_code'])?></span></td><td><?=e($student['belt_rank'])?></td><td><form method="post"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="remove_student"><input type="hidden" name="class_id" value="<?=e($rosterClass['id'])?>"><input type="hidden" name="student_id" value="<?=e($student['id'])?>"><button class="btn btn-outline-secondary">Remove</button></form></td></tr><?php endforeach; ?><?php if (!$roster): ?><tr><td colspan="3" class="empty-row">No students are enrolled yet.</td></tr><?php endif; ?></tbody></table></div><?php endif; ?>
        </details>
    <?php endif; ?>
    <?php if (!$rows): ?>
        <div class="empty-state"><div class="empty-symbol">◈</div><h3>No <?=e(str_replace('_', ' ', $page))?> yet</h3><p>Records will appear here as your dojo starts using this module.</p></div>
    <?php else: ?>
        <div class="table-responsive table-scroll"><table class="table table-hover align-middle mb-0"><thead><tr><?php foreach ($columns as $column): ?><th><?=e(strtoupper(str_replace('_', ' ', $column)))?></th><?php endforeach; ?><?php if ($page === 'classes' && $admin): ?><th>ROSTER</th><?php endif; ?></tr></thead><tbody>
        <?php foreach ($rows as $row): ?><tr><?php foreach ($columns as $column): ?><td><?=e($row[$column] ?? '—')?></td><?php endforeach; ?><?php if ($page === 'classes' && $admin): ?><td><a class="text-link" href="index.php?page=classes&roster=<?=e($row['id'])?>">Manage students</a></td><?php endif; ?></tr><?php endforeach; ?>
        </tbody></table></div>
    <?php endif; ?>
</section>
