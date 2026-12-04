<?php
// ============================================================
// Flying Pigs WAS Award - mail helper
// Sends via PHP mail(), or appends to FPWAS_MAIL_LOG when
// that config value is set (testing / hosts where mail()
// is broken). Plain-text mail only; no passwords are ever
// shown on screen - they only travel by email.
// ============================================================
require_once __DIR__ . '/config.php';

// Send (or log) one plain-text email. Returns true on success.
function fpwas_mail($to, $subject, $body) {
    $log = defined('FPWAS_MAIL_LOG') ? FPWAS_MAIL_LOG : '';
    if ($log !== '') {
        $dir = dirname($log);
        if (!is_dir($dir)) {
            @mkdir($dir, 0770, true);
        }
        // Protect the log folder from web downloads, the same
        // way the database folder is protected (the log can
        // hold password emails). The helper lives in db.php;
        // guard the call so mail.php still works if it is
        // ever loaded on its own.
        if (function_exists('fpwas_protect_db_dir')) {
            fpwas_protect_db_dir($dir);
        }
        $rec = '---- ' . gmdate('Y-m-d H:i:s') . " UTC ----\n"
            . 'To: ' . $to . "\n"
            . 'Subject: ' . $subject . "\n\n"
            . $body . "\n";
        return @file_put_contents($log, $rec, FILE_APPEND | LOCK_EX) !== false;
    }
    $headers = 'From: ' . FPWAS_MAIL_FROM . "\r\n"
        . "Content-Type: text/plain; charset=utf-8\r\n"
        . "Content-Transfer-Encoding: 8bit\r\n";
    return @mail($to, $subject, $body, $headers);
}

// A random password a human can type: 12 characters from an
// unambiguous alphabet (no 0/O, 1/l/I to confuse anyone).
function fpwas_random_password($len = 12) {
    $alphabet = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ23456789';
    $n = strlen($alphabet);
    $pw = '';
    for ($i = 0; $i < $len; $i++) {
        $pw .= $alphabet[random_int(0, $n - 1)];
    }
    return $pw;
}

// Absolute base URL of this install, for links in emails.
// Uses the current request's host, so it is right on any
// domain the folder is served from.
function fpwas_base_url() {
    $scheme = 'http';
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        $scheme = 'https';
    } elseif (!empty($_SERVER['HTTP_X_FORWARDED_PROTO'])) {
        $scheme = strtolower(trim($_SERVER['HTTP_X_FORWARDED_PROTO'])) === 'https' ? 'https' : 'http';
    }
    $host = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'localhost';
    $dir = rtrim(dirname(isset($_SERVER['SCRIPT_NAME']) ? $_SERVER['SCRIPT_NAME'] : '/'), '/');
    return $scheme . '://' . $host . $dir;
}
