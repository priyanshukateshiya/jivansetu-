<?php
/* ============================================================================
   Requester notifications  ·  requester-notifications.php

   The inbox. Rows are written by the engine when donors are alerted, and by
   api/donor-respond.php when one of them answers — so what appears here is a
   record of things that happened, not a summary somebody remembered to update.

   Opening the page is what marks them read, which is why the count on the bell
   drops the moment you arrive and not before.
   ========================================================================== */

require __DIR__ . '/inc/app.php';
require __DIR__ . '/inc/layout.php';
require __DIR__ . '/inc/widgets.php';

$me = guard('requester');
$id = (int)$me['id'];

$all = rows('SELECT * FROM notifications WHERE user_id = ? ORDER BY created_at DESC LIMIT 60', [$id]);

$today = []; $earlier = [];
foreach ($all as $notification) {
    if (date('Y-m-d', strtotime($notification['created_at'])) === date('Y-m-d')) $today[] = $notification;
    else $earlier[] = $notification;
}

$unreadBefore = count(array_filter($all, fn($x) => !(int)$x['is_read']));

/* an open request to jump to from the "Open the request" button */
$openId = (int)scalar("SELECT id FROM requests WHERE requester_id = ? AND status = 'open'
                        ORDER BY created_at DESC LIMIT 1", [$id]);

page_head('Requester notifications — JivanSetu', 'req-notif');
app_open($me, 'requester-notifications.php', 'Notifications',
         'Updates on the donors matched to your requests', 'requester-notifications.php', $unreadBefore);

/* reading the page is what "read" means */
if ($unreadBefore > 0) run('UPDATE notifications SET is_read = 1 WHERE user_id = ?', [$id]);
?>

<div class="done">Alerts stay here until you open them, so nothing is missed if you were offline when a donor answered.</div>

<div class="card">
  <h3>Today</h3>
  <div style="margin-top:14px"><?= notification_rows($today) ?></div>
  <?php if ($openId): ?>
    <div style="margin-top:16px"><button class="btn sm" data-href="track-request.php?id=<?= $openId ?>">Open the request</button></div>
  <?php endif; ?>
</div>

<div class="card">
  <h3 style="font-size:15px">Earlier</h3>
  <?php if (!$earlier): ?>
    <p class="sub" style="margin-top:8px">Nothing older than today.</p>
  <?php else: ?>
    <table style="margin-top:8px">
      <tbody>
        <?php foreach ($earlier as $notification): ?>
          <tr>
            <td><?= e($notification['title']) ?>
              <?php if ($notification['message'] !== ''): ?>
                <div class="sub"><?= e($notification['message']) ?></div>
              <?php endif; ?>
            </td>
            <td style="text-align:right;color:var(--mut);white-space:nowrap"><?= e(time_ago($notification['created_at'])) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>

<?php app_close(); page_foot(); ?>
