<?php
// ============================================================
// Flying Pigs WAS Award - one-time installer
// Sets the roster source and seeds the local members table.
// DELETE THIS FILE (or rename it) after running it once.
//
// Roster sources (see README.txt):
//   1. Main database (recommended): the club's live member
//      database (fpqrp.sqlite3, in the /members folder).
//      Enter its path below and install.php saves it to
//      config.local.php - a server-side file that is NEVER
//      in the repo. The award system then reads the roster
//      from that file READ-ONLY.
//   2. members.csv fallback: if no main-database path is
//      given, the local members table is seeded from
//      members.csv in this folder. That file is NOT in the
//      GitHub repository (member privacy) - the installer
//      provides their own roster file. Format:
//      fpn,callsign,firstname,state,is_sk,is_admin
// No QSOs are seeded - every member's log starts empty.
// ============================================================
require_once __DIR__ . '/db.php';

function fpwas_install_html_head($title) {
    echo "<!DOCTYPE html>\n<html lang=\"en\">\n<head>\n<meta charset=\"utf-8\">\n"
        . "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n"
        . "<title>" . fpwas_esc($title) . "</title>\n"
        . "<link rel=\"stylesheet\" href=\"assets/was.css\">\n</head>\n<body>\n"
        . "<div class=\"banner\"><div><h1>Flying Pigs WAS Award &mdash; Install</h1>\n"
        . "<p class=\"tagline\">Club station W8PIG &mdash; Worked All States Award</p></div></div>\n";
}

function fpwas_install_html_foot() {
    echo "\n</body>\n</html>";
}

// Save the main-database path to the server-side config
// file (config.local.php). That file is NOT in the repo.
// Returns true on success, false when it cannot be written.
function fpwas_install_save_roster_path($path) {
    $file = __DIR__ . '/config.local.php';
    if ($path === '') {
        if (file_exists($file)) {
            unlink($file);
        }
        return true;
    }
    $content = "<?php\n"
        . "// Server-side only - written by install.php. NOT in the repo.\n"
        . "// Path to the club's main member database (fpqrp.sqlite3).\n"
        . "define('FPWAS_ROSTER_DB_PATH', " . var_export($path, true) . ");\n";
    return file_put_contents($file, $content) !== false;
}

$errors = array();
$notice = '';
$rosterPath = defined('FPWAS_ROSTER_DB_PATH') ? trim((string)FPWAS_ROSTER_DB_PATH) : '';
$csvPresent = is_readable(FPWAS_MEMBERS_CSV);
$ran = false;
$seeded = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'install') {
    $givenPath = trim(isset($_POST['roster_db_path']) ? (string)$_POST['roster_db_path'] : '');
    $check = null;
    if ($givenPath !== '') {
        $check = fpwas_roster_db_check($givenPath);
        if (!$check['ok']) {
            $errors[] = $check['message'];
        }
    }
    if (empty($errors)) {
        // Save the roster path (or clear it when left blank).
        if (!fpwas_install_save_roster_path($givenPath)) {
            $errors[] = 'Could not write config.local.php - check the award folder is writable by the web server.';
        }
    }
    if (empty($errors)) {
        $rosterPath = $givenPath;
        // Make sure the award database (logs, accounts,
        // applications) exists, even when the roster comes
        // from the main database and nothing is seeded.
        $pdo = null;
        try {
            $pdo = fpwas_db();
        } catch (Exception $e) {
            $errors[] = 'Database error: ' . $e->getMessage() . ' Check that FPWAS_DB_PATH in config.php points to a directory the web server can write to.';
        }
    }
    if (empty($errors)) {
        // Seed the local members table from members.csv when
        // the file is there - it is the fallback roster for
        // when the main database is not configured or not
        // readable. If it is missing AND no main-database
        // path was given, stop: there would be no roster.
        if ($csvPresent) {
            $fh = fopen(FPWAS_MEMBERS_CSV, 'r');
            $header = fgetcsv($fh); // fpn,callsign,firstname,state,is_sk,is_admin
            $insert = $pdo->prepare(
                "INSERT INTO members (fpn, callsign, firstname, state, is_sk, is_admin)
                 VALUES (:fpn, :call, :name, :state, :sk, :admin)"
            );
            $count = 0;
            $pdo->beginTransaction();
            $pdo->exec("DELETE FROM members"); // clean re-seed if run twice
            while (($row = fgetcsv($fh)) !== false) {
                if (count($row) < 6 || !is_numeric($row[0])) {
                    continue;
                }
                $insert->execute(array(
                    ':fpn'   => -abs((int)$row[0]), // CSV is positive; stored negative
                    ':call'  => fpwas_normalise_callsign($row[1]),
                    ':name'  => strtoupper(trim($row[2])),
                    ':state' => strtoupper(trim($row[3])),
                    ':sk'    => (int)$row[4],
                    ':admin' => (int)$row[5],
                ));
                $count++;
            }
            $pdo->commit();
            fclose($fh);
            $total = $pdo->query("SELECT COUNT(*) FROM members")->fetchColumn();
            $sk = $pdo->query("SELECT COUNT(*) FROM members WHERE is_sk = 1")->fetchColumn();
            $seeded = array('count' => $count, 'total' => (int)$total, 'sk' => (int)$sk);
        } elseif ($givenPath === '') {
            $errors[] = 'No roster source. members.csv is missing from the award folder, and no main-database path was given. Ask the club admin (Wayne, AC9HP) for the current roster file (members.csv) and place it in this folder, or enter the path to the club\'s main member database (fpqrp.sqlite3, in the /members folder) above, then run install again. The install stops here on purpose - it will NOT create an empty roster, because without a roster nobody can request a password or log in.';
        }
    }
    if (empty($errors)) {
        $ran = true;
        $notice = 'Install complete.';
    }
}

fpwas_install_html_head('WAS Award - Install');
?>
<section class="panel">
<?php if (!empty($errors)): ?>
  <div class="error box"><?php foreach ($errors as $e): ?><p><?php echo fpwas_esc($e); ?></p><?php endforeach; ?></div>
<?php endif; ?>
<?php if ($notice !== ''): ?>
  <div class="notice box"><p><?php echo fpwas_esc($notice); ?></p></div>
<?php endif; ?>

<?php if ($ran): ?>
  <h2>Install complete</h2>
  <?php if ($rosterPath !== ''): ?>
    <p>Roster source: <strong>main database</strong> (read-only)<br>
    Path: <?php echo fpwas_esc($rosterPath); ?><br>
    <?php echo $check ? fpwas_esc($check['message']) : ''; ?></p>
  <?php else: ?>
    <p>Roster source: <strong>local members table</strong> (members.csv fallback).</p>
  <?php endif; ?>
  <?php if ($seeded !== null): ?>
    <p>Members seeded from members.csv: <?php echo (int)$seeded['count']; ?><br>
    Members in DB: <?php echo (int)$seeded['total']; ?> (of which Silent Keys: <?php echo (int)$seeded['sk']; ?>)<br>
    QSOs seeded: 0 (every log starts empty)<br>
    Accounts: 0 (members request a password from the logbook page; only a password hash is stored - see README.txt)</p>
  <?php elseif ($rosterPath !== ''): ?>
    <p>members.csv was not present, so the local members table was not seeded. That is fine while the main database is configured - the roster is read from it. If the main database ever becomes unreadable, the system falls back to the local table, so seeding it later (place members.csv here and run install again) is worth doing.</p>
  <?php endif; ?>
  <p><strong>IMPORTANT: delete or rename install.php now</strong>, so nobody can re-seed the roster.</p>
  <p><a href="index.php">Go to the member logbook &rarr;</a></p>
<?php else: ?>
  <h2>Install the WAS Award</h2>
  <p>This sets the roster source and seeds the local members table. No QSOs are seeded - every member's log starts empty.</p>

  <h3>Roster source</h3>
  <p>The roster is the club's member list. It can come from either of these:</p>
  <ol>
    <li><strong>Main database (recommended):</strong> the club's live member database (fpqrp.sqlite3, in the /members folder on this server). The award system reads it <strong>read-only</strong> - it only ever selects the fpn, callsign, firstname, state and super columns, never passwords, emails, phones or addresses, and never writes to it. Enter its full path below.</li>
    <li><strong>members.csv (fallback):</strong> a roster file in this folder, columns fpn,callsign,firstname,state,is_sk,is_admin. The local members table is seeded from it. That file is <strong>not</strong> in the GitHub repository (member privacy) - the installer provides their own roster file.</li>
  </ol>
  <p>Current roster source: <?php echo $rosterPath !== '' ? 'main database at <code>' . fpwas_esc($rosterPath) . '</code>' : 'local members table (members.csv fallback)'; ?>.<br>
  members.csv in this folder: <?php echo $csvPresent ? 'present' : 'NOT present'; ?>.</p>

  <form method="post" action="install.php">
    <input type="hidden" name="action" value="install">
    <label>Main database path (optional) <input name="roster_db_path" type="text" size="70" autocomplete="off" placeholder="/home/username/public_html/members/fpqrp.sqlite3" value="<?php echo fpwas_esc($rosterPath); ?>"></label>
    <p class="fine">Leave blank to use the members.csv fallback. The path is saved to config.local.php on this server only - it is never in the GitHub repository.</p>
    <button type="submit" class="btn">Run install</button>
  </form>
  <p class="fine">If members.csv is missing and no main-database path is given, the install stops with an error - it will not create an empty roster.</p>
<?php endif; ?>
</section>
<?php fpwas_install_html_foot(); ?>
