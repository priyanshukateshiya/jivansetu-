<?php
/* ============================================================================
   JivanSetu — shared API bootstrap
   Included first by every endpoint under api/. Nothing here is an endpoint.

   Responsibilities:
     · one PDO connection, exceptions on, no emulated prepares
     · the session (this is what replaces sessionStorage from the prototype)
     · one JSON shape for every reply, including crashes
     · blood-group translation between the UI's "A−" and the DB's "A-"
     · settings, read once per request
   ========================================================================== */

declare(strict_types=1);

const APP_ROOT = __DIR__ . '/..';

$CONFIG = require __DIR__ . '/config.php';

/* A .php screen under the project root defines HTML_PAGE before including this
   file. It then gets the same connection, session, settings and helpers, but
   the output is a page and not JSON. inc/app.php is the only thing that sets
   it — everything under api/ leaves it false and behaves exactly as before. */
if (!defined('HTML_PAGE')) define('HTML_PAGE', false);

/* ------------------------------------------------------------------- clock
   One timezone, set here, for both halves of the system.

   Laragon's php.ini leaves date.timezone unset, so PHP falls back to UTC, while
   MySQL follows the machine clock — on an Indian laptop that is IST, 5½ hours
   ahead. The two write into the same DATETIME columns: created_at comes from
   MySQL's NOW(), needed_by from PHP's date(). Left alone, rows in one column
   sit in two different frames, every "4 minutes ago" on the site is out by five
   and a half hours, and the 90-day lock can be a day out between midnight and
   half past five.

   Pinning PHP here and the connection in db() means neither depends on how the
   machine happens to be configured. Change this one line to move the whole
   system to another timezone. */
const APP_TZ = 'Asia/Kolkata';
date_default_timezone_set(APP_TZ);

/* ------------------------------------------------------------------ output */

if (!HTML_PAGE) header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

/** Send a JSON reply and stop. */
function json_out(array $payload, int $code = 200): never {
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** Success. */
function ok(array $data = []): never {
    json_out(['ok' => true] + $data);
}

/** Failure. `field` lets the register form focus the offending input.
    On a page, page_fail() (inc/app.php) turns the same call into a red message
    on the form the user is looking at — so one validation rule serves both. */
function fail(string $message, int $code = 400, ?string $field = null): never {
    if (HTML_PAGE) page_fail($message, $code, $field);
    $out = ['ok' => false, 'error' => $message];
    if ($field !== null) $out['field'] = $field;
    json_out($out, $code);
}

/* A PHP notice must not arrive as HTML in the middle of a JSON body — the
   browser would show "Unexpected token <" and hide the real cause. */
set_error_handler(function (int $no, string $str, string $file, int $line) {
    throw new ErrorException($str, 0, $no, $file, $line);
});

set_exception_handler(function (Throwable $e) use ($CONFIG) {
    error_log('[jivansetu] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    $where = basename($e->getFile()) . ':' . $e->getLine();

    if (HTML_PAGE) {
        page_crash(empty($CONFIG['debug'])
            ? 'Something went wrong on the server.'
            : $e->getMessage(), empty($CONFIG['debug']) ? '' : $where);
    }
    if (!empty($CONFIG['debug'])) {
        json_out(['ok' => false, 'error' => $e->getMessage(), 'where' => $where], 500);
    }
    json_out(['ok' => false, 'error' => 'Something went wrong on the server.'], 500);
});

/* ----------------------------------------------------------------- session */

session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_name('JIVANSETU');
session_start();

/* -------------------------------------------------------------------- data */

function db(): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;

    global $CONFIG;
    $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
        $CONFIG['db_host'], $CONFIG['db_port'], $CONFIG['db_name']);
    try {
        $pdo = new PDO($dsn, $CONFIG['db_user'], $CONFIG['db_pass'], [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    } catch (PDOException $e) {
        fail('Cannot reach the database. Is MySQL running in Laragon, and has sql/ been imported?', 500);
    }

    /* Put the connection on the same clock as PHP, as a fixed offset rather than
       a named zone — a named zone needs MySQL's timezone tables loaded, which is
       not the case on a stock Laragon install and would fail silently. */
    $offset = (new DateTimeZone(APP_TZ))->getOffset(new DateTime('now', new DateTimeZone(APP_TZ)));
    $pdo->exec(sprintf("SET time_zone = '%s%02d:%02d'",
        $offset < 0 ? '-' : '+', intdiv(abs($offset), 3600), intdiv(abs($offset) % 3600, 60)));

    return $pdo;
}

/** One row, or null. */
function row(string $sql, array $args = []): ?array {
    $st = db()->prepare($sql);
    $st->execute($args);
    $r = $st->fetch();
    return $r === false ? null : $r;
}

/** All rows. */
function rows(string $sql, array $args = []): array {
    $st = db()->prepare($sql);
    $st->execute($args);
    return $st->fetchAll();
}

/** First column of the first row. */
function scalar(string $sql, array $args = []) {
    $st = db()->prepare($sql);
    $st->execute($args);
    $v = $st->fetchColumn();
    return $v === false ? null : $v;
}

/** Run a write, return the statement. */
function run(string $sql, array $args = []): PDOStatement {
    $st = db()->prepare($sql);
    $st->execute($args);
    return $st;
}

/* ---------------------------------------------------------------- settings */

function settings(): array {
    static $cache = null;
    if ($cache !== null) return $cache;
    $cache = [];
    foreach (rows('SELECT skey, svalue FROM settings') as $r) {
        $cache[$r['skey']] = $r['svalue'];
    }
    return $cache;
}

function setting(string $key, string $default = ''): string {
    return settings()[$key] ?? $default;
}

function setting_int(string $key, int $default = 0): int {
    $v = settings()[$key] ?? null;
    return $v === null ? $default : (int)$v;
}

/* ------------------------------------------------------------------- input */

/** Request body — accepts JSON (what js/api.js sends) or a normal form post. */
function input(): array {
    static $cache = null;
    if ($cache !== null) return $cache;

    $raw  = file_get_contents('php://input');
    $type = $_SERVER['CONTENT_TYPE'] ?? '';
    if ($raw !== '' && str_contains($type, 'json')) {
        $decoded = json_decode($raw, true);
        $cache = is_array($decoded) ? $decoded : [];
    } else {
        $cache = $_POST;
    }
    $cache += $_GET;
    return $cache;
}

function field(string $name, string $default = ''): string {
    $v = input()[$name] ?? $default;
    if (!is_scalar($v)) return $default;
    $v = trim((string)$v);

    /* A client posting in the wrong encoding must not reach a utf8mb4 column,
       where MySQL rejects the byte and the whole request dies with a 500 the
       user cannot act on. Repairing it here — at the one boundary every page
       and every endpoint reads input through — costs nothing and means no
       caller has to remember. */
    if ($v !== '' && !mb_check_encoding($v, 'UTF-8')) {
        $v = mb_convert_encoding($v, 'UTF-8', 'Windows-1252');
    }

    /* trim() knows only ASCII spaces. A no-break space pasted from a phone's
       contacts, or a stray byte-order mark, would otherwise sit unseen at the
       end of a value and fail its rule with nothing visible to correct. The
       browser's trim() already removes them, so the two have to agree. */
    return preg_replace('/^[\s\p{Z}\x{FEFF}]+|[\s\p{Z}\x{FEFF}]+$/u', '', $v) ?? $v;
}

function field_int(string $name, int $default = 0): int {
    $v = input()[$name] ?? null;
    return is_numeric($v) ? (int)$v : $default;
}

function require_post(): void {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        fail('This endpoint expects a POST.', 405);
    }
}

/* -------------------------------------------------------------------- auth */

/** The logged-in user's row, or null. Re-read each request so a block or a
    verification takes effect immediately, without a re-login. */
function current_user(): ?array {
    static $cache = false;
    if ($cache !== false) return $cache;

    $id = $_SESSION['uid'] ?? null;
    if (!$id) return $cache = null;

    $u = row('SELECT * FROM users WHERE id = ?', [$id]);
    if (!$u || $u['status'] === 'blocked') {
        session_destroy();
        return $cache = null;
    }
    return $cache = $u;
}

/** Guard. Pass roles to restrict: require_user('donor'), require_user('admin'). */
function require_user(string ...$roles): array {
    $u = current_user();
    if (!$u) fail('Please log in to continue.', 401);
    if ($roles && !in_array($u['role'], $roles, true)) {
        fail('Your account does not have access to this.', 403);
    }
    return $u;
}

/* ------------------------------------------------------------ blood groups
   The UI writes a real minus sign (U+2212) in its chips: "A−".
   The database stores ASCII: "A-". Convert at the boundary, both ways, and
   nothing in between has to care. */

const BG_MINUS = "\u{2212}";

function bg_norm(string $g): string {
    return str_replace([BG_MINUS, '–', '—'], '-', trim($g));
}

function bg_disp(?string $g): ?string {
    return $g === null ? null : str_replace('-', BG_MINUS, $g);
}

function bg_valid(string $g): bool {
    return in_array($g, ['A+','A-','B+','B-','AB+','AB-','O+','O-'], true);
}

/* ------------------------------------------------------------------ people */

function initials_of(string $name): string {
    $out = '';
    foreach (preg_split('/\s+/', trim($name)) ?: [] as $part) {
        if ($part !== '') $out .= mb_substr($part, 0, 1);
    }
    return mb_strtoupper(mb_substr($out, 0, 2)) ?: '?';
}

/** "4 minutes ago", "yesterday", "12 Jul 2026" — the wording the cards use. */
function time_ago(string $ts): string {
    $s = time() - strtotime($ts);
    if ($s < 0)      return 'just now';
    if ($s < 60)     return 'just now';
    if ($s < 3600)   { $m = (int)floor($s / 60);   return $m . ' minute' . ($m === 1 ? '' : 's') . ' ago'; }
    if ($s < 86400)  { $h = (int)floor($s / 3600); return $h . ' hour'   . ($h === 1 ? '' : 's') . ' ago'; }
    if ($s < 172800) return 'yesterday';
    if ($s < 604800) return (int)floor($s / 86400) . ' days ago';
    return date('j M Y', strtotime($ts));
}

/** Days until this donor may give again; 0 when they are eligible now. */
function lock_days_left(?string $lastDonation): int {
    if ($lastDonation === null) return 0;
    $interval = setting_int('donation_interval_days', 90);
    $unlockAt = strtotime($lastDonation . ' +' . $interval . ' days');
    $left = (int)ceil(($unlockAt - strtotime('today')) / 86400);
    return max(0, $left);
}

/** The public shape of a user. Never includes password_hash. */
function public_user(array $u): array {
    $photo = $u['photo'] ? 'uploads/' . rawurlencode($u['photo']) : null;
    $out = [
        'id'        => (int)$u['id'],
        'role'      => $u['role'],
        'name'      => $u['name'],
        'initials'  => $u['initials'] ?: initials_of($u['name']),
        'age'       => $u['age'] === null ? null : (int)$u['age'],
        'email'     => $u['email'],
        'phone'     => $u['phone'],
        'group'     => bg_disp($u['blood_group']),
        'photo'     => $photo,
        'status'    => $u['status'],
        'available' => (bool)$u['is_available'],
        'emailAlerts' => (bool)$u['email_alerts'],
    ];
    if ($u['role'] === 'donor') {
        $left = lock_days_left($u['last_donation_date']);
        $out['lastDonation'] = $u['last_donation_date'];
        $out['lockDaysLeft'] = $left;
        $out['eligible']     = $left === 0;
        $out['unlockOn']     = $u['last_donation_date']
            ? date('Y-m-d', strtotime($u['last_donation_date'] . ' +' . setting_int('donation_interval_days', 90) . ' days'))
            : null;
    }
    return $out;
}

/** Where this role lands after logging in — matches the ids in js/data.js PAGES. */
function home_page_for(string $role): string {
    return match ($role) {
        'donor'  => 'donor-dash',
        'admin'  => 'admin',
        default  => 'req-dash',
    };
}

/* ----------------------------------------------------------------- logging */

function log_activity(?int $actorId, string $action, string $target = '', string $detail = ''): void {
    run('INSERT INTO activity_log (actor_id, action, target, detail) VALUES (?,?,?,?)',
        [$actorId, $action, $target, $detail]);
}

/* --------------------------------------------------------------- location
   Find a district / area by name, creating it if a user typed one under
   "Other — not listed". A sign-up from a town we never seeded therefore works
   on day one, and the list grows from real users. */

function find_or_create_district(string $state, string $name): ?array {
    $state = trim($state); $name = trim($name);
    if ($state === '' || $name === '') return null;

    $d = row('SELECT * FROM districts WHERE state = ? AND name = ?', [$state, $name]);
    if ($d) return $d;

    /* a brand-new district starts at the state's centre until someone geocodes it */
    $centre = row('SELECT AVG(lat) la, AVG(lng) ln FROM districts WHERE state = ?', [$state]);
    $lat = $centre && $centre['la'] !== null ? (float)$centre['la'] : 22.258700;
    $lng = $centre && $centre['ln'] !== null ? (float)$centre['ln'] : 71.192400;

    run('INSERT INTO districts (state, name, lat, lng, seeded) VALUES (?,?,?,?,0)',
        [$state, $name, $lat, $lng]);
    return row('SELECT * FROM districts WHERE id = ?', [db()->lastInsertId()]);
}

function find_or_create_area(int $districtId, string $name): ?array {
    $name = trim($name);
    if ($name === '') return null;

    $a = row('SELECT * FROM areas WHERE district_id = ? AND name = ?', [$districtId, $name]);
    if ($a) return $a;

    $d = row('SELECT lat, lng FROM districts WHERE id = ?', [$districtId]);
    if (!$d) return null;

    run('INSERT INTO areas (district_id, name, lat, lng, seeded) VALUES (?,?,?,?,0)',
        [$districtId, $name, $d['lat'], $d['lng']]);
    return row('SELECT * FROM areas WHERE id = ?', [db()->lastInsertId()]);
}

/* ---------------------------------------------------------------- rules
   The register screen's rule book, shared by the page and the endpoint so
   a rule is written once and enforced in both. */
require_once __DIR__ . '/_rules.php';
