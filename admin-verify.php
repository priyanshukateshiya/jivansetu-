<?php
/* ============================================================================
   Verify donations  ·  admin-verify.php   (was admin-verify.html)

   The queue, and the one action that starts a donor's rest period. The logic
   lives in inc/admin-actions.php, shared with the dashboard, so a donation can
   never be decided two different ways depending on which screen it was clicked
   from.
   ========================================================================== */

require __DIR__ . '/inc/app.php';
require __DIR__ . '/inc/layout.php';
require __DIR__ . '/inc/widgets.php';
require __DIR__ . '/inc/admin-actions.php';

$me = guard('admin');
handle_verify_post($me, 'admin-verify.php');

$interval = setting_int('donation_interval_days', 90);
$pending  = pending_donations();

$decided = rows(
    "SELECT d.*, u.name, u.initials, u.photo, a.name AS admin_name
       FROM donations d
       JOIN users u ON u.id = d.donor_id
  LEFT JOIN users a ON a.id = d.verified_by
      WHERE d.status <> 'pending'
   ORDER BY d.verified_at DESC, d.id DESC LIMIT 12");

/* For the "record a donation" picker. Donors who accepted an alert come first,
   because that is the ordinary case — somebody answered a request, went, and
   gave. Everyone else follows, so a camp donation or a walk-in can still be
   recorded. 800-odd options is a heavier <select> than it is a search box, but
   it needs no JavaScript and works on a phone, which the alternative does not. */
$donorOpts = rows(
    "SELECT u.id, u.name, u.blood_group, ar.name AS area,
            MAX(rd.request_id)                                  AS accepted_req,
            MAX(rd.status = 'accepted')                         AS has_accepted,
            MAX(r.patient_name)                                 AS patient
       FROM users u
       LEFT JOIN areas ar ON ar.id = u.area_id
       LEFT JOIN request_donors rd
              ON rd.donor_id = u.id AND rd.status = 'accepted'
       LEFT JOIN requests r ON r.id = rd.request_id AND r.status = 'open'
      WHERE u.role = 'donor' AND u.status = 'active'
   GROUP BY u.id, u.name, u.blood_group, ar.name
   ORDER BY has_accepted DESC, u.name");

page_head('Admin · Verify donations — JivanSetu', 'admin-verify');
app_open($me, 'admin-verify.php', 'Verify donations',
         "Verifying a donation starts that donor's {$interval}-day lock",
         'admin-verify.php', count($pending));
?>

<div class="banner locked">
  <div class="ic">🔒</div>
  <div style="flex:1"><h3 style="font-size:18px">Verification is what starts the clock</h3>
    <div class="m">The moment you verify, that donor is removed from every match for <?= $interval ?> days and
      reactivated automatically afterwards. Rejecting leaves their eligibility exactly as it was.</div></div>
</div>

<?php $bad = bad_field(); $accepted = array_filter($donorOpts, fn($d) => (int)$d['has_accepted'] === 1); ?>
<form class="card" method="post" action="admin-verify.php">
  <?= csrf_field() ?>
  <input type="hidden" name="do" value="record">
  <h3 style="font-size:15px">Record a donation</h3>
  <p class="sub" style="margin-top:6px">A donor gave blood — write it down here. It joins the queue below as
    <b>pending</b>; nothing happens to their eligibility until you verify it.</p>

  <div class="row" style="gap:14px;margin-top:14px">
    <div style="flex:2">
      <label class="f" for="rd_donor">Donor</label>
      <select id="rd_donor" name="donor_id"<?= $bad === 'donor_id' ? ' autofocus' : '' ?>>
        <option value="">Choose a donor…</option>
        <?php if ($accepted): ?>
          <optgroup label="Accepted an open request">
            <?php foreach ($accepted as $d): ?>
              <option value="<?= (int)$d['id'] ?>" data-req="<?= (int)$d['accepted_req'] ?>">
                <?= e($d['name']) ?> — <?= e(bg_disp($d['blood_group'])) ?><?= $d['area'] ? ' — ' . e($d['area']) : '' ?>
              </option>
            <?php endforeach; ?>
          </optgroup>
        <?php endif; ?>
        <optgroup label="All active donors">
          <?php foreach ($donorOpts as $d): ?>
            <option value="<?= (int)$d['id'] ?>">
              <?= e($d['name']) ?> — <?= e(bg_disp($d['blood_group'])) ?><?= $d['area'] ? ' — ' . e($d['area']) : '' ?>
            </option>
          <?php endforeach; ?>
        </optgroup>
      </select>
      <div class="hint">The blood group on the record is taken from their profile, not typed here.</div>
    </div>
    <div style="flex:1">
      <label class="f" for="rd_date">Date of donation</label>
      <input id="rd_date" name="donated_on" type="date" max="<?= date('Y-m-d') ?>"
             value="<?= date('Y-m-d') ?>"<?= $bad === 'r_date' ? ' autofocus' : '' ?>>
    </div>
  </div>

  <div class="row" style="gap:14px;margin-top:14px">
    <div style="flex:2">
      <label class="f" for="rd_hosp">Hospital</label>
      <input id="rd_hosp" name="hospital" placeholder="Civil Hospital, Rajkot"<?= $bad === 'r_hosp' ? ' autofocus' : '' ?>>
    </div>
    <div style="flex:1">
      <label class="f" for="rd_units">Units</label>
      <input id="rd_units" name="units" inputmode="numeric" value="1"<?= $bad === 'r_units' ? ' autofocus' : '' ?>>
    </div>
  </div>

  <div class="row" style="gap:14px;margin-top:14px">
    <div style="flex:2">
      <label class="f" for="rd_pat">Patient (optional)</label>
      <input id="rd_pat" name="patient_name" placeholder="Leave blank for a camp or walk-in donation">
    </div>
    <div style="flex:1">
      <label class="f" for="rd_req">Against request # (optional)</label>
      <input id="rd_req" name="request_id" inputmode="numeric" placeholder="e.g. 3"<?= $bad === 'request_id' ? ' autofocus' : '' ?>>
      <div class="hint">Only a request this donor accepted.</div>
    </div>
  </div>

  <div style="margin-top:18px"><button class="btn sm" data-busy="Recording…">Record donation</button></div>
</form>

<form class="card" method="post" action="admin-verify.php">
  <?= csrf_field() ?>
  <div style="display:flex;align-items:center;gap:10px">
    <h3 style="flex:1">Pending verification</h3>
    <span class="tag soft"><?= count($pending) ?> pending</span>
  </div>
  <div style="margin-top:14px"><?= pending_rows($pending, $interval) ?></div>
  <?php if ($pending): ?>
    <div style="margin-top:14px">
      <label class="f" for="note">Note (optional, saved with the decision)</label>
      <input id="note" name="note" placeholder="Slip checked against the hospital register">
    </div>
  <?php endif; ?>
</form>

<div class="card">
  <h3 style="font-size:15px">Recently decided</h3>
  <?php if (!$decided): ?>
    <p class="sub" style="margin-top:8px">Nothing decided yet.</p>
  <?php else: ?>
    <table style="margin-top:8px">
      <thead><tr><th>Donor</th><th>Donated</th><th>Hospital</th><th>Decision</th><th>By</th><th>When</th><th>Certificate</th></tr></thead>
      <tbody>
        <?php foreach ($decided as $d): ?>
          <tr>
            <td class="who-name"><?= e($d['name']) ?></td>
            <td><?= e(date('j M Y', strtotime($d['donated_on']))) ?></td>
            <td><?= e($d['hospital']) ?></td>
            <td><?= status_tag($d['status']) ?></td>
            <td><?= e($d['admin_name'] ? short_name($d['admin_name']) : '—') ?></td>
            <td style="color:var(--mut)"><?= e($d['verified_at'] ? time_ago($d['verified_at']) : '—') ?></td>
            <td>
              <?php if ($d['status'] === 'verified'): ?>
                <a class="btn ghost sm" style="text-decoration:none;display:inline-block"
                   href="certificate.php?id=<?= (int)$d['id'] ?>" target="_blank" rel="noopener">Reissue</a>
              <?php else: ?>
                <span class="sub">—</span>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>

<?php app_close(); page_foot(); ?>
