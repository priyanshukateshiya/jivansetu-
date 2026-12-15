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

if (is_post()) {
    /* Every rule lives in api/_rules.php, shared with the endpoint, and it
       answers with all of its complaints at once rather than the first one it
       meets — which is what lets the form below show them together. */
    [$errors, $v] = validate_registration();
    if ($errors) page_fail_fields($errors);

    /* A district or area typed under "Other — not listed" becomes a row here,
       so somebody from a town we never seeded can register on day one and the
       list grows from real sign-ups. */
    $d = find_or_create_district($v['state'], $v['district']);
    if (!$d) page_fail_fields(['rgDistrict' => 'Could not save that district. Try again.']);
    $a = find_or_create_area((int)$d['id'], $v['area']);
    if (!$a) page_fail_fields(['rgCity' => 'Could not save that city or area. Try again.']);

    run('INSERT INTO users
           (role, name, initials, age, email, phone, password_hash, blood_group,
            district_id, area_id, lat, lng, last_donation_date, is_available, email_alerts, status)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,1,1,\'active\')',
        [$v['role'], $v['name'], initials_of($v['name']), $v['age'], $v['email'], $v['phone'],
         password_hash($v['password'], PASSWORD_DEFAULT), $v['group'],
         (int)$d['id'], (int)$a['id'], $a['lat'], $a['lng'], $v['last_donation']]);

    $id = (int)db()->lastInsertId();
    log_activity($id, 'register', $v['role'], $v['email']);

    $place = $a['name'] . ', ' . $d['name'] . ', ' . $v['state'];
    flash($v['role'] === 'donor'
        ? 'Account created for ' . bg_disp($v['group']) . ' in ' . $place . '. Log in to see requests matching you.'
        : 'Account created. Log in to raise your first blood request.');
    redirect('login.php');
}

/* ------------------------------------------------------------------ form */
$states   = array_column(rows('SELECT DISTINCT state FROM districts ORDER BY state'), 'state');
$role     = old('role', 'donor');
$stateSel = old('state', 'Gujarat');
$bad      = bad_field();
$minAge   = setting_int('donor_min_age', 18);
$maxAge   = setting_int('donor_max_age', 65);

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
      <!-- novalidate: js/app.js reports every field at once, which the browser's
           own one-bubble-at-a-time popups would interrupt. The constraints stay
           on the inputs — they describe the field to assistive tech, and
           api/_rules.php is what actually decides. -->
      <form class="loginbox" style="width:min(560px,100%)" method="post" action="register.php" novalidate
            data-minage="<?= (int)$minAge ?>" data-maxage="<?= (int)$maxAge ?>">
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
            <input id="rgName" name="name" required minlength="2" maxlength="120" placeholder="Rahul Vyas"
                   value="<?= e(old('name')) ?>"<?= err_attrs('rgName') ?><?= $bad === 'rgName' ? ' autofocus' : '' ?>>
            <?= err_slot('rgName') ?></div>
          <div><label class="f" for="rgAge">Age</label>
            <input id="rgAge" name="age" required inputmode="numeric" pattern="[0-9]{1,3}" maxlength="3"
                   title="Your age in years" placeholder="24"
                   value="<?= e(old('age')) ?>"<?= err_attrs('rgAge') ?><?= $bad === 'rgAge' ? ' autofocus' : '' ?>>
            <?= err_slot('rgAge') ?>
            <div class="hint" data-donoronly>Donors must be <?= (int)$minAge ?>-<?= (int)$maxAge ?> years old</div></div>
        </div>

        <div class="row r2" style="margin-top:18px">
          <div><label class="f" for="rgEmail">Email address</label>
            <input id="rgEmail" name="email" type="email" required maxlength="190" placeholder="you@example.com"
                   value="<?= e(old('email')) ?>"<?= err_attrs('rgEmail') ?><?= $bad === 'rgEmail' ? ' autofocus' : '' ?>>
            <?= err_slot('rgEmail') ?></div>
          <div><label class="f" for="rgPhone">Mobile number</label>
            <input id="rgPhone" name="phone" required inputmode="numeric" maxlength="15"
                   title="10 digits, starting with 6, 7, 8 or 9" placeholder="9714189844"
                   value="<?= e(old('phone')) ?>"<?= err_attrs('rgPhone') ?><?= $bad === 'rgPhone' ? ' autofocus' : '' ?>>
            <?= err_slot('rgPhone') ?>
            <div class="hint" data-phonehint>Shared with a family only after you accept a request</div></div>
        </div>

        <div style="margin-top:18px" data-donoronly>
          <label class="f">Blood group</label>
          <?= chip_row('group', old('group', 'B+')) ?>
          <?= err_slot('rgGroup') ?>
        </div>

        <div class="row r2" style="margin-top:18px">
          <div><label class="f" for="rgState">State</label>
            <select id="rgState" name="state" required<?= err_attrs('rgState') ?>>
              <?php foreach ($states as $s): ?>
                <option<?= $s === $stateSel ? ' selected' : '' ?>><?= e($s) ?></option>
              <?php endforeach; ?>
            </select>
            <?= err_slot('rgState') ?>
            <div class="hint">Districts and areas load for the state you pick</div></div>
          <div><label class="f" for="rgDistrict">District</label>
            <select id="rgDistrict" name="district" required data-selected="<?= e(old('district')) ?>"<?= err_attrs('rgDistrict') ?>>
              <option value="">Loading districts…</option>
            </select>
            <input id="rgDistrictOther" name="district_other" placeholder="Type your district" maxlength="80"
                   disabled style="display:none;margin-top:8px" value="<?= e(old('district_other')) ?>"<?= err_attrs('rgDistrict') ?>>
            <?= err_slot('rgDistrict') ?></div>
        </div>

        <div class="row r2" style="margin-top:18px">
          <div><label class="f" for="rgCity">City / area</label>
            <select id="rgCity" name="area" required data-selected="<?= e(old('area')) ?>"<?= err_attrs('rgCity') ?>>
              <option value="">Pick a district first</option>
            </select>
            <input id="rgAreaOther" name="area_other" placeholder="Type your city or area" maxlength="120"
                   disabled style="display:none;margin-top:8px" value="<?= e(old('area_other')) ?>"<?= err_attrs('rgCity') ?>>
            <?= err_slot('rgCity') ?>
            <div class="hint">Sets the coordinates used to measure distance from a hospital</div></div>
          <div data-donoronly><label class="f" for="rgLast">Last donation date</label>
            <input id="rgLast" name="lastDonation" maxlength="40" placeholder="12 Jul 2026 — leave blank if never"
                   value="<?= e(old('lastDonation')) ?>"<?= err_attrs('rgLast') ?><?= $bad === 'rgLast' ? ' autofocus' : '' ?>>
            <?= err_slot('rgLast') ?>
            <div class="hint">Used for the <?= setting_int('donation_interval_days', 90) ?>-day eligibility check</div></div>
        </div>

        <div class="row r2" style="margin-top:18px">
          <div><label class="f" for="rgPass">Password</label>
            <input id="rgPass" name="password" type="password" required minlength="6" maxlength="72"
                   placeholder="At least 6 characters" autocomplete="new-password"<?= err_attrs('rgPass') ?>>
            <?= err_slot('rgPass') ?></div>
          <div><label class="f" for="rgPass2">Confirm password</label>
            <input id="rgPass2" name="password2" type="password" required minlength="6" maxlength="72"
                   placeholder="Re-enter password" autocomplete="new-password"<?= err_attrs('rgPass2') ?>>
            <?= err_slot('rgPass2') ?></div>
        </div>

        <label class="consent" style="margin-top:20px">
          <input type="checkbox" name="terms" value="1" id="rgTerms" required<?= err_attrs('rgTerms') ?><?= old('terms') ? ' checked' : '' ?>>
          <span>I confirm the details above are correct and I agree to be contacted about matching blood requests near me.</span>
        </label>
        <?= err_slot('rgTerms') ?>

        <button class="btn" style="width:100%;margin-top:20px" data-busy="Creating your account…">Create account</button>
        <div class="swap">Already have an account? <button type="button" data-href="login.php">Log in</button></div>
      </form>
    </div>
  </div>
</section>

<?php page_foot(); ?>
