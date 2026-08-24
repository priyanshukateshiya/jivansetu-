<?php
/* ============================================================================
   JivanSetu — verifying a donation

   Shared by admin-dashboard.php and admin-verify.php, because both show the
   pending list and both must decide it the same way.

   This is the single most consequential action an administrator takes. It
   writes users.last_donation_date, and that date is what removes the donor from
   every match for the next 90 days. Nothing else in the system starts a lock,
   and nothing has to end one — eligibility returns on its own when the date is
   old enough.

   Rejecting records the decision and leaves eligibility untouched, so a wrong
   claim costs the donor nothing.
   ========================================================================== */

declare(strict_types=1);

/** Handles a verify/reject post and redirects. Returns when there was no post. */
function handle_verify_post(array $me, string $backTo): void
{
    if (!is_post()) return;

    $do = action();

    /* ------------------------------------------------------- record a donation
       The step that was missing. Everything else in the loop existed — a request
       is raised, donors are alerted, one accepts, an administrator verifies, the
       rest period starts, a certificate is issued — but nothing anywhere could
       create the donation row in the first place. The only donations on the
       system were the ones the seed file inserted, so a donor who joined after
       the seed could never have a donation, and therefore never a certificate.

       A recorded donation always starts as 'pending'. Recording is a clerk's
       act — someone read a slip; verifying is a decision, and the decision is
       what starts the clock. Keeping them separate means the same person can do
       both without the two ever collapsing into one unchecked step. */
    if ($do === 'record') {
        $donorId = field_int('donor_id');
        $donor = row("SELECT * FROM users WHERE id = ? AND role = 'donor'", [$donorId]);
        if (!$donor) fail('Pick the donor this donation belongs to.', 400, 'donor_id');

        $hospital = field('hospital');
        if ($hospital === '') fail('Which hospital was the donation made at?', 400, 'r_hosp');

        $units = field_int('units', 1);
        if ($units < 1 || $units > 4) fail('Units must be between 1 and 4.', 400, 'r_units');

        $onRaw = field('donated_on');
        $on = $onRaw !== '' ? strtotime($onRaw) : false;
        if ($on === false) fail('Please give the date of the donation.', 400, 'r_date');
        if ($on > strtotime('today')) fail('A donation cannot be dated in the future.', 400, 'r_date');
        /* older than a year is almost always a typo in the year field, and it
           would silently do nothing to eligibility */
        if ($on < strtotime('-1 year')) fail('That date is over a year ago — please check it.', 400, 'r_date');
        $on = date('Y-m-d', $on);

        if (scalar('SELECT id FROM donations WHERE donor_id = ? AND donated_on = ?', [$donorId, $on])) {
            fail('That donor already has a donation recorded on that date.', 409, 'r_date');
        }

        /* Optional link to the request they answered. It must be a request this
           donor actually accepted, or the certificate would credit them for
           somebody else's. */
        $reqId = field_int('request_id');
        if ($reqId && !scalar(
            "SELECT rd.id FROM request_donors rd
              WHERE rd.request_id = ? AND rd.donor_id = ? AND rd.status = 'accepted'", [$reqId, $donorId])) {
            fail('That donor did not accept that request.', 400, 'request_id');
        }

        /* patient_name is NOT NULL DEFAULT 'Camp donation' — that string is the
           schema's own way of saying "nobody in particular", and certificate.php
           already knows to leave the sentence out when it sees it. Follow the
           convention rather than inventing a second one. */
        $patient = field('patient_name');
        if ($patient === '' && $reqId) {
            $patient = (string)scalar('SELECT patient_name FROM requests WHERE id = ?', [$reqId]);
        }
        if ($patient === '') $patient = 'Camp donation';

        run('INSERT INTO donations
               (donor_id, request_id, patient_name, hospital, blood_group, units, donated_on, status)
             VALUES (?,?,?,?,?,?,?,\'pending\')',
            [$donorId, $reqId ?: null, $patient, $hospital,
             $donor['blood_group'], $units, $on]);

        $newId = (int)db()->lastInsertId();
        log_activity((int)$me['id'], 'donation_record', (string)$newId, $donor['name'] . ' · ' . $on);

        flash('Donation recorded for ' . $donor['name'] . '. It is now waiting for verification below.');
        redirect($backTo);
    }

    if (!preg_match('/^(verify|reject):(\d+)$/', $do, $m)) fail('Verify, reject or record?', 400);
    [$all, $decision, $donationId] = $m;
    $donationId = (int)$donationId;
    $adminId = (int)$me['id'];
    $interval = setting_int('donation_interval_days', 90);

    $don = row('SELECT d.*, u.name AS donor_name
                  FROM donations d JOIN users u ON u.id = d.donor_id
                 WHERE d.id = ?', [$donationId]);
    if (!$don) fail('That donation record no longer exists.', 404);
    if ($don['status'] !== 'pending') fail('That donation has already been ' . $don['status'] . '.', 409);

    $note = mb_substr(field('note'), 0, 250) ?: null;

    if ($decision === 'reject') {
        run("UPDATE donations SET status = 'rejected', verified_by = ?, verified_at = NOW(),
                                  note = COALESCE(?, note)
              WHERE id = ?", [$adminId, $note, $donationId]);

        run('INSERT INTO notifications (user_id, kind, tag, title, message, who_line) VALUES (?,?,?,?,?,?)',
            [(int)$don['donor_id'], 'system', 'Info',
             'A donation record could not be verified',
             'Donation dated ' . date('j M Y', strtotime($don['donated_on'])) . ' at ' . $don['hospital']
               . '. Your eligibility is unchanged.', 'Administrator']);

        log_activity($adminId, 'donation_reject', '#' . $donationId, $don['donor_name']);
        flash($don['donor_name'] . "'s donation was rejected. Their eligibility is unchanged.");
        redirect($backTo);
    }

    /* ---- verify: the only place last_donation_date is ever written ---- */
    db()->beginTransaction();
    try {
        run("UPDATE donations SET status = 'verified', verified_by = ?, verified_at = NOW(),
                                  note = COALESCE(?, note)
              WHERE id = ?", [$adminId, $note, $donationId]);

        /* GREATEST guards the case where an older donation is verified late — a
           backdated slip must not shorten a lock the donor is already inside */
        run('UPDATE users
                SET last_donation_date = GREATEST(COALESCE(last_donation_date, ?), ?)
              WHERE id = ?',
            [$don['donated_on'], $don['donated_on'], (int)$don['donor_id']]);

        db()->commit();
    } catch (Throwable $ex) {
        db()->rollBack();
        throw $ex;
    }

    $fresh    = row('SELECT last_donation_date FROM users WHERE id = ?', [(int)$don['donor_id']]);
    $unlockOn = date('j M Y', strtotime($fresh['last_donation_date'] . ' +' . $interval . ' days'));

    run('INSERT INTO notifications (user_id, kind, tag, title, message, who_line) VALUES (?,?,?,?,?,?)',
        [(int)$don['donor_id'], 'donation_verified', 'Info',
         'Your donation on ' . date('j M Y', strtotime($don['donated_on'])) . ' was verified',
         'Thank you. Your profile is locked until ' . $unlockOn . ' and reactivates automatically.',
         'Administrator']);

    log_activity($adminId, 'donation_verify', '#' . $donationId,
                 $don['donor_name'] . ' locked until ' . $unlockOn);

    flash($don['donor_name'] . "'s donation verified. Profile locked for the next "
        . $interval . ' days, until ' . $unlockOn . '.');
    redirect($backTo);
}

/** The pending queue, newest donation first. */
function pending_donations(): array
{
    return rows(
        "SELECT d.*, u.name, u.initials, u.photo
           FROM donations d
           JOIN users u ON u.id = d.donor_id
          WHERE d.status = 'pending'
       ORDER BY d.donated_on DESC, d.id DESC");
}

/** Donors by blood group, largest first — the bars on two admin screens. */
function group_bars(): array
{
    return rows(
        "SELECT blood_group, COUNT(*) AS n FROM users
          WHERE role = 'donor' AND blood_group IS NOT NULL
       GROUP BY blood_group ORDER BY n DESC");
}
