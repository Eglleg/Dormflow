<?php
/**
 * DormFlow session bootstrap.
 * Must run before any response body/output is sent.
 *
 * Sessions are per browser TAB, not per browser: the page keeps its own session token in
 * sessionStorage and sends it in the X-Session-Token header. No shared cookie is used, so
 * different accounts can be logged in at the same time in different tabs or windows of the
 * same browser without logging each other out.
 */
if (session_status() !== PHP_SESSION_ACTIVE) {
    ini_set('session.use_strict_mode', '1');   // unknown/forged IDs are replaced, never adopted
    ini_set('session.use_cookies', '0');       // never read or set a shared cookie
    ini_set('session.use_trans_sid', '0');

    session_name('DORMFLOWSESSID');

    $token = $_SERVER['HTTP_X_SESSION_TOKEN'] ?? '';
    $validToken = is_string($token) && preg_match('/^[A-Za-z0-9,-]{22,256}$/', $token) === 1;
    $isLogin = (($_GET['action'] ?? '') === 'auth_login');

    if ($validToken) {
        session_id($token);
    }

    if ($validToken || $isLogin) {
        session_start();
    } else {
        // Anonymous request (landing page, registration): no session needed.
        $_SESSION = [];
    }
}
