<?php
/* ============================================================================
   JivanSetu — page chrome

   The prototype injected the sidebar, the top nav and the avatars from
   js/common.js, because twenty-one .html files could not otherwise share forty
   lines of markup. A PHP build has a better answer: these functions.

   The difference that matters is not the saved duplication — it is that the
   sidebar now knows who is logged in. It reads the real name, the real photo
   and the real unread count out of the database, so what it shows cannot
   disagree with the account you are actually using.
   ========================================================================== */

declare(strict_types=1);

/* ------------------------------------------------------------- brand mark */

function drop_svg(int $size, string $fill): string {
    return '<svg width="' . $size . '" height="' . $size . '" viewBox="0 0 700 700" aria-hidden="true">'
         . '<path d="M350 70 C350 70 560 320 560 445 A210 210 0 1 1 140 445 C140 320 350 70 350 70 Z" '
         . 'fill="' . e($fill) . '"/></svg>';
}

/* -------------------------------------------------------------- page open */

/** A static file's URL with its modification time attached. The server sends
    these without Cache-Control, so a browser may keep reusing an old copy for
    days on a guess; a changed file is a changed URL, and the guess is moot. */
function asset(string $path): string {
    $file = __DIR__ . '/../' . $path;
    return e($path . (is_file($file) ? '?v=' . filemtime($file) : ''));
}

function page_head(string $title, string $pageId): void {
    echo '<!DOCTYPE html>' . "\n"
       . '<html lang="en">' . "\n"
       . '<head>' . "\n"
       . '<meta charset="utf-8">' . "\n"
       . '<meta name="viewport" content="width=device-width, initial-scale=1">' . "\n"
       . '<title>' . e($title) . '</title>' . "\n"
       . '<link rel="stylesheet" href="' . asset('css/style.css') . '">' . "\n"
       . '</head>' . "\n"
       . '<body data-page="' . e($pageId) . '">' . "\n";
}

/* --------------------------------------------------------- public top nav
   Home, Find donors, Awareness, About. When somebody is already signed in the
   two buttons on the right become one that leads to their own dashboard. */

function public_nav(string $active): void {
    $links = [
        'home'  => ['index.php',        'Home'],
        'find'  => ['find-donors.php',  'Find donors'],
        'aware' => ['awareness.php',    'Awareness'],
        'about' => ['about.php',        'About'],
    ];
    echo '<nav class="pnav"><span class="n">JivanSetu</span>';
    foreach ($links as $id => [$file, $label]) {
        echo '<a href="' . $file . '"' . ($id === $active ? ' class="on"' : '') . '>' . e($label) . '</a>';
    }
    echo '<span class="sp"></span>';

    $me = current_user();
    if ($me) {
        echo '<button class="btn ghost sm" data-href="' . home_url($me['role']) . '">'
           . e(ucfirst($me['role'])) . ' dashboard</button>'
           . '<button class="btn sm" data-href="logout.php">Log out</button>';
    } else {
        echo '<button class="btn ghost sm" data-href="login.php">Log in</button>'
           . '<button class="btn sm" data-href="register.php">Register</button>';
    }
    echo '</nav>' . "\n";
}

/* ------------------------------------------------------------- sidebar
   One menu per role, and the item matching the current file is marked. */

function nav_config(string $role): array {
    return match ($role) {
        'donor' => ['label' => 'Donor', 'items' => [
            ['Dashboard',        'donor-dashboard.php'],
            ['Notifications',    'donor-notifications.php'],
            ['Donation history', 'donor-history.php'],
            ['Profile',          'donor-profile.php'],
        ]],
        'admin' => ['label' => 'Administrator', 'items' => [
            ['Dashboard',         'admin-dashboard.php'],
            ['Donors',            'admin-donors.php'],
            ['Requests',          'admin-requests.php'],
            ['Verify donations',  'admin-verify.php'],
            ['Reports',           'admin-reports.php'],
            ['Profile',           'admin-profile.php'],
        ]],
        default => ['label' => 'Requester', 'items' => [
            ['Dashboard',     'requester-dashboard.php'],
            ['Raise request', 'raise-request.php'],
            ['Track request', 'track-request.php'],
            ['Notifications', 'requester-notifications.php'],
            ['Profile',       'requester-profile.php'],
        ]],
    };
}

function sidebar(array $me, string $activeFile): void {
    $cfg = nav_config($me['role']);
    echo '<aside class="side">'
       . '<div class="brand">' . drop_svg(22, '#fff') . '<span class="n">JivanSetu</span></div>'
       . '<div class="role">' . e(mb_strtoupper($cfg['label'])) . '</div>'
       . '<div class="nav">';
    foreach ($cfg['items'] as [$label, $file]) {
        echo '<button data-href="' . $file . '" aria-current="' . ($file === $activeFile ? 'true' : 'false')
           . '"><span class="dot"></span>' . e($label) . '</button>';
    }
    echo '</div><div class="who">' . avatar($me, 'avatar', 'background:#fff')
       . '<div><div style="font-weight:600">' . e(short_name($me['name'])) . '</div>'
       . '<button style="background:none;border:0;color:#EBC7C6;padding:0;font-size:11.5px" '
       . 'data-href="logout.php">Log out</button></div></div></aside>';
}

/* ---------------------------------------------------------------- top bar
   Title, subtitle, the bell with its real unread count, and the avatar. */

function topbar(array $me, string $title, string $subtitle, string $bellTo, int $unread): void {
    echo '<header class="top"><div class="t"><h2>' . e($title) . '</h2>'
       . '<p>' . e($subtitle) . '</p></div>'
       . '<button class="bell" data-href="' . e($bellTo) . '" aria-label="Notifications">🔔'
       . ($unread > 0 ? '<span class="cnt">' . $unread . '</span>' : '')
       . '</button>' . avatar($me) . '</header>';
}

/**
 * Everything between <body> and the page's own cards: the shell, the sidebar,
 * the header and the opening <div class="wrap">. Close it with app_close().
 */
function app_open(array $me, string $activeFile, string $title, string $subtitle,
                  ?string $bellTo = null, ?int $unread = null): void {
    $bellTo ??= match ($me['role']) {
        'donor' => 'donor-notifications.php',
        'admin' => 'admin-verify.php',
        default => 'requester-notifications.php',
    };
    $unread ??= $me['role'] === 'donor'
        ? donor_alert_count((int)$me['id']) + unread_count((int)$me['id'])
        : unread_count((int)$me['id']);

    echo '<section class="screen"><div class="shell">';
    sidebar($me, $activeFile);
    echo '<div class="main">';
    topbar($me, $title, $subtitle, $bellTo, $unread);
    echo '<div class="wrap">';
}

function app_close(): void {
    echo '</div></div></div></section>';
}

/* -------------------------------------------------------------- page close
   The toast carries whatever flash the last redirect left behind, and the
   email-preview overlay is here because two screens open it. */

function page_foot(): void {
    $flash = take_flash();
    drop_old();
    unset($_SESSION['badfield'], $_SESSION['errors']);

    $msg  = implode(' · ', array_column($flash, 'message'));
    $bad  = in_array('bad', array_column($flash, 'kind'), true);

    echo '<div class="toast" id="toast"' . ($bad ? ' data-bad="1"' : '') . '>' . e($msg) . '</div>'
       . '<div class="overlay" id="mailov">'
       . '<div class="omodal" style="width:min(620px,100%);max-height:88vh;overflow:auto">'
       . '<div style="display:flex;align-items:center;gap:12px;margin-bottom:16px">'
       . '<h3 style="flex:1">Email preview</h3>'
       . '<button class="btn quiet sm" data-mailclose>Close</button></div>'
       . '<div id="mailbody"></div>'
       . '<p class="sub" style="margin-top:14px">This is the real template from api/_mailer.php, '
       . 'filled from real rows. With SMTP switched off the mail is still composed and written to '
       . 'the email_log table — the in-app alert reaches the donor either way.</p>'
       . '</div></div>'
       . '<script src="' . asset('js/app.js') . '"></script>' . "\n"
       . '</body></html>';
}
