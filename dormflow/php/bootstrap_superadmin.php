<?php
/**
 * ============================================================
 * DormFlow — First Superadmin provisioning (one time, local only)
 * ------------------------------------------------------------
 * DormFlow has no public registration, so the very first Superadmin has to
 * be created by whoever installs the system. This script does that:
 *
 *   • Works only from the machine that runs the server (or the command line).
 *   • Works only while the system has NO approved Superadmin. After that it
 *     refuses to run; further Superadmins are created by an existing
 *     Superadmin inside DormFlow (Accounts panel), up to SUPERADMIN_LIMIT.
 *   • There is no default password. You choose it here; it is stored only as
 *     a bcrypt hash and is never printed or logged.
 *
 * Browser :  http://localhost/dormflow/php/bootstrap_superadmin.php
 * Terminal:  php php/bootstrap_superadmin.php
 *
 * DELETE THIS FILE after the first Superadmin exists.
 * ============================================================
 */

$isCli = (PHP_SAPI === 'cli');

require_once __DIR__ . '/config.php';

/* ---- Make sure the database exists before touching db() (which would exit with JSON) ---- */
function boot_db_ready(): ?string {
    try {
        new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        return null;
    } catch (PDOException $e) {
        return 'Database "' . DB_NAME . '" is not ready. Run php/setup.php first.';
    }
}

if (!$isCli) {
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
        http_response_code(403);
        exit('Local access only.');
    }
}

if ($err = boot_db_ready()) {
    if ($isCli) { fwrite(STDERR, $err . PHP_EOL); exit(1); }
    http_response_code(500);
    exit(htmlspecialchars($err, ENT_QUOTES, 'UTF-8'));
}

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/migrations.php';
run_migrations();

/** True while the system still has no approved Superadmin. */
function boot_is_open(): bool {
    return (int)db()->query("SELECT COUNT(*) FROM users WHERE role = 'superadmin' AND status = 'approved'")->fetchColumn() === 0;
}

/**
 * Creates the first Superadmin. Returns the generated System ID.
 * @throws RuntimeException with a message that is safe to show.
 */
function boot_create(string $name, string $password): string {
    if ($e = validate_name($name)) throw new RuntimeException($e);
    if ($e = validate_password_policy($password)) throw new RuntimeException($e);

    $pdo = db();
    // One provisioning at a time, even if two people open the page together.
    $got = (int)$pdo->query("SELECT GET_LOCK('dormflow_bootstrap_superadmin', 5)")->fetchColumn();
    if ($got !== 1) throw new RuntimeException('Another setup is running. Try again in a moment.');
    try {
        if (!boot_is_open()) throw new RuntimeException('A Superadmin already exists. This script is now closed.');

        $pdo->beginTransaction();
        try {
            $pdo->prepare(
                "INSERT INTO users (user_code, full_name, password, role, status, approved_at, last_seen, is_online,
                                    must_change_password, password_changed_at, rules_accepted_at, rules_version)
                 VALUES (?, ?, ?, 'superadmin', 'approved', NOW(), NOW(), 0, 0, NOW(), NOW(), ?)"
            )->execute(['TMP-' . bin2hex(random_bytes(8)), $name, hash_password($password), (int)RULES_VERSION]);
            $id = (int)$pdo->lastInsertId();

            $code = null;
            for ($i = 0; $i < 1000 && $code === null; $i++) {
                $try = build_system_id('superadmin', $id + $i);
                $c = $pdo->prepare('SELECT COUNT(*) FROM users WHERE user_code = ?');
                $c->execute([$try]);
                if ((int)$c->fetchColumn() === 0) $code = $try;
            }
            if ($code === null) throw new RuntimeException('Could not generate a unique System ID.');
            $pdo->prepare('UPDATE users SET user_code = ?, approved_by = ? WHERE user_id = ?')->execute([$code, $id, $id]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        log_audit($id, 'ACCOUNT_CREATE', "Initial Superadmin provisioned: $name ($code)");
        try { require_once __DIR__ . '/enhancements.php'; approval_sync(); } catch (Throwable $e) { /* history is best effort */ }
        return $code;
    } finally {
        $pdo->query("SELECT RELEASE_LOCK('dormflow_bootstrap_superadmin')");
    }
}

/* ============================ COMMAND LINE ============================ */
if ($isCli) {
    if (!boot_is_open()) { fwrite(STDERR, "A Superadmin already exists. Nothing to do.\n"); exit(1); }

    $read = function (string $prompt, bool $hidden) {
        echo $prompt;
        $tty = $hidden && function_exists('posix_isatty') && @posix_isatty(STDIN) && stripos(PHP_OS, 'WIN') !== 0;
        if ($tty) shell_exec('stty -echo');
        $line = fgets(STDIN);
        if ($tty) { shell_exec('stty echo'); echo PHP_EOL; }
        return $line === false ? '' : rtrim($line, "\r\n");
    };

    $name = $read('Full name of the first Superadmin: ', false);
    $pw1  = $read('Password (min ' . MIN_PASSWORD_LENGTH . ' characters): ', true);
    $pw2  = $read('Repeat password: ', true);
    if (!hash_equals($pw1, $pw2)) { fwrite(STDERR, "Passwords do not match.\n"); exit(1); }
    try {
        $code = boot_create(trim($name), $pw1);
    } catch (RuntimeException $e) { fwrite(STDERR, $e->getMessage() . PHP_EOL); exit(1); }
    echo "Superadmin created. System ID: $code\nSign in at the DormFlow login page, then delete php/bootstrap_superadmin.php.\n";
    exit(0);
}

/* ============================== BROWSER =============================== */
$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$open = boot_is_open();
$msg = ''; $error = ''; $created = null;

if ($open && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    // Refuse a form that was posted from another website.
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin !== '') {
        $oHost = (string)parse_url($origin, PHP_URL_HOST);
        $oPort = parse_url($origin, PHP_URL_PORT);
        $oAuthority = $oHost . ($oPort ? ':' . $oPort : '');
        if (strcasecmp($oAuthority, (string)($_SERVER['HTTP_HOST'] ?? '')) !== 0) {
            http_response_code(403);
            exit('Cross-site request refused.');
        }
    }
    $name = trim((string)($_POST['name'] ?? ''));
    $pw1  = (string)($_POST['password'] ?? '');
    $pw2  = (string)($_POST['password2'] ?? '');
    if (!hash_equals($pw1, $pw2)) {
        $error = 'The two passwords do not match.';
    } else {
        try { $created = boot_create($name, $pw1); $open = false; }
        catch (RuntimeException $e) { $error = $e->getMessage(); $open = boot_is_open(); }
    }
}
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>DormFlow — First Superadmin</title>
<style>
  :root { color-scheme: light dark; --bg:#E6EDF8; --card:#F5F8FD; --text:#1B2B4B; --muted:#5B6E94; --accent:#2F5FD0; --line:rgba(47,95,208,.18); --bad:#B3261E; --good:#1E7A46; }
  @media (prefers-color-scheme: dark) { :root { --bg:#061532; --card:#0E2757; --text:#F2F6FF; --muted:#9DB5E4; --accent:#86B6FF; --line:rgba(150,190,255,.22); --bad:#FF8A80; --good:#7DDBA3; } }
  * { box-sizing: border-box; }
  body { margin:0; padding:32px 16px; background:var(--bg); color:var(--text); font-family:'DM Sans',system-ui,-apple-system,'Segoe UI',sans-serif; }
  main { max-width:460px; margin:0 auto; background:var(--card); border:1px solid var(--line); border-radius:16px; padding:24px; }
  h1 { font-size:22px; margin:0 0 6px; } p { color:var(--muted); font-size:14px; line-height:1.5; }
  label { display:block; font-size:13px; font-weight:600; margin:14px 0 6px; }
  input { width:100%; padding:11px 12px; border-radius:10px; border:1px solid var(--line); background:transparent; color:var(--text); font-size:15px; }
  button { margin-top:18px; width:100%; padding:12px; border:0; border-radius:10px; background:var(--accent); color:#fff; font-size:15px; font-weight:600; cursor:pointer; }
  .err { color:var(--bad); font-size:14px; margin-top:12px; } .good { color:var(--good); }
  .id { font-size:26px; font-weight:700; letter-spacing:.04em; color:var(--accent); margin:10px 0; }
</style>
</head>
<body>
<main>
  <h1>First Superadmin</h1>
  <?php if ($created): ?>
    <p class="good"><b>Superadmin created.</b> This is the System ID you sign in with:</p>
    <div class="id"><?= $h($created) ?></div>
    <p>Sign in on the DormFlow login page with this ID and the password you just chose. Then <b>delete <code>php/bootstrap_superadmin.php</code></b>. It will refuse to run again anyway.</p>
  <?php elseif (!$open): ?>
    <p>A Superadmin already exists, so this setup page is closed. Additional Superadmins are created by a signed-in Superadmin from the <b>Accounts</b> panel. You can delete this file.</p>
  <?php else: ?>
    <p>Create the first Superadmin account. There is no default password: choose a strong one. This page only works on this computer and only until a Superadmin exists.</p>
    <?php if ($error): ?><div class="err"><?= $h($error) ?></div><?php endif; ?>
    <form method="post" autocomplete="off">
      <label for="name">Full name</label>
      <input id="name" name="name" required maxlength="120" value="<?= $h($_POST['name'] ?? '') ?>">
      <label for="password">Password (min <?= (int)MIN_PASSWORD_LENGTH ?> characters)</label>
      <input id="password" name="password" type="password" required minlength="<?= (int)MIN_PASSWORD_LENGTH ?>" maxlength="<?= (int)MAX_PASSWORD_LENGTH ?>" autocomplete="new-password">
      <label for="password2">Repeat password</label>
      <input id="password2" name="password2" type="password" required autocomplete="new-password">
      <button type="submit">Create Superadmin</button>
    </form>
  <?php endif; ?>
</main>
</body>
</html>
