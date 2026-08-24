<?php
/* ============================================================================
   GET api/locations.php

     ?level=states                          → every state, in one list
     ?level=districts&state=Gujarat         → that state's districts
     ?level=areas&district_id=27            → that district's areas
     ?level=areas&state=Gujarat&district=Rajkot
     ?level=cities                          → districts that actually have donors
                                              (the Find donors dropdown)

   This is the endpoint the register form's two setTimeout stubs were standing
   in for. Each level is fetched only for the level above it, so the browser
   never downloads five thousand options to show eight.
   ========================================================================== */

require_once __DIR__ . '/_bootstrap.php';

$level = field('level', 'states');

switch ($level) {

    case 'states':
        ok(['states' => array_column(
            rows('SELECT DISTINCT state FROM districts ORDER BY state'), 'state')]);

    case 'districts':
        $state = field('state');
        if ($state === '') fail('Which state?', 400);
        ok([
            'state'     => $state,
            'districts' => rows(
                'SELECT id, name, lat, lng FROM districts WHERE state = ? ORDER BY name',
                [$state]),
        ]);

    case 'areas':
        $districtId = field_int('district_id');
        if (!$districtId) {
            $districtId = (int)scalar(
                'SELECT id FROM districts WHERE state = ? AND name = ?',
                [field('state'), field('district')]);
        }
        if (!$districtId) ok(['districtId' => null, 'areas' => []]);

        ok([
            'districtId' => $districtId,
            'areas'      => rows(
                'SELECT id, name, lat, lng FROM areas WHERE district_id = ? ORDER BY name',
                [$districtId]),
        ]);

    case 'cities':
        /* only places with donors — an empty city in the Find donors dropdown
           would just be a way to show somebody a row of zeroes */
        ok(['cities' => rows(
            "SELECT d.id, d.name, d.state, COUNT(*) AS donors
               FROM users u
               JOIN districts d ON d.id = u.district_id
              WHERE u.role = 'donor' AND u.status = 'active'
           GROUP BY d.id, d.name, d.state
             HAVING donors > 0
           ORDER BY donors DESC, d.name")]);

    default:
        fail('Unknown level. Use states, districts, areas or cities.', 400);
}
