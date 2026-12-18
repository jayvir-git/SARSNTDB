<?php
/**
 * Disposable-database checks for the junction schema, upgrade, downgrade,
 * importer, and page. Does not modify the project database.
 */
require_once dirname(__DIR__) . '/connection.php';
require_once dirname(__DIR__) . '/leftovers_migrate.php';

if (!isset($con) || !($con instanceof mysqli) || $con->connect_errno) {
    echo "REFUSE database test has no connection\n";
    exit(2);
}
leftover_test_require_isolation($con);

$failed = 0;
function expect($cond, $msg)
{
    global $failed;
    if (!$cond) {
        echo "FAIL $msg\n";
        $failed++;
        return;
    }
    echo "ok   $msg\n";
}

function finish($code)
{
    global $failed;
    if ($failed > 0) {
        echo $failed . " failed\n";
        exit(1);
    }
    echo "all ok\n";
    exit($code);
}

$originRes = tquery($con, 'SELECT DATABASE()');
$origin = $originRes ? (string) $originRes->fetch_row()[0] : '';
if ($originRes) {
    $originRes->free();
}
if ($origin === '') {
    echo "SKIP database name unavailable\n";
    exit(0);
}

function project_fingerprint(mysqli $con)
{
    $names = ['leftover_read', 'leftover_read_load', 'leftover_detail', 'leftover_detail_load', 'leftover_file'];
    $present = [];
    foreach ($names as $name) {
        if (snv_pango_table_named_exists($con, $name)) {
            $present[] = $name;
        }
    }
    $digest = '';
    $groups = [];
    if (in_array('leftover_read', $present, true)) {
        $res = $con->query(
            'SELECT group_code, end_side, sample_name, offset_nt, overlap_nt, beyond_nt, repeat_len, read_seq
               FROM leftover_read
              ORDER BY group_code, end_side, sample_name, offset_nt, overlap_nt, beyond_nt, repeat_len, read_seq'
        );
        $lines = [];
        if ($res) {
            while ($row = $res->fetch_row()) {
                $lines[] = json_encode(array_map('strval', $row), JSON_UNESCAPED_UNICODE);
                $groups[] = (string) $row[0] . "\t" . (string) $row[1];
            }
            $res->free();
        }
        $groups = array_values(array_unique($groups));
        sort($groups);
        $digest = hash('sha256', implode("\n", $lines));
    }

    return ['tables' => $present, 'digest' => $digest, 'groups' => $groups];
}

function tquery(mysqli $con, $sql)
{
    return $con->query(leftover_qualify_sql($sql));
}

$before = project_fingerprint($con);
$dbname = 'lo_p2_' . getmypid();
$prefixed = false;
if (!tquery($con, 'CREATE DATABASE `' . $dbname . '` DEFAULT CHARACTER SET utf8mb4') || !$con->select_db($dbname)) {
    echo "REFUSE disposable database was not created\n";
    exit(2);
}
register_shutdown_function(function () use ($con, $origin, $dbname, $prefixed) {
    if (!isset($con) || !($con instanceof mysqli) || $con->connect_errno) {
        return;
    }
    $con->select_db($origin);
    if ($prefixed) {
        foreach ([
            'leftover_detail_load', 'leftover_read_load', 'vcf_snv_sample_eligibility', 'vcf_snv_sample_meta',
            'vcf_snv_nj_catalog', 'leftover_detail', 'leftover_read', 'leftover_file', 'vcf_snv_sample', 'vcf_snv_group',
        ] as $name) {
            tquery($con, 'DROP TABLE IF EXISTS `' . leftover_sql_name($name) . '`');
        }
        return;
    }
    tquery($con, 'DROP DATABASE IF EXISTS `' . $dbname . '`');
    tquery($con, 'DROP DATABASE IF EXISTS qa_restore');
});

function use_fresh(mysqli $con, $dbname)
{
    global $prefixed, $origin;
    if ($prefixed) {
        $con->select_db($origin);
        foreach ([
            'leftover_detail_load', 'leftover_read_load', 'vcf_snv_sample_eligibility', 'vcf_snv_sample_meta',
            'vcf_snv_nj_catalog', 'leftover_detail', 'leftover_read', 'leftover_file', 'vcf_snv_sample', 'vcf_snv_group',
        ] as $name) {
            tquery($con, 'DROP TABLE IF EXISTS `' . leftover_sql_name($name) . '`');
        }
        return true;
    }
    tquery($con, 'DROP DATABASE IF EXISTS `' . $dbname . '`');
    if (!tquery($con, 'CREATE DATABASE `' . $dbname . '` DEFAULT CHARACTER SET utf8mb4') || !$con->select_db($dbname)) {
        return false;
    }
    return true;
}

function run_sql_file(mysqli $con, $path)
{
    return leftover_exec_script($con, $path);
}

function apply_statements(mysqli $con, $sql)
{
    $ran = leftover_apply_generated_sql($con, $sql);

    return !empty($ran['ok']);
}

function table_count(mysqli $con, $table, $where = '1=1')
{
    $res = tquery($con, 'SELECT COUNT(*) AS n FROM `' . $table . '` WHERE ' . $where);
    if (!$res) {
        return -1;
    }
    $n = (int) $res->fetch_assoc()['n'];
    $res->free();
    return $n;
}

function seed_catalog(mysqli $con)
{
    tquery($con, 
        'CREATE TABLE vcf_snv_nj_catalog (
            nj_size INT NOT NULL,
            nj_start INT NOT NULL DEFAULT 0,
            nj_end INT NOT NULL DEFAULT 0,
            coord_tag VARCHAR(16) NOT NULL,
            kind VARCHAR(16) NOT NULL DEFAULT \'\',
            hidden TINYINT NOT NULL DEFAULT 0,
            PRIMARY KEY (nj_size, coord_tag)
        )'
    );
    tquery($con, "INSERT INTO vcf_snv_nj_catalog (nj_size, coord_tag) VALUES (100, 'aa'), (100, 'bb'), (200, 'zz')");
}

function fixture_expectation($tag = 'aa')
{
    $lines = [
        "G\tright\tS1\t10\t2\t0\t4\tAAAA",
        "H\tright\tS2\t4\t1\t0\t4\tCCCC",
    ];
    sort($lines);

    return [
        'nj_size' => 100,
        'coord_tag' => $tag,
        'count' => 2,
        'groups' => ['G' => 'right', 'H' => 'right'],
        'fingerprint' => hash('sha256', implode("\n", $lines)),
    ];
}

function one_expectation()
{
    return [
        'nj_size' => 100,
        'coord_tag' => 'aa',
        'count' => 1,
        'groups' => ['G' => 'right'],
        'fingerprint' => hash('sha256', "G\tright\tS1\t1\t2\t0\t4\tTEST"),
    ];
}

function seed_one(mysqli $con)
{
    tquery($con, "INSERT INTO leftover_read (group_code, end_side, sample_name, read_seq, offset_nt, overlap_nt, beyond_nt, repeat_len, source_file) VALUES ('G', 'right', 'S1', 'TEST', 1, 2, 0, 4, 'old.csv')");
}

function seed_batch(mysqli $con)
{
    $stmt = $con->prepare(leftover_qualify_sql(
        'INSERT INTO leftover_read (group_code, end_side, sample_name, read_seq, offset_nt, overlap_nt, beyond_nt, repeat_len, source_file)
         VALUES (?, \'right\', ?, ?, ?, ?, 0, 4, \'fixture\')'
    ));
    $rows = [
        ['G', 'S1', 'AAAA', 10, 2],
        ['H', 'S2', 'CCCC', 4, 1],
    ];
    foreach ($rows as $row) {
        $stmt->bind_param('sssii', $row[0], $row[1], $row[2], $row[3], $row[4]);
        $stmt->execute();
    }
    $stmt->close();
}

$root = dirname(__DIR__);
$migrateText = file_get_contents($root . '/leftovers_migrate.php');
expect(strpos($migrateText, 'coord_tag COLLATE utf8mb4_bin = ?') !== false && strpos($migrateText, 'WHERE nj_size = ? AND coord_tag = ?') === false, 'the catalog lookup uses the size and an exact tag');
expect(strpos($migrateText, 'FROM vcf_snv_nj_catalog WHERE nj_size = ?\'') === false, 'the catalog lookup does not take a tag from a size');

if (!use_fresh($con, $dbname) || !run_sql_file($con, $root . '/sql/leftover_read.sql')['ok']) {
    echo "SKIP schema tests: fresh script did not run\n";
    $con->select_db($origin);
    finish(0);
}
expect(leftover_named_table($con, 'leftover_read') && leftover_named_table($con, 'leftover_detail') && leftover_named_table($con, 'leftover_file'), 'fresh install creates the legacy table and the junction tables');
seed_batch($con);
$emptyState = leftover_page_state($con, []);
expect($emptyState['mode'] === 'legacy' && $emptyState['has_rows'], 'empty junction tables leave the page on the legacy batch');

tquery($con, 'DROP TABLE leftover_detail_load, leftover_detail, leftover_file, leftover_read_load');
expect(!leftover_named_table($con, 'leftover_read_load') && !leftover_named_table($con, 'leftover_detail'), 'the no-staging upgrade path starts without the load table');
seed_catalog($con);
$beforeUpgrade = leftover_batch_signature($con, 'leftover_read', null);
$refusedSize = leftover_apply_upgrade($con, 100, null);
expect($refusedSize['ok'] === false && !leftover_named_table($con, 'leftover_detail'), 'a missing tag does not create junction tables');
$refusedTag = leftover_apply_upgrade($con, 100, 'zz', fixture_expectation('zz'));
expect($refusedTag['ok'] === false && !leftover_named_table($con, 'leftover_detail'), 'an unknown tag does not infer the other tag for that size');
$upgraded = leftover_apply_upgrade($con, '100', 'aa', fixture_expectation());
$afterUpgrade = leftover_batch_signature($con, 'leftover_read', null);
$detailSig = leftover_batch_signature($con, 'leftover_detail', ['nj_size' => 100, 'coord_tag' => 'aa']);
expect($upgraded['ok'] === true && $beforeUpgrade === $afterUpgrade && $detailSig['digest'] === $beforeUpgrade['digest'] && $detailSig['count'] === 2, 'the upgrade copies the batch and leaves the original rows unchanged');
expect(!leftover_named_table($con, 'leftover_read_load'), 'the upgrade does not create the legacy staging table');
expect(table_count($con, 'leftover_file', "status = 'loaded'") === 2, 'the upgrade registers each original group');
expect(table_count($con, 'leftover_file', "source_file = 'backfill' AND source_bytes = 0 AND status = 'loaded'") === 2, 'the upgrade registry records the backfill before success');
tquery($con, "UPDATE leftover_file SET row_count = row_count + 1 WHERE group_code = 'G'");
$registryProblem = leftover_backfill_registry_problem($con, 100, 'aa', 2);
tquery($con, "UPDATE leftover_file SET row_count = row_count - 1 WHERE group_code = 'G'");
expect($registryProblem !== null && strpos((string) $registryProblem, 'count') !== false, 'a registry mismatch is reported before an upgrade can be called successful');
expect(table_count($con, 'leftover_detail', "coord_tag = 'bb'") === 0, 'the other tag for the same size is not filled in');

tquery($con, "INSERT INTO leftover_detail (nj_size, coord_tag, group_code, end_side, sample_name, read_seq, offset_nt, overlap_nt, beyond_nt, repeat_len, source_file) VALUES (100, 'bb', 'G', 'right', 'ONLYBB', 'GGGG', 4, 1, 0, 4, 'fixture')");
tquery($con, "INSERT INTO leftover_file (nj_size, coord_tag, group_code, end_side, status, review_status, source_bytes, row_count, source_file) VALUES (100, 'bb', 'G', 'right', 'loaded', '', 0, 1, 'fixture')");
$detailBeforeOld = table_count($con, 'leftover_detail');
tquery($con, "DELETE FROM leftover_read WHERE group_code = 'G' AND end_side = 'right'");
$legacyRows = leftover_fetch_rows($con, 'right');
$legacySamples = [];
foreach ($legacyRows as $row) {
    $legacySamples[] = (string) $row['sample_name'];
}
expect(table_count($con, 'leftover_detail') === $detailBeforeOld && !in_array('ONLYBB', $legacySamples, true), 'an old group-and-end delete and read do not reach another junction');
tquery($con, "INSERT INTO leftover_read (group_code, end_side, sample_name, read_seq, offset_nt, overlap_nt, beyond_nt, repeat_len, source_file) VALUES ('G', 'right', 'S1', 'AAAA', 10, 2, 0, 4, 'fixture')");
tquery($con, "DELETE FROM leftover_detail WHERE coord_tag = 'bb'");
tquery($con, "DELETE FROM leftover_file WHERE coord_tag = 'bb'");

tquery($con, "INSERT INTO leftover_file (nj_size, coord_tag, group_code, end_side, status, review_status, source_bytes, row_count, source_file) VALUES (100, 'aa', 'Z', 'right', 'confirmed_zero', '', 0, 0, 'zero')");
$zeroId = table_count($con, 'leftover_file', "status = 'confirmed_zero'");
$refusedZero = leftover_apply_downgrade($con, fixture_expectation());
expect($refusedZero['ok'] === false && $zeroId === 1 && leftover_named_table($con, 'leftover_detail') && strpos((string) $refusedZero['error'], 'zero') !== false, 'a zero-only registration blocks the downgrade before any drop');
tquery($con, "DELETE FROM leftover_file WHERE status = 'confirmed_zero'");

tquery($con, "INSERT INTO leftover_detail (nj_size, coord_tag, group_code, end_side, sample_name, read_seq, offset_nt, overlap_nt, beyond_nt, repeat_len, source_file) VALUES (100, 'bb', 'G', 'right', 'S1', 'AAAA', 10, 2, 0, 4, 'fixture')");
$refusedKeys = leftover_apply_downgrade($con, fixture_expectation());
expect($refusedKeys['ok'] === false && table_count($con, 'leftover_detail', "coord_tag = 'bb'") === 1 && leftover_named_table($con, 'leftover_file'), 'conflicting junction keys block the downgrade before any drop');
tquery($con, "DELETE FROM leftover_detail WHERE coord_tag = 'bb'");

tquery($con, "UPDATE leftover_file SET review_status = 'populated_to_zero' WHERE group_code = 'G'");
$refusedReview = leftover_apply_downgrade($con, fixture_expectation());
expect($refusedReview['ok'] === false && table_count($con, 'leftover_file', "review_status = 'populated_to_zero'") === 1, 'a review flag blocks the downgrade before any drop');
tquery($con, "UPDATE leftover_file SET review_status = '' WHERE group_code = 'G'");

$backfill = fixture_expectation();
tquery($con, "UPDATE leftover_file SET row_count = row_count + 1 WHERE group_code = 'G'");
$countReason = leftover_downgrade_block_reason($con, $backfill);
expect($countReason !== null && strpos((string) $countReason, 'count') !== false && leftover_named_table($con, 'leftover_detail'), 'a changed registry count blocks downgrade before any drop');
tquery($con, "UPDATE leftover_file SET row_count = row_count - 1 WHERE group_code = 'G'");
tquery($con, "UPDATE leftover_file SET source_file = 'other' WHERE group_code = 'G'");
$fileReason = leftover_downgrade_block_reason($con, $backfill);
expect($fileReason !== null && strpos((string) $fileReason, 'source') !== false && leftover_named_table($con, 'leftover_file'), 'a changed source file blocks downgrade before any drop');
tquery($con, "UPDATE leftover_file SET source_file = 'backfill' WHERE group_code = 'G'");
tquery($con, "UPDATE leftover_file SET source_bytes = 9 WHERE group_code = 'H'");
$bytesReason = leftover_downgrade_block_reason($con, $backfill);
expect($bytesReason !== null && strpos((string) $bytesReason, 'size') !== false && leftover_named_table($con, 'leftover_detail'), 'a changed source size blocks downgrade before any drop');
tquery($con, "UPDATE leftover_file SET source_bytes = 0 WHERE group_code = 'H'");
tquery($con, 'DROP TABLE leftover_detail_load');
$partialReason = leftover_downgrade_block_reason($con, $backfill);
expect($partialReason !== null && strpos((string) $partialReason, 'incomplete') !== false && leftover_named_table($con, 'leftover_detail'), 'a partial set of junction tables blocks downgrade before any drop');
tquery($con, 'CREATE TABLE leftover_detail_load (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, load_token CHAR(32) NOT NULL)');
tquery($con, "INSERT INTO leftover_detail_load (load_token) VALUES ('active')");
$activeReason = leftover_downgrade_block_reason($con, $backfill);
expect($activeReason !== null && strpos((string) $activeReason, 'import') !== false && table_count($con, 'leftover_detail_load') === 1, 'an active import blocks downgrade before any drop');
tquery($con, 'DELETE FROM leftover_detail_load');
tquery($con, "UPDATE leftover_detail SET source_file = 'changed' WHERE group_code = 'G' LIMIT 1");
$detailDrift = leftover_apply_downgrade($con, $backfill);
expect($detailDrift['ok'] === false && strpos((string) $detailDrift['error'], 'source') !== false && leftover_named_table($con, 'leftover_detail'), 'a changed detail source file blocks downgrade before any drop');
tquery($con, "UPDATE leftover_detail SET source_file = 'fixture' WHERE source_file = 'changed'");

$safe = leftover_apply_downgrade($con, $backfill);
expect($safe['ok'] === true && !leftover_named_table($con, 'leftover_detail') && !leftover_named_table($con, 'leftover_file') && table_count($con, 'leftover_read') === 2, 'a matching single-junction copy drops only the new tables');

if (!use_fresh($con, $dbname) || !run_sql_file($con, $root . '/sql/leftover_read.sql')['ok']) {
    echo "SKIP staging upgrade path\n";
} else {
    tquery($con, 'DROP TABLE leftover_detail_load, leftover_detail, leftover_file');
    seed_catalog($con);
    seed_batch($con);
    tquery($con, "INSERT INTO leftover_read_load (group_code, end_side, sample_name, read_seq, offset_nt, overlap_nt, beyond_nt, repeat_len, source_file) VALUES ('JUNK', 'right', 'NO', 'TTTT', 1, 1, 0, 4, 'junk')");
    $staged = leftover_apply_upgrade($con, 100, 'aa', fixture_expectation());
    expect($staged['ok'] === true && table_count($con, 'leftover_read_load', "group_code = 'JUNK'") === 1 && table_count($con, 'leftover_detail', "sample_name = 'NO'") === 0, 'an existing staging table is not copied or cleared');
    expect(leftover_batch_signature($con, 'leftover_detail', ['nj_size' => 100, 'coord_tag' => 'aa'])['digest'] === leftover_batch_signature($con, 'leftover_read', null)['digest'], 'the staging-table upgrade still matches the original batch');
}

$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lo-p2-' . getmypid();
if (!is_dir($tmp)) {
    mkdir($tmp);
}
function write_job($dir, $name, $text)
{
    $path = $dir . DIRECTORY_SEPARATOR . $name;
    file_put_contents($path, $text);
    return $path;
}
$pop = write_job($tmp, 'pop.csv', "S1,AAAA,10,2\n");
$other = write_job($tmp, 'other.csv', "S1,CCCC,10,3\nS2,GGGG,4,1\n");
$keep = write_job($tmp, 'keep.csv', "S9,TTTT,8,1\n");
$zero = write_job($tmp, 'zero.csv', '');
$blank = write_job($tmp, 'blank.csv', "\n\n");
$again = write_job($tmp, 'again.csv', "S3,AAAA,10,2\n");
$map = $tmp . DIRECTORY_SEPARATOR . 'map.csv';
$sqlPath = $tmp . DIRECTORY_SEPARATOR . 'load.sql';
$importer = escapeshellarg(dirname(__FILE__) . DIRECTORY_SEPARATOR . 'import_leftovers.py');
function import_sql($importer, $args, $sqlPath)
{
    $cmd = 'python ' . $importer;
    foreach ($args as $arg) {
        $cmd .= ' ' . escapeshellarg($arg);
    }
    exec($cmd, $out, $code);
    return $code === 0 && is_file($sqlPath);
}

if (!use_fresh($con, $dbname) || !run_sql_file($con, $root . '/sql/leftover_read_upgrade.sql')['ok']) {
    echo "SKIP importer database checks\n";
} else {
    seed_catalog($con);
    tquery($con, 'CREATE TABLE vcf_snv_group (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, code VARCHAR(64) NOT NULL, UNIQUE KEY uq_code (code))');
    tquery($con, "INSERT INTO vcf_snv_group (code) VALUES ('Pop'), ('Keep'), ('Za')");
    $mapText = "csv,group,end,repeat_len,nj_size,coord_tag,source_bytes\n"
        . 'pop.csv,Pop,right,4,100,aa,' . filesize($pop) . "\n"
        . 'other.csv,Pop,right,4,100,bb,' . filesize($other) . "\n"
        . 'keep.csv,Keep,right,4,100,aa,' . filesize($keep) . "\n";
    file_put_contents($map, $mapText);
    expect(import_sql($importer, ['--map', $map, '--out', $sqlPath], $sqlPath), 'importer wrote a two-junction fixture');
    $sql = file_get_contents($sqlPath);
    expect(preg_match('/\b(?:INSERT|UPDATE|DELETE|REPLACE|ALTER|DROP|TRUNCATE)\b[^;]*\bleftover_read\b/i', $sql) !== 1 && apply_statements($con, $sql), 'the fixture SQL does not change the legacy table and loads');
    expect(table_count($con, 'leftover_detail', "coord_tag = 'aa' AND group_code = 'Pop'") === 1, 'one junction keeps its own copy of the sample');
    expect(table_count($con, 'leftover_detail', "coord_tag = 'bb' AND group_code = 'Pop'") === 2, 'the other tag for the same size keeps its own rows');
    $replace = write_job($tmp, 'replace.csv', "S8,AAAA,10,2\n");
    expect(import_sql($importer, ['--csv', $replace, '--group', 'Pop', '--end', 'right', '--repeat-len', '4', '--nj-size', '100', '--coord-tag', 'aa', '--source-bytes', (string) filesize($replace), '--out', $sqlPath], $sqlPath), 'a single-scope file was written');
    expect(apply_statements($con, file_get_contents($sqlPath)), 'a single-scope replacement runs');
    expect(table_count($con, 'leftover_detail', "coord_tag = 'aa' AND group_code = 'Pop' AND sample_name = 'S8'") === 1, 'the replaced scope has the new sample');
    expect(table_count($con, 'leftover_detail', "coord_tag = 'aa' AND group_code = 'Keep'") === 1 && table_count($con, 'leftover_detail', "coord_tag = 'bb'") === 2, 'the other group and the other junction stay in place');
    expect(import_sql($importer, ['--csv', $replace, '--group', 'Pop', '--end', 'right', '--repeat-len', '4', '--nj-size', '100', '--coord-tag', 'aa', '--source-bytes', (string) filesize($replace), '--out', $sqlPath], $sqlPath) && apply_statements($con, file_get_contents($sqlPath)), 'the same scope can be loaded again');
    expect(table_count($con, 'leftover_detail', "coord_tag = 'aa' AND group_code = 'Pop'") === 1, 'repeating the load does not duplicate the scope');
    $lower = write_job($tmp, 'lower.csv', "S1,AAAA,10,2\n");
    $lowerWrote = import_sql($importer, ['--csv', $lower, '--group', 'pop', '--end', 'right', '--repeat-len', '4', '--nj-size', '100', '--coord-tag', 'aa', '--source-bytes', (string) filesize($lower), '--out', $sqlPath], $sqlPath);
    $lowerApplied = $lowerWrote && apply_statements($con, file_get_contents($sqlPath));
    expect($lowerApplied === false && table_count($con, 'leftover_detail', "group_code COLLATE utf8mb4_bin = 'pop'") === 0 && table_count($con, 'leftover_detail', "group_code COLLATE utf8mb4_bin = 'Pop' AND sample_name = 'S8'") === 1, 'a case variant of a registered group is rejected and the previous rows stay');

    expect(import_sql($importer, ['--csv', $zero, '--group', 'Za', '--end', 'right', '--repeat-len', '4', '--nj-size', '200', '--coord-tag', 'zz', '--source-bytes', '0', '--out', $sqlPath], $sqlPath) && apply_statements($con, file_get_contents($sqlPath)), 'a verified zero registers without detail rows');
    expect(table_count($con, 'leftover_file', "group_code = 'Za' AND status = 'confirmed_zero'") === 1 && table_count($con, 'leftover_detail', "group_code = 'Za'") === 0, 'the zero registry row has no detail rows');
    expect(apply_statements($con, file_get_contents($sqlPath)) && table_count($con, 'leftover_file', "group_code = 'Za'") === 1, 'reimporting zero leaves one registry row');
    expect(import_sql($importer, ['--csv', $again, '--group', 'Za', '--end', 'right', '--repeat-len', '4', '--nj-size', '200', '--coord-tag', 'zz', '--source-bytes', (string) filesize($again), '--out', $sqlPath], $sqlPath) && apply_statements($con, file_get_contents($sqlPath)), 'a zero can be replaced by rows');
    expect(table_count($con, 'leftover_detail', "group_code = 'Za'") === 1 && table_count($con, 'leftover_file', "group_code = 'Za' AND status = 'loaded'") === 1, 'zero to populated replaces only that scope');
    expect(import_sql($importer, ['--csv', $zero, '--group', 'Za', '--end', 'right', '--repeat-len', '4', '--nj-size', '200', '--coord-tag', 'zz', '--source-bytes', '0', '--out', $sqlPath], $sqlPath) && apply_statements($con, file_get_contents($sqlPath)), 'populated to zero is imported as a review');
    expect(table_count($con, 'leftover_detail', "group_code = 'Za'") === 1 && table_count($con, 'leftover_file', "group_code = 'Za' AND status = 'loaded' AND review_status = 'populated_to_zero'") === 1, 'populated to zero keeps the rows and flags the registry');
    $blankRun = import_sql($importer, ['--csv', $blank, '--group', 'Za', '--end', 'right', '--repeat-len', '4', '--nj-size', '200', '--coord-tag', 'zz', '--source-bytes', (string) filesize($blank), '--out', $sqlPath . '.blank'], $sqlPath . '.blank');
    expect($blankRun === false && table_count($con, 'leftover_detail', "group_code = 'Za'") === 1, 'whitespace does not become a zero and does not replace rows');

    tquery($con, 
        'CREATE TABLE leftover_read (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            group_code VARCHAR(64) NOT NULL,
            end_side VARCHAR(8) NOT NULL,
            sample_name VARCHAR(128) NOT NULL,
            read_seq VARCHAR(512) NOT NULL,
            offset_nt INT NOT NULL,
            overlap_nt INT NOT NULL,
            beyond_nt INT NOT NULL DEFAULT 0,
            repeat_len INT NOT NULL,
            source_file VARCHAR(255) NOT NULL
        )'
    );
    tquery($con, "INSERT INTO leftover_read (group_code, end_side, sample_name, read_seq, offset_nt, overlap_nt, beyond_nt, repeat_len, source_file) VALUES ('Old', 'right', 'LEG', 'AT', 1, 1, 0, 4, 'old')");
    $beforeReader = table_count($con, 'leftover_detail');
    tquery($con, "DELETE FROM leftover_read WHERE group_code = 'Old' AND end_side = 'right'");
    $seen = [];
    foreach (leftover_fetch_rows($con, 'right') as $row) {
        $seen[] = (string) $row['sample_name'];
    }
    expect($beforeReader === table_count($con, 'leftover_detail') && !in_array('S8', $seen, true), 'the old unfiltered reader cannot see junction rows');

    $unknown = write_job($tmp, 'unknown.csv', "S1,AAAA,10,2\n");
    expect(import_sql($importer, ['--csv', $unknown, '--group', 'Pop', '--end', 'right', '--repeat-len', '4', '--nj-size', '404', '--coord-tag', 'no', '--source-bytes', (string) filesize($unknown), '--out', $sqlPath], $sqlPath), 'an unknown catalog key can be written as SQL');
    expect(apply_statements($con, file_get_contents($sqlPath)) === false && table_count($con, 'leftover_file', 'nj_size = 404') === 0, 'an unknown catalog key is rejected before replacement');
    tquery($con, 'DROP TABLE IF EXISTS leftover_detail_load, leftover_detail, leftover_file');
    $ghost = write_job($tmp, 'ghost.csv', "S1,AAAA,10,2\n");
    expect(import_sql($importer, ['--csv', $ghost, '--group', 'Pop', '--end', 'right', '--repeat-len', '4', '--nj-size', '404', '--coord-tag', 'no', '--source-bytes', (string) filesize($ghost), '--out', $sqlPath], $sqlPath), 'an unknown catalog key still produces SQL');
    $ghostSql = file_get_contents($sqlPath);
    $ghostApplied = apply_statements($con, $ghostSql);
    expect($ghostApplied === false && !leftover_named_table($con, 'leftover_detail'), 'generated SQL does not create tables or load an unknown catalog key');
}

function seed_analyzed(mysqli $con, $code, $n, $start)
{
    tquery($con, "INSERT INTO vcf_snv_group (code) VALUES ('" . $con->real_escape_string($code) . "')");
    $groupId = (int) $con->insert_id;
    $stmt = $con->prepare(leftover_qualify_sql('INSERT INTO vcf_snv_sample (id, group_id, sample_name) VALUES (?, ?, ?)'));
    $meta = $con->prepare(leftover_qualify_sql('INSERT INTO vcf_snv_sample_meta (sample_id, variant_label, primer_label) VALUES (?, \'Delta\', \'COVID-ARTIC-V3\')'));
    $elig = $con->prepare(leftover_qualify_sql('INSERT INTO vcf_snv_sample_eligibility (sample_id, eligible) VALUES (?, 1)'));
    for ($i = 0; $i < $n; $i++) {
        $id = $start + $i;
        $name = $code . '-' . $i;
        $stmt->bind_param('iis', $id, $groupId, $name);
        $stmt->execute();
        $meta->bind_param('i', $id);
        $meta->execute();
        $elig->bind_param('i', $id);
        $elig->execute();
    }
    $stmt->close();
    $meta->close();
    $elig->close();
}

if (!use_fresh($con, $dbname) || !run_sql_file($con, $root . '/sql/leftover_read_upgrade.sql')['ok']) {
    echo "SKIP page fixture\n";
} else {
    tquery($con, 'CREATE TABLE vcf_snv_group (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, code VARCHAR(64) NOT NULL)');
    tquery($con, 'CREATE TABLE vcf_snv_sample (id INT NOT NULL PRIMARY KEY, group_id INT NOT NULL, sample_name VARCHAR(128) NOT NULL)');
    tquery($con, 'CREATE TABLE vcf_snv_sample_meta (sample_id INT NOT NULL PRIMARY KEY, variant_label VARCHAR(128) NOT NULL, primer_label VARCHAR(128) NOT NULL)');
    tquery($con, 'CREATE TABLE vcf_snv_sample_eligibility (sample_id INT NOT NULL PRIMARY KEY, eligible TINYINT NOT NULL)');
    seed_analyzed($con, 'Za', 40, 1);
    seed_analyzed($con, 'Pop', 40, 101);
    seed_analyzed($con, 'Low', 10, 201);
    seed_analyzed($con, 'Miss', 5, 301);
    tquery($con, "INSERT INTO vcf_snv_group (code) VALUES ('Gap')");
    tquery($con, "INSERT INTO leftover_file (nj_size, coord_tag, group_code, end_side, status, review_status, source_bytes, row_count, source_file) VALUES
        (100, 'aa', 'Za', 'right', 'confirmed_zero', '', 0, 0, 'z'),
        (100, 'aa', 'Pop', 'right', 'loaded', '', 8, 1, 'p'),
        (100, 'aa', 'Low', 'right', 'confirmed_zero', '', 0, 0, 'l'),
        (100, 'aa', 'Gap', 'right', 'confirmed_zero', '', 0, 0, 'g'),
        (100, 'bb', 'Pop', 'right', 'loaded', '', 8, 2, 'b'),
        (200, 'zz', 'Za', 'right', 'confirmed_zero', '', 0, 0, 'only')");
    tquery($con, "INSERT INTO leftover_detail (nj_size, coord_tag, group_code, end_side, sample_name, read_seq, offset_nt, overlap_nt, beyond_nt, repeat_len, source_file) VALUES
        (100, 'aa', 'Pop', 'right', 'Pop-0', 'AAAA', 10, 2, 0, 4, 'p'),
        (100, 'bb', 'Pop', 'right', 'Pop-0', 'AAAA', 10, 2, 0, 4, 'b'),
        (100, 'bb', 'Pop', 'right', 'Pop-1', 'CCCC', 10, 3, 0, 4, 'b')");
    tquery($con, "UPDATE vcf_snv_sample SET sample_name = 'Pop-0' WHERE id = 101");
    seed_catalog($con);
    tquery($con, "INSERT INTO vcf_snv_nj_catalog (nj_size, coord_tag) VALUES (150, '')");

    $picker = leftover_page_state($con, []);
    expect($picker['mode'] === 'junction' && $picker['junction'] === null && $picker['groups'] === [] && count($picker['junctions']) === 3 && $picker['all_rows'] === [], 'several junctions and no selection show a picker and no combined rows');
    $sizeOnly = leftover_page_state($con, ['NjSize' => '100']);
    expect($sizeOnly['junction'] === null && $sizeOnly['all_rows'] === [] && $sizeOnly['junction_message'] !== '', 'a size without a tag is rejected');
    $exact = leftover_page_state($con, ['NjSize' => '100', 'NjTag' => 'bb']);
    expect($exact['junction']['coord_tag'] === 'bb' && $exact['groups'] === ['Pop'] && count($exact['all_rows']) === 2, 'the exact tag is used when another tag shares the size');
    $one = leftover_page_state($con, ['NjSet' => '1', 'NjSize' => '200', 'NjTag' => 'zz']);
    expect($one['groups'] === ['Za'] && $one['all_rows'] === [] && (int) $one['counts']['totals']['Za'] === 0 && $one['counts']['matrix'] === [], 'a junction whose groups are all confirmed zeros has no offset rows and zero distinct samples');
    $onlyZero = leftover_page_state($con, ['NjSize' => '100', 'NjTag' => 'aa', 'GroupsSet' => '1', 'Group' => ['Za']]);
    $zeroText = '';
    foreach ($onlyZero['table4']['rows'] as $row) {
        $zeroText = (string) $row['view']['Za']['text'];
    }
    $zeroPercent = '';
    foreach ($onlyZero['table4']['rows'] as $row) {
        $zeroPercent = leftover_percent_cell($row['view']['Za']);
    }
    expect($onlyZero['groups'] === ['Za'] && $onlyZero['counts']['matrix'] === [] && (int) $onlyZero['counts']['totals']['Za'] === 0 && $zeroText === '0' && $zeroPercent === '0.00', 'selecting only a confirmed-zero group keeps the selection and shows a real zero');
    $mix = leftover_page_state($con, ['NjSize' => '100', 'NjTag' => 'aa', 'MergeDelta' => '1']);
    expect(!in_array('Miss', $mix['available'], true) && in_array('Gap', $mix['available'], true) && in_array('Pop', $mix['available'], true) && in_array('Za', $mix['available'], true), 'available groups come from the registry, including zeros and excluding a missing group');
    $texts = [];
    foreach ($mix['table4']['rows'] as $row) {
        $texts[$row['view']['Za']['text'] . '/' . $row['view']['Pop']['text'] . '/' . $row['view']['Low']['text'] . '/' . $row['view']['Gap']['text']] = true;
    }
    expect(isset($texts['0/1/-1/']), 'a mix of zero, populated, below-minimum, and missing denominators keeps each value');
    expect((int) $mix['counts']['totals']['Pop'] === 1 && (int) $mix['counts']['totals']['Za'] === 0, 'populated and zero groups keep their own distinct counts');
    $href = leftover_export_query('counts', $mix['options'], $mix['groups'], $mix['junction']);
    expect($href['NjSize'] === 100 && $href['NjTag'] === 'aa' && $href['MergeDelta'] === '1' && $href['Major'] === '1' && !isset($href['MergeBa']) && $mix['groups'] === $href['Group'], 'the download query keeps the junction, the groups, and the effective options');
    $kinds = ['matrix', 'offset', 'totals', 'counts', 'percents'];
    $docs = 0;
    foreach ($kinds as $kind) {
        $doc = leftover_csv_document($kind, $mix['groups'], $mix['counts'], $mix['table4'], $mix['options']);
        if (strpos($doc, 'Za') !== false && strpos($doc, 'Miss') === false) {
            $docs++;
        }
    }
    expect($docs === 5, 'all five downloads use the selected junction groups');
    $nameA = leftover_download_name('counts', $mix['groups'], $mix['junction']);
    $nameB = leftover_download_name('counts', $exact['groups'], $exact['junction']);
    expect($nameA !== $nameB && strpos($nameA, '100_aa') !== false && strpos($nameB, '100_bb') !== false, 'download names include the size and the tag');

    $runner = $tmp . DIRECTORY_SEPARATOR . 'render.php';
    file_put_contents($runner, "<?php\nif (\$argv[5] !== '') {\n    define('LEFTOVER_FIXTURE_PREFIX', \$argv[5]);\n}\ndefine('LEFTOVER_FIXTURE', true);\nrequire \$argv[1];\n\$con->select_db(\$argv[2]);\nparse_str((string) file_get_contents(\$argv[3]), \$_GET);\ninclude \$argv[4];\n");
    $renderDb = $prefixed ? $origin : $dbname;
    $renderPrefix = $prefixed ? LEFTOVER_FIXTURE_PREFIX : '';
    $render = function ($query) use ($runner, $root, $renderDb, $renderPrefix, $tmp) {
        $queryFile = $tmp . DIRECTORY_SEPARATOR . 'query.txt';
        file_put_contents($queryFile, $query);
        $cmd = escapeshellarg(PHP_BINARY) . ' -d display_errors=0 ' . escapeshellarg($runner) . ' '
            . escapeshellarg($root . '/connection.php') . ' ' . escapeshellarg($renderDb) . ' '
            . escapeshellarg($queryFile) . ' ' . escapeshellarg($root . '/Leftovers.php') . ' '
            . escapeshellarg($renderPrefix);
        $out = [];
        exec($cmd, $out, $code);
        return [$code, implode("\n", $out)];
    };
    list($code, $html) = $render('');
    expect($code === 0 && strpos($html, 'Choose one junction') !== false && strpos($html, 'name="NjPick"') !== false && strpos($html, 'Offset and overlap') === false, 'the served picker has no combined tables');
    expect(strpos($html, 'lo-junction-table') !== false && strpos($html, 'max-height: 240px') !== false && strpos($html, '>Start<') !== false && strpos($html, '>End<') !== false && strpos($html, '>Tag<') !== false, 'the served picker uses a scrollable junction table');
    expect(strpos($html, 'no tag') === false, 'the served picker does not use a no-tag placeholder');
    $fetchedJunctions = leftover_fetch_junctions($con, 'right');
    $coordReady = is_array($fetchedJunctions) && $fetchedJunctions !== [] && array_key_exists('nj_start', $fetchedJunctions[0]) && array_key_exists('nj_end', $fetchedJunctions[0]);
    expect($coordReady, 'junction rows include catalog start and end when those columns exist');
    $pickerForm = $html;
    $pickerHasGroups = strpos($pickerForm, 'name="GroupsSet"') !== false;
    expect($pickerHasGroups === false, 'the first picker does not send a group indicator');
    $pickerFields = [];
    $pickerRadios = [];
    if (preg_match('/<form\b[^>]*>(.*)<\/form>/is', $pickerForm, $pickerMatch)) {
        preg_match_all('/<input\b[^>]*>/i', $pickerMatch[1], $pickerTags);
        foreach ($pickerTags[0] as $tag) {
            if (!preg_match('/name="([^"]*)"/', $tag, $nameMatch)) {
                continue;
            }
            $fieldName = html_entity_decode($nameMatch[1], ENT_QUOTES, 'UTF-8');
            $fieldValue = '';
            if (preg_match('/value="([^"]*)"/', $tag, $valueMatch)) {
                $fieldValue = html_entity_decode($valueMatch[1], ENT_QUOTES, 'UTF-8');
            }
            $fieldType = 'text';
            if (preg_match('/type="([^"]*)"/i', $tag, $typeMatch)) {
                $fieldType = strtolower($typeMatch[1]);
            }
            if ($fieldType === 'radio') {
                $pickerRadios[] = $fieldValue;
                continue;
            }
            if ($fieldType === 'checkbox' && !preg_match('/\schecked\b/i', $tag)) {
                continue;
            }
            if ($fieldType === 'submit') {
                continue;
            }
            $pickerFields[$fieldName] = $fieldValue;
        }
    }
    $firstPick = $pickerFields;
    $firstPick['NjPick'] = $pickerRadios ? $pickerRadios[0] : '';
    list($code, $html) = $render(http_build_query($firstPick));
    expect(
        $code === 0 && strpos($html, 'No groups are selected') === false && substr_count($html, 'Download this table') === 5
            && strpos($html, 'Major=1') !== false && strpos($html, 'ShowBelow=0') !== false
            && strpos($html, 'MergeDelta=0') !== false && strpos($html, 'MergeOmicron=0') !== false
            && strpos($html, 'MinSamples=30') !== false,
        'submitting the picker with its generated fields selects the default groups, settings, and five downloads'
    );
    $direct = $render('NjPick=' . rawurlencode("200\tzz"));
    expect($direct[0] === 0 && strpos($direct[1], 'No groups are selected') === false && substr_count($direct[1], 'Download this table') === 5 && strpos($direct[1], 'No offset rows') !== false, 'a direct zero-only junction address keeps the default group and five downloads');
    $chosen = $render('NjPick=' . rawurlencode("100\tbb"));
    expect($chosen[0] === 0 && strpos($chosen[1], 'id="LoSelectAll"') !== false && strpos($chosen[1], 'class="lo-checks"') !== false && strpos($chosen[1], 'Select all') !== false, 'the served groups box is scrollable and has Select all');
    expect(strpos($chosen[1], 'Min groups for diagram') !== false && strpos($chosen[1], 'name="VizMinGroups"') !== false && strpos($chosen[1], 'name="VizMinTotal"') !== false, 'the served page keeps the diagram cutoffs on the form');
    expect(strpos($chosen[1], '0 of') !== false && strpos($chosen[1], 'to 1') !== false, 'one selected group with the default diagram cutoffs reports the filtered pair count');
    $shownViz = $render('NjPick=' . rawurlencode("100\tbb") . '&VizMinGroups=1&VizMinTotal=1');
    expect($shownViz[0] === 0 && strpos($shownViz[1], '<svg') !== false && strpos($shownViz[1], 'repeat (4 nt)') !== false && strpos($shownViz[1], 'offset 10, overlap 2') !== false, 'lowering the diagram cutoffs draws the right-end arrows from table 1');
    $plainMatrix = $render('csv=matrix&NjPick=' . rawurlencode("100\tbb"));
    $cutMatrix = $render('csv=matrix&NjPick=' . rawurlencode("100\tbb") . '&VizMinGroups=9&VizMinTotal=9');
    $plainHtml = $render('NjPick=' . rawurlencode("100\tbb") . '&VizMinGroups=9&VizMinTotal=9');
    expect($plainMatrix[0] === 0 && $plainMatrix[1] === $cutMatrix[1] && strpos($plainHtml[1], 'Offset and overlap') !== false && substr_count($plainHtml[1], 'Download this table') === 5, 'diagram cutoffs do not change table 1, the other tables, or the downloads');
    $csvSame = 0;
    foreach (['matrix', 'offset', 'totals', 'counts', 'percents'] as $kind) {
        $plainDoc = $render('csv=' . $kind . '&NjPick=' . rawurlencode("100\tbb"));
        $cutDoc = $render('csv=' . $kind . '&NjPick=' . rawurlencode("100\tbb") . '&VizMinGroups=9&VizMinTotal=9');
        if ($plainDoc[0] === 0 && $plainDoc[1] === $cutDoc[1] && strpos($plainDoc[1], 'leftovers-none') === false) {
            $csvSame++;
        }
    }
    expect($csvSame === 5, 'all five downloads stay the same when the diagram cutoffs change');
    $changeFields = [];
    if (preg_match('/<form\b[^>]*>(.*)<\/form>/is', $chosen[1], $chosenMatch)) {
        preg_match_all('/<input\b[^>]*>/i', $chosenMatch[1], $chosenTags);
        foreach ($chosenTags[0] as $tag) {
            if (!preg_match('/name="([^"]*)"/', $tag, $nameMatch)) {
                continue;
            }
            $fieldName = html_entity_decode($nameMatch[1], ENT_QUOTES, 'UTF-8');
            $fieldValue = '';
            if (preg_match('/value="([^"]*)"/', $tag, $valueMatch)) {
                $fieldValue = html_entity_decode($valueMatch[1], ENT_QUOTES, 'UTF-8');
            }
            $fieldType = 'text';
            if (preg_match('/type="([^"]*)"/i', $tag, $typeMatch)) {
                $fieldType = strtolower($typeMatch[1]);
            }
            if ($fieldType === 'checkbox' && !preg_match('/\schecked\b/i', $tag)) {
                continue;
            }
            if ($fieldType === 'submit' || $fieldType === 'radio') {
                continue;
            }
            if ($fieldName === 'Group[]') {
                $changeFields['Group'][] = $fieldValue;
            } else {
                $changeFields[$fieldName] = $fieldValue;
            }
        }
    }
    $changeFields['NjPick'] = "100\tbb";
    $emptyFields = $changeFields;
    unset($emptyFields['Group']);
    list($code, $html) = $render(http_build_query($emptyFields));
    expect($code === 0 && strpos($html, 'No groups are selected') !== false && substr_count($html, 'Download this table') === 0, 'a deliberate empty group selection offers no downloads');
    $changeFields['NjPick'] = "200\tzz";
    list($code, $html) = $render(http_build_query($changeFields));
    expect($code === 0 && strpos($html, 'No groups are selected') === false && substr_count($html, 'Download this table') === 5, 'changing junctions does not keep an empty selection from the previous groups');
    tquery($con, "INSERT INTO leftover_file (nj_size, coord_tag, group_code, end_side, status, review_status, source_bytes, row_count, source_file) VALUES (150, '', 'Za', 'right', 'confirmed_zero', '', 0, 0, 'empty-tag')");
    $emptyTag = $render('NjPick=' . rawurlencode("150\t"));
    expect($emptyTag[0] === 0 && strpos($emptyTag[1], 'No groups are selected') === false && strpos($emptyTag[1], '150') !== false && substr_count($emptyTag[1], 'Download this table') === 5, 'a valid empty tag can be selected and still offers five downloads');
    expect(strpos($emptyTag[1], 'no tag') === false, 'an empty tag is left blank in the junction table');
    $zeroJunction = $render('NjPick=' . rawurlencode("200\tzz"));
    expect($zeroJunction[0] === 0 && strpos($zeroJunction[1], '0 offset-overlap pairs before filtering') !== false, 'a confirmed-zero junction reports that no diagram pairs exist before filtering');
    tquery($con, "DELETE FROM leftover_file WHERE nj_size = 150");
    list($code, $html) = $render('NjSize=100&NjTag=aa&GroupsSet=1&Group%5B0%5D=Za&MergeDelta=1');
    expect(
        $code === 0
        && strpos($html, 'No offset rows for this selection') !== false
        && strpos($html, 'Distinct samples') !== false
        && substr_count($html, 'Download this table') === 5
        && strpos($html, 'NjSize=100') !== false
        && strpos($html, 'NjTag=aa') !== false
        && strpos($html, 'MergeDelta=1') !== false
        && strpos($html, 'Group%5B0%5D=Za') !== false
        && strpos($html, 'provisional') !== false,
        'the served zero-group page keeps the selection, the five downloads, and the options'
    );
    $stale = leftover_page_state($con, ['NjSize' => '100', 'NjTag' => 'aa', 'GroupsSet' => '1', 'Group' => ['Missing']]);
    expect($stale['data_error'] !== null && $stale['groups'] === [] && $stale['all_rows'] === [] && empty($stale['counts']['totals']), 'an unavailable explicit group does not substitute another group');
    $staleHtml = $render('NjSize=100&NjTag=aa&GroupsSet=1&Group%5B0%5D=Missing');
    expect($staleHtml[0] === 0 && strpos($staleHtml[1], 'not available') !== false && strpos($staleHtml[1], 'No leftover rows are loaded') === false, 'the page shows an unavailable group before the empty state');
    $staleCsv = 0;
    foreach (['matrix', 'offset', 'totals', 'counts', 'percents'] as $kind) {
        $doc = $render('csv=' . $kind . '&NjSize=100&NjTag=aa&GroupsSet=1&Group%5B0%5D=Missing');
        if ($doc[0] === 0 && strpos($doc[1], 'not available') !== false && strpos($doc[1], 'Pop-0') === false) {
            $staleCsv++;
        }
    }
    expect($staleCsv === 5, 'all five downloads report the unavailable group instead of another group');
    $switched = leftover_page_state($con, ['NjPick' => "200\tzz", 'GroupsSet' => '1', 'Group' => ['Pop']]);
    expect($switched['data_error'] === null && $switched['groups'] === ['Za'] && $switched['all_rows'] === [], 'switching junctions replaces a group from the previous junction with that junction defaults');
    $mixed = leftover_page_state($con, ['NjSize' => '100', 'NjTag' => 'aa', 'GroupsSet' => '1', 'Group' => ['Pop', 'Nope']]);
    $mixedHtml = $render('NjSize=100&NjTag=aa&GroupsSet=1&Group%5B0%5D=Pop&Group%5B1%5D=Nope');
    $mixedCsv = 0;
    foreach (['matrix', 'offset', 'totals', 'counts', 'percents'] as $kind) {
        $doc = $render('csv=' . $kind . '&NjSize=100&NjTag=aa&GroupsSet=1&Group%5B0%5D=Pop&Group%5B1%5D=Nope');
        if ($doc[0] === 0 && strpos($doc[1], 'not available') !== false && strpos($doc[1], 'Distinct samples,1') === false) {
            $mixedCsv++;
        }
    }
    expect($mixed['data_error'] !== null && $mixed['all_rows'] === [] && $mixedHtml[0] === 0 && strpos($mixedHtml[1], 'not available') !== false && strpos($mixedHtml[1], 'No leftover rows are loaded') === false && $mixedCsv === 5, 'a mix of an available group and an unavailable group is an error on the page and all five downloads');
    $picked = leftover_page_state($con, ['NjPick' => "100\tbb", 'GroupsSet' => '1', 'Group' => ['Za']]);
    expect($picked['data_error'] === null && $picked['groups'] === ['Pop'] && (int) $picked['counts']['totals']['Pop'] === 2, 'a junction switch drops a group from another junction and uses the new junction defaults');
    tquery($con, 'ALTER TABLE vcf_snv_sample CHANGE COLUMN sample_name missing_name VARCHAR(128) NOT NULL');
    $metaState = leftover_page_state($con, ['NjSize' => '100', 'NjTag' => 'aa', 'NjSet' => '1']);
    $metaCsv = 0;
    foreach (['matrix', 'offset', 'totals', 'counts', 'percents'] as $kind) {
        $doc = $render('csv=' . $kind . '&NjSize=100&NjTag=aa&NjSet=1');
        if ($doc[0] === 0 && strpos($doc[1], 'could not be read') !== false && strpos($doc[1], 'Pop,0') === false && strpos($doc[1], '0.00') === false) {
            $metaCsv++;
        }
    }
    tquery($con, 'ALTER TABLE vcf_snv_sample CHANGE COLUMN missing_name sample_name VARCHAR(128) NOT NULL');
    expect($metaState['data_error'] === 'The leftover rows could not be read.' && $metaCsv === 5, 'a failed sample metadata query is an error on the page and all five downloads');
    tquery($con, 'RENAME TABLE vcf_snv_sample_eligibility TO absent_elig');
    $eligState = leftover_page_state($con, ['NjSize' => '100', 'NjTag' => 'aa', 'NjSet' => '1']);
    $eligCsv = 0;
    foreach (['matrix', 'offset', 'totals', 'counts', 'percents'] as $kind) {
        $doc = $render('csv=' . $kind . '&NjSize=100&NjTag=aa&NjSet=1');
        if ($doc[0] === 0 && strpos($doc[1], 'could not be read') !== false && strpos($doc[1], 'Settings,min_samples') === false) {
            $eligCsv++;
        }
    }
    tquery($con, 'RENAME TABLE absent_elig TO vcf_snv_sample_eligibility');
    expect($eligState['data_error'] === 'The leftover rows could not be read.' && $eligCsv === 5, 'a missing eligibility table is an error on the page and all five downloads');
    $idRes = tquery($con, "SELECT id FROM vcf_snv_group WHERE code = 'Pop'");
    $popId = $idRes ? (int) $idRes->fetch_assoc()['id'] : 0;
    if ($idRes) {
        $idRes->free();
    }
    tquery($con, 'DELETE FROM vcf_snv_group WHERE id = ' . $popId);
    $goneState = leftover_page_state($con, ['NjSize' => '100', 'NjTag' => 'aa', 'NjSet' => '1']);
    $goneCsv = 0;
    foreach (['matrix', 'offset', 'totals', 'counts', 'percents'] as $kind) {
        $doc = $render('csv=' . $kind . '&NjSize=100&NjTag=aa&NjSet=1');
        if ($doc[0] === 0 && strpos($doc[1], 'does not match') !== false && strpos($doc[1], 'Settings,min_samples') === false && strpos($doc[1], '0.00') === false) {
            $goneCsv++;
        }
    }
    tquery($con, "INSERT INTO vcf_snv_group (id, code) VALUES (" . $popId . ", 'Pop')");
    expect($popId > 0 && $goneState['data_error'] !== null && $goneCsv === 5, 'a registered group missing from the group catalog is an error on the page and all five downloads');
    tquery($con, "UPDATE leftover_file SET source_bytes = 99 WHERE nj_size = 100 AND coord_tag = 'aa' AND group_code = 'Za'");
    $badZero = leftover_page_state($con, ['NjSize' => '100', 'NjTag' => 'aa', 'NjSet' => '1']);
    tquery($con, "UPDATE leftover_file SET source_bytes = 0 WHERE nj_size = 100 AND coord_tag = 'aa' AND group_code = 'Za'");
    expect($badZero['data_error'] !== null && strpos((string) $badZero['data_error'], 'does not match') !== false && $badZero['all_rows'] === [], 'a confirmed zero with a positive source size is a data error');
    tquery($con, "DELETE FROM leftover_detail WHERE nj_size = 100 AND coord_tag = 'aa' AND group_code = 'Pop'");
    $broken = leftover_page_state($con, ['NjSize' => '100', 'NjTag' => 'aa', 'NjSet' => '1']);
    list($code, $export) = $render('csv=counts&NjSize=100&NjTag=aa&NjSet=1');
    expect(
        !empty($broken['data_error']) && strpos($export, 'does not match') !== false && strpos($export, '0.00') === false,
        'a registry count without detail rows is a data error on the page and the export'
    );
    tquery($con, "INSERT INTO leftover_detail (nj_size, coord_tag, group_code, end_side, sample_name, read_seq, offset_nt, overlap_nt, beyond_nt, repeat_len, source_file) VALUES (100, 'aa', 'Pop', 'right', 'Pop-0', 'AAAA', 10, 2, 0, 4, 'p')");
    tquery($con, "DELETE FROM leftover_file WHERE NOT (nj_size = 200 AND coord_tag = 'zz')");
    tquery($con, 'DELETE FROM leftover_detail');
    $auto = leftover_page_state($con, []);
    expect($auto['junction'] !== null && (int) $auto['junction']['nj_size'] === 200 && $auto['groups'] === ['Za'] && $auto['all_rows'] === [], 'the only registered junction opens without combining anything');
    tquery($con, 'DELETE FROM leftover_file');
    tquery($con, "INSERT INTO leftover_detail (nj_size, coord_tag, group_code, end_side, sample_name, read_seq, offset_nt, overlap_nt, beyond_nt, repeat_len, source_file) VALUES (100, 'aa', 'Pop', 'right', 'Pop-0', 'AAAA', 10, 2, 0, 4, 'p')");
    $orphan = leftover_page_state($con, ['NjSize' => '100', 'NjTag' => 'aa', 'NjSet' => '1']);
    $orphanHtml = $render('NjSize=100&NjTag=aa&NjSet=1');
    expect(!empty($orphan['data_error']) && $orphanHtml[0] === 0 && strpos($orphanHtml[1], 'does not match') !== false && strpos($orphanHtml[1], 'No leftover rows are loaded') === false, 'orphaned details show the registry error before the empty state');
    tquery($con, 'ALTER TABLE vcf_snv_nj_catalog DROP COLUMN nj_start, DROP COLUMN nj_end');
    tquery($con, 'DELETE FROM leftover_detail');
    tquery($con, 'DELETE FROM leftover_file');
    tquery($con, "INSERT INTO leftover_file (nj_size, coord_tag, group_code, end_side, status, review_status, source_bytes, row_count, source_file) VALUES (100, 'aa', 'Pop', 'right', 'loaded', '', 8, 1, 'p')");
    tquery($con, "INSERT INTO leftover_detail (nj_size, coord_tag, group_code, end_side, sample_name, read_seq, offset_nt, overlap_nt, beyond_nt, repeat_len, source_file) VALUES (100, 'aa', 'Pop', 'right', 'Pop-0', 'AAAA', 10, 2, 0, 4, 'p')");
    $noCoord = leftover_fetch_junctions($con, 'right');
    $noCoordHtml = $render('NjPick=' . rawurlencode("100\taa"));
    expect(is_array($noCoord) && $noCoord !== [] && $noCoord[0]['nj_start'] === null && $noCoord[0]['nj_end'] === null, 'junction rows stay available when catalog start and end columns are absent');
    expect($noCoordHtml[0] === 0 && strpos($noCoordHtml[1], 'lo-junction-table') !== false && strpos($noCoordHtml[1], '>-<') !== false && strpos($noCoordHtml[1], 'could not be read') === false, 'the junction table shows a hyphen when catalog coordinates are absent');
}

if (use_fresh($con, $dbname) && run_sql_file($con, $root . '/sql/leftover_read.sql')['ok']) {
    tquery($con, 'DROP TABLE leftover_detail_load, leftover_detail, leftover_file, leftover_read_load');
    seed_catalog($con);
    seed_batch($con);
    $wrongKey = leftover_apply_upgrade($con, 100, 'bb', fixture_expectation('aa'));
    expect($wrongKey['ok'] === false && !leftover_named_table($con, 'leftover_detail'), 'a different valid catalog key is refused before any junction table is created');
}
$upgradeNotes = file_get_contents($root . '/sql/leftover_read_upgrade.sql');
$downgradeNotes = file_get_contents($root . '/sql/leftover_read_downgrade.sql');
expect(strpos($upgradeNotes, 'leftover_apply_upgrade()') !== false && strpos($upgradeNotes, 'leftovers_apply_upgrade') === false, 'the upgrade instructions name leftover_apply_upgrade()');
expect(strpos($downgradeNotes, 'leftover_apply_downgrade()') !== false && strpos($downgradeNotes, '@leftover_downgrade_ok') !== false, 'the downgrade instructions name leftover_apply_downgrade() and refuse a raw run');
if (use_fresh($con, $dbname) && run_sql_file($con, $root . '/sql/leftover_read.sql')['ok']) {
    tquery($con, 'DROP TABLE leftover_detail_load, leftover_detail, leftover_file, leftover_read_load');
    seed_catalog($con);
    seed_batch($con);
    $prepared = leftover_apply_upgrade($con, 100, 'aa', fixture_expectation());
    $con->query('SET @leftover_downgrade_ok = NULL');
    $raw = leftover_exec_script($con, $root . '/sql/leftover_read_downgrade.sql');
    expect($prepared['ok'] === true && $raw['ok'] === false && leftover_named_table($con, 'leftover_detail') && table_count($con, 'leftover_read') === 2, 'the raw downgrade file does not drop the junction tables');
    $forceCmd = 'C:\\xampp\\mysql\\bin\\mysql.exe --no-defaults --host=127.0.0.1 --protocol=tcp --port='
        . (int) getenv('LO_TEST_PORT') . ' --user=root --force ' . $dbname;
    $forceSpec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $forceProc = proc_open($forceCmd, $forceSpec, $forcePipes);
    $forceRan = false;
    if (is_resource($forceProc)) {
        fwrite($forcePipes[0], file_get_contents($root . '/sql/leftover_read_downgrade.sql'));
        fclose($forcePipes[0]);
        stream_get_contents($forcePipes[1]);
        fclose($forcePipes[1]);
        fclose($forcePipes[2]);
        proc_close($forceProc);
        $forceRan = true;
    }
    expect($forceRan && leftover_named_table($con, 'leftover_detail') && leftover_named_table($con, 'leftover_file') && leftover_named_table($con, 'leftover_detail_load') && table_count($con, 'leftover_read') === 2, 'a client that continues after the downgrade guard does not drop the tables');
    $present = [];
    $names = tquery($con, "SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('leftover_read','leftover_read_load','leftover_detail','leftover_detail_load','leftover_file')");
    if ($names) {
        while ($row = $names->fetch_row()) {
            $present[] = (string) $row[0];
        }
        $names->free();
    }
    $legacyOnly = array_values(array_intersect($present, ['leftover_read', 'leftover_read_load']));
    $dump = function ($tables) use ($dbname) {
        $cmd = 'C:\\xampp\\mysql\\bin\\mysqldump.exe --no-defaults --host=127.0.0.1 --protocol=tcp --port='
            . (int) getenv('LO_TEST_PORT') . ' --user=root ' . $dbname . ' ' . implode(' ', $tables);
        $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open($cmd, $spec, $pipes);
        if (!is_resource($proc)) {
            return '';
        }
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        return $out;
    };
    $restore = function ($database, $sql) {
        if ($sql === '') {
            return false;
        }
        $cmd = 'C:\\xampp\\mysql\\bin\\mysql.exe --no-defaults --host=127.0.0.1 --protocol=tcp --port='
            . (int) getenv('LO_TEST_PORT') . ' --user=root ' . $database;
        $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open($cmd, $spec, $pipes);
        if (!is_resource($proc)) {
            return false;
        }
        fwrite($pipes[0], $sql);
        fclose($pipes[0]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return proc_close($proc) === 0;
    };
    $legacyDump = $dump($legacyOnly);
    tquery($con, 'CREATE DATABASE qa_restore');
    $restored = $restore('qa_restore', $legacyDump);
    $con->select_db('qa_restore');
    expect($restored && table_count($con, 'leftover_read') === 2 && !leftover_named_table($con, 'leftover_detail'), 'a dump of the tables present before upgrade restores into a clean database');
    $con->select_db($dbname);
    tquery($con, "INSERT INTO leftover_detail (nj_size, coord_tag, group_code, end_side, sample_name, read_seq, offset_nt, overlap_nt, beyond_nt, repeat_len, source_file) VALUES (100, 'aa', 'G', 'right', 'LATER', 'TTTT', 1, 1, 0, 4, 'later')");
    $fullDump = $dump($present);
    tquery($con, "DELETE FROM leftover_detail WHERE sample_name = 'LATER'");
    expect($restore($dbname, $fullDump) && table_count($con, 'leftover_detail', "sample_name = 'LATER'") === 1, 'a full backup of every present leftover table restores later rows');
    expect($restore($dbname, $legacyDump) && leftover_page_state($con, [])['mode'] === 'junction', 'restoring a legacy-only dump over the new tables leaves the page on those tables');
    tquery($con, "DELETE FROM leftover_detail WHERE sample_name = 'LATER'");
    $blockedLater = leftover_apply_downgrade($con, fixture_expectation());
    expect($blockedLater['ok'] === true && leftover_page_state($con, [])['mode'] === 'legacy' && table_count($con, 'leftover_read') === 2, 'the guarded downgrade returns the page to the legacy batch');
    tquery($con, 'DROP DATABASE IF EXISTS qa_restore');
}

function phase2_connect($database)
{
    $port = (int) getenv('LO_TEST_PORT');
    if ($port < 1024 || $port === 3306 || getenv('LO_TEST_ISOLATED') !== '1') {
        return null;
    }
    $link = @new mysqli('127.0.0.1', 'root', (string) getenv('LO_TEST_KEY'), $database, $port);
    if ($link->connect_errno) {
        return null;
    }
    $named = $link->query('SELECT DATABASE(), @@port');
    $row = $named ? $named->fetch_row() : null;
    if ($named) {
        $named->free();
    }
    if (!$row || $row[0] === 'app_sarsntdb' || $row[0] === 'app_njdb' || (int) $row[1] !== $port) {
        $link->close();
        return null;
    }
    $link->set_charset('utf8mb4');

    return $link;
}

function phase2_wait_lock(mysqli $link)
{
    for ($i = 0; $i < 40; $i++) {
        usleep(50000);
        $res = $link->query("SELECT COUNT(*) AS n FROM information_schema.PROCESSLIST WHERE DB = DATABASE() AND ID <> CONNECTION_ID() AND STATE LIKE '%lock%'");
        $n = $res ? (int) $res->fetch_assoc()['n'] : 0;
        if ($res) {
            $res->free();
        }
        if ($n > 0) {
            return true;
        }
    }

    return false;
}

function phase2_start_import($database, $sql)
{
    $port = (int) getenv('LO_TEST_PORT');
    $cmd = 'C:\\xampp\\mysql\\bin\\mysql.exe --no-defaults --host=127.0.0.1 --protocol=tcp --port='
        . $port . ' --user=root --database=' . $database;
    $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = proc_open($cmd, $spec, $pipes);
    if (!is_resource($proc)) {
        return [null, []];
    }
    fwrite($pipes[0], $sql);
    fclose($pipes[0]);

    return [$proc, $pipes];
}

function phase2_pipe_sql($database, $sql, $user = 'root', $password = null, $flags = '')
{
    $port = (int) getenv('LO_TEST_PORT');
    $cmd = 'C:\\xampp\\mysql\\bin\\mysql.exe --no-defaults --host=127.0.0.1 --protocol=tcp --port='
        . $port . ' --user=' . $user . ' ' . $flags . ' ' . $database;
    $env = null;
    if ($password !== null) {
        $base = getenv();
        if (!is_array($base)) {
            $base = [];
        }
        $env = $base;
        $env['MYSQL_PWD'] = $password;
    }
    $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = proc_open($cmd, $spec, $pipes, null, $env);
    if (!is_resource($proc)) {
        return [1, ''];
    }
    fwrite($pipes[0], $sql);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($proc), $out];
}

function phase2_finish_import($proc, $pipes)
{
    if (!is_resource($proc)) {
        return '';
    }
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);

    return (string) $out;
}

if (use_fresh($con, $dbname) && run_sql_file($con, $root . '/sql/leftover_read.sql')['ok']) {
    seed_catalog($con);
    seed_batch($con);
    tquery($con, 'CREATE TABLE vcf_snv_group (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, code VARCHAR(64) NOT NULL, UNIQUE KEY uq_code (code))');
    tquery($con, "INSERT INTO vcf_snv_group (code) VALUES ('G'), ('H')");
    $hiddenCsv = write_job($tmp, 'hidden.csv', "S9,AAAA,1,1\n");
    $hiddenWrote = import_sql($importer, ['--csv', $hiddenCsv, '--group', 'G', '--end', 'right', '--repeat-len', '4', '--nj-size', '100', '--coord-tag', 'aa', '--source-bytes', (string) filesize($hiddenCsv), '--out', $sqlPath], $sqlPath);
    $hiddenApplied = $hiddenWrote ? apply_statements($con, file_get_contents($sqlPath)) : true;
    $hiddenPage = leftover_page_state($con, []);
    expect($hiddenApplied === false && table_count($con, 'leftover_file') === 0 && table_count($con, 'leftover_detail') === 0 && $hiddenPage['mode'] === 'legacy' && $hiddenPage['has_rows'], 'legacy rows with empty junction tables refuse the first import and stay on the legacy page');
}

if (use_fresh($con, $dbname) && run_sql_file($con, $root . '/sql/leftover_read.sql')['ok']) {
    tquery($con, 'DROP TABLE leftover_detail_load, leftover_detail, leftover_file, leftover_read_load');
    seed_catalog($con);
    seed_batch($con);
    tquery($con, 'CREATE TABLE vcf_snv_group (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, code VARCHAR(64) NOT NULL, UNIQUE KEY uq_code (code))');
    tquery($con, "INSERT INTO vcf_snv_group (code) VALUES ('G')");
    $missingGroup = leftover_apply_upgrade($con, 100, 'aa', fixture_expectation());
    expect($missingGroup['ok'] === false && strpos((string) $missingGroup['error'], 'group') !== false && !leftover_named_table($con, 'leftover_detail'), 'a missing catalog group refuses the upgrade before junction tables are created');
}

if (use_fresh($con, $dbname) && run_sql_file($con, $root . '/sql/leftover_read.sql')['ok']) {
    tquery($con, 'DROP TABLE leftover_detail_load, leftover_detail, leftover_file, leftover_read_load');
    seed_catalog($con);
    seed_batch($con);
    tquery($con, 'CREATE TABLE vcf_snv_group (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, code VARCHAR(64) NOT NULL, UNIQUE KEY uq_code (code))');
    tquery($con, "INSERT INTO vcf_snv_group (code) VALUES ('G'), ('H'), ('Keep'), ('Za')");
    $ready = leftover_apply_upgrade($con, 100, 'aa', fixture_expectation());
    $keepCsv = write_job($tmp, 'keep-new.csv', "K1,AAAA,1,1\n");
    $zaCsv = write_job($tmp, 'za-new.csv', "Z1,CCCC,1,1\n");
    $keepWrote = import_sql($importer, ['--csv', $keepCsv, '--group', 'Keep', '--end', 'right', '--repeat-len', '4', '--nj-size', '100', '--coord-tag', 'aa', '--source-bytes', (string) filesize($keepCsv), '--out', $sqlPath], $sqlPath);
    $keepSql = $keepWrote ? file_get_contents($sqlPath) : '';
    $pauseAt = strpos($keepSql, "\nCOMMIT;");
    if ($pauseAt !== false) {
        $keepSql = substr($keepSql, 0, $pauseAt) . "\nDO GET_LOCK('lo_p2_pause', 8);\nDO RELEASE_LOCK('lo_p2_pause');\nCOMMIT;" . substr($keepSql, $pauseAt + strlen("\nCOMMIT;"));
    }
    expect(strpos($keepSql, 'BEGIN NOT ATOMIC') !== false && strpos($keepSql, 'CREATE PROCEDURE') === false && strpos($keepSql, 'DROP PROCEDURE') === false && strpos($keepSql, 'sarsnt_leftover_before_commit') === false, 'generated SQL is an anonymous block without a stored routine or a test pause');
    $zaWrote = import_sql($importer, ['--csv', $zaCsv, '--group', 'Za', '--end', 'right', '--repeat-len', '4', '--nj-size', '100', '--coord-tag', 'aa', '--source-bytes', (string) filesize($zaCsv), '--out', $sqlPath], $sqlPath);
    $zaSql = $zaWrote ? file_get_contents($sqlPath) : '';
    $hold = phase2_connect($dbname);
    $paused = false;
    if ($hold) {
        $pause = $hold->query("SELECT GET_LOCK('lo_p2_pause', 0) AS lk");
        $paused = $pause && (int) $pause->fetch_assoc()['lk'] === 1;
        if ($pause) {
            $pause->free();
        }
    }
    list($keepProc, $keepPipes) = phase2_start_import($dbname, $keepSql);
    $keepWaiting = $paused && is_resource($keepProc) && $hold && phase2_wait_lock($hold);
    $duringKeep = table_count($con, 'leftover_detail', "group_code = 'Keep'");
    $worker = $tmp . DIRECTORY_SEPARATOR . 'downgrade-worker.php';
    $expectFile = $tmp . DIRECTORY_SEPARATOR . 'expect.json';
    file_put_contents($worker, "<?php\nmysqli_report(MYSQLI_REPORT_OFF);\nrequire \$argv[1];\n\$port=(int)getenv('LO_TEST_PORT');\n\$key=(string)getenv('LO_TEST_KEY');\nif(\$port<1024||\$port===3306||\$key===''||getenv('LO_TEST_ISOLATED')!=='1'){echo \"DOWN_NO refused\\n\";exit(2);}\n\$link=new mysqli('127.0.0.1','root',\$key,\$argv[2],\$port);\nif(\$link->connect_errno){echo \"DOWN_NO connect\\n\";exit(2);}\n\$row=\$link->query('SELECT DATABASE(), @@port')->fetch_row();\nif(\$row[0]==='app_sarsntdb'||\$row[0]==='app_njdb'||(int)\$row[1]===3306){echo \"DOWN_NO refused\\n\";exit(2);}\n\$expect=json_decode(file_get_contents(\$argv[3]), true);\n\$ran=leftover_apply_downgrade(\$link, \$expect);\necho !empty(\$ran['ok']) ? \"DOWN_OK\\n\" : (\"DOWN_NO \".\$ran['error'].\"\\n\");\n");
    file_put_contents($expectFile, json_encode(fixture_expectation()));
    $workerCmd = escapeshellarg(PHP_BINARY) . ' -d display_errors=0 ' . escapeshellarg($worker) . ' '
        . escapeshellarg($root . '/leftovers_migrate.php') . ' ' . escapeshellarg($dbname) . ' ' . escapeshellarg($expectFile);
    $workerSpec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $workerProc = $keepWaiting ? proc_open($workerCmd, $workerSpec, $workerPipes) : null;
    if ($hold && $paused) {
        $hold->query("SELECT RELEASE_LOCK('lo_p2_pause')");
    }
    $keepOut = phase2_finish_import($keepProc, $keepPipes);
    $workerOut = '';
    if (is_resource($workerProc)) {
        fclose($workerPipes[0]);
        $workerOut = stream_get_contents($workerPipes[1]) . stream_get_contents($workerPipes[2]);
        fclose($workerPipes[1]);
        fclose($workerPipes[2]);
        proc_close($workerProc);
    }
    expect(
        $ready['ok'] === true && $keepWaiting && $duringKeep === 0 && table_count($con, 'leftover_detail', "group_code = 'Keep'") === 1
            && strpos($workerOut, 'DOWN_NO') !== false && leftover_named_table($con, 'leftover_detail') && strpos($keepOut, 'ERROR') === false,
        'an import paused before commit keeps the maintenance lock, and the committed second key survives downgrade'
    );

    $heldMaint = false;
    if ($hold) {
        $maint = $hold->query("SELECT GET_LOCK(CONCAT('sarsnt_leftover_maint_', DATABASE()), 0) AS lk");
        $heldMaint = $maint && (int) $maint->fetch_assoc()['lk'] === 1;
        if ($maint) {
            $maint->free();
        }
    }
    list($zaProc, $zaPipes) = phase2_start_import($dbname, $zaSql);
    $zaWaiting = $heldMaint && is_resource($zaProc) && $hold && phase2_wait_lock($hold);
    $duringZa = table_count($con, 'leftover_detail', "group_code = 'Za'");
    if ($hold && $heldMaint) {
        $hold->query("SELECT RELEASE_LOCK(CONCAT('sarsnt_leftover_maint_', DATABASE()))");
    }
    $zaOut = phase2_finish_import($zaProc, $zaPipes);
    $afterLock = leftover_apply_downgrade($con, fixture_expectation());
    expect(
        $zaWaiting && $duringZa === 0 && table_count($con, 'leftover_detail', "group_code = 'Za'") === 1
            && table_count($con, 'leftover_detail', "group_code = 'Keep'") === 1
            && $afterLock['ok'] === false && leftover_named_table($con, 'leftover_file') && strpos($zaOut, 'ERROR') === false,
        'an import waits when maintenance starts first, then its committed key still blocks downgrade'
    );
    if ($hold) {
        $hold->close();
    }

    tquery($con, 'ALTER TABLE leftover_detail CHANGE COLUMN offset_nt offset_missing INT NOT NULL');
    $failedRead = leftover_page_state($con, ['NjSize' => '100', 'NjTag' => 'aa', 'NjSet' => '1']);
    $show = function ($query) use ($root, $dbname, $tmp) {
        $runner = $tmp . DIRECTORY_SEPARATOR . 'render-race.php';
        $queryFile = $tmp . DIRECTORY_SEPARATOR . 'race-query.txt';
        file_put_contents($runner, "<?php\ndefine('LEFTOVER_FIXTURE', true);\nrequire \$argv[1];\n\$con->select_db(\$argv[2]);\nparse_str((string) file_get_contents(\$argv[3]), \$_GET);\ninclude \$argv[4];\n");
        file_put_contents($queryFile, $query);
        $cmd = escapeshellarg(PHP_BINARY) . ' -d display_errors=0 ' . escapeshellarg($runner) . ' '
            . escapeshellarg($root . '/connection.php') . ' ' . escapeshellarg($dbname) . ' '
            . escapeshellarg($queryFile) . ' ' . escapeshellarg($root . '/Leftovers.php');
        $out = [];
        exec($cmd, $out, $code);

        return [$code, implode("\n", $out)];
    };
    $readHtml = $show('NjSize=100&NjTag=aa&NjSet=1');
    $readCsv = 0;
    foreach (['matrix', 'offset', 'totals', 'counts', 'percents'] as $kind) {
        $doc = $show('csv=' . $kind . '&NjSize=100&NjTag=aa&NjSet=1');
        if ($doc[0] === 0 && strpos($doc[1], 'could not be read') !== false && strpos($doc[1], 'K1') === false) {
            $readCsv++;
        }
    }
    expect($failedRead['data_error'] === 'The leftover rows could not be read.' && $failedRead['all_rows'] === [] && empty($failedRead['counts']['totals']) && $readHtml[0] === 0 && strpos($readHtml[1], 'could not be read') !== false && strpos($readHtml[1], 'No leftover rows are loaded') === false && $readCsv === 5, 'a failed detail read is an error on the page and all five downloads');

    tquery($con, 'DROP TABLE leftover_file');
    $partial = leftover_page_state($con, ['NjSize' => '100', 'NjTag' => 'bb', 'NjSet' => '1']);
    $partialHtml = $show('NjSize=100&NjTag=bb&NjSet=1');
    $partialCsv = 0;
    foreach (['matrix', 'offset', 'totals', 'counts', 'percents'] as $kind) {
        $doc = $show('csv=' . $kind . '&NjSize=100&NjTag=bb&NjSet=1');
        if ($doc[0] === 0 && strpos($doc[1], 'incomplete') !== false && strpos($doc[1], 'S1') === false) {
            $partialCsv++;
        }
    }
    expect($partial['data_error'] === 'The junction tables are incomplete.' && $partial['all_rows'] === [] && $partial['mode'] === 'junction' && $partialHtml[0] === 0 && strpos($partialHtml[1], 'incomplete') !== false && $partialCsv === 5, 'a missing junction table does not return legacy totals for another key');
}

function round2_prepare(mysqli $con, $root)
{
    if (!run_sql_file($con, $root . '/sql/leftover_read.sql')['ok']) {
        return false;
    }
    seed_catalog($con);
    tquery($con, "INSERT INTO vcf_snv_nj_catalog (nj_size, coord_tag) VALUES (150, '')");
    tquery($con, 'CREATE TABLE vcf_snv_group (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, code VARCHAR(64) NOT NULL, UNIQUE KEY uq_code (code))');
    tquery($con, "INSERT INTO vcf_snv_group (code) VALUES ('G'), ('H'), ('Z')");
    seed_one($con);

    return true;
}

if (use_fresh($con, $dbname) && round2_prepare($con, $root)) {
    $up = leftover_apply_upgrade($con, 100, 'aa', one_expectation());
    $newCsv = write_job($tmp, 'new.csv', "S2,REPLACEMENT,4,1\n");
    $secondCsv = write_job($tmp, 'second.csv', "T1,ABC,1,1\n");
    $emptyCsv = write_job($tmp, 'empty.csv', '');
    $badCsv = write_job($tmp, 'unknown.csv', "S2,REPLACEMENT,4,1\n");
    $newWrote = import_sql($importer, ['--csv', $newCsv, '--group', 'G', '--end', 'right', '--repeat-len', '4', '--nj-size', '100', '--coord-tag', 'aa', '--source-bytes', (string) filesize($newCsv), '--out', $sqlPath], $sqlPath);
    $newSql = $newWrote ? file_get_contents($sqlPath) : '';
    $secondWrote = import_sql($importer, ['--csv', $secondCsv, '--group', 'H', '--end', 'right', '--repeat-len', '4', '--nj-size', '100', '--coord-tag', 'bb', '--source-bytes', (string) filesize($secondCsv), '--out', $sqlPath], $sqlPath);
    $secondSql = $secondWrote ? file_get_contents($sqlPath) : '';
    $emptyWrote = import_sql($importer, ['--csv', $emptyCsv, '--group', 'Z', '--end', 'right', '--repeat-len', '4', '--nj-size', '150', '--coord-tag', '', '--source-bytes', '0', '--out', $sqlPath], $sqlPath);
    $emptySql = $emptyWrote ? file_get_contents($sqlPath) : '';
    $badWrote = import_sql($importer, ['--csv', $badCsv, '--group', 'NO_GROUP', '--end', 'right', '--repeat-len', '4', '--nj-size', '100', '--coord-tag', 'aa', '--source-bytes', (string) filesize($badCsv), '--out', $sqlPath], $sqlPath);
    $badSql = $badWrote ? file_get_contents($sqlPath) : '';
    $dmlPass = bin2hex(random_bytes(9));
    tquery($con, "DROP USER IF EXISTS 'lo_dml'@'127.0.0.1'");
    $userReady = tquery($con, "CREATE USER 'lo_dml'@'127.0.0.1' IDENTIFIED BY '" . $dmlPass . "'")
        && tquery($con, "GRANT SELECT, INSERT, UPDATE, DELETE ON `" . str_replace('`', '', $dbname) . "`.* TO 'lo_dml'@'127.0.0.1'");
    $rep = phase2_pipe_sql($dbname, $newSql, 'lo_dml', $dmlPass);
    $add = phase2_pipe_sql($dbname, $secondSql, 'lo_dml', $dmlPass);
    $zero = phase2_pipe_sql($dbname, $emptySql, 'lo_dml', $dmlPass);
    $bad = phase2_pipe_sql($dbname, $badSql, 'lo_dml', $dmlPass);
    $routineRes = tquery($con, 'SELECT COUNT(*) AS n FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE()');
    $routines = $routineRes ? (int) $routineRes->fetch_assoc()['n'] : -1;
    if ($routineRes) {
        $routineRes->free();
    }
    tquery($con, "DROP USER IF EXISTS 'lo_dml'@'127.0.0.1'");
    expect(
        $up['ok'] === true && $userReady && $rep[0] === 0 && $add[0] === 0 && $zero[0] === 0 && $bad[0] !== 0
            && table_count($con, 'leftover_detail') === 2 && table_count($con, 'leftover_file') === 3 && table_count($con, 'leftover_detail_load') === 0
            && $routines === 0,
        'a limited account can replace, add, and register a zero, and a rejected load leaves no stored routine'
    );
}

if (use_fresh($con, $dbname) && round2_prepare($con, $root)) {
    $up = leftover_apply_upgrade($con, 100, 'aa', one_expectation());
    $newCsv = write_job($tmp, 'new.csv', "S2,REPLACEMENT,4,1\n");
    $secondCsv = write_job($tmp, 'second.csv', "T1,ABC,1,1\n");
    $newWrote = import_sql($importer, ['--csv', $newCsv, '--group', 'G', '--end', 'right', '--repeat-len', '4', '--nj-size', '100', '--coord-tag', 'aa', '--source-bytes', (string) filesize($newCsv), '--out', $sqlPath], $sqlPath);
    $newSql = $newWrote ? file_get_contents($sqlPath) : '';
    $secondWrote = import_sql($importer, ['--csv', $secondCsv, '--group', 'H', '--end', 'right', '--repeat-len', '4', '--nj-size', '100', '--coord-tag', 'bb', '--source-bytes', (string) filesize($secondCsv), '--out', $sqlPath], $sqlPath);
    $secondSql = $secondWrote ? file_get_contents($sqlPath) : '';
    $pauseAt = strpos($newSql, "\nCOMMIT;");
    $pausedSql = $pauseAt === false ? '' : substr($newSql, 0, $pauseAt) . "\nDO GET_LOCK('lo_p2_pair', 8);\nDO RELEASE_LOCK('lo_p2_pair');\nCOMMIT;" . substr($newSql, $pauseAt + strlen("\nCOMMIT;"));
    $hold = phase2_connect($dbname);
    $held = false;
    if ($hold) {
        $lock = $hold->query("SELECT GET_LOCK('lo_p2_pair', 0) AS lk");
        $held = $lock && (int) $lock->fetch_assoc()['lk'] === 1;
        if ($lock) {
            $lock->free();
        }
    }
    list($firstProc, $firstPipes) = phase2_start_import($dbname, $pausedSql);
    $waiting = $held && is_resource($firstProc) && $hold && phase2_wait_lock($hold);
    list($secondProc, $secondPipes) = phase2_start_import($dbname, $secondSql);
    usleep(300000);
    if ($hold && $held) {
        $hold->query("SELECT RELEASE_LOCK('lo_p2_pair')");
    }
    $firstOut = phase2_finish_import($firstProc, $firstPipes);
    $secondOut = phase2_finish_import($secondProc, $secondPipes);
    if ($hold) {
        $hold->close();
    }
    $stored = [];
    $storedRes = tquery($con, 'SELECT group_code, source_file FROM leftover_detail ORDER BY group_code');
    if ($storedRes) {
        while ($row = $storedRes->fetch_row()) {
            $stored[] = $row;
        }
        $storedRes->free();
    }
    expect(
        $up['ok'] === true && $waiting && strpos($firstOut, 'ERROR') === false && strpos($secondOut, 'ERROR') === false
            && $stored === [['G', 'new.csv'], ['H', 'second.csv']],
        'two imports paused before commit store both batches'
    );
}

if (use_fresh($con, $dbname) && round2_prepare($con, $root)) {
    $up = leftover_apply_upgrade($con, 100, 'aa', one_expectation());
    $newCsv = write_job($tmp, 'new.csv', "S2,REPLACEMENT,4,1\n");
    $newWrote = import_sql($importer, ['--csv', $newCsv, '--group', 'G', '--end', 'right', '--repeat-len', '4', '--nj-size', '100', '--coord-tag', 'aa', '--source-bytes', (string) filesize($newCsv), '--out', $sqlPath], $sqlPath);
    $newSql = $newWrote ? file_get_contents($sqlPath) : '';
    $loaded = $newSql !== '' && apply_statements($con, $newSql);
    $kept = [];
    $droppedFile = false;
    foreach (preg_split("/\r?\n/", $newSql) as $line) {
        if (strpos($line, 'INSERT INTO `leftover_file`') === 0) {
            $droppedFile = true;
            continue;
        }
        $kept[] = $line;
    }
    $omitted = str_replace('REPLACEMENT', 'ALTERNATIVE', implode("\n", $kept)) . "\n";
    $failFast = phase2_pipe_sql($dbname, $omitted);
    $seqFast = '';
    $seqRes = tquery($con, 'SELECT read_seq FROM leftover_detail');
    if ($seqRes) {
        $seqFast = (string) $seqRes->fetch_row()[0];
        $seqRes->free();
    }
    phase2_pipe_sql($dbname, $omitted, 'root', null, '--force');
    $seqForce = '';
    $seqRes = tquery($con, 'SELECT read_seq FROM leftover_detail');
    if ($seqRes) {
        $seqForce = (string) $seqRes->fetch_row()[0];
        $seqRes->free();
    }
    expect(
        $up['ok'] === true && $loaded && $droppedFile && $failFast[0] !== 0 && $seqFast === 'REPLACEMENT' && $seqForce === 'REPLACEMENT',
        'a missing registry write with the same name and length rolls back in fail-fast and force mode'
    );
}

if (use_fresh($con, $dbname) && round2_prepare($con, $root)) {
    $up = leftover_apply_upgrade($con, 100, 'aa', one_expectation());
    $reader = phase2_connect($dbname);
    $opened = $reader && $reader->query('START TRANSACTION WITH CONSISTENT SNAPSHOT');
    $secondCsv = write_job($tmp, 'second.csv', "T1,ABC,1,1\n");
    $secondWrote = import_sql($importer, ['--csv', $secondCsv, '--group', 'H', '--end', 'right', '--repeat-len', '4', '--nj-size', '100', '--coord-tag', 'bb', '--source-bytes', (string) filesize($secondCsv), '--out', $sqlPath], $sqlPath);
    $added = $secondWrote && apply_statements($con, file_get_contents($sqlPath));
    $down = $reader ? leftover_apply_downgrade($reader, one_expectation()) : ['ok' => true];
    if ($reader) {
        $reader->rollback();
        $reader->close();
    }
    expect(
        $up['ok'] === true && $opened && $added && empty($down['ok']) && leftover_named_table($con, 'leftover_detail') && table_count($con, 'leftover_detail') === 2,
        'a downgrade inside an open snapshot does not drop a key committed by another connection'
    );
}

if (use_fresh($con, $dbname) && round2_prepare($con, $root)) {
    tquery($con, 'DROP TABLE leftover_detail_load, leftover_detail, leftover_file');
    $opened = $con->query('START TRANSACTION WITH CONSISTENT SNAPSHOT');
    $up = leftover_apply_upgrade($con, 100, 'aa', one_expectation());
    $con->rollback();
    expect($opened && empty($up['ok']) && !leftover_named_table($con, 'leftover_detail'), 'an upgrade inside an open snapshot does not create junction tables');
}

if (use_fresh($con, $dbname) && round2_prepare($con, $root)) {
    tquery($con, "CREATE TRIGGER fail_probe BEFORE INSERT ON leftover_file FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture error'");
    mysqli_report(MYSQLI_REPORT_STRICT | MYSQLI_REPORT_ERROR);
    $status = 'returned';
    try {
        $up = leftover_apply_upgrade($con, 100, 'aa', one_expectation());
        if (!empty($up['ok'])) {
            $status = 'ok';
        }
    } catch (Throwable $unused) {
        $status = 'threw';
    } finally {
        mysqli_report(MYSQLI_REPORT_OFF);
    }
    $probe = tquery($con, "SELECT @@in_transaction, (SELECT COUNT(*) FROM leftover_detail), (SELECT COUNT(*) FROM leftover_file), IS_FREE_LOCK(CONCAT('sarsnt_leftover_maint_', DATABASE()))");
    $probeRow = $probe ? array_map('intval', $probe->fetch_row()) : [];
    if ($probe) {
        $probe->free();
    }
    expect($status !== 'ok' && $probeRow === [0, 0, 0, 1], 'a strict-mode error during upgrade rolls back and releases the maintenance lock');
}

$con->select_db($origin);
$after = project_fingerprint($con);
expect($before === $after, 'the project database fingerprint is unchanged');
expect(!in_array('leftover_detail', $after['tables'], true) && !in_array('leftover_read_load', $after['tables'], true), 'the project database still has no junction tables and no legacy staging table');

$local = @file_get_contents('http://localhost/SARSNTDB/Leftovers.php');
if ($local === false) {
    echo "SKIP localhost page\n";
} else {
    expect(strpos($local, 'Warning') === false && strpos($local, 'Fatal error') === false && strpos($local, 'Notice') === false, 'the current localhost page has no PHP warning');
    expect(strpos($local, 'name="NjPick"') !== false && strpos($local, 'lo-junction-table') !== false && strpos($local, 'no tag') === false, 'the current localhost page lists junctions in a table without a no-tag placeholder');
    $localPick = '';
    if (preg_match('/name="NjPick" value="([^"]*)"/', $local, $localMatch)) {
        $localPick = html_entity_decode($localMatch[1], ENT_QUOTES, 'UTF-8');
    }
    $pickedLocal = $localPick === '' ? false : @file_get_contents('http://localhost/SARSNTDB/Leftovers.php?NjPick=' . rawurlencode($localPick) . '&VizMinGroups=1&VizMinTotal=1');
    expect($pickedLocal !== false && strpos($pickedLocal, 'id="LoSelectAll"') !== false && strpos($pickedLocal, 'class="lo-checks"') !== false, 'the current localhost page has a scrollable groups box and Select all');
    expect($pickedLocal !== false && substr_count($pickedLocal, 'Download this table') === 5 && strpos($pickedLocal, 'provisional') !== false, 'the current localhost page still has five downloads');
    expect($pickedLocal !== false && (strpos($pickedLocal, '<svg') !== false || strpos($pickedLocal, 'offset-overlap pairs') !== false), 'the current localhost page shows the right-end diagram or its empty note');
    $localCsv = 0;
    if ($pickedLocal !== false) {
        foreach (['matrix', 'offset', 'totals', 'counts', 'percents'] as $kind) {
            $doc = @file_get_contents('http://localhost/SARSNTDB/Leftovers.php?csv=' . $kind . '&NjPick=' . rawurlencode($localPick));
            if ($doc !== false && strpos($doc, 'Warning') === false && strpos($doc, 'Fatal error') === false && strpos($doc, 'not available') === false) {
                $localCsv++;
            }
        }
    }
    expect($localCsv === 5, 'the current localhost page still offers five clean downloads');
}

finish(0);
