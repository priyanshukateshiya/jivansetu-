<?php
/* ============================================================================
   Reset password  ·  reset-password.php?token=…

   Step two of two: the link proves the person can read the mailbox, so they may
   choose a new password.

   The token is looked up by its SHA-256, never by the value itself, and the row
   must be unused and unexpired. Changing the password does three things in one
   transaction — sets the hash, marks that link used, and cancels every other
   outstanding link for the account — so a second copy of the mail is worthless
   the moment the first one is spent.

   The session is deliberately NOT logged in afterwards. Whoever reset it should
   prove the new password works by typing it, and if the reset was not their
   doing, the attacker does not land inside the account.
   ========================================================================== */

require __DIR__ . '/inc/app.php';
require __DIR__ . '/inc/layout.php';

if ($me = current_user()) redirect(home_url($me['role']));

/* The token arrives in the query string on the first visit and in the form on
   submit, because the form posts to a bare URL — a token in a query string ends
   up in server logs and in the Referer header of anything the page loads. */
$token = field('token');
if ($token === '' || !preg_match('/^[a-f0-9]{64}$/', $token)) {
    fail('That reset link is not valid. Ask for a new one.', 400);
}

$reset = row(
    'SELECT r.*, u.email, u.name, u.role, u.status
       FROM password_resets r
       JOIN users u ON u.id = r.user_id
      WHERE r.token_hash = ?', [hash('sha256', $token)]);

$why = match (true) {
    !$reset                             => 'That reset link is not valid. It may already have been used.',
    $reset['used_at'] !== null          => 'That reset link has already been used. Ask for a new one.',
    strtotime($reset['expires_at']) < time()
                                        => 'That reset link has expired. Ask for a new one.',
    $reset['status'] === 'blocked'      => 'This account has been blocked. Please contact the administrator.',
    default                             => null,
};

if ($why !== null) {
    page_head('Reset password — JivanSetu', 'reset');
    ?>
    <section class="screen">
      <div class="login">
        <div class="l">
          <h1>That link no longer works</h1>
          <p style="font-size:16px;color:#F3D3D2;margin:0">A reset link is single use, and expires
            <?= setting_int('password_reset_minutes', 60) ?> minutes after it is sent.</p>
          <p style="margin-top:44px;font-size:12.5px;color:#E0AFAE">RK University, Rajkot &nbsp;•&nbsp; 2026-27</p>
        </div>
        <div class="r">
          <div class="loginbox">
            <h2>Link not usable</h2>
            <p class="sub" style="margin:6px 0 20px"><?= e($why) ?></p>
            <div style="display:flex;gap:10px;flex-wrap:wrap">
              <button class="btn" data-href="forgot-password.php">Send a new link</button>
              <button class="btn quiet" data-href="login.php">Back to log in</button>
            </div>
          </div>
        </div>
      </div>
    </section>
    <?php
    page_foot();
    exit;
}

/* ------------------------------------------------------------------- submit */
if (is_post()) {
    $next  = (string)($_POST['password']  ?? '');
    $again = (string)($_POST['password2'] ?? '');

    if (strlen($next) < 6) fail('The new password must be at least 6 characters.', 400, 'password');
    if ($next !== $again)  fail('The two passwords do not match.', 400, 'password2');

    db()->beginTransaction();
    try {
        run('UPDATE users SET password_hash = ? WHERE id = ?',
            [password_hash($next, PASSWORD_DEFAULT), (int)$reset['user_id']]);

        run('UPDATE password_resets SET used_at = NOW() WHERE id = ?', [(int)$reset['id']]);

        /* any other link still outstanding for this account dies with it */
        run('UPDATE password_resets SET used_at = NOW()
              WHERE user_id = ? AND used_at IS NULL', [(int)$reset['user_id']]);

        db()->commit();
    } catch (Throwable $e) {
        db()->rollBack();
        throw $e;
    }

    /* the account holder is told, in the app, that this happened — so a reset
       they did not ask for is visible next time they log in */
    run('INSERT INTO notifications (user_id, kind, tag, title, message, who_line) VALUES (?,?,?,?,?,?)',
        [(int)$reset['user_id'], 'system', 'Info',
         'Your password was changed',
         'Changed on ' . date('j M Y') . ' at ' . date('g:i A')
           . ' using a reset link. If this was not you, contact the administrator.',
         'JivanSetu']);

    log_activity((int)$reset['user_id'], 'password_reset_done', '', $reset['email']);

    flash('Password changed. Log in with the new one.');
    redirect('login.php');
}

$bad = bad_field();
$minutesLeft = max(1, (int)ceil((strtotime($reset['expires_at']) - time()) / 60));

page_head('Reset password — JivanSetu', 'reset');
?>

<section class="screen">
  <div class="login">
    <div class="l">
      <h1>Choose a new password</h1>
      <p style="font-size:16px;color:#F3D3D2;margin:0">You are resetting the password for
        <b><?= e($reset['email']) ?></b>.</p>
      <ul>
        <li>At least 6 characters</li>
        <li>This link expires in <?= $minutesLeft ?> minute<?= $minutesLeft === 1 ? '' : 's' ?></li>
        <li>It stops working the moment you use it</li>
      </ul>
      <p style="margin-top:44px;font-size:12.5px;color:#E0AFAE">RK University, Rajkot &nbsp;•&nbsp; 2026-27</p>
    </div>

    <div class="r">
      <div class="loginbox">
        <h2>New password</h2>
        <p class="sub" style="margin:6px 0 22px">Signed in as nobody — you will log in with the new
          password once it is saved.</p>

        <form method="post" action="reset-password.php">
          <?= csrf_field() ?>
          <input type="hidden" name="token" value="<?= e($token) ?>">
          <div class="row" style="gap:16px">
            <div><label class="f" for="np1">New password</label>
              <input id="np1" name="password" type="password" autocomplete="new-password"
                     placeholder="At least 6 characters"<?= $bad === 'password' ? ' autofocus' : ' autofocus' ?>></div>
            <div><label class="f" for="np2">Confirm new password</label>
              <input id="np2" name="password2" type="password" autocomplete="new-password"
                     placeholder="Re-enter it"<?= $bad === 'password2' ? ' autofocus' : '' ?>></div>
          </div>
          <button class="btn" style="width:100%;margin-top:20px" data-busy="Saving…">Save new password</button>
        </form>

        <div class="swap">Changed your mind? <button type="button" data-href="login.php">Back to log in</button></div>
      </div>
    </div>
  </div>
</section>

<?php page_foot(); ?>
