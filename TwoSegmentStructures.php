<?php
/**
 * Two-segment genomic structures — table + schematic view (sgmRNA first subtype).
 * NJ (non-canonical junction) data is unpublished: never expose it on a public host or in screenshots outside the lab (D-17).
 */
require_once __DIR__ . '/connection.php';
require_once __DIR__ . '/two_segment_helpers.php';
require_once __DIR__ . '/snv_pango_helpers.php';
require_once __DIR__ . '/vcf_snv_helpers.php';

$rows = [];
$dbError = null;
$primerDbError = null;
$primerWindow = 800; // ±800 nt so a Midnight pair (about 1,120 bp apart) is usually visible (D-13).
$primerSchemes = [];
$selectedPrimerSchemes = [];
$selectedSchemeCodes = [];
$primersByStructure = [];
$primerLayout = (isset($_GET['layout']) && $_GET['layout'] === 'compact') ? 'compact' : 'detailed';
$showNearbySnvs = !(isset($_GET['nearby']) && (string) $_GET['nearby'] === '0');
$overlaySnvs = [];
$overlayGroup = vcf_snv_overlay_group_code();
$overlayMinAf = vcf_snv_request_min_af();
$nearbyPct = vcf_snv_request_nearby_pct();
$pangoAltPct = pango_request_min_alt_pct();
$pangoOverlay = [];

if (isset($con) && $con instanceof mysqli && !$con->connect_errno) {
    $sql = 'SELECT id, subtype, junction_kind, name, coord_from, coord_left, coord_right, coord_to, repeat_seq, link_url, notes, display_order
            FROM two_segment_structure
            ORDER BY display_order ASC, id ASC';
    $result = $con->query($sql);
    if (!$result && (int) $con->errno === 1054) {
        $sql = 'SELECT id, subtype, name, coord_from, coord_left, coord_right, coord_to, repeat_seq, link_url, notes, display_order
            FROM two_segment_structure
            ORDER BY display_order ASC, id ASC';
        $result = $con->query($sql);
    }
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            if (!isset($row['junction_kind'])) {
                $row['junction_kind'] = 'CJ';
            }
            if (tsg_is_illustrative_junction($row)) {
                continue;
            }
            // The five early "Demo:" CJ rows used approximate body starts; Jim's canonical list replaces them on this
            // page (D-85). They stay in the table because Repeats search still matches their repeats.
            if (strpos((string) $row['notes'], 'Demo:') === 0) {
                continue;
            }
            $row['subtype'] = tsg_sg_label(isset($row['subtype']) ? $row['subtype'] : '');
            $row['name'] = tsg_sg_label(isset($row['name']) ? $row['name'] : '');
            if (array_key_exists('repeat_seq', $row)) {
                $row['repeat_seq'] = tsg_repeat_for_display($row['repeat_seq']);
            }
            $rows[] = $row;
        }
        $result->free();
        // Coord 1 / Coord 2 = start of the left / right copy of the repeat, from Jim's "_repeats_6bp" tables
        // (2026-11-11 2:43 PM, D-94). They replace the From / To columns; the table may be absent (no values shown).
        $repeatCoords = [];
        $rres = @$con->query('SELECT junction_kind, coord_left, coord_right, coord1, coord2, repeat_seq FROM two_segment_repeat');
        if ($rres) {
            while ($rr = $rres->fetch_assoc()) {
                $repeatCoords[$rr['junction_kind'] . ':' . (int) $rr['coord_left'] . ':' . (int) $rr['coord_right']] = $rr;
            }
            $rres->free();
        }
        foreach ($rows as &$row) {
            $key = $row['junction_kind'] . ':' . (int) $row['coord_left'] . ':' . (int) $row['coord_right'];
            $row['coord1'] = isset($repeatCoords[$key]) ? (int) $repeatCoords[$key]['coord1'] : null;
            $row['coord2'] = isset($repeatCoords[$key]) ? (int) $repeatCoords[$key]['coord2'] : null;
            if (isset($repeatCoords[$key]) && ($row['repeat_seq'] === null || $row['repeat_seq'] === '')) {
                $row['repeat_seq'] = tsg_repeat_for_display($repeatCoords[$key]['repeat_seq']);
            }
        }
        unset($row);
    } else {
        $dbError = $con->error;
    }
} else {
    $dbError = 'Database connection not available.';
}

$byId = [];
foreach ($rows as $r) {
    $byId[(string) $r['id']] = $r;
}

if (isset($con) && $con instanceof mysqli && !$con->connect_errno) {
    if (tsg_primer_tables_exist($con)) {
        $primerSchemes = tsg_fetch_primer_schemes($con);
        if (isset($_GET['schemes_submitted'])) {
            $selectedSchemeCodes = tsg_selected_scheme_codes(isset($_GET['schemes']) ? $_GET['schemes'] : [], $primerSchemes);
        } else {
            $selectedSchemeCodes = tsg_all_scheme_codes($primerSchemes);
        }
        foreach ($primerSchemes as $scheme) {
            if (in_array((string) $scheme['code'], $selectedSchemeCodes, true)) {
                $selectedPrimerSchemes[] = $scheme;
            }
        }
        $primerPack = tsg_fetch_primers_near_structures($con, $rows, $selectedSchemeCodes, $primerWindow);
        $primersByStructure = $primerPack['by_structure'];
        $primerDbError = $primerPack['error'];
    } else {
        $primerDbError = 'Primer-arrow tables are not installed. Import sql/primer_arrows.sql.';
    }
    $overlaySnvs = vcf_snv_overlay_variants($con, $overlayGroup, $overlayMinAf, $nearbyPct);
    $pangoOverlay = pango_overlay_markers($con, $pangoAltPct);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8" />
    <title>Two-segment structures — SARSNTDB</title>
    <link rel="stylesheet" href="bootstrap.css" />
    <link rel="stylesheet" type="text/css" href="style.css" />
    <link rel="stylesheet" type="text/css" href="two_segment_viz.css?v=20261106-nearby" />
    <link href="https://maxcdn.bootstrapcdn.com/bootstrap/3.3.7/css/bootstrap.min.css" rel="stylesheet"/>
    <script src="https://ajax.googleapis.com/ajax/libs/jquery/3.5.1/jquery.min.js"></script>
    <?php include __DIR__ . '/Navigation.php'; ?>
    <style>
        .tsg-page .search-header { padding-left: 10px; }
        .tsg-toolbar { margin: 12px 0; }
        tr.darkheader th {
            background: #333;
            color: #fff;
            position: sticky;
            top: 0;
            text-align: center;
        }
        .tsg-table-wrap { max-height: 420px; overflow: auto; margin-top: 4px; margin-bottom: 14px; }
        .tsg-kind-head { margin: 14px 0 0 0; font-weight: bold; }
        table.sortable thead th { cursor: pointer; }
        .tsg-table { font-size: 12px; }
        .tsg-table td, .tsg-table th { vertical-align: middle !important; }
        .tsg-mono { font-family: Consolas, monospace; font-size: 11px; }
    </style>
</head>
<body class="tsg-page">
<div class="panel panel-default" style="margin: 15px;">
    <div class="panel-heading">
        <h4 class="search-header" style="margin:0;">Two-segment structures</h4>
    </div>
    <div class="panel-body">
        <p style="font-size:13px; max-width:900px;">
            Select entries that have two genome segments separated by a gap (conceptual fields:
            <code>from</code>, <code>left</code>, <code>right</code>, <code>to</code>, <code>repeat</code>, <code>link</code> reserved).
            The first implemented subtype is <strong>sgRNA</strong>; additional subtypes can use the same table and UI.
            For group / variant / primer percents on junction 5249–23191, open
            <a href="JunctionGroupQuery.php?left=5249&amp;right=23191">Junction groups</a>.
        </p>

        <?php if ($dbError !== null) : ?>
            <div class="alert alert-warning" style="max-width:900px;">
                <strong>Database:</strong> <?php echo htmlspecialchars($dbError, ENT_QUOTES, 'UTF-8'); ?>
                <?php if (stripos($dbError, "doesn't exist") !== false || stripos($dbError, 'Unknown table') !== false) : ?>
                    <p style="margin:8px 0 0 0;">Create the table and seed data by running
                        <code>sql/two_segment_structure.sql</code> on your MySQL database.</p>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php if (!$rows && $dbError === null) : ?>
            <div class="alert alert-info" style="max-width:900px;">No rows in <code>two_segment_structure</code>. Import <code>sql/two_segment_structure.sql</code>.</div>
        <?php endif; ?>

        <?php if ($primerDbError !== null) : ?>
            <div class="alert alert-warning" style="max-width:900px;">
                <strong>Primer arrows:</strong> <?php echo htmlspecialchars($primerDbError, ENT_QUOTES, 'UTF-8'); ?>
            </div>
        <?php endif; ?>

        <?php if ($primerSchemes) : ?>
        <form method="get" class="tsg-scheme-picker" id="tsgSchemeForm" style="max-width:900px;">
            <input type="hidden" name="schemes_submitted" value="1" />
            <?php foreach (['id', 'ids', 'left', 'right'] as $keepKey) : ?>
                <?php if (isset($_GET[$keepKey]) && !is_array($_GET[$keepKey])) : ?>
                    <input type="hidden" name="<?php echo $keepKey; ?>" value="<?php echo htmlspecialchars((string) $_GET[$keepKey], ENT_QUOTES, 'UTF-8'); ?>" />
                <?php endif; ?>
            <?php endforeach; ?>
            <strong>Primer schemes:</strong>
            <?php foreach ($primerSchemes as $scheme) : ?>
                <label class="checkbox-inline">
                    <input type="checkbox" name="schemes[]"
                           value="<?php echo htmlspecialchars($scheme['code'], ENT_QUOTES, 'UTF-8'); ?>"<?php echo in_array((string) $scheme['code'], $selectedSchemeCodes, true) ? ' checked' : ''; ?> />
                    <?php echo htmlspecialchars($scheme['label'], ENT_QUOTES, 'UTF-8'); ?>
                </label>
            <?php endforeach; ?>
            <button type="submit" class="btn btn-default btn-sm">Apply</button>
            <input type="hidden" name="layout" id="tsgLayoutHidden" value="<?php echo htmlspecialchars($primerLayout, ENT_QUOTES, 'UTF-8'); ?>" />
            <input type="hidden" name="nearby" id="tsgNearbyHidden" value="<?php echo $showNearbySnvs ? '1' : '0'; ?>" />
            <span class="tsg-view-toggle">
                <strong>View:</strong>
                <label class="checkbox-inline"><input type="checkbox" id="tsgLayoutDetailed" /> Detailed</label>
                <label class="checkbox-inline"><input type="checkbox" id="tsgLayoutCompact" /> Compact</label>
            </span>
            <span class="tsg-nearby-toggle">
                <label class="checkbox-inline">
                    <input type="checkbox" id="tsgShowNearbySnvs"<?php echo $showNearbySnvs ? ' checked' : ''; ?> />
                    Show nearby SNVs
                </label>
                in &ge;<input type="number" name="NearbyPct" min="0" max="100" step="any" class="form-control input-sm tsg-pct-input"
                       value="<?php echo htmlspecialchars(tsg_pct_text($nearbyPct), ENT_QUOTES, 'UTF-8'); ?>"
                       title="Minimum % of analyzed samples in the group (default 10)" onchange="if (this.form.requestSubmit) { this.form.requestSubmit(); } else { this.form.submit(); }" />% of
                <?php echo vcf_snv_overlay_group_select($con, $overlayGroup); ?>
                ; Pango markers (dashed) with ALT in &ge;<input type="number" name="PangoAlt" min="0" max="100" step="any" class="form-control input-sm tsg-pct-input"
                       value="<?php echo htmlspecialchars(tsg_pct_text($pangoAltPct), ENT_QUOTES, 'UTF-8'); ?>"
                       title="Minimum ALT reads / depth for a Pango designation marker (default 95)" onchange="if (this.form.requestSubmit) { this.form.requestSubmit(); } else { this.form.submit(); }" />% of reads
                <input type="hidden" name="MinAf" value="<?php echo htmlspecialchars((string) $overlayMinAf, ENT_QUOTES, 'UTF-8'); ?>" />
            </span>
            <span class="help-block" style="margin-bottom:0;">
                The full-junction track is an overview. Primer arrows appear only in separate left/right
                &plusmn;<?php echo (int) $primerWindow; ?> nt breakpoint panels, drawn to scale, with each LEFT/RIGHT pair on its own line.
                Midnight primers are spaced ~1,120 bp apart.
            </span>
        </form>
        <?php endif; ?>

        <?php if ($rows) : ?>
        <div class="tsg-toolbar">
            <button type="button" class="btn btn-primary" onclick="TwoSegmentViz.showSelected();">Show</button>
        </div>

        <?php
        // Three tables like Junction groups: non-canonical, canonical, TRS-L dependent (Jim, 2026-11-02, D-85).
        $tsgTables = [
            'NJ' => 'Non-canonical junctions (NJ)',
            'CJ' => 'Canonical junctions',
            'TRS-L' => 'TRS-L dependent junctions',
        ];
        ?>
        <p class="text-muted" style="font-size:12px; margin:0;">Click a column heading to sort. Size is right &minus; left + 1. Check rows in any of the tables, then click Show.</p>
        <?php foreach ($tsgTables as $tsgKind => $tsgTitle) : ?>
            <?php
            $kindRows = array_values(array_filter($rows, function ($row) use ($tsgKind) {
                return tsg_junction_kind_label($row) === $tsgKind;
            }));
            if (!$kindRows) {
                continue;
            }
            ?>
        <p class="tsg-kind-head"><?php echo htmlspecialchars($tsgTitle, ENT_QUOTES, 'UTF-8'); ?> (<?php echo count($kindRows); ?>)</p>
        <div class="tsg-table-wrap">
            <table class="table table-bordered table-striped tsg-table sortable">
                <thead>
                    <tr class="darkheader">
                        <th style="width:36px;">Sel.</th>
                        <th>Subtype</th>
                        <th>Name</th>
                        <th>Size</th>
                        <th>left</th>
                        <th>right</th>
                        <th>repeat</th>
                        <th title="Start of the left copy of the repeat">Coord 1</th>
                        <th title="Start of the right copy of the repeat">Coord 2</th>
                        <th title="Coord 1 minus left">Diff 1</th>
                        <th title="Coord 2 minus (right + 1)">Diff 2</th>
                        <th>link</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($kindRows as $row) : ?>
                    <tr>
                        <td class="text-center">
                            <input type="checkbox" name="tsg_sel[]" value="<?php echo (int) $row['id']; ?>" />
                        </td>
                        <td><?php echo htmlspecialchars($row['subtype'], ENT_QUOTES, 'UTF-8'); ?></td>
                        <td><?php echo htmlspecialchars($row['name'], ENT_QUOTES, 'UTF-8'); ?></td>
                        <td class="text-right"><?php echo (int) $row['coord_right'] - (int) $row['coord_left'] + 1; ?></td>
                        <td class="text-right"><?php echo (int) $row['coord_left']; ?></td>
                        <td class="text-right"><?php echo (int) $row['coord_right']; ?></td>
                        <td class="tsg-mono"><?php echo $row['repeat_seq'] !== null && $row['repeat_seq'] !== ''
                            ? htmlspecialchars($row['repeat_seq'], ENT_QUOTES, 'UTF-8') : '—'; ?></td>
                        <?php if ($row['coord1'] !== null) : ?>
                        <td class="text-right"><?php echo $row['coord1']; ?></td>
                        <td class="text-right"><?php echo $row['coord2']; ?></td>
                        <td class="text-right"><?php echo $row['coord1'] - (int) $row['coord_left']; ?></td>
                        <td class="text-right"><?php echo $row['coord2'] - (int) $row['coord_right'] - 1; ?></td>
                        <?php else : ?>
                        <td class="text-right">—</td><td class="text-right">—</td><td class="text-right">—</td><td class="text-right">—</td>
                        <?php endif; ?>
                        <td class="tsg-mono"><?php
                            if ($row['link_url'] !== null && $row['link_url'] !== '') {
                                $lu = (string) $row['link_url'];
                                $safe = htmlspecialchars($lu, ENT_QUOTES, 'UTF-8');
                                if (preg_match('/^[A-Za-z0-9_.:\\/?=&%-]+$/', $lu) && strpos($lu, '://') === false) {
                                    echo '<a href="' . $safe . '">' . $safe . '</a>';
                                } else {
                                    echo $safe;
                                }
                            } else {
                                echo '—';
                            }
                        ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endforeach; ?>
        <?php endif; ?>

        <div id="tsg-viz-wrap">
            <div id="tsg-viz-output"></div>
        </div>
    </div>
</div>

<script>
window.TSG_ENTRIES = <?php echo tsg_json_for_script(empty($byId) ? new stdClass() : $byId); ?>;
window.TSG_PRIMERS = <?php echo tsg_json_for_script(empty($primersByStructure) ? new stdClass() : $primersByStructure); ?>;
window.TSG_SELECTED_SCHEMES = <?php echo tsg_json_for_script($selectedPrimerSchemes); ?>;
window.TSG_PRIMER_WINDOW = <?php echo (int) $primerWindow; ?>;
window.TSG_PRIMER_LAYOUT = <?php echo tsg_json_for_script($primerLayout); ?>;
window.TSG_NEARBY_SNVS = <?php echo tsg_json_for_script($overlaySnvs); ?>;
window.TSG_NEARBY_PCT = <?php echo json_encode($nearbyPct); ?>;
window.TSG_PANGO_MARKERS = <?php echo tsg_json_for_script($pangoOverlay); ?>;
window.TSG_SHOW_NEARBY_SNVS = <?php echo $showNearbySnvs ? 'true' : 'false'; ?>;
</script>
<script src="./sortable.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/html-to-image/1.11.11/html-to-image.min.js"></script>
<script src="JS/twoSegmentViz.js?v=20261110-edge"></script>
<script>
(function ($) {
    $(function () {
        // Keep the checked structures when the scheme form reloads the page (Apply or a new nearby-SNV group).
        $('#tsgSchemeForm').on('submit', function () {
            var checked = $('input[name="tsg_sel[]"]:checked').map(function () { return this.value; }).get();
            var form = $(this);
            form.find('input[name="id"], input[name="ids"], input[name="left"], input[name="right"]').remove();
            if (checked.length) {
                $('<input type="hidden" name="ids" />').val(checked.join(',')).appendTo(form);
            }
        });
        var params = new URLSearchParams(window.location.search);
        var raw = params.get('id') || params.get('ids');
        if (!window.TwoSegmentViz) {
            return;
        }
        var ids = raw ? String(raw).split(/[\s,]+/).map(function (s) {
                return parseInt(s, 10);
            }).filter(function (n) {
                return n > 0;
            }) : [];
        var left = parseInt(params.get('left'), 10);
        var right = parseInt(params.get('right'), 10);
        if (isFinite(left) && isFinite(right)) {
            Object.keys(window.TSG_ENTRIES || {}).forEach(function (id) {
                var entry = window.TSG_ENTRIES[id];
                if (Number(entry.coord_left) === left && Number(entry.coord_right) === right) {
                    ids.push(parseInt(id, 10));
                }
            });
        }
        ids = ids.filter(function (id, index, all) { return all.indexOf(id) === index; });
        ids.forEach(function (id) {
            var inp = document.querySelector('input[name="tsg_sel[]"][value="' + id + '"]');
            if (inp) {
                inp.checked = true;
            }
        });
        if (ids.length) {
            TwoSegmentViz.showSelected();
            var w = document.getElementById('tsg-viz-wrap');
            if (w) {
                setTimeout(function () {
                    w.scrollIntoView({ behavior: 'smooth', block: 'start' });
                }, 150);
            }
        }
    });
})(jQuery);
</script>
</body>
</html>
