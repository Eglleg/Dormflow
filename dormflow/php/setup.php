<?php
/**
 * ============================================================
 * DormFlow — Database Setup (BULLETPROOF)
 * ------------------------------------------------------------
 * ⚠️ WARNING: if the database already exists, asks first, then drops and recreates it.
 * ⚠️ Delete this file after setup (security risk).
 *
 * Usage: http://localhost/dormflow/php/setup.php
 * ============================================================
 */

ini_set('display_errors', 1);
error_reporting(E_ALL);
header('Content-Type: text/html; charset=utf-8');

$DB_HOST        = 'localhost';
$DB_USER        = 'root';
$DB_PASS        = '';
$DB_NAME        = getenv('DORMFLOW_DB') ?: 'dormflow_db';
$SCHEMA_VERSION = 25;

echo "<!DOCTYPE html><html><head><title>DormFlow Setup</title><style>
body{font-family:-apple-system,system-ui,sans-serif;background:#000;color:#fff;padding:40px;line-height:1.6;max-width:900px;margin:0 auto}
h1{background:linear-gradient(135deg,#0A84FF,#5E5CE6);-webkit-background-clip:text;-webkit-text-fill-color:transparent;font-size:32px}
h2{color:#30D158;margin-top:30px;font-size:20px}
.ok{color:#30D158}.err{color:#FF453A}.warn{color:#FF9F0A}
pre,code{background:#1c1c1e;padding:12px;border-radius:12px;overflow-x:auto;color:#fff}
.box{background:rgba(255,255,255,0.05);border-left:3px solid #0A84FF;padding:16px;border-radius:12px;margin:16px 0}
a{color:#0A84FF}
table{width:100%;border-collapse:collapse;margin:12px 0;font-size:14px}
th,td{text-align:left;padding:8px 12px;border-bottom:1px solid #333}
th{color:#8E8E93;font-weight:600;font-size:12px;text-transform:uppercase}
</style></head><body>";

echo "<h1>DormFlow Setup v$SCHEMA_VERSION</h1>";
echo "<p style='color:#8E8E93'>Fresh install — you will be asked before any existing database is dropped.</p>";

$success = [];
$failed  = [];

try {
    $pdo = new PDO(
        "mysql:host=$DB_HOST;charset=utf8mb4",
        $DB_USER,
        $DB_PASS,
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]
    );
    echo "<p class='ok'>✓ Connected to MySQL server</p>";

    // SAFETY: ask before touching an existing database. Nothing is dropped until the user says yes.
    $dbExists = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = " . $pdo->quote($DB_NAME))->fetchColumn() > 0;
    if ($dbExists) {
        $isLocal  = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
        $answer   = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' ? ($_POST['drop_database'] ?? '') : '';
        $hasData  = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = " . $pdo->quote($DB_NAME) . " AND TABLE_NAME = 'users'")->fetchColumn() > 0;

        if (!$isLocal) {
            echo "<p class='err'>✗ Database <code>$DB_NAME</code> already exists. For safety it can only be dropped from the local machine. Nothing was changed.</p></body></html>";
            exit;
        }
        if ($answer === 'no') {
            echo "<p class='ok'>✓ Cancelled. Database <code>$DB_NAME</code> was kept and nothing was changed.</p>"
               . "<p>The app upgrades its own tables automatically, so you can simply open the system.</p></body></html>";
            exit;
        }
        if ($answer !== 'yes') {
            $what = $hasData ? "It already contains DormFlow data (users, rooms, payments, …)." : "It exists but has no DormFlow data yet.";
            echo "<div class='box'><h2 style='margin-top:0'>Database <code>$DB_NAME</code> already exists</h2>"
               . "<p>$what</p>"
               . "<p class='warn'>⚠ If you continue, the whole database will be <b>dropped</b> and recreated. All data in it will be lost permanently.</p>"
               . "<p><b>Do you want to drop the database and continue?</b></p>"
               . "<form method='post' style='display:flex;gap:12px;flex-wrap:wrap'>"
               . "<button type='submit' name='drop_database' value='yes' style='background:#FF453A;color:#fff;border:0;padding:12px 20px;border-radius:12px;font-size:15px;cursor:pointer'>Yes, drop it and continue</button>"
               . "<button type='submit' name='drop_database' value='no' style='background:#0A84FF;color:#fff;border:0;padding:12px 20px;border-radius:12px;font-size:15px;cursor:pointer'>No, keep my database</button>"
               . "</form></div></body></html>";
            exit;
        }
        // answer === 'yes' on localhost: continue and drop.
    }

    if ($dbExists) {
        $pdo->exec("DROP DATABASE IF EXISTS `$DB_NAME`");
        echo "<p class='warn'>⚠ Dropped existing database (you confirmed)</p>";
    }

    $pdo->exec("CREATE DATABASE `$DB_NAME` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    echo "<p class='ok'>✓ Created fresh database <code>$DB_NAME</code></p>";

    $pdo->exec("USE `$DB_NAME`");

    echo "<h2>Creating tables...</h2>";

    // ---- 1. schema_version ----
    $pdo->exec("CREATE TABLE `schema_version` (
        `id` INT PRIMARY KEY DEFAULT 1,
        `version` INT NOT NULL,
        `applied_at` DATETIME DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->prepare("INSERT INTO `schema_version` (`id`, `version`) VALUES (1, ?)")
        ->execute([$SCHEMA_VERSION]);
    $success[] = 'schema_version';

    // ---- 2. users ----
    $pdo->exec("CREATE TABLE `users` (
        `user_id` INT AUTO_INCREMENT PRIMARY KEY,
        `user_code` VARCHAR(50) UNIQUE NOT NULL,
        `full_name` VARCHAR(120) NOT NULL,
        `password` VARCHAR(255) NOT NULL,
        `role` ENUM('tenant','repairman','dorm_admin','system_admin','superadmin') NOT NULL DEFAULT 'tenant',
        `status` ENUM('pending_approval','approved','voided') NOT NULL DEFAULT 'pending_approval',
        `avatar` LONGTEXT DEFAULT NULL,
        `emergency_contact` VARCHAR(50) DEFAULT NULL,
        `last_seen` DATETIME DEFAULT NULL,
        `is_online` TINYINT(1) NOT NULL DEFAULT 0,
        `registered_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
        `expires_at` DATETIME DEFAULT NULL,
        `approved_at` DATETIME DEFAULT NULL,
        `approved_by` INT DEFAULT NULL,
        `disabled_until` DATETIME DEFAULT NULL,
        `failed_login_count` INT NOT NULL DEFAULT 0,
        INDEX `idx_users_status` (`status`),
        INDEX `idx_users_role` (`role`),
        INDEX `idx_users_online` (`is_online`),
        INDEX `idx_users_code` (`user_code`),
        CONSTRAINT `fk_users_approvedby` FOREIGN KEY (`approved_by`)
            REFERENCES `users`(`user_id`) ON DELETE SET NULL ON UPDATE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $success[] = 'users';

    // ---- 3. rooms ----
    $pdo->exec("CREATE TABLE `rooms` (
        `room_id` VARCHAR(50) PRIMARY KEY,
        `room_type` VARCHAR(120) NOT NULL,
        `room_class` VARCHAR(80) NOT NULL DEFAULT 'Standard',
        `capacity` INT NOT NULL DEFAULT 1,
        `occupied_count` INT NOT NULL DEFAULT 0,
        `monthly_price` DECIMAL(10,2) NOT NULL DEFAULT 0,
        `deposit_amount` DECIMAL(10,2) NOT NULL DEFAULT 0,
        `image` LONGTEXT DEFAULT NULL,
        `layout` VARCHAR(40) NOT NULL DEFAULT 'standard',
        `status` ENUM('available','maintenance') NOT NULL DEFAULT 'available',
        `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_rooms_status` (`status`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $success[] = 'rooms';

    // ---- 4. applications ----
    $pdo->exec("CREATE TABLE `applications` (
        `application_id` INT AUTO_INCREMENT PRIMARY KEY,
        `student_id` INT NOT NULL,
        `room_id` VARCHAR(50) NOT NULL,
        `selected_bed` VARCHAR(40) NOT NULL,
        `target_move_in_date` DATE NOT NULL,
        `monthly_rate` DECIMAL(10,2) NOT NULL DEFAULT 0,
        `deposit_amount` DECIMAL(10,2) NOT NULL DEFAULT 0,
        `due_date` DATE DEFAULT NULL,
        `status` ENUM('PENDING','APPROVED','REJECTED','VACATED') NOT NULL DEFAULT 'PENDING',
        `deposit_used_at` DATETIME DEFAULT NULL,
        `auto_deposit_applied` TINYINT(1) NOT NULL DEFAULT 0,
        `vacate_reason` VARCHAR(255) DEFAULT NULL,
        `vacated_at` DATETIME DEFAULT NULL,
        `applied_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_apps_student` (`student_id`),
        INDEX `idx_apps_room` (`room_id`),
        INDEX `idx_apps_status` (`status`),
        CONSTRAINT `fk_apps_student` FOREIGN KEY (`student_id`)
            REFERENCES `users`(`user_id`) ON DELETE CASCADE ON UPDATE CASCADE,
        CONSTRAINT `fk_apps_room` FOREIGN KEY (`room_id`)
            REFERENCES `rooms`(`room_id`) ON DELETE RESTRICT ON UPDATE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $success[] = 'applications';

    // ---- 5. bills ----
    $pdo->exec("CREATE TABLE `bills` (
        `bill_id` INT AUTO_INCREMENT PRIMARY KEY,
        `tenant_id` INT NOT NULL,
        `room_id` VARCHAR(50) NOT NULL,
        `billing_period` VARCHAR(20) NOT NULL,
        `base_rent` DECIMAL(10,2) NOT NULL DEFAULT 0,
        `elec_prev` DECIMAL(10,2) NOT NULL DEFAULT 0,
        `elec_curr` DECIMAL(10,2) NOT NULL DEFAULT 0,
        `elec_used` DECIMAL(10,2) NOT NULL DEFAULT 0,
        `elec_cost` DECIMAL(10,2) NOT NULL DEFAULT 0,
        `water_prev` DECIMAL(10,2) NOT NULL DEFAULT 0,
        `water_curr` DECIMAL(10,2) NOT NULL DEFAULT 0,
        `water_used` DECIMAL(10,2) NOT NULL DEFAULT 0,
        `water_cost` DECIMAL(10,2) NOT NULL DEFAULT 0,
        `total_amount` DECIMAL(10,2) NOT NULL DEFAULT 0,
        `status` ENUM('PENDING','PAID','PARTIAL') NOT NULL DEFAULT 'PENDING',
        `due_date` DATE DEFAULT NULL,
        `generated_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY `uq_bills_tenant_period` (`tenant_id`, `billing_period`),
        INDEX `idx_bills_tenant` (`tenant_id`),
        INDEX `idx_bills_status` (`status`),
        CONSTRAINT `fk_bills_tenant` FOREIGN KEY (`tenant_id`)
            REFERENCES `users`(`user_id`) ON DELETE CASCADE ON UPDATE CASCADE,
        CONSTRAINT `fk_bills_room` FOREIGN KEY (`room_id`)
            REFERENCES `rooms`(`room_id`) ON DELETE RESTRICT ON UPDATE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $success[] = 'bills';

    // ---- 6. payments ----
    $pdo->exec("CREATE TABLE `payments` (
        `payment_id` INT AUTO_INCREMENT PRIMARY KEY,
        `tenant_id` INT NOT NULL,
        `bill_id` INT DEFAULT NULL,
        `payment_type` VARCHAR(20) NOT NULL DEFAULT 'other',
        `submitted_by` INT DEFAULT NULL,
        `confirmed_by` INT DEFAULT NULL,
        `payment_date` DATE DEFAULT NULL,
        `amount` DECIMAL(10,2) NOT NULL DEFAULT 0,
        `description` TEXT,
        `deposit_held` VARCHAR(40) DEFAULT 'No',
        `payment_method` VARCHAR(40) DEFAULT 'Cash',
        `reference_number` VARCHAR(80) DEFAULT NULL,
        `rejection_reason` VARCHAR(255) DEFAULT NULL,
        `auto_applied` TINYINT(1) NOT NULL DEFAULT 0,
        `status` ENUM('PENDING','PAID','PARTIAL','OVERDUE','REJECTED') NOT NULL DEFAULT 'PENDING',
        `paid_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_payments_tenant` (`tenant_id`),
        INDEX `idx_payments_status` (`status`),
        CONSTRAINT `fk_payments_tenant` FOREIGN KEY (`tenant_id`)
            REFERENCES `users`(`user_id`) ON DELETE CASCADE ON UPDATE CASCADE,
        CONSTRAINT `fk_payments_bill` FOREIGN KEY (`bill_id`)
            REFERENCES `bills`(`bill_id`) ON DELETE SET NULL ON UPDATE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $success[] = 'payments';

    // ---- 7. repairs ----
    $pdo->exec("CREATE TABLE `repairs` (
        `ticket_id` INT AUTO_INCREMENT PRIMARY KEY,
        `room_id` VARCHAR(50) NOT NULL,
        `reported_by` INT DEFAULT NULL,
        `assigned_to` INT DEFAULT NULL,
        `description` TEXT NOT NULL,
        `category` VARCHAR(40) NOT NULL DEFAULT 'Other',
        `urgency` ENUM('Low','Medium','High') NOT NULL DEFAULT 'Medium',
        `parts_replaced` VARCHAR(120) DEFAULT 'None',
        `status` ENUM('PENDING','IN PROGRESS','RESOLVED','CANCELLED') NOT NULL DEFAULT 'PENDING',
        `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
        `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX `idx_repairs_status` (`status`),
        INDEX `idx_repairs_assignee` (`assigned_to`),
        CONSTRAINT `fk_repairs_room` FOREIGN KEY (`room_id`)
            REFERENCES `rooms`(`room_id`) ON DELETE RESTRICT ON UPDATE CASCADE,
        CONSTRAINT `fk_repairs_reporter` FOREIGN KEY (`reported_by`)
            REFERENCES `users`(`user_id`) ON DELETE SET NULL ON UPDATE CASCADE,
        CONSTRAINT `fk_repairs_assignee` FOREIGN KEY (`assigned_to`)
            REFERENCES `users`(`user_id`) ON DELETE SET NULL ON UPDATE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $success[] = 'repairs';

    // ---- 8. support_messages ----
    $pdo->exec("CREATE TABLE `support_messages` (
        `message_id` INT AUTO_INCREMENT PRIMARY KEY,
        `sender_id` INT NOT NULL,
        `receiver_id` INT NOT NULL,
        `message_text` TEXT NOT NULL,
        `is_read` TINYINT(1) NOT NULL DEFAULT 0,
        `sent_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_msg_receiver` (`receiver_id`, `is_read`),
        CONSTRAINT `fk_msg_sender` FOREIGN KEY (`sender_id`)
            REFERENCES `users`(`user_id`) ON DELETE CASCADE ON UPDATE CASCADE,
        CONSTRAINT `fk_msg_receiver` FOREIGN KEY (`receiver_id`)
            REFERENCES `users`(`user_id`) ON DELETE CASCADE ON UPDATE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $success[] = 'support_messages';

    // ---- 9. audit_log ----
    $pdo->exec("CREATE TABLE `audit_log` (
        `log_id` INT AUTO_INCREMENT PRIMARY KEY,
        `user_id` INT NOT NULL,
        `action` VARCHAR(40) NOT NULL,
        `details` TEXT,
        `log_timestamp` DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_audit_user` (`user_id`),
        CONSTRAINT `fk_audit_user` FOREIGN KEY (`user_id`)
            REFERENCES `users`(`user_id`) ON DELETE CASCADE ON UPDATE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $success[] = 'audit_log';

    // ---- 10. notifications ----
    $pdo->exec("CREATE TABLE `notifications` (
        `notification_id` INT AUTO_INCREMENT PRIMARY KEY,
        `user_id` INT NOT NULL,
        `type` ENUM('due_soon','due_today','overdue','auto_deposit','payment','approval','system','rejected') NOT NULL DEFAULT 'system',
        `title` VARCHAR(200) NOT NULL,
        `message` TEXT NOT NULL,
        `link_to` VARCHAR(80) DEFAULT NULL,
        `is_read` TINYINT(1) NOT NULL DEFAULT 0,
        `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_notif_user` (`user_id`, `is_read`),
        CONSTRAINT `fk_notif_user` FOREIGN KEY (`user_id`)
            REFERENCES `users`(`user_id`) ON DELETE CASCADE ON UPDATE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $success[] = 'notifications';

    // ---- 11. payment_approvals ----
    $pdo->exec("CREATE TABLE `payment_approvals` (
        `approval_id` INT AUTO_INCREMENT PRIMARY KEY,
        `payment_id` INT NOT NULL,
        `approver_id` INT NOT NULL,
        `action` ENUM('SUBMITTED','APPROVED','REJECTED') NOT NULL,
        `notes` TEXT,
        `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_appr_payment` (`payment_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $success[] = 'payment_approvals';

    // ---- 12. landing_config ----
    $pdo->exec("CREATE TABLE `landing_config` (
        `config_id` INT PRIMARY KEY DEFAULT 1,
        `hero_title` VARCHAR(200) NOT NULL,
        `hero_subtitle` VARCHAR(500) NOT NULL,
        `about_us` TEXT DEFAULT NULL,
        `contact_email` VARCHAR(120) DEFAULT NULL,
        `contact_phone` VARCHAR(40) DEFAULT NULL,
        `contact_address` VARCHAR(200) DEFAULT NULL,
        `contact_hours` VARCHAR(200) DEFAULT NULL,
        `contact_facebook` VARCHAR(200) DEFAULT NULL,
        `contact_instagram` VARCHAR(200) DEFAULT NULL,
        `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("INSERT INTO `landing_config`
        (`config_id`, `hero_title`, `hero_subtitle`, `about_us`,
         `contact_email`, `contact_phone`, `contact_address`,
         `contact_hours`, `contact_facebook`, `contact_instagram`)
        VALUES (1,
            'Student Housing & Maintenance Portal',
            'Streamlined room assignments, automated utility billing, and fast maintenance response.',
            'DormFlow is a comprehensive student housing management system.',
            'support@dormflow.app',
            '+63 912 345 6789',
            '123 University Avenue, Manila',
            'Mon-Fri: 8:00 AM - 5:00 PM',
            '',
            '')");
    $success[] = 'landing_config';

    // ---- 14. login_attempts ----
    $pdo->exec("CREATE TABLE `login_attempts` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `user_id` VARCHAR(50) DEFAULT NULL,
        `ip_address` VARCHAR(45) DEFAULT NULL,
        `success` TINYINT(1) NOT NULL DEFAULT 0,
        `attempted_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_login_user` (`user_id`, `attempted_at`),
        INDEX `idx_login_ip` (`ip_address`, `attempted_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $success[] = 'login_attempts';


    // ============================================================
    // VERIFY
    // ============================================================
    echo "<h2>Verifying tables...</h2>";
    echo "<table><thead><tr><th>Table</th><th>Status</th><th>Rows</th></tr></thead><tbody>";

    $allTables = [
        'schema_version', 'users', 'rooms', 'applications', 'bills',
        'payments', 'repairs', 'support_messages', 'audit_log',
        'notifications', 'payment_approvals', 'landing_config',
        'login_attempts'
    ];

    foreach ($allTables as $t) {
        try {
            $row = $pdo->query("SELECT COUNT(*) c FROM `$t`")->fetch();
            $count = (int)$row['c'];
            echo "<tr><td><code>$t</code></td><td class='ok'>✓ OK</td><td>$count</td></tr>";
        } catch (Exception $e) {
            $failed[] = $t;
            echo "<tr><td><code>$t</code></td><td class='err'>✗ FAILED</td><td>—</td></tr>";
        }
    }
    echo "</tbody></table>";

    if (empty($failed)) {
        echo "<h2 class='ok'>🎉 Setup Complete — All 13 tables created!</h2>";
        echo "<div class='box'>";
        echo "<p><b>Next steps:</b></p>";
        echo "<ol>";
        echo "<li><b style='color:#FF453A;'>DELETE</b> <code>php/setup.php</code> — security risk!</li>";
        echo "<li>Create the first Superadmin (there is no public registration and no default password): open <a href='bootstrap_superadmin.php'>bootstrap_superadmin.php</a> on this computer, choose a name and a strong password, then <b style='color:#FF453A;'>DELETE</b> that file too.</li>";
        echo "<li>Sign in at <a href='../index.html'>DormFlow</a> with the System ID that page shows you. Create all other accounts from the <b>Accounts</b> panel.</li>";
        echo "</ol>";
        echo "</div>";
        echo "<div class='box' style='border-left-color:#30D158;'>";
        echo "<p><b>Test:</b> <a href='index.php?action=ping'>index.php?action=ping</a></p>";
        echo "</div>";
    } else {
        echo "<h2 class='err'>⚠ Setup partially failed</h2>";
        echo "<p>Failed: <code>" . implode(', ', $failed) . "</code></p>";
    }

} catch (Exception $e) {
    echo "<h2 class='err'>Setup Failed</h2>";
    echo "<pre>" . htmlspecialchars($e->getMessage()) . "</pre>";
}

echo "</body></html>";