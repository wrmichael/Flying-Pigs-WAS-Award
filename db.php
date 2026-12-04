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

// Look a member up by callsign + FP number (the pair). Returns
// the member row, or false when the pair is not on the roster.
function fpwas_lookup_member(PDO $pdo, $call, $fp) {
    $stmt = $pdo->prepare("SELECT * FROM members WHERE callsign = :c AND fpn = :f");
    $stmt->execute(array(':c' => $call, ':f' => (int)$fp));
    return $stmt->fetch();
}

// Award account for one callsign + FP number pair, or false.
function fpwas_find_user(PDO $pdo, $call, $fp) {
    $stmt = $pdo->prepare("SELECT * FROM users WHERE callsign = :c AND fp_number = :f");
    $stmt->execute(array(':c' => $call, ':f' => (int)$fp));
    return $stmt->fetch();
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
    $subject = 'WAS award application: ' . $app['applicant_call'] . ' (FP#' . (int)$app['applicant_fpn'] . ')';
    $body = "A Flying Pigs member has applied for the Worked All States Award.\n\n"
        . 'Callsign: ' . $app['applicant_call'] . "\n"
        . 'Name: ' . $app['applicant_name'] . "\n"
        . 'FP#: ' . (int)$app['applicant_fpn'] . "\n"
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
function fpwas_is_admin_pair($call, $fp) {
    $admins = unserialize(FPWAS_ADMINS);
    foreach ($admins as $pair) {
        if (strtoupper($pair[0]) === strtoupper($call) && (int)$pair[1] === (int)$fp) {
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
