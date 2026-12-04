<?php
// ============================================================
// Flying Pigs WAS Award - one-time installer
// Creates the SQLite database and seeds the members table
// from members.csv. DELETE THIS FILE (or rename it) after
// running it once, so nobody can re-seed the roster.
// No QSOs are seeded - every member's log starts empty.
// ============================================================
require_once __DIR__ . '/db.php';

header('Content-Type: text/plain; charset=utf-8');

try {
    $pdo = fpwas_db();
} catch (Exception $e) {
    http_response_code(500);
    echo "Database error: " . $e->getMessage() . "\n";
    echo "Check that FPWAS_DB_PATH in config.php points to a\n";
    echo "directory the web server can write to.\n";
    exit;
}

if (!is_readable(FPWAS_MEMBERS_CSV)) {
    http_response_code(500);
    echo "Cannot read members CSV at: " . FPWAS_MEMBERS_CSV . "\n";
    exit;
}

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
        ':fpn'   => (int)$row[0],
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
$sk    = $pdo->query("SELECT COUNT(*) FROM members WHERE is_sk = 1")->fetchColumn();

echo "Flying Pigs WAS Award - install complete\n";
echo "-----------------------------------------\n";
echo "Database:        " . FPWAS_DB_PATH . "\n";
echo "Journal mode:    " . $pdo->query("PRAGMA journal_mode")->fetchColumn() . "\n";
echo "Rows read:       $count\n";
echo "Members in DB:   $total (of which Silent Keys: $sk)\n";
echo "QSOs seeded:     0 (every log starts empty)\n";
echo "Accounts:        0 (members request a password from the logbook page;\n";
echo "                  only a password hash is stored - see README.txt)\n";
echo "\nIMPORTANT: delete or rename install.php now.\n";
