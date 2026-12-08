<?php
// ============================================================
// Flying Pigs WAS Award - database access (PDO + SQLite, WAL)
// ============================================================
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/mail.php'; // fpwas_mail / fpwas_base_url (used by fpwas_notify_admins)

function fpwas_db() {
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }
    $dir = dirname(FPWAS_DB_PATH);
    if (!is_dir($dir)) {
        // 0770: web server user needs read/write on dir + file.
        if (!mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create database directory: ' . $dir);
        }
    }
    // Protect the database folder from web downloads: write a
    // deny-all .htaccess into it if it has none. Best effort -
    // a failure here must not break the database connection
    // (e.g. the folder is above the web root, where no
    // protection is needed, or the folder is read-only).
    fpwas_protect_db_dir($dir);
    $pdo = new PDO('sqlite:' . FPWAS_DB_PATH);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    // WAL mode: several members logging at once do not block
    // each other. busy_timeout smooths over brief locks.
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA busy_timeout = 5000');
    $pdo->exec('PRAGMA foreign_keys = ON');
    fpwas_create_schema($pdo);
    return $pdo;
}

// Write a deny-all .htaccess into a folder that holds the
// award database (or a mail log), if the folder does not
// already have one. Same directives as data/.htaccess:
// Apache 2.4 "Require all denied", with the 2.2 "Deny from
// all" fallback. Never overwrites an existing .htaccess,
// and never throws: a folder above the web root does not
// need it, and a failed write must not break the install or
// the database connection. Returns true when a .htaccess is
// present afterwards (pre-existing or just written).
function fpwas_protect_db_dir($dir) {
    $file = rtrim((string)$dir, "/\\") . '/.htaccess';
    if (file_exists($file)) {
        return true;
    }
    $content = "# Deny all web access to this folder.\n"
        . "# The award database lives here - it must never be\n"
        . "# downloadable from a browser. Moving it above the\n"
        . "# public web folder is safer still.\n"
        . "<IfModule mod_authz_core.c>\n"
        . "  Require all denied\n"
        . "</IfModule>\n"
        . "<IfModule !mod_authz_core.c>\n"
        . "  Order deny,allow\n"
        . "  Deny from all\n"
        . "</IfModule>\n";
    return @file_put_contents($file, $content) !== false;
}

function fpwas_create_schema(PDO $pdo) {
    // NOTE: neither fpn nor callsign can be a unique key. The
    // roster itself assigns FP-2421 and FP-3908 to two members
    // each, and reissued calls (e.g. K1TXU) are held by two
    // members with different FP numbers. Login matches
    // callsign AND fpn together, so duplicates are safe.
    $pdo->exec("CREATE TABLE IF NOT EXISTS members (
        id        INTEGER PRIMARY KEY AUTOINCREMENT,
        fpn       INTEGER NOT NULL,
        callsign  TEXT NOT NULL,
        firstname TEXT NOT NULL DEFAULT '',
        state     TEXT NOT NULL DEFAULT '',
        is_sk     INTEGER NOT NULL DEFAULT 0,
        is_admin  INTEGER NOT NULL DEFAULT 0
    )");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_members_callsign ON members(callsign)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_members_fpn ON members(fpn)");

    // One row per logged QSO. owner_call/owner_fpn is the member
    // who logged it (the pair, because a callsign can be
    // reissued). fp is the worked station's FP number; a QSO
    // with no FP number is a Javelina (the club's term for a
    // station with no FP number). Since v4.4 a Javelina QSO
    // counts toward Worked All States like any other QSO -
    // the FP number is optional - but it does not count
    // toward the all-FP special award (Golden Pig).
    // Since v4.5 the BAND is the required field and the exact
    // frequency (khz) is optional: a QSO needs a band
    // (160M, 80M, 40M, 20M, ...) but may leave the kHz
    // blank. When a frequency is present the band is worked
    // out from it if no band was given.
    $pdo->exec("CREATE TABLE IF NOT EXISTS qsos (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        owner_call TEXT NOT NULL,
        owner_fpn  INTEGER NOT NULL,
        callsign   TEXT NOT NULL,
        qso_date   TEXT NOT NULL,
        utc        TEXT NOT NULL,
        rst_sent   TEXT NOT NULL,
        rst_rcvd   TEXT NOT NULL,
        khz        TEXT NOT NULL,
        band       TEXT NOT NULL DEFAULT '',
        mode       TEXT NOT NULL,
        name       TEXT NOT NULL DEFAULT '',
        spc        TEXT NOT NULL,
        fp         TEXT NOT NULL DEFAULT '',
        comment    TEXT NOT NULL DEFAULT '',
        confirmed  INTEGER NOT NULL DEFAULT 0,
        created_at INTEGER NOT NULL,
        updated_at INTEGER NOT NULL
    )");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_qsos_owner ON qsos(owner_call, owner_fpn)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_qsos_spc ON qsos(owner_call, owner_fpn, spc)");

    // One row per award application. snapshot is JSON:
    //   state => {qso_id, call, date, utc, mode, conf, fp}
    // recorded at apply time so the admin reviews exactly what
    // was submitted, even if the log changes afterwards.
    // 'fp' is the worked station's FP number on the counting
    // QSO ('' when none) - v4.4, used to decide the special
    // all-FP award. status: pending | approved | rejected
    $pdo->exec("CREATE TABLE IF NOT EXISTS applications (
        id             INTEGER PRIMARY KEY AUTOINCREMENT,
        applicant_call TEXT NOT NULL,
        applicant_fpn  INTEGER NOT NULL,
        applicant_name TEXT NOT NULL DEFAULT '',
        applied_at     INTEGER NOT NULL,
        status         TEXT NOT NULL DEFAULT 'pending',
        snapshot       TEXT NOT NULL DEFAULT '',
        cert_number    TEXT NOT NULL DEFAULT '',
        approved_by    TEXT NOT NULL DEFAULT '',
        approved_at    INTEGER NOT NULL DEFAULT 0,
        rejected_by    TEXT NOT NULL DEFAULT '',
        rejected_at    INTEGER NOT NULL DEFAULT 0,
        reject_reason  TEXT NOT NULL DEFAULT ''
    )");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_apps_status ON applications(status)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_apps_applicant ON applications(applicant_call, applicant_fpn)");

    // DX Award (v3): a separate log and award, parallel to WAS.
    // A DX QSO is a contact with a station OUTSIDE the US and
    // Canada (the club's PigWalk rule: "Canada:US Contacts not
    // considered DX"). It records a Country (free text) instead
    // of an SPC. Since v4.4 a DX QSO counts whether or not the
    // other station has an FP number; a Javelina (no FP#) is
    // logged and counts, but does not count toward the all-FP
    // special award (Sky Dancers). The award counts DISTINCT
    // countries worked. Levels and their names are config
    // constants (FPWAS_DX_LEVELS in config.php) - approved by
    // the club leaders (N8IE, KB9BVN, W0EB) on 2026-12-04.
    // Since v4.5 the BAND is the required field here too and
    // the exact frequency (khz) is optional, exactly as in
    // the WAS log.
    $pdo->exec("CREATE TABLE IF NOT EXISTS dx_qsos (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        owner_call TEXT NOT NULL,
        owner_fpn  INTEGER NOT NULL,
        callsign   TEXT NOT NULL,
        qso_date   TEXT NOT NULL,
        utc        TEXT NOT NULL,
        rst_sent   TEXT NOT NULL,
        rst_rcvd   TEXT NOT NULL,
        khz        TEXT NOT NULL,
        band       TEXT NOT NULL DEFAULT '',
        mode       TEXT NOT NULL,
        name       TEXT NOT NULL DEFAULT '',
        country    TEXT NOT NULL,
        fp         TEXT NOT NULL DEFAULT '',
        comment    TEXT NOT NULL DEFAULT '',
        confirmed  INTEGER NOT NULL DEFAULT 0,
        created_at INTEGER NOT NULL,
        updated_at INTEGER NOT NULL
    )");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_dxqsos_owner ON dx_qsos(owner_call, owner_fpn)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_dxqsos_country ON dx_qsos(owner_call, owner_fpn, country)");

    // One row per DX award application. snapshot is JSON:
    //   country => {qso_id, call, date, utc, mode, conf, fp}
    // recorded at apply time, exactly like the WAS snapshot.
    // 'fp' is the worked station's FP number on the counting
    // QSO ('' when none) - v4.4, used to decide the special
    // all-FP award. level is the threshold applied for
    // (e.g. 10) and level_name its name (e.g. "Piglet").
    // status: pending | approved | rejected. cert_number is
    // DX-001, DX-002, ...
    $pdo->exec("CREATE TABLE IF NOT EXISTS dx_applications (
        id             INTEGER PRIMARY KEY AUTOINCREMENT,
        applicant_call TEXT NOT NULL,
        applicant_fpn  INTEGER NOT NULL,
        applicant_name TEXT NOT NULL DEFAULT '',
        applied_at     INTEGER NOT NULL,
        status         TEXT NOT NULL DEFAULT 'pending',
        level          INTEGER NOT NULL DEFAULT 0,
        level_name     TEXT NOT NULL DEFAULT '',
        snapshot       TEXT NOT NULL DEFAULT '',
        cert_number    TEXT NOT NULL DEFAULT '',
        approved_by    TEXT NOT NULL DEFAULT '',
        approved_at    INTEGER NOT NULL DEFAULT 0,
        rejected_by    TEXT NOT NULL DEFAULT '',
        rejected_at    INTEGER NOT NULL DEFAULT 0,
        reject_reason  TEXT NOT NULL DEFAULT ''
    )");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_dxapps_status ON dx_applications(status)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_dxapps_applicant ON dx_applications(applicant_call, applicant_fpn)");

    // Special all-FP awards (v4.4). One row per special award
    // issued. A special award is earned IN ADDITION to the
    // standard award, never instead of it: when the admin
    // approves a standard application whose snapshot is all
    // FP (every counting QSO has an FP number), the matching
    // special award is issued in the same transaction.
    //   award_type: 'golden_pig' (WAS, all 50 states with FP
    //     members) or 'sky_dancers' (DX, a level reached with
    //     all FP members).
    //   base_type / base_id: the standard application it rides
    //     on ('was' + applications.id, or 'dx' +
    //     dx_applications.id). One special award per standard
    //     application, so the pair is unique.
    //   level / level_name: the DX level for Sky Dancers
    //     (0 / '' for the Golden Pig).
    //   cert_number: WAS-GP-001, WAS-GP-002, ... for the
    //     Golden Pig; DX-SD-001, DX-SD-002, ... for Sky
    //     Dancers - separate series so they never collide
    //     with WAS-001 / DX-001. Created by
    //     fpwas_create_schema() with CREATE TABLE IF NOT
    //     EXISTS, so an existing live database gains this
    //     table on the next page load after the v4.4 files
    //     are uploaded - no manual migration, and existing
    //     users, QSOs and applications are untouched.
    $pdo->exec("CREATE TABLE IF NOT EXISTS special_awards (
        id             INTEGER PRIMARY KEY AUTOINCREMENT,
        award_type     TEXT NOT NULL,
        base_type      TEXT NOT NULL,
        base_id        INTEGER NOT NULL,
        applicant_call TEXT NOT NULL,
        applicant_fpn  INTEGER NOT NULL,
        applicant_name TEXT NOT NULL DEFAULT '',
        level          INTEGER NOT NULL DEFAULT 0,
        level_name     TEXT NOT NULL DEFAULT '',
        cert_number    TEXT NOT NULL DEFAULT '',
        approved_by    TEXT NOT NULL DEFAULT '',
        approved_at    INTEGER NOT NULL DEFAULT 0,
        UNIQUE(base_type, base_id)
    )");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_special_type ON special_awards(award_type)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_special_applicant ON special_awards(applicant_call, applicant_fpn)");

    // QRZ lookup cache (v4.6): one row per worked callsign, filled in
    // from the QRZ XML API. A row is used when it is younger than
    // FPWAS_QRZ_CACHE_DAYS (default 180, about six months); an older
    // row is ignored and re-fetched. state/name/country may be empty
    // (a non-US callsign has no state; a callsign QRZ knows nothing
    // about returns nothing) - an empty-but-fresh row still counts as
    // "looked up", so QRZ is not asked again for that callsign until
    // it goes stale. Callsigns are stored upper case, no portable
    // suffix (K1ABC/P is cached as K1ABC). The table is created
    // empty and fills up as lookups happen; deleting rows is safe
    // at any time (the next lookup for that callsign just goes to
    // QRZ again). Created by fpwas_create_schema() with CREATE
    // TABLE IF NOT EXISTS, so an existing live database gains this
    // table on the next page load after the v4.6 files are uploaded
    // - no manual migration, and existing users, QSOs and
    // applications are untouched.
    $pdo->exec("CREATE TABLE IF NOT EXISTS qrz_cache (
        callsign   TEXT NOT NULL PRIMARY KEY,
        state      TEXT NOT NULL DEFAULT '',
        name       TEXT NOT NULL DEFAULT '',
        country    TEXT NOT NULL DEFAULT '',
        fetched_at INTEGER NOT NULL DEFAULT 0
    )");

    // Self-contained award accounts (v2). A member requests
    // access with callsign + FP number + email; the system
    // emails them a random password and stores ONLY its
    // password_hash() here. The email is user-supplied (the
    // roster has no emails); the FP number is the membership
    // check. A callsign can legitimately hold two accounts
    // (reissued calls, e.g. K1TXU), so the unique key is the
    // callsign + FP number pair, and login tries each account
    // holding that callsign until a password matches.
    // Since v4.4 a non-member can also hold an account: a
    // Javelina awards account has fp_number = 0 (no FP
    // number), created when the FP# field is left blank on
    // "Need a password?" - the callsign must NOT be on the
    // roster (a roster callsign registers as a member, with
    // its FP number). Javelina accounts log QSOs and earn
    // the standard WAS/DX awards exactly like member
    // accounts; they cannot earn the special all-FP awards.
    $pdo->exec("CREATE TABLE IF NOT EXISTS users (
        id            INTEGER PRIMARY KEY AUTOINCREMENT,
        callsign      TEXT NOT NULL,
        fp_number     INTEGER NOT NULL,
        name          TEXT NOT NULL DEFAULT '',
        email         TEXT NOT NULL,
        password_hash TEXT NOT NULL,
        created_at    INTEGER NOT NULL,
        updated_at    INTEGER NOT NULL,
        UNIQUE(callsign, fp_number)
    )");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_users_callsign ON users(callsign)");

    // FP numbers are stored NEGATIVE (v3): the club writes
    // FP numbers with a minus sign, so users.fp_number,
    // qsos.fp / qsos.owner_fpn, dx_qsos.fp / dx_qsos.owner_fpn
    // and the applications' applicant_fpn all hold the
    // negative integer. Older v2 installs stored the
    // positive integer; normalise those rows to negative
    // here. Idempotent: the WHERE clauses only match
    // positive values, so this is a no-op after the first
    // run. The members table (the roster) is NOT touched -
    // it stays positive, and lookups compare ABS().
    $pdo->exec("UPDATE users SET fp_number = -ABS(fp_number) WHERE fp_number > 0");
    $pdo->exec("UPDATE qsos SET owner_fpn = -ABS(owner_fpn) WHERE owner_fpn > 0");
    $pdo->exec("UPDATE qsos SET fp = '-' || fp WHERE fp <> '' AND fp NOT LIKE '-%' AND CAST(fp AS INTEGER) > 0");
    $pdo->exec("UPDATE dx_qsos SET owner_fpn = -ABS(owner_fpn) WHERE owner_fpn > 0");
    $pdo->exec("UPDATE dx_qsos SET fp = '-' || fp WHERE fp <> '' AND fp NOT LIKE '-%' AND CAST(fp AS INTEGER) > 0");
    $pdo->exec("UPDATE applications SET applicant_fpn = -ABS(applicant_fpn) WHERE applicant_fpn > 0");
    $pdo->exec("UPDATE dx_applications SET applicant_fpn = -ABS(applicant_fpn) WHERE applicant_fpn > 0");

    // v4.5: Band is the required field; exact frequency is
    // optional. Add the band column to both log tables when
    // it is missing and backfill it from the stored kHz.
    fpwas_migrate_band_column($pdo);
}

// v4.5 migration: add a `band` column to qsos and dx_qsos
// when it is missing (CREATE TABLE IF NOT EXISTS above
// only creates the column on a fresh install), and backfill
// it from the stored kHz using the standard band edges.
// Runs on every page load through fpwas_db() but is a
// no-op once the column exists and is filled: the ALTER
// only runs when PRAGMA table_info shows no band column,
// and the UPDATE only touches rows whose band is blank.
// A row whose kHz falls outside every band keeps a blank
// band - it was logged before v4.5, so its band is unknown
// rather than wrong; the member can fill it in by editing
// the QSO. Existing users, QSOs and applications are
// otherwise untouched.
function fpwas_migrate_band_column(PDO $pdo) {
    foreach (array('qsos', 'dx_qsos') as $table) {
        $cols = $pdo->query("PRAGMA table_info($table)")->fetchAll();
        $has = false;
        foreach ($cols as $c) {
            if (strtolower($c['name']) === 'band') {
                $has = true;
                break;
            }
        }
        if (!$has) {
            $pdo->exec("ALTER TABLE $table ADD COLUMN band TEXT NOT NULL DEFAULT ''");
        }
        $pdo->exec("UPDATE $table SET band = CASE
            WHEN CAST(khz AS REAL) BETWEEN 1800 AND 2000 THEN '160M'
            WHEN CAST(khz AS REAL) BETWEEN 3500 AND 4000 THEN '80M'
            WHEN CAST(khz AS REAL) BETWEEN 5330 AND 5405 THEN '60M'
            WHEN CAST(khz AS REAL) BETWEEN 7000 AND 7300 THEN '40M'
            WHEN CAST(khz AS REAL) BETWEEN 10100 AND 10150 THEN '30M'
            WHEN CAST(khz AS REAL) BETWEEN 14000 AND 14350 THEN '20M'
            WHEN CAST(khz AS REAL) BETWEEN 18068 AND 18168 THEN '17M'
            WHEN CAST(khz AS REAL) BETWEEN 21000 AND 21450 THEN '15M'
            WHEN CAST(khz AS REAL) BETWEEN 24890 AND 24990 THEN '12M'
            WHEN CAST(khz AS REAL) BETWEEN 28000 AND 29700 THEN '10M'
            WHEN CAST(khz AS REAL) BETWEEN 50000 AND 54000 THEN '6M'
            ELSE '' END
            WHERE band = ''");
    }
}

// Normalise a callsign for lookup: uppercase, trimmed, and a
// trailing /SK removed (the roster stores Silent Keys that way).
function fpwas_normalise_callsign($call) {
    $call = strtoupper(trim((string)$call));
    if (substr($call, -3) === '/SK') {
        $call = substr($call, 0, -3);
    }
    return $call;
}

// FP numbers: the club writes them with a minus sign
// (FP#-6, FP#-616, FP -57 on fpqrp.org), so the system
// STORES the negative integer and displays it as stored.
// The roster (members table, members.csv) is the exception:
// it holds the POSITIVE integer, so every comparison of a
// stored FP number against the roster uses ABS().
// Display: fpwas_fmt_fp(-4286) is "-4286" ('' when blank;
// it also adds the minus to a legacy positive value).
// Input: fpwas_parse_fp() accepts an optional leading "-"
// and an optional "FP#" prefix with spaces - "-4286",
// "FP#-4286", "FP# -4286", "FP-4286" and "4286" all mean
// FP#-4286. It returns the negative digit string (e.g.
// "-4286"), or '' when blank.
function fpwas_parse_fp($raw) {
    $s = strtoupper(trim((string)$raw));
    $s = preg_replace('/^FP\s*#?\s*/', '', $s);
    $s = preg_replace('/^-\s*/', '', $s);
    $n = preg_replace('/\D/', '', $s);
    if ($n === '') {
        return '';
    }
    $n = (int)$n;
    if ($n === 0) {
        // "0" is not a real FP number; return it as-is so
        // the validators' range check rejects it (rather
        // than silently treating it as "no FP number").
        return '0';
    }
    return '-' . $n;
}

function fpwas_fmt_fp($fp) {
    $n = preg_replace('/\D/', '', (string)$fp);
    if ($n === '' || (int)$n === 0) {
        return '';
    }
    return '-' . (int)$n;
}

// The 50 states, code => name, in the order shown on the grid.
function fpwas_us_states() {
    return array(
        'AL' => 'Alabama',     'AK' => 'Alaska',       'AZ' => 'Arizona',
        'AR' => 'Arkansas',    'CA' => 'California',   'CO' => 'Colorado',
        'CT' => 'Connecticut', 'DE' => 'Delaware',     'FL' => 'Florida',
        'GA' => 'Georgia',     'HI' => 'Hawaii',       'ID' => 'Idaho',
        'IL' => 'Illinois',    'IN' => 'Indiana',      'IA' => 'Iowa',
        'KS' => 'Kansas',      'KY' => 'Kentucky',     'LA' => 'Louisiana',
        'ME' => 'Maine',       'MD' => 'Maryland',     'MA' => 'Massachusetts',
        'MI' => 'Michigan',    'MN' => 'Minnesota',    'MS' => 'Mississippi',
        'MO' => 'Missouri',    'MT' => 'Montana',      'NE' => 'Nebraska',
        'NV' => 'Nevada',      'NH' => 'New Hampshire','NJ' => 'New Jersey',
        'NM' => 'New Mexico',  'NY' => 'New York',     'NC' => 'North Carolina',
        'ND' => 'North Dakota','OH' => 'Ohio',         'OK' => 'Oklahoma',
        'OR' => 'Oregon',      'PA' => 'Pennsylvania', 'RI' => 'Rhode Island',
        'SC' => 'South Carolina','SD' => 'South Dakota','TN' => 'Tennessee',
        'TX' => 'Texas',       'UT' => 'Utah',         'VT' => 'Vermont',
        'VA' => 'Virginia',    'WA' => 'Washington',   'WV' => 'West Virginia',
        'WI' => 'Wisconsin',   'WY' => 'Wyoming',
    );
}

// Canonical state for a logged SPC. The District of Columbia
// counts as Maryland for this award (club rule).
function fpwas_canonical_spc($spc) {
    $spc = strtoupper(trim((string)$spc));
    if ($spc === 'DC') {
        return 'MD';
    }
    return $spc;
}

// Is this SPC a countable state (a 50-state code, or DC)?
function fpwas_countable_spc($spc) {
    $states = fpwas_us_states();
    return isset($states[fpwas_canonical_spc($spc)]);
}

// ---- Bands (v4.5) ----
// Since v4.5 the BAND is the required field on a QSO and
// the exact frequency is optional: Wayne's rule is "freq
// is not important. band is." The recognised bands are
// the HF bands plus 6m (the club's QRP radios cover
// 160m-6m). Bands are stored as '160M', '80M', '40M',
// ... - the ADIF BAND value, upper-cased.

// The recognised bands, in order, as shown in the band
// dropdown on the logbook forms.
function fpwas_bands() {
    return array('160M', '80M', '60M', '40M', '30M', '20M', '17M', '15M', '12M', '10M', '6M');
}

// Standard band edges in kHz, band => array(low, high).
// Used both to work a band out from a frequency and to
// backfill the band column from stored kHz (v4.5
// migration). Edges are the usual amateur allocations.
function fpwas_band_edges() {
    return array(
        '160M' => array(1800, 2000),
        '80M'  => array(3500, 4000),
        '60M'  => array(5330, 5405),
        '40M'  => array(7000, 7300),
        '30M'  => array(10100, 10150),
        '20M'  => array(14000, 14350),
        '17M'  => array(18068, 18168),
        '15M'  => array(21000, 21450),
        '12M'  => array(24890, 24990),
        '10M'  => array(28000, 29700),
        '6M'   => array(50000, 54000),
    );
}

// Normalise a band value to the stored form: '40m', '40M',
// '40' and '40 M' all become '40M'. Anything that is not
// a recognised band becomes '' - the validators then
// reject it with "Band is required".
function fpwas_normalise_band($raw) {
    $b = strtoupper(trim((string)$raw));
    $b = preg_replace('/\s+/', '', $b);
    if (preg_match('/^(\d+)M?$/', $b, $m)) {
        $b = $m[1] . 'M';
    }
    if (in_array($b, fpwas_bands(), true)) {
        return $b;
    }
    return '';
}

// Work a band out from a frequency in kHz. Returns the
// band ('40M', ...) or '' when the frequency is outside
// every recognised band (or blank / not numeric).
function fpwas_band_from_khz($khz) {
    if (!is_numeric($khz)) {
        return '';
    }
    $f = (float)$khz;
    foreach (fpwas_band_edges() as $band => $edge) {
        if ($f >= $edge[0] && $f <= $edge[1]) {
            return $band;
        }
    }
    return '';
}

// Worked states for one member, from their log.
// Since v4.4 a state counts when there is a logged QSO
// with that SPC, whether or not it has an FP number: the
// FP number is optional. A QSO with no FP number is a
// Javelina (the club's term for a station with no FP
// number) - it is logged and it counts, but it does not
// count toward the all-FP special award (Golden Pig). The
// Conf checkbox is recorded and shown but does not gate
// the count; the admin is the final check.
// Returns array state => qso row (the counting QSO for
// that state). When the member has worked the state with
// an FP member, the counting QSO is the EARLIEST FP QSO
// for the state - so working an FP member in a state
// "upgrades" it toward the Golden Pig even if a Javelina
// was worked there first. When no FP QSO exists for the
// state, the counting QSO is the earliest QSO overall.
function fpwas_worked_states(PDO $pdo, $ownerCall, $ownerFpn) {
    $states = fpwas_us_states();
    $stmt = $pdo->prepare(
        "SELECT * FROM qsos WHERE owner_call = :c AND owner_fpn = :f
         ORDER BY qso_date ASC, utc ASC, id ASC"
    );
    $stmt->execute(array(':c' => $ownerCall, ':f' => (int)$ownerFpn));
    $first = array();
    $firstFp = array();
    while ($row = $stmt->fetch()) {
        $spc = fpwas_canonical_spc($row['spc']);
        if (!isset($states[$spc])) {
            continue;
        }
        if (!isset($first[$spc])) {
            $row['spc_canonical'] = $spc;
            $first[$spc] = $row;
        }
        if (trim((string)$row['fp']) !== '' && !isset($firstFp[$spc])) {
            $row['spc_canonical'] = $spc;
            $firstFp[$spc] = $row;
        }
    }
    $worked = array();
    foreach ($first as $spc => $row) {
        $worked[$spc] = isset($firstFp[$spc]) ? $firstFp[$spc] : $row;
    }
    return $worked;
}

// How many of the counting QSOs in $rows (a worked-states
// or worked-countries array) have an FP number. Used for
// the "X with FP#" progress line and the Golden Pig / Sky
// Dancers qualification.
function fpwas_count_with_fp($rows) {
    $n = 0;
    foreach ($rows as $row) {
        if (trim((string)$row['fp']) !== '') {
            $n++;
        }
    }
    return $n;
}

// True when $rows is non-empty and EVERY counting QSO in
// it has an FP number - the trigger for a special all-FP
// award (Golden Pig for WAS, Sky Dancers for DX).
function fpwas_all_have_fp($rows) {
    if (empty($rows)) {
        return false;
    }
    foreach ($rows as $row) {
        if (trim((string)$row['fp']) === '') {
            return false;
        }
    }
    return true;
}

// Per-state progress summary for one member.
// Returns array state code => array(
//   'status' => 'missing' | 'worked' | 'confirmed' | 'javelina',
//   'qso'    => counting QSO row (FP-preferred, as in
//     fpwas_worked_states), or null,
//   'javelina_qso' => earliest Javelina QSO row for the state, or null,
//   'any_confirmed' => 1 when any QSO for the state is
//     marked Confirmed, else 0).
// A state is 'confirmed' when any QSO for it is confirmed;
// 'worked' when it has a QSO but none confirmed. Since
// v4.4 a QSO counts with or without an FP number, so a
// state with only Javelina QSOs is WORKED - but its status
// is 'javelina' (worked, no FP number yet) so the map and
// grid can still show that it does not count toward the
// Golden Pig. A 'javelina' state is worked and is NOT
// still needed. DC is folded into MD.
function fpwas_state_summary(PDO $pdo, $ownerCall, $ownerFpn) {
    $states = fpwas_us_states();
    $summary = array();
    foreach ($states as $code => $name) {
        $summary[$code] = array('status' => 'missing', 'qso' => null, 'javelina_qso' => null, 'any_confirmed' => 0);
    }
    $stmt = $pdo->prepare(
        "SELECT * FROM qsos WHERE owner_call = :c AND owner_fpn = :f
         ORDER BY qso_date ASC, utc ASC, id ASC"
    );
    $stmt->execute(array(':c' => $ownerCall, ':f' => (int)$ownerFpn));
    $first = array();
    $firstFp = array();
    while ($row = $stmt->fetch()) {
        $spc = fpwas_canonical_spc($row['spc']);
        if (!isset($states[$spc])) {
            continue;
        }
        if (!isset($first[$spc])) {
            $row['spc_canonical'] = $spc;
            $first[$spc] = $row;
        }
        if (trim((string)$row['fp']) === '') {
            // Javelina QSO: it counts now, but it is not an
            // FP QSO. Remember the earliest one so the UI can
            // show it when the state has no FP QSO at all.
            if ($summary[$spc]['javelina_qso'] === null) {
                $row['spc_canonical'] = $spc;
                $summary[$spc]['javelina_qso'] = $row;
            }
        } else {
            if (!isset($firstFp[$spc])) {
                $row['spc_canonical'] = $spc;
                $firstFp[$spc] = $row;
            }
        }
        if ((int)$row['confirmed'] === 1) {
            $summary[$spc]['any_confirmed'] = 1;
        }
    }
    foreach ($summary as $code => &$s) {
        if (isset($first[$code])) {
            // Counting QSO: the earliest FP QSO when there is
            // one, else the earliest QSO overall.
            $s['qso'] = isset($firstFp[$code]) ? $firstFp[$code] : $first[$code];
            if (isset($firstFp[$code])) {
                $s['status'] = $s['any_confirmed'] ? 'confirmed' : 'worked';
            } else {
                $s['status'] = 'javelina'; // worked, no FP# yet
            }
        }
    }
    unset($s);
    return $summary;
}

// ---- DX Award helpers (v3) ----

// Normalise a country name for comparison: trimmed, internal
// whitespace collapsed, lower case. "ENGLAND", "England" and
// "  england " are the same country. The display name kept is
// the first one the member logged.
function fpwas_dx_norm_country($country) {
    $c = trim((string)$country);
    $c = preg_replace('/\s+/', ' ', $c);
    return strtolower($c);
}

// DX levels from config.php: array of array(threshold, name),
// e.g. array(array(10, 'Piglet'), ...). Sorted ascending.
function fpwas_dx_levels() {
    $levels = unserialize(FPWAS_DX_LEVELS);
    if (!is_array($levels)) {
        return array();
    }
    usort($levels, function ($a, $b) { return (int)$a[0] - (int)$b[0]; });
    return $levels;
}

// Countries worked for one member, from their DX log.
// Since v4.4 a DX QSO counts whether or not the other
// station has an FP number: the FP number is optional.
// A Javelina (no FP#) is logged and counts, but does not
// count toward the all-FP special award (Sky Dancers).
// Returns array country-key => counting QSO row (the row
// carries 'country_key' and 'country' as first logged).
// Like WAS, when the member has worked the country with
// an FP member, the counting QSO is the EARLIEST FP QSO
// for the country; otherwise it is the earliest QSO.
function fpwas_dx_worked_countries(PDO $pdo, $ownerCall, $ownerFpn) {
    $stmt = $pdo->prepare(
        "SELECT * FROM dx_qsos WHERE owner_call = :c AND owner_fpn = :f
         ORDER BY qso_date ASC, utc ASC, id ASC"
    );
    $stmt->execute(array(':c' => $ownerCall, ':f' => (int)$ownerFpn));
    $first = array();
    $firstFp = array();
    while ($row = $stmt->fetch()) {
        $key = fpwas_dx_norm_country($row['country']);
        if ($key === '') {
            continue;
        }
        if (!isset($first[$key])) {
            $row['country_key'] = $key;
            $first[$key] = $row;
        }
        if (trim((string)$row['fp']) !== '' && !isset($firstFp[$key])) {
            $row['country_key'] = $key;
            $firstFp[$key] = $row;
        }
    }
    $worked = array();
    foreach ($first as $key => $row) {
        $worked[$key] = isset($firstFp[$key]) ? $firstFp[$key] : $row;
    }
    return $worked;
}

// Per-country DX progress summary for one member.
// Returns array country-key => array(
//   'status' => 'worked' | 'confirmed' | 'javelina',
//   'country' => display name (first logged),
//   'qso'    => counting QSO row (FP-preferred, as in
//     fpwas_dx_worked_countries), or null,
//   'javelina_qso' => earliest Javelina QSO row, or null,
//   'any_confirmed' => 1 when any QSO for the country is
//     marked Confirmed, else 0).
// A country is 'confirmed' when any QSO for it is
// confirmed; 'worked' when it has a QSO but none
// confirmed. Since v4.4 a QSO counts with or without an
// FP number, so a country with only Javelina QSOs is
// WORKED - but its status is 'javelina' (worked, no FP
// number yet) so the map can still show that it does not
// count toward Sky Dancers.
function fpwas_dx_summary(PDO $pdo, $ownerCall, $ownerFpn) {
    $summary = array();
    $stmt = $pdo->prepare(
        "SELECT * FROM dx_qsos WHERE owner_call = :c AND owner_fpn = :f
         ORDER BY qso_date ASC, utc ASC, id ASC"
    );
    $stmt->execute(array(':c' => $ownerCall, ':f' => (int)$ownerFpn));
    $first = array();
    $firstFp = array();
    while ($row = $stmt->fetch()) {
        $key = fpwas_dx_norm_country($row['country']);
        if ($key === '') {
            continue;
        }
        if (!isset($summary[$key])) {
            $summary[$key] = array(
                'status' => 'javelina', 'country' => trim($row['country']),
                'qso' => null, 'javelina_qso' => null, 'any_confirmed' => 0,
            );
        }
        if (!isset($first[$key])) {
            $row['country_key'] = $key;
            $first[$key] = $row;
        }
        if (trim((string)$row['fp']) === '') {
            if ($summary[$key]['javelina_qso'] === null) {
                $row['country_key'] = $key;
                $summary[$key]['javelina_qso'] = $row;
            }
        } else {
            if (!isset($firstFp[$key])) {
                $row['country_key'] = $key;
                $firstFp[$key] = $row;
            }
        }
        if ((int)$row['confirmed'] === 1) {
            $summary[$key]['any_confirmed'] = 1;
        }
    }
    foreach ($summary as $key => &$s) {
        if (isset($first[$key])) {
            $s['qso'] = isset($firstFp[$key]) ? $firstFp[$key] : $first[$key];
            if (isset($firstFp[$key])) {
                $s['status'] = $s['any_confirmed'] ? 'confirmed' : 'worked';
            } else {
                $s['status'] = 'javelina'; // worked, no FP# yet
            }
        }
    }
    unset($s);
    return $summary;
}

// The next DX level a member can apply for: the smallest
// level threshold they have reached (countries worked >=
// threshold) for which they hold no pending or approved
// application. Returns array(threshold, name), or null when
// no level is reachable yet (or every reached level is
// already pending/approved).
function fpwas_dx_next_level(PDO $pdo, $ownerCall, $ownerFpn) {
    $count = count(fpwas_dx_worked_countries($pdo, $ownerCall, $ownerFpn));
    $levels = fpwas_dx_levels();
    if (empty($levels) || $count === 0) {
        return null;
    }
    $stmt = $pdo->prepare(
        "SELECT level FROM dx_applications WHERE applicant_call = :c AND applicant_fpn = :f
         AND status IN ('pending','approved')"
    );
    $stmt->execute(array(':c' => $ownerCall, ':f' => (int)$ownerFpn));
    $held = array();
    while ($r = $stmt->fetch()) {
        $held[(int)$r['level']] = true;
    }
    foreach ($levels as $lv) {
        $t = (int)$lv[0];
        if ($count >= $t && !isset($held[$t])) {
            return array($t, (string)$lv[1]);
        }
    }
    return null;
}

// Next DX certificate number (DX-001, DX-002, ...), computed
// inside the caller's transaction so two approvals cannot
// take the same number.
function fpwas_dx_next_cert_number(PDO $pdo) {
    $max = $pdo->query(
        "SELECT MAX(CAST(SUBSTR(cert_number, " . (strlen(FPWAS_DX_CERT_PREFIX) + 1) . ") AS INTEGER))
         FROM dx_applications WHERE status = 'approved'"
    )->fetchColumn();
    $n = ($max === null || $max === false) ? 0 : (int)$max;
    return FPWAS_DX_CERT_PREFIX . str_pad($n + 1, 3, '0', STR_PAD_LEFT);
}

// ---- Special all-FP awards (v4.4) ----

// Next Golden Pig certificate number (WAS-GP-001,
// WAS-GP-002, ...), computed inside the caller's
// transaction so two approvals cannot take the same number.
function fpwas_gp_next_cert_number(PDO $pdo) {
    $max = $pdo->query(
        "SELECT MAX(CAST(SUBSTR(cert_number, " . (strlen(FPWAS_GP_CERT_PREFIX) + 1) . ") AS INTEGER))
         FROM special_awards WHERE award_type = 'golden_pig'"
    )->fetchColumn();
    $n = ($max === null || $max === false) ? 0 : (int)$max;
    return FPWAS_GP_CERT_PREFIX . str_pad($n + 1, 3, '0', STR_PAD_LEFT);
}

// Next Sky Dancers certificate number (DX-SD-001,
// DX-SD-002, ...), same pattern as the Golden Pig.
function fpwas_sd_next_cert_number(PDO $pdo) {
    $max = $pdo->query(
        "SELECT MAX(CAST(SUBSTR(cert_number, " . (strlen(FPWAS_SD_CERT_PREFIX) + 1) . ") AS INTEGER))
         FROM special_awards WHERE award_type = 'sky_dancers'"
    )->fetchColumn();
    $n = ($max === null || $max === false) ? 0 : (int)$max;
    return FPWAS_SD_CERT_PREFIX . str_pad($n + 1, 3, '0', STR_PAD_LEFT);
}

// How many entries in this application snapshot have an
// FP number. $snapshot is the decoded JSON snapshot
// (state/country => entry). Every entry carries 'fp' - the
// worked station's FP number on the counting QSO ('' when
// none). Snapshots written before v4.4 have no 'fp' key;
// for those, fall back to the live log (look the QSO up by
// qso_id) - best effort, and a QSO that is gone from the
// live log counts as not FP. $baseType is 'was' or 'dx'.
function fpwas_snapshot_fp_count(PDO $pdo, $snapshot, $baseType) {
    if (!is_array($snapshot) || empty($snapshot)) {
        return 0;
    }
    $table = ($baseType === 'dx') ? 'dx_qsos' : 'qsos';
    $lookup = null;
    $n = 0;
    foreach ($snapshot as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        if (isset($entry['fp'])) {
            if (trim((string)$entry['fp']) !== '') {
                $n++;
            }
            continue;
        }
        // Legacy snapshot (pre-v4.4): no 'fp' in the entry.
        // Look the QSO up in the live log by its id.
        if ($lookup === null) {
            $lookup = $pdo->prepare("SELECT fp FROM $table WHERE id = :id");
        }
        $lookup->execute(array(':id' => isset($entry['qso_id']) ? (int)$entry['qso_id'] : 0));
        $row = $lookup->fetch();
        if ($row && trim((string)$row['fp']) !== '') {
            $n++;
        }
    }
    return $n;
}

// Is this application snapshot all FP? Every entry must
// have a non-empty 'fp' - the worked station's FP number
// on the counting QSO. This is the trigger for the Golden
// Pig (WAS: all 50 states with FP members). For DX the
// trigger is different - the level is a threshold, so Sky
// Dancers needs fpwas_snapshot_fp_count() >= the level,
// not every entry (a member with 25 countries, 20 of them
// FP, still earns Sky Dancers for the Piglet level of 10).
// $baseType is 'was' or 'dx'.
function fpwas_snapshot_all_fp(PDO $pdo, $snapshot, $baseType) {
    if (!is_array($snapshot) || empty($snapshot)) {
        return false;
    }
    return fpwas_snapshot_fp_count($pdo, $snapshot, $baseType) === count($snapshot);
}

// Issue a special award alongside a standard approval.
// Called INSIDE the approval transaction in admin.php, so
// the standard certificate and the special certificate are
// issued together or not at all. $awardType is
// 'golden_pig' or 'sky_dancers'; $baseType is 'was' or
// 'dx' and $baseId the standard application's id; $app is
// the standard application row; $level/$levelName are the
// DX level (0 / '' for the Golden Pig). Returns the new
// special certificate number.
function fpwas_issue_special_award(PDO $pdo, $awardType, $baseType, $baseId, $app, $level, $levelName, $admin, $now) {
    $cert = ($awardType === 'golden_pig')
        ? fpwas_gp_next_cert_number($pdo)
        : fpwas_sd_next_cert_number($pdo);
    $stmt = $pdo->prepare(
        "INSERT INTO special_awards (award_type, base_type, base_id, applicant_call, applicant_fpn, applicant_name, level, level_name, cert_number, approved_by, approved_at)
         VALUES (:t, :bt, :bi, :c, :f, :n, :l, :ln, :cert, :by, :at)"
    );
    $stmt->execute(array(
        ':t' => $awardType, ':bt' => $baseType, ':bi' => (int)$baseId,
        ':c' => $app['applicant_call'], ':f' => (int)$app['applicant_fpn'],
        ':n' => $app['applicant_name'], ':l' => (int)$level, ':ln' => $levelName,
        ':cert' => $cert, ':by' => $admin, ':at' => (int)$now,
    ));
    return $cert;
}

// All special awards of one type, for the holders lists.
// $awardType is 'golden_pig' or 'sky_dancers'.
function fpwas_special_awards(PDO $pdo, $awardType) {
    $stmt = $pdo->prepare(
        "SELECT * FROM special_awards WHERE award_type = :t ORDER BY cert_number ASC"
    );
    $stmt->execute(array(':t' => $awardType));
    return $stmt->fetchAll();
}

// The special award issued for one standard application,
// or false. $baseType is 'was' or 'dx'.
function fpwas_special_award_for_base(PDO $pdo, $baseType, $baseId) {
    $stmt = $pdo->prepare(
        "SELECT * FROM special_awards WHERE base_type = :bt AND base_id = :bi LIMIT 1"
    );
    $stmt->execute(array(':bt' => $baseType, ':bi' => (int)$baseId));
    return $stmt->fetch();
}

// One member's special awards, for their own "collect your
// certificate" notice. $awardType is 'golden_pig' or
// 'sky_dancers'.
function fpwas_my_special_awards(PDO $pdo, $ownerCall, $ownerFpn, $awardType) {
    $stmt = $pdo->prepare(
        "SELECT * FROM special_awards WHERE applicant_call = :c AND applicant_fpn = :f AND award_type = :t ORDER BY cert_number ASC"
    );
    $stmt->execute(array(':c' => $ownerCall, ':f' => (int)$ownerFpn, ':t' => $awardType));
    return $stmt->fetchAll();
}

// Notify the admins that a member has applied for the DX
// award. Same best-effort rule as the WAS notification: a
// mail failure must never lose the application - the pending
// listing on admin.php is the record of truth.
function fpwas_notify_admins_dx(PDO $pdo, $app, $level, $levelName) {
    $emails = unserialize(FPWAS_ADMIN_EMAILS);
    if (!is_array($emails) || empty($emails)) {
        return 0;
    }
    $subject = 'DX award application: ' . $app['applicant_call'] . ' (FP#' . fpwas_fmt_fp($app['applicant_fpn']) . ') - ' . $levelName . ' (' . (int)$level . ' countries)';
    $body = "A Flying Pigs member has applied for the DX Award.\n\n"
        . 'Callsign: ' . $app['applicant_call'] . "\n"
        . 'Name: ' . $app['applicant_name'] . "\n"
        . 'FP#: ' . fpwas_fmt_fp($app['applicant_fpn']) . "\n"
        . 'Level: ' . $levelName . ' (' . (int)$level . " countries)\n"
        . 'Applied: ' . gmdate('Y-m-d H:i', (int)$app['applied_at']) . " UTC\n\n"
        . "Review the DX log and approve or reject it here:\n"
        . fpwas_base_url() . "/admin.php\n";
    $sent = 0;
    foreach ($emails as $to) {
        $to = trim((string)$to);
        if ($to === '' || strpos($to, '@') === false) {
            continue;
        }
        try {
            if (fpwas_mail($to, $subject, $body)) {
                $sent++;
            }
        } catch (Exception $e) {
            // Never let a mail failure break the application.
        }
    }
    return $sent;
}

// Look a member up by callsign + FP number (the pair). Returns
// the member row, or false when the pair is not on the roster.
// The roster holds POSITIVE FP numbers; a stored FP number is
// negative, so the input is compared by absolute value. NOTE:
// the ABS() must be applied in PHP, not in SQL - a bound
// parameter inside ABS(fpn) = :f never matches, because PDO
// binds it as TEXT and SQLite will not coerce a TEXT bound
// value against a function result (no column affinity).
// The fpn column itself has INTEGER affinity, so fpn = :f
// with an abs() value matches.
function fpwas_lookup_member(PDO $pdo, $call, $fp) {
    $stmt = $pdo->prepare("SELECT * FROM members WHERE callsign = :c AND fpn = :f");
    $stmt->execute(array(':c' => $call, ':f' => abs((int)$fp)));
    return $stmt->fetch();
}

// Award account for one callsign + FP number pair, or false.
// users.fp_number is stored NEGATIVE (v3); older v2 rows were
// positive, so match either sign. Both sides use the column
// (INTEGER affinity), not ABS() - see fpwas_lookup_member.
function fpwas_find_user(PDO $pdo, $call, $fp) {
    $fp = abs((int)$fp);
    $stmt = $pdo->prepare("SELECT * FROM users WHERE callsign = :c AND (fp_number = :f OR fp_number = :pf)");
    $stmt->execute(array(':c' => $call, ':f' => -$fp, ':pf' => $fp));
    return $stmt->fetch();
}

// ---- Roster source: main database or local table (v3) ----

// The configured main-database roster path, or '' when the
// local members table is the roster. Only returns a path
// that is set and readable - an unreadable file falls back
// to the local table.
function fpwas_roster_db_path() {
    $p = defined('FPWAS_ROSTER_DB_PATH') ? trim((string)FPWAS_ROSTER_DB_PATH) : '';
    if ($p === '' || !is_readable($p)) {
        return '';
    }
    return $p;
}

// Check a candidate main-database path (used by install.php
// before saving it). Returns array('ok' => bool, 'message'
// => string, 'count' => int). The file must be readable, be
// a SQLite database, and have a members table with the
// fpn, callsign, firstname, state and super columns.
function fpwas_roster_db_check($path) {
    $path = trim((string)$path);
    if ($path === '') {
        return array('ok' => false, 'message' => 'No path given.', 'count' => 0);
    }
    if (!is_readable($path)) {
        return array('ok' => false, 'message' => 'That file is not readable: ' . $path, 'count' => 0);
    }
    try {
        $ext = fpwas_roster_db_open_ro($path);
        $cols = $ext->query("PRAGMA table_info(members)")->fetchAll();
        $names = array();
        foreach ($cols as $c) {
            $names[] = strtolower($c['name']);
        }
        foreach (array('fpn', 'callsign', 'firstname', 'state', 'super') as $need) {
            if (!in_array($need, $names, true)) {
                return array('ok' => false, 'message' => 'That file has a members table, but it is missing the "' . $need . '" column. It does not look like the club roster database.', 'count' => 0);
            }
        }
        $count = (int)$ext->query("SELECT COUNT(*) FROM members")->fetchColumn();
        return array('ok' => true, 'message' => 'OK - ' . $count . ' members in the main database.', 'count' => $count);
    } catch (Exception $e) {
        return array('ok' => false, 'message' => 'Could not read that file as a roster database: ' . $e->getMessage(), 'count' => 0);
    }
}

// Open an external SQLite roster file READ-ONLY. Opened with a
// plain path (no file: URI, no mode=ro): on the club's hosting
// (PHP 7.4) the mode=ro URI fails with "unable to open database
// file" (SQLITE_CANTOPEN) even though the file is readable and
// its folder is writable, while a plain open works. Read-only is
// enforced by PRAGMA query_only below, which makes SQLite refuse
// every write. Callers already check the file exists and is
// readable before calling this (fpwas_roster_db_path), so a
// missing file is never created here. Only ever used for SELECTs
// of the five membership columns - see fpwas_roster_lookup_external.
function fpwas_roster_db_open_ro($path) {
    $ext = new PDO('sqlite:' . $path);
    $ext->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $ext->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $ext->exec('PRAGMA query_only = ON');
    return $ext;
}

// Normalise a callsign as stored in the MAIN database.
// The main DB marks Silent Keys in the callsign itself,
// e.g. "N9KH (SK)", "K1TXU(SK)", "AK9N(sk)" - there is no
// separate SK column. Returns array($callsign, $isSk).
function fpwas_roster_external_callsign($call) {
    $call = strtoupper(trim((string)$call));
    $isSk = (bool)preg_match('/\(\s*SK\s*\)/i', $call);
    $call = preg_replace('/\s*\(\s*SK\s*\)\s*/i', '', $call);
    $call = fpwas_normalise_callsign($call); // strips a trailing /SK too
    if (substr($call, -3) === '/SK') {
        $isSk = true;
        $call = substr($call, 0, -3);
    }
    return array($call, $isSk);
}

// Read one member from the club's MAIN database (external
// SQLite file), read-only. Only the five membership columns
// are ever selected - fpn, callsign, firstname, state,
// super. The passwd, email, phone and address columns are
// never read, and the file is never written to.
// Returns the normalised member row, or false.
function fpwas_roster_lookup_external($path, $call, $fp) {
    $fp = abs((int)$fp);
    if ($fp < 1) {
        return false;
    }
    try {
        $ext = fpwas_roster_db_open_ro($path);
        $stmt = $ext->prepare("SELECT fpn, callsign, firstname, state, super FROM members WHERE fpn = :f");
        $stmt->execute(array(':f' => $fp));
        while ($row = $stmt->fetch()) {
            list($normCall, $isSk) = fpwas_roster_external_callsign($row['callsign']);
            if ($normCall === $call) {
                return array(
                    'fpn' => (int)$row['fpn'],
                    'callsign' => $normCall,
                    'firstname' => strtoupper(trim((string)$row['firstname'])),
                    'state' => strtoupper(trim((string)$row['state'])),
                    'is_sk' => $isSk ? 1 : 0,
                    'is_admin' => ((int)$row['super'] === 1) ? 1 : 0,
                );
            }
        }
    } catch (Exception $e) {
        // The external roster is unusable (missing table,
        // bad schema, locked, ...). Return false so the
        // caller reports "not on the roster" rather than
        // crashing; the admin can check the path in
        // config.local.php. install.php validates the path
        // before saving it, so this should be rare.
        return false;
    }
    return false;
}

// The single roster lookup, used everywhere the roster is
// checked (request-password matching, SK refusal, FP#
// validation). It reads from whichever roster source is
// configured:
//   - FPWAS_ROSTER_DB_PATH set and readable: the club's MAIN
//     member database (fpqrp.sqlite3), opened READ-ONLY.
//     That file is then the roster of record - a pair not
//     in it is not a member, and the local table is NOT
//     consulted (a stale local row must not admit someone
//     the main DB no longer lists).
//   - Otherwise: the local members table, seeded from
//     members.csv by install.php.
// Returns array(fpn, callsign, firstname, state, is_sk,
// is_admin) or false. The callsign is normalised and the FP
// number is compared by absolute value (the roster holds
// the positive integer; a stored FP number is negative).
function fpwas_roster_lookup(PDO $pdo, $call, $fp) {
    $call = fpwas_normalise_callsign($call);
    $fp = abs((int)$fp);
    if ($fp < 1) {
        return false;
    }
    $ext = fpwas_roster_db_path();
    if ($ext !== '') {
        return fpwas_roster_lookup_external($ext, $call, $fp);
    }
    $m = fpwas_lookup_member($pdo, $call, $fp);
    if (!$m) {
        return false;
    }
    return array(
        'fpn' => (int)$m['fpn'],
        'callsign' => $m['callsign'],
        'firstname' => $m['firstname'],
        'state' => $m['state'],
        'is_sk' => (int)$m['is_sk'],
        'is_admin' => (int)$m['is_admin'],
    );
}

// Look a member up by callsign ALONE (no FP number).
// Used by Javelina registration (v4.4): a callsign the
// roster holds belongs to a member, so it cannot register
// as a Javelina - it must register with its FP number.
// Returns the normalised member row, or false. When the
// callsign is held by more than one member (reissued
// calls, e.g. K1TXU), a living member is returned in
// preference to a Silent Key. Reads from the same roster
// source as fpwas_roster_lookup (main database read-only,
// or the local members table).
function fpwas_roster_lookup_callsign(PDO $pdo, $call) {
    $call = fpwas_normalise_callsign($call);
    if ($call === '') {
        return false;
    }
    $ext = fpwas_roster_db_path();
    if ($ext !== '') {
        try {
            $db = fpwas_roster_db_open_ro($ext);
            // The main DB stores SKs as "N9KH (SK)", so an
            // exact match on the callsign column never finds
            // them: match on the callsign prefix and compare
            // the normalised callsign in PHP.
            $stmt = $db->prepare("SELECT fpn, callsign, firstname, state, super FROM members WHERE callsign LIKE :c");
            $stmt->execute(array(':c' => $call . '%'));
            $skRow = false;
            while ($row = $stmt->fetch()) {
                list($normCall, $isSk) = fpwas_roster_external_callsign($row['callsign']);
                if ($normCall !== $call) {
                    continue;
                }
                $member = array(
                    'fpn' => (int)$row['fpn'],
                    'callsign' => $normCall,
                    'firstname' => strtoupper(trim((string)$row['firstname'])),
                    'state' => strtoupper(trim((string)$row['state'])),
                    'is_sk' => $isSk ? 1 : 0,
                    'is_admin' => ((int)$row['super'] === 1) ? 1 : 0,
                );
                if (!$isSk) {
                    return $member; // living member: prefer it
                }
                if (!$skRow) {
                    $skRow = $member;
                }
            }
            return $skRow;
        } catch (Exception $e) {
            return false;
        }
    }
    $stmt = $pdo->prepare("SELECT * FROM members WHERE callsign = :c ORDER BY is_sk ASC");
    $stmt->execute(array(':c' => $call));
    $m = $stmt->fetch();
    if (!$m) {
        return false;
    }
    return array(
        'fpn' => (int)$m['fpn'],
        'callsign' => $m['callsign'],
        'firstname' => $m['firstname'],
        'state' => $m['state'],
        'is_sk' => (int)$m['is_sk'],
        'is_admin' => (int)$m['is_admin'],
    );
}

// All award accounts holding one callsign (a reissued call
// can hold two - one per FP number). Login tries each until
// a password matches.
function fpwas_find_users_by_call(PDO $pdo, $call) {
    $stmt = $pdo->prepare("SELECT * FROM users WHERE callsign = :c ORDER BY fp_number ASC");
    $stmt->execute(array(':c' => $call));
    return $stmt->fetchAll();
}

// Does this string look like a callsign? Shared by the
// account forms and the QSO validator.
function fpwas_valid_callsign($call) {
    return (bool)preg_match('/^[A-Z0-9]{1,3}[0-9][A-Z0-9]{0,3}(\/[A-Z0-9]{1,4})?$/', $call);
}

// Notify the admins that a member has applied for the award.
// Best effort: a mail failure (or the mail log) must never
// lose the application - the pending listing on admin.php
// is the record of truth. Returns the number of addresses
// the message was handed to.
function fpwas_notify_admins(PDO $pdo, $app) {
    $emails = unserialize(FPWAS_ADMIN_EMAILS);
    if (!is_array($emails) || empty($emails)) {
        return 0;
    }
    $subject = 'WAS award application: ' . $app['applicant_call'] . ' (FP#' . fpwas_fmt_fp($app['applicant_fpn']) . ')';
    $body = "A Flying Pigs member has applied for the Worked All States Award.\n\n"
        . 'Callsign: ' . $app['applicant_call'] . "\n"
        . 'Name: ' . $app['applicant_name'] . "\n"
        . 'FP#: ' . fpwas_fmt_fp($app['applicant_fpn']) . "\n"
        . 'Applied: ' . gmdate('Y-m-d H:i', (int)$app['applied_at']) . " UTC\n\n"
        . "Review the 50-state log and approve or reject it here:\n"
        . fpwas_base_url() . "/admin.php\n";
    $sent = 0;
    foreach ($emails as $to) {
        $to = trim((string)$to);
        if ($to === '' || strpos($to, '@') === false) {
            continue;
        }
        try {
            if (fpwas_mail($to, $subject, $body)) {
                $sent++;
            }
        } catch (Exception $e) {
            // Never let a mail failure break the application.
        }
    }
    return $sent;
}

// Is this callsign + FP number on the admin list in config.php?
// FPWAS_ADMINS holds the positive roster numbers; a stored or
// session FP number is negative, so the comparison uses ABS().
function fpwas_is_admin_pair($call, $fp) {
    $admins = unserialize(FPWAS_ADMINS);
    foreach ($admins as $pair) {
        if (strtoupper($pair[0]) === strtoupper($call) && abs((int)$pair[1]) === abs((int)$fp)) {
            return true;
        }
    }
    return false;
}

// Next certificate number (WAS-001, WAS-002, ...), computed
// inside the caller's transaction so two approvals cannot
// take the same number.
function fpwas_next_cert_number(PDO $pdo) {
    $max = $pdo->query(
        "SELECT MAX(CAST(SUBSTR(cert_number, " . (strlen(FPWAS_CERT_PREFIX) + 1) . ") AS INTEGER))
         FROM applications WHERE status = 'approved'"
    )->fetchColumn();
    $n = ($max === null || $max === false) ? 0 : (int)$max;
    return FPWAS_CERT_PREFIX . str_pad($n + 1, 3, '0', STR_PAD_LEFT);
}

function fpwas_esc($s) {
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}
