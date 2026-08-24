<?php
/* ============================================================================
   Register  ·  register.php   (was register.html)

   Creates a donor or a requester. Administrator accounts are deliberately not
   creatable here — that is the promise the screen makes, and it is enforced by
   this file, not by hiding a radio button.

   Every rule the browser checks is re-checked here. Client-side validation is
   for the user's benefit; this is the one that counts.

   A district or area typed under "Other — not listed" is created on the spot,
   so somebody from a town we never seeded can register on day one and the list
   grows from real sign-ups.
   ========================================================================== */

require __DIR__ . '/inc/app.php';
require __DIR__ . '/inc/layout.php';

if ($me = current_user()) redirect(home_url($me['role']));

/* The "Other — not listed" option posts this, never its label. A sentinel made
   of an em dash would have to survive the browser's encoding, the form post and
   a string compare intact before a user from an unseeded town could sign up. */
const OTHER_PLACE = '__other__';

if (is_post()) {
    $role = field('role', 'donor');
    if (!in_array($role, ['donor', 'requester'], true)) {
        fail('Choose whether you are registering as a donor or a requester.', 400, 'role');
    }

    $name = field('name');
    if ($name === '' || mb_strlen($name) < 2) fail('Please enter your full name.', 400, 'rgName');
    if (mb_strlen($name) > 120)               fail('That name is too long.', 400, 'rgName');

    $ageRaw = field('age');
    if (!preg_match('/^\d{1,3}$/', $ageRaw)) fail('Please enter your age in years.', 400, 'rgAge');
    $age = (int)$ageRaw;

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

    $pass  = (string)($_POST['password'] ?? '');
    $pass2 = (string)($_POST['password2'] ?? '');
    if (strlen($pass) < 6) fail('Password must be at least 6 characters.', 400, 'rgPass');
    if ($pass !== $pass2)  fail('The two passwords do not match.', 400, 'rgPass2');

    if (empty($_POST['terms'])) fail('Please tick the confirmation box to continue.', 400, 'rgTerms');

    /* ---------------------------------------------------------- blood group */
    $group = null;
    if ($role === 'donor') {
        $group = bg_norm(field('group', 'B+'));
        if (!bg_valid($group)) fail('Please pick your blood group.', 400, 'rgGroup');
    }

    /* ------------------------------------------------------------- location */
    $stateName = field('state');
    $district  = field('district');
    $area      = field('area');
    if ($district === OTHER_PLACE || $district === '') $district = field('district_other');
    if ($area === OTHER_PLACE || $area === '')         $area     = field('area_other');

    if ($stateName === '') fail('Please pick your state.', 400, 'rgState');
    if ($district === '')  fail('Please type your district.', 400, 'rgDistrictOther');
    if ($area === '')      fail('Please type your city or area.', 400, 'rgAreaOther');

    $d = find_or_create_district($stateName, $district);
    if (!$d) fail('Could not save that district. Try again.', 400, 'rgDistrict');
    $a = find_or_create_area((int)$d['id'], $area);
    if (!$a) fail('Could not save that city or area. Try again.', 400, 'rgCity');

    /* --------------------------------------------------- last donation date
       Free text, because asking for a date picker at a hospital counter is not
       realistic. Anything strtotime understands works; blank means never. */
    $lastDonation = null;
    $lastRaw = field('lastDonation');
    if ($role === 'donor' && $lastRaw !== '') {
        $ts = strtotime($lastRaw);
        if ($ts === false) {
            fail('Could not read that donation date. Try a form like “12 Jul 2026”, or leave it blank.', 400, 'rgLast');
        }
        if ($ts > time()) fail('The last donation date cannot be in the future.', 400, 'rgLast');
        $lastDonation = date('Y-m-d', $ts);
    }

    /* ------------------------------------------------------------- write */
    if (scalar('SELECT id FROM users WHERE email = ?', [$email])) {
        fail('An account with that email already exists. Try logging in instead.', 409, 'rgEmail');
    }

    run('INSERT INTO users
           (role, name, initials, age, email, phone, password_hash, blood_group,
            district_id, area_id, lat, lng, last_donation_date, is_available, email_alerts, status)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,1,1,\'active\')',
        [$role, $name, initials_of($name), $age, $email, $phone,
         password_hash($pass, PASSWORD_DEFAULT), $group,
         (int)$d['id'], (int)$a['id'], $a['lat'], $a['lng'], $lastDonation]);

    $id = (int)db()->lastInsertId();
    log_activity($id, 'register', $role, $email);

    $place = $a['name'] . ', ' . $d['name'] . ', ' . $stateName;
    flash($role === 'donor'
        ? 'Account created for ' . bg_disp($group) . ' in ' . $place . '. Log in to see requests matching you.'
        : 'Account created. Log in to raise your first blood request.');
    redirect('login.php');
}

/* ------------------------------------------------------------------ form */
$states   = array_column(rows('SELECT DISTINCT state FROM districts ORDER BY state'), 'state');
$role     = old('role', 'donor');
$stateSel = old('state', 'Gujarat');
$bad      = bad_field();

page_head('Register — JivanSetu', 'register');
?>

<section class="screen">
  <div class="login">
    <div class="l">
      <h1>Create your account</h1>
      <p style="font-size:16px;color:#F3D3D2;margin:0">One account, two ways to help — donate blood, or raise a request for a patient.</p>
      <ul>
        <li>Takes under a minute, no documents needed</li>
        <li>Your number is never listed publicly</li>
        <li>Donors are matched automatically, you are never spammed</li>
        <li>You can pause your availability at any time</li>
      </ul>
      <p style="margin-top:44px;font-size:12.5px;color:#E0AFAE">RK University, Rajkot &nbsp;•&nbsp; 2026-27</p>
    </div>

    <div class="r">
      <form class="loginbox" style="width:min(560px,100%)" method="post" action="register.php">
        <?= csrf_field() ?>
        <h2>Register</h2>
        <p class="sub" style="margin:6px 0 22px">Fill in your details to join the network.</p>

        <label class="f">I want to register as</label>
        <div class="urg two" data-urg="role">
          <button type="button" data-val="donor" aria-pressed="<?= $role === 'donor' ? 'true' : 'false' ?>">
            <div class="u">Donor</div><div class="s">I want to give blood</div></button>
          <button type="button" data-val="requester" aria-pressed="<?= $role === 'requester' ? 'true' : 'false' ?>">
            <div class="u">Requester</div><div class="s">I need blood for a patient</div></button>
        </div>
        <input type="hidden" name="role" value="<?= e($role) ?>">
        <div class="hint" style="margin-top:8px">Administrator accounts are not open for sign-up — they are created
          directly in the database, so nobody can grant themselves verification rights.</div>

        <div class="row r2" style="margin-top:18px">
          <div><label class="f" for="rgName">Full name</label>
            <input id="rgName" name="name" placeholder="Rahul Vyas" value="<?= e(old('name')) ?>"<?= $bad === 'rgName' ? ' autofocus' : '' ?>></div>
          <div><label class="f" for="rgAge">Age</label>
            <input id="rgAge" name="age" placeholder="24" inputmode="numeric" value="<?= e(old('age')) ?>"<?= $bad === 'rgAge' ? ' autofocus' : '' ?>></div>
        </div>

        <div class="row r2" style="margin-top:18px">
          <div><label class="f" for="rgEmail">Email address</label>
            <input id="rgEmail" name="email" type="email" placeholder="you@example.com" value="<?= e(old('email')) ?>"<?= $bad === 'rgEmail' ? ' autofocus' : '' ?>></div>
          <div><label class="f" for="rgPhone">Mobile number</label>
            <input id="rgPhone" name="phone" inputmode="numeric" placeholder="9714189844" value="<?= e(old('phone')) ?>"<?= $bad === 'rgPhone' ? ' autofocus' : '' ?>>
            <div class="hint" data-phonehint>Shared with a family only after you accept a request</div></div>
        </div>

        <div style="margin-top:18px" data-donoronly>
          <label class="f">Blood group</label>
          <?= chip_row('group', old('group', 'B+')) ?>
        </div>

        <div class="row r2" style="margin-top:18px">
          <div><label class="f" for="rgState">State</label>
            <select id="rgState" name="state">
              <?php foreach ($states as $s): ?>
                <option<?= $s === $stateSel ? ' selected' : '' ?>><?= e($s) ?></option>
              <?php endforeach; ?>
            </select>
            <div class="hint">Districts and areas load for the state you pick</div></div>
          <div><label class="f" for="rgDistrict">District</label>
            <select id="rgDistrict" name="district" data-selected="<?= e(old('district')) ?>">
              <option value="">Loading districts…</option>
            </select>
            <input id="rgDistrictOther" name="district_other" placeholder="Type your district"
                   style="display:none;margin-top:8px" value="<?= e(old('district_other')) ?>"></div>
        </div>

        <div class="row r2" style="margin-top:18px">
          <div><label class="f" for="rgCity">City / area</label>
            <select id="rgCity" name="area" data-selected="<?= e(old('area')) ?>">
              <option value="">Pick a district first</option>
            </select>
            <input id="rgAreaOther" name="area_other" placeholder="Type your city or area"
                   style="display:none;margin-top:8px" value="<?= e(old('area_other')) ?>">
            <div class="hint">Sets the coordinates used to measure distance from a hospital</div></div>
          <div data-donoronly><label class="f" for="rgLast">Last donation date</label>
            <input id="rgLast" name="lastDonation" placeholder="12 Jul 2026 — leave blank if never"
                   value="<?= e(old('lastDonation')) ?>"<?= $bad === 'rgLast' ? ' autofocus' : '' ?>>
            <div class="hint">Used for the <?= setting_int('donation_interval_days', 90) ?>-day eligibility check</div></div>
        </div>

        <div class="row r2" style="margin-top:18px">
          <div><label class="f" for="rgPass">Password</label>
            <input id="rgPass" name="password" type="password" placeholder="At least 6 characters" autocomplete="new-password"></div>
          <div><label class="f" for="rgPass2">Confirm password</label>
            <input id="rgPass2" name="password2" type="password" placeholder="Re-enter password" autocomplete="new-password"></div>
        </div>

        <label class="consent" style="margin-top:20px">
          <input type="checkbox" name="terms" value="1" id="rgTerms"<?= old('terms') ? ' checked' : '' ?>>
          <span>I confirm the details above are correct and I agree to be contacted about matching blood requests near me.</span>
        </label>

        <button class="btn" style="width:100%;margin-top:20px" data-busy="Creating your account…">Create account</button>
        <div class="swap">Already have an account? <button type="button" data-href="login.php">Log in</button></div>
      </form>
    </div>
  </div>
</section>

<?php page_foot(); ?>
