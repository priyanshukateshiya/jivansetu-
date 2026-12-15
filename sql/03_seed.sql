/* ============================================================================
   JivanSetu — reference data
   The two tables here are rules, not sample data. They ship with the system.
   ========================================================================== */
USE `jivansetu`;
SET NAMES utf8mb4;

/* ------------------------------------------------------------------ policy
   Every number the engine uses is a row here, so changing the policy on
   admin-profile.html is an UPDATE and not a code change. */
DELETE FROM `settings`;
INSERT INTO `settings` (`skey`,`svalue`,`label`) VALUES
  ('search_radius_km',        '25',                  'Default search radius'),
  ('radius_steps',            '25,50,100',           'Steps the Expand radius button walks'),
  ('donation_interval_days',  '90',                  'Rest period after a verified donation'),
  ('max_open_requests',       '3',                   'Open requests one requester may hold'),
  /* a city can hold hundreds of eligible donors. Alerting all of them for two
     units is spam, and spam is how a donor network dies. The engine alerts the
     nearest N and keeps the rest in reserve for Expand radius. */
  ('max_alerts_per_request',  '25',                  'Donors alerted per request, nearest first'),
  /* how long a "forgot password" link stays valid. Short enough that a link
     left in an inbox is not a standing key to the account. */
  ('password_reset_minutes',  '60',                  'Life of a password reset link'),
  ('donor_min_age',           '18',                  'Minimum donor age'),
  ('donor_max_age',           '65',                  'Maximum donor age'),
  ('mail_enabled',            '1',                   'Send through SMTP (0 = log only)'),
  ('mail_from',               'kateshiyapriyanshu8@gmail.com', 'From address on every alert'),
  ('mail_from_name',          'JivanSetu',           'From name on every alert');

/* ----------------------------------------------------- transfusion chart
   Read as: a patient of recipient_group may safely receive donor_group.
   Check 1 of the matching engine is a join on this table — that is why the
   search is never limited to an exact group match. */
DELETE FROM `blood_compatibility`;
INSERT INTO `blood_compatibility` (`recipient_group`,`donor_group`) VALUES
  ('A+','A+'),  ('A+','A-'),  ('A+','O+'),  ('A+','O-'),
  ('A-','A-'),  ('A-','O-'),
  ('B+','B+'),  ('B+','B-'),  ('B+','O+'),  ('B+','O-'),
  ('B-','B-'),  ('B-','O-'),
  ('AB+','A+'), ('AB+','A-'), ('AB+','B+'), ('AB+','B-'),
  ('AB+','AB+'),('AB+','AB-'),('AB+','O+'), ('AB+','O-'),
  ('AB-','AB-'),('AB-','A-'), ('AB-','B-'), ('AB-','O-'),
  ('O+','O+'),  ('O+','O-'),
  ('O-','O-');

/* ----------------------------------------------------------- first admin
   register.php only ever creates a donor or a requester, so without a row
   here a fresh install has no way into the admin side at all. This is the
   one account the system cannot bootstrap for itself.
   INSERT IGNORE, not a plain INSERT: re-running this file on a live database
   must not reset a password the admin has since changed.
   The password is "jivansetu" — change it on admin-profile.php after the
   first login. */
INSERT IGNORE INTO `users`
  (`role`,`name`,`initials`,`age`,`email`,`phone`,`password_hash`,
   `blood_group`,`district_id`,`area_id`,`lat`,`lng`,`last_donation_date`,
   `is_available`,`email_alerts`,`status`,`created_at`) VALUES
  ('admin','Kateshiya Priyanshu','KP',28,'kateshiyapriyanshu8@gmail.com','8401368370',
   '$2y$10$h5GpbQEciPrNx7KgtcywVurjmBjrxp5KCYC31kLHFFb45BuTNKatW',
   NULL,27,192,22.326874,70.719430,NULL,1,1,'active',NOW());
