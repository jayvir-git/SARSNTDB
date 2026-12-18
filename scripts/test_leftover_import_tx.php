<?php
/**
 * Apply synthetic importer SQL on disposable probe tables.
 * Does not read or write leftover_read, leftover_detail, or leftover_file.
 * Skips when MySQL is down.
 */
require_once dirname(__DIR__) . '/connection.php';
require_once dirname(__DIR__) . '/leftovers_migrate.php';

if (!isset($con) || !($con instanceof mysqli) || $con->connect_errno) {
    echo "REFUSE database test has no connection\n";
    exit(2);
}
leftover_test_require_isolation($con);
$con->query('SET SESSION innodb_lock_wait_timeout = 2');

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

$probe = 'lo_tx_' . getmypid();
$probeLoad = $probe . '_load';
$probeFile = $probe . '_file';
register_shutdown_function(function () use ($con, $probe, $probeLoad, $probeFile) {
    if (!isset($con) || !($con instanceof mysqli) || $con->connect_errno) {
        return;
    }
    $named = $con->query('SELECT DATABASE()');
    $db = $named ? (string) $named->fetch_row()[0] : '';
    if ($named) {
        $named->free();
    }
    if ($db !== 'qa_only') {
        return;
    }
    $con->query('DROP TABLE IF EXISTS `' . $probeLoad . '`');
    $con->query('DROP TABLE IF EXISTS `' . $probeFile . '`');
    $con->query('DROP TABLE IF EXISTS `' . $probe . '`');
    foreach (['leftover_detail_load', 'leftover_detail', 'leftover_file', 'vcf_snv_nj_catalog', 'vcf_snv_group'] as $name) {
        $con->query('DROP TABLE IF EXISTS `' . $name . '`');
    }
});
$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'leftover-tx-' . getmypid();
if (!is_dir($tmp)) {
    mkdir($tmp);
}
$csv = $tmp . DIRECTORY_SEPARATOR . 'batch.csv';
$out = $tmp . DIRECTORY_SEPARATOR . 'rows.sql';
file_put_contents($csv, "S1,AAAA,10,2\nS1,AAAA,10,2\nS2,CCCC,10,3\n");
$bytes = (string) filesize($csv);
$cmd = 'python ' . escapeshellarg(dirname(__FILE__) . DIRECTORY_SEPARATOR . 'import_leftovers.py')
    . ' --csv ' . escapeshellarg($csv)
    . ' --group ' . escapeshellarg('G')
    . ' --end right --repeat-len 4 --nj-size 100 --coord-tag aa --source-bytes ' . $bytes
    . ' --out ' . escapeshellarg($out);
exec($cmd, $importerOut, $importerCode);
expect($importerCode === 0 && is_file($out), 'importer wrote synthetic SQL for the transaction test');
if ($importerCode !== 0 || !is_file($out)) {
    echo $failed . " failed\n";
    exit(1);
}

$sql = file_get_contents($out);
expect(
    strpos($sql, 'INSERT INTO `leftover_read`') === false
        && strpos($sql, 'UPDATE `leftover_read`') === false
        && strpos($sql, 'DELETE FROM `leftover_read`') === false,
    'probe SQL does not change the legacy table'
);
$sql = str_replace('`leftover_detail_load`', '`' . $probeLoad . '`', $sql);
$sql = str_replace('`leftover_detail`', '`' . $probe . '`', $sql);
$sql = str_replace('`leftover_file`', '`' . $probeFile . '`', $sql);
$probeNamed = str_replace(['`leftover_read`', "'leftover_read'"], '', $sql);
expect(strpos($probeNamed, '`leftover_') === false, 'probe SQL does not name the real junction tables');
$statements = [];
foreach (preg_split("/;\r?\n/", $sql) as $part) {
    $lines = [];
    foreach (preg_split("/\r?\n/", $part) as $line) {
        if (strpos(ltrim($line), '--') === 0) {
            continue;
        }
        $lines[] = $line;
    }
    $stmt = trim(implode("\n", $lines));
    if ($stmt !== '') {
        $statements[] = $stmt;
    }
}

function tx_reset(mysqli $con, $probe, $probeLoad, $probeFile)
{
    $con->query('DROP TABLE IF EXISTS `' . $probeLoad . '`');
    $con->query('DROP TABLE IF EXISTS `' . $probeFile . '`');
    $con->query('DROP TABLE IF EXISTS `' . $probe . '`');
    tx_install_named($con, $probe, $probeLoad, $probeFile);
    tx_install_support($con);
}

function tx_creates(array $statements)
{
    $out = [];
    foreach ($statements as $stmt) {
        if (stripos($stmt, 'CREATE TABLE') === 0) {
            $out[] = $stmt;
        }
    }
    return $out;
}

function tx_body(array $statements)
{
    $out = [];
    foreach ($statements as $stmt) {
        if (stripos($stmt, 'CREATE TABLE') === 0) {
            continue;
        }
        $out[] = $stmt;
    }
    return $out;
}

function tx_seed(mysqli $con, $probe, $probeFile, $probeLoad)
{
    $stmt = $con->prepare(
        'INSERT INTO `' . $probe . '` (nj_size, coord_tag, group_code, end_side, sample_name, read_seq, offset_nt, overlap_nt, beyond_nt, repeat_len, source_file)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, 4, ?)'
    );
    $size = 100;
    $tag = 'aa';
    $group = 'KEEP';
    $end = 'right';
    $sample = 'KEEP1';
    $seq = 'AT';
    $offset = 1;
    $overlap = 1;
    $source = 'seed';
    $stmt->bind_param('isssssiis', $size, $tag, $group, $end, $sample, $seq, $offset, $overlap, $source);
    $stmt->execute();
    $group = 'G';
    $sample = 'OLD';
    $source = 'old';
    $stmt->bind_param('isssssiis', $size, $tag, $group, $end, $sample, $seq, $offset, $overlap, $source);
    $stmt->execute();
    $tag = 'bb';
    $sample = 'OTHER';
    $source = 'other-junction';
    $stmt->bind_param('isssssiis', $size, $tag, $group, $end, $sample, $seq, $offset, $overlap, $source);
    $stmt->execute();
    $stmt->close();
    $file = $con->prepare(
        'INSERT INTO `' . $probeFile . '` (nj_size, coord_tag, group_code, end_side, status, review_status, source_bytes, row_count, source_file)
         VALUES (100, \'aa\', \'G\', \'right\', \'loaded\', \'\', 4, 1, \'old\')'
    );
    $file->execute();
    $file->close();
    $con->query(
        'INSERT INTO `' . $probeLoad . '` (load_token, nj_size, coord_tag, group_code, end_side, sample_name, read_seq, offset_nt, overlap_nt, beyond_nt, repeat_len, source_file)
         VALUES (\'other\', 100, \'bb\', \'G\', \'right\', \'STALE\', \'AT\', 1, 1, 0, 4, \'stale\')'
    );
}

function tx_counts(mysqli $con, $probe)
{
    $res = $con->query('SELECT coord_tag, group_code, COUNT(*) AS n FROM `' . $probe . '` GROUP BY coord_tag, group_code');
    $counts = [];
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $counts[(string) $row['coord_tag'] . ':' . (string) $row['group_code']] = (int) $row['n'];
        }
        $res->free();
    }
    return $counts;
}

function tx_file_count(mysqli $con, $probeFile)
{
    $res = $con->query('SELECT row_count, status, review_status FROM `' . $probeFile . '` WHERE group_code = \'G\' AND coord_tag = \'aa\'');
    if (!$res) {
        return null;
    }
    $row = $res->fetch_assoc();
    $res->free();
    return $row;
}

function tx_mysql($sql, $force = false)
{
    $port = (int) getenv('LO_TEST_PORT');
    if ($port < 1024 || $port === 3306) {
        return [9, 'refusing an unverified port'];
    }
    $cmd = 'C:\\xampp\\mysql\\bin\\mysql.exe --no-defaults --host=127.0.0.1 --protocol=tcp --port='
        . $port . ' --user=root --database=qa_only';
    if ($force) {
        $cmd .= ' --force';
    }
    $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = proc_open($cmd, $spec, $pipes);
    if (!is_resource($proc)) {
        return [9, 'mysql client did not start'];
    }
    fwrite($pipes[0], $sql);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);

    return [$code, $out . $err];
}

function tx_without_lines($sql, $prefix)
{
    $kept = [];
    $dropped = false;
    foreach (preg_split("/\r?\n/", $sql) as $line) {
        if (!$dropped && stripos($line, $prefix) === 0) {
            $dropped = true;
            continue;
        }
        $kept[] = $line;
    }

    return [$dropped, implode("\n", $kept) . "\n"];
}

function tx_apply(mysqli $con, $sql, $mode, $probeFile)
{
    unset($probeFile);
    if ($mode === 'rollback') {
        $pauseAt = strpos($sql, "\nCOMMIT;");
        if ($pauseAt === false) {
            return false;
        }
        $sql = substr($sql, 0, $pauseAt) . "\nDO GET_LOCK('lo_tx_pause', 8);\nDO RELEASE_LOCK('lo_tx_pause');\nCOMMIT;" . substr($sql, $pauseAt + strlen("\nCOMMIT;"));
        $hold = tx_open();
        if (!$hold) {
            return false;
        }
        $locked = $hold->query("SELECT GET_LOCK('lo_tx_pause', 0) AS lk");
        $got = $locked ? (int) $locked->fetch_assoc()['lk'] : 0;
        if ($locked) {
            $locked->free();
        }
        if ($got !== 1) {
            $hold->close();
            return false;
        }
        $port = (int) getenv('LO_TEST_PORT');
        $cmd = 'C:\\xampp\\mysql\\bin\\mysql.exe --no-defaults --host=127.0.0.1 --protocol=tcp --port='
            . $port . ' --user=root --database=qa_only';
        $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open($cmd, $spec, $pipes);
        if (!is_resource($proc)) {
            $hold->query("SELECT RELEASE_LOCK('lo_tx_pause')");
            $hold->close();
            return false;
        }
        fwrite($pipes[0], $sql);
        fclose($pipes[0]);
        $killed = false;
        for ($i = 0; $i < 50; $i++) {
            usleep(50000);
            $wait = $hold->query(
                "SELECT ID FROM information_schema.PROCESSLIST
                  WHERE DB = 'qa_only' AND ID <> CONNECTION_ID() AND STATE LIKE '%User lock%' LIMIT 1"
            );
            $id = $wait ? $wait->fetch_assoc() : null;
            if ($wait) {
                $wait->free();
            }
            if ($id && (int) $id['ID'] > 0) {
                $hold->query('KILL ' . (int) $id['ID']);
                $killed = true;
                break;
            }
        }
        stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        $hold->query("SELECT RELEASE_LOCK('lo_tx_pause')");
        $hold->close();

        return $killed;
    }
    $ran = leftover_apply_generated_sql($con, $sql);

    return !empty($ran['ok']);
}

function tx_release_locks(mysqli $con, array $statements)
{
    foreach ($statements as $stmt) {
        if (!preg_match_all('/GET_LOCK\((.+?), 2\)/', $stmt, $matches)) {
            continue;
        }
        foreach ($matches[1] as $name) {
            $con->query('SELECT RELEASE_LOCK(' . $name . ')');
        }
    }
}

function tx_install_support(mysqli $con)
{
    $con->query(
        'CREATE TABLE IF NOT EXISTS vcf_snv_nj_catalog (
            nj_size INT NOT NULL,
            coord_tag VARCHAR(16) NOT NULL,
            PRIMARY KEY (nj_size, coord_tag)
        )'
    );
    $con->query("INSERT IGNORE INTO vcf_snv_nj_catalog (nj_size, coord_tag) VALUES (100, 'aa'), (100, 'bb'), (200, 'zz'), (150, '')");
    $con->query(
        'CREATE TABLE IF NOT EXISTS vcf_snv_group (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            code VARCHAR(64) NOT NULL,
            UNIQUE KEY uq_code (code)
        )'
    );
    $con->query("INSERT IGNORE INTO vcf_snv_group (code) VALUES ('G'), ('KEEP'), ('Zed'), ('Pop'), ('Za')");
}

function tx_install_named(mysqli $con, $detail, $load, $file)
{
    $con->query(
        'CREATE TABLE IF NOT EXISTS `' . $detail . '` (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            nj_size INT NOT NULL,
            coord_tag VARCHAR(16) NOT NULL,
            group_code VARCHAR(64) NOT NULL,
            end_side VARCHAR(8) NOT NULL,
            sample_name VARCHAR(128) NOT NULL,
            read_seq MEDIUMTEXT NOT NULL,
            offset_nt INT NOT NULL,
            overlap_nt INT NOT NULL,
            beyond_nt INT NOT NULL DEFAULT 0,
            repeat_len INT NOT NULL DEFAULT 0,
            source_file VARCHAR(255) NOT NULL DEFAULT \'\',
            loaded_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        )'
    );
    $con->query(
        'CREATE TABLE IF NOT EXISTS `' . $load . '` (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            load_token CHAR(32) NOT NULL,
            nj_size INT NOT NULL,
            coord_tag VARCHAR(16) NOT NULL,
            group_code VARCHAR(64) NOT NULL,
            end_side VARCHAR(8) NOT NULL,
            sample_name VARCHAR(128) NOT NULL,
            read_seq MEDIUMTEXT NOT NULL,
            offset_nt INT NOT NULL,
            overlap_nt INT NOT NULL,
            beyond_nt INT NOT NULL DEFAULT 0,
            repeat_len INT NOT NULL DEFAULT 0,
            source_file VARCHAR(255) NOT NULL DEFAULT \'\'
        )'
    );
    $con->query(
        'CREATE TABLE IF NOT EXISTS `' . $file . '` (
            nj_size INT NOT NULL,
            coord_tag VARCHAR(16) NOT NULL,
            group_code VARCHAR(64) NOT NULL,
            end_side VARCHAR(8) NOT NULL,
            status VARCHAR(32) NOT NULL,
            review_status VARCHAR(32) NOT NULL DEFAULT \'\',
            source_bytes INT NOT NULL DEFAULT 0,
            row_count INT NOT NULL DEFAULT 0,
            source_file VARCHAR(255) NOT NULL DEFAULT \'\',
            loaded_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (nj_size, coord_tag, group_code, end_side)
        )'
    );
}

tx_reset($con, $probe, $probeLoad, $probeFile);
tx_install_named($con, $probe, $probeLoad, $probeFile);
tx_install_support($con);
foreach (tx_creates($statements) as $stmt) {
    if (!$con->query($stmt)) {
        expect(false, 'disposable tables created');
        echo $failed . " failed\n";
        exit(1);
    }
}
expect(true, 'disposable tables created');
$body = tx_body($statements);
tx_seed($con, $probe, $probeFile, $probeLoad);
expect(tx_apply($con, $sql, 'rollback', $probeFile), 'stopped load rolls back');
$afterStop = tx_counts($con, $probe);
$fileStop = tx_file_count($con, $probeFile);
expect(
    ($afterStop['aa:KEEP'] ?? 0) === 1 && ($afterStop['aa:G'] ?? 0) === 1 && ($afterStop['bb:G'] ?? 0) === 1
        && $fileStop && (int) $fileStop['row_count'] === 1,
    'a stopped import leaves the previous rows and registry in place'
);

list($cutRegistry, $cutSql) = tx_without_lines($sql, 'INSERT INTO `' . $probeFile . '`');
$cutRan = $cutRegistry ? leftover_apply_generated_sql($con, $cutSql) : ['ok' => true];
$con->query('COMMIT');
expect($cutRegistry && empty($cutRan['ok']), 'a failure before the registry rolls back');
$afterGap = tx_counts($con, $probe);
$fileGap = tx_file_count($con, $probeFile);
expect(
    ($afterGap['aa:KEEP'] ?? 0) === 1 && ($afterGap['aa:G'] ?? 0) === 1 && ($afterGap['bb:G'] ?? 0) === 1
        && $fileGap && (int) $fileGap['row_count'] === 1 && (string) $fileGap['status'] === 'loaded',
    'a failure between replacement and the registry leaves both previous states'
);

list($droppedInsert, $shortSql) = tx_without_lines($sql, 'INSERT INTO `' . $probeLoad . '`');
expect($droppedInsert && tx_apply($con, $shortSql, 'commit', $probeFile) === false, 'a short stage is an execution failure');
$afterShort = tx_counts($con, $probe);
$fileShort = tx_file_count($con, $probeFile);
expect(
    ($afterShort['aa:KEEP'] ?? 0) === 1 && ($afterShort['aa:G'] ?? 0) === 1 && ($afterShort['bb:G'] ?? 0) === 1
        && $fileShort && (int) $fileShort['row_count'] === 1,
    'a short stage does not delete the previous rows or registry'
);

expect(tx_apply($con, $sql, 'commit', $probeFile), 'finished load commits');
$after = tx_counts($con, $probe);
$fileAfter = tx_file_count($con, $probeFile);
expect(
    ($after['aa:KEEP'] ?? 0) === 1 && ($after['aa:G'] ?? 0) === 2 && ($after['bb:G'] ?? 0) === 1
        && $fileAfter && (int) $fileAfter['row_count'] === 2 && (string) $fileAfter['status'] === 'loaded',
    'a finished import replaces only the loaded scope and its registry row'
);
$stale = $con->query('SELECT COUNT(*) AS n FROM `' . $probeLoad . '` WHERE load_token = \'other\'');
$staleN = $stale ? (int) $stale->fetch_assoc()['n'] : 0;
if ($stale) {
    $stale->free();
}
expect($staleN === 1, 'a different staging token is left in place');
expect(tx_apply($con, $sql, 'commit', $probeFile), 'second load commits');
$again = tx_counts($con, $probe);
expect(
    ($again['aa:KEEP'] ?? 0) === 1 && ($again['aa:G'] ?? 0) === 2 && ($again['bb:G'] ?? 0) === 1,
    'loading the same file again leaves the same counts'
);

tx_reset($con, $probe, $probeLoad, $probeFile);
foreach (tx_creates($statements) as $stmt) {
    $con->query($stmt);
}
tx_seed($con, $probe, $probeFile, $probeLoad);
list($droppedRegistry, $withoutRegistry) = tx_without_lines($sql, 'INSERT INTO `' . $probeFile . '`');
$missingRan = $droppedRegistry ? leftover_apply_generated_sql($con, $withoutRegistry) : ['ok' => true];
$con->query('COMMIT');
expect($droppedRegistry && empty($missingRan['ok']), 'a missing registry write is an execution failure');
$afterGapWrite = tx_counts($con, $probe);
$fileGapWrite = tx_file_count($con, $probeFile);
expect(
    ($afterGapWrite['aa:KEEP'] ?? 0) === 1 && ($afterGapWrite['aa:G'] ?? 0) === 1 && ($afterGapWrite['bb:G'] ?? 0) === 1
        && $fileGapWrite && (int) $fileGapWrite['row_count'] === 1,
    'a failure between the detail write and the registry write leaves both previous states'
);

$mixedCsv = $tmp . DIRECTORY_SEPARATOR . 'mixed.csv';
$mixedZero = $tmp . DIRECTORY_SEPARATOR . 'mixed-zero.csv';
$mixedMap = $tmp . DIRECTORY_SEPARATOR . 'mixed-map.csv';
$mixedOut = $tmp . DIRECTORY_SEPARATOR . 'mixed.sql';
file_put_contents($mixedCsv, "S4,AAAA,10,2\n");
file_put_contents($mixedZero, '');
file_put_contents(
    $mixedMap,
    "csv,group,end,repeat_len,nj_size,coord_tag,source_bytes\n"
    . 'mixed.csv,G,right,4,100,aa,' . filesize($mixedCsv) . "\n"
    . "mixed-zero.csv,Zed,right,4,100,aa,0\n"
);
$mixedCmd = 'python ' . escapeshellarg(dirname(__FILE__) . DIRECTORY_SEPARATOR . 'import_leftovers.py')
    . ' --map ' . escapeshellarg($mixedMap) . ' --out ' . escapeshellarg($mixedOut);
exec($mixedCmd, $mixedImporter, $mixedCode);
$mixedSql = is_file($mixedOut) ? file_get_contents($mixedOut) : '';
$mixedSql = str_replace('`leftover_detail_load`', '`' . $probeLoad . '`', $mixedSql);
$mixedSql = str_replace('`leftover_detail`', '`' . $probe . '`', $mixedSql);
$mixedSql = str_replace('`leftover_file`', '`' . $probeFile . '`', $mixedSql);
list($mixedDropped, $mixedShort) = tx_without_lines($mixedSql, 'INSERT INTO `' . $probeLoad . '`');
tx_reset($con, $probe, $probeLoad, $probeFile);
foreach (tx_creates($statements) as $stmt) {
    $con->query($stmt);
}
tx_seed($con, $probe, $probeFile, $probeLoad);
$mixedApplied = $mixedCode === 0 && $mixedDropped && tx_apply($con, $mixedShort, 'commit', $probeFile);
$zed = $con->query('SELECT COUNT(*) AS n FROM `' . $probeFile . '` WHERE group_code = \'Zed\'');
$zedN = $zed ? (int) $zed->fetch_assoc()['n'] : -1;
if ($zed) {
    $zed->free();
}
$mixedCounts = tx_counts($con, $probe);
expect($mixedApplied === false && $zedN === 0, 'an invalid mixed batch does not commit its zero entry');
expect(
    ($mixedCounts['aa:KEEP'] ?? 0) === 1 && ($mixedCounts['aa:G'] ?? 0) === 1 && ($mixedCounts['bb:G'] ?? 0) === 1,
    'an invalid mixed batch leaves the other scopes unchanged'
);

function tx_split_sql($sql)
{
    $statements = [];
    foreach (preg_split("/;\r?\n/", (string) $sql) as $part) {
        $lines = [];
        foreach (preg_split("/\r?\n/", $part) as $line) {
            if (strpos(ltrim($line), '--') === 0) {
                continue;
            }
            $lines[] = $line;
        }
        $stmt = trim(implode("\n", $lines));
        if ($stmt !== '') {
            $statements[] = $stmt;
        }
    }
    return $statements;
}

function tx_open()
{
    $link = @new mysqli('127.0.0.1', 'root', (string) getenv('LO_TEST_KEY'), 'qa_only', (int) getenv('LO_TEST_PORT'));
    if ($link->connect_errno) {
        return null;
    }
    $link->set_charset('utf8mb4');
    $link->query('SET SESSION innodb_lock_wait_timeout = 2');
    return $link;
}

function tx_run_until(mysqli $link, array $statements, $marker)
{
    $used = 0;
    foreach ($statements as $stmt) {
        if ($marker === '' && strncasecmp($stmt, 'START TRANSACTION', 17) === 0) {
            return $used;
        }
        $ran = $link->query($stmt);
        if ($ran === false) {
            return $used;
        }
        if ($ran instanceof mysqli_result) {
            $ran->free();
        }
        $used++;
        if ($marker !== '' && strpos($stmt, $marker) !== false) {
            return $used;
        }
    }
    return $used;
}

function tx_run_rest(mysqli $link, array $statements, $start)
{
    $rest = array_slice($statements, $start);
    foreach ($rest as $stmt) {
        $ran = $link->query($stmt);
        if ($ran === false) {
            $link->query('ROLLBACK');
            return false;
        }
        if ($ran instanceof mysqli_result) {
            $ran->free();
        }
    }
    return true;
}

function tx_scope_state(mysqli $link)
{
    $detail = $link->query("SELECT COUNT(*) AS n FROM leftover_detail WHERE nj_size = 100 AND coord_tag = 'aa' AND group_code = 'G' AND end_side = 'right'");
    $file = $link->query("SELECT row_count, status FROM leftover_file WHERE nj_size = 100 AND coord_tag = 'aa' AND group_code = 'G' AND end_side = 'right'");
    $keep = $link->query("SELECT COUNT(*) AS n FROM leftover_detail WHERE group_code = 'KEEP'");
    $other = $link->query("SELECT COUNT(*) AS n FROM leftover_detail WHERE coord_tag = 'bb'");
    $state = ['detail' => -1, 'row_count' => -1, 'status' => '', 'keep' => -1, 'other' => -1];
    if ($detail) {
        $state['detail'] = (int) $detail->fetch_assoc()['n'];
        $detail->free();
    }
    if ($file) {
        $row = $file->fetch_assoc();
        $file->free();
        if ($row) {
            $state['row_count'] = (int) $row['row_count'];
            $state['status'] = (string) $row['status'];
        }
    }
    if ($keep) {
        $state['keep'] = (int) $keep->fetch_assoc()['n'];
        $keep->free();
    }
    if ($other) {
        $state['other'] = (int) $other->fetch_assoc()['n'];
        $other->free();
    }
    return $state;
}

function tx_install_real(mysqli $link, array $creates)
{
    unset($creates);
    foreach (['leftover_detail_load', 'leftover_detail', 'leftover_file'] as $name) {
        $link->query('DROP TABLE IF EXISTS `' . $name . '`');
    }
    tx_install_named($link, 'leftover_detail', 'leftover_detail_load', 'leftover_file');
    tx_install_support($link);
    if ($link->connect_errno) {
        echo 'FAIL real connection ' . $link->connect_error . "\n";
        return false;
    }
    $seed = $link->prepare(
        'INSERT INTO leftover_detail (nj_size, coord_tag, group_code, end_side, sample_name, read_seq, offset_nt, overlap_nt, beyond_nt, repeat_len, source_file)
         VALUES (100, ?, ?, \'right\', ?, \'AT\', 1, 1, 0, 4, \'seed\')'
    );
    if (!$seed) {
        echo 'FAIL real seed ' . $link->error . "\n";
        return false;
    }
    $tag = 'aa';
    $group = 'KEEP';
    $sample = 'KEEP1';
    $seed->bind_param('sss', $tag, $group, $sample);
    $seed->execute();
    $group = 'G';
    $sample = 'OLD';
    $seed->bind_param('sss', $tag, $group, $sample);
    $seed->execute();
    $tag = 'bb';
    $sample = 'OTHER';
    $seed->bind_param('sss', $tag, $group, $sample);
    $seed->execute();
    $seed->close();
    $link->query("INSERT INTO leftover_file (nj_size, coord_tag, group_code, end_side, status, review_status, source_bytes, row_count, source_file) VALUES (100, 'aa', 'G', 'right', 'loaded', '', 4, 1, 'old')");
    return true;
}

$realSql = file_get_contents($out);
$race = tx_open();
$other = tx_open();
expect($race instanceof mysqli && $other instanceof mysqli && tx_install_real($race, []), 'two connections can stage the same generated SQL');
if ($race instanceof mysqli && $other instanceof mysqli) {
    $marker = 'SET @leftover_staged_checked = @loaded;';
    $damaged = strpos($realSql, $marker) === false ? '' : str_replace(
        $marker,
        $marker . "\nDELETE FROM leftover_detail_load WHERE load_token=@load_token;",
        $realSql
    );
    list($forcedCode, $forcedOut) = $damaged === '' ? [1, ''] : tx_mysql($damaged, true);
    $keptName = $race->query("SELECT sample_name FROM leftover_detail WHERE nj_size = 100 AND coord_tag = 'aa' AND group_code = 'G'");
    $kept = $keptName ? (string) $keptName->fetch_assoc()['sample_name'] : '';
    if ($keptName) {
        $keptName->free();
    }
    expect($damaged !== '' && $kept === 'OLD', 'missing staging data cannot commit a partial replacement when the client continues');
    unset($forcedCode, $forcedOut);

    tx_install_real($race, []);
    list($droppedFile, $withoutFile) = tx_without_lines($realSql, 'INSERT INTO `leftover_file`');
    list($forceCode, $forceOut) = tx_mysql($withoutFile, true);
    $afterForce = tx_scope_state($race);
    $con->query('COMMIT');
    expect($droppedFile && $afterForce['detail'] === 1 && $afterForce['row_count'] === 1 && $afterForce['status'] === 'loaded', 'a missing registry write cannot commit when the client continues');
    unset($forceCode, $forceOut);

    tx_install_real($race, []);
    $held = $other->query("SELECT GET_LOCK(CONCAT('sarsnt_leftover_maint_', DATABASE()), 0) AS lk");
    $got = $held ? (int) $held->fetch_assoc()['lk'] : 0;
    if ($held) {
        $held->free();
    }
    $port = (int) getenv('LO_TEST_PORT');
    $cmd = 'C:\\xampp\\mysql\\bin\\mysql.exe --no-defaults --host=127.0.0.1 --protocol=tcp --port=' . $port . ' --user=root --database=qa_only';
    $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = proc_open($cmd, $spec, $pipes);
    $waiting = false;
    if (is_resource($proc) && $got === 1) {
        fwrite($pipes[0], $realSql);
        fclose($pipes[0]);
        for ($i = 0; $i < 40; $i++) {
            usleep(50000);
            $wait = $other->query("SELECT COUNT(*) AS n FROM information_schema.PROCESSLIST WHERE DB = 'qa_only' AND ID <> CONNECTION_ID() AND STATE LIKE '%lock%'");
            $n = $wait ? (int) $wait->fetch_assoc()['n'] : 0;
            if ($wait) {
                $wait->free();
            }
            if ($n > 0) {
                $waiting = true;
                break;
            }
        }
        $during = tx_scope_state($race);
        $other->query("SELECT RELEASE_LOCK(CONCAT('sarsnt_leftover_maint_', DATABASE()))");
        stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        $afterLock = tx_scope_state($race);
        expect($waiting && $during['detail'] === 1 && $afterLock['detail'] === 2 && $afterLock['row_count'] === 2, 'an import waits for the maintenance lock and then commits its own scope');
    } else {
        expect(false, 'an import waits for the maintenance lock and then commits its own scope');
        if (is_resource($proc)) {
            fclose($pipes[0]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($proc);
        }
    }
    $race->close();
    $other->close();
}

tx_reset($con, $probe, $probeLoad, $probeFile);
if ($failed > 0) {
    echo $failed . " failed\n";
    exit(1);
}
echo "all ok\n";
