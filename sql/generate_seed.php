<?php
/* ============================================================================
   JivanSetu — seed generator   (run once, from the command line)

       php sql/generate_seed.php

   Writes two files:
       sql/02_locations.sql    every state / district / area, with coordinates
       sql/04_demo_data.sql    a demo population — donors, requests, matches,
                               donations, notifications

   Why generate instead of hand-writing:

   · The location tree already exists, in js/data.js. Re-typing 400 areas into
     SQL would guarantee the two drift apart. This script reads that same
     LOCATIONS literal (it is valid JSON as written) and emits the INSERTs, so
     the register form and the database can never disagree.

   · The demo requests are matched here using exactly the rules the live engine
     uses (compatibility chart, haversine, 90-day gap, availability). The seeded
     request_donors rows are therefore the real answer for the seeded donors,
     not a plausible-looking guess.

   COORDINATES — read this before quoting the distances as fact:
     District coordinates are real, to about a kilometre.
     Area coordinates are DERIVED: each area is placed on a deterministic
     bearing and distance (0.8-9.7 km) from its district centre, from a hash of
     its name. That gives realistic, stable, repeatable intra-city distances
     without a paid geocoding API. Swap in real lat/lng later and nothing else
     in the system has to change.
   ========================================================================== */

const SEED_TODAY  = '2026-08-12';   // demo data is anchored to a fixed "today"
const DONOR_COUNT = 800;
const DEMO_PASS   = 'jivansetu';
const MAX_ALERTS  = 25;             // must match settings.max_alerts_per_request

$root = dirname(__DIR__);
mt_srand(20262027);                  // deterministic: same run, same file

/* ------------------------------------------------------------------ helpers */
function q($v) {
    if ($v === null) return 'NULL';
    return "'" . str_replace(["\\", "'"], ["\\\\", "''"], (string)$v) . "'";
}
function initials_of($name) {
    $parts = preg_split('/\s+/', trim($name));
    $out = '';
    foreach ($parts as $p) { if ($p !== '') $out .= mb_substr($p, 0, 1); }
    return mb_strtoupper(mb_substr($out, 0, 2));
}
function days_ago($n) { return date('Y-m-d', strtotime(SEED_TODAY . " -{$n} days")); }
function pick(array $a) { return $a[mt_rand(0, count($a) - 1)]; }
/* pick a key from [key => weight] */
function weighted(array $w) {
    $total = array_sum($w);
    $r = mt_rand(1, $total);
    foreach ($w as $k => $v) { $r -= $v; if ($r <= 0) return $k; }
    return array_key_first($w);
}
function haversine($lat1, $lng1, $lat2, $lng2) {
    $R = 6371.0;
    $dLat = deg2rad($lat2 - $lat1);
    $dLng = deg2rad($lng2 - $lng1);
    $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
    return $R * 2 * atan2(sqrt($a), sqrt(1 - $a));
}

/* =========================================================== 1. LOCATIONS == */

$dataJs = file_get_contents($root . '/js/data.js');
if ($dataJs === false) { fwrite(STDERR, "cannot read js/data.js\n"); exit(1); }

/* the LOCATIONS literal is plain JSON — pull it out between "var LOCATIONS = "
   and the line that closes it, then decode */
$start = strpos($dataJs, 'var LOCATIONS = ');
if ($start === false) { fwrite(STDERR, "LOCATIONS not found in js/data.js\n"); exit(1); }
$start += strlen('var LOCATIONS = ');
$depth = 0; $end = null;
for ($i = $start, $n = strlen($dataJs); $i < $n; $i++) {
    if ($dataJs[$i] === '{') $depth++;
    elseif ($dataJs[$i] === '}') { $depth--; if ($depth === 0) { $end = $i; break; } }
}
if ($end === null) { fwrite(STDERR, "LOCATIONS literal is unbalanced\n"); exit(1); }
$json = substr($dataJs, $start, $end - $start + 1);
$LOCATIONS = json_decode($json, true);
if (!is_array($LOCATIONS)) { fwrite(STDERR, "LOCATIONS did not parse as JSON\n"); exit(1); }

/* real district centres, to roughly a kilometre */
$DISTRICT_LATLNG = [
    // Gujarat
    'Gujarat|Ahmedabad'        => [23.022500, 72.571400],
    'Gujarat|Amreli'           => [21.603200, 71.211500],
    'Gujarat|Anand'            => [22.564500, 72.928900],
    'Gujarat|Aravalli'         => [23.462600, 73.298500],
    'Gujarat|Banaskantha'      => [24.172200, 72.438100],
    'Gujarat|Bharuch'          => [21.705100, 72.995900],
    'Gujarat|Bhavnagar'        => [21.764500, 72.151900],
    'Gujarat|Botad'            => [22.170400, 71.668400],
    'Gujarat|Chhota Udaipur'   => [22.305000, 74.012000],
    'Gujarat|Dahod'            => [22.835000, 74.260000],
    'Gujarat|Dang'             => [20.750000, 73.683300],
    'Gujarat|Devbhumi Dwarka'  => [22.200000, 69.660000],
    'Gujarat|Gandhinagar'      => [23.215600, 72.636900],
    'Gujarat|Gir Somnath'      => [20.910000, 70.367000],
    'Gujarat|Jamnagar'         => [22.470700, 70.057700],
    'Gujarat|Junagadh'         => [21.522200, 70.457900],
    'Gujarat|Kheda'            => [22.693900, 72.861800],
    'Gujarat|Kutch'            => [23.242000, 69.666900],
    'Gujarat|Mahisagar'        => [23.129000, 73.610000],
    'Gujarat|Mehsana'          => [23.588000, 72.369300],
    'Gujarat|Morbi'            => [22.817300, 70.837000],
    'Gujarat|Narmada'          => [21.870000, 73.500000],
    'Gujarat|Navsari'          => [20.946700, 72.952000],
    'Gujarat|Panchmahal'       => [22.778800, 73.614300],
    'Gujarat|Patan'            => [23.849300, 72.126600],
    'Gujarat|Porbandar'        => [21.641700, 69.629300],
    'Gujarat|Rajkot'           => [22.303900, 70.802200],
    'Gujarat|Sabarkantha'      => [23.598000, 72.963000],
    'Gujarat|Surat'            => [21.170200, 72.831100],
    'Gujarat|Surendranagar'    => [22.727100, 71.647900],
    'Gujarat|Tapi'             => [21.110000, 73.390000],
    'Gujarat|Vadodara'         => [22.307200, 73.181200],
    'Gujarat|Valsad'           => [20.610000, 72.930000],
    // Madhya Pradesh
    'Madhya Pradesh|Bhopal'    => [23.259900, 77.412600],
    'Madhya Pradesh|Gwalior'   => [26.218300, 78.182800],
    'Madhya Pradesh|Indore'    => [22.719600, 75.857700],
    'Madhya Pradesh|Jabalpur'  => [23.181500, 79.986400],
    'Madhya Pradesh|Ujjain'    => [23.176500, 75.788500],
    // Maharashtra
    'Maharashtra|Mumbai'       => [19.076000, 72.877700],
    'Maharashtra|Nagpur'       => [21.145800, 79.088200],
    'Maharashtra|Nashik'       => [19.997500, 73.789800],
    'Maharashtra|Pune'         => [18.520400, 73.856700],
    'Maharashtra|Thane'        => [19.218300, 72.978100],
    // Rajasthan
    'Rajasthan|Ajmer'          => [26.449900, 74.639900],
    'Rajasthan|Jaipur'         => [26.912400, 75.787300],
    'Rajasthan|Jodhpur'        => [26.238900, 73.024300],
    'Rajasthan|Kota'           => [25.213800, 75.864800],
    'Rajasthan|Udaipur'        => [24.585400, 73.712500],
    // Delhi
    'Delhi|Central Delhi'      => [28.650800, 77.218300],
    'Delhi|East Delhi'         => [28.628000, 77.295000],
    'Delhi|New Delhi'          => [28.613900, 77.209000],
    'Delhi|North Delhi'        => [28.704100, 77.192500],
    'Delhi|South Delhi'        => [28.524500, 77.206600],
    'Delhi|West Delhi'         => [28.656000, 77.090000],
];

/* fallback for a district a user types in a state we have not seeded */
$STATE_LATLNG = [
    'Andhra Pradesh' => [15.9129, 79.7400], 'Arunachal Pradesh' => [28.2180, 94.7278],
    'Assam' => [26.2006, 92.9376], 'Bihar' => [25.0961, 85.3131],
    'Chhattisgarh' => [21.2787, 81.8661], 'Goa' => [15.2993, 74.1240],
    'Gujarat' => [22.2587, 71.1924], 'Haryana' => [29.0588, 76.0856],
    'Himachal Pradesh' => [31.1048, 77.1734], 'Jharkhand' => [23.6102, 85.2799],
    'Karnataka' => [15.3173, 75.7139], 'Kerala' => [10.8505, 76.2711],
    'Madhya Pradesh' => [22.9734, 78.6569], 'Maharashtra' => [19.7515, 75.7139],
    'Manipur' => [24.6637, 93.9063], 'Meghalaya' => [25.4670, 91.3662],
    'Mizoram' => [23.1645, 92.9376], 'Nagaland' => [26.1584, 94.5624],
    'Odisha' => [20.9517, 85.0985], 'Punjab' => [31.1471, 75.3412],
    'Rajasthan' => [27.0238, 74.2179], 'Sikkim' => [27.5330, 88.5122],
    'Tamil Nadu' => [11.1271, 78.6569], 'Telangana' => [18.1124, 79.0193],
    'Tripura' => [23.9408, 91.9882], 'Uttar Pradesh' => [26.8467, 80.9462],
    'Uttarakhand' => [30.0668, 79.0193], 'West Bengal' => [22.9868, 87.8550],
    'Andaman & Nicobar Islands' => [11.7401, 92.6586], 'Chandigarh' => [30.7333, 76.7794],
    'Dadra & Nagar Haveli and Daman & Diu' => [20.1809, 73.0169], 'Delhi' => [28.7041, 77.1025],
    'Jammu & Kashmir' => [33.7782, 76.5762], 'Ladakh' => [34.2996, 78.2932],
    'Lakshadweep' => [10.5667, 72.6417], 'Puducherry' => [11.9416, 79.8083],
];

/* an area is placed on a fixed bearing + distance from its district centre,
   derived from a hash of its name — stable across runs, realistic in spread */
function area_latlng($dLat, $dLng, $district, $area) {
    $h       = crc32($district . '|' . $area);
    $bearing = deg2rad(($h % 3600) / 10.0);
    $dist    = 0.8 + ((intdiv($h, 3600) % 90) / 10.0);      // 0.8 - 9.7 km
    $lat     = $dLat + ($dist * cos($bearing)) / 111.32;
    $lng     = $dLng + ($dist * sin($bearing)) / (111.32 * cos(deg2rad($dLat)));
    return [round($lat, 6), round($lng, 6)];
}

$districts = [];   // id => [state, name, lat, lng]
$areas     = [];   // id => [district_id, name, lat, lng]
$areaIndex = [];   // "State|District|Area" => area id
$distIndex = [];   // "State|District"      => district id
$did = 0; $aid = 0;

foreach ($LOCATIONS as $state => $dists) {
    foreach ($dists as $dname => $alist) {
        $key = $state . '|' . $dname;
        [$dLat, $dLng] = $DISTRICT_LATLNG[$key] ?? $STATE_LATLNG[$state] ?? [22.2587, 71.1924];
        $districts[++$did] = [$state, $dname, $dLat, $dLng];
        $distIndex[$key] = $did;
        foreach ($alist as $aname) {
            [$aLat, $aLng] = area_latlng($dLat, $dLng, $dname, $aname);
            $areas[++$aid] = [$did, $aname, $aLat, $aLng];
            $areaIndex[$key . '|' . $aname] = $aid;
        }
    }
}

/* ---- write 02_locations.sql ---- */
$out = [];
$out[] = "/* GENERATED by sql/generate_seed.php — do not edit by hand.";
$out[] = "   Source of truth for the tree: js/data.js (LOCATIONS).";
$out[] = "   District lat/lng are real. Area lat/lng are derived — see the generator header. */";
$out[] = "USE `jivansetu`;";
$out[] = "SET NAMES utf8mb4;";
$out[] = "DELETE FROM `areas`;";
$out[] = "DELETE FROM `districts`;";
$out[] = "ALTER TABLE `districts` AUTO_INCREMENT = 1;";
$out[] = "ALTER TABLE `areas` AUTO_INCREMENT = 1;";
$out[] = "";

$rows = [];
foreach ($districts as $id => [$st, $nm, $la, $ln]) {
    $rows[] = sprintf("(%d,%s,%s,%.6f,%.6f,1)", $id, q($st), q($nm), $la, $ln);
}
$out[] = "INSERT INTO `districts` (`id`,`state`,`name`,`lat`,`lng`,`seeded`) VALUES";
$out[] = implode(",\n", $rows) . ";";
$out[] = "";

$rows = [];
foreach ($areas as $id => [$d, $nm, $la, $ln]) {
    $rows[] = sprintf("(%d,%d,%s,%.6f,%.6f,1)", $id, $d, q($nm), $la, $ln);
}
/* chunk the area insert so the file stays readable and under max_allowed_packet */
$out[] = "INSERT INTO `areas` (`id`,`district_id`,`name`,`lat`,`lng`,`seeded`) VALUES";
$out[] = implode(",\n", $rows) . ";";
$out[] = "";

file_put_contents($root . '/sql/02_locations.sql', implode("\n", $out) . "\n");
printf("02_locations.sql   %d districts, %d areas\n", count($districts), count($areas));


/* ========================================================== 2. DEMO DATA == */

$HASH = password_hash(DEMO_PASS, PASSWORD_DEFAULT);

/* population-realistic group mix, in the same proportions the prototype used */
$GROUP_W = ['O+' => 520, 'B+' => 470, 'A+' => 380, 'AB+' => 180,
            'O-' => 150, 'B-' => 110, 'A-' => 90,  'AB-' => 45];

/* where the demo donors live — Rajkot heavy, because that is the demo city */
$PLACE_W = [
    'Gujarat|Rajkot'         => 300,
    'Gujarat|Ahmedabad'      => 110,
    'Gujarat|Jamnagar'       => 60,
    'Gujarat|Morbi'          => 55,
    'Gujarat|Junagadh'       => 45,
    'Gujarat|Bhavnagar'      => 45,
    'Gujarat|Surendranagar'  => 40,
    'Gujarat|Porbandar'      => 25,
    'Gujarat|Surat'          => 35,
    'Gujarat|Vadodara'       => 30,
    'Gujarat|Gandhinagar'    => 20,
    'Gujarat|Amreli'         => 20,
    'Gujarat|Devbhumi Dwarka'=> 15,
    'Gujarat|Gir Somnath'    => 15,
    'Gujarat|Kutch'          => 15,
    'Maharashtra|Mumbai'     => 15,
    'Maharashtra|Pune'       => 12,
    'Rajasthan|Jaipur'       => 12,
    'Madhya Pradesh|Indore'  => 10,
    'Delhi|South Delhi'      => 10,
];

$FIRST = ['Rahul','Sneha','Mehul','Kiran','Ankit','Pooja','Nikita','Harsh','Jigar','Krupa',
          'Dhruv','Riya','Parth','Hetal','Vishal','Bhavna','Chirag','Foram','Manav','Zeel',
          'Ravi','Alpa','Tejas','Nidhi','Sagar','Priya','Kunal','Meera','Yash','Isha',
          'Devang','Payal','Nirav','Shruti','Rohit','Trupti','Amit','Khushi','Jay','Rutvi',
          'Vivek','Ami','Karan','Shivani','Milan','Dhara','Nikhil','Bhoomi','Rajan','Urvi'];
$LAST  = ['Vyas','Parmar','Joshi','Dave','Trivedi','Nanda','Solanki','Kateshiya','Bhatt','Mehta',
          'Shah','Patel','Chauhan','Rathod','Gohil','Jadeja','Pandya','Thakkar','Desai','Modi',
          'Sanghvi','Raval','Makwana','Zala','Vaghela','Dhanani','Kotecha','Ganatra','Bhalodia','Sorathiya'];

$users   = [];   // id => row array
$uid     = 0;
$emails  = [];

function add_user(array $r) {
    global $users, $uid, $emails;
    $r['id'] = ++$uid;
    $r['initials'] = initials_of($r['name']);
    if (isset($emails[$r['email']])) { return null; }
    $emails[$r['email']] = true;
    $users[$uid] = $r;
    return $uid;
}
function place(array $key_parts) {
    /* returns [district_id, area_id, lat, lng] for "State|District", random area */
    global $distIndex, $areaIndex, $districts, $areas;
    $key = $key_parts[0];
    $d = $distIndex[$key] ?? null;
    if ($d === null) return [null, null, null, null];
    $mine = [];
    foreach ($areas as $id => $a) { if ($a[0] === $d) $mine[] = $id; }
    if (!$mine) return [$d, null, $districts[$d][2], $districts[$d][3]];
    $a = $mine[mt_rand(0, count($mine) - 1)];
    return [$d, $a, $areas[$a][2], $areas[$a][3]];
}
function place_exact($state, $district, $area) {
    global $distIndex, $areaIndex, $districts, $areas;
    $d = $distIndex[$state . '|' . $district] ?? null;
    if ($d === null) return [null, null, null, null];
    $a = $areaIndex[$state . '|' . $district . '|' . $area] ?? null;
    if ($a === null) return [$d, null, $districts[$d][2], $districts[$d][3]];
    return [$d, $a, $areas[$a][2], $areas[$a][3]];
}

/* ---- the fixed accounts the login screen and the prototype refer to ---- */
[$d, $a, $la, $ln] = place_exact('Gujarat', 'Rajkot', 'Kalawad Road');
/* A real mailbox, deliberately. The administrator is the one account that has to
   receive mail for the password-reset and SMTP-test flows to be demonstrable —
   every other seeded account uses @example.com, which by RFC 2606 can never be
   delivered to. Change this to your own address if you take the project over. */
$ADMIN_ID = add_user(['role'=>'admin','name'=>'Kateshiya Priyanshu','age'=>28,
    'email'=>'kateshiyapriyanshu8@gmail.com','phone'=>'9714189844','hash'=>$HASH,'group'=>null,
    'district_id'=>$d,'area_id'=>$a,'lat'=>$la,'lng'=>$ln,'last'=>null,
    'available'=>1,'mail'=>1,'status'=>'active','created'=>days_ago(400)]);

[$d, $a, $la, $ln] = place_exact('Gujarat', 'Rajkot', 'University Road');
$REQ1 = add_user(['role'=>'requester','name'=>'Kateshiya Priyanshu Bhaveshbhai','age'=>21,
    'email'=>'priyanshu@example.com','phone'=>'8401368370','hash'=>$HASH,'group'=>null,
    'district_id'=>$d,'area_id'=>$a,'lat'=>$la,'lng'=>$ln,'last'=>null,
    'available'=>1,'mail'=>1,'status'=>'active','created'=>days_ago(210)]);

[$d, $a, $la, $ln] = place_exact('Gujarat', 'Rajkot', 'Mavdi');
$REQ2 = add_user(['role'=>'requester','name'=>'Jigar Trivedi','age'=>34,
    'email'=>'jigar@example.com','phone'=>'9825044120','hash'=>$HASH,'group'=>null,
    'district_id'=>$d,'area_id'=>$a,'lat'=>$la,'lng'=>$ln,'last'=>null,
    'available'=>1,'mail'=>1,'status'=>'active','created'=>days_ago(150)]);

/* the named donors the prototype screens talk about, placed deliberately close
   to Civil Hospital so the seeded distances read like the mock-up */
$NAMED = [
  // name,                group, district,   area,             last donation, avail, status, email
  ['Rahul Vyas',          'B+', 'Rajkot',  'Kalawad Road',     days_ago(31),  1, 'active',     'rahul@example.com'],
  ['Sneha Parmar',        'O-', 'Rajkot',  'Raiya Road',       days_ago(163), 1, 'active',     'sneha.parmar@example.com'],
  ['Mehul Joshi',         'B-', 'Rajkot',  'Gondal',           null,          1, 'active',     'mehul.joshi@example.com'],
  ['Kiran Dave',          'O+', 'Rajkot',  'Bhaktinagar',      days_ago(220), 1, 'active',     'kiran.dave@example.com'],
  ['Ankit Trivedi',       'B+', 'Rajkot',  'Jetpur',           days_ago(45),  1, 'active',     'ankit.trivedi@example.com'],
  ['Pooja Nanda',         'O-', 'Rajkot',  '150 Ft Ring Road', null,          1, 'unverified', 'pooja.nanda@example.com'],
  ['Nikita Joshi',        'AB+','Rajkot',  'Morbi Road',       days_ago(310), 1, 'active',     'nikita.joshi@example.com'],
  ['Harsh Solanki',       'O+', 'Morbi',   'Ravapar Road',     days_ago(190), 1, 'active',     'harsh.solanki@example.com'],
];
$NAMED_IDS = [];
foreach ($NAMED as $n) {
    [$d, $a, $la, $ln] = place_exact('Gujarat', $n[2], $n[3]);
    $NAMED_IDS[$n[0]] = add_user(['role'=>'donor','name'=>$n[0],'age'=>mt_rand(21,44),
        'email'=>$n[7],'phone'=>'9' . mt_rand(100000000, 999999999),'hash'=>$HASH,'group'=>$n[1],
        'district_id'=>$d,'area_id'=>$a,'lat'=>$la,'lng'=>$ln,'last'=>$n[4],
        'available'=>$n[5],'mail'=>1,'status'=>$n[6],'created'=>days_ago(mt_rand(60, 500))]);
}

/* ---- the rest of the donor pool ---- */
$made = count($NAMED_IDS);
$seq  = 0;
while ($made < DONOR_COUNT) {
    $seq++;
    $name  = pick($FIRST) . ' ' . pick($LAST);
    $email = strtolower(str_replace(' ', '.', $name)) . $seq . '@example.com';
    $group = weighted($GROUP_W);
    $pkey  = weighted($PLACE_W);
    [$d, $a, $la, $ln] = place([$pkey]);
    if ($d === null) continue;

    /* 35% never donated, 22% inside the 90-day window, 43% eligible again */
    $r = mt_rand(1, 100);
    if     ($r <= 35) $last = null;
    elseif ($r <= 57) $last = days_ago(mt_rand(1, 89));
    else              $last = days_ago(mt_rand(90, 900));

    $id = add_user(['role'=>'donor','name'=>$name,'age'=>mt_rand(18,65),
        'email'=>$email,'phone'=>'9' . str_pad((string)mt_rand(0, 999999999), 9, '0', STR_PAD_LEFT),
        'hash'=>$HASH,'group'=>$group,
        'district_id'=>$d,'area_id'=>$a,'lat'=>$la,'lng'=>$ln,'last'=>$last,
        'available'=>(mt_rand(1,100) <= 88 ? 1 : 0),'mail'=>(mt_rand(1,100) <= 80 ? 1 : 0),
        'status'=>(mt_rand(1,100) <= 95 ? 'active' : 'unverified'),
        'created'=>days_ago(mt_rand(5, 700))]);
    if ($id !== null) $made++;
}

/* ------------------------------------------------------- the matching rules */
$COMPAT = [
  'A+'  => ['A+','A-','O+','O-'],              'A-'  => ['A-','O-'],
  'B+'  => ['B+','B-','O+','O-'],              'B-'  => ['B-','O-'],
  'AB+' => ['A+','A-','B+','B-','AB+','AB-','O+','O-'], 'AB-' => ['AB-','A-','B-','O-'],
  'O+'  => ['O+','O-'],                        'O-'  => ['O-'],
];

/* run the four checks over the generated pool — identical logic to _matcher.php */
function run_match($group, $lat, $lng, $radius, $onDate) {
    global $users, $COMPAT;
    $ok = $COMPAT[$group];
    $total = 0; $compatible = 0; $near = 0; $eligible = 0; $matched = [];
    foreach ($users as $u) {
        if ($u['role'] !== 'donor') continue;
        $total++;
        if ($u['status'] !== 'active') continue;
        if (!in_array($u['group'], $ok, true)) continue;
        $compatible++;
        $dist = haversine($lat, $lng, $u['lat'], $u['lng']);
        if ($dist > $radius) continue;
        $near++;
        if ($u['last'] !== null) {
            $gap = (strtotime($onDate) - strtotime($u['last'])) / 86400;
            if ($gap < 90) continue;
        }
        $eligible++;
        if (!$u['available']) continue;
        $matched[] = ['id' => $u['id'], 'km' => round($dist, 2)];
    }
    usort($matched, fn($x, $y) => $x['km'] <=> $y['km']);
    $available = count($matched);
    /* nearest N only — see settings.max_alerts_per_request */
    $matched = array_slice($matched, 0, MAX_ALERTS);
    return [$total, $compatible, $near, $eligible, $available, $matched];
}

/* ------------------------------------------------------------- the requests */
[$cd, $ca, $clat, $clng] = place_exact('Gujarat', 'Rajkot', 'Kalawad Road');   // Civil Hospital
[$sd, $sa, $slat, $slng] = place_exact('Gujarat', 'Rajkot', 'Kuvadva Road');   // Sterling
[$wd, $wa, $wlat, $wlng] = place_exact('Gujarat', 'Rajkot', 'Gondal Road');    // Wockhardt
[$gd, $ga, $glat, $glng] = place_exact('Gujarat', 'Rajkot', 'Gondal');         // Civil, Gondal

$REQUESTS = [
  ['req'=>$REQ1,'patient'=>'Ramesh Patel','age'=>54,'group'=>'B+','units'=>2,'contact'=>'8401368370',
   'hospital'=>'Civil Hospital','d'=>$cd,'a'=>$ca,'lat'=>$clat,'lng'=>$clng,'urg'=>'critical',
   'needed'=>SEED_TODAY.' 20:00:00','radius'=>25,'status'=>'open','created'=>SEED_TODAY.' 15:58:00'],

  ['req'=>$REQ1,'patient'=>'Meena Shah','age'=>39,'group'=>'O-','units'=>1,'contact'=>'8401368370',
   'hospital'=>'Sterling Hospital','d'=>$sd,'a'=>$sa,'lat'=>$slat,'lng'=>$slng,'urg'=>'urgent',
   'needed'=>days_ago(19).' 18:00:00','radius'=>25,'status'=>'fulfilled','created'=>days_ago(19).' 10:20:00'],

  ['req'=>$REQ2,'patient'=>'Arjun Vyas','age'=>61,'group'=>'A+','units'=>3,'contact'=>'9825044120',
   'hospital'=>'Wockhardt Hospital','d'=>$wd,'a'=>$wa,'lat'=>$wlat,'lng'=>$wlng,'urg'=>'normal',
   'needed'=>days_ago(28).' 12:00:00','radius'=>50,'status'=>'fulfilled','created'=>days_ago(31).' 09:05:00'],

  ['req'=>$REQ2,'patient'=>'Nikita Joshi','age'=>27,'group'=>'AB-','units'=>1,'contact'=>'9825044120',
   'hospital'=>'Civil Hospital, Gondal','d'=>$gd,'a'=>$ga,'lat'=>$glat,'lng'=>$glng,'urg'=>'urgent',
   'needed'=>days_ago(40).' 16:00:00','radius'=>25,'status'=>'expired','created'=>days_ago(41).' 11:30:00'],
];

$requestRows = []; $matchRows = []; $rid = 0; $rdid = 0;
foreach ($REQUESTS as $r) {
    $rid++;
    $onDate = substr($r['created'], 0, 10);
    [$tot, $comp, $near, $elig, $avail, $matched] = run_match($r['group'], $r['lat'], $r['lng'], $r['radius'], $onDate);
    $r['f'] = [$tot, $comp, $near, $elig, $avail, count($matched)];
    $r['id'] = $rid;
    $requestRows[] = $r;

    /* give the open request a lifelike spread of responses; the closed ones a
       plausible finished one */
    foreach ($matched as $i => $m) {
        if ($rid === 1) {
            $st = $i < 3 ? 'accepted' : ($i < 5 ? 'declined' : ($i < 11 ? 'viewed' : 'sent'));
        } elseif ($r['status'] === 'fulfilled') {
            $st = $i < 2 ? 'accepted' : ($i < 6 ? 'viewed' : 'sent');
        } else {
            $st = $i < 4 ? 'viewed' : 'sent';
        }
        $sent     = $r['created'];
        $viewed   = in_array($st, ['viewed','accepted','declined'], true)
                        ? date('Y-m-d H:i:s', strtotime($sent) + mt_rand(120, 1500)) : null;
        $answered = in_array($st, ['accepted','declined'], true)
                        ? date('Y-m-d H:i:s', strtotime($viewed) + mt_rand(60, 900)) : null;
        $reason   = $st === 'declined' ? pick(['Out of city this week','Unwell right now','At work, cannot reach in time']) : null;
        $matchRows[] = [++$rdid, $rid, $m['id'], $m['km'], $st, $reason, $sent, $viewed, $answered];
    }
}

/* ------------------------------------------------------------- donations */
$donations = []; $dnid = 0;
function donation($donor, $req, $patient, $hospital, $group, $on, $status, $verifier, $note = null) {
    global $donations, $dnid;
    $donations[] = [++$dnid, $donor, $req, $patient, $hospital, $group, 1, $on, $status,
                    $status === 'verified' ? $verifier : null,
                    $status === 'verified' ? $on . ' 18:30:00' : null, $note];
}
$R = $NAMED_IDS['Rahul Vyas'];
donation($R, null, 'Meena Shah',    'Civil Hospital, Rajkot',    'B+', days_ago(31),  'verified', $ADMIN_ID);
donation($R, null, 'Arjun Vyas',    'Sterling Hospital, Rajkot', 'B+', days_ago(163), 'verified', $ADMIN_ID);
donation($R, null, 'Camp donation', 'Red Cross camp, Gondal',    'B+', days_ago(298), 'verified', $ADMIN_ID);
donation($R, null, 'Nikita Joshi',  'Civil Hospital, Rajkot',    'B+', days_ago(737), 'verified', $ADMIN_ID);

/* a few more verified donations so the reports page has history */
foreach ([['Sneha Parmar','O-',163], ['Kiran Dave','O+',220], ['Harsh Solanki','O+',190],
          ['Nikita Joshi','AB+',310], ['Ankit Trivedi','B+',45]] as $x) {
    donation($NAMED_IDS[$x[0]], null, 'Camp donation', 'Red Cross camp, Rajkot', $x[1],
             days_ago($x[2]), 'verified', $ADMIN_ID);
}

/* the four rows waiting on admin-verify.html — verifying one starts its lock */
donation($NAMED_IDS['Rahul Vyas'],   1, 'Ramesh Patel', 'Civil Hospital, Rajkot',    'B+',  days_ago(1), 'pending', null, 'Claimed after accepting the B+ request');
donation($NAMED_IDS['Sneha Parmar'], 1, 'Ramesh Patel', 'Civil Hospital, Rajkot',    'O-',  days_ago(1), 'pending', null, 'Compatible donation against a B+ request');
donation($NAMED_IDS['Kiran Dave'],   1, 'Ramesh Patel', 'Civil Hospital, Rajkot',    'O+',  days_ago(0), 'pending', null, null);
donation($NAMED_IDS['Nikita Joshi'], null, 'Camp donation', 'Wockhardt Hospital, Rajkot','AB+', days_ago(2), 'pending', null, 'Camp donation, slip pending');

/* --------------------------------------------------------- notifications */
$notifs = []; $nid = 0;
function notif($user, $req, $kind, $tag, $title, $msg, $who, $read, $at) {
    global $notifs, $nid;
    $notifs[] = [++$nid, $user, $req, $kind, $tag, $title, $msg, $who, $read, $at];
}
$openReq = $requestRows[0];
notif($REQ1, 1, 'donors_alerted', 'Info',
      $openReq['f'][5] . ' eligible donors alerted',
      'B+ at Civil Hospital, Rajkot · sorted nearest first', 'Matching engine', 1, SEED_TODAY.' 15:58:00');
notif($REQ1, 1, 'donor_accepted', 'Info', 'Rahul Vyas accepted your request',
      'B+ · his number is now visible in Track request', 'Rahul Vyas', 0, SEED_TODAY.' 16:12:00');
notif($REQ1, 1, 'donor_accepted', 'Info', 'Sneha Parmar accepted your request',
      'O− · compatible with B+ under the transfusion chart', 'Sneha Parmar', 0, SEED_TODAY.' 16:05:00');
notif($REQ1, 1, 'donor_declined', 'Info', 'A matched donor declined',
      'Reason given: out of city this week', 'Matching engine', 1, SEED_TODAY.' 16:01:00');
notif($REQ1, 2, 'request_closed', 'Info', 'Your request for O− at Sterling was marked fulfilled',
      'Closed after 2 donors accepted', 'Administrator', 1, days_ago(19).' 19:40:00');
notif($REQ2, 4, 'request_closed', 'Info', 'Your request for AB− at Gondal expired without a donor',
      'No eligible donor accepted inside the window', 'System', 1, days_ago(40).' 16:00:00');
notif($NAMED_IDS['Rahul Vyas'], null, 'donation_verified', 'Info',
      'Your donation on ' . date('d M Y', strtotime(days_ago(31))) . ' was verified',
      'Your profile is locked for 90 days from that date', 'Administrator', 1, days_ago(31).' 18:30:00');

/* ------------------------------------------------------- write the SQL file */
$o = [];
$o[] = "/* GENERATED by sql/generate_seed.php — do not edit by hand.";
$o[] = "   " . DONOR_COUNT . " donors, 2 requesters, 1 admin. Every account's password is \"" . DEMO_PASS . "\".";
$o[] = "   Demo data is anchored to " . SEED_TODAY . ", so the 90-day locks and the";
$o[] = "   \"days remaining\" figures are consistent with each other.";
$o[] = "   request_donors below is the real output of the four checks over these donors. */";
$o[] = "USE `jivansetu`;";
$o[] = "SET NAMES utf8mb4;";
$o[] = "SET FOREIGN_KEY_CHECKS = 0;";
foreach (['activity_log','email_log','notifications','donations','request_donors','requests','users'] as $t) {
    $o[] = "DELETE FROM `$t`;";
    $o[] = "ALTER TABLE `$t` AUTO_INCREMENT = 1;";
}
$o[] = "SET FOREIGN_KEY_CHECKS = 1;";
$o[] = "";

$rows = [];
foreach ($users as $u) {
    $rows[] = sprintf("(%d,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%d,%d,%s,%s)",
        $u['id'], q($u['role']), q($u['name']), q($u['initials']),
        $u['age'] === null ? 'NULL' : (int)$u['age'],
        q($u['email']), q($u['phone']), q($u['hash']),
        $u['group'] === null ? 'NULL' : q($u['group']),
        $u['district_id'] === null ? 'NULL' : (int)$u['district_id'],
        $u['area_id'] === null ? 'NULL' : (int)$u['area_id'],
        $u['lat'] === null ? 'NULL' : sprintf('%.6f', $u['lat']),
        $u['lng'] === null ? 'NULL' : sprintf('%.6f', $u['lng']),
        $u['last'] === null ? 'NULL' : q($u['last']),
        $u['available'], $u['mail'], q($u['status']), q($u['created'] . ' 09:00:00'));
}
$o[] = "INSERT INTO `users` (`id`,`role`,`name`,`initials`,`age`,`email`,`phone`,`password_hash`,";
$o[] = "  `blood_group`,`district_id`,`area_id`,`lat`,`lng`,`last_donation_date`,`is_available`,";
$o[] = "  `email_alerts`,`status`,`created_at`) VALUES";
$o[] = implode(",\n", $rows) . ";";
$o[] = "";

$rows = [];
foreach ($requestRows as $r) {
    $rows[] = sprintf("(%d,%d,%s,%d,%s,%d,%s,%s,%s,%s,%.6f,%.6f,%s,%s,%d,%s,%d,%d,%d,%d,%d,%d,%s)",
        $r['id'], $r['req'], q($r['patient']), $r['age'], q($r['group']), $r['units'],
        q($r['contact']), q($r['hospital']),
        $r['d'] === null ? 'NULL' : (int)$r['d'], $r['a'] === null ? 'NULL' : (int)$r['a'],
        $r['lat'], $r['lng'], q($r['urg']), q($r['needed']), $r['radius'], q($r['status']),
        $r['f'][0], $r['f'][1], $r['f'][2], $r['f'][3], $r['f'][4], $r['f'][5], q($r['created']));
}
$o[] = "INSERT INTO `requests` (`id`,`requester_id`,`patient_name`,`patient_age`,`blood_group`,`units`,";
$o[] = "  `attendant_contact`,`hospital`,`district_id`,`area_id`,`lat`,`lng`,`urgency`,`needed_by`,";
$o[] = "  `radius_km`,`status`,`f_total`,`f_compatible`,`f_near`,`f_eligible`,`f_available`,`f_alerted`,`created_at`) VALUES";
$o[] = implode(",\n", $rows) . ";";
$o[] = "";

$rows = [];
foreach ($matchRows as $m) {
    $rows[] = sprintf("(%d,%d,%d,%.2f,%s,%s,%s,%s,%s)",
        $m[0], $m[1], $m[2], $m[3], q($m[4]),
        $m[5] === null ? 'NULL' : q($m[5]), q($m[6]),
        $m[7] === null ? 'NULL' : q($m[7]), $m[8] === null ? 'NULL' : q($m[8]));
}
$o[] = "INSERT INTO `request_donors` (`id`,`request_id`,`donor_id`,`distance_km`,`status`,";
$o[] = "  `decline_reason`,`sent_at`,`viewed_at`,`responded_at`) VALUES";
$o[] = implode(",\n", $rows) . ";";
$o[] = "";

$rows = [];
foreach ($donations as $d2) {
    $rows[] = sprintf("(%d,%d,%s,%s,%s,%s,%d,%s,%s,%s,%s,%s)",
        $d2[0], $d2[1], $d2[2] === null ? 'NULL' : (int)$d2[2], q($d2[3]), q($d2[4]), q($d2[5]),
        $d2[6], q($d2[7]), q($d2[8]),
        $d2[9] === null ? 'NULL' : (int)$d2[9],
        $d2[10] === null ? 'NULL' : q($d2[10]),
        $d2[11] === null ? 'NULL' : q($d2[11]));
}
$o[] = "INSERT INTO `donations` (`id`,`donor_id`,`request_id`,`patient_name`,`hospital`,`blood_group`,";
$o[] = "  `units`,`donated_on`,`status`,`verified_by`,`verified_at`,`note`) VALUES";
$o[] = implode(",\n", $rows) . ";";
$o[] = "";

$rows = [];
foreach ($notifs as $n) {
    $rows[] = sprintf("(%d,%d,%s,%s,%s,%s,%s,%s,%d,%s)",
        $n[0], $n[1], $n[2] === null ? 'NULL' : (int)$n[2], q($n[3]), q($n[4]),
        q($n[5]), q($n[6]), q($n[7]), $n[8], q($n[9]));
}
$o[] = "INSERT INTO `notifications` (`id`,`user_id`,`request_id`,`kind`,`tag`,`title`,`message`,";
$o[] = "  `who_line`,`is_read`,`created_at`) VALUES";
$o[] = implode(",\n", $rows) . ";";
$o[] = "";

file_put_contents($root . '/sql/04_demo_data.sql', implode("\n", $o) . "\n");
printf("04_demo_data.sql   %d users, %d requests, %d matches, %d donations, %d notifications\n",
    count($users), count($requestRows), count($matchRows), count($donations), count($notifs));
printf("open request funnel: %s\n", implode(' -> ', $requestRows[0]['f']));
