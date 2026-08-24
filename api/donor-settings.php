<?php
/* ============================================================================
   POST api/donor-settings.php   {available?, emailAlerts?, action?}

   The donor's two switches.

     available   — the donor's own pause. Separate from the 90-day lock: one is
                   a choice, the other is a medical rule, and conflating them
                   would let a donor "un-pause" themselves out of a rest period.
     emailAlerts — email is the extra layer. In-app alerts are not switchable,
                   which is why there is no flag for them here.

   action=simulate_unlock is the "Simulate 90 days passing" button. It is a demo
   affordance: it back-dates the donor's last donation so the rest period has
   elapsed, which is the honest way to show automatic reactivation without
   waiting three months. It changes one date; it does not bypass the check.
   ========================================================================== */

require_once __DIR__ . '/_bootstrap.php';

require_post();
$me = require_user('donor');
$id = (int)$me['id'];

$in = input();

if (field('action') === 'simulate_unlock') {
    $interval = setting_int('donation_interval_days', 90);
    if ($me['last_donation_date'] === null) {
        ok(['eligible' => true, 'lockDaysLeft' => 0,
            'message' => 'You have no donation on record, so you are already eligible.']);
    }
    run('UPDATE users SET last_donation_date = ? WHERE id = ?',
        [date('Y-m-d', strtotime('-' . ($interval + 1) . ' days')), $id]);
    run('INSERT INTO notifications (user_id, kind, tag, title, message, who_line)
         VALUES (?,?,?,?,?,?)',
        [$id, 'eligible_again', 'Info', 'You are eligible to donate again',
         'The ' . $interval . '-day rest period is complete.', 'JivanSetu']);

    log_activity($id, 'simulate_unlock');
    ok(['eligible' => true, 'lockDaysLeft' => 0,
        'message' => $interval . ' days complete. Your profile reactivated automatically — no admin action needed.']);
}

$changed = [];

if (array_key_exists('available', $in)) {
    $v = filter_var($in['available'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
    run('UPDATE users SET is_available = ? WHERE id = ?', [$v, $id]);
    $changed['available'] = (bool)$v;
}

if (array_key_exists('emailAlerts', $in)) {
    $v = filter_var($in['emailAlerts'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
    run('UPDATE users SET email_alerts = ? WHERE id = ?', [$v, $id]);
    $changed['emailAlerts'] = (bool)$v;
}

if (!$changed) fail('Nothing to change.', 400);

$fresh = row('SELECT * FROM users WHERE id = ?', [$id]);
log_activity($id, 'donor_settings', '', json_encode($changed));

$msg = '';
if (isset($changed['available'])) {
    $msg = $changed['available']
        ? 'You are back on the matching list.'
        : 'Paused. You will not be matched until you turn this back on.';
}
if (isset($changed['emailAlerts'])) {
    $msg = $changed['emailAlerts']
        ? 'Email alerts on.'
        : 'Email alerts off. In-app alerts keep working.';
}

ok(['user' => public_user($fresh), 'changed' => $changed, 'message' => $msg]);
