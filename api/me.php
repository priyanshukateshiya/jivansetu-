<?php
/* ============================================================================
   GET api/me.php

   Called once by js/common.js on every page load. It answers three questions
   the shared chrome needs before it can draw anything:

     · who is logged in (name, initials, photo → the sidebar and the avatar)
     · the numbers repeated across screens (bell count, notified, accepted, radius)
     · for a requester, a one-line summary of their open request

   Returns ok:true with user:null when nobody is logged in, rather than a 401 —
   the public pages call this too.
   ========================================================================== */

require_once __DIR__ . '/_bootstrap.php';

$u = current_user();

if (!$u) {
    ok(['user' => null, 'counts' => [
        'unread' => 0, 'notified' => 0, 'accepted' => 0,
        'radius' => setting_int('search_radius_km', 25),
    ]]);
}

$id     = (int)$u['id'];
$counts = [
    'unread'   => 0,
    'notified' => 0,
    'accepted' => 0,
    'radius'   => setting_int('search_radius_km', 25),
];
$active = null;

if ($u['role'] === 'requester') {
    $counts['unread'] = (int)scalar(
        'SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0', [$id]);

    $req = row(
        "SELECT r.*, a.name AS area_name, d.name AS district_name
           FROM requests r
      LEFT JOIN areas a ON a.id = r.area_id
      LEFT JOIN districts d ON d.id = r.district_id
          WHERE r.requester_id = ? AND r.status = 'open'
       ORDER BY r.created_at DESC LIMIT 1",
        [$id]
    );
    if ($req) {
        $counts['notified'] = (int)$req['f_alerted'];
        $counts['radius']   = (int)$req['radius_km'];
        $counts['accepted'] = (int)scalar(
            "SELECT COUNT(*) FROM request_donors WHERE request_id = ? AND status = 'accepted'",
            [(int)$req['id']]);
        $active = [
            'id'       => (int)$req['id'],
            'patient'  => $req['patient_name'],
            'group'    => bg_disp($req['blood_group']),
            'hospital' => $req['hospital'] . ($req['area_name'] ? ', ' . $req['area_name'] : ''),
            'neededBy' => $req['needed_by'],
            'urgency'  => $req['urgency'],
        ];
    }

} elseif ($u['role'] === 'donor') {
    /* an unopened alert and an unread notification both light the bell */
    $counts['unread'] = (int)scalar(
        "SELECT COUNT(*)
           FROM request_donors rd
           JOIN requests r ON r.id = rd.request_id
          WHERE rd.donor_id = ? AND rd.status = 'sent' AND r.status = 'open'", [$id])
      + (int)scalar('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0', [$id]);

    $counts['accepted'] = (int)scalar(
        "SELECT COUNT(*) FROM request_donors WHERE donor_id = ? AND status = 'accepted'", [$id]);

} else { // admin
    $counts['unread'] = (int)scalar("SELECT COUNT(*) FROM donations WHERE status = 'pending'");
}

ok([
    'user'          => public_user($u),
    'counts'        => $counts,
    'activeRequest' => $active,
]);
