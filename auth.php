<?php
// ============================================================
// Flying Pigs WAS Award - self-contained account auth (v2)
// A member requests access with callsign + FP number + email.
// The system verifies the pair against the club roster,
// generates a random password, stores ONLY its
// password_hash() in the users table, and emails the plain
// password to the member. Login is callsign + password.
// The password is never shown on screen. The email is
// user-supplied (the roster has no emails); the FP number
// is the membership check.
//
// Since v4.4 a non-member can also hold an account: leave
// the FP# field blank on "Need a password?" and the system
// creates a Javelina awards account (fp_number = 0, no
// roster check - the callsign must NOT be on the roster).
// Since v4.9.0 a Javelina account logs QSOs and tracks
// progress like a member account, but cannot earn any
// award until they join Flying Pigs. On each login (and
// on session resume) the roster is checked: a match
// converts the account to a member account, QSOs and
// all, with a one-time congratulations banner. It shares
// the same emailed-password login, and the same "Forgot
// your password" form (leave FP# blank there too).
// ============================================================
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/mail.php';

// --- Shared session (single sign-on with the chat) --------
// Both apps use the SAME session name and a cookie path of
// '/', so the browser sends the same session cookie to the
// awards folder and the chat folder, and both apps read the
// same $_SESSION. The shared login lives in
// $_SESSION['fp_user'] (call, fpn, name, email,
// is_javelina): the chat writes it on login and this page
// reads it here, and vice versa. Each app keeps its own
// keys (fpwas_* / fpchat_*) alongside it, so neither
// clobbers the other's data. Use this instead of a bare
// session_start() on every awards entry page.
define('FPWAS_SESSION_NAME', 'FPSESSION');

function fpwas_session_start() {
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    session_name(FPWAS_SESSION_NAME);
    // Cookie for the whole site (path '/'), so the chat
    // folder gets it too. Lifetime 0 = browser session.
    // Positional form: works on PHP 7.4 and newer.
    session_set_cookie_params(0, '/', '', false, true);
    session_start();
}

// Adopt a login made on the chat: if the shared key is
// present and this page has no login of its own yet, set
// the awards keys from it. An FP member (is_javelina = 0)
// is logged in here with the same account. A Javelina
// (is_javelina = 1) has no awards account on the CHAT side,
// so they are NOT logged in here - and any awards keys
// left over from an earlier FP login are cleared, so a
// Javelina can never inherit them. The one exception (v4.4):
// a Javelina AWARDS account (fp_number 0, same callsign)
// is a real awards identity, so when the shared key is a
// Javelina with the same callsign as the awards session,
// the awards session is kept - logging into the chat as a
// Javelina must not log a Javelina awards member out of
// the awards system.
function fpwas_sso_adopt() {
    if (empty($_SESSION['fp_user']) || !is_array($_SESSION['fp_user'])) {
        return;
    }
    $u = $_SESSION['fp_user'];
    if (!empty($u['is_javelina'])) {
        $wasCall = isset($_SESSION['fpwas_call']) ? (string)$_SESSION['fpwas_call'] : '';
        $wasFpn = isset($_SESSION['fpwas_fpn']) ? (int)$_SESSION['fpwas_fpn'] : null;
        if ($wasFpn === 0 && $wasCall !== '' && isset($u['call'])
            && strtoupper($wasCall) === strtoupper((string)$u['call'])) {
            return; // same Javelina, keep the awards session
        }
        unset($_SESSION['fpwas_call'], $_SESSION['fpwas_fpn'],
              $_SESSION['fpwas_name'], $_SESSION['fpwas_email']);
        return;
    }
    if (empty($u['call']) || empty($u['fpn'])) {
        return;
    }
    if (empty($_SESSION['fpwas_call'])) {
        $_SESSION['fpwas_call']  = $u['call'];
        // Stored negative; -abs() so a legacy positive
        // shared key cannot leak into owner_fpn storage.
        $_SESSION['fpwas_fpn']   = -abs((int)$u['fpn']);
        $_SESSION['fpwas_name']  = isset($u['name']) ? $u['name'] : '';
        $_SESSION['fpwas_email'] = isset($u['email']) ? $u['email'] : '';
    }
}

function fpwas_logged_in() {
    fpwas_sso_adopt();
    // fpwas_fpn is 0 for a Javelina awards account (v4.4),
    // and empty(0) is true in PHP - so check isset, not
    // !empty, for the FP number.
    return !empty($_SESSION['fpwas_call'])
        && isset($_SESSION['fpwas_fpn']) && $_SESSION['fpwas_fpn'] !== '';
}

function fpwas_me() {
    return array(
        'call'  => isset($_SESSION['fpwas_call']) ? $_SESSION['fpwas_call'] : '',
        'fpn'   => isset($_SESSION['fpwas_fpn']) ? (int)$_SESSION['fpwas_fpn'] : 0,
        'name'  => isset($_SESSION['fpwas_name']) ? $_SESSION['fpwas_name'] : '',
        'email' => isset($_SESSION['fpwas_email']) ? $_SESSION['fpwas_email'] : '',
    );
}

// v4.9.0 session resume: an already-logged-in non-member
// whose callsign has joined the roster converts without
// re-login. Call after fpwas_db() on entry pages. Returns
// the congratulations text to show once, or ''.
function fpwas_session_conversion_check(PDO $pdo) {
    if (!fpwas_logged_in()) { return ''; }
    $me = fpwas_me();
    if ((int)$me['fpn'] === 0) {
        $user = fpwas_find_user($pdo, $me['call'], 0);
        if ($user) {
            list($status, $convUser) = fpwas_maybe_convert_nonmember($pdo, $user);
            if ($status === 'converted' && $convUser) {
                $_SESSION['fpwas_fpn'] = -abs((int)$convUser['fp_number']);
                $_SESSION['fpwas_name'] = $convUser['name'];
                $_SESSION['fp_user'] = array(
                    'call' => $convUser['callsign'],
                    'fpn' => -abs((int)$convUser['fp_number']),
                    'name' => $convUser['name'],
                    'email' => $convUser['email'],
                    'is_javelina' => 0,
                );
                $me = fpwas_me();
            }
        }
    }
    // One-time congratulations banner (persisted flag).
    if ((int)$me['fpn'] !== 0) {
        $user = fpwas_find_user($pdo, $me['call'], $me['fpn']);
        if ($user && (int)$user['converted_at'] > 0 && (int)$user['congrats_seen_at'] === 0) {
            $stmt = $pdo->prepare("UPDATE users SET congrats_seen_at = :t WHERE id = :id");
            $stmt->execute(array(':t' => time(), ':id' => (int)$user['id']));
            return 'Congratulations, ' . $me['call'] . ' - you are now FP ' . fpwas_fmt_fp($me['fpn']) . '. Your account is a member account and your log counts toward awards.';
        }
    }
    return '';
}

// Logged in AND an admin? Two sources, either one is enough:
//   - the roster's super flag: the club's main database
//     (read-only, when FPWAS_ROSTER_DB_PATH is set) or the
//     local members table (members.csv) - a member with
//     super=1 is an admin; or
//   - the admin list in config.php (callsign + FP number).
// The config list matters because AC9HP (Wayne, the award's
// creator) is not flagged super in the roster, so he keeps
// admin access through config. KF8FCC is flagged super=1 in
// the roster, so he is an admin through the roster (Wayne
// confirmed 2026-12-04 to leave him in).
// $pdo is needed for the roster lookup; without it only the
// config list is checked.
function fpwas_is_admin(?PDO $pdo = null) {
    if (!fpwas_logged_in()) {
        return false;
    }
    $call = $_SESSION['fpwas_call'];
    $fp = (int)$_SESSION['fpwas_fpn'];
    if ($pdo !== null) {
        $member = fpwas_roster_lookup($pdo, $call, $fp);
        if ($member && (int)$member['is_admin'] === 1) {
            return true;
        }
    }
    return fpwas_is_admin_pair($call, $fp);
}

function fpwas_do_login($user) {
    session_regenerate_id(true);
    $_SESSION['fpwas_call']  = $user['callsign'];
    $_SESSION['fpwas_fpn']   = ((int)$user['fp_number'] === 0) ? 0 : -abs((int)$user['fp_number']);
    $_SESSION['fpwas_name']  = $user['name'];
    $_SESSION['fpwas_email'] = $user['email'];
    // Shared key for single sign-on: the chat reads this
    // and logs the member in there too. The FP number is
    // stored negative (the awards convention). A Javelina
    // awards account (fp_number 0, v4.4) is a Javelina in
    // the shared key too, so the chat treats it as one.
    $_SESSION['fp_user'] = array(
        'call'        => $user['callsign'],
        'fpn'         => ((int)$user['fp_number'] === 0) ? 0 : -abs((int)$user['fp_number']),
        'name'        => $user['name'],
        'email'       => $user['email'],
        'is_javelina' => ((int)$user['fp_number'] === 0) ? 1 : 0,
    );
}

function fpwas_do_logout() {
    unset($_SESSION['fpwas_call'], $_SESSION['fpwas_fpn'],
          $_SESSION['fpwas_name'], $_SESSION['fpwas_email'],
          $_SESSION['fp_user']);
    // Keep any other session data (e.g. an admin flag) intact;
    // this system uses one unified login, so there is none.
    // Clearing fp_user logs the member out of the chat too
    // (single sign-on works both ways).
}

// Handle the account POST actions: login, logout,
// request_password, forgot. $self is the page to return to
// after login/logout (e.g. 'index.php' or 'admin.php').
// Returns array($errors, $notice). Successful login/logout
// redirect and exit; the other two render in place.
function fpwas_auth_post(PDO $pdo, $self) {
    $errors = array();
    $notice = '';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return array($errors, $notice);
    }
    $action = isset($_POST['action']) ? $_POST['action'] : '';

    if ($action === 'login') {
        $call = fpwas_normalise_callsign(isset($_POST['callsign']) ? $_POST['callsign'] : '');
        $password = isset($_POST['password']) ? (string)$_POST['password'] : '';
        if ($call === '' || $password === '') {
            $errors[] = 'Enter both your callsign and your password.';
        } else {
            $matched = false;
            foreach (fpwas_find_users_by_call($pdo, $call) as $user) {
                if (password_verify($password, $user['password_hash'])) {
                    // v4.9.0: a non-member who has since joined
                    // converts on login (roster check).
                    if ((int)$user['fp_number'] === 0) {
                        list($convStatus, $convUser) = fpwas_maybe_convert_nonmember($pdo, $user);
                        if ($convStatus === 'converted' && $convUser) { $user = $convUser; }
                    }
                    fpwas_do_login($user);
                    $matched = true;
                    break;
                }
            }
            if ($matched) {
                header('Location: ' . $self);
                exit;
            }
            // Generic on purpose: do not say whether the
            // callsign or the password was wrong.
            $errors[] = 'Callsign or password not recognised. If you have no password yet, request one below.';
        }
    } elseif ($action === 'logout') {
        fpwas_do_logout();
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
        }
        session_destroy();
        header('Location: ' . $self);
        exit;
    } elseif ($action === 'request_password') {
        $call = fpwas_normalise_callsign(isset($_POST['callsign']) ? $_POST['callsign'] : '');
        $fp = fpwas_parse_fp(isset($_POST['fp']) ? $_POST['fp'] : '');
        $email = trim(isset($_POST['email']) ? $_POST['email'] : '');
        if ($call === '' || $email === '') {
            $errors[] = 'Enter your callsign and email address.';
        } elseif (!fpwas_valid_callsign($call)) {
            $errors[] = 'That callsign does not look valid.';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'That email address does not look valid.';
        } elseif ($fp === '') {
            // Javelina awards account (v4.4): no FP number.
            // The callsign must NOT be on the roster - a
            // roster callsign belongs to a member, who must
            // register with their FP number instead. A Silent
            // Key callsign is refused too. The account is
            // created with fp_number = 0 and the same emailed
            // random password as a member account.
            $member = fpwas_roster_lookup_callsign($pdo, $call);
            if ($member && (int)$member['is_sk'] === 1) {
                $errors[] = $call . ' is a Silent Key. This logbook is for the living, OM - 73 and rest easy.';
            } elseif ($member) {
                $errors[] = $call . ' is on the club roster - you are a Flying Pig. Enter your FP number above to request a member password instead.';
            } elseif (!empty(fpwas_find_users_by_call($pdo, $call))) {
                $errors[] = 'An account already exists for that callsign. Use "Forgot your password" below to have a new one emailed.';
            } else {
                $password = fpwas_random_password();
                $stmt = $pdo->prepare(
                    "INSERT INTO users (callsign, fp_number, name, email, password_hash, created_at, updated_at)
                     VALUES (:c, 0, '', :e, :h, :t, :t)"
                );
                $stmt->execute(array(
                    ':c' => $call, ':e' => $email,
                    ':h' => password_hash($password, PASSWORD_DEFAULT),
                    ':t' => time(),
                ));
                $subject = 'Your Flying Pigs Worked All States password';
                $body = "Hello " . $call . ",\n\n"
                    . "Here is your password for the Flying Pigs Worked All States award logbook.\n\n"
                    . 'Callsign: ' . $call . "\n"
                    . 'Password: ' . $password . "\n\n"
                    . "You registered as a Javelina (no FP number) - you can log QSOs and track\n"
                    . "your progress now. Awards unlock when you join Flying Pigs: after joining,\n"
                    . "just log in again and your account converts to a member account\n"
                    . "automatically, with your log intact.\n\n"
                    . "Log in here:\n" . fpwas_base_url() . "/index.php\n\n"
                    . "This password is only for the Worked All States award system.\n"
                    . "Keep it somewhere safe, and do not share it.\n\n"
                    . "73 and oink! - Flying Pigs International QRP Club (W8PIG)\n";
                if (fpwas_mail($email, $subject, $body)) {
                    $notice = 'A password has been emailed to ' . $email . '. Check your inbox (and spam folder) - the password is not shown here.';
                } else {
                    $errors[] = 'Your account was created, but the password email could not be sent. Use "Forgot your password" below to have a new one emailed.';
                }
            }
        } else {
            // The roster lookup reads from whichever roster
            // source is configured: the club's main database
            // (read-only) when FPWAS_ROSTER_DB_PATH is set,
            // else the local members table (members.csv).
            $member = fpwas_roster_lookup($pdo, $call, (int)$fp);
            if (!$member) {
                $errors[] = 'That callsign and FP number do not match the club roster. Check your FP number and try again.';
            } elseif ((int)$member['is_sk'] === 1) {
                $errors[] = $call . ' is a Silent Key. This logbook is for the living, OM - 73 and rest easy.';
            } elseif (fpwas_find_user($pdo, $call, (int)$fp)) {
                $errors[] = 'An account already exists for that callsign and FP number. Use "Forgot your password" below to have a new one emailed.';
            } else {
                $password = fpwas_random_password();
                $stmt = $pdo->prepare(
                    "INSERT INTO users (callsign, fp_number, name, email, password_hash, created_at, updated_at)
                     VALUES (:c, :f, :n, :e, :h, :t, :t)"
                );
                $stmt->execute(array(
                    ':c' => $member['callsign'], ':f' => -abs((int)$member['fpn']),
                    ':n' => $member['firstname'], ':e' => $email,
                    ':h' => password_hash($password, PASSWORD_DEFAULT),
                    ':t' => time(),
                ));
                $subject = 'Your Flying Pigs Worked All States password';
                $body = "Hello " . $member['firstname'] . " (" . $member['callsign'] . "),\n\n"
                    . "Here is your password for the Flying Pigs Worked All States award logbook.\n\n"
                    . 'Callsign: ' . $member['callsign'] . "\n"
                    . 'FP#: ' . fpwas_fmt_fp($member['fpn']) . "\n"
                    . 'Password: ' . $password . "\n\n"
                    . "Log in here:\n" . fpwas_base_url() . "/index.php\n\n"
                    . "This password is only for the Worked All States award system.\n"
                    . "Keep it somewhere safe, and do not share it.\n\n"
                    . "73 and oink! - Flying Pigs International QRP Club (W8PIG)\n";
                if (fpwas_mail($email, $subject, $body)) {
                    $notice = 'A password has been emailed to ' . $email . '. Check your inbox (and spam folder) - the password is not shown here.';
                } else {
                    $errors[] = 'Your account was created, but the password email could not be sent. Use "Forgot your password" below to have a new one emailed.';
                }
            }
        }
    } elseif ($action === 'forgot') {
        $call = fpwas_normalise_callsign(isset($_POST['callsign']) ? $_POST['callsign'] : '');
        $fp = fpwas_parse_fp(isset($_POST['fp']) ? $_POST['fp'] : '');
        $email = trim(isset($_POST['email']) ? $_POST['email'] : '');
        // Generic message either way: do not reveal whether an
        // account exists for the pair. A blank FP# looks up a
        // Javelina account (v4.4, fp_number 0).
        $notice = 'If an account matches that callsign, FP number and email, a new password has been emailed to that address.';
        if ($call !== '' && $email !== '') {
            $user = fpwas_find_user($pdo, $call, (int)$fp);
            if ($user && strcasecmp(trim($user['email']), $email) === 0) {
                $password = fpwas_random_password();
                $stmt = $pdo->prepare(
                    "UPDATE users SET password_hash = :h, updated_at = :t WHERE id = :id"
                );
                $stmt->execute(array(':h' => password_hash($password, PASSWORD_DEFAULT), ':t' => time(), ':id' => (int)$user['id']));
                $subject = 'Your new Flying Pigs Worked All States password';
                $fpLine = ((int)$user['fp_number'] !== 0)
                    ? 'FP#: ' . fpwas_fmt_fp($user['fp_number']) . "\n"
                    : '';
                $body = "Hello " . ($user['name'] !== '' ? $user['name'] : $user['callsign']) . " (" . $user['callsign'] . "),\n\n"
                    . "Here is your new password for the Flying Pigs Worked All States award logbook.\n\n"
                    . 'Callsign: ' . $user['callsign'] . "\n"
                    . $fpLine
                    . 'Password: ' . $password . "\n\n"
                    . "Log in here:\n" . fpwas_base_url() . "/index.php\n\n"
                    . "Your old password no longer works.\n\n"
                    . "73 and oink! - Flying Pigs International QRP Club (W8PIG)\n";
                fpwas_mail($user['email'], $subject, $body);
            }
        }
    }
    return array($errors, $notice);
}
