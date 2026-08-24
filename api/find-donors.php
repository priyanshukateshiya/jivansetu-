<?php
/* ============================================================================
   GET api/find-donors.php?group=B%2B&district_id=27

   The public "who can help in your area" counts. Open to anyone — but it
   returns numbers only. No name, no area of residence, no phone, not even an
   id. A stranger can learn that 19 people near Rajkot could give O−; they
   cannot learn who any of them is. That rule is enforced by what this file
   selects, not by what the page chooses to draw.

   The four counts are the same four checks the matching engine runs, which is
   why the figures here and the funnel on a real request agree.
   ========================================================================== */

require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/_matcher.php';

$group = bg_norm(field('group', 'B+'));
if (!bg_valid($group)) fail('Pick a blood group.', 400);

$districtId = field_int('district_id');
$district = $districtId
    ? row('SELECT * FROM districts WHERE id = ?', [$districtId])
    : row("SELECT d.* FROM users u JOIN districts d ON d.id = u.district_id
            WHERE u.role = 'donor' GROUP BY d.id ORDER BY COUNT(*) DESC LIMIT 1");

if (!$district) fail('No location data yet. Import sql/02_locations.sql.', 500);

$radius = setting_int('search_radius_km', 25);

$sel = matcher_select($group, (float)$district['lat'], (float)$district['lng'], $radius);
$f   = $sel['funnel'];

/* which groups may give to this patient — straight from the chart */
$compatibleGroups = array_map('bg_disp', array_column(
    rows('SELECT donor_group FROM blood_compatibility WHERE recipient_group = ? ORDER BY donor_group', [$group]),
    'donor_group'));

/* where the available donors sit inside the city. Same privacy rule: an area
   name and a count, never a person. Areas with a single donor are folded into
   "Elsewhere nearby" so a count of 1 cannot point at one identifiable person. */
$byArea = [];
foreach ($sel['available'] as $d) {
    $areaName = (string)scalar(
        'SELECT a.name FROM areas a JOIN users u ON u.area_id = a.id WHERE u.id = ?', [(int)$d['id']]);
    if ($areaName === '') $areaName = 'Elsewhere nearby';
    $byArea[$areaName] = ($byArea[$areaName] ?? 0) + 1;
}
arsort($byArea);

$areas = []; $folded = 0;
foreach ($byArea as $name => $n) {
    if (count($areas) < 5 && $n > 1) $areas[] = ['name' => $name, 'count' => $n];
    else $folded += $n;
}
if ($folded > 0) $areas[] = ['name' => 'Elsewhere nearby', 'count' => $folded];

ok([
    'group'      => bg_disp($group),
    'city'       => $district['name'],
    'state'      => $district['state'],
    'radius'     => $radius,
    'compatible' => $compatibleGroups,
    'counts'     => [
        'total'     => $f['compatible'],   // compatible donors registered anywhere
        'near'      => $f['near'],         // …of those, inside the radius
        'eligible'  => $f['eligible'],     // …of those, past the rest period
        'available' => $f['available'],    // …of those, switched on right now
    ],
    'areas'      => $areas,
]);
