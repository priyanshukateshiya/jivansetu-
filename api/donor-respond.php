<?php
/* ============================================================================
   POST api/donor-respond.php   {id, action: accept|decline, reason?}

   Accepting is the moment the donor's phone number becomes visible to the
   requester. Nothing else in the system releases it, and the donor is the only
   one who can trigger it — not an admin, not the requester, not a timeout.

   Declining is silent and final for that request: the donor is not asked again.
   ========================================================================== */

require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/_mailer.php';

require_post();
$me = require_user('donor');

$rowId  = field_int('id');
$action = field('action');
if (!in_array($action, ['accept', 'decline'], true)) fail('Accept or decline?', 400);
if (!$rowId) fail('Which alert?', 400);

$alert = row(
    "SELECT rd.*, r.status AS request_status, r.requester_id, r.hospital, r.blood_group,
            r.patient_name, r.f_alerted, r.attendant_contact,
            a.name AS area_name
       FROM request_donors rd
       JOIN requests r ON r.id = rd.request_id
  LEFT JOIN areas a ON a.id = r.area_id
      WHERE rd.id = ?", [$rowId]);

if (!$alert)                                       fail('That alert no longer exists.', 404);
if ((int)$alert['donor_id'] !== (int)$me['id'])    fail('That alert was sent to another donor.', 403);
if (in_array($alert['status'], ['accepted', 'declined'], true)) {
    fail('You have already answered this request.', 409);
}
if ($alert['request_status'] !== 'open') {
    fail('That request has already been closed.', 409);
}

/* A donor inside their rest period must not be able to accept, even if the
   alert is sitting in an old tab. The check is repeated here because the state
   can change between the alert being sent and being answered. */
if ($action === 'accept' && lock_days_left($me['last_donation_date']) > 0) {
    fail('You are inside your ' . setting_int('donation_interval_days', 90)
       . '-day rest period and cannot accept yet.', 409);
}

$requestId = (int)$alert['request_id'];
$reason    = $action === 'decline' ? mb_substr(field('reason'), 0, 160) : null;

run("UPDATE request_donors
        SET status = ?, decline_reason = ?, responded_at = NOW(),
            viewed_at = COALESCE(viewed_at, NOW())
      WHERE id = ?",
    [$action === 'accept' ? 'accepted' : 'declined', $reason, $rowId]);

$requester = row('SELECT * FROM users WHERE id = ?', [(int)$alert['requester_id']]);
$km = (float)$alert['distance_km'];

if ($action === 'accept') {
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
        mail_send((int)$requester['id'],
            mail_requester_accepted($requester, $me, $req, $km, $pending));
    }

    log_activity((int)$me['id'], 'alert_accept', '#' . $requestId, $alert['hospital']);

    ok([
        'status'  => 'accepted',
        /* the attendant's number comes back only now, and only to this donor */
        'contact' => $alert['attendant_contact'],
        'patient' => $alert['patient_name'],
        'message' => 'Accepted. Your number has been shared with the requester'
                   . ((int)$requester['email_alerts'] === 1 ? ' and an email sent to them.' : '.'),
    ]);
}

run('INSERT INTO notifications (user_id, request_id, kind, tag, title, message, who_line)
     VALUES (?,?,?,?,?,?,?)',
    [(int)$requester['id'], $requestId, 'donor_declined', 'Info',
     'A matched donor declined',
     $reason ? 'Reason given: ' . $reason : 'No reason given.', 'Matching engine']);

log_activity((int)$me['id'], 'alert_decline', '#' . $requestId, $reason ?? '');

ok([
    'status'  => 'declined',
    'message' => 'Declined. You will not be contacted about this request again.',
]);
