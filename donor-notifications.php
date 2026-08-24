<?php
/* ============================================================================
   Donor notifications  ·  donor-notifications.php   (was donor-notifications.html)

   The alert cards a matched donor sees.

   Two things happen here that happen nowhere else:

     · Opening this page is what turns 'sent' into 'viewed'. That is the honest
       meaning of the Viewed column in the admin audit trail — it is recorded
       from the page being fetched, not guessed at from a click.

     · Accepting is the single moment a donor's phone number becomes visible to
       the requester. Not an admin, not a timeout, not the requester asking.

   Note what an alert does NOT carry: the attendant's number. That is handed
   back only in the reply to an accept, so neither side is exposed first.
   ========================================================================== */

require __DIR__ . '/inc/app.php';
require __DIR__ . '/inc/layout.php';
require __DIR__ . '/inc/widgets.php';

$me = guard('donor');
$id = (int)$me['id'];
$interval = setting_int('donation_interval_days', 90);

if (is_post()) {
    require __DIR__ . '/api/_mailer.php';

    $do = action();
    $rowId = field_int('alert');
    if (!in_array($do, ['accept', 'decline'], true)) fail('Accept or decline?', 400);
    if (!$rowId) fail('Which alert?', 400);

    $alert = row(
        "SELECT rd.*, r.status AS request_status, r.requester_id, r.hospital, r.blood_group,
                r.patient_name, r.attendant_contact, r.id AS req_id
           FROM request_donors rd
           JOIN requests r ON r.id = rd.request_id
          WHERE rd.id = ?", [$rowId]);

    if (!$alert)                                    fail('That alert no longer exists.', 404);
    if ((int)$alert['donor_id'] !== $id)            fail('That alert was sent to another donor.', 403);
    if (in_array($alert['status'], ['accepted', 'declined'], true)) {
        fail('You have already answered this request.', 409);
    }
    if ($alert['request_status'] !== 'open')        fail('That request has already been closed.', 409);

    /* A donor inside their rest period must not be able to accept, even from an
       alert sitting in an old tab. The state can change between an alert being
       sent and being answered, so the check is repeated at the moment it counts. */
    if ($do === 'accept' && lock_days_left($me['last_donation_date']) > 0) {
        fail('You are inside your ' . $interval . '-day rest period and cannot accept yet.', 409);
    }

    $requestId = (int)$alert['request_id'];
    $reason = $do === 'decline' ? mb_substr(field('reason'), 0, 160) : null;

    run("UPDATE request_donors
            SET status = ?, decline_reason = ?, responded_at = NOW(),
                viewed_at = COALESCE(viewed_at, NOW())
          WHERE id = ?",
        [$do === 'accept' ? 'accepted' : 'declined', $reason, $rowId]);

    $requester = row('SELECT * FROM users WHERE id = ?', [(int)$alert['requester_id']]);
    $km = (float)$alert['distance_km'];

    if ($do === 'accept') {
        $pending = (int)scalar(
            "SELECT COUNT(*) FROM request_donors WHERE request_id = ? AND status IN ('sent','viewed')",
            [$requestId]);

        run('INSERT INTO notifications (user_id, request_id, kind, tag, title, message, who_line)
             VALUES (?,?,?,?,?,?,?)',
            [(int)$requester['id'], $requestId, 'donor_accepted', 'Info',
             $me['name'] . ' accepted your request',
             bg_disp($me['blood_group']) . ' · ' . number_format($km, 1)
               . ' km · number ' . $me['phone'] . ' is now visible in Track request',
             $me['name']]);

        if ((int)$requester['email_alerts'] === 1) {
            $req = row('SELECT * FROM requests WHERE id = ?', [$requestId]);
            mail_send((int)$requester['id'], mail_requester_accepted($requester, $me, $req, $km, $pending));
        }

        log_activity($id, 'alert_accept', '#' . $requestId, $alert['hospital']);
        flash('Accepted. Your number has been shared with the family, and the attendant can be reached on '
            . $alert['attendant_contact'] . '.');
        redirect('donor-notifications.php');
    }

    run('INSERT INTO notifications (user_id, request_id, kind, tag, title, message, who_line)
         VALUES (?,?,?,?,?,?,?)',
        [(int)$requester['id'], $requestId, 'donor_declined', 'Info',
         'A matched donor declined',
         $reason ? 'Reason given: ' . $reason : 'No reason given.', 'Matching engine']);

    log_activity($id, 'alert_decline', '#' . $requestId, $reason ?? '');
    flash('Declined. You will not be contacted about this request again.');
    redirect('donor-notifications.php');
}

/* --------------------------------------------------------------------- read */
$open = rows(
    "SELECT rd.id, rd.status, rd.distance_km, rd.sent_at,
            r.id AS request_id, r.patient_name, r.patient_age, r.blood_group, r.units,
            r.hospital, r.urgency, r.needed_by, r.created_at,
            a.name AS area_name, u.name AS requester_name
       FROM request_donors rd
       JOIN requests r ON r.id = rd.request_id
       JOIN users u ON u.id = r.requester_id
  LEFT JOIN areas a ON a.id = r.area_id
      WHERE rd.donor_id = ? AND rd.status IN ('sent','viewed') AND r.status = 'open'
   ORDER BY FIELD(r.urgency,'critical','urgent','normal'), rd.distance_km ASC", [$id]);

$unopened = array_column(array_filter($open, fn($r) => $r['status'] === 'sent'), 'id');
$unreadCount = count($unopened);

$earlier = rows('SELECT * FROM notifications WHERE user_id = ? ORDER BY created_at DESC LIMIT 12', [$id]);
$unreadNotes = count(array_filter($earlier, fn($x) => !(int)$x['is_read']));

$daysLeft = lock_days_left($me['last_donation_date']);
$accepted = rows(
    "SELECT rd.distance_km, r.patient_name, r.hospital, r.attendant_contact, r.blood_group, r.needed_by
       FROM request_donors rd JOIN requests r ON r.id = rd.request_id
      WHERE rd.donor_id = ? AND rd.status = 'accepted' AND r.status = 'open'
   ORDER BY rd.responded_at DESC", [$id]);

page_head('Donor notifications — JivanSetu', 'donor-notif');
app_open($me, 'donor-notifications.php', 'Notifications',
         $unreadCount . ' unread · blood requests matched to you',
         'donor-notifications.php', $unreadCount + $unreadNotes);

/* seeing the card is what "viewed" means */
if ($unopened) {
    $in = implode(',', array_fill(0, count($unopened), '?'));
    run("UPDATE request_donors SET status = 'viewed', viewed_at = NOW()
          WHERE id IN ($in) AND status = 'sent'", $unopened);
}
if ($unreadNotes) run('UPDATE notifications SET is_read = 1 WHERE user_id = ?', [$id]);
?>

<?php if ($daysLeft > 0): ?>
  <div class="banner locked">
    <div class="ic">🔒</div>
    <div style="flex:1"><h3 style="font-size:18px">You are inside your rest period</h3>
      <div class="m"><?= $daysLeft ?> days remaining. The engine leaves you out of every match until then, so this
        list stays empty by design.</div></div>
  </div>
<?php elseif (!(int)$me['is_available']): ?>
  <div class="banner locked">
    <div class="ic">⏸</div>
    <div style="flex:1"><h3 style="font-size:18px">Your availability is paused</h3>
      <div class="m">You are eligible, but you have switched yourself off the matching list.</div></div>
    <div><button class="btn quiet sm" data-href="donor-dashboard.php">Turn it back on</button></div>
  </div>
<?php else: ?>
  <div class="done">You are eligible to donate. Requests within <?= setting_int('search_radius_km', 25) ?> km that
    match your group appear here.</div>
<?php endif; ?>

<?php foreach ($accepted as $a): ?>
  <div class="card" style="border-color:var(--green)">
    <div style="display:flex;align-items:center;gap:12px">
      <h3 style="flex:1">You accepted — <?= e($a['patient_name']) ?> at <?= e($a['hospital']) ?></h3>
      <span class="tag ok">Accepted</span>
    </div>
    <p class="sub" style="margin-top:6px"><?= e(bg_disp($a['blood_group'])) ?> ·
      <?= e(number_format((float)$a['distance_km'], 1)) ?> km ·
      needed by <?= e(date_or($a['needed_by'], 'j M, g:i A', 'no deadline given')) ?></p>
    <p style="margin-top:10px;font-size:14px">Attendant contact:
      <b class="num"><?= e($a['attendant_contact']) ?></b> — please call and confirm timing with the hospital.</p>
  </div>
<?php endforeach; ?>

<?php if (!$open): ?>
  <div class="card">
    <h3 style="font-size:16px">No open requests</h3>
    <p class="sub">New matches will appear here. Nothing is emailed that is not also recorded on this page.</p>
  </div>
<?php else: ?>
  <?php foreach ($open as $alert):
      $tagCls = match ($alert['urgency']) { 'critical' => 'red', 'urgent' => 'wait', default => 'mute' };
      $place  = $alert['hospital'] . ($alert['area_name'] ? ', ' . $alert['area_name'] : '');
      $when   = $alert['needed_by']
          ? (date('Y-m-d', strtotime($alert['needed_by'])) === date('Y-m-d')
              ? 'needed by ' . date('g:i A', strtotime($alert['needed_by'])) . ' today'
              : 'needed by ' . date('j M, g:i A', strtotime($alert['needed_by'])))
          : 'no deadline given';
  ?>
    <form class="ncard<?= $alert['status'] === 'sent' ? ' unread' : '' ?>" method="post" action="donor-notifications.php">
      <?= csrf_field() ?>
      <input type="hidden" name="alert" value="<?= (int)$alert['id'] ?>">
      <div>
        <span class="tag <?= $tagCls ?>"><?= e(ucfirst($alert['urgency'])) ?></span>
        <h4><?= e(bg_disp($alert['blood_group'])) ?> needed at <?= e($place) ?></h4>
        <div class="meta"><?= (int)$alert['units'] ?> unit<?= (int)$alert['units'] === 1 ? '' : 's' ?> ·
          <?= e(number_format((float)$alert['distance_km'], 1)) ?> km away · <?= e($when) ?></div>
        <div class="who2"><?= e($alert['requester_name']) ?> · <?= e(time_ago($alert['created_at'])) ?>
          · patient <?= e($alert['patient_name']) ?><?= $alert['patient_age'] ? ', ' . (int)$alert['patient_age'] : '' ?></div>
      </div>
      <div>
        <div class="nact">
          <button class="btn sm" name="do" value="accept"
                  data-confirm="Accept? Your phone number is shared with the family as soon as you do."
                  <?= $daysLeft > 0 ? 'disabled' : '' ?>>Accept</button>
          <button class="btn quiet sm" name="do" value="decline">Decline</button>
        </div>
        <input name="reason" placeholder="Reason (optional)" style="margin-top:8px;font-size:12.5px">
        <div class="sub" style="text-align:right;margin-top:8px">Your number is shared only if you accept</div>
      </div>
    </form>
  <?php endforeach; ?>
<?php endif; ?>

<div class="card">
  <h3 style="font-size:15px">Earlier</h3>
  <?php if (!$earlier): ?>
    <p class="sub" style="margin-top:8px">Nothing yet.</p>
  <?php else: ?>
    <table style="margin-top:8px">
      <tbody>
        <?php foreach ($earlier as $notification): ?>
          <tr>
            <td><?= e($notification['title']) ?>
              <?php if ($notification['message'] !== ''): ?><div class="sub"><?= e($notification['message']) ?></div><?php endif; ?>
            </td>
            <td style="text-align:right;color:var(--mut);white-space:nowrap"><?= e(time_ago($notification['created_at'])) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>

<?php app_close(); page_foot(); ?>
