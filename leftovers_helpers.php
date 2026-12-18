<?php
/**
 * Leftover-read counts (Jim 2026-12-17 email, relayed by Jay, D-99).
 *
 * Tables 1 and 2 count each sample + offset + overlap once within a group.
 * Table 2 is the sum of table 1 by offset. Table 3 counts distinct samples and
 * can be lower. Tables 4 and 5 count each eligible sample once per group and
 * variant-primer. Table 5 is the only percent table. The minimum uses analyzed
 * samples and is applied to each original variant-primer before a merge (D-47,
 * D-96). A merged family drops its subtype columns. If every subtype is below
 * the minimum, that merged cell stays -1 even when counts below the minimum are
 * shown. D-98 records the earlier provisional rules.
 *
 * The stored row still keeps the optional beyond-repeat field (not decided in
 * that email). Counting ignores it. Two stored rows that share the triple but
 * would display under different overlap labels are counted once and flagged.
 * The V4.1 abbreviation and the decision not to apply the junction N-gene filter
 * are unchanged and are not part of that email.
 */

require_once __DIR__ . '/nj_read_helpers.php';

if (!function_exists('leftover_page_options')) {
    /**
     * Defaults matching Junction groups: major variants on, merges off, minimum 30.
     *
     * @return array<string,mixed>
     */
    function leftover_page_options()
    {
        return [
            'major_only' => true,
            'merge_delta' => false,
            'merge_omicron' => false,
            'merge_ba' => false,
            'merge_xbb' => false,
            'hide_ba1' => false,
            'min_samples' => 30,
            'show_below' => false,
        ];
    }
}

if (!function_exists('leftover_effective_options')) {
    /**
     * Leftovers accepts only its own controls. Major variants stay on, BA.1
     * stays visible, and Merge BA / Merge XBB stay off even if the query
     * carries the Junction Groups flags.
     *
     * @param array<string,mixed> $query
     * @return array<string,mixed>
     */
    function leftover_effective_options(array $query)
    {
        $min = 30;
        if (isset($query['MinSamples']) && preg_match('/^\d+$/', trim((string) $query['MinSamples']))) {
            $min = (int) trim((string) $query['MinSamples']);
        }
        $flag = function ($name) use ($query) {
            if (!isset($query[$name])) {
                return false;
            }
            $raw = $query[$name];
            if (is_array($raw)) {
                $raw = end($raw);
            }

            return (string) $raw === '1';
        };

        return [
            'merge_delta' => $flag('MergeDelta'),
            'merge_omicron' => $flag('MergeOmicron'),
            'merge_ba' => false,
            'merge_xbb' => false,
            'hide_ba1' => false,
            'major_only' => true,
            'min_samples' => $min,
            'show_below' => $flag('ShowBelow'),
        ];
    }
}

if (!function_exists('leftover_export_query')) {
    /**
     * @param array<string,mixed> $opt
     * @param list<string> $groupCodes
     * @param array{nj_size:int,coord_tag:string}|null $junction
     * @return array<string,mixed>
     */
    function leftover_export_query($kind, array $opt, array $groupCodes, $junction = null)
    {
        $query = [
            'csv' => $kind,
            'MinSamples' => (int) $opt['min_samples'],
            'ShowBelow' => !empty($opt['show_below']) ? '1' : '0',
            'MergeDelta' => !empty($opt['merge_delta']) ? '1' : '0',
            'MergeOmicron' => !empty($opt['merge_omicron']) ? '1' : '0',
            'Major' => '1',
            'GroupsSet' => '1',
            'Group' => array_values($groupCodes),
        ];
        if (is_array($junction)) {
            $query['NjSet'] = '1';
            $query['NjSize'] = (int) $junction['nj_size'];
            $query['NjTag'] = (string) $junction['coord_tag'];
        }

        return $query;
    }
}

if (!function_exists('leftover_preferred_groups')) {
    /**
     * Column order for groups that already have public site codes.
     * This is not a file map. Source filenames stay out of git.
     *
     * @return list<string>
     */
    function leftover_preferred_groups()
    {
        return ['Est-mix', 'NJ-PRJNA708324', 'S_Afr-PRJNA636748', 'VA'];
    }
}

if (!function_exists('leftover_group_short')) {
    function leftover_group_short($code)
    {
        $shorts = [
            'Est-mix' => 'Est',
            'NJ-PRJNA708324' => 'NJ',
            'S_Afr-PRJNA636748' => 'S Afr',
            'VA' => 'VA',
        ];
        $code = (string) $code;
        if (isset($shorts[$code])) {
            return $shorts[$code];
        }
        $label = vcf_snv_group_display_label($code, '');

        return $label !== '' ? $label : $code;
    }
}

if (!function_exists('leftover_ordered_groups')) {
    /**
     * @param list<array<string,mixed>> $rows
     * @return list<string>
     */
    function leftover_ordered_groups(array $rows)
    {
        $present = [];
        foreach ($rows as $row) {
            $present[(string) $row['group_code']] = true;
        }
        $out = [];
        foreach (leftover_preferred_groups() as $code) {
            if (isset($present[$code])) {
                $out[] = $code;
            }
        }
        $rest = array_keys($present);
        sort($rest);
        foreach ($rest as $code) {
            if (!in_array($code, $out, true)) {
                $out[] = $code;
            }
        }

        return $out;
    }
}

if (!function_exists('leftover_selected_groups')) {
    /**
     * First visit uses the preferred groups that are loaded. An explicit empty
     * submit stays empty. Unknown codes are ignored. There is no group cap.
     *
     * @param list<string> $available
     * @param array<string,mixed> $query
     * @return list<string>
     */
    function leftover_selected_groups(array $available, array $query)
    {
        $available = array_values($available);
        $allow = array_flip($available);
        if (!isset($query['GroupsSet'])) {
            $picked = [];
            foreach (leftover_preferred_groups() as $code) {
                if (isset($allow[$code])) {
                    $picked[] = $code;
                }
            }

            return $picked !== [] ? $picked : $available;
        }
        $raw = [];
        if (isset($query['Group'])) {
            $raw = is_array($query['Group']) ? $query['Group'] : [$query['Group']];
        }
        $submitted = [];
        $want = [];
        foreach ($raw as $code) {
            if (is_array($code)) {
                continue;
            }
            $code = (string) $code;
            if ($code === '') {
                continue;
            }
            $submitted[] = $code;
            if (isset($allow[$code])) {
                $want[$code] = true;
            }
        }
        $picked = [];
        foreach ($available as $code) {
            if (isset($want[$code])) {
                $picked[] = $code;
            }
        }
        return $picked;
    }
}

if (!function_exists('leftover_submitted_groups')) {
    /**
     * Codes the request actually sent. They are not trimmed or case-folded.
     *
     * @param array<string,mixed> $query
     * @return list<string>
     */
    function leftover_submitted_groups(array $query)
    {
        if (!isset($query['Group'])) {
            return [];
        }
        $raw = is_array($query['Group']) ? $query['Group'] : [$query['Group']];
        $out = [];
        foreach ($raw as $code) {
            if (is_array($code) || $code === null) {
                continue;
            }
            $code = (string) $code;
            if ($code === '') {
                continue;
            }
            $out[] = $code;
        }

        return $out;
    }
}

if (!function_exists('leftover_groups_registered_elsewhere')) {
    /**
     * True when every code is registered for this end on a different junction.
     *
     * @param array{nj_size:int,coord_tag:string} $junction
     * @param list<string> $codes
     */
    function leftover_groups_registered_elsewhere(mysqli $con, array $junction, array $codes, $endSide)
    {
        if ($codes === [] || !leftover_named_table($con, 'leftover_file')) {
            return false;
        }
        $size = (int) $junction['nj_size'];
        $tag = (string) $junction['coord_tag'];
        $end = (string) $endSide;
        foreach ($codes as $code) {
            $stmt = $con->prepare(leftover_qualify_sql(
                'SELECT COUNT(*) AS n FROM leftover_file
                  WHERE group_code COLLATE utf8mb4_bin = ?
                    AND end_side COLLATE utf8mb4_bin = ?
                    AND NOT (nj_size = ? AND coord_tag COLLATE utf8mb4_bin = ?)'
            ));
            if (!$stmt) {
                return false;
            }
            $stmt->bind_param('ssis', $code, $end, $size, $tag);
            if (!$stmt->execute()) {
                $stmt->close();

                return false;
            }
            $res = $stmt->get_result();
            $n = $res ? (int) $res->fetch_assoc()['n'] : 0;
            if ($res) {
                $res->free();
            }
            $stmt->close();
            if ($n < 1) {
                return false;
            }
        }

        return true;
    }
}

if (!function_exists('leftover_rows_for_groups')) {
    /**
     * @param list<array<string,mixed>> $rows
     * @param list<string> $groupCodes
     * @return list<array<string,mixed>>
     */
    function leftover_rows_for_groups(array $rows, array $groupCodes)
    {
        $allow = array_flip($groupCodes);
        $out = [];
        foreach ($rows as $row) {
            if (isset($allow[(string) $row['group_code']])) {
                $out[] = $row;
            }
        }

        return $out;
    }
}

if (!function_exists('leftover_group_file_token')) {
    /**
     * Readable abbreviations, plus a digest when the shared helper would
     * collapse the list or when an 8-character fallback is not unique.
     *
     * @param list<string> $groupCodes
     */
    function leftover_group_file_token(array $groupCodes)
    {
        if ($groupCodes === []) {
            return 'none';
        }
        $abbrevs = [];
        $needsDigest = false;
        foreach ($groupCodes as $code) {
            $abbrev = nj_read_group_file_abbrev($code);
            $abbrevs[] = $abbrev;
            $alnum = preg_replace('/[^A-Za-z0-9]+/', '', (string) $code);
            $fallback = ($alnum !== null && $alnum !== '') ? substr($alnum, 0, 8) : 'group';
            if ($abbrev === $fallback && strlen((string) $alnum) > 8) {
                $needsDigest = true;
            }
        }
        if (count($abbrevs) !== count(array_unique($abbrevs))) {
            $needsDigest = true;
        }
        $digest = substr(hash('sha256', implode("\n", array_map('strval', $groupCodes))), 0, 8);
        if (preg_match('/^\d+groups$/', nj_read_download_group_token($groupCodes))) {
            return $abbrevs[0] . '_' . count($groupCodes) . '_' . $digest;
        }
        $token = implode('_', $abbrevs);
        if ($needsDigest) {
            $token .= '_' . $digest;
        }

        return $token;
    }
}

if (!function_exists('leftover_junction_token')) {
    /**
     * @param array{nj_size:int,coord_tag:string}|null $junction
     */
    function leftover_junction_token($junction)
    {
        if (!is_array($junction)) {
            return '';
        }
        $tag = (string) $junction['coord_tag'];
        if (!preg_match('/^[A-Za-z0-9]*$/', $tag)) {
            $tag = substr(hash('sha256', $tag), 0, 8);
        }
        if ($tag === '') {
            $tag = 'na';
        }

        return (int) $junction['nj_size'] . '_' . $tag;
    }
}

if (!function_exists('leftover_download_name')) {
    /**
     * Table type, the selected junction when one is in use, and short group names.
     *
     * @param list<string> $groupCodes
     * @param array{nj_size:int,coord_tag:string}|null $junction
     */
    function leftover_download_name($kind, array $groupCodes, $junction = null)
    {
        $bases = [
            'matrix' => 'leftovers-offset-overlap',
            'offset' => 'leftovers-offset',
            'totals' => 'leftovers-totals',
            'counts' => 'leftovers-counts',
            'percents' => 'leftovers-percents',
        ];
        $base = isset($bases[$kind]) ? $bases[$kind] : 'leftovers';
        $groups = leftover_group_file_token($groupCodes);
        $junctionToken = leftover_junction_token($junction);
        if ($junctionToken !== '') {
            $groups = $junctionToken . '_' . $groups;
        }

        return $base . '_' . $groups . '.csv';
    }
}

if (!function_exists('leftover_overlap_label')) {
    /**
     * Overlap past the repeat is the repeat length plus. It is not split further (D-98).
     */
    function leftover_overlap_label($overlap, $beyond, $repeatLen)
    {
        $overlap = (int) $overlap;
        $beyond = (int) $beyond;
        $repeatLen = (int) $repeatLen;
        if ($beyond > 0 || ($repeatLen > 0 && $overlap > $repeatLen)) {
            return ($repeatLen > 0 ? $repeatLen : $overlap) . '+';
        }

        return (string) $overlap;
    }
}

if (!function_exists('leftover_label_sort')) {
    /**
     * @return array{0:int,1:int}
     */
    function leftover_label_sort($label)
    {
        $label = (string) $label;
        $plus = substr($label, -1) === '+';

        return [(int) $label, $plus ? 1 : 0];
    }
}

if (!function_exists('leftover_scope_key')) {
    /**
     * Replacement scope. A junction key stays with its group and end.
     * Rows stored before that key existed still replace by group and end.
     */
    function leftover_scope_key(array $row)
    {
        $scope = (string) $row['group_code'] . "\t" . (string) $row['end_side'];
        if (array_key_exists('nj_size', $row) || array_key_exists('coord_tag', $row)) {
            return (int) (isset($row['nj_size']) ? $row['nj_size'] : 0) . "\t"
                . (string) (isset($row['coord_tag']) ? $row['coord_tag'] : '') . "\t"
                . $scope;
        }

        return $scope;
    }
}

if (!function_exists('leftover_row_key')) {
    /**
     * Storage identity. The optional beyond-repeat field stays on the row.
     * Counts use leftover_combination_key instead.
     */
    function leftover_row_key(array $row)
    {
        $prefix = '';
        if (array_key_exists('nj_size', $row) || array_key_exists('coord_tag', $row)) {
            $prefix = (int) (isset($row['nj_size']) ? $row['nj_size'] : 0) . "\t"
                . (string) (isset($row['coord_tag']) ? $row['coord_tag'] : '') . "\t";
        }

        return $prefix . (string) $row['group_code'] . "\t"
            . (string) $row['end_side'] . "\t"
            . (string) $row['sample_name'] . "\t"
            . (int) $row['offset_nt'] . "\t"
            . (int) $row['overlap_nt'] . "\t"
            . (int) $row['beyond_nt'];
    }
}

if (!function_exists('leftover_combination_key')) {
    /**
     * The requested triple. The beyond-repeat field is not part of it.
     */
    function leftover_combination_key(array $row)
    {
        $prefix = '';
        if (array_key_exists('nj_size', $row) || array_key_exists('coord_tag', $row)) {
            $prefix = (int) (isset($row['nj_size']) ? $row['nj_size'] : 0) . "\t"
                . (string) (isset($row['coord_tag']) ? $row['coord_tag'] : '') . "\t";
        }

        return $prefix . (string) $row['group_code'] . "\t"
            . (string) $row['end_side'] . "\t"
            . (string) $row['sample_name'] . "\t"
            . (int) $row['offset_nt'] . "\t"
            . (int) $row['overlap_nt'];
    }
}

if (!function_exists('leftover_dedupe')) {
    /**
     * First stored row wins. Rows that differ only in the beyond-repeat field both stay.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    function leftover_dedupe(array $rows)
    {
        $out = [];
        foreach ($rows as $row) {
            $key = leftover_row_key($row);
            if (!isset($out[$key])) {
                $out[$key] = $row;
            }
        }

        return array_values($out);
    }
}

if (!function_exists('leftover_replace')) {
    /**
     * Replace every stored row for a group and end that appears in $incoming.
     * Running it twice with the same incoming leaves the count unchanged.
     *
     * @param list<array<string,mixed>> $stored
     * @param list<array<string,mixed>> $incoming
     * @return list<array<string,mixed>>
     */
    function leftover_replace(array $stored, array $incoming)
    {
        $incoming = leftover_dedupe($incoming);
        $drop = [];
        foreach ($incoming as $row) {
            $drop[leftover_scope_key($row)] = true;
        }
        $keep = [];
        foreach ($stored as $row) {
            if (!isset($drop[leftover_scope_key($row)])) {
                $keep[] = $row;
            }
        }

        return array_merge($keep, $incoming);
    }
}

if (!function_exists('leftover_counts')) {
    /**
     * Tables 1 and 2 are combination counts. Table 3 is distinct samples.
     * A combination whose stored rows would display under more than one overlap
     * label is counted once, on the first row's label, and added to conflicts.
     *
     * @param list<array<string,mixed>> $rows
     * @param list<string> $groupCodes
     * @return array{matrix:list<array<string,mixed>>,offsets:list<array<string,mixed>>,totals:array<string,int>,conflicts:int}
     */
    function leftover_counts(array $rows, array $groupCodes)
    {
        $blank = array_fill_keys($groupCodes, 0);
        $combos = [];
        $samples = [];
        foreach ($groupCodes as $code) {
            $samples[$code] = [];
        }
        foreach ($rows as $row) {
            $code = (string) $row['group_code'];
            if (!isset($blank[$code])) {
                continue;
            }
            $label = leftover_overlap_label($row['overlap_nt'], $row['beyond_nt'], $row['repeat_len']);
            $key = leftover_combination_key($row);
            if (!isset($combos[$key])) {
                $combos[$key] = [
                    'group' => $code,
                    'sample' => (string) $row['sample_name'],
                    'offset' => (int) $row['offset_nt'],
                    'label' => $label,
                    'labels' => [$label => true],
                ];
            } else {
                $combos[$key]['labels'][$label] = true;
            }
        }
        $matrix = [];
        $offsets = [];
        $conflicts = 0;
        foreach ($combos as $combo) {
            $code = $combo['group'];
            $label = $combo['label'];
            if (count($combo['labels']) > 1) {
                $conflicts++;
            }
            $offset = $combo['offset'];
            $cell = $offset . "\t" . $label;
            if (!isset($matrix[$cell])) {
                $matrix[$cell] = [
                    'offset' => $offset,
                    'overlap' => $label,
                    'sort' => leftover_label_sort($label),
                    'counts' => $blank,
                ];
            }
            $matrix[$cell]['counts'][$code]++;
            if (!isset($offsets[$offset])) {
                $offsets[$offset] = [
                    'offset' => $offset,
                    'counts' => $blank,
                ];
            }
            $offsets[$offset]['counts'][$code]++;
            $samples[$code][$combo['sample']] = true;
        }
        $totals = $blank;
        foreach ($groupCodes as $code) {
            $totals[$code] = count($samples[$code]);
        }
        $matrix = array_values($matrix);
        usort($matrix, function ($a, $b) {
            if ($a['offset'] !== $b['offset']) {
                return $a['offset'] - $b['offset'];
            }
            if ($a['sort'][0] !== $b['sort'][0]) {
                return $a['sort'][0] - $b['sort'][0];
            }

            return $a['sort'][1] - $b['sort'][1];
        });
        ksort($offsets);

        return [
            'matrix' => $matrix,
            'offsets' => array_values($offsets),
            'totals' => $totals,
            'conflicts' => $conflicts,
        ];
    }
}

if (!function_exists('leftover_primer_short')) {
    function leftover_primer_short($label)
    {
        $short = nj_read_primer_abbrev($label);
        if ($short !== '') {
            return $short;
        }

        return nj_read_primer_display($label);
    }
}

if (!function_exists('leftover_cell_view')) {
    /**
     * -1 is a denominator below the analyzed-sample minimum.
     * A blank cell has no analyzed denominator. 0 is a real zero:
     * enough analyzed samples and no leftover sample.
     * A numerator above its denominator is flagged and the percent is not capped.
     *
     * @param array<string,mixed> $options
     * @return array{text:string,percent:?float,over:bool,suppressed:bool}
     */
    function leftover_cell_view($count, $denom, array $options)
    {
        $count = (int) $count;
        $denom = (int) $denom;
        $opt = nj_read_coerce_merge($options);
        $minSamples = (int) $opt['min_samples'];
        $showBelow = !empty($opt['show_below']);
        $over = $count > $denom;
        if ($denom < 1) {
            return [
                'text' => $count > 0 ? (string) $count : '',
                'percent' => null,
                'over' => $count > 0,
                'suppressed' => false,
                'missing' => true,
            ];
        }
        $below = !$showBelow && $minSamples > 0 && $denom < $minSamples;
        if ($below) {
            return [
                'text' => '-1',
                'percent' => null,
                'over' => $over,
                'suppressed' => true,
                'missing' => false,
            ];
        }

        return [
            'text' => (string) $count,
            'percent' => nj_read_percent($count, $denom),
            'over' => $over,
            'suppressed' => false,
            'missing' => false,
        ];
    }
}

if (!function_exists('leftover_percent_cell')) {
    /**
     * @param array{text:string,percent:?float,over:bool,suppressed:bool} $view
     */
    function leftover_percent_cell(array $view)
    {
        $mark = !empty($view['over']) ? ' review' : '';
        if (!empty($view['missing'])) {
            return trim($mark);
        }
        if (!empty($view['suppressed'])) {
            return '-1' . $mark;
        }
        if ($view['percent'] === null) {
            return '';
        }

        return leftover_percent_text($view['percent']) . $mark;
    }
}

if (!function_exists('leftover_finish_cells')) {
    /**
     * @param array<string,array<string,mixed>> $cells
     * @param list<string> $groupCodes
     * @param array<string,mixed> $options
     * @return list<array<string,mixed>>
     */
    function leftover_finish_cells(array $cells, array $groupCodes, array $options)
    {
        $out = [];
        foreach ($cells as $cell) {
            $counts = [];
            $text = [];
            $percent = [];
            $over = [];
            foreach ($groupCodes as $code) {
                $n = isset($cell['samples'][$code]) ? count($cell['samples'][$code]) : 0;
                $d = isset($cell['denoms'][$code]) ? (int) $cell['denoms'][$code] : 0;
                $view = leftover_cell_view($n, $d, $options);
                $counts[$code] = $n;
                $text[$code] = $view['text'];
                $percent[$code] = $view['percent'];
                $over[$code] = $view['over'];
            }
            $out[] = [
                'variant' => $cell['variant'],
                'primer' => $cell['primer'],
                'counts' => $counts,
                'denoms' => $cell['denoms'],
                'text' => $text,
                'percent' => $percent,
                'over' => $over,
            ];
        }
        usort($out, function ($a, $b) {
            $cmp = strcmp($a['variant'], $b['variant']);
            if ($cmp !== 0) {
                return $cmp;
            }

            return strcmp($a['primer'], $b['primer']);
        });

        return $out;
    }
}

if (!function_exists('leftover_family_merged')) {
    function leftover_family_merged($variant, array $options)
    {
        $opt = nj_read_coerce_merge($options);
        $bucket = nj_read_variant_bucket($variant);
        if ($bucket === 'delta' && !empty($opt['merge_delta'])) {
            return true;
        }

        return !empty($opt['merge_omicron']) && nj_read_bucket_is_merged_omicron($bucket);
    }
}

if (!function_exists('leftover_family_cell')) {
    /**
     * One group, primer, and family. The cutoff is applied to each original
     * variant-primer before its numerator or denominator can enter the cell.
     * A merged family with analyzed samples but no qualifying subtype stays -1
     * whether or not counts below the minimum are shown.
     *
     * @param list<array{samples:array<string,bool>,denom:int}> $parts
     * @param array<string,mixed> $options
     * @return array{0:int,1:int,2:array<string,mixed>}
     */
    function leftover_family_cell(array $parts, $merged, array $options)
    {
        $opt = nj_read_coerce_merge($options);
        $min = (int) $opt['min_samples'];
        $qualSamples = [];
        $qualDenom = 0;
        $belowSamples = [];
        $belowDenom = 0;
        $missingSamples = [];
        $anyQual = false;
        $anyBelow = false;
        foreach ($parts as $part) {
            $samples = isset($part['samples']) && is_array($part['samples']) ? $part['samples'] : [];
            $denom = isset($part['denom']) ? (int) $part['denom'] : 0;
            $qualifies = $denom >= 1 && !($min > 0 && $denom < $min);
            if ($qualifies) {
                $anyQual = true;
                $qualDenom += $denom;
                foreach ($samples as $sample => $unused) {
                    $qualSamples[$sample] = true;
                }
            } elseif ($denom >= 1) {
                $anyBelow = true;
                $belowDenom += $denom;
                foreach ($samples as $sample => $unused) {
                    $belowSamples[$sample] = true;
                }
            } else {
                foreach ($samples as $sample => $unused) {
                    $missingSamples[$sample] = true;
                }
            }
        }
        if ($merged) {
            if ($anyQual) {
                $count = count($qualSamples);

                return [$count, $qualDenom, leftover_cell_view($count, $qualDenom, $options)];
            }
            if ($missingSamples !== []) {
                $count = count($missingSamples);

                return [$count, 0, leftover_cell_view($count, 0, $options)];
            }
            if ($anyBelow) {
                return [0, 0, [
                    'text' => '-1',
                    'percent' => null,
                    'over' => false,
                    'suppressed' => true,
                    'missing' => false,
                ]];
            }

            return [0, 0, leftover_cell_view(0, 0, $options)];
        }
        if (count($parts) <= 1) {
            $part = $parts ? reset($parts) : ['samples' => [], 'denom' => 0];
            $samples = isset($part['samples']) && is_array($part['samples']) ? $part['samples'] : [];
            $count = count($samples);
            $denom = isset($part['denom']) ? (int) $part['denom'] : 0;

            return [$count, $denom, leftover_cell_view($count, $denom, $options)];
        }
        if ($anyQual) {
            $count = count($qualSamples);

            return [$count, $qualDenom, leftover_cell_view($count, $qualDenom, $options)];
        }
        if ($anyBelow) {
            return [0, 0, [
                'text' => '-1',
                'percent' => null,
                'over' => false,
                'suppressed' => true,
                'missing' => false,
            ]];
        }
        $count = count($missingSamples);

        return [$count, 0, leftover_cell_view($count, 0, $options)];
    }
}

if (!function_exists('leftover_table4')) {
    /**
     * One column per displayed variant and primer. A family merge removes the
     * subtype columns, including BA.1's neighbors, and keeps BA.1 separate.
     * Unmatched samples stay in the returned total and are not a column.
     *
     * @param list<array<string,mixed>> $rows
     * @param array<string,array<string,array<string,mixed>>> $meta
     * @param array<string,array<string,array<string,int>>> $denoms
     * @param list<string> $groupCodes
     * @param array<string,mixed> $options
     * @return array{rows:list<array<string,mixed>>,unmatched:array<string,int>}
     */
    function leftover_table4(array $rows, array $meta, array $denoms, array $groupCodes, array $options)
    {
        $opt = nj_read_coerce_merge($options);
        $dropOpt = $opt;
        $dropOpt['merge_delta'] = false;
        $dropOpt['merge_omicron'] = false;
        $dropOpt['merge_ba'] = false;
        $dropOpt['merge_xbb'] = false;
        $unmatchedSamples = [];
        $raw = [];
        foreach ($groupCodes as $code) {
            $unmatchedSamples[$code] = [];
        }
        $placed = [];
        foreach ($rows as $row) {
            $group = (string) $row['group_code'];
            if (!isset($unmatchedSamples[$group])) {
                continue;
            }
            $sample = (string) $row['sample_name'];
            $place = $group . "\t" . $sample;
            if (isset($placed[$place])) {
                continue;
            }
            $placed[$place] = true;
            $info = isset($meta[$group][$sample]) ? $meta[$group][$sample] : null;
            $variant = $info ? (string) $info['variant'] : '';
            $primer = $info ? (string) $info['primer'] : '';
            $eligible = $info && !empty($info['eligible']);
            if (!$eligible || nj_read_variant_key($variant, $dropOpt) === null || nj_read_primer_is_hidden($primer)) {
                $unmatchedSamples[$group][$sample] = true;
                continue;
            }
            $raw[$group][$variant][$primer][$sample] = true;
        }
        foreach ($denoms as $group => $variants) {
            if (!isset($unmatchedSamples[$group])) {
                continue;
            }
            foreach ($variants as $variant => $primers) {
                foreach ($primers as $primer => $ignored) {
                    if (nj_read_variant_key($variant, $dropOpt) === null || nj_read_primer_is_hidden($primer)) {
                        continue;
                    }
                    if (!isset($raw[$group][$variant][$primer])) {
                        $raw[$group][$variant][$primer] = [];
                    }
                }
            }
        }

        $columns = [];
        foreach ($raw as $group => $variants) {
            foreach ($variants as $variant => $primers) {
                foreach ($primers as $primer => $samples) {
                    $mergedKey = nj_read_variant_key($variant, $opt);
                    if ($mergedKey === null) {
                        continue;
                    }
                    $isMerged = leftover_family_merged($variant, $opt);
                    if ($isMerged) {
                        $key = "merge\t" . $mergedKey . "\t" . $primer;
                        $variantLabel = vcf_snv_variant_name($mergedKey);
                        $rawVariant = (string) $mergedKey;
                    } else {
                        $key = "raw\t" . $variant . "\t" . $primer;
                        $variantLabel = vcf_snv_variant_name($variant);
                        $rawVariant = (string) $variant;
                    }
                    if (!isset($columns[$key])) {
                        $columns[$key] = [
                            'variant' => $variantLabel,
                            'primer' => leftover_primer_short($primer),
                            'raw_variant' => $rawVariant,
                            'raw_primer' => (string) $primer,
                            'merged' => $isMerged,
                            'parts' => [],
                        ];
                    }
                    $partKey = $variant . "\t" . $primer;
                    $columns[$key]['parts'][$group][$partKey] = [
                        'samples' => $samples,
                        'denom' => isset($denoms[$group][$variant][$primer]) ? (int) $denoms[$group][$variant][$primer] : 0,
                    ];
                }
            }
        }
        $displayHits = [];
        foreach ($columns as $key => $column) {
            $displayHits[$column['variant'] . "\t" . $column['primer']][] = $key;
        }
        foreach ($displayHits as $keys) {
            if (count($keys) < 2) {
                continue;
            }
            foreach ($keys as $key) {
                $columns[$key]['variant'] .= ' [' . $columns[$key]['raw_variant'] . ']';
                $columns[$key]['primer'] .= ' [' . $columns[$key]['raw_primer'] . ']';
            }
        }

        $unmatched = [];
        foreach ($groupCodes as $code) {
            $unmatched[$code] = count($unmatchedSamples[$code]);
        }
        $out = [];
        foreach ($columns as $column) {
            $counts = [];
            $denomsOut = [];
            $text = [];
            $percent = [];
            $over = [];
            $view = [];
            foreach ($groupCodes as $code) {
                $parts = isset($column['parts'][$code]) ? array_values($column['parts'][$code]) : [];
                list($count, $denom, $cell) = leftover_family_cell($parts, !empty($column['merged']), $options);
                $counts[$code] = $count;
                $denomsOut[$code] = $denom;
                $text[$code] = $cell['text'];
                $percent[$code] = $cell['percent'];
                $over[$code] = $cell['over'];
                $view[$code] = $cell;
            }
            $out[] = [
                'variant' => $column['variant'],
                'primer' => $column['primer'],
                'counts' => $counts,
                'denoms' => $denomsOut,
                'text' => $text,
                'percent' => $percent,
                'over' => $over,
                'view' => $view,
            ];
        }
        usort($out, function ($a, $b) {
            $cmp = strcmp($a['variant'], $b['variant']);
            if ($cmp !== 0) {
                return $cmp;
            }

            return strcmp($a['primer'], $b['primer']);
        });

        return [
            'rows' => $out,
            'unmatched' => $unmatched,
        ];
    }
}

if (!function_exists('leftover_percent_text')) {
    function leftover_percent_text($percent)
    {
        if ($percent === null) {
            return '';
        }

        return number_format((float) $percent, 2, '.', '');
    }
}

if (!function_exists('leftover_csv_document')) {
    /**
     * Same numbers as the page. Tables 1 and 2 are combinations. Table 3 is
     * distinct samples. Counts and percents are separate, with groups as rows.
     * UTF-8 BOM, as on Junction groups.
     *
     * @param list<string> $groupCodes
     * @param array<string,mixed> $counts
     * @param array<string,mixed> $table4
     * @param array<string,mixed> $options
     */
    function leftover_csv_document($kind, array $groupCodes, array $counts, array $table4, array $options = [])
    {
        if ($groupCodes === []) {
            return "\xEF\xBB\xBFNo groups selected\n";
        }
        $shorts = [];
        foreach ($groupCodes as $code) {
            $shorts[] = leftover_group_short($code);
        }
        $opt = nj_read_coerce_merge($options);
        $lines = [];
        if ($kind === 'matrix') {
            $head = ['Offset', 'Overlap'];
            foreach ($shorts as $short) {
                $head[] = $short . ' combinations';
            }
            $lines[] = $head;
            foreach ($counts['matrix'] as $row) {
                $line = [$row['offset'], $row['overlap']];
                foreach ($groupCodes as $code) {
                    $line[] = (int) $row['counts'][$code];
                }
                $lines[] = $line;
            }
            if (!empty($counts['conflicts'])) {
                $lines[] = ['Review', 'combinations with more than one overlap label', (int) $counts['conflicts']];
            }
        } elseif ($kind === 'offset') {
            $head = ['Offset'];
            foreach ($shorts as $short) {
                $head[] = $short . ' combinations';
            }
            $lines[] = $head;
            foreach ($counts['offsets'] as $row) {
                $line = [$row['offset']];
                foreach ($groupCodes as $code) {
                    $line[] = (int) $row['counts'][$code];
                }
                $lines[] = $line;
            }
        } elseif ($kind === 'totals') {
            $head = ['Distinct samples'];
            foreach ($shorts as $short) {
                $head[] = $short . ' samples';
            }
            $lines[] = $head;
            $line = ['Distinct samples'];
            foreach ($groupCodes as $code) {
                $line[] = (int) $counts['totals'][$code];
            }
            $lines[] = $line;
        } else {
            $lines[] = [
                'Settings',
                'min_samples',
                (int) $opt['min_samples'],
                'show_below',
                !empty($opt['show_below']) ? 1 : 0,
                'merge_delta',
                !empty($opt['merge_delta']) ? 1 : 0,
                'merge_omicron',
                !empty($opt['merge_omicron']) ? 1 : 0,
                'major_only',
                !empty($opt['major_only']) ? 1 : 0,
            ];
            $head = ['Group'];
            foreach ($table4['rows'] as $row) {
                $head[] = $row['variant'] . ' ' . $row['primer'];
            }
            $lines[] = $head;
            $asPercent = $kind === 'percents';
            foreach ($groupCodes as $index => $code) {
                $line = [$shorts[$index]];
                foreach ($table4['rows'] as $row) {
                    $view = isset($row['view'][$code]) ? $row['view'][$code] : leftover_cell_view(0, 0, $opt);
                    if ($asPercent) {
                        $line[] = leftover_percent_cell($view);
                    } else {
                        $text = (string) $view['text'];
                        if (!empty($view['over']) && $text !== '') {
                            $text .= ' review';
                        }
                        $line[] = $text;
                    }
                }
                $lines[] = $line;
            }
        }
        $text = [];
        foreach ($lines as $line) {
            $text[] = nj_read_csv_line($line);
        }

        return "\xEF\xBB\xBF" . implode("\n", $text) . "\n";
    }
}

if (!function_exists('leftover_table_exists')) {
    function leftover_table_exists(mysqli $con)
    {
        return snv_pango_table_named_exists($con, 'leftover_read');
    }
}

if (!function_exists('leftover_fetch_rows')) {
    /**
     * Sequences stay in the table and are not loaded onto the page.
     *
     * @return list<array<string,mixed>>
     */
    function leftover_fetch_rows(mysqli $con, $endSide)
    {
        $stmt = $con->prepare(
            leftover_qualify_sql('SELECT group_code, end_side, sample_name, offset_nt, overlap_nt, beyond_nt, repeat_len
               FROM leftover_read
              WHERE end_side COLLATE utf8mb4_bin = ?
              ORDER BY id')
        );
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param('s', $endSide);
        if (!$stmt->execute()) {
            $stmt->close();

            return null;
        }
        $res = $stmt->get_result();
        if (!$res) {
            $stmt->close();

            return null;
        }
        $rows = [];
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $rows[] = [
                    'group_code' => (string) $row['group_code'],
                    'end_side' => (string) $row['end_side'],
                    'sample_name' => (string) $row['sample_name'],
                    'offset_nt' => (int) $row['offset_nt'],
                    'overlap_nt' => (int) $row['overlap_nt'],
                    'beyond_nt' => (int) $row['beyond_nt'],
                    'repeat_len' => (int) $row['repeat_len'],
                ];
            }
        }
        $stmt->close();

        return $rows;
    }
}

if (!function_exists('leftover_string_in')) {
    /**
     * @param list<string> $values
     * @param list<string> $params
     */
    function leftover_string_in(array $values, &$types, array &$params)
    {
        $slots = [];
        foreach ($values as $value) {
            $slots[] = '?';
            $types .= 's';
            $params[] = (string) $value;
        }

        return $slots ? implode(',', $slots) : "''";
    }
}

if (!function_exists('leftover_fetch_meta')) {
    /**
     * Eligible is the site's analyzed flag: PASS, a VCF, and the group sample list.
     *
     * @param list<string> $groupCodes
     * @param list<string> $sampleNames
     * @return array<string,array<string,array{variant:string,primer:string,eligible:bool}>>
     */
    function leftover_fetch_meta(mysqli $con, array $groupCodes, array $sampleNames)
    {
        $groupCodes = array_values(array_unique($groupCodes));
        $sampleNames = array_values(array_unique($sampleNames));
        if (!$groupCodes || !$sampleNames) {
            return [];
        }
        $types = '';
        $params = [];
        $groupIn = leftover_string_in($groupCodes, $types, $params);
        $sampleIn = leftover_string_in($sampleNames, $types, $params);
        $sql = leftover_qualify_sql('SELECT g.code, s.sample_name, m.variant_label, m.primer_label, e.eligible
                  FROM vcf_snv_group g
                  JOIN vcf_snv_sample s ON s.group_id = g.id
                  LEFT JOIN vcf_snv_sample_meta m ON m.sample_id = s.id
                  LEFT JOIN vcf_snv_sample_eligibility e ON e.sample_id = s.id
                 WHERE g.code COLLATE utf8mb4_bin IN (' . $groupIn . ')
                   AND s.sample_name COLLATE utf8mb4_bin IN (' . $sampleIn . ')');
        $stmt = $con->prepare($sql);
        if (!$stmt) {
            return null;
        }
        if (!$stmt->bind_param($types, ...$params) || !$stmt->execute()) {
            $stmt->close();

            return null;
        }
        $res = $stmt->get_result();
        if (!$res) {
            $stmt->close();

            return null;
        }
        $meta = [];
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $code = (string) $row['code'];
                $name = (string) $row['sample_name'];
                $meta[$code][$name] = [
                    'variant' => $row['variant_label'] === null ? '' : (string) $row['variant_label'],
                    'primer' => $row['primer_label'] === null ? '' : (string) $row['primer_label'],
                    'eligible' => (int) $row['eligible'] === 1,
                ];
            }
        }
        $stmt->close();

        return $meta;
    }
}

if (!function_exists('leftover_fetch_denoms')) {
    /**
     * Analyzed samples by stored variant and primer label. Same eligible flag as the site.
     *
     * @param list<string> $groupCodes
     * @return array<string,array<string,array<string,int>>>
     */
    function leftover_fetch_denoms(mysqli $con, array $groupCodes)
    {
        $groupCodes = array_values(array_unique($groupCodes));
        if (!$groupCodes) {
            return [];
        }
        $types = '';
        $params = [];
        $groupIn = leftover_string_in($groupCodes, $types, $params);
        $sql = leftover_qualify_sql('SELECT g.code, m.variant_label, m.primer_label, COUNT(*) AS n
                  FROM vcf_snv_group g
                  JOIN vcf_snv_sample s ON s.group_id = g.id
                  JOIN vcf_snv_sample_eligibility e ON e.sample_id = s.id AND e.eligible = 1
                  JOIN vcf_snv_sample_meta m ON m.sample_id = s.id
                 WHERE g.code COLLATE utf8mb4_bin IN (' . $groupIn . ')
                 GROUP BY g.code, m.variant_label, m.primer_label');
        $stmt = $con->prepare($sql);
        if (!$stmt) {
            return null;
        }
        if (!$stmt->bind_param($types, ...$params) || !$stmt->execute()) {
            $stmt->close();

            return null;
        }
        $res = $stmt->get_result();
        if (!$res) {
            $stmt->close();

            return null;
        }
        $denoms = [];
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $code = (string) $row['code'];
                $variant = (string) $row['variant_label'];
                $primer = (string) $row['primer_label'];
                $denoms[$code][$variant][$primer] = (int) $row['n'];
            }
        }
        $stmt->close();

        return $denoms;
    }
}

if (!function_exists('leftover_fixture_prefix')) {
    /**
     * A test may point every leftover and analyzed-sample read at disposable
     * tables. The web page does not define this, so it keeps the real names.
     */
    function leftover_fixture_prefix()
    {
        if (!defined('LEFTOVER_FIXTURE_PREFIX')) {
            return '';
        }
        $prefix = (string) LEFTOVER_FIXTURE_PREFIX;
        if (!preg_match('/^lofx[0-9]+_$/', $prefix)) {
            return '';
        }

        return $prefix;
    }
}

if (!function_exists('leftover_sql_name')) {
    function leftover_sql_name($name)
    {
        return leftover_fixture_prefix() . (string) $name;
    }
}

if (!function_exists('leftover_qualify_sql')) {
    function leftover_qualify_sql($sql)
    {
        $prefix = leftover_fixture_prefix();
        if ($prefix === '') {
            return (string) $sql;
        }
        $names = [
            'leftover_detail_load',
            'leftover_read_load',
            'vcf_snv_sample_eligibility',
            'vcf_snv_sample_meta',
            'vcf_snv_nj_catalog',
            'leftover_detail',
            'leftover_read',
            'leftover_file',
            'vcf_snv_sample',
            'vcf_snv_group',
        ];
        foreach ($names as $name) {
            $sql = preg_replace(
                '/(?<![A-Za-z0-9_])' . preg_quote($name, '/') . '(?![A-Za-z0-9_])/',
                $prefix . $name,
                (string) $sql
            );
        }

        return (string) $sql;
    }
}

if (!function_exists('leftover_named_table')) {
    function leftover_named_table(mysqli $con, $name)
    {
        return snv_pango_table_named_exists($con, leftover_sql_name($name));
    }
}

if (!function_exists('leftover_junction_schema')) {
    /**
     * absent: none of the junction tables. partial: a dropped or unfinished set.
     * ready: detail, file, and load tables are all present.
     */
    function leftover_junction_schema(mysqli $con)
    {
        $present = 0;
        foreach (['leftover_detail', 'leftover_file', 'leftover_detail_load'] as $name) {
            if (leftover_named_table($con, $name)) {
                $present++;
            }
        }
        if ($present === 0) {
            return 'absent';
        }
        if ($present < 3) {
            return 'partial';
        }

        return 'ready';
    }
}

if (!function_exists('leftover_snapshot_open')) {
    /**
     * @return string started, joined, or failed
     */
    function leftover_snapshot_open(mysqli $con)
    {
        $res = $con->query('SELECT @@in_transaction AS n');
        if (!$res) {
            return 'failed';
        }
        $row = $res->fetch_assoc();
        $res->free();
        if ((int) $row['n'] !== 0) {
            return 'joined';
        }
        if (!$con->begin_transaction(MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT)) {
            return 'failed';
        }

        return 'started';
    }
}

if (!function_exists('leftover_snapshot_close')) {
    function leftover_snapshot_close(mysqli $con, $mode)
    {
        if ($mode === 'started') {
            $con->query('COMMIT');
        }
    }
}

if (!function_exists('leftover_junction_active')) {
    /**
     * Empty junction tables leave the current page on leftover_read.
     */
    function leftover_junction_active(mysqli $con)
    {
        if (leftover_junction_schema($con) !== 'ready') {
            return false;
        }
        $files = $con->query(leftover_qualify_sql('SELECT COUNT(*) AS n FROM leftover_file'));
        $details = $con->query(leftover_qualify_sql('SELECT COUNT(*) AS n FROM leftover_detail'));
        if (!$files || !$details) {
            if ($files instanceof mysqli_result) {
                $files->free();
            }
            if ($details instanceof mysqli_result) {
                $details->free();
            }

            return null;
        }
        $n = (int) $files->fetch_assoc()['n'] + (int) $details->fetch_assoc()['n'];
        $files->free();
        $details->free();

        return $n > 0;
    }
}

if (!function_exists('leftover_table_column_exists')) {
    function leftover_table_column_exists(mysqli $con, $table, $column)
    {
        $stmt = $con->prepare(
            'SELECT COUNT(*) AS n FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
        );
        if (!$stmt) {
            return false;
        }
        $name = leftover_sql_name($table);
        $col = (string) $column;
        if (!$stmt->bind_param('ss', $name, $col) || !$stmt->execute()) {
            $stmt->close();

            return false;
        }
        $res = $stmt->get_result();
        $n = $res ? (int) $res->fetch_assoc()['n'] : 0;
        if ($res) {
            $res->free();
        }
        $stmt->close();

        return $n > 0;
    }
}

if (!function_exists('leftover_coord_display')) {
    /**
     * Catalog coordinates. A missing value is a hyphen, not a placeholder word.
     *
     * @param mixed $value
     */
    function leftover_coord_display($value)
    {
        if ($value === null || $value === '') {
            return '-';
        }

        return (string) (int) $value;
    }
}

if (!function_exists('leftover_fetch_junctions')) {
    /**
     * Available junctions come from the file registry. Start and end are read
     * from the catalog when those columns exist. Minimal synthetic tables that
     * only define size and tag still load.
     *
     * @return list<array{nj_size:int,coord_tag:string,nj_start:?int,nj_end:?int}>|null
     */
    function leftover_fetch_junctions(mysqli $con, $endSide)
    {
        $hasCatalog = leftover_named_table($con, 'vcf_snv_nj_catalog');
        $hasCoords = $hasCatalog
            && leftover_table_column_exists($con, 'vcf_snv_nj_catalog', 'nj_start')
            && leftover_table_column_exists($con, 'vcf_snv_nj_catalog', 'nj_end');
        if ($hasCoords) {
            $sql = 'SELECT DISTINCT f.nj_size, f.coord_tag, c.nj_start, c.nj_end
               FROM leftover_file f
               LEFT JOIN vcf_snv_nj_catalog c
                 ON c.nj_size = f.nj_size
                AND c.coord_tag COLLATE utf8mb4_bin = f.coord_tag COLLATE utf8mb4_bin
              WHERE f.end_side COLLATE utf8mb4_bin = ?
              ORDER BY f.nj_size, f.coord_tag';
        } else {
            $sql = 'SELECT DISTINCT nj_size, coord_tag
               FROM leftover_file
              WHERE end_side COLLATE utf8mb4_bin = ?
              ORDER BY nj_size, coord_tag';
        }
        $stmt = $con->prepare(leftover_qualify_sql($sql));
        if (!$stmt) {
            return null;
        }
        if (!$stmt->bind_param('s', $endSide) || !$stmt->execute()) {
            $stmt->close();

            return null;
        }
        $res = $stmt->get_result();
        if (!$res) {
            $stmt->close();

            return null;
        }
        $out = [];
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $start = null;
                $end = null;
                if ($hasCoords) {
                    $start = array_key_exists('nj_start', $row) && $row['nj_start'] !== null ? (int) $row['nj_start'] : null;
                    $end = array_key_exists('nj_end', $row) && $row['nj_end'] !== null ? (int) $row['nj_end'] : null;
                }
                $out[] = [
                    'nj_size' => (int) $row['nj_size'],
                    'coord_tag' => (string) $row['coord_tag'],
                    'nj_start' => $start,
                    'nj_end' => $end,
                ];
            }
        }
        $stmt->close();

        return $out;
    }
}

if (!function_exists('leftover_request_junction')) {
    /**
     * A size without a tag is rejected. The tag is never chosen from the size.
     *
     * @param array<string,mixed> $query
     * @return array{status:string,nj_size?:int,coord_tag?:string}
     */
    function leftover_request_junction(array $query)
    {
        if (!array_key_exists('NjSize', $query) && !array_key_exists('NjTag', $query) && isset($query['NjPick'])) {
            $parts = explode("\t", (string) $query['NjPick'], 2);
            if (count($parts) !== 2) {
                return ['status' => 'invalid'];
            }
            $query['NjSize'] = $parts[0];
            $query['NjTag'] = $parts[1];
        }
        $hasSize = array_key_exists('NjSize', $query);
        $hasTag = array_key_exists('NjTag', $query);
        if (!$hasSize && !$hasTag && !isset($query['NjSet'])) {
            return ['status' => 'missing'];
        }
        if (!$hasSize || !$hasTag || !preg_match('/^\d+$/', trim((string) $query['NjSize']))) {
            return ['status' => 'invalid'];
        }

        return [
            'status' => 'supplied',
            'nj_size' => (int) trim((string) $query['NjSize']),
            'coord_tag' => (string) $query['NjTag'],
        ];
    }
}

if (!function_exists('leftover_match_junction')) {
    /**
     * @param list<array{nj_size:int,coord_tag:string}> $available
     * @param array{status:string,nj_size?:int,coord_tag?:string} $requested
     * @return array{nj_size:int,coord_tag:string}|null
     */
    function leftover_match_junction(array $available, array $requested)
    {
        if (($requested['status'] ?? '') !== 'supplied') {
            return null;
        }
        foreach ($available as $item) {
            if ((int) $item['nj_size'] === (int) $requested['nj_size']
                && (string) $item['coord_tag'] === (string) $requested['coord_tag']) {
                return [
                    'nj_size' => (int) $item['nj_size'],
                    'coord_tag' => (string) $item['coord_tag'],
                ];
            }
        }

        return null;
    }
}

if (!function_exists('leftover_fetch_registered_groups')) {
    /**
     * @param array{nj_size:int,coord_tag:string} $junction
     * @return list<string>
     */
    function leftover_fetch_registered_groups(mysqli $con, array $junction, $endSide)
    {
        $stmt = $con->prepare(
            leftover_qualify_sql('SELECT group_code
               FROM leftover_file
              WHERE nj_size = ? AND coord_tag COLLATE utf8mb4_bin = ? AND end_side COLLATE utf8mb4_bin = ?
              ORDER BY group_code')
        );
        if (!$stmt) {
            return null;
        }
        $size = (int) $junction['nj_size'];
        $tag = (string) $junction['coord_tag'];
        if (!$stmt->bind_param('iss', $size, $tag, $endSide) || !$stmt->execute()) {
            $stmt->close();

            return null;
        }
        $res = $stmt->get_result();
        if (!$res) {
            $stmt->close();

            return null;
        }
        $rows = [];
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $rows[] = ['group_code' => (string) $row['group_code']];
            }
        }
        $stmt->close();

        return leftover_ordered_groups($rows);
    }
}

if (!function_exists('leftover_fetch_detail_rows')) {
    /**
     * @param array{nj_size:int,coord_tag:string} $junction
     * @param list<string> $groupCodes
     * @return list<array<string,mixed>>
     */
    function leftover_fetch_detail_rows(mysqli $con, $endSide, array $junction, array $groupCodes)
    {
        $groupCodes = array_values($groupCodes);
        if ($groupCodes === []) {
            return [];
        }
        $types = 'is';
        $size = (int) $junction['nj_size'];
        $tag = (string) $junction['coord_tag'];
        $params = [$size, $tag];
        $types .= 's';
        $params[] = (string) $endSide;
        $groupIn = leftover_string_in($groupCodes, $types, $params);
        $sql = leftover_qualify_sql('SELECT nj_size, coord_tag, group_code, end_side, sample_name, offset_nt, overlap_nt, beyond_nt, repeat_len
                  FROM leftover_detail
                 WHERE nj_size = ? AND coord_tag COLLATE utf8mb4_bin = ? AND end_side COLLATE utf8mb4_bin = ? AND group_code COLLATE utf8mb4_bin IN (' . $groupIn . ')
                 ORDER BY id');
        $stmt = $con->prepare($sql);
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param($types, ...$params);
        if (!$stmt->execute()) {
            $stmt->close();

            return null;
        }
        $res = $stmt->get_result();
        if (!$res) {
            $stmt->close();

            return null;
        }
        $rows = [];
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $rows[] = [
                    'nj_size' => (int) $row['nj_size'],
                    'coord_tag' => (string) $row['coord_tag'],
                    'group_code' => (string) $row['group_code'],
                    'end_side' => (string) $row['end_side'],
                    'sample_name' => (string) $row['sample_name'],
                    'offset_nt' => (int) $row['offset_nt'],
                    'overlap_nt' => (int) $row['overlap_nt'],
                    'beyond_nt' => (int) $row['beyond_nt'],
                    'repeat_len' => (int) $row['repeat_len'],
                ];
            }
        }
        $stmt->close();

        return $rows;
    }
}

if (!function_exists('leftover_catalog_exact_count')) {
    function leftover_catalog_exact_count(mysqli $con, $njSize, $coordTag)
    {
        if (!leftover_named_table($con, 'vcf_snv_nj_catalog')) {
            return 0;
        }
        $stmt = $con->prepare(leftover_qualify_sql('SELECT COUNT(*) AS n FROM vcf_snv_nj_catalog WHERE nj_size = ? AND coord_tag COLLATE utf8mb4_bin = ?'));
        if (!$stmt) {
            return 0;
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

if (!function_exists('leftover_registry_problem')) {
    /**
     * A loaded registry row with a different detail count is a data error.
     * A confirmed zero with no detail rows is not.
     */
    function leftover_registry_problem(mysqli $con, $endSide)
    {
        $message = 'The file registry does not match the stored rows.';
        $extra = $con->query(leftover_qualify_sql(
            'SELECT COUNT(*) AS n
               FROM leftover_detail d
               LEFT JOIN leftover_file f
                 ON f.nj_size = d.nj_size
                AND f.coord_tag COLLATE utf8mb4_bin = d.coord_tag COLLATE utf8mb4_bin
                AND f.group_code COLLATE utf8mb4_bin = d.group_code COLLATE utf8mb4_bin
                AND f.end_side COLLATE utf8mb4_bin = d.end_side COLLATE utf8mb4_bin
              WHERE f.nj_size IS NULL'
        ));
        if (!$extra) {
            return $message;
        }
        $extraN = (int) $extra->fetch_assoc()['n'];
        $extra->free();
        if ($extraN > 0) {
            return $message;
        }
        $res = $con->query(leftover_qualify_sql(
            'SELECT f.nj_size, f.coord_tag, f.status, f.review_status, f.row_count, f.source_bytes,
                    (SELECT COUNT(*) FROM leftover_detail d
                      WHERE d.nj_size = f.nj_size
                        AND d.coord_tag COLLATE utf8mb4_bin = f.coord_tag COLLATE utf8mb4_bin
                        AND d.group_code COLLATE utf8mb4_bin = f.group_code COLLATE utf8mb4_bin
                        AND d.end_side COLLATE utf8mb4_bin = f.end_side COLLATE utf8mb4_bin) AS n
               FROM leftover_file f
              WHERE f.end_side COLLATE utf8mb4_bin = \'' . $con->real_escape_string((string) $endSide) . '\''
        ));
        if (!$res) {
            return $message;
        }
        $keys = [];
        while ($row = $res->fetch_assoc()) {
            $status = (string) $row['status'];
            $review = (string) $row['review_status'];
            $count = (int) $row['row_count'];
            $n = (int) $row['n'];
            $keys[(int) $row['nj_size'] . "\t" . (string) $row['coord_tag']] = [(int) $row['nj_size'], (string) $row['coord_tag']];
            if ($review !== '' && $review !== 'populated_to_zero') {
                $res->free();

                return $message;
            }
            if ($status === 'confirmed_zero') {
                if ($n !== 0 || $count !== 0 || $review !== '' || (int) $row['source_bytes'] !== 0) {
                    $res->free();

                    return $message;
                }
                continue;
            }
            if ($status !== 'loaded' || $count !== $n || $n < 1) {
                $res->free();

                return $message;
            }
            if ($review === 'populated_to_zero' && $n < 1) {
                $res->free();

                return $message;
            }
        }
        $res->free();
        foreach ($keys as $pair) {
            if (leftover_catalog_exact_count($con, $pair[0], $pair[1]) !== 1) {
                return $message;
            }
        }
        if (leftover_named_table($con, 'vcf_snv_group')) {
            $gap = $con->query(leftover_qualify_sql(
                'SELECT f.group_code
                   FROM leftover_file f
                   LEFT JOIN vcf_snv_group g
                     ON g.code COLLATE utf8mb4_bin = f.group_code COLLATE utf8mb4_bin
                  WHERE f.end_side COLLATE utf8mb4_bin = \'' . $con->real_escape_string((string) $endSide) . '\'
                    AND g.code IS NULL
                  LIMIT 1'
            ));
            if (!$gap) {
                return $message;
            }
            $missingGroup = $gap->fetch_assoc();
            $gap->free();
            if (is_array($missingGroup)) {
                return $message;
            }
        }

        return null;
    }
}

if (!function_exists('leftover_viz_int')) {
    /**
     * Diagram cutoffs are integers of at least 1. Anything else uses the default.
     *
     * @param array<string,mixed> $query
     */
    function leftover_viz_int(array $query, $name, $default = 2)
    {
        $default = (int) $default;
        if ($default < 1) {
            $default = 2;
        }
        if (!isset($query[$name])) {
            return $default;
        }
        $raw = $query[$name];
        if (is_array($raw)) {
            $raw = end($raw);
        }
        $raw = trim((string) $raw);
        if (!preg_match('/^\d+$/', $raw)) {
            return $default;
        }
        $n = (int) $raw;

        return $n >= 1 ? $n : $default;
    }
}

if (!function_exists('leftover_viz_options')) {
    /**
     * Diagram-only cutoffs. They never change tables 1-5 or the CSV downloads.
     *
     * @param array<string,mixed> $query
     * @return array{min_groups:int,min_total:int}
     */
    function leftover_viz_options(array $query)
    {
        return [
            'min_groups' => leftover_viz_int($query, 'VizMinGroups', 2),
            'min_total' => leftover_viz_int($query, 'VizMinTotal', 2),
        ];
    }
}

if (!function_exists('leftover_repeat_len_from_rows')) {
    /**
     * Repeat length comes from the loaded rows. It is never hard-coded.
     *
     * @param list<array<string,mixed>> $rows
     */
    function leftover_repeat_len_from_rows(array $rows)
    {
        foreach ($rows as $row) {
            $n = isset($row['repeat_len']) ? (int) $row['repeat_len'] : 0;
            if ($n > 0) {
                return $n;
            }
        }

        return 0;
    }
}

if (!function_exists('leftover_viz_pair_stats')) {
    /**
     * @param array<string,mixed> $row
     * @param list<string> $groupCodes
     * @return array{hits:int,total:int}
     */
    function leftover_viz_pair_stats(array $row, array $groupCodes)
    {
        $hits = 0;
        $total = 0;
        foreach ($groupCodes as $code) {
            $n = isset($row['counts'][$code]) ? (int) $row['counts'][$code] : 0;
            $total += $n;
            if ($n > 0) {
                $hits++;
            }
        }

        return ['hits' => $hits, 'total' => $total];
    }
}

if (!function_exists('leftover_viz_rows')) {
    /**
     * Table 1 pairs that meet both diagram cutoffs, in table 1 order.
     *
     * @param list<array<string,mixed>> $matrix
     * @param list<string> $groupCodes
     * @return list<array<string,mixed>>
     */
    function leftover_viz_rows(array $matrix, array $groupCodes, $minGroups, $minTotal)
    {
        $minGroups = (int) $minGroups;
        $minTotal = (int) $minTotal;
        if ($minGroups < 1) {
            $minGroups = 1;
        }
        if ($minTotal < 1) {
            $minTotal = 1;
        }
        $out = [];
        foreach ($matrix as $row) {
            $stats = leftover_viz_pair_stats($row, $groupCodes);
            if ($stats['hits'] >= $minGroups && $stats['total'] >= $minTotal) {
                $row['group_hits'] = $stats['hits'];
                $row['total'] = $stats['total'];
                $out[] = $row;
            }
        }

        return $out;
    }
}

if (!function_exists('leftover_viz_overlap_tip')) {
    /**
     * Exact overlap ends at -overlap. A beyond-repeat label ends a short way
     * past the left edge of the repeat so the arrow is visibly longer without
     * inventing a nucleotide length.
     *
     * @return array{tip:int,beyond:bool}
     */
    function leftover_viz_overlap_tip($overlapLabel, $repeatLen)
    {
        $repeatLen = (int) $repeatLen;
        $label = (string) $overlapLabel;
        $beyond = $label !== '' && substr($label, -1) === '+';
        if ($beyond) {
            return ['tip' => -($repeatLen + 3), 'beyond' => true];
        }
        $overlap = (int) $label;
        if ($overlap < 0) {
            $overlap = 0;
        }

        return ['tip' => -$overlap, 'beyond' => false];
    }
}

if (!function_exists('leftover_viz_layout')) {
    /**
     * Nucleotide axis: 0 is the right edge of the repeat. Lengths stay to scale
     * (D-11). The blue placeholder is 15 nt. Beyond-repeat arrows extend 3 nt
     * past the left edge of the repeat.
     *
     * @param list<array<string,mixed>> $rows
     * @return array<string,mixed>
     */
    function leftover_viz_layout($repeatLen, array $rows, $pxPerNt = 8)
    {
        $repeatLen = (int) $repeatLen;
        $pxPerNt = (float) $pxPerNt;
        if ($pxPerNt <= 0) {
            $pxPerNt = 8.0;
        }
        $blueNt = 15;
        $beyondExtra = 3;
        $pad = 16.0;
        $axisMin = -($repeatLen + $blueNt);
        $axisMax = 0;
        foreach ($rows as $row) {
            $offset = isset($row['offset']) ? (int) $row['offset'] : 0;
            if ($offset > $axisMax) {
                $axisMax = $offset;
            }
        }
        $xOf = function ($nt) use ($axisMin, $pxPerNt, $pad) {
            return $pad + (((float) $nt - (float) $axisMin) * $pxPerNt);
        };
        $blueStart = -($repeatLen + $blueNt);
        $blueEnd = -$repeatLen;
        $repeatStart = -$repeatLen;
        $repeatEnd = 0;
        $laid = [];
        foreach ($rows as $row) {
            $offset = isset($row['offset']) ? (int) $row['offset'] : 0;
            $overlap = isset($row['overlap']) ? (string) $row['overlap'] : '0';
            $tipInfo = leftover_viz_overlap_tip($overlap, $repeatLen);
            $tail = $offset;
            $tip = (int) $tipInfo['tip'];
            $nt = abs($tail - $tip);
            $laid[] = [
                'offset' => $offset,
                'overlap' => $overlap,
                'tail' => $tail,
                'tip' => $tip,
                'nt' => $nt,
                'px' => $nt * $pxPerNt,
                'beyond' => !empty($tipInfo['beyond']),
                'tail_x' => $xOf($tail),
                'tip_x' => $xOf($tip),
                'total' => isset($row['total']) ? (int) $row['total'] : 0,
                'group_hits' => isset($row['group_hits']) ? (int) $row['group_hits'] : 0,
                'counts' => isset($row['counts']) && is_array($row['counts']) ? $row['counts'] : [],
            ];
        }
        $width = $xOf($axisMax) + $pad + 280.0;
        $rowH = 22.0;
        $height = 78.0 + (count($laid) * $rowH) + 28.0;

        return [
            'repeat_len' => $repeatLen,
            'px_per_nt' => $pxPerNt,
            'blue_nt' => $blueNt,
            'beyond_extra_nt' => $beyondExtra,
            'axis_min' => $axisMin,
            'axis_max' => $axisMax,
            'pad' => $pad,
            'width' => $width,
            'height' => $height,
            'blue' => [
                'start' => $blueStart,
                'end' => $blueEnd,
                'nt' => $blueNt,
                'px' => $blueNt * $pxPerNt,
                'start_x' => $xOf($blueStart),
                'end_x' => $xOf($blueEnd),
            ],
            'repeat' => [
                'start' => $repeatStart,
                'end' => $repeatEnd,
                'nt' => $repeatLen,
                'px' => $repeatLen * $pxPerNt,
                'start_x' => $xOf($repeatStart),
                'end_x' => $xOf($repeatEnd),
            ],
            'guides' => [$repeatStart, $repeatEnd],
            'rows' => $laid,
        ];
    }
}

if (!function_exists('leftover_viz_tick_step')) {
    function leftover_viz_tick_step($span)
    {
        $span = (int) $span;
        if ($span <= 20) {
            return 1;
        }
        if ($span <= 40) {
            return 2;
        }
        if ($span <= 80) {
            return 5;
        }

        return 10;
    }
}

if (!function_exists('leftover_viz_svg')) {
    /**
     * Inline SVG for the right-end leftover arrows. Gray flanking arrows from
     * the source figure are omitted.
     *
     * @param array<string,mixed> $layout
     * @param list<string> $groupCodes
     */
    function leftover_viz_svg(array $layout, array $groupCodes)
    {
        $w = (float) $layout['width'];
        $h = (float) $layout['height'];
        $repeatLen = (int) $layout['repeat_len'];
        $axisMin = (int) $layout['axis_min'];
        $axisMax = (int) $layout['axis_max'];
        $px = (float) $layout['px_per_nt'];
        $pad = (float) $layout['pad'];
        $xOf = function ($nt) use ($axisMin, $px, $pad) {
            return $pad + (((float) $nt - (float) $axisMin) * $px);
        };
        $html = '<svg xmlns="http://www.w3.org/2000/svg" width="' . htmlspecialchars((string) (int) ceil($w), ENT_QUOTES, 'UTF-8')
            . '" height="' . htmlspecialchars((string) (int) ceil($h), ENT_QUOTES, 'UTF-8')
            . '" viewBox="0 0 ' . htmlspecialchars((string) $w, ENT_QUOTES, 'UTF-8') . ' ' . htmlspecialchars((string) $h, ENT_QUOTES, 'UTF-8')
            . '" role="img" aria-label="Right-end leftover arrows">';
        $html .= '<defs>';
        $html .= '<marker id="lo-arr-r" markerUnits="userSpaceOnUse" markerWidth="10" markerHeight="8" refX="9" refY="4" orient="auto"><path d="M0,0 L10,4 L0,8 Z" fill="#1a6bb5"/></marker>';
        $html .= '<marker id="lo-arr-g" markerUnits="userSpaceOnUse" markerWidth="10" markerHeight="8" refX="9" refY="4" orient="auto"><path d="M0,0 L10,4 L0,8 Z" fill="#2e8b2e"/></marker>';
        $html .= '<marker id="lo-arr-l" markerUnits="userSpaceOnUse" markerWidth="10" markerHeight="8" refX="9" refY="4" orient="auto"><path d="M0,0 L10,4 L0,8 Z" fill="#c0392b"/></marker>';
        $html .= '</defs>';
        foreach ($layout['guides'] as $guide) {
            $gx = $xOf($guide);
            $html .= '<line x1="' . $gx . '" y1="8" x2="' . $gx . '" y2="' . ($h - 24) . '" stroke="#bbb" stroke-dasharray="3,3" />';
        }
        $yRef = 28.0;
        $blue = $layout['blue'];
        $repeat = $layout['repeat'];
        $html .= '<line x1="' . $blue['start_x'] . '" y1="' . $yRef . '" x2="' . $blue['end_x'] . '" y2="' . $yRef
            . '" stroke="#1a6bb5" stroke-width="4" marker-end="url(#lo-arr-r)" />';
        $html .= '<text x="' . ($blue['end_x'] - 8.0) . '" y="16" text-anchor="end" font-size="11" fill="#1a6bb5">read (+)</text>';
        $html .= '<line x1="' . $repeat['start_x'] . '" y1="' . $yRef . '" x2="' . $repeat['end_x'] . '" y2="' . $yRef
            . '" stroke="#2e8b2e" stroke-width="4" marker-end="url(#lo-arr-g)" />';
        $repeatTextX = $repeatLen >= 8 ? (($repeat['start_x'] + $repeat['end_x']) / 2) : ($repeat['start_x'] + 2.0);
        $repeatAnchor = $repeatLen >= 8 ? 'middle' : 'start';
        $html .= '<text x="' . $repeatTextX . '" y="16" text-anchor="' . $repeatAnchor . '" font-size="11" fill="#2e8b2e">repeat ('
            . $repeatLen . ' nt)</text>';
        $y = 56.0;
        foreach ($layout['rows'] as $row) {
            $tipX = (float) $row['tip_x'];
            $tailX = (float) $row['tail_x'];
            $dash = !empty($row['beyond']) ? ' stroke-dasharray="5,3"' : '';
            $groupWord = ((int) $row['group_hits'] === 1) ? 'group' : 'groups';
            $label = 'offset ' . (int) $row['offset'] . ', overlap ' . (string) $row['overlap']
                . ' (' . (int) $row['total'] . ' across ' . (int) $row['group_hits'] . ' ' . $groupWord . ')';
            $tips = [];
            foreach ($groupCodes as $code) {
                $n = isset($row['counts'][$code]) ? (int) $row['counts'][$code] : 0;
                $tips[] = leftover_group_short($code) . ' ' . $n;
            }
            $title = $label . '. ' . implode(', ', $tips);
            $labelX = $xOf($axisMax) + 12.0;
            $html .= '<g><title>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</title>';
            $html .= '<line x1="' . $tailX . '" y1="' . $y . '" x2="' . $tipX . '" y2="' . $y
                . '" stroke="#c0392b" stroke-width="3" marker-end="url(#lo-arr-l)"' . $dash . ' />';
            $html .= '<text x="' . $labelX . '" y="' . ($y + 4) . '" font-size="11" fill="#333">'
                . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</text></g>';
            $y += 22.0;
        }
        $axisY = $h - 16.0;
        $html .= '<line x1="' . $xOf($axisMin) . '" y1="' . $axisY . '" x2="' . $xOf($axisMax) . '" y2="' . $axisY . '" stroke="#333" />';
        $step = leftover_viz_tick_step($axisMax - $axisMin);
        $tick = $axisMin;
        if ($step > 1) {
            $tick = (int) (ceil($axisMin / $step) * $step);
        }
        for ($nt = $tick; $nt <= $axisMax; $nt += $step) {
            $tx = $xOf($nt);
            $html .= '<line x1="' . $tx . '" y1="' . $axisY . '" x2="' . $tx . '" y2="' . ($axisY + 4) . '" stroke="#333" />';
            $html .= '<text x="' . $tx . '" y="' . ($axisY + 14) . '" text-anchor="middle" font-size="10" fill="#333">' . (int) $nt . '</text>';
        }
        $html .= '</svg>';

        return $html;
    }
}

if (!function_exists('leftover_viz_empty_note')) {
    function leftover_viz_empty_note($before, $after, $minGroups, $minTotal)
    {
        $before = (int) $before;
        $after = (int) $after;
        $minGroups = (int) $minGroups;
        $minTotal = (int) $minTotal;
        if ($after > 0) {
            return '';
        }
        if ($before < 1) {
            return 'There are 0 offset-overlap pairs before filtering. Lower Min groups for diagram and Min total combinations for diagram to 1 to show rarer pairs.';
        }

        return 'The diagram shows 0 of ' . $before . ' offset-overlap pairs after the current cutoffs'
            . ' (min groups ' . $minGroups . ', min total ' . $minTotal . ').'
            . ' Lower Min groups for diagram and Min total combinations for diagram to 1 to show rarer pairs.';
    }
}

if (!function_exists('leftover_page_state')) {
    /**
     * @param array<string,mixed> $query
     * @return array<string,mixed>
     */
    function leftover_page_state(mysqli $con, array $query, $endSide = 'right')
    {
        $state = [
            'db_error' => null,
            'data_error' => null,
            'table_ready' => false,
            'mode' => 'legacy',
            'junctions' => [],
            'junction' => null,
            'junction_message' => '',
            'available' => [],
            'groups' => [],
            'has_rows' => false,
            'all_rows' => [],
            'counts' => ['matrix' => [], 'offsets' => [], 'totals' => [], 'conflicts' => 0],
            'table4' => ['rows' => [], 'unmatched' => []],
            'options' => leftover_effective_options($query),
        ];
        $snapshot = leftover_snapshot_open($con);
        if ($snapshot === 'failed') {
            $state['db_error'] = 'The leftover rows could not be read.';

            return $state;
        }
        try {
        $schema = leftover_junction_schema($con);
        $requested = leftover_request_junction($query);
        if ($schema === 'partial') {
            $state['table_ready'] = true;
            $state['mode'] = 'junction';
            $state['data_error'] = 'The junction tables are incomplete.';

            return $state;
        }
        $active = leftover_junction_active($con);
        if ($active === null) {
            $state['table_ready'] = true;
            $state['mode'] = 'junction';
            $state['data_error'] = 'The leftover rows could not be read.';

            return $state;
        }
        $legacy = leftover_table_exists($con);
        if (!$active && ($requested['status'] ?? '') === 'supplied') {
            $state['table_ready'] = true;
            $state['mode'] = 'junction';
            $state['data_error'] = 'That junction is not available.';

            return $state;
        }
        if (!$active && !$legacy) {
            $state['db_error'] = 'Leftover table is not installed. Import sql/leftover_read.sql, then load the row file from scripts/import_leftovers.py.';

            return $state;
        }
        $state['table_ready'] = true;
        if ($active) {
            $state['mode'] = 'junction';
            $problem = leftover_registry_problem($con, $endSide);
            if ($problem !== null) {
                $state['data_error'] = $problem;
                $junctions = leftover_fetch_junctions($con, $endSide);
                if ($junctions === null) {
                    $state['data_error'] = 'The leftover rows could not be read.';
                    $state['junctions'] = [];

                    return $state;
                }
                $state['junctions'] = $junctions;

                return $state;
            }
            $state['junctions'] = leftover_fetch_junctions($con, $endSide);
            if ($state['junctions'] === null) {
                $state['data_error'] = 'The leftover rows could not be read.';
                $state['junctions'] = [];

                return $state;
            }
            if ($requested['status'] === 'missing' && count($state['junctions']) === 1) {
                $state['junction'] = $state['junctions'][0];
            } elseif ($requested['status'] === 'missing') {
                $state['junction_message'] = 'Choose one junction. Results from more than one junction are not combined.';

                return $state;
            } else {
                $matched = leftover_match_junction($state['junctions'], $requested);
                if ($matched === null) {
                    $state['junction_message'] = 'That junction is not available. Choose the size and tag together.';

                    return $state;
                }
                $state['junction'] = $matched;
            }
            $available = leftover_fetch_registered_groups($con, $state['junction'], $endSide);
            if ($available === null) {
                $state['data_error'] = 'The leftover rows could not be read.';
                $state['available'] = [];

                return $state;
            }
            $state['available'] = $available;
            $state['groups'] = leftover_selected_groups($state['available'], $query);
            $submitted = leftover_submitted_groups($query);
            if (isset($query['GroupsSet']) && $submitted !== []) {
                $missing = [];
                foreach ($submitted as $code) {
                    if (!in_array($code, $state['available'], true)) {
                        $missing[] = $code;
                    }
                }
                if ($missing !== []) {
                    $picker = isset($query['NjPick']) && !array_key_exists('NjSize', $query) && !array_key_exists('NjTag', $query);
                    if ($picker && leftover_groups_registered_elsewhere($con, $state['junction'], $missing, $endSide)) {
                        $state['groups'] = leftover_selected_groups($state['available'], []);
                    } else {
                        $state['data_error'] = 'That group is not available for this junction.';
                        $state['all_rows'] = [];

                        return $state;
                    }
                }
            }
            $state['all_rows'] = leftover_fetch_detail_rows($con, $endSide, $state['junction'], $state['groups']);
            if ($state['all_rows'] === null) {
                $state['data_error'] = 'The leftover rows could not be read.';
                $state['all_rows'] = [];

                return $state;
            }
            $state['has_rows'] = true;
        } else {
            $fetched = leftover_fetch_rows($con, $endSide);
            if ($fetched === null) {
                $state['data_error'] = 'The leftover rows could not be read.';

                return $state;
            }
            $state['has_rows'] = $fetched !== [];
            $state['available'] = leftover_ordered_groups($fetched);
            $state['groups'] = leftover_selected_groups($state['available'], $query);
            $state['all_rows'] = leftover_rows_for_groups($fetched, $state['groups']);
        }
        if ($state['groups'] !== []) {
            $state['counts'] = leftover_counts($state['all_rows'], $state['groups']);
            $samples = [];
            foreach ($state['all_rows'] as $row) {
                $samples[] = (string) $row['sample_name'];
            }
            $meta = leftover_fetch_meta($con, $state['groups'], $samples);
            $denoms = leftover_fetch_denoms($con, $state['groups']);
            if ($meta === null || $denoms === null) {
                $state['data_error'] = 'The leftover rows could not be read.';
                $state['counts'] = ['matrix' => [], 'offsets' => [], 'totals' => [], 'conflicts' => 0];
                $state['all_rows'] = [];
                $state['table4'] = ['rows' => [], 'unmatched' => []];

                return $state;
            }
            $state['table4'] = leftover_table4($state['all_rows'], $meta, $denoms, $state['groups'], $state['options']);
        }

        return $state;
        } finally {
            leftover_snapshot_close($con, $snapshot);
        }
    }
}
