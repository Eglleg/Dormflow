<?php
/**
 * ============================================================
 * DormFlow — Expenses, refunds and deposit deductions (the "ledger")
 * ------------------------------------------------------------
 * Until now DormFlow recorded money coming IN (payments, bills) but nothing going OUT, so the Financial
 * summary had to say "Not available" for refunds, expenses and profit. This file adds a small, strict
 * record of money going out:
 *
 *   expense    money the dorm spent (utilities, salaries, repairs, supplies, fees...)
 *   refund     money handed back to a tenant (deposit, advance payment, overpayment...)
 *   deduction  part of a tenant's deposit the dorm keeps (damage, cleaning, unpaid charges...)
 *
 * Rules enforced here, on the server, whatever the browser sends:
 *   - Only Superadmin and Dorm Admin can record or void; System Admin can read.
 *   - Entries are never edited or deleted. A mistake is VOIDED with a reason; the row stays for the audit trail.
 *   - A deposit refund or a deduction can never exceed the deposit the tenant actually holds.
 *   - Amounts are positive, at most 2 decimals, at most MAX_PAYMENT_AMOUNT. Dates cannot be in the future.
 *   - Every change is written to the audit log. Money columns are DECIMAL, never floating point.
 *   - Double clicks / double submits do not create duplicates.
 * Migration is non-destructive (creates one table if it is missing).
 * ============================================================
 */

require_once __DIR__ . '/db.php';

class LedgerError extends Exception {}

/* ---------------- definitions ---------------- */

function ledger_view_roles(): array  { return ['superadmin', 'system_admin', 'dorm_admin']; }
function ledger_write_roles(): array { return ['superadmin', 'dorm_admin']; }

/** entry type => label */
function ledger_types(): array { return ['expense' => 'Expense', 'refund' => 'Refund', 'deduction' => 'Deposit deduction']; }

/** type => [category key => label]. Keys are unique across types so one filter can list them all. */
function ledger_categories(): array
{
    return [
        'expense' => [
            'utilities' => 'Utilities paid by the dorm', 'salaries' => 'Salaries & wages', 'repairs' => 'Repairs & maintenance',
            'supplies' => 'Supplies & cleaning', 'taxes_fees' => 'Taxes, permits & fees', 'other_expense' => 'Other expense',
        ],
        'refund' => [
            'deposit_refund' => 'Deposit refund', 'advance_refund' => 'Advance payment refund',
            'overpayment' => 'Overpayment refund', 'other_refund' => 'Other refund',
        ],
        'deduction' => [
            'damage' => 'Damage', 'cleaning' => 'Cleaning', 'unpaid_charges' => 'Unpaid charges', 'other_deduction' => 'Other deduction',
        ],
    ];
}
function ledger_all_categories(): array
{
    $out = [];
    foreach (ledger_categories() as $list) foreach ($list as $k => $v) $out[$k] = $v;
    return $out;
}
/** SQL CASE that turns a category key column into its label (constants only, so it is safe to inline). */
function ledger_category_label_sql(string $col): string
{
    $parts = [];
    foreach (ledger_all_categories() as $k => $v) $parts[] = "WHEN '" . $k . "' THEN '" . str_replace("'", "''", $v) . "'";
    return "(CASE $col " . implode(' ', $parts) . " ELSE $col END)";
}
function ledger_type_label_sql(string $col): string
{
    $parts = [];
    foreach (ledger_types() as $k => $v) $parts[] = "WHEN '" . $k . "' THEN '" . str_replace("'", "''", $v) . "'";
    return "(CASE $col " . implode(' ', $parts) . " ELSE $col END)";
}
/** True when this entry reduces the deposit a tenant holds. */
function ledger_reduces_deposit(string $type, string $category): bool
{
    return $type === 'deduction' || ($type === 'refund' && $category === 'deposit_refund');
}
/** SQL condition (table alias e) for the same rule. */
function ledger_reduces_deposit_sql(string $a = 'e'): string
{
    return "($a.entry_type = 'deduction' OR ($a.entry_type = 'refund' AND $a.category = 'deposit_refund'))";
}

/* ---------------- migration ---------------- */

function ledger_migrate(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        if (!db()->query("SHOW TABLES LIKE 'finance_entries'")->fetch()) {
            db()->exec("CREATE TABLE `finance_entries` (
                `entry_id`    INT AUTO_INCREMENT PRIMARY KEY,
                `entry_type`  ENUM('expense','refund','deduction') NOT NULL,
                `category`    VARCHAR(40) NOT NULL,
                `amount`      DECIMAL(12,2) NOT NULL,
                `entry_date`  DATE NOT NULL,
                `tenant_id`   INT DEFAULT NULL,
                `payee`       VARCHAR(120) DEFAULT NULL,
                `reference_no` VARCHAR(60) DEFAULT NULL,
                `description` VARCHAR(255) NOT NULL,
                `recorded_by` INT DEFAULT NULL,
                `created_at`  DATETIME DEFAULT CURRENT_TIMESTAMP,
                `voided_at`   DATETIME DEFAULT NULL,
                `voided_by`   INT DEFAULT NULL,
                `void_reason` VARCHAR(255) DEFAULT NULL,
                INDEX `idx_fe_date` (`entry_date`),
                INDEX `idx_fe_type_void` (`entry_type`, `voided_at`),
                INDEX `idx_fe_tenant` (`tenant_id`, `voided_at`),
                INDEX `idx_fe_category` (`category`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }
        // Foreign keys: history is never lost if an account is removed (SET NULL).
        require_once __DIR__ . '/enhancements.php';
        enh_add_fk('finance_entries', 'fk_fe_tenant',   'tenant_id',   'users', 'user_id', 'SET NULL');
        enh_add_fk('finance_entries', 'fk_fe_recorder', 'recorded_by', 'users', 'user_id', 'SET NULL');
        enh_add_fk('finance_entries', 'fk_fe_voider',   'voided_by',   'users', 'user_id', 'SET NULL');
    } catch (Throwable $e) { error_log('DormFlow migration finance_entries: ' . $e->getMessage()); }
}

/* ---------------- validation helpers ---------------- */

function ledger_err(string $m, int $code = 422): LedgerError { return new LedgerError($m, $code); }

function ledger_tx(callable $fn)
{
    $pdo = db();
    $pdo->beginTransaction();
    try { $r = $fn($pdo); $pdo->commit(); return $r; }
    catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}

function ledger_amount($v): float
{
    if (is_string($v)) $v = trim($v);
    if ($v === null || $v === '' || !is_numeric($v)) throw ledger_err('Enter the amount as a number.');
    $f = (float)$v;
    if (!is_finite($f) || $f <= 0) throw ledger_err('The amount must be greater than zero.');
    if (abs($f * 100 - round($f * 100)) > 0.000001) throw ledger_err('The amount can have at most 2 decimal places.');
    if ($f > MAX_PAYMENT_AMOUNT) throw ledger_err('The amount is too large (maximum ₱' . number_format(MAX_PAYMENT_AMOUNT) . ' per entry).');
    return round($f, 2);
}

function ledger_date($v): string
{
    $v = is_string($v) ? trim($v) : '';
    $d = DateTime::createFromFormat('!Y-m-d', $v);
    if (!$d || $d->format('Y-m-d') !== $v) throw ledger_err('Choose a valid date.');
    if ($v < '2000-01-01') throw ledger_err('That date is too far in the past.');
    $today = (string)db()->query('SELECT CURDATE()')->fetchColumn();   // MySQL clock, same one the reports use
    if ($v > $today) throw ledger_err('The date cannot be in the future.');
    return $v;
}

function ledger_text($v, int $max, bool $required = false, int $min = 0, string $what = 'This field'): ?string
{
    $s = is_scalar($v) ? trim((string)$v) : '';
    $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $s) ?? '';
    if ($s === '') {
        if ($required) throw ledger_err("$what is required.");
        return null;
    }
    if ($min > 0 && mb_strlen($s) < $min) throw ledger_err("$what must be at least $min characters.");
    if (mb_strlen($s) > $max) throw ledger_err("$what is too long (maximum $max characters).");
    return $s;
}

/** Deposit currently held for a tenant: deposits received, minus deposit used on bills, refunds and deductions (voided ones ignored). */
function ledger_deposit_held(PDO $pdo, int $tenantId): float
{
    $s = $pdo->prepare("SELECT COALESCE(SUM(CASE WHEN payment_type = 'deposit' THEN amount WHEN payment_type = 'deposit_used' THEN -amount ELSE 0 END), 0)
                        FROM payments WHERE tenant_id = ? AND status = 'PAID' AND payment_type IN ('deposit','deposit_used')");
    $s->execute([$tenantId]);
    $held = (float)$s->fetchColumn();
    $s = $pdo->prepare('SELECT COALESCE(SUM(e.amount), 0) FROM finance_entries e WHERE e.tenant_id = ? AND e.voided_at IS NULL AND ' . ledger_reduces_deposit_sql('e'));
    $s->execute([$tenantId]);
    return round($held - (float)$s->fetchColumn(), 2);
}

/* ---------------- actions ---------------- */

function ledger_options(array $me): void
{
    $pdo = db();
    $tenants = $pdo->query("SELECT u.user_id, u.user_code, u.full_name,
            ROUND(COALESCE(d.held, 0) - COALESCE(o.out_amt, 0), 2) AS deposit_held
        FROM users u
        LEFT JOIN (SELECT tenant_id, SUM(CASE WHEN payment_type = 'deposit' THEN amount WHEN payment_type = 'deposit_used' THEN -amount ELSE 0 END) AS held
                   FROM payments WHERE status = 'PAID' AND payment_type IN ('deposit','deposit_used') GROUP BY tenant_id) d ON d.tenant_id = u.user_id
        LEFT JOIN (SELECT e.tenant_id, SUM(e.amount) AS out_amt FROM finance_entries e
                   WHERE e.voided_at IS NULL AND e.tenant_id IS NOT NULL AND " . ledger_reduces_deposit_sql('e') . " GROUP BY e.tenant_id) o ON o.tenant_id = u.user_id
        WHERE u.role = 'tenant' AND u.user_code NOT LIKE 'DELETED-%' ORDER BY u.full_name, u.user_id LIMIT 5000")->fetchAll();
    foreach ($tenants as &$t) { $t['user_id'] = (int)$t['user_id']; $t['deposit_held'] = (float)$t['deposit_held']; }
    unset($t);
    ok([
        'types' => ledger_types(), 'categories' => ledger_categories(), 'tenants' => $tenants,
        'can_write' => in_array($me['role'], ledger_write_roles(), true),
    ]);
}

function ledger_csv(string $k, ?array $allowed = null, ?string $mode = null): array
{
    $raw = $_GET[$k] ?? '';
    if (!is_scalar($raw)) throw ledger_err("Invalid filter '$k'.", 400);
    $raw = trim((string)$raw);
    if ($raw === '') return [];
    if (strlen($raw) > 4000) throw ledger_err("The filter '$k' is too long.", 400);
    $out = [];
    foreach (explode(',', $raw) as $v) {
        $v = trim($v);
        if ($v === '') continue;
        if ($mode === 'int') { if (!ctype_digit($v) || strlen($v) > 10) throw ledger_err("Invalid value for '$k'.", 400); $v = (string)(int)$v; }
        elseif ($allowed !== null && !in_array($v, $allowed, true)) throw ledger_err("Invalid value for '$k'.", 400);
        $out[$v] = true;
        if (count($out) > 500) throw ledger_err("Too many values for '$k'.", 400);
    }
    return array_keys($out);
}

function ledger_date_filter(string $k): ?string
{
    $v = isset($_GET[$k]) && is_scalar($_GET[$k]) ? trim((string)$_GET[$k]) : '';
    if ($v === '') return null;
    $d = DateTime::createFromFormat('!Y-m-d', $v);
    if (!$d || $d->format('Y-m-d') !== $v) throw ledger_err('Invalid date filter.', 400);
    return $v;
}

function ledger_list(array $me): void
{
    $pdo = db();
    $where = []; $args = [];
    $types = ledger_csv('type', array_keys(ledger_types()));
    if ($types) { $where[] = 'e.entry_type IN (' . implode(',', array_fill(0, count($types), '?')) . ')'; array_push($args, ...$types); }
    $cats = ledger_csv('category', array_keys(ledger_all_categories()));
    if ($cats) { $where[] = 'e.category IN (' . implode(',', array_fill(0, count($cats), '?')) . ')'; array_push($args, ...$cats); }
    $tens = ledger_csv('tenant_id', null, 'int');
    if ($tens) { $where[] = 'e.tenant_id IN (' . implode(',', array_fill(0, count($tens), '?')) . ')'; array_push($args, ...array_map('intval', $tens)); }
    $sts = ledger_csv('status', ['active', 'voided']);
    if ($sts && count($sts) === 1) $where[] = $sts[0] === 'voided' ? 'e.voided_at IS NOT NULL' : 'e.voided_at IS NULL';
    $from = ledger_date_filter('from'); $to = ledger_date_filter('to');
    if ($from !== null && $to !== null && $from > $to) throw ledger_err('"From" is after "To".', 400);
    if ($from !== null) { $where[] = 'e.entry_date >= ?'; $args[] = $from; }
    if ($to !== null)   { $where[] = 'e.entry_date <= ?'; $args[] = $to; }
    $q = isset($_GET['q']) && is_scalar($_GET['q']) ? trim((string)$_GET['q']) : '';
    if (mb_strlen($q) > 80) throw ledger_err('The search is too long.', 400);
    if ($q !== '') {
        $like = '%' . addcslashes($q, '\\%_') . '%';
        $cols = ["CONCAT('LED-', LPAD(e.entry_id, 5, '0'))", 'e.description', 'e.payee', 'e.reference_no', 't.full_name', 't.user_code',
                 ledger_category_label_sql('e.category'), 'CAST(e.amount AS CHAR)'];
        $where[] = '(' . implode(' OR ', array_map(fn($c) => "$c LIKE ?", $cols)) . ')';
        foreach ($cols as $_) $args[] = $like;
    }
    $W = $where ? implode(' AND ', $where) : '1=1';
    $from_sql = 'finance_entries e LEFT JOIN users t ON t.user_id = e.tenant_id LEFT JOIN users rb ON rb.user_id = e.recorded_by LEFT JOIN users vb ON vb.user_id = e.voided_by';

    $perPage = (int)($_GET['per_page'] ?? 50); if (!in_array($perPage, [25, 50, 100, 200], true)) $perPage = 50;
    $c = $pdo->prepare("SELECT COUNT(*) FROM $from_sql WHERE $W"); $c->execute($args);
    $total = (int)$c->fetchColumn();
    $pages = max(1, (int)ceil($total / $perPage));
    $page = min(max(1, (int)($_GET['page'] ?? 1)), $pages);
    $off = ($page - 1) * $perPage;

    $s = $pdo->prepare("SELECT e.entry_id, e.entry_type, e.category, e.amount, e.entry_date, e.tenant_id, t.full_name AS tenant_name, t.user_code AS tenant_code,
            e.payee, e.reference_no, e.description, rb.full_name AS recorded_by_name, e.created_at, e.voided_at, vb.full_name AS voided_by_name, e.void_reason
        FROM $from_sql WHERE $W ORDER BY e.entry_date DESC, e.entry_id DESC LIMIT $perPage OFFSET $off");
    $s->execute($args);
    $labels = ledger_all_categories(); $tl = ledger_types();
    $items = [];
    foreach ($s->fetchAll() as $r) {
        $items[] = [
            'id' => (int)$r['entry_id'], 'ref' => 'LED-' . str_pad((string)$r['entry_id'], 5, '0', STR_PAD_LEFT),
            'type' => $r['entry_type'], 'type_label' => $tl[$r['entry_type']] ?? $r['entry_type'],
            'category' => $r['category'], 'category_label' => $labels[$r['category']] ?? $r['category'],
            'amount' => round((float)$r['amount'], 2), 'date' => $r['entry_date'],
            'tenant_id' => $r['tenant_id'] === null ? null : (int)$r['tenant_id'], 'tenant_name' => $r['tenant_name'], 'tenant_code' => $r['tenant_code'],
            'payee' => $r['payee'], 'reference_no' => $r['reference_no'], 'description' => $r['description'],
            'recorded_by' => $r['recorded_by_name'], 'created_at' => $r['created_at'],
            'status' => $r['voided_at'] === null ? 'active' : 'voided', 'voided_at' => $r['voided_at'], 'voided_by' => $r['voided_by_name'], 'void_reason' => $r['void_reason'],
        ];
    }
    // Totals for the WHOLE filtered set (not just this page). Voided entries never count.
    $t = $pdo->prepare("SELECT
            COALESCE(SUM(CASE WHEN e.voided_at IS NULL AND e.entry_type = 'expense'   THEN e.amount END), 0) AS expenses,
            COALESCE(SUM(CASE WHEN e.voided_at IS NULL AND e.entry_type = 'refund'    THEN e.amount END), 0) AS refunds,
            COALESCE(SUM(CASE WHEN e.voided_at IS NULL AND e.entry_type = 'deduction' THEN e.amount END), 0) AS deductions,
            COALESCE(SUM(CASE WHEN e.voided_at IS NOT NULL THEN 1 ELSE 0 END), 0) AS voided_n
        FROM $from_sql WHERE $W");
    $t->execute($args); $sum = $t->fetch();
    ok([
        'items' => $items, 'total' => $total, 'page' => $page, 'pages' => $pages, 'per_page' => $perPage,
        'summary' => ['expenses' => round((float)$sum['expenses'], 2), 'refunds' => round((float)$sum['refunds'], 2),
                      'deductions' => round((float)$sum['deductions'], 2), 'voided' => (int)$sum['voided_n']],
    ]);
}

function ledger_create(array $me): void
{
    $type = (string)p('entry_type', '');
    $cats = ledger_categories();
    if (!isset($cats[$type])) throw ledger_err('Choose what kind of entry this is.');
    $cat = (string)p('category', '');
    if (!isset($cats[$type][$cat])) throw ledger_err('Choose a category that belongs to this kind of entry.');
    $amount = ledger_amount(p('amount'));
    $date = ledger_date(p('entry_date'));
    $desc = ledger_text(p('description'), 255, true, 3, 'The description');
    $payee = ledger_text(p('payee'), 120);
    $refno = ledger_text(p('reference_no'), 60);
    $tenantId = $type === 'expense' ? 0 : (int)p('tenant_id', 0);
    if ($type !== 'expense' && $tenantId < 1) throw ledger_err('Choose the tenant this ' . ($type === 'refund' ? 'refund' : 'deduction') . ' is for.');

    $id = ledger_tx(function (PDO $pdo) use ($me, $type, $cat, $amount, $date, $desc, $payee, $refno, $tenantId) {
        $tenantCode = null;
        if ($tenantId > 0) {
            // Lock the tenant row so two administrators cannot both spend the same deposit.
            $u = $pdo->prepare("SELECT user_id, user_code, role FROM users WHERE user_id = ? FOR UPDATE");
            $u->execute([$tenantId]);
            $row = $u->fetch();
            if (!$row || $row['role'] !== 'tenant') throw ledger_err('That tenant was not found.', 404);
            $tenantCode = $row['user_code'];
            if (ledger_reduces_deposit($type, $cat)) {
                $held = ledger_deposit_held($pdo, $tenantId);
                if ($amount > $held + 0.004) {
                    throw ledger_err($held <= 0
                        ? 'This tenant has no deposit held, so a deposit refund or deduction is not possible.'
                        : 'Only ₱' . number_format($held, 2) . ' of deposit is held for this tenant. The amount cannot be more than that.', 409);
                }
            }
        }
        // Double-click / double-submit guard: the same entry by the same person in the last 10 seconds is the same entry.
        $d = $pdo->prepare('SELECT entry_id FROM finance_entries WHERE entry_type = ? AND category = ? AND amount = ? AND entry_date = ? AND recorded_by = ?
                            AND COALESCE(tenant_id, 0) = ? AND description = ? AND created_at > (NOW() - INTERVAL 10 SECOND) AND voided_at IS NULL LIMIT 1');
        $d->execute([$type, $cat, $amount, $date, $me['user_id'], $tenantId, $desc]);
        if ($dup = $d->fetch()) return (int)$dup['entry_id'];

        $pdo->prepare('INSERT INTO finance_entries (entry_type, category, amount, entry_date, tenant_id, payee, reference_no, description, recorded_by)
                       VALUES (?,?,?,?,?,?,?,?,?)')
            ->execute([$type, $cat, $amount, $date, $tenantId > 0 ? $tenantId : null, $payee, $refno, $desc, $me['user_id']]);
        $nid = (int)$pdo->lastInsertId();
        log_audit($me['user_id'], 'LEDGER_ADD', "LED-" . str_pad((string)$nid, 5, '0', STR_PAD_LEFT) . " $type/$cat ₱" . number_format($amount, 2) . ' on ' . $date . ($tenantCode ? " for $tenantCode" : ''));
        return $nid;
    });
    ok(['message' => 'Entry saved', 'id' => $id]);
}

function ledger_void(array $me): void
{
    $id = (int)p('entry_id', 0);
    if ($id < 1) throw ledger_err('Choose an entry to void.');
    $reason = ledger_text(p('reason'), 255, true, 3, 'The reason');
    ledger_tx(function (PDO $pdo) use ($me, $id, $reason) {
        $s = $pdo->prepare('SELECT entry_id, entry_type, category, amount, voided_at FROM finance_entries WHERE entry_id = ? FOR UPDATE');
        $s->execute([$id]);
        $e = $s->fetch();
        if (!$e) throw ledger_err('That entry was not found.', 404);
        if ($e['voided_at'] !== null) throw ledger_err('That entry is already voided.', 409);
        $pdo->prepare('UPDATE finance_entries SET voided_at = NOW(), voided_by = ?, void_reason = ? WHERE entry_id = ? AND voided_at IS NULL')
            ->execute([$me['user_id'], $reason, $id]);
        log_audit($me['user_id'], 'LEDGER_VOID', 'LED-' . str_pad((string)$id, 5, '0', STR_PAD_LEFT) . " ({$e['entry_type']}/{$e['category']} ₱" . number_format((float)$e['amount'], 2) . "): $reason");
    });
    ok(['message' => 'Entry voided']);
}

/* ---------------- HTTP dispatch ---------------- */

function ledger_dispatch(string $action): void
{
    $routes = [
        'ledger_options' => ['GET',  'ledger_view_roles',  'ledger_options'],
        'ledger_list'    => ['GET',  'ledger_view_roles',  'ledger_list'],
        'ledger_create'  => ['POST', 'ledger_write_roles', 'ledger_create'],
        'ledger_void'    => ['POST', 'ledger_write_roles', 'ledger_void'],
    ];
    if (!isset($routes[$action])) return;
    [$method, $rolesFn, $fn] = $routes[$action];
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== $method) { header('Allow: ' . $method); fail('Method not allowed.', 405); }
    $me = require_role($rolesFn());
    try {
        $fn($me);
    } catch (LedgerError $e) {
        $c = (int)$e->getCode();
        fail($e->getMessage(), ($c >= 400 && $c < 600) ? $c : 400);
    } catch (Throwable $e) {
        error_log('DormFlow ledger error [' . $action . ']: ' . $e->getMessage());
        fail(is_local_request() ? ('Server error: ' . $e->getMessage()) : 'Server error. Please try again.', 500);
    }
    exit;
}
