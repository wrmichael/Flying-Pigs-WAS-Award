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
// ============================================================
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/mail.php';

function fpwas_logged_in() {
    return !empty($_SESSION['fpwas_call']) && !empty($_SESSION['fpwas_fpn']);
}

function fpwas_me() {
    return array(
        'call'  => isset($_SESSION['fpwas_call']) ? $_SESSION['fpwas_call'] : '',
        'fpn'   => isset($_SESSION['fpwas_fpn']) ? (int)$_SESSION['fpwas_fpn'] : 0,
        'name'  => isset($_SESSION['fpwas_name']) ? $_SESSION['fpwas_name'] : '',
        'email' => isset($_SESSION['fpwas_email']) ? $_SESSION['fpwas_email'] : '',
    );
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
function fpwas_is_admin(PDO $pdo = null) {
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
    $_SESSION['fpwas_fpn']   = (int)$user['fp_number'];
    $_SESSION['fpwas_name']  = $user['name'];
    $_SESSION['fpwas_email'] = $user['email'];
}

function fpwas_do_logout() {
    unset($_SESSION['fpwas_call'], $_SESSION['fpwas_fpn'],
          $_SESSION['fpwas_name'], $_SESSION['fpwas_email']);
    // Keep any other session data (e.g. an admin flag) intact;
    // this system uses one unified login, so there is none.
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
        if ($call === '' || $fp === '' || $email === '') {
            $errors[] = 'Enter your callsign, FP number and email address.';
        } elseif (!fpwas_valid_callsign($call)) {
            $errors[] = 'That callsign does not look valid.';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'That email address does not look valid.';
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
        // account exists for the pair.
        $notice = 'If an account matches that callsign, FP number and email, a new password has been emailed to that address.';
        if ($call !== '' && $fp !== '' && $email !== '') {
            $user = fpwas_find_user($pdo, $call, (int)$fp);
            if ($user && strcasecmp(trim($user['email']), $email) === 0) {
                $password = fpwas_random_password();
                $stmt = $pdo->prepare(
                    "UPDATE users SET password_hash = :h, updated_at = :t WHERE id = :id"
                );
                $stmt->execute(array(':h' => password_hash($password, PASSWORD_DEFAULT), ':t' => time(), ':id' => (int)$user['id']));
                $subject = 'Your new Flying Pigs Worked All States password';
                $body = "Hello " . $user['name'] . " (" . $user['callsign'] . "),\n\n"
                    . "Here is your new password for the Flying Pigs Worked All States award logbook.\n\n"
                    . 'Callsign: ' . $user['callsign'] . "\n"
                    . 'FP#: ' . fpwas_fmt_fp($user['fp_number']) . "\n"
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
