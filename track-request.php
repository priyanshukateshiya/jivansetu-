<?php
/* ============================================================================
   Track request  ·  track-request.php   (was track-request.html)

   THE ONE RULE THIS SCREEN EXISTS TO ENFORCE: a donor's phone number is printed
   only when that donor's status is 'accepted'. It is left out on the server —
   the browser is never sent a hidden number to conceal with CSS. View the
   source of this page and the numbers of donors who have not accepted are
   simply not in it.
   ========================================================================== */

require __DIR__ . '/inc/app.php';
require __DIR__ . '/inc/layout.php';
require __DIR__ . '/inc/widgets.php';

$me = guard('requester', 'admin');
$id = (int)$me['id'];

/* no id given → this requester's most recent open request, which is what the
   redirect after raising one wants */
$requestId = field_int('id') ?: (int)scalar(
    "SELECT id FROM requests WHERE requester_id = ? ORDER BY status = 'open' DESC, created_at DESC LIMIT 1", [$id]);

$req = $requestId ? row(
    "SELECT r.*, a.name AS area_name, u.name AS requester_name
       FROM requests r
       JOIN users u ON u.id = r.requester_id
  LEFT JOIN areas a ON a.id = r.area_id
      WHERE r.id = ?", [$requestId]) : null;

if ($req && $me['role'] !== 'admin' && (int)$req['requester_id'] !== $id) {
    fail('That request belongs to another account.', 403);
}

/* ------------------------------------------------------------------ actions */
if (is_post()) {
    if (!$req) fail('That request does not exist.', 404);
    if ($req['status'] !== 'open') fail('That request is already closed.', 409);
    $do = action();

    if (str_starts_with($do, 'remind:')) {
        $donorId = (int)substr($do, 7);
        $alert = row('SELECT * FROM request_donors WHERE request_id = ? AND donor_id = ?', [$requestId, $donorId]);
        if (!$alert) fail('That donor was not alerted for this request.', 404);
        if (in_array($alert['status'], ['accepted', 'declined'], true)) {
            fail('That donor has already answered.', 409);
        }

        run('INSERT INTO notifications (user_id, request_id, kind, tag, title, message, who_line)
             VALUES (?,?,?,?,?,?,?)',
            [$donorId, $requestId, 'request_alert',
             ucfirst($req['urgency']) === 'Critical' ? 'Critical' : 'Urgent',
             'Reminder — ' . bg_disp($req['blood_group']) . ' still needed at ' . $req['hospital'],
             'The family is still waiting for an answer. Your number stays hidden unless you accept.',
             'JivanSetu']);

        log_activity($id, 'donor_remind', '#' . $requestId, 'donor #' . $donorId);
        flash('Reminder sent. The donor’s number stays hidden until they accept.');
        redirect('track-request.php?id=' . $requestId);
    }

    if ($do === 'expand') {
        require __DIR__ . '/api/_matcher.php';
        $steps   = array_map('intval', explode(',', setting('radius_steps', '25,50,100')));
        $current = (int)$req['radius_km'];
        $next    = null;
        foreach ($steps as $s) { if ($s > $current) { $next = $s; break; } }
        if ($next === null) fail('Already searching the widest radius of ' . max($steps) . ' km.', 409);

        run('UPDATE requests SET radius_km = ? WHERE id = ?', [$next, $requestId]);
        $funnel = matcher_run_for_request($requestId);
        log_activity($id, 'request_expand', '#' . $requestId, $current . ' km -> ' . $next . ' km');

        flash($funnel['alerted'] > 0
            ? 'Radius widened to ' . $next . ' km. ' . $funnel['alerted'] . ' more eligible donors alerted.'
            : 'Radius widened to ' . $next . ' km, but no new eligible donor was found.');
        redirect('track-request.php?id=' . $requestId . '&new=1');
    }

    fail('Unknown action.', 400);
}

$donors = $req ? rows(
    "SELECT rd.*, u.name, u.initials, u.photo, u.blood_group, u.phone
       FROM request_donors rd
       JOIN users u ON u.id = rd.donor_id
      WHERE rd.request_id = ?
   ORDER BY rd.distance_km ASC", [$requestId]) : [];

$by = fn(string $s) => count(array_filter($donors, fn($d) => $d['status'] === $s));
$viewed = $by('viewed') + $by('accepted') + $by('declined');

$maxRadius = max(array_map('intval', explode(',', setting('radius_steps', '25,50,100'))));
$showFunnel = field('new') === '1';

page_head('Track request — JivanSetu', 'track');
app_open(
    $me, 'track-request.php',
    $req ? bg_disp($req['blood_group']) . ' at ' . $req['hospital'] . ($req['area_name'] ? ', ' . $req['area_name'] : '')
         : 'Track request',
    $req ? count($donors) . ' donors notified · ' . ($req['status'] === 'open'
            ? time_left($req['needed_by']) . ' remaining'
            : 'request ' . $req['status'])
         : 'Nothing to track yet'
);

if (!$req):
?>
  <div class="card">
    <h3>No request to track</h3>
    <p class="sub" style="margin-top:6px">Raise one and the matched donors will be listed here, nearest first.</p>
    <div style="margin-top:16px"><button class="btn" data-href="raise-request.php">Raise a request</button></div>
  </div>
<?php else: ?>

  <div class="grid g4">
    <div class="stat"><div class="v num"><?= n(count($donors)) ?></div><div class="l">Alerts sent</div></div>
    <div class="stat wait"><div class="v num"><?= n($viewed) ?></div><div class="l">Viewed</div></div>
    <div class="stat ok"><div class="v num"><?= n($by('accepted')) ?></div><div class="l">Accepted</div></div>
    <div class="stat mute"><div class="v num"><?= n($by('declined')) ?></div><div class="l">Declined</div></div>
  </div>

  <?php if ($showFunnel): ?>
    <div class="card">
      <h3>What the engine just did</h3>
      <p class="sub" style="margin-bottom:14px">Four checks, one pass over the donor table. Every figure below is
        a count the engine actually produced.</p>
      <?= funnel_html([
            'total'      => (int)$req['f_total'],
            'compatible' => (int)$req['f_compatible'],
            'near'       => (int)$req['f_near'],
            'eligible'   => (int)$req['f_eligible'],
            'available'  => (int)$req['f_available'],
            'alerted'    => (int)$req['f_alerted'],
          ], bg_disp($req['blood_group']), (int)$req['radius_km'],
             setting_int('donation_interval_days', 90), true) ?>
    </div>
  <?php endif; ?>

  <form class="card" method="post" action="track-request.php?id=<?= (int)$req['id'] ?>">
    <?= csrf_field() ?>
    <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap">
      <div style="flex:1"><h3>Matched donors</h3>
        <p class="sub">Sorted by distance from the hospital · searching <?= (int)$req['radius_km'] ?> km</p></div>
      <?php if ($req['status'] === 'open' && (int)$req['radius_km'] < $maxRadius): ?>
        <button class="btn ghost sm" name="do" value="expand" data-busy="Re-running the engine…">
          Expand radius to <?= (int)(array_values(array_filter(
              array_map('intval', explode(',', setting('radius_steps', '25,50,100'))),
              fn($s) => $s > (int)$req['radius_km']))[0] ?? $maxRadius) ?> km</button>
      <?php endif; ?>
    </div>
    <div style="margin-top:16px"><?= donor_rows($donors, (int)$req['id'], $req['status'] === 'open') ?></div>
    <p class="sub" style="margin-top:14px">A number appears above only after that donor accepts. Until then it is
      not sent to this page at all.</p>
  </form>
<?php endif; ?>

<?php app_close(); page_foot(); ?>
