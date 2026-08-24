<?php
/* ============================================================================
   Raise a request  ·  raise-request.php   (was raise-request.html)

   The prototype animated a funnel overlay with five numbers that were typed
   into js/data.js. Submitting this form runs the real engine instead:
   api/_matcher.php walks the donor table, writes one request_donors row per
   alerted donor, logs an email for each, and stores the five counts on the
   request. The page then hands you over to Track request, where those counts
   animate — the same figures, but produced rather than pictured.
   ========================================================================== */

require __DIR__ . '/inc/app.php';
require __DIR__ . '/inc/layout.php';

$me = guard('requester');
$id = (int)$me['id'];

if (is_post()) {
    require __DIR__ . '/api/_matcher.php';

    $patient = field('patient');
    if ($patient === '') fail('Please enter the patient’s name.', 400, 'pn');

    $ageRaw = field('patientAge');
    $age = preg_match('/^\d{1,3}$/', $ageRaw) ? (int)$ageRaw : null;

    $group = bg_norm(field('group', 'B+'));
    if (!bg_valid($group)) fail('Please pick the required blood group.', 400);

    $units = field_int('units', 1);
    if ($units < 1 || $units > 10) fail('Units must be between 1 and 10.', 400, 'un');

    $contact = preg_replace('/\D/', '', field('contact', $me['phone']));
    if (strlen($contact) !== 10) fail('Attendant contact must be a 10-digit mobile number.', 400, 'ct');

    $hospital = field('hospital');
    if ($hospital === '') fail('Please enter the hospital name.', 400, 'hp');

    $area = row('SELECT * FROM areas WHERE id = ?', [field_int('area_id')]);
    if (!$area) fail('Please pick the area the hospital is in.', 400, 'cy');
    $district = row('SELECT * FROM districts WHERE id = ?', [(int)$area['district_id']]);

    $urgency = field('urgency', 'urgent');
    if (!in_array($urgency, ['critical', 'urgent', 'normal'], true)) $urgency = 'urgent';

    /* Free text, because that is what a family filling this in at a counter
       will type. If it cannot be read, fall back to the window the chosen
       urgency implies rather than rejecting the request outright. */
    $neededRaw = field('neededBy');
    $neededTs  = $neededRaw !== '' ? strtotime(str_replace(',', '', $neededRaw)) : false;
    if ($neededTs === false) {
        $neededTs = strtotime(match ($urgency) {
            'critical' => '+6 hours',
            'normal'   => '+3 days',
            default    => '+24 hours',
        });
    }

    /* three open requests at a time — the cap exists so one requester cannot
       flood the same donors with duplicate appeals for the same patient */
    $openMax = setting_int('max_open_requests', 3);
    $openNow = (int)scalar("SELECT COUNT(*) FROM requests WHERE requester_id = ? AND status = 'open'", [$id]);
    if ($openNow >= $openMax) {
        fail("You already have {$openNow} open requests. Close or fulfil one before raising another.", 409);
    }

    $radius = setting_int('search_radius_km', 25);

    run('INSERT INTO requests
           (requester_id, patient_name, patient_age, blood_group, units, attendant_contact,
            hospital, district_id, area_id, lat, lng, urgency, needed_by, radius_km, status)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,\'open\')',
        [$id, $patient, $age, $group, $units, $contact, $hospital,
         (int)$district['id'], (int)$area['id'], $area['lat'], $area['lng'],
         $urgency, date('Y-m-d H:i:s', $neededTs), $radius]);

    $requestId = (int)db()->lastInsertId();
    log_activity($id, 'request_create', '#' . $requestId, bg_disp($group) . ' · ' . $hospital);

    $funnel = matcher_run_for_request($requestId);

    flash($funnel['alerted'] > 0
        ? $funnel['alerted'] . ' eligible donors have been alerted, nearest first.'
        : 'No eligible donor was found inside ' . $radius . ' km. Try expanding the radius.');
    redirect('track-request.php?id=' . $requestId . '&new=1');
}

/* ------------------------------------------------------------------- form
   Areas, grouped by district. The area is what sets the coordinates the
   engine measures every distance from, so it is asked for exactly once. */
$areas = rows(
    'SELECT a.id, a.name, d.name AS district, d.state
       FROM areas a JOIN districts d ON d.id = a.district_id
   ORDER BY d.state, d.name, a.name');

$grouped = [];
foreach ($areas as $a) $grouped[$a['district'] . ', ' . $a['state']][] = $a;

$selectedArea = (int)(old('area_id') ?: ($me['area_id'] ?? 0));
$openNow  = (int)scalar("SELECT COUNT(*) FROM requests WHERE requester_id = ? AND status = 'open'", [$id]);
$openMax  = setting_int('max_open_requests', 3);
$radius   = setting_int('search_radius_km', 25);
$interval = setting_int('donation_interval_days', 90);
$bad      = bad_field();

page_head('Raise a request — JivanSetu', 'raise');
app_open($me, 'raise-request.php', 'Raise a blood request', 'The matching engine runs the moment you submit');
?>

<?php if ($openNow >= $openMax): ?>
  <div class="banner locked">
    <div class="ic">🔒</div>
    <div style="flex:1"><h3 style="font-size:18px">You already have <?= $openNow ?> open requests</h3>
      <div class="m">Close or mark one fulfilled before raising another. The limit keeps the donor base from
        being flooded with duplicate appeals for the same patient.</div></div>
    <div><button class="btn quiet sm" data-href="requester-dashboard.php">Open requests</button></div>
  </div>
<?php endif; ?>

<div class="split">
  <form class="card" method="post" action="raise-request.php">
    <?= csrf_field() ?>
    <h3>Patient details</h3>
    <div class="row r2" style="margin-top:16px">
      <div><label class="f" for="pn">Patient name</label>
        <input id="pn" name="patient" value="<?= e(old('patient')) ?>"<?= $bad === 'pn' ? ' autofocus' : '' ?>></div>
      <div><label class="f" for="pa">Age</label>
        <input id="pa" name="patientAge" inputmode="numeric" value="<?= e(old('patientAge')) ?>"></div>
    </div>

    <div style="margin-top:18px">
      <label class="f">Required blood group</label>
      <?= chip_row('group', old('group', 'B+')) ?>
    </div>

    <div class="row r2" style="margin-top:18px">
      <div><label class="f" for="un">Units required</label>
        <input id="un" name="units" inputmode="numeric" value="<?= e(old('units', '2')) ?>"<?= $bad === 'un' ? ' autofocus' : '' ?>></div>
      <div><label class="f" for="ct">Attendant contact</label>
        <input id="ct" name="contact" inputmode="numeric" value="<?= e(old('contact', $me['phone'])) ?>"<?= $bad === 'ct' ? ' autofocus' : '' ?>>
        <div class="hint">Shared with a donor only after they accept</div></div>
    </div>

    <h3 style="margin-top:26px">Hospital and urgency</h3>
    <div class="row r2" style="margin-top:16px">
      <div><label class="f" for="hp">Hospital</label>
        <input id="hp" name="hospital" value="<?= e(old('hospital')) ?>" placeholder="Civil Hospital"<?= $bad === 'hp' ? ' autofocus' : '' ?>></div>
      <div><label class="f" for="cy">City / area</label>
        <select id="cy" name="area_id">
          <?php foreach ($grouped as $label => $list): ?>
            <optgroup label="<?= e($label) ?>">
              <?php foreach ($list as $a): ?>
                <option value="<?= (int)$a['id'] ?>"<?= (int)$a['id'] === $selectedArea ? ' selected' : '' ?>><?= e($a['name']) ?></option>
              <?php endforeach; ?>
            </optgroup>
          <?php endforeach; ?>
        </select>
        <div class="hint">Sets the point every distance is measured from</div></div>
    </div>

    <div style="margin-top:18px">
      <label class="f">Urgency</label>
      <?= urgency_row('urgency', old('urgency', 'critical')) ?>
    </div>

    <div class="row r2" style="margin-top:18px">
      <div><label class="f" for="by">Needed by</label>
        <input id="by" name="neededBy" value="<?= e(old('neededBy')) ?>" placeholder="<?= e(date('j M Y, g:i A', strtotime('+6 hours'))) ?>">
        <div class="hint">Leave blank and the urgency decides the window</div></div>
      <div style="display:flex;align-items:flex-end">
        <button class="btn" style="width:100%" data-busy="Matching donors…"<?= $openNow >= $openMax ? ' disabled' : '' ?>>Find donors</button></div>
    </div>
  </form>

  <div class="card" style="background:var(--soft);border-color:#E7CFCE">
    <h3>What we check on submit</h3>
    <ol style="padding-left:18px;margin:14px 0 0;display:flex;flex-direction:column;gap:14px;font-size:13.5px">
      <li><b>Blood group compatibility</b><br><span class="sub">A join on the blood_compatibility table — the full transfusion chart, not an exact match</span></li>
      <li><b>Distance from hospital</b><br><span class="sub">Haversine from the area you pick, inside <?= $radius ?> km</span></li>
      <li><b><?= $interval ?>-day donation gap</b><br><span class="sub">Counted from the donor's last verified donation</span></li>
      <li><b>Availability right now</b><br><span class="sub">The donor's own switch, and an active account</span></li>
    </ol>
    <p class="sub" style="margin-top:16px">Only the nearest <?= setting_int('max_alerts_per_request', 25) ?>
      survivors are alerted. The rest are kept in reserve for “Expand radius”, so a city of eligible donors is
      not woken up for two units.</p>
  </div>
</div>

<?php app_close(); page_foot(); ?>
