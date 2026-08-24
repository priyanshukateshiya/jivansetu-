<?php
/* ============================================================================
   GET  api/profile.php
   POST api/profile.php  action = save | password | photo | photo_clear | settings

   One file for all three roles' profile screens — they ask for the same things.

   Two fields are deliberately NOT editable by their owner:

     · blood_group — a donor changing their own verified group would let anyone
       walk into every match in the city. Only an admin can correct it.
     · role        — for the obvious reason.
   ========================================================================== */

require_once __DIR__ . '/_bootstrap.php';

$me  = require_user();
$id  = (int)$me['id'];
global $CONFIG;

/* ------------------------------------------------------------------- read */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {

    $place = row(
        'SELECT d.id AS district_id, d.name AS district, d.state,
                a.id AS area_id, a.name AS area
           FROM users u
      LEFT JOIN districts d ON d.id = u.district_id
      LEFT JOIN areas a     ON a.id = u.area_id
          WHERE u.id = ?', [$id]);

    $stats = [];
    if ($me['role'] === 'donor') {
        $stats = [
            'donations'    => (int)scalar("SELECT COUNT(*) FROM donations WHERE donor_id = ? AND status = 'verified'", [$id]),
            'accepted'     => (int)scalar("SELECT COUNT(*) FROM request_donors WHERE donor_id = ? AND status = 'accepted'", [$id]),
            'lockDaysLeft' => lock_days_left($me['last_donation_date']),
        ];
    } elseif ($me['role'] === 'requester') {
        $stats = [
            'raised'    => (int)scalar('SELECT COUNT(*) FROM requests WHERE requester_id = ?', [$id]),
            'fulfilled' => (int)scalar("SELECT COUNT(*) FROM requests WHERE requester_id = ? AND status = 'fulfilled'", [$id]),
            'open'      => (int)scalar("SELECT COUNT(*) FROM requests WHERE requester_id = ? AND status = 'open'", [$id]),
            'openLimit' => setting_int('max_open_requests', 3),
        ];
    } else {
        $stats = [
            'donorsLocked' => (int)scalar(
                "SELECT COUNT(*) FROM users
                  WHERE role = 'donor' AND last_donation_date IS NOT NULL
                    AND DATEDIFF(CURDATE(), last_donation_date) < ?",
                [setting_int('donation_interval_days', 90)]),
            'pending'      => (int)scalar("SELECT COUNT(*) FROM donations WHERE status = 'pending'"),
        ];
    }

    ok([
        'user'     => public_user($me),
        'place'    => $place,
        'stats'    => $stats,
        'settings' => $me['role'] === 'admin' ? settings() : null,
    ]);
}

/* ------------------------------------------------------------------ write */
$action = field('action', 'save');

switch ($action) {

/* ------------------------------------------------------------------ save */
case 'save': {
    $name = field('name', $me['name']);
    if (mb_strlen($name) < 2) fail('Please enter your full name.', 400, 'name');

    $phone = preg_replace('/\D/', '', field('phone', $me['phone']));
    if (strlen($phone) !== 10) fail('Please enter a 10-digit mobile number.', 400, 'phone');

    $email = mb_strtolower(field('email', $me['email']));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) fail('Please enter a valid email address.', 400, 'email');
    if ($email !== $me['email'] && scalar('SELECT id FROM users WHERE email = ? AND id <> ?', [$email, $id])) {
        fail('Another account already uses that email.', 409, 'email');
    }

    $age = field('age', (string)$me['age']);
    $age = preg_match('/^\d{1,3}$/', $age) ? (int)$age : ($me['age'] === null ? null : (int)$me['age']);
    if ($me['role'] === 'donor' && $age !== null) {
        $min = setting_int('donor_min_age', 18);
        $max = setting_int('donor_max_age', 65);
        if ($age < $min || $age > $max) fail("Donors must be between {$min} and {$max} years old.", 400, 'age');
    }

    /* moving house re-points the coordinates the engine measures from */
    $districtId = field_int('district_id', (int)($me['district_id'] ?? 0)) ?: null;
    $areaId     = field_int('area_id', (int)($me['area_id'] ?? 0)) ?: null;
    $lat = $me['lat']; $lng = $me['lng'];

    if ($areaId) {
        $a = row('SELECT * FROM areas WHERE id = ?', [$areaId]);
        if (!$a) fail('That area no longer exists.', 400, 'area');
        $districtId = (int)$a['district_id'];
        $lat = $a['lat']; $lng = $a['lng'];
    } elseif ($districtId) {
        $d = row('SELECT * FROM districts WHERE id = ?', [$districtId]);
        if (!$d) fail('That district no longer exists.', 400, 'district');
        $lat = $d['lat']; $lng = $d['lng'];
    }

    run('UPDATE users
            SET name = ?, initials = ?, phone = ?, email = ?, age = ?,
                district_id = ?, area_id = ?, lat = ?, lng = ?
          WHERE id = ?',
        [$name, initials_of($name), $phone, $email, $age, $districtId, $areaId, $lat, $lng, $id]);

    log_activity($id, 'profile_save');
    ok(['user' => public_user(row('SELECT * FROM users WHERE id = ?', [$id])),
        'message' => 'Profile updated. New location will be used from the next request.']);
}

/* -------------------------------------------------------------- password */
case 'password': {
    $current = (string)(input()['current'] ?? '');
    $next    = (string)(input()['password'] ?? '');
    $again   = (string)(input()['password2'] ?? $next);

    if (!password_verify($current, $me['password_hash'])) {
        fail('Your current password is not correct.', 401, 'current');
    }
    if (strlen($next) < 6)  fail('The new password must be at least 6 characters.', 400, 'password');
    if ($next !== $again)   fail('The two passwords do not match.', 400, 'password2');
    if ($next === $current) fail('The new password must be different from the old one.', 400, 'password');

    run('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($next, PASSWORD_DEFAULT), $id]);
    log_activity($id, 'password_change');
    ok(['message' => 'Password changed. Use the new one from your next login.']);
}

/* ----------------------------------------------------------------- photo
   The prototype kept photos as base64 in sessionStorage and warned that a
   large one would not survive. A real upload has none of that problem — but it
   has a worse one, so the checks below matter: a file is accepted only if PHP's
   own image inspection agrees it is an image, and it is saved under a name this
   code chooses, never the name the browser sent. */
case 'photo': {
    if (empty($_FILES['photo']) || $_FILES['photo']['error'] !== UPLOAD_ERR_OK) {
        $why = [
            UPLOAD_ERR_INI_SIZE   => 'That image is larger than the server allows.',
            UPLOAD_ERR_FORM_SIZE  => 'That image is too large.',
            UPLOAD_ERR_PARTIAL    => 'The upload was interrupted. Try again.',
            UPLOAD_ERR_NO_FILE    => 'Choose an image first.',
        ][$_FILES['photo']['error'] ?? UPLOAD_ERR_NO_FILE] ?? 'Could not read that file.';
        fail($why, 400, 'photo');
    }

    $tmp = $_FILES['photo']['tmp_name'];
    if (!is_uploaded_file($tmp)) fail('Could not read that file.', 400, 'photo');
    if ($_FILES['photo']['size'] > 4 * 1024 * 1024) fail('That image is over 4 MB. Pick a smaller one.', 400, 'photo');

    $info = @getimagesize($tmp);
    $ext  = match ($info[2] ?? 0) {
        IMAGETYPE_JPEG => 'jpg',
        IMAGETYPE_PNG  => 'png',
        IMAGETYPE_GIF  => 'gif',
        IMAGETYPE_WEBP => 'webp',
        default        => null,
    };
    if ($ext === null) fail('Choose an image file — JPG, PNG, GIF or WebP.', 400, 'photo');

    $dir = APP_ROOT . '/' . ($CONFIG['upload_dir'] ?? 'uploads');
    if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
        fail('The uploads folder does not exist and could not be created.', 500);
    }
    if (!is_writable($dir)) fail('The uploads folder is not writable by the web server.', 500);

    $file = sprintf('u%d-%s.%s', $id, bin2hex(random_bytes(6)), $ext);
    if (!move_uploaded_file($tmp, $dir . '/' . $file)) fail('Could not save the image.', 500);

    if ($me['photo'] && is_file($dir . '/' . $me['photo'])) @unlink($dir . '/' . $me['photo']);
    run('UPDATE users SET photo = ? WHERE id = ?', [$file, $id]);

    log_activity($id, 'photo_upload', $file);
    ok(['photo' => ($CONFIG['upload_dir'] ?? 'uploads') . '/' . $file, 'message' => 'Photo updated.']);
}

case 'photo_clear': {
    if (!$me['photo']) fail('No photo to remove.', 400);
    $dir = APP_ROOT . '/' . ($CONFIG['upload_dir'] ?? 'uploads');
    if (is_file($dir . '/' . $me['photo'])) @unlink($dir . '/' . $me['photo']);
    run('UPDATE users SET photo = NULL WHERE id = ?', [$id]);
    ok(['photo' => null, 'message' => 'Photo removed.']);
}

/* -------------------------------------------------------------- settings
   Admin only. This is what makes "stored as settings, not written into the
   code" on admin-profile.html literally true. */
case 'settings': {
    require_user('admin');
    $allowed = ['search_radius_km', 'donation_interval_days', 'max_open_requests',
                'max_alerts_per_request', 'donor_min_age', 'donor_max_age', 'mail_enabled'];
    $saved = [];
    foreach ($allowed as $key) {
        if (!array_key_exists($key, input())) continue;
        $val = (string)input()[$key];
        if (!preg_match('/^\d{1,4}$/', $val)) fail('“' . $key . '” must be a whole number.', 400, $key);
        run('UPDATE settings SET svalue = ? WHERE skey = ?', [$val, $key]);
        $saved[$key] = $val;
    }
    if (!$saved) fail('Nothing to change.', 400);
    log_activity($id, 'settings_update', '', json_encode($saved));
    ok(['settings' => $saved, 'message' => 'System settings saved. They apply to the next request.']);
}

/* ------------------------------------------------------------- mail test
   Admin only. Sends one real email to the administrator's own address, so that
   "is the App Password right?" is answered by the SMTP server rather than by
   waiting to see whether a donor ever mentions getting an alert.

   The failure is the useful half. mail_send() catches its own errors and writes
   them to email_log, so a wrong password comes back as Gmail's own words —
   "535 Username and Password not accepted" — instead of silence. */
case 'mailtest': {
    require_user('admin');
    require_once __DIR__ . '/_mailer.php';

    global $CONFIG;
    if (empty($CONFIG['smtp']['enabled'])) {
        fail('smtp.enabled is still false in api/config.php, so nothing would be sent.', 409);
    }
    if (setting_int('mail_enabled', 0) !== 1) {
        fail('The “Send alerts over SMTP” setting is off, so nothing would be sent.', 409);
    }

    $logId = mail_send($id, [
        'to'   => $me['email'],
        'subj' => 'JivanSetu test email',
        'bnr'  => ['Test email', 'If you are reading this, sending works.'],
        'rows' => [
            ['Sent to',   $me['email']],
            ['Server',    $CONFIG['smtp']['host'] . ':' . $CONFIG['smtp']['port']],
            ['Account',   $CONFIG['smtp']['user'] ?: '(no authentication)'],
            ['Sent at',   date('j M Y, g:i A')],
        ],
        'cta'  => 'Password reset links and donor alerts will arrive the same way',
        'note' => 'Sent from admin-profile.php to check delivery. Nobody else received it.',
    ]);

    $log = row('SELECT status, error FROM email_log WHERE id = ?', [$logId]);
    log_activity($id, 'mail_test', $log['status'] ?? '', (string)($log['error'] ?? ''));

    if (($log['status'] ?? '') !== 'sent') {
        fail('The server refused it: ' . ($log['error'] ?: 'no reason given')
           . ' — the full text is on the Reports page.', 502);
    }
    ok(['message' => 'Test email sent to ' . $me['email'] . '. Check the inbox, and spam.']);
}

default:
    fail('Unknown action.', 400);
}
