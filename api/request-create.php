<?php
/* ============================================================================
   POST api/request-create.php

   Raise a blood request, then run the matching engine against it. The reply is
   the funnel — the five real figures the overlay animates. Nothing about those
   numbers is decorative: each one is a COUNT the engine actually produced.
   ========================================================================== */

require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/_matcher.php';

require_post();
$me = require_user('requester');

/* ---------------------------------------------------------------- patient */
$patient = field('patient');
if ($patient === '') fail('Please enter the patient\'s name.', 400, 'pn');

$age = field('patientAge');
$age = preg_match('/^\d{1,3}$/', $age) ? (int)$age : null;

$group = bg_norm(field('group', 'B+'));
if (!bg_valid($group)) fail('Please pick the required blood group.', 400);

$units = field_int('units', 1);
if ($units < 1 || $units > 10) fail('Units must be between 1 and 10.', 400, 'un');

$contact = preg_replace('/\D/', '', field('contact', $me['phone']));
if (strlen($contact) !== 10) fail('Attendant contact must be a 10-digit mobile number.', 400, 'ct');

/* --------------------------------------------------------------- hospital */
$hospital = field('hospital');
if ($hospital === '') fail('Please enter the hospital name.', 400, 'hp');

$areaId     = field_int('area_id');
$districtId = field_int('district_id');

$area = $areaId ? row('SELECT * FROM areas WHERE id = ?', [$areaId]) : null;
if ($area) $districtId = (int)$area['district_id'];
$district = $districtId ? row('SELECT * FROM districts WHERE id = ?', [$districtId]) : null;

if (!$district) fail('Please pick the district and area the hospital is in.', 400, 'cy');

$lat = (float)($area['lat'] ?? $district['lat']);
$lng = (float)($area['lng'] ?? $district['lng']);

/* ---------------------------------------------------------------- urgency */
$urgency = strtolower(field('urgency', 'urgent'));
if (!in_array($urgency, ['critical', 'urgent', 'normal'], true)) $urgency = 'urgent';

/* Free text, because that is what the form offers. If it cannot be read, fall
   back to the window the chosen urgency implies rather than rejecting a request
   somebody is filing in an emergency. */
$neededRaw = field('neededBy');
$neededTs  = $neededRaw !== '' ? strtotime(str_replace(',', '', $neededRaw)) : false;
if ($neededTs === false) {
    $neededTs = strtotime(match ($urgency) {
        'critical' => '+6 hours',
        'normal'   => '+3 days',
        default    => '+24 hours',
    });
}
$neededBy = date('Y-m-d H:i:s', $neededTs);

/* ------------------------------------------------------------------ limits
   Three open requests at a time. The cap exists so one requester cannot flood
   the same donors with duplicate appeals for the same patient. */
$openMax = setting_int('max_open_requests', 3);
$open = (int)scalar("SELECT COUNT(*) FROM requests WHERE requester_id = ? AND status = 'open'", [(int)$me['id']]);
if ($open >= $openMax) {
    fail("You already have {$open} open requests. Close or fulfil one before raising another.", 409);
}

$radius = field_int('radius', setting_int('search_radius_km', 25));
if (!in_array($radius, array_map('intval', explode(',', setting('radius_steps', '25,50,100'))), true)) {
    $radius = setting_int('search_radius_km', 25);
}

/* ------------------------------------------------------------------- write */
run('INSERT INTO requests
       (requester_id, patient_name, patient_age, blood_group, units, attendant_contact,
        hospital, district_id, area_id, lat, lng, urgency, needed_by, radius_km, status)
     VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,\'open\')',
    [(int)$me['id'], $patient, $age, $group, $units, $contact,
     $hospital, (int)$district['id'], $area ? (int)$area['id'] : null,
     $lat, $lng, $urgency, $neededBy, $radius]);

$requestId = (int)db()->lastInsertId();
log_activity((int)$me['id'], 'request_create', '#' . $requestId,
             bg_disp($group) . ' · ' . $hospital);

/* --------------------------------------------------------------- and match */
$funnel = matcher_run_for_request($requestId);

ok([
    'requestId' => $requestId,
    'funnel'    => $funnel,
    'radius'    => $radius,
    'message'   => $funnel['alerted'] > 0
        ? $funnel['alerted'] . ' eligible donors have been alerted, nearest first.'
        : 'No eligible donor was found inside ' . $radius . ' km. Try expanding the radius.',
]);
