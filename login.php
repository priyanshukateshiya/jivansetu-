<?php
/* ============================================================================
   Log in  ·  login.php   (was login.html)

   The prototype had three "continue as" buttons that walked straight into a
   dashboard. They are gone: there is one way in now, and it is a password
   check against users.password_hash.

   One deliberate detail survives from api/login.php — a wrong email and a wrong
   password give the same message. Telling a stranger "no account with that
   email" turns this form into a way to find out who is registered, and on a
   blood donor list that is a privacy leak, not a convenience.
   ========================================================================== */

require __DIR__ . '/inc/app.php';
require __DIR__ . '/inc/layout.php';

/* already signed in? there is nothing to do here */
if ($me = current_user()) redirect(home_url($me['role']));

if (is_post()) {
    $email = mb_strtolower(field('email'));
    $pass  = (string)($_POST['password'] ?? '');

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) fail('Please enter a valid email address.', 400, 'lu');
    if ($pass === '')                               fail('Please enter your password.', 400, 'lp');

    /* the same small delay on every attempt, right or wrong, so timing cannot
       be used to find out whether an email exists */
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

    $next = $_SESSION['next'] ?? null;
    session_regenerate_id(true);            // a fresh id on privilege change
    $_SESSION['uid'] = (int)$u['id'];
    unset($_SESSION['next']);

    log_activity((int)$u['id'], 'login', $u['role']);
    flash('Welcome back, ' . $u['name'] . '.');
    redirect($next ?: home_url($u['role']));
}

$bad = bad_field();
page_head('Log in — JivanSetu', 'login');
?>

<section class="screen">
  <div class="login">
    <div class="l">
      <h1>Bridge of Life</h1>
      <p style="font-size:16px;color:#F3D3D2;margin:0">A smart blood donor matching and emergency alert system.</p>
      <ul>
        <li>Four checks run on every request</li>
        <li><?= setting_int('donation_interval_days', 90) ?>-day eligibility handled automatically</li>
        <li>Your number stays private until you accept</li>
      </ul>
      <p style="margin-top:44px;font-size:12.5px;color:#E0AFAE">RK University, Rajkot &nbsp;•&nbsp; 2026-27</p>
    </div>

    <div class="r">
      <form class="loginbox" method="post" action="login.php">
        <?= csrf_field() ?>
        <h2>Welcome back</h2>
        <p class="sub" style="margin:6px 0 22px">Log in to continue to your dashboard.</p>

        <div class="row" style="gap:16px">
          <div>
            <label class="f" for="lu">Email address</label>
            <input id="lu" name="email" type="email" autocomplete="username"
                   value="<?= e(old('email')) ?>"<?= $bad === 'lu' ? ' autofocus' : '' ?>>
          </div>
          <div>
            <div style="display:flex;align-items:baseline;gap:10px">
              <label class="f" for="lp" style="flex:1">Password</label>
              <button type="button" data-href="forgot-password.php"
                      style="background:none;border:0;color:var(--red);font:inherit;font-size:12px;
                             font-weight:600;text-decoration:underline;padding:0">Forgot password?</button>
            </div>
            <input id="lp" name="password" type="password" autocomplete="current-password"<?= $bad === 'lp' ? ' autofocus' : '' ?>>
          </div>
        </div>
        <button class="btn" style="width:100%;margin-top:20px" data-busy="Checking…">Log in</button>

        <div class="orline">demo accounts</div>
        <table style="font-size:12.5px">
          <tbody>
            <tr><td>Requester</td><td class="num">priyanshu@example.com</td></tr>
            <tr><td>Donor</td><td class="num">rahul@example.com</td></tr>
            <tr><td>Administrator</td><td class="num">kateshiyapriyanshu8@gmail.com</td></tr>
          </tbody>
        </table>
        <p class="sub" style="margin-top:8px">Password for every seeded account: <b>jivansetu</b></p>

        <div class="swap">New to JivanSetu? <button type="button" data-href="register.php">Create an account</button></div>
      </form>
    </div>
  </div>
</section>

<?php page_foot(); ?>
