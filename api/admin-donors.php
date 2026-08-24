<?php
/* ============================================================================
   GET  api/admin-donors.php?district_id=&group=&status=&q=&page=
   POST api/admin-donors.php {id, action: block|unblock|activate|set_group, group?}

   The donor register. Filters are applied in SQL, not by fetching everyone and
   hiding rows in the browser — with 800 donors that difference is invisible,
   with 80,000 it is the whole page.

   set_group exists because a donor cannot change their own verified group
   (see api/profile.php). Correcting a typo is an administrator's job, and it is
   logged.
   ========================================================================== */

require_once __DIR__ . '/_bootstrap.php';

$me = require_user('admin');
$interval = setting_int('donation_interval_days', 90);

/* ----------------------------------------------------------------- action */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $id     = field_int('id');
    $action = field('action');
    $donor  = $id ? row("SELECT * FROM users WHERE id = ? AND role = 'donor'", [$id]) : null;
    if (!$donor) fail('That donor does not exist.', 404);

    switch ($action) {
        case 'block':
            run("UPDATE users SET status = 'blocked' WHERE id = ?", [$id]);
            log_activity((int)$me['id'], 'donor_block', '#' . $id, $donor['name']);
            ok(['status' => 'blocked',
                'message' => $donor['name'] . ' is blocked and will not appear in any future match.']);

        case 'unblock':
        case 'activate':
            run("UPDATE users SET status = 'active' WHERE id = ?", [$id]);
            log_activity((int)$me['id'], 'donor_activate', '#' . $id, $donor['name']);
            ok(['status' => 'active', 'message' => $donor['name'] . ' is active again.']);

        case 'set_group':
            $g = bg_norm(field('group'));
            if (!bg_valid($g)) fail('That is not a blood group.', 400);
            run('UPDATE users SET blood_group = ? WHERE id = ?', [$g, $id]);
            log_activity((int)$me['id'], 'donor_set_group', '#' . $id,
                         $donor['name'] . ': ' . bg_disp($donor['blood_group']) . ' -> ' . bg_disp($g));
            ok(['group' => bg_disp($g),
                'message' => $donor['name'] . "'s blood group corrected to " . bg_disp($g) . '.']);

        default:
            fail('Unknown action.', 400);
    }
}

/* ------------------------------------------------------------------ list */
$where = ["u.role = 'donor'"];
$args  = [];

if ($d = field_int('district_id')) { $where[] = 'u.district_id = ?'; $args[] = $d; }

$g = field('group');
if ($g !== '' && $g !== 'all') {
    $g = bg_norm($g);
    if (!bg_valid($g)) fail('That is not a blood group.', 400);
    $where[] = 'u.blood_group = ?'; $args[] = $g;
}

switch (field('status', 'all')) {
    case 'eligible':
        $where[] = '(u.last_donation_date IS NULL OR DATEDIFF(CURDATE(), u.last_donation_date) >= ?)';
        $args[] = $interval; break;
    case 'locked':
        $where[] = '(u.last_donation_date IS NOT NULL AND DATEDIFF(CURDATE(), u.last_donation_date) < ?)';
        $args[] = $interval; break;
    case 'blocked':     $where[] = "u.status = 'blocked'";    break;
    case 'unverified':  $where[] = "u.status = 'unverified'"; break;
    case 'unavailable': $where[] = 'u.is_available = 0';      break;
}

if (($q = field('q')) !== '') {
    $where[] = '(u.name LIKE ? OR u.email LIKE ? OR u.phone LIKE ?)';
    array_push($args, "%$q%", "%$q%", "%$q%");
}

$sql   = implode(' AND ', $where);
$total = (int)scalar("SELECT COUNT(*) FROM users u WHERE $sql", $args);

$perPage = 50;
$page    = max(1, field_int('page', 1));
$offset  = ($page - 1) * $perPage;

$list = rows(
    "SELECT u.*, d.name AS district, a.name AS area,
            (SELECT COUNT(*) FROM donations dn WHERE dn.donor_id = u.id AND dn.status = 'verified') AS donations
       FROM users u
  LEFT JOIN districts d ON d.id = u.district_id
  LEFT JOIN areas a     ON a.id = u.area_id
      WHERE $sql
   ORDER BY u.name ASC
      LIMIT $perPage OFFSET $offset", $args);

ok([
    'donors' => array_map(function ($u) {
        $left = lock_days_left($u['last_donation_date']);
        return [
            'id'        => (int)$u['id'],
            'name'      => $u['name'],
            'initials'  => $u['initials'] ?: initials_of($u['name']),
            'group'     => bg_disp($u['blood_group']),
            'city'      => $u['area'] ?: ($u['district'] ?: '—'),
            'district'  => $u['district'],
            'email'     => $u['email'],
            'phone'     => $u['phone'],
            'last'      => $u['last_donation_date'] ? date('j M Y', strtotime($u['last_donation_date'])) : 'Never',
            'eligible'  => $left === 0,
            'daysLeft'  => $left,
            'available' => (bool)$u['is_available'],
            'account'   => $u['status'],
            'donations' => (int)$u['donations'],
        ];
    }, $list),
    'total'    => $total,
    'page'     => $page,
    'perPage'  => $perPage,
    'pages'    => (int)ceil($total / $perPage),
    'locked'   => (int)scalar(
        "SELECT COUNT(*) FROM users
          WHERE role = 'donor' AND last_donation_date IS NOT NULL
            AND DATEDIFF(CURDATE(), last_donation_date) < ?", [$interval]),
    'allDonors' => (int)scalar("SELECT COUNT(*) FROM users WHERE role = 'donor'"),
    'districts' => rows(
        "SELECT d.id, d.name, COUNT(*) AS n
           FROM users u JOIN districts d ON d.id = u.district_id
          WHERE u.role = 'donor'
       GROUP BY d.id, d.name ORDER BY n DESC"),
]);
