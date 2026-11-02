<?php
/**
 * ============================================================
 * DormFlow — API Router
 * ------------------------------------------------------------
 * Endpoints via: GET/POST /php/index.php?action=xxx
 *
 * Security:
 *   1. CORS headers
 *   2. Rate limiting (IP-based for login / password reset)
 *   3. Auth guards (require_user / require_role)
 *   4. Per-user failed login tracking
 * ============================================================
 */

ini_set('display_errors', 0);
error_reporting(E_ALL);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
// DormFlow is served same-origin; do not enable wildcard credentialed CORS.

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// Fail with readable JSON (not a blank PHP fatal error) when a required file is missing from php/.
$missing = [];
foreach (['config.php', 'session.php', 'db.php', 'migrations.php', 'enhancements.php', 'accounts.php', 'ledger.php', 'moveout.php', 'reports.php', 'reports_financial.php', 'xlsx_writer.php'] as $f) {
    if (!is_file(__DIR__ . '/' . $f)) $missing[] = $f;
}
if ($missing) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => 'Missing file(s) in php/: ' . implode(', ', $missing)]);
    exit;
}

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/migrations.php';

run_migrations();
// Self-heal: the repairman specialty column must exist before any query below uses it.
_safe_add_column('users', 'specialty', 'VARCHAR(20) DEFAULT NULL');

$action = $_GET['action'] ?? '';

// CSRF: every state-changing request from a signed-in session must carry that session's token.
csrf_enforce($action);

// Administrator account management (create / list / approve-now / reset password). Handles its own actions.
require_once __DIR__ . '/accounts.php';
acct_dispatch($action);

// Approval history, tenant notes, inspections and maintenance workflow.
// Handles its own actions (and exits); unknown actions fall through to the switch below.
require_once __DIR__ . '/enhancements.php';
enh_dispatch($action);

// Expenses, refunds and deposit deductions (handles its own actions and exits).
require_once __DIR__ . '/ledger.php';
ledger_dispatch($action);

// Move-out requests, deposit settlement and refunds (also answers the old 'apps_vacate' action).
require_once __DIR__ . '/moveout.php';
mo_dispatch($action);

// Reports Panel (read-only; handles its own actions and exits).
require_once __DIR__ . '/reports.php';
rep_dispatch($action);

try {
    switch ($action) {

    /* ============================================================
     * HEALTH CHECK
     * ============================================================ */
    case 'ping':
        try {
            db()->query('SELECT 1');
            ok([
                'pong'    => date('Y-m-d H:i:s'),
                'db'      => DB_NAME,
                'version' => SCHEMA_VERSION
            ]);
        } catch (Exception $e) {
            fail('DB error', 500);
        }
        break;

    /* ============================================================
     * CSRF TOKEN (available for future use)
     * ============================================================ */
    /* Presence heartbeat: require_user() refreshes last_seen / is_online. */
    case 'presence': {
        $me = require_user();
        ok(['online' => true]);
        break;
    }

    case 'csrf_token':
        ok(['token' => csrf_token()]);
        break;

    /* ============================================================
     * AUTH: RESTORE CURRENT SESSION
     * ============================================================ */
    case 'auth_me': {
        $u = require_user();
        ok([
            'user' => [
                'id' => (int)$u['user_id'],
                'code' => $u['user_code'],
                'name' => $u['full_name'],
                'role' => $u['role'],
                'status' => $u['status'],
                'avatar' => $u['avatar'] ?? null,
                'emergency' => $u['emergency_contact'] ?? null,
                'specialty' => $u['specialty'] ?? null,
                'must_change_password' => (int)($u['must_change_password'] ?? 0) === 1
            ],
            'csrf_token' => csrf_token()
        ]);
        break;
    }

    /* ============================================================
     * AUTH: REGISTER — REMOVED
     * ------------------------------------------------------------
     * There is no public registration. Accounts are created only by an
     * authorized administrator (action accounts_create in accounts.php).
     * This stub exists so an old page gets a clear answer; it never writes.
     * ============================================================ */
    case 'auth_register':
        fail('Public registration is disabled. Ask an authorized administrator to create your account.', 410);
        break;

    /* ============================================================
     * AUTH: LOGIN (one shared form: System ID + password)
     * ------------------------------------------------------------
     * • The role is NEVER read from the request; it comes from the database row.
     * • Wrong ID, wrong password, malformed ID and locked account all give the
     *   same generic reply, so IDs cannot be discovered (status messages are
     *   shown only after the correct password was proven).
     * • IP rate limit + per-account failed-attempt tracking and lockout.
     * ============================================================ */
    case 'auth_login': {
        $ip = get_client_ip();
        if (!rate_limit("login:$ip", RATE_LIMIT_LOGIN_MAX, RATE_LIMIT_LOGIN_WINDOW)) {
            fail('Too many requests. Please wait a minute.', 429);
        }

        auto_void_expired();

        $generic = 'Incorrect System ID or password';
        $loginId  = normalize_system_id(p('id', ''));
        $password = p('password', '');

        if ($loginId === '' || !is_string($password) || $password === '') fail('System ID and password required');
        if (strlen($password) > MAX_PASSWORD_LENGTH) fail($generic, 401);

        // Format check first: numeric-only IDs (1, 2, 3) and anything else malformed are refused.
        // A dummy hash comparison keeps the response time similar to a real attempt.
        $dummyHash = '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi'; // a valid bcrypt hash nobody can match
        if (!is_valid_system_id($loginId)) {
            password_verify($password, $dummyHash);
            fail($generic, 401);
        }

        $s = db()->prepare('SELECT * FROM users WHERE user_code = ? LIMIT 1');
        $s->execute([$loginId]);
        $u = $s->fetch();

        if (!$u) {
            password_verify($password, $dummyHash);
            fail($generic, 401);
        }

        $locked = !empty($u['disabled_until']) && strtotime($u['disabled_until']) > time();

        // Verify the password with password_verify(). A locked account is refused even with the right password.
        $passwordOk = verify_password($password, $u['password']);

        if (!$passwordOk || $locked) {
            if ($locked) {
                // Already locked: do not count further guesses, and do not confirm that the ID exists.
                if ($passwordOk) {
                    $hours = max(1, (int)ceil((strtotime($u['disabled_until']) - time()) / 3600));
                    fail('Account temporarily disabled due to too many failed login attempts. '
                        . "Try again in ~{$hours} hour(s), or contact an administrator to unlock.", 403);
                }
                fail($generic, 401);
            }

            $newCount = (int)$u['failed_login_count'] + 1;

            try {
                db()->prepare('INSERT INTO login_attempts (user_id, ip_address, success) VALUES (?, ?, 0)')
                    ->execute([$u['user_code'], $ip]);
            } catch (Exception $e) {}

            // DISABLE THRESHOLD
            if ($newCount >= LOGIN_DISABLE_AT) {
                $disableUntil = date('Y-m-d H:i:s', strtotime('+' . LOGIN_DISABLE_HOURS . ' hours'));

                db()->prepare('UPDATE users SET failed_login_count = ?, disabled_until = ? WHERE user_id = ?')
                    ->execute([$newCount, $disableUntil, $u['user_id']]);

                push_notification(
                    $u['user_id'], 'system', 'Account Temporarily Disabled',
                    "Your account has been disabled for " . LOGIN_DISABLE_HOURS
                    . " hours due to " . $newCount . " failed login attempts. Contact an admin to unlock.",
                    'dashboard'
                );

                try {
                    $admins = db()->query(
                        'SELECT user_id FROM users
                         WHERE status = "approved"
                           AND role IN ("superadmin", "system_admin", "dorm_admin")'
                    );
                    foreach ($admins->fetchAll() as $a) {
                        push_notification(
                            $a['user_id'], 'system', '⚠ Account Disabled',
                            "User {$u['full_name']} ({$u['user_code']}) has been auto-disabled after "
                            . $newCount . " failed login attempts.",
                            'approvals'
                        );
                    }
                } catch (Exception $e) {}

                log_audit($u['user_id'], 'LOGIN_FAIL', "Account disabled after $newCount failed attempts");
                fail($generic, 401);
            }

            // NOTIFY THRESHOLD
            if ($newCount >= LOGIN_NOTIFY_AT) {
                db()->prepare('UPDATE users SET failed_login_count = ? WHERE user_id = ?')
                    ->execute([$newCount, $u['user_id']]);

                push_notification(
                    $u['user_id'], 'system', 'Multiple Failed Login Attempts',
                    "Someone tried to sign in to your account $newCount times. "
                    . "If this wasn't you, contact an administrator immediately.",
                    'dashboard'
                );

                try {
                    $admins = db()->query(
                        'SELECT user_id FROM users
                         WHERE status = "approved"
                           AND role IN ("superadmin", "system_admin", "dorm_admin")'
                    );
                    foreach ($admins->fetchAll() as $a) {
                        push_notification(
                            $a['user_id'], 'system', 'Suspicious Login Activity',
                            "User {$u['full_name']} ({$u['user_code']}) has $newCount failed login attempts.",
                            'approvals'
                        );
                    }
                } catch (Exception $e) {}

                log_audit($u['user_id'], 'LOGIN_FAIL', "$newCount failed attempts (notify threshold)");
                fail($generic, 401);
            }

            // Normal fail
            db()->prepare('UPDATE users SET failed_login_count = ? WHERE user_id = ?')
                ->execute([$newCount, $u['user_id']]);

            fail($generic, 401);
        }

        // ============================================================
        // PASSWORD PROVEN — only now are account-status messages shown
        // ============================================================
        if ($u['status'] === 'expired') {
            fail('Your account request expired without a decision. Ask an authorized administrator to reopen it.', 403);
        }
        if ($u['status'] === 'rejected') {
            $msg = 'Your account request was rejected. Please contact an authorized administrator.';
            try {
                $rs = db()->prepare('SELECT decision_reason FROM approval_requests
                                     WHERE request_type = "account" AND subject_id = ? AND status = "rejected"
                                     ORDER BY request_id DESC LIMIT 1');
                $rs->execute([(int)$u['user_id']]);
                $why = trim((string)($rs->fetchColumn() ?: ''));
                if ($why !== '') $msg .= ' Reason: ' . $why;
            } catch (Throwable $e) { /* reason is optional */ }
            fail($msg, 403);
        }
        if ($u['status'] === 'suspended') {
            $why = trim((string)($u['suspended_reason'] ?? ''));
            fail('Your account has been suspended.' . ($why !== '' ? ' Reason: ' . $why : '')
                . ' Please contact a Super Admin.', 403);
        }
        if ($u['status'] === 'voided') {
            fail('This account is no longer active. Please contact an administrator.', 403);
        }

        if ($u['status'] === 'pending_approval') {
            http_response_code(403);
            echo json_encode([
                'success'        => false,
                'error'          => 'Account pending approval',
                'status'         => 'pending_approval',
                'expires_at'     => $u['expires_at'],
                'approver_role'  => approver_of($u['role']),
                'approver_label' => approver_label($u['role'])
            ]);
            exit;
        }
        if ($u['status'] !== 'approved') {
            fail('This account cannot sign in right now. Please contact an administrator.', 403);
        }

        // ============================================================
        // SUCCESS — reset counters, rehash if needed, start a fresh session
        // ============================================================
        try {
            db()->prepare('UPDATE users SET failed_login_count = 0, disabled_until = NULL WHERE user_id = ?')
                ->execute([$u['user_id']]);
            db()->prepare('INSERT INTO login_attempts (user_id, ip_address, success) VALUES (?, ?, 1)')
                ->execute([$u['user_code'], $ip]);
        } catch (Exception $e) {}

        // Rehash a verified password when PHP's configured hash settings change.
        if (password_needs_rehash($u['password'], PASSWORD_DEFAULT)) {
            db()->prepare('UPDATE users SET password = ? WHERE user_id = ?')
                ->execute([password_hash($password, PASSWORD_DEFAULT), $u['user_id']]);
        }

        // Rotate the session ID to mitigate fixation. The role is taken from the database row only.
        if (!session_regenerate_id(true)) {
            fail('Unable to establish a secure session. Please try again.', 500);
        }
        $_SESSION['user_id'] = (int)$u['user_id'];
        $_SESSION['authenticated_at'] = time();
        $_SESSION['last_activity'] = time();
        // Never carry an anonymous/pre-login CSRF token into the authenticated session.
        unset($_SESSION['csrf_token']);

        db()->prepare('UPDATE users SET last_seen = NOW(), is_online = 1 WHERE user_id = ?')
            ->execute([$u['user_id']]);

        log_audit($u['user_id'], 'LOGIN', 'Logged in');

        ok([
            'user' => [
                'id' => (int)$u['user_id'], 'code' => $u['user_code'], 'name' => $u['full_name'],
                'role' => $u['role'], 'status' => $u['status'],
                'avatar' => $u['avatar'], 'emergency' => $u['emergency_contact'],
                'specialty' => $u['specialty'] ?? null,
                'must_change_password' => (int)($u['must_change_password'] ?? 0) === 1
            ],
            // Per-tab session token (kept in sessionStorage by the browser, sent as a header).
            'session_token' => session_id(),
            // Session-bound CSRF token the page sends back on every state-changing request.
            'csrf_token' => csrf_token()
        ]);
        break;
    }

    /* ============================================================
     * AUTH: CHANGE OWN PASSWORD (also the forced first-login change)
     * ============================================================ */
    case 'auth_change_password': {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') { header('Allow: POST'); fail('Method not allowed.', 405); }
        $me = require_user();
        $current = (string)p('current_password', '');
        $new     = (string)p('new_password', '');

        if (!rate_limit('chgpw:' . (int)$me['user_id'], 10, 300)) fail('Too many attempts. Please wait a few minutes.', 429);
        if (!verify_password($current, $me['password'])) fail('Your current password is incorrect.', 403);
        if ($err = validate_password_policy($new)) fail($err);
        if (hash_equals($current, $new)) fail('The new password must be different from the current one.');

        $forced = (int)($me['must_change_password'] ?? 0) === 1;
        $agreed = in_array(strtolower((string)p('accept_rules', '')), ['1', 'true', 'yes', 'on'], true);
        // A first sign-in also records that the person agreed to the dorm rules.
        if ($forced && !$agreed) fail('You must read and agree to the dorm rules to continue.', 422);

        db()->prepare('UPDATE users SET password = ?, must_change_password = 0, password_changed_at = NOW(),
                              failed_login_count = 0, disabled_until = NULL WHERE user_id = ?')
            ->execute([hash_password($new), (int)$me['user_id']]);
        if ($forced) {
            db()->prepare('UPDATE users SET rules_accepted_at = NOW(), rules_version = ? WHERE user_id = ?')
                ->execute([(int)RULES_VERSION, (int)$me['user_id']]);
        }

        log_audit($me['user_id'], 'PASSWORD_CHANGE', $forced ? 'Set a new password at first sign-in (agreed to dorm rules v' . (int)RULES_VERSION . ')' : 'Changed own password');
        ok(['message' => 'Password updated.']);
        break;
    }

    /* ============================================================
     * AUTH: FORGOT PASSWORD — STEP 1 (issue a PIN)
     * The PIN is delivered through the localhost-only PIN inbox
     * (php/pin_inbox.php). The reply is always the same whether or not
     * the ID exists, so IDs cannot be discovered through this form.
     * ============================================================ */
    case 'auth_forgot_request': {
        $ip = get_client_ip();
        if (!rate_limit("forgot:$ip", RATE_LIMIT_RESET_MAX, RATE_LIMIT_RESET_WINDOW)) {
            fail('Too many reset requests. Please wait a few minutes.', 429);
        }

        $loginId = normalize_system_id(p('id', ''));
        if ($loginId === '') fail('Please enter your System ID');
        if (!is_valid_system_id($loginId)) fail('Enter your System ID in the form TENT-00001.');

        $generic = [
            'message'     => 'If that System ID exists, a PIN has been issued.',
            'ttl_minutes' => RESET_PIN_TTL_MINUTES,
            'pin_length'  => RESET_PIN_LENGTH
        ];

        $u = find_user_by_login_id($loginId);
        if (!$u || $u['status'] !== 'approved') ok($generic);
        if (!rate_limit('forgot_user:' . $u['user_id'], 3, 300)) ok($generic);

        // Retire any older PIN for this account.
        db()->prepare('UPDATE password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL')
            ->execute([$u['user_id']]);
        pin_outbox_remove_user($u['user_code']);

        $pin = str_pad((string)random_int(0, (10 ** RESET_PIN_LENGTH) - 1), RESET_PIN_LENGTH, '0', STR_PAD_LEFT);

        db()->prepare(
            'INSERT INTO password_resets (user_id, pin_hash, expires_at)
             VALUES (?, ?, DATE_ADD(NOW(), INTERVAL ' . (int)RESET_PIN_TTL_MINUTES . ' MINUTE))'
        )->execute([$u['user_id'], password_hash($pin, PASSWORD_DEFAULT)]);

        pin_outbox_add([
            'user_code'  => $u['user_code'],
            'full_name'  => $u['full_name'],
            'role'       => $u['role'],
            'pin'        => $pin,
            'created_ts' => time(),
            'expires_ts' => time() + (RESET_PIN_TTL_MINUTES * 60)
        ]);

        log_audit($u['user_id'], 'PASSWORD_RESET_REQUEST', 'Reset PIN issued');
        ok($generic);
        break;
    }

    /* ============================================================
     * AUTH: FORGOT PASSWORD — STEP 2 (authenticate the PIN)
     * ============================================================ */
    case 'auth_forgot_verify': {
        $ip = get_client_ip();
        if (!rate_limit("forgot_verify:$ip", 20, 300)) {
            fail('Too many attempts. Please wait a few minutes.', 429);
        }

        $bad = 'Invalid or expired PIN. Request a new one.';
        $pin = preg_replace('/\D/', '', (string)p('pin', ''));
        $u   = find_user_by_login_id(p('id', ''));
        if (!$u || strlen($pin) !== RESET_PIN_LENGTH) fail($bad);

        $s = db()->prepare(
            'SELECT * FROM password_resets
             WHERE user_id = ? AND used_at IS NULL AND verified_at IS NULL AND expires_at > NOW()
             ORDER BY reset_id DESC LIMIT 1'
        );
        $s->execute([$u['user_id']]);
        $r = $s->fetch();
        if (!$r) fail($bad);

        if ((int)$r['attempts'] >= RESET_PIN_MAX_ATTEMPTS) {
            db()->prepare('UPDATE password_resets SET used_at = NOW() WHERE reset_id = ?')->execute([$r['reset_id']]);
            pin_outbox_remove_user($u['user_code']);
            fail('Too many wrong PIN attempts. Request a new PIN.', 429);
        }

        if (!password_verify($pin, $r['pin_hash'])) {
            $attempts = (int)$r['attempts'] + 1;
            db()->prepare('UPDATE password_resets SET attempts = ? WHERE reset_id = ?')->execute([$attempts, $r['reset_id']]);
            log_audit($u['user_id'], 'PASSWORD_RESET_FAIL', "Wrong PIN ($attempts)");
            if ($attempts >= RESET_PIN_MAX_ATTEMPTS) {
                db()->prepare('UPDATE password_resets SET used_at = NOW() WHERE reset_id = ?')->execute([$r['reset_id']]);
                pin_outbox_remove_user($u['user_code']);
                fail('Too many wrong PIN attempts. Request a new PIN.', 429);
            }
            fail('Incorrect PIN. ' . (RESET_PIN_MAX_ATTEMPTS - $attempts) . ' attempt(s) left.');
        }

        // PIN is correct: hand back a one-time token for step 3.
        $token = bin2hex(random_bytes(32));
        db()->prepare(
            'UPDATE password_resets
             SET token_hash = ?, verified_at = NOW(),
                 expires_at = DATE_ADD(NOW(), INTERVAL ' . (int)RESET_VERIFIED_TTL_MINUTES . ' MINUTE)
             WHERE reset_id = ?'
        )->execute([hash('sha256', $token), $r['reset_id']]);
        pin_outbox_remove_user($u['user_code']);

        log_audit($u['user_id'], 'PASSWORD_RESET_VERIFIED', 'Reset PIN verified');
        ok(['reset_token' => $token, 'ttl_minutes' => RESET_VERIFIED_TTL_MINUTES]);
        break;
    }

    /* ============================================================
     * AUTH: FORGOT PASSWORD — STEP 3 (set the new password)
     * ============================================================ */
    case 'auth_forgot_reset': {
        $ip = get_client_ip();
        if (!rate_limit("forgot_reset:$ip", 20, 300)) {
            fail('Too many attempts. Please wait a few minutes.', 429);
        }

        $token    = (string)p('reset_token', '');
        $password = (string)p('password', '');
        $u        = find_user_by_login_id(p('id', ''));

        if (strlen($password) < MIN_PASSWORD_LENGTH) fail('Password must be at least ' . MIN_PASSWORD_LENGTH . ' characters');
        if (strlen($password) > MAX_PASSWORD_LENGTH) fail('Password too long');

        $expired = 'Reset session expired. Please start again.';
        if (!$u || $token === '') fail($expired);

        $s = db()->prepare(
            'SELECT * FROM password_resets
             WHERE user_id = ? AND used_at IS NULL AND verified_at IS NOT NULL AND expires_at > NOW()
             ORDER BY reset_id DESC LIMIT 1'
        );
        $s->execute([$u['user_id']]);
        $r = $s->fetch();
        if (!$r || !hash_equals((string)$r['token_hash'], hash('sha256', $token))) fail($expired);

        if (verify_password($password, $u['password'])) {
            fail('New password must be different from your current password.');
        }

        // Also clears a failed-login lockout: the owner just proved access with the PIN.
        db()->prepare('UPDATE users SET password = ?, failed_login_count = 0, disabled_until = NULL WHERE user_id = ?')
            ->execute([hash_password($password), $u['user_id']]);
        db()->prepare('UPDATE password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL')
            ->execute([$u['user_id']]);

        log_audit($u['user_id'], 'PASSWORD_RESET', 'Password changed via reset PIN');
        push_notification(
            $u['user_id'], 'system', 'Password Changed',
            'Your password was changed using a reset PIN. If this was not you, contact an administrator immediately.',
            'dashboard'
        );

        ok(['message' => 'Password updated. You can sign in now.']);
        break;
    }

    /* ============================================================
     * AUTH: LOGOUT
     * ============================================================ */
    case 'auth_logout': {
        // Never accept a user ID from request data during logout.
        $id = me_id();
        if ($id !== null) {
            try {
                db()->prepare('UPDATE users SET is_online = 0 WHERE user_id = ?')->execute([$id]);
            } catch (Throwable $e) {
                error_log('DormFlow logout presence update failed.');
            }
        }

        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $params['path'] ?: '/',
                'domain' => $params['domain'],
                'secure' => $params['secure'],
                'httponly' => $params['httponly'],
                'samesite' => $params['samesite'] ?? 'Lax',
            ]);
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }

        ok(['message' => 'Logged out successfully']);
        break;
    }

    /* ============================================================
     * AUTH: DELETE OWN ACCOUNT
     * ------------------------------------------------------------
     * Requires the current session and a CSRF token. Accounts with
     * billing/payment/approved-occupancy history are anonymized so
     * financial and occupancy records are not destroyed by FK cascades.
     * Accounts with no retained records are physically deleted.
     * ============================================================ */
    case 'delete_account': {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            header('Allow: POST');
            fail('Method not allowed.', 405);
        }

        $me = require_user();
        if (!csrf_verify(p('csrf_token'))) {
            fail('Invalid security token. Refresh the page and try again.', 403);
        }

        $uid = (int)$me['user_id'];
        $pdo = db();
        $pdo->beginTransaction();

        try {
            $lock = $pdo->prepare('SELECT user_id, user_code, role, status FROM users WHERE user_id = ? FOR UPDATE');
            $lock->execute([$uid]);
            $account = $lock->fetch();
            if (!$account || $account['status'] !== 'approved') {
                $pdo->rollBack();
                fail('Account not found or is not active.', 404);
            }

            // Never allow self-service deletion to remove the final approved superadmin.
            if ($account['role'] === 'superadmin') {
                $countStmt = $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'superadmin' AND status = 'approved'");
                if ((int)$countStmt->fetchColumn() <= 1) {
                    $pdo->rollBack();
                    fail('The last active Superadmin cannot delete this account. Assign another approved Superadmin first.', 409);
                }
            }

            // Preserve records required for occupancy and financial history.
            $historyStmt = $pdo->prepare(
                "SELECT
                    (SELECT COUNT(*) FROM applications WHERE student_id = ? AND status = 'APPROVED') AS approved_apps,
                    (SELECT COUNT(*) FROM bills WHERE tenant_id = ?) AS bills_count,
                    (SELECT COUNT(*) FROM payments WHERE tenant_id = ?) AS payments_count,
                    (SELECT COUNT(*) FROM payment_approvals WHERE approver_id = ?) AS approvals_count,
                    (SELECT COUNT(*) FROM tenant_notes WHERE tenant_id = ? OR author_id = ?) AS notes_count,
                    (SELECT COUNT(*) FROM tenant_note_revisions WHERE actor_id = ?) AS note_revisions_count,
                    (SELECT COUNT(*) FROM room_inspections WHERE inspector_id = ?) AS inspections_count"
            );
            $historyStmt->execute([$uid, $uid, $uid, $uid, $uid, $uid, $uid, $uid]);
            $history = $historyStmt->fetch();
            $retainHistory = ((int)$history['approved_apps'] > 0
                || (int)$history['bills_count'] > 0
                || (int)$history['payments_count'] > 0
                || (int)$history['approvals_count'] > 0
                // Records protected by ON DELETE RESTRICT foreign keys (see the ERD): keep them, anonymize the profile.
                || (int)$history['notes_count'] > 0
                || (int)$history['note_revisions_count'] > 0
                || (int)$history['inspections_count'] > 0);

            // Remove private conversations, in-app notifications, and account login-attempt records.
            $pdo->prepare('DELETE FROM support_messages WHERE sender_id = ? OR receiver_id = ?')->execute([$uid, $uid]);
            $pdo->prepare('DELETE FROM notifications WHERE user_id = ?')->execute([$uid]);
            $pdo->prepare('DELETE FROM login_attempts WHERE user_id = ? OR user_id = ?')
                ->execute([$account['user_code'], (string)$uid]);

            if ($retainHistory) {
                // Preserve approved occupancy and financial links while erasing profile identifiers.
                $replacementCode = 'DELETED-' . $uid;
                $randomPassword = password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT);
                $pdo->prepare(
                    "UPDATE users SET user_code = ?, full_name = ?, password = ?, status = 'voided',
                        avatar = NULL, emergency_contact = NULL, expires_at = NULL,
                        disabled_until = NULL, failed_login_count = 0, is_online = 0, last_seen = NOW()
                     WHERE user_id = ?"
                )->execute([$replacementCode, 'Deleted Account #' . $uid, $randomPassword, $uid]);

                // Pending/rejected applications are not needed once the user requests deletion;
                // approved applications remain as occupancy history under an anonymized identity.
                $pdo->prepare("DELETE FROM applications WHERE student_id = ? AND status <> 'APPROVED'")
                    ->execute([$uid]);
                // Reassign open maintenance work before the account becomes inactive.
                $pdo->prepare(
                    "UPDATE repairs SET assigned_to = NULL
                     WHERE assigned_to = ? AND status NOT IN ('RESOLVED', 'CANCELLED')"
                )->execute([$uid]);
                // Keep audit events for traceability, but redact their free-text details.
                $pdo->prepare("UPDATE audit_log SET details = 'Details redacted following account deletion request.' WHERE user_id = ?")
                    ->execute([$uid]);
                $pdo->prepare(
                    "INSERT INTO audit_log (user_id, action, details)
                     VALUES (?, 'ACCOUNT_DELETE', 'Profile anonymized; occupancy/financial records retained')"
                )->execute([$uid]);
                $mode = 'anonymized';
                $message = 'Your profile has been anonymized and your account disabled. Financial and approved occupancy records were retained for record integrity.';
            } else {
                // With no approved occupancy or financial history, the account and FK-cascaded
                // personal records may be physically removed.
                $pdo->prepare('DELETE FROM users WHERE user_id = ?')->execute([$uid]);
                $mode = 'deleted';
                $message = 'Your account and linked personal records have been deleted.';
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('DormFlow account deletion failed: ' . $e->getMessage());
            fail('Unable to delete the account safely. Please contact the system administrator.', 500);
        }

        // Destroy the server-side login session and expire its browser cookie.
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $params['path'] ?: '/',
                'domain' => $params['domain'],
                'secure' => $params['secure'],
                'httponly' => $params['httponly'],
                'samesite' => $params['samesite'] ?? 'Lax',
            ]);
        }
        if (session_status() === PHP_SESSION_ACTIVE) session_destroy();

        ok(['message' => $message, 'mode' => $mode]);
        break;
    }

    /* ============================================================
     * AUTH: PENDING
     * ============================================================ */
    case 'auth_pending': {
        auto_void_expired();
        $me = require_role(['dorm_admin', 'system_admin', 'superadmin']);

        $s = db()->query(
            'SELECT user_id, user_code, full_name, role, specialty, registered_at, expires_at
             FROM users WHERE status = "pending_approval"
             ORDER BY registered_at ASC'
        );
        $all = $s->fetchAll();

        $list = array_values(array_filter($all, function ($u) use ($me) {
            return can_approve($me['role'], $u['role']);
        }));

        // Backfill approval notifications for pending accounts that were registered
        // before notifications were added. Do not recreate a notification that already
        // exists, even if the approver has already marked it as read.
        foreach ($list as $pendingUser) {
            $noticeMessage = sprintf(
                'Pending account #%d (%s): %s — role %s is awaiting approval.',
                (int)$pendingUser['user_id'],
                $pendingUser['user_code'],
                $pendingUser['full_name'],
                $pendingUser['role']
            );
            $exists = db()->prepare(
                'SELECT notification_id FROM notifications
                 WHERE user_id = ? AND type = "approval"
                   AND title = "Account Approval Required" AND message = ?
                 LIMIT 1'
            );
            $exists->execute([(int)$me['user_id'], $noticeMessage]);
            if (!$exists->fetch()) {
                push_notification(
                    (int)$me['user_id'],
                    'approval',
                    'Account Approval Required',
                    $noticeMessage,
                    'approvals'
                );
            }
        }

        $list = array_map(function ($u) {
            return [
                'id' => (int)$u['user_id'], 'code' => $u['user_code'], 'name' => $u['full_name'],
                'role' => $u['role'], 'specialty' => $u['specialty'] ?? null,
                'registered_at' => $u['registered_at'], 'expires_at' => $u['expires_at']
            ];
        }, $list);

        ok([
            'pending' => $list,
            'debug'   => ['role' => $me['role'], 'pending_total' => count($all), 'visible' => count($list)]
        ]);
        break;
    }

    /* ============================================================
     * AUTH: APPROVE
     * ============================================================ */
    case 'auth_approve': {
        auto_void_expired();
        $me = require_role(['dorm_admin', 'system_admin', 'superadmin']);
        $id = (int)p('id');
        if (!$id) fail('Invalid user ID');

        $s = db()->prepare('SELECT * FROM users WHERE user_id = ? AND status = "pending_approval"');
        $s->execute([$id]);
        $u = $s->fetch();
        if (!$u) fail('User not found or already processed');
        if (!can_approve($me['role'], $u['role'])) fail('Not allowed to approve this role', 403);

        db()->prepare(
            'UPDATE users SET status = "approved", approved_at = NOW(), approved_by = ?, expires_at = NULL
             WHERE user_id = ?'
        )->execute([$me['user_id'], $id]);

        log_audit($me['user_id'], 'APPROVE', "Approved {$u['full_name']} ({$u['user_code']})");
        push_notification($id, 'approval', 'Account Approved',
            'Your account has been approved. You can now log in.', 'dashboard');

        ok(['message' => 'Account approved']);
        break;
    }

    /* ============================================================
     * AUTH: REJECT
     * ============================================================ */
    case 'auth_reject': {
        $me = require_role(['dorm_admin', 'system_admin', 'superadmin']);
        $id = (int)p('id');
        if (!$id) fail('Invalid user ID');

        $s = db()->prepare('SELECT * FROM users WHERE user_id = ?');
        $s->execute([$id]);
        $u = $s->fetch();
        if (!$u) fail('User not found');
        if (!can_approve($me['role'], $u['role'])) fail('Not allowed to reject this role', 403);

        db()->prepare('UPDATE users SET status = "voided", is_online = 0 WHERE user_id = ?')->execute([$id]);

        log_audit($me['user_id'], 'REJECT', "Rejected {$u['full_name']} ({$u['user_code']})");
        ok(['message' => 'Account rejected']);
        break;
    }

    /* ============================================================
     * AUTH: UNLOCK ACCOUNT (admin only)
     * ============================================================ */
    case 'auth_unlock_account': {
        $me = require_role(['superadmin', 'system_admin', 'dorm_admin']);
        $id = (int)p('id');
        if (!$id) fail('Invalid user ID');

        $s = db()->prepare(
            'SELECT user_id, user_code, full_name, role, disabled_until, failed_login_count
             FROM users WHERE user_id = ?'
        );
        $s->execute([$id]);
        $u = $s->fetch();
        if (!$u) fail('User not found');

        $matrix = [
            'superadmin'   => ['superadmin', 'system_admin', 'dorm_admin', 'tenant', 'repairman'],
            'system_admin' => ['dorm_admin', 'tenant', 'repairman'],
            'dorm_admin'   => ['tenant', 'repairman'],
        ];
        if (!in_array($u['role'], $matrix[$me['role']] ?? [], true)) {
            fail('Not allowed to unlock this user', 403);
        }

        db()->prepare('UPDATE users SET disabled_until = NULL, failed_login_count = 0 WHERE user_id = ?')
            ->execute([$id]);

        log_audit($me['user_id'], 'UNLOCK', "Unlocked {$u['full_name']} ({$u['user_code']})");

        push_notification(
            $id, 'system', 'Account Unlocked',
            "Your account has been unlocked by {$me['full_name']}. You can sign in again.",
            'dashboard'
        );

        ok(['message' => 'Account unlocked successfully']);
        break;
    }

    /* ============================================================
     * SUSPENSIONS (superadmin only)
     * ============================================================ */
    case 'user_suspend': {
        $me = require_role(['superadmin']);
        $id = (int)p('id');
        $reason = trim((string)p('reason', ''));
        if (!$id) fail('Invalid user ID');
        if ($id === (int)$me['user_id']) fail('You cannot suspend your own account.');
        $len = function_exists('mb_strlen') ? mb_strlen($reason) : strlen($reason);
        if ($len < SUSPEND_REASON_MIN) fail('Please state the reason for the suspension (at least ' . SUSPEND_REASON_MIN . ' characters).');
        if ($len > SUSPEND_REASON_MAX) fail('The reason is too long (max ' . SUSPEND_REASON_MAX . ' characters).');

        $s = db()->prepare('SELECT user_id, user_code, full_name, role, status FROM users WHERE user_id = ?');
        $s->execute([$id]);
        $u = $s->fetch();
        if (!$u) fail('User not found', 404);
        if (!in_array($u['role'], ['tenant', 'repairman', 'system_admin', 'dorm_admin'], true)) {
            fail('This account type cannot be suspended.', 403);
        }
        if ($u['status'] === 'suspended') fail('This account is already suspended.');
        if ($u['status'] !== 'approved') fail('Only approved accounts can be suspended.');

        db()->prepare("UPDATE users SET status = 'suspended', suspended_reason = ?, suspended_at = NOW(),
                              suspended_by = ?, is_online = 0 WHERE user_id = ?")
            ->execute([$reason, (int)$me['user_id'], $id]);

        log_audit($me['user_id'], 'SUSPEND', "Suspended {$u['full_name']} ({$u['user_code']}, {$u['role']}). Reason: $reason");
        ok(['message' => 'Account suspended']);
        break;
    }

    case 'user_warn': {
        $me = require_role(['superadmin']);
        $id = (int)p('id');
        $reason = trim((string)p('reason', ''));
        if (!$id) fail('Invalid user ID');
        if ($id === (int)$me['user_id']) fail('You cannot warn your own account.');
        $len = function_exists('mb_strlen') ? mb_strlen($reason) : strlen($reason);
        if ($len < WARNING_REASON_MIN) fail('Please state the reason for the warning (at least ' . WARNING_REASON_MIN . ' characters).');
        if ($len > WARNING_REASON_MAX) fail('The reason is too long (max ' . WARNING_REASON_MAX . ' characters).');

        $pdo = db();
        $pdo->beginTransaction();
        try {
            $s = $pdo->prepare('SELECT user_id, user_code, full_name, role, status FROM users WHERE user_id = ? FOR UPDATE');
            $s->execute([$id]);
            $u = $s->fetch();
            if (!$u) { $pdo->rollBack(); fail('User not found', 404); }
            if (!in_array($u['role'], ['tenant', 'repairman', 'system_admin', 'dorm_admin'], true)) {
                $pdo->rollBack(); fail('This account type cannot be warned.', 403);
            }
            if ($u['status'] !== 'approved') {
                $pdo->rollBack(); fail('Only approved accounts can be warned.');
            }

            $pdo->prepare('INSERT INTO user_warnings (user_id, issued_by, reason) VALUES (?, ?, ?)')
                ->execute([$id, (int)$me['user_id'], $reason]);

            $c = $pdo->prepare("SELECT COUNT(*) FROM user_warnings WHERE user_id = ? AND status = 'active'");
            $c->execute([$id]);
            $count = (int)$c->fetchColumn();
            $pdo->prepare('UPDATE users SET warning_count = ? WHERE user_id = ?')->execute([$count, $id]);

            $suspended = false;
            if ($count >= WARNING_LIMIT) {
                $why = 'Reached ' . WARNING_LIMIT . ' warnings (automatic suspension). Latest warning: ' . $reason;
                if (strlen($why) > SUSPEND_REASON_MAX) $why = substr($why, 0, SUSPEND_REASON_MAX - 3) . '...';
                $pdo->prepare("UPDATE users SET status = 'suspended', suspended_reason = ?, suspended_at = NOW(),
                                      suspended_by = ?, is_online = 0 WHERE user_id = ?")
                    ->execute([$why, (int)$me['user_id'], $id]);
                $suspended = true;
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }

        log_audit($me['user_id'], 'WARN', "Warning $count of " . WARNING_LIMIT . " to {$u['full_name']} ({$u['user_code']}, {$u['role']}). Reason: $reason");
        if ($suspended) {
            log_audit($me['user_id'], 'SUSPEND', "Auto-suspended {$u['full_name']} ({$u['user_code']}, {$u['role']}) after " . WARNING_LIMIT . ' warnings.');
            push_notification($id, 'system', 'Account Suspended',
                'You received warning ' . $count . ' of ' . WARNING_LIMIT . ' (' . $reason . ') and your account has been suspended.', 'dashboard');
        } else {
            $left = WARNING_LIMIT - $count;
            push_notification($id, 'system', 'Warning ' . $count . ' of ' . WARNING_LIMIT,
                $reason . ' — ' . $left . ' more warning' . ($left === 1 ? '' : 's') . ' and your account will be suspended.', 'profile');
        }
        ok([
            'message'   => $suspended ? 'Warning issued. The account reached ' . WARNING_LIMIT . ' warnings and was suspended.' : "Warning $count of " . WARNING_LIMIT . ' issued.',
            'count'     => $count,
            'limit'     => (int)WARNING_LIMIT,
            'suspended' => $suspended
        ]);
        break;
    }

    case 'warning_remove': {
        $me = require_role(['superadmin']);
        $wid = (int)p('warning_id');
        if (!$wid) fail('Invalid warning ID');
        $s = db()->prepare('SELECT w.warning_id, w.user_id, w.status, u.full_name, u.user_code
                            FROM user_warnings w JOIN users u ON u.user_id = w.user_id WHERE w.warning_id = ?');
        $s->execute([$wid]);
        $w = $s->fetch();
        if (!$w) fail('Warning not found', 404);
        if ($w['status'] !== 'active') fail('This warning is no longer active.');

        db()->prepare("UPDATE user_warnings SET status = 'removed', resolved_at = NOW(), resolved_by = ? WHERE warning_id = ?")
            ->execute([(int)$me['user_id'], $wid]);
        $c = db()->prepare("SELECT COUNT(*) FROM user_warnings WHERE user_id = ? AND status = 'active'");
        $c->execute([(int)$w['user_id']]);
        $count = (int)$c->fetchColumn();
        db()->prepare('UPDATE users SET warning_count = ? WHERE user_id = ?')->execute([$count, (int)$w['user_id']]);

        log_audit($me['user_id'], 'WARN_REMOVE', "Removed a warning from {$w['full_name']} ({$w['user_code']}). Now $count of " . WARNING_LIMIT . '.');
        ok(['message' => 'Warning removed', 'count' => $count, 'limit' => (int)WARNING_LIMIT]);
        break;
    }

    case 'user_reinstate': {
        $me = require_role(['superadmin']);
        $id = (int)p('id');
        if (!$id) fail('Invalid user ID');

        $s = db()->prepare('SELECT user_id, user_code, full_name, role, status FROM users WHERE user_id = ?');
        $s->execute([$id]);
        $u = $s->fetch();
        if (!$u) fail('User not found', 404);
        if ($u['status'] !== 'suspended') fail('This account is not suspended.');

        db()->prepare("UPDATE users SET status = 'approved', suspended_reason = NULL, suspended_at = NULL,
                              suspended_by = NULL, warning_count = 0 WHERE user_id = ?")->execute([$id]);
        // Fresh start: active warnings are kept in the history but no longer count.
        db()->prepare("UPDATE user_warnings SET status = 'cleared', resolved_at = NOW(), resolved_by = ?
                       WHERE user_id = ? AND status = 'active'")->execute([(int)$me['user_id'], $id]);

        log_audit($me['user_id'], 'REINSTATE', "Reinstated {$u['full_name']} ({$u['user_code']}, {$u['role']})");
        push_notification($id, 'system', 'Account Reinstated',
            "Your suspension was lifted by {$me['full_name']}. Welcome back.", 'dashboard');
        ok(['message' => 'Account reinstated']);
        break;
    }

    case 'suspended_list': {
        require_role(['superadmin']);
        $rows = db()->query(
            "SELECT u.user_id AS id, u.user_code AS code, u.full_name AS name, u.role, u.specialty,
                    u.suspended_reason AS reason, u.suspended_at, b.full_name AS suspended_by_name
             FROM users u LEFT JOIN users b ON b.user_id = u.suspended_by
             WHERE u.status = 'suspended' ORDER BY u.suspended_at DESC"
        )->fetchAll();
        foreach ($rows as &$r) $r['id'] = (int)$r['id'];
        ok(['suspended' => $rows]);
        break;
    }

    case 'suspend_search': {
        require_role(['superadmin']);
        $q = trim((string)p('q', ''));
        $csv = function ($k) {
            return array_values(array_filter(array_map('trim', explode(',', (string)p($k, ''))), function ($v) { return $v !== ''; }));
        };
        $allowed = ['tenant', 'repairman', 'system_admin', 'dorm_admin'];
        $roles = array_values(array_intersect($csv('role'), $allowed));
        $warns = array_values(array_unique(array_map('intval', array_filter($csv('warnings'), 'ctype_digit'))));
        // A search needs 2+ letters, or at least one filter to browse by.
        if (strlen($q) < 2 && !$roles && !$warns) ok(['users' => [], 'more' => false]);
        $useRoles = $roles ?: $allowed;
        $w = ["status = 'approved'", 'role IN (' . implode(',', array_fill(0, count($useRoles), '?')) . ')'];
        $a = $useRoles;
        if ($warns) { $w[] = 'warning_count IN (' . implode(',', array_fill(0, count($warns), '?')) . ')'; $a = array_merge($a, $warns); }
        if (strlen($q) >= 2) {
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $w[] = '(full_name LIKE ? OR user_code LIKE ?)';
            $a[] = $like; $a[] = $like;
        }
        $s = db()->prepare(
            'SELECT user_id AS id, user_code AS code, full_name AS name, role, specialty, warning_count
             FROM users WHERE ' . implode(' AND ', $w) . ' ORDER BY full_name LIMIT 31'
        );
        $s->execute($a);
        $rows = $s->fetchAll();
        $more = count($rows) > 30;
        if ($more) array_pop($rows);
        foreach ($rows as &$r) $r['id'] = (int)$r['id'];
        ok(['users' => $rows, 'more' => $more]);
        break;
    }

    /* ============================================================
     * AUTH: UPDATE PROFILE
     * ============================================================ */
    case 'auth_update_profile': {
        $me        = require_user();
        $name      = trim(p('name', ''));
        $emergency = p('emergency', '');
        $avatar    = p('avatar', null);

        $nameErr = validate_name($name);
        if ($nameErr) fail($nameErr);

        if ($avatar !== null) {
            db()->prepare('UPDATE users SET full_name = ?, emergency_contact = ?, avatar = ? WHERE user_id = ?')
                ->execute([$name, $emergency, $avatar, $me['user_id']]);
        } else {
            db()->prepare('UPDATE users SET full_name = ?, emergency_contact = ? WHERE user_id = ?')
                ->execute([$name, $emergency, $me['user_id']]);
        }

        if ($me['role'] === 'repairman' && p('specialty') !== null && p('specialty') !== '') {
            $sp = (string)p('specialty');
            if (!array_key_exists($sp, repairman_specialties())) fail('Invalid specialty');
            db()->prepare('UPDATE users SET specialty = ? WHERE user_id = ?')->execute([$sp, $me['user_id']]);
        }

        log_audit($me['user_id'], 'PROFILE_EDIT', 'Updated profile');
        ok(['message' => 'Profile saved']);
        break;
    }

    /* ============================================================
     * USER: PROFILE
     * ============================================================ */
    case 'user_profile': {
        $me = require_user();
        $id = (int)p('id');
        if (!$id) fail('User ID required');

        $isStaff = in_array($me['role'], ['superadmin', 'system_admin', 'dorm_admin', 'repairman'], true);
        if (!$isStaff && $id !== (int)$me['user_id']) fail('Forbidden', 403);

        $s = db()->prepare(
            'SELECT user_id, user_code, full_name, role, avatar, emergency_contact,
                    registered_at, is_online, last_seen, disabled_until, failed_login_count, specialty,
                    status, suspended_reason, suspended_at, warning_count, rules_accepted_at,
                    (SELECT full_name FROM users sb WHERE sb.user_id = users.suspended_by) AS suspended_by_name
             FROM users WHERE user_id = ?'
        );
        $s->execute([$id]);
        $u = $s->fetch();
        if (!$u) fail('User not found', 404);

        $u['user_id']   = (int)$u['user_id'];
        $u['is_online'] = (int)$u['is_online'];
        $u['warning_count'] = (int)$u['warning_count'];

        // Warning history (the person themselves and staff can see it).
        $ws = db()->prepare(
            'SELECT w.warning_id, w.reason, w.status, w.issued_at, i.full_name AS issued_by_name
             FROM user_warnings w LEFT JOIN users i ON i.user_id = w.issued_by
             WHERE w.user_id = ? ORDER BY w.warning_id DESC LIMIT 20'
        );
        $ws->execute([$id]);
        $warnings = $ws->fetchAll();
        foreach ($warnings as &$w) $w['warning_id'] = (int)$w['warning_id'];
        unset($w);

        $room = null;
        if ($u['role'] === 'tenant') {
            $s = db()->prepare(
                'SELECT a.room_id, a.selected_bed, a.monthly_rate, a.due_date, a.status
                 FROM applications a
                 WHERE a.student_id = ? AND a.status = "APPROVED" LIMIT 1'
            );
            $s->execute([$id]);
            $room = $s->fetch() ?: null;
        }

        $deposit = get_deposit_balance($id);

        $payments = [];
        if ($isStaff) {
            $s = db()->prepare(
                'SELECT payment_id AS id, amount, payment_type, status, paid_at AS created_at
                 FROM payments WHERE tenant_id = ? ORDER BY paid_at DESC LIMIT 5'
            );
            $s->execute([$id]);
            $payments = $s->fetchAll();
        }

        // Can the current user unlock this target?
        $matrix = [
            'superadmin'   => ['superadmin', 'system_admin', 'dorm_admin', 'tenant', 'repairman'],
            'system_admin' => ['dorm_admin', 'tenant', 'repairman'],
            'dorm_admin'   => ['tenant', 'repairman'],
        ];
        $canUnlock = in_array($u['role'], $matrix[$me['role']] ?? [], true);

        ok([
            'user'        => $u,
            'warnings'    => $warnings,
            'warning_limit' => (int)WARNING_LIMIT,
            'room'        => $room,
            'deposit'     => $deposit,
            'payments'    => $payments,
            'is_disabled' => !empty($u['disabled_until']) && strtotime($u['disabled_until']) > time(),
            'can_unlock'  => $canUnlock,
            'can_suspend' => ($me['role'] === 'superadmin'
                              && (int)$u['user_id'] !== (int)$me['user_id']
                              && in_array($u['role'], ['tenant', 'repairman', 'system_admin', 'dorm_admin'], true)),
            'can_set_specialty' => ($u['role'] === 'repairman' && in_array($me['role'], ['superadmin', 'system_admin', 'dorm_admin'], true))
        ]);
        break;
    }

    /* ============================================================
     * REPAIRMAN: SET SPECIALTY (admins)
     * ============================================================ */
    case 'repairman_set_specialty': {
        $me = require_role(['superadmin', 'system_admin', 'dorm_admin']);
        $id = (int)p('id');
        $sp = (string)p('specialty', '');
        if (!array_key_exists($sp, repairman_specialties())) fail('Invalid specialty');
        $s = db()->prepare('SELECT full_name, user_code FROM users WHERE user_id = ? AND role = "repairman"');
        $s->execute([$id]);
        $u = $s->fetch();
        if (!$u) fail('Repairman not found', 404);
        db()->prepare('UPDATE users SET specialty = ? WHERE user_id = ?')->execute([$sp, $id]);
        log_audit($me['user_id'], 'PROFILE_EDIT', "Set specialty of {$u['full_name']} ({$u['user_code']}) to $sp");
        ok(['message' => 'Specialty updated']);
        break;
    }

    /* ============================================================
     * ROOMS: LIST
     * ============================================================ */
    case 'rooms_list': {
        $s = db()->query(
            'SELECT room_id AS id, room_type AS type, room_class, capacity,
                    occupied_count AS occupied, monthly_price AS price,
                    deposit_amount AS deposit, image, layout, status, created_at, building
             FROM rooms ORDER BY room_id ASC'
        );
        ok(['rooms' => attach_taken_beds($s->fetchAll())]);
        break;
    }

    /* ============================================================
     * ROOMS: CREATE
     * ============================================================ */
    case 'create_room':
    case 'rooms_create': {
        // Only System Admins and Superadmins can create rooms.
        $me = require_role(['system_admin', 'superadmin']);

        $id        = trim(p('id', ''));
        $type      = trim(p('type', ''));
        $roomClass = '';
        $capacity  = (int)p('capacity', 1);
        $price     = (float)p('price', 0);
        $deposit   = (float)p('deposit', 0);
        $image     = p('image', '');
        $layout    = strtolower(trim(p('layout', 'standard')));
        $building  = trim((string)p('building', ''));
        if (mb_strlen($building) > 60) fail('Building name is too long (60 characters at most)');
        if (!isset(ROOM_LAYOUTS[$layout])) fail('Choose a valid class type: ' . implode(', ', array_keys(ROOM_LAYOUTS)) . '.');
        $roomClass = ROOM_LAYOUTS[$layout];   // the class type replaces the old free-text room class

        if (!$id || !$type) fail('Room ID and type are required');
        if (!preg_match('/^[0-9]{1,9}$/', $id)) fail('Room ID must be numbers only (no letters or symbols).');
        $bedErr = validate_bed_capacity($capacity); if ($bedErr) fail($bedErr);
        $priceErr = validate_price($price);        if ($priceErr) fail($priceErr);
        $depErr = validate_price($deposit);        if ($depErr) fail('Deposit: ' . $depErr);

        $s = db()->prepare('SELECT 1 FROM rooms WHERE room_id = ?');
        $s->execute([$id]);
        if ($s->fetch()) fail('Room ID already exists');

        db()->prepare(
            'INSERT INTO rooms (room_id, room_type, room_class, capacity, occupied_count,
                                monthly_price, deposit_amount, image, layout, status, building)
             VALUES (?, ?, ?, ?, 0, ?, ?, ?, ?, "available", ?)'
        )->execute([$id, $type, $roomClass, $capacity, $price, $deposit, $image, $layout, $building !== '' ? $building : null]);

        log_audit($me['user_id'], 'ROOM_ADD', "Added Room $id");
        ok(['message' => 'Room created']);
        break;
    }

    /* ============================================================
     * ROOMS: UPDATE
     * ============================================================ */
    case 'rooms_update': {
        $me = require_role(['system_admin', 'superadmin']);

        $id        = p('id');
        $newId     = trim(p('new_id', $id));
        $type      = trim(p('type', ''));
        $roomClass = '';
        $capacity  = (int)p('capacity', 1);
        $price     = (float)p('price', 0);
        $deposit   = (float)p('deposit', 0);
        $image     = p('image', '');
        $layout    = strtolower(trim(p('layout', 'standard')));
        $building  = trim((string)p('building', ''));
        if (mb_strlen($building) > 60) fail('Building name is too long (60 characters at most)');
        if (!isset(ROOM_LAYOUTS[$layout])) fail('Choose a valid class type: ' . implode(', ', array_keys(ROOM_LAYOUTS)) . '.');
        $roomClass = ROOM_LAYOUTS[$layout];   // the class type replaces the old free-text room class

        $s = db()->prepare('SELECT * FROM rooms WHERE room_id = ?');
        $s->execute([$id]);
        $r = $s->fetch();
        if (!$r) fail('Room not found', 404);

        if ($capacity < (int)$r['occupied_count']) fail('Capacity cannot be below current occupied count');

        $bedErr = validate_bed_capacity($capacity); if ($bedErr) fail($bedErr);

        if ($newId !== $id && !preg_match('/^[0-9]{1,9}$/', $newId)) fail('Room ID must be numbers only (no letters or symbols).');
        if ($newId !== $id) {
            $s = db()->prepare('SELECT 1 FROM rooms WHERE room_id = ?');
            $s->execute([$newId]);
            if ($s->fetch()) fail('New room ID already exists');
        }

        db()->prepare(
            'UPDATE rooms SET room_id=?, room_type=?, room_class=?, capacity=?,
                              monthly_price=?, deposit_amount=?, image=?, layout=?, building=?
             WHERE room_id=?'
        )->execute([$newId, $type, $roomClass, $capacity, $price, $deposit, $image, $layout, $building !== '' ? $building : null, $id]);

        log_audit($me['user_id'], 'ROOM_EDIT', "Edited Room $id");
        ok(['message' => 'Room updated']);
        break;
    }

    /* ============================================================
     * ROOMS: DELETE
     * ============================================================ */
    case 'rooms_delete': {
        $me = require_role(['system_admin', 'superadmin']);
        $id = p('id');

        $s = db()->prepare(
            'SELECT COUNT(*) c FROM applications
             WHERE room_id = ? AND status IN ("APPROVED", "PENDING")'
        );
        $s->execute([$id]);
        if ((int)$s->fetch()['c'] > 0) fail('Room has active applications');

        db()->prepare('DELETE FROM rooms WHERE room_id = ?')->execute([$id]);
        log_audit($me['user_id'], 'ROOM_DELETE', "Deleted Room $id");
        ok(['message' => 'Room deleted']);
        break;
    }

    /* ============================================================
     * ROOMS: TOGGLE MAINTENANCE
     * ============================================================ */
    case 'rooms_toggle_maintenance': {
        // Room status changes are room edits: only System Admin and Superadmin.
        $me = require_role(['system_admin', 'superadmin']);
        $id = trim((string)p('id', ''));
        if ($id === '') fail('Room ID is required', 400);

        // Lock the room row so two simultaneous clicks cannot both read the same status.
        $newStatus = df_tx(function (PDO $pdo) use ($id) {
            $s = $pdo->prepare('SELECT status FROM rooms WHERE room_id = ? FOR UPDATE');
            $s->execute([$id]);
            $r = $s->fetch();
            if (!$r) throw new DfFail('Room not found', 404);
            $new = $r['status'] === 'maintenance' ? 'available' : 'maintenance';
            $pdo->prepare('UPDATE rooms SET status = ? WHERE room_id = ?')->execute([$new, $id]);
            return $new;
        });
        log_audit((int)$me['user_id'], 'ROOM_STATUS_CHANGE', "Changed Room $id status to $newStatus");

        ok(['status' => $newStatus]);
        break;
    }

    /* ============================================================
     * APPLICATIONS: CREATE
     * ============================================================ */
    case 'apps_create': {
        $me         = require_role('tenant');
        $roomId     = trim((string)p('room_id', ''));
        $bed        = trim((string)p('selected_bed', ''));
        $targetDate = p('target_date');
        if ($roomId === '' || $bed === '') fail('Please choose a room and a bed.');

        try {
            df_tx(function (PDO $pdo) use ($me, $roomId, $bed, $targetDate) {
                // Lock order: tenant row, then room row. Concurrent requests for the same
                // tenant or room now wait here instead of both passing the checks below.
                $pdo->prepare('SELECT user_id FROM users WHERE user_id = ? FOR UPDATE')->execute([$me['user_id']]);
                $s = $pdo->prepare('SELECT * FROM rooms WHERE room_id = ? FOR UPDATE');
                $s->execute([$roomId]);
                $room = $s->fetch();
                if (!$room) throw new DfFail('Room not found');
                if ($room['status'] === 'maintenance') throw new DfFail('Room under maintenance');

                $s = $pdo->prepare('SELECT 1 FROM applications WHERE room_id = ? AND selected_bed = ? AND status IN ("PENDING", "APPROVED")');
                $s->execute([$roomId, $bed]);
                if ($s->fetch()) throw new DfFail('Bed already taken', 409);

                $s = $pdo->prepare('SELECT application_id, status FROM applications WHERE student_id = ? AND status IN ("PENDING", "APPROVED") LIMIT 1');
                $s->execute([$me['user_id']]);
                $existing = $s->fetch();
                if ($existing) {
                    if ($existing['status'] === 'APPROVED') throw new DfFail('You already have an active room assignment.', 409);
                    throw new DfFail('You already have a pending application. Please wait for admin approval.', 409);
                }

                $rate    = (float)$room['monthly_price'];
                $deposit = (float)($room['deposit_amount'] ?? 0);
                if ($deposit <= 0) $deposit = $rate * 2;

                $pdo->prepare(
                    'INSERT INTO applications (student_id, room_id, selected_bed, target_move_in_date, monthly_rate, deposit_amount, status)
                     VALUES (?, ?, ?, ?, ?, ?, "PENDING")'
                )->execute([$me['user_id'], $roomId, $bed, $targetDate, $rate, $deposit]);
            });
        } catch (PDOException $e) {
            // The unique keys uq_apps_active_bed / uq_apps_active_student are the last line of defence.
            if ($e->getCode() === '23000') fail('That bed was just taken, or you already have an active application.', 409);
            throw $e;
        }

        log_audit($me['user_id'], 'APPLY', "Applied for Room $roomId ($bed)");

        // Tell every Dorm Admin / Superadmin that an application is waiting.
        notify_roles(
            ['dorm_admin', 'superadmin'], 'approval', 'New Room Application',
            "{$me['full_name']} applied for Room $roomId ($bed). Waiting for your approval.",
            'apply'
        );

        ok(['message' => 'Application submitted']);
        break;
    }

    /* ============================================================
     * APPLICATIONS: CANCEL MINE
     * ============================================================ */
    case 'apps_cancel_mine': {
        $me = require_role('tenant');
        $s = db()->prepare(
            'UPDATE applications SET status = "REJECTED"
             WHERE student_id = ? AND status = "PENDING"'
        );
        $s->execute([$me['user_id']]);
        $count = $s->rowCount();
        log_audit($me['user_id'], 'APPLY', "Cancelled own pending application(s)");
        ok(['message' => "Cancelled $count pending application(s)"]);
        break;
    }

    /* ============================================================
     * APPLICATIONS: DELETE OWN PENDING APPLICATION
     * ============================================================ */
    case 'delete_application': {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            header('Allow: POST');
            fail('Method not allowed.', 405);
        }
        $me = require_role('tenant');
        if (!csrf_verify(p('csrf_token'))) {
            fail('Invalid security token. Refresh the page and try again.', 403);
        }
        $id = (int)p('id', 0);
        if ($id < 1) fail('Invalid application ID.', 400);

        $pdo = db();
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                'SELECT application_id, status FROM applications
                 WHERE application_id = ? AND student_id = ? FOR UPDATE'
            );
            $stmt->execute([$id, (int)$me['user_id']]);
            $application = $stmt->fetch();

            if (!$application) {
                $pdo->rollBack();
                fail('Application not found or it does not belong to your account.', 404);
            }
            if ($application['status'] !== 'PENDING') {
                $pdo->rollBack();
                fail('Only pending applications can be deleted.', 409);
            }

            $delete = $pdo->prepare(
                "DELETE FROM applications WHERE application_id = ? AND student_id = ? AND status = 'PENDING'"
            );
            $delete->execute([$id, (int)$me['user_id']]);
            if ($delete->rowCount() !== 1) {
                $pdo->rollBack();
                fail('The application was already processed. Refresh your application list.', 409);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('DormFlow application deletion failed: ' . $e->getMessage());
            fail('Unable to delete the application. Please try again.', 500);
        }

        log_audit($me['user_id'], 'DELETE_APPLICATION', "Deleted own pending application #$id");
        ok(['message' => 'Your pending room application has been deleted.']);
        break;
    }

    /* ============================================================
     * APPLICATIONS: TENANT LEAVES AN APPROVED ROOM (with reason)
     * ============================================================ */
    case 'apps_vacate': {
        // Leaving a room is no longer instant: moveout.php (mo_dispatch, above) files a move-out request that an
        // administrator must approve. It answers this action before the switch, so this is only a fail-safe.
        fail('Leaving a room now needs approval. Please refresh the page and send a move-out request.', 410);
        break;
    }

    /* ============================================================
     * APPLICATIONS: APPROVE
     * ============================================================ */
    case 'approve_application':
    case 'apps_approve': {
        $me       = require_role(['dorm_admin', 'superadmin']);
        $id       = (int)p('id');
        $dueDate  = p('due_date');
        $amount   = (float)p('amount');
        $depositRaw = p('deposit');

        $s = db()->prepare('SELECT room_id FROM applications WHERE application_id = ?');
        $s->execute([$id]);
        $peek = $s->fetch();
        if (!$peek) fail('Application not found');

        try {
        $a = df_tx(function (PDO $pdo) use ($id, $dueDate, $amount, $depositRaw, $peek) {
            // Lock order: room, then application. Serialises everyone assigning beds in this room.
            $s = $pdo->prepare('SELECT room_id, capacity, status, inspection_hold, hold_reason, deposit_amount FROM rooms WHERE room_id = ? FOR UPDATE');
            $s->execute([$peek['room_id']]);
            $room = $s->fetch();
            if (!$room) throw new DfFail('Room not found');

            $s = $pdo->prepare('SELECT * FROM applications WHERE application_id = ? FOR UPDATE');
            $s->execute([$id]);
            $a = $s->fetch();
            if (!$a) throw new DfFail('Application not found');
            if ($a['status'] !== 'PENDING') throw new DfFail('Application already processed');
            if ($a['room_id'] !== $room['room_id']) throw new DfFail('The application changed. Please reload and try again.', 409);

            // FAIL CLOSED: a critical inspection finding blocks occupancy. If this read fails the
            // exception aborts the approval; it is never skipped.
            if ((int)$room['inspection_hold'] === 1) {
                throw new DfFail('Room ' . $a['room_id'] . ' is on inspection hold and cannot be assigned: ' . ($room['hold_reason'] ?: 'critical issue pending review'), 409);
            }
            if ($room['status'] === 'maintenance') throw new DfFail('Room ' . $a['room_id'] . ' is under maintenance and cannot be assigned.', 409);

            $deposit = ($depositRaw === null || $depositRaw === '')
                ? (((float)$room['deposit_amount'] > 0) ? (float)$room['deposit_amount'] : $amount * 2)
                : (float)$depositRaw;

            $s = $pdo->prepare('SELECT 1 FROM applications WHERE room_id = ? AND selected_bed = ? AND status = "APPROVED" AND application_id != ?');
            $s->execute([$a['room_id'], $a['selected_bed'], $id]);
            if ($s->fetch()) throw new DfFail('Bed already taken', 409);

            $s = $pdo->prepare('SELECT COUNT(*) FROM applications WHERE room_id = ? AND status = "APPROVED"');
            $s->execute([$a['room_id']]);
            if ((int)$s->fetchColumn() >= (int)$room['capacity']) throw new DfFail('Room is already full.', 409);

            $pdo->prepare('UPDATE applications SET status = "APPROVED", due_date = ?, monthly_rate = ?, deposit_amount = ? WHERE application_id = ? AND status = "PENDING"')
                ->execute([$dueDate, $amount, $deposit, $id]);

            $s = $pdo->prepare('SELECT COUNT(*) FROM applications WHERE room_id = ? AND status = "APPROVED"');
            $s->execute([$a['room_id']]);
            $pdo->prepare('UPDATE rooms SET occupied_count = ? WHERE room_id = ?')->execute([(int)$s->fetchColumn(), $a['room_id']]);

            $a['deposit_final'] = $deposit;
            return $a;
        });
        } catch (PDOException $e) {
            // uq_apps_active_bed / uq_apps_active_student: that bed or tenant already has an active claim.
            if ($e->getCode() === '23000') fail('This bed or tenant already has an active application.', 409);
            throw $e;
        }
        $deposit = $a['deposit_final'];

        push_notification(
            $a['student_id'], 'approval', 'Application Approved!',
            "Your room application has been approved. Monthly rate: ₱" . number_format($amount, 2) . ". Due: $dueDate",
            'billing'
        );

        // Tell the tenant what to pay now (deposit + first month) so they are not left guessing.
        $dueTxt = $dueDate ? date('M j, Y', strtotime($dueDate)) : 'the due date';
        push_notification(
            $a['student_id'], 'payment', 'Payment Required',
            "To secure your room, please pay your security deposit of ₱" . number_format($deposit, 2)
            . " and your first month's rent of ₱" . number_format($amount, 2)
            . " (due $dueTxt). Open Payments and tap the red notice to pay.",
            'history'
        );

        log_audit($me['user_id'], 'APPROVE', "Approved app #$id");
        approval_record_decision('application', $id, 'approved', (int)$me['user_id'], null, 'approved');
        ok(['message' => 'Application approved']);
        break;
    }

    /* ============================================================
     * APPLICATIONS: REJECT
     * ============================================================ */
    case 'apps_reject': {
        // Only Dorm Admins and Superadmins can reject applications.
        $me = require_role(['dorm_admin', 'superadmin']);
        $id = (int)p('id');

        $s = db()->prepare('SELECT room_id FROM applications WHERE application_id = ?');
        $s->execute([$id]);
        $peek = $s->fetch();
        if (!$peek) fail('Application not found');

        // Same lock order as approve (room, then application) so approve and reject cannot interleave.
        $a = df_tx(function (PDO $pdo) use ($id, $peek) {
            $s = $pdo->prepare('SELECT room_id FROM rooms WHERE room_id = ? FOR UPDATE');
            $s->execute([$peek['room_id']]);
            $s = $pdo->prepare('SELECT * FROM applications WHERE application_id = ? FOR UPDATE');
            $s->execute([$id]);
            $a = $s->fetch();
            if (!$a) throw new DfFail('Application not found', 404);
            if ($a['status'] === 'APPROVED') throw new DfFail('Cannot reject an approved application.', 409);
            if ($a['status'] !== 'PENDING') throw new DfFail('Application already processed', 409);

            $pdo->prepare('UPDATE applications SET status = "REJECTED" WHERE application_id = ? AND status = "PENDING"')->execute([$id]);

            $s = $pdo->prepare('SELECT COUNT(*) FROM applications WHERE room_id = ? AND status = "APPROVED"');
            $s->execute([$a['room_id']]);
            $pdo->prepare('UPDATE rooms SET occupied_count = ? WHERE room_id = ?')->execute([(int)$s->fetchColumn(), $a['room_id']]);
            return $a;
        });

        push_notification(
            $a['student_id'], 'rejected', 'Application Rejected',
            "Your room application for Room {$a['room_id']} was rejected.", 'apply'
        );

        log_audit($me['user_id'], 'REJECT', "Rejected app #$id");
        approval_record_decision('application', $id, 'rejected', (int)$me['user_id'], enh_optional_reason(), 'rejected');
        ok(['message' => 'Application rejected']);
        break;
    }

    /* ============================================================
     * BILLS: GENERATE
     * ============================================================ */
    case 'bills_generate': {
        $me = require_role(['superadmin', 'system_admin', 'dorm_admin']);

        $tenantId  = (int)p('tenant_id');
        $period    = p('period');
        $elecPrev  = (float)p('elec_prev', 0);
        $elecCurr  = (float)p('elec_curr', 0);
        $waterPrev = (float)p('water_prev', 0);
        $waterCurr = (float)p('water_curr', 0);

        if ($elecCurr < $elecPrev || $waterCurr < $waterPrev) fail('Current reading cannot be less than previous reading');

        $s = db()->prepare('SELECT * FROM applications WHERE student_id = ? AND status = "APPROVED" LIMIT 1');
        $s->execute([$tenantId]);
        $app = $s->fetch();
        if (!$app) fail('No approved application for tenant');

        $s = db()->prepare('SELECT * FROM rooms WHERE room_id = ?');
        $s->execute([$app['room_id']]);
        $room = $s->fetch();

        $rent      = (float)$room['monthly_price'];
        $elecUsed  = $elecCurr - $elecPrev;
        $waterUsed = $waterCurr - $waterPrev;
        $elecCost  = $elecUsed * ELECTRIC_RATE;
        $waterCost = $waterUsed * WATER_RATE;
        $total     = $rent + $elecCost + $waterCost;

        $dueDate = $app['due_date'] ?: date('Y-m-d', strtotime('+30 days'));

        $dup = db()->prepare('SELECT bill_id FROM bills WHERE tenant_id = ? AND billing_period = ? LIMIT 1');
        $dup->execute([$tenantId, $period]);
        if ($dup->fetch()) fail('A bill for this tenant and billing period already exists', 409);

        db()->prepare(
            'INSERT INTO bills
                (tenant_id, room_id, billing_period, base_rent,
                 elec_prev, elec_curr, elec_used, elec_cost,
                 water_prev, water_curr, water_used, water_cost,
                 total_amount, status, due_date)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, "PENDING", ?)'
        )->execute([
            $tenantId, $app['room_id'], $period, $rent,
            $elecPrev, $elecCurr, $elecUsed, $elecCost,
            $waterPrev, $waterCurr, $waterUsed, $waterCost,
            $total, $dueDate
        ]);
        $billId = (int)db()->lastInsertId(); // AUTO_INCREMENT integer

        push_notification(
            $tenantId, 'system', 'New Bill Generated',
            "Bill #$billId for $period — Total: ₱" . number_format($total, 2) . ". Due " . date('M j, Y', strtotime($dueDate)) . ".", 'billing'
        );

        log_audit($me['user_id'], 'BILL', "Generated $billId");
        ok(['message' => 'Bill generated', 'id' => $billId, 'total' => $total]);
        break;
    }

    /* ============================================================
     * BILLS: MARK PAID
     * ============================================================ */
    case 'bills_mark_paid': {
        $me = require_role(['superadmin', 'system_admin', 'dorm_admin']);
        $id = (int)p('id');

        $b = df_tx(function (PDO $pdo) use ($me, $id) {
            $s = $pdo->prepare('SELECT * FROM bills WHERE bill_id = ? FOR UPDATE');
            $s->execute([$id]);
            $b = $s->fetch();
            if (!$b) throw new DfFail('Bill not found');
            if ($b['status'] === 'PAID') throw new DfFail('This bill is already paid.', 409);

            $s = $pdo->prepare('SELECT 1 FROM payments WHERE bill_id = ? AND status = "PENDING" LIMIT 1');
            $s->execute([$id]);
            if ($s->fetch()) throw new DfFail('A payment for this bill is waiting for approval. Approve or reject it first.', 409);

            // Record only what is still owed (a deposit already applied is not counted twice).
            $owed = bill_remaining($pdo, $b);
            if ($owed > 0) {
                $pdo->prepare(
                    'INSERT INTO payments
                        (tenant_id, bill_id, payment_type, submitted_by, confirmed_by,
                         payment_date, description, amount, status, deposit_held, payment_method, reference_number)
                     VALUES (?, ?, "rent", ?, ?, CURDATE(), ?, ?, "PAID", "No", "Cash", ?)'
                )->execute([$b['tenant_id'], $id, $me['user_id'], $me['user_id'], "Payment for Bill $id (marked paid by staff)", $owed, $id]);
                $pid = (int)$pdo->lastInsertId();
                $ap = $pdo->prepare('INSERT INTO payment_approvals (payment_id, approver_id, action, notes) VALUES (?, ?, ?, "Marked paid by staff")');
                $ap->execute([$pid, $me['user_id'], 'SUBMITTED']);
                $ap->execute([$pid, $me['user_id'], 'APPROVED']);
            }
            $pdo->prepare('UPDATE bills SET status = "PAID" WHERE bill_id = ?')->execute([$id]);
            return $b;
        });

        push_notification($b['tenant_id'], 'payment', 'Bill Paid',
            "Bill #$id for {$b['billing_period']} (₱" . number_format($b['total_amount'], 2) . ") was marked as paid. Thank you!", 'billing');

        log_audit($me['user_id'], 'PAYMENT', "Bill $id marked paid");
        ok(['message' => 'Bill marked as paid']);
        break;
    }

    /* ============================================================
     * BILLS: SEND PAYMENT REMINDER
     * ============================================================ */
    case 'bills_remind': {
        $me = require_role(['superadmin', 'system_admin', 'dorm_admin']);
        $id = (int)p('id');

        $s = db()->prepare('SELECT * FROM bills WHERE bill_id = ?');
        $s->execute([$id]);
        $b = $s->fetch();
        if (!$b) fail('Bill not found');
        if ($b['status'] === 'PAID') fail('This bill is already paid.');

        // One reminder per bill per hour (stops repeated clicks from spamming the tenant).
        $d = db()->prepare('SELECT 1 FROM notifications WHERE user_id = ? AND title = "Bill Payment Reminder"
                            AND message LIKE ? AND created_at > (NOW() - INTERVAL 1 HOUR) LIMIT 1');
        $d->execute([$b['tenant_id'], "%Bill #$id %"]);
        if ($d->fetch()) fail('A reminder for this bill was already sent in the last hour.', 429);

        $days = $b['due_date'] ? (int)floor((strtotime($b['due_date']) - strtotime(date('Y-m-d'))) / 86400) : null;
        $when = $days === null ? 'is unpaid' : ($days < 0 ? 'is ' . abs($days) . ' day(s) overdue' : ($days === 0 ? 'is due TODAY' : 'is due on ' . date('M j, Y', strtotime($b['due_date']))));
        push_notification($b['tenant_id'], $days !== null && $days < 0 ? 'overdue' : 'due_soon', 'Bill Payment Reminder',
            "Bill #$id for {$b['billing_period']} (₱" . number_format($b['total_amount'], 2) . ") $when. Please pay it from the Billing page.", 'billing');

        log_audit($me['user_id'], 'BILL', "Sent payment reminder for bill $id");
        ok(['message' => 'Reminder sent to the tenant']);
        break;
    }

    /* ============================================================
     * BILLS: CORRECT METER READINGS (unpaid bills only)
     * The old and new readings, the editor and the reason are kept forever in
     * bill_revisions, and the tenant is notified with the reason.
     * ============================================================ */
    case 'bills_update': {
        $me = require_role(['superadmin', 'system_admin', 'dorm_admin']);
        $id = (int)p('id');

        $reason = trim((string)p('reason', ''));
        $rLen = function_exists('mb_strlen') ? mb_strlen($reason, 'UTF-8') : strlen($reason);
        if ($rLen < BILL_EDIT_REASON_MIN) fail('Write a short reason (at least ' . BILL_EDIT_REASON_MIN . ' characters). The tenant will see it.');
        if ($rLen > BILL_EDIT_REASON_MAX) fail('The reason is too long (maximum ' . BILL_EDIT_REASON_MAX . ' characters).');

        $new = [];
        foreach (['elec_prev', 'elec_curr', 'water_prev', 'water_curr'] as $k) {
            $v = p($k);
            if (!is_numeric($v)) fail('Enter a number for every meter reading.');
            $v = round((float)$v, 2);
            if ($v < 0 || $v > BILL_MAX_READING) fail('Meter readings must be between 0 and ' . number_format(BILL_MAX_READING) . '.');
            $new[$k] = $v;
        }
        if ($new['elec_curr'] < $new['elec_prev'] || $new['water_curr'] < $new['water_prev']) fail('Current reading cannot be less than previous reading');

        $res = df_tx(function (PDO $pdo) use ($me, $id, $new, $reason) {
            $s = $pdo->prepare('SELECT * FROM bills WHERE bill_id = ? FOR UPDATE');
            $s->execute([$id]);
            $b = $s->fetch();
            if (!$b) throw new DfFail('Bill not found');
            if ($b['status'] !== 'PENDING' || bill_paid_sum($pdo, $id) > 0.004) {
                throw new DfFail('Only a bill that has not been paid yet can be edited.', 409);
            }
            $s = $pdo->prepare('SELECT 1 FROM payments WHERE bill_id = ? AND status = "PENDING" LIMIT 1');
            $s->execute([$id]);
            if ($s->fetch()) throw new DfFail('A payment for this bill is waiting for approval. Approve or reject it first.', 409);

            if ((float)$b['elec_prev'] === $new['elec_prev'] && (float)$b['elec_curr'] === $new['elec_curr']
                && (float)$b['water_prev'] === $new['water_prev'] && (float)$b['water_curr'] === $new['water_curr']) {
                throw new DfFail('No reading was changed.');
            }

            // Keep the rate the bill was issued with (the configured rate may have changed since).
            $eRate = (float)$b['elec_used'] > 0 ? (float)$b['elec_cost'] / (float)$b['elec_used'] : (float)ELECTRIC_RATE;
            $wRate = (float)$b['water_used'] > 0 ? (float)$b['water_cost'] / (float)$b['water_used'] : (float)WATER_RATE;
            $eUsed = round($new['elec_curr'] - $new['elec_prev'], 2);
            $wUsed = round($new['water_curr'] - $new['water_prev'], 2);
            $eCost = round($eUsed * $eRate, 2);
            $wCost = round($wUsed * $wRate, 2);
            $total = round((float)$b['base_rent'] + $eCost + $wCost, 2);

            $pdo->prepare(
                'INSERT INTO bill_revisions
                    (bill_id, edited_by, reason,
                     old_elec_prev, old_elec_curr, old_water_prev, old_water_curr, old_total,
                     new_elec_prev, new_elec_curr, new_water_prev, new_water_curr, new_total)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $id, $me['user_id'], $reason,
                $b['elec_prev'], $b['elec_curr'], $b['water_prev'], $b['water_curr'], $b['total_amount'],
                $new['elec_prev'], $new['elec_curr'], $new['water_prev'], $new['water_curr'], $total
            ]);
            $pdo->prepare(
                'UPDATE bills SET elec_prev = ?, elec_curr = ?, elec_used = ?, elec_cost = ?,
                                  water_prev = ?, water_curr = ?, water_used = ?, water_cost = ?,
                                  total_amount = ?
                 WHERE bill_id = ?'
            )->execute([$new['elec_prev'], $new['elec_curr'], $eUsed, $eCost,
                        $new['water_prev'], $new['water_curr'], $wUsed, $wCost, $total, $id]);
            return ['bill' => $b, 'total' => $total];
        });

        $b = $res['bill'];
        $peso = fn($n) => '₱' . number_format((float)$n, 2);
        $msg = "Bill #$id for {$b['billing_period']} was corrected after a meter reading mistake. "
             . "Electric: {$b['elec_prev']} to {$b['elec_curr']} kWh is now {$new['elec_prev']} to {$new['elec_curr']} kWh. "
             . "Water: {$b['water_prev']} to {$b['water_curr']} m³ is now {$new['water_prev']} to {$new['water_curr']} m³. "
             . 'New total: ' . $peso($res['total']) . ' (was ' . $peso($b['total_amount']) . "). Reason: $reason";
        push_notification($b['tenant_id'], 'system', 'Bill Corrected', $msg, 'billing');
        log_audit($me['user_id'], 'BILL', "Edited bill $id readings: total " . $peso($b['total_amount']) . ' -> ' . $peso($res['total']) . " ($reason)");
        ok(['message' => 'Bill updated and the tenant was notified', 'id' => $id, 'total' => $res['total']]);
        break;
    }

    /* ============================================================
     * BILLS: CORRECTION HISTORY (staff: any bill, tenant: own bills only)
     * ============================================================ */
    case 'bills_history': {
        $me = require_user();
        $id = (int)p('id');
        $s = db()->prepare('SELECT bill_id, tenant_id FROM bills WHERE bill_id = ?');
        $s->execute([$id]);
        $b = $s->fetch();
        if (!$b) fail('Bill not found', 404);
        $isStaff = in_array($me['role'], ['superadmin', 'system_admin', 'dorm_admin'], true);
        if (!$isStaff && (int)$b['tenant_id'] !== (int)$me['user_id']) fail('Forbidden', 403);

        $s = db()->prepare(
            'SELECT r.revision_id AS id, r.reason, r.edited_at,
                    r.old_elec_prev, r.old_elec_curr, r.old_water_prev, r.old_water_curr, r.old_total,
                    r.new_elec_prev, r.new_elec_curr, r.new_water_prev, r.new_water_curr, r.new_total,
                    u.full_name AS edited_by_name, u.user_code AS edited_by_code
             FROM bill_revisions r LEFT JOIN users u ON r.edited_by = u.user_id
             WHERE r.bill_id = ? ORDER BY r.revision_id DESC'
        );
        $s->execute([$id]);
        ok(['revisions' => $s->fetchAll()]);
        break;
    }

    /* ============================================================
     * REPAIRS: CREATE
     * ============================================================ */
    case 'repairs_create': {
        $me      = require_user();
        $room    = trim(p('room', ''));
        $desc    = trim(p('description', ''));
        $cat     = p('category', 'Other');
        $urgency = p('urgency', 'Medium');

        if (!$room || !$desc) fail('Missing fields');
        if (strlen($desc) > 1000) fail('Description too long (max 1000 chars)');

        $s = db()->prepare('SELECT 1 FROM rooms WHERE room_id = ?');
        $s->execute([$room]);
        if (!$s->fetch()) fail('Room not found');

        db()->prepare(
            'INSERT INTO repairs
                (room_id, description, category, urgency, parts_replaced, status, reported_by)
             VALUES (?, ?, ?, ?, "None", "PENDING", ?)'
        )->execute([$room, $desc, $cat, $urgency, $me['user_id']]);
        $id = (int)db()->lastInsertId(); // AUTO_INCREMENT integer

        try {
            $s = db()->query(
                'SELECT u.user_id FROM users u
                 WHERE u.status = "approved" AND u.role = "repairman"
                   AND (SELECT COUNT(*) FROM repairs r
                        WHERE r.assigned_to = u.user_id
                          AND r.status NOT IN ("RESOLVED", "CANCELLED")) < 5
                 ORDER BY (SELECT COUNT(*) FROM repairs r
                           WHERE r.assigned_to = u.user_id
                             AND r.status NOT IN ("RESOLVED", "CANCELLED")) ASC
                 LIMIT 1'
            );
            $repairman = $s->fetch();
            if ($repairman) {
                db()->prepare('UPDATE repairs SET assigned_to = ? WHERE ticket_id = ?')
                    ->execute([$repairman['user_id'], $id]);
                push_notification($repairman['user_id'], 'system', 'New Ticket Auto-Assigned',
                    "Ticket $id — Room $room ($urgency)", 'maintenance');
            }
        } catch (Exception $e) {}

        try {
            $admins = db()->query(
                'SELECT user_id FROM users
                 WHERE status = "approved" AND role IN ("superadmin", "system_admin", "dorm_admin")'
            );
            foreach ($admins->fetchAll() as $a) {
                push_notification($a['user_id'], 'system', 'New Repair Ticket',
                    "Ticket $id — Room $room ($urgency)", 'maintenance');
            }
        } catch (Exception $e) {}

        log_audit($me['user_id'], 'REPAIR', "New $urgency ticket");
        ok(['message' => 'Repair ticket submitted', 'id' => $id]);
        break;
    }

    /* ============================================================
     * REPAIRS: UPDATE STATUS
     * ============================================================ */
    case 'repairs_update_status': {
        $me     = require_role(['superadmin', 'system_admin', 'dorm_admin', 'repairman']);
        $id     = p('id');
        $status = p('status');

        $allowed = ['PENDING', 'IN PROGRESS', 'RESOLVED', 'CANCELLED'];
        if (!in_array($status, $allowed, true)) fail('Invalid status');

        if ($me['role'] === 'repairman') {
            $s = db()->prepare('SELECT assigned_to, reported_by FROM repairs WHERE ticket_id = ?');
            $s->execute([$id]);
            $ticket = $s->fetch();
            if (!$ticket) fail('Ticket not found');
            if ($ticket['assigned_to'] != $me['user_id'] && $ticket['reported_by'] != $me['user_id']) {
                fail('You can only update tickets assigned to you', 403);
            }
        }

        db()->prepare('UPDATE repairs SET status = ? WHERE ticket_id = ?')->execute([$status, $id]);
        log_audit($me['user_id'], 'REPAIR', "Ticket $id → $status");
        ok(['message' => 'Status updated']);
        break;
    }

    /* ============================================================
     * REPAIRS: ASSIGN
     * ============================================================ */
    case 'repairs_assign': {
        $me         = require_role(['superadmin', 'system_admin', 'dorm_admin']);
        $id         = p('id');
        $assignedTo = (int)p('assigned_to');

        if (!$id) fail('Ticket ID required');

        $s = db()->prepare('SELECT reported_by, room_id, urgency FROM repairs WHERE ticket_id = ?');
        $s->execute([$id]);
        $ticket = $s->fetch();
        if (!$ticket) fail('Ticket not found');

        if ($assignedTo) {
            $s = db()->prepare('SELECT role, full_name, user_code FROM users WHERE user_id = ? AND status = "approved"');
            $s->execute([$assignedTo]);
            $u = $s->fetch();
            if (!$u) fail('User not found');
            if ($u['role'] !== 'repairman') {
                fail('Tickets can only be assigned to a repairman');
            }

            db()->prepare('UPDATE repairs SET assigned_to = ? WHERE ticket_id = ?')->execute([$assignedTo, $id]);

            log_audit($me['user_id'], 'REPAIR', "Assigned $id to {$u['full_name']} ({$u['user_code']})");

            push_notification($assignedTo, 'system', 'New Ticket Assigned',
                "Ticket $id — Room {$ticket['room_id']} ({$ticket['urgency']}) assigned to you by {$me['full_name']}",
                'maintenance');

            ok([
                'message'          => 'Ticket assigned',
                'assigned_to_name' => $u['full_name'],
                'assigned_to_code' => $u['user_code']
            ]);
        } else {
            db()->prepare('UPDATE repairs SET assigned_to = NULL WHERE ticket_id = ?')->execute([$id]);
            log_audit($me['user_id'], 'REPAIR', "Unassigned $id");
            ok(['message' => 'Ticket unassigned']);
        }
        break;
    }

    /* ============================================================
     * PAYMENTS: SUBMIT
     * ============================================================ */
    case 'payments_submit': {
        $me          = require_user();
        $isCtrl      = in_array($me['role'], ['superadmin', 'system_admin', 'dorm_admin'], true);
        $amount      = (float)p('amount');
        $method      = p('method', 'Cash');
        $ref         = p('reference', '');
        $notes       = p('notes', '');
        $paymentType = p('payment_type', 'rent');
        $paymentDate = p('payment_date', date('Y-m-d'));

        // Who is the payment for? Tenants pay for themselves; admins pick a tenant.
        if ($isCtrl) {
            $tenantId = (int)p('tenant_id');
            if ($tenantId < 1) fail('Please select a tenant');
            $s = db()->prepare('SELECT full_name FROM users WHERE user_id = ? AND role = "tenant" AND status = "approved"');
            $s->execute([$tenantId]);
            $tRow = $s->fetch();
            if (!$tRow) fail('Tenant not found');
            $tenantName = $tRow['full_name'];
        } elseif ($me['role'] === 'tenant') {
            $tenantId   = (int)$me['user_id'];
            $tenantName = $me['full_name'];
        } else {
            fail('Forbidden', 403);
        }

        if (!in_array($paymentType, ['rent', 'deposit', 'advance', 'other'], true)) fail('Invalid payment type');

        $typeLabels = [
            'rent'    => 'Monthly Rent',
            'deposit' => 'Security Deposit',
            'advance' => 'Advance Payment',
            'other'   => 'Other Payment'
        ];
        $typeLabel = $typeLabels[$paymentType] ?? 'Payment';

        // One transaction under a per-tenant lock: the "is anything already pending?" check inside
        // payment_due_for() and the INSERT can no longer be separated by a second request.
        $amount = df_tx(function (PDO $pdo) use ($me, $isCtrl, $tenantId, $tenantName, $paymentType, $typeLabel, $amount, $method, $ref, $notes, $paymentDate) {
            $pdo->prepare('SELECT user_id FROM users WHERE user_id = ? FOR UPDATE')->execute([$tenantId]);

            // Rent and deposit amounts are set by the system, never typed by the user.
            $billId = null;
            if ($paymentType === 'rent' || $paymentType === 'deposit') {
                $due = payment_due_for($tenantId);
                if (!$due['has_room']) throw new DfFail('No approved room yet, so there is nothing to pay.');
                $d = $due[$paymentType];
                if ($d['amount'] === null || $d['amount'] <= 0) {
                    throw new DfFail($d['note'] !== '' ? $d['note'] : 'Nothing is due for this payment type.');
                }
                $amount = (float)$d['amount'];
                if ($paymentType === 'rent') $billId = $d['bill_id'];
            }

            $amtErr = validate_payment_amount($amount);
            if ($amtErr) throw new DfFail($amtErr);

            $desc = "$typeLabel submitted by {$me['full_name']}";
            if ($isCtrl) $desc .= " for $tenantName";
            if ($billId) $desc .= " • Bill: $billId";
            $desc .= " ($method";
            if ($ref) $desc .= " • Ref: $ref";
            $desc .= ")";
            if ($notes) $desc .= " — $notes";

            $depositHeld = $paymentType === 'deposit' ? 'Pending' : 'No';

            $pdo->prepare(
                'INSERT INTO payments
                    (tenant_id, bill_id, payment_type, submitted_by, payment_date,
                     amount, description, status, deposit_held, payment_method, reference_number)
                 VALUES (?, ?, ?, ?, ?, ?, ?, "PENDING", ?, ?, ?)'
            )->execute([
                $tenantId, $billId, $paymentType, $me['user_id'], $paymentDate,
                $amount, $desc, $depositHeld, $method, $ref
            ]);
            $pid = (int)$pdo->lastInsertId();

            $pdo->prepare(
                'INSERT INTO payment_approvals (payment_id, approver_id, action, notes)
                 VALUES (?, ?, "SUBMITTED", ?)'
            )->execute([$pid, $me['user_id'], $isCtrl ? 'Recorded by staff' : 'Tenant submitted payment']);
            return $amount;
        });

        log_audit($me['user_id'], 'PAYMENT', "Submitted ₱$amount $typeLabel for $tenantName");

        if (!$isCtrl) {
            notify_roles(
                ['dorm_admin', 'superadmin'], 'payment', 'Payment Waiting for Approval',
                "$tenantName submitted $typeLabel of ₱" . number_format($amount, 2) . ".",
                'history'
            );
        }

        ok(['message' => 'Payment submitted. Waiting for admin approval.', 'amount' => $amount]);
        break;
    }

    /* ============================================================
     * PAYMENTS: AMOUNT DUE (pre-fills the payment form)
     * ============================================================ */
    case 'payments_due': {
        $me       = require_user();
        $isCtrl   = in_array($me['role'], ['superadmin', 'system_admin', 'dorm_admin'], true);
        $tenantId = (int)(p('tenant_id') ?: $me['user_id']);
        if (!$isCtrl && $tenantId !== (int)$me['user_id']) fail('Forbidden', 403);
        ok(['due' => payment_due_for($tenantId)]);
        break;
    }

    /* ============================================================
     * PAYMENTS: CONFIRM
     * ============================================================ */
    case 'payments_confirm': {
        $me    = require_role(['superadmin', 'system_admin', 'dorm_admin']);
        $id    = (int)p('id');
        $notes = p('notes', '');

        // One transaction: payment, bill, deposit balance and approval record change together or not at all.
        $p = df_tx(function (PDO $pdo) use ($me, $id, $notes) {
            $s = $pdo->prepare('SELECT * FROM payments WHERE payment_id = ? FOR UPDATE');
            $s->execute([$id]);
            $p = $s->fetch();
            if (!$p || $p['status'] !== 'PENDING') throw new DfFail('Pending payment not found');

            if (in_array($p['payment_type'], ['deposit', 'deposit_used'], true)) {
                // Same per-tenant lock as "use deposit", so the deposit balance cannot move underneath it.
                $pdo->prepare('SELECT user_id FROM users WHERE user_id = ? FOR UPDATE')->execute([$p['tenant_id']]);
            }
            if ($p['bill_id'] && $p['payment_type'] === 'rent') {
                // Lock the bill first, then re-check: a bill settled in the meantime must not be paid twice.
                $bs = $pdo->prepare('SELECT * FROM bills WHERE bill_id = ? FOR UPDATE');
                $bs->execute([$p['bill_id']]);
                $bill = $bs->fetch();
                if ($bill && ($bill['status'] === 'PAID' || bill_remaining($pdo, $bill) <= 0.004)) {
                    throw new DfFail('This bill is already fully paid. Reject this payment instead of approving it.', 409);
                }
            }
            $depositHeld = $p['payment_type'] === 'deposit'
                ? 'Yes (Held)'
                : ($p['payment_type'] === 'deposit_used' ? 'Used' : 'No');

            $u = $pdo->prepare('UPDATE payments SET status = "PAID", confirmed_by = ?, deposit_held = ?, paid_at = NOW() WHERE payment_id = ? AND status = "PENDING"');
            $u->execute([$me['user_id'], $depositHeld, $id]);
            if ($u->rowCount() !== 1) throw new DfFail('This payment was already processed.', 409);

            if ($p['bill_id']) {
                $pdo->prepare('SELECT bill_id FROM bills WHERE bill_id = ? FOR UPDATE')->execute([$p['bill_id']]);
                bill_refresh_status($pdo, (int)$p['bill_id']);   // PAID when covered, PARTIAL when part-paid
            }

            $pdo->prepare('INSERT INTO payment_approvals (payment_id, approver_id, action, notes) VALUES (?, ?, "APPROVED", ?)')
                ->execute([$id, $me['user_id'], $notes]);
            return $p;
        });

        push_notification($p['tenant_id'], 'payment', 'Payment Approved!',
            "Your payment of ₱" . number_format($p['amount'], 2) . " has been approved.", 'history');

        log_audit($me['user_id'], 'PAYMENT', "Confirmed payment #$id");
        ok(['message' => 'Payment approved']);
        break;
    }

    /* ============================================================
     * PAYMENTS: REJECT
     * ============================================================ */
    case 'payments_reject': {
        $me     = require_role(['superadmin', 'system_admin', 'dorm_admin']);
        $id     = (int)p('id');
        $reason = trim(p('reason', ''));

        if (!$reason) fail('Rejection reason is required');

        $p = df_tx(function (PDO $pdo) use ($me, $id, $reason) {
            $s = $pdo->prepare('SELECT * FROM payments WHERE payment_id = ? FOR UPDATE');
            $s->execute([$id]);
            $p = $s->fetch();
            if (!$p || $p['status'] !== 'PENDING') throw new DfFail('Pending payment not found');

            $u = $pdo->prepare('UPDATE payments SET status = "REJECTED", confirmed_by = ?, rejection_reason = ? WHERE payment_id = ? AND status = "PENDING"');
            $u->execute([$me['user_id'], $reason, $id]);
            if ($u->rowCount() !== 1) throw new DfFail('This payment was already processed.', 409);

            $pdo->prepare('INSERT INTO payment_approvals (payment_id, approver_id, action, notes) VALUES (?, ?, "REJECTED", ?)')
                ->execute([$id, $me['user_id'], $reason]);
            return $p;
        });

        push_notification($p['tenant_id'], 'rejected', 'Payment Rejected',
            "Your payment of ₱" . number_format($p['amount'], 2) . " was rejected. Reason: $reason", 'history');

        log_audit($me['user_id'], 'PAYMENT', "Rejected payment #$id: $reason");
        ok(['message' => 'Payment rejected']);
        break;
    }

    /* ============================================================
     * PAYMENTS: USE DEPOSIT
     * ============================================================ */
    case 'payments_use_deposit': {
        $me       = require_user();
        $billId   = (int)p('bill_id');
        $amount   = round((float)p('amount'), 2);

        $tenantId = in_array($me['role'], ['superadmin', 'system_admin', 'dorm_admin'], true)
            ? ((int)p('tenant_id') ?: (int)$me['user_id'])
            : (int)$me['user_id'];

        $amtErr = validate_payment_amount($amount); if ($amtErr) fail($amtErr);

        df_tx(function (PDO $pdo) use ($me, $billId, $amount, $tenantId) {
            // Per-tenant lock: two simultaneous requests cannot both pass the balance check.
            $pdo->prepare('SELECT user_id FROM users WHERE user_id = ? FOR UPDATE')->execute([$tenantId]);

            $balance = get_deposit_balance($tenantId);
            if ($balance + 0.004 < $amount) throw new DfFail("Insufficient deposit balance (₱" . number_format($balance, 2) . ")");

            if ($billId > 0) {
                $s = $pdo->prepare('SELECT * FROM bills WHERE bill_id = ? AND tenant_id = ? FOR UPDATE');
                $s->execute([$billId, $tenantId]);
                $bill = $s->fetch();
                if (!$bill) throw new DfFail('Bill not found');
                if ($bill['status'] === 'PAID') throw new DfFail('This bill is already paid.', 409);
                $remaining = bill_remaining($pdo, $bill);
                if ($amount > $remaining + 0.004) throw new DfFail('The amount is more than what is still owed on this bill (₱' . number_format($remaining, 2) . ').');
            }

            $pdo->prepare(
                'INSERT INTO payments
                    (tenant_id, bill_id, payment_type, submitted_by, confirmed_by,
                     payment_date, amount, description, status, deposit_held, payment_method)
                 VALUES (?, ?, "deposit_used", ?, ?, CURDATE(), ?, ?, "PAID", "Used", "Deposit")'
            )->execute([
                $tenantId, $billId ?: null, $me['user_id'], $me['user_id'],
                $amount, "Deposit applied to bill" . ($billId ? " $billId" : "")
            ]);

            if ($billId > 0) bill_refresh_status($pdo, $billId);   // PAID or PARTIAL
        });

        log_audit($me['user_id'], 'PAYMENT', "Used ₱$amount deposit");
        ok(['message' => 'Deposit applied']);
        break;
    }

    /* ============================================================
     * PAYMENTS: DEPOSIT BALANCE
     * ============================================================ */
    case 'payments_deposit_balance': {
        $me       = require_user();
        $tenantId = (int)(p('tenant_id') ?: $me['user_id']);

        if (!in_array($me['role'], ['superadmin', 'system_admin', 'dorm_admin'], true)
            && $tenantId !== (int)$me['user_id']) {
            fail('Forbidden', 403);
        }

        ok(['balance' => get_deposit_balance($tenantId), 'tenant_id' => $tenantId]);
        break;
    }

    /* ============================================================
     * NOTIFICATIONS: LIST
     * ============================================================ */
    case 'notifications_list': {
        $me = require_user();
        $s = db()->prepare(
            'SELECT notification_id AS id, type, title, message, link_to, is_read, created_at
             FROM notifications WHERE user_id = ?
             ORDER BY created_at DESC LIMIT 50'
        );
        $s->execute([$me['user_id']]);
        $items = $s->fetchAll();

        $unread = 0;
        foreach ($items as $it) if (!$it['is_read']) $unread++;

        ok(['notifications' => $items, 'unread' => $unread]);
        break;
    }

    /* ============================================================
     * NOTIFICATIONS: MARK READ
     * ============================================================ */
    case 'notifications_mark_read': {
        $me = require_user();
        $id = (int)p('id');

        if ($id) {
            db()->prepare('UPDATE notifications SET is_read = 1 WHERE notification_id = ? AND user_id = ?')
                ->execute([$id, $me['user_id']]);
        } else {
            db()->prepare('UPDATE notifications SET is_read = 1 WHERE user_id = ?')
                ->execute([$me['user_id']]);
        }
        ok(['message' => 'Marked as read']);
        break;
    }

    /* ============================================================
     * NOTIFICATIONS: RUN
     * ============================================================ */
    case 'notifications_run': {
        $me = require_user();
        $created = 0;

        if ($me['role'] === 'tenant') {
            $s = db()->prepare('SELECT * FROM applications WHERE student_id = ? AND status = "APPROVED"');
            $s->execute([$me['user_id']]);

            foreach ($s->fetchAll() as $app) {
                if (!$app['due_date']) continue;

                $daysLeft   = (int)floor((strtotime($app['due_date']) - strtotime(date('Y-m-d'))) / 86400);
                $dueDateStr = date('M j, Y', strtotime($app['due_date']));

                $already = db()->prepare(
                    'SELECT 1 FROM notifications
                     WHERE user_id = ? AND type = ? AND DATE(created_at) = CURDATE() AND message LIKE ?'
                );

                if ($daysLeft === DUE_SOON_DAYS) {
                    $already->execute([$me['user_id'], 'due_soon', "%$dueDateStr%"]);
                    if (!$already->fetch()) {
                        push_notification($me['user_id'], 'due_soon', 'Rent Due in 10 Days',
                            "Your rent of ₱" . number_format($app['monthly_rate'], 2) . " is due on $dueDateStr.", 'history');
                        $created++;
                    }
                } elseif ($daysLeft === DUE_WARN_DAYS) {
                    $already->execute([$me['user_id'], 'due_soon', "%$dueDateStr%"]);
                    if (!$already->fetch()) {
                        push_notification($me['user_id'], 'due_soon', 'Rent Due in 5 Days',
                            "Your rent of ₱" . number_format($app['monthly_rate'], 2) . " is due on $dueDateStr.", 'history');
                        $created++;
                    }
                } elseif ($daysLeft === 0) {
                    $already->execute([$me['user_id'], 'due_today', "%$dueDateStr%"]);
                    if (!$already->fetch()) {
                        push_notification($me['user_id'], 'due_today', 'Rent Due Today',
                            "Your rent of ₱" . number_format($app['monthly_rate'], 2) . " is due TODAY.", 'history');
                        $created++;
                    }
                } elseif ($daysLeft < 0) {
                    $overdue = abs($daysLeft);
                    if (in_array($overdue, [1, 3, 7], true) || $overdue >= AUTO_DEPOSIT_OVERDUE_DAYS) {
                        $already->execute([$me['user_id'], 'overdue', "%overdue%"]);
                        if (!$already->fetch()) {
                            push_notification($me['user_id'], 'overdue', "Rent Overdue ($overdue days)",
                                "Your rent of ₱" . number_format($app['monthly_rate'], 2) . " is $overdue day(s) overdue.", 'history');
                            $created++;
                        }
                    }
                }
            }
        }

        // Unpaid bill reminders (tenants): 10 and 5 days before, on the due date, and when overdue.
        if ($me['role'] === 'tenant') {
            $bs = db()->prepare('SELECT bill_id, billing_period, total_amount, due_date FROM bills
                                 WHERE tenant_id = ? AND status != "PAID" AND due_date IS NOT NULL');
            $bs->execute([$me['user_id']]);
            foreach ($bs->fetchAll() as $bill) {
                $pend = db()->prepare('SELECT 1 FROM payments WHERE bill_id = ? AND status = "PENDING" LIMIT 1');
                $pend->execute([$bill['bill_id']]);
                if ($pend->fetch()) continue; // already paid, waiting for approval

                $daysLeft = (int)floor((strtotime($bill['due_date']) - strtotime(date('Y-m-d'))) / 86400);
                $amt = '₱' . number_format($bill['total_amount'], 2);
                $title = null; $type = 'due_soon'; $msg = null;
                if ($daysLeft === DUE_SOON_DAYS || $daysLeft === DUE_WARN_DAYS) {
                    $title = "Bill Due in $daysLeft Days";
                    $msg = "Bill #{$bill['bill_id']} for {$bill['billing_period']} ($amt) is due on " . date('M j, Y', strtotime($bill['due_date'])) . ".";
                } elseif ($daysLeft === 0) {
                    $type = 'due_today'; $title = 'Bill Due Today';
                    $msg = "Bill #{$bill['bill_id']} for {$bill['billing_period']} ($amt) is due TODAY.";
                } elseif ($daysLeft < 0) {
                    $over = abs($daysLeft);
                    if (in_array($over, [1, 3, 7], true) || ($over > 7 && $over % 7 === 0)) {
                        $type = 'overdue'; $title = "Bill Overdue ($over days)";
                        $msg = "Bill #{$bill['bill_id']} for {$bill['billing_period']} ($amt) is $over day(s) overdue.";
                    }
                }
                if ($title === null) continue;
                $dup = db()->prepare('SELECT 1 FROM notifications WHERE user_id = ? AND DATE(created_at) = CURDATE() AND message LIKE ? LIMIT 1');
                $dup->execute([$me['user_id'], "Bill #{$bill['bill_id']} %"]);
                if (!$dup->fetch()) {
                    push_notification($me['user_id'], $type, $title, $msg, 'billing');
                    $created++;
                }
            }
        }

        // Daily overdue-bills summary for admins.
        if (in_array($me['role'], ['superadmin', 'system_admin', 'dorm_admin'], true)) {
            $n = (int)db()->query('SELECT COUNT(*) c FROM bills WHERE status != "PAID" AND due_date IS NOT NULL AND due_date < CURDATE()')->fetch()['c'];
            if ($n > 0) {
                $dup = db()->prepare('SELECT 1 FROM notifications WHERE user_id = ? AND title = "Overdue Bills" AND DATE(created_at) = CURDATE() LIMIT 1');
                $dup->execute([$me['user_id']]);
                if (!$dup->fetch()) {
                    push_notification($me['user_id'], 'overdue', 'Overdue Bills', "$n unpaid bill(s) are past their due date. Open Billing to send reminders.", 'billing');
                    $created++;
                }
            }
        }

        // Auto-apply deposit. Each application is handled in its own locked transaction, the deposit
        // is applied to the tenant's oldest unpaid bill (so the bill balance really goes down), and
        // nothing is applied when there is no bill to pay.
        $cands = db()->query(
            'SELECT application_id, student_id FROM applications
             WHERE status = "APPROVED" AND due_date IS NOT NULL AND auto_deposit_applied = 0
               AND DATEDIFF(CURDATE(), due_date) >= ' . (int)AUTO_DEPOSIT_OVERDUE_DAYS
        )->fetchAll();
        foreach ($cands as $cand) {
            try {
                $done = df_tx_raw(function (PDO $pdo) use ($cand) {
                    $pdo->prepare('SELECT user_id FROM users WHERE user_id = ? FOR UPDATE')->execute([$cand['student_id']]);
                    $s = $pdo->prepare('SELECT * FROM applications WHERE application_id = ? FOR UPDATE');
                    $s->execute([$cand['application_id']]);
                    $app = $s->fetch();
                    if (!$app || $app['status'] !== 'APPROVED' || (int)$app['auto_deposit_applied'] === 1) return null;

                    $balance = get_deposit_balance($app['student_id']);
                    if ($balance <= 0) return null;

                    $s = $pdo->prepare('SELECT * FROM bills WHERE tenant_id = ? AND status <> "PAID" ORDER BY due_date ASC, bill_id ASC LIMIT 1 FOR UPDATE');
                    $s->execute([$app['student_id']]);
                    $bill = $s->fetch();
                    if (!$bill) return null;

                    $amount = round(min($balance, (float)$app['monthly_rate'], bill_remaining($pdo, $bill)), 2);
                    if ($amount <= 0) return null;

                    $pdo->prepare(
                        'INSERT INTO payments
                            (tenant_id, bill_id, payment_type, submitted_by, confirmed_by,
                             payment_date, amount, description, status, deposit_held, payment_method, auto_applied)
                         VALUES (?, ?, "deposit_used", ?, ?, CURDATE(), ?, ?, "PAID", "Used", "Auto-Deposit", 1)'
                    )->execute([$app['student_id'], $bill['bill_id'], $app['student_id'], $app['student_id'], $amount, 'Auto-applied deposit to bill ' . $bill['bill_id']]);
                    $pdo->prepare('UPDATE applications SET auto_deposit_applied = 1, deposit_used_at = NOW() WHERE application_id = ?')->execute([$app['application_id']]);
                    bill_refresh_status($pdo, (int)$bill['bill_id']);
                    return ['student_id' => $app['student_id'], 'amount' => $amount];
                });
            } catch (Throwable $e) {
                error_log('DormFlow auto-deposit skipped: ' . $e->getMessage());
                continue;
            }
            if ($done) {
                push_notification($done['student_id'], 'auto_deposit', 'Deposit Auto-Applied',
                    "Your deposit of ₱" . number_format($done['amount'], 2) . " was applied to your overdue rent.", 'history');
                $created++;
            }
        }

        ok(['created' => $created]);
        break;
    }

    /* ============================================================
     * SUPPORT: STAFF ONLINE
     * ============================================================ */
    case 'support_staff_online': {
        $me = require_user();
        cleanup_stale_online();

        $hist = '(SELECT COUNT(*) FROM support_messages sm
                  WHERE (sm.sender_id = u.user_id AND sm.receiver_id = ?)
                     OR (sm.sender_id = ? AND sm.receiver_id = u.user_id))';
        if (chat_is_staff($me['role'])) {
            // Staff see all approved staff, plus tenants who have already written to them.
            $roleCond = '(u.role IN ("repairman","dorm_admin","system_admin","superadmin")
                          OR (u.role = "tenant" AND ' . $hist . ' > 0))';
            $args = [$me['user_id'], $me['user_id'], $me['user_id'], $me['user_id'], $me['user_id']];
        } else {
            // Tenants see approved staff only.
            $roleCond = 'u.role IN ("repairman","dorm_admin","system_admin","superadmin")';
            $args = [$me['user_id'], $me['user_id'], $me['user_id']];
        }
        $sql = 'SELECT u.user_id AS id, u.user_code AS code, u.full_name AS name, u.role, u.specialty, u.is_online,
                       ' . $hist . ' AS msg_count
                FROM users u
                WHERE u.status = "approved" AND u.user_id != ? AND ' . $roleCond . '
                ORDER BY u.is_online DESC, u.role, u.full_name';
        $s = db()->prepare($sql);
        $s->execute($args);
        $list = $s->fetchAll();

        $online = []; $offline = [];
        foreach ($list as $u) {
            $u['id'] = (int)$u['id']; $u['msg_count'] = (int)$u['msg_count']; $u['is_online'] = (int)$u['is_online'];
            if ($u['is_online']) $online[] = $u; else $offline[] = $u;
        }

        $mostActive = null;
        if (!empty($list)) {
            $sorted = $list;
            usort($sorted, fn($a, $b) => $b['msg_count'] - $a['msg_count']);
            $mostActive = $sorted[0];
        }

        ok(['online' => $online, 'offline' => $offline, 'most_active' => $mostActive]);
        break;
    }

    /* ============================================================
     * SUPPORT: CONVERSATION
     * ============================================================ */
    case 'support_conversation': {
        $me      = require_user();
        $otherId = (int)p('other_id');
        if (!$otherId) fail('Other ID required');

        $s = db()->prepare('SELECT user_id, user_code, full_name, role FROM users WHERE user_id = ? AND status = "approved"');
        $s->execute([$otherId]);
        $other = $s->fetch();
        if (!$other) fail('User not found');
        if (!chat_can_contact($me['role'], $other['role'])) fail('Not allowed to chat with this user', 403);

        db()->prepare('UPDATE support_messages SET is_read = 1 WHERE sender_id = ? AND receiver_id = ?')
            ->execute([$otherId, $me['user_id']]);

        $s = db()->prepare(
            'SELECT m.message_id AS id, m.sender_id AS from_id, m.receiver_id AS to_id,
                    m.message_text AS message, m.is_read, m.sent_at AS created_at,
                    us.full_name AS from_name
             FROM support_messages m
             JOIN users us ON m.sender_id = us.user_id
             WHERE (m.sender_id = ? AND m.receiver_id = ?)
                OR (m.sender_id = ? AND m.receiver_id = ?)
             ORDER BY m.sent_at ASC'
        );
        $s->execute([$me['user_id'], $otherId, $otherId, $me['user_id']]);
        $msgs = $s->fetchAll();

        foreach ($msgs as &$m) { $m['from_id'] = (int)$m['from_id']; $m['to_id'] = (int)$m['to_id']; }

        ok([
            'messages' => $msgs,
            'other' => [
                'id' => (int)$other['user_id'], 'code' => $other['user_code'],
                'name' => $other['full_name'], 'role' => $other['role']
            ]
        ]);
        break;
    }

    /* ============================================================
     * SUPPORT: SEND MESSAGE
     * ============================================================ */
    case 'support_send': {
        $me   = require_user();
        $toId = (int)p('to_id');
        $msg  = trim(p('message', ''));

        if (!$toId || !$msg) fail('Missing fields');
        if (strlen($msg) > 2000) fail('Message too long');

        $s = db()->prepare('SELECT role FROM users WHERE user_id = ? AND status = "approved"');
        $s->execute([$toId]);
        $rcpt = $s->fetch();
        if (!$rcpt) fail('Recipient not found');
        if ((int)$toId === (int)$me['user_id']) fail('You cannot message yourself', 403);
        if (!chat_can_contact($me['role'], $rcpt['role'])) fail('Not allowed to message this user', 403);

        db()->prepare(
            'INSERT INTO support_messages (sender_id, receiver_id, message_text)
             VALUES (?, ?, ?)'
        )->execute([$me['user_id'], $toId, $msg]);

        ok(['message' => 'Sent']);
        break;
    }

    /* ============================================================
     * SUPPORT: UNREAD COUNT
     * ============================================================ */
    case 'support_unread_count': {
        $me = require_user();
        $s = db()->prepare('SELECT COUNT(*) c FROM support_messages WHERE receiver_id = ? AND is_read = 0');
        $s->execute([$me['user_id']]);
        ok(['unread' => (int)$s->fetch()['c']]);
        break;
    }

    /* ============================================================
     * LANDING: GET
     * ============================================================ */
    case 'landing_get': {
        try {
            $s = db()->query(
                'SELECT hero_title, hero_subtitle, about_us,
                        contact_email, contact_phone, contact_address, contact_hours,
                        contact_facebook, contact_instagram
                 FROM landing_config WHERE config_id = 1'
            );
            $row = $s->fetch();
            if (!$row) {
                ok(['landing' => [
                    'hero_title' => 'Student Housing & Maintenance Portal',
                    'hero_sub' => '', 'about_us' => '', 'contact_email' => '',
                    'contact_phone' => '', 'contact_address' => '', 'contact_hours' => '',
                    'contact_facebook' => '', 'contact_instagram' => ''
                ]]);
            }
            ok(['landing' => [
                'hero_title'        => $row['hero_title'] ?? '',
                'hero_sub'          => $row['hero_subtitle'] ?? '',
                'about_us'          => $row['about_us'] ?? '',
                'contact_email'     => $row['contact_email'] ?? '',
                'contact_phone'     => $row['contact_phone'] ?? '',
                'contact_address'   => $row['contact_address'] ?? '',
                'contact_hours'     => $row['contact_hours'] ?? '',
                'contact_facebook'  => $row['contact_facebook'] ?? '',
                'contact_instagram' => $row['contact_instagram'] ?? ''
            ]]);
        } catch (Exception $e) {
            ok(['landing' => [
                'hero_title' => 'Student Housing & Maintenance Portal',
                'hero_sub' => '', 'about_us' => '', 'contact_email' => '',
                'contact_phone' => '', 'contact_address' => '', 'contact_hours' => '',
                'contact_facebook' => '', 'contact_instagram' => ''
            ]]);
        }
        break;
    }

    /* ============================================================
     * LANDING: UPDATE
     * ============================================================ */
    case 'landing_update': {
        $me = require_role(['system_admin', 'superadmin']);

        $title      = trim((string)p('hero_title', ''));
        $sub        = trim((string)p('hero_sub', ''));
        $about      = trim((string)p('about_us', ''));
        $cEmail     = trim((string)p('contact_email', ''));
        $cPhone     = trim((string)p('contact_phone', ''));
        $cAddress   = trim((string)p('contact_address', ''));
        $cHours     = trim((string)p('contact_hours', ''));
        $cFacebook  = trim((string)p('contact_facebook', ''));
        $cInstagram = trim((string)p('contact_instagram', ''));

        if ($title === '') fail('Hero title cannot be empty');
        if ($cEmail !== '' && !filter_var($cEmail, FILTER_VALIDATE_EMAIL)) fail('Invalid email format');

        $check = db()->prepare('SELECT config_id FROM landing_config WHERE config_id = 1 LIMIT 1');
        $check->execute();

        if ($check->fetch()) {
            db()->prepare(
                'UPDATE landing_config SET
                    hero_title = ?, hero_subtitle = ?, about_us = ?,
                    contact_email = ?, contact_phone = ?, contact_address = ?,
                    contact_hours = ?, contact_facebook = ?, contact_instagram = ?
                 WHERE config_id = 1'
            )->execute([$title, $sub, $about, $cEmail, $cPhone, $cAddress, $cHours, $cFacebook, $cInstagram]);
        } else {
            db()->prepare(
                'INSERT INTO landing_config
                    (config_id, hero_title, hero_subtitle, about_us,
                     contact_email, contact_phone, contact_address,
                     contact_hours, contact_facebook, contact_instagram)
                 VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([$title, $sub, $about, $cEmail, $cPhone, $cAddress, $cHours, $cFacebook, $cInstagram]);
        }

        log_audit($me['user_id'], 'LANDING_EDIT', 'Updated landing');
        ok([
            'message' => 'Landing updated',
            'landing' => [
                'hero_title' => $title, 'hero_sub' => $sub, 'about_us' => $about,
                'contact_email' => $cEmail, 'contact_phone' => $cPhone,
                'contact_address' => $cAddress, 'contact_hours' => $cHours,
                'contact_facebook' => $cFacebook, 'contact_instagram' => $cInstagram
            ]
        ]);
        break;
    }

    /* ============================================================
     * SUMMARY: GET
     * ============================================================ */
    case 'summary_get': {
        require_role(['superadmin', 'system_admin', 'dorm_admin']);

        // Optional scope, any mix of: tenant_id=1,2  room_id=A,B  building=X,Y  (combined with AND). None = whole dorm.
        $csvList = function (string $name, int $max = 50): array {
            return array_slice(array_values(array_unique(array_filter(array_map('trim', explode(',', (string)p($name, ''))), 'strlen'))), 0, $max);
        };
        $tenantIds = array_values(array_unique(array_filter(array_map('intval', $csvList('tenant_id')), fn($v) => $v > 0)));
        $roomIds   = $csvList('room_id');
        $buildings = $csvList('building');
        $layouts   = array_values(array_intersect($csvList('layout'), array_keys(ROOM_LAYOUTS)));   // class types
        $marks     = fn(array $a) => implode(',', array_fill(0, count($a), '?'));
        $scope     = ['type' => 'all', 'label' => 'Whole dorm'];
        $ids       = null;                  // tenant ids in scope (null = everyone)
        $appSql = '1=1'; $appArgs = [];     // applications filter
        $billSql = '1=1'; $billArgs = [];   // bills filter
        $repSql = '1=1'; $repArgs = [];     // repairs filter

        if ($tenantIds || $roomIds || $buildings || $layouts) {
            $roomSet = null;                // rooms in scope (null = no room/building filter)
            $labels = [];
            if ($roomIds || $buildings || $layouts) {
                $w = ['1=1']; $a = [];
                if ($roomIds)   { $w[] = 'room_id IN (' . $marks($roomIds) . ')';   $a = array_merge($a, $roomIds); }
                if ($buildings) { $w[] = 'building IN (' . $marks($buildings) . ')'; $a = array_merge($a, $buildings); }
                if ($layouts)   { $w[] = 'layout IN (' . $marks($layouts) . ')';     $a = array_merge($a, $layouts); }
                $s = db()->prepare('SELECT room_id FROM rooms WHERE ' . implode(' AND ', $w));
                $s->execute($a);
                $roomSet = array_column($s->fetchAll(), 'room_id');
                if ($roomIds)   $labels[] = (count($roomIds) === 1 ? 'Room ' : 'Rooms ') . implode(', ', $roomIds);
                if ($buildings) $labels[] = (count($buildings) === 1 ? 'Building ' : 'Buildings ') . implode(', ', $buildings);
                if ($layouts)   $labels[] = 'Class type ' . implode(', ', array_map(fn($k) => ROOM_LAYOUTS[$k], $layouts));
            }
            $lived = function (array $rs): array {   // tenants who have an approved/vacated application in these rooms
                if (!$rs) return [];
                $s = db()->prepare('SELECT DISTINCT student_id FROM applications WHERE status IN ("APPROVED","VACATED") AND room_id IN ('
                    . implode(',', array_fill(0, count($rs), '?')) . ')');
                $s->execute($rs);
                return array_map('intval', array_column($s->fetchAll(), 'student_id'));
            };
            if ($tenantIds) {
                $s = db()->prepare('SELECT user_id, full_name FROM users WHERE role = "tenant" AND user_id IN (' . $marks($tenantIds) . ')');
                $s->execute($tenantIds);
                $found = $s->fetchAll();
                if (!$found) fail('Tenant not found', 404);
                $ids = array_map('intval', array_column($found, 'user_id'));
                if ($roomSet !== null) $ids = array_values(array_intersect($ids, $lived($roomSet)));
                $names = array_column($found, 'full_name');
                array_unshift($labels, (count($names) <= 3 ? implode(', ', $names) : implode(', ', array_slice($names, 0, 3)) . ' +' . (count($names) - 3) . ' more'));
            } else {
                $ids = $lived($roomSet ?? []);
            }
            $inInts = fn(array $x) => implode(',', $x ?: [0]);   // integers cast above, safe to inline
            $appC = []; $billC = []; $repC = [];
            if ($tenantIds) {
                $appC[]  = 'student_id IN (' . $inInts($ids) . ')';
                $billC[] = 'tenant_id IN (' . $inInts($ids) . ')';
                $repC[]  = 'reported_by IN (' . $inInts($ids) . ')';
            }
            if ($roomSet !== null) {
                $c = $roomSet ? 'room_id IN (' . $marks($roomSet) . ')' : '1=0';
                $appC[] = $c; $billC[] = $c; $appArgs = $roomSet; $billArgs = $roomSet;
                if (!$tenantIds) { $repC[] = $c; $repArgs = $roomSet; }
            }
            $appSql = implode(' AND ', $appC) ?: '1=1'; $billSql = implode(' AND ', $billC) ?: '1=1'; $repSql = implode(' AND ', $repC) ?: '1=1';
            $scope = ['type' => 'custom', 'label' => implode(' • ', $labels), 'tenants' => count($ids ?? [])];
        }
        // Optional period (?date_from=YYYY-MM-DD&date_to=YYYY-MM-DD). Validated, then inlined with quote().
        $validDate = function ($d) {
            return preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1
                && checkdate((int)substr($d, 5, 2), (int)substr($d, 8, 2), (int)substr($d, 0, 4));
        };
        $dFrom = trim((string)p('date_from', ''));
        $dTo   = trim((string)p('date_to', ''));
        if (!$validDate($dFrom)) $dFrom = '';
        if (!$validDate($dTo))   $dTo = '';
        if ($dFrom !== '' && $dTo !== '' && $dFrom > $dTo) { $tmp = $dFrom; $dFrom = $dTo; $dTo = $tmp; }
        $hasPeriod = ($dFrom !== '' || $dTo !== '');
        $payPer = ''; $payPerP = ''; $billPer = '';
        if ($dFrom !== '') {
            $q = db()->quote($dFrom);
            $payPer  .= " AND payment_date >= $q";   $payPerP .= " AND p.payment_date >= $q";   $billPer .= " AND due_date >= $q";
        }
        if ($dTo !== '') {
            $q = db()->quote($dTo);
            $payPer  .= " AND payment_date <= $q";   $payPerP .= " AND p.payment_date <= $q";   $billPer .= " AND due_date <= $q";
        }

        // $ids are integers cast above, so they are safe to inline.
        $in = $ids === null ? '1=1' : ('tenant_id IN (' . implode(',', $ids ?: [0]) . ')');
        $inP = $ids === null ? '1=1' : ('p.tenant_id IN (' . implode(',', $ids ?: [0]) . ')');

        $val = function (string $sql, array $args = []) {
            $s = db()->prepare($sql); $s->execute($args);
            $r = $s->fetch();
            return $r ? array_values($r)[0] : 0;
        };

        $totalEarnings = (float)$val("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE status = 'PAID' AND payment_type != 'deposit_used' AND $in");
        $monthEarnings = (float)$val("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE status = 'PAID' AND payment_type != 'deposit_used'
                                      AND DATE_FORMAT(payment_date, '%Y-%m') = DATE_FORMAT(NOW(), '%Y-%m') AND $in");
        $yearEarnings  = (float)$val("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE status = 'PAID' AND payment_type != 'deposit_used'
                                      AND YEAR(payment_date) = YEAR(NOW()) AND $in");
        $monthlyBills  = (float)$val("SELECT COALESCE(SUM(monthly_rate), 0) FROM applications WHERE status = 'APPROVED' AND $appSql", $appArgs);
        $activeTenants = (int)$val("SELECT COUNT(*) FROM applications WHERE status = 'APPROVED' AND $appSql", $appArgs);
        $unpaidBills   = (int)$val("SELECT COUNT(*) FROM bills WHERE status != 'PAID' AND $billSql $billPer", $billArgs);
        $unpaidAmount  = (float)$val("SELECT COALESCE(SUM(total_amount), 0) FROM bills WHERE status != 'PAID' AND $billSql $billPer", $billArgs);
        $overdueBills  = (int)$val("SELECT COUNT(*) FROM bills WHERE status != 'PAID' AND due_date IS NOT NULL AND due_date < CURDATE() AND $billSql $billPer", $billArgs);
        $totalDeposits = (float)$val("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE payment_type = 'deposit' AND status = 'PAID' AND $in");
        $depositUsed   = (float)$val("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE payment_type = 'deposit_used' AND status = 'PAID' AND $in");
        $pendingPays   = (int)$val("SELECT COUNT(*) FROM payments WHERE status = 'PENDING' AND $in $payPer");
        $periodEarnings = $hasPeriod
            ? (float)$val("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE status = 'PAID' AND payment_type != 'deposit_used' AND $in $payPer")
            : $totalEarnings;
        $openRepairs   = (int)$val("SELECT COUNT(*) FROM repairs WHERE status NOT IN ('RESOLVED','CANCELLED') AND $repSql", $repArgs);

        $payStatus = ['PAID' => 0, 'PENDING' => 0, 'REJECTED' => 0];
        foreach (db()->query("SELECT status, COUNT(*) n FROM payments WHERE $in $payPer GROUP BY status")->fetchAll() as $row) {
            $payStatus[$row['status']] = (int)$row['n'];
        }

        $recent = db()->query(
            "SELECT p.payment_id AS id, p.payment_date, p.payment_type, p.amount, p.status, p.tenant_id,
                    u.full_name AS tenant_name, u.user_code AS tenant_code
             FROM payments p JOIN users u ON u.user_id = p.tenant_id
             WHERE $inP $payPerP ORDER BY p.payment_id DESC LIMIT 300"
        )->fetchAll();

        ok([
            'scope'          => $scope,
            'total_earnings' => $totalEarnings,
            'period'         => $hasPeriod ? ['from' => $dFrom ?: null, 'to' => $dTo ?: null] : null,
            'period_earnings' => $periodEarnings,
            'month_earnings' => $monthEarnings,
            'year_earnings'  => $yearEarnings,
            'monthly_bills'  => $monthlyBills,
            'active_tenants' => $activeTenants,
            'unpaid_bills'   => $unpaidBills,
            'unpaid_amount'  => $unpaidAmount,
            'overdue_bills'  => $overdueBills,
            'deposits_held'  => $totalDeposits - $depositUsed,
            'pending_payments' => $pendingPays,
            'open_repairs'   => $openRepairs,
            'payment_status' => $payStatus,
            'recent_payments' => $recent
        ]);
        break;
    }

    /* ============================================================
     * PROFITABILITY: GET
     * ============================================================ */
    case 'profitability_get': {
        require_role(['superadmin', 'system_admin', 'dorm_admin']);

        $s = db()->query(
            'SELECT
                r.room_id AS id, r.room_type AS type, r.capacity,
                r.occupied_count AS occupied, r.monthly_price AS price,
                COALESCE((
                    SELECT SUM(p.amount) FROM payments p
                    WHERE p.tenant_id IN (
                        SELECT student_id FROM applications
                        WHERE room_id = r.room_id AND status = "APPROVED"
                    )
                    AND p.status = "PAID" AND p.payment_type != "deposit_used"
                ), 0) AS total_revenue
             FROM rooms r
             ORDER BY r.room_id ASC'
        );
        $rooms = $s->fetchAll();

        foreach ($rooms as &$r) {
            $r['monthly_recurring'] = (float)$r['price'] * (int)$r['occupied'];
            $r['occupancy_rate']    = $r['capacity'] > 0
                ? round(($r['occupied'] / $r['capacity']) * 100, 1) : 0;
            $r['total_revenue']     = (float)$r['total_revenue'];
        }

        ok(['rooms' => $rooms]);
        break;
    }

    /* ============================================================
     * REFRESH ALL
     * ============================================================ */
    case 'refresh_all': {
        $me         = require_user();
        $isCtrl     = in_array($me['role'], ['superadmin', 'system_admin', 'dorm_admin'], true);
        $isRepairman = $me['role'] === 'repairman';

        $s = db()->query(
            'SELECT room_id AS id, room_type AS type, room_class, capacity,
                    occupied_count AS occupied, monthly_price AS price,
                    deposit_amount AS deposit, image, layout, status, created_at
             FROM rooms ORDER BY room_id ASC'
        );
        $rooms = attach_taken_beds($s->fetchAll());

        $sql = 'SELECT a.application_id AS id, a.student_id, a.room_id, a.selected_bed,
                       a.target_move_in_date AS target_date, a.monthly_rate,
                       a.deposit_amount, a.due_date, a.status, a.applied_at AS created_at,
                       a.vacate_reason, a.vacated_at,
                       u.full_name AS student_name, u.user_code AS student_code, r.room_type
                FROM applications a
                JOIN users u ON a.student_id = u.user_id
                JOIN rooms r ON a.room_id = r.room_id';

        if ($isCtrl) {
            $s = db()->query($sql . ' ORDER BY a.application_id DESC');
        } else {
            $s = db()->prepare($sql . ' WHERE a.student_id = ? ORDER BY a.application_id DESC');
            $s->execute([$me['user_id']]);
        }
        $apps = $s->fetchAll();
        foreach ($apps as &$a) $a['student_id'] = (int)$a['student_id'];

        $sql = 'SELECT b.bill_id AS id, b.tenant_id, b.room_id, b.billing_period AS period,
                       b.base_rent, b.elec_prev, b.elec_curr, b.elec_used, b.elec_cost,
                       b.water_prev, b.water_curr, b.water_used, b.water_cost,
                       b.total_amount AS total, b.status, b.due_date, b.generated_at AS created_at,
                       u.full_name AS tenant_name, u.user_code AS tenant_code,
                       (SELECT COUNT(*) FROM bill_revisions br WHERE br.bill_id = b.bill_id) AS revision_count
                FROM bills b JOIN users u ON b.tenant_id = u.user_id';

        if ($isCtrl) {
            $s = db()->query($sql . ' ORDER BY b.generated_at DESC');
        } else {
            $s = db()->prepare($sql . ' WHERE b.tenant_id = ? ORDER BY b.generated_at DESC');
            $s->execute([$me['user_id']]);
        }
        $bills = $s->fetchAll();
        foreach ($bills as &$b) { $b['tenant_id'] = (int)$b['tenant_id']; $b['revision_count'] = (int)$b['revision_count']; }

        $sql = 'SELECT r.ticket_id AS id, r.room_id AS room, r.description, r.category,
                       r.urgency, r.parts_replaced AS parts, r.status, r.created_at,
                       r.updated_at, r.reported_by, r.assigned_to,
                       ua.full_name AS assigned_to_name, ua.user_code AS assigned_to_code,
                       ua.role AS assigned_to_role,
                       ur.full_name AS reporter_name, ur.user_code AS reporter_code
                FROM repairs r
                LEFT JOIN users ua ON r.assigned_to = ua.user_id
                LEFT JOIN users ur ON r.reported_by = ur.user_id
                ORDER BY FIELD(r.urgency, "High", "Medium", "Low"), r.created_at DESC';

        $s = db()->query($sql);
        $repairs = $s->fetchAll();
        foreach ($repairs as &$r) {
            $r['reported_by'] = $r['reported_by'] ? (int)$r['reported_by'] : null;
            $r['assigned_to'] = $r['assigned_to'] ? (int)$r['assigned_to'] : null;
        }
        unset($r);
        try { // tenant ratings of the repair (never lets a missing table break the sync)
            $rm = [];
            foreach (db()->query('SELECT ticket_id, rating, comment FROM repair_ratings')->fetchAll() as $rt) $rm[(int)$rt['ticket_id']] = $rt;
            foreach ($repairs as &$rr) {
                $rt = $rm[(int)$rr['id']] ?? null;
                $rr['rating'] = $rt ? (int)$rt['rating'] : null;
                $rr['rating_comment'] = $rt['comment'] ?? null;
            }
            unset($rr);
        } catch (Throwable $e) { /* ratings are optional */ }

        $staffList = [];
        if ($isCtrl) {
            try {
                $s = db()->query(
                    'SELECT user_id AS id, full_name AS name, user_code AS code, role, specialty
                     FROM users
                     WHERE status = "approved" AND role = "repairman"
                     ORDER BY full_name ASC'
                );
            } catch (Throwable $e) {
                // Never let the staff list take down the whole refresh.
                $s = db()->query(
                    'SELECT user_id AS id, full_name AS name, user_code AS code, role, NULL AS specialty
                     FROM users WHERE status = "approved" AND role = "repairman" ORDER BY full_name ASC'
                );
            }
            $staffList = $s->fetchAll();
            foreach ($staffList as &$st) $st['id'] = (int)$st['id'];
        }

        // Disabled users list (admin only)
        $disabledUsers = [];
        if ($isCtrl) {
            try {
                $s = db()->query(
                    'SELECT user_id AS id, user_code AS code, full_name AS name, role,
                            disabled_until, failed_login_count
                     FROM users
                     WHERE disabled_until IS NOT NULL AND disabled_until > NOW()
                     ORDER BY disabled_until DESC'
                );
                $disabledUsers = $s->fetchAll();
                foreach ($disabledUsers as &$d) $d['id'] = (int)$d['id'];
            } catch (Exception $e) {}
        }

        $sql = 'SELECT p.payment_id AS id, p.tenant_id, p.bill_id, p.amount,
                       p.payment_method AS method, p.reference_number AS reference,
                       p.description, p.deposit_held, p.status, p.paid_at AS created_at,
                       p.payment_type, p.payment_date, p.rejection_reason, p.auto_applied,
                       u.full_name AS tenant_name, u.user_code AS tenant_code
                FROM payments p JOIN users u ON p.tenant_id = u.user_id';

        if ($isCtrl) {
            $s = db()->query($sql . ' WHERE p.status != "PENDING" ORDER BY p.paid_at DESC');
        } else {
            $s = db()->prepare($sql . ' WHERE p.tenant_id = ? ORDER BY p.paid_at DESC');
            $s->execute([$me['user_id']]);
        }
        $payments = $s->fetchAll();
        foreach ($payments as &$p) $p['tenant_id'] = (int)$p['tenant_id'];

        try {
            $s = db()->query(
                'SELECT hero_title, hero_subtitle, about_us,
                        contact_email, contact_phone, contact_address, contact_hours,
                        contact_facebook, contact_instagram
                 FROM landing_config WHERE config_id = 1'
            );
            $row = $s->fetch();
            $landing = $row
                ? [
                    'hero_title' => $row['hero_title'], 'hero_sub' => $row['hero_subtitle'],
                    'about_us' => $row['about_us'], 'contact_email' => $row['contact_email'],
                    'contact_phone' => $row['contact_phone'], 'contact_address' => $row['contact_address'],
                    'contact_hours' => $row['contact_hours'], 'contact_facebook' => $row['contact_facebook'],
                    'contact_instagram' => $row['contact_instagram']
                ]
                : [
                    'hero_title' => 'Student Housing & Maintenance Portal',
                    'hero_sub' => '', 'about_us' => '', 'contact_email' => '',
                    'contact_phone' => '', 'contact_address' => '', 'contact_hours' => '',
                    'contact_facebook' => '', 'contact_instagram' => ''
                ];
        } catch (Exception $e) {
            $landing = [
                'hero_title' => 'Student Housing & Maintenance Portal',
                'hero_sub' => '', 'about_us' => '', 'contact_email' => '',
                'contact_phone' => '', 'contact_address' => '', 'contact_hours' => '',
                'contact_facebook' => '', 'contact_instagram' => ''
            ];
        }

        $audit = [];
        if (in_array($me['role'], ['superadmin', 'system_admin'], true)) {
            $s = db()->query(
                'SELECT a.log_id AS id, a.user_id, a.action, a.details,
                        a.log_timestamp AS created_at,
                        u.full_name AS user_name, u.user_code
                 FROM audit_log a JOIN users u ON a.user_id = u.user_id
                 ORDER BY a.log_timestamp DESC LIMIT 500'
            );
            $audit = $s->fetchAll();
            foreach ($audit as &$x) $x['user_id'] = (int)$x['user_id'];
        }

        $s = db()->prepare('SELECT COUNT(*) c FROM support_messages WHERE receiver_id = ? AND is_read = 0');
        $s->execute([$me['user_id']]);
        $unread = (int)$s->fetch()['c'];

        $s = db()->prepare('SELECT COUNT(*) c FROM notifications WHERE user_id = ? AND is_read = 0');
        $s->execute([$me['user_id']]);
        $unreadNotif = (int)$s->fetch()['c'];

        $deposits = [];
        if ($isCtrl) {
            $s = db()->query(
                'SELECT tenant_id,
                    COALESCE(SUM(CASE WHEN payment_type="deposit" AND status="PAID" THEN amount ELSE 0 END), 0) -
                    COALESCE(SUM(CASE WHEN payment_type="deposit_used" AND status="PAID" THEN amount ELSE 0 END), 0)
                    AS balance
                 FROM payments GROUP BY tenant_id'
            );
            while ($row = $s->fetch()) {
                $deposits[(string)(int)$row['tenant_id']] = (float)$row['balance'];
            }
        } else {
            $deposits[(string)(int)$me['user_id']] = get_deposit_balance($me['user_id']);
        }

        $pendingPayments = [];
        if ($isCtrl) {
            $s = db()->query(
                'SELECT p.payment_id AS id, p.tenant_id, p.bill_id, p.amount,
                        p.payment_method AS method, p.reference_number AS reference,
                        p.description, p.payment_type, p.payment_date, p.paid_at AS created_at,
                        u.full_name AS tenant_name, u.user_code AS tenant_code
                 FROM payments p JOIN users u ON p.tenant_id = u.user_id
                 WHERE p.status = "PENDING" ORDER BY p.paid_at ASC'
            );
            $pendingPayments = $s->fetchAll();
            foreach ($pendingPayments as &$p) $p['tenant_id'] = (int)$p['tenant_id'];
        }

        $myOpenTickets = 0;
        if ($isRepairman) {
            foreach ($repairs as $r) {
                if ($r['assigned_to'] == $me['user_id']
                    && $r['status'] !== 'RESOLVED' && $r['status'] !== 'CANCELLED') {
                    $myOpenTickets++;
                }
            }
        }

        ok([
            'rooms'                => $rooms,
            'applications'         => $apps,
            'bills'                => $bills,
            'repairs'              => $repairs,
            'payments'             => $payments,
            'landing'              => $landing,
            'audit'                => $audit,
            'unread'               => $unread,
            'unread_notifications' => $unreadNotif,
            'deposits'             => $deposits,
            'pending_payments'     => $pendingPayments,
            'staff_list'           => $staffList,
            'disabled_users'       => $disabledUsers,
            'my_open_tickets'      => $myOpenTickets,
            'server_time'          => date('Y-m-d H:i:s')
        ]);
        break;
    }

    /* ============================================================
     * UNKNOWN ACTION
     * ============================================================ */
    default:
        fail('Unknown action: ' . htmlspecialchars($action), 404);
    }
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Server error: ' . $e->getMessage()]);
    exit;
} catch (Error $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'PHP error: ' . $e->getMessage()]);
    exit;
}