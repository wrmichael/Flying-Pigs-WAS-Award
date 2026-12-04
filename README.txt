FLYING PIGS WORKED ALL STATES (WAS) AWARD - PHP + SQLite
Version 2
Club station W8PIG - Flying Pigs International QRP Club
========================================================

WHAT IT IS
----------
A member logbook and award system, in the style of the club's
"Worked All Pigs" autolog (fpqrp.org/wap/fpautolog.php), but
for the Worked All States award.

Members request a password (callsign + FP number + email,
checked against the real club roster) and the system emails
them a random password. Only a password hash is stored - the
password itself is never shown on screen and never kept in
the database. They log QSOs (call, date, UTC, RSTs, KHz,
mode, name, SPC, FP#, comment) by hand or by importing an
ADIF file, and tick a Conf box once a QSO is confirmed. The
logbook is the first thing on the page; the progress summary
and US map live in a "Map & Summary" tab below it, and ADIF
import/export in an "ADIF Import / Export" tab next to it.
A summary and a US map show the 50 states worked, confirmed
and still needed. When all 50 are worked, the member applies;
the admins are notified by email, review the 50-state
snapshot on the admin page, and approve (issuing certificate
WAS-001, WAS-002, ...) or reject with a reason. Approved
members collect a printable certificate from the site, and
can download a standalone copy.

LAYOUT AND THEMES
-----------------
- The member logbook page is laid out log-first: the banner,
  then the Add QSO form and the log table (with Edit, Delete
  and Conf on each row). Below the log are two tabs:
  "Map & Summary" (progress summary, US map, state grid and
  the Apply button) and "ADIF Import / Export" (import and
  export). The Map & Summary tab is open by default.
  After an ADIF import the import summary is shown in a box
  above the logbook, so it is visible without opening a tab.
- Three display themes, picked in the ADIF Import / Export
  tab: Light (the default club look), Dark, and Vice Sty
  (the neon Vice City look from the club's CW trainer game).
  The choice is saved in the browser and applies to the
  logbook, the login page and the admin page. The map state
  colours change with the theme so the map stays readable.

LOGO
----
- The banner shows the club's winged flying-pig artwork -
  the same picture used in the Flying Pigs CW Trainer game
  (assets/flying-pig-farm.svg). It is a flying pig, not just
  a pig: all pigs need wings. Artwork by Tess - K3TEA,
  FP-5173, credited under the banner.

COUNTING RULES (club rules, as built in)
----------------------------------------
- Modes: CW, SSB, AM, Digital. Both sides must be QRP and
  have an FP number for a QSO to count.
- A state counts when there is a logged QSO with that SPC
  and an FP number present.
- A station with no FP number is a Javelina (the club's
  word for a station that is not a Flying Pig). A Javelina
  QSO is logged, but it does not count toward the award, so
  a state with only a Javelina QSO still shows as missing.
  The log table marks Javelina QSOs, and the progress grid
  and map show a Javelina-only state in its own colour so
  it is plain why that state is still needed.
- The District of Columbia counts as Maryland.
- The Conf checkbox is recorded and shown (to the member and
  the admin) but does NOT change the count - the admin is the
  final check.
- SPC must be a 2-letter US state code (or DC).

ACCOUNTS AND PASSWORDS (v2, self-contained)
-------------------------------------------
- This system has its own accounts. They are NOT the club
  website's accounts: a member's password here works only
  for this award, and the club site's password does not work
  here. (That is deliberate, for now at least.)
- To get a password: on the logbook page, enter callsign,
  FP number and email address. The callsign + FP number
  must match the club roster (a Silent Key callsign is
  refused). The system generates a random 12-character
  password, stores only its password_hash() in the users
  table, and emails the plain password to the address given.
  The password is never displayed on screen.
- Login is callsign + password. "Forgot your password" asks
  for the same callsign, FP number and email; if they match
  the account, a fresh random password is emailed and the
  old one stops working. If they do not match, the same
  message is shown either way, so nobody can probe for
  accounts.
- The email address is supplied by the member - the roster
  has no emails, so it cannot be checked against the club's
  member database. The FP number is the membership check.
  A member who mistypes their email will not receive the
  password and can simply request access again.
- Admins log in the same way (callsign + password). After
  login, admin.php admits a user only if their (callsign,
  FP number) pair is on the admin list in config.php.
- Mail is sent with PHP mail(). If your host does not send
  mail, set FPWAS_MAIL_LOG in config.php to a file path
  (e.g. data/mail.log) and the emails are written there
  instead of being sent - useful for testing, and for hosts
  where mail() is broken. The "From" address is
  FPWAS_MAIL_FROM in config.php; many hosts require it to
  be an address on your own domain.

SUMMARY AND MAP
---------------
- The logbook page shows a summary: states worked, of those
  confirmed, and still needed (listed by code), plus the
  earliest QSO behind each worked state.
- Below it is a US map (real state outlines, Albers
  projection - Wikimedia Commons "Blank US Map (states
  only)", public domain CC0). Each state is coloured:
  green = worked and confirmed, gold = worked but not
  confirmed, tan = Javelina only (a Javelina QSO is logged
  there, but it does not count), pale = not worked yet.
  Hover a state for its name and the QSO behind it. The
  District of Columbia is shown as a small circle near
  Maryland, coloured the same as Maryland, because DC
  counts as Maryland.

ADMIN NOTIFICATION
------------------
- When a member applies, each address in FPWAS_ADMIN_EMAILS
  (config.php) is emailed: who applied (callsign, name,
  FP#), the date, and a link to admin.php. The application
  is still created even if the email fails - the pending
  listing on admin.php is the record of truth.
- Default notification address is Wayne (AC9HP),
  ac9hp@protonmail.com. Add the other leaders' addresses
  to FPWAS_ADMIN_EMAILS in config.php.

ADIF IMPORT
-----------
- On the logbook page, "Import ADIF" takes a .adi file from
  the member's own logger (up to 2 MB, 5000 QSOs per import).
- Fields mapped: CALL, QSO_DATE, TIME_ON, RST_SENT,
  RST_RCVD, FREQ (MHz, becomes KHz), MODE, NAME, STATE,
  COMMENT. QSL_RCVD=Y marks the QSO confirmed.
- Mode mapping: CW, SSB (and USB/LSB/Phone), AM stay as
  they are; FT8, FT4, PSK, RTTY, JT65 and other digital
  modes become Digital; anything else also becomes Digital
  and is noted in the comment, so nothing is silently lost.
- FP# is not a standard ADIF field. It is looked for in the
  COMMENT as "FP#1234" or "FP 1234" (or an APP_FP_NUMBER
  field when present). Otherwise the record is imported as
  a Javelina (no FP number - logged, does not count), and
  the import summary lists it with an Edit link so the
  member can add the FP# after.
- A missing RST defaults to 599 and is noted in the comment.
- Each record is validated exactly like a manual entry: a
  bad callsign, date, UTC, RST, frequency, mode or SPC is
  skipped and listed with the reason. A record that is
  already in the member's log (same call, date and UTC) is
  skipped as a duplicate. Import only ever touches the
  logged-in member's own log.
- After import the page shows: imported N, duplicates
  skipped M, invalid K with reasons, and L records imported
  as Javelina, each with an Edit link.

ADIF EXPORT
-----------
- On the logbook page, "Export ADIF" downloads the
  logged-in member's whole log as a .adi file (no filter
  in this version), named flying-pigs-was-<callsign>-
  <yyyymmdd>.adi.
- Fields written: CALL, QSO_DATE (YYYYMMDD), TIME_ON
  (HHMM), RST_SENT, RST_RCVD, FREQ (MHz, from the stored
  KHz), MODE (the stored mode: CW, SSB, AM or Digital),
  NAME, STATE (the SPC), COMMENT, QSL_RCVD (Y if the Conf
  box is ticked, N if not). A standard ADIF header
  (ADIF_VER 3.1.0, PROGRAMID "Flying Pigs WAS") is
  included.
- The FP number is written into COMMENT as "FP#1234",
  appended to any comment text already on the QSO, so the
  file round-trips: importing it again finds the FP# in
  COMMENT. A Javelina QSO (no FP number) has no FP# in its
  COMMENT. Export only ever touches the logged-in member's
  own log.

WHAT YOU NEED
-------------
- Apache hosting with PHP 7.4+ (fpqrp.org runs PHP 7.4.33)
- The PDO SQLite extension (pdo_sqlite) - standard on PHP
  hosting; check with a phpinfo() page if unsure
- PHP mail() working (or set FPWAS_MAIL_LOG, see above)
- A directory the web server can write to, for the database

FILES
-----
  index.php      member login + logbook + progress/map + apply + ADIF import/export
  admin.php      admin login + pending applications + holders
  certificate.php printable certificate (holder/admin only)
  config.php     settings: DB path, admin list, cert prefix, mail, admin emails
  db.php         PDO/SQLite setup (WAL mode), schema, rules, admin notification
  auth.php       account auth: request/forgot password, login
  mail.php       mail helper (mail() or mail log) + random passwords
  adif.php       ADIF parser and field mapping
  usmap.php      US state outlines (public domain) + map renderer
  install.php    one-time installer - DELETE after running
  members.csv    the club roster used to seed logins
  assets/        was.css, was.js, flying-pig-farm.svg (banner logo)
  data/          fallback protected folder (see below)

INSTALL
-------
1. Upload the whole flying-pigs-was folder to the site,
   e.g. as public_html/was/ so it appears at
   fpqrp.org/was/.

2. Decide where the database file lives. BEST: outside the
   public web folder entirely, so it can never be downloaded.
   Edit FPWAS_DB_PATH in config.php. The default puts it one
   level above the award folder:
       public_html/fpwas-data/was.sqlite
   That folder is still inside public_html; better is a path
   above public_html, e.g. /home/<user>/fpwas-data/was.sqlite.
   The folder is created automatically; it (and the database
   file) must be writable by the web server user - 0770 on the
   folder, 0660 on the file is a good setting.
   If the database absolutely must live inside the award
   folder, point FPWAS_DB_PATH at data/was.sqlite - the
   data/.htaccess file denies web access to it under Apache,
   but outside-the-webroot is the safer choice.

3. Check the admin list in config.php. Default admins are
   the three club leaders plus Wayne:
       N8IE FP-6, KB9BVN FP-57, W0EB FP-616, AC9HP FP-4286
   Admins log in at admin.php with their callsign and
   password - the pair must be on this list AND have an
   account (request a password first, like any member).

4. Check the mail settings in config.php: FPWAS_MAIL_FROM
   (use an address your host accepts) and
   FPWAS_ADMIN_EMAILS (add the other leaders' addresses).
   If mail() does not work on the host, set FPWAS_MAIL_LOG
   to a file path while testing.

5. Visit https://fpqrp.org/was/install.php once. It creates
   the database and seeds the members table from members.csv
   (4,481 roster rows). No QSOs are seeded - every log
   starts empty, and no accounts exist yet.

6. DELETE install.php (or rename it to install.php.done).
   Anyone who can reach it can re-seed the roster.

7. Visit https://fpqrp.org/was/ and request a password
   with your callsign, FP number and email. Oink.

UPGRADING FROM V1
-----------------
- Replace the v1 files with the v2 files (keep your
  was.sqlite database - do not delete it). The users table
  is created automatically the first time any page loads;
  QSOs and applications are left alone.
- V1 logins (callsign + FP number, no password) no longer
  work. Every member, including admins, must request a
  password once, as in step 7 above.

HOW IT WORKS / NOTES
--------------------
- Login: callsigns are matched case-insensitively; a trailing
  /SK in the roster is stripped for matching. Silent Key
  callsigns cannot get an account. Login matches callsign
  AND FP number together at request time, so the roster
  quirks are handled: FP-2421 and FP-3908 each belong to two
  members, and K1TXU is both a Silent Key (FP-1603) and a
  living member (FP-4242) - each gets in with their own pair,
  and the SK holder of a reissued call is still refused.
  At login time only the callsign and password are asked;
  if a callsign holds two accounts (reissued call), each
  password opens its own account.
- A member can only see and change their own QSOs. The
  Conf box is per QSO; ticking it is a promise that the QSO
  is confirmed, and the admin sees the Conf status for every
  state in the application.
- Applying stores a snapshot of the 50 states (state ->
  callsign/date/mode/conf) so the admin reviews exactly what
  was submitted, even if the member's log changes later.
  The admins are emailed at the same time.
- Approving assigns the next sequential certificate number
  (WAS-001, WAS-002, ...) and records the approving admin
  and date. Rejecting needs a reason, which the applicant
  sees on their log page; they can fix the log and re-apply.
- Certificates: only the award holder (logged in as that
  callsign) and admins can open one. Anyone else gets a
  plain "not found". The certificate page has a Print button
  (print CSS included) and a Download button that saves a
  standalone HTML copy of the certificate.
- Database: SQLite in WAL mode with a 5-second busy timeout,
  so members logging at once do not lock each other out.
  Back it up by copying was.sqlite (plus was.sqlite-wal if
  present). The members table can be re-seeded from
  members.csv by running install.php again - but that wipes
  nothing else; QSOs, applications and accounts are left
  alone.
