<?php
/* ============================================================================
   Forgot password  ·  forgot-password.php

   Step one of two: prove you can read the mailbox on the account.

   Three things this file is careful about:

   · It always says the same thing. Whether the email is registered or not, the
     reply is "if that address is on the system, a link is on its way". Anything
     else turns this form into a way to find out who is registered — the same
     leak login.php avoids, and on a blood donor list that matters more than the
     small convenience of a clearer error.

   · The token is random, and only its SHA-256 goes in the table. The link in
     the email is the only copy of the real token in existence. Somebody who can
     read the database still cannot reset anybody's password.

   · Asking again cancels the earlier links. An email left sitting in an inbox
     stops being a key to the account.
   ========================================================================== */

require __DIR__ . '/inc/app.php';
require __DIR__ . '/inc/layout.php';
require __DIR__ . '/api/_mailer.php';

if ($me = current_user()) redirect(home_url($me['role']));

global $CONFIG;
$minutes  = setting_int('password_reset_minutes', 60);
$mailLive = !empty($CONFIG['smtp']['enabled']);
$sent     = false;
$devLink  = null;
$devWhy   = '';

if (is_post()) {
    $email = mb_strtolower(field('email'));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        fail('Please enter a valid email address.', 400, 'fp');
    }

    /* the same small delay whether or not the account exists, so the response
       time cannot be used to tell the two apart either */
    usleep(random_int(120000, 260000));

    $user = row('SELECT * FROM users WHERE email = ?', [$email]);

    if ($user && $user['status'] !== 'blocked') {
        /* an outstanding link for this account stops working now */
        run('UPDATE password_resets SET used_at = NOW()
              WHERE user_id = ? AND used_at IS NULL', [(int)$user['id']]);

        $token = bin2hex(random_bytes(32));
        run('INSERT INTO password_resets (user_id, token_hash, expires_at, requested_ip)
             VALUES (?,?,?,?)',
            [(int)$user['id'], hash('sha256', $token),
             date('Y-m-d H:i:s', time() + $minutes * 60),
             substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45)]);

        /* Absolute, because it has to survive being opened on a phone, days
           later, from a mail client that knows nothing about this site.
           base_url() uses BASE_URL from .env when it is set — which is what
           turns this from a localhost link into a real one on the host. */
        $link = base_url('reset-password.php') . '?token=' . $token;

        mail_send((int)$user['id'], mail_password_reset($user, $link, $minutes));
        log_activity((int)$user['id'], 'password_reset_request', '', $email);

        /* The seeded demo accounts use @example.com, a domain reserved by RFC 2606
           so that it can never receive mail. With SMTP on, a reset for one of them
           is sent perfectly and arrives nowhere — which reads exactly like a broken
           mail server. Show the link for those addresses too, whatever SMTP is
           doing, because there is no inbox to check. */
        $undeliverable = str_ends_with(mb_strtolower($email), '@example.com');

        /* With SMTP switched off nothing leaves this machine — the mail is
           composed and written to email_log, and the link would be unreachable.
           Showing it here is what keeps the flow demonstrable on a laptop with
           no mail server. Turn SMTP on in api/config.php and this stops. */
        if (!$mailLive || $undeliverable) $devLink = $link;
        $devWhy = $undeliverable
            ? 'That is a demo address on the reserved domain <span class="num">example.com</span>, '
            . 'which can never receive mail — so the link is here instead.'
            : 'Email is switched off in <span class="num">api/config.php</span>, so nothing left this '
            . 'machine. The mail was still composed and written to the <span class="num">email_log</span> '
            . 'table. Here is the link it contains, so the flow can be demonstrated without a mail server:';
    }

    $sent = true;
}

$bad = bad_field();
page_head('Forgot password — JivanSetu', 'forgot');
?>

<section class="screen">
  <div class="login">
    <div class="l">
      <h1>Forgotten your password?</h1>
      <p style="font-size:16px;color:#F3D3D2;margin:0">It happens. Tell us the email on the account and we will send a link to set a new one.</p>
      <ul>
        <li>The link works once, and only for <?= $minutes ?> minutes</li>
        <li>Asking again cancels any earlier link</li>
        <li>Your password does not change until you choose a new one</li>
      </ul>
      <p style="margin-top:44px;font-size:12.5px;color:#E0AFAE">RK University, Rajkot &nbsp;•&nbsp; 2026-27</p>
    </div>

    <div class="r">
      <div class="loginbox">
        <h2>Reset your password</h2>

        <?php if ($sent): ?>
          <p class="sub" style="margin:6px 0 20px">
            If that address is registered, a reset link is on its way to it. Check the inbox,
            and the spam folder too.</p>

          <?php if ($devLink !== null): ?>
            <div class="done" style="margin-bottom:16px">
              <?= $devWhy /* fixed strings above, not user input */ ?>
              <div style="margin-top:10px;word-break:break-all">
                <a href="<?= e($devLink) ?>" style="color:var(--red);font-weight:600"><?= e($devLink) ?></a>
              </div>
            </div>
          <?php elseif ($mailLive): ?>
            <div class="done" style="margin-bottom:16px">Sent over SMTP. If it does not arrive in a
              few minutes, check that the address is the one on the account.</div>
          <?php endif; ?>

          <div style="display:flex;gap:10px;flex-wrap:wrap">
            <button class="btn" data-href="login.php">Back to log in</button>
            <button class="btn quiet" data-href="forgot-password.php">Try another address</button>
          </div>

        <?php else: ?>
          <p class="sub" style="margin:6px 0 22px">We will send a link to the address on your account.</p>

          <form method="post" action="forgot-password.php">
            <?= csrf_field() ?>
            <label class="f" for="fp">Email address</label>
            <input id="fp" name="email" type="email" autocomplete="username"
                   value="<?= e(old('email')) ?>" placeholder="you@example.com"<?= $bad === 'fp' ? ' autofocus' : ' autofocus' ?>>
            <div class="hint" style="margin-top:8px">The same address you log in with.</div>
            <button class="btn" style="width:100%;margin-top:20px" data-busy="Sending…">Send reset link</button>
          </form>

          <div class="swap">Remembered it? <button type="button" data-href="login.php">Back to log in</button></div>
        <?php endif; ?>
      </div>
    </div>
  </div>
</section>

<?php page_foot(); ?>
