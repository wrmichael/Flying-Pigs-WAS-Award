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
// ============================================================
require_once __DIR__ . '/auth.php';
fpwas_session_start(); // shared session (single sign-on with the chat)
fpwas_sso_adopt();     // adopt a login made on the chat

$pdo = fpwas_db();
$id = (int)(isset($_GET['id']) ? $_GET['id'] : 0);
$type = (isset($_GET['type']) && $_GET['type'] === 'dx') ? 'dx' : 'was';
$download = !empty($_GET['download']);

if ($type === 'dx') {
    $stmt = $pdo->prepare("SELECT * FROM dx_applications WHERE id = :id");
} else {
    $stmt = $pdo->prepare("SELECT * FROM applications WHERE id = :id");
}
$stmt->execute(array(':id' => $id));
$app = $stmt->fetch();

$allowed = false;
if ($app && $app['status'] === 'approved') {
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

$certCss = '
body { background: #f4efe4; font-family: Georgia, "Times New Roman", serif; margin: 0; padding: 24px; }
.cert { max-width: 760px; margin: 0 auto; border: 6px double #b57f16; border-radius: 6px; background: #fffdf6; padding: 10px; }
.cert-inner { border: 2px solid #b57f16; border-radius: 4px; text-align: center; padding: 36px 28px; }
.cert-pig { font-size: 64px; line-height: 1; }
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
    $prefix = ($type === 'dx') ? 'flying-pigs-dx-' : 'flying-pigs-was-';
    $file = $prefix . preg_replace('/[^A-Z0-9-]/', '', $app['cert_number']) . '.html';
    $title = ($type === 'dx') ? 'DX Award - ' : 'Worked All States Award - ';
    $bodyHtml = ($type === 'dx') ? fpwas_dx_cert_body($app, $name, $issued) : fpwas_cert_body($app, $name, $issued);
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
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?php echo ($type === 'dx') ? 'DX Award' : 'Worked All States Award'; ?> - <?php echo fpwas_esc($app['cert_number']); ?></title>
<link rel="stylesheet" href="assets/was.css">
<style><?php echo $certCss; ?></style>
</head>
<body>
<div class="no-print" style="max-width:760px;margin:0 auto 12px;text-align:center;">
  <button class="btn" onclick="window.print()">Print certificate</button>
  <a class="btn" href="certificate.php?id=<?php echo (int)$app['id']; ?><?php echo ($type === 'dx') ? '&amp;type=dx' : ''; ?>&amp;download=1">Download a copy</a>
  <a class="btn" href="index.php">Back to the logbook</a>
</div>
<?php echo ($type === 'dx') ? fpwas_dx_cert_body($app, $name, $issued) : fpwas_cert_body($app, $name, $issued); ?>
<script src="assets/was.js"></script>
</body>
</html>
