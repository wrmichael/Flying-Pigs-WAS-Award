<?php
// ============================================================
// Flying Pigs WAS Award - printable certificate (v2)
// Only the award holder (logged in with their callsign and
// password) and admins may view a given certificate.
// Everyone else gets a plain "not found" - the certificate's
// existence is not confirmed to strangers.
// ?id=N            view the WAS certificate (printable page)
// ?id=N&download=1 download a standalone HTML copy
// ?id=N&type=dx    the DX Award certificate instead (same
//                  holder/admin rule, DX-001, DX-002, ...)
// ?id=N&type=special  a special all-FP award certificate
//                  (v4.4): Golden Pig (WAS-GP-001, ...) or
//                  Sky Dancers (DX-SD-001, ...), from the
//                  special_awards table. Same holder/admin
//                  rule. The special certificates show two
//                  flying pigs dancing in the sky.
// ============================================================
require_once __DIR__ . '/auth.php';
fpwas_session_start(); // shared session (single sign-on with the chat)
fpwas_sso_adopt();     // adopt a login made on the chat

$pdo = fpwas_db();
$id = (int)(isset($_GET['id']) ? $_GET['id'] : 0);
$type = 'was';
if (isset($_GET['type']) && $_GET['type'] === 'dx') {
    $type = 'dx';
} elseif (isset($_GET['type']) && $_GET['type'] === 'special') {
    $type = 'special';
}
$download = !empty($_GET['download']);

if ($type === 'dx') {
    $stmt = $pdo->prepare("SELECT * FROM dx_applications WHERE id = :id");
} elseif ($type === 'special') {
    $stmt = $pdo->prepare("SELECT * FROM special_awards WHERE id = :id");
} else {
    $stmt = $pdo->prepare("SELECT * FROM applications WHERE id = :id");
}
$stmt->execute(array(':id' => $id));
$app = $stmt->fetch();

$allowed = false;
if ($app && ($type === 'special' || $app['status'] === 'approved')) {
    if (fpwas_logged_in()
        && strtoupper(fpwas_me()['call']) === strtoupper($app['applicant_call'])
        && (int)fpwas_me()['fpn'] === (int)$app['applicant_fpn']) {
        $allowed = true; // the award holder
    }
    if (fpwas_is_admin($pdo)) {
        $allowed = true; // an admin
    }
}

if (!$allowed) {
    http_response_code(404);
    echo "<!DOCTYPE html><html><head><meta charset=\"utf-8\"><title>Not found</title></head>"
        . "<body><h1>Certificate not found</h1>"
        . "<p>Either that certificate does not exist, or you are not the holder. "
        . "Log in with your callsign and password to collect it.</p>"
        . "<p><a href=\"index.php\">Back to the WAS logbook</a></p></body></html>";
    exit;
}

$name = $app['applicant_name'] !== '' ? $app['applicant_name'] : $app['applicant_call'];
$issued = $app['approved_at'] ? date('F j, Y', (int)$app['approved_at']) : '';

function fpwas_cert_body($app, $name, $issued) {
    $h = '';
    $h .= '<div class="cert">';
    $h .= '<div class="cert-inner">';
    $h .= '<div class="cert-pig" aria-hidden="true">&#128022;</div>';
    $h .= '<p class="cert-club">Flying Pigs International QRP Club</p>';
    $h .= '<p class="cert-station">Club station W8PIG</p>';
    $h .= '<h1 class="cert-title">Worked All States Award</h1>';
    $h .= '<p class="cert-text">This is to certify that</p>';
    $h .= '<p class="cert-name">' . fpwas_esc($name) . '</p>';
    $h .= '<p class="cert-call">' . fpwas_esc($app['applicant_call']) . ' &mdash; FP# ' . fpwas_esc(fpwas_fmt_fp($app['applicant_fpn'])) . '</p>';
    $h .= '<p class="cert-text">has worked all fifty United States on QRP power<br>'
        . 'as a member of the Flying Pigs International QRP Club.</p>';
    $h .= '<p class="cert-no">Certificate No. ' . fpwas_esc($app['cert_number']) . '</p>';
    $h .= '<p class="cert-date">Issued ' . fpwas_esc($issued) . '</p>';
    $h .= '<div class="cert-sig"><span>Approved by ' . fpwas_esc($app['approved_by']) . '</span><span>73 and oink!</span></div>';
    $h .= '</div></div>';
    return $h;
}

// DX Award certificate body. $app is a dx_applications row:
// level_name (e.g. "Piglet") and level (e.g. 10 countries).
function fpwas_dx_cert_body($app, $name, $issued) {
    $h = '';
    $h .= '<div class="cert">';
    $h .= '<div class="cert-inner">';
    $h .= '<div class="cert-pig" aria-hidden="true">&#128022;</div>';
    $h .= '<p class="cert-club">Flying Pigs International QRP Club</p>';
    $h .= '<p class="cert-station">Club station W8PIG</p>';
    $h .= '<h1 class="cert-title">DX Award</h1>';
    $h .= '<p class="cert-level">' . fpwas_esc($app['level_name']) . ' &mdash; ' . (int)$app['level'] . ' countries</p>';
    $h .= '<p class="cert-text">This is to certify that</p>';
    $h .= '<p class="cert-name">' . fpwas_esc($name) . '</p>';
    $h .= '<p class="cert-call">' . fpwas_esc($app['applicant_call']) . ' &mdash; FP# ' . fpwas_esc(fpwas_fmt_fp($app['applicant_fpn'])) . '</p>';
    $h .= '<p class="cert-text">has worked ' . (int)$app['level'] . ' countries outside the United States<br>'
        . 'and Canada on QRP power as a member of the Flying Pigs<br>'
        . 'International QRP Club.</p>';
    $h .= '<p class="cert-no">Certificate No. ' . fpwas_esc($app['cert_number']) . '</p>';
    $h .= '<p class="cert-date">Issued ' . fpwas_esc($issued) . '</p>';
    $h .= '<div class="cert-sig"><span>Approved by ' . fpwas_esc($app['approved_by']) . '</span><span>73 and oink!</span></div>';
    $h .= '</div></div>';
    return $h;
}

// Two flying pigs dancing in the sky (v4.4) - the motif for
// the special all-FP award certificates (Golden Pig, Sky
// Dancers). A simple hand-drawn SVG in the certificate's
// gold-and-cream palette: one winged pig defined once and
// used twice, leaning toward each other as if dancing, with
// musical notes and stars between them. The pig faces right
// in its own coordinates; the right-hand pig is mirrored
// (scale(-1,1)), which also mirrors its lean, so the pair
// leans together.
function fpwas_dancing_pigs_svg() {
    return '<svg class="cert-pigs" viewBox="0 0 320 118" role="img" aria-label="Two winged pigs dancing in the sky" xmlns="http://www.w3.org/2000/svg">'
        . '<defs><g id="fp-pig">'
        // wings (behind the body)
        . '<path d="M -4 -16 C -18 -42 -40 -48 -52 -38 C -38 -34 -24 -28 -12 -14 Z" fill="#fff8dc" stroke="#c9a227" stroke-width="1.5"/>'
        . '<path d="M 4 -12 C -6 -32 -24 -38 -34 -30 C -22 -26 -10 -20 0 -10 Z" fill="#fdf3c8" stroke="#c9a227" stroke-width="1.5"/>'
        // curly tail
        . '<path d="M -40 -2 q -11 -2 -9 -11 q 2 -7 9 -4" fill="none" stroke="#d98aa8" stroke-width="2.5" stroke-linecap="round"/>'
        // far legs (darker, behind the body)
        . '<path d="M -28 14 l -6 22" stroke="#e89bb8" stroke-width="8" stroke-linecap="round"/>'
        . '<path d="M 16 14 l 6 22" stroke="#e89bb8" stroke-width="8" stroke-linecap="round"/>'
        // near legs (dancing step)
        . '<path d="M -22 16 l -9 21" stroke="#f7c8d8" stroke-width="9" stroke-linecap="round"/>'
        . '<path d="M 22 16 l 10 20" stroke="#f7c8d8" stroke-width="9" stroke-linecap="round"/>'
        // body
        . '<ellipse cx="0" cy="0" rx="42" ry="25" fill="#f7c8d8" stroke="#d98aa8" stroke-width="2"/>'
        // ears (behind the head)
        . '<path d="M 26 -26 L 30 -39 L 39 -28 Z" fill="#f2a8c0" stroke="#d98aa8" stroke-width="1.5"/>'
        . '<path d="M 40 -28 L 46 -39 L 51 -26 Z" fill="#e89bb8" stroke="#d98aa8" stroke-width="1.5"/>'
        // head
        . '<circle cx="36" cy="-14" r="17" fill="#f7c8d8" stroke="#d98aa8" stroke-width="2"/>'
        // happy closed eye, smile, snout
        . '<path d="M 32 -19 q 5 -5 10 0" fill="none" stroke="#4a2c2c" stroke-width="2" stroke-linecap="round"/>'
        . '<path d="M 43 -4 q 5 4 11 0" fill="none" stroke="#8a4a5a" stroke-width="1.8" stroke-linecap="round"/>'
        . '<ellipse cx="51" cy="-10" rx="8" ry="6" fill="#f2a8c0" stroke="#d98aa8" stroke-width="1.5"/>'
        . '<circle cx="49" cy="-10" r="1.3" fill="#8a4a5a"/><circle cx="54" cy="-10" r="1.3" fill="#8a4a5a"/>'
        . '</g>'
        // one eighth note, drawn as paths (not a text glyph) so it renders
        // in every browser and in print, with no font dependency
        . '<g id="fp-note">'
        . '<ellipse cx="7" cy="24" rx="5.5" ry="4" transform="rotate(-18 7 24)"/>'
        . '<rect x="11" y="2" width="2" height="22"/>'
        . '<path d="M13 2 C 20 4 22 11 15 16 C 18 11 17 6 13 6 Z"/>'
        . '</g></defs>'
        // soft gold arc - the sky above the dancers
        . '<path d="M 52 104 Q 160 18 268 104" fill="none" stroke="#e8c25a" stroke-width="2" opacity="0.55"/>'
        // the two dancers, leaning toward each other
        . '<use href="#fp-pig" transform="translate(104,64) rotate(-13)"/>'
        . '<use href="#fp-pig" transform="translate(216,64) scale(-1,1) rotate(-13)"/>'
        // musical notes and stars between and around them
        . '<use href="#fp-note" transform="translate(148,4)" fill="#b57f16"/>'
        . '<use href="#fp-note" transform="translate(168,30) scale(0.7)" fill="#c9a227"/>'
        . '<use href="#fp-note" transform="translate(134,36) scale(0.6)" fill="#c9a227"/>'
        . '<path d="M 66 22 l 2.2 5.8 5.8 2.2 -5.8 2.2 -2.2 5.8 -2.2 -5.8 -5.8 -2.2 5.8 -2.2 Z" fill="#c9a227"/>'
        . '<path d="M 254 26 l 2 5 5 2 -5 2 -2 5 -2 -5 -5 -2 5 -2 Z" fill="#c9a227"/>'
        . '<circle cx="86" cy="96" r="2.5" fill="#e8c25a"/><circle cx="238" cy="98" r="2.5" fill="#e8c25a"/>'
        . '</svg>';
}

// Special all-FP award certificate body (v4.4). $app is a
// special_awards row: award_type 'golden_pig' or
// 'sky_dancers', level/level_name for Sky Dancers.
function fpwas_special_cert_body($app, $name, $issued) {
    $isGp = ($app['award_type'] === 'golden_pig');
    $title = $isGp ? 'Golden Pig' : 'Sky Dancers';
    $h = '';
    $h .= '<div class="cert">';
    $h .= '<div class="cert-inner">';
    $h .= '<div class="cert-pigs-wrap" aria-hidden="true">' . fpwas_dancing_pigs_svg() . '</div>';
    $h .= '<p class="cert-club">Flying Pigs International QRP Club</p>';
    $h .= '<p class="cert-station">Club station W8PIG</p>';
    $h .= '<h1 class="cert-title">' . $title . '</h1>';
    if (!$isGp) {
        $h .= '<p class="cert-level">' . fpwas_esc($app['level_name']) . ' &mdash; ' . (int)$app['level'] . ' countries</p>';
    }
    $h .= '<p class="cert-text">This is to certify that</p>';
    $h .= '<p class="cert-name">' . fpwas_esc($name) . '</p>';
    $fpLine = ((int)$app['applicant_fpn'] !== 0)
        ? ' &mdash; FP# ' . fpwas_esc(fpwas_fmt_fp($app['applicant_fpn']))
        : '';
    $h .= '<p class="cert-call">' . fpwas_esc($app['applicant_call']) . $fpLine . '</p>';
    if ($isGp) {
        $h .= '<p class="cert-text">has worked all fifty United States on QRP power<br>'
            . 'with Flying Pig members only &mdash; every one of the<br>'
            . 'fifty contacts a fellow Flying Pig.</p>';
    } else {
        $h .= '<p class="cert-text">has worked ' . (int)$app['level'] . ' countries outside the United States<br>'
            . 'and Canada on QRP power with Flying Pig members only<br>'
            . '&mdash; every one of the ' . (int)$app['level'] . ' contacts a fellow Flying Pig.</p>';
    }
    $h .= '<p class="cert-no">Certificate No. ' . fpwas_esc($app['cert_number']) . '</p>';
    $h .= '<p class="cert-date">Issued ' . fpwas_esc($issued) . '</p>';
    $h .= '<div class="cert-sig"><span>Approved by ' . fpwas_esc($app['approved_by']) . '</span><span>73 and oink!</span></div>';
    $h .= '</div></div>';
    return $h;
}

$certCss = '
body { background: #f4efe4; font-family: Georgia, "Times New Roman", serif; margin: 0; padding: 24px; }
.cert { max-width: 760px; margin: 0 auto; border: 6px double #b57f16; border-radius: 6px; background: #fffdf6; padding: 10px; }
.cert-inner { border: 2px solid #b57f16; border-radius: 4px; text-align: center; padding: 36px 28px; }
.cert-pig { font-size: 64px; line-height: 1; }
.cert-pigs-wrap { margin: 0 0 4px; }
.cert-pigs { width: 320px; max-width: 92%; height: auto; }
.cert-club { font-size: 22px; font-weight: bold; letter-spacing: .06em; color: #7a5a00; margin: 10px 0 0; text-transform: uppercase; }
.cert-station { color: #7a7264; margin: 4px 0 18px; letter-spacing: .12em; }
.cert-title { font-size: 34px; color: #b57f16; margin: 0 0 18px; letter-spacing: .04em; }
.cert-level { font-size: 20px; font-weight: bold; color: #7a5a00; margin: 0 0 14px; }
.cert-text { font-size: 16px; color: #2b2620; margin: 8px 0; }
.cert-name { font-size: 30px; font-weight: bold; margin: 10px 0 2px; }
.cert-call { font-size: 20px; margin: 2px 0 14px; }
.cert-no { font-size: 18px; font-weight: bold; margin: 18px 0 4px; }
.cert-date { margin: 4px 0 22px; }
.cert-sig { display: flex; justify-content: space-between; max-width: 480px; margin: 26px auto 0; border-top: 1px solid #b57f16; padding-top: 8px; font-style: italic; }
@media print { body { background: #fff; padding: 0; } .no-print { display: none !important; } .cert { border-width: 6px; } }
';

if ($download) {
    if ($type === 'dx') {
        $prefix = 'flying-pigs-dx-';
        $title = 'DX Award - ';
        $bodyHtml = fpwas_dx_cert_body($app, $name, $issued);
    } elseif ($type === 'special') {
        $prefix = ($app['award_type'] === 'golden_pig') ? 'flying-pigs-golden-pig-' : 'flying-pigs-sky-dancers-';
        $title = ($app['award_type'] === 'golden_pig') ? 'Golden Pig - ' : 'Sky Dancers - ';
        $bodyHtml = fpwas_special_cert_body($app, $name, $issued);
    } else {
        $prefix = 'flying-pigs-was-';
        $title = 'Worked All States Award - ';
        $bodyHtml = fpwas_cert_body($app, $name, $issued);
    }
    $file = $prefix . preg_replace('/[^A-Z0-9-]/', '', $app['cert_number']) . '.html';
    header('Content-Type: text/html; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $file . '"');
    echo "<!DOCTYPE html>\n<html lang=\"en\">\n<head>\n<meta charset=\"utf-8\">\n"
        . "<title>" . fpwas_esc($title) . fpwas_esc($app['cert_number']) . "</title>\n"
        . "<style>" . $certCss . "</style>\n</head>\n<body>\n"
        . $bodyHtml
        . "\n</body>\n</html>";
    exit;
}
?>
<?php
$certTitle = 'Worked All States Award';
if ($type === 'dx') {
    $certTitle = 'DX Award';
} elseif ($type === 'special') {
    $certTitle = ($app['award_type'] === 'golden_pig') ? 'Golden Pig' : 'Sky Dancers';
}
$typeParam = '';
if ($type === 'dx') {
    $typeParam = '&amp;type=dx';
} elseif ($type === 'special') {
    $typeParam = '&amp;type=special';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?php echo $certTitle; ?> - <?php echo fpwas_esc($app['cert_number']); ?></title>
<link rel="stylesheet" href="assets/was.css">
<style><?php echo $certCss; ?></style>
</head>
<body>
<div class="no-print" style="max-width:760px;margin:0 auto 12px;text-align:center;">
  <button class="btn" onclick="window.print()">Print certificate</button>
  <a class="btn" href="certificate.php?id=<?php echo (int)$app['id']; ?><?php echo $typeParam; ?>&amp;download=1">Download a copy</a>
  <a class="btn" href="index.php">Back to the logbook</a>
</div>
<?php
if ($type === 'dx') {
    echo fpwas_dx_cert_body($app, $name, $issued);
} elseif ($type === 'special') {
    echo fpwas_special_cert_body($app, $name, $issued);
} else {
    echo fpwas_cert_body($app, $name, $issued);
}
?>
<script src="assets/was.js"></script>
</body>
</html>
