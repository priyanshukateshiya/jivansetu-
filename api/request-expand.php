<?php
/* ============================================================================
   POST api/request-expand.php   {id}

   Widen the search: 25 → 50 → 100 km, the steps stored in settings.radius_steps.

   Re-running the engine at the wider radius picks up the donors the first pass
   was right to leave out. Anyone already alerted is excluded, so nobody is
   messaged twice about the same patient.
   ========================================================================== */

require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/_matcher.php';

require_post();
$me = require_user('requester');

$requestId = field_int('id');
if (!$requestId) {
    $requestId = (int)scalar(
        "SELECT id FROM requests WHERE requester_id = ? AND status = 'open'
          ORDER BY created_at DESC LIMIT 1", [(int)$me['id']]);
}
if (!$requestId) fail('You have no open request to widen.', 404);

$req = row('SELECT * FROM requests WHERE id = ?', [$requestId]);
if (!$req) fail('That request does not exist.', 404);
if ((int)$req['requester_id'] !== (int)$me['id']) fail('That request belongs to another account.', 403);
if ($req['status'] !== 'open') fail('That request is already closed.', 409);

$steps   = array_map('intval', explode(',', setting('radius_steps', '25,50,100')));
$current = (int)$req['radius_km'];
$next    = null;
foreach ($steps as $s) { if ($s > $current) { $next = $s; break; } }

if ($next === null) {
    fail('Already searching the widest radius of ' . max($steps) . ' km.', 409);
}

run('UPDATE requests SET radius_km = ? WHERE id = ?', [$next, $requestId]);
$funnel = matcher_run_for_request($requestId);

log_activity((int)$me['id'], 'request_expand', '#' . $requestId, $current . ' km -> ' . $next . ' km');

ok([
    'radius'  => $next,
    'added'   => $funnel['alerted'],
    'funnel'  => $funnel,
    'message' => $funnel['alerted'] > 0
        ? 'Radius widened to ' . $next . ' km. ' . $funnel['alerted'] . ' more eligible donors alerted.'
        : 'Radius widened to ' . $next . ' km, but no new eligible donor was found.',
]);
