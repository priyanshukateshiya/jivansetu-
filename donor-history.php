<?php
/* ============================================================================
   Donation history  ·  donor-history.php   (was donor-history.html)

   "Locked until" is computed from donated_on plus the interval setting, never
   stored. Change the policy from 90 days to 120 and every past row re-reads
   correctly instead of leaving stale dates behind — which is the point of
   keeping the rule in the settings table rather than in a column.
   ========================================================================== */

require __DIR__ . '/inc/app.php';
require __DIR__ . '/inc/layout.php';

$me = guard('donor');
$id = (int)$me['id'];
$interval = setting_int('donation_interval_days', 90);

$donations = rows(
    'SELECT d.*, r.patient_name AS req_patient
       FROM donations d
  LEFT JOIN requests r ON r.id = d.request_id
      WHERE d.donor_id = ?
   ORDER BY d.donated_on DESC, d.id DESC', [$id]);

$verified = array_values(array_filter($donations, fn($d) => $d['status'] === 'verified'));
$pending  = count(array_filter($donations, fn($d) => $d['status'] === 'pending'));
$units    = array_sum(array_map(fn($d) => (int)$d['units'], $verified));

/* one unit is transfused to up to three patients — the standard figure behind
   the "lives possibly helped" tile */
$lives = $units * 3;

$badges = [[10, 'Platinum'], [5, 'Gold'], [3, 'Silver'], [1, 'Bronze'], [0, 'New donor']];
$count  = count($verified);
$badge  = 'New donor'; $nextBadge = null; $toNext = 0;
foreach ($badges as $i => [$at, $label]) {
    if ($count >= $at) {
        $badge = $label;
        if ($i > 0) { $nextBadge = $badges[$i - 1][1]; $toNext = $badges[$i - 1][0] - $count; }
        break;
    }
}

$daysLeft = lock_days_left($me['last_donation_date']);

page_head('Donation history — JivanSetu', 'donor-history');
app_open($me, 'donor-history.php', 'Donation history',
         'Every donation on record and what it did to your eligibility');
?>

<div class="grid g4">
  <div class="stat"><div class="v num"><?= n(count($donations)) ?></div><div class="l">Donations recorded</div></div>
  <div class="stat ok"><div class="v num"><?= n($count) ?></div><div class="l">Verified by an admin</div></div>
  <div class="stat wait"><div class="v"><?= e($badge) ?></div>
    <div class="l"><?= $nextBadge ? $toNext . ' more for ' . e($nextBadge) : 'Top badge reached' ?></div></div>
  <div class="stat"><div class="v num"><?= n($lives) ?></div><div class="l">Lives possibly helped</div></div>
</div>

<?php if ($pending > 0): ?>
  <div class="done"><?= $pending ?> donation<?= $pending === 1 ? ' is' : 's are' ?> waiting for an administrator to
    verify. Eligibility is untouched until they do — a claim on its own never starts the lock.</div>
<?php endif; ?>

<div class="card">
  <h3>All donations</h3>
  <?php if (!$donations): ?>
    <p class="sub" style="margin-top:8px">Nothing on record yet. Once an administrator verifies your first
      donation, the <?= $interval ?>-day cycle starts here.</p>
  <?php else: ?>
    <table style="margin-top:12px">
      <thead><tr><th>Date</th><th>Hospital</th><th>Patient</th><th>Units</th><th>Locked until</th><th>Status</th><th>Certificate</th></tr></thead>
      <tbody>
        <?php foreach ($donations as $d): ?>
          <tr>
            <td class="who-name"><?= e(date('j M Y', strtotime($d['donated_on']))) ?></td>
            <td><?= e($d['hospital']) ?></td>
            <td><?= e($d['req_patient'] ?: $d['patient_name']) ?></td>
            <td><?= (int)$d['units'] ?></td>
            <td><?= $d['status'] === 'verified'
                    ? e(date('j M Y', strtotime($d['donated_on'] . ' +' . $interval . ' days')))
                    : '<span class="sub">—</span>' ?></td>
            <td><?= status_tag($d['status']) ?></td>
            <td>
              <?php if ($d['status'] === 'verified'): ?>
                <a class="btn ghost sm" style="text-decoration:none;display:inline-block"
                   href="certificate.php?id=<?= (int)$d['id'] ?>" target="_blank" rel="noopener">Certificate</a>
              <?php else: ?>
                <span class="sub">—</span>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <p class="sub" style="margin-top:14px">Each verified donation starts a fresh <?= $interval ?>-day lock
      automatically. No reminder is needed from you or the administrator — the date does the work.
      A certificate is issued only once a donation has been verified — printing one for an unchecked
      claim would be a way to manufacture proof.</p>
  <?php endif; ?>

  <?php if ($daysLeft > 0): ?>
    <p style="margin:14px 0 0;font-weight:700;color:var(--red);font-size:13.5px">
      Next eligible: <?= e(date('j F Y', strtotime($me['last_donation_date'] . ' +' . $interval . ' days'))) ?>
      · <?= $daysLeft ?> days remaining</p>
  <?php endif; ?>
</div>

<?php app_close(); page_foot(); ?>
