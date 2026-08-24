<?php
/* ============================================================================
   Donor dashboard  ·  donor-dashboard.php   (was donor-dashboard.html)

   The 90-day lock is not a column and not a flag. It is derived, on every page
   load, from users.last_donation_date and the settings row
   donation_interval_days. That is the whole reason a donor reactivates on
   their own: there is no state to forget to clear, and no cron job to fail.

   The availability switch is a separate thing entirely — one is a choice, the
   other is a medical rule. Conflating them would let a donor un-pause
   themselves out of a rest period, so they are two columns and two actions.
   ========================================================================== */

require __DIR__ . '/inc/app.php';
require __DIR__ . '/inc/layout.php';

$me = guard('donor');
$id = (int)$me['id'];
$interval = setting_int('donation_interval_days', 90);

if (is_post()) {
    switch (action()) {

    case 'avail':
        $on = field('value') === '1' ? 1 : 0;
        run('UPDATE users SET is_available = ? WHERE id = ?', [$on, $id]);
        log_activity($id, 'donor_settings', '', 'available=' . $on);
        flash($on ? 'You are back on the matching list.'
                  : 'Paused. You will not be matched until you turn this back on.');
        redirect('donor-dashboard.php');

    case 'mail':
        $on = field('value') === '1' ? 1 : 0;
        run('UPDATE users SET email_alerts = ? WHERE id = ?', [$on, $id]);
        log_activity($id, 'donor_settings', '', 'email_alerts=' . $on);
        flash($on ? 'Email alerts on.' : 'Email alerts off. In-app alerts keep working.');
        redirect('donor-dashboard.php');

    /* The demo affordance behind "Simulate 90 days passing". It back-dates the
       last donation so the rest period has elapsed — the honest way to show
       automatic reactivation without waiting three months. It moves one date;
       it does not bypass the check. */
    case 'simulate_unlock':
        if ($me['last_donation_date'] === null) {
            flash('You have no donation on record, so you are already eligible.');
            redirect('donor-dashboard.php');
        }
        run('UPDATE users SET last_donation_date = ? WHERE id = ?',
            [date('Y-m-d', strtotime('-' . ($interval + 1) . ' days')), $id]);
        run('INSERT INTO notifications (user_id, kind, tag, title, message, who_line)
             VALUES (?,?,?,?,?,?)',
            [$id, 'eligible_again', 'Info', 'You are eligible to donate again',
             'The ' . $interval . '-day rest period is complete.', 'JivanSetu']);
        log_activity($id, 'simulate_unlock');
        flash($interval . ' days complete. Your profile reactivated automatically — no admin action needed.');
        redirect('donor-dashboard.php');

    default:
        fail('Unknown action.', 400);
    }
}

/* --------------------------------------------------------------------- read */
$daysLeft = lock_days_left($me['last_donation_date']);
$eligible = $daysLeft === 0;
$unlockOn = $me['last_donation_date']
    ? date('j F Y', strtotime($me['last_donation_date'] . ' +' . $interval . ' days'))
    : null;
$daysDone = $me['last_donation_date']
    ? min($interval, max(0, (int)floor((strtotime('today') - strtotime($me['last_donation_date'])) / 86400)))
    : $interval;

$donations = rows(
    'SELECT d.*, r.patient_name AS req_patient
       FROM donations d
  LEFT JOIN requests r ON r.id = d.request_id
      WHERE d.donor_id = ?
   ORDER BY d.donated_on DESC, d.id DESC LIMIT 6', [$id]);

$verified = (int)scalar("SELECT COUNT(*) FROM donations WHERE donor_id = ? AND status = 'verified'", [$id]);

/* the badge ladder is data, so the thresholds move without touching the page */
$badges = [[10, 'Platinum'], [5, 'Gold'], [3, 'Silver'], [1, 'Bronze'], [0, 'New donor']];
$badge = 'New donor'; $nextBadge = null; $toNext = 0;
foreach ($badges as $i => [$at, $label]) {
    if ($verified >= $at) {
        $badge = $label;
        if ($i > 0) { $nextBadge = $badges[$i - 1][1]; $toNext = $badges[$i - 1][0] - $verified; }
        break;
    }
}

$openAlerts = donor_alert_count($id);

page_head('Donor dashboard — JivanSetu', 'donor-dash');
app_open($me, 'donor-dashboard.php', 'Donor dashboard', 'Your eligibility and availability at a glance');
?>

<?php if ($eligible): ?>
  <div class="banner free">
    <div class="ic">✓</div>
    <div style="flex:1">
      <h3>You are eligible to donate</h3>
      <div class="m"><?= $me['last_donation_date']
          ? 'Last donation ' . e(date('j F Y', strtotime($me['last_donation_date']))) . ' · rest period complete'
          : 'No donation on record yet' ?></div>
      <div class="m" style="opacity:.75">Requests within <?= setting_int('search_radius_km', 25) ?> km that match
        your group will reach you<?= (int)$me['is_available'] ? '' : ' once you switch availability back on' ?>.</div>
    </div>
    <?php if ($openAlerts > 0): ?>
      <div><button class="btn sm" data-href="donor-notifications.php"><?= $openAlerts ?> waiting for you</button></div>
    <?php endif; ?>
  </div>
<?php else: ?>
  <div class="banner locked">
    <div class="ic">🔒</div>
    <div style="flex:1">
      <h3>You cannot donate yet</h3>
      <div class="m">Locked until <?= e($unlockOn) ?> · <?= $daysLeft ?> day<?= $daysLeft === 1 ? '' : 's' ?> remaining</div>
      <div class="m" style="opacity:.75">No blood request will reach you during this period.</div>
    </div>
    <div>
      <div class="bar"><i style="width:<?= round($daysDone / max(1, $interval) * 100) ?>%"></i></div>
      <div class="m" style="margin-top:8px"><?= $daysDone ?> of <?= $interval ?> days completed</div>
    </div>
  </div>
<?php endif; ?>

<div class="split">
  <div class="card">
    <h3>Availability</h3>
    <p class="sub">This is separate from the automatic <?= $interval ?>-day lock. One is your choice; the other is a medical rule.</p>
    <form method="post" action="donor-dashboard.php" style="display:flex;align-items:center;gap:14px;margin-top:18px">
      <?= csrf_field() ?>
      <input type="hidden" name="do" value="avail">
      <input type="hidden" name="value" value="<?= (int)$me['is_available'] ? '0' : '1' ?>">
      <button class="toggle" aria-pressed="<?= (int)$me['is_available'] ? 'true' : 'false' ?>"
              aria-label="Availability" data-nolock><span class="k"></span></button>
      <div>
        <div class="who-name"><?= (int)$me['is_available'] ? 'Available for requests' : 'Paused — not being matched' ?></div>
        <div class="sub">Turn this off while travelling, unwell or during exams.</div>
      </div>
    </form>

    <?php if (!$eligible): ?>
      <form method="post" action="donor-dashboard.php" style="margin-top:20px">
        <?= csrf_field() ?>
        <button class="btn quiet sm" name="do" value="simulate_unlock"
                data-confirm="Back-date your last donation so the rest period has elapsed? This is a demo shortcut.">
          Simulate <?= $interval ?> days passing</button>
      </form>
    <?php endif; ?>
  </div>

  <div class="grid" style="gap:16px">
    <div class="stat"><div class="v num"><?= n($verified) ?></div><div class="l">Verified donations</div></div>
    <div class="stat wait"><div class="v"><?= e($badge) ?></div>
      <div class="l">Donor badge<?= $nextBadge ? ' · ' . $toNext . ' more for ' . e($nextBadge) : '' ?></div></div>
  </div>
</div>

<div class="card">
  <h3>How you get alerted</h3>
  <p class="sub">In-app alerts always reach you. Email is an extra layer you control.</p>
  <div style="margin-top:10px">
    <div class="pref">
      <div class="t"><div class="who-name" style="font-size:14px">In-app notification</div>
        <div class="sub">Stays in your inbox until you open it, even if you were offline.</div></div>
      <span class="lockon">Always on</span>
    </div>
    <div class="pref">
      <div class="t"><div class="who-name" style="font-size:14px">Email alert</div>
        <div class="sub"><?= (int)$me['email_alerts']
            ? 'Sent to ' . e($me['email']) . ' the moment a request matches you.'
            : 'Off. Requests still reach you in the app.' ?></div></div>
      <form method="post" action="donor-dashboard.php">
        <?= csrf_field() ?>
        <input type="hidden" name="do" value="mail">
        <input type="hidden" name="value" value="<?= (int)$me['email_alerts'] ? '0' : '1' ?>">
        <button class="toggle" aria-pressed="<?= (int)$me['email_alerts'] ? 'true' : 'false' ?>"
                aria-label="Email alerts" data-nolock><span class="k"></span></button>
      </form>
    </div>
    <div class="pref">
      <div class="t"><div class="who-name" style="font-size:14px">SMS alert</div>
        <div class="sub">Planned for a later version — needs a paid gateway.</div></div>
      <span class="tag mute">Not in this version</span>
    </div>
  </div>
  <div style="display:flex;gap:10px;margin-top:16px;flex-wrap:wrap">
    <button class="btn ghost sm" data-mailview="donor">See the email a donor gets</button>
    <button class="btn quiet sm" data-mailview="requester">See the email a requester gets</button>
  </div>
</div>

<div class="card">
  <h3>Donation history</h3>
  <?php if (!$donations): ?>
    <p class="sub" style="margin-top:8px">No donation on record yet. Your first verified one starts the
      <?= $interval ?>-day cycle.</p>
  <?php else: ?>
    <table style="margin-top:12px">
      <thead><tr><th>Date</th><th>Hospital</th><th>Patient</th><th>Units</th><th>Status</th></tr></thead>
      <tbody>
        <?php foreach ($donations as $d): ?>
          <tr>
            <td class="who-name"><?= e(date('j M Y', strtotime($d['donated_on']))) ?></td>
            <td><?= e($d['hospital']) ?></td>
            <td><?= e($d['req_patient'] ?: $d['patient_name']) ?></td>
            <td><?= (int)$d['units'] ?></td>
            <td><?= status_tag($d['status']) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <div style="margin-top:14px"><button class="btn ghost sm" data-href="donor-history.php">All donations</button></div>
  <?php endif; ?>
  <?php if (!$eligible): ?>
    <p style="margin:16px 0 0;font-weight:700;color:var(--red);font-size:13.5px">Next eligible: <?= e($unlockOn) ?></p>
  <?php endif; ?>
</div>

<?php app_close(); page_foot(); ?>
