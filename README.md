# JivanSetu — file map

Every screen is a PHP page rendered from MySQL. There is no build step and no
framework: open the folder in Laragon and it runs.

**Start here:** <http://localhost/jivansetu/>
(or <http://jivansetu.test/> — if that shows a directory listing, restart Apache
from the Laragon menu so it picks up the vhost.)

Sign in with any seeded account; the password for all of them is `jivansetu`.

| Role | Email |
|---|---|
| Requester | `priyanshu@example.com` |
| Donor | `rahul@example.com` |
| Administrator | `kateshiyapriyanshu8@gmail.com` |

---

## First run

Needs **PHP 8.1 or newer** (Laragon ships 8.3) and **MySQL 8**. No Composer, no
npm, no build step — the only PHP extensions used are PDO MySQL, mbstring and
GD, all of which Laragon enables by default.

1. Start **Apache** and **MySQL** in Laragon.
2. Import the three SQL files **in order** — schema, locations, reference data:

   ```
   mysql -u root < sql/01_schema.sql
   mysql -u root < sql/02_locations.sql
   mysql -u root < sql/03_seed.sql
   ```

   That leaves the districts/areas list, the policy settings, the transfusion
   chart and one admin account — `kateshiyapriyanshu8@gmail.com`, password
   `jivansetu`. Change that password on `admin-profile.php` the first time you
   log in. There are no donors or requesters until people register themselves
   through `register.php`.

3. If your MySQL user or password is not Laragon's default, change it in
   `api/config.php` — that is the only file with connection settings in it.

`api/config.php` also has `'debug' => true`, which prints the real SQL error on
screen when something goes wrong. That is what you want while working on it. Set
it to `false` before putting this anywhere other people can reach.

---

## Going live

Configuration lives in **`.env`** at the project root. `api/config.php` reads it
and falls back to the local Laragon defaults, so a machine with no `.env` still
runs. `.env` is git-ignored and blocked by `.htaccess` — it is the one file you
never upload. Create it fresh on the host from `.env.example`.

### 1. Upload

Everything **except** `.env`, `/vendor/` (if the host has Composer) and the
contents of `/uploads/`. Keep `uploads/` itself, empty, and make it writable
(`0755`, or `0775` on some shared hosts). If the host has no Composer, upload
`/vendor/` as it is — PHPMailer is the only thing in it.

Requires **PHP 8.1+** with PDO MySQL, mbstring, GD and OpenSSL.

### 2. Database

Create a database and user in cPanel/Plesk, then import in this order:

    sql/01_schema.sql → 02_locations.sql → 03_seed.sql

`01_schema.sql` begins with `CREATE DATABASE jivansetu`. Hosting panels prefix
your account name to the database they create for you, so it will really be
something like `abcd1234_jivansetu`. Either import through phpMyAdmin with that
database already selected and the `CREATE DATABASE`/`USE` lines removed, or
search-and-replace `` `jivansetu` `` with the real name in all three files first.

### 3. Create `.env` on the host

    DB_HOST=localhost
    DB_NAME=abcd1234_jivansetu
    DB_USER=abcd1234_jivan
    DB_PASSWORD=the database password
    BASE_URL=https://your-domain.com
    MAIL_ENABLED=true
    MAIL_HOST=smtp.gmail.com
    MAIL_PORT=587
    MAIL_SECURE=tls
    MAIL_USERNAME=you@gmail.com
    MAIL_PASSWORD=the 16-character App Password
    APP_DEBUG=false

`BASE_URL` takes **no trailing slash**, and is the whole reason a reset link
opens on someone else's phone instead of pointing at your laptop. In a
subfolder, include it: `https://your-domain.com/jivansetu`.

`APP_DEBUG=false` matters — left true, a database error prints the real SQL to
whoever triggered it.

### 4. After deploying, check

1. The home page loads and shows real donor counts (proves the database).
2. Log in as each of the three roles.
3. **Forgot password** on an account with a real mailbox — the email must arrive
   and the link inside must start with your domain, not `localhost`.
4. Open that link **on a phone**, on mobile data rather than your wifi. This is
   the test that catches a wrong `BASE_URL`.
5. Set a new password, log in with it, confirm the link cannot be reused.
6. Admin → Profile → **Send a test email to me**.
7. Visit `https://your-domain.com/.env` — it must return **403**, not text.
8. Upload a profile photo (proves `uploads/` is writable).

If mail times out, the host is probably blocking outbound port 587: try
`MAIL_PORT=465` with `MAIL_SECURE=ssl`.

## Sending real email

Two switches have to agree before anything leaves the machine:

| Switch | Where | Means |
|---|---|---|
| `smtp.enabled` | `api/config.php` | this installation *may* send |
| `mail_enabled` | `settings` table, edited on `admin-profile.php` | alerts *should* go out now |

With either off, every alert is still composed and written to `email_log` — the
flow stays demonstrable and auditable with no mail server. `admin-reports.php`
shows that log, including the reason anything was queued or failed.

**Gmail.** `pass` in `api/config.php` is *not* your Google password — Google
rejects those. Turn on 2-Step Verification, then create a 16-character App
Password at <https://myaccount.google.com/apppasswords>, paste it into `pass`,
and set `enabled` to `true`. PHPMailer is already installed in `vendor/`.

**Local testing, no account needed.** Start Mailpit from the Laragon menu and
use `host localhost`, `port 1025`, empty user and pass, `secure ''`. Mail is
really delivered and really readable at <http://localhost:8025>, and none of it
leaves the machine. This is how the send path was verified.

> `api/config.php` holds a password once you fill it in. Take it out again before
> sharing the folder or handing the project in.

## Where is the code I want?

### A screen

One file per screen, in the project root. Each one queries what it needs, prints
it, and handles its own form posts.

| Screen | File |
|---|---|
| Home | `index.php` |
| Find donors | `find-donors.php` |
| Awareness | `awareness.php` |
| About | `about.php` |
| Log in / out | `login.php`, `logout.php` |
| Forgot password | `forgot-password.php` → `reset-password.php` |
| Register | `register.php` |
| Donation certificate | `certificate.php?id=…` (printable, opens from donation history) |
| Requester dashboard | `requester-dashboard.php` |
| Raise a request | `raise-request.php` |
| Track request | `track-request.php` |
| Requester notifications | `requester-notifications.php` |
| Requester profile | `requester-profile.php` |
| Donor dashboard | `donor-dashboard.php` |
| Donor notifications | `donor-notifications.php` |
| Donation history | `donor-history.php` |
| Donor profile | `donor-profile.php` |
| Admin dashboard | `admin-dashboard.php` |
| Admin · Donors | `admin-donors.php` |
| Admin · Requests | `admin-requests.php` |
| Admin · Verify donations | `admin-verify.php` |
| Admin · Reports | `admin-reports.php` |
| Admin · Profile | `admin-profile.php` |

### Shared page code — `inc/`

| File | What it holds |
|---|---|
| `inc/app.php` | Page bootstrap. Pulls in `api/_bootstrap.php` for the connection, session and validation helpers, then adds escaping, redirects, flash messages, the CSRF token and `guard()`. |
| `inc/layout.php` | The chrome: `page_head()`, `public_nav()`, `sidebar()`, `topbar()`, `app_open()`, `app_close()`, `page_foot()`. |
| `inc/widgets.php` | Blocks used by more than one screen: the match funnel, the blood-group bars, the matched-donor rows, the pending-verification rows, the notification rows. |
| `inc/profile-actions.php` | What the three profile screens can change — details, password, photo, and (admin only) the system settings. |
| `inc/admin-actions.php` | Verifying and rejecting a donation, shared by the admin dashboard and the verify screen. |

### The engine and the JSON API — `api/`

| File | What it holds |
|---|---|
| `api/config.php` | Connection settings, upload folder, SMTP. The only place to edit them. |
| `api/_bootstrap.php` | One PDO connection, the session, settings, blood-group translation, input reading and the auth guards. Serves both the pages and the API — a validation rule is written once and enforced in both. |
| `api/_matcher.php` | **The matching engine.** Four checks over the donor table, then the alert cap. |
| `api/_mailer.php` | The two email templates, the renderer and the send/log path. |
| the rest of `api/` | JSON endpoints. The pages no longer need them, but they still work, and `api/locations.php` and `api/mail-preview.php` are called by the browser. |

### Styling and behaviour

- `css/style.css` — the only stylesheet, unchanged from the prototype.
- `js/app.js` — the whole front end of the PHP build: toast, `data-href`
  navigation, the chip/urgency rows, the state → district → area cascade, the
  email-preview modal and the funnel animation. It holds no application state;
  reload any page and everything still comes from the database.

---

## How a rule is enforced

The four rules the project is about are each in exactly one place:

| Rule | Where |
|---|---|
| Compatibility is the full transfusion chart, never an exact match | a join on `blood_compatibility` in `api/_matcher.php` |
| A donor inside the rest period is never alerted | `lock_days_left()` in `api/_bootstrap.php`, derived from `users.last_donation_date` — there is no "locked" column to go stale |
| Verifying a donation is what starts the lock | `inc/admin-actions.php`, the only code that writes `last_donation_date` |
| A donor's phone number is released only after they accept | `donor_rows()` in `inc/widgets.php` — the number is left out on the server, so it is not in the HTML at all |
| A password reset link is single use, short lived, and useless to anyone reading the database | `forgot-password.php` and `reset-password.php` — only the SHA-256 of the token is stored, so the link in the email is the only copy that exists |

Policy numbers — radius, rest period, alert cap, age limits — are rows in the
`settings` table, editable on `admin-profile.php`. Changing the policy is an
`UPDATE`, not a code change.

---

## Notes

- The static prototype is gone. The `.html` screens it was made of, and the
  four JS files that drove them (`js/data.js`, `js/state.js`, `js/common.js`,
  `js/page-*.js`), were removed once every screen had a working PHP equivalent.
  `js/app.js` is the only script the build loads.
- An old `…​.html` address still redirects to its `.php` page (`.htaccess`), so a
  bookmark or a link in an earlier report does not land on a 404.
- **Timezone.** Laragon's `php.ini` leaves `date.timezone` unset, so PHP runs in
  UTC while MySQL follows the machine clock. Both write into the same DATETIME
  columns, so left alone every "4 minutes ago" is out by the difference.
  `api/_bootstrap.php` pins both to `APP_TZ` (`Asia/Kolkata`) — change that one
  constant to move the whole system.
- **Forgot password.** With SMTP off, the reset mail is composed and written to
  `email_log` like every other alert, and the link is shown on screen so the flow
  can be demonstrated without a mail server. Turn SMTP on in `api/config.php` and
  the link is only emailed.
- Every form carries a CSRF token, and every write is a POST followed by a
  redirect — so refreshing a page never repeats an action.
- With SMTP left off in `api/config.php`, every alert is still composed and
  written to the `email_log` table. The flow is demonstrable and auditable with
  no mail server; switching SMTP on changes no calling code.
