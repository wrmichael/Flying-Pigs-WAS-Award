<?php
// ============================================================
// Flying Pigs WAS Award - member logbook + progress (v4)
// Top-level tabs: WAS Award (logbook + US map/summary +
// apply + holders), DX Award (DX log + world map + apply),
// ADIF Import / Export. Login is callsign + password. The
// password is emailed to the member when they request access
// (callsign + FP number + email, checked against the roster);
// only its password_hash() is stored. See auth.php.
// ============================================================
require_once __DIR__ . '/auth.php';
fpwas_session_start(); // shared session (single sign-on with the chat)
fpwas_sso_adopt();     // adopt a login made on the chat
require_once __DIR__ . '/adif.php';
require_once __DIR__ . '/qrz.php';
require_once __DIR__ . '/usmap.php';
require_once __DIR__ . '/worldmap.php';

$pdo = fpwas_db();
$states = fpwas_us_states();
$modes = array('CW', 'SSB', 'AM', 'Digital');
$bands = fpwas_bands(); // v4.5: Band is the required field, frequency optional
$errors = array();
$notice = '';

// Validate one QSO's fields. Returns array($clean, $errors).
function fpwas_validate_qso($in) {
    global $states, $modes;
    $errs = array();
    $c = array();

    $c['callsign'] = fpwas_normalise_callsign(isset($in['callsign']) ? $in['callsign'] : '');
    if ($c['callsign'] === '' || !fpwas_valid_callsign($c['callsign'])) {
        $errs[] = 'Callsign does not look like a valid callsign.';
    }
    $c['qso_date'] = trim(isset($in['qso_date']) ? $in['qso_date'] : '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $c['qso_date'])) {
        $errs[] = 'Date must be YYYY-MM-DD.';
    } else {
        list($y, $m, $d) = explode('-', $c['qso_date']);
        if (!checkdate((int)$m, (int)$d, (int)$y)) {
            $errs[] = 'Date is not a real calendar date.';
        } elseif ($c['qso_date'] > date('Y-m-d')) {
            $errs[] = 'Date cannot be in the future.';
        }
    }
    $c['utc'] = preg_replace('/\D/', '', isset($in['utc']) ? $in['utc'] : '');
    if (!preg_match('/^\d{4}$/', $c['utc']) || (int)substr($c['utc'], 0, 2) > 23 || (int)substr($c['utc'], 2, 2) > 59) {
        $errs[] = 'UTC must be a 4-digit time, 0000-2359.';
    }
    foreach (array('rst_sent', 'rst_rcvd') as $f) {
        $c[$f] = preg_replace('/\D/', '', isset($in[$f]) ? $in[$f] : '');
        if (!preg_match('/^[1-5][1-9][1-9]$/', $c[$f])) {
            $errs[] = ($f === 'rst_sent' ? 'Sent RST' : 'Rcvd RST') . ' must be 3 digits, e.g. 599.';
        }
    }
    // v4.5: Band is required, exact frequency is optional.
    // An explicit band wins over the frequency: when both
    // are given and they disagree, the band stands (the
    // frequency is only a hint). When no band is given, it
    // is worked out from the frequency. When neither is
    // given, the record is rejected.
    $c['khz'] = trim(isset($in['khz']) ? $in['khz'] : '');
    $khzBad = false;
    if ($c['khz'] !== '' && (!is_numeric($c['khz']) || (float)$c['khz'] < 1000 || (float)$c['khz'] > 60000)) {
        $errs[] = 'Frequency must be between 1000 and 60000 kHz, or left blank.';
        $khzBad = true;
    }
    $c['band'] = fpwas_normalise_band(isset($in['band']) ? $in['band'] : '');
    if ($c['band'] === '' && !$khzBad) {
        $c['band'] = fpwas_band_from_khz($c['khz']);
    }
    if ($c['band'] === '' && !$khzBad) {
        if ($c['khz'] !== '') {
            $errs[] = 'Frequency is outside the recognised bands (160m-6m) - pick the band instead.';
        } else {
            $errs[] = 'Band is required - pick a band (160M, 80M, 40M, 20M, ...) or enter a frequency the band can be worked out from.';
        }
    }
    $c['mode'] = strtoupper(trim(isset($in['mode']) ? $in['mode'] : ''));
    // 'Digital' is the only mode with a lower-case letter; strtoupper
    // above turns it into 'DIGITAL', so map it back before the check.
    if ($c['mode'] === 'DIGITAL') {
        $c['mode'] = 'Digital';
    }
    if (!in_array($c['mode'], $modes, true)) {
        $errs[] = 'Mode must be CW, SSB, AM or Digital.';
    }
    $c['name'] = strtoupper(trim(isset($in['name']) ? $in['name'] : ''));
    if (strlen($c['name']) > FPWAS_MAX_NAME_CHARS) {
        $errs[] = 'Name is too long.';
    }
    $c['spc'] = strtoupper(trim(isset($in['spc']) ? $in['spc'] : ''));
    if (!preg_match('/^[A-Z]{2}$/', $c['spc']) || (!isset($states[$c['spc']]) && $c['spc'] !== 'DC')) {
        $errs[] = 'SPC must be a 2-letter US state code (DC counts as MD).';
    }
    $c['fp'] = fpwas_parse_fp(isset($in['fp']) ? $in['fp'] : '');
    // fp is stored NEGATIVE, so the range check uses ABS().
    if ($c['fp'] !== '' && (abs((int)$c['fp']) < 1 || abs((int)$c['fp']) > 99999)) {
        $errs[] = 'FP# must be between 1 and 99999, or left blank.';
    }
    $c['comment'] = trim(isset($in['comment']) ? $in['comment'] : '');
    if (strlen($c['comment']) > FPWAS_MAX_COMMENT_CHARS) {
        $errs[] = 'Comment is too long.';
    }
    $c['confirmed'] = !empty($in['confirmed']) ? 1 : 0;
    return array($c, $errs);
}

// Validate one DX QSO's fields. Returns array($clean, $errors).
// Same fields as a WAS QSO, but the station's location is a
// free-text Country (DX = outside the US and Canada) instead
// of an SPC. The FP number is parsed the same way - an
// optional leading "-" and an optional "FP#" prefix.
function fpwas_validate_dx_qso($in) {
    global $modes;
    $errs = array();
    $c = array();

    $c['callsign'] = fpwas_normalise_callsign(isset($in['callsign']) ? $in['callsign'] : '');
    if ($c['callsign'] === '' || !fpwas_valid_callsign($c['callsign'])) {
        $errs[] = 'Callsign does not look like a valid callsign.';
    }
    $c['qso_date'] = trim(isset($in['qso_date']) ? $in['qso_date'] : '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $c['qso_date'])) {
        $errs[] = 'Date must be YYYY-MM-DD.';
    } else {
        list($y, $m, $d) = explode('-', $c['qso_date']);
        if (!checkdate((int)$m, (int)$d, (int)$y)) {
            $errs[] = 'Date is not a real calendar date.';
        } elseif ($c['qso_date'] > date('Y-m-d')) {
            $errs[] = 'Date cannot be in the future.';
        }
    }
    $c['utc'] = preg_replace('/\D/', '', isset($in['utc']) ? $in['utc'] : '');
    if (!preg_match('/^\d{4}$/', $c['utc']) || (int)substr($c['utc'], 0, 2) > 23 || (int)substr($c['utc'], 2, 2) > 59) {
        $errs[] = 'UTC must be a 4-digit time, 0000-2359.';
    }
    foreach (array('rst_sent', 'rst_rcvd') as $f) {
        $c[$f] = preg_replace('/\D/', '', isset($in[$f]) ? $in[$f] : '');
        if (!preg_match('/^[1-5][1-9][1-9]$/', $c[$f])) {
            $errs[] = ($f === 'rst_sent' ? 'Sent RST' : 'Rcvd RST') . ' must be 3 digits, e.g. 599.';
        }
    }
    // v4.5: Band is required, exact frequency is optional.
    // An explicit band wins over the frequency: when both
    // are given and they disagree, the band stands (the
    // frequency is only a hint). When no band is given, it
    // is worked out from the frequency. When neither is
    // given, the record is rejected.
    $c['khz'] = trim(isset($in['khz']) ? $in['khz'] : '');
    $khzBad = false;
    if ($c['khz'] !== '' && (!is_numeric($c['khz']) || (float)$c['khz'] < 1000 || (float)$c['khz'] > 60000)) {
        $errs[] = 'Frequency must be between 1000 and 60000 kHz, or left blank.';
        $khzBad = true;
    }
    $c['band'] = fpwas_normalise_band(isset($in['band']) ? $in['band'] : '');
    if ($c['band'] === '' && !$khzBad) {
        $c['band'] = fpwas_band_from_khz($c['khz']);
    }
    if ($c['band'] === '' && !$khzBad) {
        if ($c['khz'] !== '') {
            $errs[] = 'Frequency is outside the recognised bands (160m-6m) - pick the band instead.';
        } else {
            $errs[] = 'Band is required - pick a band (160M, 80M, 40M, 20M, ...) or enter a frequency the band can be worked out from.';
        }
    }
    $c['mode'] = strtoupper(trim(isset($in['mode']) ? $in['mode'] : ''));
    if ($c['mode'] === 'DIGITAL') {
        $c['mode'] = 'Digital';
    }
    if (!in_array($c['mode'], $modes, true)) {
        $errs[] = 'Mode must be CW, SSB, AM or Digital.';
    }
    $c['name'] = strtoupper(trim(isset($in['name']) ? $in['name'] : ''));
    if (strlen($c['name']) > FPWAS_MAX_NAME_CHARS) {
        $errs[] = 'Name is too long.';
    }
    $c['country'] = trim(isset($in['country']) ? $in['country'] : '');
    if ($c['country'] === '') {
        $errs[] = 'Country is required - DX means a station outside the US and Canada.';
    } elseif (strlen($c['country']) > FPWAS_DX_MAX_COUNTRY_CHARS) {
        $errs[] = 'Country is too long.';
    }
    $c['fp'] = fpwas_parse_fp(isset($in['fp']) ? $in['fp'] : '');
    // fp is stored NEGATIVE, so the range check uses ABS().
    if ($c['fp'] !== '' && (abs((int)$c['fp']) < 1 || abs((int)$c['fp']) > 99999)) {
        $errs[] = 'FP# must be between 1 and 99999, or left blank.';
    }
    $c['comment'] = trim(isset($in['comment']) ? $in['comment'] : '');
    if (strlen($c['comment']) > FPWAS_MAX_COMMENT_CHARS) {
        $errs[] = 'Comment is too long.';
    }
    $c['confirmed'] = !empty($in['confirmed']) ? 1 : 0;
    return array($c, $errs);
}

// Insert one validated QSO for the logged-in member.
function fpwas_insert_qso(PDO $pdo, $me, $c) {
    $now = time();
    $stmt = $pdo->prepare(
        "INSERT INTO qsos (owner_call, owner_fpn, callsign, qso_date, utc, rst_sent, rst_rcvd, khz, band, mode, name, spc, fp, comment, confirmed, created_at, updated_at)
         VALUES (:oc, :of, :call, :d, :u, :rs, :rr, :khz, :band, :mode, :name, :spc, :fp, :com, :conf, :now, :now)"
    );
    $stmt->execute(array(
        ':oc' => $me['call'], ':of' => $me['fpn'], ':call' => $c['callsign'],
        ':d' => $c['qso_date'], ':u' => $c['utc'], ':rs' => $c['rst_sent'],
        ':rr' => $c['rst_rcvd'], ':khz' => $c['khz'], ':band' => $c['band'], ':mode' => $c['mode'],
        ':name' => $c['name'], ':spc' => $c['spc'], ':fp' => $c['fp'],
        ':com' => $c['comment'], ':conf' => $c['confirmed'], ':now' => $now,
    ));
    return (int)$pdo->lastInsertId();
}

// Insert one validated DX QSO for the logged-in member.
function fpwas_insert_dx_qso(PDO $pdo, $me, $c) {
    $now = time();
    $stmt = $pdo->prepare(
        "INSERT INTO dx_qsos (owner_call, owner_fpn, callsign, qso_date, utc, rst_sent, rst_rcvd, khz, band, mode, name, country, fp, comment, confirmed, created_at, updated_at)
         VALUES (:oc, :of, :call, :d, :u, :rs, :rr, :khz, :band, :mode, :name, :country, :fp, :com, :conf, :now, :now)"
    );
    $stmt->execute(array(
        ':oc' => $me['call'], ':of' => $me['fpn'], ':call' => $c['callsign'],
        ':d' => $c['qso_date'], ':u' => $c['utc'], ':rs' => $c['rst_sent'],
        ':rr' => $c['rst_rcvd'], ':khz' => $c['khz'], ':band' => $c['band'], ':mode' => $c['mode'],
        ':name' => $c['name'], ':country' => $c['country'], ':fp' => $c['fp'],
        ':com' => $c['comment'], ':conf' => $c['confirmed'], ':now' => $now,
    ));
    return (int)$pdo->lastInsertId();
}

// ---------------- POST actions ----------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Account actions first (login, logout, request password,
    // forgot password). Login/logout redirect and exit.
    list($authErrs, $authNotice) = fpwas_auth_post($pdo, 'index.php');
    $errors = array_merge($errors, $authErrs);
    if ($authNotice !== '') {
        $notice = $authNotice;
    }

    $action = isset($_POST['action']) ? $_POST['action'] : '';

    if (fpwas_logged_in() && $action === 'add') {
        // QRZ (v4.6): a blank SPC is filled from the cache or QRZ
        // before validation. A STATE typed in is never looked up.
        $in = $_POST;
        fpwas_qrz_fill_qso($pdo, $in, false);
        list($c, $errs) = fpwas_validate_qso($in);
        $errors = array_merge($errors, $errs);
        if (empty($errs)) {
            fpwas_insert_qso($pdo, fpwas_me(), $c);
            $notice = 'QSO with ' . $c['callsign'] . ' added.';
            header('Location: index.php?notice=' . urlencode($notice));
            exit;
        }
    } elseif (fpwas_logged_in() && $action === 'edit_save') {
        $id = (int)(isset($_POST['id']) ? $_POST['id'] : 0);
        $me = fpwas_me();
        $own = $pdo->prepare("SELECT id FROM qsos WHERE id = :id AND owner_call = :c AND owner_fpn = :f");
        $own->execute(array(':id' => $id, ':c' => $me['call'], ':f' => $me['fpn']));
        if (!$own->fetch()) {
            $errors[] = 'That QSO is not yours to edit.';
        } else {
            // QRZ (v4.6): a blank SPC is filled from the cache or
            // QRZ before validation, as in the add handler above.
            $in = $_POST;
            fpwas_qrz_fill_qso($pdo, $in, false);
            list($c, $errs) = fpwas_validate_qso($in);
            $errors = array_merge($errors, $errs);
            if (empty($errs)) {
                $stmt = $pdo->prepare(
                    "UPDATE qsos SET callsign = :call, qso_date = :d, utc = :u, rst_sent = :rs,
                     rst_rcvd = :rr, khz = :khz, band = :band, mode = :mode, name = :name, spc = :spc,
                     fp = :fp, comment = :com, confirmed = :conf, updated_at = :now WHERE id = :id"
                );
                $stmt->execute(array(
                    ':call' => $c['callsign'], ':d' => $c['qso_date'], ':u' => $c['utc'],
                    ':rs' => $c['rst_sent'], ':rr' => $c['rst_rcvd'], ':khz' => $c['khz'],
                    ':mode' => $c['mode'], ':name' => $c['name'], ':spc' => $c['spc'],
                    ':fp' => $c['fp'], ':com' => $c['comment'], ':conf' => $c['confirmed'],
                    ':now' => time(), ':id' => $id, ':band' => $c['band'],
                ));
                header('Location: index.php?notice=' . urlencode('QSO updated.'));
                exit;
            }
        }
    } elseif (fpwas_logged_in() && $action === 'delete') {
        $id = (int)(isset($_POST['id']) ? $_POST['id'] : 0);
        $me = fpwas_me();
        $stmt = $pdo->prepare("DELETE FROM qsos WHERE id = :id AND owner_call = :c AND owner_fpn = :f");
        $stmt->execute(array(':id' => $id, ':c' => $me['call'], ':f' => $me['fpn']));
        header('Location: index.php?notice=' . urlencode('QSO deleted.'));
        exit;
    } elseif (fpwas_logged_in() && $action === 'delete_all') {
        // Mass delete: every WAS QSO owned by the logged-in
        // member only. Never touches another member's rows,
        // and never touches applications or certificates.
        $me = fpwas_me();
        $stmt = $pdo->prepare("DELETE FROM qsos WHERE owner_call = :c AND owner_fpn = :f");
        $stmt->execute(array(':c' => $me['call'], ':f' => $me['fpn']));
        header('Location: index.php?notice=' . urlencode('All your WAS QSOs have been deleted.'));
        exit;
    } elseif (fpwas_logged_in() && $action === 'conf') {
        $id = (int)(isset($_POST['id']) ? $_POST['id'] : 0);
        $conf = !empty($_POST['confirmed']) ? 1 : 0;
        $me = fpwas_me();
        $stmt = $pdo->prepare("UPDATE qsos SET confirmed = :conf, updated_at = :now WHERE id = :id AND owner_call = :c AND owner_fpn = :f");
        $stmt->execute(array(':conf' => $conf, ':now' => time(), ':id' => $id, ':c' => $me['call'], ':f' => $me['fpn']));
        header('Location: index.php');
        exit;
    } elseif (fpwas_logged_in() && $action === 'import_adif') {
        $me = fpwas_me();
        $result = array(
            'total' => 0, 'imported' => array(), 'duplicates' => array(),
            'invalid' => array(), 'missing_fp' => array(), 'qrz_filled' => 0, 'error' => '',
        );
        if (!isset($_FILES['adif']) || !is_array($_FILES['adif']) || $_FILES['adif']['error'] !== UPLOAD_ERR_OK) {
            $result['error'] = 'No ADIF file was uploaded. Choose a .adi file and try again.';
        } elseif ($_FILES['adif']['size'] > 2 * 1024 * 1024) {
            $result['error'] = 'That file is over the 2 MB limit. Split it and import it in parts.';
        } else {
            $ext = strtolower(pathinfo(isset($_FILES['adif']['name']) ? $_FILES['adif']['name'] : '', PATHINFO_EXTENSION));
            if ($ext !== 'adi') {
                $result['error'] = 'That does not look like an ADIF file - it must end in .adi';
            } else {
                $text = file_get_contents($_FILES['adif']['tmp_name']);
                $records = fpwas_parse_adif($text === false ? '' : $text);
                if (count($records) > 5000) {
                    $result['error'] = 'That file has ' . count($records) . ' records - the limit is 5000 per import. Split it and try again.';
                } else {
                    $result['total'] = count($records);
                    $dup = $pdo->prepare(
                        "SELECT id FROM qsos WHERE owner_call = :oc AND owner_fpn = :of
                         AND callsign = :call AND qso_date = :d AND utc = :u LIMIT 1"
                    );
                    foreach ($records as $rec) {
                        $q = fpwas_adif_to_qso($rec);
                        $rawCall = isset($rec['CALL']) ? fpwas_normalise_callsign($rec['CALL']) : '';
                        // QRZ (v4.6): fill a missing STATE from the
                        // cache or QRZ before validation. A STATE the
                        // file gave is never looked up; when QRZ
                        // cannot fill it the record still fails with
                        // the usual SPC error below.
                        if (fpwas_qrz_fill_qso($pdo, $q, false)) { $result['qrz_filled']++; }
                        list($c, $errs) = fpwas_validate_qso($q);
                        if (!empty($errs)) {
                            $result['invalid'][] = array(
                                'call' => $rawCall !== '' ? $rawCall : '(no call)',
                                'reason' => implode('; ', $errs),
                            );
                            continue;
                        }
                        $dup->execute(array(
                            ':oc' => $me['call'], ':of' => $me['fpn'],
                            ':call' => $c['callsign'], ':d' => $c['qso_date'], ':u' => $c['utc'],
                        ));
                        if ($dup->fetch()) {
                            $result['duplicates'][] = $c['callsign'] . ' ' . $c['qso_date'] . ' ' . $c['utc'];
                            continue;
                        }
                        $id = fpwas_insert_qso($pdo, $me, $c);
                        $result['imported'][] = $id;
                        if ($c['fp'] === '') {
                            $result['missing_fp'][] = array(
                                'id' => $id, 'call' => $c['callsign'],
                                'date' => $c['qso_date'], 'spc' => $c['spc'],
                            );
                        }
                    }
                }
            }
        }
        $_SESSION['fpwas_import'] = $result;
        header('Location: index.php?subtab=adif');
        exit;
    } elseif (fpwas_logged_in() && $action === 'apply') {
        $me = fpwas_me();
        $worked = fpwas_worked_states($pdo, $me['call'], $me['fpn']);
        if (count($worked) < 50) {
            $errors[] = 'You have worked ' . count($worked) . ' of 50 states. All 50 are needed before you can apply.';
        } else {
            $existing = $pdo->prepare(
                "SELECT status FROM applications WHERE applicant_call = :c AND applicant_fpn = :f
                 AND status IN ('pending','approved') ORDER BY id DESC LIMIT 1"
            );
            $existing->execute(array(':c' => $me['call'], ':f' => $me['fpn']));
            if ($existing->fetch()) {
                $errors[] = 'You already have a pending or approved application.';
            } else {
                $snap = array();
                foreach ($worked as $st => $q) {
                    $snap[$st] = array(
                        'qso_id' => (int)$q['id'], 'call' => $q['callsign'],
                        'date' => $q['qso_date'], 'utc' => $q['utc'],
                        'mode' => $q['mode'], 'conf' => (int)$q['confirmed'],
                        'fp' => $q['fp'],
                    );
                }
                $stmt = $pdo->prepare(
                    "INSERT INTO applications (applicant_call, applicant_fpn, applicant_name, applied_at, status, snapshot)
                     VALUES (:c, :f, :n, :t, 'pending', :s)"
                );
                $stmt->execute(array(
                    ':c' => $me['call'], ':f' => $me['fpn'], ':n' => $me['name'],
                    ':t' => time(), ':s' => json_encode($snap),
                ));
                $appId = (int)$pdo->lastInsertId();
                // Notify the admins by email (best effort - a
                // mail failure must never lose the application;
                // the pending listing on admin.php is the record).
                $appRow = array(
                    'applicant_call' => $me['call'], 'applicant_fpn' => $me['fpn'],
                    'applicant_name' => $me['name'], 'applied_at' => time(),
                );
                fpwas_notify_admins($pdo, $appRow);
                header('Location: index.php?subtab=map&notice=' . urlencode('Application submitted. An admin will review it.'));
                exit;
            }
        }
    } elseif (fpwas_logged_in() && $action === 'dx_add') {
        // QRZ (v4.6): a blank Country is filled from the cache or
        // QRZ before validation. A country typed in is never looked up.
        $in = $_POST;
        fpwas_qrz_fill_qso($pdo, $in, true);
        list($c, $errs) = fpwas_validate_dx_qso($in);
        $errors = array_merge($errors, $errs);
        if (empty($errs)) {
            fpwas_insert_dx_qso($pdo, fpwas_me(), $c);
            $notice = 'DX QSO with ' . $c['callsign'] . ' (' . $c['country'] . ') added.';
            header('Location: index.php?tab=dx&notice=' . urlencode($notice));
            exit;
        }
    } elseif (fpwas_logged_in() && $action === 'dx_edit_save') {
        $id = (int)(isset($_POST['id']) ? $_POST['id'] : 0);
        $me = fpwas_me();
        $own = $pdo->prepare("SELECT id FROM dx_qsos WHERE id = :id AND owner_call = :c AND owner_fpn = :f");
        $own->execute(array(':id' => $id, ':c' => $me['call'], ':f' => $me['fpn']));
        if (!$own->fetch()) {
            $errors[] = 'That DX QSO is not yours to edit.';
        } else {
            // QRZ (v4.6): a blank Country is filled from the cache
            // or QRZ before validation, as in the dx_add handler above.
            $in = $_POST;
            fpwas_qrz_fill_qso($pdo, $in, true);
            list($c, $errs) = fpwas_validate_dx_qso($in);
            $errors = array_merge($errors, $errs);
            if (empty($errs)) {
                $stmt = $pdo->prepare(
                    "UPDATE dx_qsos SET callsign = :call, qso_date = :d, utc = :u, rst_sent = :rs,
                     rst_rcvd = :rr, khz = :khz, band = :band, mode = :mode, name = :name, country = :country,
                     fp = :fp, comment = :com, confirmed = :conf, updated_at = :now WHERE id = :id"
                );
                $stmt->execute(array(
                    ':call' => $c['callsign'], ':d' => $c['qso_date'], ':u' => $c['utc'],
                    ':rs' => $c['rst_sent'], ':rr' => $c['rst_rcvd'], ':khz' => $c['khz'],
                    ':mode' => $c['mode'], ':name' => $c['name'], ':country' => $c['country'],
                    ':fp' => $c['fp'], ':com' => $c['comment'], ':conf' => $c['confirmed'],
                    ':now' => time(), ':id' => $id, ':band' => $c['band'],
                ));
                header('Location: index.php?tab=dx&notice=' . urlencode('DX QSO updated.'));
                exit;
            }
        }
    } elseif (fpwas_logged_in() && $action === 'dx_delete') {
        $id = (int)(isset($_POST['id']) ? $_POST['id'] : 0);
        $me = fpwas_me();
        $stmt = $pdo->prepare("DELETE FROM dx_qsos WHERE id = :id AND owner_call = :c AND owner_fpn = :f");
        $stmt->execute(array(':id' => $id, ':c' => $me['call'], ':f' => $me['fpn']));
        header('Location: index.php?tab=dx&notice=' . urlencode('DX QSO deleted.'));
        exit;
    } elseif (fpwas_logged_in() && $action === 'dx_delete_all') {
        // Mass delete: every DX QSO owned by the logged-in
        // member only. Never touches another member's rows,
        // the WAS log, or applications or certificates.
        $me = fpwas_me();
        $stmt = $pdo->prepare("DELETE FROM dx_qsos WHERE owner_call = :c AND owner_fpn = :f");
        $stmt->execute(array(':c' => $me['call'], ':f' => $me['fpn']));
        header('Location: index.php?tab=dx&notice=' . urlencode('All your DX QSOs have been deleted.'));
        exit;
    } elseif (fpwas_logged_in() && $action === 'dx_conf') {
        $id = (int)(isset($_POST['id']) ? $_POST['id'] : 0);
        $conf = !empty($_POST['confirmed']) ? 1 : 0;
        $me = fpwas_me();
        $stmt = $pdo->prepare("UPDATE dx_qsos SET confirmed = :conf, updated_at = :now WHERE id = :id AND owner_call = :c AND owner_fpn = :f");
        $stmt->execute(array(':conf' => $conf, ':now' => time(), ':id' => $id, ':c' => $me['call'], ':f' => $me['fpn']));
        header('Location: index.php?tab=dx');
        exit;
    } elseif (fpwas_logged_in() && $action === 'dx_import_adif') {
        $me = fpwas_me();
        $result = array(
            'total' => 0, 'imported' => array(), 'duplicates' => array(),
            'invalid' => array(), 'missing_fp' => array(), 'qrz_filled' => 0, 'error' => '',
        );
        if (!isset($_FILES['adif']) || !is_array($_FILES['adif']) || $_FILES['adif']['error'] !== UPLOAD_ERR_OK) {
            $result['error'] = 'No ADIF file was uploaded. Choose a .adi file and try again.';
        } elseif ($_FILES['adif']['size'] > 2 * 1024 * 1024) {
            $result['error'] = 'That file is over the 2 MB limit. Split it and import it in parts.';
        } else {
            $ext = strtolower(pathinfo(isset($_FILES['adif']['name']) ? $_FILES['adif']['name'] : '', PATHINFO_EXTENSION));
            if ($ext !== 'adi') {
                $result['error'] = 'That does not look like an ADIF file - it must end in .adi';
            } else {
                $text = file_get_contents($_FILES['adif']['tmp_name']);
                $records = fpwas_parse_adif($text === false ? '' : $text);
                if (count($records) > 5000) {
                    $result['error'] = 'That file has ' . count($records) . ' records - the limit is 5000 per import. Split it and try again.';
                } else {
                    $result['total'] = count($records);
                    $dup = $pdo->prepare(
                        "SELECT id FROM dx_qsos WHERE owner_call = :oc AND owner_fpn = :of
                         AND callsign = :call AND qso_date = :d AND utc = :u LIMIT 1"
                    );
                    foreach ($records as $rec) {
                        $q = fpwas_adif_to_dx_qso($rec);
                        $rawCall = isset($rec['CALL']) ? fpwas_normalise_callsign($rec['CALL']) : '';
                        // QRZ (v4.6): fill a missing COUNTRY from the
                        // cache or QRZ before validation, as for WAS
                        // above.
                        if (fpwas_qrz_fill_qso($pdo, $q, true)) { $result['qrz_filled']++; }
                        list($c, $errs) = fpwas_validate_dx_qso($q);
                        if (!empty($errs)) {
                            $result['invalid'][] = array(
                                'call' => $rawCall !== '' ? $rawCall : '(no call)',
                                'reason' => implode('; ', $errs),
                            );
                            continue;
                        }
                        $dup->execute(array(
                            ':oc' => $me['call'], ':of' => $me['fpn'],
                            ':call' => $c['callsign'], ':d' => $c['qso_date'], ':u' => $c['utc'],
                        ));
                        if ($dup->fetch()) {
                            $result['duplicates'][] = $c['callsign'] . ' ' . $c['qso_date'] . ' ' . $c['utc'];
                            continue;
                        }
                        $id = fpwas_insert_dx_qso($pdo, $me, $c);
                        $result['imported'][] = $id;
                        if ($c['fp'] === '') {
                            $result['missing_fp'][] = array(
                                'id' => $id, 'call' => $c['callsign'],
                                'date' => $c['qso_date'], 'country' => $c['country'],
                            );
                        }
                    }
                }
            }
        }
        $_SESSION['fpwas_dx_import'] = $result;
        header('Location: index.php?tab=dx&subtab=adif');
        exit;
    } elseif (fpwas_logged_in() && $action === 'dx_apply') {
        $me = fpwas_me();
        $next = fpwas_dx_next_level($pdo, $me['call'], $me['fpn']);
        if ($next === null) {
            $errors[] = 'No DX level is ready to apply for yet - work more countries first.';
        } else {
            list($level, $levelName) = $next;
            $pend = $pdo->prepare(
                "SELECT id FROM dx_applications WHERE applicant_call = :c AND applicant_fpn = :f
                 AND status = 'pending' ORDER BY id DESC LIMIT 1"
            );
            $pend->execute(array(':c' => $me['call'], ':f' => $me['fpn']));
            if ($pend->fetch()) {
                $errors[] = 'You already have a DX application pending - wait for the admin to review it before applying for the next level.';
            } else {
                $existing = $pdo->prepare(
                    "SELECT status FROM dx_applications WHERE applicant_call = :c AND applicant_fpn = :f
                     AND level = :l AND status IN ('pending','approved') ORDER BY id DESC LIMIT 1"
                );
                $existing->execute(array(':c' => $me['call'], ':f' => $me['fpn'], ':l' => $level));
                if ($existing->fetch()) {
                    $errors[] = 'You already have a pending or approved application for the ' . $levelName . ' level.';
                } else {
                    $workedDx = fpwas_dx_worked_countries($pdo, $me['call'], $me['fpn']);
                    $snap = array();
                    foreach ($workedDx as $key => $q) {
                        $snap[$key] = array(
                            'country' => $q['country'],
                            'qso_id' => (int)$q['id'], 'call' => $q['callsign'],
                            'date' => $q['qso_date'], 'utc' => $q['utc'],
                            'mode' => $q['mode'], 'conf' => (int)$q['confirmed'],
                            'fp' => $q['fp'],
                        );
                    }
                    $stmt = $pdo->prepare(
                        "INSERT INTO dx_applications (applicant_call, applicant_fpn, applicant_name, applied_at, status, level, level_name, snapshot)
                         VALUES (:c, :f, :n, :t, 'pending', :l, :ln, :s)"
                    );
                    $stmt->execute(array(
                        ':c' => $me['call'], ':f' => $me['fpn'], ':n' => $me['name'],
                        ':t' => time(), ':l' => $level, ':ln' => $levelName,
                        ':s' => json_encode($snap),
                    ));
                    $appRow = array(
                        'applicant_call' => $me['call'], 'applicant_fpn' => $me['fpn'],
                        'applicant_name' => $me['name'], 'applied_at' => time(),
                    );
                    fpwas_notify_admins_dx($pdo, $appRow, $level, $levelName);
                    header('Location: index.php?tab=dx&subtab=map&notice=' . urlencode('DX application submitted for the ' . $levelName . ' level (' . $level . ' countries). An admin will review it.'));
                    exit;
                }
            }
        }
    }
}

if (!empty($_GET['notice'])) {
    $notice = $_GET['notice'];
}

// Active top-level tab: was (default) or dx. POST redirects
// after a DX action land on ?tab=dx so the member sees the
// result in the DX tab instead of the (default) WAS tab. A
// DX edit link forces the DX tab too.
// Active sub-tab inside each award: log (default), map or
// adif. The same sub-tab kind is shown in both awards, so a
// POST redirect can land on the right sub-tab (?subtab=adif
// after an ADIF import, ?subtab=map after applying). An edit
// link forces the logbook sub-tab, where the edit form is.
$activeTab = 'was';
if (isset($_GET['tab']) && in_array($_GET['tab'], array('was', 'dx'), true)) {
    $activeTab = $_GET['tab'];
}
if (!empty($_GET['dx_edit'])) {
    $activeTab = 'dx';
}
$activeSubtab = 'log';
if (isset($_GET['subtab']) && in_array($_GET['subtab'], array('log', 'map', 'adif'), true)) {
    $activeSubtab = $_GET['subtab'];
}
if (!empty($_GET['edit']) || !empty($_GET['dx_edit'])) {
    $activeSubtab = 'log';
}

// ADIF export (GET): the logged-in member's whole log as a
// .adi download. FP# goes into COMMENT as "FP#-1234" so it
// round-trips through the import; Conf becomes QSL_RCVD.
if (isset($_GET['action']) && $_GET['action'] === 'export_adif') {
    if (!fpwas_logged_in()) {
        header('Location: index.php');
        exit;
    }
    $me = fpwas_me();
    $stmt = $pdo->prepare(
        "SELECT * FROM qsos WHERE owner_call = :c AND owner_fpn = :f
         ORDER BY qso_date ASC, utc ASC, id ASC"
    );
    $stmt->execute(array(':c' => $me['call'], ':f' => $me['fpn']));
    $rows = $stmt->fetchAll();
    $adi = "Flying Pigs WAS Award - log export for " . $me['call'] . " (FP# " . fpwas_fmt_fp($me['fpn']) . ")\n"
        . "<ADIF_VER:5>3.1.0\n"
        . "<PROGRAMID:17>Flying Pigs WAS\n"
        . "<EOH>\n";
    foreach ($rows as $r) {
        $comment = fpwas_adif_value($r['comment']);
        if (trim((string)$r['fp']) !== '') {
            $comment = trim($comment . ($comment !== '' ? ' ' : '') . 'FP#' . fpwas_fmt_fp($r['fp']));
        }
        $fields = array(
            'CALL'     => fpwas_adif_value($r['callsign']),
            'QSO_DATE' => str_replace('-', '', $r['qso_date']),
            'TIME_ON'  => $r['utc'],
            'RST_SENT' => $r['rst_sent'],
            'RST_RCVD' => $r['rst_rcvd'],
            'MODE'     => $r['mode'],
            'NAME'     => fpwas_adif_value($r['name']),
            'STATE'    => $r['spc'],
        );
        // v4.5: Band is the required field; exact frequency is
        // optional. BAND is always written; FREQ only when a
        // frequency was logged (a blank kHz used to export as
        // FREQ 0, which is not a real frequency).
        if (trim((string)$r['band']) !== '') {
            $fields['BAND'] = $r['band'];
        }
        if (trim((string)$r['khz']) !== '' && (float)$r['khz'] > 0) {
            // Stored kHz back to MHz, decimals kept, no trailing zeros.
            $fields['FREQ'] = rtrim(rtrim(number_format((float)$r['khz'] / 1000, 4, '.', ''), '0'), '.');
        }
        if ($comment !== '') {
            $fields['COMMENT'] = $comment;
        }
        $fields['QSL_RCVD'] = ((int)$r['confirmed'] === 1) ? 'Y' : 'N';
        foreach ($fields as $k => $v) {
            $adi .= '<' . $k . ':' . strlen($v) . '>' . $v;
        }
        $adi .= "<EOR>\n";
    }
    $file = 'flying-pigs-was-' . strtolower($me['call']) . '-' . date('Ymd') . '.adi';
    header('Content-Type: text/plain; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $file . '"');
    echo $adi;
    exit;
}

// DX ADIF export (GET): the logged-in member's whole DX log
// as a .adi download. COUNTRY is written, FP# goes into
// COMMENT as "FP#-1234" so it round-trips through the DX
// import, and Conf becomes QSL_RCVD. No STATE field - DX
// means outside the US and Canada.
if (isset($_GET['action']) && $_GET['action'] === 'export_dx_adif') {
    if (!fpwas_logged_in()) {
        header('Location: index.php');
        exit;
    }
    $me = fpwas_me();
    $stmt = $pdo->prepare(
        "SELECT * FROM dx_qsos WHERE owner_call = :c AND owner_fpn = :f
         ORDER BY qso_date ASC, utc ASC, id ASC"
    );
    $stmt->execute(array(':c' => $me['call'], ':f' => $me['fpn']));
    $rows = $stmt->fetchAll();
    $adi = "Flying Pigs DX Award - log export for " . $me['call'] . " (FP# " . fpwas_fmt_fp($me['fpn']) . ")\n"
        . "<ADIF_VER:5>3.1.0\n"
        . "<PROGRAMID:17>Flying Pigs DX\n"
        . "<EOH>\n";
    foreach ($rows as $r) {
        $comment = fpwas_adif_value($r['comment']);
        if (trim((string)$r['fp']) !== '') {
            $comment = trim($comment . ($comment !== '' ? ' ' : '') . 'FP#' . fpwas_fmt_fp($r['fp']));
        }
        $fields = array(
            'CALL'     => fpwas_adif_value($r['callsign']),
            'QSO_DATE' => str_replace('-', '', $r['qso_date']),
            'TIME_ON'  => $r['utc'],
            'RST_SENT' => $r['rst_sent'],
            'RST_RCVD' => $r['rst_rcvd'],
            'MODE'     => $r['mode'],
            'NAME'     => fpwas_adif_value($r['name']),
            'COUNTRY'  => fpwas_adif_value($r['country']),
        );
        // v4.5: Band is the required field; exact frequency is
        // optional. BAND is always written; FREQ only when a
        // frequency was logged.
        if (trim((string)$r['band']) !== '') {
            $fields['BAND'] = $r['band'];
        }
        if (trim((string)$r['khz']) !== '' && (float)$r['khz'] > 0) {
            $fields['FREQ'] = rtrim(rtrim(number_format((float)$r['khz'] / 1000, 4, '.', ''), '0'), '.');
        }
        if ($comment !== '') {
            $fields['COMMENT'] = $comment;
        }
        $fields['QSL_RCVD'] = ((int)$r['confirmed'] === 1) ? 'Y' : 'N';
        foreach ($fields as $k => $v) {
            $adi .= '<' . $k . ':' . strlen($v) . '>' . $v;
        }
        $adi .= "<EOR>\n";
    }
    $file = 'flying-pigs-dx-' . strtolower($me['call']) . '-' . date('Ymd') . '.adi';
    header('Content-Type: text/plain; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $file . '"');
    echo $adi;
    exit;
}

// Import result from a previous POST (shown once, then cleared).
$importResult = null;
if (!empty($_SESSION['fpwas_import'])) {
    $importResult = $_SESSION['fpwas_import'];
    unset($_SESSION['fpwas_import']);
}

// DX import result from a previous POST (shown once, then cleared).
$dxImportResult = null;
if (!empty($_SESSION['fpwas_dx_import'])) {
    $dxImportResult = $_SESSION['fpwas_dx_import'];
    unset($_SESSION['fpwas_dx_import']);
}

// ---------------- Load view data ----------------
$me = fpwas_logged_in() ? fpwas_me() : null;
$qsos = array();
$worked = array();
$summary = array();
$myApp = null;
$editRow = null;
$dxQsos = array();
$dxWorked = array();
$dxSummary = array();
$myDxApp = null;
$dxEditRow = null;
$dxNextLevel = null;
$myGpAwards = array();
$mySdAwards = array();
if ($me) {
    $stmt = $pdo->prepare("SELECT * FROM qsos WHERE owner_call = :c AND owner_fpn = :f ORDER BY qso_date DESC, utc DESC, id DESC");
    $stmt->execute(array(':c' => $me['call'], ':f' => $me['fpn']));
    $qsos = $stmt->fetchAll();
    $worked = fpwas_worked_states($pdo, $me['call'], $me['fpn']);
    $summary = fpwas_state_summary($pdo, $me['call'], $me['fpn']);
    $stmt = $pdo->prepare("SELECT * FROM applications WHERE applicant_call = :c AND applicant_fpn = :f ORDER BY id DESC LIMIT 1");
    $stmt->execute(array(':c' => $me['call'], ':f' => $me['fpn']));
    $myApp = $stmt->fetch();
    if (!empty($_GET['edit'])) {
        $id = (int)$_GET['edit'];
        foreach ($qsos as $q) {
            if ((int)$q['id'] === $id) { $editRow = $q; break; }
        }
    }
    $stmt = $pdo->prepare("SELECT * FROM dx_qsos WHERE owner_call = :c AND owner_fpn = :f ORDER BY qso_date DESC, utc DESC, id DESC");
    $stmt->execute(array(':c' => $me['call'], ':f' => $me['fpn']));
    $dxQsos = $stmt->fetchAll();
    $dxWorked = fpwas_dx_worked_countries($pdo, $me['call'], $me['fpn']);
    $dxSummary = fpwas_dx_summary($pdo, $me['call'], $me['fpn']);
    $dxNextLevel = fpwas_dx_next_level($pdo, $me['call'], $me['fpn']);
    $stmt = $pdo->prepare("SELECT * FROM dx_applications WHERE applicant_call = :c AND applicant_fpn = :f ORDER BY id DESC LIMIT 1");
    $stmt->execute(array(':c' => $me['call'], ':f' => $me['fpn']));
    $myDxApp = $stmt->fetch();
    $myGpAwards = fpwas_my_special_awards($pdo, $me['call'], $me['fpn'], 'golden_pig');
    $mySdAwards = fpwas_my_special_awards($pdo, $me['call'], $me['fpn'], 'sky_dancers');
    if (!empty($_GET['dx_edit'])) {
        $id = (int)$_GET['dx_edit'];
        foreach ($dxQsos as $q) {
            if ((int)$q['id'] === $id) { $dxEditRow = $q; break; }
        }
    }
}
$holders = $pdo->query(
    "SELECT applicant_call, applicant_name, cert_number, approved_at FROM applications
     WHERE status = 'approved' ORDER BY cert_number ASC"
)->fetchAll();
$dxHolders = $pdo->query(
    "SELECT applicant_call, applicant_name, cert_number, level, level_name, approved_at FROM dx_applications
     WHERE status = 'approved' ORDER BY cert_number ASC"
)->fetchAll();
$gpHolders = fpwas_special_awards($pdo, 'golden_pig');
$sdHolders = fpwas_special_awards($pdo, 'sky_dancers');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Flying Pigs Worked All States Award</title>
<link rel="stylesheet" href="assets/was.css">
</head>
<body>
<div class="banner">
  <img class="banner-logo" src="assets/flying-pig-farm.svg" alt="Winged flying pig at a radio, CQ OINK mug and logbook" width="200" height="120">
  <div>
    <h1>Flying Pigs International QRP Club</h1>
    <p class="tagline">Club station W8PIG &mdash; Worked All States Award &mdash; QRP only, FP# optional</p>
    <p class="credit">Graphics: Tess &mdash; K3TEA, FP-5173</p>
  </div>
</div>

<div class="account-bar">
  <?php if ($me): ?>
  <?php $whoName = $me['name'] !== '' ? $me['name'] : $me['call']; ?>
  <span><?php echo fpwas_esc($whoName); ?> &mdash; <?php echo (int)$me['fpn'] !== 0 ? 'FP# ' . fpwas_esc(fpwas_fmt_fp($me['fpn'])) : '<span class="jav">Javelina</span>'; ?> &nbsp;|&nbsp; <a href="admin.php">Admin page</a> &nbsp;|&nbsp;
  <form method="post" action="index.php" class="inline-form"><input type="hidden" name="action" value="logout"><button type="submit" class="btn btn-small">Log out</button></form></span>
  <?php endif; ?>
  <span class="theme-picker"><label>Theme
  <select name="theme" id="theme-select">
    <option value="light">Light</option>
    <option value="dark">Dark</option>
    <option value="vice">Vice Sty</option>
    <option value="titanic">Titanic &mdash; 1912 wireless room</option>
    <option value="marconi">Marconi &mdash; 1901 transatlantic spark</option>
    <option value="tesla">Tesla &mdash; electric coil</option>
    <option value="spark">Spark Gap &mdash; early radio</option>
    <option value="pigpen">PigPen &mdash; the club's member groups</option>
    <option value="brass">Brass Pounder &mdash; CW telegraph</option>
  </select></label></span>
</div>

<?php if (!empty($errors)): ?>
  <div class="error box"><?php foreach ($errors as $e): ?><p><?php echo fpwas_esc($e); ?></p><?php endforeach; ?></div>
<?php endif; ?>
<?php if ($notice !== ''): ?>
  <div class="notice box"><p><?php echo fpwas_esc($notice); ?></p></div>
<?php endif; ?>

<?php if (!$me): ?>
<section class="panel">
  <h2>Member login</h2>
  <p>Log in with your callsign and the password that was emailed to you when you requested access. The password is only for this award system.</p>
  <form method="post" action="index.php" class="login-form">
    <input type="hidden" name="action" value="login">
    <label>Callsign <input name="callsign" type="text" autocomplete="off" autocapitalize="characters" required></label>
    <label>Password <input name="password" type="password" autocomplete="current-password" required></label>
    <button type="submit" class="btn">Log in</button>
  </form>
  <h3>Need a password?</h3>
  <p>First time here? Enter your callsign, FP number and email address. The system checks the pair against the club roster and emails you a random password. The password is never shown on screen. Your FP number may be entered with its minus sign, e.g. -4286, or without it &mdash; the club writes FP numbers with a minus (FP#-4286).</p>
  <p><strong>No FP number?</strong> Leave the FP# field blank. You will get a <strong>Javelina</strong> account (the club's word for a station that is not a Flying Pig) and can still log QSOs and earn the standard Worked All States and DX awards. A callsign that is on the club roster cannot register as a Javelina &mdash; enter your FP number instead.</p>
  <form method="post" action="index.php" class="login-form">
    <input type="hidden" name="action" value="request_password">
    <label>Callsign <input name="callsign" type="text" autocomplete="off" autocapitalize="characters" required></label>
    <label>FP# (optional) <input name="fp" type="text" inputmode="numeric" autocomplete="off" placeholder="Leave blank if you have none"></label>
    <label>Email <input name="email" type="email" autocomplete="email" required></label>
    <button type="submit" class="btn">Email me a password</button>
  </form>
  <h3>Forgot your password?</h3>
  <p>Enter the same callsign, FP number and email your account was created with, and a new password will be emailed to that address. Your old password stops working. Javelina accounts: leave the FP# field blank.</p>
  <form method="post" action="index.php" class="login-form">
    <input type="hidden" name="action" value="forgot">
    <label>Callsign <input name="callsign" type="text" autocomplete="off" autocapitalize="characters" required></label>
    <label>FP# (optional) <input name="fp" type="text" inputmode="numeric" autocomplete="off" placeholder="Leave blank for a Javelina account"></label>
    <label>Email <input name="email" type="email" autocomplete="email" required></label>
    <button type="submit" class="btn">Send me a new password</button>
  </form>
  <h3>How it works</h3>
  <ul>
    <li>Log your QSOs in the WAS Award tab, one row per contact: call, date, UTC, RSTs, band, mode, name, SPC (state), FP# and a comment. The <strong>band is required</strong> &mdash; the exact frequency is optional (enter it when you know it, or leave it blank). Or import an ADIF file from your own logger, in the ADIF Import / Export sub-tab of the award it belongs to (WAS or DX). FP numbers are shown with the club's minus sign, e.g. FP# -4286. <strong>The FP# is optional</strong> &mdash; a QSO counts with or without one.</li>
    <li>Modes: CW, SSB, AM, Digital. Both sides must be QRP for the QSO to count.</li>
    <li>A state counts when you have a logged QSO with that SPC, whether or not it has an FP number. The District of Columbia counts as Maryland.</li>
    <li>A station with no FP number is a <strong>Javelina</strong> (the club's word for a station that is not a Flying Pig). A Javelina QSO is logged and it counts toward the award &mdash; but it does not count toward the <strong>Golden Pig</strong>, the special award for working all 50 states with Flying Pig members only. Work an FP member in a state and that state upgrades toward the Golden Pig.</li>
    <li>Tick the Conf box on a QSO once you have confirmed it. Conf does not change the count &mdash; the admin is the final check.</li>
    <li>When all 50 states are worked, apply for the award. An admin reviews your log and, once approved, you collect a printable certificate here. If every one of your 50 counting QSOs was with an FP member, the <strong>Golden Pig</strong> certificate (WAS-GP-001, WAS-GP-002, &hellip;) is issued with it.</li>
    <li>The <strong>DX Award</strong> (DX Award tab, once you are logged in) works the same way for stations outside the US and Canada: log DX QSOs with a Country, work distinct countries, and apply for the Piglet (10), Hog (25), Boar (50) and Flying Pig (100) levels in turn. A DX level reached with FP members also earns the <strong>Sky Dancers</strong> certificate (DX-SD-001, DX-SD-002, &hellip;).</li>
  </ul>
</section>
<section class="panel">
  <h2>Worked All States holders</h2>
  <?php if (empty($holders)): ?>
    <p>No certificates issued yet. The first piggie to work all 50 states gets WAS-001.</p>
  <?php else: ?>
    <table class="holders">
      <tr><th>Certificate</th><th>Callsign</th><th>Name</th><th>Date issued</th></tr>
      <?php foreach ($holders as $h): ?>
      <tr>
        <td><?php echo fpwas_esc($h['cert_number']); ?></td>
        <td><?php echo fpwas_esc($h['applicant_call']); ?></td>
        <td><?php echo fpwas_esc($h['applicant_name']); ?></td>
        <td><?php echo $h['approved_at'] ? date('Y-m-d', (int)$h['approved_at']) : ''; ?></td>
      </tr>
      <?php endforeach; ?>
    </table>
  <?php endif; ?>
</section>
<section class="panel">
  <h2>Golden Pig holders</h2>
  <p class="fine">The Golden Pig goes to a member who works all 50 states with Flying Pig members only &mdash; every counting QSO with an FP number. It is issued with the Worked All States certificate.</p>
  <?php if (empty($gpHolders)): ?>
    <p>No Golden Pig certificates issued yet.</p>
  <?php else: ?>
    <table class="holders">
      <tr><th>Certificate</th><th>Callsign</th><th>Name</th><th>Date issued</th></tr>
      <?php foreach ($gpHolders as $h): ?>
      <tr>
        <td><?php echo fpwas_esc($h['cert_number']); ?></td>
        <td><?php echo fpwas_esc($h['applicant_call']); ?></td>
        <td><?php echo fpwas_esc($h['applicant_name']); ?></td>
        <td><?php echo $h['approved_at'] ? date('Y-m-d', (int)$h['approved_at']) : ''; ?></td>
      </tr>
      <?php endforeach; ?>
    </table>
  <?php endif; ?>
</section>
<?php else: ?>
<?php
  $workedCount = 0; $confirmedCount = 0; $needed = array(); $javelinaOnly = array();
  foreach ($summary as $code => $s) {
      if ($s['status'] === 'missing') { $needed[] = $code; }
      else { $workedCount++; if ($s['status'] === 'confirmed') { $confirmedCount++; } }
      if ($s['status'] === 'javelina') { $javelinaOnly[] = $code; }
  }
  // FP progress: states whose counting QSO has an FP number.
  // The Golden Pig needs all 50 states with FP members.
  $fpWorkedCount = fpwas_count_with_fp($worked);
  $allFp = fpwas_all_have_fp($worked);
  $goldenPigReady = (count($worked) >= 50 && $allFp);
?>
<div class="tabs" role="tablist">
  <button type="button" class="tab-btn<?php echo $activeTab === 'was' ? ' active' : ''; ?>" data-tab="tab-was" role="tab" aria-selected="<?php echo $activeTab === 'was' ? 'true' : 'false'; ?>">WAS Award</button>
  <button type="button" class="tab-btn<?php echo $activeTab === 'dx' ? ' active' : ''; ?>" data-tab="tab-dx" role="tab" aria-selected="<?php echo $activeTab === 'dx' ? 'true' : 'false'; ?>">DX Award</button>
</div>
<section class="panel tab-panel" id="tab-was" role="tabpanel"<?php echo $activeTab === 'was' ? '' : ' hidden'; ?>>
  <h2>Worked All States logbook for <?php echo fpwas_esc($me['call']); ?></h2>
  <?php if ($myApp): ?>
    <?php if ($myApp['status'] === 'pending'): ?>
      <div class="notice box"><p><strong>Application pending.</strong> You applied on <?php echo date('Y-m-d', (int)$myApp['applied_at']); ?>. An admin is reviewing your 50-state log.</p></div>
    <?php elseif ($myApp['status'] === 'approved'): ?>
      <div class="notice box"><p><strong>Award approved!</strong> Certificate <?php echo fpwas_esc($myApp['cert_number']); ?>, approved by <?php echo fpwas_esc($myApp['approved_by']); ?> on <?php echo date('Y-m-d', (int)$myApp['approved_at']); ?>.
      <a class="btn" href="certificate.php?id=<?php echo (int)$myApp['id']; ?>">Collect your certificate</a>
      <?php if (!empty($myGpAwards)): ?>
        <?php foreach ($myGpAwards as $gp): ?>
        <br><strong>Golden Pig earned too!</strong> Certificate <?php echo fpwas_esc($gp['cert_number']); ?> &mdash; all 50 states worked with Flying Pig members.
        <a class="btn" href="certificate.php?type=special&amp;id=<?php echo (int)$gp['id']; ?>">Collect your Golden Pig certificate</a>
        <?php endforeach; ?>
      <?php endif; ?></p></div>
    <?php elseif ($myApp['status'] === 'rejected'): ?>
      <div class="error box"><p><strong>Application not approved.</strong> <?php echo fpwas_esc($myApp['reject_reason']); ?> Fix your log and apply again once all 50 states are worked.</p></div>
    <?php endif; ?>
  <?php endif; ?>
  <div class="subtabs" role="tablist" aria-label="WAS Award sections">
    <button type="button" class="subtab-btn<?php echo $activeSubtab === 'log' ? ' active' : ''; ?>" data-subtab="log" role="tab" aria-selected="<?php echo $activeSubtab === 'log' ? 'true' : 'false'; ?>">Logbook</button>
    <button type="button" class="subtab-btn<?php echo $activeSubtab === 'map' ? ' active' : ''; ?>" data-subtab="map" role="tab" aria-selected="<?php echo $activeSubtab === 'map' ? 'true' : 'false'; ?>">Map &amp; Summary</button>
    <button type="button" class="subtab-btn<?php echo $activeSubtab === 'adif' ? ' active' : ''; ?>" data-subtab="adif" role="tab" aria-selected="<?php echo $activeSubtab === 'adif' ? 'true' : 'false'; ?>">ADIF Import / Export</button>
  </div>

  <div class="subtab-panel" id="subtab-was-log" data-subtab="log" role="tabpanel"<?php echo $activeSubtab === 'log' ? '' : ' hidden'; ?>>

  <?php if ($editRow): ?>
  <h3>Edit QSO</h3>
  <form method="post" action="index.php" class="qso-form">
    <input type="hidden" name="action" value="edit_save">
    <input type="hidden" name="id" value="<?php echo (int)$editRow['id']; ?>">
    <table class="log">
      <tr><th>Call</th><th>Date</th><th>UTC</th><th>Sent RST</th><th>Rcvd RST</th><th>Band</th><th>KHz</th><th>Mode</th><th>Name</th><th>SPC</th><th>FP#</th><th>Comment</th><th>Conf</th><th></th></tr>
      <tr>
        <td><input name="callsign" value="<?php echo fpwas_esc($editRow['callsign']); ?>" size="8" required></td>
        <td><input name="qso_date" type="date" value="<?php echo fpwas_esc($editRow['qso_date']); ?>" required></td>
        <td><input name="utc" value="<?php echo fpwas_esc($editRow['utc']); ?>" size="4" required></td>
        <td><input name="rst_sent" value="<?php echo fpwas_esc($editRow['rst_sent']); ?>" size="3" required></td>
        <td><input name="rst_rcvd" value="<?php echo fpwas_esc($editRow['rst_rcvd']); ?>" size="3" required></td>
        <td><select name="band" required><option value="">--</option><?php foreach ($bands as $b): ?><option<?php echo (isset($editRow['band']) ? $editRow['band'] : '') === $b ? ' selected' : ''; ?>><?php echo $b; ?></option><?php endforeach; ?></select></td>
        <td><input name="khz" value="<?php echo fpwas_esc($editRow['khz']); ?>" size="7" placeholder="optional"></td>
        <td><select name="mode"><?php foreach ($modes as $m): ?><option<?php echo $editRow['mode'] === $m ? ' selected' : ''; ?>><?php echo $m; ?></option><?php endforeach; ?></select></td>
        <td><input name="name" value="<?php echo fpwas_esc($editRow['name']); ?>" size="8"></td>
        <td><input name="spc" value="<?php echo fpwas_esc($editRow['spc']); ?>" size="2"></td>
        <td><input name="fp" value="<?php echo fpwas_esc(fpwas_fmt_fp($editRow['fp'])); ?>" size="5"></td>
        <td><input name="comment" value="<?php echo fpwas_esc($editRow['comment']); ?>" size="14"></td>
        <td><input type="checkbox" name="confirmed" value="1"<?php echo (int)$editRow['confirmed'] ? ' checked' : ''; ?>></td>
        <td><button type="submit" class="btn btn-small">Save</button> <a href="index.php">Cancel</a></td>
      </tr>
    </table>
  </form>
  <?php if (fpwas_qrz_enabled()): ?><p class="fine">Leave SPC blank to look the state up on QRZ. A state you type in is never looked up; QRZ is only used when the state is missing.</p><?php endif; ?>
  <?php endif; ?>

  <h3>Logbook</h3>
  <form method="post" action="index.php" class="qso-form">
    <input type="hidden" name="action" value="add">
    <table class="log">
      <tr><th>Call</th><th>Date</th><th>UTC</th><th>Sent RST</th><th>Rcvd RST</th><th>Band</th><th>KHz</th><th>Mode</th><th>Name</th><th>SPC</th><th>FP#</th><th>Comment</th><th>Conf</th><th></th></tr>
      <tr class="add-row">
        <td><input name="callsign" size="8" placeholder="Call" required></td>
        <td><input name="qso_date" type="date" value="<?php echo date('Y-m-d'); ?>" required></td>
        <td><input name="utc" size="4" placeholder="0000" required></td>
        <td><input name="rst_sent" size="3" placeholder="599" required></td>
        <td><input name="rst_rcvd" size="3" placeholder="599" required></td>
        <td><select name="band" required><option value="">--</option><?php foreach ($bands as $b): ?><option><?php echo $b; ?></option><?php endforeach; ?></select></td>
        <td><input name="khz" size="7" placeholder="7117 (optional)"></td>
        <td><select name="mode"><?php foreach ($modes as $m): ?><option><?php echo $m; ?></option><?php endforeach; ?></select></td>
        <td><input name="name" size="8" placeholder="Name"></td>
        <td><input name="spc" size="2" placeholder="OH"></td>
        <td><input name="fp" size="5" placeholder="FP#"></td>
        <td><input name="comment" size="14" placeholder="Comment"></td>
        <td><input type="checkbox" name="confirmed" value="1"></td>
        <td><button type="submit" class="btn btn-small">Add QSO</button></td>
      </tr>
    </table>
  </form>
  <?php if (fpwas_qrz_enabled()): ?><p class="fine">Leave SPC blank to look the state up on QRZ. A state you type in is never looked up; QRZ is only used when the state is missing.</p><?php endif; ?>
  <table class="log">
    <tr><th>Call</th><th>Date</th><th>UTC</th><th>Sent RST</th><th>Rcvd RST</th><th>Band</th><th>KHz</th><th>Mode</th><th>Name</th><th>SPC</th><th>FP#</th><th>Comment</th><th>Conf</th><th>Edit / Delete</th></tr>
      <?php foreach ($qsos as $q): ?>
      <?php $counts = fpwas_countable_spc($q['spc']); ?>
      <?php $isJav = trim((string)$q['fp']) === ''; ?>
      <tr class="<?php echo $counts ? 'counts' : 'nocount'; ?>">
        <td><?php echo fpwas_esc($q['callsign']); ?></td>
        <td><?php echo fpwas_esc($q['qso_date']); ?></td>
        <td><?php echo fpwas_esc($q['utc']); ?></td>
        <td><?php echo fpwas_esc($q['rst_sent']); ?></td>
        <td><?php echo fpwas_esc($q['rst_rcvd']); ?></td>
        <td><?php echo fpwas_esc(isset($q['band']) ? $q['band'] : ''); ?></td>
        <td><?php echo fpwas_esc($q['khz']); ?></td>
        <td><?php echo fpwas_esc($q['mode']); ?></td>
        <td><?php echo fpwas_esc($q['name']); ?></td>
        <td><?php echo fpwas_esc($q['spc']); ?></td>
        <td><?php echo $isJav ? '<span class="jav" title="Javelina - no FP number">Javelina</span>' : fpwas_esc(fpwas_fmt_fp($q['fp'])); ?></td>
        <td><?php echo fpwas_esc($q['comment']); ?><?php echo !$counts ? ' <span class="fine">(does not count: not a US state)</span>' : ($isJav ? ' <span class="fine">(no FP# &mdash; counts, but not toward the Golden Pig)</span>' : ''); ?></td>
        <td>
          <form method="post" action="index.php" class="conf-form">
            <input type="hidden" name="action" value="conf">
            <input type="hidden" name="id" value="<?php echo (int)$q['id']; ?>">
            <input type="checkbox" name="confirmed" value="1"<?php echo (int)$q['confirmed'] ? ' checked' : ''; ?> onchange="this.form.submit()">
          </form>
        </td>
        <td>
          <a class="btn btn-small" href="index.php?edit=<?php echo (int)$q['id']; ?>">Edit</a>
          <form method="post" action="index.php" class="inline-form" onsubmit="return confirm('Delete this QSO?');">
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="id" value="<?php echo (int)$q['id']; ?>">
            <button type="submit" class="btn btn-small btn-danger">Delete</button>
          </form>
        </td>
      </tr>
      <?php endforeach; ?>
      <?php if (empty($qsos)): ?>
      <tr><td colspan="14">No QSOs logged yet. Add your first one above, or import an ADIF file.</td></tr>
      <?php endif; ?>
  </table>
  <?php if (!empty($qsos)): ?>
  <p class="danger-zone">
    <form method="post" action="index.php" class="inline-form" onsubmit="return confirm('Delete ALL of your WAS QSOs? This removes your whole WAS logbook and cannot be undone.');">
      <input type="hidden" name="action" value="delete_all">
      <button type="submit" class="btn btn-danger">Delete all QSOs</button>
    </form>
    <span class="fine">Deletes every QSO in your WAS logbook. Your applications and certificates are not affected.</span>
  </p>
  <?php endif; ?>
  </div>
  <div class="subtab-panel" id="subtab-was-map" data-subtab="map" role="tabpanel"<?php echo $activeSubtab === 'map' ? '' : ' hidden'; ?>>

  <h3>Your progress</h3>
  <p class="summary-line">
    <strong><?php echo $workedCount; ?></strong> states worked &nbsp;&middot;&nbsp;
    <strong><?php echo $fpWorkedCount; ?></strong> of those with an FP# &nbsp;&middot;&nbsp;
    <strong><?php echo $confirmedCount; ?></strong> of those confirmed &nbsp;&middot;&nbsp;
    <strong><?php echo count($needed); ?></strong> still needed.
  </p>
  <?php if (!empty($needed)): ?>
    <p>Still needed: <strong><?php echo fpwas_esc(implode(', ', $needed)); ?></strong></p>
  <?php else: ?>
    <p><strong>All 50 states worked!</strong> Apply for the award below.</p>
  <?php endif; ?>
  <?php if ($goldenPigReady): ?>
    <div class="notice box"><p><strong>&#9733; You qualify for the Golden Pig!</strong> All 50 states were worked with Flying Pig members. When an admin approves your application, the Golden Pig certificate is issued with your Worked All States certificate.</p></div>
  <?php elseif (count($worked) >= 50): ?>
    <p><strong>You qualify for the standard award.</strong> Work an FP member in these states to also earn the Golden Pig: <strong><?php echo fpwas_esc(implode(', ', $javelinaOnly)); ?></strong></p>
  <?php elseif (!empty($javelinaOnly)): ?>
    <p class="fine">Work an FP member in these states to count them toward the Golden Pig too: <strong><?php echo fpwas_esc(implode(', ', $javelinaOnly)); ?></strong></p>
  <?php endif; ?>
  <?php if (!empty($javelinaOnly)): ?>
    <p class="fine">Worked without an FP# yet: <strong><?php echo fpwas_esc(implode(', ', $javelinaOnly)); ?></strong> &mdash; those states count toward the award, but only a QSO with an FP member counts toward the Golden Pig. Work an FP member there and the state upgrades.</p>
  <?php endif; ?>
  <div class="map-wrap">
    <?php echo fpwas_us_map_svg($summary); ?>
    <div class="map-legend">
      <span class="legend-swatch st-confirmed"></span> Worked + confirmed
      <span class="legend-swatch st-worked"></span> Worked, not confirmed
      <span class="legend-swatch st-javelina"></span> Worked, no FP# yet &mdash; counts, not toward the Golden Pig
      <span class="legend-swatch st-missing"></span> Not worked yet
      <span class="fine">DC counts as Maryland.</span>
    </div>
  </div>

  <h3>Progress: <?php echo count($worked); ?> / 50 states</h3>
  <div class="state-grid">
    <?php foreach ($states as $code => $name): ?>
      <?php $w = isset($worked[$code]) ? $worked[$code] : null; ?>
      <?php $stClass = $summary[$code]['status']; if ($stClass === 'confirmed') { $stClass = 'worked'; } ?>
      <?php $isJavState = ($summary[$code]['status'] === 'javelina'); ?>
      <div class="state <?php echo $stClass; ?>" title="<?php echo fpwas_esc($name); ?><?php echo $w ? ' - ' . fpwas_esc($w['callsign']) . ' ' . fpwas_esc($w['qso_date']) . ' ' . fpwas_esc($w['mode']) . ((int)$w['confirmed'] ? ' (confirmed)' : ' (not confirmed)') . ($isJavState ? ' - worked, no FP# yet' : '') : ' - not worked yet'; ?>">
        <span class="code"><?php echo $code; ?></span>
        <?php if ($w): ?><span class="who"><?php echo fpwas_esc($w['callsign']); ?><br><?php echo fpwas_esc($w['qso_date']); ?> <?php echo fpwas_esc($w['mode']); ?><?php echo (int)$w['confirmed'] ? ' &#10003;' : ''; ?></span><?php if ($isJavState): ?><span class="jav-note">Worked, no FP# yet</span><?php endif; ?><?php endif; ?>
      </div>
    <?php endforeach; ?>
  </div>
  <p class="fine">A state counts when a logged QSO has that SPC &mdash; an FP number is optional. DC counts as Maryland. A QSO with no FP number is a Javelina &mdash; it counts toward the award, but not toward the Golden Pig: the Golden Pig needs all 50 states worked with Flying Pig members. Conf (&#10003;) is shown for your records and the admin &mdash; it does not change the count.</p>

  <?php if (count($worked) >= 50 && (!$myApp || $myApp['status'] === 'rejected')): ?>
    <form method="post" action="index.php" onsubmit="return confirm('Apply for the Worked All States Award with your current 50-state log?');">
      <input type="hidden" name="action" value="apply">
      <button type="submit" class="btn btn-big">Apply for the Worked All States Award</button>
    </form>
    <?php if ($goldenPigReady): ?>
      <p class="fine">All 50 states were worked with FP members, so the Golden Pig certificate is issued with your award when it is approved.</p>
    <?php else: ?>
      <p class="fine">Work an FP member in the <?php echo count($javelinaOnly); ?> state<?php echo count($javelinaOnly) === 1 ? '' : 's'; ?> listed above to also earn the Golden Pig when your award is approved.</p>
    <?php endif; ?>
  <?php elseif (count($worked) >= 50 && $myApp && $myApp['status'] === 'pending'): ?>
    <p>All 50 states worked &mdash; application pending.</p>
  <?php endif; ?>

  <h3>Worked All States holders</h3>
  <?php if (empty($holders)): ?>
    <p>No certificates issued yet. The first piggie to work all 50 states gets WAS-001.</p>
  <?php else: ?>
    <table class="holders">
      <tr><th>Certificate</th><th>Callsign</th><th>Name</th><th>Date issued</th></tr>
      <?php foreach ($holders as $h): ?>
      <tr>
        <td><?php echo fpwas_esc($h['cert_number']); ?></td>
        <td><?php echo fpwas_esc($h['applicant_call']); ?></td>
        <td><?php echo fpwas_esc($h['applicant_name']); ?></td>
        <td><?php echo $h['approved_at'] ? date('Y-m-d', (int)$h['approved_at']) : ''; ?></td>
      </tr>
      <?php endforeach; ?>
    </table>
  <?php endif; ?>
  <h3>Golden Pig holders</h3>
  <p class="fine">The Golden Pig goes to a member who works all 50 states with Flying Pig members only &mdash; every counting QSO with an FP number. It is issued with the Worked All States certificate.</p>
  <?php if (empty($gpHolders)): ?>
    <p>No Golden Pig certificates issued yet.</p>
  <?php else: ?>
    <table class="holders">
      <tr><th>Certificate</th><th>Callsign</th><th>Name</th><th>Date issued</th></tr>
      <?php foreach ($gpHolders as $h): ?>
      <tr>
        <td><?php echo fpwas_esc($h['cert_number']); ?></td>
        <td><?php echo fpwas_esc($h['applicant_call']); ?></td>
        <td><?php echo fpwas_esc($h['applicant_name']); ?></td>
        <td><?php echo $h['approved_at'] ? date('Y-m-d', (int)$h['approved_at']) : ''; ?></td>
      </tr>
      <?php endforeach; ?>
    </table>
  <?php endif; ?>
  </div>
  <div class="subtab-panel" id="subtab-was-adif" data-subtab="adif" role="tabpanel"<?php echo $activeSubtab === 'adif' ? '' : ' hidden'; ?>>

  <?php if ($importResult): ?>
    <div class="notice box">
      <p><strong>ADIF import:</strong>
      <?php echo (int)count($importResult['imported']); ?> imported,
      <?php echo (int)count($importResult['duplicates']); ?> duplicates skipped,
      <?php echo (int)count($importResult['invalid']); ?> invalid skipped,
      <?php echo (int)count($importResult['missing_fp']); ?> imported without an FP number (logged and counts, but not toward the Golden Pig).
      <?php if (!empty($importResult['qrz_filled'])): ?> <?php echo (int)$importResult['qrz_filled']; ?> states filled in from QRZ.<?php endif; ?>
      <?php if ($importResult['error'] !== ''): ?> <?php echo fpwas_esc($importResult['error']); ?><?php endif; ?>
      </p>
      <?php if (!empty($importResult['duplicates'])): ?>
        <p class="fine">Duplicates (already in your log): <?php echo fpwas_esc(implode(', ', $importResult['duplicates'])); ?></p>
      <?php endif; ?>
      <?php if (!empty($importResult['invalid'])): ?>
        <p class="fine">Not imported:</p>
        <ul class="fine">
          <?php foreach ($importResult['invalid'] as $inv): ?>
          <li><?php echo fpwas_esc($inv['call']); ?> &mdash; <?php echo fpwas_esc($inv['reason']); ?></li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
      <?php if (!empty($importResult['missing_fp'])): ?>
        <p><strong>Imported without an FP number</strong> (they count toward the award, but not toward the Golden Pig) &mdash; click Edit to add the FP#:</p>
        <ul>
          <?php foreach ($importResult['missing_fp'] as $mf): ?>
          <li><?php echo fpwas_esc($mf['call']); ?>, <?php echo fpwas_esc($mf['date']); ?>, <?php echo fpwas_esc($mf['spc']); ?> &mdash; <a href="index.php?edit=<?php echo (int)$mf['id']; ?>">Edit</a></li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </div>
  <?php endif; ?>

  <h3>Import ADIF</h3>
  <p>Log elsewhere? Upload an .adi file from your logger (up to 2 MB, 5000 QSOs per import). CALL, date, time, RSTs, band (or frequency), mode, name, state and comment are imported. The band is required &mdash; a record with a BAND field uses it, otherwise the band is worked out from FREQ, and a record with neither is skipped. The exact frequency is optional. A QSO already in your log (same call, date and UTC) is skipped as a duplicate. Records that fail the same checks as a manual entry are skipped and listed. If a record has no FP number it is still imported and it counts &mdash; edit it afterwards to add the FP# so it also counts toward the Golden Pig. If a record has no STATE, the state is looked up on QRZ when QRZ is set up (the lookup checks an internal cache first, and a state the file gives is never looked up). This import touches only your WAS log, never the DX log.</p>
  <form method="post" action="index.php" enctype="multipart/form-data" class="import-form">
    <input type="hidden" name="action" value="import_adif">
    <label>ADIF file (.adi) <input name="adif" type="file" accept=".adi" required></label>
    <button type="submit" class="btn">Import ADIF</button>
  </form>

  <h3>Export ADIF</h3>
  <p>Download your whole log as an .adi file, for your own logger or a backup. BAND is written, and FREQ when a frequency was logged. The FP number is written into COMMENT as "FP#-1234" (so it round-trips through the import), and the Conf box is written as QSL_RCVD (Y/N). This export touches only your WAS log.</p>
  <p><a class="btn" href="index.php?action=export_adif">Export ADIF</a></p>
  </div>
</section>
<section class="panel tab-panel" id="tab-dx" role="tabpanel"<?php echo $activeTab === 'dx' ? '' : ' hidden'; ?>>
<?php
  $dxCount = count($dxWorked);
  $dxConfirmed = 0; $dxJavOnly = array();
  foreach ($dxSummary as $key => $s) {
      if ($s['status'] === 'confirmed') { $dxConfirmed++; }
      if ($s['status'] === 'javelina') { $dxJavOnly[] = $s['country']; }
  }
  // FP progress: countries whose counting QSO has an FP
  // number. Sky Dancers needs at least the level's worth.
  $dxFpCount = fpwas_count_with_fp($dxWorked);
  $dxLevels = fpwas_dx_levels();
  $dxGoal = null; // smallest level not yet reached
  foreach ($dxLevels as $lv) {
      if ($dxCount < (int)$lv[0]) { $dxGoal = $lv; break; }
  }
?>
  <h3>DX Award</h3>
  <p>Work stations <strong>outside the United States and Canada</strong> (the club's PigWalk rule: "Canada:US Contacts not considered DX"). A country counts when you have a logged DX QSO there &mdash; an FP number is optional, both sides QRP. A Javelina (no FP number) is logged and counts, but does not count toward <strong>Sky Dancers</strong>, the special award for reaching a DX level with FP members only. Countries are counted distinct, case-insensitively. Levels are applied for in turn, and each earns its own certificate.</p>
  <p class="fine">Levels (approved by the club leaders on 2026-12-04; the numbers and names are config constants in config.php): <?php echo fpwas_esc(implode(', ', array_map(function ($lv) { return $lv[1] . ' (' . (int)$lv[0] . ')'; }, $dxLevels))); ?>.</p>

  <?php if ($myDxApp): ?>
    <?php if ($myDxApp['status'] === 'pending'): ?>
      <div class="notice box"><p><strong>DX application pending.</strong> You applied for the <?php echo fpwas_esc($myDxApp['level_name']); ?> level (<?php echo (int)$myDxApp['level']; ?> countries) on <?php echo date('Y-m-d', (int)$myDxApp['applied_at']); ?>. An admin is reviewing your DX log.</p></div>
    <?php elseif ($myDxApp['status'] === 'approved'): ?>
      <div class="notice box"><p><strong>DX award approved!</strong> Certificate <?php echo fpwas_esc($myDxApp['cert_number']); ?> (<?php echo fpwas_esc($myDxApp['level_name']); ?>, <?php echo (int)$myDxApp['level']; ?> countries), approved by <?php echo fpwas_esc($myDxApp['approved_by']); ?> on <?php echo date('Y-m-d', (int)$myDxApp['approved_at']); ?>.
      <a class="btn" href="certificate.php?id=<?php echo (int)$myDxApp['id']; ?>&amp;type=dx">Collect your DX certificate</a>
      <?php if (!empty($mySdAwards)): ?>
        <?php foreach ($mySdAwards as $sd): ?>
        <br><strong>Sky Dancers earned too!</strong> Certificate <?php echo fpwas_esc($sd['cert_number']); ?> (<?php echo fpwas_esc($sd['level_name']); ?>, <?php echo (int)$sd['level']; ?> countries with FP members).
        <a class="btn" href="certificate.php?type=special&amp;id=<?php echo (int)$sd['id']; ?>">Collect your Sky Dancers certificate</a>
        <?php endforeach; ?>
      <?php endif; ?></p></div>
    <?php elseif ($myDxApp['status'] === 'rejected'): ?>
      <div class="error box"><p><strong>DX application not approved.</strong> <?php echo fpwas_esc($myDxApp['reject_reason']); ?> Fix your DX log and apply again once the level is reached.</p></div>
    <?php endif; ?>
  <?php endif; ?>
  <div class="subtabs" role="tablist" aria-label="DX Award sections">
    <button type="button" class="subtab-btn<?php echo $activeSubtab === 'log' ? ' active' : ''; ?>" data-subtab="log" role="tab" aria-selected="<?php echo $activeSubtab === 'log' ? 'true' : 'false'; ?>">Logbook</button>
    <button type="button" class="subtab-btn<?php echo $activeSubtab === 'map' ? ' active' : ''; ?>" data-subtab="map" role="tab" aria-selected="<?php echo $activeSubtab === 'map' ? 'true' : 'false'; ?>">Map</button>
    <button type="button" class="subtab-btn<?php echo $activeSubtab === 'adif' ? ' active' : ''; ?>" data-subtab="adif" role="tab" aria-selected="<?php echo $activeSubtab === 'adif' ? 'true' : 'false'; ?>">ADIF Import / Export</button>
  </div>

  <div class="subtab-panel" id="subtab-dx-log" data-subtab="log" role="tabpanel"<?php echo $activeSubtab === 'log' ? '' : ' hidden'; ?>>

  <?php if ($dxEditRow): ?>
  <h3>Edit DX QSO</h3>
  <form method="post" action="index.php" class="qso-form">
    <input type="hidden" name="action" value="dx_edit_save">
    <input type="hidden" name="id" value="<?php echo (int)$dxEditRow['id']; ?>">
    <table class="log">
      <tr><th>Call</th><th>Date</th><th>UTC</th><th>Sent RST</th><th>Rcvd RST</th><th>Band</th><th>KHz</th><th>Mode</th><th>Name</th><th>Country</th><th>FP#</th><th>Comment</th><th>Conf</th><th></th></tr>
      <tr>
        <td><input name="callsign" value="<?php echo fpwas_esc($dxEditRow['callsign']); ?>" size="8" required></td>
        <td><input name="qso_date" type="date" value="<?php echo fpwas_esc($dxEditRow['qso_date']); ?>" required></td>
        <td><input name="utc" value="<?php echo fpwas_esc($dxEditRow['utc']); ?>" size="4" required></td>
        <td><input name="rst_sent" value="<?php echo fpwas_esc($dxEditRow['rst_sent']); ?>" size="3" required></td>
        <td><input name="rst_rcvd" value="<?php echo fpwas_esc($dxEditRow['rst_rcvd']); ?>" size="3" required></td>
        <td><select name="band" required><option value="">--</option><?php foreach ($bands as $b): ?><option<?php echo (isset($dxEditRow['band']) ? $dxEditRow['band'] : '') === $b ? ' selected' : ''; ?>><?php echo $b; ?></option><?php endforeach; ?></select></td>
        <td><input name="khz" value="<?php echo fpwas_esc($dxEditRow['khz']); ?>" size="7" placeholder="optional"></td>
        <td><select name="mode"><?php foreach ($modes as $m): ?><option<?php echo $dxEditRow['mode'] === $m ? ' selected' : ''; ?>><?php echo $m; ?></option><?php endforeach; ?></select></td>
        <td><input name="name" value="<?php echo fpwas_esc($dxEditRow['name']); ?>" size="8"></td>
        <td><input name="country" value="<?php echo fpwas_esc($dxEditRow['country']); ?>" size="12"></td>
        <td><input name="fp" value="<?php echo fpwas_esc(fpwas_fmt_fp($dxEditRow['fp'])); ?>" size="5"></td>
        <td><input name="comment" value="<?php echo fpwas_esc($dxEditRow['comment']); ?>" size="14"></td>
        <td><input type="checkbox" name="confirmed" value="1"<?php echo (int)$dxEditRow['confirmed'] ? ' checked' : ''; ?>></td>
        <td><button type="submit" class="btn btn-small">Save</button> <a href="index.php?tab=dx">Cancel</a></td>
      </tr>
    </table>
  </form>
  <?php if (fpwas_qrz_enabled()): ?><p class="fine">Leave Country blank to look it up on QRZ. A country you type in is never looked up; QRZ is only used when the country is missing.</p><?php endif; ?>
  <?php endif; ?>

  <h3>DX logbook</h3>
  <form method="post" action="index.php" class="qso-form">
    <input type="hidden" name="action" value="dx_add">
    <table class="log">
      <tr><th>Call</th><th>Date</th><th>UTC</th><th>Sent RST</th><th>Rcvd RST</th><th>Band</th><th>KHz</th><th>Mode</th><th>Name</th><th>Country</th><th>FP#</th><th>Comment</th><th>Conf</th><th></th></tr>
      <tr class="add-row">
        <td><input name="callsign" size="8" placeholder="Call" required></td>
        <td><input name="qso_date" type="date" value="<?php echo date('Y-m-d'); ?>" required></td>
        <td><input name="utc" size="4" placeholder="0000" required></td>
        <td><input name="rst_sent" size="3" placeholder="599" required></td>
        <td><input name="rst_rcvd" size="3" placeholder="599" required></td>
        <td><select name="band" required><option value="">--</option><?php foreach ($bands as $b): ?><option><?php echo $b; ?></option><?php endforeach; ?></select></td>
        <td><input name="khz" size="7" placeholder="14074 (optional)"></td>
        <td><select name="mode"><?php foreach ($modes as $m): ?><option><?php echo $m; ?></option><?php endforeach; ?></select></td>
        <td><input name="name" size="8" placeholder="Name"></td>
        <td><input name="country" size="12" placeholder="England"></td>
        <td><input name="fp" size="5" placeholder="FP#"></td>
        <td><input name="comment" size="14" placeholder="Comment"></td>
        <td><input type="checkbox" name="confirmed" value="1"></td>
        <td><button type="submit" class="btn btn-small">Add DX QSO</button></td>
      </tr>
    </table>
  </form>
  <?php if (fpwas_qrz_enabled()): ?><p class="fine">Leave Country blank to look it up on QRZ. A country you type in is never looked up; QRZ is only used when the country is missing.</p><?php endif; ?>
  <table class="log">
    <tr><th>Call</th><th>Date</th><th>UTC</th><th>Sent RST</th><th>Rcvd RST</th><th>Band</th><th>KHz</th><th>Mode</th><th>Name</th><th>Country</th><th>FP#</th><th>Comment</th><th>Conf</th><th>Edit / Delete</th></tr>
      <?php foreach ($dxQsos as $q): ?>
      <?php $dxCounts = true; // a DX QSO counts with or without an FP# (v4.4) ?>
      <?php $dxIsJav = trim((string)$q['fp']) === ''; ?>
      <tr class="<?php echo $dxCounts ? 'counts' : 'nocount'; ?>">
        <td><?php echo fpwas_esc($q['callsign']); ?></td>
        <td><?php echo fpwas_esc($q['qso_date']); ?></td>
        <td><?php echo fpwas_esc($q['utc']); ?></td>
        <td><?php echo fpwas_esc($q['rst_sent']); ?></td>
        <td><?php echo fpwas_esc($q['rst_rcvd']); ?></td>
        <td><?php echo fpwas_esc(isset($q['band']) ? $q['band'] : ''); ?></td>
        <td><?php echo fpwas_esc($q['khz']); ?></td>
        <td><?php echo fpwas_esc($q['mode']); ?></td>
        <td><?php echo fpwas_esc($q['name']); ?></td>
        <td><?php echo fpwas_esc($q['country']); ?></td>
        <td><?php echo $dxIsJav ? '<span class="jav" title="Javelina - no FP number">Javelina</span>' : fpwas_esc(fpwas_fmt_fp($q['fp'])); ?></td>
        <td><?php echo fpwas_esc($q['comment']); ?><?php echo $dxIsJav ? ' <span class="fine">(no FP# &mdash; counts, but not toward Sky Dancers)</span>' : ''; ?></td>
        <td>
          <form method="post" action="index.php" class="conf-form">
            <input type="hidden" name="action" value="dx_conf">
            <input type="hidden" name="id" value="<?php echo (int)$q['id']; ?>">
            <input type="checkbox" name="confirmed" value="1"<?php echo (int)$q['confirmed'] ? ' checked' : ''; ?> onchange="this.form.submit()">
          </form>
        </td>
        <td>
          <a class="btn btn-small" href="index.php?tab=dx&amp;dx_edit=<?php echo (int)$q['id']; ?>">Edit</a>
          <form method="post" action="index.php" class="inline-form" onsubmit="return confirm('Delete this DX QSO?');">
            <input type="hidden" name="action" value="dx_delete">
            <input type="hidden" name="id" value="<?php echo (int)$q['id']; ?>">
            <button type="submit" class="btn btn-small btn-danger">Delete</button>
          </form>
        </td>
      </tr>
      <?php endforeach; ?>
      <?php if (empty($dxQsos)): ?>
      <tr><td colspan="14">No DX QSOs logged yet. Add your first one above, or import an ADIF file below.</td></tr>
      <?php endif; ?>
  </table>
  <?php if (!empty($dxQsos)): ?>
  <p class="danger-zone">
    <form method="post" action="index.php" class="inline-form" onsubmit="return confirm('Delete ALL of your DX QSOs? This removes your whole DX logbook and cannot be undone.');">
      <input type="hidden" name="action" value="dx_delete_all">
      <button type="submit" class="btn btn-danger">Delete all DX QSOs</button>
    </form>
    <span class="fine">Deletes every QSO in your DX logbook. Your DX applications and certificates are not affected.</span>
  </p>
  <?php endif; ?>
  </div>
  <div class="subtab-panel" id="subtab-dx-map" data-subtab="map" role="tabpanel"<?php echo $activeSubtab === 'map' ? '' : ' hidden'; ?>>

  <h3>Your DX progress</h3>
  <p class="summary-line">
    <strong><?php echo $dxCount; ?></strong> countries worked &nbsp;&middot;&nbsp;
    <strong><?php echo $dxFpCount; ?></strong> of those with an FP# &nbsp;&middot;&nbsp;
    <strong><?php echo $dxConfirmed; ?></strong> of those confirmed.
  </p>
  <?php if ($dxNextLevel !== null && (!$myDxApp || $myDxApp['status'] !== 'pending')): ?>
    <p><strong>Next level: <?php echo fpwas_esc($dxNextLevel[1]); ?> &mdash; <?php echo (int)$dxNextLevel[0]; ?> countries.</strong> You have <?php echo $dxCount; ?>, so <?php echo max(0, (int)$dxNextLevel[0] - $dxCount); ?> more to go.</p>
    <?php if ($dxFpCount >= (int)$dxNextLevel[0]): ?>
      <div class="notice box"><p><strong>&#9733; You qualify for Sky Dancers too!</strong> You have worked <?php echo $dxFpCount; ?> countries with FP members &mdash; more than the <?php echo (int)$dxNextLevel[0]; ?> needed for <?php echo fpwas_esc($dxNextLevel[1]); ?>. When an admin approves your application, the Sky Dancers certificate is issued with it.</p></div>
    <?php else: ?>
      <p class="fine">You have worked <?php echo $dxFpCount; ?> countries with FP members. Work <?php echo (int)$dxNextLevel[0] - $dxFpCount; ?> more with FP members to also earn Sky Dancers for the <?php echo fpwas_esc($dxNextLevel[1]); ?> level.</p>
    <?php endif; ?>
  <?php elseif ($myDxApp && $myDxApp['status'] === 'pending'): ?>
    <p>Your <?php echo fpwas_esc($myDxApp['level_name']); ?> application is pending &mdash; the next level opens once it is reviewed.</p>
  <?php elseif ($dxGoal !== null): ?>
    <p><strong>Next level: <?php echo fpwas_esc($dxGoal[1]); ?> &mdash; <?php echo (int)$dxGoal[0]; ?> countries.</strong> You have <?php echo $dxCount; ?>, so <?php echo (int)$dxGoal[0] - $dxCount; ?> more to go.</p>
  <?php else: ?>
    <p><strong>All DX levels earned!</strong> You have worked <?php echo $dxCount; ?> countries.</p>
  <?php endif; ?>
  <?php if (!empty($dxJavOnly)): ?>
    <p class="fine">Worked without an FP# yet: <strong><?php echo fpwas_esc(implode(', ', $dxJavOnly)); ?></strong> &mdash; those countries count toward the award, but only a QSO with an FP member counts toward Sky Dancers. Work an FP member there and the country upgrades.</p>
  <?php endif; ?>
  <div class="map-wrap">
    <?php echo fpwas_world_map_svg($dxSummary); ?>
    <div class="map-legend">
      <span class="legend-swatch st-confirmed"></span> Worked + confirmed
      <span class="legend-swatch st-worked"></span> Worked, not confirmed
      <span class="legend-swatch st-javelina"></span> Worked, no FP# yet &mdash; counts, not toward Sky Dancers
      <span class="legend-swatch st-missing"></span> Not worked yet
      <span class="fine">A few very small countries are too small to draw at this scale, so they are counted but not coloured on the map. Antarctica is not drawn.</span>
    </div>
  </div>
  <?php if (!empty($dxWorked)): ?>
    <p>Countries worked:</p>
    <ul>
      <?php foreach ($dxWorked as $key => $q): ?>
      <li><strong><?php echo fpwas_esc($q['country']); ?></strong> &mdash; <?php echo fpwas_esc($q['callsign']); ?>, <?php echo fpwas_esc($q['qso_date']); ?> <?php echo fpwas_esc($q['mode']); ?><?php echo (int)$q['confirmed'] ? ' &#10003;' : ''; ?></li>
      <?php endforeach; ?>
    </ul>
  <?php else: ?>
    <p>No DX countries worked yet. Log a DX QSO below to start.</p>
  <?php endif; ?>
  <p class="fine">A country counts when a logged DX QSO has that Country &mdash; an FP number is optional. A QSO with no FP number is a Javelina &mdash; it counts toward the award, but not toward Sky Dancers: Sky Dancers needs the level's worth of countries worked with Flying Pig members. Conf (&#10003;) is shown for your records and the admin &mdash; it does not change the count.</p>

  <?php if ($dxNextLevel !== null && (!$myDxApp || $myDxApp['status'] !== 'pending')): ?>
    <form method="post" action="index.php" onsubmit="return confirm('Apply for the DX Award - <?php echo fpwas_esc($dxNextLevel[1]); ?> level (<?php echo (int)$dxNextLevel[0]; ?> countries) - with your current DX log?');">
      <input type="hidden" name="action" value="dx_apply">
      <button type="submit" class="btn btn-big">Apply for the DX Award &mdash; <?php echo fpwas_esc($dxNextLevel[1]); ?> (<?php echo (int)$dxNextLevel[0]; ?> countries)</button>
    </form>
    <?php if ($dxFpCount >= (int)$dxNextLevel[0]): ?>
      <p class="fine">You have worked <?php echo $dxFpCount; ?> countries with FP members, so the Sky Dancers certificate is issued with your <?php echo fpwas_esc($dxNextLevel[1]); ?> certificate when it is approved.</p>
    <?php endif; ?>
  <?php endif; ?>

  <h3>DX Award holders</h3>
  <?php if (empty($dxHolders)): ?>
    <p>No DX certificates issued yet. The first piggie to work 10 countries gets DX-001.</p>
  <?php else: ?>
    <table class="holders">
      <tr><th>Certificate</th><th>Level</th><th>Callsign</th><th>Name</th><th>Date issued</th></tr>
      <?php foreach ($dxHolders as $h): ?>
      <tr>
        <td><?php echo fpwas_esc($h['cert_number']); ?></td>
        <td><?php echo fpwas_esc($h['level_name']); ?> (<?php echo (int)$h['level']; ?>)</td>
        <td><?php echo fpwas_esc($h['applicant_call']); ?></td>
        <td><?php echo fpwas_esc($h['applicant_name']); ?></td>
        <td><?php echo $h['approved_at'] ? date('Y-m-d', (int)$h['approved_at']) : ''; ?></td>
      </tr>
      <?php endforeach; ?>
    </table>
  <?php endif; ?>
  <h3>Sky Dancers holders</h3>
  <p class="fine">Sky Dancers goes to a member who reaches a DX level with FP members only &mdash; the level's worth of countries worked with Flying Pig members. It is issued with the DX certificate for that level.</p>
  <?php if (empty($sdHolders)): ?>
    <p>No Sky Dancers certificates issued yet.</p>
  <?php else: ?>
    <table class="holders">
      <tr><th>Certificate</th><th>Level</th><th>Callsign</th><th>Name</th><th>Date issued</th></tr>
      <?php foreach ($sdHolders as $h): ?>
      <tr>
        <td><?php echo fpwas_esc($h['cert_number']); ?></td>
        <td><?php echo fpwas_esc($h['level_name']); ?> (<?php echo (int)$h['level']; ?>)</td>
        <td><?php echo fpwas_esc($h['applicant_call']); ?></td>
        <td><?php echo fpwas_esc($h['applicant_name']); ?></td>
        <td><?php echo $h['approved_at'] ? date('Y-m-d', (int)$h['approved_at']) : ''; ?></td>
      </tr>
      <?php endforeach; ?>
    </table>
  <?php endif; ?>
  </div>
  <div class="subtab-panel" id="subtab-dx-adif" data-subtab="adif" role="tabpanel"<?php echo $activeSubtab === 'adif' ? '' : ' hidden'; ?>>

  <?php if ($dxImportResult): ?>
    <div class="notice box">
      <p><strong>DX ADIF import:</strong>
      <?php echo (int)count($dxImportResult['imported']); ?> imported,
      <?php echo (int)count($dxImportResult['duplicates']); ?> duplicates skipped,
      <?php echo (int)count($dxImportResult['invalid']); ?> invalid skipped,
      <?php echo (int)count($dxImportResult['missing_fp']); ?> imported without an FP number (logged and counts, but not toward Sky Dancers).
      <?php if (!empty($dxImportResult['qrz_filled'])): ?> <?php echo (int)$dxImportResult['qrz_filled']; ?> countries filled in from QRZ.<?php endif; ?>
      <?php if ($dxImportResult['error'] !== ''): ?> <?php echo fpwas_esc($dxImportResult['error']); ?><?php endif; ?>
      </p>
      <?php if (!empty($dxImportResult['duplicates'])): ?>
        <p class="fine">Duplicates (already in your DX log): <?php echo fpwas_esc(implode(', ', $dxImportResult['duplicates'])); ?></p>
      <?php endif; ?>
      <?php if (!empty($dxImportResult['invalid'])): ?>
        <p class="fine">Not imported:</p>
        <ul class="fine">
          <?php foreach ($dxImportResult['invalid'] as $inv): ?>
          <li><?php echo fpwas_esc($inv['call']); ?> &mdash; <?php echo fpwas_esc($inv['reason']); ?></li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
      <?php if (!empty($dxImportResult['missing_fp'])): ?>
        <p><strong>Imported without an FP number</strong> (they count toward the award, but not toward Sky Dancers) &mdash; click Edit to add the FP#:</p>
        <ul>
          <?php foreach ($dxImportResult['missing_fp'] as $mf): ?>
          <li><?php echo fpwas_esc($mf['call']); ?>, <?php echo fpwas_esc($mf['date']); ?>, <?php echo fpwas_esc($mf['country']); ?> &mdash; <a href="index.php?tab=dx&amp;dx_edit=<?php echo (int)$mf['id']; ?>">Edit</a></li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </div>
  <?php endif; ?>

  <h3>Import DX ADIF</h3>
  <p>Log DX elsewhere? Upload an .adi file from your logger (up to 2 MB, 5000 QSOs per import). CALL, date, time, RSTs, band (or frequency), mode, name, COUNTRY (or DXCC) and comment are imported. The band is required &mdash; a record with a BAND field uses it, otherwise the band is worked out from FREQ, and a record with neither is skipped. The exact frequency is optional. A QSO already in your DX log (same call, date and UTC) is skipped as a duplicate. Records that fail the same checks as a manual entry are skipped and listed. If a record has no FP number it is still imported and it counts &mdash; edit it afterwards to add the FP# so it also counts toward Sky Dancers. If a record has no COUNTRY, the country is looked up on QRZ when QRZ is set up (the lookup checks an internal cache first, and a country the file gives is never looked up). This import touches only your DX log, never the WAS log.</p>
  <form method="post" action="index.php" enctype="multipart/form-data" class="import-form">
    <input type="hidden" name="action" value="dx_import_adif">
    <label>ADIF file (.adi) <input name="adif" type="file" accept=".adi" required></label>
    <button type="submit" class="btn">Import DX ADIF</button>
  </form>

  <h3>Export DX ADIF</h3>
  <p>Download your whole DX log as an .adi file, for your own logger or a backup. BAND is written, and FREQ when a frequency was logged. COUNTRY is written, the FP number is written into COMMENT as "FP#-1234" (so it round-trips through the DX import), and the Conf box is written as QSL_RCVD (Y/N). This export touches only your DX log.</p>
  <p><a class="btn" href="index.php?action=export_dx_adif">Export DX ADIF</a></p>
  </div>
</section>
<?php endif; ?>
<script src="assets/was.js"></script>
</body>
</html>
