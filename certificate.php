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
// ?id=N&type=yearly   a yearly WAS certificate (v4.7.0):
//                  WAS-2026-001, WAS-2026-002, ... - work
//                  all 50 states with QSOs dated within one
//                  calendar year. Same holder/admin rule.
//                  A yearly DX certificate (DX-2026-001, ...)
//                  uses ?type=dx; the row's year makes it
//                  yearly. A yearly special certificate
//                  (WAS-GP-2026-001 / DX-SD-2026-001) uses
//                  ?type=special; the row's year makes it
//                  yearly ("Golden Pig 2026" / "Sky Dancers
//                  2026").
// ?id=N&type=conus    a Worked All CONUS certificate
//                  (v4.7.0): the 48 contiguous states,
//                  auto-issued at 48/48 - WAS-CONUS-001,
//                  WAS-CONUS-002, ... (standard, cutoff) or
//                  WAS-CONUS-2026-001, ... (yearly, no
//                  cutoff - the row's year makes it yearly).
//                  Same holder/admin rule. The motif is a
//                  winged pig dressed as Uncle Sam.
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
} elseif (isset($_GET['type']) && $_GET['type'] === 'yearly') {
    $type = 'yearly';
} elseif (isset($_GET['type']) && $_GET['type'] === 'conus') {
    $type = 'conus';
}
$download = !empty($_GET['download']);

if ($type === 'dx') {
    $stmt = $pdo->prepare("SELECT * FROM dx_applications WHERE id = :id");
} elseif ($type === 'special') {
    $stmt = $pdo->prepare("SELECT * FROM special_awards WHERE id = :id");
} elseif ($type === 'conus') {
    $stmt = $pdo->prepare("SELECT * FROM conus_awards WHERE id = :id");
} else {
    $stmt = $pdo->prepare("SELECT * FROM applications WHERE id = :id");
}
$stmt->execute(array(':id' => $id));
$app = $stmt->fetch();

$allowed = false;
// v4.7.0: a yearly WAS certificate (?type=yearly) must be
// a yearly application (year > 0), and a standard WAS
// certificate (?type=was) must be a standard application
// (year = 0). A yearly DX or special certificate uses the
// same ?type=dx / ?type=special as the standard one - the
// row's year makes it yearly, and the body below shows
// the year in the title.
$appYear = ($app && isset($app['year'])) ? (int)$app['year'] : 0;
if ($type === 'yearly' && $appYear === 0) {
    $app = false; // not a yearly certificate
}
if ($type === 'was' && $appYear > 0) {
    $app = false; // a yearly certificate needs ?type=yearly
}
// v4.7.0: a CONUS award has no application and no status
// - it is auto-issued at 48/48 - so like a special award
// it skips the approved-status check below.
if ($app && ($type === 'special' || $type === 'conus' || $app['status'] === 'approved')) {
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
// v4.7.0: a CONUS award has awarded_at, not approved_at.
$issuedTs = ($type === 'conus') ? (int)$app['awarded_at'] : (int)$app['approved_at'];
$issued = $issuedTs ? date('F j, Y', $issuedTs) : '';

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
    $h .= '<p class="cert-call">' . fpwas_esc($app['applicant_call']) . ((int)$app['applicant_fpn'] !== 0 ? ' &mdash; FP# ' . fpwas_esc(fpwas_fmt_fp($app['applicant_fpn'])) : ' &mdash; Javelina') . '</p>';
    $h .= '<p class="cert-text">has worked all fifty United States on QRP power<br>'
        . 'as a member of the Flying Pigs International QRP Club.</p>';
    $h .= '<p class="cert-no">Certificate No. ' . fpwas_esc($app['cert_number']) . '</p>';
    $h .= '<p class="cert-date">Issued ' . fpwas_esc($issued) . '</p>';
    $h .= '<div class="cert-sig"><span>Approved by ' . fpwas_esc($app['approved_by']) . '</span><span>73 and oink!</span></div>';
    $h .= '</div></div>';
    return $h;
}

// Yearly Worked All States certificate body (v4.7.0).
// $app is an applications row with year > 0 (e.g. 2026):
// the member worked all fifty states with QSOs dated
// within that calendar year. Same gold/cream design as
// the standard certificate, with the year in the title
// and in the text. Certificate number WAS-2026-001,
// WAS-2026-002, ... (one series per year).
function fpwas_year_cert_body($app, $name, $issued) {
    $year = (int)$app['year'];
    $h = '';
    $h .= '<div class="cert">';
    $h .= '<div class="cert-inner">';
    $h .= '<div class="cert-pig" aria-hidden="true">&#128022;</div>';
    $h .= '<p class="cert-club">Flying Pigs International QRP Club</p>';
    $h .= '<p class="cert-station">Club station W8PIG</p>';
    $h .= '<h1 class="cert-title">Worked All States Award ' . $year . '</h1>';
    $h .= '<p class="cert-text">This is to certify that</p>';
    $h .= '<p class="cert-name">' . fpwas_esc($name) . '</p>';
    $h .= '<p class="cert-call">' . fpwas_esc($app['applicant_call']) . ((int)$app['applicant_fpn'] !== 0 ? ' &mdash; FP# ' . fpwas_esc(fpwas_fmt_fp($app['applicant_fpn'])) : ' &mdash; Javelina') . '</p>';
    $h .= '<p class="cert-text">has worked all fifty United States on QRP power<br>'
        . 'in ' . $year . ' as a member of the Flying Pigs<br>'
        . 'International QRP Club.</p>';
    $h .= '<p class="cert-no">Certificate No. ' . fpwas_esc($app['cert_number']) . '</p>';
    $h .= '<p class="cert-date">Issued ' . fpwas_esc($issued) . '</p>';
    $h .= '<div class="cert-sig"><span>Approved by ' . fpwas_esc($app['approved_by']) . '</span><span>73 and oink!</span></div>';
    $h .= '</div></div>';
    return $h;
}

// Worked All CONUS certificate body (v4.7.0).
// $app is a conus_awards row: the member worked all 48
// contiguous states (Alaska and Hawaii excluded). Same
// gold/cream design as the standard certificate, but the
// motif is the Uncle Sam pig (fpwas_uncle_sam_pig_svg())
// instead of the plain pig emoji. Title "Worked All
// CONUS", or "Worked All CONUS 2026" when the row's year
// is > 0. Certificate number WAS-CONUS-001, ... or
// WAS-CONUS-2026-001, ... . No "Approved by" line - the
// award is auto-issued at 48/48, so the signature reads
// "Awarded automatically".
function fpwas_conus_cert_body($app, $name, $issued) {
    $year = (int)$app['year'];
    $h = '';
    $h .= '<div class="cert">';
    $h .= '<div class="cert-inner">';
    $h .= '<div class="cert-pigs-wrap" aria-hidden="true">' . fpwas_uncle_sam_pig_svg() . '</div>';
    $h .= '<p class="cert-club">Flying Pigs International QRP Club</p>';
    $h .= '<p class="cert-station">Club station W8PIG</p>';
    $h .= '<h1 class="cert-title">Worked All CONUS' . ($year > 0 ? ' ' . $year : '') . '</h1>';
    $h .= '<p class="cert-text">This is to certify that</p>';
    $h .= '<p class="cert-name">' . fpwas_esc($name) . '</p>';
    $h .= '<p class="cert-call">' . fpwas_esc($app['applicant_call']) . ((int)$app['applicant_fpn'] !== 0 ? ' &mdash; FP# ' . fpwas_esc(fpwas_fmt_fp($app['applicant_fpn'])) : ' &mdash; Javelina') . '</p>';
    $h .= '<p class="cert-text">has worked all forty-eight contiguous United States on QRP power<br>'
        . ($year > 0 ? 'in ' . $year . ' ' : '')
        . 'as a member of the Flying Pigs<br>'
        . 'International QRP Club.</p>';
    $h .= '<p class="cert-no">Certificate No. ' . fpwas_esc($app['cert_number']) . '</p>';
    $h .= '<p class="cert-date">Issued ' . fpwas_esc($issued) . '</p>';
    $h .= '<div class="cert-sig"><span>Awarded automatically</span><span>73 and oink!</span></div>';
    $h .= '</div></div>';
    return $h;
}

// DX Award certificate body. $app is a dx_applications row:
// level_name (e.g. "Piglet") and level (e.g. 10 countries).
// v4.7.0: when $app['year'] > 0 it is a yearly DX
// certificate (DX-2026-001, ...): the year goes in the
// title and in the text.
function fpwas_dx_cert_body($app, $name, $issued) {
    $year = isset($app['year']) ? (int)$app['year'] : 0;
    $h = '';
    $h .= '<div class="cert">';
    $h .= '<div class="cert-inner">';
    $h .= '<div class="cert-pig" aria-hidden="true">&#128022;</div>';
    $h .= '<p class="cert-club">Flying Pigs International QRP Club</p>';
    $h .= '<p class="cert-station">Club station W8PIG</p>';
    $h .= '<h1 class="cert-title">DX Award' . ($year > 0 ? ' ' . $year : '') . '</h1>';
    $h .= '<p class="cert-level">' . fpwas_esc($app['level_name']) . ' &mdash; ' . (int)$app['level'] . ' countries</p>';
    $h .= '<p class="cert-text">This is to certify that</p>';
    $h .= '<p class="cert-name">' . fpwas_esc($name) . '</p>';
    $h .= '<p class="cert-call">' . fpwas_esc($app['applicant_call']) . ((int)$app['applicant_fpn'] !== 0 ? ' &mdash; FP# ' . fpwas_esc(fpwas_fmt_fp($app['applicant_fpn'])) : ' &mdash; Javelina') . '</p>';
    $h .= '<p class="cert-text">has worked ' . (int)$app['level'] . ' countries outside the United States<br>'
        . 'and Canada on QRP power' . ($year > 0 ? ' in ' . $year : '') . ' as a member of the Flying Pigs<br>'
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
    // v4.7.0: a yearly special award (year > 0) puts the
    // year in the title - "Golden Pig 2026" / "Sky Dancers
    // 2026" - and in the text. Same dancing-pigs SVG.
    $year = isset($app['year']) ? (int)$app['year'] : 0;
    $title = $isGp ? 'Golden Pig' : 'Sky Dancers';
    if ($year > 0) { $title .= ' ' . $year; }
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
            . ($year > 0 ? 'in ' . $year . ' ' : '')
            . 'with Flying Pig members only &mdash; every one of the<br>'
            . 'fifty contacts a fellow Flying Pig.</p>';
    } else {
        $h .= '<p class="cert-text">has worked ' . (int)$app['level'] . ' countries outside the United States<br>'
            . 'and Canada on QRP power' . ($year > 0 ? ' in ' . $year : '') . ' with Flying Pig members only<br>'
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
.cert-uspig { width: 192px; height: 192px; max-width: 100%; }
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

// Download filename base (no extension), shared by the
// standalone-HTML download (?download=1) and the one-click
// PDF/PNG buttons (v4.6.2): e.g. flying-pigs-was-WAS-001,
// flying-pigs-dx-DX-001, flying-pigs-golden-pig-WAS-GP-001.
// v4.7.0: yearly certificates add the year, e.g.
// flying-pigs-was-2026-WAS-2026-001.
if ($type === 'dx') {
    $dlPrefix = 'flying-pigs-dx-' . ($appYear > 0 ? $appYear . '-' : '');
    $dlTitle = 'DX Award' . ($appYear > 0 ? ' ' . $appYear : '') . ' - ';
} elseif ($type === 'special') {
    $dlPrefix = ($app['award_type'] === 'golden_pig') ? 'flying-pigs-golden-pig-' : 'flying-pigs-sky-dancers-';
    if ($appYear > 0) { $dlPrefix .= $appYear . '-'; }
    $dlTitle = ($app['award_type'] === 'golden_pig') ? 'Golden Pig' : 'Sky Dancers';
    if ($appYear > 0) { $dlTitle .= ' ' . $appYear; }
    $dlTitle .= ' - ';
} elseif ($type === 'yearly') {
    $dlPrefix = 'flying-pigs-was-' . $appYear . '-';
    $dlTitle = 'Worked All States Award ' . $appYear . ' - ';
} elseif ($type === 'conus') {
    $dlPrefix = 'flying-pigs-conus-' . ($appYear > 0 ? $appYear . '-' : '');
    $dlTitle = 'Worked All CONUS' . ($appYear > 0 ? ' ' . $appYear : '') . ' - ';
} else {
    $dlPrefix = 'flying-pigs-was-';
    $dlTitle = 'Worked All States Award - ';
}
$dlBase = $dlPrefix . preg_replace('/[^A-Z0-9-]/', '', $app['cert_number']);

if ($download) {
    if ($type === 'dx') {
        $bodyHtml = fpwas_dx_cert_body($app, $name, $issued);
    } elseif ($type === 'special') {
        $bodyHtml = fpwas_special_cert_body($app, $name, $issued);
    } elseif ($type === 'yearly') {
        $bodyHtml = fpwas_year_cert_body($app, $name, $issued);
    } elseif ($type === 'conus') {
        $bodyHtml = fpwas_conus_cert_body($app, $name, $issued);
    } else {
        $bodyHtml = fpwas_cert_body($app, $name, $issued);
    }
    $file = $dlBase . '.html';
    header('Content-Type: text/html; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $file . '"');
    echo "<!DOCTYPE html>\n<html lang=\"en\">\n<head>\n<meta charset=\"utf-8\">\n"
        . "<title>" . fpwas_esc($dlTitle) . fpwas_esc($app['cert_number']) . "</title>\n"
        . "<style>" . $certCss . "</style>\n</head>\n<body>\n"
        . $bodyHtml
        . "\n</body>\n</html>";
    exit;
}
?>
<?php
$certTitle = 'Worked All States Award';
if ($type === 'dx') {
    $certTitle = 'DX Award' . ($appYear > 0 ? ' ' . $appYear : '');
} elseif ($type === 'special') {
    $certTitle = ($app['award_type'] === 'golden_pig') ? 'Golden Pig' : 'Sky Dancers';
    if ($appYear > 0) { $certTitle .= ' ' . $appYear; }
} elseif ($type === 'yearly') {
    $certTitle = 'Worked All States Award ' . $appYear;
} elseif ($type === 'conus') {
    $certTitle = 'Worked All CONUS' . ($appYear > 0 ? ' ' . $appYear : '');
}
$typeParam = '';
if ($type === 'dx') {
    $typeParam = '&amp;type=dx';
} elseif ($type === 'special') {
    $typeParam = '&amp;type=special';
} elseif ($type === 'yearly') {
    $typeParam = '&amp;type=yearly';
} elseif ($type === 'conus') {
    $typeParam = '&amp;type=conus';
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
  <button class="btn" id="cert-dl-pdf" type="button">Download PDF</button>
  <button class="btn" id="cert-dl-png" type="button">Download PNG</button>
  <a class="btn" href="certificate.php?id=<?php echo (int)$app['id']; ?><?php echo $typeParam; ?>&amp;download=1">Download a copy</a>
  <a class="btn" href="index.php">Back to the logbook</a>
</div>
<p id="cert-dl-status" class="no-print" style="display:none;max-width:760px;margin:0 auto 12px;text-align:center;" role="status"></p>
<?php
if ($type === 'dx') {
    echo fpwas_dx_cert_body($app, $name, $issued);
} elseif ($type === 'special') {
    echo fpwas_special_cert_body($app, $name, $issued);
} elseif ($type === 'yearly') {
    echo fpwas_year_cert_body($app, $name, $issued);
} elseif ($type === 'conus') {
    echo fpwas_conus_cert_body($app, $name, $issued);
} else {
    echo fpwas_cert_body($app, $name, $issued);
}
?>
<script src="assets/was.js"></script>
<script>
/* One-click PDF / PNG download (v4.6.2). The certificate is
   rendered in the browser with html2canvas and, for PDF, put
   into a landscape Letter jsPDF document. Both libraries are
   loaded lazily from the jsDelivr CDN (with Subresource
   Integrity) only when a download button is clicked, so the
   page itself has no CDN dependency. If the CDN cannot be
   reached, or the capture fails, the buttons report it and
   Print still works (Print -> Save as PDF). */
(function () {
  var DL_BASE = <?php echo json_encode($dlBase); ?>;
  var H2C_URL = 'https://cdn.jsdelivr.net/npm/html2canvas@1.4.1/dist/html2canvas.min.js';
  var H2C_SRI = 'sha384-ZZ1pncU3bQe8y31yfZdMFdSpttDoPmOZg2wguVK9almUodir1PghgT0eY7Mrty8H';
  var JSPDF_URL = 'https://cdn.jsdelivr.net/npm/jspdf@2.5.2/dist/jspdf.umd.min.js';
  var JSPDF_SRI = 'sha384-en/ztfPSRkGfME4KIm05joYXynqzUgbsG5nMrj/xEFAHXkeZfO3yMK8QQ+mP7p1/';
  var pdfBtn = document.getElementById('cert-dl-pdf');
  var pngBtn = document.getElementById('cert-dl-png');
  var statusEl = document.getElementById('cert-dl-status');
  if (!pdfBtn || !pngBtn || !statusEl) { return; }

  function setStatus(msg) {
    statusEl.style.display = msg ? '' : 'none';
    statusEl.textContent = msg || '';
  }
  function setBusy(busy, label) {
    pdfBtn.disabled = busy;
    pngBtn.disabled = busy;
    if (busy) { setStatus(label); }
  }
  function loadScript(url, integrity) {
    return new Promise(function (resolve, reject) {
      var s = document.createElement('script');
      s.src = url;
      if (integrity) { s.integrity = integrity; s.crossOrigin = 'anonymous'; }
      s.onload = function () { resolve(); };
      s.onerror = function () { reject(new Error('Failed to load ' + url)); };
      document.head.appendChild(s);
    });
  }
  function ensureHtml2canvas() {
    if (window.html2canvas) { return Promise.resolve(); }
    return loadScript(H2C_URL, H2C_SRI);
  }
  function ensureJsPdf() {
    if (window.jspdf && window.jspdf.jsPDF) { return Promise.resolve(); }
    return loadScript(JSPDF_URL, JSPDF_SRI).then(function () {
      if (!window.jspdf || !window.jspdf.jsPDF) {
        throw new Error('jsPDF did not load');
      }
    });
  }
  function captureCert() {
    var el = document.querySelector('.cert');
    if (!el) { return Promise.reject(new Error('Certificate not found on this page')); }
    return window.html2canvas(el, { scale: 2, backgroundColor: '#fffdf6' });
  }
  function triggerDownload(url, filename) {
    var a = document.createElement('a');
    a.href = url;
    a.download = filename;
    document.body.appendChild(a);
    a.click();
    setTimeout(function () { document.body.removeChild(a); }, 100);
  }
  function downloadFailed(err) {
    setStatus('Could not prepare the download (' + (err && err.message ? err.message : 'unknown error')
      + '). The download tools need an internet connection — please use Print, then choose Save as PDF in the print dialog.');
    setBusy(false);
  }

  pngBtn.addEventListener('click', function () {
    setBusy(true, 'Preparing the PNG…');
    ensureHtml2canvas().then(captureCert).then(function (canvas) {
      return new Promise(function (resolve, reject) {
        canvas.toBlob(function (blob) {
          if (!blob) { reject(new Error('Could not create the PNG')); return; }
          resolve(blob);
        }, 'image/png');
      });
    }).then(function (blob) {
      var url = URL.createObjectURL(blob);
      triggerDownload(url, DL_BASE + '.png');
      setTimeout(function () { URL.revokeObjectURL(url); }, 5000);
      setStatus('');
      setBusy(false);
    }).catch(downloadFailed);
  });

  pdfBtn.addEventListener('click', function () {
    setBusy(true, 'Preparing the PDF…');
    ensureHtml2canvas().then(ensureJsPdf).then(captureCert).then(function (canvas) {
      var pdf = new window.jspdf.jsPDF({ orientation: 'landscape', unit: 'pt', format: 'letter' });
      var pageW = 792, pageH = 612, margin = 36; // Letter, points
      var availW = pageW - 2 * margin, availH = pageH - 2 * margin;
      var scale = Math.min(availW / canvas.width, availH / canvas.height);
      var w = canvas.width * scale, h = canvas.height * scale;
      // JPEG keeps the file small (a PNG embed of the same image
      // is ~40x larger); at quality 0.95 the flat colours and
      // text are visually identical to the PNG.
      var img = canvas.toDataURL('image/jpeg', 0.95);
      pdf.addImage(img, 'JPEG', (pageW - w) / 2, (pageH - h) / 2, w, h);
      pdf.save(DL_BASE + '.pdf');
      setStatus('');
      setBusy(false);
    }).catch(downloadFailed);
  });
})();
</script>
</body>
</html>
