<?php
/* ============================================================================
   POST api/login.php   {email, password}

   One deliberate detail: a wrong email and a wrong password give the same
   message. Telling a stranger "no account with that email" turns the login form
   into a way to find out who is registered — and on a blood donor list, that is
   a privacy leak, not a convenience.
   ========================================================================== */

require_once __DIR__ . '/_bootstrap.php';
require_post();

$email = mb_strtolower(field('email'));
$pass  = (string)(input()['password'] ?? '');

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) fail('Please enter a valid email address.', 400, 'lu');
if ($pass === '')                               fail('Please enter your password.', 400, 'lp');

/* a small delay on every attempt, right or wrong, so timing does not leak
   whether the email exists */
usleep(random_int(120000, 260000));

$u = row('SELECT * FROM users WHERE email = ?', [$email]);

if (!$u || !password_verify($pass, $u['password_hash'])) {
    fail('Email or password is not correct.', 401, 'lp');
}
if ($u['status'] === 'blocked') {
    fail('This account has been blocked. Please contact the administrator.', 403);
}

/* rehash if the cost factor has moved on since this account was created */
if (password_needs_rehash($u['password_hash'], PASSWORD_DEFAULT)) {
    run('UPDATE users SET password_hash = ? WHERE id = ?',
        [password_hash($pass, PASSWORD_DEFAULT), $u['id']]);
}

session_regenerate_id(true);            // a fresh id on privilege change
$_SESSION['uid'] = (int)$u['id'];

log_activity((int)$u['id'], 'login', $u['role']);

ok([
    'user' => public_user($u),
    'go'   => home_page_for($u['role']),
]);
