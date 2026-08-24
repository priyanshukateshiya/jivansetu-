<?php
/* ============================================================================
   JivanSetu — outgoing mail

   Two templates, one sender, one log table.

   With config.php's smtp.enabled left off, a mail is still fully composed and
   written to `email_log`, and nothing leaves the machine. That is deliberate:
   the alert flow can be demonstrated and audited on a laptop with no mail
   server, and switching SMTP on later changes no calling code.

   A template returns the same structure the prototype's email preview already
   knows how to draw (to / subj / bnr / rows / cta / note), so api/mail-preview.php
   can hand the real template to the browser instead of a hard-coded copy.
   ========================================================================== */

require_once __DIR__ . '/_bootstrap.php';

function mail_from(): array {
    return [setting('mail_from', 'alerts@jivansetu.in'), setting('mail_from_name', 'JivanSetu')];
}

/* --------------------------------------------------------------- templates */

/** What a matched donor receives. */
function mail_donor_alert(array $donor, array $req, float $km): array {
    $group   = bg_disp($req['blood_group']);
    $place   = $req['hospital'] . ($req['area_name'] ? ', ' . $req['area_name'] : '');
    $by      = date('g:i A', strtotime($req['needed_by'] ?? 'now'));
    $on      = date('j M Y', strtotime($req['needed_by'] ?? 'now'));
    $lastDon = $donor['last_donation_date']
        ? 'Last donated ' . date('j M Y', strtotime($donor['last_donation_date'])) . ' · '
          . setting_int('donation_interval_days', 90) . ' days complete'
        : 'No donation on record · eligible';

    return [
        'to'   => $donor['email'],
        'subj' => sprintf('%s blood needed %s km away — %s', $group, number_format($km, 1), $place),
        'bnr'  => [
            'A patient near you needs ' . $group . ' blood',
            sprintf('%s · %d unit%s · needed by %s %s', $place, (int)$req['units'],
                    (int)$req['units'] === 1 ? '' : 's', $by, $on),
        ],
        'rows' => [
            ['Patient',            $req['patient_name'] . ($req['patient_age'] ? ', ' . $req['patient_age'] : '')],
            ['Blood group needed', $group],
            ['Your group',         bg_disp($donor['blood_group']) . ' — compatible'],
            ['Distance',           number_format($km, 1) . ' km from the hospital'],
            ['Your eligibility',   $lastDon],
            ['Raised by',          $req['requester_name']],
        ],
        'cta'  => 'Open JivanSetu to accept or decline',
        'note' => 'Your phone number is shared with the family only after you accept. '
                . 'You are receiving this because you are registered, eligible and within '
                . (int)$req['radius_km'] . ' km.',
    ];
}

/** What the requester receives when a donor accepts. */
function mail_requester_accepted(array $requester, array $donor, array $req, float $km, int $pending): array {
    return [
        'to'   => $requester['email'],
        'subj' => $donor['name'] . ' accepted your blood request',
        'bnr'  => [
            'A donor has accepted',
            sprintf('%s · %s · %s km from %s', $donor['name'], bg_disp($donor['blood_group']),
                    number_format($km, 1), $req['hospital']),
        ],
        'rows' => [
            ['Donor',          $donor['name']],
            ['Blood group',    bg_disp($donor['blood_group'])],
            ['Distance',       number_format($km, 1) . ' km'],
            ['Contact number', $donor['phone']],
            ['Accepted at',    date('j M Y, g:i A')],
            ['Still pending',  sprintf('%d donors notified, %d yet to respond',
                                       (int)$req['f_alerted'], $pending)],
        ],
        'cta'  => 'Open the request to see all matched donors',
        'note' => 'This number was shared because the donor agreed to donate. '
                . 'Please call and confirm timing with the hospital.',
    ];
}

/** The link somebody gets when they say they have forgotten their password. */
function mail_password_reset(array $user, string $link, int $minutes): array {
    return [
        'to'   => $user['email'],
        'subj' => 'Reset your JivanSetu password',
        'bnr'  => [
            'Password reset requested',
            'The link below works once, and expires in ' . $minutes . ' minutes.',
        ],
        'rows' => [
            ['Account',    $user['email']],
            ['Name',       $user['name']],
            ['Role',       ucfirst($user['role'])],
            ['Requested',  date('j M Y, g:i A')],
            ['Expires',    date('j M Y, g:i A', time() + $minutes * 60)],
            ['Reset link', $link],
        ],
        'cta'  => 'Open the link above to choose a new password',
        /* the reassurance matters: a reset request is also what an attack looks
           like, and the person reading this needs to know doing nothing is safe */
        'note' => 'If you did not ask for this, you can ignore this email — your password has '
                . 'not changed and nobody can change it without this link. It stops working once '
                . 'it is used, or when the time above passes.',
    ];
}

/* ------------------------------------------------------------------ render */

function mail_render(array $t): string {
    $esc = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $rows = '';
    foreach ($t['rows'] as $r) {
        $rows .= '<tr><td style="color:#8A7A79;width:44%;padding:6px 0">' . $esc($r[0])
               . '</td><td style="font-weight:600;padding:6px 0">' . $esc($r[1]) . '</td></tr>';
    }
    return '<div style="font-family:Segoe UI,Arial,sans-serif;color:#2B1D1C;max-width:600px">'
         . '<div style="background:#961A18;color:#fff;padding:22px 24px;border-radius:10px 10px 0 0">'
         . '<h2 style="margin:0;font-size:19px">' . $esc($t['bnr'][0]) . '</h2>'
         . '<p style="margin:6px 0 0;font-size:13.5px;color:#F3D3D2">' . $esc($t['bnr'][1]) . '</p></div>'
         . '<div style="border:1px solid #E7CFCE;border-top:0;padding:20px 24px;border-radius:0 0 10px 10px">'
         . '<table style="width:100%;border-collapse:collapse;font-size:13.5px">' . $rows . '</table>'
         . '<p style="margin:20px 0 0"><span style="display:inline-block;background:#961A18;color:#fff;'
         . 'padding:10px 16px;border-radius:8px;font-size:13px;font-weight:600">' . $esc($t['cta']) . '</span></p>'
         . '<p style="color:#8A7A79;font-size:12.5px;margin-top:16px">' . $esc($t['note']) . '</p>'
         . '<p style="color:#8A7A79;font-size:11.5px;margin-top:18px;border-top:1px solid #EFE2E1;padding-top:12px">'
         . 'JivanSetu · School of Engineering, RK University, Rajkot<br>'
         . 'You can turn email alerts off in your notification settings. In-app alerts will still reach you.</p>'
         . '</div></div>';
}

/* -------------------------------------------------------------------- send */

/**
 * Compose, log, and (if SMTP is on) send.
 * Returns the email_log id. Never throws — a mail problem must not roll back a
 * blood request.
 */
function mail_send(?int $userId, array $template): int {
    global $CONFIG;

    $body = mail_render($template);
    $smtp = $CONFIG['smtp'] ?? ['enabled' => false];

    /* Two switches, deliberately. config.php says whether this installation has
       a mail server it may use — a deployment fact. The mail_enabled setting
       says whether alerts should go out right now — a policy the administrator
       owns from admin-profile.php. Sending needs both, so turning the toggle off
       stops mail without anybody editing a file, and a machine with no
       credentials cannot start sending because somebody flipped a row. */
    $allowed = !empty($smtp['enabled']) && setting_int('mail_enabled', 0) === 1;

    if (!$allowed) {
        /* say which switch stopped it — "why did no mail arrive?" is otherwise a
           guess between a missing password and a toggle somebody turned off */
        $why = empty($smtp['enabled'])
            ? 'Not sent: smtp.enabled is off in api/config.php'
            : 'Not sent: the mail_enabled setting is off';
        run('INSERT INTO email_log (user_id, to_email, subject, body, status, error) VALUES (?,?,?,?,?,?)',
            [$userId, $template['to'], $template['subj'], $body, 'queued', $why]);
        return (int)db()->lastInsertId();
    }

    $status = 'sent';
    $error  = null;
    try {
        [$fromAddr, $fromName] = mail_from();

        /* Gmail — and most providers — will only send as the mailbox that
           authenticated. Given a login of kateshiyapriyanshu8@gmail.com and a
           mail_from of alerts@jivansetu.in, Gmail silently rewrites the From and
           the reply address is quietly wrong. Prefer the authenticated address
           and keep mail_from as the Reply-To, so replies still reach the project
           address and nothing is rewritten behind our back. */
        $replyTo = null;
        if (!empty($smtp['user']) && filter_var($smtp['user'], FILTER_VALIDATE_EMAIL)
            && strcasecmp($smtp['user'], $fromAddr) !== 0) {
            $replyTo  = $fromAddr;
            $fromAddr = $smtp['user'];
        }

        /* PHPMailer if it has been dropped into vendor/, plain mail() otherwise.
           Both paths write the same log row. */
        $phpmailer = APP_ROOT . '/vendor/autoload.php';
        if (is_file($phpmailer)) {
            require_once $phpmailer;
            $m = new PHPMailer\PHPMailer\PHPMailer(true);
            $m->isSMTP();
            $m->Host       = $smtp['host'];
            $m->Port       = (int)$smtp['port'];
            $m->SMTPAuth   = $smtp['user'] !== '';
            $m->Username   = $smtp['user'];
            /* an App Password is shown as "abcd efgh ijkl mnop"; pasting it with
               the spaces is the obvious thing to do, and fails authentication */
            $m->Password   = str_replace(' ', '', (string)$smtp['pass']);
            if (!empty($smtp['secure'])) $m->SMTPSecure = $smtp['secure'];
            $m->Timeout    = 20;
            $m->CharSet    = 'UTF-8';
            $m->setFrom($fromAddr, $fromName);
            if ($replyTo !== null) $m->addReplyTo($replyTo, $fromName);
            $m->addAddress($template['to']);
            $m->isHTML(true);
            $m->Subject = $template['subj'];
            $m->Body    = $body;
            $m->send();
        } else {
            $headers = "MIME-Version: 1.0\r\nContent-Type: text/html; charset=UTF-8\r\n"
                     . 'From: ' . $fromName . ' <' . $fromAddr . ">\r\n";
            if (!@mail($template['to'], $template['subj'], $body, $headers)) {
                throw new RuntimeException('mail() returned false');
            }
        }
    } catch (Throwable $e) {
        $status = 'failed';
        $error  = mb_substr($e->getMessage(), 0, 250);
    }

    run('INSERT INTO email_log (user_id, to_email, subject, body, status, error) VALUES (?,?,?,?,?,?)',
        [$userId, $template['to'], $template['subj'], $body, $status, $error]);
    return (int)db()->lastInsertId();
}
