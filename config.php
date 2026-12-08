<?php
// ============================================================
// Flying Pigs Worked All States (WAS) Award - configuration
// Edit the values in this file to suit your hosting.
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
// The full admin list as of 2026-12-04: N8IE FP-6, KB9BVN
// FP-57, W0EB FP-616, KF8FCC FP-5200 (roster super), AC9HP
// FP-4286 (this list).
define('FPWAS_ADMINS', serialize(array(
    array('N8IE', 6),      // Dan, Trustee
    array('KB9BVN', 57),   // Brian, Contest Admin
    array('W0EB', 616),    // Jim, Editor
    array('AC9HP', 4286),  // Wayne, award creator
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
if (!defined('FPWAS_QRZ_AGENT')) { define('FPWAS_QRZ_AGENT', 'FlyingPigsWAS/4.6.1'); }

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
