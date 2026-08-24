<?php
/* ============================================================================
   GET  api/notifications.php          → the inbox, split into today / earlier
   POST api/notifications.php {read:1} → mark them read

   Alerts stay here until they are opened, so nothing is missed by a requester
   who was offline when a donor answered.
   ========================================================================== */

require_once __DIR__ . '/_bootstrap.php';

$me = require_user();
$id = (int)$me['id'];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    run('UPDATE notifications SET is_read = 1 WHERE user_id = ?', [$id]);
    ok(['unread' => 0]);
}

$raw = rows(
    'SELECT * FROM notifications WHERE user_id = ? ORDER BY created_at DESC LIMIT 40', [$id]);

/* the icon each kind gets in the row — kept here so the page does not have to
   own a second copy of the mapping */
$face = [
    'donor_accepted'    => ['✓', 'ok'],
    'donor_declined'    => ['✕', 'mute'],
    'donors_alerted'    => ['◆', 'soft'],
    'donation_verified' => ['✓', 'ok'],
    'eligible_again'    => ['✓', 'ok'],
    'request_closed'    => ['●', 'mute'],
    'request_alert'     => ['!', 'red'],
    'system'            => ['·', 'soft'],
];

$today = []; $earlier = [];
foreach ($raw as $n) {
    [$icon, $cls] = $face[$n['kind']] ?? ['·', 'soft'];
    $item = [
        'id'        => (int)$n['id'],
        'requestId' => $n['request_id'] === null ? null : (int)$n['request_id'],
        'kind'      => $n['kind'],
        'icon'      => $icon,
        'cls'       => $cls,
        'title'     => $n['title'],
        'message'   => $n['message'],
        'who'       => $n['who_line'],
        'unread'    => !(int)$n['is_read'],
        'at'        => $n['created_at'],
        'time'      => date('g:i A', strtotime($n['created_at'])),
        'ago'       => time_ago($n['created_at']),
    ];
    if (date('Y-m-d', strtotime($n['created_at'])) === date('Y-m-d')) $today[] = $item;
    else $earlier[] = $item;
}

ok([
    'today'   => $today,
    'earlier' => $earlier,
    'unread'  => count(array_filter($raw, fn($n) => !(int)$n['is_read'])),
]);
