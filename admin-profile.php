<?php
/* ============================================================================
   Admin profile  ·  admin-profile.php   (was admin-profile.html)

   The settings card on the right is what makes "stored as settings, not written
   into the code" literally true. Every number on it is a row in the `settings`
   table that the matching engine reads on the next request — changing the
   radius or the rest period is an UPDATE, not a redeploy.
   ========================================================================== */

require __DIR__ . '/inc/app.php';
require __DIR__ . '/inc/layout.php';
require __DIR__ . '/inc/profile-actions.php';

$me = guard('admin');
$id = (int)$me['id'];

handle_profile_post($me, 'admin-profile.php');

$interval = setting_int('donation_interval_days', 90);
$locked   = (int)scalar(
    "SELECT COUNT(*) FROM users
      WHERE role = 'donor' AND last_donation_date IS NOT NULL
        AND DATEDIFF(CURDATE(), last_donation_date) < ?", [$interval]);
$pending  = (int)scalar("SELECT COUNT(*) FROM donations WHERE status = 'pending'");

$recentActivity = rows(
    'SELECT a.*, u.name AS actor FROM activity_log a
  LEFT JOIN users u ON u.id = a.actor_id
   ORDER BY a.created_at DESC LIMIT 12');

$editable = [
    'search_radius_km'       => ['Default search radius', 'km'],
    'donation_interval_days' => ['Rest period after a verified donation', 'days'],
    'max_open_requests'      => ['Open requests one requester may hold', 'requests'],
    'max_alerts_per_request' => ['Donors alerted per request, nearest first', 'donors'],
    'donor_min_age'          => ['Minimum donor age', 'years'],
    'donor_max_age'          => ['Maximum donor age', 'years'],
];
$bad = bad_field();

page_head('Admin · Profile — JivanSetu', 'admin-profile');
app_open($me, 'admin-profile.php', 'Profile', 'Administrator account and system policy',
         'admin-verify.php', $pending);
?>

<div class="split">
  <div style="display:flex;flex-direction:column;gap:16px">

    <?php photo_card($me, 'admin-profile.php'); ?>

    <div class="card">
      <h3>Account details</h3>
      <form method="post" action="admin-profile.php">
        <?= csrf_field() ?>
        <input type="hidden" name="do" value="save">
        <div class="row r2" style="margin-top:16px">
          <div><label class="f" for="ap1">Full name</label>
            <input id="ap1" name="name" value="<?= e(old('name', $me['name'])) ?>"<?= $bad === 'name' ? ' autofocus' : '' ?>></div>
          <div><label class="f" for="ap2">Mobile number</label>
            <input id="ap2" name="phone" inputmode="numeric" value="<?= e(old('phone', $me['phone'])) ?>"<?= $bad === 'phone' ? ' autofocus' : '' ?>></div>
        </div>
        <div class="row r2" style="margin-top:16px">
          <div><label class="f" for="ap3">Email address</label>
            <input id="ap3" name="email" type="email" value="<?= e(old('email', $me['email'])) ?>"<?= $bad === 'email' ? ' autofocus' : '' ?>></div>
          <div><label class="f" for="ap4">Role</label>
            <input id="ap4" value="Administrator" disabled>
            <div class="hint">A role is not editable from a profile screen, by anyone</div></div>
        </div>
        <div style="margin-top:20px"><button class="btn sm">Save changes</button></div>
      </form>
    </div>

    <?php password_card('admin-profile.php'); ?>

    <div class="card">
      <h3 style="font-size:15px">Recent activity</h3>
      <p class="sub">Who did what — verifications, blocks, closures and logins, straight from activity_log.</p>
      <?php if (!$recentActivity): ?>
        <p class="sub" style="margin-top:8px">Nothing recorded yet.</p>
      <?php else: ?>
        <table style="margin-top:10px">
          <tbody>
            <?php foreach ($recentActivity as $a): ?>
              <tr>
                <td class="who-name" style="white-space:nowrap"><?= e($a['action']) ?></td>
                <td><?= e(trim(($a['target'] ?: '') . ' ' . ($a['detail'] ?: ''))) ?: '<span class="sub">—</span>' ?></td>
                <td class="sub" style="white-space:nowrap"><?= e($a['actor'] ? short_name($a['actor']) : 'system') ?></td>
                <td style="text-align:right;color:var(--mut);white-space:nowrap"><?= e(time_ago($a['created_at'])) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </div>

  </div>

  <div class="grid" style="gap:16px">
    <form class="card" style="background:var(--soft);border-color:#E7CFCE" method="post" action="admin-profile.php">
      <?= csrf_field() ?>
      <input type="hidden" name="do" value="settings">
      <h3 style="font-size:15px">System settings</h3>
      <p class="sub" style="margin-top:6px">Policy, not code. Each of these is a row in the <code>settings</code>
        table that the engine reads on the next request.</p>
      <div style="display:flex;flex-direction:column;gap:14px;margin-top:14px">
        <?php foreach ($editable as $key => [$label, $unit]): ?>
          <div>
            <label class="f" for="s_<?= e($key) ?>"><?= e($label) ?></label>
            <div style="display:flex;gap:8px;align-items:center">
              <input id="s_<?= e($key) ?>" name="<?= e($key) ?>" inputmode="numeric" style="width:90px"
                     value="<?= e(setting($key)) ?>"<?= $bad === $key ? ' autofocus' : '' ?>>
              <span class="sub"><?= e($unit) ?></span>
            </div>
          </div>
        <?php endforeach; ?>
        <div>
          <label class="f" for="s_mail">Send alerts over SMTP</label>
          <select id="s_mail" name="mail_enabled">
            <option value="0"<?= setting('mail_enabled') === '0' ? ' selected' : '' ?>>No — compose and log only</option>
            <option value="1"<?= setting('mail_enabled') === '1' ? ' selected' : '' ?>>Yes — send for real</option>
          </select>
          <div class="hint">With this off, every alert is still composed and written to email_log, so the flow
            stays demonstrable and auditable with no mail server.</div>
        </div>
      </div>
      <div style="margin-top:18px"><button class="btn sm">Save settings</button></div>
    </form>

    <?php
      global $CONFIG;
      $smtp     = $CONFIG['smtp'] ?? ['enabled' => false];
      $hasCreds = !empty($smtp['enabled']);
      $hasPass  = trim((string)($smtp['pass'] ?? '')) !== '';
      $dbOn     = setting('mail_enabled') === '1';
      $sending  = $hasCreds && $dbOn;
    ?>
    <form class="card" method="post" action="admin-profile.php">
      <?= csrf_field() ?>
      <input type="hidden" name="do" value="mailtest">
      <h3 style="font-size:15px">Email delivery</h3>

      <p class="sub" style="margin-top:6px">Both switches have to agree before anything leaves this machine.</p>

      <div style="display:flex;flex-direction:column;gap:9px;margin-top:14px;font-size:13px">
        <div style="display:flex;gap:9px;align-items:center">
          <span class="tag <?= $hasCreds ? 'ok' : 'mute' ?>"><?= $hasCreds ? 'On' : 'Off' ?></span>
          <span><code>smtp.enabled</code> in api/config.php</span>
        </div>
        <div style="display:flex;gap:9px;align-items:center">
          <span class="tag <?= $dbOn ? 'ok' : 'mute' ?>"><?= $dbOn ? 'On' : 'Off' ?></span>
          <span>the setting on the left</span>
        </div>
        <div style="display:flex;gap:9px;align-items:center">
          <span class="tag <?= $hasPass ? 'ok' : 'mute' ?>"><?= $hasPass ? 'Set' : 'Empty' ?></span>
          <span>password for <?= e($smtp['user'] ?: 'no account') ?></span>
        </div>
      </div>

      <?php if ($sending): ?>
        <div class="done" style="margin-top:14px">Sending through
          <span class="num"><?= e($smtp['host']) ?>:<?= (int)$smtp['port'] ?></span>.
          Use the button below to prove it end to end.</div>
      <?php elseif (!$hasPass): ?>
        <div class="banner locked" style="margin-top:14px;padding:13px 16px">
          <div style="flex:1"><div class="m" style="font-size:12.5px">No password in
            <span class="num">api/config.php</span>, so mail is only logged. Gmail needs a 16-character
            App&nbsp;Password from <span class="num">myaccount.google.com/apppasswords</span> — a Google
            account password is rejected.</div></div>
        </div>
      <?php else: ?>
        <div class="banner locked" style="margin-top:14px;padding:13px 16px">
          <div style="flex:1"><div class="m" style="font-size:12.5px">A password is set, but
            <?= $hasCreds ? 'the setting on the left is off' : '<span class="num">smtp.enabled</span> is still false' ?>,
            so mail is only logged.</div></div>
        </div>
      <?php endif; ?>

      <div style="margin-top:16px">
        <button class="btn sm" data-busy="Sending…"<?= $sending ? '' : ' disabled' ?>>Send a test email to me</button>
      </div>
      <div class="hint" style="margin-top:8px">Goes to <?= e($me['email']) ?>. Whatever happens — delivered,
        or refused with a reason — is written to the email log on Reports.</div>
    </form>

    <div class="stat wait"><div class="v num"><?= n($locked) ?></div><div class="l">Donors currently locked</div></div>
    <div class="stat"><div class="v num"><?= n($pending) ?></div><div class="l">Donations awaiting verification</div></div>
  </div>
</div>

<?php app_close(); page_foot(); ?>
