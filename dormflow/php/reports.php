<?php
/**
 * ============================================================
 * DormFlow — Reports Panel backend
 * ------------------------------------------------------------
 * READ-ONLY. Every action here only runs SELECT statements
 * (plus a one-time, idempotent CREATE INDEX on first use).
 * Nothing in this file inserts, updates or deletes operational rows.
 *
 * Actions (all GET, all require an approved admin session):
 *   reports_meta    what the signed-in role may open + filter options
 *   reports_run     summary cards + charts + one page of detail rows
 *   reports_export  real .xlsx workbook of the SAME filtered records
 *
 * Design rules
 *  - Every query is parameterised (unique named placeholders).
 *  - Sort columns / directions / statuses / categories are allow-listed.
 *  - Date filters are half-open  [start, next-day-after-end)  so the
 *    whole end date is included.
 *  - Cards, charts, table and export all use the same FROM / WHERE.
 *  - One row per entity: joins are one-to-one (primary-key lookups or
 *    pre-aggregated derived tables) so totals cannot be inflated.
 * ============================================================
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/xlsx_writer.php';
require_once __DIR__ . '/ledger.php';

const REP_ADMIN = ['superadmin', 'system_admin', 'dorm_admin'];

class RepError extends Exception {}

/** Collects bound values under unique placeholder names (order independent). */
class RepQ
{
    public $args = [];
    private $n = 0;
    public function b($v): string { $k = ':r' . (++$this->n); $this->args[$k] = $v; return $k; }
}

/* ============================================================
 * Small helpers
 * ============================================================ */

function rep_now(): array
{
    static $c = null;
    if ($c === null) {
        $r = db()->query('SELECT NOW() AS n, CURDATE() AS d')->fetch();
        $c = ['now' => $r['n'], 'today' => $r['d']];
    }
    return $c;
}

/**
 * Executes SQL that uses :rN placeholders. Native prepared statements do not allow one named
 * placeholder to appear twice, so each occurrence is rewritten to a positional "?" and its value
 * is supplied in order of appearance. A placeholder that is not in the SQL is simply not sent.
 */
function rep_exec(string $sql, RepQ $q): PDOStatement
{
    $ordered = [];
    $sql2 = preg_replace_callback('/:r\d+/', function ($m) use (&$ordered, $q) {
        if (!array_key_exists($m[0], $q->args)) throw new LogicException('Unbound report parameter ' . $m[0]);
        $ordered[] = $q->args[$m[0]];
        return '?';
    }, $sql);
    $s = db()->prepare($sql2);
    $s->execute($ordered);
    return $s;
}

function rep_all(string $sql, RepQ $q): array
{
    return rep_exec($sql, $q)->fetchAll();
}

function rep_one(string $sql, RepQ $q): array
{
    $rows = rep_all($sql, $q);
    return $rows ? $rows[0] : [];
}

function rep_str(array $in, string $k, int $max = 60): string
{
    $v = (isset($in[$k]) && is_scalar($in[$k])) ? trim((string)$in[$k]) : '';
    if (strlen($v) > $max) throw new RepError("The filter '$k' is too long.");
    return $v;
}

function rep_int(array $in, string $k): int
{
    $v = rep_str($in, $k, 12);
    if ($v === '') return 0;
    if (!ctype_digit($v)) throw new RepError("Invalid value for '$k'.");
    return (int)$v;
}

/** Splits a multi-value filter ("a,b,c") into clean unique values; checks each against $allowed when given. */
function rep_list(array $in, string $k, ?array $allowed = null): array
{
    $raw = (isset($in[$k]) && is_scalar($in[$k])) ? trim((string)$in[$k]) : '';
    if ($raw === '') return [];
    if (strlen($raw) > 1500) throw new RepError("The filter '$k' is too long.");
    $out = [];
    foreach (explode(',', $raw) as $v) {
        $v = trim($v);
        if ($v === '') continue;
        if (strlen($v) > 60) throw new RepError("Invalid value for '$k'.");
        if ($allowed !== null && !in_array($v, $allowed, true)) throw new RepError("Invalid value for '$k'.");
        $out[$v] = true;
    }
    if (count($out) > 60) throw new RepError("Too many values for '$k'.");
    return array_map('strval', array_keys($out));
}

/** An optional money amount such as 1500 or 1500.50 (null = not set). Never negative, at most 2 decimals. */
function rep_decimal(array $in, string $k): ?string
{
    $raw = (isset($in[$k]) && is_scalar($in[$k])) ? trim((string)$in[$k]) : '';
    if ($raw === '') return null;
    if (!preg_match('/^\d{1,9}(\.\d{1,2})?$/', $raw)) throw new RepError('Enter the amount as a plain number such as 1500 or 1500.50.');
    return $raw;
}

/** Optional "amount from / to" filter on a money column (both ends inclusive). */
function rep_apply_amount_range(RepQ $q, array &$where, array &$ap, array $in, string $expr, string $label): void
{
    $min = rep_decimal($in, 'amount_min'); $max = rep_decimal($in, 'amount_max');
    if ($min === null && $max === null) return;
    if ($min !== null && $max !== null && (float)$min > (float)$max) throw new RepError('The minimum amount must not be more than the maximum amount.');
    if ($min !== null) $where[] = "$expr >= " . $q->b($min);
    if ($max !== null) $where[] = "$expr <= " . $q->b($max);
    $fmt = fn($v) => 'PHP ' . number_format((float)$v, 2);
    $ap[] = [$label, $min !== null && $max !== null ? $fmt($min) . ' to ' . $fmt($max) : ($min !== null ? 'at least ' . $fmt($min) : 'at most ' . $fmt($max))];
}

/** One or more allowed values, returned as a normalised comma list ('' = no filter). */
function rep_enum(array $in, string $k, ?array $allowed = null): string
{
    return implode(',', rep_list($in, $k, $allowed));
}

/** One or more whole numbers, returned as a comma list ('' = no filter). */
function rep_ints(array $in, string $k): string
{
    $vals = rep_list($in, $k);
    foreach ($vals as $v) if (!ctype_digit($v)) throw new RepError("Invalid value for '$k'.");
    return implode(',', array_map('intval', $vals));
}

/** "expr = ?" for one value, "expr IN (?, ?)" for several. All values are bound parameters. */
function rep_in(RepQ $q, string $expr, string $csv): string
{
    $vals = explode(',', $csv);
    if (count($vals) === 1) return $expr . ' = ' . $q->b($vals[0]);
    return $expr . ' IN (' . implode(', ', array_map(fn($v) => $q->b($v), $vals)) . ')';
}

function rep_date_str(string $v, string $what): string
{
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $v);
    $e = DateTimeImmutable::getLastErrors();
    if (!$d || ($e && ($e['warning_count'] || $e['error_count'])) || $d->format('Y-m-d') !== $v) {
        throw new RepError("Invalid $what date. Use YYYY-MM-DD.");
    }
    return $v;
}

function rep_month_first(string $v, string $what): DateTimeImmutable
{
    if (!preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $v)) throw new RepError("Invalid $what. Use YYYY-MM.");
    return new DateTimeImmutable($v . '-01');
}

/* ============================================================
 * Period handling (half-open ranges)
 * ============================================================ */

function rep_period_make(string $key, ?DateTimeImmutable $f, ?DateTimeImmutable $t, string $label): array
{
    return [
        'key'      => $key,
        'from'     => $f ? $f->format('Y-m-d') : null,
        'to'       => $t ? $t->format('Y-m-d') : null,
        'end_excl' => $t ? $t->modify('+1 day')->format('Y-m-d') : null,
        'label'    => $label,
    ];
}

function rep_period_label_range(DateTimeImmutable $f, DateTimeImmutable $t): string
{
    return $f->format('Y-m-d') === $t->format('Y-m-d') ? $f->format('Y-m-d') : $f->format('Y-m-d') . ' to ' . $t->format('Y-m-d');
}

function rep_period(array $in, string $default, string $prefix = ''): array
{
    $today = new DateTimeImmutable(rep_now()['today']);
    $key = rep_str($in, $prefix . 'period', 20);
    if ($key === '') $key = $default;
    $allowed = ['all', 'today', 'yesterday', 'this_week', 'this_month', 'last_month', 'this_year', 'last_year', 'month', 'year', 'custom'];
    if (!in_array($key, $allowed, true)) throw new RepError('Invalid period.');

    switch ($key) {
        case 'all':
            return rep_period_make('all', null, null, 'All dates');
        case 'today':
            return rep_period_make($key, $today, $today, 'Today (' . $today->format('Y-m-d') . ')');
        case 'yesterday':
            $d = $today->modify('-1 day');
            return rep_period_make($key, $d, $d, 'Yesterday (' . $d->format('Y-m-d') . ')');
        case 'this_week':
            $f = $today->modify('monday this week'); $t = $f->modify('+6 days');
            return rep_period_make($key, $f, $t, 'This week (' . rep_period_label_range($f, $t) . ')');
        case 'this_month':
            $f = $today->modify('first day of this month'); $t = $f->modify('last day of this month');
            return rep_period_make($key, $f, $t, $f->format('F Y'));
        case 'last_month':
            $f = $today->modify('first day of last month'); $t = $f->modify('last day of this month');
            return rep_period_make($key, $f, $t, $f->format('F Y'));
        case 'this_year':
            $f = new DateTimeImmutable($today->format('Y') . '-01-01'); $t = new DateTimeImmutable($today->format('Y') . '-12-31');
            return rep_period_make($key, $f, $t, $f->format('Y'));
        case 'last_year':
            $y = (int)$today->format('Y') - 1;
            return rep_period_make($key, new DateTimeImmutable("$y-01-01"), new DateTimeImmutable("$y-12-31"), (string)$y);
        case 'month':
            $v = rep_str($in, $prefix . 'month', 7);
            if ($v === '') throw new RepError('Choose a month.');
            $f = rep_month_first($v, 'month'); $t = $f->modify('last day of this month');
            return rep_period_make($key, $f, $t, $f->format('F Y'));
        case 'year':
            $v = rep_str($in, $prefix . 'year', 4);
            if (!preg_match('/^(19|20)\d{2}$/', $v)) throw new RepError('Choose a valid year (1900-2099).');
            return rep_period_make($key, new DateTimeImmutable("$v-01-01"), new DateTimeImmutable("$v-12-31"), $v);
        default: // custom
            $a = rep_str($in, $prefix . 'from', 10); $b = rep_str($in, $prefix . 'to', 10);
            if ($a === '' || $b === '') throw new RepError('Choose both a start and an end date for a custom range.');
            $f = new DateTimeImmutable(rep_date_str($a, 'start')); $t = new DateTimeImmutable(rep_date_str($b, 'end'));
            if ($f > $t) throw new RepError('The start date must not be after the end date.');
            if ($f->diff($t)->days > 366 * 20) throw new RepError('The date range is too long (20 years maximum).');
            return rep_period_make($key, $f, $t, rep_period_label_range($f, $t));
    }
}

/** Previous comparable period (previous month / year / same-length block). */
function rep_prev_period(array $per): ?array
{
    if ($per['from'] === null) return null;
    $f = new DateTimeImmutable($per['from']); $t = new DateTimeImmutable($per['to']);
    switch ($per['key']) {
        case 'this_month': case 'last_month': case 'month':
            $pf = $f->modify('first day of previous month'); $pt = $pf->modify('last day of this month');
            return rep_period_make('month', $pf, $pt, $pf->format('F Y'));
        case 'this_year': case 'last_year': case 'year':
            $y = (int)$f->format('Y') - 1;
            return rep_period_make('year', new DateTimeImmutable("$y-01-01"), new DateTimeImmutable("$y-12-31"), (string)$y);
        default:
            $len = $f->diff($t)->days + 1;
            $pt = $f->modify('-1 day'); $pf = $pt->modify('-' . ($len - 1) . ' days');
            return rep_period_make('custom', $pf, $pt, rep_period_label_range($pf, $pt));
    }
}

/** Same period one year earlier. */
function rep_lastyear_period(array $per): ?array
{
    if ($per['from'] === null) return null;
    $f = new DateTimeImmutable($per['from']); $t = new DateTimeImmutable($per['to']);
    if (in_array($per['key'], ['this_month', 'last_month', 'month'], true)) {
        $pf = $f->modify('-1 year'); $pt = $pf->modify('last day of this month');
        return rep_period_make('month', $pf, $pt, $pf->format('F Y'));
    }
    if (in_array($per['key'], ['this_year', 'last_year', 'year'], true)) {
        $y = (int)$f->format('Y') - 1;
        return rep_period_make('year', new DateTimeImmutable("$y-01-01"), new DateTimeImmutable("$y-12-31"), (string)$y);
    }
    $pf = $f->modify('-1 year'); $pt = $t->modify('-1 year');
    return rep_period_make('custom', $pf, $pt, rep_period_label_range($pf, $pt));
}

/** Comparison period chosen by the user: none | previous | last_year | custom (cmp_*). */
function rep_compare_period(array $in, array $per): ?array
{
    $mode = explode(',', rep_enum($in, 'compare', ['none', 'previous', 'last_year', 'custom']))[0];
    if ($mode === '') $mode = 'previous';
    if ($mode === 'none' || $per['from'] === null) return null;
    if ($mode === 'previous') return rep_prev_period($per);
    if ($mode === 'last_year') return rep_lastyear_period($per);
    // custom comparison period: cmp_period + cmp_month / cmp_year / cmp_from + cmp_to
    $cin = $in;
    if (rep_str($in, 'cmp_period', 20) === '') {
        // Convenience: a bare cmp_month means "that month".
        if (rep_str($in, 'cmp_month', 7) !== '') $cin['cmp_period'] = 'month';
        elseif (rep_str($in, 'cmp_year', 4) !== '') $cin['cmp_period'] = 'year';
        elseif (rep_str($in, 'cmp_from', 10) !== '') $cin['cmp_period'] = 'custom';
        else throw new RepError('Choose the period to compare with.');
    }
    $cmp = rep_period($cin, 'month', 'cmp_');
    if ($cmp['from'] === null) throw new RepError('Choose a specific period to compare with.');
    return $cmp;
}

/** SQL for [from, end) on a datetime/date expression. */
function rep_range(RepQ $q, string $expr, array $per): string
{
    if ($per['from'] === null) return '1=1';
    return "($expr >= " . $q->b($per['from']) . " AND $expr < " . $q->b($per['end_excl']) . ')';
}

/** SQL for a YYYY-MM text column: months overlapping the period. */
function rep_month_range(RepQ $q, string $expr, array $per): string
{
    if ($per['from'] === null) return '1=1';
    return "($expr >= " . $q->b(substr($per['from'], 0, 7)) . " AND $expr <= " . $q->b(substr($per['to'], 0, 7)) . ')';
}

/* ============================================================
 * Shared SQL fragments (payments)
 * ============================================================ */

/** When the payment was submitted (falls back to the entered payment date). */
function rep_sql_submitted(string $a = 'p'): string
{
    return "COALESCE((SELECT MIN(pa.created_at) FROM payment_approvals pa WHERE pa.payment_id = $a.payment_id AND pa.action = 'SUBMITTED'), TIMESTAMP($a.payment_date), $a.paid_at)";
}

/** When an admin confirmed the payment (NULL unless status = PAID). */
function rep_sql_confirmed(string $a = 'p'): string
{
    return "(CASE WHEN $a.status = 'PAID' THEN COALESCE((SELECT MAX(pa.created_at) FROM payment_approvals pa WHERE pa.payment_id = $a.payment_id AND pa.action = 'APPROVED'), $a.paid_at) END)";
}

function rep_sql_decided(string $a = 'p'): string
{
    return "(SELECT MAX(pa.created_at) FROM payment_approvals pa WHERE pa.payment_id = $a.payment_id AND pa.action IN ('APPROVED','REJECTED'))";
}

/**
 * Derived table "al": one row per CONFIRMED CASH payment (deposit_used is excluded because it is
 * not cash), with the utilities part of bill-linked rent payments split out proportionally.
 * Joins are by primary key, so a payment can never appear twice.
 */
function rep_alloc_sql(): string
{
    $conf = rep_sql_confirmed('p');
    return "(SELECT p.payment_id, p.tenant_id, p.payment_type AS ptype, p.amount,
                    COALESCE(b.room_id, ra.room_id) AS room_id, b.bill_id AS bill_id,
                    CASE WHEN p.payment_type = 'rent' AND b.total_amount > 0
                         THEN ROUND(p.amount * (b.elec_cost + b.water_cost) / b.total_amount, 2) ELSE 0 END AS util_part,
                    $conf AS confirmed_at
             FROM payments p
             LEFT JOIN bills b ON b.bill_id = p.bill_id
             LEFT JOIN applications ra ON ra.application_id =
                    (SELECT MAX(a2.application_id) FROM applications a2 WHERE a2.student_id = p.tenant_id AND a2.status = 'APPROVED')
             WHERE p.status = 'PAID' AND p.payment_type <> 'deposit_used') al";
}

/* ============================================================
 * Catalog
 * ============================================================ */

function rep_payment_types(): array { return ['rent', 'deposit', 'advance', 'other', 'deposit_used']; }

function rep_payment_type_label_sql(string $col): string
{
    return "(CASE $col WHEN 'rent' THEN 'Rent' WHEN 'deposit' THEN 'Security deposit' WHEN 'advance' THEN 'Advance payment'
             WHEN 'deposit_used' THEN 'Deposit applied (non-cash)' ELSE 'Other' END)";
}

function rep_catalog(): array
{
    return [
        'financial' => [
            'label' => 'Financial summary', 'group' => 'Finance', 'roles' => REP_ADMIN, 'default_period' => 'this_month',
            'filters' => ['period', 'compare'], 'compare' => true,
        ],
        'payments' => [
            'label' => 'Payments', 'group' => 'Finance', 'roles' => REP_ADMIN, 'default_period' => 'this_month', 'compare' => true,
            'filters' => ['search', 'period', 'date_basis', 'status', 'payment_type', 'method', 'tenant', 'amount_range', 'room', 'layout', 'building'],
            'date_bases' => ['submitted' => 'Submission date', 'confirmed' => 'Confirmation date', 'payment_date' => 'Payment date (as entered)'],
            'default_basis' => 'submitted',
            'statuses' => ['PENDING', 'PAID', 'PARTIAL', 'OVERDUE', 'REJECTED'],
        ],
        'bills' => [
            'label' => 'Billing & receivables', 'group' => 'Finance', 'roles' => REP_ADMIN, 'default_period' => 'this_month', 'compare' => true,
            'filters' => ['search', 'period', 'date_basis', 'status', 'tenant', 'room', 'layout', 'building'],
            'date_bases' => ['billing_period' => 'Billing period', 'due_date' => 'Due date', 'generated_at' => 'Date generated'],
            'default_basis' => 'billing_period',
            'statuses' => ['PENDING', 'PAID', 'PARTIAL', 'OVERDUE'],
        ],
        'ledger' => [
            'label' => 'Expenses & refunds', 'group' => 'Finance', 'roles' => REP_ADMIN, 'default_period' => 'this_month', 'compare' => true,
            'filters' => ['search', 'period', 'status', 'entry_type', 'ledger_category', 'tenant'],
            'statuses' => ['ACTIVE', 'VOIDED'],
        ],
        'rooms' => [
            'label' => 'Rooms & occupancy', 'group' => 'Rooms', 'roles' => REP_ADMIN, 'default_period' => 'this_month', 'compare' => false,
            'filters' => ['search', 'period', 'occupancy_status', 'inspection_hold', 'room_status', 'room', 'layout', 'building'],
            'occupancy_statuses' => ['vacant', 'partial', 'full', 'unavailable'],
        ],
        'applications' => [
            'label' => 'Room applications', 'group' => 'Rooms', 'roles' => REP_ADMIN, 'default_period' => 'this_month', 'compare' => true,
            'filters' => ['search', 'period', 'date_basis', 'status', 'tenant', 'room', 'layout', 'building'],
            'date_bases' => ['applied_at' => 'Date applied', 'move_in' => 'Target move-in date'],
            'default_basis' => 'applied_at',
            'statuses' => ['PENDING', 'APPROVED', 'REJECTED', 'VACATED'],
        ],
        'tenants' => [
            'label' => 'Tenants', 'group' => 'People', 'roles' => REP_ADMIN, 'default_period' => 'all', 'compare' => true,
            'filters' => ['search', 'period', 'status', 'occupancy_status', 'room', 'layout', 'building'],
            'date_bases' => ['registered_at' => 'Registration date'], 'default_basis' => 'registered_at',
            'statuses' => ['pending_approval', 'approved', 'voided', 'rejected', 'expired', 'suspended'],
            'occupancy_statuses' => ['occupying', 'applicant', 'vacated', 'no_room'],
        ],
        'maintenance' => [
            'label' => 'Maintenance requests', 'group' => 'Maintenance', 'roles' => REP_ADMIN, 'default_period' => 'this_month', 'compare' => true,
            'filters' => ['search', 'period', 'date_basis', 'status', 'category', 'urgency', 'repairman', 'room', 'layout', 'building'],
            'date_bases' => ['submitted' => 'Submission date', 'resolved' => 'Resolution date'], 'default_basis' => 'submitted',
            'statuses' => ['OPEN', 'PENDING', 'IN PROGRESS', 'RESOLVED', 'CANCELLED'],
            'urgencies' => ['Low', 'Medium', 'High'],
        ],
        'inspections' => [
            'label' => 'Room inspections', 'group' => 'Maintenance', 'roles' => REP_ADMIN, 'default_period' => 'this_month', 'compare' => true,
            'filters' => ['search', 'period', 'date_basis', 'status', 'outcome', 'inspection_type', 'room', 'layout', 'building'],
            'date_bases' => ['started' => 'Date started', 'completed' => 'Date completed'], 'default_basis' => 'started',
            'statuses' => ['in_progress', 'completed', 'cancelled'],
            'outcomes' => ['passed', 'minor_issues', 'critical_issue'],
            'inspection_types' => ['pre_occupancy', 'maintenance_request', 'follow_up', 'other'],
        ],
        'approvals' => [
            'label' => 'Approvals', 'group' => 'Audit', 'roles' => REP_ADMIN, 'default_period' => 'this_month', 'compare' => true,
            'filters' => ['search', 'period', 'date_basis', 'status', 'approval_type', 'decided_by'],
            'date_bases' => ['submitted' => 'Date submitted', 'decided' => 'Date decided'], 'default_basis' => 'submitted',
            'statuses' => ['pending', 'approved', 'rejected', 'expired', 'voided'],
            'approval_types' => ['account', 'application'],
        ],
        'audit' => [
            'label' => 'Audit log', 'group' => 'Audit', 'roles' => ['superadmin', 'system_admin'], 'default_period' => 'this_month', 'compare' => true,
            'filters' => ['search', 'period', 'audit_action', 'user'],
            'date_bases' => ['logged' => 'Time logged'], 'default_basis' => 'logged',
        ],
    ];
}

function rep_authorize(array $me, string $key): array
{
    $cat = rep_catalog();
    if (!isset($cat[$key])) throw new RepError('Unknown report.', 404);
    if (!in_array($me['role'], $cat[$key]['roles'], true)) throw new RepError('Forbidden', 403);
    return $cat[$key];
}

/* ============================================================
 * Common filter fragments
 * ============================================================ */

function rep_apply_room_building(RepQ $q, array &$where, array &$ap, array $in, string $roomCol, string $bldgCol, string $layoutCol = 'rm.layout'): void
{
    $ly = rep_enum($in, 'layout', array_keys(ROOM_LAYOUTS));
    if ($ly !== '') { $where[] = rep_in($q, $layoutCol, $ly); $ap[] = ['Class type', implode(', ', array_map(fn($k) => ROOM_LAYOUTS[$k], explode(',', $ly)))]; }
    $rooms = rep_enum($in, 'room_id');
    if ($rooms !== '') { $where[] = rep_in($q, $roomCol, $rooms); $ap[] = ['Room', str_replace(',', ', ', $rooms)]; }
    $bs = rep_list($in, 'building');
    if ($bs) {
        $named = array_values(array_diff($bs, ['__none__']));
        $conds = [];
        if (in_array('__none__', $bs, true)) $conds[] = "$bldgCol IS NULL";
        if ($named) $conds[] = rep_in($q, $bldgCol, implode(',', $named));
        $where[] = '(' . implode(' OR ', $conds) . ')';
        $ap[] = ['Building', implode(', ', array_map(fn($x) => $x === '__none__' ? '(No building set)' : $x, $bs))];
    }
}

/** Date-basis handling: returns [basisKey, basisLabel, kind, expr]. */
function rep_basis(array $in, array $cat, array $exprs): array
{
    $keys = array_keys($cat['date_bases']);
    $k = explode(',', rep_enum($in, 'date_basis', $keys))[0];
    if ($k === '') $k = $cat['default_basis'];
    $e = $exprs[$k];
    return [$k, $cat['date_bases'][$k], $e[0], $e[1]];
}

function rep_basis_where(RepQ $q, array $basis, array $per): string
{
    return $basis[2] === 'month' ? rep_month_range($q, $basis[3], $per) : rep_range($q, $basis[3], $per);
}

function rep_col(string $key, string $label, string $type = 'text', int $w = 16, bool $sort = true): array
{
    return ['key' => $key, 'label' => $label, 'type' => $type, 'width' => $w, 'sortable' => $sort];
}

/* ============================================================
 * Report specifications
 * Each returns: from, where[], select[key=>sql], columns[], default_sort, pk,
 *               cards[], charts[], applied[], notes[], totals[], q
 * ============================================================ */

/** Columns (keys of the report's own SELECT list) that the keyword search looks in. */
function rep_search_keys(): array
{
    return [
        'payments'     => ['payment_ref', 'reference_number', 'tenant_code', 'tenant_name', 'room_id', 'bill_ref'],
        'bills'        => ['bill_ref', 'tenant_code', 'tenant_name', 'room_id'],
        'ledger'       => ['entry_ref', 'type', 'category', 'tenant_code', 'tenant_name', 'payee', 'reference_no', 'description'],
        'rooms'        => ['room_id', 'building', 'room_type', 'layout'],
        'applications' => ['app_ref', 'tenant_code', 'tenant_name', 'room_id'],
        'tenants'      => ['tenant_code', 'tenant_name', 'room_id'],
        'maintenance'  => ['ticket_ref', 'room_id', 'category', 'description'],
        'inspections'  => ['inspection_ref', 'room_id', 'repair_ref'],
        'approvals'    => ['request_ref', 'applicant_code', 'applicant_name'],
        'audit'        => ['user_code', 'user_name', 'action', 'details'],
    ];
}

/**
 * Builds the report and adds the optional keyword search. Because cards, charts, the table and the
 * Excel export all read the same spec, one search term filters all of them identically.
 */
function rep_spec(string $key, array $me, array $in, array $per): array
{
    $spec = rep_spec_core($key, $me, $in, $per);
    $term = rep_str($in, 'search', 80);
    $keys = rep_search_keys()[$key] ?? [];
    if ($term !== '' && $keys) {
        $like = '%' . addcslashes($term, '\\%_') . '%';
        $parts = [];
        foreach ($keys as $k) {
            if (isset($spec['select'][$k])) $parts[] = '(' . $spec['select'][$k] . ') LIKE ' . $spec['q']->b($like);
        }
        if ($parts) {
            $spec['where'][] = '(' . implode(' OR ', $parts) . ')';
            $spec['applied'][] = ['Search', $term];
        }
    }
    return $spec;
}

function rep_spec_core(string $key, array $me, array $in, array $per): array
{
    $cat = rep_authorize($me, $key);
    switch ($key) {
        case 'payments':     return rep_spec_payments($cat, $me, $in, $per);
        case 'bills':        return rep_spec_bills($cat, $me, $in, $per);
        case 'ledger':       return rep_spec_ledger($cat, $me, $in, $per);
        case 'rooms':        return rep_spec_rooms($cat, $me, $in, $per);
        case 'applications': return rep_spec_applications($cat, $me, $in, $per);
        case 'tenants':      return rep_spec_tenants($cat, $me, $in, $per);
        case 'maintenance':  return rep_spec_maintenance($cat, $me, $in, $per);
        case 'inspections':  return rep_spec_inspections($cat, $me, $in, $per);
        case 'approvals':    return rep_spec_approvals($cat, $me, $in, $per);
        case 'audit':        return rep_spec_audit($cat, $me, $in, $per);
    }
    throw new RepError('Unknown report.', 404);
}

function rep_card(string $key, string $title, string $sql, string $unit, string $color, string $tag, string $hint, array $extra = []): array
{
    return array_merge(['key' => $key, 'title' => $title, 'sql' => $sql, 'unit' => $unit, 'color' => $color, 'tag' => $tag, 'hint' => $hint], $extra);
}

/* ---------- payments ---------- */
function rep_spec_payments(array $cat, array $me, array $in, array $per): array
{
    $q = new RepQ; $where = []; $ap = [];
    $basis = rep_basis($in, $cat, [
        'submitted'    => ['dt', rep_sql_submitted('p')],
        'confirmed'    => ['dt', rep_sql_confirmed('p')],
        'payment_date' => ['dt', 'p.payment_date'],
    ]);
    $where[] = rep_basis_where($q, $basis, $per);
    $ap[] = ['Period', $per['label'] . ' — by ' . strtolower($basis[1])];

    $st = rep_enum($in, 'status', $cat['statuses']);
    if ($st !== '') { $where[] = rep_in($q, 'p.status', $st); $ap[] = ['Status', $st]; }
    $pt = rep_enum($in, 'payment_type', rep_payment_types());
    if ($pt !== '') { $where[] = rep_in($q, 'p.payment_type', $pt); $ap[] = ['Payment category', $pt]; }
    $m = rep_enum($in, 'method');
    if ($m !== '') { $where[] = rep_in($q, 'p.payment_method', $m); $ap[] = ['Payment method', $m]; }
    $t = rep_ints($in, 'tenant_id');
    if ($t !== '') { $where[] = rep_in($q, 'p.tenant_id', $t); $ap[] = ['Tenant', implode(', ', array_map(fn($i) => rep_tenant_label((int)$i), explode(',', $t)))]; }
    rep_apply_amount_range($q, $where, $ap, $in, 'p.amount', 'Amount paid');
    rep_apply_room_building($q, $where, $ap, $in, 'rm.room_id', 'rm.building');

    $from = "payments p
        JOIN users t ON t.user_id = p.tenant_id
        LEFT JOIN bills b ON b.bill_id = p.bill_id
        LEFT JOIN applications ra ON ra.application_id = (SELECT MAX(a2.application_id) FROM applications a2 WHERE a2.student_id = p.tenant_id AND a2.status = 'APPROVED')
        LEFT JOIN rooms rm ON rm.room_id = COALESCE(b.room_id, ra.room_id)
        LEFT JOIN users cb ON cb.user_id = p.confirmed_by";

    $columns = [
        rep_col('payment_ref', 'Payment ref', 'text', 14), rep_col('reference_number', 'Reference no.', 'text', 18),
        rep_col('tenant_code', 'Tenant ID', 'text', 14), rep_col('tenant_name', 'Tenant', 'text', 24),
        rep_col('room_id', 'Room', 'text', 10), rep_col('building', 'Building', 'text', 14),
        rep_col('category', 'Category', 'text', 22), rep_col('bill_ref', 'Bill', 'text', 12), rep_col('billing_period', 'Billing period', 'text', 14),
        rep_col('method', 'Method', 'text', 12), rep_col('amount', 'Amount', 'money', 14), rep_col('status', 'Status', 'status', 12),
        rep_col('submitted_at', 'Submitted', 'datetime', 18), rep_col('payment_date', 'Payment date', 'date', 13),
        rep_col('confirmed_at', 'Confirmed', 'datetime', 18), rep_col('confirmed_by', 'Confirmed by', 'text', 20),
        rep_col('rejection_reason', 'Rejection reason', 'text', 28, false),
    ];
    $select = [
        'payment_ref' => "CONCAT('PAY-', LPAD(p.payment_id, 5, '0'))", 'reference_number' => 'p.reference_number',
        'tenant_code' => 't.user_code', 'tenant_name' => 't.full_name', 'room_id' => 'rm.room_id', 'building' => 'rm.building',
        'category' => rep_payment_type_label_sql('p.payment_type'),
        'bill_ref' => "(CASE WHEN b.bill_id IS NULL THEN NULL ELSE CONCAT('BILL-', LPAD(b.bill_id, 5, '0')) END)",
        'billing_period' => 'b.billing_period', 'method' => 'p.payment_method', 'amount' => 'p.amount', 'status' => 'p.status',
        'submitted_at' => rep_sql_submitted('p'), 'payment_date' => 'p.payment_date',
        'confirmed_at' => rep_sql_confirmed('p'), 'confirmed_by' => 'cb.full_name', 'rejection_reason' => 'p.rejection_reason',
    ];
    $cards = [
        rep_card('n', 'Payment records', 'COUNT(*)', 'records', 'blue', 'RECORDS', 'Payments matching the filters, in every status.'),
        rep_card('confirmed', 'Confirmed cash received', "SUM(CASE WHEN p.status = 'PAID' AND p.payment_type <> 'deposit_used' THEN p.amount ELSE 0 END)", 'PHP', 'green', 'CONFIRMED',
            'Approved payments of real money. Deposit applications are excluded because they are not new cash.'),
        rep_card('pending', 'Pending approval', "SUM(CASE WHEN p.status = 'PENDING' THEN p.amount ELSE 0 END)", 'PHP', 'amber', 'PENDING', 'Submitted but not yet approved or rejected. Not counted as collected.'),
        rep_card('rejected', 'Rejected', "SUM(CASE WHEN p.status = 'REJECTED' THEN p.amount ELSE 0 END)", 'PHP', 'red', 'REJECTED', 'Rejected payments. Never counted as collected.'),
        rep_card('deposits', 'Deposits received', "SUM(CASE WHEN p.status = 'PAID' AND p.payment_type = 'deposit' THEN p.amount ELSE 0 END)", 'PHP', 'purple', 'DEPOSIT', 'Refundable security deposits. Held, not earned revenue.'),
        rep_card('applied', 'Deposit applied to rent', "SUM(CASE WHEN p.status = 'PAID' AND p.payment_type = 'deposit_used' THEN p.amount ELSE 0 END)", 'PHP', 'purple', 'NON-CASH', 'Deposit balance used to pay a bill. Not new cash.'),
    ];
    $charts = [
        ['key' => 'status', 'title' => 'Payment status distribution', 'type' => 'donut', 'unit' => 'count', 'label' => 'p.status', 'value' => 'COUNT(*)',
         'order' => 'value_desc', 'colors' => ['PAID' => 'green', 'PENDING' => 'amber', 'REJECTED' => 'red', 'OVERDUE' => 'red', 'PARTIAL' => 'blue']],
        ['key' => 'category', 'title' => 'Confirmed cash by category', 'type' => 'bar', 'unit' => 'money',
         'label' => rep_payment_type_label_sql('p.payment_type'), 'value' => "SUM(CASE WHEN p.status = 'PAID' AND p.payment_type <> 'deposit_used' THEN p.amount ELSE 0 END)",
         'order' => 'value_desc', 'colors' => ['Security deposit' => 'purple'], 'default_color' => 'green'],
    ];
    return [
        'q' => $q, 'from' => $from, 'where' => $where, 'select' => $select, 'columns' => $columns,
        'default_sort' => ['submitted_at', 'desc'], 'pk' => 'p.payment_id', 'cards' => $cards, 'charts' => $charts, 'applied' => $ap,
        'notes' => ['Submission date is when the payment was entered; confirmation date is when an administrator approved it.',
                    'Utilities are paid together with rent on a bill. Use the Financial summary for the rent / utilities split.'],
        'summary_sheet_totals' => ['Amount (all statuses)' => 'SUM(p.amount)'],
    ];
}

/* ---------- expenses, refunds and deposit deductions ---------- */
function rep_spec_ledger(array $cat, array $me, array $in, array $per): array
{
    $q = new RepQ; $where = []; $ap = [];
    $where[] = rep_range($q, 'e.entry_date', $per);
    $ap[] = ['Period', $per['label'] . ' — by entry date'];

    $st = rep_enum($in, 'status', $cat['statuses']);
    if ($st !== '') {
        $conds = [];
        foreach (explode(',', $st) as $s) $conds[$s === 'VOIDED' ? 'e.voided_at IS NOT NULL' : 'e.voided_at IS NULL'] = true;
        $where[] = '(' . implode(' OR ', array_keys($conds)) . ')';
        $ap[] = ['Status', $st];
    }
    $ty = rep_enum($in, 'entry_type', array_keys(ledger_types()));
    if ($ty !== '') { $where[] = rep_in($q, 'e.entry_type', $ty); $ap[] = ['Entry type', $ty]; }
    $ct = rep_enum($in, 'ledger_category', array_keys(ledger_all_categories()));
    if ($ct !== '') { $where[] = rep_in($q, 'e.category', $ct); $ap[] = ['Category', implode(', ', array_map(fn($k) => ledger_all_categories()[$k] ?? $k, explode(',', $ct)))]; }
    $t = rep_ints($in, 'tenant_id');
    if ($t !== '') { $where[] = rep_in($q, 'e.tenant_id', $t); $ap[] = ['Tenant', implode(', ', array_map(fn($i) => rep_tenant_label((int)$i), explode(',', $t)))]; }

    $from = 'finance_entries e
        LEFT JOIN users t ON t.user_id = e.tenant_id
        LEFT JOIN users rb ON rb.user_id = e.recorded_by
        LEFT JOIN users vb ON vb.user_id = e.voided_by';
    $columns = [
        rep_col('entry_ref', 'Entry', 'text', 12), rep_col('entry_date', 'Date', 'date', 13), rep_col('type', 'Type', 'text', 18),
        rep_col('category', 'Category', 'text', 26), rep_col('tenant_code', 'Tenant ID', 'text', 14), rep_col('tenant_name', 'Tenant', 'text', 24),
        rep_col('amount', 'Amount', 'money', 14), rep_col('status', 'Status', 'status', 11),
        rep_col('payee', 'Paid to', 'text', 22), rep_col('reference_no', 'Receipt / reference', 'text', 18), rep_col('description', 'Description', 'text', 40, false),
        rep_col('recorded_by', 'Recorded by', 'text', 22), rep_col('recorded_at', 'Recorded at', 'datetime', 18),
        rep_col('voided_at', 'Voided at', 'datetime', 18), rep_col('void_reason', 'Void reason', 'text', 30, false),
    ];
    $select = [
        'entry_ref' => "CONCAT('LED-', LPAD(e.entry_id, 5, '0'))", 'entry_date' => 'e.entry_date', 'type' => ledger_type_label_sql('e.entry_type'),
        'category' => ledger_category_label_sql('e.category'), 'tenant_code' => 't.user_code', 'tenant_name' => 't.full_name', 'amount' => 'e.amount',
        'status' => "(CASE WHEN e.voided_at IS NULL THEN 'Active' ELSE 'Voided' END)", 'payee' => 'e.payee', 'reference_no' => 'e.reference_no',
        'description' => 'e.description', 'recorded_by' => 'rb.full_name', 'recorded_at' => 'e.created_at', 'voided_at' => 'e.voided_at', 'void_reason' => 'e.void_reason',
    ];
    $act = 'e.voided_at IS NULL';
    $cards = [
        rep_card('n', 'Entries', 'COUNT(*)', 'records', 'blue', 'RECORDS', 'Entries matching the filters, including voided ones.'),
        rep_card('expenses', 'Operating expenses', "SUM(CASE WHEN $act AND e.entry_type = 'expense' THEN e.amount ELSE 0 END)", 'PHP', 'red', 'EXPENSE', 'Money the dorm spent. Voided entries are not counted.'),
        rep_card('refunds', 'Refunds', "SUM(CASE WHEN $act AND e.entry_type = 'refund' THEN e.amount ELSE 0 END)", 'PHP', 'amber', 'REFUND', 'Money handed back to tenants. Not an expense.'),
        rep_card('deductions', 'Deposit deductions', "SUM(CASE WHEN $act AND e.entry_type = 'deduction' THEN e.amount ELSE 0 END)", 'PHP', 'purple', 'DEPOSIT', 'Part of a deposit the dorm kept (damage, cleaning, unpaid charges).'),
        rep_card('voided', 'Voided entries', 'SUM(CASE WHEN e.voided_at IS NOT NULL THEN 1 ELSE 0 END)', 'records', 'gray', 'VOIDED', 'Entries cancelled with a reason. Kept for the audit trail; not in any total.'),
    ];
    $charts = [
        ['key' => 'category', 'title' => 'Amount by category (active entries)', 'type' => 'bar', 'unit' => 'money', 'label' => ledger_category_label_sql('e.category'),
         'value' => "SUM(CASE WHEN $act THEN e.amount ELSE 0 END)", 'order' => 'value_desc', 'default_color' => 'amber'],
        ['key' => 'type', 'title' => 'Amount by type (active entries)', 'type' => 'donut', 'unit' => 'money', 'label' => ledger_type_label_sql('e.entry_type'),
         'value' => "SUM(CASE WHEN $act THEN e.amount ELSE 0 END)", 'order' => 'value_desc',
         'colors' => ['Expense' => 'red', 'Refund' => 'amber', 'Deposit deduction' => 'purple']],
        ['key' => 'monthly', 'title' => 'Amount by month (active entries)', 'type' => 'bar', 'unit' => 'money', 'label' => "DATE_FORMAT(e.entry_date, '%Y-%m')",
         'value' => "SUM(CASE WHEN $act THEN e.amount ELSE 0 END)", 'order' => 'label', 'default_color' => 'amber'],
    ];
    return [
        'q' => $q, 'from' => $from, 'where' => $where, 'select' => $select, 'columns' => $columns,
        'default_sort' => ['entry_date', 'desc'], 'pk' => 'e.entry_id', 'cards' => $cards, 'charts' => $charts, 'applied' => $ap,
        'notes' => ['Entries are never edited or deleted. A mistake is voided with a reason, and voided entries are left out of every total.',
                    'Refunds and deposit deductions move a tenant\'s deposit; they are not operating expenses and do not change operating profit.'],
        'summary_sheet_totals' => ['Active amount (all types)' => "SUM(CASE WHEN $act THEN e.amount ELSE 0 END)"],
    ];
}

function rep_tenant_label(int $id): string
{
    $q = new RepQ;
    $r = rep_one('SELECT user_code, full_name FROM users WHERE user_id = ' . $q->b($id) . " AND role = 'tenant'", $q);
    return $r ? $r['full_name'] . ' (' . $r['user_code'] . ')' : '#' . $id;
}

/* ---------- bills ---------- */
function rep_bill_paid_sql(): string
{
    return "(SELECT COALESCE(SUM(pp.amount), 0) FROM payments pp WHERE pp.bill_id = b.bill_id AND pp.status = 'PAID' AND pp.payment_type IN ('rent','deposit_used'))";
}

function rep_spec_bills(array $cat, array $me, array $in, array $per): array
{
    $q = new RepQ; $where = []; $ap = [];
    $basis = rep_basis($in, $cat, [
        'billing_period' => ['month', 'b.billing_period'], 'due_date' => ['dt', 'b.due_date'], 'generated_at' => ['dt', 'b.generated_at'],
    ]);
    $where[] = rep_basis_where($q, $basis, $per);
    $ap[] = ['Period', $per['label'] . ' — by ' . strtolower($basis[1])];

    $today = $q->b(rep_now()['today']);
    $paid = rep_bill_paid_sql();
    $overdue = "(b.status <> 'PAID' AND b.due_date IS NOT NULL AND b.due_date < $today)";
    $balance = "(CASE WHEN b.status = 'PAID' THEN 0 ELSE GREATEST(b.total_amount - $paid, 0) END)";

    $st = rep_enum($in, 'status', $cat['statuses']);
    if ($st !== '') {
        $vals = explode(',', $st); $conds = [];
        if (in_array('OVERDUE', $vals, true)) $conds[] = $overdue;
        $others = array_values(array_diff($vals, ['OVERDUE']));
        if ($others) $conds[] = rep_in($q, 'b.status', implode(',', $others));
        $where[] = '(' . implode(' OR ', $conds) . ')';
        $ap[] = ['Status', str_replace('OVERDUE', 'Overdue (unpaid and past due date)', str_replace(',', ', ', $st))];
    }
    $t = rep_ints($in, 'tenant_id');
    if ($t !== '') { $where[] = rep_in($q, 'b.tenant_id', $t); $ap[] = ['Tenant', implode(', ', array_map(fn($i) => rep_tenant_label((int)$i), explode(',', $t)))]; }
    rep_apply_room_building($q, $where, $ap, $in, 'b.room_id', 'rm.building');

    $from = 'bills b JOIN users t ON t.user_id = b.tenant_id LEFT JOIN rooms rm ON rm.room_id = b.room_id';

    $columns = [
        rep_col('bill_ref', 'Bill', 'text', 12), rep_col('tenant_code', 'Tenant ID', 'text', 14), rep_col('tenant_name', 'Tenant', 'text', 24),
        rep_col('room_id', 'Room', 'text', 10), rep_col('building', 'Building', 'text', 14), rep_col('billing_period', 'Billing period', 'text', 14),
        rep_col('base_rent', 'Rent', 'money', 13), rep_col('electricity', 'Electricity', 'money', 13), rep_col('water', 'Water', 'money', 13),
        rep_col('total', 'Total billed', 'money', 14), rep_col('confirmed_paid', 'Confirmed paid', 'money', 14), rep_col('balance', 'Balance due', 'money', 14),
        rep_col('status', 'Status', 'status', 12), rep_col('due_date', 'Due date', 'date', 13), rep_col('days_overdue', 'Days overdue', 'int', 12),
        rep_col('generated_at', 'Generated', 'datetime', 18),
    ];
    $select = [
        'bill_ref' => "CONCAT('BILL-', LPAD(b.bill_id, 5, '0'))", 'tenant_code' => 't.user_code', 'tenant_name' => 't.full_name',
        'room_id' => 'b.room_id', 'building' => 'rm.building', 'billing_period' => 'b.billing_period',
        'base_rent' => 'b.base_rent', 'electricity' => 'b.elec_cost', 'water' => 'b.water_cost', 'total' => 'b.total_amount',
        'confirmed_paid' => $paid, 'balance' => $balance,
        'status' => "(CASE WHEN $overdue THEN 'OVERDUE' ELSE b.status END)", 'due_date' => 'b.due_date',
        'days_overdue' => "(CASE WHEN $overdue THEN DATEDIFF($today, b.due_date) ELSE NULL END)", 'generated_at' => 'b.generated_at',
    ];
    $cards = [
        rep_card('n', 'Bills', 'COUNT(*)', 'bills', 'blue', 'RECORDS', 'Bills matching the filters.'),
        rep_card('billed', 'Total billed', 'SUM(b.total_amount)', 'PHP', 'blue', 'BILLED', 'Amount invoiced (rent + electricity + water). Billed is not the same as received.'),
        rep_card('paid', 'Confirmed payments on these bills', "SUM($paid)", 'PHP', 'green', 'CONFIRMED', 'Approved payments linked to these bills (including deposit applied).'),
        rep_card('outstanding', 'Outstanding receivable', "SUM($balance)", 'PHP', 'amber', 'AWAITING PAYMENT', 'Unpaid balance of bills not yet settled (current status).'),
        rep_card('overdue', 'Overdue receivable', "SUM(CASE WHEN $overdue THEN $balance ELSE 0 END)", 'PHP', 'red', 'OVERDUE', 'Unpaid balance of bills past their due date. This is money owed, not a loss.'),
        rep_card('unrecorded', 'Marked paid without a payment record', "SUM(CASE WHEN b.status = 'PAID' AND $paid = 0 THEN 1 ELSE 0 END)", 'bills', 'gray', 'RECONCILE',
            'Bills set to PAID manually with no confirmed payment linked. Their money cannot be verified from payment records.'),
    ];
    $charts = [
        ['key' => 'receivables', 'title' => 'Outstanding receivables by billing period', 'type' => 'bar', 'unit' => 'money',
         'label' => 'b.billing_period', 'value' => "SUM($balance)", 'order' => 'label', 'default_color' => 'amber'],
        ['key' => 'status', 'title' => 'Bill status distribution', 'type' => 'donut', 'unit' => 'count',
         'label' => "(CASE WHEN $overdue THEN 'OVERDUE' ELSE b.status END)", 'value' => 'COUNT(*)', 'order' => 'value_desc',
         'colors' => ['PAID' => 'green', 'PENDING' => 'amber', 'PARTIAL' => 'blue', 'OVERDUE' => 'red']],
    ];
    return [
        'q' => $q, 'from' => $from, 'where' => $where, 'select' => $select, 'columns' => $columns,
        'default_sort' => ['billing_period', 'desc'], 'pk' => 'b.bill_id', 'cards' => $cards, 'charts' => $charts, 'applied' => $ap,
        'notes' => ['Bill status is the current status; the system does not keep a payment-by-date history for bills.',
                    'Bills use the Billing period (YYYY-MM). When a custom date range is chosen, every month it touches is included.'],
        'summary_sheet_totals' => ['Total billed' => 'SUM(b.total_amount)', 'Confirmed paid' => "SUM($paid)", 'Balance due' => "SUM($balance)"],
    ];
}

/* ---------- rooms & occupancy ---------- */
function rep_spec_rooms(array $cat, array $me, array $in, array $per): array
{
    $q = new RepQ; $where = []; $ap = [];
    $ap[] = ['Period (for rent, requests and inspections columns)', $per['label']];

    $occ    = 'COALESCE(oc.occ, 0)';
    $unav   = "(rm.inspection_hold = 1 OR rm.status = 'maintenance')";
    $occSt  = "(CASE WHEN $occ = 0 THEN 'vacant' WHEN $occ < rm.capacity THEN 'partial' ELSE 'full' END)";

    $os = rep_enum($in, 'occupancy_status', $cat['occupancy_statuses']);
    if ($os !== '') {
        $vals = explode(',', $os); $parts = [];
        if (in_array('unavailable', $vals, true)) $parts[] = $unav;
        $rest = array_values(array_diff($vals, ['unavailable']));
        if ($rest) $parts[] = rep_in($q, $occSt, implode(',', $rest));
        $where[] = '(' . implode(' OR ', $parts) . ')';
        $ap[] = ['Occupancy status', str_replace('unavailable', 'Unavailable (hold / maintenance)', str_replace(',', ', ', $os))];
    }
    $ih = rep_enum($in, 'inspection_hold', ['yes', 'no']);
    if ($ih !== '') { $where[] = 'rm.inspection_hold = ' . ($ih === 'yes' ? 1 : 0); $ap[] = ['Inspection hold', $ih]; }
    $rs = rep_enum($in, 'room_status', ['available', 'maintenance']);
    if ($rs !== '') { $where[] = rep_in($q, 'rm.status', $rs); $ap[] = ['Room status', $rs]; }
    rep_apply_room_building($q, $where, $ap, $in, 'rm.room_id', 'rm.building');
    if (!$where) $where[] = '1=1';

    $reqRange  = rep_range($q, 'r.created_at', $per);
    $billRange = rep_month_range($q, 'bb.billing_period', $per);
    $payRange  = rep_range($q, 'al.confirmed_at', $per);
    $inspRange = rep_range($q, 'i.started_at', $per);

    $from = "rooms rm
        LEFT JOIN (SELECT room_id, COUNT(*) AS occ FROM applications WHERE status = 'APPROVED' GROUP BY room_id) oc ON oc.room_id = rm.room_id
        LEFT JOIN (SELECT room_id, COUNT(*) AS n FROM applications WHERE status = 'PENDING' GROUP BY room_id) pa ON pa.room_id = rm.room_id
        LEFT JOIN (SELECT r.room_id, COUNT(*) AS n FROM repairs r WHERE r.status IN ('PENDING','IN PROGRESS') GROUP BY r.room_id) ro ON ro.room_id = rm.room_id
        LEFT JOIN (SELECT r.room_id, COUNT(*) AS n FROM repairs r WHERE $reqRange GROUP BY r.room_id) rq ON rq.room_id = rm.room_id
        LEFT JOIN (SELECT bb.room_id, SUM(bb.base_rent) AS rent, SUM(bb.total_amount) AS total FROM bills bb WHERE $billRange GROUP BY bb.room_id) bl ON bl.room_id = rm.room_id
        LEFT JOIN (SELECT al.room_id, SUM(CASE WHEN al.ptype = 'rent' THEN al.amount - al.util_part ELSE 0 END) AS rent FROM " . rep_alloc_sql() . " WHERE $payRange GROUP BY al.room_id) cl ON cl.room_id = rm.room_id
        LEFT JOIN (SELECT i.room_id, COUNT(*) AS n FROM room_inspections i WHERE $inspRange GROUP BY i.room_id) ic ON ic.room_id = rm.room_id
        LEFT JOIN room_inspections li ON li.inspection_id =
            (SELECT i2.inspection_id FROM room_inspections i2 WHERE i2.room_id = rm.room_id AND i2.status = 'completed' ORDER BY i2.completed_at DESC, i2.inspection_id DESC LIMIT 1)";

    $columns = [
        rep_col('room_id', 'Room', 'text', 10), rep_col('building', 'Building', 'text', 14), rep_col('room_type', 'Type', 'text', 20), rep_col('layout', 'Class type', 'text', 12),
        rep_col('capacity', 'Beds (capacity)', 'int', 12), rep_col('occupied', 'Occupied beds', 'int', 12), rep_col('available', 'Available beds', 'int', 12),
        rep_col('unavailable_beds', 'Held / unavailable beds', 'int', 14), rep_col('occupancy_pct', 'Occupancy rate', 'pct', 12),
        rep_col('occupancy_status', 'Occupancy', 'status', 14), rep_col('monthly_rent', 'Monthly rent rate', 'money', 14),
        rep_col('inspection_hold', 'Inspection hold', 'text', 12), rep_col('hold_reason', 'Hold reason', 'text', 26, false), rep_col('room_status', 'Room status', 'status', 12),
        rep_col('pending_applications', 'Pending applications', 'int', 13), rep_col('last_inspection', 'Last inspection outcome', 'text', 18),
        rep_col('last_inspection_at', 'Last inspection date', 'datetime', 18), rep_col('inspections_in_period', 'Inspections in period', 'int', 13),
        rep_col('open_requests', 'Open maintenance requests', 'int', 14), rep_col('requests_in_period', 'Requests in period', 'int', 13),
        rep_col('rent_billed', 'Rent billed (period)', 'money', 15), rep_col('rent_collected', 'Rent collected (period)', 'money', 15),
        rep_col('counter_mismatch', 'Occupied counter differs', 'text', 14),
    ];
    $select = [
        'room_id' => 'rm.room_id', 'building' => 'rm.building', 'room_type' => 'rm.room_type', 'layout' => 'rm.layout',
        'capacity' => 'rm.capacity', 'occupied' => $occ,
        'available' => "(CASE WHEN $unav THEN 0 ELSE GREATEST(rm.capacity - $occ, 0) END)",
        'unavailable_beds' => "(CASE WHEN $unav THEN GREATEST(rm.capacity - $occ, 0) ELSE 0 END)",
        'occupancy_pct' => "ROUND(100 * $occ / NULLIF(rm.capacity, 0), 2)",
        'occupancy_status' => "(CASE WHEN $unav THEN 'unavailable' ELSE $occSt END)",
        'monthly_rent' => 'rm.monthly_price', 'inspection_hold' => "(CASE WHEN rm.inspection_hold = 1 THEN 'Yes' ELSE 'No' END)",
        'hold_reason' => 'rm.hold_reason', 'room_status' => 'rm.status',
        'pending_applications' => 'COALESCE(pa.n, 0)', 'last_inspection' => 'li.outcome', 'last_inspection_at' => 'li.completed_at',
        'inspections_in_period' => 'COALESCE(ic.n, 0)', 'open_requests' => 'COALESCE(ro.n, 0)', 'requests_in_period' => 'COALESCE(rq.n, 0)',
        'rent_billed' => 'COALESCE(bl.rent, 0)', 'rent_collected' => 'COALESCE(cl.rent, 0)',
        'counter_mismatch' => "(CASE WHEN rm.occupied_count <> $occ THEN 'Yes' ELSE 'No' END)",
    ];
    $cards = [
        rep_card('rooms', 'Rooms', 'COUNT(*)', 'rooms', 'blue', 'ROOMS', 'Rooms matching the filters.', ['snapshot' => true]),
        rep_card('beds', 'Total beds', 'SUM(rm.capacity)', 'beds', 'blue', 'BEDS', 'Bed capacity of these rooms. Rooms on hold stay in this total.', ['snapshot' => true]),
        rep_card('occupied', 'Occupied beds', "SUM($occ)", 'beds', 'green', 'OCCUPIED', 'Beds held by tenants with an APPROVED application. Pending applications are not counted.', ['snapshot' => true]),
        rep_card('available', 'Available beds', "SUM(CASE WHEN $unav THEN 0 ELSE GREATEST(rm.capacity - $occ, 0) END)", 'beds', 'blue', 'ASSIGNABLE',
            'Vacant beds in rooms that can take a new tenant.', ['snapshot' => true]),
        rep_card('unavailable', 'Held / unavailable beds', "SUM(CASE WHEN $unav THEN GREATEST(rm.capacity - $occ, 0) ELSE 0 END)", 'beds', 'gray', 'UNAVAILABLE',
            'Vacant beds in rooms on inspection hold or in maintenance. Not assignable.', ['snapshot' => true]),
        rep_card('rate', 'Occupancy rate', "ROUND(100 * SUM($occ) / NULLIF(SUM(rm.capacity), 0), 2)", '%', 'blue', 'RATE',
            'Occupied beds ÷ total beds × 100. Held rooms stay in the total, so a hold lowers the rate.', ['nullable' => true, 'snapshot' => true]),
        rep_card('holds', 'Rooms on inspection hold', 'SUM(rm.inspection_hold = 1)', 'rooms', 'amber', 'ON HOLD', 'Rooms blocked after a critical inspection finding.', ['snapshot' => true]),
        rep_card('pending', 'Pending applications', 'SUM(COALESCE(pa.n, 0))', 'applications', 'amber', 'PENDING', 'Waiting for approval. Not counted as occupants.', ['snapshot' => true]),
        rep_card('billed', 'Rent billed in period', 'SUM(COALESCE(bl.rent, 0))', 'PHP', 'blue', 'BILLED', 'Base rent on bills for the selected months.'),
        rep_card('collected', 'Rent collected in period', 'SUM(COALESCE(cl.rent, 0))', 'PHP', 'green', 'CONFIRMED', 'Rent part of confirmed payments, by confirmation date.'),
    ];
    $label = "(CASE WHEN $unav THEN 'Unavailable (hold / maintenance)' WHEN $occSt = 'vacant' THEN 'Vacant' WHEN $occSt = 'partial' THEN 'Partially occupied' ELSE 'Fully occupied' END)";
    $charts = [
        ['key' => 'status', 'title' => 'Room status distribution', 'type' => 'donut', 'unit' => 'count', 'label' => $label, 'value' => 'COUNT(*)', 'order' => 'value_desc',
         'colors' => ['Fully occupied' => 'green', 'Partially occupied' => 'amber', 'Vacant' => 'blue', 'Unavailable (hold / maintenance)' => 'gray']],
        ['key' => 'building', 'title' => 'Occupancy rate by building', 'type' => 'bar', 'unit' => 'pct',
         'label' => "COALESCE(rm.building, '(No building set)')", 'value' => "ROUND(100 * SUM($occ) / NULLIF(SUM(rm.capacity), 0), 1)", 'order' => 'label', 'default_color' => 'blue'],
    ];
    return [
        'q' => $q, 'from' => $from, 'where' => $where, 'select' => $select, 'columns' => $columns,
        'default_sort' => ['room_id', 'asc'], 'pk' => 'rm.room_id', 'cards' => $cards, 'charts' => $charts, 'applied' => $ap,
        'notes' => ['Occupancy is counted from APPROVED applications. Pending applications are shown separately.',
                    'Hold rule: a room on inspection hold or in maintenance keeps its occupants and its beds stay in the total; its empty beds are listed as unavailable, not available.',
                    'The period only affects the rent, request and inspection columns. Occupancy is the situation right now.'],
        'summary_sheet_totals' => [],
    ];
}

/* ---------- applications ---------- */
function rep_spec_applications(array $cat, array $me, array $in, array $per): array
{
    $q = new RepQ; $where = []; $ap = [];
    $basis = rep_basis($in, $cat, ['applied_at' => ['dt', 'a.applied_at'], 'move_in' => ['dt', 'a.target_move_in_date']]);
    $where[] = rep_basis_where($q, $basis, $per);
    $ap[] = ['Period', $per['label'] . ' — by ' . strtolower($basis[1])];
    $st = rep_enum($in, 'status', $cat['statuses']);
    if ($st !== '') { $where[] = rep_in($q, 'a.status', $st); $ap[] = ['Status', $st]; }
    $t = rep_ints($in, 'tenant_id');
    if ($t !== '') { $where[] = rep_in($q, 'a.student_id', $t); $ap[] = ['Tenant', implode(', ', array_map(fn($i) => rep_tenant_label((int)$i), explode(',', $t)))]; }
    rep_apply_room_building($q, $where, $ap, $in, 'a.room_id', 'rm.building');

    $from = 'applications a JOIN users t ON t.user_id = a.student_id JOIN rooms rm ON rm.room_id = a.room_id';
    $columns = [
        rep_col('app_ref', 'Application', 'text', 14), rep_col('tenant_code', 'Tenant ID', 'text', 14), rep_col('tenant_name', 'Tenant', 'text', 24),
        rep_col('room_id', 'Room', 'text', 10), rep_col('building', 'Building', 'text', 14), rep_col('bed', 'Bed', 'text', 10),
        rep_col('move_in', 'Target move-in', 'date', 14), rep_col('monthly_rate', 'Monthly rate', 'money', 14), rep_col('deposit', 'Deposit', 'money', 14),
        rep_col('due_date', 'Due date', 'date', 13), rep_col('status', 'Status', 'status', 12), rep_col('applied_at', 'Applied', 'datetime', 18),
        rep_col('vacated_at', 'Vacated', 'datetime', 18), rep_col('vacate_reason', 'Vacate reason', 'text', 28, false),
    ];
    $select = [
        'app_ref' => "CONCAT('APP-', LPAD(a.application_id, 5, '0'))", 'tenant_code' => 't.user_code', 'tenant_name' => 't.full_name',
        'room_id' => 'a.room_id', 'building' => 'rm.building', 'bed' => 'a.selected_bed', 'move_in' => 'a.target_move_in_date',
        'monthly_rate' => 'a.monthly_rate', 'deposit' => 'a.deposit_amount', 'due_date' => 'a.due_date', 'status' => 'a.status',
        'applied_at' => 'a.applied_at', 'vacated_at' => 'a.vacated_at', 'vacate_reason' => 'a.vacate_reason',
    ];
    $cards = [
        rep_card('n', 'Applications', 'COUNT(*)', 'applications', 'blue', 'RECORDS', 'Applications matching the filters.'),
        rep_card('pending', 'Pending', "SUM(a.status = 'PENDING')", 'applications', 'amber', 'PENDING', 'Waiting for approval.'),
        rep_card('approved', 'Approved', "SUM(a.status = 'APPROVED')", 'applications', 'green', 'APPROVED', 'Approved — these tenants occupy a bed.'),
        rep_card('rejected', 'Rejected', "SUM(a.status = 'REJECTED')", 'applications', 'red', 'REJECTED', 'Rejected applications.'),
        rep_card('vacated', 'Vacated', "SUM(a.status = 'VACATED')", 'applications', 'gray', 'VACATED', 'Tenants who left the room.'),
    ];
    $charts = [
        ['key' => 'status', 'title' => 'Application status distribution', 'type' => 'donut', 'unit' => 'count', 'label' => 'a.status', 'value' => 'COUNT(*)', 'order' => 'value_desc',
         'colors' => ['PENDING' => 'amber', 'APPROVED' => 'green', 'REJECTED' => 'red', 'VACATED' => 'gray']],
        ['key' => 'monthly', 'title' => 'Applications by month submitted', 'type' => 'bar', 'unit' => 'count', 'label' => "DATE_FORMAT(a.applied_at, '%Y-%m')", 'value' => 'COUNT(*)', 'order' => 'label', 'default_color' => 'blue'],
    ];
    return [
        'q' => $q, 'from' => $from, 'where' => $where, 'select' => $select, 'columns' => $columns,
        'default_sort' => ['applied_at', 'desc'], 'pk' => 'a.application_id', 'cards' => $cards, 'charts' => $charts, 'applied' => $ap,
        'notes' => [], 'summary_sheet_totals' => [],
    ];
}

/* ---------- tenants ---------- */
function rep_spec_tenants(array $cat, array $me, array $in, array $per): array
{
    $q = new RepQ; $where = ["u.role = 'tenant'"]; $ap = [];
    $where[] = rep_range($q, 'u.registered_at', $per);
    $ap[] = ['Registered', $per['label']];
    $st = rep_enum($in, 'status', $cat['statuses']);
    if ($st !== '') { $where[] = rep_in($q, 'u.status', $st); $ap[] = ['Account status', $st]; }

    $occSt = "(CASE WHEN a.application_id IS NOT NULL THEN 'occupying'
                    WHEN EXISTS (SELECT 1 FROM applications x WHERE x.student_id = u.user_id AND x.status = 'PENDING') THEN 'applicant'
                    WHEN EXISTS (SELECT 1 FROM applications x WHERE x.student_id = u.user_id AND x.status = 'VACATED') THEN 'vacated'
                    ELSE 'no_room' END)";
    $os = rep_enum($in, 'occupancy_status', $cat['occupancy_statuses']);
    if ($os !== '') { $where[] = rep_in($q, $occSt, $os); $ap[] = ['Occupancy status', $os]; }
    rep_apply_room_building($q, $where, $ap, $in, 'a.room_id', 'rm.building');

    $from = "users u
        LEFT JOIN applications a ON a.application_id = (SELECT MAX(a2.application_id) FROM applications a2 WHERE a2.student_id = u.user_id AND a2.status = 'APPROVED')
        LEFT JOIN rooms rm ON rm.room_id = a.room_id";
    $unpaid = "(SELECT COUNT(*) FROM bills b WHERE b.tenant_id = u.user_id AND b.status <> 'PAID')";
    $columns = [
        rep_col('tenant_code', 'Tenant ID', 'text', 14), rep_col('tenant_name', 'Tenant', 'text', 24), rep_col('account_status', 'Account status', 'status', 16),
        rep_col('registered_at', 'Registered', 'datetime', 18), rep_col('approved_at', 'Approved', 'datetime', 18),
        rep_col('room_id', 'Room', 'text', 10), rep_col('building', 'Building', 'text', 14), rep_col('bed', 'Bed', 'text', 10), rep_col('move_in', 'Target move-in', 'date', 14),
        rep_col('occupancy', 'Occupancy', 'status', 14), rep_col('deposit_balance', 'Deposit balance', 'money', 14),
        rep_col('unpaid_bills', 'Unpaid bills', 'int', 12),
    ];
    $select = [
        'tenant_code' => 'u.user_code', 'tenant_name' => 'u.full_name', 'account_status' => 'u.status', 'registered_at' => 'u.registered_at',
        'approved_at' => 'u.approved_at', 'room_id' => 'a.room_id', 'building' => 'rm.building', 'bed' => 'a.selected_bed',
        'move_in' => 'a.target_move_in_date', 'occupancy' => $occSt,
        'deposit_balance' => "(SELECT COALESCE(SUM(CASE WHEN pp.payment_type = 'deposit' THEN pp.amount WHEN pp.payment_type = 'deposit_used' THEN -pp.amount ELSE 0 END), 0)
                               FROM payments pp WHERE pp.tenant_id = u.user_id AND pp.status = 'PAID' AND pp.payment_type IN ('deposit','deposit_used'))",
        'unpaid_bills' => $unpaid,
    ];
    $cards = [
        rep_card('n', 'Tenant accounts', 'COUNT(*)', 'tenants', 'blue', 'RECORDS', 'Tenant accounts matching the filters.'),
        rep_card('approved', 'Approved accounts', "SUM(u.status = 'approved')", 'tenants', 'green', 'APPROVED', 'Accounts approved to use the system.'),
        rep_card('pending', 'Awaiting approval', "SUM(u.status = 'pending_approval')", 'tenants', 'amber', 'PENDING', 'Accounts waiting for an administrator.'),
        rep_card('occupying', 'Currently in a room', 'SUM(a.application_id IS NOT NULL)', 'tenants', 'green', 'OCCUPYING', 'Tenants with an APPROVED application.'),
        rep_card('inactive', 'Rejected / expired / voided', "SUM(u.status IN ('rejected','expired','voided'))", 'tenants', 'gray', 'INACTIVE', 'Accounts that did not become active.'),
        rep_card('suspended', 'Suspended', "SUM(u.status = 'suspended')", 'tenants', 'red', 'SUSPENDED', 'Accounts suspended by a Super Admin.'),
    ];
    $charts = [
        ['key' => 'status', 'title' => 'Account status', 'type' => 'donut', 'unit' => 'count', 'label' => 'u.status', 'value' => 'COUNT(*)', 'order' => 'value_desc',
         'colors' => ['approved' => 'green', 'pending_approval' => 'amber', 'rejected' => 'red', 'suspended' => 'red', 'expired' => 'gray', 'voided' => 'gray']],
        ['key' => 'occupancy', 'title' => 'Occupancy status', 'type' => 'donut', 'unit' => 'count', 'label' => $occSt, 'value' => 'COUNT(*)', 'order' => 'value_desc',
         'colors' => ['occupying' => 'green', 'applicant' => 'amber', 'vacated' => 'gray', 'no_room' => 'blue']],
    ];
    return [
        'q' => $q, 'from' => $from, 'where' => $where, 'select' => $select, 'columns' => $columns,
        'default_sort' => ['registered_at', 'desc'], 'pk' => 'u.user_id', 'cards' => $cards, 'charts' => $charts, 'applied' => $ap,
        'notes' => ['Only tenant accounts are listed. Private notes, contact details, passwords and profile photos are never included.'],
        'summary_sheet_totals' => [],
    ];
}

/* ---------- maintenance ---------- */
function rep_spec_maintenance(array $cat, array $me, array $in, array $per): array
{
    $q = new RepQ; $where = []; $ap = [];
    $basis = rep_basis($in, $cat, ['submitted' => ['dt', 'r.created_at'], 'resolved' => ['dt', 'r.resolved_at']]);
    $where[] = rep_basis_where($q, $basis, $per);
    $ap[] = ['Period', $per['label'] . ' — by ' . strtolower($basis[1])];

    $st = rep_enum($in, 'status', $cat['statuses']);
    if ($st !== '') {
        $vals = [];
        foreach (explode(',', $st) as $s) { if ($s === 'OPEN') { $vals[] = 'PENDING'; $vals[] = 'IN PROGRESS'; } else { $vals[] = $s; } }
        $where[] = rep_in($q, 'r.status', implode(',', array_unique($vals)));
        $ap[] = ['Status', str_replace('OPEN', 'Open (pending + in progress)', str_replace(',', ', ', $st))];
    }
    $c = rep_enum($in, 'category');
    if ($c !== '') { $where[] = rep_in($q, 'r.category', $c); $ap[] = ['Category', $c]; }
    $u = rep_enum($in, 'urgency', $cat['urgencies']);
    if ($u !== '') { $where[] = rep_in($q, 'r.urgency', $u); $ap[] = ['Priority', $u]; }
    $rids = rep_ints($in, 'repairman_id');
    if ($rids !== '') {
        $ids = explode(',', $rids); $conds = []; $labels = [];
        if (in_array('0', $ids, true)) { $conds[] = 'r.assigned_to IS NULL'; $labels[] = 'Unassigned'; }
        $named = array_values(array_diff($ids, ['0']));
        if ($named) { $conds[] = rep_in($q, 'r.assigned_to', implode(',', $named)); foreach ($named as $i) $labels[] = rep_user_label((int)$i); }
        $where[] = '(' . implode(' OR ', $conds) . ')'; $ap[] = ['Assigned repairman', implode(', ', $labels)];
    }
    rep_apply_room_building($q, $where, $ap, $in, 'r.room_id', 'rm.building');

    $sla = enh_sla_sql('r.urgency');
    $open = "r.status IN ('PENDING','IN PROGRESS')";
    $from = 'repairs r JOIN rooms rm ON rm.room_id = r.room_id
             LEFT JOIN users ua ON ua.user_id = r.assigned_to
             LEFT JOIN repair_ratings rr ON rr.ticket_id = r.ticket_id';
    $columns = [
        rep_col('ticket_ref', 'Request', 'text', 11), rep_col('room_id', 'Room', 'text', 10), rep_col('building', 'Building', 'text', 14),
        rep_col('category', 'Category', 'text', 16), rep_col('priority', 'Priority', 'status', 10), rep_col('repairman', 'Assigned repairman', 'text', 22),
        rep_col('status', 'Status', 'status', 13), rep_col('submitted_at', 'Submitted', 'datetime', 18), rep_col('resolved_at', 'Resolved', 'datetime', 18),
        rep_col('hours_open', 'Hours to resolve / open', 'int', 14), rep_col('sla', 'Service target', 'status', 16),
        rep_col('verification', 'Tenant verification', 'text', 18), rep_col('description', 'Description', 'text', 40, false),
    ];
    $select = [
        'ticket_ref' => "CONCAT('TK-', LPAD(r.ticket_id, 4, '0'))", 'room_id' => 'r.room_id', 'building' => 'rm.building', 'category' => 'r.category',
        'priority' => 'r.urgency', 'repairman' => 'ua.full_name', 'status' => 'r.status', 'submitted_at' => 'r.created_at', 'resolved_at' => 'r.resolved_at',
        'hours_open' => "(CASE WHEN r.status = 'RESOLVED' AND r.resolved_at IS NOT NULL THEN TIMESTAMPDIFF(HOUR, r.created_at, r.resolved_at)
                               WHEN $open THEN TIMESTAMPDIFF(HOUR, r.created_at, NOW()) ELSE NULL END)",
        'sla' => "(CASE WHEN $open AND TIMESTAMPDIFF(HOUR, r.created_at, NOW()) > $sla THEN 'Overdue'
                        WHEN $open THEN 'On track'
                        WHEN r.status = 'RESOLVED' AND r.resolved_at IS NOT NULL AND TIMESTAMPDIFF(HOUR, r.created_at, r.resolved_at) > $sla THEN 'Resolved late'
                        WHEN r.status = 'RESOLVED' THEN 'Resolved on time' ELSE NULL END)",
        'verification' => "(CASE WHEN rr.rating_id IS NOT NULL THEN CONCAT('Rated ', rr.rating, '/5') WHEN r.status = 'RESOLVED' THEN 'Not yet rated' ELSE NULL END)",
        'description' => 'r.description',
    ];
    $cards = [
        rep_card('n', 'Requests', 'COUNT(*)', 'requests', 'blue', 'RECORDS', 'Maintenance requests matching the filters.'),
        rep_card('unresolved', 'Unresolved', "SUM($open)", 'requests', 'amber', 'OPEN', 'Pending or in progress.'),
        rep_card('resolved', 'Resolved', "SUM(r.status = 'RESOLVED')", 'requests', 'green', 'RESOLVED', 'Completed repairs.'),
        rep_card('critical', 'High-priority, unresolved', "SUM($open AND r.urgency = 'High')", 'requests', 'red', 'CRITICAL', 'High-priority requests still open.'),
        rep_card('overdue', 'Past service target', "SUM($open AND TIMESTAMPDIFF(HOUR, r.created_at, NOW()) > $sla)", 'requests', 'red', 'OVERDUE',
            'Open requests older than their service target (High 24 h, Medium 72 h, Low 168 h).', ['snapshot' => true]),
        rep_card('cancelled', 'Cancelled', "SUM(r.status = 'CANCELLED')", 'requests', 'gray', 'CANCELLED', 'Cancelled requests.'),
        rep_card('avg', 'Average hours to resolve', "ROUND(AVG(CASE WHEN r.status = 'RESOLVED' AND r.resolved_at IS NOT NULL THEN TIMESTAMPDIFF(HOUR, r.created_at, r.resolved_at) END), 1)",
            'hours', 'blue', 'AVERAGE', 'Mean time from submission to resolution, resolved requests only.', ['nullable' => true]),
    ];
    $charts = [
        ['key' => 'category_status', 'title' => 'Requests by category and status', 'type' => 'stacked', 'unit' => 'count',
         'label' => 'r.category', 'series' => 'r.status', 'value' => 'COUNT(*)', 'order' => 'label',
         'colors' => ['PENDING' => 'amber', 'IN PROGRESS' => 'blue', 'RESOLVED' => 'green', 'CANCELLED' => 'gray']],
        ['key' => 'completion', 'title' => 'Completed vs unresolved', 'type' => 'donut', 'unit' => 'count',
         'label' => "(CASE WHEN r.status = 'RESOLVED' THEN 'Completed' WHEN $open THEN 'Unresolved' ELSE 'Cancelled' END)", 'value' => 'COUNT(*)', 'order' => 'value_desc',
         'colors' => ['Completed' => 'green', 'Unresolved' => 'amber', 'Cancelled' => 'gray']],
    ];
    return [
        'q' => $q, 'from' => $from, 'where' => $where, 'select' => $select, 'columns' => $columns,
        'default_sort' => ['submitted_at', 'desc'], 'pk' => 'r.ticket_id', 'cards' => $cards, 'charts' => $charts, 'applied' => $ap,
        'notes' => ['"Tenant verification" is the tenant rating given after a repair. The system has no other verification step.',
                    'Maintenance costs are not recorded, so repairs carry no expense figure.'],
        'summary_sheet_totals' => [],
    ];
}

function rep_user_label(int $id): string
{
    $q = new RepQ;
    $r = rep_one('SELECT user_code, full_name FROM users WHERE user_id = ' . $q->b($id), $q);
    return $r ? $r['full_name'] . ' (' . $r['user_code'] . ')' : '#' . $id;
}

/* ---------- inspections ---------- */
function rep_spec_inspections(array $cat, array $me, array $in, array $per): array
{
    $q = new RepQ; $where = []; $ap = [];
    $basis = rep_basis($in, $cat, ['started' => ['dt', 'ri.started_at'], 'completed' => ['dt', 'ri.completed_at']]);
    $where[] = rep_basis_where($q, $basis, $per);
    $ap[] = ['Period', $per['label'] . ' — by ' . strtolower($basis[1])];
    $st = rep_enum($in, 'status', $cat['statuses']);
    if ($st !== '') { $where[] = rep_in($q, 'ri.status', $st); $ap[] = ['Status', $st]; }
    $oc = rep_enum($in, 'outcome', $cat['outcomes']);
    if ($oc !== '') { $where[] = rep_in($q, 'ri.outcome', $oc); $ap[] = ['Outcome', $oc]; }
    $ty = rep_enum($in, 'inspection_type', $cat['inspection_types']);
    if ($ty !== '') { $where[] = rep_in($q, 'ri.inspection_type', $ty); $ap[] = ['Inspection type', $ty]; }
    rep_apply_room_building($q, $where, $ap, $in, 'ri.room_id', 'rm.building');

    $from = 'room_inspections ri JOIN rooms rm ON rm.room_id = ri.room_id LEFT JOIN users ins ON ins.user_id = ri.inspector_id';
    $columns = [
        rep_col('inspection_ref', 'Inspection', 'text', 12), rep_col('room_id', 'Room', 'text', 10), rep_col('building', 'Building', 'text', 14),
        rep_col('type', 'Type', 'text', 20), rep_col('status', 'Status', 'status', 13), rep_col('outcome', 'Outcome', 'status', 15),
        rep_col('critical_items', 'Critical items needing attention', 'int', 16), rep_col('started_at', 'Started', 'datetime', 18),
        rep_col('completed_at', 'Completed', 'datetime', 18), rep_col('inspector', 'Inspector', 'text', 22), rep_col('repair_ref', 'Related request', 'text', 12),
        rep_col('room_on_hold', 'Room on hold now', 'text', 12), rep_col('findings', 'Findings', 'text', 40, false),
    ];
    $select = [
        'inspection_ref' => "CONCAT('INS-', LPAD(ri.inspection_id, 4, '0'))", 'room_id' => 'ri.room_id', 'building' => 'rm.building',
        'type' => 'ri.inspection_type', 'status' => 'ri.status', 'outcome' => 'ri.outcome',
        'critical_items' => "(SELECT COUNT(*) FROM inspection_results x WHERE x.inspection_id = ri.inspection_id AND x.result = 'needs_attention' AND x.is_critical = 1)",
        'started_at' => 'ri.started_at', 'completed_at' => 'ri.completed_at', 'inspector' => 'ins.full_name',
        'repair_ref' => "(CASE WHEN ri.repair_id IS NULL THEN NULL ELSE CONCAT('TK-', LPAD(ri.repair_id, 4, '0')) END)",
        'room_on_hold' => "(CASE WHEN rm.inspection_hold = 1 THEN 'Yes' ELSE 'No' END)", 'findings' => 'ri.findings',
    ];
    $cards = [
        rep_card('n', 'Inspections', 'COUNT(*)', 'inspections', 'blue', 'RECORDS', 'Inspections matching the filters.'),
        rep_card('completed', 'Completed', "SUM(ri.status = 'completed')", 'inspections', 'green', 'COMPLETED', 'Finished inspections.'),
        rep_card('progress', 'In progress', "SUM(ri.status = 'in_progress')", 'inspections', 'amber', 'IN PROGRESS', 'Started but not finished.'),
        rep_card('critical', 'Critical issues', "SUM(ri.outcome = 'critical_issue')", 'inspections', 'red', 'CRITICAL', 'Completed with a critical finding (puts the room on hold).'),
        rep_card('minor', 'Minor issues', "SUM(ri.outcome = 'minor_issues')", 'inspections', 'amber', 'MINOR', 'Completed with minor issues.'),
        rep_card('passed', 'Passed', "SUM(ri.outcome = 'passed')", 'inspections', 'green', 'PASSED', 'Completed with no issues.'),
        rep_card('cancelled', 'Cancelled', "SUM(ri.status = 'cancelled')", 'inspections', 'gray', 'CANCELLED', 'Cancelled inspections.'),
    ];
    $charts = [
        ['key' => 'outcome', 'title' => 'Inspection outcomes', 'type' => 'donut', 'unit' => 'count', 'label' => "COALESCE(ri.outcome, 'no outcome yet')", 'value' => 'COUNT(*)', 'order' => 'value_desc',
         'colors' => ['passed' => 'green', 'minor_issues' => 'amber', 'critical_issue' => 'red', 'no outcome yet' => 'gray']],
        ['key' => 'status', 'title' => 'Inspection status', 'type' => 'donut', 'unit' => 'count', 'label' => 'ri.status', 'value' => 'COUNT(*)', 'order' => 'value_desc',
         'colors' => ['completed' => 'green', 'in_progress' => 'amber', 'cancelled' => 'gray']],
    ];
    return [
        'q' => $q, 'from' => $from, 'where' => $where, 'select' => $select, 'columns' => $columns,
        'default_sort' => ['started_at', 'desc'], 'pk' => 'ri.inspection_id', 'cards' => $cards, 'charts' => $charts, 'applied' => $ap,
        'notes' => [], 'summary_sheet_totals' => [],
    ];
}

/* ---------- approvals (scoped by the same visibility rule as the Approvals page) ---------- */
function rep_spec_approvals(array $cat, array $me, array $in, array $per): array
{
    $q = new RepQ; $ap = [];
    $where = [approval_visibility($me)]; // alias "ar"; identical rule to the Approvals screen
    $basis = rep_basis($in, $cat, ['submitted' => ['dt', 'ar.submitted_at'], 'decided' => ['dt', 'ar.decided_at']]);
    $where[] = rep_basis_where($q, $basis, $per);
    $ap[] = ['Period', $per['label'] . ' — by ' . strtolower($basis[1])];
    $st = rep_enum($in, 'status', $cat['statuses']);
    if ($st !== '') { $where[] = rep_in($q, 'ar.status', $st); $ap[] = ['Decision / status', $st]; }
    $ty = rep_enum($in, 'approval_type', $cat['approval_types']);
    if ($ty !== '') { $where[] = rep_in($q, 'ar.request_type', $ty); $ap[] = ['Approval type', $ty]; }
    $d = rep_ints($in, 'decided_by');
    if ($d !== '') { $where[] = rep_in($q, 'ar.decided_by', $d); $ap[] = ['Administrator', implode(', ', array_map(fn($i) => rep_user_label((int)$i), explode(',', $d)))]; }

    $from = 'approval_requests ar LEFT JOIN users du ON du.user_id = ar.decided_by';
    $columns = [
        rep_col('request_ref', 'Request', 'text', 12), rep_col('type', 'Type', 'text', 13), rep_col('applicant_code', 'Applicant ID', 'text', 14),
        rep_col('applicant_name', 'Applicant', 'text', 24), rep_col('applicant_role', 'Applicant role', 'text', 14), rep_col('detail', 'Detail', 'text', 30, false),
        rep_col('status', 'Status', 'status', 12), rep_col('cycle', 'Attempt', 'int', 9), rep_col('submitted_at', 'Submitted', 'datetime', 18),
        rep_col('expires_at', 'Expires', 'datetime', 18), rep_col('decided_by', 'Decided by', 'text', 22), rep_col('decided_at', 'Decided', 'datetime', 18),
        rep_col('decision_reason', 'Reason', 'text', 30, false), rep_col('events', 'History events', 'int', 12),
    ];
    $select = [
        'request_ref' => "CONCAT('APR-', LPAD(ar.request_id, 5, '0'))", 'type' => 'ar.request_type', 'applicant_code' => 'ar.applicant_code',
        'applicant_name' => 'ar.applicant_name', 'applicant_role' => 'ar.applicant_role', 'detail' => 'ar.detail', 'status' => 'ar.status',
        'cycle' => 'ar.cycle', 'submitted_at' => 'ar.submitted_at', 'expires_at' => 'ar.expires_at', 'decided_by' => 'du.full_name',
        'decided_at' => 'ar.decided_at', 'decision_reason' => 'ar.decision_reason',
        'events' => '(SELECT COUNT(*) FROM approval_history h WHERE h.request_id = ar.request_id)',
    ];
    $cards = [
        rep_card('n', 'Approval requests', 'COUNT(*)', 'requests', 'blue', 'RECORDS', 'Requests you are allowed to see, matching the filters.'),
        rep_card('pending', 'Pending', "SUM(ar.status = 'pending')", 'requests', 'amber', 'PENDING', 'Waiting for a decision.'),
        rep_card('approved', 'Approved', "SUM(ar.status = 'approved')", 'requests', 'green', 'APPROVED', 'Successful approvals.'),
        rep_card('rejected', 'Rejected', "SUM(ar.status = 'rejected')", 'requests', 'red', 'REJECTED', 'Rejected requests.'),
        rep_card('expired', 'Expired / voided', "SUM(ar.status IN ('expired','voided'))", 'requests', 'gray', 'EXPIRED', 'Not decided within the waiting period.'),
    ];
    $charts = [
        ['key' => 'activity', 'title' => 'Approval activity over time (by month submitted)', 'type' => 'stacked', 'unit' => 'count',
         'label' => "DATE_FORMAT(ar.submitted_at, '%Y-%m')", 'series' => 'ar.status', 'value' => 'COUNT(*)', 'order' => 'label',
         'colors' => ['pending' => 'amber', 'approved' => 'green', 'rejected' => 'red', 'expired' => 'gray', 'voided' => 'gray']],
        ['key' => 'status', 'title' => 'Decision status', 'type' => 'donut', 'unit' => 'count', 'label' => 'ar.status', 'value' => 'COUNT(*)', 'order' => 'value_desc',
         'colors' => ['pending' => 'amber', 'approved' => 'green', 'rejected' => 'red', 'expired' => 'gray', 'voided' => 'gray']],
    ];
    return [
        'q' => $q, 'from' => $from, 'where' => $where, 'select' => $select, 'columns' => $columns,
        'default_sort' => ['submitted_at', 'desc'], 'pk' => 'ar.request_id', 'cards' => $cards, 'charts' => $charts, 'applied' => $ap,
        'notes' => ['You only see the approval requests your role is allowed to review. Viewing this report never expires or changes a request.',
                    'A request past its deadline can still show "pending" until the system\'s own expiry job records it. This report does not run that job.'],
        'summary_sheet_totals' => [], 'extra_export' => 'approval_events',
    ];
}

/* ---------- audit log ---------- */
function rep_spec_audit(array $cat, array $me, array $in, array $per): array
{
    $q = new RepQ; $where = []; $ap = [];
    $where[] = rep_range($q, 'al.log_timestamp', $per);
    $ap[] = ['Period', $per['label']];
    $a = rep_enum($in, 'audit_action');
    if ($a !== '') { $where[] = rep_in($q, 'al.action', $a); $ap[] = ['Action', $a]; }
    $u = rep_ints($in, 'user_id');
    if ($u !== '') { $where[] = rep_in($q, 'al.user_id', $u); $ap[] = ['User', implode(', ', array_map(fn($i) => rep_user_label((int)$i), explode(',', $u)))]; }

    $from = 'audit_log al JOIN users u ON u.user_id = al.user_id';
    $columns = [
        rep_col('logged_at', 'Time', 'datetime', 18), rep_col('user_code', 'User ID', 'text', 14), rep_col('user_name', 'User', 'text', 24),
        rep_col('action', 'Action', 'text', 16), rep_col('details', 'Details', 'text', 70, false),
    ];
    $select = ['logged_at' => 'al.log_timestamp', 'user_code' => 'u.user_code', 'user_name' => 'u.full_name', 'action' => 'al.action', 'details' => 'al.details'];
    $cards = [
        rep_card('n', 'Logged events', 'COUNT(*)', 'events', 'blue', 'RECORDS', 'Audit events matching the filters.'),
        rep_card('users', 'Distinct users', 'COUNT(DISTINCT al.user_id)', 'users', 'blue', 'USERS', 'Different accounts that appear in these events.'),
    ];
    $charts = [
        ['key' => 'action', 'title' => 'Events by action', 'type' => 'bar', 'unit' => 'count', 'label' => 'al.action', 'value' => 'COUNT(*)', 'order' => 'value_desc', 'default_color' => 'blue'],
        ['key' => 'monthly', 'title' => 'Events by month', 'type' => 'bar', 'unit' => 'count', 'label' => "DATE_FORMAT(al.log_timestamp, '%Y-%m')", 'value' => 'COUNT(*)', 'order' => 'label', 'default_color' => 'blue'],
    ];
    return [
        'q' => $q, 'from' => $from, 'where' => $where, 'select' => $select, 'columns' => $columns,
        'default_sort' => ['logged_at', 'desc'], 'pk' => 'al.log_id', 'cards' => $cards, 'charts' => $charts, 'applied' => $ap,
        'notes' => ['Audit history is append-only. Running or exporting this report does not change it.'], 'summary_sheet_totals' => [],
    ];
}

/* ============================================================
 * Generic engine
 * ============================================================ */

function rep_cast_row(array $row, array $columns): array
{
    foreach ($columns as $c) {
        $k = $c['key'];
        if (!array_key_exists($k, $row) || $row[$k] === null) continue;
        switch ($c['type']) {
            case 'int':   $row[$k] = (int)$row[$k]; break;
            case 'money': case 'num': case 'pct': $row[$k] = round((float)$row[$k], 2); break;
        }
    }
    return $row;
}

function rep_where_sql(array $spec): string
{
    return $spec['where'] ? implode(' AND ', $spec['where']) : '1=1';
}

function rep_select_sql(array $spec): string
{
    $parts = [];
    foreach ($spec['select'] as $k => $sql) $parts[] = "$sql AS `$k`";
    return implode(', ', $parts);
}

function rep_sort(array $spec, array $in): array
{
    $keys = [];
    foreach ($spec['columns'] as $c) if ($c['sortable']) $keys[] = $c['key'];
    $sk = rep_str($in, 'sort', 30);
    if ($sk === '') return $spec['default_sort'];
    if (!in_array($sk, $keys, true)) throw new RepError('Invalid sort column.');
    $dir = strtolower(rep_str($in, 'dir', 4));
    if ($dir !== '' && !in_array($dir, ['asc', 'desc'], true)) throw new RepError('Invalid sort direction.');
    return [$sk, $dir === '' ? 'asc' : $dir];
}

function rep_cards_values(array $spec): array
{
    $parts = [];
    foreach ($spec['cards'] as $i => $c) {
        $parts[] = (!empty($c['nullable']) ? "({$c['sql']})" : "COALESCE(({$c['sql']}), 0)") . " AS c$i";
    }
    $sql = 'SELECT ' . implode(', ', $parts) . ' FROM ' . $spec['from'] . ' WHERE ' . rep_where_sql($spec);
    $row = rep_one($sql, $spec['q']);
    $out = [];
    foreach ($spec['cards'] as $i => $c) {
        $v = $row["c$i"] ?? null;
        $out[$c['key']] = $v === null ? null : round((float)$v, 2);
    }
    return $out;
}

function rep_charts(array $spec): array
{
    $out = [];
    foreach ($spec['charts'] as $ch) {
        $order = ($ch['order'] ?? 'label') === 'value_desc' ? 'v DESC, l ASC' : 'l ASC';
        $stacked = ($ch['type'] === 'stacked');
        $sql = 'SELECT ' . $ch['label'] . ' AS l, ' . ($stacked ? $ch['series'] . ' AS s, ' : '') . 'COALESCE(' . $ch['value'] . ', 0) AS v'
             . ' FROM ' . $spec['from'] . ' WHERE ' . rep_where_sql($spec)
             . ' GROUP BY l' . ($stacked ? ', s' : '') . ' ORDER BY ' . $order . ' LIMIT ' . ($stacked ? 300 : 36);
        $rows = rep_all($sql, $spec['q']);
        $labels = []; $series = [];
        if ($stacked) {
            $names = [];
            foreach ($rows as $r) { $labels[(string)$r['l']] = true; $names[(string)$r['s']] = true; }
            $labels = array_keys($labels); $names = array_keys($names);
            foreach ($names as $n) {
                $vals = array_fill(0, count($labels), 0);
                foreach ($rows as $r) if ((string)$r['s'] === $n) $vals[array_search((string)$r['l'], $labels, true)] = (float)$r['v'];
                $series[] = ['name' => $n, 'color' => ($ch['colors'][$n] ?? 'blue'), 'values' => $vals];
            }
        } else {
            $vals = []; $colors = [];
            foreach ($rows as $r) {
                $labels[] = (string)$r['l']; $vals[] = round((float)$r['v'], 2);
                $colors[] = $ch['colors'][(string)$r['l']] ?? ($ch['default_color'] ?? 'blue');
            }
            $series[] = ['name' => $ch['title'], 'color' => ($ch['default_color'] ?? 'blue'), 'values' => $vals, 'colors' => $colors];
        }
        $sum = 0.0; foreach ($series as $s) foreach ($s['values'] as $v) $sum += abs($v);
        $out[] = ['key' => $ch['key'], 'title' => $ch['title'], 'type' => $ch['type'], 'unit' => $ch['unit'], 'labels' => $labels, 'series' => $series, 'empty' => ($labels === [] || $sum == 0.0)];
    }
    return $out;
}

/** Percent change, null when the baseline is zero (no division error, no fake number). */
function rep_change(?float $cur, ?float $base): array
{
    if ($cur === null || $base === null) return ['delta' => null, 'pct' => null, 'note' => 'Not comparable'];
    $d = round($cur - $base, 2);
    if (abs($base) < 0.005) return ['delta' => $d, 'pct' => null, 'note' => abs($cur) < 0.005 ? 'No change (both zero)' : 'No baseline (previous period was zero)'];
    return ['delta' => $d, 'pct' => round($d / abs($base) * 100, 2), 'note' => ''];
}

function rep_run(array $me, string $key, array $in): array
{
    $cat = rep_authorize($me, $key);
    if ($key === 'financial') { require_once __DIR__ . '/reports_financial.php'; return rep_financial_run($me, $in, $cat); }

    $per  = rep_period($in, $cat['default_period']);
    $spec = rep_spec($key, $me, $in, $per);
    $cmpPer = !empty($cat['compare']) ? rep_compare_period($in, $per) : null;

    $pdo = db();
    $pdo->beginTransaction(); // one consistent snapshot for cards, charts and rows
    try {
        $total = (int)rep_one('SELECT COUNT(*) AS n FROM ' . $spec['from'] . ' WHERE ' . rep_where_sql($spec), $spec['q'])['n'];

        [$sk, $dir] = rep_sort($spec, $in);
        $perPage = rep_int($in, 'per_page'); if (!in_array($perPage, [25, 50, 100, 200], true)) $perPage = 50;
        $pages = max(1, (int)ceil($total / $perPage));
        $page = min(max(1, rep_int($in, 'page')), $pages);
        $off = ($page - 1) * $perPage;
        $dirSql = $dir === 'desc' ? 'DESC' : 'ASC';
        $rows = rep_all('SELECT ' . rep_select_sql($spec) . ' FROM ' . $spec['from'] . ' WHERE ' . rep_where_sql($spec)
            . " ORDER BY `$sk` $dirSql, {$spec['pk']} $dirSql LIMIT $perPage OFFSET $off", $spec['q']);
        foreach ($rows as &$r) $r = rep_cast_row($r, $spec['columns']);
        unset($r);

        $cur = rep_cards_values($spec);
        $prev = null;
        if ($cmpPer) $prev = rep_cards_values(rep_spec($key, $me, $in, $cmpPer));
        $charts = rep_charts($spec);
    } finally {
        if ($pdo->inTransaction()) $pdo->rollBack();
    }

    $cards = [];
    foreach ($spec['cards'] as $c) {
        $v = $cur[$c['key']];
        $card = ['key' => $c['key'], 'title' => $c['title'], 'value' => $v, 'unit' => $c['unit'], 'color' => $c['color'], 'tag' => $c['tag'],
                 'hint' => $c['hint'], 'period' => empty($c['snapshot']) ? $per['label'] : 'Current status', 'compare' => null];
        if ($prev !== null && empty($c['snapshot'])) {
            $card['compare'] = array_merge(['label' => $cmpPer['label'], 'previous' => $prev[$c['key']]], rep_change($v, $prev[$c['key']]));
        }
        $cards[] = $card;
    }
    return [
        'report' => $key, 'title' => $cat['label'], 'period' => $per, 'compare_period' => $cmpPer, 'applied' => $spec['applied'],
        'columns' => array_map(fn($c) => ['key' => $c['key'], 'label' => $c['label'], 'type' => $c['type'], 'sortable' => $c['sortable']], $spec['columns']),
        'rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages, 'per_page' => $perPage, 'sort' => [$sk, $dir],
        'cards' => $cards, 'charts' => $charts, 'notes' => $spec['notes'], 'generated_at' => rep_now()['now'],
    ];
}

/* ============================================================
 * Overview: the five numbers shown before any report is opened.
 * Each one is read from the same report definitions the detail reports use,
 * so the overview can never disagree with the tables below it.
 * ============================================================ */

function rep_overview(array $me, array $in): array
{
    $per = rep_period($in, 'this_month');
    $all = rep_period(['period' => 'all'], 'all');
    $rid = rep_enum($in, 'room_id');
    $bf  = $rid !== '' ? ['room_id' => $rid] : [];   // optional room filter for every figure that has a room
    $pdo = db();
    $pdo->beginTransaction(); // one consistent snapshot
    try {
        $collected = rep_cards_values(rep_spec('payments', $me, ['date_basis' => 'confirmed'] + $bf, $per))['confirmed'];
        $owed      = rep_cards_values(rep_spec('bills', $me, $bf, $all))['outstanding'];
        $beds      = rep_cards_values(rep_spec('rooms', $me, $bf, $all));
        $payPend   = (int)rep_cards_values(rep_spec('payments', $me, ['date_basis' => 'submitted', 'status' => 'PENDING'] + $bf, $all))['n'];
        $apprPend  = (int)rep_cards_values(rep_spec('approvals', $me, ['status' => 'pending'], $all))['pending'];
    } finally {
        if ($pdo->inTransaction()) $pdo->rollBack();
    }
    $mk = fn($key, $title, $value, $unit, $color, $tag, $hint, $period) =>
        ['key' => $key, 'title' => $title, 'value' => $value, 'unit' => $unit, 'color' => $color, 'tag' => $tag, 'hint' => $hint, 'period' => $period, 'compare' => null];
    return [
        'period' => $per, 'generated_at' => rep_now()['now'],
        'cards' => [
            $mk('collected', 'Total collected payments', $collected, 'PHP', 'green', 'CONFIRMED', 'Approved payments of real money. Deposit applications are not new cash.', $per['label']),
            $mk('outstanding', 'Total outstanding balances', $owed, 'PHP', 'amber', 'AWAITING PAYMENT', 'Unpaid balance of bills not yet settled.', 'Current status'),
            $mk('occupied', 'Occupied beds', $beds['occupied'], 'beds', 'green', 'OCCUPIED', 'Beds held by tenants with an approved application.', 'Current status'),
            $mk('available', 'Available beds', $beds['available'], 'beds', 'blue', 'ASSIGNABLE', 'Free beds in rooms with no inspection hold or maintenance.', 'Current status'),
            $mk('pending', 'Pending payments & approvals', $payPend + $apprPend, 'items', 'amber', 'NEEDS ACTION',
                $payPend . ' payment(s) awaiting approval, ' . $apprPend . ' approval request(s) you can decide or see.', 'Current status'),
        ],
    ];
}

/* ============================================================
 * Excel export
 * ============================================================ */

function rep_export_filename(string $key, array $per): string
{
    $tag = $per['from'] === null ? 'all' : ($per['key'] === 'month' || $per['key'] === 'this_month' || $per['key'] === 'last_month'
        ? substr($per['from'], 0, 7) : $per['from'] . '_to_' . $per['to']);
    return 'DormFlow_' . $key . '_' . $tag . '_' . date('Ymd_His') . '.xlsx';
}

/** Builds the workbook for a report and returns [XlsxWriter, filename, rowCount]. Used by reports_export and by tests. */
function rep_export_build(array $me, string $key, array $in): array
{
    $cat = rep_authorize($me, $key);
    @set_time_limit(300);
    if ($key === 'financial') { require_once __DIR__ . '/reports_financial.php'; return rep_financial_export($me, $in, $cat); }

    $per  = rep_period($in, $cat['default_period']);
    $spec = rep_spec($key, $me, $in, $per);
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $total = (int)rep_one('SELECT COUNT(*) AS n FROM ' . $spec['from'] . ' WHERE ' . rep_where_sql($spec), $spec['q'])['n'];
        if ($total === 0) throw new RepError('No records match the selected filters, so there is nothing to export.', 422);
        if (defined('REPORT_EXPORT_MAX_ROWS') && $total > REPORT_EXPORT_MAX_ROWS) {
            throw new RepError('This export has ' . number_format($total) . ' rows, above the limit of ' . number_format(REPORT_EXPORT_MAX_ROWS) . '. Narrow the filters.', 422);
        }
        [$sk, $dir] = rep_sort($spec, $in);
        $dirSql = $dir === 'desc' ? 'DESC' : 'ASC';

        $w = new XlsxWriter();
        $cardVals = rep_cards_values($spec);

        // ---- Summary sheet ----
        $s = $w->sheet('Summary');
        $w->title($s, 'DormFlow — ' . $cat['label'] . ' report');
        $w->kv($s, 'Generated', rep_now()['now'], 'datetime');
        $w->kv($s, 'Generated by', $me['full_name'] . ' (' . $me['user_code'] . ', ' . $me['role'] . ')');
        $w->kv($s, 'Reporting period', $per['label']);
        $w->kv($s, 'Records exported', $total, 'int');
        $w->blank($s);
        $w->title($s, 'Applied filters');
        foreach ($spec['applied'] as $a) $w->kv($s, $a[0], $a[1]);
        $w->blank($s);
        $w->title($s, 'Summary');
        foreach ($spec['cards'] as $c) {
            $type = $c['unit'] === 'PHP' ? 'money' : ($c['unit'] === '%' ? 'pct' : 'num');
            $v = $cardVals[$c['key']];
            if ($v === null) $w->kv($s, $c['title'] . ' (' . $c['unit'] . ')', 'n/a');
            else $w->kv($s, $c['title'] . ($type === 'money' ? '' : ' (' . $c['unit'] . ')'), $v, $type);
        }
        foreach ($spec['summary_sheet_totals'] as $label => $agg) {
            $r = rep_one("SELECT COALESCE($agg, 0) AS v FROM " . $spec['from'] . ' WHERE ' . rep_where_sql($spec), $spec['q']);
            $w->kv($s, 'Total — ' . $label, (float)$r['v'], 'money');
        }
        $w->blank($s);
        foreach ($spec['notes'] as $n) $w->note($s, $n);

        // ---- Details sheet (streamed in pages of 1000 inside the same snapshot) ----
        rep_write_detail($w, $spec, $cat['label'], $cat['label'] . ' — ' . $per['label'], $sk, $dirSql);

        if (($spec['extra_export'] ?? '') === 'approval_events') rep_export_approval_events($w, $spec);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    if ($pdo->inTransaction()) $pdo->rollBack();
    return [$w, rep_export_filename($key, $per), $total];
}


/** Streams every row of a spec into a worksheet (1000 at a time) and verifies the count. */
function rep_write_detail(XlsxWriter $w, array $spec, string $sheetName, string $title, string $sortKey, string $dirSql): int
{
    $total = (int)rep_one('SELECT COUNT(*) AS n FROM ' . $spec['from'] . ' WHERE ' . rep_where_sql($spec), $spec['q'])['n'];
    $d = $w->sheet($sheetName);
    $w->title($d, $title);
    $w->kv($d, 'Generated', rep_now()['now'], 'datetime');
    $w->blank($d);
    $w->header($d, array_map(fn($c) => ['label' => $c['label'], 'type' => $c['type'], 'width' => $c['width']], $spec['columns']));
    $sel = rep_select_sql($spec);
    $base = 'FROM ' . $spec['from'] . ' WHERE ' . rep_where_sql($spec) . " ORDER BY `$sortKey` $dirSql, {$spec['pk']} $dirSql";
    $written = 0;
    for ($off = 0; $off < $total; $off += 1000) {
        $rows = rep_all("SELECT $sel $base LIMIT 1000 OFFSET $off", $spec['q']);
        if (!$rows) break;
        foreach ($rows as $r) {
            $vals = [];
            foreach ($spec['columns'] as $c) $vals[] = $r[$c['key']] ?? null;
            $w->row($d, $vals);
            $written++;
        }
    }
    if ($written !== $total) throw new RuntimeException("Export row count mismatch ($written written, $total expected). Nothing was sent.");
    return $written;
}

function rep_export_approval_events(XlsxWriter $w, array $spec): void
{
    $e = $w->sheet('History events');
    $w->title($e, 'Approval history events for the exported requests');
    $w->blank($e);
    $w->header($e, [
        ['label' => 'Request', 'type' => 'text', 'width' => 12], ['label' => 'Time', 'type' => 'datetime', 'width' => 18],
        ['label' => 'Action', 'type' => 'text', 'width' => 16], ['label' => 'From', 'type' => 'text', 'width' => 14],
        ['label' => 'To', 'type' => 'text', 'width' => 14], ['label' => 'By', 'type' => 'text', 'width' => 22], ['label' => 'Reason', 'type' => 'text', 'width' => 40],
    ]);
    $sql = "SELECT CONCAT('APR-', LPAD(ar.request_id, 5, '0')) AS ref, h.created_at, h.action, h.from_status, h.to_status, au.full_name AS actor, h.reason
            FROM approval_requests ar JOIN approval_history h ON h.request_id = ar.request_id LEFT JOIN users au ON au.user_id = h.actor_id
            WHERE " . rep_where_sql($spec) . ' ORDER BY ar.request_id, h.history_id';
    foreach (rep_all($sql, $spec['q']) as $r) {
        $w->row($e, [$r['ref'], $r['created_at'], $r['action'], $r['from_status'], $r['to_status'], $r['actor'], $r['reason']]);
    }
}

/* ============================================================
 * Metadata for the filter bar (only real values from the database)
 * ============================================================ */

function rep_meta(array $me): array
{
    $cat = rep_catalog(); $reports = [];
    foreach ($cat as $k => $c) {
        if (!in_array($me['role'], $c['roles'], true)) continue;
        $reports[] = array_diff_key($c, ['roles' => 1]) + ['key' => $k];
    }
    $pdo = db();
    $buildings = array_column($pdo->query("SELECT DISTINCT building FROM rooms WHERE building IS NOT NULL AND building <> '' ORDER BY building")->fetchAll(), 'building');
    $hasUnset = (int)$pdo->query("SELECT COUNT(*) FROM rooms WHERE building IS NULL OR building = ''")->fetchColumn() > 0;
    $rooms = $pdo->query('SELECT room_id, building FROM rooms ORDER BY room_id')->fetchAll();
    $tenants = $pdo->query("SELECT user_id, user_code, full_name FROM users WHERE role = 'tenant' ORDER BY full_name LIMIT 2000")->fetchAll();
    $repairmen = $pdo->query("SELECT user_id, full_name, user_code, specialty FROM users WHERE role = 'repairman' AND status = 'approved' ORDER BY full_name")->fetchAll();
    $methods = array_column($pdo->query("SELECT DISTINCT payment_method FROM payments WHERE payment_method IS NOT NULL AND payment_method <> '' ORDER BY payment_method")->fetchAll(), 'payment_method');
    $cats = array_column($pdo->query("SELECT DISTINCT category FROM repairs WHERE category IS NOT NULL AND category <> '' ORDER BY category")->fetchAll(), 'category');
    $actions = in_array($me['role'], ['superadmin', 'system_admin'], true)
        ? array_column($pdo->query('SELECT DISTINCT action FROM audit_log ORDER BY action')->fetchAll(), 'action') : [];
    $deciders = $pdo->query('SELECT DISTINCT u.user_id, u.full_name, u.user_code FROM approval_requests ar JOIN users u ON u.user_id = ar.decided_by WHERE ' . approval_visibility($me) . ' ORDER BY u.full_name')->fetchAll();
    $auditUsers = in_array($me['role'], ['superadmin', 'system_admin'], true)
        ? $pdo->query('SELECT DISTINCT u.user_id, u.full_name, u.user_code FROM audit_log al JOIN users u ON u.user_id = al.user_id ORDER BY u.full_name')->fetchAll() : [];
    return [
        'reports' => $reports, 'today' => rep_now()['today'],
        'options' => [
            'layouts' => array_map(null, array_keys(ROOM_LAYOUTS), array_values(ROOM_LAYOUTS)),
            'buildings' => $buildings, 'building_unset' => $hasUnset, 'rooms' => $rooms, 'tenants' => $tenants, 'repairmen' => $repairmen,
            'payment_types' => rep_payment_types(), 'payment_methods' => $methods, 'maintenance_categories' => $cats,
            'audit_actions' => $actions, 'approval_deciders' => $deciders, 'audit_users' => $auditUsers,
            'ledger_types' => array_map(null, array_keys(ledger_types()), array_values(ledger_types())),
            'ledger_categories' => array_map(null, array_keys(ledger_all_categories()), array_values(ledger_all_categories())),
        ],
        'capabilities' => ['xlsx' => class_exists('ZipArchive'), 'expenses_tracked' => true],
    ];
}

/* ============================================================
 * Index creation (idempotent, additive; runs once, only when reports are opened)
 * ============================================================ */

function rep_ensure_indexes(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    $want = [
        ['payments', 'idx_rep_pay_status_type', '(`status`, `payment_type`)'],
        ['payments', 'idx_rep_pay_bill', '(`bill_id`, `status`)'],
        ['payments', 'idx_rep_pay_date', '(`payment_date`)'],
        ['payment_approvals', 'idx_rep_pa_payment_action', '(`payment_id`, `action`, `created_at`)'],
        ['bills', 'idx_rep_bills_period', '(`billing_period`)'],
        ['bills', 'idx_rep_bills_due', '(`due_date`, `status`)'],
        ['bills', 'idx_rep_bills_room', '(`room_id`)'],
        ['repairs', 'idx_rep_repairs_created', '(`created_at`)'],
        ['repairs', 'idx_rep_repairs_resolved', '(`resolved_at`)'],
        ['repairs', 'idx_rep_repairs_room', '(`room_id`, `status`)'],
        ['applications', 'idx_rep_apps_room_status', '(`room_id`, `status`)'],
        ['applications', 'idx_rep_apps_applied', '(`applied_at`)'],
        ['audit_log', 'idx_rep_audit_time', '(`log_timestamp`)'],
        ['room_inspections', 'idx_rep_insp_started', '(`started_at`)'],
        ['users', 'idx_rep_users_registered', '(`registered_at`)'],
    ];
    foreach ($want as [$table, $name, $cols]) {
        try {
            $s = db()->prepare('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?');
            $s->execute([$table, $name]);
            if ((int)$s->fetchColumn() === 0) db()->exec("ALTER TABLE `$table` ADD INDEX `$name` $cols");
        } catch (Throwable $e) { error_log("DormFlow reports index $table.$name: " . $e->getMessage()); }
    }
}

/* ============================================================
 * HTTP dispatch
 * ============================================================ */

function rep_dispatch(string $action): void
{
    $routes = ['reports_meta', 'reports_overview', 'reports_run', 'reports_export'];
    if (!in_array($action, $routes, true)) return;

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') { header('Allow: GET'); fail('Method not allowed.', 405); }
    $me = require_role(REP_ADMIN); // every report role is an admin role; each report narrows this further
    $in = $_GET;
    try {
        rep_ensure_indexes();
        if ($action === 'reports_meta') ok(rep_meta($me));
        if ($action === 'reports_overview') ok(rep_overview($me, $in));
        $key = rep_str($in, 'report', 30);
        if ($action === 'reports_run') ok(rep_run($me, $key, $in));

        // reports_export
        [$w, $name, $count] = rep_export_build($me, $key, $in);
        if (defined('REPORT_AUDIT_EXPORTS') && REPORT_AUDIT_EXPORTS) log_audit($me['user_id'], 'REPORT_EXPORT', "Exported $key report ($count rows)");
        $w->output($name);
        exit;
    } catch (RepError $e) {
        $c = (int)$e->getCode();
        fail($e->getMessage(), ($c >= 400 && $c < 600) ? $c : 400);
    } catch (Throwable $e) {
        error_log('DormFlow reports error [' . $action . ']: ' . $e->getMessage());
        fail(is_local_request() ? ('Server error: ' . $e->getMessage()) : 'Could not build the report. Please try again.', 500);
    }
    exit;
}
