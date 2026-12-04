<?php
// ============================================================
// Flying Pigs Worked All States (WAS) Award - configuration
// Edit the values in this file to suit your hosting.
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
define('FPWAS_MEMBERS_CSV', __DIR__ . '/members.csv');

// --- Award administrators -----------------------------------
// Admins log in with their callsign and FP number, exactly
// like members, but the pair must also be on this list.
// Default: the three club leaders plus Wayne (AC9HP), the
// award's creator. Edit the pairs here to change who can
// approve awards. Each entry is array('CALL', fp_number).
define('FPWAS_ADMINS', serialize(array(
    array('N8IE', 6),      // Dan, Trustee
    array('KB9BVN', 57),   // Brian, Contest Admin
    array('W0EB', 616),    // Jim, Editor
    array('AC9HP', 4286),  // Wayne, award creator
)));

// Prefix for certificate numbers: WAS-001, WAS-002, ...
define('FPWAS_CERT_PREFIX', 'WAS-');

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
