<?php
/* ============================================================================
   GET api/admin-reports.php

   The month's numbers. Two of these are worth reading closely:

   · alertsToIneligible is not a hard-coded zero. It re-derives, from the
     donations table, whether each alerted donor was inside a rest period on the
     day they were alerted. If the engine ever regressed, this figure would stop
     being zero — it is a standing check on the system, not a boast.

   · shortage compares demand against the eligible, available pool for every
     group that can actually supply it — through the compatibility chart, not by
     exact group. A city can be short of O− while looking healthy on "O−
     donors", because O− is also what everyone else falls back on.
   ========================================================================== */

require_once __DIR__ . '/_bootstrap.php';

require_user('admin');
$interval = setting_int('donation_interval_days', 90);

/* ------------------------------------------------------------------ tiles */
$fulfilled = (int)scalar("SELECT COUNT(*) FROM requests WHERE status = 'fulfilled'");
$decided   = (int)scalar("SELECT COUNT(*) FROM requests WHERE status IN ('fulfilled','expired','closed')");

$avgFirst = scalar(
    "SELECT AVG(t.m) FROM (
        SELECT MIN(TIMESTAMPDIFF(MINUTE, rd.sent_at, rd.responded_at)) AS m
          FROM request_donors rd WHERE rd.responded_at IS NOT NULL
      GROUP BY rd.request_id) t");

$avgDonors = scalar(
    "SELECT AVG(t.n) FROM (
        SELECT COUNT(*) AS n FROM request_donors GROUP BY request_id) t");

/* the standing correctness check — see the header */
$alertsToIneligible = (int)scalar(
    "SELECT COUNT(DISTINCT rd.id)
       FROM request_donors rd
       JOIN donations dn ON dn.donor_id = rd.donor_id
                        AND dn.status = 'verified'
                        AND dn.donated_on <= DATE(rd.sent_at)
                        AND DATEDIFF(DATE(rd.sent_at), dn.donated_on) < ?", [$interval]);

$responded = (int)scalar("SELECT COUNT(*) FROM request_donors WHERE responded_at IS NOT NULL");
$alerted   = (int)scalar('SELECT COUNT(*) FROM request_donors');

/* ------------------------------------------------------------------- bars */
$bars = rows(
    "SELECT blood_group, COUNT(*) AS n FROM users
      WHERE role = 'donor' AND blood_group IS NOT NULL
   GROUP BY blood_group ORDER BY n DESC");
$maxBar = max(1, (int)($bars[0]['n'] ?? 1));

/* --------------------------------------------------------------- shortage
   demand per (district, group) against the pool that could actually serve it */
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
        'short'    => $pool < (int)$row['requests'] * 2,   // under 2 donors per request is thin
    ];
}

/* ---------------------------------------------------------- audit trail */
$audit = rows(
    "SELECT rd.*, u.name AS donor_name, r.blood_group, r.hospital
       FROM request_donors rd
       JOIN users u ON u.id = rd.donor_id
       JOIN requests r ON r.id = rd.request_id
   ORDER BY rd.sent_at DESC, rd.id DESC
      LIMIT 25");

/* ----------------------------------------------------------- month trend */
$trend = rows(
    "SELECT DATE_FORMAT(created_at, '%Y-%m') AS ym,
            COUNT(*) AS raised,
            SUM(status = 'fulfilled') AS fulfilled
       FROM requests
      WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL 6 MONTH)
   GROUP BY ym ORDER BY ym");

ok([
    'tiles' => [
        'fulfilRate'         => $decided > 0 ? (int)round($fulfilled / $decided * 100) : 0,
        'avgFirstResponse'   => $avgFirst  === null ? null : (int)round((float)$avgFirst),
        'avgDonorsPerRequest'=> $avgDonors === null ? 0    : (int)round((float)$avgDonors),
        'alertsToIneligible' => $alertsToIneligible,
        'responseRate'       => $alerted > 0 ? (int)round($responded / $alerted * 100) : 0,
        'donations'          => (int)scalar("SELECT COUNT(*) FROM donations WHERE status = 'verified'"),
        'emailsLogged'       => (int)scalar('SELECT COUNT(*) FROM email_log'),
    ],
    'bars' => array_map(fn($b) => [
        'group'   => bg_disp($b['blood_group']),
        'count'   => (int)$b['n'],
        'percent' => round((int)$b['n'] / $maxBar * 100, 1),
    ], $bars),
    'shortage' => $shortage,
    'audit' => array_map(fn($a) => [
        'donor'    => $a['donor_name'],
        'request'  => bg_disp($a['blood_group']) . ' · ' . $a['hospital'],
        'sent'     => date('j M, g:i A', strtotime($a['sent_at'])),
        'viewed'   => $a['viewed_at']    ? date('g:i A', strtotime($a['viewed_at']))    : null,
        'answered' => $a['responded_at'] ? date('g:i A', strtotime($a['responded_at'])) : null,
        'status'   => $a['status'],
        'km'       => (float)$a['distance_km'],
    ], $audit),
    'trend' => array_map(fn($t) => [
        'month'     => date('M Y', strtotime($t['ym'] . '-01')),
        'raised'    => (int)$t['raised'],
        'fulfilled' => (int)$t['fulfilled'],
    ], $trend),
    'interval' => $interval,
]);
