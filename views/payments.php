<?php
$role = $user['role'];
$canRecord = $role === 'super_admin' || ($role === 'dojo_admin' && !empty($user['branch_id']));
$error = null;
$studentsQuery = 'SELECT id,student_code,full_name FROM students WHERE deleted_at IS NULL';
$studentParams = [];
if ($role === 'dojo_admin') {
    $studentsQuery .= ' AND branch_id=?';
    $studentParams[] = $user['branch_id'] ?? 0;
}
$studentsQuery .= ' ORDER BY full_name';
$studentStatement = $pdo->prepare($studentsQuery);
$studentStatement->execute($studentParams);
$students = $studentStatement->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    if (!$canRecord) {
        http_response_code(403);
        exit('You do not have permission to record payments.');
    }
    $studentId = filter_input(INPUT_POST, 'student_id', FILTER_VALIDATE_INT);
    $amountInput = trim((string)($_POST['amount'] ?? ''));
    $amountDueInput = trim((string)($_POST['amount_due'] ?? ''));
    $amount = filter_var($amountInput, FILTER_VALIDATE_FLOAT);
    $amountDue = filter_var($amountDueInput, FILTER_VALIDATE_FLOAT);
    $category = trim((string)($_POST['category'] ?? ''));
    $paymentDate = trim((string)($_POST['payment_date'] ?? ''));
    $dueDateInput = trim((string)($_POST['due_date'] ?? ''));
    $method = (string)($_POST['payment_method'] ?? '');
    $studentAllowed = false;
    foreach ($students as $student) {
        if ((int)$student['id'] === (int)$studentId) {
            $studentAllowed = true;
            break;
        }
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $paymentDate);
    $dueDate = $dueDateInput === '' ? null : DateTimeImmutable::createFromFormat('!Y-m-d', $dueDateInput);
    $validAmount = $amount !== false && $amount >= 0 && preg_match('/^\d{1,10}(\.\d{1,2})?$/', $amountInput);
    $validAmountDue = $amountDue !== false && $amountDue > 0 && preg_match('/^\d{1,10}(\.\d{1,2})?$/', $amountDueInput);
    $validDueDate = $dueDateInput === '' || ($dueDate && $dueDate->format('Y-m-d') === $dueDateInput);
    if (!$studentId || !$studentAllowed || !$validAmount || !$validAmountDue || $amount > $amountDue || $category === '' || !$date || $date->format('Y-m-d') !== $paymentDate || !$validDueDate || ($amount > 0 && !in_array($method, ['Cash', 'Bank transfer', 'Mobile Money', 'Other'], true))) {
        $error = 'Enter a valid student, amount due, amount paid (not above the due amount), category, and dates.';
    } else {
        try {
            $pdo->beginTransaction();
            $status = $amount >= $amountDue ? 'paid' : ($dueDateInput !== '' && $dueDateInput < $paymentDate ? 'overdue' : ($amount > 0 ? 'partial' : 'unpaid'));
            $insert = $pdo->prepare("INSERT INTO payments(receipt_number,student_id,category,amount,amount_due,currency,payment_method,payment_date,due_date,status,notes,recorded_by) VALUES('',?,?,?,?,'RWF',?,?,?,?,?,?)");
            $insert->execute([$studentId, $category, $amount, $amountDue, $amount > 0 ? $method : null, $paymentDate, $dueDateInput ?: null, $status, trim((string)($_POST['notes'] ?? '')) ?: null, $user['id']]);
            $paymentId = (int)$pdo->lastInsertId();
            $receipt = sprintf('DKK-R-%s-%06d', date('Y'), $paymentId);
            $pdo->prepare('UPDATE payments SET receipt_number=? WHERE id=?')->execute([$receipt, $paymentId]);
            if ($amount > 0) {
                $pdo->prepare('INSERT INTO payment_receipts(payment_id) VALUES(?)')->execute([$paymentId]);
            }
            $audit = $pdo->prepare('INSERT INTO audit_logs(user_id,action,entity_type,entity_id,details,ip_address) VALUES(?,?,?,?,?,?)');
            $audit->execute([$user['id'], 'payment_recorded', 'payment', $paymentId, json_encode(['student_id' => $studentId, 'amount_due' => $amountDue, 'amount_paid' => $amount, 'status' => $status], JSON_THROW_ON_ERROR), $_SERVER['REMOTE_ADDR'] ?? null]);
            $pdo->commit();
            flash('Payment recorded. Receipt ' . $receipt . '.');
            header('Location: index.php?page=payments');
            exit;
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Danketsu payment save failed: ' . $exception->getMessage());
            $error = 'The payment could not be saved. Please check the details and try again.';
        }
    }
}

$where = [];
$params = [];
if ($role === 'student_parent') {
    $where[] = 'p.student_id=?';
    $params[] = $user['student_id'] ?? 0;
} elseif ($role === 'dojo_admin') {
    $where[] = 's.branch_id=?';
    $params[] = $user['branch_id'] ?? 0;
}
$query = 'SELECT p.receipt_number,p.category,p.amount,p.amount_due,p.currency,p.payment_method,p.payment_date,p.due_date,p.status,p.student_id,s.full_name,s.student_code FROM payments p JOIN students s ON s.id=p.student_id'
    . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY p.payment_date DESC,p.id DESC LIMIT 100';
$statement = $pdo->prepare($query);
$statement->execute($params);
$payments = $statement->fetchAll();
?>
<section class="card module-panel">
    <div class="module-toolbar"><div class="module-intro"><span class="stat-icon gold">＄</span><div><b>Payment records</b><small>Receipts and student payment history · RWF</small></div></div><span class="result-count"><?=count($payments)?> records</span></div>
    <?php if ($canRecord): ?>
        <details class="add-form" <?=isset($_GET['new']) || $error ? 'open' : ''?>>
            <summary class="btn btn-primary">＋ Record payment</summary>
            <?php if ($error): ?><div class="alert alert-danger"><?=e($error)?></div><?php endif; ?>
            <form method="post" class="inline-form">
                <input type="hidden" name="csrf" value="<?=e(csrf_token())?>">
                <label>Student<select class="form-select" name="student_id" required><option value="">Select student</option><?php foreach ($students as $student): ?><option value="<?=e($student['id'])?>"><?=e($student['full_name'])?> · <?=e($student['student_code'])?></option><?php endforeach; ?></select></label>
                <label>Category<select class="form-select" name="category" required><?php foreach (['Registration fee','Monthly membership','Training fee','Examination fee','Competition fee','Uniform','Equipment','Other'] as $category): ?><option><?=e($category)?></option><?php endforeach; ?></select></label>
                <label>Amount due (RWF)<input class="form-control" name="amount_due" type="number" min="0.01" step="0.01" required></label>
                <label>Amount paid now (RWF)<input class="form-control" name="amount" type="number" min="0" step="0.01" value="0" required></label>
                <label>Payment date<input class="form-control" name="payment_date" type="date" value="<?=e(date('Y-m-d'))?>" required></label>
                <label>Due date<input class="form-control" name="due_date" type="date"></label>
                <label>Method<select class="form-select" name="payment_method"><option value="">Not paid</option><?php foreach (['Cash','Bank transfer','Mobile Money','Other'] as $method): ?><option><?=e($method)?></option><?php endforeach; ?></select></label>
                <label>Notes<input class="form-control" name="notes" maxlength="1000"></label>
                <button class="btn btn-primary">Save payment</button>
            </form>
        </details>
    <?php endif; ?>
    <?php if ($payments): ?>
        <div class="table-responsive table-scroll"><table class="table table-hover align-middle mb-0"><thead><tr><th>REFERENCE</th><th>STUDENT</th><th>CATEGORY</th><th>PAID</th><th>AMOUNT DUE</th><th>METHOD</th><th>DATE</th><th>STATUS</th></tr></thead><tbody>
        <?php foreach ($payments as $payment): ?><tr><td class="mono"><?=e($payment['receipt_number'])?></td><td><?=e($payment['full_name'])?> <span class="mono"><?=e($payment['student_code'])?></span></td><td><?=e($payment['category'])?></td><td><?=e($payment['currency'])?> <?=e(number_format((float)$payment['amount'], 2))?></td><td><?=e($payment['currency'])?> <?=e(number_format((float)$payment['amount_due'], 2))?></td><td><?=e($payment['payment_method'] ?: '—')?></td><td><?=e(date('M j, Y', strtotime($payment['payment_date'])))?></td><td><span class="badge rounded-pill <?=e(status_badge_class($payment['status']))?>"><?=e(ucfirst($payment['status']))?></span></td></tr><?php endforeach; ?>
        </tbody></table></div>
    <?php else: ?><div class="empty-state"><div class="empty-symbol">＄</div><h3>No payment records</h3><p>Payment history and receipts will appear here.</p></div><?php endif; ?>
</section>
