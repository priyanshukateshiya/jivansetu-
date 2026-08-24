<?php
/* ============================================================================
   POST api/register.php

   Creates a donor or a requester. Administrator accounts are deliberately not
   creatable here — that is the promise the register screen makes, and it is
   enforced on the server, not by hiding a radio button.

   Every rule the browser checks is re-checked here. Client-side validation is
   for the user's benefit; this is the one that counts.
   ========================================================================== */

require_once __DIR__ . '/_bootstrap.php';
require_post();

$role = field('role', 'donor');
if (!in_array($role, ['donor', 'requester'], true)) {
    fail('Choose whether you are registering as a donor or a requester.', 400, 'role');
}

$name = field('name');
if ($name === '' || mb_strlen($name) < 2) fail('Please enter your full name.', 400, 'rgName');
if (mb_strlen($name) > 120)               fail('That name is too long.', 400, 'rgName');

$age = field('age');
if (!preg_match('/^\d{1,3}$/', $age)) fail('Please enter your age in years.', 400, 'rgAge');
$age = (int)$age;

$minAge = setting_int('donor_min_age', 18);
$maxAge = setting_int('donor_max_age', 65);
if ($role === 'donor' && ($age < $minAge || $age > $maxAge)) {
    fail("Donors must be between {$minAge} and {$maxAge} years old.", 400, 'rgAge');
}
if ($age < 1 || $age > 120) fail('Please enter a real age.', 400, 'rgAge');

$email = mb_strtolower(field('email'));
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    fail('Please enter a valid email address — alerts are sent here.', 400, 'rgEmail');
}

$phone = preg_replace('/\D/', '', field('phone'));
if (strlen($phone) !== 10) fail('Please enter a 10-digit mobile number.', 400, 'rgPhone');

$pass  = (string)(input()['password']  ?? '');
$pass2 = (string)(input()['password2'] ?? $pass);
if (strlen($pass) < 6)  fail('Password must be at least 6 characters.', 400, 'rgPass');
if ($pass !== $pass2)   fail('The two passwords do not match.', 400, 'rgPass2');

if (empty(input()['terms'])) {
    fail('Please tick the confirmation box to continue.', 400, 'rgTerms');
}

/* ------------------------------------------------------------ blood group */
$group = null;
if ($role === 'donor') {
    $group = bg_norm(field('group', 'B+'));
    if (!bg_valid($group)) fail('Please pick your blood group.', 400, 'rgGroup');
}

/* ---------------------------------------------------------------- location
   A district or area typed under "Other — not listed" is created here, so a
   user from a town we never seeded can register on day one. */
$stateName = field('state');
$district  = field('district');
$area      = field('area');
if ($stateName === '') fail('Please pick your state.', 400, 'rgState');
if ($district === '')  fail('Please type your district.', 400, 'rgDistrictOther');
if ($area === '')      fail('Please type your city or area.', 400, 'rgAreaOther');

$d = find_or_create_district($stateName, $district);
if (!$d) fail('Could not save that district. Try again.', 400, 'rgDistrict');
$a = find_or_create_area((int)$d['id'], $area);
if (!$a) fail('Could not save that city or area. Try again.', 400, 'rgCity');

/* ------------------------------------------------------- last donation date
   The form accepts free text ("12 Jul 2026"), because asking for a date picker
   at a hospital counter is not realistic. Anything strtotime understands works;
   blank means never donated. */
$lastDonation = null;
$lastRaw = field('lastDonation');
if ($role === 'donor' && $lastRaw !== '') {
    $ts = strtotime($lastRaw);
    if ($ts === false) {
        fail('Could not read that donation date. Try a form like "12 Jul 2026", or leave it blank.', 400, 'rgLast');
    }
    if ($ts > time()) fail('The last donation date cannot be in the future.', 400, 'rgLast');
    $lastDonation = date('Y-m-d', $ts);
}

/* ------------------------------------------------------------------- write */
if (scalar('SELECT id FROM users WHERE email = ?', [$email])) {
    fail('An account with that email already exists. Try logging in instead.', 409, 'rgEmail');
}

run('INSERT INTO users
       (role, name, initials, age, email, phone, password_hash, blood_group,
        district_id, area_id, lat, lng, last_donation_date, is_available, email_alerts, status)
     VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,1,1,?)',
    [$role, $name, initials_of($name), $age, $email, $phone,
     password_hash($pass, PASSWORD_DEFAULT), $group,
     (int)$d['id'], (int)$a['id'], $a['lat'], $a['lng'], $lastDonation,
     /* a donor is 'active' straight away — the 90-day rule, not an approval
        queue, is what keeps ineligible people out of matches */
     'active']);

$id = (int)db()->lastInsertId();
log_activity($id, 'register', $role, $email);

$place = $a['name'] . ', ' . $d['name'] . ', ' . $stateName;
$msg = $role === 'donor'
    ? 'Account created for ' . bg_disp($group) . ' in ' . $place . '. Log in to see requests matching you.'
    : 'Account created. Log in to raise your first blood request.';

ok(['id' => $id, 'email' => $email, 'message' => $msg]);
