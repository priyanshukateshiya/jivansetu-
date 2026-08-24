<?php
/* ============================================================================
   Awareness  ·  awareness.php   (was awareness.html)

   The eligibility rules the system enforces, written out for a human.

   The compatibility table at the bottom is not typed into the markup any more.
   It is read out of `blood_compatibility` — the same table the matching engine
   joins on. If a lab ever corrected a row there, this page would correct itself
   in the same breath, which is the only way a published chart stays true.
   ========================================================================== */

require __DIR__ . '/inc/app.php';
require __DIR__ . '/inc/layout.php';

$interval = setting_int('donation_interval_days', 90);
$minAge   = setting_int('donor_min_age', 18);
$maxAge   = setting_int('donor_max_age', 65);

/* both directions of the chart, in two passes over one table */
$canReceive = [];   // patient group  → groups they may accept
$canGive    = [];   // donor group    → patients they may serve
foreach (rows('SELECT recipient_group, donor_group FROM blood_compatibility') as $r) {
    $canReceive[$r['recipient_group']][] = bg_disp($r['donor_group']);
    $canGive[$r['donor_group']][]        = bg_disp($r['recipient_group']);
}

$order = ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'];
$everyGroup = count($order);

page_head('Awareness — JivanSetu', 'aware');
public_nav('aware');
?>

<section class="screen">
  <div class="hero" style="padding:40px 40px 34px">
    <h1 style="font-size:34px">Before you donate</h1>
    <p style="font-size:15px">Everything the system checks, and why it checks it.</p>
  </div>

  <div class="section">
    <div class="grid g2">
      <div class="card">
        <h3>You can donate if</h3>
        <ul style="margin:14px 0 0;padding-left:20px;font-size:14px;line-height:1.9">
          <li>You are between <?= $minAge ?> and <?= $maxAge ?> years old</li>
          <li>You weigh at least 50 kg</li>
          <li>Your haemoglobin is 12.5 g/dL or above</li>
          <li>It has been <?= $interval ?> days since your last donation</li>
          <li>You are free of fever, infection and recent surgery</li>
        </ul>
        <p class="sub" style="margin-top:12px">The age limits and the rest period are settings rows, not
          numbers written into the code — an administrator can change the policy without a code change.</p>
      </div>
      <div class="card">
        <h3>Wait a while if</h3>
        <ul style="margin:14px 0 0;padding-left:20px;font-size:14px;line-height:1.9">
          <li>You finished a course of antibiotics in the last week</li>
          <li>You had a tattoo or piercing in the last 6 months</li>
          <li>You are pregnant or breastfeeding</li>
          <li>You are on medication your doctor has flagged</li>
        </ul>
        <p class="sub" style="margin-top:12px">Final fitness is always decided at the hospital or blood bank on the day.</p>
      </div>
    </div>

    <div class="card" style="margin-top:18px">
      <h3>Why <?= $interval ?> days</h3>
      <p style="font-size:14px;margin:10px 0 0;max-width:78ch">Your body needs about three months to rebuild the
        red cells lost in a whole-blood donation. Donating sooner is unsafe for you and the patient. JivanSetu
        records the date of every verified donation and keeps your profile out of the matching pool until the
        <?= $interval ?> days are complete — so you are never asked for blood you cannot give.</p>
      <div class="banner locked" style="margin-top:16px">
        <div class="ic">🔒</div>
        <div style="flex:1"><h3 style="font-size:17px">Locked automatically</h3>
        <div class="m">No reminders, no repeated alerts, no action needed from you. The profile reactivates on its own.</div></div>
      </div>
    </div>

    <div class="card" style="margin-top:18px">
      <h3>Blood group compatibility</h3>
      <p class="sub">Read straight from the <code>blood_compatibility</code> table — the same rows check 1 of the
        matching engine joins on.</p>
      <table style="margin-top:12px">
        <thead><tr><th>Patient receives</th><th>Can accept from</th><th>Can donate to</th></tr></thead>
        <tbody>
          <?php foreach ($order as $g):
              $accept = $canReceive[$g] ?? [];
              $give   = $canGive[$g] ?? [];
          ?>
            <tr>
              <td class="who-name" style="color:var(--red)"><?= e(bg_disp($g)) ?></td>
              <td><?= count($accept) === $everyGroup ? 'Every group' : e(implode(', ', $accept)) ?></td>
              <td><?= count($give) === $everyGroup ? 'Every group' : e(implode(', ', $give)) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>

    <div class="card" style="margin-top:18px">
      <h3>Myths and facts</h3>
      <div class="grid g2" style="margin-top:14px">
        <div><span class="tag mute">Myth</span><p style="font-size:14px;margin:8px 0 0">Donating makes you weak for weeks.</p>
          <span class="tag ok" style="margin-top:10px;display:inline-block">Fact</span>
          <p style="font-size:14px;margin:8px 0 0" class="sub">Plasma is replaced within 24–48 hours. Most people return to normal routine the same day.</p></div>
        <div><span class="tag mute">Myth</span><p style="font-size:14px;margin:8px 0 0">A rare group means you can rarely help.</p>
          <span class="tag ok" style="margin-top:10px;display:inline-block">Fact</span>
          <p style="font-size:14px;margin:8px 0 0" class="sub">O− can be given to every patient, which is why rare-group donors are contacted first in an emergency.</p></div>
      </div>
    </div>
  </div>
</section>

<?php page_foot(); ?>
