<?php
/* ============================================================================
   POST api/request-close.php   {id, status: fulfilled|closed}

   Closing a request is not just a status change — every donor still waiting on
   it is told, so nobody turns up at a hospital for a patient who has already
   been helped.

   The requester may close their own; an admin may close any.
   ========================================================================== */

require_once __DIR__ . '/_bootstrap.php';

require_post();
$me = require_user('requester', 'admin');

$requestId = field_int('id');
$status    = field('status', 'fulfilled');
if (!in_array($status, ['fulfilled', 'closed', 'expired'], true)) {
    fail('A request can be marked fulfilled, closed or expired.', 400);
}
if (!$requestId) fail('Which request?', 400);

$req = row('SELECT * FROM requests WHERE id = ?', [$requestId]);
if (!$req) fail('That request does not exist.', 404);
if ($me['role'] !== 'admin' && (int)$req['requester_id'] !== (int)$me['id']) {
    fail('That request belongs to another account.', 403);
}
if ($req['status'] !== 'open') fail('That request is already closed.', 409);

run('UPDATE requests SET status = ?, closed_at = NOW() WHERE id = ?', [$status, $requestId]);

/* tell the donors who were still holding it open */
$waiting = rows(
    "SELECT donor_id FROM request_donors
      WHERE request_id = ? AND status IN ('sent','viewed')", [$requestId]);

$label = bg_disp($req['blood_group']) . ' at ' . $req['hospital'];
$note  = $status === 'fulfilled'
    ? 'The patient has been helped. No action is needed from you.'
    : 'The request was closed by ' . ($me['role'] === 'admin' ? 'an administrator' : 'the requester') . '.';

$ins = db()->prepare(
    'INSERT INTO notifications (user_id, request_id, kind, tag, title, message, who_line)
     VALUES (?,?,?,?,?,?,?)');
foreach ($waiting as $w) {
    $ins->execute([(int)$w['donor_id'], $requestId, 'request_closed', 'Info',
                   'Request closed — ' . $label, $note, 'JivanSetu']);
}

/* and the requester, when it was an admin who closed it */
if ($me['role'] === 'admin') {
    $ins->execute([(int)$req['requester_id'], $requestId, 'request_closed', 'Info',
                   'Your request for ' . $label . ' was closed',
                   'Closed by an administrator.', 'Administrator']);
}

log_activity((int)$me['id'], 'request_' . $status, '#' . $requestId, $label);

ok([
    'status'   => $status,
    'informed' => count($waiting),
    'message'  => $status === 'fulfilled'
        ? 'Request marked as fulfilled. ' . count($waiting) . ' remaining donors have been informed.'
        : 'Request closed. ' . count($waiting) . ' remaining donors have been informed.',
]);
