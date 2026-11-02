<?php
/**
 * DormFlow approvals diagnostic (read-only). Open in your browser:
 *   http://localhost/dormflow/php/diag.php
 * DELETE THIS FILE when you are done.
 */
require_once __DIR__ . '/db.php';
header('Content-Type: text/plain; charset=utf-8');

if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
    http_response_code(403);
    exit("Local access only.\n");
}

$roles = ['superadmin', 'system_admin', 'dorm_admin'];

try {
    $pdo = db();

    echo "== TIME ==\n";
    echo 'PHP timezone: ' . date_default_timezone_get() . ' | PHP now: ' . date('Y-m-d H:i:s') . "\n";
    $t = $pdo->query('SELECT NOW() AS n, @@session.time_zone AS tz, @@sql_mode AS m')->fetch();
    echo 'MySQL now: ' . $t['n'] . ' | MySQL tz: ' . $t['tz'] . "\n";
    echo 'sql_mode: ' . $t['m'] . "\n\n";

    echo "== users.role / users.status column types ==\n";
    foreach (['role', 'status'] as $c) {
        $col = $pdo->query("SHOW COLUMNS FROM users LIKE '$c'")->fetch();
        echo $c . ': ' . ($col ? $col['Type'] : 'MISSING') . "\n";
    }

    echo "\n== Approved approvers (count by role) ==\n";
    foreach ($roles as $r) {
        $s = $pdo->prepare('SELECT COUNT(*) c FROM users WHERE role = ? AND status = "approved"');
        $s->execute([$r]);
        echo $r . ': ' . (int)$s->fetch()['c'] . "\n";
    }

    echo "\n== 15 newest accounts ==\n";
    foreach ($pdo->query('SELECT user_id, user_code, role, status, registered_at, expires_at FROM users ORDER BY user_id DESC LIMIT 15') as $u) {
        echo json_encode($u) . "\n";
    }

    echo "\n== Pending accounts and who can see them ==\n";
    $any = false;
    foreach ($pdo->query('SELECT user_id, user_code, role, expires_at FROM users WHERE status = "pending_approval"') as $u) {
        $any = true;
        $who = [];
        foreach ($roles as $r) {
            if (can_approve($r, $u['role'])) $who[] = $r;
        }
        echo $u['user_code'] . ' (role "' . $u['role'] . '", expires ' . $u['expires_at'] . ') -> visible to: '
            . ($who ? implode(', ', $who) : 'NOBODY') . "\n";
    }
    if (!$any) echo "No accounts are pending_approval.\n";

    echo "\n== 5 newest approval notifications ==\n";
    foreach ($pdo->query('SELECT user_id, title, message, created_at FROM notifications WHERE type = "approval" ORDER BY notification_id DESC LIMIT 5') as $n) {
        echo json_encode($n, JSON_UNESCAPED_UNICODE) . "\n";
    }
} catch (Throwable $e) {
    echo 'ERROR: ' . $e->getMessage() . "\n";
}
