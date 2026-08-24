<?php
/* ============================================================================
   JivanSetu — blocks that appear on more than one screen

   These are the four things the prototype rendered from js/page-*.js. Each one
   is now a function that takes rows straight out of the database:

     funnel_html()   the five checks           · requester dashboard, track
     bars_html()     donors by blood group     · admin dashboard, reports
     donor_rows()    matched donors            · track request
     pending_rows()  donations awaiting a call · admin dashboard, verify

   Keeping them here is what stops two screens from quietly disagreeing about
   the same number.
   ========================================================================== */

declare(strict_types=1);

/* ------------------------------------------------------------------ funnel
   The bar widths are the real proportions of the real counts, not the fixed
   percentages the prototype animated. A request that matched nobody draws an
   honest empty funnel. */

function funnel_html(array $f, string $groupDisplay, int $radius, int $interval = 90, bool $animate = false): string
{
    $total = max(1, (int)$f['total']);
    $steps = [
        ['·', 'All registered donors',                    (int)$f['total'],      true],
        ['1', 'Compatible with ' . $groupDisplay,         (int)$f['compatible'], false],
        ['2', 'Within ' . $radius . ' km',                (int)$f['near'],       false],
        ['3', $interval . ' days since last donation',    (int)$f['eligible'],   false],
        ['4', 'Available right now',                      (int)$f['available'],  false],
    ];

    $out = '<div class="funnel"' . ($animate ? ' data-animate' : '') . '>';
    foreach ($steps as [$no, $label, $count, $isFirst]) {
        $pct = round($count / $total * 100, 1);
        $out .= '<div class="fstep' . ($animate ? '' : ' live') . '">'
              . '<div class="no">' . e($no) . '</div>'
              . '<div><div class="lab">' . e($label) . '</div>'
              . '<div class="track"><div class="fill" data-w="' . $pct . '" style="'
              . ($animate ? 'width:0' : 'width:' . $pct . '%')
              . ($isFirst ? ';background:var(--soft)' : '') . '"></div>'
              . '<span class="cnt num">' . n($count) . '</span></div></div></div>';
    }
    $out .= '</div>';

    $alerted = (int)($f['alerted'] ?? 0);
    $out .= '<div class="funnel-out" style="margin-top:14px"><b>' . n($alerted) . '</b>'
          . ($alerted === 1 ? 'donor was alerted' : 'donors were alerted')
          . ', nearest first. The rest stay in reserve for “Expand radius”, so nobody is '
          . 'messaged twice about the same patient.</div>';
    return $out;
}

/* -------------------------------------------------------------------- bars
   One GROUP BY over the donors table, drawn against the largest group. */

function bars_html(array $rows): string
{
    if (!$rows) return '<p class="sub">No donors registered yet.</p>';
    $max = max(1, (int)$rows[0]['n']);
    $out = '';
    foreach ($rows as $r) {
        $pct = round((int)$r['n'] / $max * 100, 1);
        $out .= '<div style="display:grid;grid-template-columns:38px 1fr 52px;gap:10px;align-items:center">'
              . '<b style="font-size:12.5px">' . e(bg_disp($r['blood_group'])) . '</b>'
              . '<div style="height:16px;border-radius:8px;background:var(--soft);overflow:hidden">'
              . '<i style="display:block;height:100%;width:' . $pct . '%;background:var(--red);border-radius:8px"></i></div>'
              . '<span class="sub num">' . n((int)$r['n']) . '</span></div>';
    }
    return $out;
}

/* ------------------------------------------------------------- donor rows
   The one rule these rows exist to enforce: a phone number is printed only
   when that donor's status is 'accepted'. The number is not in the HTML at all
   for anybody else — there is nothing for a curious visitor to un-hide. */

function donor_rows(array $rows, int $requestId, bool $canRemind = true): string
{
    if (!$rows) {
        return '<p class="sub">No donor has been alerted for this request yet. '
             . 'Try widening the radius.</p>';
    }

    $out = '';
    foreach ($rows as $d) {
        $accepted = $d['status'] === 'accepted';
        $declined = $d['status'] === 'declined';

        $contact = $accepted
            ? '<span class="num" style="font-weight:600">' . e($d['phone']) . '</span>'
            : '<span class="hidden-c">' . ($declined
                ? ($d['decline_reason'] ? 'Reason: ' . e($d['decline_reason']) : 'Declined, no reason given')
                : 'Hidden until accepted') . '</span>';

        $action = $accepted
            ? '<a class="btn sm" style="text-decoration:none;display:inline-block" href="tel:'
              . e($d['phone']) . '">Call</a>'
            : ($canRemind && !$declined
                ? '<button class="btn quiet sm" name="do" value="remind:' . (int)$d['donor_id'] . '">Remind</button>'
                : '<span class="sub">—</span>');

        $out .= '<div class="drow">'
              . avatar($d)
              . '<div><div class="nm">' . e($d['name']) . '</div>'
              . '<div class="mt">Blood group ' . e(bg_disp($d['blood_group'])) . '</div></div>'
              . '<div class="bg">' . e(bg_disp($d['blood_group'])) . '</div>'
              . '<div><div class="nm num">' . number_format((float)$d['distance_km'], 1) . ' km</div>'
              . '<div class="mt">from hospital</div></div>'
              . '<div>' . $contact . '<div style="margin-top:5px">' . status_tag($d['status']) . '</div></div>'
              . '<div style="text-align:right">' . $action . '</div>'
              . '</div>';
    }
    return $out;
}

/* ----------------------------------------------------------- pending rows
   Verifying is the only action in the system that writes
   users.last_donation_date — which is what starts the 90-day lock. The row
   says so before it is clicked. */

function pending_rows(array $rows, int $interval): string
{
    if (!$rows) return '<p class="sub">Nothing pending. Every donation on record has been decided.</p>';

    $out = '';
    foreach ($rows as $p) {
        $lockTo = date('j M Y', strtotime($p['donated_on'] . ' +' . $interval . ' days'));
        $out .= '<div class="drow" style="grid-template-columns:38px 1fr 190px;padding:10px 12px">'
              . avatar($p, 'avatar', 'width:32px;height:32px;flex:0 0 32px;font-size:11px')
              . '<div><div class="nm" style="font-size:13.5px">' . e($p['name']) . '</div>'
              . '<div class="mt">' . e(bg_disp($p['blood_group'])) . ' · ' . e($p['hospital'])
              . ' · ' . e(date('j M Y', strtotime($p['donated_on'])))
              . ' · verifying locks until ' . e($lockTo) . '</div></div>'
              . '<div style="text-align:right;display:flex;gap:8px;justify-content:flex-end">'
              . '<button class="btn sm" name="do" value="verify:' . (int)$p['id'] . '">Verify</button>'
              . '<button class="btn quiet sm" name="do" value="reject:' . (int)$p['id'] . '">Reject</button>'
              . '</div></div>';
    }
    return $out;
}

/* ---------------------------------------------------- notification rows
   The inbox both roles read. Unread stays unread until the page is opened. */

function notification_rows(array $rows): string
{
    if (!$rows) return '<p class="sub">Nothing here yet.</p>';

    $face = [
        'donor_accepted'    => ['✓', 'var(--greenbg)', 'var(--green)'],
        'donor_declined'    => ['✕', 'var(--greybg)',  'var(--mut)'],
        'donors_alerted'    => ['◆', 'var(--soft)',    'var(--red)'],
        'donation_verified' => ['✓', 'var(--greenbg)', 'var(--green)'],
        'eligible_again'    => ['✓', 'var(--greenbg)', 'var(--green)'],
        'request_closed'    => ['●', 'var(--greybg)',  'var(--mut)'],
        'request_alert'     => ['!', 'var(--soft)',    'var(--red)'],
    ];

    $out = '';
    foreach ($rows as $nRow) {
        [$icon, $bg, $fg] = $face[$nRow['kind']] ?? ['·', 'var(--soft)', 'var(--red)'];
        $out .= '<div class="drow" style="grid-template-columns:40px 1fr 120px">'
              . '<div class="avatar" style="background:' . $bg . ';color:' . $fg . '">' . $icon . '</div>'
              . '<div><div class="nm">' . e($nRow['title']) . '</div>'
              . '<div class="mt">' . e($nRow['message']) . '</div></div>'
              . '<div style="text-align:right"><span class="sub">'
              . e(date('g:i A', strtotime($nRow['created_at']))) . '</span>'
              . (!(int)$nRow['is_read'] ? '<div><span class="tag soft">New</span></div>' : '')
              . '</div></div>';
    }
    return $out;
}
