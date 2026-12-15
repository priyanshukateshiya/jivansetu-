<?php
/* ============================================================================
   api/_rules.php  ·  the register screen's rule book

   One copy of every registration rule, read by both the page (register.php)
   and the endpoint (api/register.php). They used to keep a copy each, which is
   how the endpoint came to create a district literally named "__other__" while
   the page handled the sentinel properly. A rule written here cannot drift.

   validate_registration() answers with every complaint it has at once, keyed
   by the id of the input at fault, instead of stopping at the first. That is
   what lets the form show all of its errors together rather than one per round
   trip. The checks in js/app.js mirror this list for the person's benefit;
   this is the copy that decides.
   ========================================================================== */

/* The "Other — not listed" option posts this, never its label. A sentinel made
   of an em dash would have to survive the browser's encoding, the form post and
   a string compare intact before a user from an unseeded town could sign up. */
const OTHER_PLACE = '__other__';

/* Named, because api/register.php answers 409 for this one rule and 400 for
   the rest — a taken email is a conflict, not a malformed field. */
const EMAIL_TAKEN = 'An account with that email already exists. Try logging in instead.';

/**
 * Every rule the register form enforces, applied to the current request.
 *
 * @return array{0: array<string,string>, 1: array<string,mixed>}
 *         [0] complaints keyed by input id, in the order the form reads;
 *         [1] the cleaned values, ready to write once [0] is empty.
 */
function validate_registration(): array
{
    $err = [];

    /* ------------------------------------------------------------- role */
    $role = field('role', 'donor');
    if (!in_array($role, ['donor', 'requester'], true)) {
        $err['role'] = 'Choose whether you are registering as a donor or a requester.';
        $role = 'donor';                 // so the donor rules below still run
    }
    $donor = $role === 'donor';

    /* ------------------------------------------------------------- name */
    $name = field('name');
    if ($name === '' || mb_strlen($name) < 2) {
        $err['rgName'] = 'Please enter your full name.';
    } elseif (mb_strlen($name) > 120) {
        $err['rgName'] = 'That name is too long.';
    } elseif (!preg_match('/^[\p{L}][\p{L}\p{M}.\'\- ]*$/u', $name)) {
        $err['rgName'] = 'A name holds letters, spaces, apostrophes and hyphens — nothing else.';
    }

    /* -------------------------------------------------------------- age */
    $minAge = setting_int('donor_min_age', 18);
    $maxAge = setting_int('donor_max_age', 65);
    $ageRaw = field('age');
    $age    = null;
    if (!preg_match('/^\d{1,3}$/', $ageRaw)) {
        $err['rgAge'] = 'Please enter your age in years.';
    } else {
        $age = (int)$ageRaw;
        if ($age < 1 || $age > 120) {
            $err['rgAge'] = 'Please enter a real age.';
        } elseif ($donor && ($age < $minAge || $age > $maxAge)) {
            $err['rgAge'] = "Donors must be between {$minAge} and {$maxAge} years old.";
        }
    }

    /* ------------------------------------------------------------ email */
    $email = mb_strtolower(field('email'));
    if ($email === '') {
        $err['rgEmail'] = 'Please enter your email address.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $err['rgEmail'] = 'Please enter a valid email address.';
    } elseif (mb_strlen($email) > 190) {         // users.email is VARCHAR(190)
        $err['rgEmail'] = 'That email address is too long.';
    } elseif (scalar('SELECT id FROM users WHERE email = ?', [$email])) {
        $err['rgEmail'] = EMAIL_TAKEN;
    }

    /* ------------------------------------------------------------ phone */
    $phone = preg_replace('/\D/', '', field('phone'));
    if ($phone === '') {
        $err['rgPhone'] = 'Please enter your mobile number.';
    } elseif (!preg_match('/^[6-9]\d{9}$/', $phone)) {
        $err['rgPhone'] = 'Please enter a 10-digit mobile number starting with 6, 7, 8 or 9.';
    }

    /* ------------------------------------------------------- blood group */
    $group = null;
    if ($donor) {
        $group = bg_norm(field('group'));
        if (!bg_valid($group)) {
            $err['rgGroup'] = 'Please select your blood group.';
            $group = null;
        }
    }

    /* ---------------------------------------------------------- location
       A district or area typed under "Other — not listed" is created by the
       caller once these rules pass, so somebody from a town we never seeded
       can register on day one. The complaint sits on the select either way:
       both controls are on screen together, and that is where the eye goes. */
    $stateName = field('state');
    $district  = field('district');
    $area      = field('area');

    /* Typed rather than picked: "Other" chosen in the list — or, for the area,
       a district so new it has no areas yet, which turns the area into text.
       Telling somebody who chose "Other" to "select" a district would send
       them back to the list they just left. */
    $typedDistrict = $district === OTHER_PLACE;
    $typedArea     = $area === OTHER_PLACE || $typedDistrict;

    if ($district === OTHER_PLACE || $district === '') $district = field('district_other');
    if ($area === OTHER_PLACE || $area === '')         $area     = field('area_other');

    /* the sentinel means "not listed" — it is never a place, even when typed */
    if (strcasecmp($district, OTHER_PLACE) === 0) $district = '';
    if (strcasecmp($area, OTHER_PLACE) === 0)     $area     = '';

    /* A state is picked from the list, never typed, so it has to be one the
       list holds. Keeping the stored spelling also stops "gujarat" from
       quietly founding a second Gujarat. */
    if ($stateName === '') {
        $err['rgState'] = 'Please select your state.';
    } elseif (($known = scalar('SELECT state FROM districts WHERE state = ? LIMIT 1', [$stateName])) === null) {
        $err['rgState'] = 'Please select your state from the list.';
    } else {
        $stateName = (string)$known;
    }

    if ($district === '') {
        $err['rgDistrict'] = $typedDistrict ? 'Please type your district.' : 'Please select your district.';
    } elseif (mb_strlen($district) > 80) {       // districts.name is VARCHAR(80)
        $err['rgDistrict'] = 'That district name is too long.';
    }

    if ($area === '') {
        $err['rgCity'] = $typedArea ? 'Please type your city or area.' : 'Please select your city or area.';
    } elseif (mb_strlen($area) > 120) {          // areas.name is VARCHAR(120)
        $err['rgCity'] = 'That city or area name is too long.';
    }

    /* ------------------------------------------------- last donation date
       Free text, because asking for a date picker at a hospital counter is not
       realistic. Anything strtotime understands works; blank means never. */
    $lastDonation = null;
    $lastRaw = field('lastDonation');
    if ($donor && $lastRaw !== '') {
        $ts = strtotime($lastRaw);
        if ($ts === false) {
            $err['rgLast'] = 'Could not read that donation date. Try a form like “12 Jul 2026”, or leave it blank.';
        } elseif ($ts > time()) {
            $err['rgLast'] = 'The last donation date cannot be in the future.';
        } elseif ($ts < strtotime('-60 years')) {
            $err['rgLast'] = 'That donation date is too far back to be right — please check it.';
        } else {
            $lastDonation = date('Y-m-d', $ts);
        }
    }

    /* --------------------------------------------------------- password */
    $pass  = raw_password('password');
    $pass2 = input()['password2'] ?? null;
    $pass2 = $pass2 === null ? $pass : raw_password('password2');
    if ($pass === '') {
        $err['rgPass'] = 'Please enter your password.';
    } elseif (strlen($pass) < 6) {
        $err['rgPass'] = 'Password must be at least 6 characters.';
    } elseif (strlen($pass) > 72) {
        /* bcrypt reads no further than 72 bytes, so a longer password would
           quietly be the same as its first 72. Bytes, not letters: a password
           outside English reaches the limit sooner, so the message says
           "shorten" rather than promising a number of characters. */
        $err['rgPass'] = 'That password is too long. Please shorten it.';
    }
    if ($pass2 === '') {
        $err['rgPass2'] = 'Please confirm your password.';
    } elseif ($pass !== $pass2) {
        $err['rgPass2'] = 'The two passwords do not match.';
    }

    /* ---------------------------------------------------------- consent */
    if (empty(input()['terms'])) {
        $err['rgTerms'] = 'Please tick the confirmation box to continue.';
    }

    return [$err, [
        'role'          => $role,
        'name'          => $name,
        'age'           => $age,
        'email'         => $email,
        'phone'         => $phone,
        'group'         => $group,
        'state'         => $stateName,
        'district'      => $district,
        'area'          => $area,
        'last_donation' => $lastDonation,
        'password'      => $pass,
    ]];
}

/**
 * The log-in form's rules: an email that could be an address, and a password
 * that is not empty. Whether the two belong to an account is the caller's
 * question — it needs the database and a deliberate delay, and the answer must
 * not say which of the two was wrong.
 *
 * @return array{0: array<string,string>, 1: array<string,string>}
 */
function validate_login(): array
{
    $err = [];

    $email = mb_strtolower(field('email'));
    if ($email === '') {
        $err['lu'] = 'Please enter your email address.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $err['lu'] = 'Please enter a valid email address.';
    }

    $pass = raw_password('password');
    if ($pass === '') $err['lp'] = 'Please enter your password.';

    return [$err, ['email' => $email, 'password' => $pass]];
}

/** A password exactly as typed: field() would trim it, which would quietly
    change it, and anything that is not a plain value counts as nothing. */
function raw_password(string $name): string
{
    $v = input()[$name] ?? '';
    return is_scalar($v) ? (string)$v : '';
}
