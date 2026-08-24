<?php
/* ============================================================================
   Donors  ·  admin-donors.php   (was admin-donors.html)

   The donor register. Five rows of made-up names became the real table, and the
   filters are applied in SQL rather than by fetching everyone and hiding rows
   in the browser. With 800 donors that difference is invisible; with 80,000 it
   is the whole page.

   Correcting a blood group lives here because a donor cannot change their own
   (see inc/profile-actions.php). It is an administrator's job, and it is
   written to activity_log with the old value and the new one.
   ========================================================================== */

require __DIR__ . '/inc/app.php';
require __DIR__ . '/inc/layout.php';

$me = guard('admin');
$interval = setting_int('donation_interval_days', 90);

/* the filters travel with every redirect so an action does not throw away the
   list the administrator was looking at */
$query = http_build_query(array_filter([
    'district_id' => field_int('district_id') ?: null,
    'group'       => field('group') ?: null,
    'status'      => field('status', 'all') !== 'all' ? field('status') : null,
    'q'           => field('q') ?: null,
    'page'        => field_int('page', 1) > 1 ? field_int('page') : null,
]));
$backTo = 'admin-donors.php' . ($query ? '?' . $query : '');

/* ------------------------------------------------------------------ actions */
if (is_post()) {
    $do = action();
    if (!preg_match('/^(block|activate|group):(\d+)$/', $do, $m)) fail('Unknown action.', 400);
    [$all, $what, $donorId] = $m;
    $donorId = (int)$donorId;

    $donor = row("SELECT * FROM users WHERE id = ? AND role = 'donor'", [$donorId]);
    if (!$donor) fail('That donor does not exist.', 404);

    if ($what === 'block') {
        run("UPDATE users SET status = 'blocked' WHERE id = ?", [$donorId]);
        log_activity((int)$me['id'], 'donor_block', '#' . $donorId, $donor['name']);
        flash($donor['name'] . ' is blocked and will not appear in any future match.');
    } elseif ($what === 'activate') {
        run("UPDATE users SET status = 'active' WHERE id = ?", [$donorId]);
        log_activity((int)$me['id'], 'donor_activate', '#' . $donorId, $donor['name']);
        flash($donor['name'] . ' is active again.');
    } else {
        $g = bg_norm(field('group_' . $donorId));
        if (!bg_valid($g)) fail('That is not a blood group.', 400);
        run('UPDATE users SET blood_group = ? WHERE id = ?', [$g, $donorId]);
        log_activity((int)$me['id'], 'donor_set_group', '#' . $donorId,
                     $donor['name'] . ': ' . bg_disp($donor['blood_group']) . ' -> ' . bg_disp($g));
        flash($donor['name'] . "'s blood group corrected to " . bg_disp($g) . '.');
    }
    redirect($backTo);
}

/* -------------------------------------------------------------------- list */
$where = ["u.role = 'donor'"];
$args  = [];

$districtId = field_int('district_id');
if ($districtId) { $where[] = 'u.district_id = ?'; $args[] = $districtId; }

$groupFilter = field('group');
if ($groupFilter !== '' && $groupFilter !== 'all') {
    $g = bg_norm($groupFilter);
    if (bg_valid($g)) { $where[] = 'u.blood_group = ?'; $args[] = $g; }
}

$statusFilter = field('status', 'all');
switch ($statusFilter) {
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

$q = field('q');
if ($q !== '') {
    $where[] = '(u.name LIKE ? OR u.email LIKE ? OR u.phone LIKE ?)';
    array_push($args, "%$q%", "%$q%", "%$q%");
}

$sql   = implode(' AND ', $where);
$total = (int)scalar("SELECT COUNT(*) FROM users u WHERE $sql", $args);

$perPage = 40;
$pages   = max(1, (int)ceil($total / $perPage));
$page    = min($pages, max(1, field_int('page', 1)));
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

$districts = rows(
    "SELECT d.id, d.name, COUNT(*) AS n
       FROM users u JOIN districts d ON d.id = u.district_id
      WHERE u.role = 'donor'
   GROUP BY d.id, d.name ORDER BY n DESC");

$allDonors = (int)scalar("SELECT COUNT(*) FROM users WHERE role = 'donor'");
$lockedAll = (int)scalar(
    "SELECT COUNT(*) FROM users
      WHERE role = 'donor' AND last_donation_date IS NOT NULL
        AND DATEDIFF(CURDATE(), last_donation_date) < ?", [$interval]);

$statuses = [
    'all' => 'All', 'eligible' => 'Eligible', 'locked' => 'Locked',
    'unavailable' => 'Paused', 'blocked' => 'Blocked', 'unverified' => 'Unverified',
];

page_head('Admin · Donors — JivanSetu', 'admin-donors');
app_open($me, 'admin-donors.php', 'Donors',
         n($allDonors) . ' registered · ' . n($lockedAll) . ' currently locked');
?>

<form class="card" method="get" action="admin-donors.php">
  <div class="row r3">
    <div><label class="f" for="fd">District</label>
      <select id="fd" name="district_id" data-autosubmit>
        <option value="">All districts</option>
        <?php foreach ($districts as $d): ?>
          <option value="<?= (int)$d['id'] ?>"<?= (int)$d['id'] === $districtId ? ' selected' : '' ?>>
            <?= e($d['name']) ?> · <?= n((int)$d['n']) ?></option>
        <?php endforeach; ?>
      </select></div>
    <div><label class="f" for="fg">Blood group</label>
      <select id="fg" name="group" data-autosubmit>
        <option value="">All groups</option>
        <?php foreach (BLOOD_GROUPS as $g): ?>
          <option value="<?= e($g) ?>"<?= bg_norm($groupFilter) === $g ? ' selected' : '' ?>><?= e(bg_disp($g)) ?></option>
        <?php endforeach; ?>
      </select></div>
    <div><label class="f" for="fs">Status</label>
      <select id="fs" name="status" data-autosubmit>
        <?php foreach ($statuses as $key => $label): ?>
          <option value="<?= e($key) ?>"<?= $statusFilter === $key ? ' selected' : '' ?>><?= e($label) ?></option>
        <?php endforeach; ?>
      </select></div>
  </div>
  <div class="row r2" style="margin-top:14px;align-items:end">
    <div><label class="f" for="fq">Search name, email or phone</label>
      <input id="fq" name="q" value="<?= e($q) ?>" placeholder="Rahul, rahul@…, 97141…"></div>
    <div style="display:flex;gap:10px">
      <button class="btn sm" data-nolock>Search</button>
      <button type="button" class="btn quiet sm" data-href="admin-donors.php">Clear filters</button>
    </div>
  </div>
</form>

<div class="card">
  <div style="display:flex;align-items:center;gap:10px">
    <h3 style="flex:1">Donor list</h3>
    <span class="tag soft"><?= n($total) ?> match<?= $total === 1 ? '' : 'es' ?></span>
  </div>

  <?php if (!$list): ?>
    <p class="sub" style="margin-top:10px">No donor matches those filters.</p>
  <?php else: ?>
    <form method="post" action="<?= e($backTo) ?>">
      <?= csrf_field() ?>
      <table style="margin-top:12px">
        <thead><tr><th>Name</th><th>Group</th><th>City</th><th>Last donation</th><th>Eligibility</th><th>Account</th><th>Action</th></tr></thead>
        <tbody>
          <?php foreach ($list as $u):
              $left = lock_days_left($u['last_donation_date']);
          ?>
            <tr>
              <td class="who-name"><?= e($u['name']) ?>
                <div class="sub"><?= e($u['email']) ?> · <?= (int)$u['donations'] ?> verified</div></td>
              <td>
                <select name="group_<?= (int)$u['id'] ?>" style="width:78px;padding:6px 8px;font-size:12.5px">
                  <?php foreach (BLOOD_GROUPS as $g): ?>
                    <option value="<?= e($g) ?>"<?= $u['blood_group'] === $g ? ' selected' : '' ?>><?= e(bg_disp($g)) ?></option>
                  <?php endforeach; ?>
                </select>
                <button class="btn quiet sm" name="do" value="group:<?= (int)$u['id'] ?>"
                        style="margin-top:6px;padding:4px 10px;font-size:11.5px"
                        data-confirm="Correct this donor's verified blood group?">Set</button>
              </td>
              <td><?= e($u['area'] ?: ($u['district'] ?: '—')) ?></td>
              <td><?= e(date_or($u['last_donation_date'])) ?></td>
              <td><?= $left === 0
                      ? '<span class="tag ok">Eligible</span>'
                      : '<span class="tag wait">Locked · ' . $left . ' days</span>' ?>
                <?= (int)$u['is_available'] ? '' : ' <span class="tag mute">Paused</span>' ?></td>
              <td><?= status_tag($u['status']) ?></td>
              <td>
                <?php if ($u['status'] === 'blocked'): ?>
                  <button class="btn quiet sm" name="do" value="activate:<?= (int)$u['id'] ?>">Unblock</button>
                <?php else: ?>
                  <button class="btn quiet sm" name="do" value="block:<?= (int)$u['id'] ?>"
                          data-confirm="Block <?= e($u['name']) ?>? They will not appear in any future match.">Block</button>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </form>

    <?php if ($pages > 1): ?>
      <div style="display:flex;gap:8px;align-items:center;margin-top:16px;flex-wrap:wrap">
        <span class="sub">Page <?= $page ?> of <?= $pages ?></span>
        <?php if ($page > 1): ?>
          <button class="btn quiet sm" data-href="admin-donors.php?<?= e(http_build_query(array_merge($_GET, ['page' => $page - 1]))) ?>">Previous</button>
        <?php endif; ?>
        <?php if ($page < $pages): ?>
          <button class="btn quiet sm" data-href="admin-donors.php?<?= e(http_build_query(array_merge($_GET, ['page' => $page + 1]))) ?>">Next</button>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  <?php endif; ?>
</div>

<?php app_close(); page_foot(); ?>
