<?php
/* ============================================================================
   Reports  ·  admin-reports.php   (was admin-reports.html)

   Two figures here are worth reading closely.

   · "Alerts to ineligible donors" is not a hard-coded zero. It re-derives, from
     the donations table, whether each alerted donor was inside a rest period on
     the day they were alerted. If the engine ever regressed, this number would
     stop being zero. It is a standing check on the system, not a boast.

   · "City-wise shortage" compares demand against the pool that could actually
     supply it — through the compatibility chart, not by exact group. A district
     can be short of O− while looking healthy on "O− donors", because O− is also
     what everyone else falls back on.
   ========================================================================== */

require __DIR__ . '/inc/app.php';
require __DIR__ . '/inc/layout.php';
require __DIR__ . '/inc/widgets.php';
require __DIR__ . '/inc/admin-actions.php';

$me = guard('admin');
$interval = setting_int('donation_interval_days', 90);

$fulfilled = (int)scalar("SELECT COUNT(*) FROM requests WHERE status = 'fulfilled'");
$decided   = (int)scalar("SELECT COUNT(*) FROM requests WHERE status IN ('fulfilled','expired','closed')");

$avgFirst = scalar(
    "SELECT AVG(t.m) FROM (
        SELECT MIN(TIMESTAMPDIFF(MINUTE, rd.sent_at, rd.responded_at)) AS m
          FROM request_donors rd WHERE rd.responded_at IS NOT NULL
      GROUP BY rd.request_id) t");

$avgDonors = scalar(
    "SELECT AVG(t.n) FROM (SELECT COUNT(*) AS n FROM request_donors GROUP BY request_id) t");

$alertsToIneligible = (int)scalar(
    "SELECT COUNT(DISTINCT rd.id)
       FROM request_donors rd
       JOIN donations dn ON dn.donor_id = rd.donor_id
                        AND dn.status = 'verified'
                        AND dn.donated_on <= DATE(rd.sent_at)
                        AND DATEDIFF(DATE(rd.sent_at), dn.donated_on) < ?", [$interval]);

$alerted   = (int)scalar('SELECT COUNT(*) FROM request_donors');
$responded = (int)scalar('SELECT COUNT(*) FROM request_donors WHERE responded_at IS NOT NULL');

$bars = group_bars();

/* demand per (district, group) against the pool that could actually serve it */
$demand = rows(
    "SELECT r.district_id, d.name AS district, r.blood_group, COUNT(*) AS requests
       FROM requests r
       JOIN districts d ON d.id = r.district_id
   GROUP BY r.district_id, d.name, r.blood_group
   ORDER BY requests DESC
      LIMIT 12");

$shortage = [];
foreach ($demand as $row) {
    $pool = (int)scalar(
        "SELECT COUNT(*)
           FROM users u
           JOIN blood_compatibility bc ON bc.donor_group = u.blood_group
          WHERE u.role = 'donor' AND u.status = 'active' AND u.is_available = 1
            AND u.district_id = ?
            AND bc.recipient_group = ?
            AND (u.last_donation_date IS NULL OR DATEDIFF(CURDATE(), u.last_donation_date) >= ?)",
        [(int)$row['district_id'], $row['blood_group'], $interval]);

    $shortage[] = [
        'city'     => $row['district'],
        'group'    => bg_disp($row['blood_group']),
        'requests' => (int)$row['requests'],
        'eligible' => $pool,
        /* under two eligible donors per request is thin, not healthy */
        'short'    => $pool < (int)$row['requests'] * 2,
    ];
}

$audit = rows(
    "SELECT rd.*, u.name AS donor_name, r.blood_group, r.hospital
       FROM request_donors rd
       JOIN users u ON u.id = rd.donor_id
       JOIN requests r ON r.id = rd.request_id
   ORDER BY rd.sent_at DESC, rd.id DESC
      LIMIT 25");

$trend = rows(
    "SELECT DATE_FORMAT(created_at, '%Y-%m') AS ym,
            COUNT(*) AS raised,
            SUM(status = 'fulfilled') AS fulfilled
       FROM requests
      WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL 6 MONTH)
   GROUP BY ym ORDER BY ym");

$emails = (int)scalar('SELECT COUNT(*) FROM email_log');

/* The mail log. Without this on screen, a send that failed — a wrong App
   Password, a blocked port — is invisible: the alert still reaches the donor
   in-app, so nothing looks broken while no email is arriving at all. */
$mails = rows(
    'SELECT e.*, u.name AS who FROM email_log e
  LEFT JOIN users u ON u.id = e.user_id
   ORDER BY e.id DESC LIMIT 15');

$mailCounts = rows('SELECT status, COUNT(*) n FROM email_log GROUP BY status');
$byStatus = [];
foreach ($mailCounts as $mc) $byStatus[$mc['status']] = (int)$mc['n'];

page_head('Admin · Reports — JivanSetu', 'admin-reports');
app_open($me, 'admin-reports.php', 'Reports', 'How the system has performed');
?>

<div class="grid g4">
  <div class="stat"><div class="v num"><?= $decided > 0 ? (int)round($fulfilled / $decided * 100) : 0 ?>%</div>
    <div class="l">Fulfilment rate</div></div>
  <div class="stat"><div class="v num"><?= $avgFirst === null ? '—' : (int)round((float)$avgFirst) . ' min' ?></div>
    <div class="l">Avg. first response</div></div>
  <div class="stat"><div class="v num"><?= $avgDonors === null ? 0 : (int)round((float)$avgDonors) ?></div>
    <div class="l">Avg. donors per request</div></div>
  <div class="stat <?= $alertsToIneligible === 0 ? 'ok' : '' ?>"><div class="v num"><?= n($alertsToIneligible) ?></div>
    <div class="l">Alerts to ineligible donors</div></div>
</div>

<div class="card" style="background:var(--soft);border-color:#E7CFCE">
  <h3 style="font-size:15px">How that last number is produced</h3>
  <p class="sub" style="margin-top:6px">It is not a constant. The query joins every alert against the donations
    table and asks whether that donor was inside their <?= $interval ?>-day rest period on the day the alert was
    sent. A regression in the matching engine would make it climb — which is exactly what it is here for.</p>
</div>

<div class="grid g2">
  <div class="card">
    <h3>Donors by blood group</h3>
    <div style="margin-top:14px;display:flex;flex-direction:column;gap:10px"><?= bars_html($bars) ?></div>
  </div>

  <div class="card">
    <h3>City-wise shortage</h3>
    <p class="sub">Demand against the pool that could actually supply it, through the compatibility chart.</p>
    <?php if (!$shortage): ?>
      <p class="sub" style="margin-top:10px">No request has been raised yet.</p>
    <?php else: ?>
      <table style="margin-top:10px">
        <thead><tr><th>District</th><th>Group</th><th>Requests</th><th>Eligible pool</th><th>Gap</th></tr></thead>
        <tbody>
          <?php foreach ($shortage as $s): ?>
            <tr>
              <td class="who-name"><?= e($s['city']) ?></td>
              <td style="color:var(--red);font-weight:700"><?= e($s['group']) ?></td>
              <td><?= n($s['requests']) ?></td>
              <td><?= n($s['eligible']) ?></td>
              <td><?= $s['short'] ? '<span class="tag red">Short</span>' : '<span class="tag ok">Healthy</span>' ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </div>
</div>

<?php if ($trend): ?>
  <div class="card">
    <h3>Requests over the last six months</h3>
    <table style="margin-top:12px">
      <thead><tr><th>Month</th><th>Raised</th><th>Fulfilled</th><th>Rate</th></tr></thead>
      <tbody>
        <?php foreach ($trend as $t):
            $raised = (int)$t['raised']; $done = (int)$t['fulfilled'];
        ?>
          <tr>
            <td class="who-name"><?= e(date('M Y', strtotime($t['ym'] . '-01'))) ?></td>
            <td><?= n($raised) ?></td>
            <td><?= n($done) ?></td>
            <td><?= $raised > 0 ? (int)round($done / $raised * 100) . '%' : '—' ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>

<div class="card">
  <h3>Email log</h3>
  <p class="sub">Every mail the system decided to send.
    <?= n($byStatus['sent'] ?? 0) ?> sent ·
    <?= n($byStatus['queued'] ?? 0) ?> queued ·
    <?= n($byStatus['failed'] ?? 0) ?> failed.
    Sending needs <span class="num">smtp.enabled</span> in api/config.php <em>and</em> the
    email switch below set to on.</p>

  <?php if (($byStatus['failed'] ?? 0) > 0): ?>
    <div class="banner locked" style="margin-top:12px;padding:14px 18px">
      <div class="ic" style="width:40px;height:40px;flex:0 0 40px;font-size:18px">!</div>
      <div style="flex:1"><div class="m">Some mail could not be sent. The reason is in the
        Detail column — a wrong App Password and a blocked port both show up here.</div></div>
    </div>
  <?php endif; ?>

  <?php if (!$mails): ?>
    <p class="sub" style="margin-top:8px">Nothing sent yet.</p>
  <?php else: ?>
    <table style="margin-top:12px">
      <thead><tr><th>To</th><th>Subject</th><th>Status</th><th>Detail</th><th>When</th></tr></thead>
      <tbody>
        <?php foreach ($mails as $m): ?>
          <tr>
            <td class="who-name"><?= e($m['to_email']) ?>
              <?php if ($m['who']): ?><div class="sub"><?= e($m['who']) ?></div><?php endif; ?>
              <?php if (str_ends_with(strtolower($m['to_email']), '@example.com')): ?>
                <?php /* example.com is reserved by RFC 2606 precisely so it can never
                         receive mail. Saying so here stops the obvious wrong conclusion
                         when a perfectly working server delivers nothing. */ ?>
                <div class="sub" style="color:var(--amber)">Demo address — cannot receive mail</div>
              <?php endif; ?></td>
            <td><?= e($m['subject']) ?></td>
            <td><?= $m['status'] === 'sent'   ? '<span class="tag ok">Sent</span>'
                  : ($m['status'] === 'failed' ? '<span class="tag red">Failed</span>'
                  : '<span class="tag mute">' . e(ucfirst($m['status'])) . '</span>') ?></td>
            <td class="sub"><?= $m['error'] ? e($m['error']) : '—' ?></td>
            <td style="color:var(--mut);white-space:nowrap"><?= e(time_ago($m['created_at'])) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>

<div class="card">
  <h3>Notification audit trail</h3>
  <p class="sub">Every alert, with the time it was sent, opened and answered.
    <?= n($alerted) ?> alerts recorded · <?= n($responded) ?> answered · <?= n($emails) ?> mails logged.</p>
  <?php if (!$audit): ?>
    <p class="sub" style="margin-top:8px">No alert has been sent yet.</p>
  <?php else: ?>
    <table style="margin-top:12px">
      <thead><tr><th>Donor</th><th>Request</th><th>Distance</th><th>Sent</th><th>Viewed</th><th>Answered</th><th>Response</th></tr></thead>
      <tbody>
        <?php foreach ($audit as $a): ?>
          <tr>
            <td class="who-name"><?= e($a['donor_name']) ?></td>
            <td><?= e(bg_disp($a['blood_group'])) ?> · <?= e($a['hospital']) ?></td>
            <td class="num"><?= e(number_format((float)$a['distance_km'], 1)) ?> km</td>
            <td><?= e(date('j M, g:i A', strtotime($a['sent_at']))) ?></td>
            <td><?= $a['viewed_at']    ? e(date('g:i A', strtotime($a['viewed_at'])))    : '<span class="sub">—</span>' ?></td>
            <td><?= $a['responded_at'] ? e(date('g:i A', strtotime($a['responded_at']))) : '<span class="sub">—</span>' ?></td>
            <td><?= status_tag($a['status']) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>

<?php app_close(); page_foot(); ?>
