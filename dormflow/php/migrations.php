<?php
/**
 * ============================================================
 * DormFlow — Migrations
 * ------------------------------------------------------------
 * Idempotent — safe to run on every request.
 * Awtomatikong nagdadagdag ng bagong columns kung wala pa.
 * ============================================================
 */

require_once __DIR__ . '/db.php';

/**
 * run_migrations — Add missing columns if they don't exist.
 * @return bool  Always true
 */
function run_migrations() {
    static $ran = false;
    if ($ran) return true;
    $ran = true;

    // Landing page columns
    _safe_add_column('landing_config', 'about_us',          'TEXT DEFAULT NULL');
    _safe_add_column('landing_config', 'contact_email',     'VARCHAR(120) DEFAULT NULL');
    _safe_add_column('landing_config', 'contact_phone',     'VARCHAR(40) DEFAULT NULL');
    _safe_add_column('landing_config', 'contact_address',   'VARCHAR(200) DEFAULT NULL');
    _safe_add_column('landing_config', 'contact_hours',     'VARCHAR(200) DEFAULT NULL');
    _safe_add_column('landing_config', 'contact_facebook',  'VARCHAR(200) DEFAULT NULL');
    _safe_add_column('landing_config', 'contact_instagram', 'VARCHAR(200) DEFAULT NULL');

    // Payments columns
    _safe_add_column('payments', 'rejection_reason', 'VARCHAR(255) DEFAULT NULL');
    _safe_add_column('payments', 'auto_applied',     'TINYINT(1) NOT NULL DEFAULT 0');

    // Applications columns
    _safe_add_column('applications', 'deposit_used_at',      'DATETIME DEFAULT NULL');
    _safe_add_column('applications', 'auto_deposit_applied', 'TINYINT(1) NOT NULL DEFAULT 0');

    // Applications — tenant leaving an approved room (with reason)
    _safe_add_column('applications', 'vacate_reason', 'VARCHAR(255) DEFAULT NULL');
    _safe_add_column('applications', 'vacated_at',    'DATETIME DEFAULT NULL');
    _safe_extend_application_status();

    // Users — login attempt tracking
    _safe_add_column('users', 'disabled_until',     'DATETIME DEFAULT NULL');
    _safe_add_column('users', 'failed_login_count', 'INT NOT NULL DEFAULT 0');

    // Repairman specialty (electrical, plumbing, air_conditioning, carpentry, other)
    _safe_add_column('users', 'specialty', 'VARCHAR(20) DEFAULT NULL');

    // Remove tables that no feature uses (idempotent).
    try { db()->exec('DROP TABLE IF EXISTS `csrf_tokens`, `email_log`'); }
    catch (Throwable $e) { error_log('DormFlow drop unused tables: ' . $e->getMessage()); }

    // Forgot-password PIN resets
    _safe_create_password_resets();

    // Administrator-created accounts: who created the account, and the forced first-login password change.
    _safe_add_column('users', 'created_by',           'INT DEFAULT NULL');
    _safe_add_column('users', 'must_change_password', 'TINYINT(1) NOT NULL DEFAULT 0');
    _safe_add_column('users', 'password_changed_at',  'DATETIME DEFAULT NULL');
    _safe_add_created_by_fk();

    // System ID is the login identifier: it must be unique and well-formed for every live account.
    _safe_ensure_user_code_unique();
    _safe_normalize_system_ids();

    // Approval history, tenant notes, inspections, maintenance workflow
    require_once __DIR__ . '/enhancements.php';
    enh_run_migrations();

    // Expenses, refunds and deposit deductions (money going out), so profit and refunds can be reported honestly.
    require_once __DIR__ . '/ledger.php';
    ledger_migrate();

    // Move-out requests and the deposit settlement behind them (refunds, deductions by length of stay).
    require_once __DIR__ . '/moveout.php';
    mo_migrate();

    // Every correction of an unpaid bill's meter readings (who, when, why, old and new values).
    _safe_create_bill_revisions();

    // One bill per tenant per billing period (skipped, with a log line, if old duplicates exist).
    _safe_add_bill_unique();

    // One active application per bed and per tenant, enforced by the database itself.
    _safe_add_active_application_uniques();

    // Keep the schema_version row in step with config.php (setup.php only writes it once).
    _safe_sync_schema_version();

    return true;
}

/**
 * current_schema_version — Get version from DB
 */
function current_schema_version() {
    try {
        $s = db()->query('SELECT version FROM schema_version WHERE id = 1');
        $row = $s->fetch();
        return $row ? (int)$row['version'] : 0;
    } catch (Exception $e) { return 0; }
}

/**
 * _safe_add_column — Add a column if it doesn't exist yet
 */
function _safe_add_column($table, $col, $def) {
    try {
        // INFORMATION_SCHEMA works with real prepared statements (SHOW ... LIKE ? may not).
        $s = db()->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS
                            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
        $s->execute([$table, $col]);
        if ((int)$s->fetchColumn() === 0) {
            db()->exec("ALTER TABLE `$table` ADD COLUMN `$col` $def");
        }
    } catch (Throwable $e) { error_log("DormFlow migration add $table.$col: " . $e->getMessage()); }
}

/**
 * _safe_create_bill_revisions — Audit trail of meter-reading corrections on bills.
 * Rows are only ever added, never edited or deleted; the tenant can read them.
 */
function _safe_create_bill_revisions() {
    try {
        if (db()->query("SHOW TABLES LIKE 'bill_revisions'")->fetch()) return;
        db()->exec("CREATE TABLE `bill_revisions` (
            `revision_id`     INT AUTO_INCREMENT PRIMARY KEY,
            `bill_id`         INT NOT NULL,
            `edited_by`       INT DEFAULT NULL,
            `reason`          VARCHAR(255) NOT NULL,
            `old_elec_prev`   DECIMAL(10,2) NOT NULL DEFAULT 0,
            `old_elec_curr`   DECIMAL(10,2) NOT NULL DEFAULT 0,
            `old_water_prev`  DECIMAL(10,2) NOT NULL DEFAULT 0,
            `old_water_curr`  DECIMAL(10,2) NOT NULL DEFAULT 0,
            `old_total`       DECIMAL(10,2) NOT NULL DEFAULT 0,
            `new_elec_prev`   DECIMAL(10,2) NOT NULL DEFAULT 0,
            `new_elec_curr`   DECIMAL(10,2) NOT NULL DEFAULT 0,
            `new_water_prev`  DECIMAL(10,2) NOT NULL DEFAULT 0,
            `new_water_curr`  DECIMAL(10,2) NOT NULL DEFAULT 0,
            `new_total`       DECIMAL(10,2) NOT NULL DEFAULT 0,
            `edited_at`       DATETIME DEFAULT CURRENT_TIMESTAMP,
            INDEX `idx_br_bill` (`bill_id`, `revision_id`),
            CONSTRAINT `fk_br_bill`   FOREIGN KEY (`bill_id`)   REFERENCES `bills`(`bill_id`) ON DELETE CASCADE ON UPDATE CASCADE,
            CONSTRAINT `fk_br_editor` FOREIGN KEY (`edited_by`) REFERENCES `users`(`user_id`) ON DELETE SET NULL ON UPDATE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Throwable $e) { error_log('DormFlow migration bill_revisions: ' . $e->getMessage()); }
}

/**
 * _safe_add_bill_unique — UNIQUE (tenant_id, billing_period) on bills
 */
function _safe_add_bill_unique() {
    try {
        $s = db()->query("SELECT COUNT(*) FROM information_schema.STATISTICS
                          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bills' AND INDEX_NAME = 'uq_bills_tenant_period'");
        if ((int)$s->fetchColumn() > 0) return;
        $dups = (int)db()->query('SELECT COUNT(*) FROM (SELECT 1 FROM bills GROUP BY tenant_id, billing_period HAVING COUNT(*) > 1) d')->fetchColumn();
        if ($dups > 0) { error_log("DormFlow: $dups duplicate bill period(s) exist; uq_bills_tenant_period not added. Resolve them first."); return; }
        db()->exec('ALTER TABLE `bills` ADD UNIQUE KEY `uq_bills_tenant_period` (`tenant_id`, `billing_period`)');
    } catch (Throwable $e) { error_log('DormFlow migration bills unique: ' . $e->getMessage()); }
}

/**
 * _safe_sync_schema_version — Raise schema_version to SCHEMA_VERSION (never lowers it)
 */
function _safe_sync_schema_version() {
    try {
        db()->prepare('INSERT INTO schema_version (id, version) VALUES (1, ?)
                       ON DUPLICATE KEY UPDATE applied_at = IF(VALUES(version) > version, NOW(), applied_at),
                                               version    = IF(VALUES(version) > version, VALUES(version), version)')
            ->execute([SCHEMA_VERSION]);
    } catch (Throwable $e) { error_log('DormFlow migration schema_version: ' . $e->getMessage()); }
}

/**
 * _safe_extend_application_status — Allow the VACATED status (tenant left the room)
 */
function _safe_extend_application_status() {
    try {
        $row = db()->query("SHOW COLUMNS FROM `applications` LIKE 'status'")->fetch();
        if ($row && stripos((string)$row['Type'], 'VACATED') === false) {
            db()->exec("ALTER TABLE `applications` MODIFY `status` ENUM('PENDING','APPROVED','REJECTED','VACATED') NOT NULL DEFAULT 'PENDING'");
        }
    } catch (Exception $e) { /* silent */ }
}

/**
 * _safe_create_password_resets — Table that holds hashed reset PINs
 */
function _safe_create_password_resets() {
    try {
        $exists = db()->query("SHOW TABLES LIKE 'password_resets'")->fetch();
        if ($exists) return;
        db()->exec("CREATE TABLE `password_resets` (
            `reset_id`    INT AUTO_INCREMENT PRIMARY KEY,
            `user_id`     INT NOT NULL,
            `pin_hash`    VARCHAR(255) NOT NULL,
            `token_hash`  VARCHAR(64) DEFAULT NULL,
            `attempts`    INT NOT NULL DEFAULT 0,
            `expires_at`  DATETIME NOT NULL,
            `verified_at` DATETIME DEFAULT NULL,
            `used_at`     DATETIME DEFAULT NULL,
            `created_at`  DATETIME DEFAULT CURRENT_TIMESTAMP,
            INDEX `idx_pr_user` (`user_id`, `used_at`),
            CONSTRAINT `fk_pr_user` FOREIGN KEY (`user_id`)
                REFERENCES `users`(`user_id`) ON DELETE CASCADE ON UPDATE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Exception $e) { /* silent */ }
}


/**
 * _safe_add_active_application_uniques — database-level guard against double-booking.
 * Two stored generated columns are NULL unless the application is PENDING/APPROVED, and a UNIQUE
 * key on each makes a second active claim on the same bed (or a second active application by the
 * same tenant) impossible even when two requests arrive at the same instant.
 * Skipped, with a log line, if old duplicate rows exist (resolve them first).
 */
function _safe_add_active_application_uniques() {
    try {
        $has = function ($name) {
            return (int)db()->query("SELECT COUNT(*) FROM information_schema.STATISTICS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'applications' AND INDEX_NAME = '$name'")->fetchColumn() > 0;
        };
        if ($has('uq_apps_active_bed') && $has('uq_apps_active_student')) return;
        $dupBeds = (int)db()->query("SELECT COUNT(*) FROM (SELECT 1 FROM applications WHERE status IN ('PENDING','APPROVED')
                                      GROUP BY room_id, selected_bed HAVING COUNT(*) > 1) d")->fetchColumn();
        $dupStu  = (int)db()->query("SELECT COUNT(*) FROM (SELECT 1 FROM applications WHERE status IN ('PENDING','APPROVED')
                                      GROUP BY student_id HAVING COUNT(*) > 1) d")->fetchColumn();
        if ($dupBeds > 0 || $dupStu > 0) {
            error_log("DormFlow: $dupBeds double-booked bed(s) and $dupStu tenant(s) with several active applications exist; unique guards not added. Resolve them first.");
            return;
        }
        $parts = [];
        if (!(int)db()->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'applications' AND COLUMN_NAME = 'active_bed_key'")->fetchColumn()) {
            $parts[] = "ADD COLUMN `active_bed_key` VARCHAR(120) GENERATED ALWAYS AS (CASE WHEN `status` IN ('PENDING','APPROVED') THEN CONCAT(`room_id`, '|', `selected_bed`) ELSE NULL END) STORED";
        }
        if (!(int)db()->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'applications' AND COLUMN_NAME = 'active_student_key'")->fetchColumn()) {
            $parts[] = "ADD COLUMN `active_student_key` INT GENERATED ALWAYS AS (CASE WHEN `status` IN ('PENDING','APPROVED') THEN `student_id` ELSE NULL END) STORED";
        }
        if (!$has('uq_apps_active_bed'))     $parts[] = 'ADD UNIQUE KEY `uq_apps_active_bed` (`active_bed_key`)';
        if (!$has('uq_apps_active_student')) $parts[] = 'ADD UNIQUE KEY `uq_apps_active_student` (`active_student_key`)';
        if ($parts) db()->exec('ALTER TABLE `applications` ' . implode(', ', $parts));
    } catch (Throwable $e) { error_log('DormFlow migration active application uniques: ' . $e->getMessage()); }
}


/**
 * _safe_add_created_by_fk — users.created_by -> users.user_id (SET NULL, so history is never lost)
 */
function _safe_add_created_by_fk() {
    try {
        $s = db()->query("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
                          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND CONSTRAINT_NAME = 'fk_users_createdby'");
        if ((int)$s->fetchColumn() > 0) return;
        db()->exec('ALTER TABLE `users` ADD CONSTRAINT `fk_users_createdby` FOREIGN KEY (`created_by`)
                    REFERENCES `users`(`user_id`) ON DELETE SET NULL ON UPDATE CASCADE');
    } catch (Throwable $e) { error_log('DormFlow migration users.created_by FK: ' . $e->getMessage()); }
}

/**
 * _safe_ensure_user_code_unique — a UNIQUE index on users.user_code (setup.php already creates one;
 * this only adds it to databases that somehow lack it). Never drops or rewrites data.
 */
function _safe_ensure_user_code_unique() {
    try {
        $s = db()->query("SELECT COUNT(*) FROM information_schema.STATISTICS
                          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users'
                            AND COLUMN_NAME = 'user_code' AND NON_UNIQUE = 0 AND SEQ_IN_INDEX = 1");
        if ((int)$s->fetchColumn() > 0) return;
        $dups = (int)db()->query('SELECT COUNT(*) FROM (SELECT 1 FROM users GROUP BY user_code HAVING COUNT(*) > 1) d')->fetchColumn();
        if ($dups > 0) { error_log("DormFlow: $dups duplicate System ID(s) exist; unique key not added. Resolve them first."); return; }
        db()->exec('ALTER TABLE `users` ADD UNIQUE KEY `uq_users_user_code` (`user_code`)');
    } catch (Throwable $e) { error_log('DormFlow migration user_code unique: ' . $e->getMessage()); }
}

/**
 * _safe_normalize_system_ids — Legacy accounts keep their System ID. Only an account whose ID cannot be
 * used to sign in (a leftover TMP-... placeholder from an interrupted registration, or a wrong-case code)
 * gets a proper ID built from its role and database number. Anonymized DELETED-n accounts are left alone.
 * The change is written to the audit log. Idempotent.
 */
function _safe_normalize_system_ids() {
    try {
        // Cheap pre-check (this runs on every request): do nothing when every live ID is already well-formed.
        $bad = (int)db()->query("SELECT COUNT(*) FROM users
                                 WHERE user_code NOT LIKE 'DELETED-%'
                                   AND NOT (BINARY user_code REGEXP '^(TENT|REPAIR|DORMADM|SYSTEMADM|SUPERADMIN)-[0-9]{5,9}$')")->fetchColumn();
        if ($bad === 0) return;
        $rows = db()->query('SELECT user_id, role, user_code FROM users')->fetchAll();
        foreach ($rows as $r) {
            $code = (string)$r['user_code'];
            if (strpos($code, 'DELETED-') === 0) continue;
            if (preg_match(SYSTEM_ID_PATTERN, $code) === 1 && $code === strtoupper($code)) continue;

            $upper = strtoupper($code);
            $candidate = preg_match(SYSTEM_ID_PATTERN, $upper) === 1 ? $upper : null;
            $new = null;
            for ($i = 0; $i < 1000; $i++) {
                $try = ($i === 0 && $candidate !== null) ? $candidate : build_system_id($r['role'], (int)$r['user_id'] + $i);
                $c = db()->prepare('SELECT COUNT(*) FROM users WHERE user_code = ? AND user_id <> ?');
                $c->execute([$try, (int)$r['user_id']]);
                if ((int)$c->fetchColumn() === 0) { $new = $try; break; }
            }
            if ($new === null) continue;
            db()->prepare('UPDATE users SET user_code = ? WHERE user_id = ?')->execute([$new, (int)$r['user_id']]);
            log_audit((int)$r['user_id'], 'ID_MIGRATE', "System ID changed from '$code' to '$new' (login format upgrade)");
        }
    } catch (Throwable $e) { error_log('DormFlow migration normalize System IDs: ' . $e->getMessage()); }
}
