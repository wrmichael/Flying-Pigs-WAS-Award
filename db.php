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
    // station with no FP number): it is logged, but it does
    // not count toward Worked All States.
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
    //   state => {qso_id, call, date, utc, mode, conf}
    // recorded at apply time so the admin reviews exactly what
    // was submitted, even if the log changes afterwards.
    // status: pending | approved | rejected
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
    // of an SPC. Like WAS, a DX QSO counts only when the other
    // station has an FP number; a Javelina (no FP#) is logged
    // but does not count. The award counts DISTINCT countries
    // worked. Levels and their names are config constants
    // (FPWAS_DX_LEVELS in config.php) - approved by the
    // club leaders (N8IE, KB9BVN, W0EB) on 2026-12-04.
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
    //   country => {qso_id, call, date, utc, mode, conf}
    // recorded at apply time, exactly like the WAS snapshot.
    // level is the threshold applied for (e.g. 10) and
    // level_name its name (e.g. "Piglet"). status: pending |
    // approved | rejected. cert_number is DX-001, DX-002, ...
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

    // Self-contained award accounts (v2). A member requests
    // access with callsign + FP number + email; the system
    // emails them a random password and stores ONLY its
    // password_hash() here. The email is user-supplied (the
    // roster has no emails); the FP number is the membership
    // check. A callsign can legitimately hold two accounts
    // (reissued calls, e.g. K1TXU), so the unique key is the
    // callsign + FP number pair, and login tries each account
    // holding that callsign until a password matches.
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

// Worked states for one member, from their log.
// A state counts when there is a logged QSO with that SPC and
// an FP number present. A QSO with no FP number is a Javelina
// (the club's term for a station with no FP number): it is
// logged, but it does not count. The Conf checkbox is recorded
// and shown but does not gate the count; the admin is the
// final check.
// Returns array state => qso row (the earliest qualifying QSO
// for that state, so the grid shows who worked it first).
function fpwas_worked_states(PDO $pdo, $ownerCall, $ownerFpn) {
    $states = fpwas_us_states();
    $stmt = $pdo->prepare(
        "SELECT * FROM qsos WHERE owner_call = :c AND owner_fpn = :f
         ORDER BY qso_date ASC, utc ASC, id ASC"
    );
    $stmt->execute(array(':c' => $ownerCall, ':f' => (int)$ownerFpn));
    $worked = array();
    while ($row = $stmt->fetch()) {
        if (trim((string)$row['fp']) === '') {
            continue; // Javelina QSO: logged, but does not count
        }
        $spc = fpwas_canonical_spc($row['spc']);
        if (!isset($states[$spc])) {
            continue;
        }
        if (!isset($worked[$spc])) {
            $row['spc_canonical'] = $spc;
            $worked[$spc] = $row;
        }
    }
    return $worked;
}

// States where the member has only Javelina QSOs logged - a
// QSO with no FP number, for a countable SPC, and no counting
// QSO for that state. These states still show as missing, so
// the UI can say plainly why: the only QSO logged there is a
// Javelina, and a Javelina does not count.
// Returns array state => earliest Javelina QSO row.
function fpwas_javelina_states(PDO $pdo, $ownerCall, $ownerFpn) {
    $states = fpwas_us_states();
    $worked = fpwas_worked_states($pdo, $ownerCall, $ownerFpn);
    $stmt = $pdo->prepare(
        "SELECT * FROM qsos WHERE owner_call = :c AND owner_fpn = :f
         ORDER BY qso_date ASC, utc ASC, id ASC"
    );
    $stmt->execute(array(':c' => $ownerCall, ':f' => (int)$ownerFpn));
    $jav = array();
    while ($row = $stmt->fetch()) {
        if (trim((string)$row['fp']) !== '') {
            continue; // has an FP number: not a Javelina
        }
        $spc = fpwas_canonical_spc($row['spc']);
        if (!isset($states[$spc]) || isset($worked[$spc])) {
            continue; // not a state, or the state already counts
        }
        if (!isset($jav[$spc])) {
            $row['spc_canonical'] = $spc;
            $jav[$spc] = $row;
        }
    }
    return $jav;
}

// Per-state progress summary for one member.
// Returns array state code => array(
//   'status' => 'missing' | 'worked' | 'confirmed' | 'javelina',
//   'qso'    => earliest qualifying QSO row, or null,
//   'javelina_qso' => earliest Javelina QSO row for the state, or null,
//   'any_confirmed' => 1 when any qualifying QSO for the
//     state is marked Confirmed, else 0).
// A state is 'confirmed' when any qualifying QSO for it is
// confirmed; 'worked' when it has a qualifying QSO but none
// confirmed. A QSO qualifies when it has that SPC and an FP
// number. A state is 'javelina' when it has no qualifying QSO
// but does have a Javelina QSO logged - a QSO with no FP
// number. A Javelina is logged, but it does not count, so a
// 'javelina' state is still needed. DC is folded into MD.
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
    while ($row = $stmt->fetch()) {
        $spc = fpwas_canonical_spc($row['spc']);
        if (!isset($states[$spc])) {
            continue;
        }
        if (trim((string)$row['fp']) === '') {
            // Javelina QSO: logged, but does not count. Remember
            // it so the UI can say why this state is still needed.
            if ($summary[$spc]['javelina_qso'] === null) {
                $row['spc_canonical'] = $spc;
                $summary[$spc]['javelina_qso'] = $row;
            }
            continue;
        }
        if ($summary[$spc]['qso'] === null) {
            $row['spc_canonical'] = $spc;
            $summary[$spc]['qso'] = $row;
        }
        if ((int)$row['confirmed'] === 1) {
            $summary[$spc]['any_confirmed'] = 1;
        }
    }
    foreach ($summary as $code => &$s) {
        if ($s['qso'] !== null) {
            $s['status'] = $s['any_confirmed'] ? 'confirmed' : 'worked';
        } elseif ($s['javelina_qso'] !== null) {
            $s['status'] = 'javelina';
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

// Countries worked (with an FP number) for one member, from
// their DX log. A DX QSO counts only when the other station
// has an FP number; a Javelina (no FP#) is logged but does
// not count. Returns array country-key => earliest qualifying
// QSO row (the row carries 'country_key' and 'country' as
// first logged, so the UI shows who worked it first).
function fpwas_dx_worked_countries(PDO $pdo, $ownerCall, $ownerFpn) {
    $stmt = $pdo->prepare(
        "SELECT * FROM dx_qsos WHERE owner_call = :c AND owner_fpn = :f
         ORDER BY qso_date ASC, utc ASC, id ASC"
    );
    $stmt->execute(array(':c' => $ownerCall, ':f' => (int)$ownerFpn));
    $worked = array();
    while ($row = $stmt->fetch()) {
        if (trim((string)$row['fp']) === '') {
            continue; // Javelina QSO: logged, but does not count
        }
        $key = fpwas_dx_norm_country($row['country']);
        if ($key === '' || isset($worked[$key])) {
            continue;
        }
        $row['country_key'] = $key;
        $worked[$key] = $row;
    }
    return $worked;
}

// Countries where the member has only Javelina DX QSOs
// logged - no counting QSO for that country. These countries
// still do not count, so the UI can say plainly why.
// Returns array country-key => earliest Javelina QSO row.
function fpwas_dx_javelina_countries(PDO $pdo, $ownerCall, $ownerFpn) {
    $worked = fpwas_dx_worked_countries($pdo, $ownerCall, $ownerFpn);
    $stmt = $pdo->prepare(
        "SELECT * FROM dx_qsos WHERE owner_call = :c AND owner_fpn = :f
         ORDER BY qso_date ASC, utc ASC, id ASC"
    );
    $stmt->execute(array(':c' => $ownerCall, ':f' => (int)$ownerFpn));
    $jav = array();
    while ($row = $stmt->fetch()) {
        if (trim((string)$row['fp']) !== '') {
            continue; // has an FP number: not a Javelina
        }
        $key = fpwas_dx_norm_country($row['country']);
        if ($key === '' || isset($worked[$key]) || isset($jav[$key])) {
            continue;
        }
        $row['country_key'] = $key;
        $jav[$key] = $row;
    }
    return $jav;
}

// Per-country DX progress summary for one member.
// Returns array country-key => array(
//   'status' => 'worked' | 'confirmed' | 'javelina',
//   'country' => display name (first logged),
//   'qso'    => earliest qualifying QSO row, or null,
//   'javelina_qso' => earliest Javelina QSO row, or null,
//   'any_confirmed' => 1 when any qualifying QSO for the
//     country is marked Confirmed, else 0).
// A country is 'confirmed' when any qualifying QSO for it is
// confirmed; 'worked' when it has a qualifying QSO but none
// confirmed. A country is 'javelina' when it has no qualifying
// QSO but does have a Javelina QSO logged.
function fpwas_dx_summary(PDO $pdo, $ownerCall, $ownerFpn) {
    $summary = array();
    $stmt = $pdo->prepare(
        "SELECT * FROM dx_qsos WHERE owner_call = :c AND owner_fpn = :f
         ORDER BY qso_date ASC, utc ASC, id ASC"
    );
    $stmt->execute(array(':c' => $ownerCall, ':f' => (int)$ownerFpn));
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
        if (trim((string)$row['fp']) === '') {
            if ($summary[$key]['javelina_qso'] === null) {
                $row['country_key'] = $key;
                $summary[$key]['javelina_qso'] = $row;
            }
            continue;
        }
        if ($summary[$key]['qso'] === null) {
            $row['country_key'] = $key;
            $summary[$key]['qso'] = $row;
        }
        if ((int)$row['confirmed'] === 1) {
            $summary[$key]['any_confirmed'] = 1;
        }
    }
    foreach ($summary as $key => &$s) {
        if ($s['qso'] !== null) {
            $s['status'] = $s['any_confirmed'] ? 'confirmed' : 'worked';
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
