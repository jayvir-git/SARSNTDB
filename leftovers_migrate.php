<?php
/**
 * Guarded junction upgrade and downgrade.
 * The caller supplies the catalog size and tag. This file never selects a tag
 * from a size, and it does not modify leftover_read.
 */

require_once __DIR__ . '/leftovers_helpers.php';

if (!function_exists('leftover_test_require_isolation')) {
    /**
     * Database tests run only on the disposable runner. Exit before any write
     * when the process, database, port, or data directory is not that instance.
     *
     * @param mysqli|null $con
     */
    function leftover_test_require_isolation($con)
    {
        if (getenv('LO_TEST_ISOLATED') !== '1') {
            echo "REFUSE database test outside the isolated runner\n";
            exit(2);
        }
        $port = getenv('LO_TEST_PORT');
        $data = getenv('LO_TEST_DATA');
        if (!is_string($port) || (int) $port < 1024 || (int) $port === 3306 || !is_string($data) || $data === '') {
            echo "REFUSE unverified database instance\n";
            exit(2);
        }
        if (!($con instanceof mysqli) || $con->connect_errno) {
            echo "REFUSE database test has no connection\n";
            exit(2);
        }
        $res = $con->query('SELECT DATABASE(), @@port, @@datadir');
        if (!$res) {
            echo "REFUSE database test could not identify the instance\n";
            exit(2);
        }
        $row = $res->fetch_row();
        $res->free();
        $name = (string) $row[0];
        $actualPort = (int) $row[1];
        $dir = (string) $row[2];
        $dirReal = realpath($dir);
        $dataReal = realpath($data);
        if ($name === 'app_sarsntdb' || $name === 'app_njdb' || $actualPort === 3306) {
            echo "REFUSE project database target\n";
            exit(2);
        }
        if ($name !== 'qa_only' || $actualPort !== (int) $port || $dirReal === false || $dataReal === false || $dirReal !== $dataReal) {
            echo "REFUSE unverified database instance\n";
            exit(2);
        }
    }
}

if (!function_exists('leftover_exec_script')) {
    /**
     * @return array{ok:bool,error:?string}
     */
    function leftover_exec_script(mysqli $con, $path)
    {
        $text = file_get_contents((string) $path);
        if ($text === false) {
            return ['ok' => false, 'error' => 'schema script is missing'];
        }
        foreach (preg_split("/;\r?\n/", $text) as $part) {
            $lines = [];
            foreach (preg_split("/\r?\n/", $part) as $line) {
                if (strpos(ltrim($line), '--') === 0) {
                    continue;
                }
                $lines[] = $line;
            }
            $stmt = trim(implode("\n", $lines));
            if ($stmt === '') {
                continue;
            }
            $ran = $con->query(leftover_qualify_sql($stmt));
            if ($ran === false) {
                return ['ok' => false, 'error' => 'schema script stopped'];
            }
            if ($ran instanceof mysqli_result) {
                $ran->free();
            }
        }

        return ['ok' => true, 'error' => null];
    }
}

if (!function_exists('leftover_maintenance_acquire')) {
    /**
     * One lock for upgrade, downgrade, and every import. Acquire it before
     * reading state. It is not released by COMMIT or ROLLBACK.
     */
    function leftover_maintenance_acquire(mysqli $con, $timeout = 8)
    {
        $timeout = (int) $timeout;
        if ($timeout < 0) {
            $timeout = 0;
        }
        $res = $con->query('SELECT GET_LOCK(CONCAT(\'sarsnt_leftover_maint_\', DATABASE()), ' . $timeout . ') AS lk');
        if (!$res) {
            return false;
        }
        $row = $res->fetch_assoc();
        $res->free();

        return is_array($row) && (int) $row['lk'] === 1;
    }
}

if (!function_exists('leftover_maintenance_release')) {
    function leftover_maintenance_release(mysqli $con)
    {
        $res = $con->query('SELECT RELEASE_LOCK(CONCAT(\'sarsnt_leftover_maint_\', DATABASE()))');
        if ($res instanceof mysqli_result) {
            $res->free();
        }
    }
}

if (!function_exists('leftover_split_client_sql')) {
    /**
     * Split a mysql client script. DELIMITER blocks stay one statement so a
     * compound block is not cut on its semicolons.
     *
     * @return list<string>
     */
    function leftover_split_client_sql($sql)
    {
        $delimiter = ';';
        $statements = [];
        $buffer = '';
        foreach (preg_split("/\r?\n/", (string) $sql) as $line) {
            if (stripos(ltrim($line), 'DELIMITER ') === 0) {
                if (trim($buffer) !== '') {
                    $statements[] = trim($buffer);
                    $buffer = '';
                }
                $delimiter = trim(substr(ltrim($line), 10));
                continue;
            }
            $buffer .= $line . "\n";
            $trimmed = rtrim($buffer);
            $length = strlen($delimiter);
            if ($length > 0 && strlen($trimmed) >= $length && substr($trimmed, -$length) === $delimiter) {
                $stmt = trim(substr($trimmed, 0, -$length));
                if ($stmt !== '') {
                    $statements[] = $stmt;
                }
                $buffer = '';
            }
        }
        if (trim($buffer) !== '') {
            $statements[] = trim($buffer);
        }

        return $statements;
    }
}

if (!function_exists('leftover_apply_generated_sql')) {
    /**
     * Run importer SQL on this connection. A failed statement rolls back here.
     * The anonymous block also rolls back before it returns the error.
     *
     * @return array{ok:bool,error:?string}
     */
    function leftover_apply_generated_sql(mysqli $con, $sql)
    {
        foreach (leftover_split_client_sql($sql) as $stmt) {
            $ran = $con->query(leftover_qualify_sql($stmt));
            if ($ran === false) {
                $con->query('ROLLBACK');
                leftover_maintenance_release($con);

                return ['ok' => false, 'error' => 'import execution failed'];
            }
            if ($ran instanceof mysqli_result) {
                $ran->free();
            }
        }
        $trx = $con->query('SELECT @@in_transaction AS n');
        $open = false;
        if ($trx) {
            $row = $trx->fetch_assoc();
            $trx->free();
            $open = (int) $row['n'] !== 0;
        }
        if ($open) {
            $con->query('ROLLBACK');
            leftover_maintenance_release($con);

            return ['ok' => false, 'error' => 'import left a transaction open'];
        }

        return ['ok' => true, 'error' => null];
    }
}

if (!function_exists('leftover_catalog_pair_count')) {
    /**
     * Counts one exact pair. A size alone is not a lookup.
     */
    function leftover_catalog_pair_count(mysqli $con, $njSize, $coordTag)
    {
        if (!leftover_named_table($con, 'vcf_snv_nj_catalog')) {
            return -1;
        }
        $stmt = $con->prepare(leftover_qualify_sql('SELECT COUNT(*) AS n FROM vcf_snv_nj_catalog WHERE nj_size = ? AND coord_tag COLLATE utf8mb4_bin = ?'));
        if (!$stmt) {
            return -1;
        }
        $size = (int) $njSize;
        $tag = (string) $coordTag;
        if (!$stmt->bind_param('is', $size, $tag) || !$stmt->execute()) {
            $stmt->close();

            return -1;
        }
        $res = $stmt->get_result();
        if (!$res) {
            $stmt->close();

            return -1;
        }
        $row = $res->fetch_assoc();
        $res->free();
        $stmt->close();
        if (!is_array($row) || !isset($row['n'])) {
            return -1;
        }

        return (int) $row['n'];
    }
}

if (!function_exists('leftover_batch_signature')) {
    /**
     * @param array{nj_size:int,coord_tag:string}|null $junction
     * @return array{count:int,digest:string,groups:list<string>,error:?string}
     */
    function leftover_batch_signature(mysqli $con, $table, $junction = null)
    {
        $failed = ['count' => -1, 'digest' => '', 'groups' => [], 'error' => 'the batch could not be read'];
        if ($table !== 'leftover_read' && $table !== 'leftover_detail') {
            return $failed;
        }
        $sql = 'SELECT group_code, end_side, sample_name, offset_nt, overlap_nt, beyond_nt, repeat_len, read_seq
                  FROM `' . leftover_sql_name($table) . '`';
        $stmt = null;
        if ($junction !== null) {
            $sql .= ' WHERE nj_size = ? AND coord_tag COLLATE utf8mb4_bin = ?';
        }
        $sql .= ' ORDER BY group_code, end_side, sample_name, offset_nt, overlap_nt, beyond_nt, repeat_len, read_seq';
        if ($junction !== null) {
            $stmt = $con->prepare($sql);
            if (!$stmt) {
                return $failed;
            }
            $size = (int) $junction['nj_size'];
            $tag = (string) $junction['coord_tag'];
            if (!$stmt->bind_param('is', $size, $tag) || !$stmt->execute()) {
                $stmt->close();

                return $failed;
            }
            $res = $stmt->get_result();
        } else {
            $res = $con->query($sql);
        }
        if (!$res) {
            if ($stmt) {
                $stmt->close();
            }

            return $failed;
        }
        $lines = [];
        $groups = [];
        while ($row = $res->fetch_row()) {
            $lines[] = json_encode(array_map('strval', $row), JSON_UNESCAPED_UNICODE);
            $groups[(string) $row[0] . "\t" . (string) $row[1]] = true;
        }
        $res->free();
        if ($stmt) {
            $stmt->close();
        }
        $keys = array_keys($groups);
        sort($keys);

        return [
            'count' => count($lines),
            'digest' => hash('sha256', implode("\n", $lines)),
            'groups' => $keys,
            'error' => null,
        ];
    }
}

if (!function_exists('leftover_expectation_groups')) {
    /**
     * @param mixed $groups
     * @return list<string>
     */
    function leftover_expectation_groups($groups)
    {
        $out = [];
        if (!is_array($groups)) {
            return $out;
        }
        $keys = array_keys($groups);
        $list = $keys === range(0, count($groups) - 1);
        if ($list) {
            foreach ($groups as $item) {
                $out[] = (string) $item;
            }
        } else {
            foreach ($groups as $code => $end) {
                $out[] = (string) $code . "\t" . (string) $end;
            }
        }
        sort($out);

        return $out;
    }
}

if (!function_exists('leftover_backfill_fingerprint')) {
    /**
     * Sorted group, end, sample, offset, overlap, beyond, repeat length, and sequence.
     * The caller supplies the hash this is compared with.
     *
     * @param array{nj_size:int,coord_tag:string}|null $junction
     * @return array{count:int,fingerprint:string,groups:list<string>,error:?string}
     */
    function leftover_backfill_fingerprint(mysqli $con, $table, $junction = null)
    {
        $failed = ['count' => -1, 'fingerprint' => '', 'groups' => [], 'error' => 'the batch could not be read'];
        $sql = 'SELECT group_code, end_side, sample_name, offset_nt, overlap_nt, beyond_nt, repeat_len, read_seq FROM ' . $table;
        $where = is_array($junction) ? ' WHERE nj_size = ? AND coord_tag COLLATE utf8mb4_bin = ?' : '';
        $stmt = $con->prepare(leftover_qualify_sql($sql . $where));
        if (!$stmt) {
            return $failed;
        }
        if (is_array($junction)) {
            $size = (int) $junction['nj_size'];
            $tag = (string) $junction['coord_tag'];
            if (!$stmt->bind_param('is', $size, $tag)) {
                $stmt->close();

                return $failed;
            }
        }
        if (!$stmt->execute()) {
            $stmt->close();

            return $failed;
        }
        $res = $stmt->get_result();
        if (!$res) {
            $stmt->close();

            return $failed;
        }
        $lines = [];
        $groups = [];
        while ($row = $res->fetch_assoc()) {
            if (!is_array($row)) {
                $res->free();
                $stmt->close();

                return $failed;
            }
            $lines[] = implode("\t", [
                (string) $row['group_code'],
                (string) $row['end_side'],
                (string) $row['sample_name'],
                (string) $row['offset_nt'],
                (string) $row['overlap_nt'],
                (string) $row['beyond_nt'],
                (string) $row['repeat_len'],
                (string) $row['read_seq'],
            ]);
            $groups[(string) $row['group_code'] . "\t" . (string) $row['end_side']] = true;
        }
        $res->free();
        $stmt->close();
        sort($lines);
        $keys = array_keys($groups);
        sort($keys);

        return [
            'count' => count($lines),
            'fingerprint' => hash('sha256', implode("\n", $lines)),
            'groups' => $keys,
            'error' => null,
        ];
    }
}

if (!function_exists('leftover_legacy_group_gap')) {
    /**
     * When the group catalog is present, every original group must match it
     * exactly. A missing catalog table is left for the caller to handle.
     *
     * @return ?string
     */
    function leftover_legacy_group_gap(mysqli $con)
    {
        if (!leftover_named_table($con, 'vcf_snv_group') || !leftover_table_exists($con)) {
            return null;
        }
        $res = $con->query(leftover_qualify_sql(
            'SELECT r.group_code
               FROM leftover_read r
               LEFT JOIN vcf_snv_group g
                 ON g.code COLLATE utf8mb4_bin = r.group_code COLLATE utf8mb4_bin
              WHERE g.code IS NULL
              LIMIT 1'
        ));
        if (!$res) {
            return 'the group catalog could not be checked';
        }
        $row = $res->fetch_assoc();
        $res->free();
        if ($row) {
            return 'a group in the original batch is not in the group catalog';
        }

        return null;
    }
}

if (!function_exists('leftover_backfill_registry_problem')) {
    /**
     * The registry written by the upgrade must match the copied rows before
     * that upgrade is reported as finished.
     *
     * @return ?string
     */
    function leftover_backfill_registry_problem(mysqli $con, $njSize, $coordTag, $expectCount)
    {
        $stmt = $con->prepare(leftover_qualify_sql(
            'SELECT f.group_code, f.status, f.review_status, f.source_bytes, f.row_count, f.source_file,
                    (SELECT COUNT(*) FROM leftover_detail d
                      WHERE d.nj_size = f.nj_size
                        AND d.coord_tag COLLATE utf8mb4_bin = f.coord_tag COLLATE utf8mb4_bin
                        AND d.group_code COLLATE utf8mb4_bin = f.group_code COLLATE utf8mb4_bin
                        AND d.end_side COLLATE utf8mb4_bin = f.end_side COLLATE utf8mb4_bin) AS n
               FROM leftover_file f
              WHERE f.nj_size = ? AND f.coord_tag COLLATE utf8mb4_bin = ?'
        ));
        if (!$stmt) {
            return 'the file registry could not be checked';
        }
        $size = (int) $njSize;
        $tag = (string) $coordTag;
        $stmt->bind_param('is', $size, $tag);
        if (!$stmt->execute()) {
            $stmt->close();

            return 'the file registry could not be checked';
        }
        $res = $stmt->get_result();
        if (!$res) {
            $stmt->close();

            return 'the file registry could not be checked';
        }
        $total = 0;
        $groups = [];
        while ($row = $res->fetch_assoc()) {
            $groups[] = (string) $row['group_code'];
            if ((string) $row['source_file'] !== 'backfill') {
                $res->free();
                $stmt->close();

                return 'the registry source does not match the backfill';
            }
            if ((int) $row['source_bytes'] !== 0 || (string) $row['status'] !== 'loaded' || (string) $row['review_status'] !== '') {
                $res->free();
                $stmt->close();

                return 'the registry count does not match the stored rows';
            }
            if ((int) $row['row_count'] !== (int) $row['n']) {
                $res->free();
                $stmt->close();

                return 'the registry count does not match the stored rows';
            }
            $total += (int) $row['row_count'];
        }
        $res->free();
        $stmt->close();
        if ($total !== (int) $expectCount) {
            return 'the registry count does not match the stored rows';
        }
        if (leftover_named_table($con, 'vcf_snv_group')) {
            foreach ($groups as $code) {
                $check = $con->prepare(leftover_qualify_sql(
                    'SELECT COUNT(*) AS n FROM vcf_snv_group WHERE code COLLATE utf8mb4_bin = ?'
                ));
                if (!$check) {
                    return 'the group catalog could not be checked';
                }
                $check->bind_param('s', $code);
                if (!$check->execute()) {
                    $check->close();

                    return 'the group catalog could not be checked';
                }
                $found = $check->get_result();
                $n = $found ? (int) $found->fetch_assoc()['n'] : 0;
                if ($found) {
                    $found->free();
                }
                $check->close();
                if ($n !== 1) {
                    return 'a group in the original batch is not in the group catalog';
                }
            }
        }

        return null;
    }
}

if (!function_exists('leftover_detail_source_drift')) {
    /**
     * A source_file change on a detail row is part of the downgrade comparison.
     *
     * @param array{nj_size:int,coord_tag:string} $junction
     * @return ?string
     */
    function leftover_detail_source_drift(mysqli $con, array $junction)
    {
        if (!leftover_table_exists($con) || !leftover_named_table($con, 'leftover_detail')) {
            return null;
        }
        $stmt = $con->prepare(leftover_qualify_sql(
            'SELECT COUNT(*) AS n
               FROM leftover_detail d
               JOIN leftover_read r
                 ON r.group_code COLLATE utf8mb4_bin = d.group_code COLLATE utf8mb4_bin
                AND r.end_side COLLATE utf8mb4_bin = d.end_side COLLATE utf8mb4_bin
                AND r.sample_name COLLATE utf8mb4_bin = d.sample_name COLLATE utf8mb4_bin
                AND r.offset_nt = d.offset_nt
                AND r.overlap_nt = d.overlap_nt
                AND r.beyond_nt = d.beyond_nt
                AND r.repeat_len = d.repeat_len
                AND r.read_seq COLLATE utf8mb4_bin = d.read_seq COLLATE utf8mb4_bin
              WHERE d.nj_size = ? AND d.coord_tag COLLATE utf8mb4_bin = ?
                AND d.source_file COLLATE utf8mb4_bin <> r.source_file COLLATE utf8mb4_bin'
        ));
        if (!$stmt) {
            return 'the detail source could not be checked';
        }
        $size = (int) $junction['nj_size'];
        $tag = (string) $junction['coord_tag'];
        $stmt->bind_param('is', $size, $tag);
        if (!$stmt->execute()) {
            $stmt->close();

            return 'the detail source could not be checked';
        }
        $res = $stmt->get_result();
        $n = $res ? (int) $res->fetch_assoc()['n'] : 1;
        if ($res) {
            $res->free();
        }
        $stmt->close();
        if ($n > 0) {
            return 'the detail source does not match the original batch';
        }

        return null;
    }
}

if (!function_exists('leftover_apply_upgrade')) {
    /**
     * Copy leftover_read into the junction tables after the supplied expectation matches.
     * leftover_read and leftover_read_load are not changed.
     *
     * @param array{nj_size:int,coord_tag:string,count:int,groups:mixed,fingerprint:string}|null $expect
     * @return array{ok:bool,error:?string,count:int,groups:list<string>}
     */
    function leftover_apply_upgrade(mysqli $con, $njSize, $coordTag, $expect = null)
    {
        $failed = ['ok' => false, 'error' => '', 'count' => 0, 'groups' => []];
        if (!is_array($expect) || !isset($expect['nj_size'], $expect['coord_tag'], $expect['count'], $expect['groups'], $expect['fingerprint'])) {
            $failed['error'] = 'the batch expectation was not supplied';

            return $failed;
        }
        if ((int) $expect['nj_size'] !== (int) $njSize || (string) $expect['coord_tag'] !== (string) $coordTag) {
            $failed['error'] = 'the catalog key does not match the supplied expectation';

            return $failed;
        }
        if ($njSize === null || $coordTag === null || !preg_match('/^\d+$/', trim((string) $njSize))) {
            $failed['error'] = 'an exact size and tag are required';

            return $failed;
        }
        $open = leftover_open_transaction_reason($con);
        if ($open !== null) {
            $failed['error'] = $open;

            return $failed;
        }
        if (!leftover_maintenance_acquire($con, 8)) {
            $failed['error'] = 'leftover maintenance is busy';

            return $failed;
        }
        $opened = false;
        try {
        if (!leftover_table_exists($con)) {
            $failed['error'] = 'the original batch is not loaded';

            return $failed;
        }
        $before = leftover_batch_signature($con, 'leftover_read', null);
        if (!empty($before['error'])) {
            $failed['error'] = 'the original batch could not be read';

            return $failed;
        }
        if ($before['count'] < 1) {
            $failed['error'] = 'the original batch is empty';

            return $failed;
        }
        if (leftover_catalog_pair_count($con, $njSize, $coordTag) !== 1) {
            $failed['error'] = 'the catalog key was not verified';

            return $failed;
        }
        if (leftover_named_table($con, 'leftover_detail')) {
            $res = $con->query(leftover_qualify_sql('SELECT COUNT(*) AS n FROM leftover_detail'));
            $n = $res ? (int) $res->fetch_assoc()['n'] : 1;
            if ($res) {
                $res->free();
            }
            if ($n > 0) {
                $failed['error'] = 'junction rows already exist';

                return $failed;
            }
        }
        if (leftover_named_table($con, 'leftover_file')) {
            $res = $con->query(leftover_qualify_sql('SELECT COUNT(*) AS n FROM leftover_file'));
            $n = $res ? (int) $res->fetch_assoc()['n'] : 1;
            if ($res) {
                $res->free();
            }
            if ($n > 0) {
                $failed['error'] = 'file registrations already exist';

                return $failed;
            }
        }
        $actual = leftover_backfill_fingerprint($con, 'leftover_read', null);
        if (!empty($actual['error'])
            || $actual['fingerprint'] !== (string) $expect['fingerprint']
            || $actual['count'] !== (int) $expect['count']
            || $actual['groups'] !== leftover_expectation_groups($expect['groups'])) {
            $failed['error'] = 'the original batch does not match the supplied expectation';

            return $failed;
        }
        $gap = leftover_legacy_group_gap($con);
        if ($gap !== null) {
            $failed['error'] = $gap;

            return $failed;
        }
        $created = leftover_exec_script($con, __DIR__ . '/sql/leftover_read_upgrade.sql');
        if (!$created['ok']) {
            $failed['error'] = $created['error'];

            return $failed;
        }
        $size = (int) $njSize;
        $tag = (string) $coordTag;
        if (!$con->begin_transaction()) {
            $failed['error'] = 'the backfill did not finish';

            return $failed;
        }
        $opened = true;
        $copy = $con->prepare(leftover_qualify_sql(
            'INSERT INTO leftover_detail
                (nj_size, coord_tag, group_code, end_side, sample_name, read_seq, offset_nt, overlap_nt, beyond_nt, repeat_len, source_file)
             SELECT ?, ?, group_code, end_side, sample_name, read_seq, offset_nt, overlap_nt, beyond_nt, repeat_len, source_file
               FROM leftover_read'
        ));
        $files = $con->prepare(leftover_qualify_sql(
            'INSERT INTO leftover_file
                (nj_size, coord_tag, group_code, end_side, status, review_status, source_bytes, row_count, source_file)
             SELECT ?, ?, group_code, end_side, \'loaded\', \'\', 0, COUNT(*), \'backfill\'
               FROM leftover_read
              GROUP BY group_code COLLATE utf8mb4_bin, end_side COLLATE utf8mb4_bin'
        ));
        if (!$copy || !$files || !$copy->bind_param('is', $size, $tag) || !$copy->execute()
            || !$files->bind_param('is', $size, $tag) || !$files->execute()) {
            if ($copy) {
                $copy->close();
            }
            if ($files) {
                $files->close();
            }
            $con->rollback();
            $opened = false;
            $failed['error'] = 'the backfill did not finish';

            return $failed;
        }
        $copy->close();
        $files->close();
        $after = leftover_batch_signature($con, 'leftover_read', null);
        $detail = leftover_batch_signature($con, 'leftover_detail', [
            'nj_size' => $size,
            'coord_tag' => $tag,
        ]);
        $copied = leftover_backfill_fingerprint($con, 'leftover_detail', [
            'nj_size' => $size,
            'coord_tag' => $tag,
        ]);
        if (!empty($after['error']) || !empty($detail['error']) || !empty($copied['error'])
            || $before['digest'] !== $after['digest'] || $before['count'] !== $after['count']
            || $before['digest'] !== $detail['digest'] || $before['count'] !== $detail['count']
            || $before['groups'] !== $detail['groups']
            || $copied['fingerprint'] !== (string) $expect['fingerprint']
            || $copied['count'] !== (int) $expect['count']) {
            $con->rollback();
            $opened = false;
            $failed['error'] = 'the backfill did not match the original batch';

            return $failed;
        }
        $registry = leftover_backfill_registry_problem($con, $size, $tag, (int) $expect['count']);
        if ($registry !== null) {
            $con->rollback();
            $opened = false;
            $failed['error'] = $registry;

            return $failed;
        }
        if (!$con->commit()) {
            $con->rollback();
            $opened = false;
            $failed['error'] = 'the backfill did not finish';

            return $failed;
        }
        $opened = false;

        return [
            'ok' => true,
            'error' => null,
            'count' => $detail['count'],
            'groups' => $detail['groups'],
        ];
        } finally {
            if ($opened) {
                try {
                    $con->rollback();
                } catch (Throwable $unusedRollback) {
                }
            }
            try {
                leftover_maintenance_release($con);
            } catch (Throwable $unusedRelease) {
            }
        }
    }
}

if (!function_exists('leftover_open_transaction_reason')) {
    /**
     * Refuse schema changes when this connection already has a transaction.
     * A consistent snapshot would hide rows committed by another connection.
     *
     * @return ?string
     */
    function leftover_open_transaction_reason(mysqli $con)
    {
        $res = $con->query('SELECT @@in_transaction AS n');
        if (!$res) {
            return 'a transaction is already open';
        }
        $row = $res->fetch_assoc();
        $res->free();
        if (!is_array($row) || !isset($row['n']) || (int) $row['n'] !== 0) {
            return 'a transaction is already open';
        }

        return null;
    }
}

if (!function_exists('leftover_downgrade_block_reason')) {
    function leftover_downgrade_block_reason(mysqli $con, $expect = null)
    {
        $hasDetail = leftover_named_table($con, 'leftover_detail');
        $hasFile = leftover_named_table($con, 'leftover_file');
        $hasLoad = leftover_named_table($con, 'leftover_detail_load');
        if (!$hasDetail && !$hasFile && !$hasLoad) {
            return null;
        }
        if (!$hasDetail || !$hasFile || !$hasLoad) {
            return 'the junction tables are incomplete';
        }
        if (!is_array($expect) || !isset($expect['nj_size'], $expect['coord_tag'], $expect['count'], $expect['groups'], $expect['fingerprint'])) {
            return 'the batch expectation was not supplied';
        }
        $keys = [];
        $collect = function ($sql) use ($con, &$keys) {
            $res = $con->query($sql);
            if (!$res) {
                return false;
            }
            while ($row = $res->fetch_assoc()) {
                $keys[(int) $row['nj_size'] . "\t" . (string) $row['coord_tag']] = true;
            }
            $res->free();

            return true;
        };
        if ($hasDetail && !$collect(leftover_qualify_sql('SELECT DISTINCT nj_size, coord_tag FROM leftover_detail'))) {
            return 'the junction rows could not be checked';
        }
        if ($hasFile && !$collect(leftover_qualify_sql('SELECT DISTINCT nj_size, coord_tag FROM leftover_file'))) {
            return 'the file registry could not be checked';
        }
        if (count($keys) > 1) {
            return 'more than one junction is stored';
        }
        if ($hasFile) {
            $res = $con->query(leftover_qualify_sql("SELECT COUNT(*) AS n FROM leftover_file WHERE status = 'confirmed_zero'"));
            $zeroRow = $res ? $res->fetch_assoc() : null;
            if ($res) {
                $res->free();
            }
            if (!is_array($zeroRow) || !isset($zeroRow['n'])) {
                return 'the file registry could not be checked';
            }
            $zeros = (int) $zeroRow['n'];
            if ($zeros > 0) {
                return 'a confirmed-zero registration would be lost';
            }
            $res = $con->query(leftover_qualify_sql("SELECT COUNT(*) AS n FROM leftover_file WHERE review_status <> ''"));
            $reviewRow = $res ? $res->fetch_assoc() : null;
            if ($res) {
                $res->free();
            }
            if (!is_array($reviewRow) || !isset($reviewRow['n'])) {
                return 'the file registry could not be checked';
            }
            $review = (int) $reviewRow['n'];
            if ($review > 0) {
                return 'a review flag would be lost';
            }
        }
        if ($hasDetail) {
            $res = $con->query(leftover_qualify_sql(
                'SELECT COUNT(*) AS n FROM (
                    SELECT group_code, end_side, sample_name, offset_nt, overlap_nt, beyond_nt
                      FROM leftover_detail
                     GROUP BY group_code COLLATE utf8mb4_bin, end_side COLLATE utf8mb4_bin, sample_name COLLATE utf8mb4_bin, offset_nt, overlap_nt, beyond_nt
                    HAVING COUNT(*) > 1
                ) conflicts'
            ));
            $conflictRow = $res ? $res->fetch_assoc() : null;
            if ($res) {
                $res->free();
            }
            if (!is_array($conflictRow) || !isset($conflictRow['n'])) {
                return 'the junction rows could not be checked';
            }
            $conflicts = (int) $conflictRow['n'];
            if ($conflicts > 0) {
                return 'legacy keys conflict';
            }
        }
        if ($hasDetail && leftover_table_exists($con)) {
            $junction = null;
            if ($keys !== []) {
                $onlyKey = '';
                foreach ($keys as $key => $unused) {
                    $onlyKey = (string) $key;
                    break;
                }
                $parts = explode("\t", $onlyKey, 2);
                $junction = ['nj_size' => (int) $parts[0], 'coord_tag' => (string) $parts[1]];
            }
            $detail = leftover_batch_signature($con, 'leftover_detail', $junction);
            $legacy = leftover_batch_signature($con, 'leftover_read', null);
            if (!empty($detail['error']) || !empty($legacy['error'])) {
                return 'the junction rows could not be checked';
            }
            if ($detail['digest'] !== $legacy['digest'] || $detail['count'] !== $legacy['count']) {
                return 'the junction rows no longer match the original batch';
            }
            if ($hasFile) {
                $fileGroups = [];
                $res = $con->query(leftover_qualify_sql('SELECT group_code, end_side FROM leftover_file'));
                if (!$res) {
                    return 'the file registry could not be checked';
                }
                while ($row = $res->fetch_assoc()) {
                    $fileGroups[] = (string) $row['group_code'] . "\t" . (string) $row['end_side'];
                }
                $res->free();
                sort($fileGroups);
                $legacyGroups = $legacy['groups'];
                if ($fileGroups !== $legacyGroups) {
                    return 'a file registration is outside the original batch';
                }
            }
        } elseif ($hasDetail) {
            $res = $con->query(leftover_qualify_sql('SELECT COUNT(*) AS n FROM leftover_detail'));
            $detailRow = $res ? $res->fetch_assoc() : null;
            if ($res) {
                $res->free();
            }
            if (!is_array($detailRow) || !isset($detailRow['n'])) {
                return 'the junction rows could not be checked';
            }
            if ((int) $detailRow['n'] > 0) {
                return 'the original batch is not available to compare';
            }
        }

        $onlyKey = '';
        foreach ($keys as $key => $unused) {
            $onlyKey = (string) $key;
            break;
        }
        $parts = explode("\t", $onlyKey, 2);
        $storedKey = ['nj_size' => (int) $parts[0], 'coord_tag' => isset($parts[1]) ? (string) $parts[1] : ''];
        if ((int) $expect['nj_size'] !== $storedKey['nj_size'] || (string) $expect['coord_tag'] !== $storedKey['coord_tag']) {
            return 'the catalog key does not match the supplied expectation';
        }
        $stored = leftover_backfill_fingerprint($con, 'leftover_detail', $storedKey);
        $legacy = leftover_table_exists($con) ? leftover_backfill_fingerprint($con, 'leftover_read', null) : $stored;
        if (!empty($stored['error']) || !empty($legacy['error'])) {
            return 'the stored rows could not be checked';
        }
        if ($stored['fingerprint'] !== (string) $expect['fingerprint']
            || $legacy['fingerprint'] !== (string) $expect['fingerprint']
            || $stored['count'] !== (int) $expect['count']
            || $stored['groups'] !== leftover_expectation_groups($expect['groups'])) {
            return 'the stored rows do not match the supplied expectation';
        }
        $drift = leftover_detail_source_drift($con, $storedKey);
        if ($drift !== null) {
            return $drift;
        }
        $res = $con->query(leftover_qualify_sql('SELECT COUNT(*) AS n FROM leftover_detail_load'));
        $activeRow = $res ? $res->fetch_assoc() : null;
        if ($res) {
            $res->free();
        }
        if (!is_array($activeRow) || !isset($activeRow['n'])) {
            return 'the junction rows could not be checked';
        }
        $active = (int) $activeRow['n'];
        if ($active > 0) {
            return 'an import is still in progress';
        }
        $res = $con->query(leftover_qualify_sql(
            'SELECT nj_size, coord_tag, group_code, end_side, status, review_status, source_bytes, row_count, source_file,
                    (SELECT COUNT(*) FROM leftover_detail d
                      WHERE d.nj_size = leftover_file.nj_size
                        AND d.coord_tag COLLATE utf8mb4_bin = leftover_file.coord_tag COLLATE utf8mb4_bin
                        AND d.group_code COLLATE utf8mb4_bin = leftover_file.group_code COLLATE utf8mb4_bin
                        AND d.end_side COLLATE utf8mb4_bin = leftover_file.end_side COLLATE utf8mb4_bin) AS n
               FROM leftover_file'
        ));
        if (!$res) {
            return 'the file registry could not be checked';
        }
        $total = 0;
        while ($row = $res->fetch_assoc()) {
            if ((string) $row['source_file'] !== 'backfill') {
                $res->free();

                return 'the registry source does not match the backfill';
            }
            if ((int) $row['source_bytes'] !== 0) {
                $res->free();

                return 'the registry source size does not match the backfill';
            }
            if ((string) $row['status'] !== 'loaded' || (int) $row['row_count'] !== (int) $row['n']) {
                $res->free();

                return 'the registry count does not match the stored rows';
            }
            $total += (int) $row['row_count'];
        }
        $res->free();
        if ($total !== (int) $expect['count']) {
            return 'the registry count does not match the stored rows';
        }

        return null;
    }
}

if (!function_exists('leftover_apply_downgrade')) {
    /**
     * @return array{ok:bool,error:?string}
     */
    function leftover_apply_downgrade(mysqli $con, $expect = null)
    {
        $open = leftover_open_transaction_reason($con);
        if ($open !== null) {
            return ['ok' => false, 'error' => $open];
        }
        if (!leftover_maintenance_acquire($con, 8)) {
            return ['ok' => false, 'error' => 'leftover maintenance is busy'];
        }
        try {
            $reason = leftover_downgrade_block_reason($con, $expect);
            if ($reason !== null) {
                return ['ok' => false, 'error' => $reason];
            }
            if (!$con->query('SET @leftover_downgrade_ok = 1')) {
                return ['ok' => false, 'error' => 'the downgrade guard was not set'];
            }
            $ran = leftover_exec_script($con, __DIR__ . '/sql/leftover_read_downgrade.sql');
            if (!$ran['ok']) {
                return $ran;
            }
            foreach (['leftover_detail_load', 'leftover_detail', 'leftover_file'] as $name) {
                if (!$con->query('DROP TABLE IF EXISTS `' . leftover_sql_name($name) . '`')) {
                    return ['ok' => false, 'error' => 'the downgrade did not finish'];
                }
            }

            return ['ok' => true, 'error' => null];
        } finally {
            $con->query('SET @leftover_downgrade_ok = NULL');
            leftover_maintenance_release($con);
        }
    }
}
