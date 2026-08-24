<?php
/* ============================================================================
   Log out  ·  logout.php

   Ends the session, clears the cookie and lands on the public home page.
   api/logout.php does the same thing for the JSON API; this one exists so a
   link in the sidebar does not need JavaScript to work.
   ========================================================================== */

require __DIR__ . '/inc/app.php';

$u = current_user();
if ($u) log_activity((int)$u['id'], 'logout', $u['role']);

$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $p = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000,
        $p['path'], $p['domain'], $p['secure'], $p['httponly']);
}
session_destroy();

/* a fresh session, only so the goodbye survives the redirect */
session_start();
flash('You are logged out.');
redirect('index.php');
