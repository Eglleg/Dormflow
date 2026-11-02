<?php
/**
 * DormFlow — Local PIN Inbox (localhost only)
 * Open: http://localhost/dormflow/php/pin_inbox.php
 *
 * Shows the active "Forgot password" PINs. Stands in for email/SMS while you
 * develop on localhost. Remote visitors get 403. Before going live, replace the
 * pin_outbox_add() call in index.php (auth_forgot_request) with real email/SMS
 * delivery and DELETE this file.
 */
require_once __DIR__ . '/db.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

if (!is_local_request()) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit("Local access only.\n");
}

$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$entries = array_reverse(pin_outbox_read());

if (($_GET['format'] ?? '') === 'json') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['count' => count($entries)]);
    exit;
}
header('Content-Type: text/html; charset=utf-8');
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>DormFlow — PIN Inbox</title>
<style>
  :root { color-scheme: light dark; --bg:#E6EDF8; --card:#F5F8FD; --text:#1B2B4B; --muted:#5B6E94; --accent:#2F5FD0; --line:rgba(47,95,208,.18); }
  @media (prefers-color-scheme: dark) { :root { --bg:#061532; --card:#0E2757; --text:#F2F6FF; --muted:#9DB5E4; --accent:#86B6FF; --line:rgba(150,190,255,.22); } }
  * { box-sizing: border-box; }
  body { margin:0; padding:32px 16px; background:var(--bg); color:var(--text); font-family:'DM Sans',system-ui,-apple-system,'Segoe UI',sans-serif; }
  main { max-width:560px; margin:0 auto; }
  h1 { font-size:22px; margin:0 0 4px; }
  p.sub { margin:0 0 24px; color:var(--muted); font-size:14px; line-height:1.5; }
  .card { background:var(--card); border:1px solid var(--line); border-radius:16px; padding:18px 20px; margin-bottom:14px; }
  .who { font-weight:600; } .meta { color:var(--muted); font-size:13px; margin-top:2px; }
  .pin { font-size:34px; letter-spacing:.28em; font-weight:700; color:var(--accent); margin:12px 0 4px; font-variant-numeric:tabular-nums; }
  .left { font-size:13px; color:var(--muted); }
  .empty { text-align:center; color:var(--muted); padding:40px 0; }
</style>
</head>
<body>
<main>
  <h1>PIN Inbox</h1>
  <p class="sub">Local only. PINs from “Forgot password” appear here and expire automatically. This page refreshes every 5 seconds.</p>
  <?php if (!$entries): ?>
    <div class="empty">No active PINs.</div>
  <?php else: foreach ($entries as $e): ?>
    <div class="card">
      <div class="who"><?= $h($e['full_name'] ?? '') ?></div>
      <div class="meta"><?= $h($e['user_code'] ?? '') ?> · <?= $h($e['role'] ?? '') ?></div>
      <div class="pin"><?= $h($e['pin'] ?? '') ?></div>
      <div class="left" data-exp="<?= (int)($e['expires_ts'] ?? 0) ?>">Expires soon</div>
    </div>
  <?php endforeach; endif; ?>
</main>
<script>
  function tick() {
    document.querySelectorAll('[data-exp]').forEach(function (el) {
      var s = Math.max(0, parseInt(el.dataset.exp, 10) - Math.floor(Date.now() / 1000));
      el.textContent = 'Expires in ' + Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0');
    });
  }
  tick(); setInterval(tick, 1000);
  setTimeout(function () { location.reload(); }, 5000);
</script>
</body>
</html>
