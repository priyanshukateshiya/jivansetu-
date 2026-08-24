<?php
/* ============================================================================
   Requester profile  ·  requester-profile.php

   Photo, account details, password — and the three figures on the right, which
   are counts over this account's own requests rather than numbers typed into
   the page.
   ========================================================================== */

require __DIR__ . '/inc/app.php';
require __DIR__ . '/inc/layout.php';
require __DIR__ . '/inc/profile-actions.php';

$me = guard('requester');
$id = (int)$me['id'];

handle_profile_post($me, 'requester-profile.php');

$place = row(
    'SELECT d.name AS district, d.state, a.id AS area_id, a.name AS area
       FROM users u
  LEFT JOIN districts d ON d.id = u.district_id
  LEFT JOIN areas a     ON a.id = u.area_id
      WHERE u.id = ?', [$id]);

$raised    = (int)scalar('SELECT COUNT(*) FROM requests WHERE requester_id = ?', [$id]);
$fulfilled = (int)scalar("SELECT COUNT(*) FROM requests WHERE requester_id = ? AND status = 'fulfilled'", [$id]);
$openNow   = (int)scalar("SELECT COUNT(*) FROM requests WHERE requester_id = ? AND status = 'open'", [$id]);
$openMax   = setting_int('max_open_requests', 3);
$bad       = bad_field();

page_head('Requester profile — JivanSetu', 'req-profile');
app_open($me, 'requester-profile.php', 'Profile', 'Your account details');
?>

<div class="split">
  <div style="display:flex;flex-direction:column;gap:16px">

    <?php photo_card($me, 'requester-profile.php'); ?>

    <div class="card">
      <h3>Account details</h3>
      <form method="post" action="requester-profile.php">
        <?= csrf_field() ?>
        <input type="hidden" name="do" value="save">
        <div class="row r2" style="margin-top:16px">
          <div><label class="f" for="rp1">Full name</label>
            <input id="rp1" name="name" value="<?= e(old('name', $me['name'])) ?>"<?= $bad === 'name' ? ' autofocus' : '' ?>></div>
          <div><label class="f" for="rp2">Mobile number</label>
            <input id="rp2" name="phone" inputmode="numeric" value="<?= e(old('phone', $me['phone'])) ?>"<?= $bad === 'phone' ? ' autofocus' : '' ?>></div>
        </div>
        <div class="row r2" style="margin-top:16px">
          <div><label class="f" for="rp3">Email address</label>
            <input id="rp3" name="email" type="email" value="<?= e(old('email', $me['email'])) ?>"<?= $bad === 'email' ? ' autofocus' : '' ?>>
            <div class="hint">Where a donor's acceptance is emailed</div></div>
          <div><label class="f" for="rp4">Age</label>
            <input id="rp4" name="age" inputmode="numeric" value="<?= e(old('age', (string)$me['age'])) ?>"></div>
        </div>
        <div class="row r2" style="margin-top:16px">
          <div><label class="f" for="areaSel">City / area</label>
            <?= area_select('area_id', $place['area_id'] === null ? null : (int)$place['area_id']) ?>
            <div class="hint">Currently <?= e($place['area'] ?: 'not set') ?><?= $place['district'] ? ', ' . e($place['district']) : '' ?></div></div>
          <div></div>
        </div>
        <div style="margin-top:20px"><button class="btn sm">Save changes</button></div>
      </form>
    </div>

    <?php password_card('requester-profile.php'); ?>

  </div>

  <div class="grid" style="gap:16px">
    <div class="stat"><div class="v num"><?= n($raised) ?></div><div class="l">Requests raised</div></div>
    <div class="stat ok"><div class="v num"><?= n($fulfilled) ?></div><div class="l">Fulfilled</div></div>
    <div class="card" style="background:var(--soft);border-color:#E7CFCE">
      <h3 style="font-size:15px">Request limit</h3>
      <p class="sub" style="margin-top:6px">Up to <?= $openMax ?> open requests at a time — you have
        <?= $openNow ?> right now. The limit keeps the donor base from being flooded with duplicate appeals
        for the same patient.</p>
    </div>
  </div>
</div>

<?php app_close(); page_foot(); ?>
