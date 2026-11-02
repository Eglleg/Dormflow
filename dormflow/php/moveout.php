<?php
/**
 * ============================================================
 * DormFlow — Move-out requests, deposit settlement and refunds
 * ------------------------------------------------------------
 * How a lodging business handles a guest who wants to leave, and how DormFlow now does it:
 *
 *   1. REQUEST    The tenant files a move-out request with a reason and the date they want to leave
 *                 (this is the "notice"). The room stays occupied and the request is PENDING.
 *   2. REVIEW     A Dorm Admin / Superadmin sees the request, checks out the room and reviews the
 *                 deposit settlement the system calculates from the house rules below.
 *   3. SETTLE     On approval the admin records a refund reason, may add inspection findings
 *                 (damage, final utilities...) and may waive a rule with a written reason.
 *                 The server then, in ONE transaction:
 *                   - applies the deposit to unpaid bills,
 *                   - records every deduction in the Expenses & Refunds ledger,
 *                   - records the deposit refund in the ledger,
 *                   - frees the bed (application becomes VACATED).
 *   4. HISTORY    Requests and every charge line are kept forever (nothing is deleted).
 *
 * HOUSE RULES (tunable in config.php; defaults below)
 *   Notice period     30 days. Leaving on shorter notice costs the daily rent for the missing days
 *                     (never more than one month).
 *   Minimum stay      3 months. Leaving earlier costs 1 month of rent (early-termination fee).
 *   Unpaid bills      Settled from the deposit first.
 *   Cleaning fee      Flat fee for the check-out clean (waivable when the room is left spotless).
 *   Damage / other    Entered by the admin from the check-out inspection, each with a reason.
 *   Refund            Deposit held - deductions. Never negative. Anything the deposit cannot cover is
 *                     recorded as "balance due" and the unpaid bills stay on the tenant's account.
 *
 * SAFETY (enforced on the server, whatever the browser sends)
 *   - Roles: tenants request/cancel their own; Superadmin + Dorm Admin decide; System Admin can read.
 *   - One open request per room assignment (database unique key as the last line of defence).
 *   - Approval locks room -> application -> request -> tenant, the same order the rest of DormFlow uses.
 *   - The admin must confirm the refund amount they saw; if bills/payments changed in the meantime the
 *     approval is refused and they review again.
 *   - Approval is refused while the tenant still has payments waiting for approval.
 *   - After posting, the code re-checks that the deposit held equals the refund, and afterwards zero.
 *     Any mismatch rolls the whole settlement back.
 *   - Money is DECIMAL in the database and whole cents in PHP. No floating-point drift.
 *   - Every step is written to the audit log. Nothing is ever deleted.
 * ============================================================
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/ledger.php';

foreach ([
    'MOVEOUT_NOTICE_DAYS'              => 30,
    'MOVEOUT_MIN_STAY_MONTHS'          => 3,
    'MOVEOUT_EARLY_TERMINATION_MONTHS' => 1,
    'MOVEOUT_CLEANING_FEE'             => 500,
    'MOVEOUT_MAX_FUTURE_DAYS'          => 180,
    'MOVEOUT_REASON_MIN'               => 3,
    'MOVEOUT_REJECT_REASON_MIN'        => 5,
    'MOVEOUT_MAX_MANUAL_LINES'         => 10,
] as $k => $v) { if (!defined($k)) define($k, $v); }

class MoveoutError extends Exception {}

function mo_err(string $m, int $code = 422): MoveoutError { return new MoveoutError($m, $code); }

/* ---------------- definitions ---------------- */

function mo_view_roles(): array   { return ['superadmin', 'system_admin', 'dorm_admin']; }
function mo_decide_roles(): array { return ['superadmin', 'dorm_admin']; }

function mo_reasons(): array
{
    return [
        'noise'       => 'Noise or disturbance from other tenants',
        'roommate'    => 'Problems with a roommate or housemate',
        'cleanliness' => 'Cleanliness, pests or bad smell',
        'safety'      => 'Safety or security concerns',
        'facilities'  => 'Broken or poor facilities (AC, water, power, Wi-Fi)',
        'price'       => 'Rent is too expensive',
        'room_change' => 'Want a different room, bed or location',
        'moving_out'  => 'Moving out of the dorm',
        'personal'    => 'Personal or family reasons',
        'other'       => 'Other',
    ];
}

function mo_refund_methods(): array { return ['Cash', 'GCash', 'Bank transfer', 'Check']; }

/** Manual (inspection) charge categories => [label, ledger category]. */
function mo_manual_categories(): array
{
    return [
        'damage'    => ['Damage to room or property',      'damage'],
        'cleaning'  => ['Extra cleaning',                   'cleaning'],
        'utilities' => ['Final electricity / water',        'other_deduction'],
        'other'     => ['Other charge',                     'other_deduction'],
    ];
}

function mo_policy(): array
{
    return [
        'notice_days'              => (int)MOVEOUT_NOTICE_DAYS,
        'min_stay_months'          => (int)MOVEOUT_MIN_STAY_MONTHS,
        'early_termination_months' => (int)MOVEOUT_EARLY_TERMINATION_MONTHS,
        'cleaning_fee'             => round((float)MOVEOUT_CLEANING_FEE, 2),
        'max_future_days'          => (int)MOVEOUT_MAX_FUTURE_DAYS,
        'rules' => [
            'Give ' . (int)MOVEOUT_NOTICE_DAYS . ' days notice. Leaving sooner costs the daily rent for the missing days (at most one month).',
            'Minimum stay is ' . (int)MOVEOUT_MIN_STAY_MONTHS . ' months. Leaving earlier costs ' . (int)MOVEOUT_EARLY_TERMINATION_MONTHS . ' month of rent.',
            'Unpaid bills are paid from your deposit first.',
            'A check-out cleaning fee of ₱' . number_format((float)MOVEOUT_CLEANING_FEE, 2) . ' applies unless the administrator waives it.',
            'Damage found at the check-out inspection is deducted from the deposit.',
            'Whatever is left of the deposit is refunded to you. If the deposit is not enough, the rest stays as a balance on your account.',
        ],
    ];
}

function mo_ref(int $id): string { return 'MO-' . str_pad((string)$id, 5, '0', STR_PAD_LEFT); }

/* ---------------- migration ---------------- */

function mo_migrate(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        require_once __DIR__ . '/enhancements.php';
        enh_create('move_out_requests', "CREATE TABLE `move_out_requests` (
            `request_id`        INT AUTO_INCREMENT PRIMARY KEY,
            `application_id`    INT DEFAULT NULL,
            `tenant_id`         INT DEFAULT NULL,
            `tenant_name`       VARCHAR(120) NOT NULL DEFAULT '',
            `tenant_code`       VARCHAR(40)  NOT NULL DEFAULT '',
            `room_id`           VARCHAR(50)  NOT NULL,
            `bed`               VARCHAR(40)  NOT NULL DEFAULT '',
            `reason_code`       VARCHAR(20)  NOT NULL,
            `reason_text`       VARCHAR(255) NOT NULL,
            `notice_date`       DATE NOT NULL,
            `intended_move_out` DATE NOT NULL,
            `actual_move_out`   DATE DEFAULT NULL,
            `monthly_rate`      DECIMAL(10,2) NOT NULL DEFAULT 0,
            `status`            ENUM('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
            `open_key`          TINYINT DEFAULT 1,
            `deposit_held`      DECIMAL(12,2) DEFAULT NULL,
            `total_deductions`  DECIMAL(12,2) DEFAULT NULL,
            `refund_amount`     DECIMAL(12,2) DEFAULT NULL,
            `balance_due`       DECIMAL(12,2) DEFAULT NULL,
            `refund_method`     VARCHAR(30)  DEFAULT NULL,
            `refund_reason`     VARCHAR(255) DEFAULT NULL,
            `decision_reason`   VARCHAR(255) DEFAULT NULL,
            `decided_by`        INT DEFAULT NULL,
            `decided_at`        DATETIME DEFAULT NULL,
            `created_at`        DATETIME DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY `uq_mo_open` (`application_id`, `open_key`),
            INDEX `idx_mo_status` (`status`, `created_at`),
            INDEX `idx_mo_tenant` (`tenant_id`),
            INDEX `idx_mo_room` (`room_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        enh_create('move_out_charges', "CREATE TABLE `move_out_charges` (
            `charge_id`        INT AUTO_INCREMENT PRIMARY KEY,
            `request_id`       INT NOT NULL,
            `code`             VARCHAR(40)  NOT NULL,
            `kind`             ENUM('auto','manual') NOT NULL,
            `label`            VARCHAR(160) NOT NULL,
            `detail`           VARCHAR(255) DEFAULT NULL,
            `bill_id`          INT DEFAULT NULL,
            `amount`           DECIMAL(12,2) NOT NULL,
            `waived`           TINYINT(1) NOT NULL DEFAULT 0,
            `waive_reason`     VARCHAR(255) DEFAULT NULL,
            `applied_amount`   DECIMAL(12,2) NOT NULL DEFAULT 0,
            `uncovered_amount` DECIMAL(12,2) NOT NULL DEFAULT 0,
            `ledger_entry_id`  INT DEFAULT NULL,
            `payment_id`       INT DEFAULT NULL,
            INDEX `idx_moc_req` (`request_id`),
            CONSTRAINT `fk_moc_req` FOREIGN KEY (`request_id`)
                REFERENCES `move_out_requests`(`request_id`) ON DELETE RESTRICT ON UPDATE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // History survives even if an account or a room assignment is removed (SET NULL).
        enh_add_fk('move_out_requests', 'fk_mo_app',     'application_id', 'applications', 'application_id', 'SET NULL');
        enh_add_fk('move_out_requests', 'fk_mo_tenant',  'tenant_id',      'users',        'user_id',        'SET NULL');
        enh_add_fk('move_out_requests', 'fk_mo_decider', 'decided_by',     'users',        'user_id',        'SET NULL');
    } catch (Throwable $e) { error_log('DormFlow migration move_out: ' . $e->getMessage()); }
}

/* ---------------- small helpers ---------------- */

function mo_cents($v): int { return (int)round(((float)$v) * 100); }
function mo_money(int $c): float { return round($c / 100, 2); }

/** One transaction; a deadlock (MySQL 1213) is retried, any other error rolls back and is re-thrown. */
function mo_tx(callable $fn)
{
    $pdo = db();
    for ($try = 1; ; $try++) {
        $pdo->beginTransaction();
        try {
            $r = $fn($pdo);
            $pdo->commit();
            return $r;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($try < 3 && $e instanceof PDOException && isset($e->errorInfo[1]) && (int)$e->errorInfo[1] === 1213) { usleep(50000 * $try); continue; }
            throw $e;
        }
    }
}

function mo_today(): string { return (string)db()->query('SELECT CURDATE()')->fetchColumn(); }

function mo_date($v, string $what = 'The date'): string
{
    $v = is_string($v) ? trim($v) : '';
    $d = DateTime::createFromFormat('!Y-m-d', $v);
    if (!$d || $d->format('Y-m-d') !== $v) throw mo_err("$what is not a valid date.");
    if ($v < '2000-01-01') throw mo_err("$what is too far in the past.");
    return $v;
}

function mo_text($v, int $max, int $min, string $what): string
{
    $s = is_scalar($v) ? trim((string)$v) : '';
    $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $s) ?? '';
    if ($s === '' && $min > 0) throw mo_err("$what is required.");
    if ($min > 0 && mb_strlen($s) < $min) throw mo_err("$what must be at least $min characters.");
    if (mb_strlen($s) > $max) throw mo_err("$what is too long (maximum $max characters).");
    return $s;
}

function mo_amount($v, string $what = 'The amount'): float
{
    if (is_string($v)) $v = trim($v);
    if ($v === null || $v === '' || !is_numeric($v)) throw mo_err("$what must be a number.");
    $f = (float)$v;
    if (!is_finite($f) || $f <= 0) throw mo_err("$what must be greater than zero.");
    if (abs($f * 100 - round($f * 100)) > 0.000001) throw mo_err("$what can have at most 2 decimal places.");
    if ($f > MAX_PAYMENT_AMOUNT) throw mo_err("$what is too large (maximum ₱" . number_format(MAX_PAYMENT_AMOUNT) . ').');
    return round($f, 2);
}

/** Whole months between two dates (0 when the end is before the start). */
function mo_full_months(string $from, string $to): int
{
    $a = new DateTime($from); $b = new DateTime($to);
    if ($b < $a) return 0;
    $d = $a->diff($b);
    return $d->y * 12 + $d->m;
}

/* ---------------- the house rules (pure calculation) ---------------- */

/**
 * The automatic charge lines for one move-out.
 * $app: applications row (needs target_move_in_date). $req: needs tenant_id, monthly_rate, notice_date, intended_move_out.
 * Lines carry a priority: the deposit pays priority 1 first, then 2, 3 ...
 */
function mo_auto_lines(PDO $pdo, array $app, array $req, string $checkout): array
{
    $lines = [];
    $tenantId = (int)$req['tenant_id'];
    $rate = (float)$req['monthly_rate'];

    // 1. Unpaid bills (cannot be waived here: a bill is a debt; correct it from Billing if it is wrong).
    $s = $pdo->prepare("SELECT bill_id, billing_period, total_amount, status FROM bills WHERE tenant_id = ? AND status <> 'PAID' ORDER BY bill_id");
    $s->execute([$tenantId]);
    foreach ($s->fetchAll() as $b) {
        $remaining = bill_remaining($pdo, $b);
        if ($remaining <= 0) continue;
        $lines[] = ['code' => 'bill:' . (int)$b['bill_id'], 'kind' => 'auto', 'priority' => 1, 'waivable' => false, 'bill_id' => (int)$b['bill_id'],
                    'label' => 'Unpaid bill — ' . $b['billing_period'], 'detail' => 'Remaining balance on bill #' . (int)$b['bill_id'], 'amount_c' => mo_cents($remaining)];
    }

    // 2. Short notice.
    $notice = new DateTime($req['notice_date']); $intended = new DateTime($req['intended_move_out']);
    $noticeDays = (int)$notice->diff($intended)->format('%r%a');
    $short = max(0, (int)MOVEOUT_NOTICE_DAYS - $noticeDays);
    if ($short > 0 && $rate > 0) {
        $amt = min(mo_cents($rate), (int)round(mo_cents($rate) / 30 * $short));
        if ($amt > 0) $lines[] = ['code' => 'notice', 'kind' => 'auto', 'priority' => 3, 'waivable' => true, 'bill_id' => null,
                    'label' => 'Short notice', 'detail' => "Gave $noticeDays of the required " . (int)MOVEOUT_NOTICE_DAYS . " days notice — $short day(s) short",
                    'amount_c' => $amt];
    }

    // 3. Early termination.
    $months = mo_full_months($app['target_move_in_date'], $checkout);
    if ($months < (int)MOVEOUT_MIN_STAY_MONTHS && $rate > 0 && (int)MOVEOUT_EARLY_TERMINATION_MONTHS > 0) {
        $lines[] = ['code' => 'early', 'kind' => 'auto', 'priority' => 4, 'waivable' => true, 'bill_id' => null,
                    'label' => 'Early termination', 'detail' => "Stayed $months full month(s) of the " . (int)MOVEOUT_MIN_STAY_MONTHS . '-month minimum stay (since ' . $app['target_move_in_date'] . ')',
                    'amount_c' => mo_cents($rate) * (int)MOVEOUT_EARLY_TERMINATION_MONTHS];
    }

    // 4. Cleaning.
    if ((float)MOVEOUT_CLEANING_FEE > 0) {
        $lines[] = ['code' => 'cleaning', 'kind' => 'auto', 'priority' => 5, 'waivable' => true, 'bill_id' => null,
                    'label' => 'Check-out cleaning', 'detail' => 'Standard cleaning fee', 'amount_c' => mo_cents(MOVEOUT_CLEANING_FEE)];
    }
    return $lines;
}

/**
 * Applies waivers + manual lines, then lets the deposit pay the lines in priority order.
 * @param array $auto    from mo_auto_lines()
 * @param array $waive   code => reason
 * @param array $manual  validated manual lines [{category, amount_c, reason}]
 * @return array lines (with applied_c / uncovered_c / waived), refund_c, deductions_c, uncovered_c, held_c
 */
function mo_settle(array $auto, array $waive, array $manual, int $heldCents): array
{
    $lines = [];
    foreach ($auto as $l) {
        $l['waived'] = isset($waive[$l['code']]);
        $l['waive_reason'] = $l['waived'] ? $waive[$l['code']] : null;
        $lines[] = $l;
    }
    $cats = mo_manual_categories();
    foreach ($manual as $i => $m) {
        $lines[] = ['code' => 'manual:' . ($i + 1), 'kind' => 'manual', 'priority' => 2, 'waivable' => false, 'bill_id' => null,
                    'label' => $cats[$m['category']][0], 'detail' => $m['reason'], 'amount_c' => $m['amount_c'],
                    'category' => $m['category'], 'waived' => false, 'waive_reason' => null];
    }
    $order = array_keys($lines);
    usort($order, function ($a, $b) use ($lines) { return [$lines[$a]['priority'], $a] <=> [$lines[$b]['priority'], $b]; });
    $left = max(0, $heldCents); $deductions = 0; $uncovered = 0;
    foreach ($order as $idx) {
        $l = &$lines[$idx];
        $l['applied_c'] = 0; $l['uncovered_c'] = 0;
        if (!$l['waived']) {
            $l['applied_c'] = min($left, $l['amount_c']);
            $l['uncovered_c'] = $l['amount_c'] - $l['applied_c'];
            $left -= $l['applied_c']; $deductions += $l['applied_c']; $uncovered += $l['uncovered_c'];
        }
        unset($l);
    }
    return ['lines' => $lines, 'refund_c' => $left, 'deductions_c' => $deductions, 'uncovered_c' => $uncovered, 'held_c' => max(0, $heldCents)];
}

function mo_lines_out(array $settled): array
{
    $out = [];
    foreach ($settled['lines'] as $l) {
        $out[] = ['code' => $l['code'], 'kind' => $l['kind'], 'label' => $l['label'], 'detail' => $l['detail'],
                  'amount' => mo_money($l['amount_c']), 'applied' => mo_money($l['applied_c']), 'uncovered' => mo_money($l['uncovered_c']),
                  'waived' => (bool)$l['waived'], 'waive_reason' => $l['waive_reason'], 'waivable' => (bool)$l['waivable'], 'bill_id' => $l['bill_id']];
    }
    return $out;
}

function mo_totals_out(array $s): array
{
    return ['deposit_held' => mo_money($s['held_c']), 'total_deductions' => mo_money($s['deductions_c']),
            'refund' => mo_money($s['refund_c']), 'balance_due' => mo_money($s['uncovered_c'])];
}

/* ---------------- request parsing (admin payload) ---------------- */

function mo_parse_waive($raw, array $auto): array
{
    if ($raw === null || $raw === '' || $raw === []) return [];
    if (!is_array($raw)) throw mo_err('Invalid waiver list.', 400);
    $allowed = [];
    foreach ($auto as $l) if ($l['waivable']) $allowed[$l['code']] = true;
    $out = [];
    foreach ($raw as $w) {
        if (!is_array($w)) throw mo_err('Invalid waiver list.', 400);
        $code = (string)($w['code'] ?? '');
        if (!isset($allowed[$code])) throw mo_err('That charge cannot be waived.', 400);
        $out[$code] = mo_text($w['reason'] ?? '', 255, 3, 'The reason for waiving a charge');
    }
    return $out;
}

function mo_parse_manual($raw): array
{
    if ($raw === null || $raw === '' || $raw === []) return [];
    if (!is_array($raw) || count($raw) > (int)MOVEOUT_MAX_MANUAL_LINES) throw mo_err('Too many extra charges (maximum ' . (int)MOVEOUT_MAX_MANUAL_LINES . ').', 400);
    $cats = mo_manual_categories(); $out = [];
    foreach ($raw as $m) {
        if (!is_array($m)) throw mo_err('Invalid extra charge.', 400);
        $cat = (string)($m['category'] ?? '');
        if (!isset($cats[$cat])) throw mo_err('Choose a category for each extra charge.');
        $out[] = ['category' => $cat, 'amount_c' => mo_cents(mo_amount($m['amount'] ?? null, 'The amount of an extra charge')),
                  'reason' => mo_text($m['reason'] ?? '', 150, 3, 'The reason for an extra charge')];
    }
    return $out;
}

/* ---------------- tenant actions ---------------- */

function mo_request_create(array $me): void
{
    $appId = (int)p('id', p('application_id', 0));
    if ($appId < 1) throw mo_err('Invalid room assignment.', 400);
    $code = trim((string)p('reason_code', ''));
    $reasons = mo_reasons();
    if (!isset($reasons[$code])) throw mo_err('Please choose a reason for leaving the room.');
    $detail = mo_text(p('reason_detail', ''), 200, $code === 'other' ? 3 : 0, 'Your explanation');
    $reasonText = $reasons[$code] . ($detail !== '' ? ' - ' . $detail : '');
    $reasonText = mb_substr($reasonText, 0, 255);

    $dateRaw = p('move_out_date', '');
    if ($dateRaw === '' || $dateRaw === null) throw mo_err('Choose the date you plan to move out.');
    $date = mo_date($dateRaw, 'The move-out date');
    $today = mo_today();
    if ($date < $today) throw mo_err('The move-out date cannot be in the past.');
    $max = (string)db()->query('SELECT DATE_ADD(CURDATE(), INTERVAL ' . (int)MOVEOUT_MAX_FUTURE_DAYS . ' DAY)')->fetchColumn();
    if ($date > $max) throw mo_err('The move-out date can be at most ' . (int)MOVEOUT_MAX_FUTURE_DAYS . ' days from today.');

    $rid = mo_tx(function (PDO $pdo) use ($me, $appId, $code, $reasonText, $date, $today) {
        $s = $pdo->prepare('SELECT application_id, room_id, selected_bed, status, monthly_rate FROM applications WHERE application_id = ? AND student_id = ? FOR UPDATE');
        $s->execute([$appId, (int)$me['user_id']]);
        $a = $s->fetch();
        if (!$a) throw mo_err('Room assignment not found or it is not yours.', 404);
        if ($a['status'] !== 'APPROVED') throw mo_err('Only an approved room can be left.', 409);
        $o = $pdo->prepare("SELECT request_id FROM move_out_requests WHERE application_id = ? AND status = 'pending' FOR UPDATE");
        $o->execute([$appId]);
        if ($o->fetch()) throw mo_err('You already have a move-out request waiting for approval.', 409);
        $pdo->prepare("INSERT INTO move_out_requests
            (application_id, tenant_id, tenant_name, tenant_code, room_id, bed, reason_code, reason_text, notice_date, intended_move_out, monthly_rate, status, open_key)
            VALUES (?,?,?,?,?,?,?,?,CURDATE(),?,?, 'pending', 1)")
            ->execute([$appId, (int)$me['user_id'], $me['full_name'], $me['user_code'], $a['room_id'], $a['selected_bed'], $code, $reasonText, $date, (float)$a['monthly_rate']]);
        $id = (int)$pdo->lastInsertId();
        return ['id' => $id, 'room' => $a['room_id'], 'bed' => $a['selected_bed']];
    });

    $ref = mo_ref($rid['id']);
    log_audit($me['user_id'], 'MOVEOUT_REQUEST', "$ref: Room {$rid['room']} ({$rid['bed']}), wants to leave on $date. Reason: $reasonText");
    push_notification($me['user_id'], 'system', 'Move-out Request Sent',
        "Your request to leave Room {$rid['room']} on $date is waiting for approval. You keep your room until it is approved.", 'apply');
    notify_roles(['dorm_admin', 'superadmin'], 'approval', 'Move-out Request',
        "{$me['full_name']} ({$me['user_code']}) asked to leave Room {$rid['room']} ({$rid['bed']}) on $date. Reason: $reasonText", 'moveouts');
    ok(['message' => "Move-out request sent. You keep Room {$rid['room']} until an administrator approves it.", 'id' => $rid['id'], 'ref' => $ref]);
}

function mo_request_cancel(array $me): void
{
    $id = (int)p('request_id', 0);
    if ($id < 1) throw mo_err('Choose a request.', 400);
    $info = mo_tx(function (PDO $pdo) use ($me, $id) {
        $s = $pdo->prepare('SELECT * FROM move_out_requests WHERE request_id = ? AND tenant_id = ? FOR UPDATE');
        $s->execute([$id, (int)$me['user_id']]);
        $r = $s->fetch();
        if (!$r) throw mo_err('Request not found.', 404);
        if ($r['status'] !== 'pending') throw mo_err('Only a request that is still waiting can be cancelled.', 409);
        $pdo->prepare("UPDATE move_out_requests SET status = 'cancelled', open_key = NULL, decided_at = NOW(), decision_reason = 'Cancelled by the tenant'
                       WHERE request_id = ? AND status = 'pending'")->execute([$id]);
        return $r;
    });
    log_audit($me['user_id'], 'MOVEOUT_CANCEL', mo_ref($id) . ' cancelled by the tenant');
    notify_roles(['dorm_admin', 'superadmin'], 'system', 'Move-out Request Cancelled',
        "{$me['full_name']} cancelled the request to leave Room {$info['room_id']}.", 'moveouts');
    ok(['message' => 'Your move-out request was cancelled. You keep your room.']);
}

function mo_my(array $me): void
{
    $s = db()->prepare('SELECT * FROM move_out_requests WHERE tenant_id = ? ORDER BY request_id DESC LIMIT 20');
    $s->execute([(int)$me['user_id']]);
    $rows = $s->fetchAll();
    ok(['items' => mo_rows_out($rows, false), 'policy' => mo_policy()]);
}

/** Non-binding estimate shown to the tenant before they send the request. */
function mo_estimate(array $me): void
{
    $appId = (int)($_GET['application_id'] ?? 0);
    $date = mo_date($_GET['move_out_date'] ?? '', 'The move-out date');
    $today = mo_today();
    if ($date < $today) throw mo_err('The move-out date cannot be in the past.');
    $pdo = db();
    $s = $pdo->prepare("SELECT * FROM applications WHERE application_id = ? AND student_id = ? AND status = 'APPROVED'");
    $s->execute([$appId, (int)$me['user_id']]);
    $app = $s->fetch();
    if (!$app) throw mo_err('Room assignment not found.', 404);
    $req = ['tenant_id' => (int)$me['user_id'], 'monthly_rate' => (float)$app['monthly_rate'], 'notice_date' => $today, 'intended_move_out' => $date];
    $auto = mo_auto_lines($pdo, $app, $req, $date);
    $settled = mo_settle($auto, [], [], mo_cents(ledger_deposit_held($pdo, (int)$me['user_id'])));
    ok(['lines' => mo_lines_out($settled), 'totals' => mo_totals_out($settled), 'policy' => mo_policy(),
        'note' => 'This is an estimate. The final amount is set when an administrator checks the room (damage and other charges are added then).']);
}

/* ---------------- admin actions ---------------- */

function mo_rows_out(array $rows, bool $admin): array
{
    $ids = array_map(fn($r) => (int)$r['request_id'], $rows);
    $charges = [];
    if ($ids) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $s = db()->prepare("SELECT * FROM move_out_charges WHERE request_id IN ($in) ORDER BY charge_id");
        $s->execute($ids);
        foreach ($s->fetchAll() as $c) {
            $charges[(int)$c['request_id']][] = ['label' => $c['label'], 'detail' => $c['detail'], 'kind' => $c['kind'],
                'amount' => round((float)$c['amount'], 2), 'applied' => round((float)$c['applied_amount'], 2),
                'uncovered' => round((float)$c['uncovered_amount'], 2), 'waived' => (bool)$c['waived'], 'waive_reason' => $c['waive_reason']];
        }
    }
    $names = [];
    $dec = array_values(array_unique(array_filter(array_map(fn($r) => $r['decided_by'], $rows))));
    if ($dec) {
        $in = implode(',', array_fill(0, count($dec), '?'));
        $s = db()->prepare("SELECT user_id, full_name FROM users WHERE user_id IN ($in)");
        $s->execute($dec);
        foreach ($s->fetchAll() as $u) $names[(int)$u['user_id']] = $u['full_name'];
    }
    $out = [];
    foreach ($rows as $r) {
        $id = (int)$r['request_id'];
        $out[] = [
            'id' => $id, 'ref' => mo_ref($id), 'status' => $r['status'], 'application_id' => $r['application_id'] === null ? null : (int)$r['application_id'],
            'tenant_id' => $r['tenant_id'] === null ? null : (int)$r['tenant_id'], 'tenant_name' => $r['tenant_name'], 'tenant_code' => $r['tenant_code'],
            'room_id' => $r['room_id'], 'bed' => $r['bed'], 'reason' => $r['reason_text'],
            'notice_date' => $r['notice_date'], 'intended_move_out' => $r['intended_move_out'], 'actual_move_out' => $r['actual_move_out'],
            'monthly_rate' => round((float)$r['monthly_rate'], 2), 'created_at' => $r['created_at'],
            'deposit_held' => $r['deposit_held'] === null ? null : round((float)$r['deposit_held'], 2),
            'total_deductions' => $r['total_deductions'] === null ? null : round((float)$r['total_deductions'], 2),
            'refund_amount' => $r['refund_amount'] === null ? null : round((float)$r['refund_amount'], 2),
            'balance_due' => $r['balance_due'] === null ? null : round((float)$r['balance_due'], 2),
            'refund_method' => $r['refund_method'], 'refund_reason' => $r['refund_reason'], 'decision_reason' => $r['decision_reason'],
            'decided_by' => $r['decided_by'] === null ? null : ($names[(int)$r['decided_by']] ?? null), 'decided_at' => $r['decided_at'],
            'charges' => $charges[$id] ?? [],
        ];
    }
    return $out;
}

function mo_list(array $me): void
{
    $pdo = db();
    $where = []; $args = [];
    $raw = isset($_GET['status']) && is_scalar($_GET['status']) ? trim((string)$_GET['status']) : '';
    if ($raw !== '') {
        $st = [];
        foreach (explode(',', $raw) as $v) {
            $v = trim($v);
            if (!in_array($v, ['pending', 'approved', 'rejected', 'cancelled'], true)) throw mo_err("Invalid value for 'status'.", 400);
            $st[$v] = true;
        }
        $st = array_keys($st);
        $where[] = 'r.status IN (' . implode(',', array_fill(0, count($st), '?')) . ')'; array_push($args, ...$st);
    }
    $q = isset($_GET['q']) && is_scalar($_GET['q']) ? trim((string)$_GET['q']) : '';
    if (mb_strlen($q) > 80) throw mo_err('The search is too long.', 400);
    if ($q !== '') {
        $like = '%' . addcslashes($q, '\\%_') . '%';
        $cols = ["CONCAT('MO-', LPAD(r.request_id, 5, '0'))", 'r.tenant_name', 'r.tenant_code', 'r.room_id', 'r.reason_text'];
        $where[] = '(' . implode(' OR ', array_map(fn($c) => "$c LIKE ?", $cols)) . ')';
        foreach ($cols as $_) $args[] = $like;
    }
    $W = $where ? implode(' AND ', $where) : '1=1';
    $per = (int)($_GET['per_page'] ?? 25); if (!in_array($per, [10, 25, 50, 100], true)) $per = 25;
    $c = $pdo->prepare("SELECT COUNT(*) FROM move_out_requests r WHERE $W"); $c->execute($args);
    $total = (int)$c->fetchColumn();
    $pages = max(1, (int)ceil($total / $per));
    $page = min(max(1, (int)($_GET['page'] ?? 1)), $pages);
    $off = ($page - 1) * $per;
    $s = $pdo->prepare("SELECT r.* FROM move_out_requests r WHERE $W ORDER BY (r.status = 'pending') DESC, r.request_id DESC LIMIT $per OFFSET $off");
    $s->execute($args);
    $items = mo_rows_out($s->fetchAll(), true);

    $t = $pdo->query("SELECT
            COALESCE(SUM(status = 'pending'), 0) AS pending_n, COALESCE(SUM(status = 'approved'), 0) AS approved_n,
            COALESCE(SUM(status = 'rejected'), 0) AS rejected_n, COALESCE(SUM(status = 'cancelled'), 0) AS cancelled_n,
            COALESCE(SUM(CASE WHEN status = 'approved' THEN refund_amount END), 0) AS refunded,
            COALESCE(SUM(CASE WHEN status = 'approved' THEN total_deductions END), 0) AS deducted
        FROM move_out_requests")->fetch();
    ok(['items' => $items, 'total' => $total, 'page' => $page, 'pages' => $pages, 'per_page' => $per,
        'can_decide' => in_array($me['role'], mo_decide_roles(), true),
        'summary' => ['pending' => (int)$t['pending_n'], 'approved' => (int)$t['approved_n'], 'rejected' => (int)$t['rejected_n'],
                      'cancelled' => (int)$t['cancelled_n'], 'refunded' => round((float)$t['refunded'], 2), 'deducted' => round((float)$t['deducted'], 2)],
        'refund_methods' => mo_refund_methods(), 'manual_categories' => array_map(fn($v) => $v[0], mo_manual_categories()), 'policy' => mo_policy()]);
}

/** Shared by preview and approve. Must be called inside the transaction for approve (locks = true). */
function mo_build(PDO $pdo, array $r, array $a, string $checkout, array $waiveRaw, array $manualRaw): array
{
    $auto = mo_auto_lines($pdo, $a, $r, $checkout);
    $waive = mo_parse_waive($waiveRaw, $auto);
    $manual = mo_parse_manual($manualRaw);
    $held = mo_cents(ledger_deposit_held($pdo, (int)$r['tenant_id']));
    return [mo_settle($auto, $waive, $manual, $held), $held];
}

function mo_checkout_date(array $r): string
{
    $today = mo_today();
    $raw = p('actual_move_out', '');
    $d = ($raw === '' || $raw === null) ? $today : mo_date($raw, 'The check-out date');
    if ($d > $today) throw mo_err('The check-out date cannot be in the future. Approve on the day the tenant actually leaves.');
    if ($d < $r['notice_date']) throw mo_err('The check-out date cannot be before the request was filed (' . $r['notice_date'] . ').');
    return $d;
}

function mo_preview(array $me): void
{
    $id = (int)p('request_id', 0);
    $pdo = db();
    $s = $pdo->prepare('SELECT * FROM move_out_requests WHERE request_id = ?'); $s->execute([$id]);
    $r = $s->fetch();
    if (!$r) throw mo_err('Request not found.', 404);
    if ($r['status'] !== 'pending') throw mo_err('This request was already decided.', 409);
    $s = $pdo->prepare('SELECT * FROM applications WHERE application_id = ?'); $s->execute([(int)$r['application_id']]);
    $a = $s->fetch();
    if (!$a || $a['status'] !== 'APPROVED') throw mo_err('This room assignment is no longer active.', 409);
    $checkout = mo_checkout_date($r);
    [$settled] = mo_build($pdo, $r, $a, $checkout, (array)p('waive', []), (array)p('manual', []));
    $pend = $pdo->prepare("SELECT COUNT(*) FROM payments WHERE tenant_id = ? AND status = 'PENDING'");
    $pend->execute([(int)$r['tenant_id']]);
    ok(['checkout' => $checkout, 'lines' => mo_lines_out($settled), 'totals' => mo_totals_out($settled),
        'pending_payments' => (int)$pend->fetchColumn(), 'early' => $checkout < $r['intended_move_out'],
        'stay_months' => mo_full_months($a['target_move_in_date'], $checkout)]);
}

function mo_approve(array $me): void
{
    $id = (int)p('request_id', 0);
    if ($id < 1) throw mo_err('Choose a request.', 400);
    $refundReason = mo_text(p('refund_reason', ''), 255, 3, 'The refund reason');
    $expectedRaw = p('expected_refund', null);
    if ($expectedRaw === null || $expectedRaw === '' || !is_numeric($expectedRaw)) throw mo_err('Review the settlement and confirm the refund amount.');
    $expectedC = mo_cents($expectedRaw);
    $method = trim((string)p('refund_method', ''));
    $waiveRaw = (array)p('waive', []); $manualRaw = (array)p('manual', []);

    $s = db()->prepare('SELECT request_id, application_id, room_id FROM move_out_requests WHERE request_id = ?');
    $s->execute([$id]);
    $peek = $s->fetch();
    if (!$peek) throw mo_err('Request not found.', 404);

    $res = mo_tx(function (PDO $pdo) use ($me, $id, $peek, $refundReason, $expectedC, $method, $waiveRaw, $manualRaw) {
        // Lock order everywhere in DormFlow: room -> application -> (request) -> tenant.
        $pdo->prepare('SELECT room_id FROM rooms WHERE room_id = ? FOR UPDATE')->execute([$peek['room_id']]);
        $s = $pdo->prepare('SELECT * FROM applications WHERE application_id = ? FOR UPDATE');
        $s->execute([(int)$peek['application_id']]);
        $a = $s->fetch();
        $s = $pdo->prepare('SELECT * FROM move_out_requests WHERE request_id = ? FOR UPDATE');
        $s->execute([$id]);
        $r = $s->fetch();
        if (!$r) throw mo_err('Request not found.', 404);
        if ($r['status'] !== 'pending') throw mo_err('This request was already decided.', 409);
        if (!$a || $a['status'] !== 'APPROVED' || (int)$a['student_id'] !== (int)$r['tenant_id']) throw mo_err('This room assignment is no longer active.', 409);
        $tenantId = (int)$r['tenant_id'];
        $u = $pdo->prepare("SELECT user_id, full_name, user_code FROM users WHERE user_id = ? AND role = 'tenant' FOR UPDATE");
        $u->execute([$tenantId]);
        $tenant = $u->fetch();
        if (!$tenant) throw mo_err('The tenant account was not found.', 404);

        $pend = $pdo->prepare("SELECT COUNT(*) FROM payments WHERE tenant_id = ? AND status = 'PENDING'");
        $pend->execute([$tenantId]);
        if ((int)$pend->fetchColumn() > 0) throw mo_err('This tenant still has payments waiting for approval. Approve or reject them first, then settle the move-out.', 409);

        $checkout = mo_checkout_date($r);
        [$settled, $held] = mo_build($pdo, $r, $a, $checkout, $waiveRaw, $manualRaw);
        if ($settled['refund_c'] !== $expectedC) {
            throw mo_err('The figures changed while you were reviewing (a bill, payment or deposit moved). The refund is now ₱' . number_format(mo_money($settled['refund_c']), 2) . '. Review the settlement again.', 409);
        }
        $refundC = $settled['refund_c'];
        if ($refundC > 0 && !in_array($method, mo_refund_methods(), true)) throw mo_err('Choose how the refund is handed to the tenant.');
        if ($refundC <= 0) $method = '';

        $ref = mo_ref($id);
        $cats = mo_manual_categories();
        $insLedger = $pdo->prepare('INSERT INTO finance_entries (entry_type, category, amount, entry_date, tenant_id, payee, reference_no, description, recorded_by)
                                    VALUES (?,?,?,CURDATE(),?,?,?,?,?)');
        $insPay = $pdo->prepare("INSERT INTO payments (tenant_id, bill_id, payment_type, submitted_by, confirmed_by, payment_date, amount, description, status, deposit_held, payment_method)
                                 VALUES (?, ?, 'deposit_used', ?, ?, CURDATE(), ?, ?, 'PAID', 'Used', 'Deposit')");
        $insCharge = $pdo->prepare('INSERT INTO move_out_charges (request_id, code, kind, label, detail, bill_id, amount, waived, waive_reason, applied_amount, uncovered_amount, ledger_entry_id, payment_id)
                                    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');

        // Post in the same priority order the settlement used (bills first).
        $postOrder = array_keys($settled['lines']);
        usort($postOrder, function ($x, $y) use ($settled) { return [$settled['lines'][$x]['priority'], $x] <=> [$settled['lines'][$y]['priority'], $y]; });
        $posted = [];
        foreach ($postOrder as $idx) {
            $l = $settled['lines'][$idx];
            $ledgerId = null; $payId = null;
            if (!$l['waived'] && $l['applied_c'] > 0) {
                if ($l['bill_id']) {
                    $insPay->execute([$tenantId, $l['bill_id'], $me['user_id'], $me['user_id'], mo_money($l['applied_c']), "Deposit applied to bill {$l['bill_id']} at move-out $ref"]);
                    $payId = (int)$pdo->lastInsertId();
                    bill_refresh_status($pdo, (int)$l['bill_id']);
                } else {
                    $cat = $l['kind'] === 'manual' ? $cats[$l['category']][1] : ($l['code'] === 'cleaning' ? 'cleaning' : 'other_deduction');
                    $desc = mb_substr("Move-out $ref: {$l['label']}" . ($l['detail'] ? ' — ' . $l['detail'] : ''), 0, 255);
                    $insLedger->execute(['deduction', $cat, mo_money($l['applied_c']), $tenantId, null, $ref, $desc, $me['user_id']]);
                    $ledgerId = (int)$pdo->lastInsertId();
                }
            }
            $posted[$idx] = [$ledgerId, $payId];
        }

        // Invariant 1: what is left of the deposit is exactly the refund.
        if (mo_cents(ledger_deposit_held($pdo, $tenantId)) !== $refundC) throw mo_err('Settlement check failed (deposit does not match). Nothing was saved. Please try again.', 500);

        $refundLedgerId = null;
        if ($refundC > 0) {
            $desc = mb_substr("Move-out $ref deposit refund ($method): $refundReason", 0, 255);
            $insLedger->execute(['refund', 'deposit_refund', mo_money($refundC), $tenantId, mb_substr($tenant['full_name'] . ' — ' . $method, 0, 120), $ref, $desc, $me['user_id']]);
            $refundLedgerId = (int)$pdo->lastInsertId();
        }
        // Invariant 2: the deposit is now fully accounted for.
        if (mo_cents(ledger_deposit_held($pdo, $tenantId)) !== 0) throw mo_err('Settlement check failed (deposit not cleared). Nothing was saved. Please try again.', 500);

        foreach ($settled['lines'] as $idx => $l) {
            $insCharge->execute([$id, $l['code'], $l['kind'], $l['label'], $l['detail'], $l['bill_id'], mo_money($l['amount_c']), $l['waived'] ? 1 : 0, $l['waive_reason'],
                                 mo_money($l['applied_c']), mo_money($l['uncovered_c']), $posted[$idx][0], $posted[$idx][1]]);
        }
        if ($refundLedgerId !== null) {
            $insCharge->execute([$id, 'refund', 'auto', 'Deposit refund', "Paid by $method", null, mo_money($refundC), 0, null, mo_money($refundC), 0, $refundLedgerId, null]);
        }

        // Free the bed.
        $vacatedAt = $checkout === mo_today() ? (string)$pdo->query('SELECT NOW()')->fetchColumn() : $checkout . ' 12:00:00';
        $upd = $pdo->prepare("UPDATE applications SET status = 'VACATED', vacated_at = ?, vacate_reason = ? WHERE application_id = ? AND status = 'APPROVED'");
        $upd->execute([$vacatedAt, $r['reason_text'], (int)$a['application_id']]);
        if ($upd->rowCount() !== 1) throw mo_err('The room assignment changed. Nothing was saved. Please try again.', 409);
        $cnt = $pdo->prepare("SELECT COUNT(*) FROM applications WHERE room_id = ? AND status = 'APPROVED'");
        $cnt->execute([$a['room_id']]);
        $pdo->prepare('UPDATE rooms SET occupied_count = ? WHERE room_id = ?')->execute([(int)$cnt->fetchColumn(), $a['room_id']]);

        $pdo->prepare("UPDATE move_out_requests SET status = 'approved', open_key = NULL, actual_move_out = ?, deposit_held = ?, total_deductions = ?, refund_amount = ?, balance_due = ?,
                         refund_method = ?, refund_reason = ?, decided_by = ?, decided_at = NOW() WHERE request_id = ? AND status = 'pending'")
            ->execute([$checkout, mo_money($held), mo_money($settled['deductions_c']), mo_money($refundC), mo_money($settled['uncovered_c']),
                       $method === '' ? null : $method, $refundReason, $me['user_id'], $id]);

        return ['r' => $r, 'ref' => $ref, 'refund_c' => $refundC, 'deduct_c' => $settled['deductions_c'], 'due_c' => $settled['uncovered_c'], 'method' => $method, 'checkout' => $checkout];
    });

    $r = $res['r'];
    log_audit($me['user_id'], 'MOVEOUT_APPROVE', "{$res['ref']} {$r['tenant_code']} Room {$r['room_id']}: check-out {$res['checkout']}, deductions ₱" . number_format(mo_money($res['deduct_c']), 2)
        . ', refund ₱' . number_format(mo_money($res['refund_c']), 2) . ($res['due_c'] > 0 ? ', balance due ₱' . number_format(mo_money($res['due_c']), 2) : ''));
    $msg = "Your move-out from Room {$r['room_id']} was approved. Deductions: ₱" . number_format(mo_money($res['deduct_c']), 2)
         . '. Refund: ₱' . number_format(mo_money($res['refund_c']), 2) . ($res['method'] ? " ({$res['method']})" : '') . '.';
    if ($res['due_c'] > 0) $msg .= ' Your deposit did not cover everything: ₱' . number_format(mo_money($res['due_c'])) . ' remains owing.';
    push_notification((int)$r['tenant_id'], 'payment', 'Move-out Approved', $msg, 'history');
    ok(['message' => 'Move-out approved. The room is now free.', 'refund' => mo_money($res['refund_c']), 'deductions' => mo_money($res['deduct_c']), 'balance_due' => mo_money($res['due_c'])]);
}

function mo_reject(array $me): void
{
    $id = (int)p('request_id', 0);
    if ($id < 1) throw mo_err('Choose a request.', 400);
    $reason = mo_text(p('reason', ''), 255, (int)MOVEOUT_REJECT_REASON_MIN, 'The reason');
    $r = mo_tx(function (PDO $pdo) use ($me, $id, $reason) {
        $s = $pdo->prepare('SELECT * FROM move_out_requests WHERE request_id = ? FOR UPDATE');
        $s->execute([$id]);
        $r = $s->fetch();
        if (!$r) throw mo_err('Request not found.', 404);
        if ($r['status'] !== 'pending') throw mo_err('This request was already decided.', 409);
        $pdo->prepare("UPDATE move_out_requests SET status = 'rejected', open_key = NULL, decided_by = ?, decided_at = NOW(), decision_reason = ? WHERE request_id = ? AND status = 'pending'")
            ->execute([$me['user_id'], $reason, $id]);
        return $r;
    });
    log_audit($me['user_id'], 'MOVEOUT_REJECT', mo_ref($id) . " {$r['tenant_code']} Room {$r['room_id']}: $reason");
    if ($r['tenant_id'] !== null) {
        push_notification((int)$r['tenant_id'], 'rejected', 'Move-out Request Declined',
            "Your request to leave Room {$r['room_id']} was declined: $reason. You keep your room.", 'apply');
    }
    ok(['message' => 'Move-out request declined.']);
}

/* ---------------- HTTP dispatch ---------------- */

function mo_dispatch(string $action): void
{
    $routes = [
        'apps_vacate'       => ['POST', ['tenant'],          'mo_request_create'],   // the old "Leave room" action now files a request
        'moveout_request'   => ['POST', ['tenant'],          'mo_request_create'],
        'moveout_cancel'    => ['POST', ['tenant'],          'mo_request_cancel'],
        'moveout_my'        => ['GET',  ['tenant'],          'mo_my'],
        'moveout_estimate'  => ['GET',  ['tenant'],          'mo_estimate'],
        'moveout_list'      => ['GET',  'view',              'mo_list'],
        'moveout_preview'   => ['POST', 'decide',            'mo_preview'],
        'moveout_approve'   => ['POST', 'decide',            'mo_approve'],
        'moveout_reject'    => ['POST', 'decide',            'mo_reject'],
    ];
    if (!isset($routes[$action])) return;
    [$method, $roles, $fn] = $routes[$action];
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== $method) { header('Allow: ' . $method); fail('Method not allowed.', 405); }
    if ($roles === 'view') $roles = mo_view_roles();
    if ($roles === 'decide') $roles = mo_decide_roles();
    $me = require_role($roles);
    try {
        $fn($me);
    } catch (MoveoutError $e) {
        $c = (int)$e->getCode();
        fail($e->getMessage(), ($c >= 400 && $c < 600) ? $c : 400);
    } catch (PDOException $e) {
        if ($e->getCode() === '23000' && in_array($action, ['apps_vacate', 'moveout_request'], true)) fail('You already have a move-out request waiting for approval.', 409);
        error_log('DormFlow move-out error [' . $action . ']: ' . $e->getMessage());
        fail(is_local_request() ? ('Server error: ' . $e->getMessage()) : 'Server error. Please try again.', 500);
    } catch (Throwable $e) {
        error_log('DormFlow move-out error [' . $action . ']: ' . $e->getMessage());
        fail(is_local_request() ? ('Server error: ' . $e->getMessage()) : 'Server error. Please try again.', 500);
    }
    exit;
}
