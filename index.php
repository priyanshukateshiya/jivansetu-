<?php
/* ============================================================================
   Home  ·  index.php   (was index.html)

   The four tiles used to be typed into the markup. Every one of them is now a
   COUNT over the live tables, so the home page cannot claim 2,480 donors while
   the donor register shows 803.
   ========================================================================== */

require __DIR__ . '/inc/app.php';
require __DIR__ . '/inc/layout.php';

$donors    = (int)scalar("SELECT COUNT(*) FROM users WHERE role = 'donor'");
$fulfilled = (int)scalar("SELECT COUNT(*) FROM requests WHERE status = 'fulfilled'");
$cities    = (int)scalar("SELECT COUNT(DISTINCT district_id) FROM users WHERE role = 'donor' AND district_id IS NOT NULL");

/* minutes to the first answer on each request that got one, averaged */
$avgFirst = scalar(
    "SELECT AVG(t.m) FROM (
        SELECT MIN(TIMESTAMPDIFF(MINUTE, rd.sent_at, rd.responded_at)) AS m
          FROM request_donors rd WHERE rd.responded_at IS NOT NULL
      GROUP BY rd.request_id) t");

$interval = setting_int('donation_interval_days', 90);

page_head('JivanSetu — Home', 'home');
public_nav('home');
?>

<section class="screen">
  <div class="hero home">
    <h1>Right donor. Right time.</h1>
    <p>JivanSetu checks every blood request against compatibility, distance, eligibility and availability — then alerts only the donors who qualify.</p>
    <div class="cta">
      <button class="btn" data-href="raise-request.php">Need blood now</button>
      <button class="btn ghost" data-href="register.php">Become a donor</button>
    </div>
    <p class="fine">Donors are never contacted during their <?= $interval ?>-day rest period.</p>
    <svg class="art" viewBox="0 0 700 700" aria-hidden="true">
      <path d="M350 70 C350 70 560 320 560 445 A210 210 0 1 1 140 445 C140 320 350 70 350 70 Z" fill="#961A18"/>
      <path d="M350 545 c-15 0 -95 -62 -95 -125 a52 52 0 0 1 95 -30 a52 52 0 0 1 95 30 c0 63 -80 125 -95 125 z" fill="#fff"/>
    </svg>
    <svg class="pulse" viewBox="0 0 1200 70" preserveAspectRatio="none" aria-hidden="true">
      <path d="M0 40 H300 l16 -26 l18 50 l16 -34 l14 16 h58 l16 -30 l20 46 l16 -32 h60 l14 -20 l16 38 l14 -26 H1200"/>
    </svg>
  </div>

  <div class="section">
    <div class="grid g4">
      <div class="stat"><div class="v num"><?= n($donors) ?></div><div class="l">Registered donors</div></div>
      <div class="stat"><div class="v num"><?= n($fulfilled) ?></div><div class="l">Requests fulfilled</div></div>
      <div class="stat"><div class="v num"><?= n($cities) ?></div><div class="l">Districts covered</div></div>
      <div class="stat"><div class="v num"><?= $avgFirst === null ? '—' : (int)round((float)$avgFirst) . ' min' ?></div>
        <div class="l">Average first response</div></div>
    </div>

    <h2 style="margin-top:34px;font-size:24px">How it works</h2>
    <div class="steps">
      <div class="step"><div class="no">1</div><h4>Raise a request</h4><p>Blood group, hospital, units and how soon it is needed.</p></div>
      <div class="step"><div class="no">2</div><h4>The engine filters</h4><p>Compatibility, distance, the <?= $interval ?>-day gap and availability, in one pass.</p></div>
      <div class="step"><div class="no">3</div><h4>Only eligible are alerted</h4><p>Alerts stay in the inbox until read, and every step is recorded.</p></div>
      <div class="step"><div class="no">4</div><h4>A donor accepts</h4><p>Numbers are exchanged only after the donor agrees.</p></div>
    </div>
  </div>
</section>

<?php page_foot(); ?>
