<?php
$role = $user['role'];
$canRecord = $role === 'super_admin' || ($role === 'dojo_admin' && !empty($user['branch_id']));
$error = null;
$branches = $pdo->query("SELECT id,name FROM dojo_branches WHERE status='active' ORDER BY name")->fetchAll();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    if (!$canRecord) {
        http_response_code(403);
        exit('You do not have permission to record expenses.');
    }
    $title = trim((string)($_POST['title'] ?? ''));
    $category = trim((string)($_POST['category'] ?? ''));
    $amountInput = trim((string)($_POST['amount'] ?? ''));
    $amount = filter_var($amountInput, FILTER_VALIDATE_FLOAT);
    $expenseDate = trim((string)($_POST['expense_date'] ?? ''));
    $method = (string)($_POST['payment_method'] ?? '');
    $branchId = filter_input(INPUT_POST, 'branch_id', FILTER_VALIDATE_INT);
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $expenseDate);
    $allowedBranch = $role === 'super_admin' || ($user['branch_id'] && (int)$branchId === (int)$user['branch_id']);
    if ($title === '' || $category === '' || $amount === false || $amount <= 0 || !preg_match('/^\d{1,10}(\.\d{1,2})?$/', $amountInput) || !$date || $date->format('Y-m-d') !== $expenseDate || !in_array($method, ['Cash', 'Bank transfer', 'Mobile Money', 'Other'], true) || !$allowedBranch) {
        $error = 'Enter a valid title, category, positive amount, date, method, and authorized branch.';
    } else {
        $assignedBranch = $role === 'dojo_admin' ? $user['branch_id'] : ($branchId ?: null);
        try {
            $pdo->beginTransaction();
            $insert = $pdo->prepare('INSERT INTO expenses(title,category,description,amount,currency,payment_method,expense_date,notes,recorded_by,branch_id) VALUES(?,?,?,?,"RWF",?,?,?,?,?)');
            $insert->execute([$title, $category, trim((string)($_POST['description'] ?? '')) ?: null, $amount, $method, $expenseDate, trim((string)($_POST['notes'] ?? '')) ?: null, $user['id'], $assignedBranch]);
            $expenseId = (int)$pdo->lastInsertId();
            $audit = $pdo->prepare('INSERT INTO audit_logs(user_id,action,entity_type,entity_id,details,ip_address) VALUES(?,?,?,?,?,?)');
            $audit->execute([$user['id'], 'expense_recorded', 'expense', $expenseId, json_encode(['amount' => $amount, 'category' => $category, 'branch_id' => $assignedBranch], JSON_THROW_ON_ERROR), $_SERVER['REMOTE_ADDR'] ?? null]);
            $pdo->commit();
            flash('Expense recorded.');
            header('Location: index.php?page=expenses');
            exit;
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Danketsu expense save failed: ' . $exception->getMessage());
            $error = 'The expense could not be saved. Please try again.';
        }
    }
}
$where = [];
$params = [];
if ($role === 'dojo_admin') {
    $where[] = 'e.branch_id=?';
    $params[] = $user['branch_id'] ?? 0;
}
$query = 'SELECT e.title,e.category,e.amount,e.currency,e.payment_method,e.expense_date,e.branch_id,b.name branch_name FROM expenses e LEFT JOIN dojo_branches b ON b.id=e.branch_id'
    . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY e.expense_date DESC,e.id DESC LIMIT 100';
$statement = $pdo->prepare($query);
$statement->execute($params);
$expenses = $statement->fetchAll();
?>
<section class="card module-panel">
    <div class="module-toolbar"><div class="module-intro"><span class="stat-icon gold">↗</span><div><b>Dojo expenses</b><small>Operating costs and branch records · RWF</small></div></div><span class="result-count"><?=count($expenses)?> records</span></div>
    <?php if ($canRecord): ?>
        <details class="add-form" <?=isset($_GET['new']) || $error ? 'open' : ''?>>
            <summary class="btn btn-primary">＋ Record expense</summary>
            <?php if ($error): ?><div class="alert alert-danger"><?=e($error)?></div><?php endif; ?>
            <form method="post" class="inline-form">
                <input type="hidden" name="csrf" value="<?=e(csrf_token())?>">
                <label>Title<input class="form-control" name="title" maxlength="160" required></label>
                <label>Category<select class="form-select" name="category" required><?php foreach (['Rent','Electricity','Water','Equipment','Uniforms','Instructor allowances','Transport','Competition expenses','Maintenance','Other'] as $category): ?><option><?=e($category)?></option><?php endforeach; ?></select></label>
                <label>Amount (RWF)<input class="form-control" name="amount" type="number" min="0.01" step="0.01" required></label>
                <label>Expense date<input class="form-control" name="expense_date" type="date" value="<?=e(date('Y-m-d'))?>" required></label>
                <label>Payment method<select class="form-select" name="payment_method" required><?php foreach (['Cash','Bank transfer','Mobile Money','Other'] as $method): ?><option><?=e($method)?></option><?php endforeach; ?></select></label>
                <?php if ($role === 'super_admin'): ?><label>Branch<select class="form-select" name="branch_id"><option value="">Organization-wide</option><?php foreach ($branches as $branch): ?><option value="<?=e($branch['id'])?>"><?=e($branch['name'])?></option><?php endforeach; ?></select></label><?php endif; ?>
                <label>Description<input class="form-control" name="description" maxlength="1000"></label>
                <label>Notes<input class="form-control" name="notes" maxlength="1000"></label>
                <button class="btn btn-primary">Save expense</button>
            </form>
        </details>
    <?php endif; ?>
    <?php if ($expenses): ?>
        <div class="table-responsive table-scroll"><table class="table table-hover align-middle mb-0"><thead><tr><th>TITLE</th><th>CATEGORY</th><th>AMOUNT</th><th>METHOD</th><th>DATE</th><th>BRANCH</th></tr></thead><tbody>
        <?php foreach ($expenses as $expense): ?><tr><td><?=e($expense['title'])?></td><td><?=e($expense['category'])?></td><td><?=e($expense['currency'])?> <?=e(number_format((float)$expense['amount'], 2))?></td><td><?=e($expense['payment_method'] ?: '—')?></td><td><?=e(date('M j, Y', strtotime($expense['expense_date'])))?></td><td><?=e($expense['branch_name'] ?: 'Organization-wide')?></td></tr><?php endforeach; ?>
        </tbody></table></div>
    <?php else: ?><div class="empty-state"><div class="empty-symbol">↗</div><h3>No expenses recorded</h3><p>Expenses will appear here when added by an administrator.</p></div><?php endif; ?>
</section>
