<?php
/* ============================================================================
   GET  api/admin-verify.php                        → donations awaiting a decision
   POST api/admin-verify.php {id, action:verify|reject, note?}

   Verifying is the single most consequential action an administrator takes:
   it writes users.last_donation_date, and that date is what removes the donor
   from every match for the next 90 days. Nothing else in the system starts a
   lock, and nothing has to end one — eligibility returns on its own when the
   date is old enough.

   Rejecting records the decision and leaves eligibility untouched, so a wrong
   claim costs the donor nothing.
   ========================================================================== */

require_once __DIR__ . '/_bootstrap.php';

$me = require_user('admin');
$interval = setting_int('donation_interval_days', 90);

/* ------------------------------------------------------------------- list */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    $pending = rows(
        "SELECT d.*, u.name, u.initials, u.email, u.last_donation_date,
                r.patient_name AS req_patient
           FROM donations d
           JOIN users u ON u.id = d.donor_id
      LEFT JOIN requests r ON r.id = d.request_id
          WHERE d.status = 'pending'
       ORDER BY d.donated_on DESC, d.id DESC");

    ok([
        'pending' => array_map(fn($p) => [
            'id'         => (int)$p['id'],
            'donorId'    => (int)$p['donor_id'],
            'name'       => $p['name'],
            'initials'   => $p['initials'] ?: initials_of($p['name']),
            'detail'     => bg_disp($p['blood_group']) . ' · ' . $p['hospital'],
            'patient'    => $p['req_patient'] ?: $p['patient_name'],
            'date'       => date('j M Y', strtotime($p['donated_on'])),
            'units'      => (int)$p['units'],
            'note'       => $p['note'],
            /* what verifying this row will do, spelled out before it is clicked */
            'willLockTo' => date('j M Y', strtotime($p['donated_on'] . ' +' . $interval . ' days')),
        ], $pending),
        'count'    => count($pending),
        'interval' => $interval,
    ]);
}

/* ----------------------------------------------------------------- decide */
$donationId = field_int('id');
$action     = field('action');
if (!in_array($action, ['verify', 'reject'], true)) fail('Verify or reject?', 400);
if (!$donationId) fail('Which donation?', 400);

$don = row('SELECT d.*, u.name AS donor_name, u.last_donation_date
              FROM donations d JOIN users u ON u.id = d.donor_id
             WHERE d.id = ?', [$donationId]);
if (!$don) fail('That donation record no longer exists.', 404);
if ($don['status'] !== 'pending') fail('That donation has already been ' . $don['status'] . '.', 409);

$note = mb_substr(field('note'), 0, 250) ?: null;

if ($action === 'reject') {
    run("UPDATE donations SET status = 'rejected', verified_by = ?, verified_at = NOW(), note = COALESCE(?, note)
          WHERE id = ?", [(int)$me['id'], $note, $donationId]);

    run('INSERT INTO notifications (user_id, kind, tag, title, message, who_line) VALUES (?,?,?,?,?,?)',
        [(int)$don['donor_id'], 'system', 'Info',
         'A donation record could not be verified',
         'Donation dated ' . date('j M Y', strtotime($don['donated_on'])) . ' at ' . $don['hospital']
           . '. Your eligibility is unchanged.', 'Administrator']);

    log_activity((int)$me['id'], 'donation_reject', '#' . $donationId, $don['donor_name']);
    ok(['status' => 'rejected',
        'message' => $don['donor_name'] . "'s donation was rejected. Their eligibility is unchanged."]);
}

/* ---- verify: the only place last_donation_date is written ---- */
db()->beginTransaction();
try {
    run("UPDATE donations SET status = 'verified', verified_by = ?, verified_at = NOW(), note = COALESCE(?, note)
          WHERE id = ?", [(int)$me['id'], $note, $donationId]);

    /* GREATEST guards the case where an older donation is verified late — a
       backdated slip must not shorten a lock the donor is already inside */
    run('UPDATE users
            SET last_donation_date = GREATEST(COALESCE(last_donation_date, ?), ?)
          WHERE id = ?',
        [$don['donated_on'], $don['donated_on'], (int)$don['donor_id']]);

    db()->commit();
} catch (Throwable $e) {
    db()->rollBack();
    throw $e;
}

$fresh    = row('SELECT last_donation_date FROM users WHERE id = ?', [(int)$don['donor_id']]);
$unlockOn = date('j M Y', strtotime($fresh['last_donation_date'] . ' +' . $interval . ' days'));
$daysLeft = lock_days_left($fresh['last_donation_date']);

run('INSERT INTO notifications (user_id, kind, tag, title, message, who_line) VALUES (?,?,?,?,?,?)',
    [(int)$don['donor_id'], 'donation_verified', 'Info',
     'Your donation on ' . date('j M Y', strtotime($don['donated_on'])) . ' was verified',
     'Thank you. Your profile is locked until ' . $unlockOn . ' and reactivates automatically.',
     'Administrator']);

log_activity((int)$me['id'], 'donation_verify', '#' . $donationId,
             $don['donor_name'] . ' locked until ' . $unlockOn);

ok([
    'status'    => 'verified',
    'donorId'   => (int)$don['donor_id'],
    'lockUntil' => $unlockOn,
    'daysLeft'  => $daysLeft,
    'message'   => $don['donor_name'] . "'s donation verified. Profile locked for the next "
                 . $interval . ' days, until ' . $unlockOn . '.',
]);
