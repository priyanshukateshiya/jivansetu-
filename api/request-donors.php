<?php
/* ============================================================================
   GET api/request-donors.php?id=1

   The matched-donor rows behind Track request.

   THE ONE RULE THIS FILE EXISTS TO ENFORCE: a donor's phone number is included
   in the reply only when that donor's status is 'accepted'. It is stripped
   here, on the server — the browser is never sent a hidden number to conceal
   with CSS. Open the network tab on this endpoint and the numbers of donors who
   have not accepted are simply not in it.
   ========================================================================== */

require_once __DIR__ . '/_bootstrap.php';

$me = require_user('requester', 'admin');
$requestId = field_int('id');

if (!$requestId) {
    /* no id given → the caller's most recent open request, which is what
       Track request wants after a redirect from the funnel */
    $requestId = (int)scalar(
        "SELECT id FROM requests WHERE requester_id = ? AND status = 'open'
          ORDER BY created_at DESC LIMIT 1", [(int)$me['id']]);
}
if (!$requestId) ok(['request' => null, 'donors' => [], 'stats' => null]);

$req = row(
    "SELECT r.*, a.name AS area_name, u.name AS requester_name
       FROM requests r
       JOIN users u ON u.id = r.requester_id
  LEFT JOIN areas a ON a.id = r.area_id
      WHERE r.id = ?", [$requestId]);

if (!$req) fail('That request does not exist.', 404);
if ($me['role'] !== 'admin' && (int)$req['requester_id'] !== (int)$me['id']) {
    fail('That request belongs to another account.', 403);
}

$raw = rows(
    "SELECT rd.*, u.name, u.initials, u.blood_group, u.phone
       FROM request_donors rd
       JOIN users u ON u.id = rd.donor_id
      WHERE rd.request_id = ?
   ORDER BY rd.distance_km ASC", [$requestId]);

$donors = [];
foreach ($raw as $d) {
    $accepted = $d['status'] === 'accepted';
    $donors[] = [
        'id'       => (int)$d['donor_id'],
        'name'     => $d['name'],
        'initials' => $d['initials'] ?: initials_of($d['name']),
        'group'    => bg_disp($d['blood_group']),
        'distance' => number_format((float)$d['distance_km'], 1) . ' km',
        'km'       => (float)$d['distance_km'],
        'status'   => $d['status'],
        /* accepted → the real number. Anything else → nothing at all. */
        'contact'  => $accepted ? $d['phone'] : ($d['status'] === 'declined' ? ($d['decline_reason'] ?? '') : ''),
        'sentAt'     => $d['sent_at'],
        'viewedAt'   => $d['viewed_at'],
        'answeredAt' => $d['responded_at'],
    ];
}

$by = fn(string $s) => count(array_filter($raw, fn($d) => $d['status'] === $s));

ok([
    'request' => [
        'id'       => (int)$req['id'],
        'patient'  => $req['patient_name'],
        'group'    => bg_disp($req['blood_group']),
        'units'    => (int)$req['units'],
        'hospital' => $req['hospital'] . ($req['area_name'] ? ', ' . $req['area_name'] : ''),
        'urgency'  => $req['urgency'],
        'status'   => $req['status'],
        'radius'   => (int)$req['radius_km'],
        'neededBy' => $req['needed_by'],
        'raisedBy' => $req['requester_name'],
    ],
    'donors' => $donors,
    'stats'  => [
        'sent'     => count($raw),
        'viewed'   => $by('viewed') + $by('accepted') + $by('declined'),
        'accepted' => $by('accepted'),
        'declined' => $by('declined'),
    ],
]);
