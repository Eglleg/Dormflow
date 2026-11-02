<?php
/**
 * ============================================================
 * DormFlow — Financial summary (part of the Reports Panel)
 * ------------------------------------------------------------
 * READ-ONLY. Loaded by reports.php.
 *
 * Accounting rules used here (they are shown to the administrator):
 *  - "Collected" = payments with status PAID, counted once, on the date
 *    an administrator CONFIRMED them (cash basis). Pending and rejected
 *    payments are never collected.
 *  - Deposits received are cash but are refundable, so they are reported
 *    separately and are NOT revenue.
 *  - "Deposit applied" (payment_type deposit_used) moves money that was
 *    already counted as a deposit. It is not new cash and is never added
 *    to collections.
 *  - A rent payment linked to a bill is split into a rent part and a
 *    utilities part in proportion to the bill's own rent / electricity /
 *    water amounts.
 *  - Billed amounts (accrual) come from bills; received amounts come from
 *    payments. The two are never mixed.
 *  - Expenses, refunds and deposit deductions come from the ledger
 *    (finance_entries, recorded by administrators; voided entries are
 *    ignored). Net operating profit = operating collections - recorded
 *    expenses, and is shown ONLY for a period that has at least one
 *    recorded expense; otherwise it is reported as unavailable.
 *    Refunds and deposit deductions move deposits; they are not expenses.
 * ============================================================
 */

require_once __DIR__ . '/reports.php';

/* ------------------------------------------------------------
 * Metrics for one period
 * ------------------------------------------------------------ */
function rep_fin_metrics(array $per): array
{
    $now = rep_now();
    $m = [];

    // A. Confirmed cash collections (deposit_used excluded by rep_alloc_sql)
    $q = new RepQ;
    $r = rep_one("SELECT
            COALESCE(SUM(CASE WHEN al.ptype = 'rent' THEN al.amount - al.util_part ELSE 0 END), 0) AS rent,
            COALESCE(SUM(al.util_part), 0) AS util,
            COALESCE(SUM(CASE WHEN al.ptype = 'advance' THEN al.amount ELSE 0 END), 0) AS advance,
            COALESCE(SUM(CASE WHEN al.ptype NOT IN ('rent','advance','deposit') THEN al.amount ELSE 0 END), 0) AS other,
            COALESCE(SUM(CASE WHEN al.ptype = 'deposit' THEN al.amount ELSE 0 END), 0) AS deposits,
            COALESCE(SUM(al.amount), 0) AS total, COUNT(*) AS n
         FROM " . rep_alloc_sql() . ' WHERE ' . rep_range($q, 'al.confirmed_at', $per), $q);
    foreach (['rent', 'util', 'advance', 'other', 'deposits', 'total'] as $k) $m[$k] = round((float)$r[$k], 2);
    $m['cash_n'] = (int)$r['n'];
    $m['operating'] = round($m['total'] - $m['deposits'], 2);

    // B. Deposit applied to bills (non-cash)
    $q = new RepQ;
    $r = rep_one("SELECT COALESCE(SUM(p.amount), 0) AS amt, COUNT(*) AS n,
                         COALESCE(SUM(CASE WHEN p.bill_id IS NULL THEN p.amount ELSE 0 END), 0) AS un_amt,
                         COALESCE(SUM(CASE WHEN p.bill_id IS NULL THEN 1 ELSE 0 END), 0) AS un_n
                  FROM payments p WHERE p.status = 'PAID' AND p.payment_type = 'deposit_used' AND " . rep_range($q, rep_sql_confirmed('p'), $per), $q);
    $m['dep_applied'] = round((float)$r['amt'], 2); $m['dep_applied_n'] = (int)$r['n'];
    $m['dep_unlinked'] = round((float)$r['un_amt'], 2); $m['dep_unlinked_n'] = (int)$r['un_n'];

    // C. Pending approval (submitted in period)
    $q = new RepQ;
    $r = rep_one("SELECT COALESCE(SUM(p.amount), 0) AS amt, COUNT(*) AS n FROM payments p
                  WHERE p.status = 'PENDING' AND " . rep_range($q, rep_sql_submitted('p'), $per), $q);
    $m['pending'] = round((float)$r['amt'], 2); $m['pending_n'] = (int)$r['n'];

    // D. Rejected (submitted in period)
    $q = new RepQ;
    $r = rep_one("SELECT COALESCE(SUM(p.amount), 0) AS amt, COUNT(*) AS n FROM payments p
                  WHERE p.status = 'REJECTED' AND " . rep_range($q, rep_sql_submitted('p'), $per), $q);
    $m['rejected'] = round((float)$r['amt'], 2); $m['rejected_n'] = (int)$r['n'];

    // E. Bills for the billing months the period touches (accrual side)
    $q = new RepQ;
    $paid = rep_bill_paid_sql();
    $bal = "(CASE WHEN b.status = 'PAID' THEN 0 ELSE GREATEST(b.total_amount - $paid, 0) END)";
    $od  = "(b.status <> 'PAID' AND b.due_date IS NOT NULL AND b.due_date < CURDATE())";
    $r = rep_one("SELECT COUNT(*) AS n,
            COALESCE(SUM(b.total_amount), 0) AS billed,
            COALESCE(SUM(b.base_rent), 0) AS rent_billed,
            COALESCE(SUM(b.elec_cost + b.water_cost), 0) AS util_billed,
            COALESCE(SUM($bal), 0) AS outstanding,
            COALESCE(SUM(CASE WHEN $od THEN $bal ELSE 0 END), 0) AS overdue,
            COALESCE(SUM(CASE WHEN $od THEN 1 ELSE 0 END), 0) AS overdue_n,
            COALESCE(SUM(CASE WHEN b.status = 'PAID' AND $paid = 0 THEN 1 ELSE 0 END), 0) AS nopay_n,
            COALESCE(SUM(CASE WHEN b.status = 'PAID' AND $paid = 0 THEN b.total_amount ELSE 0 END), 0) AS nopay_amt
         FROM bills b WHERE " . rep_month_range($q, 'b.billing_period', $per), $q);
    $m['bills_n'] = (int)$r['n'];
    foreach (['billed', 'rent_billed', 'util_billed', 'outstanding', 'overdue', 'nopay_amt'] as $k) $m[$k] = round((float)$r[$k], 2);
    $m['overdue_n'] = (int)$r['overdue_n']; $m['nopay_n'] = (int)$r['nopay_n'];

    // F. Deposits held as of the end of the period (or now, whichever is earlier)
    $asof = $now['now'];
    if ($per['end_excl'] !== null && ($per['end_excl'] . ' 00:00:00') < $now['now']) $asof = $per['end_excl'] . ' 00:00:00';
    $q = new RepQ;
    $r = rep_one("SELECT COALESCE(SUM(CASE WHEN p.payment_type = 'deposit' THEN p.amount WHEN p.payment_type = 'deposit_used' THEN -p.amount ELSE 0 END), 0) AS held
                  FROM payments p WHERE p.status = 'PAID' AND p.payment_type IN ('deposit','deposit_used')
                  AND " . rep_sql_confirmed('p') . ' < ' . $q->b($asof), $q);
    $m['dep_held'] = round((float)$r['held'], 2); $m['dep_held_asof'] = $asof;
    // Deposit refunds and deductions recorded in the ledger reduce what is still held.
    $cmpOp = ($per['end_excl'] !== null && ($per['end_excl'] . ' 00:00:00') < $now['now']) ? '<' : '<=';
    $q = new RepQ;
    $r = rep_one('SELECT COALESCE(SUM(e.amount), 0) AS out_amt FROM finance_entries e WHERE e.voided_at IS NULL AND ' . ledger_reduces_deposit_sql('e')
                 . " AND e.entry_date $cmpOp " . $q->b(substr($asof, 0, 10)), $q);
    $m['dep_held'] = round($m['dep_held'] - (float)$r['out_amt'], 2);

    // H. Ledger: expenses, refunds, deposit deductions recorded for the period (voided entries ignored)
    $q = new RepQ;
    $r = rep_one("SELECT
            COALESCE(SUM(CASE WHEN e.entry_type = 'expense'   THEN e.amount END), 0) AS exp_amt, COALESCE(SUM(CASE WHEN e.entry_type = 'expense'   THEN 1 ELSE 0 END), 0) AS exp_n,
            COALESCE(SUM(CASE WHEN e.entry_type = 'refund'    THEN e.amount END), 0) AS ref_amt, COALESCE(SUM(CASE WHEN e.entry_type = 'refund'    THEN 1 ELSE 0 END), 0) AS ref_n,
            COALESCE(SUM(CASE WHEN e.entry_type = 'deduction' THEN e.amount END), 0) AS ded_amt, COALESCE(SUM(CASE WHEN e.entry_type = 'deduction' THEN 1 ELSE 0 END), 0) AS ded_n
         FROM finance_entries e WHERE e.voided_at IS NULL AND " . rep_range($q, 'e.entry_date', $per), $q);
    $m['expenses'] = round((float)$r['exp_amt'], 2); $m['expenses_n'] = (int)$r['exp_n'];
    $m['refunds_only'] = round((float)$r['ref_amt'], 2); $m['refunds_n'] = (int)$r['ref_n'];
    $m['deductions'] = round((float)$r['ded_amt'], 2); $m['deductions_n'] = (int)$r['ded_n'];
    $m['refunds'] = round($m['refunds_only'] + $m['deductions'], 2);
    $m['refunds_cnt'] = $m['refunds_n'] + $m['deductions_n'];
    $m['expenses_v'] = $m['expenses_n'] > 0 ? $m['expenses'] : null;   // null = nothing recorded, so not reportable
    $m['net_profit'] = $m['expenses_n'] > 0 ? round($m['operating'] - $m['expenses'], 2) : null;

    // G. Possible duplicates (snapshot of all time)
    $r = rep_one("SELECT COUNT(*) AS n FROM (SELECT bill_id FROM payments WHERE status = 'PAID' AND payment_type = 'rent' AND bill_id IS NOT NULL
                  GROUP BY bill_id HAVING COUNT(*) > 1) x", new RepQ);
    $m['multi_pay_bills'] = (int)$r['n'];

    return $m;
}

/** 12-month window ending with the period's last month (or the current month for "all dates"). */
function rep_fin_months(array $per): array
{
    $endMonth = $per['to'] !== null ? new DateTimeImmutable(substr($per['to'], 0, 7) . '-01') : new DateTimeImmutable(substr(rep_now()['today'], 0, 7) . '-01');
    $months = [];
    for ($i = 11; $i >= 0; $i--) $months[] = $endMonth->modify("-$i months")->format('Y-m');
    return $months;
}

function rep_fin_trend(array $per): array
{
    $months = rep_fin_months($per);
    $a = $months[0] . '-01';
    $b = (new DateTimeImmutable(end($months) . '-01'))->modify('+1 month')->format('Y-m-d');

    $q = new RepQ;
    $rows = rep_all("SELECT DATE_FORMAT(al.confirmed_at, '%Y-%m') AS ym,
                            COALESCE(SUM(CASE WHEN al.ptype <> 'deposit' THEN al.amount ELSE 0 END), 0) AS op,
                            COALESCE(SUM(CASE WHEN al.ptype = 'deposit' THEN al.amount ELSE 0 END), 0) AS dep
                     FROM " . rep_alloc_sql() . ' WHERE ' . rep_range($q, 'al.confirmed_at', ['from' => $a, 'end_excl' => $b]) . ' GROUP BY ym', $q);
    $op = array_fill_keys($months, 0.0); $dep = array_fill_keys($months, 0.0);
    foreach ($rows as $r) { if (isset($op[$r['ym']])) { $op[$r['ym']] = round((float)$r['op'], 2); $dep[$r['ym']] = round((float)$r['dep'], 2); } }

    $q = new RepQ;
    $paid = rep_bill_paid_sql();
    $rows = rep_all("SELECT b.billing_period AS ym, COALESCE(SUM(b.total_amount), 0) AS billed,
                            COALESCE(SUM(CASE WHEN b.status <> 'PAID' THEN GREATEST(b.total_amount - $paid, 0) ELSE 0 END), 0) AS outstanding
                     FROM bills b WHERE b.billing_period >= " . $q->b($months[0]) . ' AND b.billing_period <= ' . $q->b(end($months)) . ' GROUP BY b.billing_period', $q);
    $billed = array_fill_keys($months, 0.0); $out = array_fill_keys($months, 0.0);
    foreach ($rows as $r) { if (isset($billed[$r['ym']])) { $billed[$r['ym']] = round((float)$r['billed'], 2); $out[$r['ym']] = round((float)$r['outstanding'], 2); } }

    $q = new RepQ;
    $rows = rep_all("SELECT DATE_FORMAT(e.entry_date, '%Y-%m') AS ym, COALESCE(SUM(e.amount), 0) AS amt, COUNT(*) AS n
                     FROM finance_entries e WHERE e.voided_at IS NULL AND e.entry_type = 'expense' AND "
                     . rep_range($q, 'e.entry_date', ['from' => $a, 'end_excl' => $b]) . ' GROUP BY ym', $q);
    $exp = array_fill_keys($months, 0.0); $expN = array_fill_keys($months, 0);
    foreach ($rows as $r) { if (isset($exp[$r['ym']])) { $exp[$r['ym']] = round((float)$r['amt'], 2); $expN[$r['ym']] = (int)$r['n']; } }
    // Profit only for months that have at least one recorded expense; other months stay null (not invented).
    $profit = [];
    foreach ($months as $mo) $profit[] = $expN[$mo] > 0 ? round($op[$mo] - $exp[$mo], 2) : null;

    return ['months' => $months, 'operating' => array_values($op), 'deposits' => array_values($dep), 'billed' => array_values($billed), 'outstanding' => array_values($out),
            'expenses' => array_values($exp), 'expenses_n' => array_values($expN), 'profit' => $profit];
}

function rep_fin_status_chart(array $per): array
{
    $q = new RepQ;
    $rows = rep_all('SELECT p.status AS l, COUNT(*) AS v FROM payments p WHERE ' . rep_range($q, rep_sql_submitted('p'), $per) . ' GROUP BY l ORDER BY v DESC, l ASC', $q);
    $colors = ['PAID' => 'green', 'PENDING' => 'amber', 'REJECTED' => 'red', 'OVERDUE' => 'red', 'PARTIAL' => 'blue'];
    $labels = []; $vals = []; $cols = [];
    foreach ($rows as $r) { $labels[] = $r['l']; $vals[] = (float)$r['v']; $cols[] = $colors[$r['l']] ?? 'blue'; }
    return ['key' => 'status', 'title' => 'Payments submitted in period, by current status', 'type' => 'donut', 'unit' => 'count', 'labels' => $labels,
            'series' => [['name' => 'Payments', 'color' => 'blue', 'values' => $vals, 'colors' => $cols]], 'empty' => array_sum($vals) == 0,
            'note' => 'Counted by submission date. The collections cards count confirmed payments by confirmation date.'];
}

/* ------------------------------------------------------------
 * Assemble everything the screen and the export need (caller owns the transaction)
 * ------------------------------------------------------------ */
function rep_fin_build(array $in, array $cat): array
{
    $per = rep_period($in, $cat['default_period']);
    $cmp = rep_compare_period($in, $per);
    $m = rep_fin_metrics($per);
    $p = $cmp ? rep_fin_metrics($cmp) : null;

    $defs = [
        // key, title, metric, unit, color, tag, hint, snapshot
        ['rent', 'Rent collected', 'rent', 'PHP', 'green', 'COLLECTED', 'Rent part of confirmed payments, by confirmation date.'],
        ['util', 'Utilities collected', 'util', 'PHP', 'green', 'COLLECTED', 'Electricity and water part of confirmed bill payments (split in proportion to each bill).'],
        ['advance', 'Advance payments collected', 'advance', 'PHP', 'green', 'COLLECTED', 'Prepaid rent confirmed in the period. Not tied to a billing month.'],
        ['other', 'Other income collected', 'other', 'PHP', 'green', 'COLLECTED', 'Confirmed payments of type "other".'],
        ['operating', 'Operating collections (excl. deposits)', 'operating', 'PHP', 'green', 'COLLECTED', 'Rent + utilities + advance + other. This is cash received, not profit.'],
        ['deposits', 'Deposits received', 'deposits', 'PHP', 'purple', 'DEPOSIT', 'Refundable security deposits received. Not revenue.'],
        ['total', 'Total confirmed cash received', 'total', 'PHP', 'green', 'COLLECTED', 'Operating collections + deposits received. Excludes pending, rejected and deposit-applied amounts.'],
        ['billed', 'Billed (accrual)', 'billed', 'PHP', 'blue', 'BILLED', 'Bills for the billing months in the period. Billed is not the same as received.'],
        ['outstanding', 'Outstanding receivables', 'outstanding', 'PHP', 'amber', 'AWAITING PAYMENT', 'Unpaid balance of those bills as of today.'],
        ['overdue', 'Overdue receivables', 'overdue', 'PHP', 'red', 'OVERDUE', 'Part of the outstanding amount that is past its due date. Money owed, not a loss.'],
        ['pending', 'Pending approval', 'pending', 'PHP', 'amber', 'PENDING', 'Payments submitted in the period and still waiting for approval. Not collected.'],
        ['rejected', 'Rejected payments', 'rejected', 'PHP', 'red', 'REJECTED', 'Payments submitted in the period that were rejected. Not collected.'],
        ['dep_held', 'Deposits held', 'dep_held', 'PHP', 'purple', 'HELD', 'Deposits received minus deposits applied, up to the end of the period. Still owed back to tenants; not income.'],
        ['dep_applied', 'Deposit applied to bills', 'dep_applied', 'PHP', 'purple', 'NON-CASH', 'Deposit balance used against bills. Not new cash, so not in collections.'],
    ];
    $cards = [];
    foreach ($defs as $d) {
        $v = $m[$d[2]];
        $card = ['key' => $d[0], 'title' => $d[1], 'value' => $v, 'unit' => $d[3], 'color' => $d[4], 'tag' => $d[5], 'hint' => $d[6],
                 'period' => $d[0] === 'dep_held' ? ('As of ' . substr($m['dep_held_asof'], 0, 10)) : ($d[0] === 'outstanding' || $d[0] === 'overdue' ? $per['label'] . ' (status today)' : $per['label']),
                 'compare' => null];
        if ($p !== null && !in_array($d[0], ['outstanding', 'overdue'], true)) { // current receivables cannot be rebuilt for an old date
            $card['compare'] = array_merge(['label' => $cmp['label'], 'previous' => $p[$d[2]]], rep_change($v, $p[$d[2]]));
        }
        $cards[] = $card;
    }
    $php0 = fn($v) => '₱' . number_format((float)$v, 2);
    $hasExp = $m['expenses_n'] > 0;
    $ledgerCards = [
        ['refunds', 'Refunds / deposit deductions', $m['refunds'], 'amber', 'RECORDED',
         $m['refunds_cnt'] > 0
            ? 'Refunds ' . $php0($m['refunds_only']) . ' (' . $m['refunds_n'] . ') plus deposit deductions ' . $php0($m['deductions']) . ' (' . $m['deductions_n'] . ') recorded for the period. They move deposits; they are not operating expenses.'
            : 'No refunds or deposit deductions have been recorded for this period. Only entries recorded in DormFlow are counted.',
         null, null],
        ['expenses', 'Operating expenses', $m['expenses_v'], 'red', 'RECORDED',
         $hasExp ? 'Expenses recorded in the Expenses & Refunds panel (' . $m['expenses_n'] . ' entr' . ($m['expenses_n'] === 1 ? 'y' : 'ies') . '). Only what has been recorded is counted.'
                 : 'No expenses have been recorded for this period. Add them in the Expenses & Refunds panel.',
         'None recorded', 'expenses_v'],
        ['net_profit', 'Net operating profit', $m['net_profit'], ($m['net_profit'] !== null && $m['net_profit'] < 0) ? 'red' : 'green', 'PROFIT',
         $hasExp ? 'Operating collections minus recorded operating expenses. Refunds and deposit deductions are not included. Only as complete as the expenses recorded.'
                 : 'Profit needs recorded expenses. No figure is shown rather than invent one.',
         'Not Available — No Expenses Recorded', 'net_profit'],
    ];
    foreach ($ledgerCards as $d) {
        $v = $d[2];
        $card = ['key' => $d[0], 'title' => $d[1], 'value' => $v, 'unit' => 'PHP', 'color' => $v === null ? 'gray' : $d[3], 'tag' => $v === null ? 'NOT AVAILABLE' : $d[4],
                 'hint' => $d[5], 'period' => $per['label'], 'compare' => null];
        if ($v === null) $card['na_text'] = $d[6];
        if ($p !== null) {
            $key = $d[7] ?? $d[0];
            $card['compare'] = array_merge(['label' => $cmp['label'], 'previous' => $p[$key]], rep_change($v, $p[$key]));
        }
        $cards[] = $card;
    }

    // charts (same numbers as the cards)
    $t = rep_fin_trend($per);
    $monthsLabel = $t['months'][0] . ' to ' . end($t['months']);
    $hasTrendExp = array_sum($t['expenses_n']) > 0;
    $profitChart = $hasTrendExp
        ? ['key' => 'profit', 'title' => 'Monthly operating profit', 'type' => 'bar', 'unit' => 'money', 'labels' => $t['months'],
           'series' => [['name' => 'Operating profit', 'color' => 'green',
                         'values' => array_map(fn($v) => $v === null ? 0.0 : $v, $t['profit']),
                         'colors' => array_map(fn($v) => $v === null ? 'gray' : ($v >= 0 ? 'green' : 'red'), $t['profit'])]],
           'empty' => false, 'note' => 'Operating collections minus recorded expenses. Months with no recorded expenses are shown as 0 (grey) and are not profit figures.']
        : ['key' => 'profit', 'title' => 'Monthly operating profit', 'type' => 'bar', 'unit' => 'money', 'labels' => [], 'series' => [], 'empty' => true,
           'unavailable' => 'Not available — no operating expenses are recorded in these twelve months, so profit cannot be calculated honestly.'];
    $charts = [
        ['key' => 'collections', 'title' => 'Monthly confirmed collections (' . $monthsLabel . ')', 'type' => 'stacked', 'unit' => 'money', 'labels' => $t['months'],
         'series' => [['name' => 'Operating collections', 'color' => 'green', 'values' => $t['operating']], ['name' => 'Deposits received', 'color' => 'purple', 'values' => $t['deposits']]],
         'empty' => (array_sum($t['operating']) + array_sum($t['deposits'])) == 0, 'note' => 'Cash basis, by confirmation date. Twelve months ending with the selected period.'],
        $profitChart,
        ['key' => 'receivables', 'title' => 'Outstanding receivables by billing period', 'type' => 'bar', 'unit' => 'money', 'labels' => $t['months'],
         'series' => [['name' => 'Outstanding', 'color' => 'amber', 'values' => $t['outstanding'], 'colors' => array_fill(0, 12, 'amber')]],
         'empty' => array_sum($t['outstanding']) == 0, 'note' => 'Unpaid balance by billing month, as of today.'],
        rep_fin_status_chart($per),
        ['key' => 'category', 'title' => 'Confirmed cash by category (' . $per['label'] . ')', 'type' => 'bar', 'unit' => 'money',
         'labels' => ['Rent', 'Utilities', 'Advance', 'Other', 'Deposits'],
         'series' => [['name' => 'Collected', 'color' => 'green', 'values' => [$m['rent'], $m['util'], $m['advance'], $m['other'], $m['deposits']],
                       'colors' => ['green', 'green', 'green', 'green', 'purple']]],
         'empty' => $m['total'] == 0],
    ];

    // limitations, with the real numbers behind each one
    $php = fn($v) => '₱' . number_format($v, 2);
    $lim = [
        'Expenses, refunds and deposit deductions are counted only when an administrator has recorded them in the Expenses & Refunds panel. Maintenance costs count only if entered as expenses.',
        'Collections are counted once, on the date an administrator confirmed the payment (cash basis). Pending and rejected payments are excluded.',
        'Deposits received are refundable and shown separately from revenue. "Deposits held" subtracts deposit refunds and deductions recorded in DormFlow; deposits handed back but never recorded would still appear as held.',
        'Rent and utilities are split in proportion to each bill\'s own amounts, because one payment covers the whole bill.',
        'Outstanding and overdue amounts are the bills\' status today; the system keeps no history of when a bill became paid.',
    ];
    if ($per['key'] === 'custom' || $per['key'] === 'this_week' || $per['key'] === 'today' || $per['key'] === 'yesterday') {
        $lim[] = 'Bills use monthly billing periods, so for a range shorter than a month every bill of the months it touches is included in the billed / outstanding figures.';
    }
    if (!$hasExp) $lim[] = 'No operating expenses are recorded for this period, so net operating profit is not calculated.';
    if ($m['dep_unlinked_n'] > 0) $lim[] = $m['dep_unlinked_n'] . ' deposit application(s) totalling ' . $php($m['dep_unlinked']) . ' in this period were applied automatically without being linked to a bill. They do not reduce any bill\'s balance, so outstanding receivables may be overstated.';
    if ($m['nopay_n'] > 0) $lim[] = $m['nopay_n'] . ' bill(s) totalling ' . $php($m['nopay_amt']) . ' were marked PAID by hand with no confirmed payment recorded. That money is not in the collections above.';
    if ($m['multi_pay_bills'] > 0) $lim[] = $m['multi_pay_bills'] . ' bill(s) have more than one confirmed rent payment. Check them for duplicate entries.';

    // line-item table
    $rows = [];
    $add = function ($section, $item, $amount, $cls, $note) use (&$rows) { $rows[] = ['section' => $section, 'item' => $item, 'amount' => $amount, 'class' => $cls, 'note' => $note]; };
    $add('Cash collected', 'Rent', $m['rent'], 'Collected', 'Confirmed, by confirmation date');
    $add('Cash collected', 'Utilities (electricity + water)', $m['util'], 'Collected', 'Proportional share of bill payments');
    $add('Cash collected', 'Advance payments', $m['advance'], 'Collected', 'Prepaid rent');
    $add('Cash collected', 'Other income', $m['other'], 'Collected', '');
    $add('Cash collected', 'Operating collections (subtotal)', $m['operating'], 'Collected', 'Not profit');
    $add('Deposits', 'Deposits received', $m['deposits'], 'Deposit', 'Refundable; not revenue');
    $add('Deposits', 'Deposit applied to bills', $m['dep_applied'], 'Deposit', 'Non-cash; not added to collections');
    $add('Deposits', 'Deposits held at end of period', $m['dep_held'], 'Deposit', 'As of ' . substr($m['dep_held_asof'], 0, 10));
    $add('Totals', 'Total confirmed cash received', $m['total'], 'Collected', 'Operating collections + deposits received');
    $add('Receivables', 'Billed (accrual)', $m['billed'], 'Info', $m['bills_n'] . ' bill(s)');
    $add('Receivables', '   of which rent', $m['rent_billed'], 'Info', '');
    $add('Receivables', '   of which utilities', $m['util_billed'], 'Info', '');
    $add('Receivables', 'Outstanding', $m['outstanding'], 'Pending', 'Status today');
    $add('Receivables', 'Overdue', $m['overdue'], 'Overdue', $m['overdue_n'] . ' bill(s) past due date');
    $add('Awaiting / rejected', 'Pending approval', $m['pending'], 'Pending', $m['pending_n'] . ' payment(s)');
    $add('Awaiting / rejected', 'Rejected', $m['rejected'], 'Rejected', $m['rejected_n'] . ' payment(s)');
    $add('Deposit movements', 'Refunds recorded', $m['refunds_only'], 'Refund', $m['refunds_n'] . ' entr' . ($m['refunds_n'] === 1 ? 'y' : 'ies') . '; handed back to tenants');
    $add('Deposit movements', 'Deposit deductions recorded', $m['deductions'], 'Deposit', $m['deductions_n'] . ' entr' . ($m['deductions_n'] === 1 ? 'y' : 'ies') . '; kept from deposits');
    $add('Profit', 'Operating expenses', $m['expenses_v'], $hasExp ? 'Expense' : 'Not available', $hasExp ? $m['expenses_n'] . ' recorded entr' . ($m['expenses_n'] === 1 ? 'y' : 'ies') : 'None recorded for this period');
    $add('Profit', 'Net operating profit', $m['net_profit'], $hasExp ? 'Profit' : 'Not available', $hasExp ? 'Operating collections - recorded expenses' : 'Not Available — No Expenses Recorded');

    return ['per' => $per, 'cmp' => $cmp, 'm' => $m, 'p' => $p, 'cards' => $cards, 'charts' => $charts, 'limits' => $lim, 'rows' => $rows, 'trend' => $t];
}

function rep_financial_run(array $me, array $in, array $cat): array
{
    $pdo = db();
    $pdo->beginTransaction(); // one consistent snapshot for every figure on the screen
    try { $b = rep_fin_build($in, $cat); }
    finally { if ($pdo->inTransaction()) $pdo->rollBack(); }

    return [
        'report' => 'financial', 'title' => $cat['label'], 'financial' => true, 'period' => $b['per'], 'compare_period' => $b['cmp'],
        'applied' => [['Period', $b['per']['label']], ['Compared with', $b['cmp'] ? $b['cmp']['label'] : 'No comparison']],
        'columns' => [
            ['key' => 'section', 'label' => 'Section', 'type' => 'text', 'sortable' => false],
            ['key' => 'item', 'label' => 'Line item', 'type' => 'text', 'sortable' => false],
            ['key' => 'amount', 'label' => 'Amount', 'type' => 'money', 'sortable' => false],
            ['key' => 'class', 'label' => 'Class', 'type' => 'status', 'sortable' => false],
            ['key' => 'note', 'label' => 'Basis', 'type' => 'text', 'sortable' => false],
        ],
        'rows' => $b['rows'], 'total' => count($b['rows']), 'page' => 1, 'pages' => 1, 'per_page' => count($b['rows']), 'sort' => [null, null],
        'cards' => $b['cards'], 'charts' => $b['charts'], 'notes' => $b['limits'], 'limitations' => $b['limits'], 'generated_at' => rep_now()['now'],
    ];
}

/* ------------------------------------------------------------
 * Excel export of the financial summary
 * ------------------------------------------------------------ */
function rep_financial_export(array $me, array $in, array $cat): array
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $b = rep_fin_build($in, $cat);
        $m = $b['m']; $per = $b['per'];
        if ($m['cash_n'] + $m['dep_applied_n'] + $m['pending_n'] + $m['rejected_n'] + $m['bills_n'] + $m['expenses_n'] + $m['refunds_cnt'] === 0) {
            throw new RepError('There are no payments or bills in this period, so there is nothing to export.', 422);
        }
        $w = new XlsxWriter();

        $s = $w->sheet('Summary');
        $w->title($s, 'DormFlow — Financial summary');
        $w->kv($s, 'Generated', rep_now()['now'], 'datetime');
        $w->kv($s, 'Generated by', $me['full_name'] . ' (' . $me['user_code'] . ', ' . $me['role'] . ')');
        $w->kv($s, 'Reporting period', $per['label']);
        $w->kv($s, 'Compared with', $b['cmp'] ? $b['cmp']['label'] : 'No comparison');
        $w->blank($s);
        $w->header($s, [
            ['label' => 'Metric', 'type' => 'text', 'width' => 42], ['label' => 'Amount (PHP)', 'type' => 'money', 'width' => 18],
            ['label' => 'Previous period', 'type' => 'money', 'width' => 18], ['label' => 'Change (PHP)', 'type' => 'money', 'width' => 16],
            ['label' => 'Change (%)', 'type' => 'pct', 'width' => 12], ['label' => 'What it means', 'type' => 'text', 'width' => 80],
        ]);
        foreach ($b['cards'] as $c) {
            if ($c['value'] === null) { $w->row($s, [$c['title'], $c['na_text'] ?? 'n/a', null, null, null, $c['hint']]); continue; }
            $cmpv = $c['compare'];
            $w->row($s, [$c['title'], $c['value'], $cmpv['previous'] ?? null, $cmpv['delta'] ?? null, $cmpv['pct'] ?? null, $c['hint']
                . ($cmpv && $cmpv['pct'] === null && $cmpv['note'] !== '' ? ' [' . $cmpv['note'] . ']' : '')]);
        }
        $w->blank($s);
        $w->title($s, 'Limitations of these figures');
        foreach ($b['limits'] as $l) $w->note($s, $l);

        $t = $w->sheet('Monthly trend');
        $w->title($t, 'Twelve months ending with the selected period');
        $w->blank($t);
        $w->header($t, [
            ['label' => 'Month', 'type' => 'text', 'width' => 12], ['label' => 'Operating collections', 'type' => 'money', 'width' => 22],
            ['label' => 'Deposits received', 'type' => 'money', 'width' => 20], ['label' => 'Billed', 'type' => 'money', 'width' => 16],
            ['label' => 'Outstanding (today)', 'type' => 'money', 'width' => 20],
            ['label' => 'Recorded expenses', 'type' => 'money', 'width' => 20], ['label' => 'Net operating profit', 'type' => 'money', 'width' => 22],
        ]);
        foreach ($b['trend']['months'] as $i => $mo) {
            $w->row($t, [$mo, $b['trend']['operating'][$i], $b['trend']['deposits'][$i], $b['trend']['billed'][$i], $b['trend']['outstanding'][$i],
                         $b['trend']['expenses_n'][$i] > 0 ? $b['trend']['expenses'][$i] : null, $b['trend']['profit'][$i]]);
        }
        $w->blank($t);
        $w->note($t, 'Net operating profit is shown only for months with at least one recorded expense; blank means nothing was recorded, not zero.');

        // Detail sheets: the exact records behind the figures
        $detailIn = ['period' => $per['key'], 'month' => substr((string)$per['from'], 0, 7), 'year' => substr((string)$per['from'], 0, 4),
                     'from' => $per['from'], 'to' => $per['to'], 'date_basis' => 'confirmed', 'status' => 'PAID'];
        $pc = rep_catalog()['payments'];
        $ps = rep_spec_payments($pc, $me, $detailIn, $per);
        rep_write_detail($w, $ps, 'Confirmed payments', 'Confirmed payments in the period (by confirmation date). Deposit-applied rows are non-cash and are not in the collections total.', 'confirmed_at', 'ASC');

        $bc = rep_catalog()['bills'];
        $bs = rep_spec_bills($bc, $me, ['date_basis' => 'billing_period'], $per);
        rep_write_detail($w, $bs, 'Bills', 'Bills for the billing months the period touches.', 'billing_period', 'ASC');

        $lc = rep_catalog()['ledger'];
        $ls = rep_spec_ledger($lc, $me, ['status' => 'ACTIVE'], $per);
        rep_write_detail($w, $ls, 'Expenses & refunds', 'Active expense, refund and deposit-deduction entries in the period (voided entries left out).', 'entry_date', 'ASC');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    if ($pdo->inTransaction()) $pdo->rollBack();
    return [$w, rep_export_filename('financial', $per), 0];
}
