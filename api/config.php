<?php
/* ============================================================================
   JivanSetu — connection settings

   Every value here comes from the .env file at the project root, with the
   local Laragon default as a fallback. So:

     · On this laptop with no .env, everything below runs exactly as before.
     · On the hosting account, you edit .env and never touch this file.

   That split is the point. This file is code and gets uploaded; .env holds the
   passwords and does not. See .env.example for the full list of keys, and the
   "Going live" section of README.md for what to put in each one.

   The shape of the returned array has not changed, so nothing that reads
   $CONFIG needs to know any of this happened.
   ========================================================================== */

require_once __DIR__ . '/env.php';

return [
    /* ---------------------------------------------------------------- database
       Local: 127.0.0.1 / jivansetu / root / (no password).
       Hosting: cPanel and Plesk both prefix the database and user names with
       your account name — the database you create as "jivansetu" is really
       something like "abcd1234_jivansetu", and that full name is what belongs
       in DB_NAME. Host is usually still localhost, because the database server
       sits on the same machine as the web server. */
    'db_host' => env('DB_HOST', '127.0.0.1'),
    'db_port' => (int)env('DB_PORT', 3306),
    'db_name' => env('DB_NAME', 'jivansetu'),
    'db_user' => env('DB_USER', 'root'),
    'db_pass' => env('DB_PASSWORD', ''),

    /* --------------------------------------------------------------- base URL
       The address this site answers on, with no trailing slash:

           local     http://localhost/jivansetu
           hosting   https://jivansetu.example.com

       This exists for one reason: links that leave the site. A password reset
       email is read on a phone, on another day, in a mail client that has never
       heard of this server — "reset-password.php" means nothing there, so the
       link has to be absolute and has to be right.

       Leave it blank and the address is worked out from the incoming request,
       which is correct on a normal host and is why this project ran on
       localhost before this setting existed. Set it explicitly in production:
       behind a proxy or a load balancer the request often says "http" and an
       internal hostname, and an emailed link built from that is dead on
       arrival. */
    'base_url' => env('BASE_URL', ''),

    /* Where uploaded profile photos are written, relative to the project root.
       The folder must be writable by the web server (0755 is usually enough;
       some shared hosts want 0775). */
    'upload_dir' => env('UPLOAD_DIR', 'uploads'),

    /* ------------------------------------------------------------------ SMTP
       Sending needs BOTH of these:
         · MAIL_ENABLED=true in .env                 (this machine may send)
         · the mail_enabled setting set to 1         (admin-profile.php)
       With either off, every alert is still composed and written to the
       email_log table, so the flow stays demonstrable with no mail server.
       admin-profile.php shows the live state of both, with a test button.

       ---- Gmail ------------------------------------------------------------
       MAIL_PASSWORD is NOT your Google account password — Google rejects those.
       It is a 16-character App Password:

         1. Google Account → Security → turn on 2-Step Verification
            (App Passwords do not exist until this is on)
         2. https://myaccount.google.com/apppasswords → name it "JivanSetu"
         3. Copy the 16 characters into MAIL_PASSWORD in .env, with or without
            the spaces — both work, the mailer strips them

       Gmail allows about 500 mails a day on a free account, far more than this
       project needs. Some shared hosts block outbound port 587; if mail fails
       with a connection timeout, try MAIL_PORT=465 with MAIL_SECURE=ssl, and if
       that also fails ask the host to open outbound SMTP.

       ---- Local testing with no account ------------------------------------
       Laragon ships Mailpit. Start it from the Laragon menu and set
       MAIL_HOST=localhost, MAIL_PORT=1025, blank user and password,
       MAIL_SECURE=, MAIL_ENABLED=true. Mail is really delivered and readable at
       http://localhost:8025, and none of it leaves the machine. */
    'smtp' => [
        'enabled'  => (bool)env('MAIL_ENABLED', false),
        'host'     => env('MAIL_HOST', 'smtp.gmail.com'),
        'port'     => (int)env('MAIL_PORT', 587),
        'user'     => env('MAIL_USERNAME', ''),
        'pass'     => env('MAIL_PASSWORD', ''),
        'secure'   => env('MAIL_SECURE', 'tls'),   // '', 'tls' or 'ssl'
    ],

    /* True prints the real SQL error on screen, which is what you want while
       building and is a gift to an attacker in production. APP_DEBUG=false in
       .env on the host. */
    'debug' => (bool)env('APP_DEBUG', true),
];
