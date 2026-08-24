<?php
/* ============================================================================
   GET api/mail-preview.php?kind=donor|requester

   "See the email a donor gets" on the donor dashboard. It returns the output of
   the real template in api/_mailer.php, filled from real rows — so what the
   preview shows and what PHPMailer would send cannot drift apart.

   If the donor has a live alert, that alert is previewed. Otherwise the most
   recent request in the system is used as the example, and `sample` comes back
   true so the page can say so.
   ========================================================================== */

require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/_mailer.php';

$me   = require_user();
$kind = field('kind', 'donor');
if (!in_array($kind, ['donor', 'requester'], true)) fail('kind must be donor or requester.', 400);

/* the donor's own open alert first, then any recent request as an example */
$sample = false;
$pair = null;

if ($me['role'] === 'donor') {
    $pair = row(
        "SELECT rd.distance_km, r.id AS request_id
           FROM request_donors rd
           JOIN requests r ON r.id = rd.request_id
          WHERE rd.donor_id = ? AND r.status = 'open'
       ORDER BY rd.distance_km ASC LIMIT 1", [(int)$me['id']]);
}
if (!$pair) {
    $sample = true;
    $pair = row("SELECT rd.distance_km, r.id AS request_id
                   FROM requests r
              LEFT JOIN request_donors rd ON rd.request_id = r.id
               ORDER BY r.created_at DESC, rd.distance_km ASC LIMIT 1");
}
if (!$pair) fail('There is no request in the system yet to preview against.', 404);

$req = row(
    "SELECT r.*, u.name AS requester_name, u.email AS requester_email, a.name AS area_name
       FROM requests r
       JOIN users u ON u.id = r.requester_id
  LEFT JOIN areas a ON a.id = r.area_id
      WHERE r.id = ?", [(int)$pair['request_id']]);

$km = (float)($pair['distance_km'] ?? 2.4);

if ($kind === 'donor') {
    /* preview against the signed-in donor where possible, otherwise any donor
       who was actually alerted for this request */
    $donor = $me['role'] === 'donor' ? $me : row(
        "SELECT u.* FROM request_donors rd JOIN users u ON u.id = rd.donor_id
          WHERE rd.request_id = ? ORDER BY rd.distance_km LIMIT 1", [(int)$req['id']]);
    if (!$donor) fail('No donor has been alerted for that request yet.', 404);
    $template = mail_donor_alert($donor, $req, $km);
} else {
    $requester = row('SELECT * FROM users WHERE id = ?', [(int)$req['requester_id']]);
    $donor = row(
        "SELECT u.* FROM request_donors rd JOIN users u ON u.id = rd.donor_id
          WHERE rd.request_id = ? AND rd.status = 'accepted' ORDER BY rd.distance_km LIMIT 1",
        [(int)$req['id']]);
    if (!$donor) {
        $donor = row("SELECT u.* FROM request_donors rd JOIN users u ON u.id = rd.donor_id
                       WHERE rd.request_id = ? ORDER BY rd.distance_km LIMIT 1", [(int)$req['id']]);
        $sample = true;
    }
    if (!$donor) fail('No donor has been alerted for that request yet.', 404);
    $pending = (int)scalar(
        "SELECT COUNT(*) FROM request_donors WHERE request_id = ? AND status IN ('sent','viewed')",
        [(int)$req['id']]);
    $template = mail_requester_accepted($requester, $donor, $req, $km, $pending);
}

ok([
    'kind'     => $kind,
    'sample'   => $sample,
    'from'     => implode(' ', array_reverse(mail_from())),
    'template' => $template,
    /* how many of these have actually gone out, straight from the log */
    'logged'   => (int)scalar('SELECT COUNT(*) FROM email_log'),
]);
