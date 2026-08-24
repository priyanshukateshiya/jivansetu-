<?php
/* ============================================================================
   Donation certificate  ·  certificate.php?id=<donation>

   In the prototype "Download certificate" raised a toast saying a certificate
   had been downloaded, and nothing was downloaded. This is the real thing: a
   printable page built from the donation row, which the browser turns into a
   PDF through its own print dialog. No PDF library, nothing to install.

   Three rules it enforces:

     · Only a VERIFIED donation gets a certificate. A pending claim is a claim,
       and printing one would let anybody manufacture proof of a donation the
       administrator has not seen.
     · A donor can print their own and nobody else's. An administrator can print
       any, because reissuing one is their job.
     · The reference printed at the foot is the real donation id and the real
       verification timestamp, so the certificate can be checked against the
       database rather than merely looked at.
   ========================================================================== */

require __DIR__ . '/inc/app.php';

$me = guard('donor', 'admin');
$id = field_int('id');
if (!$id) fail('Which donation?', 400);

$don = row(
    'SELECT d.*, u.name AS donor_name, u.blood_group AS donor_group, u.email,
            a.name AS verified_by_name,
            r.patient_name AS req_patient
       FROM donations d
       JOIN users u ON u.id = d.donor_id
  LEFT JOIN users a ON a.id = d.verified_by
  LEFT JOIN requests r ON r.id = d.request_id
      WHERE d.id = ?', [$id]);

if (!$don) fail('That donation does not exist.', 404);

if ($me['role'] !== 'admin' && (int)$don['donor_id'] !== (int)$me['id']) {
    fail('That donation belongs to another donor.', 403);
}
if ($don['status'] !== 'verified') {
    fail('A certificate is issued only after an administrator has verified the donation. '
       . 'This one is ' . $don['status'] . '.', 409);
}

$interval  = setting_int('donation_interval_days', 90);
$donatedOn = date('j F Y', strtotime($don['donated_on']));
$lockUntil = date('j F Y', strtotime($don['donated_on'] . ' +' . $interval . ' days'));
$patient   = $don['req_patient'] ?: $don['patient_name'];

/* how many verified donations this donor has, and which number this one was */
$lifetime = (int)scalar(
    "SELECT COUNT(*) FROM donations WHERE donor_id = ? AND status = 'verified'", [(int)$don['donor_id']]);
$ordinal = (int)scalar(
    "SELECT COUNT(*) FROM donations
      WHERE donor_id = ? AND status = 'verified'
        AND (donated_on < ? OR (donated_on = ? AND id <= ?))",
    [(int)$don['donor_id'], $don['donated_on'], $don['donated_on'], (int)$don['id']]);

/* the reference a checker would look up */
$reference = sprintf('JS-%04d-%s', (int)$don['id'], strtoupper(substr(hash('crc32b',
    $don['id'] . '|' . $don['donor_id'] . '|' . $don['donated_on']), 0, 6)));

$suffix = match (true) {
    $ordinal % 100 >= 11 && $ordinal % 100 <= 13 => 'th',
    $ordinal % 10 === 1 => 'st',
    $ordinal % 10 === 2 => 'nd',
    $ordinal % 10 === 3 => 'rd',
    default => 'th',
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Certificate — <?= e($don['donor_name']) ?> — <?= e($donatedOn) ?></title>
<style>
:root{
  --red:#961A18; --deep:#781112; --soft:#F6E4E3; --line:#ECDEDD;
  --ink:#2A1211; --mut:#8A7776; --green:#1F7A45;
  --display:Georgia,"Times New Roman",serif;
  --body:"Segoe UI",system-ui,-apple-system,Roboto,Helvetica,Arial,sans-serif;
}
*{box-sizing:border-box;margin:0;padding:0}
body{background:#EFE7E7;font-family:var(--body);color:var(--ink);padding:28px 20px}

.bar{max-width:960px;margin:0 auto 20px;display:flex;gap:10px;align-items:center;flex-wrap:wrap}
.bar h1{font-family:var(--display);font-size:19px;flex:1;font-weight:700}
.btn{border:0;border-radius:8px;padding:10px 18px;background:var(--red);color:#fff;
     font-weight:600;font-size:14px;font-family:var(--body);cursor:pointer;text-decoration:none;display:inline-block}
.btn:hover{background:var(--deep)}
.btn.quiet{background:#fff;color:var(--mut);border:1px solid var(--line)}
.note{max-width:960px;margin:0 auto 20px;font-size:12.5px;color:#6d5a59}

/* ---- the sheet itself: A4 landscape proportions ---- */
.sheet{max-width:960px;margin:0 auto;background:#fff;padding:52px 60px 40px;position:relative;
       box-shadow:0 10px 40px #2a121122;border-radius:4px}
.sheet::before{content:"";position:absolute;inset:16px;border:2px solid var(--red);border-radius:2px;pointer-events:none}
.sheet::after{content:"";position:absolute;inset:23px;border:1px solid var(--soft);border-radius:2px;pointer-events:none}

.inner{position:relative;text-align:center}
.mark{display:flex;align-items:center;justify-content:center;gap:10px;margin-bottom:6px}
.mark .n{font-family:var(--display);font-size:26px;font-weight:700;color:var(--red);letter-spacing:.01em}
.kicker{font-size:11.5px;letter-spacing:.22em;text-transform:uppercase;color:var(--mut);margin-bottom:26px}

h2{font-family:var(--display);font-size:38px;font-weight:700;color:var(--red);line-height:1.15}
.lead{font-size:13.5px;color:var(--mut);margin-top:14px}

.name{font-family:var(--display);font-size:34px;font-weight:700;margin:10px 0 6px;
      border-bottom:2px solid var(--soft);display:inline-block;padding:0 26px 8px}
.group{display:inline-block;background:var(--red);color:#fff;border-radius:999px;
        padding:5px 16px;font-weight:700;font-size:14px;margin-top:4px}

.body-copy{font-size:14.5px;line-height:1.85;max-width:60ch;margin:22px auto 0}
.body-copy b{color:var(--red)}

.facts{display:grid;grid-template-columns:repeat(4,1fr);gap:0;margin-top:30px;
       border-top:1px solid var(--line);border-bottom:1px solid var(--line)}
.facts div{padding:14px 10px}
.facts div + div{border-left:1px solid var(--line)}
.facts .k{font-size:10.5px;letter-spacing:.12em;text-transform:uppercase;color:var(--mut)}
.facts .v{font-weight:700;font-size:14px;margin-top:5px}

.sign{display:flex;justify-content:space-between;align-items:flex-end;margin-top:34px;gap:30px}
.sign .who{text-align:left;font-size:12px;color:var(--mut)}
.sign .who b{display:block;color:var(--ink);font-size:13.5px;border-top:1px solid var(--ink);
             padding-top:6px;margin-top:30px;min-width:210px}
.seal{width:96px;height:96px;border-radius:50%;border:2px solid var(--red);color:var(--red);
      display:grid;place-items:center;text-align:center;font-size:9.5px;line-height:1.35;
      font-weight:700;letter-spacing:.06em;text-transform:uppercase;transform:rotate(-8deg);flex:0 0 96px}

.ref{margin-top:26px;font-size:11px;color:var(--mut);border-top:1px solid var(--line);padding-top:14px;
     display:flex;justify-content:space-between;gap:16px;flex-wrap:wrap;text-align:left}
.ref .num{font-family:ui-monospace,Consolas,monospace;color:var(--ink);font-weight:600}

/* ---- print: the sheet, and nothing else ---- */
@media print{
  @page{size:A4 landscape;margin:10mm}
  body{background:#fff;padding:0}
  .bar,.note{display:none !important}
  .sheet{box-shadow:none;max-width:none;margin:0;padding:34px 44px;border-radius:0}
  .sheet::before{inset:6px}
  .sheet::after{inset:12px}
  h2{font-size:34px}
  .name{font-size:30px}
}
@media (max-width:720px){
  .sheet{padding:34px 24px}
  .facts{grid-template-columns:repeat(2,1fr)}
  .facts div:nth-child(3){border-left:0}
  .facts div:nth-child(n+3){border-top:1px solid var(--line)}
  h2{font-size:28px}
  .name{font-size:24px}
  .sign{flex-direction:column;align-items:center;text-align:center}
}
</style>
</head>
<body>

<div class="bar">
  <h1>Certificate of blood donation</h1>
  <button class="btn" onclick="window.print()">Print / save as PDF</button>
  <a class="btn quiet" href="<?= $me['role'] === 'admin' ? 'admin-verify.php' : 'donor-history.php' ?>">Back</a>
</div>
<p class="note">Your browser's print dialog can save this as a PDF — choose
  <b>Destination → Save as PDF</b>. The layout is set to A4 landscape.</p>

<div class="sheet">
  <div class="inner">
    <div class="mark">
      <svg width="30" height="30" viewBox="0 0 700 700" aria-hidden="true">
        <path d="M350 70 C350 70 560 320 560 445 A210 210 0 1 1 140 445 C140 320 350 70 350 70 Z" fill="#961A18"/>
      </svg>
      <span class="n">JivanSetu</span>
    </div>
    <div class="kicker">Bridge of Life · Blood donor network</div>

    <h2>Certificate of Appreciation</h2>
    <p class="lead">This is to certify that</p>

    <div class="name"><?= e($don['donor_name']) ?></div><br>
    <span class="group">Blood group <?= e(bg_disp($don['blood_group'])) ?></span>

    <p class="body-copy">
      voluntarily donated <b><?= (int)$don['units'] ?> unit<?= (int)$don['units'] === 1 ? '' : 's' ?></b>
      of blood at <b><?= e($don['hospital']) ?></b> on <b><?= e($donatedOn) ?></b><?php
        if ($patient && $patient !== 'Camp donation'): ?>, answering a request for <b><?= e($patient) ?></b><?php
        endif; ?>.
      The donation has been verified by the administrator and recorded on the JivanSetu register.
      <?php if ($lifetime > 1): ?>
        This was their <b><?= $ordinal . $suffix ?></b> verified donation<?php
          if ($lifetime > $ordinal): ?> of <b><?= $lifetime ?></b> on record<?php endif; ?>.
      <?php endif; ?>
      A single unit can help up to three patients.
    </p>

    <div class="facts">
      <div><div class="k">Date of donation</div><div class="v"><?= e($donatedOn) ?></div></div>
      <div><div class="k">Units</div><div class="v"><?= (int)$don['units'] ?></div></div>
      <div><div class="k">Group donated</div><div class="v"><?= e(bg_disp($don['blood_group'])) ?></div></div>
      <div><div class="k">Next eligible</div><div class="v"><?= e($lockUntil) ?></div></div>
    </div>

    <div class="sign">
      <div class="who">
        <b><?= e($don['verified_by_name'] ?: 'JivanSetu administrator') ?></b>
        Verified on <?= e(date_or($don['verified_at'], 'j F Y', 'record')) ?>
      </div>
      <div class="seal">Verified<br>JivanSetu<br>Register</div>
      <div class="who" style="text-align:right">
        <b style="min-width:210px">JivanSetu</b>
        School of Engineering, RK University, Rajkot
      </div>
    </div>

    <div class="ref">
      <span>Reference <span class="num"><?= e($reference) ?></span> · donation #<?= (int)$don['id'] ?>
        · issued <?= e(date('j M Y, g:i A')) ?></span>
      <span>Verifiable against the JivanSetu donations register. Not a medical document.</span>
    </div>
  </div>
</div>

</body>
</html>
