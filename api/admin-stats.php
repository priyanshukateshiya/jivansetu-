<?php
/* ============================================================================
   GET api/admin-stats.php

   The admin dashboard: four tiles, the blood-group bars, the pending
   verifications, and the recent-requests table.

   Every figure here is a COUNT or a GROUP BY. Nothing is stored as a running
   total, which is why nothing can go stale or disagree with the tables under it.
   ========================================================================== */

require_once __DIR__ . '/_bootstrap.php';

require_user('admin');
$interval = setting_int('donation_interval_days', 90);

$donors  = (int)scalar("SELECT COUNT(*) FROM users WHERE role = 'donor'");
$locked  = (int)scalar(
    "SELECT COUNT(*) FROM users
      WHERE role = 'donor' AND last_donation_date IS NOT NULL
        AND DATEDIFF(CURDATE(), last_donation_date) < ?", [$interval]);

$reqTotal     = (int)scalar('SELECT COUNT(*) FROM requests');
$reqFulfilled = (int)scalar("SELECT COUNT(*) FROM requests WHERE status = 'fulfilled'");
$reqOpen      = (int)scalar("SELECT COUNT(*) FROM requests WHERE status = 'open'");
$reqExpired   = (int)scalar("SELECT COUNT(*) FROM requests WHERE status IN ('expired','closed')");

/* fulfilment is measured over decided requests only — counting requests that
   are still open as failures would report a falling rate every time somebody
   raises one */
$decided = $reqFulfilled + $reqExpired;

$bars = rows(
    "SELECT blood_group, COUNT(*) AS n
       FROM users WHERE role = 'donor' AND blood_group IS NOT NULL
   GROUP BY blood_group ORDER BY n DESC");
$max = max(1, (int)($bars[0]['n'] ?? 1));

$pending = rows(
    "SELECT d.id, d.donated_on, d.hospital, d.blood_group, d.units, d.note,
            u.id AS donor_id, u.name, u.initials, u.last_donation_date
       FROM donations d
       JOIN users u ON u.id = d.donor_id
      WHERE d.status = 'pending'
   ORDER BY d.donated_on DESC, d.id DESC");

$recent = rows(
    "SELECT r.id, r.patient_name, r.blood_group, r.hospital, r.status, r.created_at,
            u.name AS requester_name, a.name AS area_name,
            (SELECT COUNT(*) FROM request_donors rd WHERE rd.request_id = r.id) AS matched,
            (SELECT COUNT(*) FROM request_donors rd WHERE rd.request_id = r.id AND rd.status = 'accepted') AS accepted
       FROM requests r
       JOIN users u ON u.id = r.requester_id
  LEFT JOIN areas a ON a.id = r.area_id
   ORDER BY r.created_at DESC LIMIT 8");

ok([
    'tiles' => [
        'donors'      => $donors,
        'locked'      => $locked,
        'fulfilled'   => $reqFulfilled,
        'fulfilRate'  => $decided > 0 ? (int)round($reqFulfilled / $decided * 100) : 0,
        'openNow'     => $reqOpen,
        'requests'    => $reqTotal,
        'requesters'  => (int)scalar("SELECT COUNT(*) FROM users WHERE role = 'requester'"),
        'pending'     => count($pending),
    ],
    'bars' => array_map(fn($b) => [
        'group'   => bg_disp($b['blood_group']),
        'count'   => (int)$b['n'],
        'percent' => round((int)$b['n'] / $max * 100, 1),
    ], $bars),
    'pending' => array_map(fn($p) => [
        'id'       => (int)$p['id'],
        'donorId'  => (int)$p['donor_id'],
        'name'     => $p['name'],
        'initials' => $p['initials'] ?: initials_of($p['name']),
        'detail'   => bg_disp($p['blood_group']) . ' · ' . $p['hospital'],
        'date'     => date('j M Y', strtotime($p['donated_on'])),
        'note'     => $p['note'],
    ], $pending),
    'recent' => array_map(fn($r) => [
        'id'        => (int)$r['id'],
        'patient'   => $r['patient_name'],
        'group'     => bg_disp($r['blood_group']),
        'hospital'  => $r['hospital'] . ($r['area_name'] ? ', ' . $r['area_name'] : ''),
        'raisedBy'  => $r['requester_name'],
        'matched'   => (int)$r['matched'],
        'accepted'  => (int)$r['accepted'],
        'status'    => $r['status'],
        'date'      => date('j M', strtotime($r['created_at'])),
    ], $recent),
]);
