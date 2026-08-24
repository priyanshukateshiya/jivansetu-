<?php
/* ============================================================================
   Donor profile  ·  donor-profile.php

   The blood group is shown, not offered. A donor who could change their own
   verified group would walk straight into every match in the city, so
   correcting it is an administrator's job (admin-donors.php) and it is logged.
   That restriction is enforced in inc/profile-actions.php, not by leaving the
   field out of this form.
   ========================================================================== */

require __DIR__ . '/inc/app.php';
require __DIR__ . '/inc/layout.php';
require __DIR__ . '/inc/profile-actions.php';

$me = guard('donor');
$id = (int)$me['id'];
$interval = setting_int('donation_interval_days', 90);

handle_profile_post($me, 'donor-profile.php');

$place = row(
    'SELECT d.name AS district, d.state, a.id AS area_id, a.name AS area
       FROM users u
  LEFT JOIN districts d ON d.id = u.district_id
  LEFT JOIN areas a     ON a.id = u.area_id
      WHERE u.id = ?', [$id]);

$donations = (int)scalar("SELECT COUNT(*) FROM donations WHERE donor_id = ? AND status = 'verified'", [$id]);
$accepted  = (int)scalar("SELECT COUNT(*) FROM request_donors WHERE donor_id = ? AND status = 'accepted'", [$id]);
$daysLeft  = lock_days_left($me['last_donation_date']);
$bad       = bad_field();

page_head('Donor profile — JivanSetu', 'donor-profile');
app_open($me, 'donor-profile.php', 'Profile', 'Your donor details and location');
?>

<div class="split">
  <div style="display:flex;flex-direction:column;gap:16px">

    <?php photo_card($me, 'donor-profile.php'); ?>

    <div class="card">
      <h3>Donor details</h3>
      <form method="post" action="donor-profile.php">
        <?= csrf_field() ?>
        <input type="hidden" name="do" value="save">
        <div class="row r2" style="margin-top:16px">
          <div><label class="f" for="dp1">Full name</label>
            <input id="dp1" name="name" value="<?= e(old('name', $me['name'])) ?>"<?= $bad === 'name' ? ' autofocus' : '' ?>></div>
          <div><label class="f" for="dp2">Mobile number</label>
            <input id="dp2" name="phone" inputmode="numeric" value="<?= e(old('phone', $me['phone'])) ?>"<?= $bad === 'phone' ? ' autofocus' : '' ?>>
            <div class="hint">Reaches a family only after you accept their request</div></div>
        </div>
        <div class="row r2" style="margin-top:16px">
          <div><label class="f" for="dp3">Email address</label>
            <input id="dp3" name="email" type="email" value="<?= e(old('email', $me['email'])) ?>"<?= $bad === 'email' ? ' autofocus' : '' ?>></div>
          <div><label class="f" for="dp4">Age</label>
            <input id="dp4" name="age" inputmode="numeric" value="<?= e(old('age', (string)$me['age'])) ?>"<?= $bad === 'age' ? ' autofocus' : '' ?>>
            <div class="hint">Donors must be <?= setting_int('donor_min_age', 18) ?>–<?= setting_int('donor_max_age', 65) ?></div></div>
        </div>

        <div style="margin-top:18px">
          <label class="f">Blood group</label>
          <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap">
            <span class="chip" aria-pressed="true" style="background:var(--red);color:#fff;border-color:var(--red)">
              <?= e(bg_disp($me['blood_group'])) ?></span>
            <span class="tag ok">Verified by admin</span>
            <span class="sub">Locked — contact the administrator to correct it.</span>
          </div>
        </div>

        <div class="row r2" style="margin-top:18px">
          <div><label class="f" for="areaSel">City / area</label>
            <?= area_select('area_id', $place['area_id'] === null ? null : (int)$place['area_id']) ?>
            <div class="hint">Currently <?= e($place['area'] ?: 'not set') ?><?= $place['district'] ? ', ' . e($place['district']) : '' ?></div></div>
          <div><label class="f">Last verified donation</label>
            <input value="<?= e(date_or($me['last_donation_date'])) ?>" disabled>
            <div class="hint">Only a verified donation writes this date</div></div>
        </div>

        <p class="sub" style="margin-top:10px">Your area sets the coordinates every distance is measured from.
          Moving is used from the next request onwards; requests already sent keep the distance they were matched at.</p>
        <div style="margin-top:18px"><button class="btn sm">Save changes</button></div>
      </form>
    </div>

    <?php password_card('donor-profile.php'); ?>

  </div>

  <div class="grid" style="gap:16px">
    <div class="card" style="background:var(--soft);border-color:#E7CFCE">
      <h3 style="font-size:15px">Who sees this</h3>
      <p class="sub" style="margin-top:6px">Your name and blood group are never listed publicly. Your number
        reaches a requester only after you accept their request — nothing else in the system releases it.</p>
    </div>
    <div class="stat"><div class="v num"><?= n($donations) ?></div><div class="l">Donations recorded</div></div>
    <div class="stat ok"><div class="v num"><?= n($accepted) ?></div><div class="l">Requests accepted</div></div>
    <?php if ($daysLeft > 0): ?>
      <div class="stat wait"><div class="v num"><?= $daysLeft ?></div><div class="l">Days until eligible</div></div>
    <?php else: ?>
      <div class="stat ok"><div class="v">Eligible</div><div class="l">Past the <?= $interval ?>-day gap</div></div>
    <?php endif; ?>
  </div>
</div>

<?php app_close(); page_foot(); ?>
