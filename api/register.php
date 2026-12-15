<?php
/* ============================================================================
   POST api/register.php

   Creates a donor or a requester. Administrator accounts are deliberately not
   creatable here — that is the promise the register screen makes, and it is
   enforced on the server, not by hiding a radio button.

   The rules themselves live in api/_rules.php, shared with register.php, so
   the page and the endpoint cannot drift apart. They come back as a map of
   input id → complaint and every one of them is returned: a client that posts
   five bad fields is told about five, not about the first.
   ========================================================================== */

require_once __DIR__ . '/_bootstrap.php';
require_post();

[$errors, $v] = validate_registration();
if ($errors) {
    /* A taken email is a conflict rather than a malformed field, and has
       answered 409 since this endpoint was written. Everything else is a 400.
       `error` and `field` stay for callers that only read the first one. */
    $conflict = count($errors) === 1 && ($errors['rgEmail'] ?? '') === EMAIL_TAKEN;
    json_out([
        'ok'     => false,
        'error'  => (string)reset($errors),
        'field'  => (string)array_key_first($errors),
        'errors' => $errors,
    ], $conflict ? 409 : 400);
}

/* ---------------------------------------------------------------- location
   A district or area typed under "Other — not listed" is created here, so a
   user from a town we never seeded can register on day one. */
$d = find_or_create_district($v['state'], $v['district']);
if (!$d) fail('Could not save that district. Try again.', 400, 'rgDistrict');
$a = find_or_create_area((int)$d['id'], $v['area']);
if (!$a) fail('Could not save that city or area. Try again.', 400, 'rgCity');

/* ------------------------------------------------------------------- write */
run('INSERT INTO users
       (role, name, initials, age, email, phone, password_hash, blood_group,
        district_id, area_id, lat, lng, last_donation_date, is_available, email_alerts, status)
     VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,1,1,?)',
    [$v['role'], $v['name'], initials_of($v['name']), $v['age'], $v['email'], $v['phone'],
     password_hash($v['password'], PASSWORD_DEFAULT), $v['group'],
     (int)$d['id'], (int)$a['id'], $a['lat'], $a['lng'], $v['last_donation'],
     /* a donor is 'active' straight away — the 90-day rule, not an approval
        queue, is what keeps ineligible people out of matches */
     'active']);

$id = (int)db()->lastInsertId();
log_activity($id, 'register', $v['role'], $v['email']);

$place = $a['name'] . ', ' . $d['name'] . ', ' . $v['state'];
$msg = $v['role'] === 'donor'
    ? 'Account created for ' . bg_disp($v['group']) . ' in ' . $place . '. Log in to see requests matching you.'
    : 'Account created. Log in to raise your first blood request.';

ok(['id' => $id, 'email' => $v['email'], 'message' => $msg]);
