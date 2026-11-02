<?php
/**
 * ============================================================
 * DormFlow — Enhancements (approval history, tenant notes,
 * event-based inspections, maintenance workflow)
 * ------------------------------------------------------------
 * Loaded by index.php. enh_dispatch($action) handles its own
 * actions and exits; unknown actions fall through to index.php.
 *
 * Rules followed everywhere in this file:
 *   - prepared statements only
 *   - permissions checked on the server (require_role + per-record checks)
 *   - history tables are append-only: there is NO update/delete path
 *   - fail() is never called inside a transaction; EnhError is thrown
 *     instead and converted to a JSON error after rollback
 * ============================================================
 */

require_once __DIR__ . '/db.php';

class EnhError extends Exception {}

/* ============================================================
 * Small helpers
 * ============================================================ */

if (!function_exists('mb_strlen')) { function mb_strlen($s) { return strlen((string)$s); } }

function enh_tx(callable $fn) {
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

function enh_err(string $msg, int $code = 400): EnhError { return new EnhError($msg, $code); }

/** Reason text. Required => at least 3 characters. */
function enh_reason(bool $required = true): ?string {
    $r = trim((string)p('reason', ''));
    if ($required && mb_strlen($r) < 3) throw enh_err('A reason of at least 3 characters is required.', 422);
    if (mb_strlen($r) > 500) throw enh_err('Reason is too long (max 500 characters).', 422);
    return $r === '' ? null : $r;
}
/** Optional reason that never throws (used by legacy handlers). */
function enh_optional_reason(): ?string {
    $r = trim((string)p('reason', ''));
    return $r === '' ? null : mb_substr($r, 0, 500);
}

function enh_date($v): ?string {
    if ($v === null || $v === '') return null;
    $d = DateTime::createFromFormat('Y-m-d', (string)$v);
    if (!$d || $d->format('Y-m-d') !== (string)$v) throw enh_err('Invalid date (use YYYY-MM-DD).', 422);
    return $d->format('Y-m-d');
}

function enh_paging(): array {
    $page = max(1, (int)p('page', 1));
    $per  = min(100, max(1, (int)p('per_page', 20)));
    return [$page, $per, ($page - 1) * $per];
}

function enh_admin_roles(): array { return ['superadmin', 'system_admin', 'dorm_admin']; }

function enh_user_name(?int $id): ?string {
    if (!$id) return null;
    $s = db()->prepare('SELECT full_name FROM users WHERE user_id = ?');
    $s->execute([$id]);
    $r = $s->fetch();
    return $r ? $r['full_name'] : null;
}

/* ============================================================
 * MIGRATIONS (idempotent, non-destructive)
 * ============================================================ */

function enh_col_exists(string $table, string $col): bool {
    $s = db()->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS
                        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
    $s->execute([$table, $col]);
    return (int)$s->fetchColumn() > 0;
}
function enh_add_col(string $table, string $col, string $def): void {
    try { if (!enh_col_exists($table, $col)) db()->exec("ALTER TABLE `$table` ADD COLUMN `$col` $def"); }
    catch (Throwable $e) { error_log("DormFlow migration add $table.$col: " . $e->getMessage()); }
}
/** Rewrites an ENUM only when $needle is not yet part of its definition. Existing values are kept. */
function enh_extend_enum(string $table, string $col, string $needle, string $fullDef): void {
    try {
        $row = db()->query("SHOW COLUMNS FROM `$table` LIKE '$col'")->fetch();
        if ($row && stripos((string)$row['Type'], $needle) === false) {
            db()->exec("ALTER TABLE `$table` MODIFY `$col` $fullDef");
        }
    } catch (Throwable $e) { error_log("DormFlow migration enum $table.$col: " . $e->getMessage()); }
}
function enh_create(string $table, string $sql): void {
    try {
        if (db()->query("SHOW TABLES LIKE '$table'")->fetch()) return;
        db()->exec($sql);
    } catch (Throwable $e) { error_log("DormFlow migration create $table: " . $e->getMessage()); }
}

function enh_fk_exists(string $table, string $name): bool {
    $s = db()->prepare("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
                        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ?
                          AND CONSTRAINT_TYPE = 'FOREIGN KEY'");
    $s->execute([$table, $name]);
    return (int)$s->fetchColumn() > 0;
}
/** Adds one foreign key. Nullable columns first have orphaned values cleared so the constraint can be created. */
function enh_add_fk(string $table, string $name, string $col, string $refTable, string $refCol, string $onDelete): void {
    try {
        if (enh_fk_exists($table, $name)) return;
        if ($onDelete === 'SET NULL') {
            db()->exec("UPDATE `$table` SET `$col` = NULL WHERE `$col` IS NOT NULL AND `$col` NOT IN (SELECT `$refCol` FROM `$refTable`)");
        }
        db()->exec("ALTER TABLE `$table` ADD CONSTRAINT `$name` FOREIGN KEY (`$col`) REFERENCES `$refTable`(`$refCol`) ON DELETE $onDelete ON UPDATE CASCADE");
    } catch (Throwable $e) { error_log("DormFlow migration FK $name: " . $e->getMessage()); }
}
function enh_add_foreign_keys(): void {
    // fk_mh_actor is created last, so its presence means this whole set was already attempted.
    try { if (enh_fk_exists('maintenance_history', 'fk_mh_actor')) return; } catch (Throwable $e) { return; }
    $fks = [
        ['payments',              'fk_pay_submitter',  'submitted_by', 'users',    'user_id',    'SET NULL'],
        ['payments',              'fk_pay_confirmer',  'confirmed_by', 'users',    'user_id',    'SET NULL'],
        ['payment_approvals',     'fk_pa_payment',     'payment_id',   'payments', 'payment_id', 'CASCADE'],
        ['payment_approvals',     'fk_pa_approver',    'approver_id',  'users',    'user_id',    'RESTRICT'],
        ['approval_requests',     'fk_ar_applicant',   'applicant_id', 'users',    'user_id',    'SET NULL'],
        ['approval_requests',     'fk_ar_decider',     'decided_by',   'users',    'user_id',    'SET NULL'],
        ['approval_history',      'fk_ah_actor',       'actor_id',     'users',    'user_id',    'SET NULL'],
        ['tenant_notes',          'fk_tn_tenant',      'tenant_id',    'users',    'user_id',    'RESTRICT'],
        ['tenant_notes',          'fk_tn_author',      'author_id',    'users',    'user_id',    'RESTRICT'],
        ['tenant_notes',          'fk_tn_archiver',    'archived_by',  'users',    'user_id',    'SET NULL'],
        ['tenant_note_revisions', 'fk_tnr_actor',      'actor_id',     'users',    'user_id',    'RESTRICT'],
        ['room_inspections',      'fk_ri_repair',      'repair_id',    'repairs',  'ticket_id',  'SET NULL'],
        ['room_inspections',      'fk_ri_inspector',   'inspector_id', 'users',    'user_id',    'RESTRICT'],
        ['inspection_results',    'fk_ir_item',        'item_code',    'inspection_checklist_items', 'item_code', 'RESTRICT'],
        ['repair_ratings',        'fk_rr_ticket',      'ticket_id',    'repairs',  'ticket_id',  'CASCADE'],
        ['repair_ratings',        'fk_rr_tenant',      'tenant_id',    'users',    'user_id',    'CASCADE'],
        ['repair_ratings',        'fk_rr_repairman',   'repairman_id', 'users',    'user_id',    'CASCADE'],
        ['maintenance_history',   'fk_mh_room',        'room_id',      'rooms',    'room_id',    'SET NULL'],
        ['maintenance_history',   'fk_mh_actor',       'actor_id',     'users',    'user_id',    'SET NULL'],
    ];
    foreach ($fks as $f) enh_add_fk(...$f);
}

/** Declares the two user references that were added without a constraint (suspended_by, resolved_by). */
function enh_add_user_reference_foreign_keys(): void {
    try { if (enh_fk_exists('user_warnings', 'fk_uw_resolver')) return; } catch (Throwable $e) { return; }
    enh_add_fk('users',         'fk_users_suspender', 'suspended_by', 'users', 'user_id', 'SET NULL');
    enh_add_fk('user_warnings', 'fk_uw_resolver',     'resolved_by',  'users', 'user_id', 'SET NULL');
}

function enh_run_migrations(): void {
    static $ran = false;
    if ($ran) return;
    $ran = true;

    // --- status vocabularies (old values are preserved) ---
    enh_extend_enum('users', 'status', 'expired',
        "ENUM('pending_approval','approved','voided','rejected','expired','suspended') NOT NULL DEFAULT 'pending_approval'");
    // Superadmin account suspension: status 'suspended' + who/when/why.
    enh_extend_enum('users', 'status', 'suspended',
        "ENUM('pending_approval','approved','voided','rejected','expired','suspended') NOT NULL DEFAULT 'pending_approval'");
    enh_add_col('users', 'suspended_reason', 'VARCHAR(255) DEFAULT NULL');
    enh_add_col('users', 'suspended_at',     'DATETIME DEFAULT NULL');
    enh_add_col('users', 'suspended_by',     'INT DEFAULT NULL');
    // Three-strikes warnings + rules agreement given at registration.
    // One ALTER (one table rebuild) for all three columns, and give up quickly instead of hanging on a table lock.
    try {
        $need = [];
        foreach (['warning_count' => 'INT NOT NULL DEFAULT 0',
                  'rules_accepted_at' => 'DATETIME DEFAULT NULL',
                  'rules_version' => 'INT DEFAULT NULL'] as $c => $def) {
            if (!enh_col_exists('users', $c)) $need[] = "ADD COLUMN `$c` $def";
        }
        if ($need) {
            db()->exec('SET SESSION lock_wait_timeout = 10');
            db()->exec('ALTER TABLE `users` ' . implode(', ', $need));
        }
    } catch (Throwable $e) { error_log('DormFlow migration users warnings: ' . $e->getMessage()); }
    enh_create('user_warnings', "CREATE TABLE `user_warnings` (
        `warning_id`  INT AUTO_INCREMENT PRIMARY KEY,
        `user_id`     INT NOT NULL,
        `issued_by`   INT DEFAULT NULL,
        `reason`      VARCHAR(255) NOT NULL,
        `status`      ENUM('active','removed','cleared') NOT NULL DEFAULT 'active',
        `issued_at`   DATETIME DEFAULT CURRENT_TIMESTAMP,
        `resolved_at` DATETIME DEFAULT NULL,
        `resolved_by` INT DEFAULT NULL,
        INDEX `idx_uw_user` (`user_id`, `status`),
        CONSTRAINT `fk_uw_user`   FOREIGN KEY (`user_id`)   REFERENCES `users`(`user_id`) ON DELETE CASCADE  ON UPDATE CASCADE,
        CONSTRAINT `fk_uw_issuer` FOREIGN KEY (`issued_by`) REFERENCES `users`(`user_id`) ON DELETE SET NULL ON UPDATE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // repairs.status is simplified to 4 values further below (after maintenance_history exists).

    // --- extra columns on existing tables ---
    enh_add_col('repairs', 'work_performed', 'TEXT DEFAULT NULL');
    enh_add_col('repairs', 'resolved_at',    'DATETIME DEFAULT NULL');
    enh_add_col('rooms', 'inspection_hold',  'TINYINT(1) NOT NULL DEFAULT 0');
    enh_add_col('rooms', 'hold_reason',      'VARCHAR(255) DEFAULT NULL');
    enh_add_col('rooms', 'hold_set_at',      'DATETIME DEFAULT NULL');
    enh_add_col('rooms', 'building',         'VARCHAR(60) DEFAULT NULL');

    $firstApproval = false; $firstMaint = false;
    try {
        $firstApproval = !db()->query("SHOW TABLES LIKE 'approval_requests'")->fetch();
        $firstMaint    = !db()->query("SHOW TABLES LIKE 'maintenance_history'")->fetch();
    } catch (Throwable $e) {}

    // --- approval history ---
    enh_create('approval_requests', "CREATE TABLE `approval_requests` (
        `request_id`         INT AUTO_INCREMENT PRIMARY KEY,
        `request_type`       ENUM('account','application') NOT NULL,
        `subject_id`         INT NOT NULL,
        `applicant_id`       INT DEFAULT NULL,
        `applicant_name`     VARCHAR(120) NOT NULL,
        `applicant_code`     VARCHAR(50) DEFAULT NULL,
        `applicant_role`     VARCHAR(20) NOT NULL,
        `detail`             VARCHAR(255) DEFAULT NULL,
        `status`             ENUM('pending','approved','rejected','expired','voided') NOT NULL DEFAULT 'pending',
        `cycle`              INT NOT NULL DEFAULT 1,
        `submitted_at`       DATETIME NOT NULL,
        `expires_at`         DATETIME DEFAULT NULL,
        `expired_at`         DATETIME DEFAULT NULL,
        `expiry_detected_at` DATETIME DEFAULT NULL,
        `decided_by`         INT DEFAULT NULL,
        `decided_at`         DATETIME DEFAULT NULL,
        `decision_reason`    VARCHAR(500) DEFAULT NULL,
        `created_at`         DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY `uq_ar_subject` (`request_type`, `subject_id`),
        INDEX `idx_ar_status` (`status`),
        INDEX `idx_ar_submitted` (`submitted_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    enh_create('approval_history', "CREATE TABLE `approval_history` (
        `history_id`  INT AUTO_INCREMENT PRIMARY KEY,
        `request_id`  INT NOT NULL,
        `action`      VARCHAR(30) NOT NULL,
        `from_status` VARCHAR(20) DEFAULT NULL,
        `to_status`   VARCHAR(20) NOT NULL,
        `actor_id`    INT DEFAULT NULL,
        `reason`      VARCHAR(500) DEFAULT NULL,
        `event_key`   VARCHAR(60) DEFAULT NULL,
        `created_at`  DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY `uq_ah_event` (`request_id`, `event_key`),
        INDEX `idx_ah_request` (`request_id`),
        CONSTRAINT `fk_ah_request` FOREIGN KEY (`request_id`)
            REFERENCES `approval_requests`(`request_id`) ON DELETE RESTRICT ON UPDATE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // --- tenant notes ---
    enh_create('tenant_notes', "CREATE TABLE `tenant_notes` (
        `note_id`        INT AUTO_INCREMENT PRIMARY KEY,
        `tenant_id`      INT NOT NULL,
        `author_id`      INT NOT NULL,
        `category`       ENUM('general','conduct','communication','property_care','follow_up') NOT NULL DEFAULT 'general',
        `body`           TEXT NOT NULL,
        `status`         ENUM('active','archived') NOT NULL DEFAULT 'active',
        `revision_count` INT NOT NULL DEFAULT 1,
        `created_at`     DATETIME DEFAULT CURRENT_TIMESTAMP,
        `updated_at`     DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        `archived_at`    DATETIME DEFAULT NULL,
        `archived_by`    INT DEFAULT NULL,
        INDEX `idx_tn_tenant` (`tenant_id`, `status`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    enh_create('tenant_note_revisions', "CREATE TABLE `tenant_note_revisions` (
        `revision_id`  INT AUTO_INCREMENT PRIMARY KEY,
        `note_id`      INT NOT NULL,
        `revision_no`  INT NOT NULL,
        `action`       ENUM('created','edited','archived','restored') NOT NULL,
        `category`     VARCHAR(20) NOT NULL,
        `body`         TEXT NOT NULL,
        `reason`       VARCHAR(500) DEFAULT NULL,
        `actor_id`     INT NOT NULL,
        `created_at`   DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY `uq_tnr` (`note_id`, `revision_no`),
        CONSTRAINT `fk_tnr_note` FOREIGN KEY (`note_id`)
            REFERENCES `tenant_notes`(`note_id`) ON DELETE RESTRICT ON UPDATE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // --- inspections ---
    enh_create('inspection_checklist_items', "CREATE TABLE `inspection_checklist_items` (
        `item_code`   VARCHAR(40) PRIMARY KEY,
        `label`       VARCHAR(120) NOT NULL,
        `is_critical` TINYINT(1) NOT NULL DEFAULT 0,
        `is_active`   TINYINT(1) NOT NULL DEFAULT 1,
        `sort_order`  INT NOT NULL DEFAULT 0
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $seed = [
        ['cleanliness',    'General cleanliness',                          0, 10],
        ['furniture',      'Bed, mattress and furniture condition',        0, 20],
        ['electrical',     'Lighting and electrical outlets',              1, 30],
        ['plumbing',       'Water supply and plumbing',                    0, 40],
        ['doors_security', 'Doors, locks, windows and security',           1, 50],
        ['leaks_mold',     'Visible leaks, dampness or mold',              1, 60],
        ['waste_pests',    'Waste disposal and pest concerns',             0, 70],
        ['fire_safety',    'Fire safety equipment and visible hazards',    1, 80],
    ];
    try {
        $ins = db()->prepare('INSERT IGNORE INTO inspection_checklist_items (item_code, label, is_critical, sort_order) VALUES (?,?,?,?)');
        foreach ($seed as $row) $ins->execute($row);
    } catch (Throwable $e) { error_log('DormFlow seed checklist: ' . $e->getMessage()); }

    enh_create('room_inspections', "CREATE TABLE `room_inspections` (
        `inspection_id`   INT AUTO_INCREMENT PRIMARY KEY,
        `room_id`         VARCHAR(50) NOT NULL,
        `inspection_type` ENUM('pre_occupancy','maintenance_request','follow_up','other') NOT NULL,
        `repair_id`       INT DEFAULT NULL,
        `reason`          VARCHAR(255) DEFAULT NULL,
        `status`          ENUM('in_progress','completed','cancelled') NOT NULL DEFAULT 'in_progress',
        `outcome`         ENUM('passed','minor_issues','critical_issue') DEFAULT NULL,
        `findings`        TEXT DEFAULT NULL,
        `inspector_id`    INT NOT NULL,
        `started_at`      DATETIME DEFAULT CURRENT_TIMESTAMP,
        `completed_at`    DATETIME DEFAULT NULL,
        INDEX `idx_ri_room` (`room_id`, `status`),
        INDEX `idx_ri_status` (`status`),
        CONSTRAINT `fk_ri_room` FOREIGN KEY (`room_id`)
            REFERENCES `rooms`(`room_id`) ON DELETE RESTRICT ON UPDATE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    enh_create('inspection_results', "CREATE TABLE `inspection_results` (
        `result_id`     INT AUTO_INCREMENT PRIMARY KEY,
        `inspection_id` INT NOT NULL,
        `item_code`     VARCHAR(40) NOT NULL,
        `item_label`    VARCHAR(120) NOT NULL,
        `is_critical`   TINYINT(1) NOT NULL DEFAULT 0,
        `result`        ENUM('pass','needs_attention','not_applicable') NOT NULL,
        `comment`       VARCHAR(500) DEFAULT NULL,
        UNIQUE KEY `uq_ir_item` (`inspection_id`, `item_code`),
        CONSTRAINT `fk_ir_inspection` FOREIGN KEY (`inspection_id`)
            REFERENCES `room_inspections`(`inspection_id`) ON DELETE RESTRICT ON UPDATE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // --- shared inspection / repair history (append-only) ---
    enh_create('repair_ratings', "CREATE TABLE `repair_ratings` (
        `rating_id`    INT AUTO_INCREMENT PRIMARY KEY,
        `ticket_id`    INT NOT NULL,
        `tenant_id`    INT NOT NULL,
        `repairman_id` INT NOT NULL,
        `rating`       TINYINT NOT NULL,
        `comment`      VARCHAR(500) DEFAULT NULL,
        `created_at`   DATETIME DEFAULT CURRENT_TIMESTAMP,
        `updated_at`   DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY `uq_rating_ticket` (`ticket_id`),
        INDEX `idx_rating_repairman` (`repairman_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    enh_create('maintenance_history', "CREATE TABLE `maintenance_history` (
        `history_id`  INT AUTO_INCREMENT PRIMARY KEY,
        `entity`      ENUM('inspection','repair','room') NOT NULL,
        `entity_id`   VARCHAR(50) NOT NULL,
        `room_id`     VARCHAR(50) DEFAULT NULL,
        `action`      VARCHAR(40) NOT NULL,
        `from_status` VARCHAR(40) DEFAULT NULL,
        `to_status`   VARCHAR(40) DEFAULT NULL,
        `actor_id`    INT DEFAULT NULL,
        `details`     TEXT DEFAULT NULL,
        `event_key`   VARCHAR(60) DEFAULT NULL,
        `created_at`  DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY `uq_mh_event` (`entity`, `entity_id`, `event_key`),
        INDEX `idx_mh_entity` (`entity`, `entity_id`),
        INDEX `idx_mh_room` (`room_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Existing tickets get one "submitted" history row so their timeline starts somewhere real (first run only).
    if ($firstMaint) try {
        db()->exec("INSERT IGNORE INTO maintenance_history
            (entity, entity_id, room_id, action, to_status, actor_id, details, event_key, created_at)
            SELECT 'repair', r.ticket_id, r.room_id, 'submitted', 'PENDING', r.reported_by,
                   'Existing ticket (history starts at migration; original report text is kept on the ticket).',
                   'submitted', r.created_at
            FROM repairs r");
    } catch (Throwable $e) { error_log('DormFlow backfill repair history: ' . $e->getMessage()); }

    // Import existing accounts/applications once; afterwards sync runs when approvals are used.
    if ($firstApproval) { try { approval_sync(); } catch (Throwable $e) { error_log('DormFlow approval backfill: ' . $e->getMessage()); } }

    // --- repair statuses: PENDING, IN PROGRESS, RESOLVED, CANCELLED only (v20) ---
    enh_simplify_repair_statuses();

    // --- declared foreign keys (every table reference except the two polymorphic columns) ---
    enh_add_foreign_keys();
    enh_add_user_reference_foreign_keys();
}

/**
 * v20: shrink repairs.status to PENDING / IN PROGRESS / RESOLVED / CANCELLED.
 * Old rows are mapped (each change is logged once in maintenance_history), then the ENUM is narrowed.
 * Runs only while an old value is still part of the column definition, so it is safe on every request.
 */
function enh_simplify_repair_statuses(): void {
    try {
        $row = db()->query("SHOW COLUMNS FROM `repairs` LIKE 'status'")->fetch();
        if (!$row) return;
        $type = (string)$row['Type'];
        $legacy = false;
        foreach (['UNDER REVIEW', 'WAITING', 'AWAITING', 'REOPENED'] as $needle) {
            if (stripos($type, $needle) !== false) { $legacy = true; break; }
        }
        if (!$legacy) return;

        $map = "CASE status WHEN 'UNDER REVIEW' THEN 'IN PROGRESS' WHEN 'WAITING FOR PARTS' THEN 'IN PROGRESS'
                            WHEN 'WAITING FOR APPROVAL' THEN 'IN PROGRESS' WHEN 'AWAITING VERIFICATION' THEN 'RESOLVED'
                            WHEN 'REOPENED' THEN 'PENDING' ELSE status END";
        $old = "('UNDER REVIEW','WAITING FOR PARTS','WAITING FOR APPROVAL','AWAITING VERIFICATION','REOPENED')";
        db()->exec("INSERT IGNORE INTO maintenance_history
                (entity, entity_id, room_id, action, from_status, to_status, actor_id, details, event_key)
            SELECT 'repair', ticket_id, room_id, 'status_simplified', status, $map, NULL,
                   'Status list simplified (PENDING, IN PROGRESS, RESOLVED, CANCELLED).', 'status_simplified'
            FROM repairs WHERE status IN $old");
        db()->exec("UPDATE repairs SET resolved_at = COALESCE(resolved_at, updated_at) WHERE status = 'AWAITING VERIFICATION'");
        db()->exec("UPDATE repairs SET status = $map WHERE status IN $old");
        db()->exec("ALTER TABLE `repairs` MODIFY `status` ENUM('PENDING','IN PROGRESS','RESOLVED','CANCELLED') NOT NULL DEFAULT 'PENDING'");
    } catch (Throwable $e) { error_log('DormFlow migration simplify repair statuses: ' . $e->getMessage()); }
}

/* ============================================================
 * APPROVAL HISTORY
 * ------------------------------------------------------------
 * Status meanings
 *   pending  awaiting a decision
 *   approved an authorized approver granted it
 *   rejected an authorized approver denied it
 *   expired  the 48-hour wait elapsed with no decision (system action; shown as "Voided" in the panel)
 *   voided   set by the system only (for example an applicant withdrew a pending application)
 * Transitions
 *   pending -> approved | rejected            (approver for that request type)
 *   pending -> expired                        (system only, after APPROVAL_EXPIRY_HOURS)
 *   approved / rejected / expired / voided are final history; nothing is reopened or voided by hand
 * Applications never expire (only account registrations have a deadline).
 * ============================================================ */

function approval_log_event(PDO $pdo, int $requestId, string $action, ?string $from, string $to,
                            ?int $actor, ?string $reason, ?string $eventKey = null): bool {
    $s = $pdo->prepare('INSERT IGNORE INTO approval_history
        (request_id, action, from_status, to_status, actor_id, reason, event_key) VALUES (?,?,?,?,?,?,?)');
    $s->execute([$requestId, $action, $from, $to, $actor, $reason, $eventKey]);
    return $s->rowCount() === 1;
}

/**
 * Makes sure every account / application has an approval request and that
 * requests agree with their source rows. Idempotent; never deletes anything.
 */
function approval_sync(): void {
    $pdo = db();

    $pdo->exec("INSERT IGNORE INTO approval_requests
        (request_type, subject_id, applicant_id, applicant_name, applicant_code, applicant_role,
         detail, status, submitted_at, expires_at, decided_by, decided_at)
        SELECT 'account', u.user_id, u.user_id, u.full_name, u.user_code, u.role,
               CONCAT('Account registration (', u.role, ')'),
               CASE u.status WHEN 'pending_approval' THEN 'pending' WHEN 'approved' THEN 'approved'
                             WHEN 'rejected' THEN 'rejected' WHEN 'expired' THEN 'expired' ELSE 'voided' END,
               COALESCE(u.registered_at, NOW()), u.expires_at, u.approved_by, u.approved_at
        FROM users u");

    $pdo->exec("INSERT IGNORE INTO approval_requests
        (request_type, subject_id, applicant_id, applicant_name, applicant_code, applicant_role,
         detail, status, submitted_at)
        SELECT 'application', a.application_id, a.student_id, u.full_name, u.user_code, u.role,
               CONCAT('Room ', a.room_id, ' / ', a.selected_bed),
               CASE a.status WHEN 'PENDING' THEN 'pending' WHEN 'REJECTED' THEN 'rejected' ELSE 'approved' END,
               a.applied_at
        FROM applications a JOIN users u ON u.user_id = a.student_id");

    // First timeline entry for every request.
    $pdo->exec("INSERT IGNORE INTO approval_history (request_id, action, from_status, to_status, actor_id, reason, event_key, created_at)
        SELECT ar.request_id, 'submitted', NULL, 'pending', ar.applicant_id, NULL, 'submitted', ar.submitted_at
        FROM approval_requests ar");

    // Requests that already had a final status before history existed.
    $pdo->exec("INSERT IGNORE INTO approval_history (request_id, action, from_status, to_status, actor_id, reason, event_key, created_at)
        SELECT ar.request_id, 'legacy_status', 'pending', ar.status, ar.decided_by,
               'Status found when history was created; earlier detail was not recorded.', 'legacy',
               COALESCE(ar.decided_at, NOW())
        FROM approval_requests ar
        WHERE ar.status <> 'pending'
          AND NOT EXISTS (SELECT 1 FROM approval_history h WHERE h.request_id = ar.request_id AND h.action <> 'submitted')");

    // Applications withdrawn by the tenant (row deleted) or cancelled (set to REJECTED without an admin decision).
    $pdo->exec("INSERT IGNORE INTO approval_history (request_id, action, from_status, to_status, actor_id, reason, event_key)
        SELECT ar.request_id, 'withdrawn', 'pending', 'voided', ar.applicant_id, 'Withdrawn or cancelled by the applicant', 'withdrawn'
        FROM approval_requests ar
        LEFT JOIN applications a ON a.application_id = ar.subject_id
        WHERE ar.request_type = 'application' AND ar.status = 'pending' AND (a.application_id IS NULL OR a.status = 'REJECTED')");
    $pdo->exec("UPDATE approval_requests ar
        LEFT JOIN applications a ON a.application_id = ar.subject_id
        SET ar.status = 'voided', ar.decided_at = NOW(), ar.decision_reason = 'Withdrawn or cancelled by the applicant'
        WHERE ar.request_type = 'application' AND ar.status = 'pending' AND (a.application_id IS NULL OR a.status = 'REJECTED')");

    // Source row already decided but request still pending (decision hook did not run).
    $pdo->exec("INSERT IGNORE INTO approval_history (request_id, action, from_status, to_status, actor_id, reason, event_key)
        SELECT ar.request_id, 'reconciled', 'pending',
               CASE u.status WHEN 'approved' THEN 'approved' WHEN 'rejected' THEN 'rejected' WHEN 'expired' THEN 'expired' ELSE 'voided' END,
               u.approved_by, 'Status brought in line with the account record', CONCAT('reconciled:', ar.cycle)
        FROM approval_requests ar JOIN users u ON u.user_id = ar.subject_id
        WHERE ar.request_type = 'account' AND ar.status = 'pending' AND u.status <> 'pending_approval'");
    $pdo->exec("UPDATE approval_requests ar JOIN users u ON u.user_id = ar.subject_id
        SET ar.status = CASE u.status WHEN 'approved' THEN 'approved' WHEN 'rejected' THEN 'rejected' WHEN 'expired' THEN 'expired' ELSE 'voided' END,
            ar.decided_by = u.approved_by, ar.decided_at = COALESCE(u.approved_at, NOW())
        WHERE ar.request_type = 'account' AND ar.status = 'pending' AND u.status <> 'pending_approval'");
    $pdo->exec("INSERT IGNORE INTO approval_history (request_id, action, from_status, to_status, actor_id, reason, event_key)
        SELECT ar.request_id, 'reconciled', 'pending', 'approved', NULL, 'Status brought in line with the application record', CONCAT('reconciled:', ar.cycle)
        FROM approval_requests ar JOIN applications a ON a.application_id = ar.subject_id
        WHERE ar.request_type = 'application' AND ar.status = 'pending' AND a.status IN ('APPROVED','VACATED')");
    $pdo->exec("UPDATE approval_requests ar JOIN applications a ON a.application_id = ar.subject_id
        SET ar.status = 'approved', ar.decided_at = NOW()
        WHERE ar.request_type = 'application' AND ar.status = 'pending' AND a.status IN ('APPROVED','VACATED')");
}

/**
 * Marks overdue pending accounts as EXPIRED. Never deletes, never approves/rejects/voids.
 * Row locks + conditional updates make concurrent approve/expire calls safe, and
 * the unique event key makes repeated calls write the "expired" event only once.
 */
function approval_expire_overdue(): int {
    try {
        approval_sync();
        $count = 0;
        enh_tx(function (PDO $pdo) use (&$count) {
            $rows = $pdo->query(
                "SELECT ar.request_id, ar.cycle, u.user_id, u.expires_at
                 FROM approval_requests ar
                 JOIN users u ON u.user_id = ar.subject_id
                 WHERE ar.request_type = 'account' AND ar.status = 'pending'
                   AND u.status = 'pending_approval'
                   AND u.expires_at IS NOT NULL AND u.expires_at < NOW()
                 FOR UPDATE"
            )->fetchAll();
            foreach ($rows as $r) {
                $u = $pdo->prepare("UPDATE users SET status = 'expired', is_online = 0
                                    WHERE user_id = ? AND status = 'pending_approval'");
                $u->execute([$r['user_id']]);
                if ($u->rowCount() !== 1) continue;
                $pdo->prepare("UPDATE approval_requests
                               SET status = 'expired', expired_at = ?, expiry_detected_at = NOW()
                               WHERE request_id = ? AND status = 'pending'")
                    ->execute([$r['expires_at'], $r['request_id']]);
                $isNew = approval_log_event($pdo, (int)$r['request_id'], 'expired', 'pending', 'expired', null,
                    'Waiting period of ' . APPROVAL_EXPIRY_HOURS . ' hours ended without a decision (deadline ' . $r['expires_at'] . ')',
                    'expired:' . $r['cycle']);
                if ($isNew) $count++;
            }
        });
        return $count;
    } catch (Throwable $e) {
        error_log('DormFlow approval expiry failed: ' . $e->getMessage());
        return 0;
    }
}

/** Records an approve/reject decision that a legacy handler already applied to the source row. */
function approval_record_decision(string $type, int $subjectId, string $to, int $actorId, ?string $reason, string $action): void {
    try {
        $find = function () use ($type, $subjectId) {
            $s = db()->prepare('SELECT * FROM approval_requests WHERE request_type = ? AND subject_id = ?');
            $s->execute([$type, $subjectId]);
            return $s->fetch();
        };
        if (!$find()) approval_sync();
        enh_tx(function (PDO $pdo) use ($type, $subjectId, $to, $actorId, $reason, $action) {
            $s = $pdo->prepare('SELECT * FROM approval_requests WHERE request_type = ? AND subject_id = ? FOR UPDATE');
            $s->execute([$type, $subjectId]);
            $r = $s->fetch();
            if (!$r) return;
            if ($r['status'] === $to) {
                // A background reconcile may have recorded the change without a name; attribute it.
                if ($r['decided_by'] === null) {
                    $pdo->prepare('UPDATE approval_requests SET decided_by = ?, decision_reason = COALESCE(decision_reason, ?) WHERE request_id = ?')
                        ->execute([$actorId, $reason, $r['request_id']]);
                    approval_log_event($pdo, (int)$r['request_id'], 'decision_attributed', $to, $to, $actorId, $reason, 'attrib:' . $r['cycle'] . ':' . $to);
                }
                return;
            }
            $pdo->prepare('UPDATE approval_requests SET status = ?, decided_by = ?, decided_at = NOW(), decision_reason = ? WHERE request_id = ?')
                ->execute([$to, $actorId, $reason, $r['request_id']]);
            approval_log_event($pdo, (int)$r['request_id'], $action, $r['status'], $to, $actorId, $reason);
        });
    } catch (Throwable $e) {
        error_log('DormFlow approval history write failed: ' . $e->getMessage());
    }
}

function approval_visibility(array $me): string {
    switch ($me['role']) {
        case 'superadmin':   return '1=1';
        case 'system_admin': return "(ar.request_type = 'account' AND ar.applicant_role IN ('dorm_admin','repairman'))";
        case 'dorm_admin':   return "((ar.request_type = 'account' AND ar.applicant_role = 'tenant') OR ar.request_type = 'application')";
    }
    return '0=1';
}

function approval_can_act(array $me, array $r): bool {
    if ((int)$r['applicant_id'] === (int)$me['user_id'] && $r['request_type'] === 'account') return false; // no self-service decisions
    if ($r['request_type'] === 'application') return in_array($me['role'], ['dorm_admin', 'superadmin'], true);
    return can_approve($me['role'], $r['applicant_role']);
}

function approval_load(int $id, array $me, bool $forUpdate = false): array {
    $s = db()->prepare('SELECT ar.* FROM approval_requests ar WHERE ar.request_id = ? AND ' . approval_visibility($me) . ($forUpdate ? ' FOR UPDATE' : ''));
    $s->execute([$id]);
    $r = $s->fetch();
    if (!$r) throw enh_err('Approval request not found.', 404);
    return $r;
}

function approval_row_out(array $r, array $me): array {
    $act = approval_can_act($me, $r);
    $specialty = null;
    if ($r['applicant_role'] === 'repairman' && $r['applicant_id'] !== null) {
        try {
            $sp = db()->prepare('SELECT specialty FROM users WHERE user_id = ?');
            $sp->execute([(int)$r['applicant_id']]);
            $specialty = $sp->fetchColumn() ?: null;
        } catch (Throwable $e) { /* specialty is optional */ }
    }
    return [
        'id' => (int)$r['request_id'], 'type' => $r['request_type'], 'subject_id' => (int)$r['subject_id'],
        'applicant_id' => $r['applicant_id'] !== null ? (int)$r['applicant_id'] : null,
        'applicant_name' => $r['applicant_name'], 'applicant_code' => $r['applicant_code'],
        'applicant_role' => $r['applicant_role'], 'applicant_specialty' => $specialty,
        'detail' => $r['detail'], 'status' => $r['status'],
        'cycle' => (int)$r['cycle'], 'submitted_at' => $r['submitted_at'], 'expires_at' => $r['expires_at'],
        'expired_at' => $r['status'] === 'expired' ? $r['expired_at'] : null,
        'expiry_detected_at' => $r['status'] === 'expired' ? $r['expiry_detected_at'] : null,
        'decided_by' => $r['decided_by'] !== null ? (int)$r['decided_by'] : null,
        'decided_by_name' => $r['reviewer_name'] ?? null, 'decided_at' => $r['decided_at'],
        'decision_reason' => $r['decision_reason'],
        'can_decide' => $act && $r['status'] === 'pending',
    ];
}

function enh_approvals_list(array $me): void {
    approval_expire_overdue();
    [$page, $per, $off] = enh_paging();

    $where = [approval_visibility($me)]; $args = [];
    $types = array_values(array_unique(array_filter(array_map('trim', explode(',', (string)p('type', ''))), 'strlen')));
    if ($types) {
        foreach ($types as $t) if (!in_array($t, ['account', 'application'], true)) throw enh_err('Invalid request type.', 422);
        $where[] = 'ar.request_type IN (' . implode(',', array_fill(0, count($types), '?')) . ')'; array_push($args, ...$types);
    }
    $q = trim((string)p('q', ''));
    if ($q !== '') {
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_substr($q, 0, 80)) . '%';
        $where[] = '(ar.applicant_name LIKE ? OR ar.applicant_code LIKE ?)'; array_push($args, $like, $like);
    }
    foreach ([['from', 'submitted_at', '>='], ['to', 'submitted_at', '<=']] as [$k, $col, $op]) {
        $d = enh_date(p($k));
        if ($d) { $where[] = "DATE(ar.$col) $op ?"; $args[] = $d; }
    }
    $d = enh_date(p('decided_from')); if ($d) { $where[] = 'DATE(ar.decided_at) >= ?'; $args[] = $d; }
    $d = enh_date(p('decided_to'));   if ($d) { $where[] = 'DATE(ar.decided_at) <= ?'; $args[] = $d; }
    $d = enh_date(p('expires_from')); if ($d) { $where[] = 'DATE(ar.expires_at) >= ?'; $args[] = $d; }
    $d = enh_date(p('expires_to'));   if ($d) { $where[] = 'DATE(ar.expires_at) <= ?'; $args[] = $d; }
    $rev = trim((string)p('reviewer', ''));
    if ($rev !== '') {
        if (ctype_digit($rev)) { $where[] = 'ar.decided_by = ?'; $args[] = (int)$rev; }
        else {
            $where[] = 'rv.full_name LIKE ?'; $args[] = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $rev) . '%';
        }
    }

    $base = 'FROM approval_requests ar LEFT JOIN users rv ON rv.user_id = ar.decided_by WHERE ' . implode(' AND ', $where);

    // Counts per status ignore the status filter so every tab can show its number.
    $c = db()->prepare("SELECT ar.status, COUNT(*) n $base GROUP BY ar.status");
    $c->execute($args);
    $counts = ['pending' => 0, 'approved' => 0, 'rejected' => 0, 'expired' => 0, 'voided' => 0];
    foreach ($c->fetchAll() as $row) $counts[$row['status']] = (int)$row['n'];
    $counts['all'] = array_sum($counts);
    // Show one "voided" group: requests that timed out (stored as expired) plus older voided rows.
    $counts['voided'] += $counts['expired']; unset($counts['expired']);

    $status = (string)p('status', '');
    if ($status === 'expired') $status = 'voided';
    $listWhere = $base; $listArgs = $args;
    if ($status === 'voided') {
        $listWhere .= ' AND ar.status IN ("voided","expired")';
    } elseif ($status !== '' && $status !== 'all') {
        if (!isset($counts[$status])) throw enh_err('Invalid status filter.', 422);
        $listWhere .= ' AND ar.status = ?'; $listArgs[] = $status;
    }
    $order = $status === 'pending' ? 'ar.submitted_at ASC' : 'COALESCE(ar.decided_at, ar.expired_at, ar.submitted_at) DESC';
    $total = (int)(function () use ($listWhere, $listArgs) {
        $s = db()->prepare("SELECT COUNT(*) n $listWhere"); $s->execute($listArgs); return $s->fetch()['n'];
    })();
    $s = db()->prepare("SELECT ar.*, rv.full_name AS reviewer_name $listWhere ORDER BY $order, ar.request_id DESC LIMIT $per OFFSET $off");
    $s->execute($listArgs);
    $items = array_map(fn($r) => approval_row_out($r, $me), $s->fetchAll());

    ok(['items' => $items, 'counts' => $counts, 'page' => $page, 'per_page' => $per, 'total' => $total,
        'pages' => max(1, (int)ceil($total / $per))]);
}

function enh_approvals_history(array $me): void {
    approval_expire_overdue();
    $r = approval_load((int)p('id'), $me);
    $rv = db()->prepare('SELECT full_name FROM users WHERE user_id = ?'); $rv->execute([$r['decided_by']]);
    $r['reviewer_name'] = ($rv->fetch()['full_name'] ?? null);
    $s = db()->prepare('SELECT h.history_id, h.action, h.from_status, h.to_status, h.actor_id, u.full_name AS actor_name,
                               h.reason, h.created_at
                        FROM approval_history h LEFT JOIN users u ON u.user_id = h.actor_id
                        WHERE h.request_id = ? ORDER BY h.history_id ASC');
    $s->execute([$r['request_id']]);
    ok(['request' => approval_row_out($r, $me), 'timeline' => $s->fetchAll()]);
}

/** Approve / reject an account registration (replaces the old handlers; same URLs, same permissions). */
function enh_auth_decide(array $me, string $to): void {
    approval_expire_overdue();
    $id = (int)p('id');
    if (!$id) throw enh_err('Invalid user ID');
    $reason = $to === 'rejected' ? enh_optional_reason() : null;

    $u = enh_tx(function (PDO $pdo) use ($me, $id, $to, $reason) {
        $s = $pdo->prepare('SELECT * FROM users WHERE user_id = ? FOR UPDATE');
        $s->execute([$id]);
        $u = $s->fetch();
        if (!$u) throw enh_err($to === 'approved' ? 'User not found or already processed' : 'User not found');
        if ($u['status'] !== 'pending_approval') {
            throw enh_err($u['status'] === 'expired'
                ? 'This request has expired. Reopen it before deciding.'
                : 'User not found or already processed', 409);
        }
        if ((int)$u['user_id'] === (int)$me['user_id']) throw enh_err('You cannot decide your own registration.', 403);
        if (!can_approve($me['role'], $u['role'])) throw enh_err('Not allowed to ' . ($to === 'approved' ? 'approve' : 'reject') . ' this role', 403);

        if ($to === 'approved') {
            $pdo->prepare('UPDATE users SET status = "approved", approved_at = NOW(), approved_by = ?, expires_at = NULL
                           WHERE user_id = ? AND status = "pending_approval"')->execute([$me['user_id'], $id]);
        } else {
            $pdo->prepare('UPDATE users SET status = "rejected", is_online = 0
                           WHERE user_id = ? AND status = "pending_approval"')->execute([$id]);
        }
        $pdo->prepare('UPDATE approval_requests SET status = ?, decided_by = ?, decided_at = NOW(), decision_reason = ?
                       WHERE request_type = "account" AND subject_id = ? AND status = "pending"')
            ->execute([$to, $me['user_id'], $reason, $id]);
        $rid = $pdo->prepare('SELECT request_id FROM approval_requests WHERE request_type = "account" AND subject_id = ?');
        $rid->execute([$id]);
        if ($row = $rid->fetch()) approval_log_event($pdo, (int)$row['request_id'], $to === 'approved' ? 'approved' : 'rejected', 'pending', $to, (int)$me['user_id'], $reason);
        return $u;
    });
    // If the request row did not exist yet, make sure it is created and attributed.
    approval_record_decision('account', $id, $to, (int)$me['user_id'], $reason, $to === 'approved' ? 'approved' : 'rejected');

    log_audit($me['user_id'], $to === 'approved' ? 'APPROVE' : 'REJECT',
        ($to === 'approved' ? 'Approved ' : 'Rejected ') . "{$u['full_name']} ({$u['user_code']})" . ($reason ? " — $reason" : ''));
    if ($to === 'approved') {
        push_notification($id, 'approval', 'Account Approved', 'Your account has been approved. You can now log in.', 'dashboard');
        ok(['message' => 'Account approved']);
    }
    ok(['message' => 'Account rejected']);
}

/* ============================================================
 * TENANT NOTES (internal; admins only)
 * ============================================================ */

const ENH_NOTE_CATEGORIES = ['general', 'conduct', 'communication', 'property_care', 'follow_up'];

function note_roles(): array { return enh_admin_roles(); }

function note_validate_body($body): string {
    $b = trim((string)$body);
    $len = mb_strlen($b);
    if ($len < TENANT_NOTE_MIN) throw enh_err('Note must be at least ' . TENANT_NOTE_MIN . ' characters.', 422);
    if ($len > TENANT_NOTE_MAX) throw enh_err('Note is too long (max ' . TENANT_NOTE_MAX . ' characters).', 422);
    if (preg_match('/(pass(word|wd)?|pin|token|secret|api[_\s-]?key)\s*(is|:|=)/i', $b)) {
        throw enh_err('Notes must not contain passwords, PINs or tokens.', 422);
    }
    return $b; // stored raw; the UI must render it with textContent / escaping
}

function note_category($c): string {
    $c = $c === null || $c === '' ? 'general' : (string)$c;
    if (!in_array($c, ENH_NOTE_CATEGORIES, true)) throw enh_err('Invalid note category.', 422);
    return $c;
}

function note_tenant(int $tenantId): array {
    $s = db()->prepare('SELECT user_id, full_name, user_code FROM users WHERE user_id = ? AND role = "tenant"');
    $s->execute([$tenantId]);
    $t = $s->fetch();
    if (!$t) throw enh_err('Tenant not found.', 404);
    return $t;
}

function note_out(array $n, array $me): array {
    $mine = (int)$n['author_id'] === (int)$me['user_id'] || $me['role'] === 'superadmin';
    return [
        'id' => (int)$n['note_id'], 'tenant_id' => (int)$n['tenant_id'], 'category' => $n['category'],
        'body' => $n['body'], 'status' => $n['status'], 'revision_count' => (int)$n['revision_count'],
        'author_id' => (int)$n['author_id'], 'author_name' => $n['author_name'] ?? null,
        'created_at' => $n['created_at'], 'updated_at' => $n['updated_at'], 'archived_at' => $n['archived_at'],
        'archived_by_name' => $n['archived_by_name'] ?? null,
        'can_edit' => $mine, 'can_archive' => $mine,
    ];
}

function note_add_revision(PDO $pdo, int $noteId, int $no, string $action, string $cat, string $body, ?string $reason, int $actor): void {
    $pdo->prepare('INSERT INTO tenant_note_revisions (note_id, revision_no, action, category, body, reason, actor_id) VALUES (?,?,?,?,?,?,?)')
        ->execute([$noteId, $no, $action, $cat, $body, $reason, $actor]);
}

function enh_notes_list(array $me): void {
    $tenant = note_tenant((int)p('tenant_id'));
    [$page, $per, $off] = enh_paging();
    $where = ['n.tenant_id = ?']; $args = [$tenant['user_id']];
    $st = (string)p('status', 'active');
    if ($st !== 'all') {
        if (!in_array($st, ['active', 'archived'], true)) throw enh_err('Invalid status filter.', 422);
        $where[] = 'n.status = ?'; $args[] = $st;
    }
    $cat = (string)p('category', '');
    if ($cat !== '') { $where[] = 'n.category = ?'; $args[] = note_category($cat); }
    $q = trim((string)p('q', ''));
    if ($q !== '') { $where[] = 'n.body LIKE ?'; $args[] = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_substr($q, 0, 80)) . '%'; }
    $w = implode(' AND ', $where);
    $t = db()->prepare("SELECT COUNT(*) n FROM tenant_notes n WHERE $w"); $t->execute($args);
    $total = (int)$t->fetch()['n'];
    $s = db()->prepare("SELECT n.*, a.full_name AS author_name, ab.full_name AS archived_by_name
                        FROM tenant_notes n
                        LEFT JOIN users a ON a.user_id = n.author_id
                        LEFT JOIN users ab ON ab.user_id = n.archived_by
                        WHERE $w ORDER BY n.created_at ASC, n.note_id ASC LIMIT $per OFFSET $off");
    $s->execute($args);
    ok(['tenant' => ['id' => (int)$tenant['user_id'], 'name' => $tenant['full_name'], 'code' => $tenant['user_code']],
        'notes' => array_map(fn($n) => note_out($n, $me), $s->fetchAll()),
        'total' => $total, 'page' => $page, 'pages' => max(1, (int)ceil($total / $per))]);
}

function enh_notes_create(array $me): void {
    $tenant = note_tenant((int)p('tenant_id'));
    $body = note_validate_body(p('body')); $cat = note_category(p('category'));
    $id = enh_tx(function (PDO $pdo) use ($me, $tenant, $body, $cat) {
        // Guard against double-submits: identical note by the same author in the last 10 seconds.
        $d = $pdo->prepare('SELECT note_id FROM tenant_notes WHERE tenant_id = ? AND author_id = ? AND body = ? AND created_at > (NOW() - INTERVAL 10 SECOND) LIMIT 1');
        $d->execute([$tenant['user_id'], $me['user_id'], $body]);
        if ($row = $d->fetch()) return (int)$row['note_id'];
        $pdo->prepare('INSERT INTO tenant_notes (tenant_id, author_id, category, body) VALUES (?,?,?,?)')
            ->execute([$tenant['user_id'], $me['user_id'], $cat, $body]);
        $nid = (int)$pdo->lastInsertId();
        note_add_revision($pdo, $nid, 1, 'created', $cat, $body, null, (int)$me['user_id']);
        return $nid;
    });
    log_audit($me['user_id'], 'NOTE_CREATE', "Note #$id on tenant {$tenant['user_code']}");
    ok(['message' => 'Note saved', 'id' => $id]);
}

function note_load_locked(int $id, array $me): array {
    $s = db()->prepare('SELECT * FROM tenant_notes WHERE note_id = ? FOR UPDATE');
    $s->execute([$id]);
    $n = $s->fetch();
    if (!$n) throw enh_err('Note not found.', 404);
    if ((int)$n['author_id'] !== (int)$me['user_id'] && $me['role'] !== 'superadmin') {
        throw enh_err('Only the author or a Superadmin can change this note.', 403);
    }
    return $n;
}

function enh_notes_update(array $me): void {
    $id = (int)p('id'); $body = note_validate_body(p('body')); $cat = note_category(p('category'));
    $reason = enh_reason(true);
    $n = enh_tx(function (PDO $pdo) use ($me, $id, $body, $cat, $reason) {
        $n = note_load_locked($id, $me);
        if ($n['status'] !== 'active') throw enh_err('Restore the note before editing it.', 409);
        if ($n['body'] === $body && $n['category'] === $cat) throw enh_err('Nothing changed.', 409);
        $rev = (int)$n['revision_count'] + 1;
        $pdo->prepare('UPDATE tenant_notes SET body = ?, category = ?, revision_count = ? WHERE note_id = ?')->execute([$body, $cat, $rev, $id]);
        note_add_revision($pdo, $id, $rev, 'edited', $cat, $body, $reason, (int)$me['user_id']);
        return $n;
    });
    log_audit($me['user_id'], 'NOTE_EDIT', "Note #$id edited: $reason");
    ok(['message' => 'Note updated']);
}

function enh_notes_archive(array $me, bool $archive): void {
    $id = (int)p('id'); $reason = enh_reason(true);
    enh_tx(function (PDO $pdo) use ($me, $id, $reason, $archive) {
        $n = note_load_locked($id, $me);
        $want = $archive ? 'archived' : 'active';
        if ($n['status'] === $want) throw enh_err('Note is already ' . $want . '.', 409);
        $rev = (int)$n['revision_count'] + 1;
        if ($archive) $pdo->prepare('UPDATE tenant_notes SET status = "archived", archived_at = NOW(), archived_by = ?, revision_count = ? WHERE note_id = ?')->execute([$me['user_id'], $rev, $id]);
        else          $pdo->prepare('UPDATE tenant_notes SET status = "active", archived_at = NULL, archived_by = NULL, revision_count = ? WHERE note_id = ?')->execute([$rev, $id]);
        note_add_revision($pdo, $id, $rev, $archive ? 'archived' : 'restored', $n['category'], $n['body'], $reason, (int)$me['user_id']);
    });
    log_audit($me['user_id'], $archive ? 'NOTE_ARCHIVE' : 'NOTE_RESTORE', "Note #$id: $reason");
    ok(['message' => $archive ? 'Note archived' : 'Note restored']);
}

function enh_notes_history(array $me): void {
    $id = (int)p('id');
    $s = db()->prepare('SELECT note_id FROM tenant_notes WHERE note_id = ?'); $s->execute([$id]);
    if (!$s->fetch()) throw enh_err('Note not found.', 404);
    $s = db()->prepare('SELECT r.revision_no, r.action, r.category, r.body, r.reason, r.created_at, u.full_name AS actor_name
                        FROM tenant_note_revisions r LEFT JOIN users u ON u.user_id = r.actor_id
                        WHERE r.note_id = ? ORDER BY r.revision_no ASC');
    $s->execute([$id]);
    ok(['revisions' => $s->fetchAll()]);
}

/* ============================================================
 * DISPATCHER
 * ============================================================ */

require_once __DIR__ . '/enhancements_maintenance.php';

function enh_dispatch(string $action): void {
    $map = [
        'approvals_list'     => fn() => enh_approvals_list(require_role(enh_admin_roles())),
        'approvals_history'  => fn() => enh_approvals_history(require_role(enh_admin_roles())),
        'auth_approve'       => fn() => enh_auth_decide(require_role(enh_admin_roles()), 'approved'),
        'auth_reject'        => fn() => enh_auth_decide(require_role(enh_admin_roles()), 'rejected'),

        'tenant_notes_list'    => fn() => enh_notes_list(require_role(note_roles())),
        'tenant_notes_create'  => fn() => enh_notes_create(require_role(note_roles())),
        'tenant_notes_update'  => fn() => enh_notes_update(require_role(note_roles())),
        'tenant_notes_archive' => fn() => enh_notes_archive(require_role(note_roles()), true),
        'tenant_notes_restore' => fn() => enh_notes_archive(require_role(note_roles()), false),
        'tenant_notes_history' => fn() => enh_notes_history(require_role(note_roles())),
    ];
    $map = array_merge($map, enh_maintenance_routes());
    if (!isset($map[$action])) return;

    // State-changing actions that are new in this release must be POST.
    $postOnly = ['tenant_notes_create', 'tenant_notes_update',
                 'tenant_notes_archive', 'tenant_notes_restore'];
    $postOnly = array_merge($postOnly, enh_maintenance_post_only());
    if (in_array($action, $postOnly, true) && ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        header('Allow: POST');
        fail('Method not allowed.', 405);
    }
    try {
        $map[$action]();
    } catch (EnhError $e) {
        fail($e->getMessage(), enh_http($e));
    } catch (Throwable $e) {
        error_log('DormFlow enhancement error [' . $action . ']: ' . $e->getMessage());
        // On localhost show the real reason so problems are easy to find; remote visitors get a generic message.
        fail(is_local_request() ? ('Server error: ' . $e->getMessage()) : 'Server error. Please try again.', 500);
    }
    exit;
}

function enh_http(Throwable $e): int { $c = (int)$e->getCode(); return ($c >= 400 && $c < 600) ? $c : 400; }
