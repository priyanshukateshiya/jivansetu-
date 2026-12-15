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
    /* The field rules live in api/_rules.php, shared with api/login.php, and
       come back all at once: an empty email and an empty password are two
       messages from one click, each under its own box. */
    [$errors, $v] = validate_login();
    if ($errors) page_fail_fields($errors);

    /* the same small delay on every attempt, right or wrong, so timing cannot
       be used to find out whether an email exists */
    usleep(random_int(120000, 260000));

    $u = row('SELECT * FROM users WHERE email = ?', [$v['email']]);

    /* One message for a wrong email and a wrong password. It outlines both
       boxes and sits under the second, so the form never hints at which. */
    if (!$u || !password_verify($v['password'], $u['password_hash'])) {
        page_fail_fields(['login' => 'Email or password is not correct.']);
    }
    if ($u['status'] === 'blocked') {
        page_fail_fields(['login' => 'This account has been blocked. Please contact the administrator.']);
    }

    /* rehash if the cost factor has moved on since this account was created */
    if (password_needs_rehash($u['password_hash'], PASSWORD_DEFAULT)) {
        run('UPDATE users SET password_hash = ? WHERE id = ?',
            [password_hash($v['password'], PASSWORD_DEFAULT), $u['id']]);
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
      <!-- novalidate: js/app.js answers under every box at once instead of the
           browser's one popup at a time; api/_rules.php is what decides. -->
      <form class="loginbox" method="post" action="login.php" novalidate>
        <?= csrf_field() ?>
        <h2>Welcome back</h2>
        <p class="sub" style="margin:6px 0 22px">Log in to continue to your dashboard.</p>

        <div class="row" style="gap:16px">
          <div>
            <label class="f" for="lu">Email address</label>
            <input id="lu" name="email" type="email" required maxlength="190" autocomplete="username"
                   value="<?= e(old('email')) ?>"<?= err_attrs('lu', 'login') ?><?= $bad === 'lu' ? ' autofocus' : '' ?>>
            <?= err_slot('lu') ?>
          </div>
          <div>
            <div style="display:flex;align-items:baseline;gap:10px">
              <label class="f" for="lp" style="flex:1">Password</label>
              <button type="button" data-href="forgot-password.php"
                      style="background:none;border:0;color:var(--red);font:inherit;font-size:12px;
                             font-weight:600;text-decoration:underline;padding:0">Forgot password?</button>
            </div>
            <input id="lp" name="password" type="password" required autocomplete="current-password"<?= err_attrs('lp', 'login') ?><?= in_array($bad, ['lp', 'login'], true) ? ' autofocus' : '' ?>>
            <?= err_slot('lp') ?>
            <?= err_slot('login') ?>
          </div>
        </div>
        <button class="btn" style="width:100%;margin-top:20px" data-busy="Checking…">Log in</button>

        <div class="swap">New to JivanSetu? <button type="button" data-href="register.php">Create an account</button></div>
      </form>
    </div>
  </div>
</section>

<?php page_foot(); ?>
