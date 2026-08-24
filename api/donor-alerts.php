<?php
/* ============================================================================
   GET api/donor-alerts.php

   The alert cards a matched donor sees.

   Fetching this page is what turns 'sent' into 'viewed' — that is the honest
   meaning of the Viewed column in the admin audit trail, and it is recorded
   here rather than being guessed at from a click.

   Note what an alert does NOT contain: the requester's phone number. The
   attendant's contact reaches the donor only after they accept, mirroring the
   protection the donor gets. Neither side is exposed first.
   ========================================================================== */

require_once __DIR__ . '/_bootstrap.php';

$me = require_user('donor');
$id = (int)$me['id'];

$open = rows(
    "SELECT rd.id, rd.status, rd.distance_km, rd.sent_at,
            r.id AS request_id, r.patient_name, r.blood_group, r.units, r.hospital,
            r.urgency, r.needed_by, r.created_at,
            a.name AS area_name, u.name AS requester_name
       FROM request_donors rd
       JOIN requests r ON r.id = rd.request_id
       JOIN users u ON u.id = r.requester_id
  LEFT JOIN areas a ON a.id = r.area_id
      WHERE rd.donor_id = ? AND rd.status IN ('sent','viewed') AND r.status = 'open'
   ORDER BY FIELD(r.urgency,'critical','urgent','normal'), rd.distance_km ASC",
    [$id]
);

$tagOf = ['critical' => ['Critical', 'red'], 'urgent' => ['Urgent', 'wait'], 'normal' => ['Normal', 'mute']];

$alerts = [];
$unopened = [];
foreach ($open as $r) {
    [$tag, $cls] = $tagOf[$r['urgency']] ?? ['Normal', 'mute'];
    if ($r['status'] === 'sent') $unopened[] = (int)$r['id'];

    $place = $r['hospital'] . ($r['area_name'] ? ', ' . $r['area_name'] : '');
    $when  = $r['needed_by']
        ? (date('Y-m-d', strtotime($r['needed_by'])) === date('Y-m-d')
            ? 'needed by ' . date('g:i A', strtotime($r['needed_by'])) . ' today'
            : 'needed by ' . date('j M', strtotime($r['needed_by'])))
        : 'no deadline given';

    $alerts[] = [
        'id'        => (int)$r['id'],
        'requestId' => (int)$r['request_id'],
        'unread'    => $r['status'] === 'sent',
        'tag'       => $tag,
        'cls'       => $cls,
        'title'     => bg_disp($r['blood_group']) . ' needed at ' . $place,
        'meta'      => sprintf('%d unit%s · %s km away · %s',
                        (int)$r['units'], (int)$r['units'] === 1 ? '' : 's',
                        number_format((float)$r['distance_km'], 1), $when),
        'who'       => $r['requester_name'] . ' · ' . time_ago($r['created_at']),
    ];
}

/* seeing the card is what "viewed" means */
if ($unopened) {
    $in = implode(',', array_fill(0, count($unopened), '?'));
    run("UPDATE request_donors SET status = 'viewed', viewed_at = NOW()
          WHERE id IN ($in) AND status = 'sent'", $unopened);
}

/* the "Earlier" table under the cards */
$earlier = rows(
    "SELECT title, message, created_at FROM notifications
      WHERE user_id = ? ORDER BY created_at DESC LIMIT 8", [$id]);
run('UPDATE notifications SET is_read = 1 WHERE user_id = ?', [$id]);

$left = lock_days_left($me['last_donation_date']);

ok([
    'alerts'  => $alerts,
    'earlier' => array_map(fn($n) => [
        'title' => $n['title'],
        'when'  => time_ago($n['created_at']),
    ], $earlier),
    'eligible'     => $left === 0,
    'lockDaysLeft' => $left,
    'available'    => (bool)$me['is_available'],
    'radius'       => setting_int('search_radius_km', 25),
]);
