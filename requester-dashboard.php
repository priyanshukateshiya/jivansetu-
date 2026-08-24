<?php
/* ============================================================================
   Requester dashboard  ·  requester-dashboard.php   (was requester-dashboard.html)

   Four tiles, the open request, its frozen funnel and the history table — all
   for the account that is signed in, and nobody else's.

   The funnel is drawn from the f_* columns on the request row, which the engine
   wrote at the moment it ran. That is why the same five figures can be redrawn
   days later without re-running anything, and why they never quietly change
   under the request they describe.
   ========================================================================== */

require __DIR__ . '/inc/app.php';
require __DIR__ . '/inc/layout.php';
require __DIR__ . '/inc/widgets.php';

$me = guard('requester');
$id = (int)$me['id'];

/* ------------------------------------------------------------------ actions
   Both live in api/ too, and both are re-checked there. Nothing about a
   request is decided by which button the browser chose to show. */
if (is_post()) {
    $requestId = field_int('id');
    $req = $requestId ? row('SELECT * FROM requests WHERE id = ?', [$requestId]) : null;
    if (!$req || (int)$req['requester_id'] !== $id) fail('That request belongs to another account.', 403);
    if ($req['status'] !== 'open') fail('That request is already closed.', 409);

    if (action() === 'expand') {
        require __DIR__ . '/api/_matcher.php';

        $steps   = array_map('intval', explode(',', setting('radius_steps', '25,50,100')));
        $current = (int)$req['radius_km'];
        $next    = null;
        foreach ($steps as $s) { if ($s > $current) { $next = $s; break; } }
        if ($next === null) fail('Already searching the widest radius of ' . max($steps) . ' km.', 409);

        run('UPDATE requests SET radius_km = ? WHERE id = ?', [$next, $requestId]);
        $funnel = matcher_run_for_request($requestId);
        log_activity($id, 'request_expand', '#' . $requestId, $current . ' km -> ' . $next . ' km');

        flash($funnel['alerted'] > 0
            ? 'Radius widened to ' . $next . ' km. ' . $funnel['alerted'] . ' more eligible donors alerted.'
            : 'Radius widened to ' . $next . ' km, but no new eligible donor was found.');
        redirect('requester-dashboard.php');
    }

    if (action() === 'fulfil' || action() === 'close') {
        $status = action() === 'fulfil' ? 'fulfilled' : 'closed';
        run('UPDATE requests SET status = ?, closed_at = NOW() WHERE id = ?', [$status, $requestId]);

        /* everyone still holding the alert open is told, so nobody turns up at
           a hospital for a patient who has already been helped */
        $waiting = rows("SELECT donor_id FROM request_donors
                          WHERE request_id = ? AND status IN ('sent','viewed')", [$requestId]);
        $label = bg_disp($req['blood_group']) . ' at ' . $req['hospital'];
        $ins = db()->prepare(
            'INSERT INTO notifications (user_id, request_id, kind, tag, title, message, who_line)
             VALUES (?,?,?,?,?,?,?)');
        foreach ($waiting as $w) {
            $ins->execute([(int)$w['donor_id'], $requestId, 'request_closed', 'Info',
                'Request closed — ' . $label,
                $status === 'fulfilled'
                    ? 'The patient has been helped. No action is needed from you.'
                    : 'The request was closed by the requester.',
                'JivanSetu']);
        }

        log_activity($id, 'request_' . $status, '#' . $requestId, $label);
        flash('Request marked as ' . $status . '. ' . count($waiting) . ' remaining donors have been informed.');
        redirect('requester-dashboard.php');
    }

    fail('Unknown action.', 400);
}

/* --------------------------------------------------------------------- read */
$all = rows(
    "SELECT r.*, a.name AS area_name,
            (SELECT COUNT(*) FROM request_donors rd WHERE rd.request_id = r.id) AS notified,
            (SELECT COUNT(*) FROM request_donors rd WHERE rd.request_id = r.id AND rd.status = 'accepted') AS accepted
       FROM requests r
  LEFT JOIN areas a ON a.id = r.area_id
      WHERE r.requester_id = ?
   ORDER BY r.created_at DESC", [$id]);

$open = null;
foreach ($all as $r) { if ($r['status'] === 'open') { $open = $r; break; } }

$activeCount    = count(array_filter($all, fn($r) => $r['status'] === 'open'));
$fulfilledCount = count(array_filter($all, fn($r) => $r['status'] === 'fulfilled'));
$interval       = setting_int('donation_interval_days', 90);
$maxRadius      = max(array_map('intval', explode(',', setting('radius_steps', '25,50,100'))));

page_head('Requester dashboard — JivanSetu', 'req-dash');
app_open($me, 'requester-dashboard.php', 'Dashboard', 'Overview of your blood requests');
?>

<div class="grid g4">
  <div class="stat"><div class="v num"><?= n($activeCount) ?></div><div class="l">Active requests</div></div>
  <div class="stat"><div class="v num"><?= n($open ? (int)$open['notified'] : 0) ?></div><div class="l">Donors notified</div></div>
  <div class="stat ok"><div class="v num"><?= n($open ? (int)$open['accepted'] : 0) ?></div><div class="l">Accepted</div></div>
  <div class="stat mute"><div class="v num"><?= n($fulfilledCount) ?></div><div class="l">Fulfilled</div></div>
</div>

<?php if ($open): ?>
  <div class="split">
    <form class="card" method="post" action="requester-dashboard.php">
      <?= csrf_field() ?>
      <input type="hidden" name="id" value="<?= (int)$open['id'] ?>">
      <div style="display:flex;align-items:center;gap:12px">
        <h3 style="flex:1">Active request</h3><?= urgency_tag($open['urgency']) ?>
      </div>
      <div class="grid g4" style="margin-top:18px;gap:20px">
        <div><div class="sub">Patient</div><div class="who-name"><?= e($open['patient_name']) ?><?= $open['patient_age'] ? ' · ' . (int)$open['patient_age'] : '' ?></div></div>
        <div><div class="sub">Blood group</div><div class="who-name" style="color:var(--red)"><?= e(bg_disp($open['blood_group'])) ?></div></div>
        <div><div class="sub">Needed by</div><div class="who-name"><?= e(date_or($open['needed_by'], 'j M, g:i A', '—')) ?></div></div>
        <div><div class="sub">Time left</div><div class="who-name" style="color:var(--red)"><?= e(time_left($open['needed_by'])) ?></div></div>
        <div><div class="sub">Hospital</div><div class="who-name"><?= e($open['hospital'] . ($open['area_name'] ? ', ' . $open['area_name'] : '')) ?></div></div>
        <div><div class="sub">Units</div><div class="who-name"><?= (int)$open['units'] ?> unit<?= (int)$open['units'] === 1 ? '' : 's' ?></div></div>
        <div><div class="sub">Radius</div><div class="who-name"><?= (int)$open['radius_km'] ?> km</div></div>
        <div><div class="sub">Raised</div><div class="who-name"><?= e(time_ago($open['created_at'])) ?></div></div>
      </div>
      <div style="display:flex;gap:10px;margin-top:20px;flex-wrap:wrap">
        <button type="button" class="btn sm" data-href="track-request.php?id=<?= (int)$open['id'] ?>">Track request</button>
        <?php if ((int)$open['radius_km'] < $maxRadius): ?>
          <button class="btn ghost sm" name="do" value="expand" data-busy="Re-running the engine…">Expand radius</button>
        <?php else: ?>
          <button class="btn ghost sm" disabled>Widest radius reached</button>
        <?php endif; ?>
        <button class="btn quiet sm" name="do" value="fulfil"
                data-confirm="Mark this request as fulfilled? Every donor still waiting will be told.">Mark fulfilled</button>
      </div>
    </form>

    <div class="card">
      <h3>Match funnel</h3>
      <p class="sub" style="margin-bottom:14px">How the four checks narrowed the pool, frozen at the moment the engine ran</p>
      <?= funnel_html([
            'total'      => (int)$open['f_total'],
            'compatible' => (int)$open['f_compatible'],
            'near'       => (int)$open['f_near'],
            'eligible'   => (int)$open['f_eligible'],
            'available'  => (int)$open['f_available'],
            'alerted'    => (int)$open['f_alerted'],
          ], bg_disp($open['blood_group']), (int)$open['radius_km'], $interval) ?>
    </div>
  </div>
<?php else: ?>
  <div class="card">
    <h3>No open request</h3>
    <p class="sub" style="margin-top:6px">You may hold up to <?= setting_int('max_open_requests', 3) ?> open
      requests at a time. The limit is what keeps the same donors from being flooded with duplicate appeals.</p>
    <div style="margin-top:16px"><button class="btn" data-href="raise-request.php">Raise a request</button></div>
  </div>
<?php endif; ?>

<div class="card">
  <h3>Recent requests</h3>
  <?php if (!$all): ?>
    <p class="sub" style="margin-top:8px">Nothing yet. Your first request will appear here.</p>
  <?php else: ?>
    <table style="margin-top:12px">
      <thead><tr><th>Patient</th><th>Group</th><th>Hospital</th><th>Donors</th><th>Status</th><th>Date</th></tr></thead>
      <tbody>
        <?php foreach ($all as $r): ?>
          <tr>
            <td class="who-name"><?= e($r['patient_name']) ?></td>
            <td style="color:var(--red);font-weight:700"><?= e(bg_disp($r['blood_group'])) ?></td>
            <td><?= e($r['hospital'] . ($r['area_name'] ? ', ' . $r['area_name'] : '')) ?></td>
            <td><?= (int)$r['notified'] ?> notified<?= (int)$r['accepted'] ? ' · ' . (int)$r['accepted'] . ' accepted' : '' ?></td>
            <td><?= status_tag($r['status']) ?></td>
            <td><?= e(date('j M', strtotime($r['created_at']))) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>

<?php app_close(); page_foot(); ?>
