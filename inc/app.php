<?php
/* ============================================================================
   JivanSetu — page bootstrap
   Included first by every .php screen in the project root. Nothing here is a
   screen.

   It reuses api/_bootstrap.php — the same PDO connection, the same session, the
   same settings, the same blood-group translation and the same validation
   helpers the JSON API uses. A rule is therefore written once and enforced in
   both places: the page and the endpoint cannot drift apart, because they are
   the same code.

   What this file adds on top:
     · HTML escaping and small formatters the pages call constantly
     · redirect / flash / post-redirect-get, so a refresh never re-submits
     · a CSRF token on every form
     · guard(), which sends a signed-out visitor to the login screen instead of
       answering with a 401 nobody would see
   ========================================================================== */

declare(strict_types=1);

define('HTML_PAGE', true);
require_once __DIR__ . '/../api/_bootstrap.php';

/* --------------------------------------------------------------- escaping */

/** Everything that reaches the page goes through this. */
function e(mixed $v): string {
    return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/* -------------------------------------------------------------- navigation */

function redirect(string $to): never {
    header('Location: ' . $to, true, 303);   // 303 = "GET the next page", never re-POST
    exit;
}

/** Where a role lands after logging in, as a real file this time. */
function home_url(string $role): string {
    return match ($role) {
        'donor' => 'donor-dashboard.php',
        'admin' => 'admin-dashboard.php',
        default => 'requester-dashboard.php',
    };
}

/**
 * An absolute URL for something that has to work outside the browser session —
 * in practice, links inside emails.
 *
 * Everything the site links to internally is relative ("donor-profile.php",
 * "api/locations.php", "uploads/…"), which is why this project moves between
 * localhost, a .test vhost and a real domain without a single path change. Do
 * not route those through here; relative is already correct and survives being
 * deployed into a subfolder.
 *
 * Emails are the exception. A reset link is opened on a phone, a week later, in
 * a client that has no idea what server sent it, so it must carry the scheme
 * and host with it.
 *
 * BASE_URL in .env wins when set. Otherwise the address is reconstructed from
 * the request, which is right on an ordinary host and is how this worked before
 * the setting existed. In production, set it: behind a proxy or load balancer
 * the request commonly reports plain http and an internal hostname, and an
 * emailed link built from that is dead the moment it is sent.
 */
function base_url(string $path = ''): string {
    global $CONFIG;

    $base = rtrim((string)($CONFIG['base_url'] ?? ''), '/');

    if ($base === '') {
        /* X-Forwarded-Proto is what a load balancer sets when it terminates
           HTTPS and talks to PHP over plain http — without it every generated
           link would say http:// on a site that is actually secure. */
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
              || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
              || ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443);

        $host = $_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? 'localhost';
        $dir  = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');

        $base = ($https ? 'https' : 'http') . '://' . $host . $dir;
    }

    return $path === '' ? $base : $base . '/' . ltrim($path, '/');
}

/* ------------------------------------------------------------------ flash
   A message raised just before a redirect would vanish with the old page, so
   it is parked in the session and shown by the page that loads next. This is
   the server-side version of the prototype's state.flash. */

function flash(string $message, string $kind = 'ok'): void {
    $_SESSION['flash'][] = ['message' => $message, 'kind' => $kind];
}

function take_flash(): array {
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}

/** What the user typed, kept across a failed post so the form comes back filled. */
function keep_input(array $except = ['password', 'password2', 'current']): void {
    $_SESSION['old'] = array_diff_key($_POST, array_flip($except));
}

function old(string $name, string $default = ''): string {
    $v = $_SESSION['old'][$name] ?? null;
    return $v === null ? $default : (is_scalar($v) ? (string)$v : $default);
}

function drop_old(): void { unset($_SESSION['old']); }

/** Which input a failed validation pointed at, so the page can focus it. */
function bad_field(): string { return (string)($_SESSION['badfield'] ?? ''); }

/* ------------------------------------------------------- field complaints
   A failed post comes back carrying one message per input that was wrong, so
   the form can show all of them at once instead of asking the person to
   discover them one submit at a time. js/app.js writes into the same slots
   before the post is ever made; these two are deliberately the same shape. */

/** Every complaint from the last failed post, keyed by input id. */
function field_errors(): array { return (array)($_SESSION['errors'] ?? []); }

/** The complaint about one input, or '' when it was fine. */
function field_error(string $id): string { return (string)(field_errors()[$id] ?? ''); }

/** What a failed input wears: the red border, and links to its messages. More
    than one id when a message covers several inputs — "email or password is
    not correct" belongs to both boxes, and must not point at either one. */
function err_attrs(string ...$ids): string {
    $bad = false;
    foreach ($ids as $id) $bad = $bad || field_error($id) !== '';
    $a = ' aria-describedby="' . e(implode(' ', array_map(fn ($id) => 'e-' . $id, $ids))) . '"';
    return $bad ? ' class="bad" aria-invalid="true"' . $a : $a;
}

/** The message slot under an input. Always rendered, empty when there is
    nothing to say, because the browser fills the same element later. */
function err_slot(string $id): string {
    $m = field_error($id);
    return '<p class="ferr' . ($m === '' ? '' : ' on') . '" id="e-' . e($id)
         . '" data-err="' . e($id) . '">' . e($m) . '</p>';
}

/* -------------------------------------------------------------- failure
   fail() in api/_bootstrap.php routes here when HTML_PAGE is on. A failed
   POST goes back to the form it came from with the message and the typed
   values; anything else gets a plain page, because there is no form to return
   to. */

/**
 * Send a failed post back to its form carrying every complaint it collected,
 * keyed by input id. Each one is shown under its own input by err_slot(), so
 * there is deliberately no summary toast as well — a count at the bottom of
 * the screen tells the person nothing the form is not already showing them.
 */
function page_fail_fields(array $errors): never {
    keep_input();
    $_SESSION['errors']   = $errors;
    $_SESSION['badfield'] = (string)array_key_first($errors);
    redirect($_SERVER['REQUEST_URI'] ?? 'index.php');
}

function page_fail(string $message, int $code = 400, ?string $field = null): never {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        flash($message, 'bad');
        keep_input();
        $_SESSION['badfield'] = $field ?? '';
        redirect($_SERVER['REQUEST_URI'] ?? 'index.php');
    }
    page_crash($message, '', $code);
}

function page_crash(string $message, string $where = '', int $code = 500): never {
    if (!headers_sent()) {
        http_response_code($code);
        header('Content-Type: text/html; charset=utf-8');
    }
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
       . '<meta name="viewport" content="width=device-width, initial-scale=1">'
       . '<title>JivanSetu</title><link rel="stylesheet" href="css/style.css"></head>'
       . '<body><section class="screen"><div class="section" style="max-width:720px;margin:60px auto">'
       . '<div class="card"><h3>' . ($code === 404 ? 'Not found' : 'Something stopped this page') . '</h3>'
       . '<p style="font-size:14px;margin:10px 0 0">' . e($message) . '</p>'
       . ($where !== '' ? '<p class="sub" style="margin-top:8px">' . e($where) . '</p>' : '')
       . '<div style="margin-top:18px;display:flex;gap:10px">'
       . '<a class="btn" href="index.php" style="text-decoration:none;display:inline-block">Back to home</a>'
       . '<a class="btn quiet" href="login.php" style="text-decoration:none;display:inline-block">Log in</a>'
       . '</div></div></div></section></body></html>';
    exit;
}

/* -------------------------------------------------------------------- csrf
   One token per session. Every form that changes something carries it, and
   post() refuses to run without it — so a form on another site cannot make a
   logged-in browser close a request or verify a donation. */

function csrf(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
    return $_SESSION['csrf'];
}

function csrf_field(): string {
    return '<input type="hidden" name="_token" value="' . e(csrf()) . '">';
}

/** True when this request is a form post that carries the right token. */
function is_post(): bool {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') return false;
    if (!hash_equals(csrf(), (string)($_POST['_token'] ?? ''))) {
        flash('That form expired. Please try again.', 'bad');
        redirect($_SERVER['REQUEST_URI'] ?? 'index.php');
    }
    return true;
}

/** Which submit button was pressed: <button name="do" value="accept">. */
function action(): string { return field('do'); }

/* -------------------------------------------------------------------- auth */

/**
 * Require a signed-in user, optionally of certain roles.
 * A stranger is sent to the login screen with a note of where they were going;
 * somebody signed in as the wrong role goes to their own dashboard.
 */
function guard(string ...$roles): array {
    $u = current_user();
    if (!$u) {
        $_SESSION['next'] = $_SERVER['REQUEST_URI'] ?? null;
        flash('Please log in to continue.', 'bad');
        redirect('login.php');
    }
    if ($roles && !in_array($u['role'], $roles, true)) {
        flash('That screen belongs to a different kind of account.', 'bad');
        redirect(home_url($u['role']));
    }
    return $u;
}

/* ------------------------------------------------------------------ people */

/** "Kateshiya Priyanshu Bhaveshbhai" → "Kateshiya Priyanshu B." for the sidebar. */
function short_name(string $name): string {
    $parts = preg_split('/\s+/', trim($name)) ?: [];
    if (count($parts) < 3) return $name;
    $last = array_pop($parts);
    return implode(' ', $parts) . ' ' . mb_strtoupper(mb_substr($last, 0, 1)) . '.';
}

function photo_url(?string $file): ?string {
    global $CONFIG;
    return $file ? ($CONFIG['upload_dir'] ?? 'uploads') . '/' . rawurlencode($file) : null;
}

/** The round photo-or-initials mark, used in the sidebar, headers and rows. */
function avatar(array $u, string $class = 'avatar', string $style = ''): string {
    $src = photo_url($u['photo'] ?? null);
    $ini = $u['initials'] ?: initials_of($u['name'] ?? '?');
    return '<div class="' . e($class) . '"' . ($style ? ' style="' . e($style) . '"' : '') . '>'
         . ($src ? '<img src="' . e($src) . '" alt="">' : e($ini))
         . '</div>';
}

/* ------------------------------------------------------------------ counts */

function unread_count(int $userId): int {
    return (int)scalar('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0', [$userId]);
}

/** Alerts a donor has not opened yet — the number on their bell. */
function donor_alert_count(int $donorId): int {
    return (int)scalar(
        "SELECT COUNT(*) FROM request_donors rd JOIN requests r ON r.id = rd.request_id
          WHERE rd.donor_id = ? AND rd.status = 'sent' AND r.status = 'open'", [$donorId]);
}

/* -------------------------------------------------------------- formatting */

function n(int|float|null $v): string { return number_format((float)($v ?? 0)); }

function date_or(?string $ts, string $format = 'j M Y', string $empty = 'Never'): string {
    return $ts ? date($format, strtotime($ts)) : $empty;
}

/** How long is left before a deadline: "4 h 12 m", or "overdue". */
function time_left(?string $deadline): string {
    if (!$deadline) return '—';
    $s = strtotime($deadline) - time();
    if ($s <= 0) return 'overdue';
    $h = intdiv($s, 3600); $m = intdiv($s % 3600, 60);
    if ($h >= 24) { $d = intdiv($h, 24); return $d . ' d ' . ($h % 24) . ' h'; }
    return $h . ' h ' . $m . ' m';
}

/** The pill each status wears, kept in one place so the tables agree. */
function status_tag(string $status): string {
    [$cls, $label] = match ($status) {
        'open', 'sent'     => ['soft', $status === 'open' ? 'Active' : 'Sent'],
        'fulfilled', 'verified', 'accepted', 'active' => ['ok', ucfirst($status)],
        'viewed', 'pending' => ['wait', ucfirst($status)],
        default             => ['mute', ucfirst($status)],
    };
    return '<span class="tag ' . $cls . '">' . e($label) . '</span>';
}

function urgency_tag(string $urgency): string {
    $cls = match ($urgency) { 'critical' => 'red', 'urgent' => 'wait', default => 'mute' };
    return '<span class="tag ' . $cls . '">' . e(ucfirst($urgency)) . '</span>';
}

/* ------------------------------------------------------------------ inputs */

const BLOOD_GROUPS = ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'];

/**
 * The blood-group chip row. The buttons are for the eye; the hidden input is
 * what actually posts, so the form works the same with or without JavaScript
 * once a group is chosen.
 */
function chip_row(string $name, string $selected = 'B+'): string {
    $selected = bg_norm($selected);
    $out = '<div class="chips" data-chips="' . e($name) . '">';
    foreach (BLOOD_GROUPS as $g) {
        $out .= '<button type="button" class="chip" data-val="' . e($g) . '" aria-pressed="'
              . ($g === $selected ? 'true' : 'false') . '">' . e(bg_disp($g)) . '</button>';
    }
    return $out . '</div><input type="hidden" name="' . e($name) . '" value="' . e($selected) . '">';
}

/** The same idea for the three urgency cards. */
function urgency_row(string $name, string $selected = 'critical'): string {
    $opts = [
        ['critical', 'Critical', 'within 6 hours'],
        ['urgent',   'Urgent',   'within 24 hours'],
        ['normal',   'Normal',   'within 3 days'],
    ];
    $out = '<div class="urg" data-urg="' . e($name) . '">';
    foreach ($opts as [$val, $title, $sub]) {
        $out .= '<button type="button" data-val="' . e($val) . '" aria-pressed="'
              . ($val === $selected ? 'true' : 'false') . '">'
              . '<div class="u">' . e($title) . '</div><div class="s">' . e($sub) . '</div></button>';
    }
    return $out . '</div><input type="hidden" name="' . e($name) . '" value="' . e($selected) . '">';
}

/** <option> list from rows of [id, name], with one pre-selected. */
function options(array $rows, string $valueKey, string $labelKey, int|string|null $selected = null): string {
    $out = '';
    foreach ($rows as $r) {
        $v = (string)$r[$valueKey];
        $out .= '<option value="' . e($v) . '"' . ((string)$selected === $v ? ' selected' : '') . '>'
              . e($r[$labelKey]) . '</option>';
    }
    return $out;
}
