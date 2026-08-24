<?php
/* ============================================================================
   About  ·  about.php   (was about.html)

   The only figures on this page come from the tables, so the claim it makes
   about the system is checkable against the system.
   ========================================================================== */

require __DIR__ . '/inc/app.php';
require __DIR__ . '/inc/layout.php';

$interval = setting_int('donation_interval_days', 90);
$radius   = setting_int('search_radius_km', 25);

$alerts    = (int)scalar('SELECT COUNT(*) FROM request_donors');
$answered  = (int)scalar('SELECT COUNT(*) FROM request_donors WHERE responded_at IS NOT NULL');
$donations = (int)scalar("SELECT COUNT(*) FROM donations WHERE status = 'verified'");

page_head('About — JivanSetu', 'about');
public_nav('about');
?>

<section class="screen">
  <div class="hero" style="padding:40px 40px 34px">
    <h1 style="font-size:34px">About JivanSetu</h1>
    <p style="font-size:15px">A final-year project built to close the gap between a patient who needs blood and a donor who can actually give it right now.</p>
  </div>

  <div class="section">
    <div class="split">
      <div class="card">
        <h3>The problem</h3>
        <p style="font-size:14px;margin:10px 0 0">In an emergency a family works down a static list of donors, calling one number after another. Most calls fail — the donor has moved, is far from the hospital, or donated recently and cannot give again. Existing platforms make it worse by alerting every donor of a matching group, whether or not they are eligible, until donors stop responding altogether.</p>

        <h3 style="margin-top:24px">What JivanSetu does differently</h3>
        <p style="font-size:14px;margin:10px 0 0">Every request is checked against four things at once, and only the donors who pass all four are alerted:</p>
        <ol style="margin:12px 0 0;padding-left:20px;font-size:14px;line-height:1.9">
          <li>Blood group compatibility, using the full transfusion chart</li>
          <li>Distance from the hospital, using the Haversine formula, inside <?= $radius ?> km</li>
          <li><?= $interval ?> days since the donor's last verified donation</li>
          <li>The donor's own availability setting</li>
        </ol>
        <p style="font-size:14px;margin:14px 0 0">Every alert sent, viewed and answered is timestamped, so there is a record of exactly who was contacted — something a phone call or a forwarded message can never give you.</p>

        <div class="grid g4" style="margin-top:22px">
          <div class="stat"><div class="v num"><?= n($alerts) ?></div><div class="l">Alerts recorded</div></div>
          <div class="stat ok"><div class="v num"><?= n($answered) ?></div><div class="l">Answered by a donor</div></div>
          <div class="stat"><div class="v num"><?= n($donations) ?></div><div class="l">Verified donations</div></div>
        </div>
      </div>

      <div class="grid" style="gap:16px">
        <div class="card" style="background:var(--soft);border-color:#E7CFCE">
          <h3 style="font-size:16px">Built by</h3>
          <div style="margin-top:12px;display:flex;flex-direction:column;gap:14px">
            <div style="display:flex;gap:11px;align-items:center">
              <div class="avatar" style="background:#fff">PK</div>
              <div><div class="who-name" style="font-size:13.5px">Kateshiya Priyanshu B.</div>
              <div class="sub">CE · Roll 24 · Development, design</div></div></div>
            <div style="display:flex;gap:11px;align-items:center">
              <div class="avatar" style="background:#fff">VM</div>
              <div><div class="who-name" style="font-size:13.5px">Makvana Vivekbhai S.</div>
              <div class="sub">IT · Roll 14 · Database, testing</div></div></div>
          </div>
          <p class="sub" style="margin-top:16px">Principles of Software Development (CE527)<br>School of Engineering, RK University, Rajkot<br>Academic year 2026-27</p>
        </div>

        <div class="card">
          <h3 style="font-size:16px">Built with</h3>
          <p class="sub" style="margin-top:8px">PHP 8 · MySQL 8 · Apache (Laragon) · HTML, CSS and a little JavaScript.
            Every screen is rendered by PHP from the database; the browser is left only the work it is better at.
            No paid API and no third-party service — the whole system runs on a standard LAMP stack.</p>
        </div>
      </div>
    </div>
  </div>
</section>

<?php page_foot(); ?>
