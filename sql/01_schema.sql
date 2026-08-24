/* ============================================================================
   JivanSetu — database schema
   MySQL 8.x  ·  run this first, then 02_locations.sql, 03_seed.sql, 04_demo_data.sql

   Design notes that matter:

   · Blood groups are stored ASCII ("A-"), never with the U+2212 minus sign the
     UI shows ("A−"). The API converts both ways (bg_norm / bg_disp in
     api/_bootstrap.php), so the database stays sortable and greppable.

   · The 90-day lock is NOT a column. It is derived from users.last_donation_date
     and the settings row 'donation_interval_days'. That is what makes a donor
     reactivate automatically with no admin action and no cron job.

   · users.lat / users.lng are a denormalised copy of the chosen area's
     coordinates. Matching then reads one table instead of joining three on
     every request, and a donor who moves keeps the coordinates they had.
   ========================================================================== */

CREATE DATABASE IF NOT EXISTS `jivansetu`
  DEFAULT CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE `jivansetu`;

SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS `password_resets`;
DROP TABLE IF EXISTS `activity_log`;
DROP TABLE IF EXISTS `email_log`;
DROP TABLE IF EXISTS `notifications`;
DROP TABLE IF EXISTS `donations`;
DROP TABLE IF EXISTS `request_donors`;
DROP TABLE IF EXISTS `requests`;
DROP TABLE IF EXISTS `users`;
DROP TABLE IF EXISTS `areas`;
DROP TABLE IF EXISTS `districts`;
DROP TABLE IF EXISTS `blood_compatibility`;
DROP TABLE IF EXISTS `settings`;
SET FOREIGN_KEY_CHECKS = 1;


/* ---------------------------------------------------------------- settings
   Policy lives here, not in the code. Changing the radius or the donation
   interval on admin-profile.html is an UPDATE, not a redeploy. */
CREATE TABLE `settings` (
  `skey`   VARCHAR(60)  NOT NULL,
  `svalue` VARCHAR(255) NOT NULL,
  `label`  VARCHAR(160) NOT NULL DEFAULT '',
  PRIMARY KEY (`skey`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


/* -------------------------------------------------- blood compatibility
   The full transfusion chart. Check 1 of the matching engine is a join on
   this table, so the rule is data — a lab can correct it without touching PHP. */
CREATE TABLE `blood_compatibility` (
  `recipient_group` ENUM('A+','A-','B+','B-','AB+','AB-','O+','O-') NOT NULL,
  `donor_group`     ENUM('A+','A-','B+','B-','AB+','AB-','O+','O-') NOT NULL,
  PRIMARY KEY (`recipient_group`,`donor_group`),
  KEY `ix_compat_donor` (`donor_group`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


/* ------------------------------------------------------------- locations
   state → district → area, the same three levels the register form walks.
   A district or area a user types under "Other — not listed" is INSERTed here
   by api/register.php, so the list grows from real sign-ups. */
CREATE TABLE `districts` (
  `id`    INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `state` VARCHAR(80)  NOT NULL,
  `name`  VARCHAR(80)  NOT NULL,
  `lat`   DECIMAL(9,6) NOT NULL,
  `lng`   DECIMAL(9,6) NOT NULL,
  `seeded` TINYINT(1)  NOT NULL DEFAULT 1 COMMENT '0 = created from a user sign-up',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_district` (`state`,`name`),
  KEY `ix_district_state` (`state`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `areas` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `district_id` INT UNSIGNED NOT NULL,
  `name`        VARCHAR(120) NOT NULL,
  `lat`         DECIMAL(9,6) NOT NULL,
  `lng`         DECIMAL(9,6) NOT NULL,
  `seeded`      TINYINT(1)   NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_area` (`district_id`,`name`),
  CONSTRAINT `fk_area_district` FOREIGN KEY (`district_id`)
    REFERENCES `districts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


/* ------------------------------------------------------------------ users
   One table for all three roles. blood_group / last_donation_date are NULL for
   a requester or an admin — only a donor row uses them. */
CREATE TABLE `users` (
  `id`                 INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `role`               ENUM('donor','requester','admin') NOT NULL,
  `name`               VARCHAR(120) NOT NULL,
  `initials`           VARCHAR(4)   NOT NULL DEFAULT '',
  `age`                TINYINT UNSIGNED NULL,
  `email`              VARCHAR(190) NOT NULL,
  `phone`              VARCHAR(15)  NOT NULL DEFAULT '',
  `password_hash`      VARCHAR(255) NOT NULL,
  `blood_group`        ENUM('A+','A-','B+','B-','AB+','AB-','O+','O-') NULL,
  `district_id`        INT UNSIGNED NULL,
  `area_id`            INT UNSIGNED NULL,
  `lat`                DECIMAL(9,6) NULL,
  `lng`                DECIMAL(9,6) NULL,
  `last_donation_date` DATE NULL COMMENT 'NULL = never donated; drives the 90-day lock',
  `is_available`       TINYINT(1) NOT NULL DEFAULT 1 COMMENT 'the donor own pause switch',
  `email_alerts`       TINYINT(1) NOT NULL DEFAULT 1,
  `photo`              VARCHAR(255) NULL COMMENT 'file under /uploads',
  `status`             ENUM('active','unverified','blocked') NOT NULL DEFAULT 'active',
  `created_at`         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_user_email` (`email`),
  /* the matching engine's main index: role + status + group, then coordinates */
  KEY `ix_match` (`role`,`status`,`blood_group`,`is_available`),
  KEY `ix_user_geo` (`lat`,`lng`),
  KEY `ix_user_district` (`district_id`),
  CONSTRAINT `fk_user_district` FOREIGN KEY (`district_id`) REFERENCES `districts`(`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_user_area`     FOREIGN KEY (`area_id`)     REFERENCES `areas`(`id`)     ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


/* --------------------------------------------------------------- requests
   f_* are the five funnel figures frozen at the moment the request ran, so
   requester-dashboard can redraw the exact funnel days later. */
CREATE TABLE `requests` (
  `id`                INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `requester_id`      INT UNSIGNED NOT NULL,
  `patient_name`      VARCHAR(120) NOT NULL,
  `patient_age`       TINYINT UNSIGNED NULL,
  `blood_group`       ENUM('A+','A-','B+','B-','AB+','AB-','O+','O-') NOT NULL,
  `units`             TINYINT UNSIGNED NOT NULL DEFAULT 1,
  `attendant_contact` VARCHAR(15) NOT NULL DEFAULT '',
  `hospital`          VARCHAR(160) NOT NULL,
  `district_id`       INT UNSIGNED NULL,
  `area_id`           INT UNSIGNED NULL,
  `lat`               DECIMAL(9,6) NOT NULL,
  `lng`               DECIMAL(9,6) NOT NULL,
  `urgency`           ENUM('critical','urgent','normal') NOT NULL DEFAULT 'urgent',
  `needed_by`         DATETIME NULL,
  `radius_km`         SMALLINT UNSIGNED NOT NULL DEFAULT 25,
  `status`            ENUM('open','fulfilled','closed','expired') NOT NULL DEFAULT 'open',

  `f_total`      INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'funnel · all registered donors',
  `f_compatible` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'funnel · check 1 group',
  `f_near`       INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'funnel · check 2 radius',
  `f_eligible`   INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'funnel · check 3 90 days',
  `f_available`  INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'funnel · check 4 available',
  `f_alerted`    INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'actually alerted = min(f_available, max_alerts_per_request)',

  `created_at`   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `closed_at`    DATETIME NULL,
  PRIMARY KEY (`id`),
  KEY `ix_req_requester` (`requester_id`,`status`),
  KEY `ix_req_status` (`status`,`created_at`),
  CONSTRAINT `fk_req_user`     FOREIGN KEY (`requester_id`) REFERENCES `users`(`id`)     ON DELETE CASCADE,
  CONSTRAINT `fk_req_district` FOREIGN KEY (`district_id`)  REFERENCES `districts`(`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_req_area`     FOREIGN KEY (`area_id`)      REFERENCES `areas`(`id`)     ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


/* -------------------------------------------------------- request_donors
   One row per donor the engine alerted. This is the audit trail admin-reports
   reads, and the rule "a number is shared only after accept" is enforced in
   api/request-donors.php by looking at status here — never in the browser. */
CREATE TABLE `request_donors` (
  `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `request_id`     INT UNSIGNED NOT NULL,
  `donor_id`       INT UNSIGNED NOT NULL,
  `distance_km`    DECIMAL(6,2) NOT NULL,
  `status`         ENUM('sent','viewed','accepted','declined') NOT NULL DEFAULT 'sent',
  `decline_reason` VARCHAR(160) NULL,
  `sent_at`        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `viewed_at`      DATETIME NULL,
  `responded_at`   DATETIME NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_request_donor` (`request_id`,`donor_id`),
  KEY `ix_rd_donor` (`donor_id`,`status`),
  CONSTRAINT `fk_rd_request` FOREIGN KEY (`request_id`) REFERENCES `requests`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_rd_donor`   FOREIGN KEY (`donor_id`)   REFERENCES `users`(`id`)    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


/* -------------------------------------------------------------- donations
   A donation is claimed first and verified later. Verifying is the only thing
   that writes users.last_donation_date — which is what starts the 90-day lock. */
CREATE TABLE `donations` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `donor_id`     INT UNSIGNED NOT NULL,
  `request_id`   INT UNSIGNED NULL,
  `patient_name` VARCHAR(120) NOT NULL DEFAULT 'Camp donation',
  `hospital`     VARCHAR(160) NOT NULL,
  `blood_group`  ENUM('A+','A-','B+','B-','AB+','AB-','O+','O-') NOT NULL,
  `units`        TINYINT UNSIGNED NOT NULL DEFAULT 1,
  `donated_on`   DATE NOT NULL,
  `status`       ENUM('pending','verified','rejected') NOT NULL DEFAULT 'pending',
  `verified_by`  INT UNSIGNED NULL,
  `verified_at`  DATETIME NULL,
  `note`         VARCHAR(255) NULL,
  `created_at`   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `ix_don_donor` (`donor_id`,`status`),
  KEY `ix_don_status` (`status`,`donated_on`),
  CONSTRAINT `fk_don_donor`   FOREIGN KEY (`donor_id`)    REFERENCES `users`(`id`)    ON DELETE CASCADE,
  CONSTRAINT `fk_don_request` FOREIGN KEY (`request_id`)  REFERENCES `requests`(`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_don_admin`   FOREIGN KEY (`verified_by`) REFERENCES `users`(`id`)    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


/* ---------------------------------------------------------- notifications
   The in-app inbox for both roles. It is written even when email is switched
   off — that is the "in-app alerts always reach you" promise on the donor
   dashboard. */
CREATE TABLE `notifications` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`    INT UNSIGNED NOT NULL,
  `request_id` INT UNSIGNED NULL,
  `kind`       ENUM('request_alert','donor_accepted','donor_declined','donors_alerted',
                    'donation_verified','eligible_again','request_closed','system') NOT NULL,
  `tag`        ENUM('Critical','Urgent','Normal','Info') NOT NULL DEFAULT 'Info',
  `title`      VARCHAR(200) NOT NULL,
  `message`    VARCHAR(255) NOT NULL DEFAULT '',
  `who_line`   VARCHAR(200) NOT NULL DEFAULT '',
  `is_read`    TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `ix_notif_user` (`user_id`,`is_read`,`created_at`),
  CONSTRAINT `fk_notif_user`    FOREIGN KEY (`user_id`)    REFERENCES `users`(`id`)    ON DELETE CASCADE,
  CONSTRAINT `fk_notif_request` FOREIGN KEY (`request_id`) REFERENCES `requests`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


/* ------------------------------------------------------------- email_log
   Every mail the system decided to send. With no SMTP configured the row is
   written with status 'queued' and nothing leaves the machine, so the flow is
   still demonstrable and auditable offline. See api/_mailer.php. */
CREATE TABLE `email_log` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`    INT UNSIGNED NULL,
  `to_email`   VARCHAR(190) NOT NULL,
  `subject`    VARCHAR(255) NOT NULL,
  `body`       MEDIUMTEXT NOT NULL,
  `status`     ENUM('queued','sent','failed','skipped') NOT NULL DEFAULT 'queued',
  `error`      VARCHAR(255) NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `ix_mail_user` (`user_id`,`created_at`),
  CONSTRAINT `fk_mail_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


/* ----------------------------------------------------------- activity_log
   Who did what, for the admin trail — verifications, blocks, closures. */
CREATE TABLE `activity_log` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `actor_id`   INT UNSIGNED NULL,
  `action`     VARCHAR(60) NOT NULL,
  `target`     VARCHAR(120) NOT NULL DEFAULT '',
  `detail`     VARCHAR(255) NOT NULL DEFAULT '',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `ix_act_created` (`created_at`),
  CONSTRAINT `fk_act_actor` FOREIGN KEY (`actor_id`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


/* ------------------------------------------------------- password_resets
   One row per "I forgot my password" request.

   What is stored is the SHA-256 of the token, never the token itself. The link
   in the email is the only copy that exists. So this table being read — by a
   stolen backup, a curious classmate with phpMyAdmin, or anyone else — does not
   let its reader reset a single account, which is the whole point of hashing it
   the same way a password is hashed.

   A row is single use (used_at) and short lived (expires_at, from the
   password_reset_minutes setting). Requesting a new link invalidates the
   outstanding ones, so an old email in an inbox stops working. */
CREATE TABLE `password_resets` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`      INT UNSIGNED NOT NULL,
  `token_hash`   CHAR(64) NOT NULL COMMENT 'sha256 of the token that was emailed',
  `expires_at`   DATETIME NOT NULL,
  `used_at`      DATETIME NULL COMMENT 'set the moment the password is changed; a link works once',
  `requested_ip` VARCHAR(45) NOT NULL DEFAULT '',
  `created_at`   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_reset_token` (`token_hash`),
  KEY `ix_reset_user` (`user_id`,`used_at`),
  CONSTRAINT `fk_reset_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
