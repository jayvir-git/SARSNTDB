<?php
/**
 * Leftover counts. Synthetic rows only. No database and no packet files.
 */
require_once dirname(__DIR__) . '/leftovers_helpers.php';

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

function row($group, $sample, $offset, $overlap, $beyond = 0, $repeat = 20)
{
    return [
        'group_code' => $group,
        'end_side' => 'right',
        'sample_name' => $sample,
        'offset_nt' => $offset,
        'overlap_nt' => $overlap,
        'beyond_nt' => $beyond,
        'repeat_len' => $repeat,
    ];
}

expect(leftover_overlap_label(2, 0, 4) === '2', 'overlap inside the repeat stays a number');
expect(leftover_overlap_label(4, 0, 4) === '4', 'overlap equal to the repeat stays the length');
expect(leftover_overlap_label(4, 2, 4) === '4+', 'overlap past the repeat is the repeat length plus');
expect(leftover_primer_short('COVID-ARTIC-V4.1') === 'V4.1', 'V4.1 is the site primer abbreviation');
expect(leftover_primer_short('COVID-ARTIC-V3') === 'V3', 'V3 abbreviation is unchanged');

$incoming = [
    row('G', 'S1', 10, 8),
    row('G', 'S1', 10, 8),
    row('G', 'S1', 10, 9),
    row('G', 'S2', 10, 8),
];
$once = leftover_replace([], $incoming);
$twice = leftover_replace($once, $incoming);
expect(count($once) === 3, 'a repeated triple becomes one row and two overlaps stay two rows');
expect(count($twice) === 3, 'loading the same rows again leaves the count unchanged');

$other = leftover_replace($twice, [row('H', 'S9', 4, 1)]);
expect(count($other) === 4, 'replacing a second group keeps the first group');
$replaced = leftover_replace($other, [row('G', 'S3', 12, 8)]);
$gRows = 0;
$hRows = 0;
foreach ($replaced as $item) {
    if ($item['group_code'] === 'G') {
        $gRows++;
    }
    if ($item['group_code'] === 'H') {
        $hRows++;
    }
}
expect($gRows === 1 && $hRows === 1, 'a new load for a group replaces that group only');

function find_row(array $rows, $variant, $primer)
{
    foreach ($rows as $splitRow) {
        if ($splitRow['variant'] === $variant && $splitRow['primer'] === $primer) {
            return $splitRow;
        }
    }

    return null;
}

$groups = ['G'];
$distinct = [
    row('G', 'S1', 10, 8),
    row('G', 'S1', 10, 8),
    row('G', 'S1', 10, 9),
    row('G', 'S2', 10, 8),
    row('G', 'S4', 12, 4, 2, 4),
    row('G', 'S5', 12, 4, 3, 4),
    row('G', 'S6', 12, 4, 0, 4),
];
$counts = leftover_counts($distinct, $groups);
$byLabel = [];
foreach ($counts['matrix'] as $matrixRow) {
    $byLabel[$matrixRow['offset'] . '/' . $matrixRow['overlap']] = $matrixRow['counts']['G'];
}
expect($byLabel['10/8'] === 2 && $byLabel['10/9'] === 1, 'offset 10 splits into overlap 8 and 9');
expect($counts['offsets'][0]['offset'] === 10 && $counts['offsets'][0]['counts']['G'] === 3, 'offset 10 sums the overlaps');
expect($byLabel['12/4'] === 1 && $byLabel['12/4+'] === 2, 'beyond-repeat rows share one length-plus cell');
$matrixSum = 0;
foreach ($counts['matrix'] as $matrixRow) {
    $matrixSum += $matrixRow['counts']['G'];
}
$offsetSum = 0;
foreach ($counts['offsets'] as $offsetRow) {
    $offsetSum += $offsetRow['counts']['G'];
}
expect($matrixSum === 6 && $offsetSum === 6, 'tables 1 and 2 count the six combinations');
expect($counts['totals']['G'] === 5, 'table 3 counts the five samples');
expect($counts['conflicts'] === 0, 'the example has no overlap-label conflict');

$offsetPair = [
    row('G', 'S1', 10, 8),
    row('G', 'S1', 12, 8),
];
$offsetCounts = leftover_counts($offsetPair, $groups);
$offsetMatrix = 0;
foreach ($offsetCounts['matrix'] as $matrixRow) {
    $offsetMatrix += $matrixRow['counts']['G'];
}
expect($offsetMatrix === 2 && $offsetCounts['totals']['G'] === 1, 'two offsets for one sample stay two combinations and one sample');

$bothGroups = leftover_counts([
    row('G', 'S1', 10, 8),
    row('H', 'S1', 10, 8),
], ['G', 'H']);
expect($bothGroups['totals']['G'] === 1 && $bothGroups['totals']['H'] === 1, 'the same sample id in two groups counts once in each');

$sameLabel = [
    row('G', 'S1', 10, 8, 1, 4),
    row('G', 'S1', 10, 8, 2, 4),
];
$sameStored = leftover_dedupe($sameLabel);
$sameCounts = leftover_counts($sameLabel, $groups);
expect(count($sameStored) === 2, 'rows that differ only in the extra field both stay stored');
expect($sameCounts['totals']['G'] === 1 && $sameCounts['conflicts'] === 0, 'that combination is counted once when the label agrees');

$splitLabel = [
    row('G', 'S1', 10, 8, 0, 20),
    row('G', 'S1', 10, 8, 1, 20),
];
$splitStored = leftover_dedupe($splitLabel);
$splitCounts = leftover_counts($splitLabel, $groups);
$splitSum = 0;
foreach ($splitCounts['matrix'] as $matrixRow) {
    $splitSum += $matrixRow['counts']['G'];
}
expect(count($splitStored) === 2 && count($splitLabel) === 2, 'a label conflict does not discard stored rows');
expect($splitSum === 1 && $splitCounts['conflicts'] === 1, 'a label conflict is counted once and flagged');

$meta = [
    'G' => [
        'S1' => ['variant' => 'Delta (B.1.617.2-like)', 'primer' => 'COVID-ARTIC-V3', 'eligible' => true],
        'S2' => ['variant' => 'Delta (B.1.617.2-like)', 'primer' => 'COVID-ARTIC-V4.1', 'eligible' => true],
        'S4' => ['variant' => 'Probable Omicron', 'primer' => 'COVID-ARTIC-V3', 'eligible' => true],
        'S5' => ['variant' => 'Delta (AY.4.2-like)', 'primer' => 'COVID-ARTIC-V3', 'eligible' => false],
    ],
];
$denoms = [
    'G' => [
        'Delta (B.1.617.2-like)' => [
            'COVID-ARTIC-V3' => 40,
            'COVID-ARTIC-V4.1' => 10,
        ],
        'Delta (AY.4.2-like)' => ['COVID-ARTIC-V3' => 4],
    ],
];
$opt = leftover_page_options();
$split = leftover_table4($distinct, $meta, $denoms, $groups, $opt);
expect($split['unmatched']['G'] === 3, 'Probable, ineligible, and missing metadata are unmatched');
$repeatUnmatched = leftover_table4([
    row('G', 'S4', 10, 8),
    row('G', 'S4', 12, 9),
], $meta, $denoms, $groups, $opt);
expect($repeatUnmatched['unmatched']['G'] === 1, 'an unmatched sample with two combinations is counted once');

$v3 = find_row($split['rows'], 'Delta B.1.617.2', 'V3');
$v41 = find_row($split['rows'], 'Delta B.1.617.2', 'V4.1');
expect($v3 !== null && $v3['counts']['G'] === 1 && $v3['text']['G'] === '1', 'one sample with two combinations counts once');
expect($v41 !== null && $v41['primer'] === 'V4.1' && $v41['text']['G'] === '-1', 'table 4 says V4.1 and a name under the minimum shows -1');
expect(leftover_percent_cell(leftover_cell_view($v3['counts']['G'], $v3['denoms']['G'], $opt)) === '2.50', 'percent uses analyzed samples');

$mergeRows = [];
for ($i = 1; $i <= 10; $i++) {
    $mergeRows[] = row('G', 'L' . $i, 10, 8);
}
$mergeRows[] = row('G', 'Small1', 10, 9);
$mergeRows[] = row('G', 'Small2', 10, 9);
$mergeMeta = ['G' => []];
for ($i = 1; $i <= 10; $i++) {
    $mergeMeta['G']['L' . $i] = ['variant' => 'Delta (B.1.617.2-like)', 'primer' => 'COVID-ARTIC-V3', 'eligible' => true];
}
$mergeMeta['G']['Small1'] = ['variant' => 'Delta (AY.4.2-like)', 'primer' => 'COVID-ARTIC-V3', 'eligible' => true];
$mergeMeta['G']['Small2'] = ['variant' => 'Delta (AY.4.2-like)', 'primer' => 'COVID-ARTIC-V3', 'eligible' => true];
$mergeDenoms = [
    'G' => [
        'Delta (B.1.617.2-like)' => ['COVID-ARTIC-V3' => 40],
        'Delta (AY.4.2-like)' => ['COVID-ARTIC-V3' => 4],
    ],
];
$mergeOpt = leftover_page_options();
$mergeOpt['merge_delta'] = true;
$merged = leftover_table4($mergeRows, $mergeMeta, $mergeDenoms, $groups, $mergeOpt);
$mergedRow = find_row($merged['rows'], 'Delta', 'V3');
$smallRow = find_row($merged['rows'], 'Delta AY.4.2', 'V3');
expect($mergedRow !== null && $mergedRow['counts']['G'] === 10 && $mergedRow['text']['G'] === '10', 'a subtype under 30 stays out of the merged numerator');
expect($smallRow === null, 'Merge Delta removes the subtype column');
expect(leftover_percent_cell($mergedRow['view']['G']) === '25.00', 'the merged percent uses only the qualifying denominator');
$showOpt = $mergeOpt;
$showOpt['show_below'] = true;
$shown = leftover_table4($mergeRows, $mergeMeta, $mergeDenoms, $groups, $showOpt);
$shownSmall = find_row($shown['rows'], 'Delta AY.4.2', 'V3');
$shownMerged = find_row($shown['rows'], 'Delta', 'V3');
expect($shownSmall === null, 'Show Below does not restore a merged subtype column');
expect($shownMerged !== null && $shownMerged['counts']['G'] === 10 && $shownMerged['text']['G'] === '10', 'Show Below does not change a merged cell that already has a qualifying subtype');

$zeroDenoms = [
    'G' => [
        'Alpha (B.1.1.7-like)' => ['COVID-ARTIC-V3' => 30],
        'Delta (B.1.617.2-like)' => ['COVID-ARTIC-V3' => 29],
    ],
];
$zeroMeta = [
    'G' => [
        'Edge' => ['variant' => 'Delta (B.1.617.2-like)', 'primer' => 'COVID-ARTIC-V3', 'eligible' => true],
    ],
];
$zeroRows = [row('G', 'Edge', 10, 8)];
$at30 = leftover_page_options();
$zeroSplit = leftover_table4($zeroRows, $zeroMeta, $zeroDenoms, $groups, $at30);
$zeroRow = find_row($zeroSplit['rows'], 'Alpha B.1.1.7', 'V3');
$edgeRow = find_row($zeroSplit['rows'], 'Delta B.1.617.2', 'V3');
expect($zeroRow !== null && $zeroRow['text']['G'] === '0' && leftover_percent_text($zeroRow['percent']['G']) === '0.00', 'enough analyzed samples and no leftover sample show 0');
expect($edgeRow !== null && $edgeRow['text']['G'] === '-1', '29 analyzed samples is below the minimum of 30');
$at29 = $at30;
$at29['min_samples'] = 29;
$edgeShown = leftover_table4($zeroRows, $zeroMeta, $zeroDenoms, $groups, $at29);
$edgeAt29 = find_row($edgeShown['rows'], 'Delta B.1.617.2', 'V3');
expect($edgeAt29 !== null && $edgeAt29['text']['G'] === '1', 'a cutoff of 29 shows the same cell');

$overDenoms = ['G' => ['Delta (B.1.617.2-like)' => ['COVID-ARTIC-V3' => 1]]];
$overMeta = ['G' => []];
$overRows = [];
foreach (['P1', 'P2'] as $name) {
    $overRows[] = row('G', $name, 10, 8);
    $overMeta['G'][$name] = ['variant' => 'Delta (B.1.617.2-like)', 'primer' => 'COVID-ARTIC-V3', 'eligible' => true];
}
$overOpt = leftover_page_options();
$overOpt['min_samples'] = 1;
$overSplit = leftover_table4($overRows, $overMeta, $overDenoms, $groups, $overOpt);
$overRow = find_row($overSplit['rows'], 'Delta B.1.617.2', 'V3');
expect($overRow !== null && $overRow['text']['G'] === '2' && $overRow['over']['G'] === true, 'a numerator above its denominator is flagged');
expect(leftover_percent_cell(leftover_cell_view(2, 1, $overOpt)) === '200.00 review', 'the percent is not capped');

$omiMeta = ['G' => []];
$omiRows = [];
foreach (['BA2', 'BA5', 'AY', 'Small'] as $i => $name) {
    $omiRows[] = row('G', $name, 10, 8);
}
$omiMeta['G']['BA2'] = ['variant' => 'Omicron (BA.2-like)', 'primer' => 'COVID-ARTIC-V3', 'eligible' => true];
$omiMeta['G']['BA5'] = ['variant' => 'Omicron (BA.5-like)', 'primer' => 'COVID-ARTIC-V3', 'eligible' => true];
$omiMeta['G']['AY'] = ['variant' => 'Delta (AY.4.2-like)', 'primer' => 'COVID-ARTIC-V3', 'eligible' => true];
$omiMeta['G']['Small'] = ['variant' => 'Omicron (BA.4-like)', 'primer' => 'COVID-ARTIC-V3', 'eligible' => true];
$omiDenoms = [
    'G' => [
        'Omicron (BA.2-like)' => ['COVID-ARTIC-V3' => 40],
        'Omicron (BA.5-like)' => ['COVID-ARTIC-V3' => 40],
        'Delta (AY.4.2-like)' => ['COVID-ARTIC-V3' => 40],
        'Omicron (BA.4-like)' => ['COVID-ARTIC-V3' => 4],
    ],
];
$deltaOnly = leftover_page_options();
$deltaOnly['merge_delta'] = true;
$omicronOnly = leftover_page_options();
$omicronOnly['merge_omicron'] = true;
$bothMerges = leftover_page_options();
$bothMerges['merge_delta'] = true;
$bothMerges['merge_omicron'] = true;
$deltaSplit = leftover_table4($omiRows, $omiMeta, $omiDenoms, $groups, $deltaOnly);
$omicronSplit = leftover_table4($omiRows, $omiMeta, $omiDenoms, $groups, $omicronOnly);
$bothSplit = leftover_table4($omiRows, $omiMeta, $omiDenoms, $groups, $bothMerges);
expect(find_row($deltaSplit['rows'], 'Delta', 'V3') !== null && find_row($deltaSplit['rows'], 'Omicron BA.2', 'V3') !== null, 'Merge Delta leaves Omicron names separate');
expect(find_row($omicronSplit['rows'], 'Omicron', 'V3') !== null && find_row($omicronSplit['rows'], 'Omicron', 'V3')['counts']['G'] === 2, 'Merge Omicron counts the two large names once each');
expect(find_row($omicronSplit['rows'], 'Omicron BA.4', 'V3') === null, 'Merge Omicron removes the subtype under the minimum');
expect(find_row($omicronSplit['rows'], 'Delta AY.4.2', 'V3') !== null, 'Merge Omicron leaves Delta separate');
$bothOmi = find_row($bothSplit['rows'], 'Omicron', 'V3');
$bothDelta = find_row($bothSplit['rows'], 'Delta', 'V3');
expect($bothOmi !== null && $bothOmi['counts']['G'] === 2 && $bothDelta !== null && $bothDelta['counts']['G'] === 1, 'both merges apply together and do not double-count');
expect(find_row($bothSplit['rows'], 'Omicron BA.4', 'V3') === null && find_row($bothSplit['rows'], 'Delta AY.4.2', 'V3') === null, 'both merges remove both subtype columns');

$csvGroups = ['G'];
$csvCounts = leftover_counts($distinct, $csvGroups);
$csvSplit = leftover_table4($distinct, $meta, $denoms, $csvGroups, $opt);
$matrixCsv = leftover_csv_document('matrix', $csvGroups, $csvCounts, $csvSplit, $opt);
$offsetCsv = leftover_csv_document('offset', $csvGroups, $csvCounts, $csvSplit, $opt);
$totalsCsv = leftover_csv_document('totals', $csvGroups, $csvCounts, $csvSplit, $opt);
$countCsv = leftover_csv_document('counts', $csvGroups, $csvCounts, $csvSplit, $opt);
$percentCsv = leftover_csv_document('percents', $csvGroups, $csvCounts, $csvSplit, $opt);
$mergedCsv = leftover_csv_document('counts', $csvGroups, $csvCounts, $merged, $mergeOpt);
expect(substr($matrixCsv, 0, 3) === "\xEF\xBB\xBF", 'CSV starts with the UTF-8 BOM');
expect(strpos($matrixCsv, '%') === false && strpos($offsetCsv, '%') === false, 'tables 1 and 2 have no percent column');
expect(strpos($matrixCsv, 'combinations') !== false && strpos($offsetCsv, 'combinations') !== false, 'detail downloads name combination counts');
expect(strpos($totalsCsv, 'Distinct samples') !== false, 'the totals download says distinct samples');
expect(strpos($matrixCsv, '4+') !== false, 'the beyond-repeat label is in the CSV');
expect(strpos($countCsv, 'Unmatched') === false && strpos($percentCsv, 'Unmatched') === false, 'the variant downloads do not include Unmatched');
expect(strpos($countCsv, 'Delta B.1.617.2 V3') !== false && strpos($percentCsv, 'Delta B.1.617.2 V3') !== false && strpos($percentCsv, '2.50') !== false, 'counts and percents use the same columns and the page percent');
expect(strpos($countCsv, 'min_samples,30') !== false && strpos($mergedCsv, 'merge_delta,1') !== false, 'the variant download records the selected settings');
expect(strpos($mergedCsv, 'Delta V3') !== false && strpos($mergedCsv, "\nG,10\n") !== false, 'the merged download keeps only the qualifying count');
expect(strpos($countCsv, ',Delta V3') === false, 'the unmerged download does not invent a Delta family column');
expect(strpos($countCsv, 'V4.1') !== false, 'table 4 CSV uses the V4.1 header');

function label_count(array $rows, $variant, $primer)
{
    $n = 0;
    foreach ($rows as $row) {
        if ($row['variant'] === $variant && $row['primer'] === $primer) {
            $n++;
        }
    }

    return $n;
}

function labels_are_unique(array $rows)
{
    $seen = [];
    foreach ($rows as $row) {
        $key = $row['variant'] . "\t" . $row['primer'];
        if (isset($seen[$key])) {
            return false;
        }
        $seen[$key] = true;
    }

    return true;
}

$spanGroups = ['A', 'B', 'C', 'Z'];
$spanRows = [
    row('A', 'PA', 10, 8),
    row('B', 'PB', 10, 8),
];
$spanMeta = [
    'A' => ['PA' => ['variant' => 'Delta (B.1.617.2-like)', 'primer' => 'COVID-ARTIC-V3', 'eligible' => true]],
    'B' => ['PB' => ['variant' => 'Delta (B.1.617.2-like)', 'primer' => 'COVID-ARTIC-V3', 'eligible' => true]],
];
$spanDenoms = [
    'A' => ['Delta (B.1.617.2-like)' => ['COVID-ARTIC-V3' => 30]],
    'B' => ['Delta (B.1.617.2-like)' => ['COVID-ARTIC-V3' => 29]],
    'Z' => ['Delta (B.1.617.2-like)' => ['COVID-ARTIC-V3' => 40]],
];
$span = leftover_table4($spanRows, $spanMeta, $spanDenoms, $spanGroups, $opt);
$spanRow = find_row($span['rows'], 'Delta B.1.617.2', 'V3');
expect(label_count($span['rows'], 'Delta B.1.617.2', 'V3') === 1, 'one group at 30 and one at 29 share one row');
expect(labels_are_unique($span['rows']), 'default minimum with merges off has one row per label');
expect(
    $spanRow !== null && $spanRow['text']['A'] === '1' && $spanRow['text']['B'] === '-1',
    'the shared row shows 1 and -1'
);
expect($spanRow !== null && (int) $spanRow['denoms']['B'] === 29, 'the group under the minimum keeps its denominator');
expect($spanRow !== null && leftover_percent_text($spanRow['percent']['A']) === '3.33', 'the qualifying percent is 1 of 30');
expect($spanRow !== null && $spanRow['percent']['B'] === null, 'the suppressed cell has no percent');
expect($spanRow !== null && $spanRow['text']['Z'] === '0' && leftover_percent_text($spanRow['percent']['Z']) === '0.00', 'enough analyzed samples and no leftover is a real zero');
expect($spanRow !== null && $spanRow['text']['C'] === '' && $spanRow['percent']['C'] === null && (int) $spanRow['denoms']['C'] === 0, 'a group with no denominator stays blank');
$spanShow = $opt;
$spanShow['show_below'] = true;
$spanShown = leftover_table4($spanRows, $spanMeta, $spanDenoms, $spanGroups, $spanShow);
$spanShownRow = find_row($spanShown['rows'], 'Delta B.1.617.2', 'V3');
expect(label_count($spanShown['rows'], 'Delta B.1.617.2', 'V3') === 1, 'Show Below stays on the same row');
expect(
    $spanShownRow !== null && $spanShownRow['text']['A'] === '1' && $spanShownRow['text']['B'] === '1',
    'Show Below reveals both counts'
);
expect($spanShownRow !== null && leftover_percent_text($spanShownRow['percent']['B']) === '3.45', 'the revealed percent uses the 29 analyzed samples');
$spanCounts = leftover_counts($spanRows, $spanGroups);
$spanCsv = leftover_csv_document('counts', $spanGroups, $spanCounts, $span, $opt);
$spanPercentCsv = leftover_csv_document('percents', $spanGroups, $spanCounts, $span, $opt);
$spanShownCsv = leftover_csv_document('counts', $spanGroups, $spanCounts, $spanShown, $spanShow);
expect(substr_count($spanCsv, 'Delta B.1.617.2 V3') === 1, 'the CSV has the label once');
expect(strpos($spanCsv, "\nA,1\n") !== false && strpos($spanCsv, "\nB,-1\n") !== false && strpos($spanCsv, "\nZ,0\n") !== false && strpos($spanCsv, "\nC,\n") !== false, 'the CSV keeps -1, a blank missing cell, and a real zero');
expect(strpos($spanPercentCsv, "\nA,3.33\n") !== false && strpos($spanPercentCsv, "\nB,-1\n") !== false && strpos($spanPercentCsv, "\nZ,0.00\n") !== false, 'the percent CSV matches those cells');
expect(strpos($spanShownCsv, "\nB,1\n") !== false, 'the Show Below CSV reveals the unmerged count');

$mergeSpanRows = [
    row('A', 'PA', 10, 8),
    row('B', 'PB', 10, 8),
    row('A', 'OA', 10, 8),
    row('B', 'OB', 10, 8),
];
$mergeSpanMeta = [
    'A' => [
        'PA' => ['variant' => 'Delta (B.1.617.2-like)', 'primer' => 'COVID-ARTIC-V3', 'eligible' => true],
        'OA' => ['variant' => 'Omicron (BA.2-like)', 'primer' => 'COVID-ARTIC-V3', 'eligible' => true],
    ],
    'B' => [
        'PB' => ['variant' => 'Delta (AY.4.2-like)', 'primer' => 'COVID-ARTIC-V3', 'eligible' => true],
        'OB' => ['variant' => 'Omicron (BA.5-like)', 'primer' => 'COVID-ARTIC-V3', 'eligible' => true],
    ],
];
$mergeSpanDenoms = [
    'A' => [
        'Delta (B.1.617.2-like)' => ['COVID-ARTIC-V3' => 40],
        'Omicron (BA.2-like)' => ['COVID-ARTIC-V3' => 40],
    ],
    'B' => [
        'Delta (AY.4.2-like)' => ['COVID-ARTIC-V3' => 29],
        'Omicron (BA.5-like)' => ['COVID-ARTIC-V3' => 29],
    ],
];
$mergeViews = [
    'merges off' => $opt,
    'Merge Delta' => $deltaOnly,
    'Merge Omicron' => $omicronOnly,
    'both merges' => $bothMerges,
];
foreach ($mergeViews as $mergeName => $mergeView) {
    $mergeSpan = leftover_table4($mergeSpanRows, $mergeSpanMeta, $mergeSpanDenoms, ['A', 'B'], $mergeView);
    expect(labels_are_unique($mergeSpan['rows']), $mergeName . ' has one row per label');
}
$deltaSpan = leftover_table4($mergeSpanRows, $mergeSpanMeta, $mergeSpanDenoms, ['A', 'B'], $deltaOnly);
$deltaMerged = find_row($deltaSpan['rows'], 'Delta', 'V3');
$deltaOwn = find_row($deltaSpan['rows'], 'Delta AY.4.2', 'V3');
expect($deltaMerged !== null && $deltaMerged['counts']['A'] === 1 && $deltaMerged['text']['B'] === '-1', 'a group whose subtypes are all below the cutoff is -1 on the merged column');
expect($deltaOwn === null, 'Merge Delta removes the under-minimum subtype column');
$deltaShow = $deltaOnly;
$deltaShow['show_below'] = true;
$deltaShown = leftover_table4($mergeSpanRows, $mergeSpanMeta, $mergeSpanDenoms, ['A', 'B'], $deltaShow);
$deltaShownMerged = find_row($deltaShown['rows'], 'Delta', 'V3');
$deltaShownOwn = find_row($deltaShown['rows'], 'Delta AY.4.2', 'V3');
expect($deltaShownMerged !== null && $deltaShownMerged['text']['A'] === '1' && $deltaShownMerged['text']['B'] === '-1', 'Show Below keeps an all-below merged cell suppressed');
expect($deltaShownOwn === null, 'Show Below does not restore that subtype column');
$lowerMin = $deltaOnly;
$lowerMin['min_samples'] = 29;
$lowerSpan = leftover_table4($mergeSpanRows, $mergeSpanMeta, $mergeSpanDenoms, ['A', 'B'], $lowerMin);
$lowerDelta = find_row($lowerSpan['rows'], 'Delta', 'V3');
expect(labels_are_unique($lowerSpan['rows']), 'a minimum of 29 still has one row per label');
expect($lowerDelta !== null && $lowerDelta['text']['A'] === '1' && $lowerDelta['text']['B'] === '1', 'at 29 both Delta names are on the merged row');
expect(find_row($lowerSpan['rows'], 'Delta AY.4.2', 'V3') === null, 'the separate Delta name is not repeated after it qualifies');

$mixedRows = [];
$mixedMeta = ['G' => []];
for ($i = 1; $i <= 4; $i++) {
    $mixedRows[] = row('G', 'Wide' . $i, 10, 8);
    $mixedMeta['G']['Wide' . $i] = ['variant' => 'Delta (B.1.617.2-like)', 'primer' => 'COVID-ARTIC-V3', 'eligible' => true];
}
foreach (['Narrow1', 'Narrow2'] as $name) {
    $mixedRows[] = row('G', $name, 10, 8);
    $mixedMeta['G'][$name] = ['variant' => 'Delta (AY.4.2-like)', 'primer' => 'COVID-ARTIC-V3', 'eligible' => true];
}
$mixedDenoms = [
    'G' => [
        'Delta (B.1.617.2-like)' => ['COVID-ARTIC-V3' => 40],
        'Delta (AY.4.2-like)' => ['COVID-ARTIC-V3' => 12],
    ],
];
$mixedOff = ['min_samples' => 30, 'show_below' => false, 'merge_delta' => true, 'merge_omicron' => false, 'major_only' => true];
$mixedOn = $mixedOff;
$mixedOn['show_below'] = true;
$mixed = leftover_table4($mixedRows, $mixedMeta, $mixedDenoms, $groups, $mixedOff);
$mixedRow = find_row($mixed['rows'], 'Delta', 'V3');
expect($mixedRow !== null && $mixedRow['counts']['G'] === 4 && leftover_percent_cell($mixedRow['view']['G']) === '10.00', 'only the qualifying subtype enters the merged cell');
expect(find_row($mixed['rows'], 'Delta AY.4.2', 'V3') === null, 'the subtype below the cutoff has no column');
$mixedShown = leftover_table4($mixedRows, $mixedMeta, $mixedDenoms, $groups, $mixedOn);
$mixedShownRow = find_row($mixedShown['rows'], 'Delta', 'V3');
expect($mixedShownRow !== null && $mixedShownRow['counts']['G'] === 4 && leftover_percent_cell($mixedShownRow['view']['G']) === '10.00', 'Show Below does not change that merged cell');
expect(find_row($mixedShown['rows'], 'Delta AY.4.2', 'V3') === null, 'Show Below does not add the excluded subtype column');

$belowRows = [row('G', 'Left', 10, 8), row('G', 'Right', 10, 8)];
$belowMeta = [
    'G' => [
        'Left' => ['variant' => 'Delta (B.1.617.2-like)', 'primer' => 'COVID-ARTIC-V3', 'eligible' => true],
        'Right' => ['variant' => 'Delta (AY.4.2-like)', 'primer' => 'COVID-ARTIC-V3', 'eligible' => true],
    ],
];
$belowDenoms = [
    'G' => [
        'Delta (B.1.617.2-like)' => ['COVID-ARTIC-V3' => 20],
        'Delta (AY.4.2-like)' => ['COVID-ARTIC-V3' => 12],
    ],
];
$belowOpt = ['min_samples' => 30, 'show_below' => false, 'merge_delta' => true, 'merge_omicron' => false, 'major_only' => true];
$below = leftover_table4($belowRows, $belowMeta, $belowDenoms, $groups, $belowOpt);
$belowRow = find_row($below['rows'], 'Delta', 'V3');
expect($belowRow !== null && $belowRow['text']['G'] === '-1' && $belowRow['counts']['G'] === 0, 'every subtype below the cutoff leaves the merged cell at -1');
expect(find_row($below['rows'], 'Delta B.1.617.2', 'V3') === null && find_row($below['rows'], 'Delta AY.4.2', 'V3') === null, 'neither excluded subtype stands in for the family');
$belowOpt['show_below'] = true;
$belowShown = leftover_table4($belowRows, $belowMeta, $belowDenoms, $groups, $belowOpt);
$belowShownRow = find_row($belowShown['rows'], 'Delta', 'V3');
expect($belowShownRow !== null && $belowShownRow['text']['G'] === '-1' && leftover_percent_cell($belowShownRow['view']['G']) === '-1', 'Show Below keeps that merged cell at -1 in both tables');
$belowInspect = ['min_samples' => 30, 'show_below' => true, 'merge_delta' => false, 'merge_omicron' => false, 'major_only' => true];
$belowOpen = leftover_table4($belowRows, $belowMeta, $belowDenoms, $groups, $belowInspect);
expect(find_row($belowOpen['rows'], 'Delta B.1.617.2', 'V3')['text']['G'] === '1' && find_row($belowOpen['rows'], 'Delta AY.4.2', 'V3')['text']['G'] === '1', 'turning the merge off lets Show Below show each subtype');

$edgeDenoms = ['G' => ['Delta (B.1.617.2-like)' => ['COVID-ARTIC-V3' => 29], 'Delta (AY.4.2-like)' => ['COVID-ARTIC-V3' => 30]]];
$edgeRows = [row('G', 'At29', 10, 8), row('G', 'At30', 10, 8)];
$edgeMeta = [
    'G' => [
        'At29' => ['variant' => 'Delta (B.1.617.2-like)', 'primer' => 'COVID-ARTIC-V3', 'eligible' => true],
        'At30' => ['variant' => 'Delta (AY.4.2-like)', 'primer' => 'COVID-ARTIC-V3', 'eligible' => true],
    ],
];
$edgeOff = leftover_table4($edgeRows, $edgeMeta, $edgeDenoms, $groups, $mixedOff);
$edgeOn = leftover_table4($edgeRows, $edgeMeta, $edgeDenoms, $groups, $mixedOn);
$edgeOffRow = find_row($edgeOff['rows'], 'Delta', 'V3');
$edgeOnRow = find_row($edgeOn['rows'], 'Delta', 'V3');
expect($edgeOffRow !== null && $edgeOffRow['counts']['G'] === 1 && leftover_percent_cell($edgeOffRow['view']['G']) === '3.33', '29 stays out and 30 qualifies');
expect($edgeOnRow !== null && $edgeOnRow['counts']['G'] === 1 && leftover_percent_cell($edgeOnRow['view']['G']) === '3.33', 'Show Below does not bring the 29 back into the merge');

$repeatRows = [row('G', 'Twice', 10, 8), row('G', 'Twice', 20, 8)];
$repeatMeta = ['G' => ['Twice' => ['variant' => 'Delta (B.1.617.2-like)', 'primer' => 'COVID-ARTIC-V3', 'eligible' => true]]];
$repeatDenoms = ['G' => ['Delta (B.1.617.2-like)' => ['COVID-ARTIC-V3' => 40], 'Delta (AY.4.2-like)' => ['COVID-ARTIC-V3' => 40]]];
$repeatFamily = leftover_table4($repeatRows, $repeatMeta, $repeatDenoms, $groups, $mixedOff);
expect(find_row($repeatFamily['rows'], 'Delta', 'V3')['counts']['G'] === 1, 'one eligible sample is counted once inside the family');

$baRows = [row('G', 'Early', 10, 8), row('G', 'Later', 10, 8)];
$baMeta = [
    'G' => [
        'Early' => ['variant' => 'Omicron (BA.1-like)', 'primer' => 'COVID-ARTIC-V3', 'eligible' => true],
        'Later' => ['variant' => 'Omicron (BA.2-like)', 'primer' => 'COVID-ARTIC-V3', 'eligible' => true],
    ],
];
$baDenoms = ['G' => ['Omicron (BA.1-like)' => ['COVID-ARTIC-V3' => 40], 'Omicron (BA.2-like)' => ['COVID-ARTIC-V3' => 40]]];
$baMerged = leftover_table4($baRows, $baMeta, $baDenoms, $groups, ['min_samples' => 30, 'show_below' => false, 'merge_delta' => false, 'merge_omicron' => true, 'major_only' => true]);
expect(find_row($baMerged['rows'], 'Omicron BA.1', 'V3')['counts']['G'] === 1, 'BA.1 stays separate when Omicron is merged');
expect(find_row($baMerged['rows'], 'Omicron', 'V3')['counts']['G'] === 1, 'the other Omicron name uses the family column');

$rawRows = [row('G', 'Plain', 10, 8), row('G', 'Long', 10, 8)];
$rawMeta = [
    'G' => [
        'Plain' => ['variant' => 'Delta', 'primer' => 'COVID-ARTIC-V3', 'eligible' => true],
        'Long' => ['variant' => 'Delta (B.1.617.2-like)', 'primer' => 'COVID-ARTIC-V3', 'eligible' => true],
    ],
];
$rawDenoms = ['G' => ['Delta' => ['COVID-ARTIC-V3' => 40], 'Delta (B.1.617.2-like)' => ['COVID-ARTIC-V3' => 40]]];
$rawMerged = leftover_table4($rawRows, $rawMeta, $rawDenoms, $groups, $mixedOff);
expect(find_row($rawMerged['rows'], 'Delta', 'V3')['counts']['G'] === 2 && find_row($rawMerged['rows'], 'Delta B.1.617.2', 'V3') === null, 'a raw label with the family name joins that column');
$rawOpen = leftover_table4($rawRows, $rawMeta, $rawDenoms, $groups, ['min_samples' => 30, 'show_below' => false, 'merge_delta' => false, 'merge_omicron' => false, 'major_only' => true]);
expect(find_row($rawOpen['rows'], 'Delta', 'V3')['counts']['G'] === 1 && find_row($rawOpen['rows'], 'Delta B.1.617.2', 'V3')['counts']['G'] === 1, 'with the merge off those labels stay separate');

$longA = [];
$longB = [];
for ($i = 1; $i <= 13; $i++) {
    $longA[] = sprintf('SynthGroup%02d', $i);
    $longB[] = sprintf('SynthGroup%02d', $i + 1);
}
$nameA = leftover_download_name('counts', $longA);
$nameB = leftover_download_name('counts', $longB);
expect($nameA !== $nameB, 'two long selections of the same size get different filenames');
expect(strpos($nameA, 'leftovers-counts_') === 0 && preg_match('/_[0-9a-f]{8}\.csv$/', $nameA) === 1, 'a long selection keeps a readable prefix and a short digest');
expect($nameA === leftover_download_name('counts', $longA), 'the same selection keeps the same filename');
expect(nj_read_download_group_token($longA) === '13groups' && nj_read_download_group_token($longB) === '13groups', 'the shared helper would have collapsed both selections');
expect(leftover_download_name('matrix', []) === 'leftovers-offset-overlap_none.csv', 'an empty selection has a distinct filename');
$emptyCsv = leftover_csv_document('counts', [], ['matrix' => [], 'offsets' => [], 'totals' => [], 'conflicts' => 0], ['rows' => [], 'unmatched' => []], $opt);
expect(strpos($emptyCsv, 'No groups selected') !== false && strpos($emptyCsv, 'Unmatched') === false, 'an empty selection says so in the download');
$manyGroups = [];
$manyRows = [];
$manyMeta = [];
$manyDenoms = [];
for ($i = 1; $i <= 13; $i++) {
    $code = sprintf('SynthGroup%02d', $i);
    $manyGroups[] = $code;
    $manyRows[] = row($code, 'S', 10, 8);
    $manyMeta[$code] = ['S' => ['variant' => 'Alpha (B.1.1.7-like)', 'primer' => 'COVID-ARTIC-V3', 'eligible' => true]];
    $manyDenoms[$code] = ['Alpha (B.1.1.7-like)' => ['COVID-ARTIC-V3' => 40]];
}
$many = leftover_table4($manyRows, $manyMeta, $manyDenoms, $manyGroups, $opt);
$manyRow = find_row($many['rows'], 'Alpha B.1.1.7', 'V3');
expect($manyRow !== null && count($manyRow['counts']) === 13 && $manyRow['text']['SynthGroup13'] === '1', 'thirteen groups stay in one table');
$manyCsv = leftover_csv_document('counts', $manyGroups, leftover_counts($manyRows, $manyGroups), $many, $opt);
expect(substr_count($manyCsv, "\n") === 15, 'thirteen group rows stay in the download');

$available = ['Est-mix', 'NJ-PRJNA708324', 'S_Afr-PRJNA636748', 'VA', 'Extra-group'];
expect(leftover_selected_groups($available, []) === ['Est-mix', 'NJ-PRJNA708324', 'S_Afr-PRJNA636748', 'VA'], 'the first visit selects the loaded preferred groups');
expect(leftover_selected_groups(['Only-one', 'Only-two'], []) === ['Only-one', 'Only-two'], 'groups outside that set default to every loaded group');
expect(leftover_selected_groups($available, ['GroupsSet' => '1']) === [], 'an explicit empty selection stays empty');
expect(leftover_selected_groups($available, ['GroupsSet' => '1', 'Group' => ['VA', 'Missing']]) === ['VA'], 'an unknown group is ignored and the selection order follows the loaded groups');

$forced = leftover_effective_options([
    'Major' => '0',
    'HideBa1' => '1',
    'MergeBa' => '1',
    'MergeXbb' => '1',
    'MergeDelta' => '1',
    'ShowBelow' => '0',
    'MinSamples' => '30',
]);
$plain = leftover_effective_options(['MergeDelta' => '1', 'MinSamples' => '30']);
expect($forced === $plain, 'extra Junction Groups flags do not change the Leftovers options');
expect($forced['major_only'] === true && $forced['hide_ba1'] === false && $forced['merge_ba'] === false && $forced['merge_xbb'] === false && $forced['merge_delta'] === true, 'major variants stay on, BA.1 stays visible, and the unsupported merges stay off');
$export = leftover_export_query('counts', $forced, ['G']);
expect(!isset($export['HideBa1']) && !isset($export['MergeBa']) && !isset($export['MergeXbb']) && $export['Major'] === '1' && $export['MergeDelta'] === '1', 'a download link carries the same effective options');
$otherRows = [row('G', 'E1', 10, 8), row('G', 'D1', 10, 8), row('G', 'B1', 10, 8)];
$otherMeta = ['G' => [
    'E1' => ['variant' => 'Epsilon', 'primer' => 'COVID-ARTIC-V3', 'eligible' => true],
    'D1' => ['variant' => 'Delta (B.1.617.2-like)', 'primer' => 'COVID-ARTIC-V3', 'eligible' => true],
    'B1' => ['variant' => 'Omicron (BA.1-like)', 'primer' => 'COVID-ARTIC-V3', 'eligible' => true],
]];
$otherDenoms = ['G' => [
    'Epsilon' => ['COVID-ARTIC-V3' => 40],
    'Delta (B.1.617.2-like)' => ['COVID-ARTIC-V3' => 40],
    'Omicron (BA.1-like)' => ['COVID-ARTIC-V3' => 40],
]];
$otherCounts = leftover_counts($otherRows, $groups);
$otherTable = leftover_table4($otherRows, $otherMeta, $otherDenoms, $groups, $forced);
$otherCsv = leftover_csv_document('counts', $groups, $otherCounts, $otherTable, $forced);
$directCsv = leftover_csv_document('counts', $groups, $otherCounts, leftover_table4($otherRows, $otherMeta, $otherDenoms, $groups, $plain), $plain);
expect($otherCsv === $directCsv, 'a direct export uses the same options as the page');
expect(strpos($otherCsv, 'Epsilon') === false && strpos($otherCsv, 'Omicron BA.1') !== false, 'forced options keep BA.1 and leave out a non-major label');
$baForced = leftover_table4(
    [row('G', 'L2', 10, 8)],
    ['G' => ['L2' => ['variant' => 'Omicron (BA.2-like)', 'primer' => 'COVID-ARTIC-V3', 'eligible' => true]]],
    ['G' => ['Omicron (BA.2-like)' => ['COVID-ARTIC-V3' => 40]]],
    ['G'],
    leftover_effective_options(['MergeBa' => '1', 'MergeXbb' => '1'])
);
expect(find_row($baForced['rows'], 'Omicron BA.2', 'V3') !== null && find_row($baForced['rows'], 'BA.2–5', 'V3') === null, 'Merge BA and Merge XBB from the query stay off');
expect(strpos($otherCsv, 'major_only,1') !== false && strpos($otherCsv, 'merge_ba') === false, 'the settings row records the effective options');

function primer_order_table($v41First)
{
    $rows = [];
    $meta = ['G' => []];
    $add = function ($sample, $primer) use (&$rows, &$meta) {
        $rows[] = row('G', $sample, 10, 8);
        $meta['G'][$sample] = ['variant' => 'Delta (B.1.617.2-like)', 'primer' => $primer, 'eligible' => true];
    };
    if ($v41First) {
        $add('A1', 'COVID-ARTIC-V4.1');
        $add('A2', 'COVID-ARTIC-V4.1');
        $add('B1', 'COVID-ARTIC-V4-1');
    } else {
        $add('B1', 'COVID-ARTIC-V4-1');
        $add('A1', 'COVID-ARTIC-V4.1');
        $add('A2', 'COVID-ARTIC-V4.1');
    }
    $denoms = ['G' => ['Delta (B.1.617.2-like)' => ['COVID-ARTIC-V4.1' => 40, 'COVID-ARTIC-V4-1' => 20]]];

    return leftover_table4($rows, $meta, $denoms, ['G'], leftover_page_options());
}
function cell_signature(array $table)
{
    $out = [];
    foreach ($table['rows'] as $splitRow) {
        $out[] = $splitRow['counts']['G'] . ':' . $splitRow['text']['G'] . ':' . leftover_percent_cell($splitRow['view']['G']);
    }
    sort($out);

    return $out;
}
$primerForward = primer_order_table(true);
$primerReverse = primer_order_table(false);
expect(cell_signature($primerForward) === cell_signature($primerReverse), 'primer spelling order does not change the cells');
expect(cell_signature($primerForward) === ['1:-1:-1', '2:2:5.00'], 'each raw primer keeps its own numerator and denominator');

function display_pair_table($firstRaw)
{
    $rows = [];
    $meta = ['G' => []];
    $pairs = [
        ['S1', 'Delta (AY.4-like)'],
        ['S2', 'Delta AY.4'],
    ];
    if (!$firstRaw) {
        $pairs = array_reverse($pairs);
    }
    foreach ($pairs as $pair) {
        $rows[] = row('G', $pair[0], 10, 8);
        $meta['G'][$pair[0]] = ['variant' => $pair[1], 'primer' => 'COVID-ARTIC-V3', 'eligible' => true];
    }
    $denoms = ['G' => [
        'Delta (AY.4-like)' => ['COVID-ARTIC-V3' => 20],
        'Delta AY.4' => ['COVID-ARTIC-V3' => 20],
    ]];

    return leftover_table4($rows, $meta, $denoms, ['G'], leftover_page_options());
}
$displayForward = display_pair_table(true);
$displayReverse = display_pair_table(false);
expect(cell_signature($displayForward) === cell_signature($displayReverse), 'display-label order does not pool the cells');
expect(count($displayForward['rows']) === 2 && cell_signature($displayForward) === ['1:-1:-1', '1:-1:-1'], 'two subthreshold raw labels stay separate when their denominators would add to 40');
$displayShown = leftover_page_options();
$displayShown['show_below'] = true;
$shownPairs = leftover_table4(
    [row('G', 'S1', 10, 8), row('G', 'S2', 10, 8)],
    ['G' => [
        'S1' => ['variant' => 'Delta (AY.4-like)', 'primer' => 'COVID-ARTIC-V3', 'eligible' => true],
        'S2' => ['variant' => 'Delta AY.4', 'primer' => 'COVID-ARTIC-V3', 'eligible' => true],
    ]],
    ['G' => [
        'Delta (AY.4-like)' => ['COVID-ARTIC-V3' => 20],
        'Delta AY.4' => ['COVID-ARTIC-V3' => 20],
    ]],
    ['G'],
    $displayShown
);
expect(count($shownPairs['rows']) === 2 && cell_signature($shownPairs) === ['1:1:5.00', '1:1:5.00'], 'Show Below reveals each subthreshold raw label on its own');

$splitDenoms = ['G' => [
    'Delta (AY.4-like)' => ['COVID-ARTIC-V3' => 40],
    'Delta AY.4' => ['COVID-ARTIC-V3' => 12],
]];
$splitRows = [row('G', 'Q1', 10, 8), row('G', 'E2', 10, 8)];
$splitMeta = ['G' => [
    'Q1' => ['variant' => 'Delta (AY.4-like)', 'primer' => 'COVID-ARTIC-V3', 'eligible' => true],
    'E2' => ['variant' => 'Delta AY.4', 'primer' => 'COVID-ARTIC-V3', 'eligible' => true],
]];
$splitOpen = leftover_table4($splitRows, $splitMeta, $splitDenoms, ['G'], leftover_page_options());
expect(cell_signature($splitOpen) === ['1:-1:-1', '1:1:2.50'], 'one qualifying raw label does not absorb the excluded one when merges are off');

$samePrefixA = leftover_download_name('counts', ['AAAAAAAA111', 'AAAAAAAA222']);
$samePrefixB = leftover_download_name('counts', ['AAAAAAAA333', 'AAAAAAAA444']);
expect($samePrefixA !== $samePrefixB && strpos($samePrefixA, 'AAAAAAAA') !== false && preg_match('/_[0-9a-f]{8}\.csv$/', $samePrefixA) === 1, 'unknown groups that share an abbreviation do not share a filename');
$longOne = leftover_download_name('counts', ['LongnameOne']);
$longTwo = leftover_download_name('counts', ['LongnameTwo']);
expect($longOne !== $longTwo && strpos($longOne, 'Longname') !== false && strpos($longTwo, 'Longname') !== false, 'a truncated group name keeps a readable prefix and a disambiguator');
$junctionOne = leftover_download_name('counts', ['Est-mix'], ['nj_size' => 100, 'coord_tag' => 'aa']);
$junctionTwo = leftover_download_name('counts', ['Est-mix'], ['nj_size' => 100, 'coord_tag' => 'bb']);
expect($junctionOne !== $junctionTwo && strpos($junctionOne, '100_aa') !== false && strpos($junctionTwo, '100_bb') !== false && strpos($junctionOne, 'Est') !== false, 'downloads include the size and tag');

$scopeRow = function ($size, $tag, $sample) {
    $item = row('G', $sample, 10, 8);
    $item['nj_size'] = $size;
    $item['coord_tag'] = $tag;

    return $item;
};
$storedScopes = leftover_replace(
    [$scopeRow(100, 'aa', 'S1'), $scopeRow(100, 'bb', 'S1')],
    [$scopeRow(100, 'aa', 'S2')]
);
$keptScopes = ['aa' => 0, 'bb' => 0];
foreach ($storedScopes as $item) {
    $keptScopes[$item['coord_tag']]++;
}
expect($keptScopes['aa'] === 1 && $keptScopes['bb'] === 1 && $storedScopes[0]['sample_name'] !== $storedScopes[1]['sample_name'], 'replacing one junction leaves the other junction sample in place');

expect(leftover_coord_display(null) === '-' && leftover_coord_display('') === '-' && leftover_coord_display(12) === '12', 'a missing catalog coordinate is a hyphen');
expect(leftover_viz_options([]) === ['min_groups' => 2, 'min_total' => 2], 'diagram cutoffs default to 2 and 2');
expect(leftover_viz_options(['VizMinGroups' => '1', 'VizMinTotal' => '1']) === ['min_groups' => 1, 'min_total' => 1], 'diagram cutoffs can be lowered to 1');
expect(leftover_viz_options(['VizMinGroups' => '0', 'VizMinTotal' => 'x']) === ['min_groups' => 2, 'min_total' => 2], 'invalid diagram cutoffs keep the defaults');

$vizGroups = ['G', 'H', 'K'];
$vizMatrixRows = leftover_counts([
    row('G', 'S1', 4, 2, 0, 8),
    row('G', 'S2', 4, 2, 0, 8),
    row('H', 'S3', 4, 2, 0, 8),
    row('G', 'S4', 6, 3, 0, 8),
    row('K', 'S5', 9, 8, 1, 8),
    row('H', 'S6', 9, 8, 1, 8),
    row('G', 'S7', 9, 8, 1, 8),
], $vizGroups);
$defaultViz = leftover_viz_rows($vizMatrixRows['matrix'], $vizGroups, 2, 2);
$defaultKeys = [];
foreach ($defaultViz as $vizRow) {
    $defaultKeys[] = $vizRow['offset'] . '/' . $vizRow['overlap'];
}
expect($defaultKeys === ['4/2', '9/8+'], 'default diagram cutoffs keep pairs in at least two groups with total at least 2');
$lowerViz = leftover_viz_rows($vizMatrixRows['matrix'], $vizGroups, 1, 1);
$lowerKeys = [];
foreach ($lowerViz as $vizRow) {
    $lowerKeys[] = $vizRow['offset'] . '/' . $vizRow['overlap'];
}
expect($lowerKeys === ['4/2', '6/3', '9/8+'], 'lowering both diagram cutoffs to 1 keeps every table 1 pair');
$oneGroupViz = leftover_viz_rows($vizMatrixRows['matrix'], ['G'], 2, 2);
expect($oneGroupViz === [], 'one selected group cannot meet a minimum of two groups');
$oneGroupLower = leftover_viz_rows($vizMatrixRows['matrix'], ['G'], 1, 1);
expect(count($oneGroupLower) === 3, 'one selected group can show pairs when both diagram cutoffs are 1');
$zeroViz = leftover_viz_rows([], ['G', 'H'], 2, 2);
expect($zeroViz === [], 'a confirmed-zero selection has no diagram pairs');
$plainCounts = leftover_counts([
    row('G', 'S1', 4, 2, 0, 8),
    row('H', 'S3', 4, 2, 0, 8),
], ['G', 'H']);
$plainCsv = leftover_csv_document('matrix', ['G', 'H'], $plainCounts, ['rows' => [], 'unmatched' => []], leftover_page_options());
$filteredCsv = leftover_csv_document('matrix', ['G', 'H'], $plainCounts, ['rows' => [], 'unmatched' => []], leftover_effective_options(['VizMinGroups' => '9', 'VizMinTotal' => '9']));
expect($plainCsv === $filteredCsv && count($plainCounts['matrix']) === 1, 'diagram cutoffs do not change table 1 or its download');
expect(leftover_repeat_len_from_rows([row('G', 'S1', 4, 2, 0, 8)]) === 8, 'repeat length comes from the loaded rows');
expect(leftover_repeat_len_from_rows([]) === 0, 'a selection with no rows has no repeat length');

$layoutRows = [
    ['offset' => 10, 'overlap' => '3', 'total' => 4, 'group_hits' => 2, 'counts' => ['G' => 2, 'H' => 2]],
    ['offset' => 6, 'overlap' => '8+', 'total' => 3, 'group_hits' => 2, 'counts' => ['G' => 1, 'H' => 2]],
];
$layout = leftover_viz_layout(8, $layoutRows, 10);
expect((int) $layout['blue']['nt'] === 15 && (int) $layout['blue']['start'] === -23 && (int) $layout['blue']['end'] === -8, 'the blue arrow is the 15 nt placeholder immediately left of the repeat');
expect((int) $layout['repeat']['nt'] === 8 && (int) $layout['repeat']['start'] === -8 && (int) $layout['repeat']['end'] === 0, 'the green repeat arrow runs from minus the repeat length to 0');
expect(abs(($layout['blue']['px'] / 15) - 10) < 0.0001 && abs(($layout['repeat']['px'] / 8) - 10) < 0.0001, 'blue and green pixel widths stay proportional to nucleotide length');
expect((int) $layout['rows'][0]['tail'] === 10 && (int) $layout['rows'][0]['tip'] === -3 && (int) $layout['rows'][0]['nt'] === 13, 'a normal red arrow runs from the offset to minus the overlap');
expect((int) $layout['rows'][1]['tail'] === 6 && (int) $layout['rows'][1]['tip'] === -11 && !empty($layout['rows'][1]['beyond']), 'a beyond-repeat red arrow ends a short way past the left edge of the repeat');
expect(abs(($layout['rows'][0]['px'] / 13) - 10) < 0.0001 && abs(($layout['rows'][1]['px'] / 17) - 10) < 0.0001, 'red arrow pixel widths stay proportional to nucleotide length');
expect($layout['guides'] === [-8, 0], 'guide lines sit at the repeat start and the repeat end');
$svg = leftover_viz_svg($layout, ['G', 'H']);
expect(strpos($svg, '<svg') !== false && strpos($svg, 'repeat (8 nt)') !== false && strpos($svg, 'overlap 8+') !== false && strpos($svg, 'id="lo-arr-l" markerUnits="userSpaceOnUse" markerWidth="10" markerHeight="8" refX="9" refY="4" orient="auto"><path d="M0,0 L10,4 L0,8 Z"') !== false, 'the diagram svg labels the repeat length, marks beyond-repeat arrows, and orients the red arrowhead left');
expect(strpos(leftover_viz_empty_note(3, 0, 2, 2), '0 of 3') !== false && strpos(leftover_viz_empty_note(3, 0, 2, 2), 'to 1') !== false, 'an empty diagram reports how many pairs existed before filtering');
expect(strpos(leftover_viz_empty_note(0, 0, 2, 2), '0 offset-overlap pairs before filtering') !== false, 'a confirmed-zero diagram reports that no pairs exist before filtering');

if ($failed > 0) {
    echo $failed . " failed\n";
    exit(1);
}
echo "all ok\n";
