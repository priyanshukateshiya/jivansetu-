<?php
/* ============================================================================
   GET api/donor-history.php

   Every donation this donor has recorded, and what each one did to their
   eligibility. "Locked until" is computed from donated_on + the interval
   setting rather than stored, so changing the policy re-reads correctly for
   past rows instead of leaving stale dates behind.
   ========================================================================== */

require_once __DIR__ . '/_bootstrap.php';

$me = require_user('donor');
$id = (int)$me['id'];
$interval = setting_int('donation_interval_days', 90);

$raw = rows(
    'SELECT d.*, r.patient_name AS req_patient
       FROM donations d
  LEFT JOIN requests r ON r.id = d.request_id
      WHERE d.donor_id = ?
   ORDER BY d.donated_on DESC, d.id DESC', [$id]);

$list = [];
foreach ($raw as $d) {
    $list[] = [
        'id'          => (int)$d['id'],
        'date'        => $d['donated_on'],
        'dateLabel'   => date('j M Y', strtotime($d['donated_on'])),
        'hospital'    => $d['hospital'],
        'patient'     => $d['req_patient'] ?: $d['patient_name'],
        'units'       => (int)$d['units'],
        'group'       => bg_disp($d['blood_group']),
        'status'      => $d['status'],
        'lockedUntil' => $d['status'] === 'verified'
            ? date('j M Y', strtotime($d['donated_on'] . ' +' . $interval . ' days'))
            : null,
        'note'        => $d['note'],
    ];
}

$verified = array_values(array_filter($list, fn($d) => $d['status'] === 'verified'));
$units    = array_sum(array_column($verified, 'units'));
$count    = count($verified);

/* the badge ladder — data, not a hard-coded if/else chain, so the thresholds
   can move without touching the page */
$badges = [[10, 'Platinum'], [5, 'Gold'], [3, 'Silver'], [1, 'Bronze'], [0, 'New donor']];
$badge  = 'New donor'; $next = null; $needed = 0;
foreach ($badges as $i => [$at, $label]) {
    if ($count >= $at) {
        $badge = $label;
        if ($i > 0) { $next = $badges[$i - 1][1]; $needed = $badges[$i - 1][0] - $count; }
        break;
    }
}

$left = lock_days_left($me['last_donation_date']);

ok([
    'donations' => $list,
    'stats'     => [
        'total'      => count($list),
        'verified'   => $count,
        'pending'    => count(array_filter($list, fn($d) => $d['status'] === 'pending')),
        /* one unit is transfused to up to three patients — the standard figure
           behind the "lives possibly helped" tile */
        'lives'      => $units * 3,
        'badge'      => $badge,
        'nextBadge'  => $next,
        'toNext'     => max(0, $needed),
    ],
    'eligible'     => $left === 0,
    'lockDaysLeft' => $left,
    'nextEligible' => $me['last_donation_date']
        ? date('j F Y', strtotime($me['last_donation_date'] . ' +' . $interval . ' days'))
        : null,
    'interval'     => $interval,
]);
