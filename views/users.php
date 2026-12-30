<?php
$role = $user['role'];
$canManage = $role === 'super_admin' || ($role === 'dojo_admin' && !empty($user['branch_id']));
$error = null;
$tempPassword = static function (): string {
    return 'DKK7-' . rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
};
$branchesQuery = "SELECT id,name FROM dojo_branches WHERE status='active'";
$scopeParams = [];
if ($role === 'dojo_admin') {
    $branchesQuery .= ' AND id=?';
    $scopeParams[] = $user['branch_id'] ?? 0;
}
$branchesQuery .= ' ORDER BY name';
$branchStatement = $pdo->prepare($branchesQuery);
$branchStatement->execute($scopeParams);
$branches = $branchStatement->fetchAll();
$peopleQuery = "SELECT id,full_name,branch_id FROM instructors WHERE status='active'";
$studentQuery = "SELECT id,student_code,full_name,branch_id FROM students WHERE deleted_at IS NULL";
if ($role === 'dojo_admin') {
    $peopleQuery .= ' AND (branch_id=? OR branch_id IS NULL)';
    $scopeParams = [$user['branch_id'] ?? 0];
    $studentQuery .= ' AND branch_id=?';
}
$peopleQuery .= ' ORDER BY full_name';
$studentQuery .= ' ORDER BY full_name';
$peopleStatement = $pdo->prepare($peopleQuery);
$peopleStatement->execute($scopeParams);
$instructors = $peopleStatement->fetchAll();
$studentStatement = $pdo->prepare($studentQuery);
$studentStatement->execute($role === 'dojo_admin' ? [$user['branch_id'] ?? 0] : []);
$students = $studentStatement->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    if (!$canManage) {
        http_response_code(403);
        exit('You do not have permission to manage user accounts.');
    }
    $action = (string)($_POST['action'] ?? '');
    $targetId = filter_input(INPUT_POST, 'user_id', FILTER_VALIDATE_INT);
    if ($action === 'create') {
        $name = trim((string)($_POST['name'] ?? ''));
        $username = strtolower(trim((string)($_POST['username'] ?? '')));
        $email = trim((string)($_POST['email'] ?? ''));
        $newRole = (string)($_POST['role'] ?? '');
        $allowedRoles = $role === 'super_admin' ? ['super_admin', 'dojo_admin', 'instructor', 'student_parent'] : ['dojo_admin', 'instructor', 'student_parent'];
        $roleStatement = $pdo->prepare('SELECT id FROM roles WHERE code=?');
        $roleStatement->execute([$newRole]);
        $roleId = $roleStatement->fetchColumn();
        $branchId = $role === 'dojo_admin' && $user['branch_id'] ? (int)$user['branch_id'] : filter_input(INPUT_POST, 'branch_id', FILTER_VALIDATE_INT);
        $studentId = filter_input(INPUT_POST, 'student_id', FILTER_VALIDATE_INT);
        $instructorId = filter_input(INPUT_POST, 'instructor_id', FILTER_VALIDATE_INT);
        $studentAccount = null;
        $instructorAccount = null;
        if ($newRole === 'student_parent' && $studentId) {
            $lookup = $pdo->prepare('SELECT branch_id FROM students WHERE id=? AND deleted_at IS NULL');
            $lookup->execute([$studentId]);
            $studentAccount = $lookup->fetchColumn();
        } elseif ($newRole === 'instructor' && $instructorId) {
            $lookup = $pdo->prepare("SELECT branch_id FROM instructors WHERE id=? AND status='active'");
            $lookup->execute([$instructorId]);
            $instructorAccount = $lookup->fetchColumn();
        }
        if ($newRole === 'student_parent' && !$branchId && $studentAccount !== false) {
            $branchId = $studentAccount === null ? null : (int)$studentAccount;
        } elseif ($newRole === 'instructor' && !$branchId && $instructorAccount !== false) {
            $branchId = $instructorAccount === null ? null : (int)$instructorAccount;
        }
        $associationValid = ($newRole !== 'student_parent' || ($studentId && $studentAccount !== false))
            && ($newRole !== 'instructor' || ($instructorId && $instructorAccount !== false));
        $branchValid = $role === 'super_admin' || ($user['branch_id'] && (int)$branchId === (int)$user['branch_id']);
        if ($newRole === 'student_parent' && $branchId && $studentAccount !== false && $studentAccount !== null && (int)$branchId !== (int)$studentAccount) {
            $associationValid = false;
        } elseif ($newRole === 'instructor' && $branchId && $instructorAccount !== false && $instructorAccount !== null && (int)$branchId !== (int)$instructorAccount) {
            $associationValid = false;
        }
        if ($branchId) {
            $branchCheck = $pdo->prepare("SELECT 1 FROM dojo_branches WHERE id=? AND status='active'");
            $branchCheck->execute([$branchId]);
            $branchValid = $branchValid && (bool)$branchCheck->fetchColumn();
        }
        if ($newRole === 'student_parent' && $role === 'dojo_admin') {
            $associationValid = $associationValid && (int)$studentAccount === (int)$user['branch_id'];
        }
        if ($newRole === 'instructor' && $role === 'dojo_admin') {
            $associationValid = $associationValid && (!$instructorAccount || (int)$instructorAccount === (int)$user['branch_id']);
        }
        if ($name === '' || !preg_match('/\A[a-z0-9._-]{3,20}\z/', $username) || !filter_var($email, FILTER_VALIDATE_EMAIL) || !$roleId || !in_array($newRole, $allowedRoles, true) || !$associationValid || !$branchValid) {
            $error = 'Enter a valid name, username (3–20 letters, numbers, dots, underscores, or hyphens), and email; select an allowed role and link the correct student, instructor, or branch.';
        } else {
            $linkedStudentId = $newRole === 'student_parent' ? $studentId : null;
            $linkedInstructorId = $newRole === 'instructor' ? $instructorId : null;
            $initialPassword = $tempPassword();
            try {
                $pdo->beginTransaction();
                $insert = $pdo->prepare("INSERT INTO users(role_id,student_id,instructor_id,branch_id,name,username,email,password_hash,status,must_change_password) VALUES(?,?,?,?,?,?,?,?,'active',1)");
                $insert->execute([$roleId, $linkedStudentId, $linkedInstructorId, $branchId ?: null, $name, $username, $email, password_hash($initialPassword, PASSWORD_DEFAULT)]);
                $newUserId = (int)$pdo->lastInsertId();
                $pdo->prepare("INSERT INTO audit_logs(user_id,action,entity_type,entity_id,details,ip_address) VALUES(?,?,?,?,?,?)")
                    ->execute([$user['id'], 'user_created', 'user', $newUserId, json_encode(['role' => $newRole], JSON_THROW_ON_ERROR), $_SERVER['REMOTE_ADDR'] ?? null]);
                $pdo->commit();
                flash('Account created. Temporary password: ' . $initialPassword);
                header('Location: index.php?page=users');
                exit;
            } catch (PDOException $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Danketsu user creation failed: ' . $exception->getMessage());
                $error = 'The account could not be created. Check whether that username or email is already in use.';
            } finally {
                $initialPassword = '';
            }
        }
    } elseif (in_array($action, ['set_status', 'reset_password'], true)) {
        if (!$targetId || $targetId === (int)$user['id']) {
            $error = 'Choose another valid user account.';
        } else {
            $targetQuery = $pdo->prepare('SELECT u.id,u.branch_id,r.code role FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=?');
            $targetQuery->execute([$targetId]);
            $target = $targetQuery->fetch();
            if (!$target || ($role === 'dojo_admin' && ($target['role'] === 'super_admin' || !$user['branch_id'] || (int)$target['branch_id'] !== (int)$user['branch_id']))) {
                http_response_code(403);
                exit('This account is outside your management scope.');
            }
            if ($action === 'set_status') {
                $status = (string)($_POST['status'] ?? '');
                if (!in_array($status, ['active', 'suspended', 'inactive'], true)) {
                    $error = 'Choose a valid account status.';
                } else {
                    $pdo->prepare('UPDATE users SET status=? WHERE id=?')->execute([$status, $targetId]);
                    $pdo->prepare("INSERT INTO audit_logs(user_id,action,entity_type,entity_id,details,ip_address) VALUES(?,?,?,?,?,?)")
                        ->execute([$user['id'], 'user_status_changed', 'user', $targetId, json_encode(['status' => $status], JSON_THROW_ON_ERROR), $_SERVER['REMOTE_ADDR'] ?? null]);
                    flash('Account status updated.');
                    header('Location: index.php?page=users');
                    exit;
                }
            } else {
                $newPassword = $tempPassword();
                $pdo->prepare('UPDATE users SET password_hash=?,must_change_password=1 WHERE id=?')
                    ->execute([password_hash($newPassword, PASSWORD_DEFAULT), $targetId]);
                $pdo->prepare("INSERT INTO audit_logs(user_id,action,entity_type,entity_id,details,ip_address) VALUES(?,?,?,?,?,?)")
                    ->execute([$user['id'], 'user_password_reset', 'user', $targetId, json_encode([], JSON_THROW_ON_ERROR), $_SERVER['REMOTE_ADDR'] ?? null]);
                flash('Password reset. Temporary password: ' . $newPassword);
                $newPassword = '';
                header('Location: index.php?page=users');
                exit;
            }
        }
    } else {
        http_response_code(400);
        exit('Unknown account action.');
    }
}

$userSql = 'SELECT u.id,u.name,u.username,u.email,u.status,u.branch_id,r.name role_name,r.code role_code,s.student_code,i.instructor_code,b.name branch_name FROM users u JOIN roles r ON r.id=u.role_id LEFT JOIN students s ON s.id=u.student_id LEFT JOIN instructors i ON i.id=u.instructor_id LEFT JOIN dojo_branches b ON b.id=u.branch_id';
$userParams = [];
if ($role === 'dojo_admin') {
    $userSql .= ' WHERE u.branch_id=?';
    $userParams[] = $user['branch_id'] ?? 0;
}
$userSql .= ' ORDER BY u.created_at DESC LIMIT 200';
$userStatement = $pdo->prepare($userSql);
$userStatement->execute($userParams);
$accounts = $userStatement->fetchAll();
$roleOptions = $role === 'super_admin'
    ? ['super_admin' => 'Super Administrator', 'dojo_admin' => 'Dojo Administrator', 'instructor' => 'Instructor / Sensei', 'student_parent' => 'Student / Parent / Guardian']
    : ['dojo_admin' => 'Dojo Administrator', 'instructor' => 'Instructor / Sensei', 'student_parent' => 'Student / Parent / Guardian'];
?>
<section class="card module-panel">
    <div class="module-toolbar"><div class="module-intro"><span class="stat-icon sky">♧</span><div><b>Account access</b><small>Only the four configured primary roles can be assigned</small></div></div><span class="result-count"><?=count($accounts)?> accounts</span></div>
    <?php if ($error): ?><div class="alert alert-danger"><?=e($error)?></div><?php endif; ?>
    <details class="add-form" <?=isset($_GET['new']) || $error ? 'open' : ''?>>
        <summary class="btn btn-primary">＋ Create account</summary>
        <form method="post" class="inline-form"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="create">
            <label>Full name<input class="form-control" name="name" maxlength="150" required></label>
            <label>Username (used to sign in)<input class="form-control" name="username" minlength="3" maxlength="20" pattern="[A-Za-z0-9._-]{3,20}" autocomplete="username" required><small>Use 3–20 letters, numbers, dots, underscores, or hyphens.</small></label>
            <label>Email<input class="form-control" name="email" type="email" maxlength="160" required></label>
            <label>Primary role<select class="form-select" name="role" required><?php foreach ($roleOptions as $code => $label): ?><option value="<?=e($code)?>"><?=e($label)?></option><?php endforeach; ?></select></label>
            <label>Branch<select class="form-select" name="branch_id"><option value="">Unassigned</option><?php foreach ($branches as $branch): ?><option value="<?=e($branch['id'])?>"><?=e($branch['name'])?></option><?php endforeach; ?></select></label>
            <label>Linked student<select class="form-select" name="student_id"><option value="">Choose for student/guardian account</option><?php foreach ($students as $student): ?><option value="<?=e($student['id'])?>"><?=e($student['full_name'])?> · <?=e($student['student_code'])?></option><?php endforeach; ?></select></label>
            <label>Linked instructor<select class="form-select" name="instructor_id"><option value="">Choose for instructor account</option><?php foreach ($instructors as $instructor): ?><option value="<?=e($instructor['id'])?>"><?=e($instructor['full_name'])?></option><?php endforeach; ?></select></label>
            <button class="btn btn-primary">Create account</button>
        </form>
        <p class="muted">A temporary password is generated and shown once after creation. The user must change it at first sign-in.</p>
    </details>
    <?php if ($accounts): ?>
        <div class="table-responsive table-scroll"><table class="table table-hover align-middle mb-0"><thead><tr><th>USER</th><th>ROLE</th><th>BRANCH</th><th>LINKED RECORD</th><th>STATUS</th><th>ACTIONS</th></tr></thead><tbody>
        <?php foreach ($accounts as $account): ?><tr>
            <td><b><?=e($account['name'])?></b><small class="table-sub">Username: <?=e($account['username'])?> · <?=e($account['email'])?></small></td>
            <td><?=e($account['role_name'])?></td><td><?=e($account['branch_name'] ?: 'All / unassigned')?></td>
            <td><?=e($account['student_code'] ?: ($account['instructor_code'] ?: '—'))?></td><td><span class="badge rounded-pill <?=e(status_badge_class($account['status']))?>"><?=e(ucfirst($account['status']))?></span></td>
            <td><div class="account-actions">
                <form method="post"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="set_status"><input type="hidden" name="user_id" value="<?=e($account['id'])?>"><select class="form-select" name="status" aria-label="Account status"><?php foreach (['active', 'suspended', 'inactive'] as $status): ?><option value="<?=e($status)?>" <?=$account['status'] === $status ? 'selected' : ''?>><?=e(ucfirst($status))?></option><?php endforeach; ?></select><button class="btn btn-outline-secondary">Save</button></form>
                <form method="post" onsubmit="return confirm('Reset this account password?')"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="reset_password"><input type="hidden" name="user_id" value="<?=e($account['id'])?>"><button class="btn btn-outline-secondary">Reset password</button></form>
            </div></td>
        </tr><?php endforeach; ?>
        </tbody></table></div>
    <?php else: ?><div class="empty-state"><div class="empty-symbol">♧</div><h3>No user accounts found</h3><p>Create accounts after adding the linked student and instructor records.</p></div><?php endif; ?>
</section>
