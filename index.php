<?php
// ============================================================
// Flying Pigs WAS Award - member logbook + progress (v4.9.0)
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
// v4.9.0: convert a logged-in non-member who has joined,
// and collect the one-time congratulations banner.
$congrats = fpwas_session_conversion_check($pdo);
if ($congrats !== '') { $notice = $congrats; }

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
    // Digital modes (FT8/FT4/PSK/...) report signal strength in dB
    // (e.g. -07, +03), not as an RST. Accept those and store 599,
    // so digital QSOs count. The ADIF mapper already normalises
    // FT8/FT4/PSK/... to 'Digital' before validation, and the
    // manual form only offers 'Digital'.
    $modeRaw = strtoupper(trim(isset($in['mode']) ? $in['mode'] : ''));
    $isDigital = ($modeRaw === 'DIGITAL');
    foreach (array('rst_sent', 'rst_rcvd') as $f) {
        $rawRst = trim(isset($in[$f]) ? $in[$f] : '');
        if ($isDigital && preg_match('/^[+-]?\d{1,2}$/', $rawRst)) {
            $c[$f] = '599';
            continue;
        }
        $c[$f] = preg_replace('/\D/', '', $rawRst);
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
    // v4.8.0: one shared log - a WAS QSO may also carry a
    // country (an ADIF record with both STATE and COUNTRY).
    // It is passed through, not validated: the SPC above is
    // what makes it a WAS QSO. But a US or Canadian country
    // on a WAS QSO is not DX (PigWalk) - it is dropped, so
    // the DX logbook does not fill up with US contacts just
    // because the file also gave COUNTRY. A non-US country
    // is kept: the row then counts for both awards.
    $c['country'] = trim(isset($in['country']) ? $in['country'] : '');
    if (empty($errs) && fpwas_is_us_or_canada_country($c['country'])) {
        $c['country'] = '';
    }
    $c['fp'] = fpwas_parse_fp(isset($in['fp']) ? $in['fp'] : '');
    // fp is stored NEGATIVE, so the range check uses ABS().
    if ($c['fp'] !== '' && (abs((int)$c['fp']) < 1 || abs((int)$c['fp']) > 99999)) {
        $errs[] = 'FP# must be a negative number (e.g. -4286), or left blank.';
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
    // Digital modes (FT8/FT4/PSK/...) report signal strength in dB
    // (e.g. -07, +03), not as an RST. Accept those and store 599,
    // so digital QSOs count. The ADIF mapper already normalises
    // FT8/FT4/PSK/... to 'Digital' before validation, and the
    // manual form only offers 'Digital'.
    $modeRaw = strtoupper(trim(isset($in['mode']) ? $in['mode'] : ''));
    $isDigital = ($modeRaw === 'DIGITAL');
    foreach (array('rst_sent', 'rst_rcvd') as $f) {
        $rawRst = trim(isset($in[$f]) ? $in[$f] : '');
        if ($isDigital && preg_match('/^[+-]?\d{1,2}$/', $rawRst)) {
            $c[$f] = '599';
            continue;
        }
        $c[$f] = preg_replace('/\D/', '', $rawRst);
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
    // v4.8.0: one shared log - a DX QSO has no SPC (a STATE
    // on a DX record is a province, not a US state, so it is
    // not stored as one).
    $c['spc'] = '';
    $c['fp'] = fpwas_parse_fp(isset($in['fp']) ? $in['fp'] : '');
    // fp is stored NEGATIVE, so the range check uses ABS().
    if ($c['fp'] !== '' && (abs((int)$c['fp']) < 1 || abs((int)$c['fp']) > 99999)) {
        $errs[] = 'FP# must be a negative number (e.g. -4286), or left blank.';
    }
    $c['comment'] = trim(isset($in['comment']) ? $in['comment'] : '');
    if (strlen($c['comment']) > FPWAS_MAX_COMMENT_CHARS) {
        $errs[] = 'Comment is too long.';
    }
    $c['confirmed'] = !empty($in['confirmed']) ? 1 : 0;
    return array($c, $errs);
}

// Insert one validated QSO for the logged-in member.
// v4.8.0: one shared log - a WAS QSO is a qsos row with an
// SPC set (and a country too when the record carries one).
function fpwas_insert_qso(PDO $pdo, $me, $c) {
    $now = time();
    $stmt = $pdo->prepare(
        "INSERT INTO qsos (owner_call, owner_fpn, callsign, qso_date, utc, rst_sent, rst_rcvd, khz, band, mode, name, spc, country, fp, comment, confirmed, created_at, updated_at)
         VALUES (:oc, :of, :call, :d, :u, :rs, :rr, :khz, :band, :mode, :name, :spc, :country, :fp, :com, :conf, :now, :now)"
    );
    $stmt->execute(array(
        ':oc' => $me['call'], ':of' => $me['fpn'], ':call' => $c['callsign'],
        ':d' => $c['qso_date'], ':u' => $c['utc'], ':rs' => $c['rst_sent'],
        ':rr' => $c['rst_rcvd'], ':khz' => $c['khz'], ':band' => $c['band'], ':mode' => $c['mode'],
        ':name' => $c['name'], ':spc' => $c['spc'], ':country' => isset($c['country']) ? $c['country'] : '',
        ':fp' => $c['fp'],
        ':com' => $c['comment'], ':conf' => $c['confirmed'], ':now' => $now,
    ));
    return (int)$pdo->lastInsertId();
}

// Insert one validated DX QSO for the logged-in member.
// v4.8.0: one shared log - a DX QSO is a qsos row with a
// country set (and no SPC).
function fpwas_insert_dx_qso(PDO $pdo, $me, $c) {
    $now = time();
    $stmt = $pdo->prepare(
        "INSERT INTO qsos (owner_call, owner_fpn, callsign, qso_date, utc, rst_sent, rst_rcvd, khz, band, mode, name, spc, country, fp, comment, confirmed, created_at, updated_at)
         VALUES (:oc, :of, :call, :d, :u, :rs, :rr, :khz, :band, :mode, :name, '', :country, :fp, :com, :conf, :now, :now)"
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

// Render a logbook Comment cell as a compact button that expands on click
// (tap on mobile) to show the full comment. Keeps long auto-generated
// comments (e.g. the RST/ADIF note) from stretching every row tall.
// $why is the "does not count" reason, or '' when the QSO counts.
function fpwas_comment_cell($comment, $why) {
    $comment = trim((string)$comment);
    $why = trim((string)$why);
    if ($comment === '' && $why === '') return '&mdash;';
    $full = $comment;
    if ($why !== '') $full .= ($full !== '' ? ' ' : '') . '(does not count: ' . $why . ')';
    $tip = fpwas_esc($full);
    $body = fpwas_esc($comment);
    if ($why !== '') $body .= ' <span class="fine">(does not count: ' . fpwas_esc($why) . ')</span>';
    return '<details class="comment-pop"><summary title="' . $tip . '">&#128172; View</summary><div class="comment-full">' . $body . '</div></details>';
}

// Logbook pager (v4.7.4): page-number links for one logbook. $base is the
// URL up to (but not including) the page parameter, e.g.
// 'index.php?tab=was&subtab=log&per_page=25'. Shows a compact window:
// all pages when there are 7 or fewer, otherwise 1 ... window ... last.
function fpwas_page_links($base, $page, $totalPages) {
    if ($totalPages <= 1) return '';
    $out = '';
    if ($page > 1) {
        $out .= '<a class="pager-link" href="' . $base . '&amp;page=' . ($page - 1) . '">&laquo; Prev</a> ';
    }
    $pages = array();
    if ($totalPages <= 7) {
        for ($i = 1; $i <= $totalPages; $i++) $pages[] = $i;
    } else {
        $pages[] = 1;
        if ($page > 3) $pages[] = '...';
        for ($i = max(2, $page - 1); $i <= min($totalPages - 1, $page + 1); $i++) $pages[] = $i;
        if ($page < $totalPages - 2) $pages[] = '...';
        $pages[] = $totalPages;
    }
    foreach ($pages as $p) {
        if ($p === '...') { $out .= '<span class="pager-ellipsis">&hellip;</span> '; continue; }
        if ($p === $page) { $out .= '<span class="pager-cur">' . $p . '</span> '; }
        else { $out .= '<a class="pager-link" href="' . $base . '&amp;page=' . $p . '">' . $p . '</a> '; }
    }
    if ($page < $totalPages) {
        $out .= '<a class="pager-link" href="' . $base . '&amp;page=' . ($page + 1) . '">Next &raquo;</a>';
    }
    return $out;
}

// Render one pager bar for a logbook: the per-page dropdown (a GET form;
// changing it reloads on page 1), the total, the "Page X of Y" label and
// the page links. $withForm false renders only the label + links (used
// below the table, so there is a single dropdown on the page). Returns ''
// when the logbook is empty.
function fpwas_pager_bar($tab, $page, $totalPages, $total, $perPage, $withForm) {
    if ((int)$total === 0) return '';
    $pp = ($perPage === 'all') ? 'all' : (int)$perPage;
    $base = 'index.php?tab=' . $tab . '&amp;subtab=log&amp;per_page=' . $pp;
    $out = '<div class="pager">';
    if ($withForm) {
        $out .= '<form method="get" action="index.php" class="pager-form"><input type="hidden" name="tab" value="' . $tab . '"><input type="hidden" name="subtab" value="log"><label>Show <select name="per_page" onchange="this.form.submit()">';
        foreach (array(10, 25, 50, 100) as $n) {
            $out .= '<option value="' . $n . '"' . ($perPage === $n ? ' selected' : '') . '>' . $n . '</option>';
        }
        $out .= '<option value="all"' . ($perPage === 'all' ? ' selected' : '') . '>All</option>';
        $out .= '</select> per page</label></form>';
    }
    $out .= '<span class="pager-total">' . (int)$total . ' QSO' . ((int)$total === 1 ? '' : 's') . '</span>';
    if ($perPage === 'all') {
        $out .= '<span class="pager-label">All ' . (int)$total . ' shown</span>';
    } else {
        $out .= '<span class="pager-label">Page ' . (int)$page . ' of ' . (int)$totalPages . '</span>';
    }
    $out .= '<span class="pager-links">' . fpwas_page_links($base, $page, $totalPages) . '</span>';
    $out .= '</div>';
    return $out;
}

// Unified ADIF import (v4.8.0): one import populates both
// logs. Each record is mapped once (fpwas_adif_to_unified_qso)
// and classified by what location it carries: a countable SPC
// makes it a WAS QSO, a country makes it a DX QSO. A record
// with both keeps both on the one row, so it counts for both
// awards. A record with neither location is invalid. QRZ
// fills a missing location (state first, then country) when
// QRZ is set up, exactly as the manual forms do. The
// duplicate check is against the one shared log (same call,
// date and UTC), so a QSO imported once is never imported
// again from either tab.
// $file is the $_FILES['adif'] entry (or null). Returns the
// result array: total, imported (ids), imported_was,
// imported_dx, duplicates, invalid, missing_fp (each with
// 'kind' => 'was'|'dx'), qrz_filled, before_cutoff, error.
function fpwas_do_adif_import(PDO $pdo, $me, $file) {
    $result = array(
        'total' => 0, 'imported' => array(), 'imported_was' => 0, 'imported_dx' => 0,
        'duplicates' => array(), 'invalid' => array(), 'missing_fp' => array(),
        'qrz_filled' => 0, 'error' => '',
        // v4.7.0: imported QSOs dated before the cutoff
        // (they are logged but do not count).
        'before_cutoff' => 0,
    );
    if (!isset($file) || !is_array($file) || $file['error'] !== UPLOAD_ERR_OK) {
        $result['error'] = 'No ADIF file was uploaded. Choose a .adi file and try again.';
        return $result;
    }
    if ($file['size'] > 2 * 1024 * 1024) {
        $result['error'] = 'That file is over the 2 MB limit. Split it and import it in parts.';
        return $result;
    }
    $ext = strtolower(pathinfo(isset($file['name']) ? $file['name'] : '', PATHINFO_EXTENSION));
    if ($ext !== 'adi') {
        $result['error'] = 'That does not look like an ADIF file - it must end in .adi';
        return $result;
    }
    $text = file_get_contents($file['tmp_name']);
    $records = fpwas_parse_adif($text === false ? '' : $text);
    if (count($records) > 5000) {
        $result['error'] = 'That file has ' . count($records) . ' records - the limit is 5000 per import. Split it and try again.';
        return $result;
    }
    $result['total'] = count($records);
    $dup = $pdo->prepare(
        "SELECT id FROM qsos WHERE owner_call = :oc AND owner_fpn = :of
         AND callsign = :call AND qso_date = :d AND utc = :u LIMIT 1"
    );
    foreach ($records as $rec) {
        $q = fpwas_adif_to_unified_qso($rec);
        $rawCall = isset($rec['CALL']) ? fpwas_normalise_callsign($rec['CALL']) : '';
        // QRZ (v4.6): fill a missing location from the cache
        // or QRZ before validation. A location the file gave
        // is never looked up. The state is tried first: a US
        // callsign's state is the more specific location, so
        // a record with a country but no state (e.g. a US
        // record whose file only gave COUNTRY) still gets
        // its state from QRZ and counts for WAS. Only when
        // no state can be found is the country filled. An
        // SPC that is not a US state (e.g. a province) with
        // no country also tries QRZ for a country.
        if (trim($q['spc']) === '') {
            if (fpwas_qrz_fill_qso($pdo, $q, false)) { $result['qrz_filled']++; }
            if (trim($q['spc']) === '' && trim($q['country']) === '') {
                if (fpwas_qrz_fill_qso($pdo, $q, true)) { $result['qrz_filled']++; }
            }
        } elseif (!fpwas_countable_spc($q['spc']) && trim($q['country']) === '') {
            if (fpwas_qrz_fill_qso($pdo, $q, true)) { $result['qrz_filled']++; }
        }
        // Classify by location: a countable SPC is a WAS
        // QSO (and keeps any country it also carries), a
        // country is a DX QSO, neither is invalid.
        if (fpwas_countable_spc($q['spc'])) {
            $kind = 'was';
            list($c, $errs) = fpwas_validate_qso($q);
        } elseif (trim($q['country']) !== '') {
            $kind = 'dx';
            list($c, $errs) = fpwas_validate_dx_qso($q);
        } else {
            $result['invalid'][] = array(
                'call' => $rawCall !== '' ? $rawCall : '(no call)',
                'reason' => 'No usable state or country - a QSO needs a STATE (WAS) or a COUNTRY (DX).',
            );
            continue;
        }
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
        $id = ($kind === 'was')
            ? fpwas_insert_qso($pdo, $me, $c)
            : fpwas_insert_dx_qso($pdo, $me, $c);
        $result['imported'][] = $id;
        if ($kind === 'was') { $result['imported_was']++; } else { $result['imported_dx']++; }
        // v4.7.0: a QSO dated before the cutoff is logged
        // but does not count.
        if (!fpwas_counts_from($c['qso_date'])) { $result['before_cutoff']++; }
        if ($c['fp'] === '') {
            $result['missing_fp'][] = array(
                'id' => $id, 'kind' => $kind, 'call' => $c['callsign'],
                'date' => $c['qso_date'],
                'spc' => isset($c['spc']) ? $c['spc'] : '',
                'country' => isset($c['country']) ? $c['country'] : '',
            );
        }
    }
    return $result;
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
        // v4.8.0: one shared log - only a row with an SPC is
        // a WAS QSO, so a DX row id cannot be deleted here.
        $stmt = $pdo->prepare("DELETE FROM qsos WHERE id = :id AND owner_call = :c AND owner_fpn = :f AND TRIM(spc) <> ''");
        $stmt->execute(array(':id' => $id, ':c' => $me['call'], ':f' => $me['fpn']));
        header('Location: index.php?notice=' . urlencode('QSO deleted.'));
        exit;
    } elseif (fpwas_logged_in() && $action === 'delete_all') {
        // Mass delete: every WAS QSO owned by the logged-in
        // member only. Never touches another member's rows,
        // and never touches applications or certificates.
        // v4.8.0: one shared log - only rows with an SPC are
        // WAS QSOs. A row carrying both a state and a
        // country is one row, so deleting the WAS log
        // removes it from the DX log too.
        $me = fpwas_me();
        $stmt = $pdo->prepare("DELETE FROM qsos WHERE owner_call = :c AND owner_fpn = :f AND TRIM(spc) <> ''");
        $stmt->execute(array(':c' => $me['call'], ':f' => $me['fpn']));
        header('Location: index.php?notice=' . urlencode('All your WAS QSOs have been deleted.'));
        exit;
    } elseif (fpwas_logged_in() && $action === 'conf') {
        $id = (int)(isset($_POST['id']) ? $_POST['id'] : 0);
        $conf = !empty($_POST['confirmed']) ? 1 : 0;
        $me = fpwas_me();
        $stmt = $pdo->prepare("UPDATE qsos SET confirmed = :conf, updated_at = :now WHERE id = :id AND owner_call = :c AND owner_fpn = :f AND TRIM(spc) <> ''");
        $stmt->execute(array(':conf' => $conf, ':now' => time(), ':id' => $id, ':c' => $me['call'], ':f' => $me['fpn']));
        header('Location: index.php');
        exit;
    } elseif (fpwas_logged_in() && $action === 'import_adif') {
        // v4.8.0: one shared log - a single import fills
        // both WAS and DX (see fpwas_do_adif_import).
        $result = fpwas_do_adif_import($pdo, fpwas_me(), isset($_FILES['adif']) ? $_FILES['adif'] : null);
        $_SESSION['fpwas_import'] = $result;
        header('Location: index.php?subtab=adif');
        exit;
    } elseif (fpwas_logged_in() && $action === 'apply') {
        $me = fpwas_me();
        $worked = fpwas_worked_states($pdo, $me['call'], $me['fpn']);
        if (!fpwas_awards_unlocked($me['fpn'])) {
            $errors[] = fpwas_awards_locked_message();
        } elseif (count($worked) < 50) {
            $errors[] = 'You have worked ' . count($worked) . ' of 50 states. All 50 are needed before you can apply.';
        } else {
            // v4.7.0: the standard application is year = 0.
            // A yearly application (year > 0) is a different
            // award, so it does not block the standard one.
            $existing = $pdo->prepare(
                "SELECT status FROM applications WHERE applicant_call = :c AND applicant_fpn = :f
                 AND year = 0 AND status IN ('pending','approved') ORDER BY id DESC LIMIT 1"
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
                    "INSERT INTO applications (applicant_call, applicant_fpn, applicant_name, applied_at, status, year, snapshot)
                     VALUES (:c, :f, :n, :t, 'pending', 0, :s)"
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
    } elseif (fpwas_logged_in() && $action === 'apply_year') {
        // Yearly WAS (v4.7.0): apply for WAS-{year} with the
        // 50 states worked in that calendar year. No cutoff
        // applies - only the year window. One QSO can count
        // toward several awards at once, so a yearly
        // application does not block the standard one (or
        // another year's), and the check below is scoped to
        // this year only.
        $me = fpwas_me();
        $year = (int)(isset($_POST['year']) ? $_POST['year'] : 0);
        $curYear = (int)date('Y');
        if (!fpwas_awards_unlocked($me['fpn'])) {
            $errors[] = fpwas_awards_locked_message();
        } elseif ($year < 2000 || $year > $curYear) {
            $errors[] = 'That year does not look right - pick a year up to ' . $curYear . '.';
        } else {
            $workedY = fpwas_worked_states_year($pdo, $me['call'], $me['fpn'], $year);
            if (count($workedY) < 50) {
                $errors[] = 'You have worked ' . count($workedY) . ' of 50 states in ' . $year . '. All 50 are needed before you can apply for WAS-' . $year . '.';
            } else {
                $existing = $pdo->prepare(
                    "SELECT status FROM applications WHERE applicant_call = :c AND applicant_fpn = :f
                     AND year = :y AND status IN ('pending','approved') ORDER BY id DESC LIMIT 1"
                );
                $existing->execute(array(':c' => $me['call'], ':f' => $me['fpn'], ':y' => $year));
                if ($existing->fetch()) {
                    $errors[] = 'You already have a pending or approved application for WAS-' . $year . '.';
                } else {
                    $snap = array();
                    foreach ($workedY as $st => $q) {
                        $snap[$st] = array(
                            'qso_id' => (int)$q['id'], 'call' => $q['callsign'],
                            'date' => $q['qso_date'], 'utc' => $q['utc'],
                            'mode' => $q['mode'], 'conf' => (int)$q['confirmed'],
                            'fp' => $q['fp'],
                        );
                    }
                    $stmt = $pdo->prepare(
                        "INSERT INTO applications (applicant_call, applicant_fpn, applicant_name, applied_at, status, year, snapshot)
                         VALUES (:c, :f, :n, :t, 'pending', :y, :s)"
                    );
                    $stmt->execute(array(
                        ':c' => $me['call'], ':f' => $me['fpn'], ':n' => $me['name'],
                        ':t' => time(), ':y' => $year, ':s' => json_encode($snap),
                    ));
                    $appRow = array(
                        'applicant_call' => $me['call'], 'applicant_fpn' => $me['fpn'],
                        'applicant_name' => $me['name'], 'applied_at' => time(),
                    );
                    fpwas_notify_admins($pdo, $appRow, $year);
                    header('Location: index.php?tab=yearly&year=' . $year . '&notice=' . urlencode('Application submitted for WAS-' . $year . '. An admin will review it.'));
                    exit;
                }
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
        // v4.8.0: one shared log - only a row with a country
        // is a DX QSO, so a WAS row id cannot be edited here.
        $own = $pdo->prepare("SELECT id FROM qsos WHERE id = :id AND owner_call = :c AND owner_fpn = :f AND TRIM(country) <> ''");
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
                // v4.8.0: the UPDATE sets country but not spc,
                // so a row carrying both keeps its state.
                $stmt = $pdo->prepare(
                    "UPDATE qsos SET callsign = :call, qso_date = :d, utc = :u, rst_sent = :rs,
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
        // v4.8.0: one shared log - only a row with a country
        // is a DX QSO, so a WAS row id cannot be deleted here.
        $stmt = $pdo->prepare("DELETE FROM qsos WHERE id = :id AND owner_call = :c AND owner_fpn = :f AND TRIM(country) <> ''");
        $stmt->execute(array(':id' => $id, ':c' => $me['call'], ':f' => $me['fpn']));
        header('Location: index.php?tab=dx&notice=' . urlencode('DX QSO deleted.'));
        exit;
    } elseif (fpwas_logged_in() && $action === 'dx_delete_all') {
        // Mass delete: every DX QSO owned by the logged-in
        // member only. Never touches another member's rows,
        // the WAS log, or applications or certificates.
        // v4.8.0: one shared log - only rows with a country
        // are DX QSOs. A row carrying both a state and a
        // country is one row, so deleting the DX log
        // removes it from the WAS log too.
        $me = fpwas_me();
        $stmt = $pdo->prepare("DELETE FROM qsos WHERE owner_call = :c AND owner_fpn = :f AND TRIM(country) <> ''");
        $stmt->execute(array(':c' => $me['call'], ':f' => $me['fpn']));
        header('Location: index.php?tab=dx&notice=' . urlencode('All your DX QSOs have been deleted.'));
        exit;
    } elseif (fpwas_logged_in() && $action === 'dx_conf') {
        $id = (int)(isset($_POST['id']) ? $_POST['id'] : 0);
        $conf = !empty($_POST['confirmed']) ? 1 : 0;
        $me = fpwas_me();
        $stmt = $pdo->prepare("UPDATE qsos SET confirmed = :conf, updated_at = :now WHERE id = :id AND owner_call = :c AND owner_fpn = :f AND TRIM(country) <> ''");
        $stmt->execute(array(':conf' => $conf, ':now' => time(), ':id' => $id, ':c' => $me['call'], ':f' => $me['fpn']));
        header('Location: index.php?tab=dx');
        exit;
    } elseif (fpwas_logged_in() && $action === 'dx_import_adif') {
        // v4.8.0: one shared log - the same unified import
        // as the WAS tab (one file populates both logs).
        $result = fpwas_do_adif_import($pdo, fpwas_me(), isset($_FILES['adif']) ? $_FILES['adif'] : null);
        $_SESSION['fpwas_dx_import'] = $result;
        header('Location: index.php?tab=dx&subtab=adif');
        exit;
    } elseif (fpwas_logged_in() && $action === 'dx_apply') {
        $me = fpwas_me();
        $next = fpwas_dx_next_level($pdo, $me['call'], $me['fpn']);
        if (!fpwas_awards_unlocked($me['fpn'])) {
            $errors[] = fpwas_awards_locked_message();
        } elseif ($next === null) {
            $errors[] = 'No DX level is ready to apply for yet - work more countries first.';
        } else {
            list($level, $levelName) = $next;
            // v4.7.0: the standard DX application is year =
            // 0. A yearly DX application (year > 0) is a
            // different award, so it does not block this one.
            $pend = $pdo->prepare(
                "SELECT id FROM dx_applications WHERE applicant_call = :c AND applicant_fpn = :f
                 AND year = 0 AND status = 'pending' ORDER BY id DESC LIMIT 1"
            );
            $pend->execute(array(':c' => $me['call'], ':f' => $me['fpn']));
            if ($pend->fetch()) {
                $errors[] = 'You already have a DX application pending - wait for the admin to review it before applying for the next level.';
            } else {
                $existing = $pdo->prepare(
                    "SELECT status FROM dx_applications WHERE applicant_call = :c AND applicant_fpn = :f
                     AND year = 0 AND level = :l AND status IN ('pending','approved') ORDER BY id DESC LIMIT 1"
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
                        "INSERT INTO dx_applications (applicant_call, applicant_fpn, applicant_name, applied_at, status, year, level, level_name, snapshot)
                         VALUES (:c, :f, :n, :t, 'pending', 0, :l, :ln, :s)"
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
    } elseif (fpwas_logged_in() && $action === 'dx_apply_year') {
        // Yearly DX (v4.7.0): apply for a DX level in one
        // calendar year, DX-{year}. Counts only DX QSOs
        // dated within that year - no cutoff. A yearly DX
        // application is a different award from the standard
        // one (and from another year's), so the checks below
        // are scoped to this year only.
        $me = fpwas_me();
        $year = (int)(isset($_POST['year']) ? $_POST['year'] : 0);
        $curYear = (int)date('Y');
        if (!fpwas_awards_unlocked($me['fpn'])) {
            $errors[] = fpwas_awards_locked_message();
        } elseif ($year < 2000 || $year > $curYear) {
            $errors[] = 'That year does not look right - pick a year up to ' . $curYear . '.';
        } else {
            $nextY = fpwas_dx_next_level_year($pdo, $me['call'], $me['fpn'], $year);
            if ($nextY === null) {
                $errors[] = 'No DX level is ready to apply for in ' . $year . ' yet - work more countries in ' . $year . ' first.';
            } else {
                list($level, $levelName) = $nextY;
                $pend = $pdo->prepare(
                    "SELECT id FROM dx_applications WHERE applicant_call = :c AND applicant_fpn = :f
                     AND year = :y AND status = 'pending' ORDER BY id DESC LIMIT 1"
                );
                $pend->execute(array(':c' => $me['call'], ':f' => $me['fpn'], ':y' => $year));
                if ($pend->fetch()) {
                    $errors[] = 'You already have a DX application pending for ' . $year . ' - wait for the admin to review it before applying for the next level.';
                } else {
                    $existing = $pdo->prepare(
                        "SELECT status FROM dx_applications WHERE applicant_call = :c AND applicant_fpn = :f
                         AND year = :y AND level = :l AND status IN ('pending','approved') ORDER BY id DESC LIMIT 1"
                    );
                    $existing->execute(array(':c' => $me['call'], ':f' => $me['fpn'], ':y' => $year, ':l' => $level));
                    if ($existing->fetch()) {
                        $errors[] = 'You already have a pending or approved application for the ' . $levelName . ' level in ' . $year . '.';
                    } else {
                        $workedDxY = fpwas_dx_worked_countries_year($pdo, $me['call'], $me['fpn'], $year);
                        $snap = array();
                        foreach ($workedDxY as $key => $q) {
                            $snap[$key] = array(
                                'country' => $q['country'],
                                'qso_id' => (int)$q['id'], 'call' => $q['callsign'],
                                'date' => $q['qso_date'], 'utc' => $q['utc'],
                                'mode' => $q['mode'], 'conf' => (int)$q['confirmed'],
                                'fp' => $q['fp'],
                            );
                        }
                        $stmt = $pdo->prepare(
                            "INSERT INTO dx_applications (applicant_call, applicant_fpn, applicant_name, applied_at, status, year, level, level_name, snapshot)
                             VALUES (:c, :f, :n, :t, 'pending', :y, :l, :ln, :s)"
                        );
                        $stmt->execute(array(
                            ':c' => $me['call'], ':f' => $me['fpn'], ':n' => $me['name'],
                            ':t' => time(), ':y' => $year, ':l' => $level, ':ln' => $levelName,
                            ':s' => json_encode($snap),
                        ));
                        $appRow = array(
                            'applicant_call' => $me['call'], 'applicant_fpn' => $me['fpn'],
                            'applicant_name' => $me['name'], 'applied_at' => time(),
                        );
                        fpwas_notify_admins_dx($pdo, $appRow, $level, $levelName, $year);
                        header('Location: index.php?tab=yearly&year=' . $year . '&notice=' . urlencode('DX application submitted for the ' . $levelName . ' level (' . $level . ' countries) in ' . $year . '. An admin will review it.'));
                        exit;
                    }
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
if (isset($_GET['tab']) && in_array($_GET['tab'], array('was', 'dx', 'yearly'), true)) {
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

// Logbook pagination (v4.7.4): page + per_page via GET. per_page is one
// of 10, 25, 50, 100 or 'all' (default 25 rows per page). The page is
// clamped to each logbook's total pages once the totals are known below.
// $perPageQ is the value as it appears in URLs ('all' or a number).
$perPage = 25;
if (isset($_GET['per_page'])) {
    $pp = $_GET['per_page'];
    if ($pp === 'all') { $perPage = 'all'; }
    elseif (in_array((int)$pp, array(10, 25, 50, 100), true)) { $perPage = (int)$pp; }
}
$perPageQ = ($perPage === 'all') ? 'all' : (int)$perPage;
$page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;

// ADIF export (GET): the logged-in member's whole log as a
// .adi download. FP# goes into COMMENT as "FP#-1234" so it
// round-trips through the import; Conf becomes QSL_RCVD.
// v4.8.0: one shared log - the WAS export is the qsos rows
// with an SPC set.
if (isset($_GET['action']) && $_GET['action'] === 'export_adif') {
    if (!fpwas_logged_in()) {
        header('Location: index.php');
        exit;
    }
    $me = fpwas_me();
    $stmt = $pdo->prepare(
        "SELECT * FROM qsos WHERE owner_call = :c AND owner_fpn = :f
         AND TRIM(spc) <> ''
         ORDER BY qso_date ASC, utc ASC, id ASC"
    );
    $stmt->execute(array(':c' => $me['call'], ':f' => $me['fpn']));
    $rows = $stmt->fetchAll();
    $adi = "Flying Pigs WAS Award - log export for " . $me['call'] . " (" . ((int)$me['fpn'] !== 0 ? 'FP# ' . fpwas_fmt_fp($me['fpn']) : 'Javelina') . ")\n"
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
        // v4.8.0: one shared log - a row may also carry a
        // country (it counts for DX too); write it so the
        // export round-trips through the unified import.
        if (trim((string)$r['country']) !== '') {
            $fields['COUNTRY'] = fpwas_adif_value($r['country']);
        }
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
// v4.8.0: one shared log - the DX log is the qsos rows with
// a country set. A row may also carry a state (it counts
// for WAS too); STATE is written then, so the export
// round-trips through the unified import.
if (isset($_GET['action']) && $_GET['action'] === 'export_dx_adif') {
    if (!fpwas_logged_in()) {
        header('Location: index.php');
        exit;
    }
    $me = fpwas_me();
    $stmt = $pdo->prepare(
        "SELECT * FROM qsos WHERE owner_call = :c AND owner_fpn = :f
         AND TRIM(country) <> ''
         ORDER BY qso_date ASC, utc ASC, id ASC"
    );
    $stmt->execute(array(':c' => $me['call'], ':f' => $me['fpn']));
    $rows = $stmt->fetchAll();
    $adi = "Flying Pigs DX Award - log export for " . $me['call'] . " (" . ((int)$me['fpn'] !== 0 ? 'FP# ' . fpwas_fmt_fp($me['fpn']) : 'Javelina') . ")\n"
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
        // v4.8.0: a row may also carry a state (it counts
        // for WAS too); write it so the export round-trips.
        if (trim((string)$r['spc']) !== '') {
            $fields['STATE'] = $r['spc'];
        }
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
$qsosPage = array();
$qsoTotal = 0;
$wasPages = 1;
$wasPage = 1;
$worked = array();
$summary = array();
$myApp = null;
$editRow = null;
$dxQsos = array();
$dxQsosPage = array();
$dxTotal = 0;
$dxPages = 1;
$dxPage = 1;
$dxWorked = array();
$dxSummary = array();
$myDxApp = null;
$dxEditRow = null;
$dxNextLevel = null;
$myGpAwards = array();
$mySdAwards = array();
// CONUS mini award (v4.7.0): auto-issued at 48/48, so
// these hold the member's award rows (or false) once the
// check below has run.
$myConus = false;
$myYearConus = false;
$conusWorked = array();
$conusWorkedYear = array();
// Yearly awards (v4.7.0): the selected calendar year.
// v4.7.1: it defaults to the most recent year the member
// has QSOs in when the current year has none; an
// explicitly picked year always wins. One QSO can count
// toward several awards at once, so the yearly views sit
// alongside the standard ones, not instead of them.
$curYear = (int)date('Y');
$selYear = $curYear;
$yearRequested = false;
if (isset($_GET['year']) && preg_match('/^\d{4}$/', (string)$_GET['year'])) {
    $y = (int)$_GET['year'];
    if ($y >= 2000 && $y <= $curYear) { $selYear = $y; $yearRequested = true; }
}
$yearTabYears = array($curYear);
$yearSummary = array();
$yearDxSummary = array();
$wasQsoYears = array();
$dxQsoYears = array();
$yearQsoTotal = 0; $yearQsoNoSpc = 0;
$yearDxQsoTotal = 0; $yearDxQsoNoCountry = 0;
$stdQsoNoSpc = 0;
$yearWorked = array();
$myYearApp = null;
$myYearGpAwards = array();
$dxWorkedYear = array();
$dxNextLevelYear = null;
$myYearDxApp = null;
$myYearSdAwards = array();
if ($me) {
    // v4.8.0: one shared log - the WAS logbook is the qsos
    // rows with an SPC set. A row with a country but no
    // state is a DX QSO and does not belong here.
    $stmt = $pdo->prepare("SELECT * FROM qsos WHERE owner_call = :c AND owner_fpn = :f AND TRIM(spc) <> '' ORDER BY qso_date DESC, utc DESC, id DESC");
    $stmt->execute(array(':c' => $me['call'], ':f' => $me['fpn']));
    $qsos = $stmt->fetchAll();
    // v4.8.0: the "no usable state" notes below need a
    // wider set than the logbook: a row with neither a
    // state nor a country was logged but cannot count for
    // either award, and the note must say so - it must not
    // vanish from the count just because the logbook only
    // shows rows with a state. So the notes count the rows
    // with a state set plus the rows with no country at
    // all; a DX-only row (country set, no state) belongs
    // in the DX note, not here.
    $stmt = $pdo->prepare("SELECT * FROM qsos WHERE owner_call = :c AND owner_fpn = :f AND (TRIM(spc) <> '' OR TRIM(country) = '')");
    $stmt->execute(array(':c' => $me['call'], ':f' => $me['fpn']));
    $qsosWasNote = $stmt->fetchAll();
    // v4.7.4 pagination: the full $qsos array stays, because the yearly
    // notes below loop over it; the table shows one page sliced from it.
    $qsoTotal = count($qsos);
    $wasPages = ($perPage === 'all') ? 1 : max(1, (int)ceil($qsoTotal / $perPage));
    $wasPage = min(max(1, $page), $wasPages);
    $qsosPage = ($perPage === 'all') ? $qsos : array_slice($qsos, ($wasPage - 1) * $perPage, $perPage);
    $worked = fpwas_worked_states($pdo, $me['call'], $me['fpn']);
    $summary = fpwas_state_summary($pdo, $me['call'], $me['fpn']);
    // v4.7.0: the standard application is year = 0; a
    // yearly application lives in the same table with its
    // year, and is loaded separately below.
    $stmt = $pdo->prepare("SELECT * FROM applications WHERE applicant_call = :c AND applicant_fpn = :f AND year = 0 ORDER BY id DESC LIMIT 1");
    $stmt->execute(array(':c' => $me['call'], ':f' => $me['fpn']));
    $myApp = $stmt->fetch();
    if (!empty($_GET['edit'])) {
        // v4.7.4: fetch the edit row by id directly (owner-checked) so
        // editing works even when the QSO is not on the current page.
        $id = (int)$_GET['edit'];
        // v4.8.0: one shared log - only a row with an SPC
        // is a WAS QSO.
        $stmt = $pdo->prepare("SELECT * FROM qsos WHERE id = :id AND owner_call = :c AND owner_fpn = :f AND TRIM(spc) <> '' LIMIT 1");
        $stmt->execute(array(':id' => $id, ':c' => $me['call'], ':f' => $me['fpn']));
        $editRow = $stmt->fetch();
        if (!$editRow) $editRow = null;
    }
    // v4.8.0: one shared log - the DX logbook is the qsos
    // rows with a country set. A row with a state but no
    // country is a WAS QSO and does not belong here. The
    // full array also feeds the yearly notes below, which
    // count the DX QSOs in the selected year and the ones
    // with no usable country.
    $stmt = $pdo->prepare("SELECT * FROM qsos WHERE owner_call = :c AND owner_fpn = :f AND TRIM(country) <> '' ORDER BY qso_date DESC, utc DESC, id DESC");
    $stmt->execute(array(':c' => $me['call'], ':f' => $me['fpn']));
    $dxQsos = $stmt->fetchAll();
    // v4.7.4 pagination: same as the WAS log - the full array stays for
    // the yearly notes, the table shows one page sliced from it.
    $dxTotal = count($dxQsos);
    $dxPages = ($perPage === 'all') ? 1 : max(1, (int)ceil($dxTotal / $perPage));
    $dxPage = min(max(1, $page), $dxPages);
    $dxQsosPage = ($perPage === 'all') ? $dxQsos : array_slice($dxQsos, ($dxPage - 1) * $perPage, $perPage);
    $dxWorked = fpwas_dx_worked_countries($pdo, $me['call'], $me['fpn']);
    $dxSummary = fpwas_dx_summary($pdo, $me['call'], $me['fpn']);
    $dxNextLevel = fpwas_dx_next_level($pdo, $me['call'], $me['fpn']);
    // v4.7.0: the standard DX application is year = 0; a
    // yearly DX application is loaded separately below.
    $stmt = $pdo->prepare("SELECT * FROM dx_applications WHERE applicant_call = :c AND applicant_fpn = :f AND year = 0 ORDER BY id DESC LIMIT 1");
    $stmt->execute(array(':c' => $me['call'], ':f' => $me['fpn']));
    $myDxApp = $stmt->fetch();
    $myGpAwards = fpwas_my_special_awards($pdo, $me['call'], $me['fpn'], 'golden_pig');
    $mySdAwards = fpwas_my_special_awards($pdo, $me['call'], $me['fpn'], 'sky_dancers');
    // Yearly awards (v4.7.0) for the selected year: the
    // year selector lists the years this member has QSOs
    // in, plus the current year and the selected year, so
    // the selection is always in the list.
    // v4.7.1: keep the raw year lists (years the member
    // has QSOs in) so the yearly view can default to the
    // most recent year with QSOs when the current year
    // has none - otherwise a member whose log is all from
    // earlier years sees a bare 0/50 for the current year
    // and thinks the yearly award is broken. An
    // explicitly picked year always wins.
    $wasQsoYears = fpwas_years_with_qsos($pdo, $me['call'], $me['fpn']);
    $dxQsoYears = fpwas_dx_years_with_qsos($pdo, $me['call'], $me['fpn']);
    if (!$yearRequested) {
        $allQsoYears = array_unique(array_merge($wasQsoYears, $dxQsoYears));
        if (!empty($allQsoYears) && !in_array($curYear, $allQsoYears, true)) {
            $selYear = max($allQsoYears);
        }
    }
    // v4.7.2: one year list for the Yearly tab - every year
    // with QSOs in either log, plus the current year, newest
    // first. The year tabs at the top of the Yearly tab are
    // built from this list.
    $yearTabYears = array_unique(array_merge($wasQsoYears, $dxQsoYears));
    if (!in_array($curYear, $yearTabYears, true)) { $yearTabYears[] = $curYear; }
    if (!in_array($selYear, $yearTabYears, true)) { $yearTabYears[] = $selYear; }
    rsort($yearTabYears);
    // Per-state / per-country summaries for the selected
    // year, so the Yearly tab can draw its own maps: the US
    // map lights up the states worked in that year, the
    // world map the countries worked in that year. Same
    // windows as the yearly counting (calendar year, no
    // cutoff); the standard summaries keep the cutoff.
    $yearSummary = fpwas_state_summary_in($pdo, $me['call'], $me['fpn'], $selYear . '-01-01', $selYear . '-12-31');
    $yearDxSummary = fpwas_dx_summary_in($pdo, $me['call'], $me['fpn'], $selYear . '-01-01', $selYear . '-12-31');
    $yearWorked = fpwas_worked_states_year($pdo, $me['call'], $me['fpn'], $selYear);
    $stmt = $pdo->prepare("SELECT * FROM applications WHERE applicant_call = :c AND applicant_fpn = :f AND year = :y ORDER BY id DESC LIMIT 1");
    $stmt->execute(array(':c' => $me['call'], ':f' => $me['fpn'], ':y' => $selYear));
    $myYearApp = $stmt->fetch();
    $myYearGpAwards = fpwas_my_special_awards($pdo, $me['call'], $me['fpn'], 'golden_pig', $selYear);
    $dxWorkedYear = fpwas_dx_worked_countries_year($pdo, $me['call'], $me['fpn'], $selYear);
    $dxNextLevelYear = fpwas_dx_next_level_year($pdo, $me['call'], $me['fpn'], $selYear);
    $stmt = $pdo->prepare("SELECT * FROM dx_applications WHERE applicant_call = :c AND applicant_fpn = :f AND year = :y ORDER BY id DESC LIMIT 1");
    $stmt->execute(array(':c' => $me['call'], ':f' => $me['fpn'], ':y' => $selYear));
    $myYearDxApp = $stmt->fetch();
    $myYearSdAwards = fpwas_my_special_awards($pdo, $me['call'], $me['fpn'], 'sky_dancers', $selYear);
    // v4.7.1: plain-English yearly notes - how many QSOs
    // the member has in the selected year, and how many
    // of them have no usable state (WAS) or country (DX)
    // and so cannot count toward any award. A 0/50 must
    // never be silent when QSOs exist but cannot count.
    // Same for the standard award: QSOs on/after the
    // cutoff with no usable state cannot count either.
    $yearQsoTotal = 0; $yearQsoNoSpc = 0;
    foreach ($qsosWasNote as $q) {
        $d = trim((string)$q['qso_date']);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) { continue; }
        if ((int)substr($d, 0, 4) !== $selYear) { continue; }
        $yearQsoTotal++;
        if (!fpwas_countable_spc($q['spc'])) { $yearQsoNoSpc++; }
    }
    $yearDxQsoTotal = 0; $yearDxQsoNoCountry = 0;
    foreach ($dxQsos as $q) {
        $d = trim((string)$q['qso_date']);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) { continue; }
        if ((int)substr($d, 0, 4) !== $selYear) { continue; }
        $yearDxQsoTotal++;
        if (fpwas_dx_norm_country($q['country']) === '') { $yearDxQsoNoCountry++; }
    }
    $stdQsoNoSpc = 0;
    foreach ($qsosWasNote as $q) {
        if (fpwas_counts_from($q['qso_date']) && !fpwas_countable_spc($q['spc'])) { $stdQsoNoSpc++; }
    }
    // CONUS mini award (v4.7.0): auto-issued at 48/48, so
    // the check runs here, when the progress is computed -
    // the award appears the moment the member looks at the
    // page after working the 48th state. Standard (year 0,
    // cutoff) and the selected year (no cutoff).
    $conusWorked = fpwas_worked_conus($pdo, $me['call'], $me['fpn']);
    $myConus = fpwas_maybe_issue_conus($pdo, $me['call'], $me['fpn'], $me['name'], 0);
    $conusWorkedYear = fpwas_worked_conus_year($pdo, $me['call'], $me['fpn'], $selYear);
    $myYearConus = fpwas_maybe_issue_conus($pdo, $me['call'], $me['fpn'], $me['name'], $selYear);
    if (!empty($_GET['dx_edit'])) {
        // v4.7.4: fetch the edit row by id directly (owner-checked) so
        // editing works even when the QSO is not on the current page.
        $id = (int)$_GET['dx_edit'];
        // v4.8.0: one shared log - only a row with a
        // country is a DX QSO.
        $stmt = $pdo->prepare("SELECT * FROM qsos WHERE id = :id AND owner_call = :c AND owner_fpn = :f AND TRIM(country) <> '' LIMIT 1");
        $stmt->execute(array(':id' => $id, ':c' => $me['call'], ':f' => $me['fpn']));
        $dxEditRow = $stmt->fetch();
        if (!$dxEditRow) $dxEditRow = null;
    }
}
$holders = $pdo->query(
    "SELECT applicant_call, applicant_name, cert_number, approved_at FROM applications
     WHERE status = 'approved' AND year = 0 ORDER BY cert_number ASC"
)->fetchAll();
$dxHolders = $pdo->query(
    "SELECT applicant_call, applicant_name, cert_number, level, level_name, approved_at FROM dx_applications
     WHERE status = 'approved' AND year = 0 ORDER BY cert_number ASC"
)->fetchAll();
$gpHolders = fpwas_special_awards($pdo, 'golden_pig');
$sdHolders = fpwas_special_awards($pdo, 'sky_dancers');
// Yearly holders (v4.7.0): every year, newest year first.
$yearHolders = $pdo->query(
    "SELECT applicant_call, applicant_name, cert_number, year, approved_at FROM applications
     WHERE status = 'approved' AND year > 0 ORDER BY year DESC, cert_number ASC"
)->fetchAll();
$yearDxHolders = $pdo->query(
    "SELECT applicant_call, applicant_name, cert_number, year, level, level_name, approved_at FROM dx_applications
     WHERE status = 'approved' AND year > 0 ORDER BY year DESC, cert_number ASC"
)->fetchAll();
$yearGpHolders = $pdo->query(
    "SELECT applicant_call, applicant_name, cert_number, year, approved_at FROM special_awards
     WHERE award_type = 'golden_pig' AND year > 0 ORDER BY year DESC, cert_number ASC"
)->fetchAll();
$yearSdHolders = $pdo->query(
    "SELECT applicant_call, applicant_name, cert_number, year, level, level_name, approved_at FROM special_awards
     WHERE award_type = 'sky_dancers' AND year > 0 ORDER BY year DESC, cert_number ASC"
)->fetchAll();
// CONUS holders (v4.7.0): auto-issued, so every row is an
// issued certificate - standard first, then yearly.
$conusHolders = $pdo->query(
    "SELECT applicant_call, applicant_name, cert_number, awarded_at FROM conus_awards
     WHERE year = 0 ORDER BY cert_number ASC"
)->fetchAll();
$yearConusHolders = $pdo->query(
    "SELECT applicant_call, applicant_name, cert_number, year, awarded_at FROM conus_awards
     WHERE year > 0 ORDER BY year DESC, cert_number ASC"
)->fetchAll();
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
    <p class="credit">Graphics: Tess &mdash; K3TEA, FP#-5173</p>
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
  <p><strong>No FP number?</strong> Leave the FP# field blank. You will get a <strong>Javelina</strong> account (the club's word for a station that is not a Flying Pig) and can log QSOs and track your progress right away. <strong>Awards unlock when you join Flying Pigs</strong> &mdash; after joining, log in again and your account converts to a member account automatically, with your log intact. A callsign that is on the club roster cannot register as a Javelina &mdash; enter your FP number instead.</p>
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
    <li><strong>Only QSOs dated 8 December 2026 or later count</strong> toward the standard Worked All States and DX awards &mdash; the award program launched on that date. Older QSOs stay in your logbook but do not count.</li>
    <li><strong>Yearly WAS (WAS-2026, WAS-2027, &hellip;):</strong> work all 50 states with QSOs dated within one calendar year, and apply for that year's award. The yearly award counts only QSOs from that year, and the 8 December 2026 cutoff does not apply to it &mdash; a QSO from March 2026 counts for WAS-2026. One QSO can count toward several awards at once. The yearly <strong>Golden Pig</strong> goes to a member who works all 50 states in a year with FP members only. The yearly <strong>DX Award</strong> (DX-2026, &hellip;) and yearly <strong>Sky Dancers</strong> work the same way, by year.</li>
    <li>A station with no FP number is a <strong>Javelina</strong> (the club's word for a station that is not a Flying Pig). A Javelina QSO is logged and it counts toward the award.</li>
    <li>Tick the Conf box on a QSO once you have confirmed it. Conf does not change the count &mdash; the admin is the final check.</li>
    <li><strong>Awards are for Flying Pig members.</strong> A Javelina account can log QSOs and track progress, but cannot apply for or earn an award until its owner joins the club &mdash; then the account converts automatically on the next login and the existing log counts.</li>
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
  // CONUS progress (v4.7.0): the 48 contiguous states.
  $conusNeeded = array();
  foreach (fpwas_conus_states() as $cc) { if (!isset($conusWorked[$cc])) { $conusNeeded[] = $cc; } }
  $conusWorkedYearCount = count($conusWorkedYear);
  $conusNeededYear = array();
  foreach (fpwas_conus_states() as $cc) { if (!isset($conusWorkedYear[$cc])) { $conusNeededYear[] = $cc; } }
?>
<div class="tabs" role="tablist">
  <button type="button" class="tab-btn<?php echo $activeTab === 'was' ? ' active' : ''; ?>" data-tab="tab-was" role="tab" aria-selected="<?php echo $activeTab === 'was' ? 'true' : 'false'; ?>">WAS Award</button>
  <button type="button" class="tab-btn<?php echo $activeTab === 'dx' ? ' active' : ''; ?>" data-tab="tab-dx" role="tab" aria-selected="<?php echo $activeTab === 'dx' ? 'true' : 'false'; ?>">DX Award</button>
  <button type="button" class="tab-btn<?php echo $activeTab === 'yearly' ? ' active' : ''; ?>" data-tab="tab-yearly" role="tab" aria-selected="<?php echo $activeTab === 'yearly' ? 'true' : 'false'; ?>">Yearly WAS Awards</button>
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
  <p class="fine">Only QSOs dated <strong>8 December 2026 or later</strong> count toward the award &mdash; the program launched on that date. Older QSOs stay in your logbook but do not count, and are shown muted. A QSO dated in an earlier year can still count toward that year's yearly award (WAS-2025, WAS-2026, &hellip;) &mdash; see the Yearly WAS Awards tab.</p>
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
        <td><input name="fp" size="6" placeholder="-1234"></td>
        <td><input name="comment" size="14" placeholder="Comment"></td>
        <td><input type="checkbox" name="confirmed" value="1"></td>
        <td><button type="submit" class="btn btn-small">Add QSO</button></td>
      </tr>
    </table>
  </form>
  <?php if (fpwas_qrz_enabled()): ?><p class="fine">Leave SPC blank to look the state up on QRZ. A state you type in is never looked up; QRZ is only used when the state is missing.</p><?php endif; ?>
  <?php echo fpwas_pager_bar('was', $wasPage, $wasPages, $qsoTotal, $perPage, true); ?>
  <table class="log">
    <tr><th>Call</th><th>Date</th><th>UTC</th><th>Sent RST</th><th>Rcvd RST</th><th>Band</th><th>KHz</th><th>Mode</th><th>Name</th><th>SPC</th><th>FP#</th><th>Comment</th><th>Conf</th><th>Edit / Delete</th></tr>
      <?php foreach ($qsosPage as $q): ?>
      <?php $countsSpc = fpwas_countable_spc($q['spc']); ?>
      <?php $countsDate = fpwas_counts_from($q['qso_date']); ?>
      <?php $counts = $countsSpc && $countsDate; ?>
      <?php $countWhy = !$countsSpc ? 'not a US state' : (!$countsDate ? 'dated before 8 December 2026' : ''); ?>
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
        <td><?php echo fpwas_comment_cell($q['comment'], !$counts ? $countWhy : ''); ?></td>
        <td>
          <form method="post" action="index.php" class="conf-form">
            <input type="hidden" name="action" value="conf">
            <input type="hidden" name="id" value="<?php echo (int)$q['id']; ?>">
            <input type="checkbox" name="confirmed" value="1"<?php echo (int)$q['confirmed'] ? ' checked' : ''; ?> onchange="this.form.submit()">
          </form>
        </td>
        <td>
          <a class="btn btn-small" href="index.php?edit=<?php echo (int)$q['id']; ?>&amp;page=<?php echo $wasPage; ?>&amp;per_page=<?php echo $perPageQ; ?>">Edit</a>
          <form method="post" action="index.php" class="inline-form" onsubmit="return confirm('Delete this QSO?');">
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="id" value="<?php echo (int)$q['id']; ?>">
            <button type="submit" class="btn btn-small btn-danger">Delete</button>
          </form>
        </td>
      </tr>
      <?php endforeach; ?>
      <?php if ($qsoTotal === 0): ?>
      <tr><td colspan="14">No QSOs logged yet. Add your first one above, or import an ADIF file.</td></tr>
      <?php endif; ?>
  </table>
  <?php echo fpwas_pager_bar('was', $wasPage, $wasPages, $qsoTotal, $perPage, false); ?>
  <?php if ($qsoTotal > 0): ?>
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
  <p class="fine">Only QSOs dated <strong>8 December 2026 or later</strong> count toward this award &mdash; the program launched on that date. Older QSOs are in your logbook but do not count here. They can still count toward a yearly award &mdash; see the Yearly WAS Awards tab.</p>
  <p class="summary-line">
    <strong><?php echo $workedCount; ?></strong> states worked &nbsp;&middot;&nbsp;
    <strong><?php echo $fpWorkedCount; ?></strong> of those with an FP# &nbsp;&middot;&nbsp;
    <strong><?php echo $confirmedCount; ?></strong> of those confirmed &nbsp;&middot;&nbsp;
    <strong><?php echo count($needed); ?></strong> still needed.
  </p>
  <?php if ($stdQsoNoSpc > 0): ?>
    <div class="notice box"><p><strong><?php echo $stdQsoNoSpc; ?> of your QSOs dated on or after 8 December 2026 have no usable state</strong> and cannot count toward this award. Re-import them with STATE, or enable the QRZ lookup so the state is filled in automatically.</p></div>
  <?php endif; ?>
  <?php if (!empty($needed)): ?>
    <p>Still needed: <strong><?php echo fpwas_esc(implode(', ', $needed)); ?></strong></p>
  <?php else: ?>
    <p><strong>All 50 states worked!</strong> Apply for the award below.</p>
  <?php endif; ?>
  <p class="summary-line"><span class="conus-badge"><?php echo fpwas_uncle_sam_pig_svg('conus-badge-svg'); ?></span> <strong>CONUS: <?php echo count($conusWorked); ?> / 48 states</strong> &nbsp;&middot;&nbsp; the 48 contiguous states (Alaska and Hawaii excluded &mdash; the hardest to work on QRP, so CONUS is the milestone on the way to the full 50).</p>
  <?php if (!empty($conusNeeded)): ?>
    <p>Still needed for CONUS: <strong><?php echo fpwas_esc(implode(', ', $conusNeeded)); ?></strong></p>
  <?php else: ?>
    <p><strong>All 48 CONUS states worked!</strong></p>
  <?php endif; ?>
  <?php if ($myConus): ?>
    <div class="notice box"><p><strong>&#9733; Worked All CONUS earned!</strong> Certificate <?php echo fpwas_esc($myConus['cert_number']); ?>, awarded <?php echo date('Y-m-d', (int)$myConus['awarded_at']); ?>. No application needed &mdash; CONUS is issued automatically at 48/48.
    <a class="btn" href="certificate.php?type=conus&amp;id=<?php echo (int)$myConus['id']; ?>">Collect your CONUS certificate</a></p></div>
  <?php endif; ?>
  <?php if ($goldenPigReady): ?>
    <div class="notice box"><p><strong>&#9733; You qualify for the Golden Pig!</strong> All 50 states were worked with Flying Pig members. When an admin approves your application, the Golden Pig certificate is issued with your Worked All States certificate.</p></div>
  <?php elseif (count($worked) >= 50): ?>
    <p><strong>You qualify for the standard award.</strong> Work an FP member in these states to also earn the Golden Pig: <strong><?php echo fpwas_esc(implode(', ', $javelinaOnly)); ?></strong></p>
  <?php elseif (!empty($javelinaOnly)): ?>
    <p class="fine">Work an FP member in these states to count them toward the Golden Pig too: <strong><?php echo fpwas_esc(implode(', ', $javelinaOnly)); ?></strong></p>
  <?php endif; ?>
  <?php if (!empty($javelinaOnly)): ?>
    <p class="fine">Worked without an FP# yet: <strong><?php echo fpwas_esc(implode(', ', $javelinaOnly)); ?></strong> &mdash; those states count toward the award.</p>
  <?php endif; ?>
  <div class="map-wrap">
    <?php echo fpwas_us_map_svg($summary); ?>
    <div class="map-legend">
      <span class="legend-swatch st-confirmed"></span> Worked + confirmed
      <span class="legend-swatch st-worked"></span> Worked, not confirmed
      <span class="legend-swatch st-javelina"></span> Worked, no FP# yet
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
  <p class="fine">A state counts when a logged QSO has that SPC &mdash; an FP number is optional. DC counts as Maryland. A QSO with no FP number is a Javelina &mdash; it counts toward the award. Conf (&#10003;) is shown for your records and the admin &mdash; it does not change the count.</p>

  <?php if ((int)$me['fpn'] === 0): ?>
    <div class="notice box"><p><strong>Awards unlock when you join Flying Pigs.</strong> Keep logging &mdash; your QSOs are saved and count once you are a member. After joining, log in again and your account converts automatically.</p></div>
  <?php elseif (count($worked) >= 50 && (!$myApp || $myApp['status'] === 'rejected')): ?>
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

  <h3>Worked All CONUS holders</h3>
  <p class="fine">CONUS is the 48 contiguous states (Alaska and Hawaii excluded). It is issued automatically at 48/48 &mdash; no application, no admin step &mdash; as the milestone on the way to the full 50. The certificate shows a winged pig dressed as Uncle Sam.</p>
  <?php if (empty($conusHolders)): ?>
    <p>No CONUS certificates issued yet.</p>
  <?php else: ?>
    <table class="holders">
      <tr><th>Certificate</th><th>Callsign</th><th>Name</th><th>Date issued</th></tr>
      <?php foreach ($conusHolders as $h): ?>
      <tr>
        <td><?php echo fpwas_esc($h['cert_number']); ?></td>
        <td><?php echo fpwas_esc($h['applicant_call']); ?></td>
        <td><?php echo fpwas_esc($h['applicant_name']); ?></td>
        <td><?php echo $h['awarded_at'] ? date('Y-m-d', (int)$h['awarded_at']) : ''; ?></td>
      </tr>
      <?php endforeach; ?>
    </table>
  <?php endif; ?>

  </div>
  <div class="subtab-panel" id="subtab-was-adif" data-subtab="adif" role="tabpanel"<?php echo $activeSubtab === 'adif' ? '' : ' hidden'; ?>>

  <h3>Import ADIF</h3>
  <p>Log elsewhere? Upload an .adi file from your logger (up to 2 MB, 5000 QSOs per import). CALL, date, time, RSTs, band (or frequency), mode, name, state, country and comment are imported. The band is required &mdash; a record with a BAND field uses it, otherwise the band is worked out from FREQ, and a record with neither is skipped. The exact frequency is optional. One import fills both logs: a record with a state goes into your WAS log, a record with a country goes into your DX log, and a record with both counts for both awards &mdash; you never need to import the same file twice. A QSO already in your log (same call, date and UTC) is skipped as a duplicate. Records that fail the same checks as a manual entry are skipped and listed. If a record has no FP number it is still imported and it counts &mdash; edit it afterwards to add the FP# so it also counts toward the Golden Pig or Sky Dancers. If a record has no state or country, the location is looked up on QRZ when QRZ is set up (the lookup checks an internal cache first, and a state or country the file gives is never looked up).</p>
  <form method="post" action="index.php" enctype="multipart/form-data" class="import-form">
    <input type="hidden" name="action" value="import_adif">
    <label>ADIF file (.adi) <input name="adif" type="file" accept=".adi" required></label>
    <button type="submit" class="btn">Import ADIF</button>
  </form>

  <?php if ($importResult): ?>
    <div class="notice box">
      <p><strong>ADIF import:</strong>
      <?php echo (int)count($importResult['imported']); ?> imported (<?php echo (int)$importResult['imported_was']; ?> WAS, <?php echo (int)$importResult['imported_dx']; ?> DX),
      <?php echo (int)count($importResult['duplicates']); ?> duplicates skipped,
      <?php echo (int)count($importResult['invalid']); ?> invalid skipped,
      <?php echo (int)count($importResult['missing_fp']); ?> imported without an FP number.
      <?php if (!empty($importResult['qrz_filled'])): ?> <?php echo (int)$importResult['qrz_filled']; ?> locations filled in from QRZ.<?php endif; ?>
      <?php if (!empty($importResult['before_cutoff'])): ?> <?php echo (int)$importResult['before_cutoff']; ?> imported QSO(s) are dated before 8 December 2026 and do not count toward the award.<?php endif; ?>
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
        <p><strong>Imported without an FP number</strong> &mdash; click Edit to add the FP#:</p>
        <ul>
          <?php foreach ($importResult['missing_fp'] as $mf): ?>
          <li><?php echo fpwas_esc($mf['call']); ?>, <?php echo fpwas_esc($mf['date']); ?>, <?php echo fpwas_esc(trim((string)$mf['spc']) !== '' ? $mf['spc'] : $mf['country']); ?> &mdash; <?php if ($mf['kind'] === 'dx'): ?><a href="index.php?tab=dx&amp;dx_edit=<?php echo (int)$mf['id']; ?>">Edit</a><?php else: ?><a href="index.php?edit=<?php echo (int)$mf['id']; ?>">Edit</a><?php endif; ?></li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </div>
  <?php endif; ?>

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
  <p>Work stations <strong>outside the United States and Canada</strong> (the club's PigWalk rule: "Canada:US Contacts not considered DX"). A country counts when you have a logged DX QSO there &mdash; an FP number is optional, both sides QRP. A Javelina (no FP number) is logged and counts. Countries are counted distinct, case-insensitively. Levels are applied for in turn, and each earns its own certificate.</p>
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
  <p class="fine">Only QSOs dated <strong>8 December 2026 or later</strong> count toward the award &mdash; the program launched on that date. Older QSOs stay in your logbook but do not count, and are shown muted. A QSO dated in an earlier year can still count toward that year's yearly DX award (DX-2025, DX-2026, &hellip;) &mdash; see the Yearly WAS Awards tab.</p>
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
        <td><input name="fp" size="6" placeholder="-1234"></td>
        <td><input name="comment" size="14" placeholder="Comment"></td>
        <td><input type="checkbox" name="confirmed" value="1"></td>
        <td><button type="submit" class="btn btn-small">Add DX QSO</button></td>
      </tr>
    </table>
  </form>
  <?php if (fpwas_qrz_enabled()): ?><p class="fine">Leave Country blank to look it up on QRZ. A country you type in is never looked up; QRZ is only used when the country is missing.</p><?php endif; ?>
  <?php echo fpwas_pager_bar('dx', $dxPage, $dxPages, $dxTotal, $perPage, true); ?>
  <table class="log">
    <tr><th>Call</th><th>Date</th><th>UTC</th><th>Sent RST</th><th>Rcvd RST</th><th>Band</th><th>KHz</th><th>Mode</th><th>Name</th><th>Country</th><th>FP#</th><th>Comment</th><th>Conf</th><th>Edit / Delete</th></tr>
      <?php foreach ($dxQsosPage as $q): ?>
      <?php $dxCounts = fpwas_counts_from($q['qso_date']); // v4.7.0: only QSOs dated 2026-12-08 or later count (a DX QSO counts with or without an FP#) ?>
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
        <td><?php echo fpwas_comment_cell($q['comment'], !$dxCounts ? 'dated before 8 December 2026' : ''); ?></td>
        <td>
          <form method="post" action="index.php" class="conf-form">
            <input type="hidden" name="action" value="dx_conf">
            <input type="hidden" name="id" value="<?php echo (int)$q['id']; ?>">
            <input type="checkbox" name="confirmed" value="1"<?php echo (int)$q['confirmed'] ? ' checked' : ''; ?> onchange="this.form.submit()">
          </form>
        </td>
        <td>
          <a class="btn btn-small" href="index.php?tab=dx&amp;dx_edit=<?php echo (int)$q['id']; ?>&amp;page=<?php echo $dxPage; ?>&amp;per_page=<?php echo $perPageQ; ?>">Edit</a>
          <form method="post" action="index.php" class="inline-form" onsubmit="return confirm('Delete this DX QSO?');">
            <input type="hidden" name="action" value="dx_delete">
            <input type="hidden" name="id" value="<?php echo (int)$q['id']; ?>">
            <button type="submit" class="btn btn-small btn-danger">Delete</button>
          </form>
        </td>
      </tr>
      <?php endforeach; ?>
      <?php if ($dxTotal === 0): ?>
      <tr><td colspan="14">No DX QSOs logged yet. Add your first one above, or import an ADIF file below.</td></tr>
      <?php endif; ?>
  </table>
  <?php echo fpwas_pager_bar('dx', $dxPage, $dxPages, $dxTotal, $perPage, false); ?>
  <?php if ($dxTotal > 0): ?>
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
  <p class="fine">Only QSOs dated <strong>8 December 2026 or later</strong> count toward this award &mdash; the program launched on that date. Older QSOs are in your logbook but do not count here. They can still count toward a yearly DX award &mdash; see the Yearly WAS Awards tab.</p>
  <p class="summary-line">
    <strong><?php echo $dxCount; ?></strong> countries worked &nbsp;&middot;&nbsp;
    <strong><?php echo $dxFpCount; ?></strong> of those with an FP# &nbsp;&middot;&nbsp;
    <strong><?php echo $dxConfirmed; ?></strong> of those confirmed.
  </p>
  <?php if ((int)$me['fpn'] === 0): ?>
    <div class="notice box"><p><strong>Awards unlock when you join Flying Pigs.</strong> Keep logging &mdash; your QSOs are saved and count once you are a member. After joining, log in again and your account converts automatically.</p></div>
  <?php elseif ($dxNextLevel !== null && (!$myDxApp || $myDxApp['status'] !== 'pending')): ?>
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
    <p class="fine">Worked without an FP# yet: <strong><?php echo fpwas_esc(implode(', ', $dxJavOnly)); ?></strong> &mdash; those countries count toward the award.</p>
  <?php endif; ?>
  <div class="map-wrap">
    <?php echo fpwas_world_map_svg($dxSummary); ?>
    <div class="map-legend">
      <span class="legend-swatch st-confirmed"></span> Worked + confirmed
      <span class="legend-swatch st-worked"></span> Worked, not confirmed
      <span class="legend-swatch st-javelina"></span> Worked, no FP# yet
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
  <p class="fine">A country counts when a logged DX QSO has that Country &mdash; an FP number is optional. A QSO with no FP number is a Javelina &mdash; it counts toward the award. Conf (&#10003;) is shown for your records and the admin &mdash; it does not change the count.</p>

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

  <h3>Import DX ADIF</h3>
  <p>Log DX elsewhere? Upload an .adi file from your logger (up to 2 MB, 5000 QSOs per import). CALL, date, time, RSTs, band (or frequency), mode, name, COUNTRY (or DXCC), state and comment are imported. The band is required &mdash; a record with a BAND field uses it, otherwise the band is worked out from FREQ, and a record with neither is skipped. The exact frequency is optional. One import fills both logs: a record with a country goes into your DX log, a record with a state goes into your WAS log, and a record with both counts for both awards &mdash; you never need to import the same file twice. A QSO already in your log (same call, date and UTC) is skipped as a duplicate. Records that fail the same checks as a manual entry are skipped and listed. If a record has no FP number it is still imported and it counts &mdash; edit it afterwards to add the FP# so it also counts toward Sky Dancers or the Golden Pig. If a record has no state or country, the location is looked up on QRZ when QRZ is set up (the lookup checks an internal cache first, and a state or country the file gives is never looked up).</p>
  <form method="post" action="index.php" enctype="multipart/form-data" class="import-form">
    <input type="hidden" name="action" value="dx_import_adif">
    <label>ADIF file (.adi) <input name="adif" type="file" accept=".adi" required></label>
    <button type="submit" class="btn">Import DX ADIF</button>
  </form>

  <?php if ($dxImportResult): ?>
    <div class="notice box">
      <p><strong>DX ADIF import:</strong>
      <?php echo (int)count($dxImportResult['imported']); ?> imported (<?php echo (int)$dxImportResult['imported_was']; ?> WAS, <?php echo (int)$dxImportResult['imported_dx']; ?> DX),
      <?php echo (int)count($dxImportResult['duplicates']); ?> duplicates skipped,
      <?php echo (int)count($dxImportResult['invalid']); ?> invalid skipped,
      <?php echo (int)count($dxImportResult['missing_fp']); ?> imported without an FP number.
      <?php if (!empty($dxImportResult['qrz_filled'])): ?> <?php echo (int)$dxImportResult['qrz_filled']; ?> locations filled in from QRZ.<?php endif; ?>
      <?php if (!empty($dxImportResult['before_cutoff'])): ?> <?php echo (int)$dxImportResult['before_cutoff']; ?> imported QSO(s) are dated before 8 December 2026 and do not count toward the award.<?php endif; ?>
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
        <p><strong>Imported without an FP number</strong> &mdash; click Edit to add the FP#:</p>
        <ul>
          <?php foreach ($dxImportResult['missing_fp'] as $mf): ?>
          <li><?php echo fpwas_esc($mf['call']); ?>, <?php echo fpwas_esc($mf['date']); ?>, <?php echo fpwas_esc(trim((string)$mf['country']) !== '' ? $mf['country'] : $mf['spc']); ?> &mdash; <?php if ($mf['kind'] === 'dx'): ?><a href="index.php?tab=dx&amp;dx_edit=<?php echo (int)$mf['id']; ?>">Edit</a><?php else: ?><a href="index.php?edit=<?php echo (int)$mf['id']; ?>">Edit</a><?php endif; ?></li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </div>
  <?php endif; ?>

  <h3>Export DX ADIF</h3>
  <p>Download your whole DX log as an .adi file, for your own logger or a backup. BAND is written, and FREQ when a frequency was logged. COUNTRY is written, the FP number is written into COMMENT as "FP#-1234" (so it round-trips through the DX import), and the Conf box is written as QSL_RCVD (Y/N). This export touches only your DX log.</p>
  <p><a class="btn" href="index.php?action=export_dx_adif">Export DX ADIF</a></p>
  </div>
</section>
<section class="panel tab-panel" id="tab-yearly" role="tabpanel"<?php echo $activeTab === 'yearly' ? '' : ' hidden'; ?>>
  <h2>Yearly WAS Awards for <?php echo fpwas_esc($me['call']); ?> &mdash; <?php echo $selYear; ?></h2>
  <p>Work all 50 states, or reach a DX level, with QSOs dated within one calendar year. A yearly award counts only QSOs from that year &mdash; the 8 December 2026 cutoff does <strong>not</strong> apply here, so a QSO from March 2026 counts for WAS-2026. One QSO can count toward several awards at once: the same contact can count for the standard award and for its year's award. The yearly awards share your WAS and DX logbooks &mdash; nothing is logged twice.</p>
  <div class="year-tabs" role="tablist" aria-label="Year">
    <?php foreach ($yearTabYears as $yt): ?>
    <a class="year-tab-btn<?php echo $yt === $selYear ? ' active' : ''; ?>" href="index.php?tab=yearly&amp;year=<?php echo $yt; ?>" role="tab" aria-selected="<?php echo $yt === $selYear ? 'true' : 'false'; ?>"><?php echo $yt; ?></a>
    <?php endforeach; ?>
  </div>

  <h3>Yearly WAS &mdash; WAS-<?php echo $selYear; ?></h3>
  <p>Work all 50 states with QSOs dated within one calendar year. A yearly award counts only QSOs from that year &mdash; the 8 December 2026 cutoff does <strong>not</strong> apply here, so a QSO from March 2026 counts for WAS-2026. One QSO can count toward several awards at once: the same contact can count for the standard award and for its year's award.</p>
  <?php if ($myYearApp): ?>
    <?php if ($myYearApp['status'] === 'pending'): ?>
      <div class="notice box"><p><strong>Application for WAS-<?php echo $selYear; ?> pending.</strong> You applied on <?php echo date('Y-m-d', (int)$myYearApp['applied_at']); ?>. An admin is reviewing your <?php echo $selYear; ?> log.</p></div>
    <?php elseif ($myYearApp['status'] === 'approved'): ?>
      <div class="notice box"><p><strong>WAS-<?php echo $selYear; ?> approved!</strong> Certificate <?php echo fpwas_esc($myYearApp['cert_number']); ?>, approved by <?php echo fpwas_esc($myYearApp['approved_by']); ?> on <?php echo date('Y-m-d', (int)$myYearApp['approved_at']); ?>.
      <a class="btn" href="certificate.php?id=<?php echo (int)$myYearApp['id']; ?>&amp;type=yearly">Collect your certificate</a>
      <?php if (!empty($myYearGpAwards)): ?>
        <?php foreach ($myYearGpAwards as $gp): ?>
        <br><strong>Golden Pig <?php echo $selYear; ?> earned too!</strong> Certificate <?php echo fpwas_esc($gp['cert_number']); ?> &mdash; all 50 states in <?php echo $selYear; ?> worked with Flying Pig members.
        <a class="btn" href="certificate.php?type=special&amp;id=<?php echo (int)$gp['id']; ?>">Collect your Golden Pig <?php echo $selYear; ?> certificate</a>
        <?php endforeach; ?>
      <?php endif; ?></p></div>
    <?php elseif ($myYearApp['status'] === 'rejected'): ?>
      <div class="error box"><p><strong>Application for WAS-<?php echo $selYear; ?> not approved.</strong> <?php echo fpwas_esc($myYearApp['reject_reason']); ?> Fix your log and apply again once all 50 states are worked in <?php echo $selYear; ?>.</p></div>
    <?php endif; ?>
  <?php endif; ?>
  <?php if ($yearQsoTotal === 0): ?>
    <div class="notice box"><p><strong>No QSOs logged in <?php echo $selYear; ?> yet.</strong><?php if (!empty($wasQsoYears)): ?> Your QSOs are from <?php echo fpwas_esc(implode(', ', $wasQsoYears)); ?> &mdash; pick one of those years to see that year's progress.<?php else: ?> Log some QSOs to start working toward WAS-<?php echo $selYear; ?>.<?php endif; ?></p></div>
  <?php elseif ($yearQsoNoSpc > 0): ?>
    <div class="notice box"><p><strong><?php echo $yearQsoNoSpc; ?> of your <?php echo $yearQsoTotal; ?> QSOs in <?php echo $selYear; ?> have no usable state</strong> and cannot count toward any award. Re-import them with STATE, or enable the QRZ lookup so the state is filled in automatically.</p></div>
  <?php endif; ?>
  <?php
    $yearWorkedCount = count($yearWorked);
    $yearNeeded = array();
    foreach ($states as $code => $name) { if (!isset($yearWorked[$code])) { $yearNeeded[] = $code; } }
    $yearFpCount = fpwas_count_with_fp($yearWorked);
    $yearAllFp = fpwas_all_have_fp($yearWorked);
  ?>
  <p class="summary-line"><strong>WAS-<?php echo $selYear; ?>: <?php echo $yearWorkedCount; ?> / 50 states</strong> &nbsp;&middot;&nbsp; <strong><?php echo $yearFpCount; ?></strong> of those with an FP#.</p>
  <p class="summary-line"><span class="conus-badge"><?php echo fpwas_uncle_sam_pig_svg('conus-badge-svg'); ?></span> <strong>CONUS-<?php echo $selYear; ?>: <?php echo $conusWorkedYearCount; ?> / 48 states</strong> &nbsp;&middot;&nbsp; the 48 contiguous states worked in <?php echo $selYear; ?>.</p>
  <?php if (!empty($conusNeededYear)): ?>
    <p>Still needed for CONUS-<?php echo $selYear; ?>: <strong><?php echo fpwas_esc(implode(', ', $conusNeededYear)); ?></strong></p>
  <?php else: ?>
    <p><strong>All 48 CONUS states worked in <?php echo $selYear; ?>!</strong></p>
  <?php endif; ?>
  <?php if ($myYearConus): ?>
    <div class="notice box"><p><strong>&#9733; Worked All CONUS <?php echo $selYear; ?> earned!</strong> Certificate <?php echo fpwas_esc($myYearConus['cert_number']); ?>, awarded <?php echo date('Y-m-d', (int)$myYearConus['awarded_at']); ?>.
    <a class="btn" href="certificate.php?type=conus&amp;id=<?php echo (int)$myYearConus['id']; ?>">Collect your CONUS <?php echo $selYear; ?> certificate</a></p></div>
  <?php endif; ?>
  <?php if (!empty($yearNeeded)): ?>
    <p>Still needed in <?php echo $selYear; ?>: <strong><?php echo fpwas_esc(implode(', ', $yearNeeded)); ?></strong></p>
  <?php else: ?>
    <p><strong>All 50 states worked in <?php echo $selYear; ?>!</strong> Apply for the WAS-<?php echo $selYear; ?> award below.</p>
  <?php endif; ?>
  <div class="map-wrap">
    <?php echo fpwas_us_map_svg($yearSummary); ?>
    <div class="map-legend">
      <span class="legend-swatch st-confirmed"></span> Worked + confirmed
      <span class="legend-swatch st-worked"></span> Worked, not confirmed
      <span class="legend-swatch st-javelina"></span> Worked, no FP# yet
      <span class="legend-swatch st-missing"></span> Not worked yet
      <span class="fine">DC counts as Maryland. States worked in <?php echo $selYear; ?> only.</span>
    </div>
  </div>
  <?php if (!empty($yearWorked)): ?>
    <p>States worked in <?php echo $selYear; ?>:</p>
    <ul>
      <?php foreach ($yearWorked as $code => $q): ?>
      <li><strong><?php echo $code; ?></strong> &mdash; <?php echo fpwas_esc($q['callsign']); ?>, <?php echo fpwas_esc($q['qso_date']); ?> <?php echo fpwas_esc($q['mode']); ?><?php echo (int)$q['confirmed'] ? ' &#10003;' : ''; ?><?php echo trim((string)$q['fp']) !== '' ? '' : ' (no FP# yet)'; ?></li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
  <?php if ($yearAllFp && $yearWorkedCount >= 50): ?>
    <div class="notice box"><p><strong>&#9733; You qualify for the Golden Pig <?php echo $selYear; ?>!</strong> All 50 states in <?php echo $selYear; ?> were worked with Flying Pig members. When an admin approves your WAS-<?php echo $selYear; ?> application, the Golden Pig <?php echo $selYear; ?> certificate is issued with it.</p></div>
  <?php elseif ($yearWorkedCount >= 50): ?>
    <p><strong>You qualify for the WAS-<?php echo $selYear; ?> award.</strong> Work an FP member in the states without one to also earn the Golden Pig <?php echo $selYear; ?>.</p>
  <?php endif; ?>
  <?php if ((int)$me['fpn'] === 0): ?>
    <div class="notice box"><p><strong>Awards unlock when you join Flying Pigs.</strong> Keep logging &mdash; your QSOs are saved and count once you are a member. After joining, log in again and your account converts automatically.</p></div>
  <?php elseif ($yearWorkedCount >= 50 && (!$myYearApp || $myYearApp['status'] === 'rejected')): ?>
    <form method="post" action="index.php" onsubmit="return confirm('Apply for the Worked All States Award <?php echo $selYear; ?> with your <?php echo $selYear; ?> log?');">
      <input type="hidden" name="action" value="apply_year">
      <input type="hidden" name="year" value="<?php echo $selYear; ?>">
      <button type="submit" class="btn btn-big">Apply for the Worked All States Award <?php echo $selYear; ?></button>
    </form>
    <?php if ($yearAllFp): ?>
      <p class="fine">All 50 states in <?php echo $selYear; ?> were worked with FP members, so the Golden Pig <?php echo $selYear; ?> certificate is issued with your award when it is approved.</p>
    <?php endif; ?>
  <?php elseif ($yearWorkedCount >= 50 && $myYearApp && $myYearApp['status'] === 'pending'): ?>
    <p>All 50 states worked in <?php echo $selYear; ?> &mdash; application pending.</p>
  <?php endif; ?>
  <h3>Yearly WAS holders</h3>
  <?php if (empty($yearHolders)): ?>
    <p>No yearly WAS certificates issued yet.</p>
  <?php else: ?>
    <table class="holders">
      <tr><th>Certificate</th><th>Callsign</th><th>Name</th><th>Date issued</th></tr>
      <?php foreach ($yearHolders as $h): ?>
      <tr>
        <td><?php echo fpwas_esc($h['cert_number']); ?></td>
        <td><?php echo fpwas_esc($h['applicant_call']); ?></td>
        <td><?php echo fpwas_esc($h['applicant_name']); ?></td>
        <td><?php echo $h['approved_at'] ? date('Y-m-d', (int)$h['approved_at']) : ''; ?></td>
      </tr>
      <?php endforeach; ?>
    </table>
  <?php endif; ?>
  <h3>Yearly Golden Pig holders</h3>
  <p class="fine">The yearly Golden Pig goes to a member who works all 50 states in one calendar year with Flying Pig members only. It is issued with that year's Worked All States certificate.</p>
  <?php if (empty($yearGpHolders)): ?>
    <p>No yearly Golden Pig certificates issued yet.</p>
  <?php else: ?>
    <table class="holders">
      <tr><th>Certificate</th><th>Callsign</th><th>Name</th><th>Date issued</th></tr>
      <?php foreach ($yearGpHolders as $h): ?>
      <tr>
        <td><?php echo fpwas_esc($h['cert_number']); ?></td>
        <td><?php echo fpwas_esc($h['applicant_call']); ?></td>
        <td><?php echo fpwas_esc($h['applicant_name']); ?></td>
        <td><?php echo $h['approved_at'] ? date('Y-m-d', (int)$h['approved_at']) : ''; ?></td>
      </tr>
      <?php endforeach; ?>
    </table>
  <?php endif; ?>
  <h3>Yearly CONUS holders</h3>
  <p class="fine">The yearly CONUS goes to a member who works all 48 contiguous states in one calendar year. It is issued automatically at 48/48.</p>
  <?php if (empty($yearConusHolders)): ?>
    <p>No yearly CONUS certificates issued yet.</p>
  <?php else: ?>
    <table class="holders">
      <tr><th>Certificate</th><th>Callsign</th><th>Name</th><th>Date issued</th></tr>
      <?php foreach ($yearConusHolders as $h): ?>
      <tr>
        <td><?php echo fpwas_esc($h['cert_number']); ?></td>
        <td><?php echo fpwas_esc($h['applicant_call']); ?></td>
        <td><?php echo fpwas_esc($h['applicant_name']); ?></td>
        <td><?php echo $h['awarded_at'] ? date('Y-m-d', (int)$h['awarded_at']) : ''; ?></td>
      </tr>
      <?php endforeach; ?>
    </table>
  <?php endif; ?>

  <h3>Yearly DX &mdash; DX-<?php echo $selYear; ?></h3>
  <p>Work distinct countries outside the United States and Canada with DX QSOs dated within one calendar year, and apply for that year's DX levels in turn. A yearly DX award counts only QSOs from that year &mdash; the 8 December 2026 cutoff does <strong>not</strong> apply here. One QSO can count toward several awards at once.</p>
  <?php if ($myYearDxApp): ?>
    <?php if ($myYearDxApp['status'] === 'pending'): ?>
      <div class="notice box"><p><strong>DX application for <?php echo $selYear; ?> pending.</strong> You applied for the <?php echo fpwas_esc($myYearDxApp['level_name']); ?> level (<?php echo (int)$myYearDxApp['level']; ?> countries) on <?php echo date('Y-m-d', (int)$myYearDxApp['applied_at']); ?>. An admin is reviewing your <?php echo $selYear; ?> DX log.</p></div>
    <?php elseif ($myYearDxApp['status'] === 'approved'): ?>
      <div class="notice box"><p><strong>DX award <?php echo $selYear; ?> approved!</strong> Certificate <?php echo fpwas_esc($myYearDxApp['cert_number']); ?> (<?php echo fpwas_esc($myYearDxApp['level_name']); ?>, <?php echo (int)$myYearDxApp['level']; ?> countries), approved by <?php echo fpwas_esc($myYearDxApp['approved_by']); ?> on <?php echo date('Y-m-d', (int)$myYearDxApp['approved_at']); ?>.
      <a class="btn" href="certificate.php?id=<?php echo (int)$myYearDxApp['id']; ?>&amp;type=dx">Collect your DX <?php echo $selYear; ?> certificate</a>
      <?php if (!empty($myYearSdAwards)): ?>
        <?php foreach ($myYearSdAwards as $sd): ?>
        <br><strong>Sky Dancers <?php echo $selYear; ?> earned too!</strong> Certificate <?php echo fpwas_esc($sd['cert_number']); ?> (<?php echo fpwas_esc($sd['level_name']); ?>, <?php echo (int)$sd['level']; ?> countries with FP members).
        <a class="btn" href="certificate.php?type=special&amp;id=<?php echo (int)$sd['id']; ?>">Collect your Sky Dancers <?php echo $selYear; ?> certificate</a>
        <?php endforeach; ?>
      <?php endif; ?></p></div>
    <?php elseif ($myYearDxApp['status'] === 'rejected'): ?>
      <div class="error box"><p><strong>DX application for <?php echo $selYear; ?> not approved.</strong> <?php echo fpwas_esc($myYearDxApp['reject_reason']); ?> Fix your DX log and apply again once the level is reached in <?php echo $selYear; ?>.</p></div>
    <?php endif; ?>
  <?php endif; ?>
  <?php if ($yearDxQsoTotal === 0): ?>
    <div class="notice box"><p><strong>No DX QSOs logged in <?php echo $selYear; ?> yet.</strong><?php if (!empty($dxQsoYears)): ?> Your DX QSOs are from <?php echo fpwas_esc(implode(', ', $dxQsoYears)); ?> &mdash; pick one of those years to see that year's progress.<?php else: ?> Log some DX QSOs to start working toward DX-<?php echo $selYear; ?>.<?php endif; ?></p></div>
  <?php elseif ($yearDxQsoNoCountry > 0): ?>
    <div class="notice box"><p><strong><?php echo $yearDxQsoNoCountry; ?> of your <?php echo $yearDxQsoTotal; ?> DX QSOs in <?php echo $selYear; ?> have no usable country</strong> and cannot count toward any award. Re-import them with COUNTRY, or enable the QRZ lookup so the country is filled in automatically.</p></div>
  <?php endif; ?>
  <?php
    $dxYearCount = count($dxWorkedYear);
    $dxYearFpCount = fpwas_count_with_fp($dxWorkedYear);
  ?>
  <p class="summary-line"><strong>DX-<?php echo $selYear; ?>: <?php echo $dxYearCount; ?> countries</strong> &nbsp;&middot;&nbsp; <strong><?php echo $dxYearFpCount; ?></strong> of those with an FP#.</p>
  <?php if ((int)$me['fpn'] === 0): ?>
    <div class="notice box"><p><strong>Awards unlock when you join Flying Pigs.</strong> Keep logging &mdash; your QSOs are saved and count once you are a member. After joining, log in again and your account converts automatically.</p></div>
  <?php elseif ($dxNextLevelYear !== null && (!$myYearDxApp || $myYearDxApp['status'] !== 'pending')): ?>
    <p><strong>Next level in <?php echo $selYear; ?>: <?php echo fpwas_esc($dxNextLevelYear[1]); ?> &mdash; <?php echo (int)$dxNextLevelYear[0]; ?> countries.</strong> You have <?php echo $dxYearCount; ?>, so <?php echo max(0, (int)$dxNextLevelYear[0] - $dxYearCount); ?> more to go.</p>
    <?php if ($dxYearFpCount >= (int)$dxNextLevelYear[0]): ?>
      <div class="notice box"><p><strong>&#9733; You qualify for Sky Dancers <?php echo $selYear; ?> too!</strong> You have worked <?php echo $dxYearFpCount; ?> countries in <?php echo $selYear; ?> with FP members &mdash; more than the <?php echo (int)$dxNextLevelYear[0]; ?> needed for <?php echo fpwas_esc($dxNextLevelYear[1]); ?>. When an admin approves your application, the Sky Dancers <?php echo $selYear; ?> certificate is issued with it.</p></div>
    <?php else: ?>
      <p class="fine">You have worked <?php echo $dxYearFpCount; ?> countries in <?php echo $selYear; ?> with FP members. Work <?php echo (int)$dxNextLevelYear[0] - $dxYearFpCount; ?> more with FP members to also earn Sky Dancers <?php echo $selYear; ?> for the <?php echo fpwas_esc($dxNextLevelYear[1]); ?> level.</p>
    <?php endif; ?>
  <?php elseif ($myYearDxApp && $myYearDxApp['status'] === 'pending'): ?>
    <p>Your <?php echo fpwas_esc($myYearDxApp['level_name']); ?> application for <?php echo $selYear; ?> is pending &mdash; the next level opens once it is reviewed.</p>
  <?php elseif ($dxNextLevelYear === null && $dxYearCount > 0): ?>
    <p><strong>All DX levels earned in <?php echo $selYear; ?>!</strong> You have worked <?php echo $dxYearCount; ?> countries in <?php echo $selYear; ?>.</p>
  <?php endif; ?>
  <div class="map-wrap">
    <?php echo fpwas_world_map_svg($yearDxSummary); ?>
    <div class="map-legend">
      <span class="legend-swatch st-confirmed"></span> Worked + confirmed
      <span class="legend-swatch st-worked"></span> Worked, not confirmed
      <span class="legend-swatch st-javelina"></span> Worked, no FP# yet
      <span class="legend-swatch st-missing"></span> Not worked yet
      <span class="fine">A few very small countries are too small to draw at this scale, so they are counted but not coloured on the map. Antarctica is not drawn. Countries worked in <?php echo $selYear; ?> only.</span>
    </div>
  </div>
  <?php if (!empty($dxWorkedYear)): ?>
    <p>Countries worked in <?php echo $selYear; ?>:</p>
    <ul>
      <?php foreach ($dxWorkedYear as $key => $q): ?>
      <li><strong><?php echo fpwas_esc($q['country']); ?></strong> &mdash; <?php echo fpwas_esc($q['callsign']); ?>, <?php echo fpwas_esc($q['qso_date']); ?> <?php echo fpwas_esc($q['mode']); ?><?php echo (int)$q['confirmed'] ? ' &#10003;' : ''; ?><?php echo trim((string)$q['fp']) !== '' ? '' : ' (no FP# yet)'; ?></li>
      <?php endforeach; ?>
    </ul>
  <?php else: ?>
    <p>No DX countries worked in <?php echo $selYear; ?> yet.</p>
  <?php endif; ?>
  <?php if ($dxNextLevelYear !== null && (!$myYearDxApp || $myYearDxApp['status'] !== 'pending')): ?>
    <form method="post" action="index.php" onsubmit="return confirm('Apply for the DX Award <?php echo $selYear; ?> - <?php echo fpwas_esc($dxNextLevelYear[1]); ?> level (<?php echo (int)$dxNextLevelYear[0]; ?> countries) - with your <?php echo $selYear; ?> DX log?');">
      <input type="hidden" name="action" value="dx_apply_year">
      <input type="hidden" name="year" value="<?php echo $selYear; ?>">
      <button type="submit" class="btn btn-big">Apply for the DX Award <?php echo $selYear; ?> &mdash; <?php echo fpwas_esc($dxNextLevelYear[1]); ?> (<?php echo (int)$dxNextLevelYear[0]; ?> countries)</button>
    </form>
    <?php if ($dxYearFpCount >= (int)$dxNextLevelYear[0]): ?>
      <p class="fine">You have worked <?php echo $dxYearFpCount; ?> countries in <?php echo $selYear; ?> with FP members, so the Sky Dancers <?php echo $selYear; ?> certificate is issued with your <?php echo fpwas_esc($dxNextLevelYear[1]); ?> certificate when it is approved.</p>
    <?php endif; ?>
  <?php endif; ?>
  <h3>Yearly DX holders</h3>
  <?php if (empty($yearDxHolders)): ?>
    <p>No yearly DX certificates issued yet.</p>
  <?php else: ?>
    <table class="holders">
      <tr><th>Certificate</th><th>Level</th><th>Callsign</th><th>Name</th><th>Date issued</th></tr>
      <?php foreach ($yearDxHolders as $h): ?>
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
  <h3>Yearly Sky Dancers holders</h3>
  <p class="fine">The yearly Sky Dancers goes to a member who reaches a DX level in one calendar year with FP members &mdash; the level's worth of countries worked with Flying Pig members. It is issued with that year's DX certificate for the level.</p>
  <?php if (empty($yearSdHolders)): ?>
    <p>No yearly Sky Dancers certificates issued yet.</p>
  <?php else: ?>
    <table class="holders">
      <tr><th>Certificate</th><th>Level</th><th>Callsign</th><th>Name</th><th>Date issued</th></tr>
      <?php foreach ($yearSdHolders as $h): ?>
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
</section>
<?php endif; ?>
<script src="assets/was.js"></script>
</body>
</html>
