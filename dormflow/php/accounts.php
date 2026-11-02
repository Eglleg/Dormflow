<?php
/**
 * ============================================================
 * DormFlow — Administrator Account Management
 * ------------------------------------------------------------
 * There is NO public registration. Every account is created here, by an
 * authorized administrator, and every rule is enforced on the server:
 *
 *   Tenant        created by Dorm Admin or Superadmin
 *   Repairman     created by System Admin or Superadmin
 *   Dorm Admin    created by System Admin or Superadmin
 *   System Admin  created by Superadmin only
 *   Superadmin    created by an existing Superadmin (the first one is
 *                 provisioned by php/bootstrap_superadmin.php)
 *
 * Actions (all go through index.php?action=...):
 *   accounts_list            GET   search / filter the accounts you may manage
 *   accounts_create          POST  create an account (System ID is generated here)
 *   accounts_reset_password  POST  issue a new one-time temporary password
 *   accounts_history         GET   creation / approval / audit history of one account
 *
 * Approving, rejecting, unlocking, suspending and reinstating keep using the
 * existing actions (auth_approve, auth_reject, auth_unlock_account,
 * user_suspend, user_reinstate) with their existing permissions.
 * ============================================================
 */

require_once __DIR__ . '/db.php';

function acct_admin_roles(): array { return ['dorm_admin', 'system_admin', 'superadmin']; }

function acct_dispatch(string $action): void {
    $map = [
        'accounts_list'           => fn() => acct_list(require_role(acct_admin_roles())),
        'accounts_create'         => fn() => acct_create(require_role(acct_admin_roles())),
        'accounts_reset_password' => fn() => acct_reset_password(require_role(acct_admin_roles())),
        'accounts_history'        => fn() => acct_history(require_role(acct_admin_roles())),
    ];
    if (!isset($map[$action])) return;

    if (in_array($action, ['accounts_create', 'accounts_reset_password'], true)
        && ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        header('Allow: POST');
        fail('Method not allowed.', 405);
    }
    try {
        $map[$action]();
    } catch (DfFail $e) {
        fail($e->getMessage(), $e->getCode() >= 400 && $e->getCode() < 600 ? $e->getCode() : 400);
    } catch (Throwable $e) {
        error_log('DormFlow accounts error [' . $action . ']: ' . $e->getMessage());
        fail(is_local_request() ? ('Server error: ' . $e->getMessage()) : 'Server error. Please try again.', 500);
    }
    exit;
}

/** Same unlock rule the existing auth_unlock_account action uses. */
function acct_can_unlock(string $myRole, string $targetRole): bool {
    $matrix = [
        'superadmin'   => ['superadmin', 'system_admin', 'dorm_admin', 'tenant', 'repairman'],
        'system_admin' => ['dorm_admin', 'tenant', 'repairman'],
        'dorm_admin'   => ['tenant', 'repairman'],
    ];
    return in_array($targetRole, $matrix[$myRole] ?? [], true);
}

/** Loads an account the caller is allowed to manage, or throws 404 (same answer for "missing" and "not yours"). */
function acct_load_managed(array $me, int $id, bool $forUpdate = false): array {
    if ($id < 1) throw new DfFail('Invalid user ID', 400);
    $s = db()->prepare('SELECT * FROM users WHERE user_id = ?' . ($forUpdate ? ' FOR UPDATE' : ''));
    $s->execute([$id]);
    $u = $s->fetch();
    if (!$u || !in_array($u['role'], creatable_roles($me['role']), true) || strpos((string)$u['user_code'], 'DELETED-') === 0) {
        throw new DfFail('Account not found', 404);
    }
    return $u;
}

/* ------------------------------------------------------------
 * LIST
 * ------------------------------------------------------------ */
function acct_list(array $me): void {
    auto_void_expired();
    $roles = creatable_roles($me['role']);
    $in = implode(',', array_fill(0, count($roles), '?'));
    $where = ["u.role IN ($in)", "u.user_code NOT LIKE 'DELETED-%'"];
    $args = $roles;

    $q = trim((string)p('q', ''));
    if ($q !== '') {
        $like = '%' . addcslashes(mb_substr($q, 0, 60), '%_\\') . '%';
        $where[] = '(u.user_code LIKE ? OR u.full_name LIKE ?)';
        array_push($args, $like, $like);
    }
    // Role and status accept one or several values ("approved,pending_approval"); every value is checked and bound.
    $csv = function (string $name): array {
        $v = array_values(array_unique(array_filter(array_map('trim', explode(',', (string)p($name, ''))), 'strlen')));
        if (count($v) > 12) throw new DfFail('Too many values in the ' . $name . ' filter', 422);
        return $v;
    };
    $roleList = $csv('role');
    if ($roleList) {
        foreach ($roleList as $r) if (!in_array($r, $roles, true)) throw new DfFail('Invalid role filter', 422);
        $where[] = 'u.role IN (' . implode(',', array_fill(0, count($roleList), '?')) . ')'; array_push($args, ...$roleList);
    }
    $statusList = $csv('status');
    if ($statusList) {
        foreach ($statusList as $s) {
            if (!in_array($s, ['pending_approval', 'approved', 'rejected', 'expired', 'suspended', 'voided'], true)) throw new DfFail('Invalid status filter', 422);
        }
        $where[] = 'u.status IN (' . implode(',', array_fill(0, count($statusList), '?')) . ')'; array_push($args, ...$statusList);
    }

    $page = max(1, (int)p('page', 1));
    $size = (int)ACCOUNTS_PAGE_SIZE;
    $off  = ($page - 1) * $size;
    $w = implode(' AND ', $where);

    $c = db()->prepare("SELECT COUNT(*) FROM users u WHERE $w");
    $c->execute($args);
    $total = (int)$c->fetchColumn();

    $s = db()->prepare(
        "SELECT u.user_id, u.user_code, u.full_name, u.role, u.specialty, u.status, u.registered_at,
                u.approved_at, u.expires_at, u.disabled_until, u.failed_login_count, u.must_change_password,
                u.warning_count, u.suspended_reason, c.full_name AS creator_name, c.user_code AS creator_code,
                a.full_name AS approver_name
         FROM users u
         LEFT JOIN users c ON c.user_id = u.created_by
         LEFT JOIN users a ON a.user_id = u.approved_by
         WHERE $w
         ORDER BY u.registered_at DESC, u.user_id DESC
         LIMIT $size OFFSET $off"
    );
    $s->execute($args);

    $now = time();
    $items = [];
    foreach ($s->fetchAll() as $u) {
        $isMe   = (int)$u['user_id'] === (int)$me['user_id'];
        $locked = !empty($u['disabled_until']) && strtotime($u['disabled_until']) > $now;
        $items[] = [
            'id' => (int)$u['user_id'], 'code' => $u['user_code'], 'name' => $u['full_name'],
            'role' => $u['role'], 'specialty' => $u['specialty'], 'status' => $u['status'],
            'created_at' => $u['registered_at'], 'created_by' => $u['creator_name'],
            'created_by_code' => $u['creator_code'],
            'approved_at' => $u['approved_at'], 'approved_by' => $u['approver_name'],
            'expires_at' => $u['expires_at'], 'locked' => $locked,
            'must_change_password' => (int)$u['must_change_password'] === 1,
            'warning_count' => (int)$u['warning_count'], 'suspended_reason' => $u['suspended_reason'],
            'can_approve' => !$isMe && $u['status'] === 'pending_approval' && can_approve($me['role'], $u['role']),
            'can_reset'   => !$isMe && in_array($u['status'], ['approved', 'pending_approval'], true) && can_create_account($me['role'], $u['role']),
            'can_unlock'  => !$isMe && $locked && acct_can_unlock($me['role'], $u['role']),
            'can_suspend' => $me['role'] === 'superadmin' && !$isMe && $u['status'] === 'approved'
                             && in_array($u['role'], ['tenant', 'repairman', 'system_admin', 'dorm_admin'], true),
            'can_reinstate' => $me['role'] === 'superadmin' && $u['status'] === 'suspended',
        ];
    }

    ok([
        'accounts' => $items, 'total' => $total, 'page' => $page, 'page_size' => $size,
        'creatable_roles' => $roles,
        'specialties' => repairman_specialties(),
    ]);
}

/* ------------------------------------------------------------
 * CREATE
 * ------------------------------------------------------------ */
function acct_create(array $me): void {
    if (!rate_limit('acct_create:' . (int)$me['user_id'], 30, 300)) {
        throw new DfFail('Too many accounts created in a short time. Please wait a few minutes.', 429);
    }

    // Role comes from the request, but WHETHER this administrator may create it is decided here.
    $role = (string)p('role', '');
    if (!in_array($role, ['tenant', 'repairman', 'dorm_admin', 'system_admin', 'superadmin'], true)) {
        throw new DfFail('Invalid role', 422);
    }
    if (!can_create_account($me['role'], $role)) {
        log_audit($me['user_id'], 'ACCOUNT_DENIED', "{$me['role']} tried to create a $role account");
        throw new DfFail('You are not allowed to create this type of account.', 403);
    }

    $name = trim((string)p('name', ''));
    if ($err = validate_name($name)) throw new DfFail($err, 422);

    $specialty = null;
    if ($role === 'repairman') {
        $specialty = (string)p('specialty', '');
        if (!array_key_exists($specialty, repairman_specialties())) {
            throw new DfFail('Please choose the repairman specialty (Electrical, Plumbing, Air Conditioning, Carpentry or Other).', 422);
        }
    }

    // Initial password: typed by the administrator (policy-checked) or generated by the server.
    $typed = (string)p('password', '');
    $generated = $typed === '';
    $plain = $generated ? generate_temp_password() : $typed;
    if (!$generated && ($err = validate_password_policy($plain))) throw new DfFail($err, 422);
    $hash = hash_password($plain);

    // Creating an account does not skip approval: it starts as pending_approval with the usual
    // waiting period. The creator holds approval authority for the role they create, so they may
    // approve straight away; that is recorded as a normal, separate approval event.
    $approveNow = in_array(strtolower((string)p('approve_now', '')), ['1', 'true', 'yes', 'on'], true);
    if ($approveNow && !can_approve($me['role'], $role)) {
        throw new DfFail('You are not allowed to approve this type of account.', 403);
    }

    $created = df_tx_raw(function (PDO $pdo) use ($me, $role, $name, $hash, $specialty, $approveNow) {
        if ($role === 'superadmin') {
            // Lock the existing superadmin rows so two requests cannot both pass the limit.
            $c = $pdo->query("SELECT user_id FROM users WHERE role = 'superadmin'
                              AND status IN ('approved','pending_approval','suspended') FOR UPDATE");
            if (count($c->fetchAll()) >= SUPERADMIN_LIMIT) {
                throw new DfFail('The Superadmin limit (' . SUPERADMIN_LIMIT . ') has been reached.', 409);
            }
        }

        $pdo->prepare(
            "INSERT INTO users (user_code, full_name, password, role, status, expires_at, last_seen, is_online,
                                created_by, must_change_password)
             VALUES (?, ?, ?, ?, 'pending_approval', DATE_ADD(NOW(), INTERVAL " . (int)APPROVAL_VOID_DAYS . " DAY), NOW(), 0, ?, 1)"
        )->execute(['TMP-' . bin2hex(random_bytes(8)), $name, $hash, $role, (int)$me['user_id']]);
        $newId = (int)$pdo->lastInsertId();

        // System ID = role prefix + database sequence. AUTO_INCREMENT never repeats and user_code has a
        // UNIQUE key; the loop below skips a number only if a legacy row already holds that exact ID.
        $code = null;
        for ($i = 0; $i < 1000 && $code === null; $i++) {
            $try = build_system_id($role, $newId + $i);
            $chk = $pdo->prepare('SELECT COUNT(*) FROM users WHERE user_code = ?');
            $chk->execute([$try]);
            if ((int)$chk->fetchColumn() === 0) $code = $try;
        }
        if ($code === null) throw new DfFail('Could not generate a unique System ID. Please try again.', 500);
        $pdo->prepare('UPDATE users SET user_code = ? WHERE user_id = ?')->execute([$code, $newId]);

        if ($specialty !== null) {
            $pdo->prepare('UPDATE users SET specialty = ? WHERE user_id = ?')->execute([$specialty, $newId]);
        }
        if ($approveNow) {
            $pdo->prepare("UPDATE users SET status = 'approved', approved_at = NOW(), approved_by = ?, expires_at = NULL
                           WHERE user_id = ?")->execute([(int)$me['user_id'], $newId]);
        }
        $row = $pdo->prepare('SELECT user_id, user_code, full_name, role, status, expires_at FROM users WHERE user_id = ?');
        $row->execute([$newId]);
        return $row->fetch();
    });

    $newId = (int)$created['user_id'];
    $code  = $created['user_code'];

    // Approval history: record the request, and the approval if the creator approved at once.
    try {
        require_once __DIR__ . '/enhancements.php';
        approval_sync();
        if ($approveNow) approval_record_decision('account', $newId, 'approved', (int)$me['user_id'], null, 'approved');
    } catch (Throwable $e) { error_log('DormFlow accounts approval history: ' . $e->getMessage()); }

    log_audit($me['user_id'], 'ACCOUNT_CREATE',
        "Created $role account {$created['full_name']} ($code)" . ($approveNow ? ' and approved it' : ', pending approval'));
    if ($approveNow) {
        log_audit($me['user_id'], 'APPROVE', "Approved {$created['full_name']} ($code) at creation");
    }

    // Tell the other administrators who can approve this account (same text auth_pending uses).
    if (!$approveNow) {
        $msg = sprintf('Pending account #%d (%s): %s — role %s is awaiting approval.', $newId, $code, $created['full_name'], $role);
        $roles = approval_roles_for($role);
        if ($roles) {
            $in = implode(',', array_fill(0, count($roles), '?'));
            $q = db()->prepare("SELECT user_id FROM users WHERE status = 'approved' AND role IN ($in) AND user_id <> ?");
            $q->execute(array_merge($roles, [(int)$me['user_id']]));
            foreach ($q->fetchAll() as $a) {
                push_notification((int)$a['user_id'], 'approval', 'Account Approval Required', $msg, 'approvals');
            }
        }
    }

    ok([
        'account' => [
            'id' => $newId, 'code' => $code, 'name' => $created['full_name'], 'role' => $role,
            'status' => $created['status'], 'expires_at' => $created['expires_at'],
            'approver_label' => approver_label($role),
        ],
        // Shown to the administrator exactly once so it can be handed over securely.
        'initial_password' => $generated ? $plain : null,
        'must_change_password' => true,
    ]);
}

/* ------------------------------------------------------------
 * RESET PASSWORD (administrator issues a one-time temporary password)
 * ------------------------------------------------------------ */
function acct_reset_password(array $me): void {
    $id = (int)p('id');
    $u = acct_load_managed($me, $id);
    if ((int)$u['user_id'] === (int)$me['user_id']) throw new DfFail('Use the Forgot Password or profile page for your own password.', 403);
    if (!can_create_account($me['role'], $u['role'])) throw new DfFail('You are not allowed to reset this account.', 403);
    if (!in_array($u['status'], ['approved', 'pending_approval'], true)) throw new DfFail('Only active or pending accounts can be reset.', 409);
    if (!rate_limit('acct_reset:' . (int)$me['user_id'], 20, 300)) throw new DfFail('Too many resets. Please wait a few minutes.', 429);

    $plain = generate_temp_password();
    db()->prepare('UPDATE users SET password = ?, must_change_password = 1, failed_login_count = 0, disabled_until = NULL
                   WHERE user_id = ?')->execute([hash_password($plain), $id]);

    log_audit($me['user_id'], 'PASSWORD_ADMIN_RESET', "Issued a temporary password for {$u['full_name']} ({$u['user_code']})");
    push_notification($id, 'system', 'Password Reset by Administrator',
        'An administrator issued you a temporary password. You will be asked to choose a new one when you sign in.', 'dashboard');
    ok(['code' => $u['user_code'], 'name' => $u['full_name'], 'initial_password' => $plain]);
}

/* ------------------------------------------------------------
 * HISTORY (creation, approval and security events of one account)
 * ------------------------------------------------------------ */
function acct_history(array $me): void {
    $u = acct_load_managed($me, (int)p('id'));
    $creator = null;
    if ($u['created_by']) {
        $s = db()->prepare('SELECT full_name, user_code FROM users WHERE user_id = ?');
        $s->execute([(int)$u['created_by']]);
        $creator = $s->fetch() ?: null;
    }
    $approver = null;
    if ($u['approved_by']) {
        $s = db()->prepare('SELECT full_name, user_code FROM users WHERE user_id = ?');
        $s->execute([(int)$u['approved_by']]);
        $approver = $s->fetch() ?: null;
    }

    $like = '%(' . addcslashes($u['user_code'], '%_\\') . ')%';
    $s = db()->prepare(
        "SELECT l.action, l.details, l.log_timestamp AS at, a.full_name AS actor_name, a.user_code AS actor_code
         FROM audit_log l LEFT JOIN users a ON a.user_id = l.user_id
         WHERE l.user_id = ? OR l.details LIKE ?
         ORDER BY l.log_id DESC LIMIT 40"
    );
    $s->execute([(int)$u['user_id'], $like]);

    ok([
        'account' => [
            'id' => (int)$u['user_id'], 'code' => $u['user_code'], 'name' => $u['full_name'], 'role' => $u['role'],
            'status' => $u['status'], 'created_at' => $u['registered_at'],
            'created_by' => $creator ? $creator['full_name'] . ' (' . $creator['user_code'] . ')' : null,
            'approved_at' => $u['approved_at'],
            'approved_by' => $approver ? $approver['full_name'] . ' (' . $approver['user_code'] . ')' : null,
            'rules_accepted_at' => $u['rules_accepted_at'] ?? null,
            'password_changed_at' => $u['password_changed_at'] ?? null,
        ],
        'events' => $s->fetchAll(),
    ]);
}
