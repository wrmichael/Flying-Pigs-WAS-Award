<?php
// QRZ lookup (v4.6) - fills a missing STATE (WAS) or COUNTRY (DX) from QRZ.
//
// The chain, in order:
//   1. A STATE / COUNTRY the log or the member typed in is ALWAYS used as-is.
//      It is never looked up and never overwritten. QRZ is only a fallback
//      when the state/country is missing.
//   2. The internal qrz_cache table (callsign, state, name, country,
//      fetched_at) is checked first. An entry younger than
//      FPWAS_QRZ_CACHE_DAYS (default 180, about six months) is used without
//      calling QRZ at all.
//   3. Otherwise the QRZ XML API is called, and a successful result is
//      saved in qrz_cache with the current timestamp.
//
// Authentication (QRZ XML Data API, https://www.qrz.com/docs/xml/current_spec.html):
// the API has NO static API key. It logs in with a QRZ username and password
// and returns a dynamic session key; lookups pass that key as ?s=KEY. The
// session key has no guaranteed lifetime and is renewed by each lookup
// response, so it is kept only for this request and re-login happens when a
// lookup says the session has expired. The real credentials are therefore
// FPWAS_QRZ_USERNAME / FPWAS_QRZ_PASSWORD, defined in server-side
// config.local.php (never in the repo, never in the shipped config.php).
// FPWAS_QRZ_API_KEY is tried as a session key when no username/password
// are set - best effort only: if it is a real session key it works, and if
// it is rejected there is nothing to re-login with, so QRZ lookups for the
// rest of the request are skipped instead of hammering QRZ with bad keys.
// A QRZ XML Logbook Data subscription is needed for full data.
//
// Failures never crash anything: QRZ down, bad credentials, callsign not
// found, a non-US callsign (no <state>), rate limiting - all of them leave
// the STATE/COUNTRY empty and the record fails validation with the existing
// SPC error, exactly as it did before v4.6. Failures are written to the PHP
// error log with the callsign only; the key, password and session key are
// never logged and never appear in any message shown to a user.
//
// Transport: cURL when it is available, otherwise file_get_contents with a
// stream context. No Composer dependency. Short timeout
// (FPWAS_QRZ_TIMEOUT, default 10 seconds) so a hung QRZ call cannot hang
// an import.
//
// Testing: the transport can be replaced by setting
// $GLOBALS['fpwas_qrz_http_override'] to a callable
// function($url, $postFields) returning the response body (or false on
// failure). The v4.6 tests use that to stub QRZ; production never sets it.

// True when QRZ lookup can even be attempted: username+password set, or an
// API key set (best effort, see above).
function fpwas_qrz_enabled() {
    $user = defined('FPWAS_QRZ_USERNAME') ? trim((string)FPWAS_QRZ_USERNAME) : '';
    $pass = defined('FPWAS_QRZ_PASSWORD') ? (string)FPWAS_QRZ_PASSWORD : '';
    $api  = defined('FPWAS_QRZ_API_KEY')  ? trim((string)FPWAS_QRZ_API_KEY)  : '';
    return ($user !== '' && $pass !== '') || $api !== '';
}

// True when a real username/password login is available (so a session
// expiry can be recovered from).
function fpwas_qrz_has_credentials() {
    $user = defined('FPWAS_QRZ_USERNAME') ? trim((string)FPWAS_QRZ_USERNAME) : '';
    $pass = defined('FPWAS_QRZ_PASSWORD') ? (string)FPWAS_QRZ_PASSWORD : '';
    return $user !== '' && $pass !== '';
}

function fpwas_qrz_agent() {
    return defined('FPWAS_QRZ_AGENT') ? (string)FPWAS_QRZ_AGENT : 'FlyingPigsWAS/4.6';
}

function fpwas_qrz_timeout() {
    $t = defined('FPWAS_QRZ_TIMEOUT') ? (int)FPWAS_QRZ_TIMEOUT : 10;
    return ($t < 1) ? 10 : $t;
}

// The callsign as QRZ wants it: upper case, no /SK, no portable suffix
// (K1ABC/P is looked up as K1ABC). Used as the cache key too.
function fpwas_qrz_base_call($call) {
    $c = fpwas_normalise_callsign($call);
    $c = preg_replace('/\/.*$/', '', $c);
    return $c;
}

// One HTTP request. $postFields (a URL-encoded query string) makes it a
// POST; otherwise a GET. Returns the body, or false on failure.
function fpwas_qrz_http($url, $postFields = null) {
    if (isset($GLOBALS['fpwas_qrz_http_override']) && is_callable($GLOBALS['fpwas_qrz_http_override'])) {
        return call_user_func($GLOBALS['fpwas_qrz_http_override'], $url, $postFields);
    }
    $timeout = fpwas_qrz_timeout();
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, $timeout);
        curl_setopt($ch, CURLOPT_USERAGENT, fpwas_qrz_agent());
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        if ($postFields !== null) {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $postFields);
        }
        $body = curl_exec($ch);
        curl_close($ch);
        return ($body === false) ? false : $body;
    }
    $headers = "User-Agent: " . fpwas_qrz_agent() . "\r\n";
    if ($postFields !== null) {
        $headers .= "Content-Type: application/x-www-form-urlencoded\r\n";
    }
    $ctx = stream_context_create(array('http' => array(
        'method' => ($postFields !== null) ? 'POST' : 'GET',
        'timeout' => $timeout,
        'header' => $headers,
        'content' => ($postFields !== null) ? $postFields : null,
        'ignore_errors' => true,
    )));
    $body = @file_get_contents($url, false, $ctx);
    return ($body === false) ? false : $body;
}

// Parse a QRZ XML response into array('key' => session key, '' when none,
// 'error' => session error text, '' when none,
// 'call' => array('call','fname','name','state','country') or null).
// QRZ responses are flat and small, so the known tags are pulled out
// with regex instead of SimpleXML: that keeps the feature working on
// hosts without the php-xml extension (this VM has none). Values are
// XML-unescaped after extraction. Never returns credentials.
function fpwas_qrz_parse_xml($body) {
    $out = array('key' => '', 'error' => '', 'call' => null);
    if (!is_string($body) || trim($body) === '') {
        $out['error'] = 'empty response';
        return $out;
    }
    $get = function ($tag, $text) {
        if (preg_match('/<' . $tag . '>(.*?)<\/' . $tag . '>/s', $text, $m)) {
            $v = trim($m[1]);
            if (preg_match('/^<!\[CDATA\[(.*)\]\]>$/s', $v, $c)) {
                $v = $c[1];
            }
            return trim(htmlspecialchars_decode($v, ENT_QUOTES | ENT_XML1));
        }
        return null;
    };
    $session = null;
    if (preg_match('/<Session>(.*?)<\/Session>/s', $body, $m)) {
        $session = $m[1];
    }
    if ($session !== null) {
        $k = $get('Key', $session);
        if ($k !== null) {
            $out['key'] = $k;
        }
        $e = $get('Error', $session);
        if ($e !== null) {
            $out['error'] = $e;
        }
    }
    if (preg_match('/<Callsign>(.*?)<\/Callsign>/s', $body, $m)) {
        $cs = $m[1];
        $out['call'] = array(
            'call'    => (string)($get('call', $cs) ?: ''),
            'fname'   => (string)($get('fname', $cs) ?: ''),
            'name'    => (string)($get('name', $cs) ?: ''),
            'state'   => strtoupper((string)($get('state', $cs) ?: '')),
            'country' => (string)($get('country', $cs) ?: ''),
        );
    }
    if ($session === null && $out['call'] === null) {
        $out['error'] = 'unparsable response';
    }
    return $out;
}

// Session-key state for this request, kept in a global so it can be
// reset (after a session expiry) and so tests can clear it.
//   key:  null = not tried yet, '' = tried and unavailable, string = key
//   dead: true when the stored API key was rejected and there are no
//         username/password credentials to re-login with - further lookups
//         in this request are skipped without calling QRZ again.
if (!isset($GLOBALS['fpwas_qrz_state'])) {
    $GLOBALS['fpwas_qrz_state'] = array('key' => null, 'dead' => false);
}

function fpwas_qrz_session_key($reset = false) {
    if ($reset) {
        $GLOBALS['fpwas_qrz_state'] = array('key' => null, 'dead' => false);
    }
    $st = &$GLOBALS['fpwas_qrz_state'];
    if ($st['dead']) {
        return '';
    }
    if ($st['key'] !== null) {
        return $st['key'];
    }
    if (fpwas_qrz_has_credentials()) {
        $user = trim((string)FPWAS_QRZ_USERNAME);
        $pass = (string)FPWAS_QRZ_PASSWORD;
        // Login is a POST so the password is in the body, not the URL.
        $post = http_build_query(array(
            'username' => $user,
            'password' => $pass,
            'agent'    => fpwas_qrz_agent(),
        ));
        $body = fpwas_qrz_http('https://xmldata.qrz.com/xml/current/', $post);
        if ($body === false) {
            error_log('[FPWAS QRZ] login request failed (no response from QRZ)');
            $st['key'] = '';
            return '';
        }
        $p = fpwas_qrz_parse_xml($body);
        if ($p['key'] !== '') {
            $st['key'] = $p['key'];
            return $st['key'];
        }
        error_log('[FPWAS QRZ] login failed: ' . ($p['error'] !== '' ? $p['error'] : 'no session key returned'));
        $st['key'] = '';
        return '';
    }
    // No username/password: try the stored API key as a session key.
    $api = defined('FPWAS_QRZ_API_KEY') ? trim((string)FPWAS_QRZ_API_KEY) : '';
    if ($api !== '') {
        $st['key'] = $api;
        return $st['key'];
    }
    $st['key'] = '';
    return '';
}

// Remember a renewed session key from a lookup response.
function fpwas_qrz_remember_key($key) {
    if ($key !== '') {
        $GLOBALS['fpwas_qrz_state']['key'] = $key;
    }
}

// One QRZ lookup for a base callsign. Returns
// array('state' => 2-letter US state or '', 'name' => first name or '',
// 'country' => country or '') on success, or array('error' => reason) on
// failure. Re-logins once and retries once when the session has expired
// (only possible with username/password).
function fpwas_qrz_fetch($call) {
    $base = fpwas_qrz_base_call($call);
    if ($base === '') {
        return array('error' => 'no callsign');
    }
    $key = fpwas_qrz_session_key();
    if ($key === '') {
        return array('error' => 'QRZ is not configured');
    }
    for ($attempt = 0; $attempt < 2; $attempt++) {
        $url = 'https://xmldata.qrz.com/xml/current/?' . http_build_query(array(
            's' => $key, 'callsign' => $base, 'agent' => fpwas_qrz_agent(),
        ));
        $body = fpwas_qrz_http($url);
        if ($body === false) {
            error_log('[FPWAS QRZ] lookup request failed for ' . $base . ' (no response from QRZ)');
            return array('error' => 'no response from QRZ');
        }
        $p = fpwas_qrz_parse_xml($body);
        if ($p['call'] !== null) {
            if ($p['key'] !== '') {
                fpwas_qrz_remember_key($p['key']);
            }
            $fname = $p['call']['fname'];
            $name  = ($fname !== '') ? $fname : $p['call']['name'];
            return array(
                'state'   => $p['call']['state'],
                'name'    => $name,
                'country' => $p['call']['country'],
            );
        }
        // No Callsign node: session problem, or the callsign is not found.
        // Tell them apart by the error text: QRZ reports a dead session
        // as "session timeout" (or similar); "callsign not found" is
        // just an unknown callsign and says nothing about the session.
        // (A "callsign not found" response carries no <Key>, so the
        // absence of a key on its own is NOT a session problem.) A
        // response with no Callsign and no error text is an unknown
        // failure, not a session problem.
        $err = $p['error'];
        $sessionProblem = ($err !== '' && (stripos($err, 'session') !== false
            || stripos($err, 'timeout') !== false
            || stripos($err, 'expired') !== false));
        if ($sessionProblem && $attempt === 0 && fpwas_qrz_has_credentials()) {
            // Session expired: re-login once and retry.
            $key = fpwas_qrz_session_key(true);
            if ($key === '') {
                error_log('[FPWAS QRZ] re-login failed for ' . $base);
                return array('error' => 'QRZ login failed');
            }
            continue;
        }
        if ($sessionProblem && !fpwas_qrz_has_credentials()) {
            // The stored API key was rejected as a session key and there is
            // nothing to re-login with: stop trying for this request.
            $GLOBALS['fpwas_qrz_state']['dead'] = true;
            error_log('[FPWAS QRZ] lookup failed for ' . $base . ': stored API key is not a valid session key (QRZ needs username/password - see README)');
            return array('error' => 'stored API key is not a valid QRZ session key');
        }
        error_log('[FPWAS QRZ] lookup failed for ' . $base . ': ' . ($err !== '' ? $err : 'callsign not found'));
        return array('error' => ($err !== '' ? $err : 'callsign not found'));
    }
    return array('error' => 'lookup failed');
}

// --- Cache --------------------------------------------------------
// qrz_cache is created in fpwas_create_schema() (db.php). Lookups are
// case-insensitive on the callsign: everything is stored upper case.

function fpwas_qrz_cache_get(PDO $pdo, $call) {
    $stmt = $pdo->prepare("SELECT callsign, state, name, country, fetched_at FROM qrz_cache WHERE callsign = :c LIMIT 1");
    $stmt->execute(array(':c' => fpwas_qrz_base_call($call)));
    $row = $stmt->fetch();
    return $row ? $row : false;
}

function fpwas_qrz_cache_put(PDO $pdo, $call, $r) {
    $stmt = $pdo->prepare("INSERT OR REPLACE INTO qrz_cache (callsign, state, name, country, fetched_at) VALUES (:c, :s, :n, :co, :t)");
    $stmt->execute(array(
        ':c'  => fpwas_qrz_base_call($call),
        ':s'  => isset($r['state'])   ? (string)$r['state']   : '',
        ':n'  => isset($r['name'])    ? (string)$r['name']    : '',
        ':co' => isset($r['country']) ? (string)$r['country'] : '',
        ':t'  => time(),
    ));
}

// The full lookup chain for one callsign: fresh cache entry, else QRZ
// (and cache the result). Returns
// array('state','name','country','source') with source 'cache' or 'qrz',
// or false when nothing was found or QRZ is not configured. Never throws
// for a QRZ failure - it just returns false.
function fpwas_qrz_lookup(PDO $pdo, $call) {
    $base = fpwas_qrz_base_call($call);
    if ($base === '') {
        return false;
    }
    $days = defined('FPWAS_QRZ_CACHE_DAYS') ? (int)FPWAS_QRZ_CACHE_DAYS : 180;
    if ($days < 0) {
        $days = 180;
    }
    $row = fpwas_qrz_cache_get($pdo, $base);
    if ($row !== false) {
        if ((int)$row['fetched_at'] >= time() - $days * 86400) {
            return array(
                'state'   => (string)$row['state'],
                'name'    => (string)$row['name'],
                'country' => (string)$row['country'],
                'source'  => 'cache',
            );
        }
    }
    if (!fpwas_qrz_enabled()) {
        return false;
    }
    $r = fpwas_qrz_fetch($base);
    if (isset($r['error'])) {
        return false;
    }
    fpwas_qrz_cache_put($pdo, $base, $r);
    return array(
        'state'   => $r['state'],
        'name'    => $r['name'],
        'country' => $r['country'],
        'source'  => 'qrz',
    );
}

// Fill a missing STATE (WAS, $isDx false) or COUNTRY (DX, $isDx true) on a
// mapped QSO array, and the NAME when that is blank too. $q has the same
// keys fpwas_validate_qso() / fpwas_validate_dx_qso() expect, so this runs
// right before validation in the import and in the add/edit handlers. A
// value already present is never overwritten and never looked up. Returns
// true when it filled the location field (spc or country), false otherwise
// (already filled, no callsign, cache/QRZ found nothing, or the result was
// not a usable US state / country).
function fpwas_qrz_fill_qso(PDO $pdo, &$q, $isDx) {
    $locKey = $isDx ? 'country' : 'spc';
    if (trim((string)(isset($q[$locKey]) ? $q[$locKey] : '')) !== '') {
        return false;
    }
    $call = isset($q['callsign']) ? $q['callsign'] : '';
    if (trim($call) === '') {
        return false;
    }
    $r = fpwas_qrz_lookup($pdo, $call);
    if ($r === false) {
        return false;
    }
    if (!$isDx) {
        $st = strtoupper(trim((string)$r['state']));
        if ($st === '' || !preg_match('/^[A-Z]{2}$/', $st)) {
            return false;
        }
        $states = fpwas_us_states();
        if (!isset($states[$st]) && $st !== 'DC') {
            return false;
        }
        $q['spc'] = $st;
    } else {
        $co = trim((string)$r['country']);
        if ($co === '') {
            return false;
        }
        $q['country'] = substr($co, 0, FPWAS_DX_MAX_COUNTRY_CHARS);
    }
    if (trim((string)(isset($q['name']) ? $q['name'] : '')) === '' && trim((string)$r['name']) !== '') {
        $q['name'] = substr(trim((string)$r['name']), 0, FPWAS_MAX_NAME_CHARS);
    }
    return true;
}
