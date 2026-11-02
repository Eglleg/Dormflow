<?php
/**
 * ============================================================
 * DormFlow — Database Layer & Helper Functions
 * ------------------------------------------------------------
 * Naglalaman ng:
 *   • db() — PDO singleton connection
 *   • input() / p() — request body/query parser
 *   • ok() / fail() — standard JSON response
 *   • me_id() / require_user() / require_role() — auth guards
 *   • Validation helpers
 *   • Security helpers (CSRF, rate limiting)
 *   • System ID helpers and the account-creation permission matrix
 * ============================================================
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/session.php';

/* ============================================================
 * db() — Returns the PDO database connection (singleton)
 * ============================================================ */
function db() {
    static $pdo = null;
    if ($pdo) return $pdo;
    try {
        $pdo = new PDO(
            'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
            DB_USER,
            DB_PASS,
            [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
                PDO::ATTR_PERSISTENT         => true,
            ]
        );
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode([
            'success' => false,
            'error'   => 'Database not ready. Run php/setup.php first.'
        ]);
        exit;
    }
    return $pdo;
}

/* ============================================================
 * input() — Parses the JSON or POST body
 * ============================================================ */
function input() {
    static $b = null;
    if ($b !== null) return $b;
    $raw  = file_get_contents('php://input');
    $json = json_decode($raw, true);
    $b = is_array($json) ? $json : $_POST;
    return $b;
}

/* ============================================================
 * p() — Gets a request parameter (body → GET → default)
 * ============================================================ */
function p($k, $d = null) {
    $b = input();
    return $b[$k] ?? $_GET[$k] ?? $d;
}

/* ============================================================
 * ok() — Sends a success JSON response and exits
 * ============================================================ */
function ok($d = []) {
    echo json_encode(array_merge(['success' => true, '_uid' => me_id()], $d), JSON_UNESCAPED_UNICODE);
    exit;
}

/* ============================================================
 * fail() — Sends an error JSON response and exits
 * ============================================================ */
function fail($m, $c = 400) {
    http_response_code($c);
    echo json_encode(['success' => false, 'error' => $m, '_uid' => me_id()]);
    exit;
}

/* ============================================================
 * me_id() — Read current user ID from the server-side session
 * ============================================================ */
function me_id(): ?int {
    $id = $_SESSION['user_id'] ?? null;

    // Login stores an integer. Reject unexpected or client-like values.
    if (!is_int($id) || $id < 1) {
        return null;
    }

    return $id;
}

/* ============================================================
 * require_user() — Require a valid session and approved account
 * ============================================================ */
function require_user(): array {
    $id = me_id();
    if ($id === null) {
        fail('Not authenticated. Please log in.', 401);
    }

    // Optional idle expiry: eight hours since the last protected activity.
    $now = time();
    $lastActivity = $_SESSION['last_activity'] ?? $now;
    if (!is_int($lastActivity) || ($now - $lastActivity) > (8 * 60 * 60)) {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        fail('Session expired. Please log in again.', 401);
    }

    $s = db()->prepare('SELECT * FROM users WHERE user_id = ? LIMIT 1');
    $s->execute([$id]);
    $u = $s->fetch();

    // Re-check status so disabled/rejected accounts lose access promptly.
    if (!$u || $u['status'] !== 'approved') {
        $suspendedMsg = null;
        if ($u && $u['status'] === 'suspended') {
            $suspendedMsg = 'Your account has been suspended.'
                . (trim((string)($u['suspended_reason'] ?? '')) !== '' ? ' Reason: ' . $u['suspended_reason'] : '')
                . ' Please contact a Super Admin.';
        }
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        fail($suspendedMsg ?? 'Session expired or account is not approved.', 401);
    }

    // An administrator-issued temporary password must be replaced before anything else works.
    if ((int)($u['must_change_password'] ?? 0) === 1
        && !in_array($_GET['action'] ?? '', ['auth_me', 'auth_change_password', 'auth_logout', 'csrf_token'], true)) {
        http_response_code(403);
        echo json_encode([
            'success' => false,
            'error' => 'You must set a new password before you can continue.',
            'must_change_password' => true,
            '_uid' => $id
        ]);
        exit;
    }

    $_SESSION['last_activity'] = $now;

    try {
        $upd = db()->prepare('UPDATE users SET last_seen = NOW(), is_online = 1 WHERE user_id = ?');
        $upd->execute([$id]);
    } catch (Throwable $e) {
        // Presence reporting must not expose database errors to API clients.
        error_log('DormFlow presence update failed.');
    }

    return $u;
}

/* ============================================================
 * require_role() — Require authentication and an allowed role
 * ============================================================ */
function require_role($roles): array {
    $u = require_user();
    if (!in_array($u['role'], (array)$roles, true)) {
        fail('Forbidden', 403);
    }
    return $u;
}

/* ============================================================
 * log_audit() — Records an action in the audit_log table
 * ============================================================ */
function log_audit($uid, $action, $details = '') {
    try {
        $s = db()->prepare('INSERT INTO audit_log (user_id, action, details) VALUES (?, ?, ?)');
        $s->execute([(int)$uid, $action, $details]);
    } catch (Exception $e) { /* silent */ }
}

/* ============================================================
 * auto_void_expired() — LEGACY NAME, NEW BEHAVIOUR.
 * Pending accounts past their deadline are marked "expired" (never
 * "voided", never deleted) and the event is written to approval history.
 * Safe to call on every request: it is idempotent.
 * ============================================================ */
function auto_void_expired() {
    require_once __DIR__ . '/enhancements.php';
    return approval_expire_overdue();
}

/* ============================================================
 * cleanup_stale_online() — Marks inactive users as offline
 * ============================================================ */
function cleanup_stale_online() {
    try {
        $s = db()->prepare(
            'UPDATE users SET is_online = 0
             WHERE is_online = 1
               AND (last_seen IS NULL OR last_seen < (NOW() - INTERVAL ? SECOND))'
        );
        $s->execute([ONLINE_THRESHOLD]);
    } catch (Exception $e) { /* silent */ }
}

/* ============================================================
 * role_prefix() — Returns the code prefix for a role
 * ============================================================ */
function role_prefix($role) {
    $prefixes = [
        'superadmin'   => 'SUPERADMIN',
        'system_admin' => 'SYSTEMADM',
        'dorm_admin'   => 'DORMADM',
        'tenant'       => 'TENT',
        'repairman'    => 'REPAIR'
    ];
    return $prefixes[$role] ?? 'USER';
}

/* ============================================================
 * Approval permissions — aligned with DormFlow's role matrix
 * Tenant: Dorm Admin or Superadmin
 * Repairman/Dorm Admin: System Admin or Superadmin
 * System Admin: Superadmin only
 * Superadmin: Superadmin fallback for accounts pending after the limit
 * ============================================================ */
function can_approve($approverRole, $targetRole) {
    $matrix = [
        'superadmin'   => ['superadmin', 'system_admin', 'dorm_admin', 'tenant', 'repairman'],
        'system_admin' => ['dorm_admin', 'repairman'],
        'dorm_admin'   => ['tenant'],
    ];
    return in_array($targetRole, $matrix[$approverRole] ?? [], true);
}

/**
 * Support chat rule. Staff <-> staff and tenant <-> staff are allowed.
 * Tenant <-> tenant is never allowed. Both users must be approved.
 */
function chat_is_staff($role) {
    return in_array($role, ['repairman', 'dorm_admin', 'system_admin', 'superadmin'], true);
}
function chat_can_contact($myRole, $otherRole) {
    if (chat_is_staff($myRole)) return chat_is_staff($otherRole) || $otherRole === 'tenant';
    if ($myRole === 'tenant')   return chat_is_staff($otherRole);
    return false;
}

/** Repairman specialties (key => label). */
function repairman_specialties() {
    return ['electrical' => 'Electrical', 'plumbing' => 'Plumbing', 'air_conditioning' => 'Air Conditioning',
            'carpentry' => 'Carpentry', 'other' => 'Other'];
}
/** Map a repair ticket category (Plumbing, Electrical, Aircon, Carpentry, Other) to a specialty key. */
function specialty_for_category($cat) {
    $c = strtolower((string)$cat);
    if (strpos($c, 'electric') !== false) return 'electrical';
    if (strpos($c, 'plumb') !== false)    return 'plumbing';
    if (strpos($c, 'air') !== false || strpos($c, 'aircon') !== false) return 'air_conditioning';
    if (strpos($c, 'carpent') !== false)  return 'carpentry';
    return 'other';
}

/** Return the roles permitted to approve this target account role. */
function approval_roles_for($targetRole) {
    $matrix = [
        'tenant'       => ['dorm_admin', 'superadmin'],
        'repairman'    => ['system_admin', 'superadmin'],
        'dorm_admin'   => ['system_admin', 'superadmin'],
        'system_admin' => ['superadmin'],
        // The first superadmin slots are auto-approved; this is a fallback
        // for any superadmin registration that is left pending by the limit.
        'superadmin'   => ['superadmin'],
    ];
    return $matrix[$targetRole] ?? [];
}

/** Preserve the legacy single-role helper for existing callers. */
function approver_of($role) {
    $roles = approval_roles_for($role);
    return $roles[0] ?? null;
}

/** Human-readable description for the registration/login pending message. */
function approver_label($targetRole) {
    $labels = [
        'superadmin' => 'Superadmin',
        'system_admin' => 'System Admin',
        'dorm_admin' => 'Dorm Admin',
        'tenant' => 'Tenant',
        'repairman' => 'Repairman',
    ];
    $roles = approval_roles_for($targetRole);
    $names = array_map(static function ($role) use ($labels) {
        return $labels[$role] ?? $role;
    }, $roles);
    return implode(' or ', $names);
}

/* ============================================================
 * ACCOUNT CREATION — who may create which account (server-side rule)
 * ------------------------------------------------------------
 *   Tenant       : Dorm Admin or Superadmin
 *   Repairman    : System Admin or Superadmin
 *   Dorm Admin   : System Admin or Superadmin
 *   System Admin : Superadmin only
 *   Superadmin   : an existing Superadmin (the very first one is created by
 *                  php/bootstrap_superadmin.php, never through the public site)
 * ============================================================ */
function can_create_account($creatorRole, $targetRole): bool {
    $matrix = [
        'tenant'       => ['dorm_admin', 'superadmin'],
        'repairman'    => ['system_admin', 'superadmin'],
        'dorm_admin'   => ['system_admin', 'superadmin'],
        'system_admin' => ['superadmin'],
        'superadmin'   => ['superadmin'],
    ];
    return in_array((string)$creatorRole, $matrix[(string)$targetRole] ?? [], true);
}

/** Roles a given administrator role is allowed to create (and therefore manage in the Accounts panel). */
function creatable_roles($creatorRole): array {
    $out = [];
    foreach (['tenant', 'repairman', 'dorm_admin', 'system_admin', 'superadmin'] as $r) {
        if (can_create_account($creatorRole, $r)) $out[] = $r;
    }
    return $out;
}

/** Trim and upper-case a System ID typed by a person (IDs are stored upper-case). */
function normalize_system_id($id): string {
    return strtoupper(trim((string)$id));
}

/** True only for a well-formed System ID such as TENT-00001. Numeric-only IDs are never valid. */
function is_valid_system_id($id): bool {
    return is_string($id) && strlen($id) <= 20 && preg_match(SYSTEM_ID_PATTERN, $id) === 1;
}

/** Builds the System ID for a role and database sequence number (5 digits minimum). */
function build_system_id($role, int $seq): string {
    return role_prefix($role) . '-' . str_pad((string)$seq, 5, '0', STR_PAD_LEFT);
}

/** Random one-time password: upper, lower, digit and symbol, no look-alike characters. */
function generate_temp_password(int $len = TEMP_PASSWORD_LENGTH): string {
    $sets = ['ABCDEFGHJKLMNPQRSTUVWXYZ', 'abcdefghijkmnopqrstuvwxyz', '23456789', '@#$%&*?'];
    $all = implode('', $sets);
    $chars = [];
    foreach ($sets as $set) $chars[] = $set[random_int(0, strlen($set) - 1)];
    while (count($chars) < $len) $chars[] = $all[random_int(0, strlen($all) - 1)];
    for ($i = count($chars) - 1; $i > 0; $i--) {      // Fisher-Yates with a CSPRNG
        $j = random_int(0, $i);
        [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
    }
    return implode('', $chars);
}

/** Returns an error string when the password breaks the policy, otherwise null. */
function validate_password_policy($password): ?string {
    $password = (string)$password;
    if (strlen($password) < MIN_PASSWORD_LENGTH) return 'Password must be at least ' . MIN_PASSWORD_LENGTH . ' characters';
    if (strlen($password) > MAX_PASSWORD_LENGTH) return 'Password too long';
    return null;
}

/* ============================================================
 * validate_name() — Validates a person's full name
 * ============================================================ */
function validate_name($name) {
    $name = trim($name);
    if (strlen($name) < 2) return 'Name must be at least 2 characters';
    if (strlen($name) > 120) return 'Name is too long (max 120 characters)';
    if (!preg_match('/^[A-Za-zÀ-ÿñÑ\s]+$/u', $name)) return 'Name can only contain letters and spaces';
    if (preg_match('/\s{2,}/', $name)) return 'Name cannot contain consecutive spaces';
    return null;
}

/* ============================================================
 * hash_password() — Hashes a plaintext password with bcrypt
 * ============================================================ */
function hash_password($password) {
    return password_hash($password, PASSWORD_BCRYPT);
}

/* ============================================================
 * verify_password() — Verifies a password against hash
 * ============================================================ */
function verify_password($password, $hash) {
    // Never compare a submitted password directly to a stored database value.
    return is_string($password)
        && is_string($hash)
        && $hash !== ''
        && password_verify($password, $hash);
}


/* ============================================================
 * Transactions and bill-status helpers (concurrency safety)
 * ------------------------------------------------------------
 * df_tx_raw()  runs $fn in one transaction; any exception rolls back and is re-thrown.
 * df_tx()      same, but a DfFail becomes a normal JSON error AFTER the rollback.
 * Handlers must throw DfFail (never call fail()/ok() inside a transaction, because they
 * exit and would leave it open).
 * ============================================================ */
class DfFail extends Exception {}

function df_tx_raw(callable $fn) {
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $r = $fn($pdo);
        $pdo->commit();
        return $r;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function df_tx(callable $fn) {
    try {
        // A deadlock (MySQL error 1213) rolls this transaction back; the work is safe to try again.
        for ($try = 1; ; $try++) {
            try { return df_tx_raw($fn); }
            catch (PDOException $e) {
                if ($try < 3 && isset($e->errorInfo[1]) && (int)$e->errorInfo[1] === 1213) { usleep(50000 * $try); continue; }
                throw $e;
            }
        }
    }
    catch (DfFail $e) { fail($e->getMessage(), $e->getCode() >= 400 && $e->getCode() < 600 ? $e->getCode() : 400); }
}

/** Confirmed money applied to a bill (approved payments + deposit applied). */
function bill_paid_sum(PDO $pdo, int $billId): float {
    $s = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) FROM payments
                        WHERE bill_id = ? AND status = "PAID" AND payment_type IN ("rent","deposit_used")');
    $s->execute([$billId]);
    return (float)$s->fetchColumn();
}

/** Unpaid part of a bill (never negative). */
function bill_remaining(PDO $pdo, array $bill): float {
    return round(max(0, (float)$bill['total_amount'] - bill_paid_sum($pdo, (int)$bill['bill_id'])), 2);
}

/** Moves a bill to PAID / PARTIAL from its confirmed payments. Never downgrades a PAID bill. */
function bill_refresh_status(PDO $pdo, int $billId): void {
    $s = $pdo->prepare('SELECT total_amount, status FROM bills WHERE bill_id = ?');
    $s->execute([$billId]);
    $b = $s->fetch();
    if (!$b || $b['status'] === 'PAID') return;
    $paid = bill_paid_sum($pdo, $billId);
    $new = ($paid + 0.004 >= (float)$b['total_amount']) ? 'PAID' : ($paid > 0 ? 'PARTIAL' : 'PENDING');
    if ($new !== $b['status']) $pdo->prepare('UPDATE bills SET status = ? WHERE bill_id = ?')->execute([$new, $billId]);
}

/* ============================================================
 * get_deposit_balance() — Computes the deposit balance
 * ============================================================ */
function get_deposit_balance($tenantId) {
    $s = db()->prepare(
        'SELECT
            COALESCE(SUM(CASE WHEN payment_type = "deposit" AND status = "PAID" THEN amount ELSE 0 END), 0) -
            COALESCE(SUM(CASE WHEN payment_type = "deposit_used" AND status = "PAID" THEN amount ELSE 0 END), 0)
         AS balance
         FROM payments WHERE tenant_id = ?'
    );
    $s->execute([(int)$tenantId]);
    return (float)$s->fetch()['balance'];
}

/* ============================================================
 * push_notification() — Creates a notification for a user
 * ============================================================ */
function push_notification($userId, $type, $title, $message, $linkTo = null): bool {
    try {
        $s = db()->prepare(
            'INSERT INTO notifications (user_id, type, title, message, link_to)
             VALUES (?, ?, ?, ?, ?)'
        );
        $s->execute([(int)$userId, $type, $title, $message, $linkTo]);
        return true;
    } catch (Throwable $e) {
        // Do not silently swallow notification insert failures: the administrator
        // can still see the pending account in auth_pending, and the server log
        // now records why the notification could not be stored.
        error_log('DormFlow notification insert failed: ' . $e->getMessage());
        return false;
    }
}

/* ============================================================
 * notify_roles() — Sends one notification to every approved user
 * holding any of the given roles. Returns how many were stored.
 * ============================================================ */
function notify_roles(array $roles, $type, $title, $message, $linkTo = null): int {
    $sent = 0;
    if (!$roles) return 0;
    try {
        $in = implode(',', array_fill(0, count($roles), '?'));
        $s = db()->prepare("SELECT user_id FROM users WHERE status = 'approved' AND role IN ($in)");
        $s->execute(array_values($roles));
        foreach ($s->fetchAll() as $row) {
            if (push_notification((int)$row['user_id'], $type, $title, $message, $linkTo)) $sent++;
        }
    } catch (Throwable $e) {
        error_log('DormFlow notify_roles failed: ' . $e->getMessage());
    }
    return $sent;
}

/* ============================================================
 * payment_due_for() — The amount a tenant is expected to pay for each
 * payment type, so the payment form can pre-fill it.
 *   rent    : oldest unpaid bill (falls back to the monthly rate)
 *   deposit : required deposit minus deposits already paid/pending
 *   advance : one month's rate (editable)
 *   other   : no preset amount
 * Each entry: amount (float|null), locked (bool), note, bill_id
 * ============================================================ */
function payment_due_for($tenantId): array {
    $tenantId = (int)$tenantId;
    $none = ['amount' => null, 'locked' => false, 'note' => '', 'bill_id' => null];

    $s = db()->prepare(
        'SELECT room_id, selected_bed, monthly_rate, deposit_amount
         FROM applications WHERE student_id = ? AND status = "APPROVED"
         ORDER BY application_id DESC LIMIT 1'
    );
    $s->execute([$tenantId]);
    $app = $s->fetch();
    if (!$app) {
        return ['has_room' => false, 'rent' => $none, 'deposit' => $none, 'advance' => $none, 'other' => $none];
    }

    $rate = (float)$app['monthly_rate'];

    // ---- rent ----
    $rent = $none;
    $s = db()->prepare(
        'SELECT bill_id, total_amount, billing_period FROM bills
         WHERE tenant_id = ? AND status != "PAID" ORDER BY due_date ASC, bill_id ASC LIMIT 1'
    );
    $s->execute([$tenantId]);
    $bill = $s->fetch();
    // A partly paid bill asks only for what is still owed.
    if ($bill) $bill['total_amount'] = bill_remaining(db(), $bill);
    if ($bill) {
        $s = db()->prepare('SELECT 1 FROM payments WHERE bill_id = ? AND status = "PENDING" LIMIT 1');
        $s->execute([$bill['bill_id']]);
        if ($s->fetch()) {
            $rent['bill_id'] = $bill['bill_id'];
            $rent['note'] = 'A payment for this bill is already waiting for approval.';
        } else {
            $rent = [
                'amount'  => round((float)$bill['total_amount'], 2),
                'locked'  => true,
                'note'    => 'Amount of your oldest unpaid bill (' . $bill['billing_period'] . ').',
                'bill_id' => $bill['bill_id'],
            ];
        }
    } elseif ($rate > 0) {
        $rent = [
            'amount' => round($rate, 2), 'locked' => true,
            'note' => 'No bill generated yet — using the monthly rate.', 'bill_id' => null,
        ];
    }

    // ---- deposit ----
    $required = (float)$app['deposit_amount'];
    if ($required <= 0) $required = $rate * 2;
    $s = db()->prepare(
        'SELECT COALESCE(SUM(amount), 0) AS paid FROM payments
         WHERE tenant_id = ? AND payment_type = "deposit" AND status IN ("PAID", "PENDING")'
    );
    $s->execute([$tenantId]);
    $paid = (float)$s->fetch()['paid'];
    $left = round(max(0, $required - $paid), 2);
    $deposit = $left > 0
        ? ['amount' => $left, 'locked' => true, 'bill_id' => null,
           'note' => 'Remaining security deposit (required ' . number_format($required, 2) . ').']
        : ['amount' => 0.0, 'locked' => false, 'bill_id' => null,
           'note' => 'Security deposit is already fully paid.'];

    // ---- advance ----
    $advance = $rate > 0
        ? ['amount' => round($rate, 2), 'locked' => false, 'bill_id' => null,
           'note' => 'One month of rent — you can change the amount.']
        : $none;

    return [
        'has_room' => true, 'room_id' => $app['room_id'], 'bed' => $app['selected_bed'],
        'rent' => $rent, 'deposit' => $deposit, 'advance' => $advance, 'other' => $none,
    ];
}

/* ============================================================
 * validate_bed_capacity() — Checks if bed count is valid
 * ============================================================ */
function validate_bed_capacity($capacity) {
    if ($capacity < MIN_BEDS_PER_ROOM) return 'Minimum ' . MIN_BEDS_PER_ROOM . ' bed per room';
    if ($capacity > MAX_BEDS_PER_ROOM) return 'Maximum ' . MAX_BEDS_PER_ROOM . ' beds per room';
    return null;
}

/* ============================================================
 * validate_price() — Checks if a price is within valid range
 * ============================================================ */
function validate_price($price) {
    if ($price < 0) return 'Price cannot be negative';
    if ($price > MAX_ROOM_PRICE) return 'Price too high (max ₱' . number_format(MAX_ROOM_PRICE, 2) . ')';
    return null;
}

/* ============================================================
 * validate_payment_amount() — Checks if payment amount is valid
 * ============================================================ */
function validate_payment_amount($amount) {
    if ($amount <= 0) return 'Amount must be greater than 0';
    if ($amount > MAX_PAYMENT_AMOUNT) return 'Amount exceeds maximum allowed';
    return null;
}

/* ============================================================
 * SECURITY HELPERS
 * ============================================================ */

/**
 * csrf_token() — Generates (or returns) a CSRF token for session
 */
function csrf_token() {
    if (session_status() === PHP_SESSION_NONE) session_start();
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * csrf_verify() — Validates a CSRF token against session
 */
function csrf_verify($token) {
    if (session_status() === PHP_SESSION_NONE) session_start();
    return !empty($_SESSION['csrf_token'])
        && is_string($token)
        && hash_equals($_SESSION['csrf_token'], $token);
}

/**
 * csrf_enforce() — Every state-changing (POST) request from a signed-in session must carry the
 * session's CSRF token in the X-CSRF-Token header (or a csrf_token field). Login, the forgot-password
 * steps and logout have no session token to send, so they are exempt.
 */
function csrf_enforce(string $action): void {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') return;
    if (in_array($action, ['auth_login', 'auth_forgot_request', 'auth_forgot_verify', 'auth_forgot_reset', 'auth_logout'], true)) return;
    if (me_id() === null) return;   // anonymous: the endpoint itself answers 401
    $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? p('csrf_token', '');
    if (!csrf_verify($sent)) {
        fail('Invalid security token. Refresh the page and try again.', 403);
    }
}

/**
 * rate_limit() — Simple file-based rate limiter per key
 */
function rate_limit($key, $max = 10, $window = 60) {
    $file  = sys_get_temp_dir() . '/dormflow_rl_' . md5($key);
    $now   = time();
    $data  = ['count' => 0, 'start' => $now];

    if (file_exists($file)) {
        $raw = @file_get_contents($file);
        if ($raw !== false) {
            $parsed = json_decode($raw, true);
            if (is_array($parsed) && isset($parsed['count'], $parsed['start'])) {
                $data = $parsed;
                if ($now - $data['start'] > $window) {
                    $data = ['count' => 0, 'start' => $now];
                }
            }
        }
    }

    $data['count']++;
    @file_put_contents($file, json_encode($data), LOCK_EX);

    return $data['count'] <= $max;
}

/**
 * get_client_ip() — Best-effort client IP detection
 */
function get_client_ip() {
    foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR'] as $key) {
        if (!empty($_SERVER[$key])) {
            $ip = explode(',', $_SERVER[$key])[0];
            return trim($ip);
        }
    }
    return 'unknown';
}


/* ============================================================
 * Forgot-password helpers
 * ============================================================ */

/**
 * is_local_request() — True only when the TCP peer is this machine.
 * Uses REMOTE_ADDR on purpose (X-Forwarded-For can be spoofed).
 */
function is_local_request(): bool {
    return in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
}

/**
 * find_user_by_login_id() — Look up a user by System ID only (prepared statement).
 * Numeric-only IDs (1, 2, 3) are not accepted any more; a malformed ID simply finds nobody.
 */
function find_user_by_login_id($loginId) {
    $loginId = normalize_system_id($loginId);
    if (!is_valid_system_id($loginId)) return null;
    $s = db()->prepare('SELECT * FROM users WHERE user_code = ? LIMIT 1');
    $s->execute([$loginId]);
    return $s->fetch() ?: null;
}

/**
 * PIN "outbox" — the localhost delivery channel.
 * The PIN is NOT stored in the database in readable form (only a bcrypt hash is).
 * The readable PIN is written to a temp file that only php/pin_inbox.php
 * (localhost-only) can display, like a local mailbox.
 */
function pin_outbox_path(): string {
    return sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dormflow_pin_outbox.json';
}

function pin_outbox_read(): array {
    $raw = @file_get_contents(pin_outbox_path());
    $list = $raw ? json_decode($raw, true) : [];
    if (!is_array($list)) return [];
    $now = time();
    return array_values(array_filter($list, fn($e) => is_array($e) && ($e['expires_ts'] ?? 0) > $now));
}

function pin_outbox_write(array $list): void {
    @file_put_contents(pin_outbox_path(), json_encode(array_values($list)), LOCK_EX);
}

function pin_outbox_add(array $entry): void {
    $list = pin_outbox_read();
    $list[] = $entry;
    pin_outbox_write($list);
}

function pin_outbox_remove_user($userCode): void {
    $list = array_filter(pin_outbox_read(), fn($e) => ($e['user_code'] ?? '') !== $userCode);
    pin_outbox_write($list);
}

/**
 * attach_taken_beds — adds `taken_beds` (e.g. ["Bed 1","Bed 3"]) to every room: the beds held by a PENDING or
 * APPROVED application. Names of other tenants are NOT included, so every role (tenants too) can see which
 * beds are taken without seeing who holds them.
 */
function attach_taken_beds(array $rooms): array {
    $map = [];
    foreach (db()->query("SELECT room_id, selected_bed FROM applications WHERE status IN ('PENDING','APPROVED') AND selected_bed IS NOT NULL")->fetchAll() as $r) {
        $map[(string)$r['room_id']][] = (string)$r['selected_bed'];
    }
    foreach ($rooms as &$rm) { $rm['taken_beds'] = $map[(string)$rm['id']] ?? []; }
    unset($rm);
    return $rooms;
}
