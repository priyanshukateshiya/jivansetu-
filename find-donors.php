<?php
/* ============================================================================
   Find donors  ·  find-donors.php   (was find-donors.html)

   The public "who can help in your area" screen. It runs the real matching
   engine — the same four checks a real request runs — and prints only what
   comes back: four counts and a few area names.

   What it deliberately never prints is a person. No name, no phone, not even a
   row id. A stranger can learn that nineteen people near Rajkot could give O−;
   they cannot learn who any of them is. That rule lives in what this file
   selects, not in what the markup chooses to show.
   ========================================================================== */

require __DIR__ . '/inc/app.php';
require __DIR__ . '/inc/layout.php';
require __DIR__ . '/api/_matcher.php';

/* districts that actually have donors — an empty city in the dropdown would
   just be a way to show somebody a row of zeroes */
$cities = rows(
    "SELECT d.id, d.name, d.state, COUNT(*) AS donors
       FROM users u JOIN districts d ON d.id = u.district_id
      WHERE u.role = 'donor' AND u.status = 'active'
   GROUP BY d.id, d.name, d.state
   ORDER BY donors DESC, d.name");

$group = bg_norm(field('group', 'B+'));
if (!bg_valid($group)) $group = 'B+';

$districtId = field_int('district_id') ?: (int)($cities[0]['id'] ?? 0);
$district   = $districtId ? row('SELECT * FROM districts WHERE id = ?', [$districtId]) : null;

$radius = setting_int('search_radius_km', 25);
$counts = ['compatible' => 0, 'near' => 0, 'eligible' => 0, 'available' => 0];
$areas  = [];

if ($district) {
    $sel = matcher_select($group, (float)$district['lat'], (float)$district['lng'], $radius);
    $counts = $sel['funnel'];

    /* where the available donors sit inside the city. Same privacy rule: an
       area name and a count, never a person. An area holding a single donor is
       folded into "Elsewhere nearby", because a count of 1 next to a place
       name points at one identifiable human being. */
    $byArea = [];
    foreach ($sel['available'] as $donorRow) {
        $areaName = (string)scalar(
            'SELECT a.name FROM areas a JOIN users u ON u.area_id = a.id WHERE u.id = ?',
            [(int)$donorRow['id']]);
        if ($areaName === '') $areaName = 'Elsewhere nearby';
        $byArea[$areaName] = ($byArea[$areaName] ?? 0) + 1;
    }
    arsort($byArea);

    $folded = 0;
    foreach ($byArea as $name => $count) {
        if (count($areas) < 5 && $count > 1) $areas[] = [$name, $count];
        else $folded += $count;
    }
    if ($folded > 0) $areas[] = ['Elsewhere nearby', $folded];
}

/* which groups may give to this patient — straight from the chart table */
$compatibleGroups = array_map('bg_disp', array_column(
    rows('SELECT donor_group FROM blood_compatibility WHERE recipient_group = ? ORDER BY donor_group', [$group]),
    'donor_group'));

$peak = max(1, $counts['available'] ?: 1);

page_head('Find donors — JivanSetu', 'find');
public_nav('find');
?>

<section class="screen">
  <div class="hero" style="padding:40px 40px 34px">
    <h1 style="font-size:34px">Who can help in your area</h1>
    <p style="font-size:15px">Check how many eligible donors are registered near you. Contact details are never listed publicly — a donor's number is shared only after they accept a request.</p>
  </div>

  <div class="section">
    <form class="card" method="get" action="find-donors.php">
      <div class="row r2" style="align-items:end">
        <div>
          <label class="f" for="fc">City or area</label>
          <select id="fc" name="district_id" data-autosubmit>
            <?php foreach ($cities as $c): ?>
              <option value="<?= (int)$c['id'] ?>"<?= (int)$c['id'] === $districtId ? ' selected' : '' ?>>
                <?= e($c['name']) ?>, <?= e($c['state']) ?> · <?= n((int)$c['donors']) ?> donors
              </option>
            <?php endforeach; ?>
            <?php if (!$cities): ?><option value="">No donors registered yet</option><?php endif; ?>
          </select>
        </div>
        <div>
          <label class="f">Patient blood group</label>
          <?= chip_row('group', $group) ?>
        </div>
      </div>
      <div style="margin-top:18px"><button class="btn" data-nolock>Search donors</button></div>
    </form>

    <div class="grid g4" style="margin-top:18px">
      <div class="stat"><div class="v num"><?= n($counts['compatible']) ?></div><div class="l">Compatible donors</div></div>
      <div class="stat wait"><div class="v num"><?= n($counts['near']) ?></div><div class="l">Within <?= $radius ?> km</div></div>
      <div class="stat ok"><div class="v num"><?= n($counts['eligible']) ?></div><div class="l">Past the <?= setting_int('donation_interval_days', 90) ?>-day gap</div></div>
      <div class="stat"><div class="v num"><?= n($counts['available']) ?></div><div class="l">Available right now</div></div>
    </div>

    <div class="card" style="margin-top:18px">
      <h3>Compatible groups for <span style="color:var(--red)"><?= e(bg_disp($group)) ?></span></h3>
      <p class="sub">A patient can safely receive from any of these groups, so the search is never limited to an exact match.</p>
      <div class="chips" style="margin-top:14px">
        <?php foreach ($compatibleGroups as $g): ?>
          <span class="chip" aria-pressed="true"><?= e($g) ?></span>
        <?php endforeach; ?>
      </div>

      <?php if ($areas): ?>
        <div style="margin-top:22px">
          <h3 style="font-size:15px">Where they are, in and around <?= e($district['name']) ?></h3>
          <p class="sub">Counts only. An area with a single donor is folded into “Elsewhere nearby”.</p>
          <div style="margin-top:12px;display:flex;flex-direction:column;gap:10px">
            <?php foreach ($areas as [$name, $count]): ?>
              <div style="display:grid;grid-template-columns:160px 1fr 40px;gap:10px;align-items:center">
                <b style="font-size:12.5px"><?= e($name) ?></b>
                <div style="height:16px;border-radius:8px;background:var(--soft);overflow:hidden">
                  <i style="display:block;height:100%;width:<?= round($count / $peak * 100, 1) ?>%;background:var(--red);border-radius:8px"></i>
                </div>
                <span class="sub num"><?= $count ?></span>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
      <?php elseif ($district): ?>
        <p class="sub" style="margin-top:22px">No donor in <?= e($district['name']) ?> is both eligible and
          available for <?= e(bg_disp($group)) ?> right now. Raising a request will still widen the search to
          <?= implode(' and ', array_slice(array_map('intval', explode(',', setting('radius_steps', '25,50,100'))), 1)) ?> km.</p>
      <?php endif; ?>

      <div class="done" style="margin-top:18px">To contact a donor you need to raise a request. The engine alerts only those who are eligible at that moment.</div>
      <div style="margin-top:16px;display:flex;gap:10px;flex-wrap:wrap">
        <button class="btn" data-href="raise-request.php">Raise a request</button>
        <button class="btn ghost" data-href="register.php">Register as a donor</button>
      </div>
    </div>
  </div>
</section>

<?php page_foot(); ?>
