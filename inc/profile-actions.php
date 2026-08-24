<?php
/* ============================================================================
   JivanSetu — what the three profile screens can change

   Included by donor-profile.php, requester-profile.php and admin-profile.php,
   which ask for the same four things and differ only in what they show around
   them. The rules are the same ones api/profile.php enforces.

   Two fields are deliberately NOT editable by their owner:

     · blood_group — a donor who could change their own verified group would
       walk into every match in the city. Only an administrator can correct it.
     · role        — for the obvious reason.
   ========================================================================== */

declare(strict_types=1);

/** Handles a profile POST and redirects. Returns only when there was no post. */
function handle_profile_post(array $me, string $backTo): void
{
    if (!is_post()) return;

    global $CONFIG;
    $id = (int)$me['id'];

    switch (action()) {

    /* ------------------------------------------------------------ details */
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

        $ageRaw = field('age', (string)$me['age']);
        $age = preg_match('/^\d{1,3}$/', $ageRaw) ? (int)$ageRaw : ($me['age'] === null ? null : (int)$me['age']);
        if ($me['role'] === 'donor' && $age !== null) {
            $min = setting_int('donor_min_age', 18);
            $max = setting_int('donor_max_age', 65);
            if ($age < $min || $age > $max) fail("Donors must be between {$min} and {$max} years old.", 400, 'age');
        }

        /* moving house re-points the coordinates the engine measures from */
        $districtId = (int)($me['district_id'] ?? 0) ?: null;
        $areaId     = (int)($me['area_id'] ?? 0) ?: null;
        $lat = $me['lat']; $lng = $me['lng'];

        if ($newArea = field_int('area_id')) {
            $a = row('SELECT * FROM areas WHERE id = ?', [$newArea]);
            if (!$a) fail('That area no longer exists.', 400, 'area_id');
            $areaId     = (int)$a['id'];
            $districtId = (int)$a['district_id'];
            $lat = $a['lat']; $lng = $a['lng'];
        }

        run('UPDATE users
                SET name = ?, initials = ?, phone = ?, email = ?, age = ?,
                    district_id = ?, area_id = ?, lat = ?, lng = ?
              WHERE id = ?',
            [$name, initials_of($name), $phone, $email, $age, $districtId, $areaId, $lat, $lng, $id]);

        log_activity($id, 'profile_save');
        flash('Profile updated. A new location is used from the next request.');
        redirect($backTo);
    }

    /* ----------------------------------------------------------- password */
    case 'password': {
        $current = (string)($_POST['current']   ?? '');
        $next    = (string)($_POST['password']  ?? '');
        $again   = (string)($_POST['password2'] ?? '');

        if (!password_verify($current, $me['password_hash'])) {
            fail('Your current password is not correct.', 401, 'current');
        }
        if (strlen($next) < 6)  fail('The new password must be at least 6 characters.', 400, 'password');
        if ($next !== $again)   fail('The two passwords do not match.', 400, 'password2');
        if ($next === $current) fail('The new password must be different from the old one.', 400, 'password');

        run('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($next, PASSWORD_DEFAULT), $id]);
        log_activity($id, 'password_change');
        flash('Password changed. Use the new one from your next login.');
        redirect($backTo);
    }

    /* -------------------------------------------------------------- photo
       The prototype kept photos as base64 in sessionStorage and warned that a
       large one would not survive. A real upload has none of that problem —
       but it has a worse one, so: a file is accepted only if PHP's own image
       inspection agrees it is an image, and it is saved under a name this code
       chooses, never the name the browser sent. */
    case 'photo': {
        if (empty($_FILES['photo']) || $_FILES['photo']['error'] !== UPLOAD_ERR_OK) {
            $why = [
                UPLOAD_ERR_INI_SIZE  => 'That image is larger than the server allows.',
                UPLOAD_ERR_FORM_SIZE => 'That image is too large.',
                UPLOAD_ERR_PARTIAL   => 'The upload was interrupted. Try again.',
                UPLOAD_ERR_NO_FILE   => 'Choose an image first.',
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
        flash('Photo updated.');
        redirect($backTo);
    }

    case 'photo_clear': {
        if (!$me['photo']) fail('No photo to remove.', 400);
        $dir = APP_ROOT . '/' . ($CONFIG['upload_dir'] ?? 'uploads');
        if (is_file($dir . '/' . $me['photo'])) @unlink($dir . '/' . $me['photo']);
        run('UPDATE users SET photo = NULL WHERE id = ?', [$id]);
        flash('Photo removed.');
        redirect($backTo);
    }

    /* ------------------------------------------------------------ settings
       Admin only. This is what makes "stored as settings, not written into the
       code" on the admin profile literally true. */
    case 'settings': {
        if ($me['role'] !== 'admin') fail('Only an administrator can change system settings.', 403);

        $allowed = ['search_radius_km', 'donation_interval_days', 'max_open_requests',
                    'max_alerts_per_request', 'donor_min_age', 'donor_max_age', 'mail_enabled'];
        $saved = [];
        foreach ($allowed as $key) {
            if (!array_key_exists($key, $_POST)) continue;
            $val = trim((string)$_POST[$key]);
            if (!preg_match('/^\d{1,4}$/', $val)) fail('“' . $key . '” must be a whole number.', 400, $key);
            run('UPDATE settings SET svalue = ? WHERE skey = ?', [$val, $key]);
            $saved[$key] = $val;
        }
        if (!$saved) fail('Nothing to change.', 400);

        log_activity($id, 'settings_update', '', json_encode($saved));
        flash('System settings saved. They apply from the next request.');
        redirect($backTo);
    }

    /* --------------------------------------------------------- mail test
       One real email to the administrator's own address, so "is the App
       Password right?" is answered by the mail server instead of by waiting
       to hear whether a donor ever got an alert.

       The failure is the useful half: mail_send() catches its own errors into
       email_log, so a wrong password comes back in Gmail's own words — "535
       Username and Password not accepted" — rather than as silence. */
    case 'mailtest': {
        if ($me['role'] !== 'admin') fail('Only an administrator can send a test email.', 403);
        require_once APP_ROOT . '/api/_mailer.php';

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
                ['Sent to', $me['email']],
                ['Server',  $CONFIG['smtp']['host'] . ':' . $CONFIG['smtp']['port']],
                ['Account', $CONFIG['smtp']['user'] ?: '(no authentication)'],
                ['Sent at', date('j M Y, g:i A')],
            ],
            'cta'  => 'Password reset links and donor alerts will arrive the same way',
            'note' => 'Sent from admin-profile.php to check delivery. Nobody else received it.',
        ]);

        $log = row('SELECT status, error FROM email_log WHERE id = ?', [$logId]);
        log_activity($id, 'mail_test', (string)($log['status'] ?? ''), (string)($log['error'] ?? ''));

        if (($log['status'] ?? '') !== 'sent') {
            fail('The server refused it: ' . ($log['error'] ?: 'no reason given')
               . ' — the full text is on the Reports page.', 502);
        }
        flash('Test email sent to ' . $me['email'] . '. Check the inbox, and spam.');
        redirect($backTo);
    }

    default:
        fail('Unknown action.', 400);
    }
}

/**
 * The photo card, identical on all three screens.
 * It posts on its own so choosing a file uploads immediately.
 */
function photo_card(array $me, string $backTo): void
{
    ?>
    <div class="card">
      <h3>Profile photo</h3>
      <p class="sub">Shown to you inside the app. It is never displayed publicly.</p>
      <div class="photorow" style="margin-top:16px">
        <?= avatar($me, 'photo') ?>
        <div>
          <div class="who-name"><?= e($me['name']) ?></div>
          <div class="sub">JPG, PNG, GIF or WebP · up to 4 MB · square works best.</div>
          <div class="acts">
            <form method="post" action="<?= e($backTo) ?>" enctype="multipart/form-data" style="display:inline-flex;gap:10px;align-items:center">
              <?= csrf_field() ?>
              <input type="hidden" name="do" value="photo">
              <label class="btn sm" for="photofile" style="display:inline-block">Choose photo</label>
              <input type="file" id="photofile" name="photo" accept="image/*" onchange="this.form.submit()">
              <button class="btn quiet sm" data-nolock>Upload</button>
            </form>
            <?php if ($me['photo']): ?>
              <form method="post" action="<?= e($backTo) ?>" style="display:inline">
                <?= csrf_field() ?>
                <button class="btn quiet sm" name="do" value="photo_clear"
                        data-confirm="Remove your profile photo?">Remove</button>
              </form>
            <?php endif; ?>
          </div>
        </div>
      </div>
    </div>
    <?php
}

/** The change-password card, identical on all three screens. */
function password_card(string $backTo): void
{
    $bad = bad_field();
    ?>
    <div class="card">
      <h3>Change password</h3>
      <p class="sub">You need your current one — an open session is not proof enough to change it.</p>
      <form method="post" action="<?= e($backTo) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="do" value="password">
        <div class="row r3" style="margin-top:16px">
          <div><label class="f" for="pwc">Current password</label>
            <input id="pwc" name="current" type="password" autocomplete="current-password"<?= $bad === 'current' ? ' autofocus' : '' ?>></div>
          <div><label class="f" for="pw1">New password</label>
            <input id="pw1" name="password" type="password" autocomplete="new-password"<?= $bad === 'password' ? ' autofocus' : '' ?>></div>
          <div><label class="f" for="pw2">Confirm new password</label>
            <input id="pw2" name="password2" type="password" autocomplete="new-password"<?= $bad === 'password2' ? ' autofocus' : '' ?>></div>
        </div>
        <div style="margin-top:18px"><button class="btn quiet sm">Change password</button></div>
      </form>
    </div>
    <?php
}

/**
 * The area picker, grouped by district. Choosing one moves the coordinates
 * every distance is measured from, so it is one select and not three.
 */
function area_select(string $name, ?int $selected, string $id = 'areaSel'): string
{
    $areas = rows('SELECT a.id, a.name, d.name AS district, d.state
                     FROM areas a JOIN districts d ON d.id = a.district_id
                 ORDER BY d.state, d.name, a.name');
    $grouped = [];
    foreach ($areas as $a) $grouped[$a['district'] . ', ' . $a['state']][] = $a;

    $out = '<select id="' . e($id) . '" name="' . e($name) . '">';
    foreach ($grouped as $label => $list) {
        $out .= '<optgroup label="' . e($label) . '">';
        foreach ($list as $a) {
            $out .= '<option value="' . (int)$a['id'] . '"'
                  . ((int)$a['id'] === $selected ? ' selected' : '') . '>' . e($a['name']) . '</option>';
        }
        $out .= '</optgroup>';
    }
    return $out . '</select>';
}
