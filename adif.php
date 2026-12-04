<?php
// ============================================================
// Flying Pigs WAS Award - ADIF import
// Parses .adi files (fields <NAME:LEN>value, records end
// with <EOR>) and maps them onto the logbook's QSO fields.
// No database access here - index.php validates each mapped
// record exactly as it validates a manually added QSO.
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
// - FREQ (MHz) becomes KHz (x1000, decimals kept).
// - FP# is not a standard ADIF field: it is looked for in
//   COMMENT as "FP#1234" or "FP 1234" (or an APP_FP_NUMBER
//   field when present); otherwise it stays blank, and the
//   user can add it afterwards by editing the record.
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

    $freq = isset($rec['FREQ']) ? (float)$rec['FREQ'] : 0;
    if ($freq > 0) {
        $q['khz'] = rtrim(rtrim(number_format($freq * 1000, 4, '.', ''), '0'), '.');
    } else {
        $q['khz'] = '';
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

    $q['fp'] = '';
    $fpsrc = $q['comment'];
    if (isset($rec['APP_FP_NUMBER'])) {
        $fpsrc .= ' ' . $rec['APP_FP_NUMBER'];
    }
    if (isset($rec['FP'])) {
        $fpsrc .= ' FP#' . $rec['FP'];
    }
    if (preg_match('/FP\s*#?\s*(\d{1,5})/i', $fpsrc, $mm)) {
        $q['fp'] = $mm[1];
    }

    $q['confirmed'] = (!empty($rec['QSL_RCVD']) && strtoupper(trim($rec['QSL_RCVD'])) === 'Y') ? 1 : 0;

    if (!empty($notes)) {
        $q['comment'] = trim($q['comment'] . ($q['comment'] !== '' ? ' ' : '') . '[' . implode('; ', $notes) . ']');
    }
    return $q;
}
