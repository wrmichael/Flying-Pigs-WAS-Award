<?php
// ============================================================
// Flying Pigs Worked All States (WAS) Award - configuration
// Edit the values in this file to suit your hosting.
// Version 4.9.0: non-member (Javelina) accounts can use
// the system but cannot earn awards until they join; on
// login a roster match converts the account to a member
// account (QSOs kept, one-time congratulations banner).
// Version 4.8.1: FP numbers display and store negative
// (FP#-4286); positive input is converted. (v4.8.0: the
// WAS and DX logs are one shared log.)
// One `qsos` table carries both `spc` and `country`; the
// WAS logbook shows the rows with a state, the DX logbook
// the rows with a country, and a row with both counts for
// both awards. One ADIF import fills both logs, so a file
// is never imported twice. Existing DX QSOs are merged
// into the shared log on first load (duplicates removed,
// application snapshots remapped). Counting, the cutoff
// and the yearly awards are unchanged.
// Version 4.7.4: the logbook Comment column collapses to a
// "View" button that reveals the comment on click/tap, and
// the WAS and DX logbooks paginate (10/25/50/100/All rows per
// page, default 25). Counting and routing are unchanged.
// Version 4.7.3: the top-level yearly tab is renamed
// "Yearly WAS Awards" (was "Yearly Awards"), and the year
// tabs wrap onto a second row when there are more years than
// fit on one row. Counting and routing are unchanged.
// Version 4.7.2: the yearly awards (Yearly WAS, Yearly DX,
// Yearly CONUS, yearly Golden Pig and yearly Sky Dancers)
// now live on their own top-level "Yearly Awards" tab, with
// year tabs at the top (one per year with QSOs, plus the
// current year) and their own US / world maps for the
// selected year. Counting is unchanged (yearly awards still
// count QSOs within the calendar year, no cutoff); only
// where the yearly results are shown has moved. The yearly
// sections are gone from the WAS / DX Map & Summary views.
// Version 4.7.1: the yearly view defaults to the most
// recent year the member has QSOs in when the current
// year has none (an explicitly picked year always wins),
// and the yearly (and standard) views now say plainly
// when a selected year has no QSOs, or when QSOs in that
// year have no usable state/country and cannot count;
// plus the Uncle Sam pig is now a square ~2" x 2" badge
// (192 x 192 px) wherever it marks the CONUS achievement.
// Version 4.7.0: only QSOs dated 2026-12-08 (the award's
// launch) or later count toward the standard WAS/DX awards
// (and the Golden Pig / Sky Dancers, which derive from the
// same counting QSOs) - older QSOs stay in the logbook but
// do not count (FPWAS_COUNT_FROM below); plus yearly awards
// WAS-{year} and DX-{year}, worked with QSOs dated within
// one calendar year and with no cutoff applied, with yearly
// Golden Pig (WAS-GP-{year}-NNN) and yearly Sky Dancers
// (DX-SD-{year}-NNN); plus one-click Download PDF / PNG
// buttons on every certificate page (html2canvas + jsPDF
// from jsDelivr, lazy-loaded, with a Print fallback); plus
// a Worked All CONUS mini award (the 48 contiguous states,
// auto-issued at 48/48 - standard with the cutoff, yearly
// with no cutoff), whose certificate shows a winged pig
// dressed as Uncle Sam.
// Version 4.6.1: digital-mode RST fix (FT8/FT4/PSK/... report
// signal strength in dB, e.g. -07, not as an RST - those are
// now accepted and stored as 599, so digital QSOs count),
// plus the ADIF upload form moved above the import results
// and the "not toward the Golden Pig / Sky Dancers" notes
// removed from the logbook, map and help text.
// Version 4.6: QRZ lookup for a missing STATE (WAS) or
// COUNTRY (DX) - cache first, then the QRZ XML API, only
// when the state/country was not given. Credentials live
// in server-only config.local.php (see below).
// Version 4.5: Band is the required field on a QSO and the
// exact frequency is optional (Wayne: "freq is not
// important. band is."). ADIF import reads the BAND field
// and works the band out from FREQ when BAND is missing.
// FP# is optional for counting and for accounts (Javelina
// awards accounts), and two special all-FP awards are
// issued alongside the standard ones - Golden Pig (WAS)
// and Sky Dancers (DX). See README.txt.
// ============================================================

// --- Database location --------------------------------------
// Path to the SQLite database file. STRONGLY RECOMMENDED: keep
// this OUTSIDE the public web folder so nobody can download it.
// Default below puts it one level ABOVE this award folder:
//   if the award lives in  public_html/was/
//   the database lands in public_html/fpwas-data/was.sqlite
// Better still, point it above public_html entirely, e.g.:
//   define('FPWAS_DB_PATH', '/home/youruser/fpwas-data/was.sqlite');
define('FPWAS_DB_PATH', dirname(__DIR__) . '/fpwas-data/was.sqlite');

// CSV roster used by install.php to seed the members table.
// Columns: fpn,callsign,firstname,state,is_sk,is_admin
// This file is NOT in the GitHub repository (member privacy).
// The installer provides their own roster file, or sets the
// main-database path below. See README.txt.
define('FPWAS_MEMBERS_CSV', __DIR__ . '/members.csv');

// --- Roster source: main database (v3) ----------------------
// Path to the club's MAIN member database (fpqrp.sqlite3,
// the live roster in the /members folder on the server).
// When this is set and the file is readable, the roster is
// read from that file READ-ONLY - the system only ever
// selects fpn, callsign, firstname, state, super from it,
// never passwd, email, phone or address, and never writes
// to it. When it is empty or the file is not readable, the
// local members table (seeded from members.csv by
// install.php) is used instead.
// The path is server-side only and is NEVER in the repo:
// install.php prompts for it and writes it to
// config.local.php (a file install.php creates on the
// server; it is not shipped). Default: '' (local table).
// A server-side config.local.php may set this first.
if (file_exists(__DIR__ . '/config.local.php')) {
    require __DIR__ . '/config.local.php';
}
if (!defined('FPWAS_ROSTER_DB_PATH')) {
    define('FPWAS_ROSTER_DB_PATH', '');
}

// --- Award administrators (v4) -----------------------------
// Admins log in with their callsign and FP number, exactly
// like members. Admin access comes from EITHER of two
// sources (see fpwas_is_admin() in auth.php):
//   1. the roster's super flag: a member with super=1 in
//      the club's main database (or the local members table
//      when no main-DB path is set) is an admin; or
//   2. this list below (callsign + FP number).
// This list matters because AC9HP (Wayne, the award's
// creator) is not flagged super in the roster, so he keeps
// admin access through this list. KF8FCC is flagged super=1
// in the roster, so he is an admin through the roster even
// though he is not on this list (Wayne confirmed 2026-12-04
// to leave him in). Edit the pairs here to add or remove
// config-list admins. Each entry is array('CALL', fp_number).
// The full admin list as of 2026-12-04: N8IE FP#-6, KB9BVN
// FP#-57, W0EB FP#-616, KF8FCC FP#-5200 (roster super),
// AC9HP FP#-4286 (this list). FP numbers are negative.
define('FPWAS_ADMINS', serialize(array(
    array('N8IE', -6),      // Dan, Trustee
    array('KB9BVN', -57),   // Brian, Contest Admin
    array('W0EB', -616),    // Jim, Editor
    array('AC9HP', -4286),  // Wayne, award creator
)));

// Prefix for certificate numbers: WAS-001, WAS-002, ...
define('FPWAS_CERT_PREFIX', 'WAS-');

// Prefixes for the special all-FP award certificates (v4.4):
// Golden Pig (all 50 states with FP members) is WAS-GP-001,
// WAS-GP-002, ...; Sky Dancers (a DX level with all FP
// members) is DX-SD-001, DX-SD-002, ... . Separate series
// so they never collide with WAS-001 / DX-001.
define('FPWAS_GP_CERT_PREFIX', 'WAS-GP-');
define('FPWAS_SD_CERT_PREFIX', 'DX-SD-');

// Prefix for the Worked All CONUS mini award (v4.7.0):
// the 48 contiguous states, auto-issued at 48/48.
// WAS-CONUS-001, WAS-CONUS-002, ... (standard, cutoff);
// WAS-CONUS-2026-001, ... (yearly, no cutoff).
define('FPWAS_CONUS_CERT_PREFIX', 'WAS-CONUS-');

// --- Counting cutoff (v4.7.0) --------------------------------
// The award program launched on 2026-12-08. Only QSOs dated
// that day or later count toward the standard WAS and DX
// awards (and the Golden Pig / Sky Dancers, which derive
// from the same counting QSOs). A QSO dated before this
// date stays in the logbook but does not count: it does not
// light up a state/country on the map, does not count
// toward 50/50 or a DX level, and cannot be in an
// application snapshot. A QSO with no usable date does not
// count either. The yearly WAS award (WAS-{year}) does NOT
// use this cutoff: it counts QSOs dated within its calendar
// year, whatever their date. Change this one constant to
// move the launch date; every counting function reads it.
define('FPWAS_COUNT_FROM', '2026-12-08');

// --- DX Award (v3) ------------------------------------------
// APPROVED by the club leaders (N8IE, KB9BVN, W0EB) on
// 2026-12-04. DX means a station OUTSIDE the US and Canada
// (the club's PigWalk rule: "Canada:US Contacts not
// considered DX"). Since v4.4 a DX QSO counts whether or
// not the other station has an FP number (both sides QRP
// still, same as WAS); a Javelina (no FP#) is logged and
// counts, but does not count toward the all-FP special
// award (Sky Dancers). The award counts DISTINCT countries
// worked (case-insensitive). Levels are applied for in turn: the
// member applies for the next level once they have worked
// that many countries, and each level earns its own
// certificate (DX-001, DX-002, ...). Change the numbers or
// names here to change the award.
define('FPWAS_DX_CERT_PREFIX', 'DX-');
define('FPWAS_DX_LEVELS', serialize(array(
    array(10, 'Piglet'),     // 10 countries
    array(25, 'Hog'),        // 25 countries
    array(50, 'Boar'),       // 50 countries
    array(100, 'Flying Pig'),// 100 countries
)));

// --- QRZ lookup (v4.6) --------------------------------------
// When a QSO has no STATE (WAS) or no COUNTRY (DX), the
// system can look the worked callsign up on QRZ and fill it
// in - but ONLY when the state/country was not given: a
// STATE the log or the member typed in is always taken as
// accurate and is never looked up. Lookups check an
// internal qrz_cache table first (callsign, state, name,
// country, fetched_at); a cached entry younger than
// FPWAS_QRZ_CACHE_DAYS (default 180, about six months) is
// used without calling QRZ at all, and a fresh QRZ result
// is saved in the cache. The QRZ XML API has no static API
// key: it logs in with a QRZ username and password and
// returns a session key, so the real credentials are
// FPWAS_QRZ_USERNAME and FPWAS_QRZ_PASSWORD.
// FPWAS_QRZ_API_KEY is tried as a session key when no
// username/password are set (best effort only - session
// keys expire, so username/password is the reliable way).
// ALL of these belong in server-only config.local.php and
// must NEVER be in the repo or in this shipped file: the
// defaults below are empty, which simply disables QRZ
// lookup.
//   define('FPWAS_QRZ_USERNAME', 'AC9HP');
//   define('FPWAS_QRZ_PASSWORD', '...');
//   define('FPWAS_QRZ_API_KEY', '...');  // optional, see above
if (!defined('FPWAS_QRZ_USERNAME')) { define('FPWAS_QRZ_USERNAME', ''); }
if (!defined('FPWAS_QRZ_PASSWORD')) { define('FPWAS_QRZ_PASSWORD', ''); }
if (!defined('FPWAS_QRZ_API_KEY')) { define('FPWAS_QRZ_API_KEY', ''); }
if (!defined('FPWAS_QRZ_CACHE_DAYS')) { define('FPWAS_QRZ_CACHE_DAYS', 180); }
if (!defined('FPWAS_QRZ_TIMEOUT')) { define('FPWAS_QRZ_TIMEOUT', 10); }
if (!defined('FPWAS_QRZ_AGENT')) { define('FPWAS_QRZ_AGENT', 'FlyingPigsWAS/4.9.0'); }

// --- Mail -----------------------------------------------------
// "From" address for the emails this system sends (account
// passwords and admin notifications). Use an address your
// host will accept - many hosts require it to be on your
// own domain.
define('FPWAS_MAIL_FROM', 'Flying Pigs WAS <was@fpqrp.org>');

// Set FPWAS_MAIL_LOG to a file path to LOG emails instead of
// sending them (useful for testing, and for hosts where
// mail() is broken or unconfigured). Leave it '' to send
// real mail. Example:
//   define('FPWAS_MAIL_LOG', __DIR__ . '/data/mail.log');
// The data/ folder is denied web access by its .htaccess,
// so a log kept there cannot be downloaded.
define('FPWAS_MAIL_LOG', '');

// Admin notification addresses: when a member applies for
// the award, each address here gets an email naming the
// applicant, with a link to admin.php. Default is Wayne
// (AC9HP) - his own address, from the screenshot he sent.
// Add the other leaders' addresses here, one per line, e.g.:
//   array('ac9hp@protonmail.com', 'n8ie@example.com', ...)
define('FPWAS_ADMIN_EMAILS', serialize(array(
    'ac9hp@protonmail.com', // Wayne AC9HP
)));

// --- Logbook limits -----------------------------------------
define('FPWAS_MAX_COMMENT_CHARS', 200);
define('FPWAS_MAX_NAME_CHARS', 30);
define('FPWAS_DX_MAX_COUNTRY_CHARS', 60);
