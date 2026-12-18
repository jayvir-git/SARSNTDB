<?php
/**
 * Leftover reads. Detail tables count combinations. Distinct samples stay as
 * they are. The last two tables are variant-primer counts and percents. The
 * minimum and merges apply only to those two.
 */
if (!defined('LEFTOVER_FIXTURE')) {
    require_once __DIR__ . '/connection.php';
}
require_once __DIR__ . '/leftovers_helpers.php';

$endSide = 'right';
$options = leftover_effective_options($_GET);
$vizOptions = leftover_viz_options($_GET);
$dbError = null;
$allRows = [];
$available = [];
$groups = [];
$counts = ['matrix' => [], 'offsets' => [], 'totals' => [], 'conflicts' => 0];
$table4 = ['rows' => [], 'unmatched' => []];
$tableReady = false;
$mode = 'legacy';
$junctions = [];
$junction = null;
$junctionMessage = '';
$pageState = ['has_rows' => false];

if (!isset($con) || !($con instanceof mysqli) || $con->connect_errno) {
    $dbError = 'Database connection not available.';
} else {
    $pageState = leftover_page_state($con, $_GET, $endSide);
    $dbError = $pageState['db_error'];
    $tableReady = !empty($pageState['table_ready']);
    $mode = (string) $pageState['mode'];
    $junctions = $pageState['junctions'];
    $junction = $pageState['junction'];
    $junctionMessage = (string) $pageState['junction_message'];
    $available = $pageState['available'];
    $groups = $pageState['groups'];
    $allRows = $pageState['all_rows'];
    $counts = $pageState['counts'];
    $table4 = $pageState['table4'];
    $options = $pageState['options'];
}
$dataError = isset($pageState['data_error']) ? $pageState['data_error'] : null;
$showWorkspace = $tableReady && ($mode === 'junction' ? ($junction !== null || $junctions !== []) : !empty($pageState['has_rows']));

/**
 * @param array<string,mixed> $opt
 * @param list<string> $groupCodes
 */
function leftover_page_csv_href($kind, array $opt, array $groupCodes, $junction = null)
{
    return 'Leftovers.php?' . http_build_query(leftover_export_query($kind, $opt, $groupCodes, $junction));
}

$csvKind = isset($_GET['csv']) ? (string) $_GET['csv'] : '';
if ($csvKind !== '' && $dataError) {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="leftovers-none.csv"');
    echo "\xEF\xBB\xBF" . $dataError . "\n";
    if (defined('LEFTOVER_FIXTURE')) {
        return;
    }
    exit;
}
if ($csvKind !== '' && $tableReady && $junctionMessage !== '') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="leftovers-none.csv"');
    echo "\xEF\xBB\xBF" . $junctionMessage . "\n";
    if (defined('LEFTOVER_FIXTURE')) {
        return;
    }
    exit;
}

if ($csvKind !== '' && $tableReady) {
    $allowed = ['matrix', 'offset', 'totals', 'counts', 'percents', 'variant'];
    if (!in_array($csvKind, $allowed, true)) {
        $csvKind = 'matrix';
    }
    if ($csvKind === 'variant') {
        $csvKind = 'counts';
    }
    $downloadName = str_replace(['"', "\r", "\n"], '', leftover_download_name($csvKind, $groups, $junction));
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $downloadName . '"');
    echo leftover_csv_document($csvKind, $groups, $counts, $table4, $options);
    if (defined('LEFTOVER_FIXTURE')) {
        return;
    }
    exit;
}

/**
 * @param list<string> $groupCodes
 * @param array<string,int> $counts
 */
function leftover_page_count_cells(array $groupCodes, array $counts)
{
    foreach ($groupCodes as $code) {
        $n = isset($counts[$code]) ? (int) $counts[$code] : 0;
        echo '<td>' . $n . '</td>';
    }
}

/**
 * @param list<string> $groupCodes
 * @param array<string,mixed> $row
 * @param array<string,mixed> $opt
 */
/**
 * @param array{text:string,percent:?float,over:bool,suppressed:bool} $view
 */
function leftover_page_count_label(array $view)
{
    $text = (string) $view['text'];
    if (!empty($view['over']) && $text !== '') {
        return $text . ' review';
    }

    return $text;
}

/**
 * @param array{text:string,percent:?float,over:bool,suppressed:bool} $view
 */
function leftover_page_percent_label(array $view)
{
    $cell = leftover_percent_cell($view);
    if ($cell === '' || strncmp($cell, '-1', 2) === 0) {
        return $cell;
    }
    if (preg_match('/^(-?\d+\.\d+)( review)?$/', $cell, $match)) {
        return $match[1] . '%' . (isset($match[2]) ? $match[2] : '');
    }

    return $cell;
}

/**
 * @param list<string> $groupCodes
 * @param list<array<string,mixed>> $rows
 */
function leftover_page_pair_table(array $groupCodes, array $rows, $mode)
{
    if ($rows === []) {
        echo '<p>No variant-primer columns for this selection.</p>';

        return;
    }
    $spans = [];
    foreach ($rows as $row) {
        $last = count($spans) - 1;
        if ($last >= 0 && $spans[$last]['variant'] === $row['variant']) {
            $spans[$last]['span']++;
        } else {
            $spans[] = ['variant' => $row['variant'], 'span' => 1];
        }
    }
    echo '<div class="table-responsive"><table class="table table-bordered table-condensed"><thead>';
    echo '<tr class="darkheader"><th class="lo-label" rowspan="2">Group</th>';
    foreach ($spans as $span) {
        echo '<th colspan="' . (int) $span['span'] . '">';
        echo htmlspecialchars((string) $span['variant'], ENT_QUOTES, 'UTF-8');
        echo '</th>';
    }
    echo '</tr><tr class="darkheader">';
    foreach ($rows as $row) {
        echo '<th>' . htmlspecialchars((string) $row['primer'], ENT_QUOTES, 'UTF-8') . '</th>';
    }
    echo '</tr></thead><tbody>';
    foreach ($groupCodes as $code) {
        echo '<tr><td class="lo-label">';
        echo htmlspecialchars(leftover_group_short($code), ENT_QUOTES, 'UTF-8');
        echo '</td>';
        foreach ($rows as $row) {
            $view = isset($row['view'][$code]) ? $row['view'][$code] : leftover_cell_view(0, 0, []);
            $label = $mode === 'percents' ? leftover_page_percent_label($view) : leftover_page_count_label($view);
            echo '<td>' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</td>';
        }
        echo '</tr>';
    }
    echo '</tbody></table></div>';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8" />
    <title>Leftovers — SARSNTDB</title>
    <?php include __DIR__ . '/Navigation.php'; ?>
    <style>
        .lo-page { margin: 15px; }
        .lo-page h4 { margin: 0; }
        .lo-note { font-size: 13px; max-width: 920px; }
        .lo-page table { font-size: 13px; }
        tr.darkheader th { background: #333; color: #fff; text-align: center; }
        .lo-page td { text-align: right; }
        .lo-page td.lo-label, .lo-page th.lo-label { text-align: left; }
        .lo-junction-wrap { max-height: 240px; overflow: auto; max-width: 520px; border: 1px solid #ccc; }
        .lo-junction-table { margin: 0; }
        .lo-junction-table th, .lo-junction-table td { text-align: left; }
        .lo-junction-row { cursor: pointer; }
        .lo-junction-current td { background-color: #cfe8ff; }
        .lo-checks { max-height: 220px; overflow: auto; border: 1px solid #ccc; padding: 6px 8px; max-width: 420px; }
        .lo-checks label { display: block; font-weight: normal; margin: 0 0 2px 0; }
        .lo-viz-wrap { max-height: 420px; overflow: auto; border: 1px solid #ccc; padding: 6px; background: #fff; }
    </style>
</head>
<body>
<div class="panel panel-default lo-page">
    <div class="panel-heading">
        <h4>Leftovers</h4>
    </div>
    <div class="panel-body">
        <p class="lo-note">
            Right-end leftover reads. Tables 1 and 2 count each distinct sample, offset, and overlap once within a group.
            The same sample can be in more than one combination. Table 2 adds table 1 by offset.
            Overlap past the repeat is shown as the repeat length plus.
            Table 3 counts distinct samples and can be lower than table 2.
            Tables 4 and 5 count each eligible sample with at least one leftover once, for that group and variant-primer.
            Table 5 divides that count by the analyzed samples for the same group and variant-primer.
            <?php echo htmlspecialchars(nj_read_primer_caption(), ENT_QUOTES, 'UTF-8'); ?>
            Major variants stay on. Unassigned, Probable, and labels with an extra mutation stay in tables 1–3 and are left out of tables 4 and 5.
        </p>
        <?php if ($dbError !== null) : ?>
            <div class="alert alert-warning"><?php echo htmlspecialchars($dbError, ENT_QUOTES, 'UTF-8'); ?></div>
        <?php elseif ($dataError) : ?>
            <div class="alert alert-warning"><?php echo htmlspecialchars($dataError, ENT_QUOTES, 'UTF-8'); ?></div>
        <?php elseif (!$showWorkspace) : ?>
            <p>No leftover rows are loaded for the right end.</p>
        <?php else : ?>
            <?php
            $captions = [];
            foreach ($available as $code) {
                $captions[] = leftover_group_short($code) . ' = ' . vcf_snv_group_display_label($code, '');
            }
            ?>
            <?php if ($captions !== []) : ?>
            <p class="text-muted lo-note"><?php echo htmlspecialchars(implode('. ', $captions) . '.', ENT_QUOTES, 'UTF-8'); ?></p>
            <?php endif; ?>
            <?php if ($junctionMessage !== '') : ?>
                <div class="alert alert-info"><?php echo htmlspecialchars($junctionMessage, ENT_QUOTES, 'UTF-8'); ?></div>
            <?php endif; ?>
            <?php if ($dataError) : ?>
                <div class="alert alert-warning"><?php echo htmlspecialchars($dataError, ENT_QUOTES, 'UTF-8'); ?></div>
            <?php endif; ?>
            <form method="get" action="Leftovers.php" style="margin-bottom:12px;">
                <input type="hidden" name="Major" value="1" />
                <?php if ($junction !== null || $mode === 'legacy') : ?>
                <input type="hidden" name="GroupsSet" value="1" />
                <?php endif; ?>
                <?php if ($mode === 'junction') : ?>
                    <div class="lo-groups">
                        <div style="font-weight:bold; margin-bottom:4px;">Junction</div>
                        <div class="lo-junction-wrap">
                            <table class="table table-bordered table-condensed lo-junction-table">
                                <thead>
                                    <tr class="darkheader">
                                        <th></th>
                                        <th>Size</th>
                                        <th>Start</th>
                                        <th>End</th>
                                        <th>Tag</th>
                                    </tr>
                                </thead>
                                <tbody>
                        <?php foreach ($junctions as $item) : ?>
                            <?php
                            $pick = (int) $item['nj_size'] . "\t" . (string) $item['coord_tag'];
                            $checked = $junction !== null
                                && (int) $junction['nj_size'] === (int) $item['nj_size']
                                && (string) $junction['coord_tag'] === (string) $item['coord_tag'];
                            $tagText = (string) $item['coord_tag'];
                            $startVal = array_key_exists('nj_start', $item) ? $item['nj_start'] : null;
                            $endVal = array_key_exists('nj_end', $item) ? $item['nj_end'] : null;
                            ?>
                                    <tr class="lo-junction-row<?php echo $checked ? ' lo-junction-current' : ''; ?>">
                                        <td>
                                            <input type="radio" name="NjPick" value="<?php echo htmlspecialchars($pick, ENT_QUOTES, 'UTF-8'); ?>"<?php echo $checked ? ' checked' : ''; ?> />
                                        </td>
                                        <td><?php echo (int) $item['nj_size']; ?></td>
                                        <td><?php echo htmlspecialchars(leftover_coord_display($startVal), ENT_QUOTES, 'UTF-8'); ?></td>
                                        <td><?php echo htmlspecialchars(leftover_coord_display($endVal), ENT_QUOTES, 'UTF-8'); ?></td>
                                        <td><?php echo $tagText !== '' ? htmlspecialchars($tagText, ENT_QUOTES, 'UTF-8') : ''; ?></td>
                                    </tr>
                        <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                <?php endif; ?>
                <?php if ($junction !== null || $mode === 'legacy') : ?>
                <div class="lo-groups">
                    <div style="font-weight:bold; margin-bottom:4px;">Groups</div>
                    <label><input type="checkbox" id="LoSelectAll" /> Select all</label>
                    <div class="lo-checks" id="LoGroup">
                    <?php foreach ($available as $code) : ?>
                        <label>
                            <input type="checkbox" name="Group[]" value="<?php echo htmlspecialchars($code, ENT_QUOTES, 'UTF-8'); ?>"<?php echo in_array($code, $groups, true) ? ' checked' : ''; ?> />
                            <?php echo htmlspecialchars(leftover_group_short($code), ENT_QUOTES, 'UTF-8'); ?>
                        </label>
                    <?php endforeach; ?>
                    </div>
                    <p class="text-muted" style="font-size:12px; margin:4px 0 0 0;">The first visit selects the loaded groups from Est, NJ, S Afr, and VA. If none of those are loaded, every loaded group is selected. The choice applies to all five tables and their downloads. Select all checks or clears the list.</p>
                </div>
                <div style="margin-top:10px;">
                    <label for="MinSamples">Min # samples</label>
                    <input id="MinSamples" name="MinSamples" type="number" class="form-control" min="0" step="1" value="<?php echo (int) $options['min_samples']; ?>" style="max-width:120px;" />
                    <p class="text-muted" style="font-size:12px; margin:4px 0 0 0;">Default 30. The minimum is applied to each original variant-primer before a merge. It applies only to tables 4 and 5.</p>
                </div>
                <div class="checkbox">
                    <label>
                        <input type="hidden" name="ShowBelow" value="0" />
                        <input id="ShowBelow" name="ShowBelow" type="checkbox" value="1"<?php echo !empty($options['show_below']) ? ' checked' : ''; ?> />
                        Show counts below the minimum number of samples
                    </label>
                </div>
                <div class="checkbox">
                    <label>
                        <input type="hidden" name="MergeDelta" value="0" />
                        <input id="MergeDelta" name="MergeDelta" type="checkbox" value="1"<?php echo !empty($options['merge_delta']) ? ' checked' : ''; ?> />
                        Merge Delta
                    </label>
                    <p class="text-muted" style="font-size:12px; margin:0;">Delta subtypes that meet the minimum become one Delta column. The subtype columns are removed, including when counts below the minimum are shown. Other variants stay separate.</p>
                </div>
                <div class="checkbox">
                    <label>
                        <input type="hidden" name="MergeOmicron" value="0" />
                        <input id="MergeOmicron" name="MergeOmicron" type="checkbox" value="1"<?php echo !empty($options['merge_omicron']) ? ' checked' : ''; ?> />
                        Merge Omicron
                    </label>
                    <p class="text-muted" style="font-size:12px; margin:0;">Omicron names that meet the minimum, except BA.1, become one Omicron column. BA.1 stays separate. The other subtype columns are removed.</p>
                </div>
                <p class="text-muted" style="font-size:12px;">When a merge is on and every subtype of that family is below the minimum, the merged cell stays -1 in both tables. Those subtypes are not added together. This -1 is provisional until it is reviewed. Turn the merge off and use Show counts below the minimum, or lower the minimum, to see them.</p>
                <?php if (($junction !== null || $mode === 'legacy') && $groups !== []) : ?>
                <div style="margin-top:10px;">
                    <label for="VizMinGroups">Min groups for diagram</label>
                    <input id="VizMinGroups" name="VizMinGroups" type="number" class="form-control" min="1" step="1" value="<?php echo (int) $vizOptions['min_groups']; ?>" style="max-width:120px;" />
                    <p class="text-muted" style="font-size:12px; margin:4px 0 0 0;">Default 2. An offset-overlap pair is drawn only when it has a count above 0 in at least this many of the selected groups. This cutoff changes only the diagram.</p>
                </div>
                <div style="margin-top:10px;">
                    <label for="VizMinTotal">Min total combinations for diagram</label>
                    <input id="VizMinTotal" name="VizMinTotal" type="number" class="form-control" min="1" step="1" value="<?php echo (int) $vizOptions['min_total']; ?>" style="max-width:120px;" />
                    <p class="text-muted" style="font-size:12px; margin:4px 0 0 0;">Default 2. An offset-overlap pair is drawn only when its combination count across the selected groups is at least this value. This cutoff changes only the diagram.</p>
                </div>
                <?php endif; ?>
                <?php endif; ?>
                <button type="submit" class="btn btn-primary">Submit</button>
            </form>

            <?php if ($dataError) : ?>
            <?php elseif ($junction === null && $mode === 'junction') : ?>
            <?php elseif ($groups === []) : ?>
                <div class="alert alert-info">No groups are selected. Choose at least one group and submit.</div>
            <?php else : ?>
            <?php
            $vizRepeat = leftover_repeat_len_from_rows($allRows);
            $vizBefore = count($counts['matrix']);
            $vizRows = leftover_viz_rows($counts['matrix'], $groups, $vizOptions['min_groups'], $vizOptions['min_total']);
            $vizNote = leftover_viz_empty_note($vizBefore, count($vizRows), $vizOptions['min_groups'], $vizOptions['min_total']);
            ?>
            <h4 style="margin-top:18px;">Right-end leftover arrows</h4>
            <p class="lo-note text-muted">Blue is a 15 nt placeholder for the plus-strand read before the repeat. Green is the repeat, to scale. Each red arrow is one offset-overlap pair from table 1: it starts at the offset to the right of the repeat and reaches back into the repeat. Overlap past the repeat is drawn dashed a short way past the left edge of the repeat.<?php if (count($vizRows) > 0) : ?> Showing <?php echo count($vizRows); ?> of <?php echo (int) $vizBefore; ?> offset-overlap pairs.<?php endif; ?></p>
            <?php if ($vizRepeat > 0) : ?>
                <?php $vizLayout = leftover_viz_layout($vizRepeat, $vizRows); ?>
                <div class="lo-viz-wrap"><?php echo leftover_viz_svg($vizLayout, $groups); ?></div>
            <?php endif; ?>
            <?php if ($vizNote !== '') : ?>
                <p class="lo-note"><?php echo htmlspecialchars($vizNote, ENT_QUOTES, 'UTF-8'); ?></p>
            <?php endif; ?>

            <?php if (!empty($counts['conflicts'])) : ?>
                <div class="alert alert-warning">
                    <?php echo (int) $counts['conflicts']; ?>
                    stored combinations share a sample, offset, and overlap but would display under more than one overlap label.
                    Each combination is counted once, using the first stored row's label. The stored rows are unchanged. This display choice is flagged for review.
                </div>
            <?php endif; ?>

            <h4 style="margin-top:18px;">1. Offset and overlap</h4>
            <p class="lo-note text-muted">Combination counts. A repeated sample, offset, and overlap is one.</p>
            <?php if ($counts['matrix'] === []) : ?>
                <p>No offset rows for this selection.</p>
            <?php endif; ?>
            <p><a href="<?php echo htmlspecialchars(leftover_page_csv_href('matrix', $options, $groups, $junction), ENT_QUOTES, 'UTF-8'); ?>">Download this table (<?php echo htmlspecialchars(leftover_download_name('matrix', $groups, $junction), ENT_QUOTES, 'UTF-8'); ?>)</a></p>
            <div class="table-responsive">
                <table class="table table-bordered table-condensed">
                    <thead>
                        <tr class="darkheader">
                            <th class="lo-label">Offset</th>
                            <th class="lo-label">Overlap</th>
                            <?php foreach ($groups as $code) : ?>
                                <th><?php echo htmlspecialchars(leftover_group_short($code), ENT_QUOTES, 'UTF-8'); ?></th>
                            <?php endforeach; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($counts['matrix'] as $row) : ?>
                            <tr>
                                <td class="lo-label"><?php echo (int) $row['offset']; ?></td>
                                <td class="lo-label"><?php echo htmlspecialchars((string) $row['overlap'], ENT_QUOTES, 'UTF-8'); ?></td>
                                <?php leftover_page_count_cells($groups, $row['counts']); ?>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <h4>2. Offset</h4>
            <p class="lo-note text-muted">Combination counts, summed from table 1 by offset.</p>
            <p><a href="<?php echo htmlspecialchars(leftover_page_csv_href('offset', $options, $groups, $junction), ENT_QUOTES, 'UTF-8'); ?>">Download this table (<?php echo htmlspecialchars(leftover_download_name('offset', $groups, $junction), ENT_QUOTES, 'UTF-8'); ?>)</a></p>
            <div class="table-responsive">
                <table class="table table-bordered table-condensed">
                    <thead>
                        <tr class="darkheader">
                            <th class="lo-label">Offset</th>
                            <?php foreach ($groups as $code) : ?>
                                <th><?php echo htmlspecialchars(leftover_group_short($code), ENT_QUOTES, 'UTF-8'); ?></th>
                            <?php endforeach; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($counts['offsets'] as $row) : ?>
                            <tr>
                                <td class="lo-label"><?php echo (int) $row['offset']; ?></td>
                                <?php leftover_page_count_cells($groups, $row['counts']); ?>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <h4>3. Distinct samples</h4>
            <p class="lo-note text-muted">Distinct samples in the group, across every offset and overlap. This can be lower than table 2.</p>
            <p><a href="<?php echo htmlspecialchars(leftover_page_csv_href('totals', $options, $groups, $junction), ENT_QUOTES, 'UTF-8'); ?>">Download this table (<?php echo htmlspecialchars(leftover_download_name('totals', $groups, $junction), ENT_QUOTES, 'UTF-8'); ?>)</a></p>
            <div class="table-responsive">
                <table class="table table-bordered table-condensed">
                    <thead>
                        <tr class="darkheader">
                            <th class="lo-label">Distinct samples</th>
                            <?php foreach ($groups as $code) : ?>
                                <th><?php echo htmlspecialchars(leftover_group_short($code), ENT_QUOTES, 'UTF-8'); ?></th>
                            <?php endforeach; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td class="lo-label">Distinct samples</td>
                            <?php leftover_page_count_cells($groups, $counts['totals']); ?>
                        </tr>
                    </tbody>
                </table>
            </div>

            <h4>4. Variant and primer counts</h4>
            <p class="lo-note text-muted">Eligible samples with at least one leftover. -1 is below the minimum. 0 is no leftover sample. A numerator above its denominator is marked review and is not capped. Tables 1–3 do not use the minimum or the merges.</p>
            <p><a href="<?php echo htmlspecialchars(leftover_page_csv_href('counts', $options, $groups, $junction), ENT_QUOTES, 'UTF-8'); ?>">Download this table (<?php echo htmlspecialchars(leftover_download_name('counts', $groups, $junction), ENT_QUOTES, 'UTF-8'); ?>)</a></p>
            <?php leftover_page_pair_table($groups, $table4['rows'], 'counts'); ?>

            <h4>5. Variant and primer percents</h4>
            <p class="lo-note text-muted">The same rows and columns as table 4. Each percent uses the analyzed samples for that group and variant-primer. A blank cell has no analyzed denominator. 0.00% is a real zero.</p>
            <p><a href="<?php echo htmlspecialchars(leftover_page_csv_href('percents', $options, $groups, $junction), ENT_QUOTES, 'UTF-8'); ?>">Download this table (<?php echo htmlspecialchars(leftover_download_name('percents', $groups, $junction), ENT_QUOTES, 'UTF-8'); ?>)</a></p>
            <?php leftover_page_pair_table($groups, $table4['rows'], 'percents'); ?>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>
<script>
(function () {
    var rows = document.querySelectorAll('.lo-junction-row');
    for (var i = 0; i < rows.length; i++) {
        rows[i].addEventListener('click', function (ev) {
            if (ev.target && ev.target.tagName === 'INPUT') {
                return;
            }
            var radio = this.querySelector('input[type="radio"]');
            if (radio) {
                radio.checked = true;
            }
        });
    }
    var all = document.getElementById('LoSelectAll');
    var box = document.getElementById('LoGroup');
    if (!all || !box) {
        return;
    }
    var ones = box.querySelectorAll('input[type="checkbox"][name="Group[]"]');
    function syncAll() {
        var n = 0;
        for (var j = 0; j < ones.length; j++) {
            if (ones[j].checked) {
                n++;
            }
        }
        all.checked = ones.length > 0 && n === ones.length;
        all.indeterminate = n > 0 && n < ones.length;
    }
    all.addEventListener('change', function () {
        for (var j = 0; j < ones.length; j++) {
            ones[j].checked = all.checked;
        }
        all.indeterminate = false;
    });
    for (var j = 0; j < ones.length; j++) {
        ones[j].addEventListener('change', syncAll);
    }
    syncAll();
})();
</script>
</body>
</html>
