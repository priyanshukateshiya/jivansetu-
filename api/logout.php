<?php
/* POST api/logout.php — ends the session and clears the cookie. */

require_once __DIR__ . '/_bootstrap.php';

$u = current_user();
if ($u) log_activity((int)$u['id'], 'logout', $u['role']);

$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $p = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000,
        $p['path'], $p['domain'], $p['secure'], $p['httponly']);
}
session_destroy();

ok(['go' => 'home']);
