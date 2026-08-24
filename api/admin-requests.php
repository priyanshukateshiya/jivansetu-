<?php
/* ============================================================================
   GET api/admin-requests.php?status=&q=

   Every request on the system, with its match and response counts, plus the
   four tiles above the table. Closing one is api/request-close.php — an admin
   is allowed there too, so there is one code path for closing a request and one
   place that tells the waiting donors.
   ========================================================================== */

require_once __DIR__ . '/_bootstrap.php';

require_user('admin');

$where = ['1=1'];
$args  = [];

$status = field('status', 'all');
if (in_array($status, ['open', 'fulfilled', 'closed', 'expired'], true)) {
    $where[] = 'r.status = ?'; $args[] = $status;
}
if (($q = field('q')) !== '') {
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

/* average minutes to the first answer, over requests that got one */
$avgFirst = scalar(
    "SELECT AVG(t.m) FROM (
        SELECT MIN(TIMESTAMPDIFF(MINUTE, rd.sent_at, rd.responded_at)) AS m
          FROM request_donors rd
         WHERE rd.responded_at IS NOT NULL
      GROUP BY rd.request_id) t");

ok([
    'requests' => array_map(fn($r) => [
        'id'        => (int)$r['id'],
        'patient'   => $r['patient_name'],
        'group'     => bg_disp($r['blood_group']),
        'units'     => (int)$r['units'],
        'hospital'  => $r['hospital'] . ($r['area_name'] ? ', ' . $r['area_name'] : ''),
        'raisedBy'  => $r['requester_name'],
        'urgency'   => $r['urgency'],
        'matched'   => (int)$r['matched'],
        'accepted'  => (int)$r['accepted'],
        'status'    => $r['status'],
        'radius'    => (int)$r['radius_km'],
        'firstResponse' => $r['first_response_min'] === null ? null : (int)$r['first_response_min'],
        'date'      => date('j M Y', strtotime($r['created_at'])),
        'ago'       => time_ago($r['created_at']),
    ], $list),
    'tiles' => [
        'active'     => (int)scalar("SELECT COUNT(*) FROM requests WHERE status = 'open'"),
        'fulfilled'  => (int)scalar("SELECT COUNT(*) FROM requests WHERE status = 'fulfilled'"),
        'expired'    => (int)scalar("SELECT COUNT(*) FROM requests WHERE status IN ('expired','closed')"),
        'avgFirstResponse' => $avgFirst === null ? null : (int)round((float)$avgFirst),
    ],
]);
