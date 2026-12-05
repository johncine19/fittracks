<?php
declare(strict_types=1);

function expenses_table_exists(): bool
{
    static $exists = null;
    if ($exists !== null) {
        return $exists;
    }
    try {
        $stmt = db()->query("SHOW TABLES LIKE 'gym_expenses'");
        $exists = (bool)$stmt->fetchColumn();
    } catch (Throwable) {
        $exists = false;
    }
    return $exists;
}

function expenses_categories_table_exists(): bool
{
    static $exists = null;
    if ($exists !== null) {
        return $exists;
    }
    try {
        $stmt = db()->query("SHOW TABLES LIKE 'gym_expense_categories'");
        $exists = (bool)$stmt->fetchColumn();
    } catch (Throwable) {
        $exists = false;
    }
    return $exists;
}

function expenses_page(): void
{
    $user = require_roles(['platform_admin', 'gym_owner', 'staff']);
    $gym = get_user_gym($user);
    $gymId = $gym ? (int)$gym['gym_id'] : null;

    if ($user['role'] === 'platform_admin' && !empty($_GET['gym_id'])) {
        $gymId = (int)$_GET['gym_id'];
        $gym = query_one('SELECT * FROM gyms WHERE gym_id = ?', [$gymId]);
    } elseif ($user['role'] === 'platform_admin' && !$gymId) {
        $gym = query_one('SELECT * FROM gyms ORDER BY gym_id ASC LIMIT 1');
        $gymId = $gym ? (int)$gym['gym_id'] : null;
    }

    $gymName = $gym['name'] ?? 'Gym';
    $isStaffRestricted = is_staff_financials_restricted($user);
    $canManageCategories = in_array($user['role'], ['platform_admin', 'gym_owner', 'staff'], true);
    $tableReady = expenses_table_exists();
    $catTableReady = expenses_categories_table_exists();

    $categoryRows = [];
    $categories = [];
    if ($catTableReady && $gymId) {
        $categoryRows = query_all(
            'SELECT category_id, name, created_by FROM gym_expense_categories WHERE gym_id = ? ORDER BY name ASC',
            [$gymId]
        );
        $categories = array_map(static fn(array $c): string => (string)$c['name'], $categoryRows);
    }

    // -------------------------------------------------------------
    // POST: Create Expense Category (Gym Owner / Platform Admin)
    // -------------------------------------------------------------
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'create_category') {
        if (!$canManageCategories || !$catTableReady || !$gymId) {
            flash('Unable to add category.', 'danger');
            redirect('expenses');
        }
        $catName = trim((string)post('category_name'));
        $catName = substr($catName, 0, 60);
        if ($catName === '') {
            flash('Please enter a category name.', 'danger');
            redirect('expenses');
        }
        $dup = scalar('SELECT category_id FROM gym_expense_categories WHERE gym_id = ? AND LOWER(name) = LOWER(?)', [$gymId, $catName]);
        if ($dup) {
            flash('Category "' . $catName . '" already exists.', 'warning');
            redirect('expenses');
        }
        db()->prepare('INSERT INTO gym_expense_categories (gym_id, name, created_by) VALUES (?, ?, ?)')
            ->execute([$gymId, $catName, (int)$user['user_id']]);
        audit_log((int)$user['user_id'], 'create', 'expense_category', (string)db()->lastInsertId(), json_encode(['name' => $catName]));
        flash('Category "' . $catName . '" added.', 'success');
        redirect('expenses');
    }

    // -------------------------------------------------------------
    // POST: Delete Expense Category (Gym Owner / Platform Admin)
    // -------------------------------------------------------------
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'delete_category') {
        if (!$canManageCategories || !$catTableReady || !$gymId) {
            flash('Unable to delete category.', 'danger');
            redirect('expenses');
        }
        $catId = (int)post('category_id');
        $catRow = query_one('SELECT * FROM gym_expense_categories WHERE category_id = ? AND gym_id = ?', [$catId, $gymId]);
        if (!$catRow) {
            flash('Category not found.', 'danger');
            redirect('expenses');
        }
        $canDeleteCat = in_array($user['role'], ['platform_admin', 'gym_owner'], true)
            || ((int)$catRow['created_by'] === (int)$user['user_id']);
        if (!$canDeleteCat) {
            flash('You can only remove categories you created.', 'danger');
            redirect('expenses');
        }
        db()->prepare('DELETE FROM gym_expense_categories WHERE category_id = ? AND gym_id = ?')->execute([$catId, $gymId]);
        audit_log((int)$user['user_id'], 'delete', 'expense_category', (string)$catId, json_encode(['name' => $catRow['name']]));
        flash('Category "' . $catRow['name'] . '" removed.', 'success');
        redirect('expenses');
    }

    // -------------------------------------------------------------
    // POST: Log New Expense
    // -------------------------------------------------------------
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'create_expense') {
        if (!$tableReady) {
            flash('Expenses table is not yet installed in the database.', 'danger');
            redirect('expenses');
        }
        if (!$gymId) {
            flash('No gym selected for this expense.', 'danger');
            redirect('expenses');
        }

        $category = trim((string)post('category'));
        if ($category === '__new__' && $canManageCategories) {
            $newCat = substr(trim((string)post('new_category')), 0, 60);
            if ($newCat === '') {
                flash('Please enter a name for the new category.', 'danger');
                redirect('expenses');
            }
            if ($catTableReady) {
                $existingCat = scalar('SELECT name FROM gym_expense_categories WHERE gym_id = ? AND LOWER(name) = LOWER(?)', [$gymId, $newCat]);
                if ($existingCat) {
                    $category = (string)$existingCat;
                } else {
                    db()->prepare('INSERT INTO gym_expense_categories (gym_id, name, created_by) VALUES (?, ?, ?)')
                        ->execute([$gymId, $newCat, (int)$user['user_id']]);
                    $category = $newCat;
                }
            } else {
                $category = $newCat;
            }
        } elseif (!in_array($category, $categories, true)) {
            flash('Please select a valid expense category.', 'danger');
            redirect('expenses');
        }
        $description = substr(trim((string)post('description')), 0, 255);
        $amount = round((float)post('amount'), 2);
        $expenseDate = trim((string)post('expense_date'));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $expenseDate)) {
            $expenseDate = date('Y-m-d');
        }

        if ($description === '') {
            flash('Please enter an expense description.', 'danger');
            redirect('expenses');
        }
        if ($amount <= 0) {
            flash('Expense amount must be greater than ₱0.00.', 'danger');
            redirect('expenses');
        }

        $stmt = db()->prepare(
            'INSERT INTO gym_expenses (gym_id, category, description, amount, expense_date, recorded_by)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$gymId, $category, $description, $amount, $expenseDate, (int)$user['user_id']]);
        $newId = (string)db()->lastInsertId();

        audit_log((int)$user['user_id'], 'create', 'expense', $newId, json_encode([
            'category' => $category,
            'amount' => $amount,
            'expense_date' => $expenseDate,
        ]));
        flash('Expense logged successfully.', 'success');
        redirect('expenses');
    }

    // -------------------------------------------------------------
    // POST: Delete Expense
    // -------------------------------------------------------------
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'delete_expense') {
        if (!$tableReady || !$gymId) {
            redirect('expenses');
        }
        $expenseId = (int)post('expense_id');
        $exp = query_one('SELECT * FROM gym_expenses WHERE expense_id = ? AND gym_id = ?', [$expenseId, $gymId]);
        if (!$exp) {
            flash('Expense record not found.', 'danger');
            redirect('expenses');
        }
        $canDelete = in_array($user['role'], ['platform_admin', 'gym_owner'], true)
            || ((int)$exp['recorded_by'] === (int)$user['user_id']);
        if (!$canDelete) {
            flash('You can only delete expenses you recorded.', 'danger');
            redirect('expenses');
        }

        db()->prepare('DELETE FROM gym_expenses WHERE expense_id = ? AND gym_id = ?')->execute([$expenseId, $gymId]);
        audit_log((int)$user['user_id'], 'delete', 'expense', (string)$expenseId, json_encode([
            'description' => $exp['description'],
            'amount' => $exp['amount'],
        ]));
        flash('Expense removed.', 'success');
        redirect('expenses');
    }

    // -------------------------------------------------------------
    // Filters & Date Presets
    // -------------------------------------------------------------
    $todayYmd = date('Y-m-d');
    $monthStartYmd = date('Y-m-01');
    $quarterMonth = (int)(floor(((int)date('n') - 1) / 3) * 3 + 1);
    $quarterStartYmd = date('Y-' . str_pad((string)$quarterMonth, 2, '0', STR_PAD_LEFT) . '-01');
    $yearStartYmd = date('Y-01-01');
    $filterFrom = trim((string)($_GET['from'] ?? $monthStartYmd));
    $filterTo = trim((string)($_GET['to'] ?? $todayYmd));
    if (isset($_GET['preset']) && $_GET['preset'] === 'all') {
        $filterFrom = '';
        $filterTo = '';
    }
    if ($filterFrom !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $filterFrom)) {
        $filterFrom = $monthStartYmd;
    }
    if ($filterTo !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $filterTo)) {
        $filterTo = $todayYmd;
    }
    if ($filterFrom !== '' && $filterFrom > $todayYmd) {
        $filterFrom = $todayYmd;
    }
    if ($filterTo !== '' && $filterTo > $todayYmd) {
        $filterTo = $todayYmd;
    }
    if ($filterFrom !== '' && $filterTo !== '' && $filterFrom > $filterTo) {
        $filterFrom = $filterTo;
    }
    $filterCategory = trim((string)($_GET['category'] ?? ''));
    if ($filterCategory !== '' && !in_array($filterCategory, $categories, true)) {
        $filterCategory = '';
    }
    $search = trim((string)($_GET['q'] ?? ''));

    $whereParts = [];
    $params = [];
    if ($gymId) {
        $whereParts[] = 'e.gym_id = ?';
        $params[] = $gymId;
    }
    if ($filterFrom !== '') {
        $whereParts[] = 'e.expense_date >= ?';
        $params[] = $filterFrom;
    }
    if ($filterTo !== '') {
        $whereParts[] = 'e.expense_date <= ?';
        $params[] = $filterTo;
    }
    if ($filterCategory !== '') {
        $whereParts[] = 'e.category = ?';
        $params[] = $filterCategory;
    }
    if ($search !== '') {
        $whereParts[] = '(e.description LIKE ? OR e.category LIKE ?)';
        $params[] = '%' . $search . '%';
        $params[] = '%' . $search . '%';
    }
    $whereSql = $whereParts ? implode(' AND ', $whereParts) : '1=1';

    // CSV Export
    if (($_GET['export'] ?? '') === 'csv') {
        if ($isStaffRestricted || !$tableReady) {
            redirect('expenses');
        }
        $expStmt = db()->prepare(
            "SELECT e.expense_date, e.category, e.description, e.amount,
                    CONCAT(u.first_name, ' ', u.last_name) AS recorded_by_name
             FROM gym_expenses e
             LEFT JOIN users u ON u.user_id = e.recorded_by
             WHERE {$whereSql}
             ORDER BY e.expense_date DESC, e.expense_id DESC"
        );
        $expStmt->execute($params);
        $expRows = $expStmt->fetchAll(PDO::FETCH_ASSOC);

        while (ob_get_level()) {
            ob_end_clean();
        }
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="expenses_' . date('Y-m-d') . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['Date', 'Category', 'Description', 'Amount (PHP)', 'Recorded By']);
        foreach ($expRows as $er) {
            fputcsv($out, [
                date('M j, Y', strtotime((string)$er['expense_date'])),
                $er['category'],
                $er['description'],
                number_format((float)$er['amount'], 2, '.', ''),
                $er['recorded_by_name'] ?: 'System',
            ]);
        }
        fclose($out);
        exit;
    }

    // Fetch expenses & totals (with pagination)
    $rows = [];
    $totalExpenses = 0.0;
    $expenseCount = 0;
    $perPageOptions = [8, 15, 25, 50, 100000];
    $perPage = (int)($_GET['per_page'] ?? 15);
    if (!in_array($perPage, $perPageOptions, true)) {
        $perPage = 15;
    }
    $expPage = max(1, (int)($_GET['p'] ?? 1));
    $totalPages = 1;
    $offset = 0;
    if ($tableReady) {
        $sumStmt = db()->prepare("SELECT COALESCE(SUM(e.amount), 0) AS total_amt, COUNT(*) AS cnt FROM gym_expenses e WHERE {$whereSql}");
        $sumStmt->execute($params);
        $sumRow = $sumStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $totalExpenses = (float)($sumRow['total_amt'] ?? 0);
        $expenseCount = (int)($sumRow['cnt'] ?? 0);

        $totalPages = max(1, (int)ceil($expenseCount / $perPage));
        $expPage = min($expPage, $totalPages);
        $offset = ($expPage - 1) * $perPage;

        $listStmt = db()->prepare(
            "SELECT e.*, CONCAT(u.first_name, ' ', u.last_name) AS recorded_by_name
             FROM gym_expenses e
             LEFT JOIN users u ON u.user_id = e.recorded_by
             WHERE {$whereSql}
             ORDER BY e.expense_date DESC, e.expense_id DESC
             LIMIT {$perPage} OFFSET {$offset}"
        );
        $listStmt->execute($params);
        $rows = $listStmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // Calculate Gross Revenue for the same date window (Subscriptions + Walk-ins)
    $revSub = 0.0;
    $revWalk = 0.0;
    if ($gymId) {
        $subSql = "SELECT COALESCE(SUM(p.amount), 0) FROM payments p
                   JOIN memberships m ON m.membership_id = p.membership_id
                   JOIN membership_plans mp ON mp.plan_id = m.plan_id
                   WHERE p.status = 'paid' AND mp.gym_id = ?";
        $subParams = [$gymId];
        if ($filterFrom !== '') {
            $subSql .= ' AND DATE(p.payment_date) >= ?';
            $subParams[] = $filterFrom;
        }
        if ($filterTo !== '') {
            $subSql .= ' AND DATE(p.payment_date) <= ?';
            $subParams[] = $filterTo;
        }
        $revSub = (float)scalar($subSql, $subParams);

        $walkSql = "SELECT COALESCE(SUM(w.amount_paid), 0) FROM walk_in_transactions w WHERE w.gym_id = ?";
        $walkParams = [$gymId];
        if ($filterFrom !== '') {
            $walkSql .= ' AND DATE(w.visit_date) >= ?';
            $walkParams[] = $filterFrom;
        }
        if ($filterTo !== '') {
            $walkSql .= ' AND DATE(w.visit_date) <= ?';
            $walkParams[] = $filterTo;
        }
        $revWalk = (float)scalar($walkSql, $walkParams);
    }
    $grossRevenue = $revSub + $revWalk;
    $netProfit = $grossRevenue - $totalExpenses;

    $isTodayPreset = ($filterFrom === $todayYmd && $filterTo === $todayYmd);
    $isMonthPreset = ($filterFrom === $monthStartYmd && $filterTo === $todayYmd);
    $isQuarterPreset = ($filterFrom === $quarterStartYmd && $filterTo === $todayYmd);
    $isYearPreset = ($filterFrom === $yearStartYmd && $filterTo === $todayYmd);
    $isAllPreset = ($filterFrom === '' && $filterTo === '');

    $periodLabel = $isAllPreset
        ? 'All Time'
        : ($isTodayPreset ? 'Today' : (date('M j, Y', strtotime($filterFrom ?: $monthStartYmd)) . ' – ' . date('M j, Y', strtotime($filterTo ?: $todayYmd))));

    render_header('Expenses', $user);
    ?>
    <link rel="stylesheet" href="<?= h(asset_url('css/flatpickr.min.css')) ?>">
    <section class="panel">
        <div class="page-header" style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:18px;">
            <div>
                <p style="margin:0;color:var(--muted);">Log operational costs for <strong><?= h($gymName) ?></strong> and track net profit against revenue.</p>
            </div>
            <div class="exp-header-actions">
                <?php if (!$isStaffRestricted && $tableReady): ?>
                    <a href="<?= h('index.php?' . http_build_query(array_filter(['page' => 'expenses', 'gym_id' => $gymId, 'from' => $filterFrom, 'to' => $filterTo, 'category' => $filterCategory, 'q' => $search, 'preset' => $isAllPreset ? 'all' : '', 'export' => 'csv']))) ?>" class="btn btn-secondary exp-icon-btn" title="Export CSV" aria-label="Export CSV">
                        <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
                            <polyline points="7 10 12 15 17 10"/>
                            <line x1="12" y1="15" x2="12" y2="3"/>
                        </svg>
                    </a>
                <?php endif; ?>
                <?php if ($canManageCategories && $catTableReady): ?>
                    <button type="button" class="btn btn-secondary exp-icon-btn" onclick="document.getElementById('manageCategoriesModal').showModal()" title="Manage Categories" aria-label="Manage Categories">
                        <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M12 2H2v10l9.29 9.29c.94.94 2.48.94 3.42 0l6.58-6.58c.94-.94.94-2.48 0-3.42L12 2Z"/>
                            <path d="M7 7h.01"/>
                        </svg>
                    </button>
                <?php endif; ?>
                <button type="button" class="btn btn-primary exp-desktop-log-btn" onclick="document.getElementById('logExpenseModal').showModal()" <?= !$tableReady ? 'disabled' : '' ?>>+ Log Expense</button>
            </div>
        </div>

        <?php if (!$tableReady): ?>
            <div style="padding:14px 16px;border-radius:10px;border:1px solid rgba(245,158,11,0.35);background:rgba(245,158,11,0.1);color:#f59e0b;margin-bottom:18px;font-size:13.5px;">
                <strong>Setup needed:</strong> The <code>gym_expenses</code> table does not exist yet in your database. Run the TiDB SQL migration to start logging expenses.
            </div>
        <?php endif; ?>

        <!-- KPI Summary Cards -->
        <div class="exp-kpi-grid">
            <div class="exp-kpi-card">
                <span class="exp-kpi-label">Gross Revenue (<?= h($periodLabel) ?>)</span>
                <?php if ($isStaffRestricted): ?>
                    <strong class="exp-kpi-value is-muted">••••••</strong>
                    <span class="exp-kpi-sub">Staff Privacy active</span>
                <?php else: ?>
                    <strong class="exp-kpi-value"><?= h(money($grossRevenue)) ?></strong>
                    <span class="exp-kpi-sub">Subs <?= h(money($revSub)) ?> &bull; Walk-ins <?= h(money($revWalk)) ?></span>
                <?php endif; ?>
            </div>

            <div class="exp-kpi-card">
                <span class="exp-kpi-label">Total Expenses (<?= h($periodLabel) ?>)</span>
                <?php if ($isStaffRestricted): ?>
                    <strong class="exp-kpi-value is-muted">••••••</strong>
                    <span class="exp-kpi-sub">Staff Privacy active</span>
                <?php else: ?>
                    <strong class="exp-kpi-value" style="color:#f87171;">−<?= h(money($totalExpenses)) ?></strong>
                    <span class="exp-kpi-sub"><?= $expenseCount ?> logged item<?= $expenseCount === 1 ? '' : 's' ?></span>
                <?php endif; ?>
            </div>

            <div class="exp-kpi-card">
                <span class="exp-kpi-label">Net Profit (Revenue − Expenses)</span>
                <?php if ($isStaffRestricted): ?>
                    <strong class="exp-kpi-value is-muted">••••••</strong>
                    <span class="exp-kpi-sub">Staff Privacy active</span>
                <?php else: ?>
                    <strong class="exp-kpi-value" style="color:<?= $netProfit >= 0 ? 'var(--lime)' : '#f87171' ?>;">
                        <?= $netProfit < 0 ? '−' . h(money(abs($netProfit))) : h(money($netProfit)) ?>
                    </strong>
                    <span class="exp-kpi-sub"><?= $netProfit >= 0 ? 'Positive margin' : 'Expenses exceed revenue' ?></span>
                <?php endif; ?>
            </div>

            <div class="exp-kpi-card">
                <span class="exp-kpi-label">Expense Entries</span>
                <strong class="exp-kpi-value"><?= $expenseCount ?></strong>
                <span class="exp-kpi-sub">Matching current filter</span>
            </div>
        </div>

        <!-- Quick Presets & Filter Bar -->
        <div class="exp-quick-pills">
            <a href="<?= h('index.php?' . http_build_query(array_filter(['page' => 'expenses', 'gym_id' => $gymId, 'from' => $todayYmd, 'to' => $todayYmd]))) ?>" class="exp-pill <?= $isTodayPreset ? 'is-active' : '' ?>">Today</a>
            <a href="<?= h('index.php?' . http_build_query(array_filter(['page' => 'expenses', 'gym_id' => $gymId, 'from' => $monthStartYmd, 'to' => $todayYmd]))) ?>" class="exp-pill <?= $isMonthPreset ? 'is-active' : '' ?>">This Month</a>
            <a href="<?= h('index.php?' . http_build_query(array_filter(['page' => 'expenses', 'gym_id' => $gymId, 'from' => $quarterStartYmd, 'to' => $todayYmd]))) ?>" class="exp-pill <?= $isQuarterPreset ? 'is-active' : '' ?>">Quarterly</a>
            <a href="<?= h('index.php?' . http_build_query(array_filter(['page' => 'expenses', 'gym_id' => $gymId, 'from' => $yearStartYmd, 'to' => $todayYmd]))) ?>" class="exp-pill <?= $isYearPreset ? 'is-active' : '' ?>">Annually</a>
            <a href="<?= h('index.php?' . http_build_query(array_filter(['page' => 'expenses', 'gym_id' => $gymId, 'preset' => 'all']))) ?>" class="exp-pill <?= $isAllPreset ? 'is-active' : '' ?>">All Time</a>
        </div>

        <form method="get" action="index.php" class="exp-filter-form">
            <input type="hidden" name="page" value="expenses">
            <?php if ($gymId): ?><input type="hidden" name="gym_id" value="<?= (int)$gymId ?>"><?php endif; ?>
            <label class="exp-filter-group">
                Search
                <input type="search" name="q" value="<?= h($search) ?>" placeholder="Description or category..." class="exp-input">
            </label>
            <label class="exp-filter-group">
                Category
                <select name="category" class="exp-input">
                    <option value="">All categories</option>
                    <?php foreach ($categories as $cat): ?>
                        <option value="<?= h($cat) ?>" <?= $filterCategory === $cat ? 'selected' : '' ?>><?= h($cat) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="exp-filter-group">
                From
                <input type="text" id="expFilterFrom" name="from" value="<?= h($filterFrom) ?>" placeholder="mm/dd/yyyy" autocomplete="off" class="exp-input">
            </label>
            <label class="exp-filter-group">
                To
                <input type="text" id="expFilterTo" name="to" value="<?= h($filterTo) ?>" placeholder="mm/dd/yyyy" autocomplete="off" class="exp-input">
            </label>
            <div class="exp-filter-actions">
                <button type="submit" class="btn btn-primary">Filter</button>
            </div>
        </form>

        <!-- Expense Records Table -->
        <?php if (!$rows): ?>
            <div class="empty-state">
                <p>No expenses recorded for this period.<br>Click <strong>+ Log Expense</strong> to add your first entry.</p>
            </div>
        <?php else: ?>
            <div class="table-wrap exp-desktop-table">
                <table>
                    <thead>
                        <tr>
                            <th>Date</th>
                            <th>Category</th>
                            <th>Description</th>
                            <th>Amount</th>
                            <th>Recorded By</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($rows as $r):
                        $canDel = in_array($user['role'], ['platform_admin', 'gym_owner'], true)
                            || ((int)$r['recorded_by'] === (int)$user['user_id']);
                    ?>
                        <tr>
                            <td><span style="font-size:12.5px;color:var(--muted);"><?= h(date('M j, Y', strtotime((string)$r['expense_date']))) ?></span></td>
                            <td><span class="badge"><?= h($r['category']) ?></span></td>
                            <td style="max-width:280px;overflow-wrap:anywhere;">
                                <?php $descText = (string)$r['description']; ?>
                                <?php if (strlen($descText) > 60): ?>
                                    <span style="font-size:12.5px;">
                                        <span class="exp-desc-short"><?= h(rtrim(substr($descText, 0, 60))) ?>&hellip;</span>
                                        <span class="exp-desc-full" style="display:none;"><?= h($descText) ?></span>
                                        <button type="button" class="exp-see-more-btn" onclick="toggleExpenseDesc(this)">See more</button>
                                    </span>
                                <?php else: ?>
                                    <span style="font-size:12.5px;"><?= h($descText) ?></span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($isStaffRestricted && (int)$r['recorded_by'] !== (int)$user['user_id']): ?>
                                    <span style="color:var(--muted);font-size:12.5px;letter-spacing:2px;">••••••</span>
                                <?php else: ?>
                                    <strong style="color:#f87171;font-size:12.5px;">−<?= h(money((float)$r['amount'])) ?></strong>
                                <?php endif; ?>
                            </td>
                            <td><span style="color:var(--muted);font-size:12.5px;"><?= h($r['recorded_by_name'] ?: 'System') ?></span></td>
                            <td>
                                <?php if ($canDel): ?>
                                    <form method="post" onsubmit="return confirmDeleteExpense(event, this, <?= htmlspecialchars(json_encode((string)$r['description']), ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars(json_encode(money((float)$r['amount'])), ENT_QUOTES, 'UTF-8') ?>);" style="margin:0;">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="delete_expense">
                                        <input type="hidden" name="expense_id" value="<?= (int)$r['expense_id'] ?>">
                                        <button type="submit" class="btn-sm btn-ghost" style="color:#f87171;">Delete</button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <!-- Mobile Cards View -->
            <div class="exp-mobile-cards">
                <?php foreach ($rows as $r):
                    $canDel = in_array($user['role'], ['platform_admin', 'gym_owner'], true)
                        || ((int)$r['recorded_by'] === (int)$user['user_id']);
                ?>
                    <div class="exp-mobile-card">
                        <div class="exp-mobile-card-top">
                            <span class="badge"><?= h($r['category']) ?></span>
                            <?php if ($isStaffRestricted && (int)$r['recorded_by'] !== (int)$user['user_id']): ?>
                                <span style="color:var(--muted);font-size:14px;font-weight:700;letter-spacing:2px;">••••••</span>
                            <?php else: ?>
                                <strong style="color:#f87171;font-size:15px;">−<?= h(money((float)$r['amount'])) ?></strong>
                            <?php endif; ?>
                        </div>
                        <div class="exp-mobile-card-desc">
                            <?php $descText = (string)$r['description']; ?>
                            <?php if (strlen($descText) > 60): ?>
                                <span class="exp-desc-short"><?= h(rtrim(substr($descText, 0, 60))) ?>&hellip;</span>
                                <span class="exp-desc-full" style="display:none;"><?= h($descText) ?></span>
                                <button type="button" class="exp-see-more-btn" onclick="toggleExpenseDesc(this)">See more</button>
                            <?php else: ?>
                                <?= h($descText) ?>
                            <?php endif; ?>
                        </div>
                        <div class="exp-mobile-card-meta">
                            <span><?= h(date('M j, Y', strtotime((string)$r['expense_date']))) ?></span>
                        </div>
                        <div class="exp-mobile-card-footer">
                            <span class="exp-mobile-card-by">By <?= h($r['recorded_by_name'] ?: 'System') ?></span>
                            <?php if ($canDel): ?>
                                <form method="post" onsubmit="return confirmDeleteExpense(event, this, <?= htmlspecialchars(json_encode((string)$r['description']), ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars(json_encode(money((float)$r['amount'])), ENT_QUOTES, 'UTF-8') ?>);" style="margin:0;">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="delete_expense">
                                    <input type="hidden" name="expense_id" value="<?= (int)$r['expense_id'] ?>">
                                    <button type="submit" class="btn-sm btn-ghost" style="color:#f87171;">Delete</button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
            <?php if ($expenseCount > 0):
                $expPagParams = ['page' => 'expenses'];
                if ($gymId) $expPagParams['gym_id'] = $gymId;
                if ($isAllPreset) {
                    $expPagParams['preset'] = 'all';
                } else {
                    if ($filterFrom !== '') $expPagParams['from'] = $filterFrom;
                    if ($filterTo !== '') $expPagParams['to'] = $filterTo;
                }
                if ($filterCategory !== '') $expPagParams['category'] = $filterCategory;
                if ($search !== '') $expPagParams['q'] = $search;
                if ($perPage !== 15) $expPagParams['per_page'] = $perPage;
                $expBaseUrl = 'index.php?' . http_build_query($expPagParams);
                $makeExpPageUrl = static function (int $targetPage, ?int $overridePerPage = null) use ($expPagParams, $perPage): string {
                    $p = $expPagParams;
                    $pp = $overridePerPage ?? $perPage;
                    if ($pp !== 15) {
                        $p['per_page'] = $pp;
                    } else {
                        unset($p['per_page']);
                    }
                    $p['p'] = $targetPage;
                    return 'index.php?' . http_build_query($p);
                };
                $startItem = $offset + 1;
                $endItem = min($offset + $perPage, $expenseCount);
            ?>
                <div class="exp-pagination-bar">
                    <div class="exp-page-info">
                        Showing <strong><?= $startItem ?>&ndash;<?= $endItem ?></strong> of <strong><?= $expenseCount ?></strong> records
                    </div>
                    <div class="exp-page-controls">
                        <?php if ($expPage <= 1): ?>
                            <span class="btn-exp-page disabled" aria-disabled="true">&lsaquo;</span>
                        <?php else: ?>
                            <a href="<?= h($makeExpPageUrl($expPage - 1)) ?>" class="btn-exp-page" title="Previous page">&lsaquo;</a>
                        <?php endif; ?>

                        <?php
                        $winStart = max(1, $expPage - 2);
                        $winEnd = min($totalPages, $expPage + 2);
                        if ($winStart > 1): ?>
                            <a href="<?= h($makeExpPageUrl(1)) ?>" class="btn-exp-page">1</a>
                            <?php if ($winStart > 2): ?><span class="exp-page-ellipsis">&hellip;</span><?php endif; ?>
                        <?php endif; ?>

                        <?php for ($pi = $winStart; $pi <= $winEnd; $pi++): ?>
                            <?php if ($pi === $expPage): ?>
                                <span class="btn-exp-page active"><?= $pi ?></span>
                            <?php else: ?>
                                <a href="<?= h($makeExpPageUrl($pi)) ?>" class="btn-exp-page"><?= $pi ?></a>
                            <?php endif; ?>
                        <?php endfor; ?>

                        <?php if ($winEnd < $totalPages): ?>
                            <?php if ($winEnd < $totalPages - 1): ?><span class="exp-page-ellipsis">&hellip;</span><?php endif; ?>
                            <a href="<?= h($makeExpPageUrl($totalPages)) ?>" class="btn-exp-page"><?= $totalPages ?></a>
                        <?php endif; ?>

                        <?php if ($expPage >= $totalPages): ?>
                            <span class="btn-exp-page disabled" aria-disabled="true">&rsaquo;</span>
                        <?php else: ?>
                            <a href="<?= h($makeExpPageUrl($expPage + 1)) ?>" class="btn-exp-page" title="Next page">&rsaquo;</a>
                        <?php endif; ?>
                    </div>
                    <div class="exp-page-size-wrap">
                        <label for="expPerPageSelect" style="font-size:12px;color:var(--muted);margin-right:6px;">Per page:</label>
                        <select id="expPerPageSelect" class="exp-input" style="width:auto;height:34px;padding:4px 10px;font-size:12px;border-radius:8px;" onchange="window.location.href=this.value;">
                            <?php foreach ([8 => '8', 15 => '15', 25 => '25', 50 => '50', 100000 => 'All'] as $ppVal => $ppLabel): ?>
                                <option value="<?= h($makeExpPageUrl(1, $ppVal)) ?>" <?= $perPage === $ppVal ? 'selected' : '' ?>><?= h($ppLabel) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </section>

    <!-- Mobile FAB for Logging Expense -->
    <button type="button" class="exp-mobile-fab" onclick="document.getElementById('logExpenseModal').showModal()" title="Log Expense" aria-label="Log Expense" <?= !$tableReady ? 'disabled' : '' ?>>
        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
    </button>

    <!-- Log Expense Modal -->
    <dialog id="logExpenseModal" class="modal" style="max-width:480px;width:92%;border-radius:14px;border:1px solid var(--line);background:var(--surface);color:var(--ink);padding:0;">
        <div style="display:flex;justify-content:space-between;align-items:center;padding:16px 20px;border-bottom:1px solid var(--line);">
            <h3 style="margin:0;font-size:17px;">Log Gym Expense</h3>
            <button type="button" onclick="document.getElementById('logExpenseModal').close()" style="background:none;border:none;color:var(--muted);font-size:20px;cursor:pointer;">&times;</button>
        </div>
        <form method="post" style="padding:18px 20px;display:grid;gap:14px;">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="create_expense">
            <label class="exp-filter-group">
                Category *
                <select name="category" id="expenseCategorySelect" class="exp-input" required onchange="toggleNewExpenseCategory(this)">
                    <option value="">-- Select category --</option>
                    <?php foreach ($categories as $cat): ?>
                        <option value="<?= h($cat) ?>"><?= h($cat) ?></option>
                    <?php endforeach; ?>
                    <?php if ($canManageCategories): ?>
                        <option value="__new__">+ Add New Category...</option>
                    <?php endif; ?>
                </select>
            </label>
            <?php if ($canManageCategories): ?>
                <label class="exp-filter-group" id="newCategoryInputWrap" style="display:none;">
                    New Category Name *
                    <input type="text" name="new_category" id="newCategoryInput" class="exp-input" placeholder="e.g. Electricity, Water, Rent" maxlength="60">
                </label>
            <?php elseif (empty($categories)): ?>
                <div style="font-size:12.5px;color:#f59e0b;">No categories added yet. Ask your gym owner to add expense categories.</div>
            <?php endif; ?>
            <label class="exp-filter-group">
                Description *
                <input type="text" name="description" class="exp-input" placeholder="e.g. Monthly electricity bill, drinking water" maxlength="255" required>
            </label>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;">
                <label class="exp-filter-group">
                    Amount (₱) *
                    <input type="number" name="amount" step="0.01" min="0.01" class="exp-input" placeholder="0.00" required>
                </label>
                <label class="exp-filter-group">
                    Date *
                    <input type="date" name="expense_date" value="<?= h($todayYmd) ?>" max="<?= h($todayYmd) ?>" class="exp-input" required>
                </label>
            </div>
            <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:4px;">
                <button type="button" class="btn btn-secondary" onclick="document.getElementById('logExpenseModal').close()">Cancel</button>
                <button type="submit" class="btn btn-primary">Save Expense</button>
            </div>
        </form>
    </dialog>

    <?php if ($canManageCategories && $catTableReady): ?>
    <!-- Manage Categories Modal -->
    <dialog id="manageCategoriesModal" class="modal" style="max-width:440px;width:92%;border-radius:14px;border:1px solid var(--line);background:var(--surface);color:var(--ink);padding:0;">
        <div style="display:flex;justify-content:space-between;align-items:center;padding:16px 20px;border-bottom:1px solid var(--line);">
            <h3 style="margin:0;font-size:17px;">Expense Categories</h3>
            <button type="button" onclick="document.getElementById('manageCategoriesModal').close()" style="background:none;border:none;color:var(--muted);font-size:20px;cursor:pointer;">&times;</button>
        </div>
        <div style="padding:18px 20px;display:grid;gap:14px;">
            <form method="post" style="display:flex;gap:8px;align-items:center;">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="create_category">
                <input type="text" name="category_name" class="exp-input" placeholder="New category name..." maxlength="60" required style="flex:1;">
                <button type="submit" class="btn btn-primary" style="height:38px;white-space:nowrap;">+ Add</button>
            </form>
            <?php if (!$categoryRows): ?>
                <p style="margin:4px 0;font-size:13px;color:var(--muted);">No categories yet. Add your first category above.</p>
            <?php else: ?>
                <div style="display:grid;gap:8px;max-height:260px;overflow-y:auto;">
                    <?php foreach ($categoryRows as $cRow):
                        $canDeleteCat = in_array($user['role'], ['platform_admin', 'gym_owner'], true)
                            || ((int)($cRow['created_by'] ?? 0) === (int)$user['user_id']);
                    ?>
                        <div style="display:flex;justify-content:space-between;align-items:center;padding:8px 12px;border:1px solid var(--line);border-radius:8px;background:var(--bg);">
                            <span style="font-size:13.5px;font-weight:600;"><?= h($cRow['name']) ?></span>
                            <?php if ($canDeleteCat): ?>
                                <form method="post" onsubmit="return confirm('Remove category <?= h(addslashes($cRow['name'])) ?>?');" style="margin:0;">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="delete_category">
                                    <input type="hidden" name="category_id" value="<?= (int)$cRow['category_id'] ?>">
                                    <button type="submit" class="btn-sm btn-ghost" style="color:#f87171;">Remove</button>
                                </form>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </dialog>
    <?php endif; ?>

    <script>
    function toggleNewExpenseCategory(sel) {
        const wrap = document.getElementById('newCategoryInputWrap');
        const input = document.getElementById('newCategoryInput');
        if (!wrap || !input) return;
        const isNew = sel.value === '__new__';
        wrap.style.display = isNew ? 'grid' : 'none';
        input.required = isNew;
        if (isNew) input.focus();
    }
    function toggleExpenseDesc(btn) {
        const wrap = btn.parentElement;
        if (!wrap) return;
        const shortEl = wrap.querySelector('.exp-desc-short');
        const fullEl = wrap.querySelector('.exp-desc-full');
        if (!shortEl || !fullEl) return;
        const isExpanded = fullEl.style.display !== 'none';
        shortEl.style.display = isExpanded ? 'inline' : 'none';
        fullEl.style.display = isExpanded ? 'none' : 'inline';
        btn.textContent = isExpanded ? 'See more' : 'See less';
    }

    (function() {
        if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
        document.addEventListener('DOMContentLoaded', function() {
            document.querySelectorAll('.exp-kpi-grid .exp-kpi-value').forEach(function(el) {
                if (el.children.length > 0) return;
                const raw = (el.textContent || '').trim();
                if (!raw || raw.includes('•') || raw === '—') return;
                const match = raw.match(/^([^0-9.-]*?)([0-9][0-9,]*(?:\.[0-9]+)?)(.*)$/);
                if (!match) return;
                const prefix = match[1];
                const numStr = match[2];
                const suffix = match[3];
                const target = parseFloat(numStr.replace(/,/g, ''));
                if (!isFinite(target) || target === 0) return;
                const decMatch = numStr.split('.');
                const decimals = decMatch.length > 1 ? decMatch[1].length : 0;
                const duration = 1000;
                const start = performance.now();

                function tick(now) {
                    const progress = Math.min((now - start) / duration, 1);
                    const eased = 1 - Math.pow(1 - progress, 3);
                    const formatted = (target * eased).toLocaleString('en-US', {
                        minimumFractionDigits: decimals,
                        maximumFractionDigits: decimals
                    });
                    el.textContent = prefix + formatted + suffix;
                    if (progress < 1) {
                        requestAnimationFrame(tick);
                    } else {
                        el.textContent = raw;
                    }
                }
                requestAnimationFrame(tick);
            });
        });
    })();

    (function() {
        if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
        document.addEventListener('DOMContentLoaded', function() {
            document.querySelectorAll('.exp-kpi-grid .exp-kpi-value').forEach(function(el) {
                if (el.children.length > 0) return;
                const raw = (el.textContent || '').trim();
                if (!raw || raw.includes('•') || raw === '—') return;
                const match = raw.match(/^([^0-9.-]*?)([0-9][0-9,]*(?:\.[0-9]+)?)(.*)$/);
                if (!match) return;
                const prefix = match[1];
                const numStr = match[2];
                const suffix = match[3];
                const target = parseFloat(numStr.replace(/,/g, ''));
                if (!isFinite(target) || target === 0) return;
                const decMatch = numStr.split('.');
                const decimals = decMatch.length > 1 ? decMatch[1].length : 0;
                const duration = 550;
                const start = performance.now();

                function tick(now) {
                    const progress = Math.min((now - start) / duration, 1);
                    const eased = 1 - Math.pow(1 - progress, 3);
                    const formatted = (target * eased).toLocaleString('en-US', {
                        minimumFractionDigits: decimals,
                        maximumFractionDigits: decimals
                    });
                    el.textContent = prefix + formatted + suffix;
                    if (progress < 1) {
                        requestAnimationFrame(tick);
                    } else {
                        el.textContent = raw;
                    }
                }
                requestAnimationFrame(tick);
            });
        });
    })();
    </script>

    <style>
        .exp-see-more-btn {
            background: transparent !important;
            border: none !important;
            box-shadow: none !important;
            padding: 0 !important;
            min-height: 0 !important;
            height: auto !important;
            margin-left: 4px;
            color: var(--lime) !important;
            font-size: 12px;
            font-weight: 600;
            text-decoration: underline;
            cursor: pointer;
            font-family: inherit;
        }
        .exp-see-more-btn:hover,
        .exp-see-more-btn:focus {
            background: transparent !important;
            color: var(--ink) !important;
            box-shadow: none !important;
            transform: none !important;
        }
        .exp-header-actions {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }
        .exp-icon-btn {
            width: 38px;
            height: 38px;
            min-width: 38px;
            min-height: 38px;
            padding: 0 !important;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            border-radius: 10px;
            box-sizing: border-box;
        }
        .exp-mobile-fab {
            display: none;
        }
        .exp-mobile-cards {
            display: none;
        }
        @media (max-width: 768px) {
            .exp-desktop-table {
                display: none !important;
            }
            .exp-mobile-cards {
                display: grid;
                gap: 10px;
                margin-bottom: 14px;
            }
            .exp-mobile-card {
                background: var(--surface);
                border: 1px solid var(--line);
                border-radius: 12px;
                padding: 14px;
                display: grid;
                gap: 8px;
            }
            .exp-mobile-card-top {
                display: flex;
                justify-content: space-between;
                align-items: center;
                gap: 8px;
            }
            .exp-mobile-card-desc {
                font-size: 13.5px;
                font-weight: 600;
                color: var(--ink);
                line-height: 1.35;
                overflow-wrap: anywhere;
            }
            .exp-mobile-card-meta {
                font-size: 12px;
                color: var(--muted);
            }
            .exp-mobile-card-footer {
                display: flex;
                justify-content: space-between;
                align-items: center;
                padding-top: 8px;
                border-top: 1px solid var(--line);
            }
            .exp-mobile-card-by {
                font-size: 12px;
                color: var(--muted);
            }
            .exp-header-actions {
                width: auto;
                display: flex;
                align-items: center;
                gap: 8px;
            }
            .exp-header-actions .btn:not(.exp-icon-btn) {
                width: 100%;
                justify-content: center;
                text-align: center;
                box-sizing: border-box;
            }
            .exp-desktop-log-btn {
                display: none !important;
            }
            .exp-mobile-fab {
                display: flex;
                align-items: center;
                justify-content: center;
                position: fixed;
                bottom: calc(24px + env(safe-area-inset-bottom, 0px));
                right: calc(20px + env(safe-area-inset-right, 0px));
                width: 56px;
                height: 56px;
                border-radius: 50%;
                border: none;
                background: var(--lime);
                color: var(--bg);
                box-shadow: 0 8px 24px rgba(0, 0, 0, 0.35), 0 0 0 1px rgba(255, 255, 255, 0.15);
                cursor: pointer;
                z-index: 999;
                -webkit-tap-highlight-color: transparent;
                transition: transform 0.2s ease;
            }
            .exp-mobile-fab:active {
                transform: scale(0.92);
            }
            .exp-mobile-fab:disabled {
                opacity: 0.45;
                pointer-events: none;
            }
        }
        .exp-kpi-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 12px;
            margin-bottom: 16px;
        }
        .exp-kpi-card {
            background: var(--surface);
            border: 1px solid var(--line);
            border-radius: 12px;
            padding: 14px 16px;
            display: grid;
            gap: 4px;
        }
        .exp-kpi-label {
            font-size: 12px;
            color: var(--muted);
            font-weight: 600;
        }
        .exp-kpi-value {
            font-size: 21px;
            font-weight: 800;
            color: var(--ink);
        }
        .exp-kpi-value.is-muted {
            color: var(--muted);
            letter-spacing: 2px;
        }
        .exp-kpi-sub {
            font-size: 12px;
            color: var(--muted);
        }
        .exp-quick-pills {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            margin-bottom: 12px;
        }
        .exp-pill {
            padding: 7px 14px;
            border-radius: 999px;
            font-size: 12.5px;
            font-weight: 700;
            text-decoration: none;
            color: var(--muted);
            background: var(--surface);
            border: 1px solid var(--line);
        }
        .exp-pill.is-active {
            background: var(--lime);
            color: var(--bg);
            border-color: var(--lime);
        }
        .exp-filter-form {
            display: grid;
            grid-template-columns: 1.8fr 1.2fr 1fr 1fr auto;
            gap: 12px;
            align-items: end;
            padding: 14px;
            background: var(--surface);
            border: 1px solid var(--line);
            border-radius: 12px;
            margin-bottom: 18px;
        }
        .exp-filter-group {
            display: grid;
            gap: 6px;
            font-size: 12px;
            font-weight: 600;
            color: var(--muted);
        }
        .exp-input {
            width: 100%;
            height: 38px;
            box-sizing: border-box;
            padding: 8px 11px;
            border-radius: 8px;
            border: 1px solid var(--line);
            background: var(--bg);
            color: var(--ink);
            font-size: 13px;
            font-family: inherit;
        }
        @media (max-width: 860px) {
            .exp-kpi-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
            .exp-filter-form {
                grid-template-columns: 1fr 1fr;
            }
            .exp-filter-form > :first-child {
                grid-column: span 2;
            }
            .exp-filter-actions {
                grid-column: span 2;
            }
            .exp-filter-actions .btn {
                width: 100%;
            }
        }
        .flatpickr-calendar {
            background: var(--panel);
            border: 1px solid var(--line);
            box-shadow: 0 12px 30px rgba(0, 0, 0, 0.25);
        }
        .flatpickr-months .flatpickr-month,
        .flatpickr-current-month .flatpickr-monthDropdown-months,
        span.flatpickr-weekday {
            background: var(--panel);
            color: var(--ink);
        }
        .flatpickr-months .flatpickr-prev-month svg,
        .flatpickr-months .flatpickr-next-month svg {
            fill: var(--ink);
        }
        .flatpickr-day {
            color: var(--ink);
        }
        .flatpickr-day:hover,
        .flatpickr-day:focus {
            background: var(--surface);
            border-color: var(--line);
        }
        .flatpickr-day.selected,
        .flatpickr-day.selected:hover {
            background: var(--lime);
            border-color: var(--lime);
            color: var(--lime-contrast, #080b0d);
            font-weight: 700;
        }
        .flatpickr-day.today {
            border-color: var(--lime);
        }
        .flatpickr-day.flatpickr-disabled,
        .flatpickr-day.prevMonthDay,
        .flatpickr-day.nextMonthDay {
            color: var(--muted);
            opacity: 0.4;
        }
        .exp-pagination-bar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 12px;
            margin-top: 18px;
            padding: 14px 18px;
            background: var(--panel);
            border: 1px solid var(--line);
            border-radius: 12px;
        }
        .exp-page-info {
            font-size: 13px;
            color: var(--muted);
            font-weight: 500;
        }
        .exp-page-info strong {
            color: var(--ink);
            font-weight: 700;
        }
        .exp-page-controls {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            user-select: none;
        }
        .btn-exp-page {
            min-width: 36px;
            height: 36px;
            padding: 0 10px;
            border-radius: 8px;
            border: 1px solid var(--line);
            background: var(--panel-soft, var(--surface));
            color: var(--ink);
            font-size: 13px;
            font-weight: 600;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            transition: all 0.2s cubic-bezier(0.16, 1, 0.3, 1);
            text-decoration: none;
            line-height: 1;
        }
        .btn-exp-page:hover:not(.disabled):not(.active) {
            border-color: var(--lime);
            color: var(--lime);
            background: color-mix(in srgb, var(--lime) 12%, var(--panel-soft, var(--surface)));
            transform: translateY(-1px);
        }
        .btn-exp-page.active {
            background: var(--lime) !important;
            color: var(--lime-contrast, #0b0e14) !important;
            border-color: var(--lime) !important;
            font-weight: 800 !important;
            box-shadow: 0 2px 10px color-mix(in srgb, var(--lime) 35%, transparent);
            cursor: default;
            transform: none;
        }
        .btn-exp-page.disabled {
            opacity: 0.35;
            cursor: not-allowed;
            pointer-events: none;
        }
        .exp-page-ellipsis {
            min-width: 24px;
            height: 36px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            color: var(--muted);
            font-weight: 700;
            font-size: 13px;
            letter-spacing: 0.08em;
        }
        .exp-page-size-wrap {
            display: inline-flex;
            align-items: center;
        }
        @media (max-width: 768px) {
            .exp-pagination-bar {
                justify-content: center;
                flex-direction: column;
                gap: 12px;
                text-align: center;
            }
            .exp-page-controls { order: 1; }
            .exp-page-info { order: 2; }
            .exp-page-size-wrap { order: 3; }
        }
    </style>
    <script src="<?= h(asset_url('js/flatpickr.min.js')) ?>"></script>
    <script>
    document.addEventListener('DOMContentLoaded', function () {
        if (typeof flatpickr === 'undefined') return;
        const todayStr = <?= json_encode($todayYmd) ?>;
        const fromEl = document.getElementById('expFilterFrom');
        const toEl = document.getElementById('expFilterTo');
        if (!fromEl || !toEl) return;

        let toPicker = null;
        const fromPicker = flatpickr(fromEl, {
            dateFormat: 'Y-m-d',
            altInput: true,
            altFormat: 'm/d/Y',
            altInputClass: 'exp-input',
            maxDate: toEl.value || todayStr,
            onChange: function (selectedDates, dateStr) {
                if (toPicker) {
                    toPicker.set('minDate', dateStr || null);
                }
            }
        });

        toPicker = flatpickr(toEl, {
            dateFormat: 'Y-m-d',
            altInput: true,
            altFormat: 'm/d/Y',
            altInputClass: 'exp-input',
            minDate: fromEl.value || null,
            maxDate: todayStr,
            onChange: function (selectedDates, dateStr) {
                if (fromPicker) {
                    fromPicker.set('maxDate', dateStr || todayStr);
                }
            }
        });
    });

    function confirmDeleteExpense(e, form, desc, amount) {
        if (e) e.preventDefault();
        if (typeof Swal === 'undefined') {
            if (confirm('Delete this expense entry?')) {
                form.submit();
            }
            return false;
        }
        const safeDesc = (desc || 'this expense').length > 60 ? (desc || '').slice(0, 60) + '...' : (desc || 'this expense');
        Swal.fire({
            title: 'Delete Expense?',
            text: `Remove "${safeDesc}" (${amount || ''})? This cannot be undone.`,
            icon: 'warning',
            showCancelButton: true,
            confirmButtonText: 'Yes, Delete',
            cancelButtonText: 'Cancel',
            confirmButtonColor: '#ef4444',
            cancelButtonColor: 'var(--line)',
            background: 'var(--panel)',
            color: 'var(--ink)'
        }).then((result) => {
            if (result.isConfirmed) {
                form.submit();
            }
        });
        return false;
    }
    </script>
    <?php
    render_footer();
}
