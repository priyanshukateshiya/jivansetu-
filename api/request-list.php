<?php
/* ============================================================================
   GET api/request-list.php

   Everything the requester dashboard draws: the four stat tiles, the open
   request card with its frozen funnel, and the "Recent requests" table.
   ========================================================================== */

require_once __DIR__ . '/_bootstrap.php';

$me = require_user('requester');
$id = (int)$me['id'];

$all = rows(
    "SELECT r.*, a.name AS area_name, d.name AS district_name,
            (SELECT COUNT(*) FROM request_donors rd WHERE rd.request_id = r.id) AS notified,
            (SELECT COUNT(*) FROM request_donors rd WHERE rd.request_id = r.id AND rd.status = 'accepted') AS accepted,
            (SELECT COUNT(*) FROM request_donors rd WHERE rd.request_id = r.id AND rd.status = 'declined') AS declined,
            (SELECT COUNT(*) FROM request_donors rd WHERE rd.request_id = r.id AND rd.status = 'viewed')   AS viewed
       FROM requests r
  LEFT JOIN areas a     ON a.id = r.area_id
  LEFT JOIN districts d ON d.id = r.district_id
      WHERE r.requester_id = ?
   ORDER BY r.created_at DESC",
    [$id]
);

$list = [];
$open = null;

foreach ($all as $r) {
    $place = $r['hospital'] . ($r['area_name'] ? ', ' . $r['area_name'] : '');
    $item = [
        'id'        => (int)$r['id'],
        'patient'   => $r['patient_name'],
        'age'       => $r['patient_age'] === null ? null : (int)$r['patient_age'],
        'group'     => bg_disp($r['blood_group']),
        'units'     => (int)$r['units'],
        'hospital'  => $place,
        'urgency'   => $r['urgency'],
        'status'    => $r['status'],
        'radius'    => (int)$r['radius_km'],
        'neededBy'  => $r['needed_by'],
        'createdAt' => $r['created_at'],
        'notified'  => (int)$r['notified'],
        'accepted'  => (int)$r['accepted'],
        'declined'  => (int)$r['declined'],
        'viewed'    => (int)$r['viewed'],
    ];
    $list[] = $item;

    if ($open === null && $r['status'] === 'open') {
        /* the funnel exactly as it stood when the engine ran — that is what the
           f_* columns are for, so the card can be redrawn days later */
        $item['funnel'] = [
            'total'      => (int)$r['f_total'],
            'compatible' => (int)$r['f_compatible'],
            'near'       => (int)$r['f_near'],
            'eligible'   => (int)$r['f_eligible'],
            'available'  => (int)$r['f_available'],
            'alerted'    => (int)$r['f_alerted'],
        ];
        $item['contact'] = $r['attendant_contact'];
        $open = $item;
    }
}

ok([
    'requests' => $list,
    'open'     => $open,
    'stats'    => [
        'active'    => count(array_filter($all, fn($r) => $r['status'] === 'open')),
        'notified'  => $open ? $open['notified'] : 0,
        'accepted'  => $open ? $open['accepted'] : 0,
        'fulfilled' => count(array_filter($all, fn($r) => $r['status'] === 'fulfilled')),
        'total'     => count($all),
    ],
]);
