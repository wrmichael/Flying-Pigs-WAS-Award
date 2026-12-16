<?php
// ============================================================
// Flying Pigs WAS Award - admin page (v2)
// One admin page for BOTH awards: it approves WAS
// applications and DX applications. Admins log in with their
// callsign and password, exactly like members; the (callsign,
// FP number) pair must be an admin by either of two sources:
// the roster's super flag (the club's main database, or the
// local members table) OR the admin list in config.php.
// See fpwas_is_admin() in auth.php.
//
// v4.4: approving a standard application whose snapshot is
// all FP also issues the special award in the same
// transaction - the Golden Pig (WAS, all 50 states with FP
// members, WAS-GP-001, ...) or Sky Dancers (DX, the level's
// worth of countries with FP members, DX-SD-001, ...).
// ============================================================
require_once __DIR__ . '/auth.php';
fpwas_session_start(); // shared session (single sign-on with the chat)
fpwas_sso_adopt();     // adopt a login made on the chat

$pdo = fpwas_db();
$states = fpwas_us_states();
$errors = array();
$notice = '';
$congrats = fpwas_session_conversion_check($pdo);
if ($congrats !== '') { $notice = $congrats; }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    list($authErrs, $authNotice) = fpwas_auth_post($pdo, 'admin.php');
    $errors = array_merge($errors, $authErrs);
    if ($authNotice !== '') {
        $notice = $authNotice;
    }

    $action = isset($_POST['action']) ? $_POST['action'] : '';

    if (fpwas_is_admin($pdo) && $action === 'approve') {
        $id = (int)(isset($_POST['id']) ? $_POST['id'] : 0);
        $admin = fpwas_me()['call'];
        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare("SELECT * FROM applications WHERE id = :id");
            $stmt->execute(array(':id' => $id));
            $app = $stmt->fetch();
            if (!$app) {
                throw new RuntimeException('Application not found.');
            }
            if ($app['status'] !== 'pending') {
                throw new RuntimeException('That application is no longer pending (status: ' . $app['status'] . ').');
            }
            if ((int)$app['applicant_fpn'] === 0) {
                throw new RuntimeException('That applicant is not a Flying Pig member (no FP number) - awards unlock when they join. Do not approve until the account has converted.');
            }
            $cert = ((int)$app['year'] > 0)
                ? fpwas_year_next_cert_number($pdo, (int)$app['year'])
                : fpwas_next_cert_number($pdo);
            $stmt = $pdo->prepare(
                "UPDATE applications SET status = 'approved', cert_number = :cert,
                 approved_by = :by, approved_at = :t WHERE id = :id"
            );
            $stmt->execute(array(':cert' => $cert, ':by' => $admin, ':t' => time(), ':id' => $id));
            // Special award (v4.4): all 50 counting QSOs with
            // an FP number earns the Golden Pig as well, in
            // the same transaction - the two certificates are
            // issued together or not at all. For a yearly
            // application (v4.7.0) the yearly Golden Pig
            // (WAS-GP-2026-001, ...) is issued instead.
            $gpCert = '';
            $snap = json_decode($app['snapshot'], true);
            if (!is_array($snap)) { $snap = array(); }
            if (fpwas_snapshot_all_fp($pdo, $snap, 'was')) {
                $gpCert = fpwas_issue_special_award($pdo, 'golden_pig', 'was', (int)$app['id'], $app, 0, '', $admin, time(), (int)$app['year']);
            }
            $pdo->commit();
            $notice = 'Approved ' . $app['applicant_call'] . ' - certificate ' . $cert . ' issued.';
            if ($gpCert !== '') {
                $notice .= ' Golden Pig ' . $gpCert . ' also issued (all 50 states with FP members).';
            }
        } catch (Exception $e) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            $errors[] = $e->getMessage();
        }
        header('Location: admin.php?notice=' . urlencode($notice !== '' ? $notice : implode(' ', $errors)));
        exit;
    } elseif (fpwas_is_admin($pdo) && $action === 'reject') {
        $id = (int)(isset($_POST['id']) ? $_POST['id'] : 0);
        $reason = trim(isset($_POST['reason']) ? $_POST['reason'] : '');
        $admin = fpwas_me()['call'];
        if ($reason === '') {
            $errors[] = 'Give a reason - the applicant will see it.';
        } else {
            $stmt = $pdo->prepare("SELECT * FROM applications WHERE id = :id");
            $stmt->execute(array(':id' => $id));
            $app = $stmt->fetch();
            if (!$app) {
                $errors[] = 'Application not found.';
            } elseif ($app['status'] !== 'pending') {
                $errors[] = 'That application is no longer pending (status: ' . $app['status'] . ').';
            } else {
                $stmt = $pdo->prepare(
                    "UPDATE applications SET status = 'rejected', reject_reason = :r,
                     rejected_by = :by, rejected_at = :t WHERE id = :id"
                );
                $stmt->execute(array(':r' => $reason, ':by' => $admin, ':t' => time(), ':id' => $id));
                $notice = 'Application from ' . $app['applicant_call'] . ' rejected.';
            }
        }
        header('Location: admin.php?notice=' . urlencode($notice !== '' ? $notice : implode(' ', $errors)));
        exit;
    } elseif (fpwas_is_admin($pdo) && $action === 'dx_approve') {
        $id = (int)(isset($_POST['id']) ? $_POST['id'] : 0);
        $admin = fpwas_me()['call'];
        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare("SELECT * FROM dx_applications WHERE id = :id");
            $stmt->execute(array(':id' => $id));
            $app = $stmt->fetch();
            if (!$app) {
                throw new RuntimeException('DX application not found.');
            }
            if ($app['status'] !== 'pending') {
                throw new RuntimeException('That DX application is no longer pending (status: ' . $app['status'] . ').');
            }
            if ((int)$app['applicant_fpn'] === 0) {
                throw new RuntimeException('That applicant is not a Flying Pig member (no FP number) - awards unlock when they join. Do not approve until the account has converted.');
            }
            $cert = ((int)$app['year'] > 0)
                ? fpwas_dx_year_next_cert_number($pdo, (int)$app['year'])
                : fpwas_dx_next_cert_number($pdo);
            $stmt = $pdo->prepare(
                "UPDATE dx_applications SET status = 'approved', cert_number = :cert,
                 approved_by = :by, approved_at = :t WHERE id = :id"
            );
            $stmt->execute(array(':cert' => $cert, ':by' => $admin, ':t' => time(), ':id' => $id));
            // Special award (v4.4): the level's worth of
            // countries worked with FP members earns Sky
            // Dancers as well, in the same transaction. For
            // a yearly application (v4.7.0) the yearly Sky
            // Dancers (DX-SD-2026-001, ...) is issued instead.
            $sdCert = '';
            $snap = json_decode($app['snapshot'], true);
            if (!is_array($snap)) { $snap = array(); }
            if (fpwas_snapshot_fp_count($pdo, $snap, 'dx') >= (int)$app['level']) {
                $sdCert = fpwas_issue_special_award($pdo, 'sky_dancers', 'dx', (int)$app['id'], $app, (int)$app['level'], $app['level_name'], $admin, time(), (int)$app['year']);
            }
            $pdo->commit();
            $notice = 'Approved DX ' . $app['level_name'] . ' for ' . $app['applicant_call'] . ' - certificate ' . $cert . ' issued.';
            if ($sdCert !== '') {
                $notice .= ' Sky Dancers ' . $sdCert . ' also issued (' . (int)$app['level'] . ' countries with FP members).';
            }
        } catch (Exception $e) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            $errors[] = $e->getMessage();
        }
        header('Location: admin.php?notice=' . urlencode($notice !== '' ? $notice : implode(' ', $errors)));
        exit;
    } elseif (fpwas_is_admin($pdo) && $action === 'dx_reject') {
        $id = (int)(isset($_POST['id']) ? $_POST['id'] : 0);
        $reason = trim(isset($_POST['reason']) ? $_POST['reason'] : '');
        $admin = fpwas_me()['call'];
        if ($reason === '') {
            $errors[] = 'Give a reason - the applicant will see it.';
        } else {
            $stmt = $pdo->prepare("SELECT * FROM dx_applications WHERE id = :id");
            $stmt->execute(array(':id' => $id));
            $app = $stmt->fetch();
            if (!$app) {
                $errors[] = 'DX application not found.';
            } elseif ($app['status'] !== 'pending') {
                $errors[] = 'That DX application is no longer pending (status: ' . $app['status'] . ').';
            } else {
                $stmt = $pdo->prepare(
                    "UPDATE dx_applications SET status = 'rejected', reject_reason = :r,
                     rejected_by = :by, rejected_at = :t WHERE id = :id"
                );
                $stmt->execute(array(':r' => $reason, ':by' => $admin, ':t' => time(), ':id' => $id));
                $notice = 'DX application from ' . $app['applicant_call'] . ' rejected.';
            }
        }
        header('Location: admin.php?notice=' . urlencode($notice !== '' ? $notice : implode(' ', $errors)));
        exit;
    }
}

if (!empty($_GET['notice'])) {
    $notice = $_GET['notice'];
}

$isAdmin = fpwas_is_admin($pdo);
$loggedIn = fpwas_logged_in();
$pending = array();
$approved = array();
$rejected = array();
$dxPending = array();
$dxApproved = array();
$dxRejected = array();
$gpApproved = array();
$sdApproved = array();
$yearGpApproved = array();
$yearSdApproved = array();
$conusApproved = array();
$yearConusApproved = array();
if ($isAdmin) {
    $pending = $pdo->query("SELECT * FROM applications WHERE status = 'pending' ORDER BY applied_at ASC")->fetchAll();
    $approved = $pdo->query("SELECT * FROM applications WHERE status = 'approved' ORDER BY cert_number ASC")->fetchAll();
    $rejected = $pdo->query("SELECT * FROM applications WHERE status = 'rejected' ORDER BY rejected_at DESC LIMIT 20")->fetchAll();
    $dxPending = $pdo->query("SELECT * FROM dx_applications WHERE status = 'pending' ORDER BY applied_at ASC")->fetchAll();
    $dxApproved = $pdo->query("SELECT * FROM dx_applications WHERE status = 'approved' ORDER BY cert_number ASC")->fetchAll();
    $dxRejected = $pdo->query("SELECT * FROM dx_applications WHERE status = 'rejected' ORDER BY rejected_at DESC LIMIT 20")->fetchAll();
    $gpApproved = fpwas_special_awards($pdo, 'golden_pig');
    $sdApproved = fpwas_special_awards($pdo, 'sky_dancers');
    // Yearly special awards (v4.7.0): every year, newest first.
    $yearGpApproved = $pdo->query("SELECT * FROM special_awards WHERE award_type = 'golden_pig' AND year > 0 ORDER BY year DESC, cert_number ASC")->fetchAll();
    $yearSdApproved = $pdo->query("SELECT * FROM special_awards WHERE award_type = 'sky_dancers' AND year > 0 ORDER BY year DESC, cert_number ASC")->fetchAll();
    // CONUS awards (v4.7.0): auto-issued at 48/48, so the
    // admin page only lists them - no approval step.
    $conusApproved = $pdo->query("SELECT * FROM conus_awards WHERE year = 0 ORDER BY cert_number ASC")->fetchAll();
    $yearConusApproved = $pdo->query("SELECT * FROM conus_awards WHERE year > 0 ORDER BY year DESC, cert_number ASC")->fetchAll();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>WAS Award Admin - Flying Pigs</title>
<link rel="stylesheet" href="assets/was.css">
</head>
<body>
<div class="banner">
  <img class="banner-logo" src="assets/flying-pig-farm.svg" alt="Winged flying pig at a radio, CQ OINK mug and logbook" width="200" height="120">
  <div>
    <h1>Flying Pigs International QRP Club</h1>
    <p class="tagline">Club station W8PIG &mdash; Worked All States Award &mdash; Admin</p>
    <p class="credit">Graphics: Tess &mdash; K3TEA, FP#-5173</p>
  </div>
</div>

<?php if (!empty($errors)): ?>
  <div class="error box"><?php foreach ($errors as $e): ?><p><?php echo fpwas_esc($e); ?></p><?php endforeach; ?></div>
<?php endif; ?>
<?php if ($notice !== ''): ?>
  <div class="notice box"><p><?php echo fpwas_esc($notice); ?></p></div>
<?php endif; ?>

<?php if (!$isAdmin): ?>
<section class="panel">
  <h2>Admin login</h2>
  <?php if ($loggedIn): ?>
    <?php $meFpn = (int)fpwas_me()['fpn']; ?>
    <p>You are logged in as <?php echo fpwas_esc(fpwas_me()['call']); ?> (<?php echo $meFpn !== 0 ? 'FP# ' . fpwas_esc(fpwas_fmt_fp($meFpn)) : 'Javelina'; ?>), but that callsign is not an admin: admins are members flagged super in the club roster, plus the admin list in config.php. Ask a club leader to add you, or log in as an admin below.</p>
  <?php else: ?>
    <p>Admins are the members flagged super in the club roster, plus the admin list in config.php (which includes Wayne, the award's creator). Log in with your callsign and the password that was emailed to you for this award system.</p>
  <?php endif; ?>
  <form method="post" action="admin.php" class="login-form">
    <input type="hidden" name="action" value="login">
    <label>Callsign <input name="callsign" type="text" autocomplete="off" autocapitalize="characters" required></label>
    <label>Password <input name="password" type="password" autocomplete="current-password" required></label>
    <button type="submit" class="btn">Log in as admin</button>
  </form>
  <p><a href="index.php">&larr; Back to the member logbook</a></p>
</section>
<?php else: ?>
<section class="panel">
  <h2>Admin: <?php echo fpwas_esc(fpwas_me()['call']); ?> (<?php echo (int)fpwas_me()['fpn'] !== 0 ? 'FP# ' . fpwas_esc(fpwas_fmt_fp(fpwas_me()['fpn'])) : 'Javelina'; ?>)</h2>
  <p><a href="index.php">&larr; Member logbook</a> &nbsp;|&nbsp;
  <form method="post" action="admin.php" class="inline-form"><input type="hidden" name="action" value="logout"><button type="submit" class="btn btn-small">Log out</button></form></p>

  <h3>Pending applications (<?php echo count($pending); ?>)</h3>
  <?php if (empty($pending)): ?>
    <p>No applications waiting.</p>
  <?php else: ?>
    <?php foreach ($pending as $app): ?>
    <?php $snap = json_decode($app['snapshot'], true); if (!is_array($snap)) { $snap = array(); } ?>
    <?php $appFpCount = fpwas_snapshot_fp_count($pdo, $snap, 'was'); ?>
    <?php $appAllFp = fpwas_snapshot_all_fp($pdo, $snap, 'was'); ?>
    <div class="app">
      <h4><?php echo fpwas_esc($app['applicant_call']); ?> &mdash; <?php echo fpwas_esc($app['applicant_name']); ?><?php echo (int)$app['applicant_fpn'] !== 0 ? ', FP# ' . fpwas_esc(fpwas_fmt_fp($app['applicant_fpn'])) : ' (Javelina)'; ?><?php echo (int)$app['year'] > 0 ? ' &mdash; WAS-' . (int)$app['year'] : ''; ?> &mdash; applied <?php echo date('Y-m-d H:i', (int)$app['applied_at']); ?> UTC</h4>
      <?php if ($appAllFp): ?>
        <p><strong>&#9733; Qualifies for the Golden Pig<?php echo (int)$app['year'] > 0 ? ' ' . (int)$app['year'] : ''; ?></strong> &mdash; all 50 counting QSOs are with FP members. Approving issues the Golden Pig<?php echo (int)$app['year'] > 0 ? ' ' . (int)$app['year'] : ''; ?> certificate with the WAS<?php echo (int)$app['year'] > 0 ? '-' . (int)$app['year'] : ''; ?> certificate.</p>
      <?php else: ?>
        <p class="fine">Does not qualify for the Golden Pig<?php echo (int)$app['year'] > 0 ? ' ' . (int)$app['year'] : ''; ?>: <?php echo (int)$appFpCount; ?> of the 50 counting QSOs are with FP members.</p>
      <?php endif; ?>
      <table class="log">
        <tr><th>State</th><th>Call</th><th>Date</th><th>UTC</th><th>Mode</th><th>Conf</th><th>FP#</th></tr>
        <?php foreach ($states as $code => $name): ?>
        <?php $s = isset($snap[$code]) ? $snap[$code] : null; ?>
        <tr class="<?php echo $s ? 'counts' : 'nocount'; ?>">
          <td><?php echo $code; ?> &mdash; <?php echo fpwas_esc($name); ?></td>
          <td><?php echo $s ? fpwas_esc($s['call']) : '&mdash;'; ?></td>
          <td><?php echo $s ? fpwas_esc($s['date']) : ''; ?></td>
          <td><?php echo $s ? fpwas_esc($s['utc']) : ''; ?></td>
          <td><?php echo $s ? fpwas_esc($s['mode']) : ''; ?></td>
          <td><?php echo $s ? ((int)$s['conf'] ? 'Yes' : 'No') : ''; ?></td>
          <td><?php echo $s ? (isset($s['fp']) && trim((string)$s['fp']) !== '' ? fpwas_esc(fpwas_fmt_fp($s['fp'])) : '<span class="jav">Javelina</span>') : ''; ?></td>
        </tr>
        <?php endforeach; ?>
      </table>
      <p>States in snapshot: <?php echo count($snap); ?> / 50. Check the applicant's live log too if anything looks off &mdash; the snapshot is what was submitted.</p>
      <?php
        $jstmt = $pdo->prepare(
            "SELECT callsign, qso_date, utc, spc FROM qsos
             WHERE owner_call = :c AND owner_fpn = :f AND (fp IS NULL OR TRIM(fp) = '')
             ORDER BY qso_date ASC, utc ASC LIMIT 50"
        );
        $jstmt->execute(array(':c' => $app['applicant_call'], ':f' => (int)$app['applicant_fpn']));
        $javQsos = $jstmt->fetchAll();
      ?>
      <?php if (!empty($javQsos)): ?>
        <p><strong>Javelina QSOs logged</strong>:</p>
        <ul class="fine">
          <?php foreach ($javQsos as $jq): ?>
          <li><?php echo fpwas_esc($jq['callsign']); ?>, <?php echo fpwas_esc($jq['qso_date']); ?> <?php echo fpwas_esc($jq['utc']); ?>, <?php echo fpwas_esc($jq['spc']); ?></li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
      <form method="post" action="admin.php" class="inline-form" onsubmit="return confirm('Approve this application and issue the next certificate number?<?php echo $appAllFp ? ' The Golden Pig' . ((int)$app['year'] > 0 ? ' ' . (int)$app['year'] : '') . ' is issued with it (all 50 states with FP members).' : ''; ?>');">
        <input type="hidden" name="action" value="approve">
        <input type="hidden" name="id" value="<?php echo (int)$app['id']; ?>">
        <button type="submit" class="btn">Approve &amp; issue certificate<?php echo $appAllFp ? ' + Golden Pig' . ((int)$app['year'] > 0 ? ' ' . (int)$app['year'] : '') : ''; ?></button>
      </form>
      <form method="post" action="admin.php" class="inline-form">
        <input type="hidden" name="action" value="reject">
        <input type="hidden" name="id" value="<?php echo (int)$app['id']; ?>">
        <input name="reason" size="40" placeholder="Reason shown to the applicant" required>
        <button type="submit" class="btn btn-danger">Reject</button>
      </form>
    </div>
    <?php endforeach; ?>
  <?php endif; ?>

  <h3>Approved awards (<?php echo count($approved); ?>)</h3>
  <?php if (empty($approved)): ?>
    <p>No certificates issued yet.</p>
  <?php else: ?>
    <table class="holders">
      <tr><th>Certificate</th><th>Callsign</th><th>Name</th><th>FP#</th><th>Approved by</th><th>Date issued</th><th></th></tr>
      <?php foreach ($approved as $a): ?>
      <tr>
        <td><?php echo fpwas_esc($a['cert_number']); ?></td>
        <td><?php echo fpwas_esc($a['applicant_call']); ?></td>
        <td><?php echo fpwas_esc($a['applicant_name']); ?></td>
        <td><?php echo (int)$a['applicant_fpn'] !== 0 ? fpwas_esc(fpwas_fmt_fp($a['applicant_fpn'])) : '<span class="jav">Javelina</span>'; ?></td>
        <td><?php echo fpwas_esc($a['approved_by']); ?></td>
        <td><?php echo $a['approved_at'] ? date('Y-m-d', (int)$a['approved_at']) : ''; ?></td>
        <td><a href="certificate.php?id=<?php echo (int)$a['id']; ?><?php echo (int)$a['year'] > 0 ? '&amp;type=yearly' : ''; ?>">View certificate</a></td>
      </tr>
      <?php endforeach; ?>
    </table>
  <?php endif; ?>

  <h3>Golden Pig awards (<?php echo count($gpApproved); ?>)</h3>
  <p class="fine">Issued with the Worked All States certificate when all 50 counting QSOs are with FP members. Certificate numbers run WAS-GP-001, WAS-GP-002, &hellip;</p>
  <?php if (empty($gpApproved)): ?>
    <p>No Golden Pig certificates issued yet.</p>
  <?php else: ?>
    <table class="holders">
      <tr><th>Certificate</th><th>Callsign</th><th>Name</th><th>FP#</th><th>Approved by</th><th>Date issued</th><th></th></tr>
      <?php foreach ($gpApproved as $a): ?>
      <tr>
        <td><?php echo fpwas_esc($a['cert_number']); ?></td>
        <td><?php echo fpwas_esc($a['applicant_call']); ?></td>
        <td><?php echo fpwas_esc($a['applicant_name']); ?></td>
        <td><?php echo (int)$a['applicant_fpn'] !== 0 ? fpwas_esc(fpwas_fmt_fp($a['applicant_fpn'])) : '<span class="jav">Javelina</span>'; ?></td>
        <td><?php echo fpwas_esc($a['approved_by']); ?></td>
        <td><?php echo $a['approved_at'] ? date('Y-m-d', (int)$a['approved_at']) : ''; ?></td>
        <td><a href="certificate.php?type=special&amp;id=<?php echo (int)$a['id']; ?>">View certificate</a></td>
      </tr>
      <?php endforeach; ?>
    </table>
  <?php endif; ?>

  <h3>Yearly Golden Pig awards (<?php echo count($yearGpApproved); ?>)</h3>
  <p class="fine">Issued with a yearly Worked All States certificate when all 50 counting QSOs in that year are with FP members. Certificate numbers run WAS-GP-2026-001, WAS-GP-2026-002, &hellip; (one series per year).</p>
  <?php if (empty($yearGpApproved)): ?>
    <p>No yearly Golden Pig certificates issued yet.</p>
  <?php else: ?>
    <table class="holders">
      <tr><th>Certificate</th><th>Callsign</th><th>Name</th><th>FP#</th><th>Approved by</th><th>Date issued</th><th></th></tr>
      <?php foreach ($yearGpApproved as $a): ?>
      <tr>
        <td><?php echo fpwas_esc($a['cert_number']); ?></td>
        <td><?php echo fpwas_esc($a['applicant_call']); ?></td>
        <td><?php echo fpwas_esc($a['applicant_name']); ?></td>
        <td><?php echo (int)$a['applicant_fpn'] !== 0 ? fpwas_esc(fpwas_fmt_fp($a['applicant_fpn'])) : '<span class="jav">Javelina</span>'; ?></td>
        <td><?php echo fpwas_esc($a['approved_by']); ?></td>
        <td><?php echo $a['approved_at'] ? date('Y-m-d', (int)$a['approved_at']) : ''; ?></td>
        <td><a href="certificate.php?type=special&amp;id=<?php echo (int)$a['id']; ?>">View certificate</a></td>
      </tr>
      <?php endforeach; ?>
    </table>
  <?php endif; ?>

  <h3>Recently rejected</h3>
  <?php if (empty($rejected)): ?>
    <p>None.</p>
  <?php else: ?>
    <table class="holders">
      <tr><th>Callsign</th><th>Name</th><th>Rejected by</th><th>Date</th><th>Reason</th></tr>
      <?php foreach ($rejected as $r): ?>
      <tr>
        <td><?php echo fpwas_esc($r['applicant_call']); ?></td>
        <td><?php echo fpwas_esc($r['applicant_name']); ?></td>
        <td><?php echo fpwas_esc($r['rejected_by']); ?></td>
        <td><?php echo $r['rejected_at'] ? date('Y-m-d', (int)$r['rejected_at']) : ''; ?></td>
        <td><?php echo fpwas_esc($r['reject_reason']); ?></td>
      </tr>
      <?php endforeach; ?>
    </table>
  <?php endif; ?>

  <h2>DX Award</h2>
  <p class="fine">DX means a station outside the US and Canada. A country counts when the applicant has a logged DX QSO there, with or without an FP number. Levels (approved by the club leaders on 2026-12-04, config.php): Piglet (10), Hog (25), Boar (50), Flying Pig (100) countries. A level reached with FP members also earns Sky Dancers (DX-SD-001, DX-SD-002, &hellip;).</p>

  <h3>Pending DX applications (<?php echo count($dxPending); ?>)</h3>
  <?php if (empty($dxPending)): ?>
    <p>No DX applications waiting.</p>
  <?php else: ?>
    <?php foreach ($dxPending as $app): ?>
    <?php $snap = json_decode($app['snapshot'], true); if (!is_array($snap)) { $snap = array(); } ?>
    <?php $appDxFpCount = fpwas_snapshot_fp_count($pdo, $snap, 'dx'); ?>
    <?php $appSd = ($appDxFpCount >= (int)$app['level']); ?>
    <div class="app">
      <h4><?php echo fpwas_esc($app['applicant_call']); ?> &mdash; <?php echo fpwas_esc($app['applicant_name']); ?><?php echo (int)$app['applicant_fpn'] !== 0 ? ', FP# ' . fpwas_esc(fpwas_fmt_fp($app['applicant_fpn'])) : ' (Javelina)'; ?><?php echo (int)$app['year'] > 0 ? ' &mdash; DX-' . (int)$app['year'] : ''; ?> &mdash; <?php echo fpwas_esc($app['level_name']); ?> (<?php echo (int)$app['level']; ?> countries) &mdash; applied <?php echo date('Y-m-d H:i', (int)$app['applied_at']); ?> UTC</h4>
      <?php if ($appSd): ?>
        <p><strong>&#9733; Qualifies for Sky Dancers<?php echo (int)$app['year'] > 0 ? ' ' . (int)$app['year'] : ''; ?></strong> &mdash; <?php echo (int)$appDxFpCount; ?> of the <?php echo count($snap); ?> countries in the snapshot are with FP members, more than the <?php echo (int)$app['level']; ?> needed for <?php echo fpwas_esc($app['level_name']); ?>. Approving issues the Sky Dancers<?php echo (int)$app['year'] > 0 ? ' ' . (int)$app['year'] : ''; ?> certificate with the DX certificate.</p>
      <?php else: ?>
        <p class="fine">Does not qualify for Sky Dancers<?php echo (int)$app['year'] > 0 ? ' ' . (int)$app['year'] : ''; ?>: <?php echo (int)$appDxFpCount; ?> of the <?php echo count($snap); ?> countries in the snapshot are with FP members; <?php echo (int)$app['level']; ?> are needed for <?php echo fpwas_esc($app['level_name']); ?>.</p>
      <?php endif; ?>
      <table class="log">
        <tr><th>Country</th><th>Call</th><th>Date</th><th>UTC</th><th>Mode</th><th>Conf</th><th>FP#</th></tr>
        <?php foreach ($snap as $key => $s): ?>
        <tr class="counts">
          <td><?php echo fpwas_esc($s['country']); ?></td>
          <td><?php echo fpwas_esc($s['call']); ?></td>
          <td><?php echo fpwas_esc($s['date']); ?></td>
          <td><?php echo fpwas_esc($s['utc']); ?></td>
          <td><?php echo fpwas_esc($s['mode']); ?></td>
          <td><?php echo ((int)$s['conf'] ? 'Yes' : 'No'); ?></td>
          <td><?php echo isset($s['fp']) && trim((string)$s['fp']) !== '' ? fpwas_esc(fpwas_fmt_fp($s['fp'])) : '<span class="jav">Javelina</span>'; ?></td>
        </tr>
        <?php endforeach; ?>
      </table>
      <p>Countries in snapshot: <?php echo count($snap); ?> / <?php echo (int)$app['level']; ?>. Check the applicant's live DX log too if anything looks off &mdash; the snapshot is what was submitted.</p>
      <?php
        // v4.8.0: one shared log - the DX log is the qsos
        // rows with a country set.
        $jstmt = $pdo->prepare(
            "SELECT callsign, qso_date, utc, country FROM qsos
             WHERE owner_call = :c AND owner_fpn = :f AND TRIM(country) <> '' AND (fp IS NULL OR TRIM(fp) = '')
             ORDER BY qso_date ASC, utc ASC LIMIT 50"
        );
        $jstmt->execute(array(':c' => $app['applicant_call'], ':f' => (int)$app['applicant_fpn']));
        $javDx = $jstmt->fetchAll();
      ?>
      <?php if (!empty($javDx)): ?>
        <p><strong>Javelina DX QSOs logged</strong>:</p>
        <ul class="fine">
          <?php foreach ($javDx as $jq): ?>
          <li><?php echo fpwas_esc($jq['callsign']); ?>, <?php echo fpwas_esc($jq['qso_date']); ?> <?php echo fpwas_esc($jq['utc']); ?>, <?php echo fpwas_esc($jq['country']); ?></li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
      <form method="post" action="admin.php" class="inline-form" onsubmit="return confirm('Approve this DX application and issue the next DX certificate number?<?php echo $appSd ? ' Sky Dancers' . ((int)$app['year'] > 0 ? ' ' . (int)$app['year'] : '') . ' is issued with it.' : ''; ?>');">
        <input type="hidden" name="action" value="dx_approve">
        <input type="hidden" name="id" value="<?php echo (int)$app['id']; ?>">
        <button type="submit" class="btn">Approve &amp; issue DX certificate<?php echo $appSd ? ' + Sky Dancers' . ((int)$app['year'] > 0 ? ' ' . (int)$app['year'] : '') : ''; ?></button>
      </form>
      <form method="post" action="admin.php" class="inline-form">
        <input type="hidden" name="action" value="dx_reject">
        <input type="hidden" name="id" value="<?php echo (int)$app['id']; ?>">
        <input name="reason" size="40" placeholder="Reason shown to the applicant" required>
        <button type="submit" class="btn btn-danger">Reject</button>
      </form>
    </div>
    <?php endforeach; ?>
  <?php endif; ?>

  <h3>Approved DX awards (<?php echo count($dxApproved); ?>)</h3>
  <?php if (empty($dxApproved)): ?>
    <p>No DX certificates issued yet.</p>
  <?php else: ?>
    <table class="holders">
      <tr><th>Certificate</th><th>Level</th><th>Callsign</th><th>Name</th><th>FP#</th><th>Approved by</th><th>Date issued</th><th></th></tr>
      <?php foreach ($dxApproved as $a): ?>
      <tr>
        <td><?php echo fpwas_esc($a['cert_number']); ?></td>
        <td><?php echo fpwas_esc($a['level_name']); ?> (<?php echo (int)$a['level']; ?>)</td>
        <td><?php echo fpwas_esc($a['applicant_call']); ?></td>
        <td><?php echo fpwas_esc($a['applicant_name']); ?></td>
        <td><?php echo (int)$a['applicant_fpn'] !== 0 ? fpwas_esc(fpwas_fmt_fp($a['applicant_fpn'])) : '<span class="jav">Javelina</span>'; ?></td>
        <td><?php echo fpwas_esc($a['approved_by']); ?></td>
        <td><?php echo $a['approved_at'] ? date('Y-m-d', (int)$a['approved_at']) : ''; ?></td>
        <td><a href="certificate.php?id=<?php echo (int)$a['id']; ?>&amp;type=dx">View certificate</a></td>
      </tr>
      <?php endforeach; ?>
    </table>
  <?php endif; ?>

  <h3>Sky Dancers awards (<?php echo count($sdApproved); ?>)</h3>
  <p class="fine">Issued with the DX certificate when the level's worth of countries were worked with FP members. Certificate numbers run DX-SD-001, DX-SD-002, &hellip;</p>
  <?php if (empty($sdApproved)): ?>
    <p>No Sky Dancers certificates issued yet.</p>
  <?php else: ?>
    <table class="holders">
      <tr><th>Certificate</th><th>Level</th><th>Callsign</th><th>Name</th><th>FP#</th><th>Approved by</th><th>Date issued</th><th></th></tr>
      <?php foreach ($sdApproved as $a): ?>
      <tr>
        <td><?php echo fpwas_esc($a['cert_number']); ?></td>
        <td><?php echo fpwas_esc($a['level_name']); ?> (<?php echo (int)$a['level']; ?>)</td>
        <td><?php echo fpwas_esc($a['applicant_call']); ?></td>
        <td><?php echo fpwas_esc($a['applicant_name']); ?></td>
        <td><?php echo (int)$a['applicant_fpn'] !== 0 ? fpwas_esc(fpwas_fmt_fp($a['applicant_fpn'])) : '<span class="jav">Javelina</span>'; ?></td>
        <td><?php echo fpwas_esc($a['approved_by']); ?></td>
        <td><?php echo $a['approved_at'] ? date('Y-m-d', (int)$a['approved_at']) : ''; ?></td>
        <td><a href="certificate.php?type=special&amp;id=<?php echo (int)$a['id']; ?>">View certificate</a></td>
      </tr>
      <?php endforeach; ?>
    </table>
  <?php endif; ?>

  <h3>Yearly Sky Dancers awards (<?php echo count($yearSdApproved); ?>)</h3>
  <p class="fine">Issued with a yearly DX certificate when the level's worth of countries in that year were worked with FP members. Certificate numbers run DX-SD-2026-001, DX-SD-2026-002, &hellip; (one series per year).</p>
  <?php if (empty($yearSdApproved)): ?>
    <p>No yearly Sky Dancers certificates issued yet.</p>
  <?php else: ?>
    <table class="holders">
      <tr><th>Certificate</th><th>Level</th><th>Callsign</th><th>Name</th><th>FP#</th><th>Approved by</th><th>Date issued</th><th></th></tr>
      <?php foreach ($yearSdApproved as $a): ?>
      <tr>
        <td><?php echo fpwas_esc($a['cert_number']); ?></td>
        <td><?php echo fpwas_esc($a['level_name']); ?> (<?php echo (int)$a['level']; ?>)</td>
        <td><?php echo fpwas_esc($a['applicant_call']); ?></td>
        <td><?php echo fpwas_esc($a['applicant_name']); ?></td>
        <td><?php echo (int)$a['applicant_fpn'] !== 0 ? fpwas_esc(fpwas_fmt_fp($a['applicant_fpn'])) : '<span class="jav">Javelina</span>'; ?></td>
        <td><?php echo fpwas_esc($a['approved_by']); ?></td>
        <td><?php echo $a['approved_at'] ? date('Y-m-d', (int)$a['approved_at']) : ''; ?></td>
        <td><a href="certificate.php?type=special&amp;id=<?php echo (int)$a['id']; ?>">View certificate</a></td>
      </tr>
      <?php endforeach; ?>
    </table>
  <?php endif; ?>

  <h3>Worked All CONUS awards (<?php echo count($conusApproved); ?>)</h3>
  <p class="fine">CONUS is the 48 contiguous states (Alaska and Hawaii excluded). It is issued automatically at 48/48 &mdash; no application, no admin step &mdash; as the milestone on the way to the full 50. Certificate numbers run WAS-CONUS-001, WAS-CONUS-002, &hellip; The certificate shows a winged pig dressed as Uncle Sam.</p>
  <?php if (empty($conusApproved)): ?>
    <p>No CONUS certificates issued yet.</p>
  <?php else: ?>
    <table class="holders">
      <tr><th>Certificate</th><th>Callsign</th><th>Name</th><th>FP#</th><th>Date issued</th><th></th></tr>
      <?php foreach ($conusApproved as $a): ?>
      <tr>
        <td><?php echo fpwas_esc($a['cert_number']); ?></td>
        <td><?php echo fpwas_esc($a['applicant_call']); ?></td>
        <td><?php echo fpwas_esc($a['applicant_name']); ?></td>
        <td><?php echo (int)$a['applicant_fpn'] !== 0 ? fpwas_esc(fpwas_fmt_fp($a['applicant_fpn'])) : '<span class="jav">Javelina</span>'; ?></td>
        <td><?php echo $a['awarded_at'] ? date('Y-m-d', (int)$a['awarded_at']) : ''; ?></td>
        <td><a href="certificate.php?type=conus&amp;id=<?php echo (int)$a['id']; ?>">View certificate</a></td>
      </tr>
      <?php endforeach; ?>
    </table>
  <?php endif; ?>

  <h3>Yearly CONUS awards (<?php echo count($yearConusApproved); ?>)</h3>
  <p class="fine">All 48 contiguous states worked in one calendar year, issued automatically at 48/48. Certificate numbers run WAS-CONUS-2026-001, WAS-CONUS-2026-002, &hellip; (one series per year).</p>
  <?php if (empty($yearConusApproved)): ?>
    <p>No yearly CONUS certificates issued yet.</p>
  <?php else: ?>
    <table class="holders">
      <tr><th>Certificate</th><th>Callsign</th><th>Name</th><th>FP#</th><th>Date issued</th><th></th></tr>
      <?php foreach ($yearConusApproved as $a): ?>
      <tr>
        <td><?php echo fpwas_esc($a['cert_number']); ?></td>
        <td><?php echo fpwas_esc($a['applicant_call']); ?></td>
        <td><?php echo fpwas_esc($a['applicant_name']); ?></td>
        <td><?php echo (int)$a['applicant_fpn'] !== 0 ? fpwas_esc(fpwas_fmt_fp($a['applicant_fpn'])) : '<span class="jav">Javelina</span>'; ?></td>
        <td><?php echo $a['awarded_at'] ? date('Y-m-d', (int)$a['awarded_at']) : ''; ?></td>
        <td><a href="certificate.php?type=conus&amp;id=<?php echo (int)$a['id']; ?>">View certificate</a></td>
      </tr>
      <?php endforeach; ?>
    </table>
  <?php endif; ?>

  <h3>Recently rejected DX</h3>
  <?php if (empty($dxRejected)): ?>
    <p>None.</p>
  <?php else: ?>
    <table class="holders">
      <tr><th>Callsign</th><th>Name</th><th>Level</th><th>Rejected by</th><th>Date</th><th>Reason</th></tr>
      <?php foreach ($dxRejected as $r): ?>
      <tr>
        <td><?php echo fpwas_esc($r['applicant_call']); ?></td>
        <td><?php echo fpwas_esc($r['applicant_name']); ?></td>
        <td><?php echo fpwas_esc($r['level_name']); ?> (<?php echo (int)$r['level']; ?>)</td>
        <td><?php echo fpwas_esc($r['rejected_by']); ?></td>
        <td><?php echo $r['rejected_at'] ? date('Y-m-d', (int)$r['rejected_at']) : ''; ?></td>
        <td><?php echo fpwas_esc($r['reject_reason']); ?></td>
      </tr>
      <?php endforeach; ?>
    </table>
  <?php endif; ?>
</section>
<?php endif; ?>
<script src="assets/was.js"></script>
</body>
</html>
