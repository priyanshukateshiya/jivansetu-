<?php
/* ============================================================================
   JivanSetu — the matching engine

   This is the whole project in one file. Four checks, in this order, over the
   donor table:

     1. Blood group    — the full transfusion chart, joined from
                         blood_compatibility. Never an exact-group match.
     2. Distance       — haversine from the hospital, inside the request radius.
     3. Rest period    — at least `donation_interval_days` since the donor's
                         last VERIFIED donation. NULL means never donated.
     4. Availability   — the donor's own switch is on and the account is active.

   Then one policy step: alert the nearest `max_alerts_per_request` only. A city
   can hold hundreds of eligible donors and alerting all of them for two units
   is how a donor network trains its members to ignore alerts. The rest stay in
   reserve for "Expand radius".

   The count surviving each check is returned and stored on the request, which
   is what the funnel overlay animates and what the dashboard redraws later.
   ========================================================================== */

require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/_mailer.php';

/**
 * Run the four checks. Reads nothing, writes nothing — pure selection, so it
 * can be called to preview a search as well as to dispatch one.
 *
 * @param string $group   patient's blood group, ASCII ("B+")
 * @param array  $exclude donor ids already alerted for this request
 * @return array{funnel:array,matched:array,available:array}
 */
function matcher_select(string $group, float $lat, float $lng, int $radiusKm, array $exclude = []): array
{
    $interval = setting_int('donation_interval_days', 90);
    $cap      = setting_int('max_alerts_per_request', 25);

    /* step 0 — the whole donor table */
    $total = (int)scalar("SELECT COUNT(*) FROM users WHERE role = 'donor'");

    /* check 1 — compatibility, as a join on the chart */
    $compatible = (int)scalar(
        "SELECT COUNT(*)
           FROM users u
           JOIN blood_compatibility bc ON bc.donor_group = u.blood_group
          WHERE u.role = 'donor' AND u.status = 'active'
            AND bc.recipient_group = ?",
        [$group]
    );

    /* check 2 — a bounding box in SQL first so the index does the work, then the
       exact haversine in PHP. The box is a square around the circle, so it lets
       through a few too many; the precise test below removes them. */
    $latPad = $radiusKm / 111.32;
    $lngPad = $radiusKm / (111.32 * max(0.01, cos(deg2rad($lat))));

    $candidates = rows(
        "SELECT u.id, u.name, u.initials, u.email, u.phone, u.blood_group,
                u.last_donation_date, u.is_available, u.email_alerts, u.lat, u.lng
           FROM users u
           JOIN blood_compatibility bc ON bc.donor_group = u.blood_group
          WHERE u.role = 'donor' AND u.status = 'active'
            AND bc.recipient_group = ?
            AND u.lat BETWEEN ? AND ?
            AND u.lng BETWEEN ? AND ?",
        [$group, $lat - $latPad, $lat + $latPad, $lng - $lngPad, $lng + $lngPad]
    );

    $near = 0; $eligible = 0; $available = [];
    foreach ($candidates as $c) {
        $km = haversine_km($lat, $lng, (float)$c['lat'], (float)$c['lng']);
        if ($km > $radiusKm) continue;
        $near++;

        /* check 3 — the rest period */
        if ($c['last_donation_date'] !== null) {
            $gapDays = (strtotime('today') - strtotime($c['last_donation_date'])) / 86400;
            if ($gapDays < $interval) continue;
        }
        $eligible++;

        /* check 4 — the donor's own switch */
        if (!(int)$c['is_available']) continue;

        $c['distance_km'] = round($km, 2);
        $available[] = $c;
    }

    usort($available, fn($a, $b) => $a['distance_km'] <=> $b['distance_km']);

    /* donors already alerted for this request stay counted in the funnel but are
       not alerted twice — this is what makes Expand radius add only new people */
    $fresh = $exclude
        ? array_values(array_filter($available, fn($d) => !in_array((int)$d['id'], $exclude, true)))
        : $available;

    $matched = array_slice($fresh, 0, $cap);

    return [
        'funnel' => [
            'total'      => $total,
            'compatible' => $compatible,
            'near'       => $near,
            'eligible'   => $eligible,
            'available'  => count($available),
            'alerted'    => count($matched),
        ],
        'matched'   => $matched,
        'available' => $available,
    ];
}

/** Great-circle distance in km. */
function haversine_km(float $lat1, float $lng1, float $lat2, float $lng2): float
{
    $R = 6371.0;
    $dLat = deg2rad($lat2 - $lat1);
    $dLng = deg2rad($lng2 - $lng1);
    $a = sin($dLat / 2) ** 2
       + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
    return $R * 2 * atan2(sqrt($a), sqrt(1 - $a));
}

/**
 * Write the selection out: one request_donors row per alerted donor, plus an
 * email to those who kept email alerts on. In-app reaches everyone regardless —
 * that is the promise the donor dashboard makes.
 *
 * @return int how many donors were newly alerted
 */
function matcher_dispatch(int $requestId, array $matched): int
{
    if (!$matched) return 0;

    $req = row(
        "SELECT r.*, u.name AS requester_name, u.email AS requester_email,
                a.name AS area_name, d.name AS district_name
           FROM requests r
           JOIN users u ON u.id = r.requester_id
      LEFT JOIN areas a ON a.id = r.area_id
      LEFT JOIN districts d ON d.id = r.district_id
          WHERE r.id = ?",
        [$requestId]
    );
    if (!$req) return 0;

    $ins = db()->prepare(
        'INSERT INTO request_donors (request_id, donor_id, distance_km, status)
         VALUES (?,?,?,\'sent\')
         ON DUPLICATE KEY UPDATE distance_km = VALUES(distance_km)'
    );

    $sent = 0;
    foreach ($matched as $d) {
        $ins->execute([$requestId, (int)$d['id'], $d['distance_km']]);
        if ($ins->rowCount() === 1) $sent++;      // 1 = inserted, 2 = duplicate updated

        if ((int)$d['email_alerts'] === 1) {
            mail_send((int)$d['id'], mail_donor_alert($d, $req, (float)$d['distance_km']));
        }
    }
    return $sent;
}

/**
 * Everything a request needs on submit: select, store the funnel, dispatch,
 * and tell the requester what happened.
 */
function matcher_run_for_request(int $requestId): array
{
    $req = row('SELECT * FROM requests WHERE id = ?', [$requestId]);
    if (!$req) fail('That request no longer exists.', 404);

    $already = array_map('intval', array_column(
        rows('SELECT donor_id FROM request_donors WHERE request_id = ?', [$requestId]), 'donor_id'));

    $result = matcher_select(
        $req['blood_group'], (float)$req['lat'], (float)$req['lng'],
        (int)$req['radius_km'], $already
    );

    $newly = matcher_dispatch($requestId, $result['matched']);
    $f = $result['funnel'];

    /* the funnel is stored cumulatively — after Expand radius it describes the
       widened search, and f_alerted is everyone alerted so far */
    $totalAlerted = (int)scalar('SELECT COUNT(*) FROM request_donors WHERE request_id = ?', [$requestId]);

    run('UPDATE requests
            SET f_total = ?, f_compatible = ?, f_near = ?, f_eligible = ?,
                f_available = ?, f_alerted = ?
          WHERE id = ?',
        [$f['total'], $f['compatible'], $f['near'], $f['eligible'], $f['available'],
         $totalAlerted, $requestId]);

    if ($newly > 0) {
        run('INSERT INTO notifications (user_id, request_id, kind, tag, title, message, who_line)
             VALUES (?,?,?,?,?,?,?)',
            [(int)$req['requester_id'], $requestId, 'donors_alerted', 'Info',
             $newly . ' eligible donor' . ($newly === 1 ? '' : 's') . ' alerted',
             bg_disp($req['blood_group']) . ' at ' . $req['hospital'] . ' · sorted nearest first',
             'Matching engine']);
    }

    $f['alerted']      = $newly;
    $f['totalAlerted'] = $totalAlerted;
    return $f;
}
