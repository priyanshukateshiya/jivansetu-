<?php
/* ============================================================================
   Admin dashboard  ·  admin-dashboard.php   (was admin-dashboard.html)

   Every figure here is a COUNT or a GROUP BY. Nothing is stored as a running
   total, which is why nothing can go stale or disagree with the tables under
   it — and why deleting a row fixes the number instead of leaving it wrong.
   ========================================================================== */

require __DIR__ . '/inc/app.php';
require __DIR__ . '/inc/layout.php';
require __DIR__ . '/inc/widgets.php';
require __DIR__ . '/inc/admin-actions.php';

$me = guard('admin');
handle_verify_post($me, 'admin-dashboard.php');

$interval = setting_int('donation_interval_days', 90);

$donors = (int)scalar("SELECT COUNT(*) FROM users WHERE role = 'donor'");
$locked = (int)scalar(
    "SELECT COUNT(*) FROM users
      WHERE role = 'donor' AND last_donation_date IS NOT NULL
        AND DATEDIFF(CURDATE(), last_donation_date) < ?", [$interval]);

$fulfilled = (int)scalar("SELECT COUNT(*) FROM requests WHERE status = 'fulfilled'");
$openNow   = (int)scalar("SELECT COUNT(*) FROM requests WHERE status = 'open'");
$closed    = (int)scalar("SELECT COUNT(*) FROM requests WHERE status IN ('expired','closed')");

/* fulfilment is measured over decided requests only — counting requests that
   are still open as failures would report a falling rate every time somebody
   raises one */
$decided = $fulfilled + $closed;
$rate    = $decided > 0 ? (int)round($fulfilled / $decided * 100) : 0;

$pending = pending_donations();
$bars    = group_bars();

$recent = rows(
    "SELECT r.id, r.patient_name, r.blood_group, r.hospital, r.status, r.created_at,
            u.name AS requester_name, a.name AS area_name,
            (SELECT COUNT(*) FROM request_donors rd WHERE rd.request_id = r.id) AS matched,
            (SELECT COUNT(*) FROM request_donors rd WHERE rd.request_id = r.id AND rd.status = 'accepted') AS accepted
       FROM requests r
       JOIN users u ON u.id = r.requester_id
  LEFT JOIN areas a ON a.id = r.area_id
   ORDER BY r.created_at DESC LIMIT 8");

page_head('Admin dashboard — JivanSetu', 'admin');
app_open($me, 'admin-dashboard.php', 'Admin dashboard',
         'System overview · ' . date('j F Y'), 'admin-verify.php', count($pending));
?>

<div class="grid g4">
  <div class="stat"><div class="v num"><?= n($donors) ?></div><div class="l">Registered donors</div></div>
  <div class="stat wait"><div class="v num"><?= n($locked) ?></div><div class="l">Locked (<?= $interval ?>-day)</div></div>
  <div class="stat ok"><div class="v num"><?= n($fulfilled) ?></div><div class="l">Requests fulfilled</div></div>
  <div class="stat"><div class="v num"><?= $rate ?>%</div><div class="l">Fulfilment rate</div></div>
</div>

<div class="grid g2">
  <div class="card">
    <h3>Donors by blood group</h3>
    <div style="margin-top:14px;display:flex;flex-direction:column;gap:10px"><?= bars_html($bars) ?></div>
  </div>

  <form class="card" method="post" action="admin-dashboard.php">
    <?= csrf_field() ?>
    <div style="display:flex;align-items:center;gap:10px">
      <h3 style="flex:1">Pending verifications</h3>
      <span class="tag soft"><?= count($pending) ?> pending</span>
    </div>
    <div style="margin-top:14px"><?= pending_rows($pending, $interval) ?></div>
    <?php if ($pending): ?>
      <p class="sub" style="margin-top:12px">Verifying writes that donor's last donation date, which is what
        removes them from every match for the next <?= $interval ?> days.</p>
    <?php endif; ?>
  </form>
</div>

<div class="card">
  <h3>Recent blood requests</h3>
  <?php if (!$recent): ?>
    <p class="sub" style="margin-top:8px">No request has been raised yet.</p>
  <?php else: ?>
    <table style="margin-top:12px">
      <thead><tr><th>Patient</th><th>Group</th><th>Hospital</th><th>Raised by</th><th>Matched</th><th>Response</th><th>Status</th></tr></thead>
      <tbody>
        <?php foreach ($recent as $r): ?>
          <tr>
            <td class="who-name"><?= e($r['patient_name']) ?></td>
            <td style="color:var(--red);font-weight:700"><?= e(bg_disp($r['blood_group'])) ?></td>
            <td><?= e($r['hospital'] . ($r['area_name'] ? ', ' . $r['area_name'] : '')) ?></td>
            <td><?= e(short_name($r['requester_name'])) ?></td>
            <td><?= (int)$r['matched'] ?></td>
            <td><?= (int)$r['accepted'] ?> accepted</td>
            <td><?= status_tag($r['status']) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <div style="margin-top:14px"><button class="btn ghost sm" data-href="admin-requests.php">All requests</button></div>
  <?php endif; ?>
</div>

<?php app_close(); page_foot(); ?>
