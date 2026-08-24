<?php
/* ============================================================================
   Requests  ·  admin-requests.php   (was admin-requests.html)

   Every request on the system, with its match and response counts.

   Closing one is not just a status change: every donor still holding the alert
   open is told, so nobody turns up at a hospital for a patient who has already
   been helped. That is the same code path the requester's own "Mark fulfilled"
   uses — one way to close a request, one place that tells the waiting donors.
   ========================================================================== */

require __DIR__ . '/inc/app.php';
require __DIR__ . '/inc/layout.php';

$me = guard('admin');

$status = field('status', 'all');
$q      = field('q');
$query  = http_build_query(array_filter(['status' => $status !== 'all' ? $status : null, 'q' => $q ?: null]));
$backTo = 'admin-requests.php' . ($query ? '?' . $query : '');

/* ------------------------------------------------------------------ actions */
if (is_post()) {
    if (!preg_match('/^(close|expire):(\d+)$/', action(), $m)) fail('Unknown action.', 400);
    [$all, $what, $requestId] = $m;
    $requestId = (int)$requestId;

    $req = row('SELECT * FROM requests WHERE id = ?', [$requestId]);
    if (!$req) fail('That request does not exist.', 404);
    if ($req['status'] !== 'open') fail('That request is already closed.', 409);

    $newStatus = $what === 'expire' ? 'expired' : 'closed';
    run('UPDATE requests SET status = ?, closed_at = NOW() WHERE id = ?', [$newStatus, $requestId]);

    $waiting = rows("SELECT donor_id FROM request_donors
                      WHERE request_id = ? AND status IN ('sent','viewed')", [$requestId]);
    $label = bg_disp($req['blood_group']) . ' at ' . $req['hospital'];

    $ins = db()->prepare(
        'INSERT INTO notifications (user_id, request_id, kind, tag, title, message, who_line)
         VALUES (?,?,?,?,?,?,?)');
    foreach ($waiting as $w) {
        $ins->execute([(int)$w['donor_id'], $requestId, 'request_closed', 'Info',
                       'Request closed — ' . $label,
                       'The request was closed by an administrator.', 'JivanSetu']);
    }
    /* and the requester, because it was not their decision */
    $ins->execute([(int)$req['requester_id'], $requestId, 'request_closed', 'Info',
                   'Your request for ' . $label . ' was closed',
                   'Closed by an administrator.', 'Administrator']);

    log_activity((int)$me['id'], 'request_' . $newStatus, '#' . $requestId, $label);
    flash('Request closed. ' . count($waiting) . ' waiting donors have been informed.');
    redirect($backTo);
}

/* -------------------------------------------------------------------- list */
$where = ['1=1']; $args = [];
if (in_array($status, ['open', 'fulfilled', 'closed', 'expired'], true)) {
    $where[] = 'r.status = ?'; $args[] = $status;
}
if ($q !== '') {
    $where[] = '(r.patient_name LIKE ? OR r.hospital LIKE ? OR u.name LIKE ?)';
    array_push($args, "%$q%", "%$q%", "%$q%");
}
$sql = implode(' AND ', $where);

$list = rows(
    "SELECT r.*, u.name AS requester_name, a.name AS area_name,
            (SELECT COUNT(*) FROM request_donors rd WHERE rd.request_id = r.id) AS matched,
            (SELECT COUNT(*) FROM request_donors rd WHERE rd.request_id = r.id AND rd.status = 'accepted') AS accepted,
            (SELECT MIN(TIMESTAMPDIFF(MINUTE, rd.sent_at, rd.responded_at))
               FROM request_donors rd
              WHERE rd.request_id = r.id AND rd.responded_at IS NOT NULL) AS first_response_min
       FROM requests r
       JOIN users u ON u.id = r.requester_id
  LEFT JOIN areas a ON a.id = r.area_id
      WHERE $sql
   ORDER BY r.created_at DESC
      LIMIT 200", $args);

$avgFirst = scalar(
    "SELECT AVG(t.m) FROM (
        SELECT MIN(TIMESTAMPDIFF(MINUTE, rd.sent_at, rd.responded_at)) AS m
          FROM request_donors rd WHERE rd.responded_at IS NOT NULL
      GROUP BY rd.request_id) t");

$tiles = [
    'active'    => (int)scalar("SELECT COUNT(*) FROM requests WHERE status = 'open'"),
    'fulfilled' => (int)scalar("SELECT COUNT(*) FROM requests WHERE status = 'fulfilled'"),
    'expired'   => (int)scalar("SELECT COUNT(*) FROM requests WHERE status IN ('expired','closed')"),
];

$filters = ['all' => 'All', 'open' => 'Active', 'fulfilled' => 'Fulfilled',
            'closed' => 'Closed', 'expired' => 'Expired'];

page_head('Admin · Requests — JivanSetu', 'admin-requests');
app_open($me, 'admin-requests.php', 'Requests', 'Every blood request raised on the system');
?>

<div class="grid g4">
  <div class="stat"><div class="v num"><?= n($tiles['active']) ?></div><div class="l">Active now</div></div>
  <div class="stat ok"><div class="v num"><?= n($tiles['fulfilled']) ?></div><div class="l">Fulfilled</div></div>
  <div class="stat mute"><div class="v num"><?= n($tiles['expired']) ?></div><div class="l">Closed or expired</div></div>
  <div class="stat wait"><div class="v num"><?= $avgFirst === null ? '—' : (int)round((float)$avgFirst) . ' min' ?></div>
    <div class="l">Avg. first response</div></div>
</div>

<form class="card" method="get" action="admin-requests.php">
  <div class="row r2" style="align-items:end">
    <div><label class="f" for="fs">Status</label>
      <select id="fs" name="status" data-autosubmit>
        <?php foreach ($filters as $key => $label): ?>
          <option value="<?= e($key) ?>"<?= $status === $key ? ' selected' : '' ?>><?= e($label) ?></option>
        <?php endforeach; ?>
      </select></div>
    <div><label class="f" for="fq">Search patient, hospital or requester</label>
      <div style="display:flex;gap:10px">
        <input id="fq" name="q" value="<?= e($q) ?>" style="flex:1">
        <button class="btn sm" data-nolock>Search</button>
      </div></div>
  </div>
</form>

<div class="card">
  <h3>All requests</h3>
  <?php if (!$list): ?>
    <p class="sub" style="margin-top:8px">No request matches those filters.</p>
  <?php else: ?>
    <form method="post" action="<?= e($backTo) ?>">
      <?= csrf_field() ?>
      <table style="margin-top:12px">
        <thead><tr><th>Patient</th><th>Group</th><th>Hospital</th><th>Raised by</th><th>Matched</th><th>First reply</th><th>Status</th><th>Action</th></tr></thead>
        <tbody>
          <?php foreach ($list as $r): ?>
            <tr>
              <td class="who-name"><?= e($r['patient_name']) ?>
                <div class="sub"><?= e(date('j M Y', strtotime($r['created_at']))) ?> · <?= e($r['urgency']) ?> · <?= (int)$r['radius_km'] ?> km</div></td>
              <td style="color:var(--red);font-weight:700"><?= e(bg_disp($r['blood_group'])) ?></td>
              <td><?= e($r['hospital'] . ($r['area_name'] ? ', ' . $r['area_name'] : '')) ?></td>
              <td><?= e(short_name($r['requester_name'])) ?></td>
              <td><?= (int)$r['matched'] ?><?= (int)$r['accepted'] ? ' · ' . (int)$r['accepted'] . ' accepted' : '' ?></td>
              <td><?= $r['first_response_min'] === null ? '<span class="sub">—</span>' : (int)$r['first_response_min'] . ' min' ?></td>
              <td><?= status_tag($r['status']) ?></td>
              <td><?php if ($r['status'] === 'open'): ?>
                    <button class="btn quiet sm" name="do" value="close:<?= (int)$r['id'] ?>"
                            data-confirm="Close this request? Every donor still waiting will be told.">Close</button>
                  <?php else: ?><span class="sub">—</span><?php endif; ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </form>
  <?php endif; ?>
</div>

<?php app_close(); page_foot(); ?>
