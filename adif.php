<?php
// ============================================================
// Flying Pigs WAS Award - ADIF import
// Parses .adi files (fields <NAME:LEN>value, records end
// with <EOR>) and maps them onto the logbook's QSO fields
// (WAS) and the DX logbook's QSO fields (DX Award).
// No database access here - index.php validates each mapped
// record exactly as it validates a manually added QSO.
// The FP-number helper fpwas_parse_fp() lives in db.php and
// is loaded (via auth.php) before this file in index.php.
// ============================================================

// Clean one value for ADIF output: angle brackets would break
// the <FIELD:LEN>value format, and a newline inside a value
// would split a record. Collapse whitespace, trim.
function fpwas_adif_value($v) {
    $v = str_replace(array('<', '>', "\r", "\n"), ' ', (string)$v);
    $v = preg_replace('/\s+/', ' ', $v);
    return trim($v);
}

// Parse ADIF text into a list of records. Each record is an
// assoc array of UPPERCASE field name => value. The header
// (everything up to <EOH>) is dropped.
function fpwas_parse_adif($text) {
    $text = (string)$text;
    $pos = stripos($text, '<EOH>');
    if ($pos !== false) {
        $text = substr($text, $pos + 5);
    }
    $records = array();
    foreach (preg_split('/<EOR>/i', $text) as $chunk) {
        $chunk = trim($chunk);
        if ($chunk === '') {
            continue;
        }
        $rec = array();
        if (preg_match_all('/<([A-Za-z0-9_]+):(\d+)(?::[^>]*)?>([^<]*)/', $chunk, $m, PREG_SET_ORDER)) {
            foreach ($m as $f) {
                $rec[strtoupper($f[1])] = substr(trim($f[3]), 0, (int)$f[2]);
            }
        }
        if (!empty($rec)) {
            $records[] = $rec;
        }
    }
    return $records;
}

// Pull an FP number out of an ADIF record. The club writes
// FP numbers with a minus sign (FP#-1234), so all of these
// count: "FP#1234", "FP 1234", "FP#-1234", "FP# -1234".
// Dedicated fields (APP_FP_NUMBER, FP) are tried first - a
// bare value there ("-1234" or "1234") counts too - then the
// COMMENT is searched for an FP# pattern. Returns the
// negative digit string (e.g. "-1234", the storage format),
// or '' when no FP number is found.
function fpwas_adif_fp($rec) {
    if (isset($rec['APP_FP_NUMBER']) && trim($rec['APP_FP_NUMBER']) !== '') {
        $f = fpwas_parse_fp($rec['APP_FP_NUMBER']);
        if ($f !== '') { return $f; }
    }
    if (isset($rec['FP']) && trim($rec['FP']) !== '') {
        $f = fpwas_parse_fp($rec['FP']);
        if ($f !== '') { return $f; }
    }
    $src = isset($rec['COMMENT']) ? $rec['COMMENT'] : '';
    if (isset($rec['APP_FP_NUMBER'])) { $src .= ' ' . $rec['APP_FP_NUMBER']; }
    if (isset($rec['FP'])) { $src .= ' FP#' . $rec['FP']; }
    if (preg_match('/FP\s*#?\s*-?\s*(\d{1,5})/i', $src, $mm)) {
        return '-' . (int)$mm[1];
    }
    return '';
}

// Map an ADIF mode (plus SUBMODE) onto the logbook's modes:
// CW, SSB, AM, Digital. Unknown modes become Digital with a
// note appended to the comment, so nothing is silently lost.
function fpwas_adif_mode($mode, $submode, &$note) {
    $note = '';
    $m = strtoupper(trim((string)$mode));
    $s = strtoupper(trim((string)$submode));
    if ($m === '' || $m === 'DATA') {
        $m = $s; // e.g. MODE=DATA SUBMODE=FT8
    }
    $direct = array(
        'CW' => 'CW', 'SSB' => 'SSB', 'USB' => 'SSB', 'LSB' => 'SSB',
        'PHONE' => 'SSB', 'AM' => 'AM',
    );
    if (isset($direct[$m])) {
        return $direct[$m];
    }
    if ($m === '') {
        return ''; // no mode at all: validation will reject it
    }
    $digital = array(
        'FT8', 'FT4', 'FT6', 'PSK31', 'PSK63', 'PSK125', 'PSK', 'QPSK31',
        'RTTY', 'JT65', 'JT65A', 'JT65B', 'JT65C', 'JT9', 'JT6M', 'JT10',
        'JT4', 'MSK144', 'FSK441', 'OLIVIA', 'CONTESTIA', 'DOMINO', 'THOR',
        'MFSK', 'JS8', 'WSPR', 'FST4', 'FST4W', 'Q65', 'PKT', 'PACKET',
        'HELL', 'MT63', 'SSTV', 'FAX', 'ATV',
    );
    if (in_array($m, $digital, true)) {
        return 'Digital';
    }
    foreach (array('FT', 'JT', 'PSK', 'RTTY', 'OLIVIA', 'MFSK', 'FSK', 'JS8', 'Q65', 'WSPR', 'THOR', 'DOMINO') as $p) {
        if (strpos($m, $p) === 0) {
            return 'Digital';
        }
    }
    $note = 'ADIF mode ' . $m . ' imported as Digital';
    return 'Digital';
}

// Map one parsed ADIF record onto logbook QSO fields.
// Returns array($qso, $note) where $qso has the same keys
// fpwas_validate_qso() expects, plus 'confirmed'.
// - BAND is read when present; otherwise the band is worked
//   out from FREQ. FREQ (MHz) becomes KHz (x1000, decimals
//   kept); when FREQ is missing the kHz stays blank. Band
//   is required - a record with neither BAND nor a usable
//   FREQ fails validation with "Band is required".
// - FP# is not a standard ADIF field: it is looked for in
//   COMMENT as "FP#1234", "FP 1234", "FP#-1234" or
//   "FP# -1234" (or an APP_FP_NUMBER field when present);
//   otherwise it stays blank, and the user can add it
//   afterwards by editing the record.
// - QSL_RCVD=Y marks the QSO confirmed.
// - A missing RST defaults to 599 and is noted in the
//   comment, so the record is not silently invented.
function fpwas_adif_to_qso($rec) {
    $q = array();
    $notes = array();

    $q['callsign'] = isset($rec['CALL']) ? $rec['CALL'] : '';

    $d = isset($rec['QSO_DATE']) ? preg_replace('/\D/', '', $rec['QSO_DATE']) : '';
    if (preg_match('/^(\d{4})(\d{2})(\d{2})$/', $d, $mm)) {
        $q['qso_date'] = $mm[1] . '-' . $mm[2] . '-' . $mm[3];
    } else {
        $q['qso_date'] = $d;
    }

    $t = isset($rec['TIME_ON']) ? preg_replace('/\D/', '', $rec['TIME_ON']) : '';
    $q['utc'] = substr($t, 0, 4);

    foreach (array('rst_sent' => 'RST_SENT', 'rst_rcvd' => 'RST_RCVD') as $k => $f) {
        if (isset($rec[$f]) && trim($rec[$f]) !== '') {
            $q[$k] = $rec[$f];
        } else {
            $q[$k] = '599';
            $notes[] = ($k === 'rst_sent' ? 'Sent RST' : 'Rcvd RST') . ' not in ADIF, set to 599';
        }
    }

    // v4.5: Band is the required field; exact frequency is
    // optional. BAND is read when present ('40m'/'40M' both
    // become '40M'); otherwise the band is worked out from
    // FREQ. FREQ (MHz) becomes KHz (x1000, decimals kept);
    // when FREQ is missing the kHz stays blank and the band
    // must come from BAND.
    $freq = isset($rec['FREQ']) ? (float)$rec['FREQ'] : 0;
    if ($freq > 0) {
        $q['khz'] = rtrim(rtrim(number_format($freq * 1000, 4, '.', ''), '0'), '.');
    } else {
        $q['khz'] = '';
    }
    $q['band'] = fpwas_normalise_band(isset($rec['BAND']) ? $rec['BAND'] : '');
    if ($q['band'] === '' && $q['khz'] !== '') {
        $q['band'] = fpwas_band_from_khz($q['khz']);
    }

    $modeNote = '';
    $q['mode'] = fpwas_adif_mode(
        isset($rec['MODE']) ? $rec['MODE'] : '',
        isset($rec['SUBMODE']) ? $rec['SUBMODE'] : '',
        $modeNote
    );
    if ($modeNote !== '') {
        $notes[] = $modeNote;
    }

    $q['name'] = isset($rec['NAME']) ? $rec['NAME'] : '';
    $q['spc'] = isset($rec['STATE']) ? $rec['STATE'] : '';
    $q['comment'] = isset($rec['COMMENT']) ? $rec['COMMENT'] : '';

    $q['fp'] = fpwas_adif_fp($rec);

    $q['confirmed'] = (!empty($rec['QSL_RCVD']) && strtoupper(trim($rec['QSL_RCVD'])) === 'Y') ? 1 : 0;

    if (!empty($notes)) {
        $q['comment'] = trim($q['comment'] . ($q['comment'] !== '' ? ' ' : '') . '[' . implode('; ', $notes) . ']');
    }
    return $q;
}

// Map one parsed ADIF record onto DX logbook QSO fields.
// Same as fpwas_adif_to_qso, but for the DX Award: the
// Country comes from COUNTRY (or DXCC), and there is no
// STATE/SPC - DX means outside the US and Canada. FP# is
// read from COMMENT the same way (fpwas_adif_fp). Returns
// array($qso, $note) with the keys fpwas_validate_dx_qso()
// expects, plus 'confirmed'.
function fpwas_adif_to_dx_qso($rec) {
    $q = array();
    $notes = array();

    $q['callsign'] = isset($rec['CALL']) ? $rec['CALL'] : '';

    $d = isset($rec['QSO_DATE']) ? preg_replace('/\D/', '', $rec['QSO_DATE']) : '';
    if (preg_match('/^(\d{4})(\d{2})(\d{2})$/', $d, $mm)) {
        $q['qso_date'] = $mm[1] . '-' . $mm[2] . '-' . $mm[3];
    } else {
        $q['qso_date'] = $d;
    }

    $t = isset($rec['TIME_ON']) ? preg_replace('/\D/', '', $rec['TIME_ON']) : '';
    $q['utc'] = substr($t, 0, 4);

    foreach (array('rst_sent' => 'RST_SENT', 'rst_rcvd' => 'RST_RCVD') as $k => $f) {
        if (isset($rec[$f]) && trim($rec[$f]) !== '') {
            $q[$k] = $rec[$f];
        } else {
            $q[$k] = '599';
            $notes[] = ($k === 'rst_sent' ? 'Sent RST' : 'Rcvd RST') . ' not in ADIF, set to 599';
        }
    }

    // v4.5: Band is the required field; exact frequency is
    // optional. BAND is read when present ('40m'/'40M' both
    // become '40M'); otherwise the band is worked out from
    // FREQ. FREQ (MHz) becomes KHz (x1000, decimals kept);
    // when FREQ is missing the kHz stays blank and the band
    // must come from BAND.
    $freq = isset($rec['FREQ']) ? (float)$rec['FREQ'] : 0;
    if ($freq > 0) {
        $q['khz'] = rtrim(rtrim(number_format($freq * 1000, 4, '.', ''), '0'), '.');
    } else {
        $q['khz'] = '';
    }
    $q['band'] = fpwas_normalise_band(isset($rec['BAND']) ? $rec['BAND'] : '');
    if ($q['band'] === '' && $q['khz'] !== '') {
        $q['band'] = fpwas_band_from_khz($q['khz']);
    }

    $modeNote = '';
    $q['mode'] = fpwas_adif_mode(
        isset($rec['MODE']) ? $rec['MODE'] : '',
        isset($rec['SUBMODE']) ? $rec['SUBMODE'] : '',
        $modeNote
    );
    if ($modeNote !== '') {
        $notes[] = $modeNote;
    }

    $q['name'] = isset($rec['NAME']) ? $rec['NAME'] : '';
    $q['country'] = isset($rec['COUNTRY']) ? $rec['COUNTRY'] : (isset($rec['DXCC']) ? $rec['DXCC'] : '');
    $q['comment'] = isset($rec['COMMENT']) ? $rec['COMMENT'] : '';

    $q['fp'] = fpwas_adif_fp($rec);

    $q['confirmed'] = (!empty($rec['QSL_RCVD']) && strtoupper(trim($rec['QSL_RCVD'])) === 'Y') ? 1 : 0;

    if (!empty($notes)) {
        $q['comment'] = trim($q['comment'] . ($q['comment'] !== '' ? ' ' : '') . '[' . implode('; ', $notes) . ']');
    }
    return $q;
}
