<?php
declare(strict_types=1);

/**
 * ============================================================================
 * BAGIAN PHP (SERVER-SIDE CONTROLLER & AJAX ENDPOINT)
 * ============================================================================
 * Mengelola 3 jalur eksekusi dengan satu mesin hitung (engine.php):
 * 1. POST ajax_action = 'live_preview'  -> Sinkronisasi real-time grafik SVG
 *                                          & ringkasan luas di kolom kanan.
 * 2. POST ajax_action = 'generate_t107' -> Render ulang lembar cetak T1-07
 *                                          full-width di bagian bawah tanpa reload.
 * 3. GET standar                        -> Render halaman awal lengkap.
 */
require_once __DIR__ . '/engine.php';

/**
 * FUNGSI: h()
 * Helper keamanan XSS tunggal untuk meng-escape seluruh output teks ke HTML.
 */
function h(mixed $v): string
{
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

/**
 * FUNGSI: normalizePayload()
 * Membersihkan dan mengonversi tipe data JSON kiriman form (string, float, int)
 * agar selalu aman dan konsisten sebelum diproses oleh SidewallEngine::calculate().
 */
function normalizePayload(array $decoded, array $base): array
{
    $data = $base;
    $data['sidewall_type'] = (($decoded['sidewall_type'] ?? 'black') === 'white') ? 'white' : 'black';

    $m = $decoded['meta'] ?? [];
    $data['meta'] = [
        'assembly' => trim((string)($m['assembly'] ?? '')),
        'die_no'   => trim((string)($m['die_no'] ?? '')),
        'code_no'  => trim((string)($m['code_no'] ?? '')),
        'gt'       => trim((string)($m['gt'] ?? 'GT')),
        'date'     => trim((string)($m['date'] ?? '')),
        'size'     => trim((string)($m['size'] ?? '')),
        'design'   => trim((string)($m['design'] ?? '')),
        'spec_no'  => trim((string)($m['spec_no'] ?? '')),
        'rev_no'   => trim((string)($m['rev_no'] ?? '')),
    ];

    $data['segments']        = array_map('floatval', $decoded['segments'] ?? []);
    $data['gauges']          = array_map('floatval', $decoded['gauges'] ?? []);
    $data['show_splice_dim'] = !empty($decoded['show_splice_dim']) ? 1 : 0;
    $data['color_mode']      = !empty($decoded['color_mode']) ? 1 : 0;

    $data['components'] = [];
    foreach (($decoded['components'] ?? []) as $c) {
        $data['components'][] = [
            'name'    => trim((string)($c['name'] ?? '')),
            'code_no' => trim((string)($c['code_no'] ?? '')),
            'compd'   => trim((string)($c['compd'] ?? '')),
            'length'  => (float)($c['length'] ?? 0),
            'no'      => (int)($c['no'] ?? 2),
            'grav'    => (float)($c['grav'] ?? 1.0),
            'is_main' => !empty($c['is_main']) ? 1 : 0,
            'widths'  => array_map('floatval', $c['widths'] ?? []),
            'gauges'  => array_map('floatval', $c['gauges'] ?? []),
        ];
    }

    $ns = $decoded['non_ss'] ?? [];
    if (is_array($ns)) {
        $data['non_ss'] = [
            'enabled' => !empty($ns['enabled']) ? 1 : 0,
            'name'    => trim((string)($ns['name'] ?? 'Non SS')),
            'code_no' => trim((string)($ns['code_no'] ?? '')),
            'compd'   => trim((string)($ns['compd'] ?? '')),
            'length'  => (float)($ns['length'] ?? 1500),
            'no'      => (int)($ns['no'] ?? 2),
            'grav'    => (float)($ns['grav'] ?? 1.100),
            'start_x' => (float)($ns['start_x'] ?? 0),
            'width'   => (float)($ns['width'] ?? 0),
            'gauge'   => (float)($ns['gauge'] ?? 0.6),
        ];
    }

    return $data;
}

/**
 * FUNGSI: renderT107SheetHtml()
 * Merakit markup HTML lembar cetak T1-07 (Tabel Spesifikasi + Diagram Kontur SVG + Footer).
 * Dipakai bersama oleh render halaman awal dan endpoint AJAX 'generate_t107'.
 */
function renderT107SheetHtml(array $data, array $result, string $svgT107): string
{
    $rows    = $result['table_rows'];
    $minRows = max(5, count($rows));

    ob_start();
    ?>
    <div class="spec-sheet">
        <!-- [OUTPUT 2: TABEL SPESIFIKASI T1-07] -->
        <table class="spec-table">
            <thead>
                <tr>
                    <th style="width:17%;"></th>
                    <th style="width:11%;">CODE NO.</th>
                    <th style="width:17%;">COMP'D</th>
                    <th style="width:9%;">WIDTH</th>
                    <th style="width:9%;">LENGTH</th>
                    <th style="width:11%;">Sec.Area cm&sup2;</th>
                    <th style="width:10%;">Volume cc</th>
                    <th style="width:8%;">Weight kg</th>
                    <th style="width:3%;">NO.</th>
                    <th style="width:5%;">GRAV.</th>
                </tr>
            </thead>
            <tbody>
                <?php for ($r = 0; $r < $minRows; $r++): $row = $rows[$r] ?? null; ?>
                <tr>
                    <?php if ($row): ?>
                        <td class="left"><?= h($row['name']) ?></td>
                        <td><?= h($row['code_no']) ?></td>
                        <td><?= h($row['compd']) ?></td>
                        <td><?= number_format($row['width_mm'], 1, '.', '') ?></td>
                        <td><?= number_format((float)$row['length'], 0, '.', '') ?></td>
                        <td><?= number_format($row['sec_area_cm2'], 3, '.', '') ?></td>
                        <td><?= number_format($row['volume_cc'], 3, '.', '') ?></td>
                        <td><?= number_format($row['weight_kg'], 3, '.', '') ?></td>
                        <td><?= (int)$row['no'] ?></td>
                        <td><?= number_format((float)$row['grav'], 3, '.', '') ?></td>
                    <?php else: ?>
                        <td>&nbsp;</td><td></td><td></td><td></td><td></td><td></td><td></td><td></td><td></td><td></td>
                    <?php endif; ?>
                </tr>
                <?php endfor; ?>
            </tbody>
        </table>

        <!-- [OUTPUT 3: AREA DIAGRAM KONTUR SVG T1-07] -->
        <div class="contour-box">
            <div class="contour-info">
                <div>ASSEMBLY</div>
                <div><?= h($data['meta']['assembly']) ?></div>
                <div>DIE NO. : &nbsp;&nbsp;<?= h($data['meta']['die_no']) ?></div>
                <div>CODE NO. &nbsp;<?= h($data['meta']['code_no']) ?></div>
                <div class="ga-label">GA.</div>
            </div>
            <div class="contour-svg"><?= $svgT107 ?></div>
        </div>

        <!-- [OUTPUT 4: FOOTER IDENTITAS DOKUMEN T1-07] -->
        <table class="footer-table">
            <tr>
                <td rowspan="2" style="width:5%;"><?= h($data['meta']['gt']) ?></td>
                <td style="width:15%;">DATE</td>
                <td style="width:40%;">SIZE</td>
                <td style="width:24%;">DESIGN</td>
                <td style="width:16%;">SPEC. NO.</td>
            </tr>
            <tr>
                <td><?= h($data['meta']['date']) ?></td>
                <td><?= h($data['meta']['size']) ?></td>
                <td><?= h($data['meta']['design']) ?></td>
                <td><?= h($data['meta']['spec_no']) ?></td>
            </tr>
        </table>
    </div>
    <div class="rev-note"><?= h($data['meta']['rev_no']) ?></div>
    <?php
    return (string)ob_get_clean();
}

// 1. State awal bawaan (saat halaman dibuka pertama kali via GET)
$data = [
    'sidewall_type' => 'black',
    'meta' => [
        'assembly' => '',
        'die_no'   => '',
        'code_no'  => '',
        'gt'       => 'GT',
        'date'     => date('d-M-y'),
        'size'     => '',
        'design'   => '',
        'spec_no'  => '',
        'rev_no'   => 'T1-07 Rev. No. : 2',
    ],
    'segments' => [15, 20, 15],
    'gauges'   => [0.5, 2.5, 2.5, 0.5],
    'components' => [
        [
            'name' => 'SW', 'code_no' => '', 'compd' => '',
            'length' => 1500, 'no' => 2, 'grav' => 1.096, 'is_main' => 1,
            'widths' => [], 'gauges' => [],
        ],
        [
            'name' => 'Comp 2', 'code_no' => '', 'compd' => '',
            'length' => 1500, 'no' => 2, 'grav' => 1.132, 'is_main' => 0,
            'widths' => [0, 15], 'gauges' => [0.5, 2.5],
        ],
    ],
    'non_ss' => [
        'enabled' => 1,
        'name'    => 'Non SS',
        'code_no' => '',
        'compd'   => '',
        'length'  => 1500,
        'no'      => 2,
        'grav'    => 1.100,
        'start_x' => 10,
        'width'   => 30,
        'gauge'   => 0.6,
    ],
    'show_splice_dim' => 1,
    'color_mode'      => 0,
];

// 2. Tangani request POST dari JavaScript (AJAX Live Preview & AJAX Generate T1-07)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['payload_json'])) {
    $decoded = json_decode((string)$_POST['payload_json'], true);
    if (is_array($decoded)) {
        $data = normalizePayload($decoded, $data);
    }

    $ajaxAction = (string)($_POST['ajax_action'] ?? '');

    // [ENDPOINT AJAX 1: LIVE WORKSPACE PREVIEW]
    if ($ajaxAction === 'live_preview') {
        $res         = SidewallEngine::calculate($data);
        $summaryRows = [];
        foreach ($res['table_rows'] as $row) {
            $summaryRows[] = [
                'name'         => $row['name'],
                'width_mm'     => number_format((float)$row['width_mm'], 1, '.', ''),
                'sec_area_cm2' => number_format((float)$row['sec_area_cm2'], 3, '.', ''),
                'volume_cc'    => number_format((float)$row['volume_cc'], 3, '.', ''),
                'weight_kg'    => number_format((float)$row['weight_kg'], 3, '.', ''),
            ];
        }

        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'errors'          => $res['errors'],
            'total_width'     => number_format((float)$res['total_width'], 1, '.', ''),
            'total_area_cm2'  => number_format((float)$res['total_area_cm2'], 3, '.', ''),
            'non_ss_area_cm2' => !empty($res['non_ss']) ? number_format((float)$res['non_ss']['sec_area_cm2'], 3, '.', '') : null,
            'svg_preview'     => SidewallSvgRenderer::renderPreviewChart($res),
            'summary_rows'    => $summaryRows,
        ]);
        exit;
    }

    // [ENDPOINT AJAX 2: GENERATE LEMBAR T1-07 FULL-WIDTH]
    if ($ajaxAction === 'generate_t107') {
        $res     = SidewallEngine::calculate($data);
        $svgT107 = SidewallSvgRenderer::renderT107($res, (bool)$data['color_mode']);

        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'errors'       => $res['errors'],
            'sheet_html'   => renderT107SheetHtml($data, $res, $svgT107),
            'generated_at' => date('H:i:s'),
        ]);
        exit;
    }
}

// 3. Render awal halaman lengkap
$result     = SidewallEngine::calculate($data);
$svgT107    = SidewallSvgRenderer::renderT107($result, (bool)$data['color_mode']);
$svgPreview = SidewallSvgRenderer::renderPreviewChart($result);
$sheetHtml  = renderT107SheetHtml($data, $result, $svgT107);
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Sidewall Contour Spec Generator — Live Workspace</title>
<style>
    :root { --header-h: 108px; }

    /* --- RESET & TATA LETAK LEBAR (MINIMAL OUTER MARGIN) --- */
    * { box-sizing: border-box; }
    body { margin: 0; font-family: 'Segoe UI', Arial, sans-serif; background: #f1f5f9; color: #0f172a; font-size: 12.5px; }
    .container { max-width: 100%; margin: 0 auto; padding: 0 12px 28px; }

    /* --- STICKY HEADER: IDENTITAS DOKUMEN + JSON + KONTROL T1-07 --- */
    .sticky-header-wrap { position: sticky; top: 0; z-index: 100; background: #f1f5f9; padding: 8px 0; }
    .header-card { background: #fff; border: 1.5px solid #94a3b8; border-radius: 8px; padding: 8px 12px 9px; box-shadow: 0 2px 6px rgba(15, 23, 42, 0.08); }
    .header-top-row { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px; border-bottom: 1px solid #e2e8f0; padding-bottom: 7px; margin-bottom: 7px; }
    .header-brand { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
    .header-brand h2 { margin: 0; font-size: 14.5px; color: #0f172a; }
    .header-actions { display: flex; align-items: center; flex-wrap: wrap; gap: 8px; }
    .action-divider { width: 1px; height: 20px; background: #cbd5e1; margin: 0 2px; }
    .grid-meta { display: grid; grid-template-columns: repeat(9, minmax(0, 1fr)); gap: 6px; }

    label { display: block; font-size: 10.5px; font-weight: 700; color: #475569; margin-bottom: 2px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    input { width: 100%; padding: 4px 6px; border: 1px solid #cbd5e1; border-radius: 4px; font-size: 12px; height: 26px; }
    input[readonly] { background: #f1f5f9; color: #475569; }

    /* --- HILANGKAN PANAH ATAS/BAWAH (SPINNER) PADA SEMUA INPUT NUMBER --- */
    input[type="number"]::-webkit-outer-spin-button,
    input[type="number"]::-webkit-inner-spin-button { -webkit-appearance: none; margin: 0; }
    input[type="number"] { -moz-appearance: textfield; appearance: textfield; }

    /* --- SPLIT VIEW WORKSPACE (KIRI ~39% : KANAN ~61%, TINGGI SEJAJAR PENUH) --- */
    .workspace-split { display: grid; grid-template-columns: minmax(360px, 0.78fr) minmax(0, 1.22fr); gap: 10px; align-items: stretch; margin-bottom: 14px; }

    /* Gaya border & tinggi identik untuk panel kiri dan panel kanan */
    .workspace-left,
    .workspace-right {
        min-width: 0;
        background: #fff;
        border: 1.5px solid #94a3b8;
        border-radius: 8px;
        box-shadow: 0 1px 3px rgba(0, 0, 0, .05);
        display: flex;
        flex-direction: column;
        height: calc(100vh - var(--header-h) - 10px);
        min-height: 490px;
        overflow: hidden;
    }

    /* --- NAVIGASI 2 TAB & SCROLL MANDIRI PANEL KIRI --- */
    .left-tabs-bar { display: flex; background: #f8fafc; border-bottom: 1px solid #cbd5e1; padding: 4px 6px 0; gap: 5px; flex-shrink: 0; }
    .tab-btn { flex: 1; display: inline-flex; align-items: center; justify-content: center; gap: 5px; padding: 6px 8px; border: 1px solid transparent; border-bottom: none; border-radius: 6px 6px 0 0; background: transparent; color: #475569; font-size: 12px; font-weight: 700; cursor: pointer; margin-bottom: -1px; }
    .tab-btn:hover { color: #0f172a; background: #f1f5f9; }
    .tab-btn.active { background: #fff; color: #1d4ed8; border-color: #cbd5e1; border-top: 2.5px solid #2563eb; }
    .tab-pill { font-size: 10.5px; font-weight: 600; padding: 1px 6px; border-radius: 999px; background: #f1f5f9; border: 1px solid #cbd5e1; color: #334155; }
    .tab-btn.active .tab-pill { background: #eff6ff; border-color: #bfdbfe; color: #1d4ed8; }

    .left-scroll-body { flex: 1; overflow-y: auto; padding: 8px 10px; }
    .tab-pane { display: none; }
    .tab-pane.active { display: block; }
    .pane-head { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 6px; margin-bottom: 6px; padding-bottom: 5px; border-bottom: 1px solid #e2e8f0; }
    .pane-head h3 { margin: 0; font-size: 13px; color: #0f172a; }

    /* --- HEADER, BODY & TABEL RINGKASAN PANEL KANAN --- */
    .right-panel-head { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px; padding: 6px 12px; background: #f8fafc; border-bottom: 1px solid #cbd5e1; flex-shrink: 0; min-height: 36px; }
    .right-panel-head h2 { margin: 0; font-size: 13.5px; color: #0f172a; }
    .right-panel-body { flex: 1; display: flex; flex-direction: column; gap: 8px; padding: 8px 12px 10px; overflow-y: auto; }

    .right-summary-box { flex: 1; min-height: 115px; border: 1px solid #cbd5e1; border-radius: 6px; overflow: auto; background: #fff; }
    .right-summary-box table.form-tbl { border: none; }
    .right-summary-box table.form-tbl th { position: sticky; top: 0; z-index: 2; border-top: none; padding: 5px 8px; font-size: 11.5px; }
    .right-summary-box table.form-tbl td { padding: 5px 8px; font-size: 12.5px; }
    .right-summary-box table.form-tbl th:first-child,
    .right-summary-box table.form-tbl td:first-child { border-left: none; }
    .right-summary-box table.form-tbl th:last-child,
    .right-summary-box table.form-tbl td:last-child { border-right: none; }

    /* --- MODE SWITCHER (BLACK / WHITE SIDEWALL) --- */
    .mode-switch { display: inline-flex; background: #e2e8f0; padding: 2px; border-radius: 6px; gap: 3px; }
    .mode-btn { padding: 4px 11px; border: none; border-radius: 4px; font-size: 12px; font-weight: 600; cursor: pointer; background: transparent; color: #334155; }
    .mode-btn.active { background: #0f172a; color: #fff; }
    .mode-btn.active.white-mode { background: #2563eb; color: #fff; }

    /* --- TABEL INPUT PADAT --- */
    .tbl-scroll { width: 100%; overflow-x: auto; }
    table.form-tbl { width: 100%; border-collapse: collapse; font-size: 12px; }
    table.form-tbl th, table.form-tbl td { border: 1px solid #cbd5e1; padding: 2.5px 4px; text-align: left; }
    table.form-tbl th { background: #f8fafc; font-size: 11px; color: #334155; white-space: nowrap; padding: 4px 5px; }
    .workspace-left table.form-tbl input { height: 23px; padding: 2px 5px; font-size: 12px; }
    .cum-x { font-weight: 700; text-align: center !important; background: #f8fafc; width: 68px; }
    .center { text-align: center !important; }
    .right { text-align: right !important; }

    /* --- TOMBOL, CHECKBOX & STATUS BADGE --- */
    .btn { padding: 5px 11px; border: none; border-radius: 5px; font-size: 12px; font-weight: 600; cursor: pointer; text-decoration: none; display: inline-block; line-height: 1.3; }
    .btn-sm { padding: 4px 9px; font-size: 11.5px; }
    .btn-primary { background: #2563eb; color: #fff; }
    .btn-success { background: #059669; color: #fff; }
    .btn-dark    { background: #334155; color: #fff; }
    .btn-outline { background: #fff; border: 1px solid #94a3b8; color: #1e293b; }

    .chk-inline { display: inline-flex; align-items: center; gap: 5px; margin: 0; cursor: pointer; font-size: 12px; font-weight: 600; color: #334155; user-select: none; }
    .chk-inline input { width: auto; height: auto; margin: 0; }

    .btn-del-x { display: inline-flex; align-items: center; justify-content: center; width: 22px; height: 22px; padding: 0; border: none; border-radius: 4px; background: #dc2626; color: #fff; font-size: 11px; font-weight: 700; line-height: 1; cursor: pointer; }
    .btn-del-x:hover { background: #b91c1c; }

    .status-badge { display: inline-flex; align-items: center; gap: 6px; padding: 2px 8px; border-radius: 999px; font-size: 11px; font-weight: 600; border: 1px solid #cbd5e1; background: #fff; color: #334155; }
    .status-dot { width: 7px; height: 7px; border-radius: 50%; background: #10b981; }
    .status-badge.syncing .status-dot { background: #f59e0b; }
    .status-badge.has-error .status-dot { background: #ef4444; }

    /* --- SUB-KARTU POTONGAN COMPOUND & NON-SS --- */
    .comp-subcard { border: 1px solid #cbd5e1; border-left: 4px solid #2563eb; border-radius: 6px; padding: 8px; margin-top: 8px; background: #fcfcfd; }
    .comp-subcard-head { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 6px; margin-bottom: 6px; }
    .comp-subcard-title { font-weight: 700; font-size: 12.5px; color: #1e293b; }
    .hint { font-size: 11px; color: #64748b; font-weight: normal; margin-left: 4px; }
    .nonss-card { border-left: 4px solid #1e3a8a; background: #f8fafc; }
    .nonss-disabled { opacity: 0.5; pointer-events: none; }

    /* --- LIVE PREVIEW CANVAS & METRIK --- */
    .live-metrics { display: flex; flex-wrap: wrap; gap: 6px; flex-shrink: 0; }
    .metric-pill { background: #f8fafc; border: 1px solid #cbd5e1; border-radius: 5px; padding: 3px 9px; font-size: 11.5px; color: #1e293b; }
    .live-svg-wrap { border: 1px solid #e2e8f0; border-radius: 6px; padding: 6px; background: #fff; flex-shrink: 0; transition: opacity 0.15s ease; }
    .live-svg-wrap.stale { opacity: 0.45; }
    .alert-err { background: #fef2f2; border: 1px solid #ef4444; color: #991b1b; padding: 8px 10px; border-radius: 6px; font-size: 11.5px; flex-shrink: 0; }

    /* --- AREA OUTPUT FULL-WIDTH BAWAH (LEMBAR CETAK T1-07) --- */
    .t107-section { width: 100%; scroll-margin-top: calc(var(--header-h) + 8px); }
    .t107-heading { display: flex; align-items: center; gap: 10px; margin-bottom: 8px; }
    .t107-heading h2 { margin: 0; font-size: 14.5px; color: #0f172a; }
    .sheet-wrapper { width: 100%; background: #fff; padding: 18px; border: 1.5px solid #94a3b8; border-radius: 8px; }
    .spec-sheet { width: 100%; border: 1.5px solid #111; font-family: Arial, Helvetica, sans-serif; color: #111; }
    .spec-table { width: 100%; border-collapse: collapse; font-size: 13px; }
    .spec-table th, .spec-table td { border: 1px solid #111; padding: 4px 6px; text-align: center; height: 26px; }
    .spec-table td.left { text-align: left; padding-left: 8px; }
    .spec-table th { font-weight: normal; }
    .contour-box { display: flex; border-top: 1.5px solid #111; border-bottom: 1.5px solid #111; min-height: 270px; padding: 12px 10px; align-items: flex-start; }
    .contour-info { width: 195px; flex-shrink: 0; font-size: 13.5px; line-height: 1.55; padding: 16px 0 0 6px; }
    .contour-info .ga-label { margin-top: 4px; text-align: right; padding-right: 16px; }
    .contour-svg { flex: 1; overflow-x: auto; }
    .footer-table { width: 100%; border-collapse: collapse; font-size: 13px; }
    .footer-table td { border: 1px solid #111; text-align: center; padding: 4px 6px; }
    .rev-note { font-size: 11px; margin-top: 5px; font-family: Arial, sans-serif; }

    /* --- RESPONSIF LAYAR MENENGAH / KECIL --- */
    @media (max-width: 1200px) {
        .grid-meta { grid-template-columns: repeat(auto-fill, minmax(135px, 1fr)); }
    }
    @media (max-width: 1050px) {
        .sticky-header-wrap { position: static; }
        .workspace-split { grid-template-columns: 1fr; }
        .workspace-left, .workspace-right { height: auto; min-height: 0; max-height: 75vh; }
    }

    /* --- MODE CETAK / SAVE AS PDF (Hanya lembar T1-07 full-width) --- */
    @media print {
        body { background: #fff; }
        .no-print { display: none !important; }
        .container { max-width: 100%; margin: 0; padding: 0; }
        .sheet-wrapper { border: none; padding: 0; border-radius: 0; }
        @page { size: A4 landscape; margin: 10mm; }
    }
</style>
</head>
<body>
<div class="container">

    <form id="mainForm" class="no-print" onsubmit="event.preventDefault(); generateT107(true);">

        <!-- ==================================================================
             [STICKY HEADER: IDENTITAS DOKUMEN + JSON + KONTROL T1-07]
             Tetap menempel di bagian atas saat halaman di-scroll.
             ================================================================== -->
        <div id="appStickyHeader" class="sticky-header-wrap">
            <div class="header-card">
                <div class="header-top-row">
                    <div class="header-brand">
                        <h2>1. Identitas Dokumen</h2>
                        <div class="mode-switch">
                            <button type="button" id="btnModeBlack" class="mode-btn" onclick="setSidewallType('black')">Black Sidewall</button>
                            <button type="button" id="btnModeWhite" class="mode-btn white-mode" onclick="setSidewallType('white')">White Sidewall</button>
                        </div>
                    </div>
                    <div class="header-actions">
                        <button type="button" class="btn btn-outline btn-sm" onclick="exportJSON()">Simpan JSON</button>
                        <label class="btn btn-outline btn-sm" style="margin:0;cursor:pointer;">
                            Muat JSON <input type="file" accept=".json" onchange="importJSON(event)" style="display:none;">
                        </label>
                        <span class="action-divider"></span>
                        <label class="chk-inline">
                            <input type="checkbox" id="chkSpliceDim">
                            Dimensi Splice T1-07
                        </label>
                        <label class="chk-inline">
                            <input type="checkbox" id="chkColorMode">
                            Warna Komponen T1-07
                        </label>
                        <button type="submit" id="btnGenerateT107" class="btn btn-primary btn-sm">Generate Lembar T1-07</button>
                        <button type="button" class="btn btn-dark btn-sm" onclick="window.print()">Cetak Formulir T1-07 / PDF</button>
                    </div>
                </div>
                <div class="grid-meta">
                    <div><label>ASSEMBLY</label><input id="m_assembly"></div>
                    <div><label>DIE NO.</label><input id="m_die_no"></div>
                    <div><label>CODE NO. (Kontur)</label><input id="m_code_no"></div>
                    <div><label>KODE KIRI BAWAH</label><input id="m_gt"></div>
                    <div><label>DATE</label><input id="m_date"></div>
                    <div><label>SIZE</label><input id="m_size"></div>
                    <div><label>DESIGN</label><input id="m_design"></div>
                    <div><label>SPEC. NO.</label><input id="m_spec_no"></div>
                    <div><label>REV. NO.</label><input id="m_rev_no"></div>
                </div>
            </div>
        </div>

        <!-- ==================================================================
             [SPLIT VIEW WORKSPACE — BORDER KIRI & KANAN SEJAJAR PENUH]
             Kiri  (~39%) : Kotak Berborder Scroll Mandiri dengan 2 Tab Input
             Kanan (~61%) : Live Preview SVG + Tabel Ringkasan Compound
             ================================================================== -->
        <div class="workspace-split">

            <!-- KOLOM KIRI: INPUT 2 TAB + SCROLL MANDIRI -->
            <div class="workspace-left">
                <div class="left-tabs-bar">
                    <button type="button" id="tabBtnOuter" class="tab-btn active" onclick="switchLeftTab('outer')">
                        <span>Width &amp; GA Total</span>
                        <span id="tabTotalWidthBadge" class="tab-pill">0 mm</span>
                    </button>
                    <button type="button" id="tabBtnComp" class="tab-btn" onclick="switchLeftTab('comp')">
                        <span>Compound &amp; Potongan</span>
                        <span id="tabCompCountBadge" class="tab-pill">2 Comp</span>
                    </button>
                </div>

                <div class="left-scroll-body">

                    <!-- [TAB 1: WIDTH TOTAL & GA TOTAL] -->
                    <div id="tabPaneOuter" class="tab-pane active">
                        <div class="pane-head">
                            <h3>Width Total &amp; Ga Total — <span id="totalWidthText">0</span> mm</h3>
                            <button type="button" class="btn btn-success btn-sm" onclick="addOuterRow()">+ Segmen</button>
                        </div>
                        <div class="tbl-scroll">
                            <table class="form-tbl" id="outerTable">
                                <thead>
                                    <tr>
                                        <th class="center" style="width:38px;">Titik</th>
                                        <th>Lebar (mm)</th>
                                        <th class="center" style="width:68px;">X Kum.</th>
                                        <th>GA Total</th>
                                        <th class="center" style="width:32px;"></th>
                                    </tr>
                                </thead>
                                <tbody></tbody>
                            </table>
                        </div>
                    </div>

                    <!-- [TAB 2: DAFTAR COMPOUND, SUB-TABEL POTONGAN, & NON-SS] -->
                    <div id="tabPaneComp" class="tab-pane">
                        <div class="pane-head">
                            <h3>Daftar Compound</h3>
                            <button type="button" class="btn btn-success btn-sm" onclick="addCompound()">+ Compound</button>
                        </div>
                        <div class="tbl-scroll">
                            <table class="form-tbl" id="compListTable">
                                <thead>
                                    <tr>
                                        <th class="center" style="width:40px;" title="Compound Induk / Sisa">Induk</th>
                                        <th style="min-width:80px;">Nama</th>
                                        <th style="width:62px;">CODE</th>
                                        <th style="width:64px;">COMP'D</th>
                                        <th style="width:58px;">LEN</th>
                                        <th style="width:34px;">NO.</th>
                                        <th style="width:54px;">GRAV.</th>
                                        <th class="center" style="width:32px;"></th>
                                    </tr>
                                </thead>
                                <tbody></tbody>
                            </table>
                        </div>

                        <div id="subTablesContainer" style="margin-top:10px;"></div>

                        <!-- Panel Non-Staining Sheet (otomatis tampil di mode White Sidewall) -->
                        <div id="nonSsCard" class="comp-subcard nonss-card" style="display:none;margin-top:10px;">
                            <div class="comp-subcard-head">
                                <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                                    <label class="chk-inline" style="font-size:12.5px;color:#0f172a;">
                                        <input type="checkbox" id="ns_enabled" onchange="toggleNonSsEnabled()">
                                        Non-Staining Sheet
                                    </label>
                                    <span id="nsRangeHint" class="hint"></span>
                                </div>
                                <button type="button" class="btn btn-outline btn-sm" onclick="autoCenterNonSs()">Auto Cover (&plusmn;10)</button>
                            </div>
                            <div id="nonSsFieldsWrap" class="tbl-scroll">
                                <table class="form-tbl">
                                    <thead>
                                        <tr>
                                            <th style="min-width:68px;">Nama</th>
                                            <th style="width:60px;">CODE</th>
                                            <th style="width:62px;">COMP'D</th>
                                            <th style="width:58px;">LEN</th>
                                            <th style="width:34px;">NO.</th>
                                            <th style="width:52px;">GRAV.</th>
                                            <th style="width:60px;">Mulai X</th>
                                            <th style="width:54px;">Width</th>
                                            <th style="width:50px;">Gauge</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr>
                                            <td><input id="ns_name" oninput="syncNonSs()"></td>
                                            <td><input id="ns_code_no" oninput="syncNonSs()"></td>
                                            <td><input id="ns_compd" oninput="syncNonSs()"></td>
                                            <td><input type="number" step="any" id="ns_length" oninput="syncNonSs()"></td>
                                            <td><input type="number" id="ns_no" oninput="syncNonSs()"></td>
                                            <td><input type="number" step="any" id="ns_grav" oninput="syncNonSs()"></td>
                                            <td><input type="number" step="any" min="0" id="ns_start_x" oninput="syncNonSs()"></td>
                                            <td><input type="number" step="any" min="0.1" id="ns_width" oninput="syncNonSs()"></td>
                                            <td><input type="number" step="any" min="0.05" id="ns_gauge" oninput="syncNonSs()"></td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>

                </div>
            </div>

            <!-- KOLOM KANAN: LIVE WORKSPACE PRATINJAU (BORDER SEJAJAR SISI KIRI) -->
            <div class="workspace-right">
                <div class="right-panel-head">
                    <h2>Pratinjau Potongan per Compound</h2>
                    <span id="liveStatusBadge" class="status-badge">
                        <span class="status-dot"></span>
                        <span id="liveStatusText">Live Sync</span>
                    </span>
                </div>

                <div class="right-panel-body">
                    <div class="live-metrics">
                        <div class="metric-pill">Lebar Total: <strong id="liveTotalWidth"><?= number_format((float)$result['total_width'], 1, '.', '') ?></strong> mm</div>
                        <div class="metric-pill">Luas Badan: <strong id="liveTotalArea"><?= number_format((float)$result['total_area_cm2'], 3, '.', '') ?></strong> cm&sup2;</div>
                        <div class="metric-pill" id="liveNonSsPill" style="<?= empty($result['non_ss']) ? 'display:none;' : '' ?>">
                            Non SS: <strong id="liveNonSsArea"><?= !empty($result['non_ss']) ? number_format((float)$result['non_ss']['sec_area_cm2'], 3, '.', '') : '0.000' ?></strong> cm&sup2;
                        </div>
                    </div>

                    <div id="liveErrorBox" class="alert-err" style="<?= empty($result['errors']) ? 'display:none;' : '' ?>">
                        <strong>Periksa kembali input Anda:</strong>
                        <ul id="liveErrorList" style="margin:4px 0 0;padding-left:18px;">
                            <?php foreach ($result['errors'] as $err): ?>
                                <li><?= h($err) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>

                    <!-- [OUTPUT 1: SVG PRATINJAU LIVE WORKSPACE] -->
                    <div id="livePreviewWrap" class="live-svg-wrap">
                        <div id="livePreviewSvg"><?= $svgPreview ?></div>
                    </div>

                    <!-- Mini-tabel ringkasan hasil hitung real-time -->
                    <div class="right-summary-box">
                        <table class="form-tbl">
                            <thead>
                                <tr>
                                    <th>Compound</th>
                                    <th class="right">WIDTH</th>
                                    <th class="right">Sec.Area cm&sup2;</th>
                                    <th class="right">Volume cc</th>
                                    <th class="right">Weight kg</th>
                                </tr>
                            </thead>
                            <tbody id="liveSummaryBody">
                                <?php foreach ($result['table_rows'] as $row): ?>
                                <tr>
                                    <td><strong><?= h($row['name']) ?></strong></td>
                                    <td class="right"><?= number_format((float)$row['width_mm'], 1, '.', '') ?></td>
                                    <td class="right"><?= number_format((float)$row['sec_area_cm2'], 3, '.', '') ?></td>
                                    <td class="right"><?= number_format((float)$row['volume_cc'], 3, '.', '') ?></td>
                                    <td class="right"><?= number_format((float)$row['weight_kg'], 3, '.', '') ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

        </div>
    </form>

    <!-- ======================================================================
         [AREA BAWAH FULL-WIDTH: HASIL GENERATE LEMBAR T1-07]
         ====================================================================== -->
    <div id="t107OutputSection" class="t107-section">
        <div class="t107-heading no-print">
            <h2>Hasil Generate Lembar Spesifikasi T1-07</h2>
            <span id="t107GeneratedBadge" class="status-badge">Siap cetak</span>
        </div>
        <div id="t107OutputContainer" class="sheet-wrapper">
            <?= $sheetHtml ?>
        </div>
    </div>

</div>

<script>
/**
 * ============================================================================
 * [BAGIAN JAVASCRIPT: STATE, UTILITAS, TAB KIRI, LIVE SYNC & GENERATE T1-07]
 * ============================================================================
 */

/** Daftar field identitas dokumen pada header (dipakai oleh renderAll & syncMetaToState) */
const META_KEYS = ['assembly', 'die_no', 'code_no', 'gt', 'date', 'size', 'design', 'spec_no', 'rev_no'];

/** Daftar field panel Non-Staining Sheet */
const NON_SS_KEYS = ['name', 'code_no', 'compd', 'length', 'no', 'grav', 'start_x', 'width', 'gauge'];

/** Nilai default cadangan Non-SS untuk kompatibilitas file JSON lama */
const DEFAULT_NON_SS = {
    enabled: 1, name: 'Non SS', code_no: '', compd: '',
    length: 1500, no: 2, grav: 1.100, start_x: 10, width: 30, gauge: 0.6
};

/** State utama aplikasi (disuntikkan dari PHP saat halaman pertama dimuat) */
let state = <?= json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
let liveTimer = null;
let liveAbortCtrl = null;
let activeLeftTab = 'outer';

/**
 * fmtNum(val)
 * Memformat angka maksimal 2 desimal tanpa nol ekor (contoh: 15.00 -> 15, 2.50 -> 2.5).
 */
function fmtNum(val) {
    return Number((parseFloat(val) || 0).toFixed(2));
}

/**
 * el(tag, attrs, text)
 * Helper pembuat elemen DOM HTML secara aman (mencegah injeksi HTML/XSS).
 */
function el(tag, attrs = {}, text = null) {
    const node = document.createElement(tag);
    Object.entries(attrs).forEach(([k, v]) => {
        if (k === 'class') node.className = v;
        else if (k === 'style') node.style.cssText = v;
        else if (k.startsWith('on') && typeof v === 'function') node.addEventListener(k.slice(2), v);
        else if (v !== false && v !== null && v !== undefined) node.setAttribute(k, v);
    });
    if (text !== null) node.textContent = text;
    return node;
}

/**
 * syncHeaderHeight()
 * Mengukur tinggi aktual sticky header lalu memperbarui variabel CSS --header-h
 * agar tinggi panel kiri & kanan selalu pas 1 layar penuh dan sejajar.
 */
function syncHeaderHeight() {
    const hdr = document.getElementById('appStickyHeader');
    if (hdr) {
        document.documentElement.style.setProperty('--header-h', hdr.offsetHeight + 'px');
    }
}

/**
 * normalizeState()
 * Memastikan properti `sidewall_type` dan `non_ss` selalu valid (aman saat Muat JSON lama).
 */
function normalizeState() {
    if (state.sidewall_type !== 'white') state.sidewall_type = 'black';
    if (!state.non_ss || typeof state.non_ss !== 'object') {
        state.non_ss = { ...DEFAULT_NON_SS };
    }
}

/**
 * postAjax(action, signal)
 * Helper terpusat untuk mengirim state JSON ke endpoint PHP ('live_preview' / 'generate_t107').
 */
async function postAjax(action, signal = undefined) {
    syncMetaToState();
    const fd = new FormData();
    fd.append('ajax_action', action);
    fd.append('payload_json', JSON.stringify(state));

    const resp = await fetch(window.location.href, { method: 'POST', body: fd, signal });
    if (!resp.ok) throw new Error('HTTP ' + resp.status);
    return resp.json();
}

/**
 * switchLeftTab(tabName)
 * Berpindah antara Tab 1 ('outer' = Width & GA Total) dan Tab 2 ('comp' = Compound & Potongan).
 */
function switchLeftTab(tabName) {
    activeLeftTab = (tabName === 'comp') ? 'comp' : 'outer';
    document.getElementById('tabBtnOuter').classList.toggle('active', activeLeftTab === 'outer');
    document.getElementById('tabBtnComp').classList.toggle('active', activeLeftTab === 'comp');
    document.getElementById('tabPaneOuter').classList.toggle('active', activeLeftTab === 'outer');
    document.getElementById('tabPaneComp').classList.toggle('active', activeLeftTab === 'comp');
}

/**
 * updateTabBadges()
 * Memperbarui lencana jumlah compound & status Non-SS pada tombol Tab 2.
 */
function updateTabBadges() {
    const count     = state.components.length;
    const withNonSs = (state.sidewall_type === 'white' && state.non_ss && state.non_ss.enabled);
    document.getElementById('tabCompCountBadge').textContent = withNonSs ? `${count} + Non SS` : `${count} Comp`;
}

/**
 * scheduleLivePreview(delay)
 * Menjadwalkan sinkronisasi pratinjau kanan dengan jeda (debounce 200ms) agar
 * ketikan cepat tetap ringan di browser & server lokal.
 */
function scheduleLivePreview(delay = 200) {
    setLiveStatus('syncing', 'Menghitung...');
    clearTimeout(liveTimer);
    liveTimer = setTimeout(fetchLivePreview, delay);
}

/**
 * setLiveStatus(mode, text)
 * Mengubah warna indikator titik & teks status pada header panel pratinjau kanan.
 */
function setLiveStatus(mode, text) {
    const badge = document.getElementById('liveStatusBadge');
    badge.classList.remove('syncing', 'has-error');
    if (mode === 'syncing') badge.classList.add('syncing');
    if (mode === 'error') badge.classList.add('has-error');
    document.getElementById('liveStatusText').textContent = text;
}

/**
 * fetchLivePreview()
 * Meminta hasil perhitungan & SVG pratinjau terbaru via AJAX lalu langsung
 * memperbarui metrik luas, pesan validasi, grafik SVG, dan tabel ringkasan kanan.
 */
async function fetchLivePreview() {
    if (liveAbortCtrl) liveAbortCtrl.abort();
    liveAbortCtrl = new AbortController();

    try {
        const res = await postAjax('live_preview', liveAbortCtrl.signal);

        document.getElementById('liveTotalWidth').textContent = res.total_width;
        document.getElementById('liveTotalArea').textContent  = res.total_area_cm2;

        const nonSsPill = document.getElementById('liveNonSsPill');
        if (res.non_ss_area_cm2 !== null) {
            nonSsPill.style.display = 'inline-block';
            document.getElementById('liveNonSsArea').textContent = res.non_ss_area_cm2;
        } else {
            nonSsPill.style.display = 'none';
        }

        const errBox  = document.getElementById('liveErrorBox');
        const errList = document.getElementById('liveErrorList');
        const svgWrap = document.getElementById('livePreviewWrap');
        const svgEl   = document.getElementById('livePreviewSvg');

        if (Array.isArray(res.errors) && res.errors.length > 0) {
            errBox.style.display = 'block';
            errList.innerHTML = '';
            res.errors.forEach(msg => errList.appendChild(el('li', {}, msg)));
            svgWrap.classList.add('stale');
            setLiveStatus('error', 'Periksa Input');
        } else {
            errBox.style.display = 'none';
            svgWrap.classList.remove('stale');
            if (res.svg_preview) svgEl.innerHTML = res.svg_preview;
            setLiveStatus('ok', 'Live Sync');
        }

        const tbody = document.getElementById('liveSummaryBody');
        tbody.innerHTML = '';
        (res.summary_rows || []).forEach(r => {
            const tr     = el('tr');
            const tdName = el('td');
            tdName.appendChild(el('strong', {}, r.name || '-'));
            tr.appendChild(tdName);
            tr.appendChild(el('td', { class: 'right' }, r.width_mm));
            tr.appendChild(el('td', { class: 'right' }, r.sec_area_cm2));
            tr.appendChild(el('td', { class: 'right' }, r.volume_cc));
            tr.appendChild(el('td', { class: 'right' }, r.weight_kg));
            tbody.appendChild(tr);
        });
    } catch (err) {
        if (err.name !== 'AbortError') {
            setLiveStatus('error', 'Gagal Sync');
        }
    }
}

/**
 * generateT107(scrollToResult)
 * Merender ulang lembar spesifikasi T1-07 full-width di bagian bawah via AJAX.
 * Jika tidak ada error dan scrollToResult = true, layar otomatis menggulir ke hasil.
 */
async function generateT107(scrollToResult = true) {
    const btn     = document.getElementById('btnGenerateT107');
    const oldText = btn.textContent;
    btn.disabled  = true;
    btn.textContent = 'Generating...';

    try {
        const res = await postAjax('generate_t107');

        document.getElementById('t107OutputContainer').innerHTML  = res.sheet_html;
        document.getElementById('t107GeneratedBadge').textContent = 'Digenerate pukul ' + res.generated_at;

        if (Array.isArray(res.errors) && res.errors.length > 0) {
            fetchLivePreview();
        } else if (scrollToResult) {
            document.getElementById('t107OutputSection').scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    } catch (err) {
        alert('Gagal generate lembar T1-07. Periksa koneksi server lokal.');
    } finally {
        btn.disabled    = false;
        btn.textContent = oldText;
    }
}

/**
 * renderAll()
 * Menggambar ulang seluruh komponen form (header, tabel kontur luar, daftar
 * compound, sub-tabel potongan, & Non-SS) dari objek `state`.
 */
function renderAll() {
    normalizeState();
    META_KEYS.forEach(k => {
        document.getElementById('m_' + k).value = state.meta[k] ?? '';
    });
    document.getElementById('chkSpliceDim').checked = Boolean(state.show_splice_dim);
    document.getElementById('chkColorMode').checked = Boolean(state.color_mode);

    renderModeUI();
    renderOuterTable();
    renderCompListTable();
    renderSubTables();
    renderNonSsFields();
    updateTabBadges();
    syncHeaderHeight();
}

/**
 * setSidewallType(type)
 * Mengubah mode sidewall ('black' atau 'white'), memperbarui UI, dan memicu live sync.
 */
function setSidewallType(type) {
    state.sidewall_type = (type === 'white') ? 'white' : 'black';
    renderModeUI();
    updateTabBadges();
    scheduleLivePreview(50);
}

/**
 * renderModeUI()
 * Menandai tombol mode aktif dan menampilkan/menyembunyikan panel Non-Staining Sheet.
 */
function renderModeUI() {
    const isWhite = (state.sidewall_type === 'white');
    document.getElementById('btnModeBlack').classList.toggle('active', !isWhite);
    document.getElementById('btnModeWhite').classList.toggle('active', isWhite);
    document.getElementById('nonSsCard').style.display = isWhite ? 'block' : 'none';
}

/**
 * renderNonSsFields()
 * Mengisi seluruh input panel Non-Staining Sheet dari objek `state.non_ss`.
 */
function renderNonSsFields() {
    const ns = state.non_ss;
    document.getElementById('ns_enabled').checked = Boolean(ns.enabled);
    NON_SS_KEYS.forEach(k => {
        document.getElementById('ns_' + k).value = ns[k] ?? '';
    });
    toggleNonSsEnabled(false);
    updateNonSsHint();
}

/**
 * toggleNonSsEnabled(triggerLive)
 * Mengaktifkan atau menonaktifkan lapisan Non-Staining Sheet pada mode White Sidewall.
 */
function toggleNonSsEnabled(triggerLive = true) {
    const enabled = document.getElementById('ns_enabled').checked;
    state.non_ss.enabled = enabled ? 1 : 0;
    document.getElementById('nonSsFieldsWrap').classList.toggle('nonss-disabled', !enabled);
    updateTabBadges();
    if (triggerLive) scheduleLivePreview(80);
}

/**
 * syncNonSs(triggerLive)
 * Menyalin nilai seluruh kolom input panel Non-SS ke `state.non_ss`.
 */
function syncNonSs(triggerLive = true) {
    const ns = state.non_ss;
    ns.name    = document.getElementById('ns_name').value;
    ns.code_no = document.getElementById('ns_code_no').value;
    ns.compd   = document.getElementById('ns_compd').value;
    ns.length  = parseFloat(document.getElementById('ns_length').value) || 0;
    ns.no      = parseInt(document.getElementById('ns_no').value, 10) || 2;
    ns.grav    = parseFloat(document.getElementById('ns_grav').value) || 0;
    ns.start_x = parseFloat(document.getElementById('ns_start_x').value) || 0;
    ns.width   = parseFloat(document.getElementById('ns_width').value) || 0;
    ns.gauge   = parseFloat(document.getElementById('ns_gauge').value) || 0;
    updateNonSsHint();
    if (triggerLive) scheduleLivePreview();
}

/**
 * updateNonSsHint()
 * Menampilkan ringkasan rentang posisi X dan tebal (t) di header panel Non-SS.
 */
function updateNonSsHint() {
    const sx = parseFloat(state.non_ss.start_x) || 0;
    const w  = parseFloat(state.non_ss.width) || 0;
    document.getElementById('nsRangeHint').textContent =
        `(X: ${fmtNum(sx)}–${fmtNum(sx + w)} | t=${fmtNum(state.non_ss.gauge)})`;
}

/**
 * autoCenterNonSs()
 * Mendeteksi compound kantong atas (WSW), lalu mengisi Mulai X dan Width Non-SS
 * otomatis dengan margin penutup 10 mm di kiri dan 10 mm di kanan (Width = WSW + 20 mm).
 */
function autoCenterNonSs() {
    const MARGIN = 10;
    const totalW = state.segments.reduce((acc, v) => acc + (parseFloat(v) || 0), 0);
    if (totalW <= 0) return;

    let wswSpan        = null;
    let fallbackMiddle = null;

    for (const c of state.components) {
        if (c.is_main || !Array.isArray(c.widths) || c.widths.length < 2) continue;
        const xStart = parseFloat(c.widths[0]) || 0;
        let xEnd     = xStart;
        for (let i = 1; i < c.widths.length; i++) xEnd += (parseFloat(c.widths[i]) || 0);

        if (xStart > 0.1 && xEnd < totalW - 0.1) {
            if (!fallbackMiddle) fallbackMiddle = { xStart, xEnd };
            const gas = Array.isArray(c.gauges) ? c.gauges.map(v => parseFloat(v) || 0) : [];
            if (gas.length >= 3 && gas[0] > 0.2 && gas[gas.length - 1] > 0.2) {
                const edgeMin = Math.min(gas[0], gas[gas.length - 1]);
                if (gas.slice(1, -1).some(g => g < edgeMin - 0.1)) {
                    wswSpan = { xStart, xEnd };
                    break;
                }
            }
        }
    }

    const target = wswSpan || fallbackMiddle;
    if (!target) {
        alert('Compound WSW (posisi tengah/menggantung) belum ditemukan. Pastikan sub-tabel WSW sudah diisi.');
        return;
    }

    const newStart = Math.max(0, target.xStart - MARGIN);
    const newEnd   = Math.min(totalW, target.xEnd + MARGIN);

    state.non_ss.start_x = fmtNum(newStart);
    state.non_ss.width   = fmtNum(Math.max(0, newEnd - newStart));

    document.getElementById('ns_start_x').value = state.non_ss.start_x;
    document.getElementById('ns_width').value   = state.non_ss.width;
    updateNonSsHint();
    scheduleLivePreview(50);
}

/**
 * renderOuterTable()
 * Merender baris-baris Tab 1 (Width Total & Ga Total) dari `state.segments` & `state.gauges`.
 */
function renderOuterTable() {
    const tbody = document.querySelector('#outerTable tbody');
    tbody.innerHTML = '';

    state.gauges.forEach((ga, i) => {
        const seg = (i === 0) ? 0 : (parseFloat(state.segments[i - 1]) || 0);
        const tr  = el('tr');
        tr.appendChild(el('td', { class: 'center' }, '#' + i));

        const tdSeg  = el('td');
        const inpSeg = el('input', { type: 'number', step: 'any', min: i === 0 ? '0' : '0.1', readonly: i === 0 });
        inpSeg.value = seg;
        if (i > 0) {
            inpSeg.addEventListener('input', () => {
                state.segments[i - 1] = parseFloat(inpSeg.value) || 0;
                updateOuterCumX();
                scheduleLivePreview();
            });
        }
        tdSeg.appendChild(inpSeg);
        tr.appendChild(tdSeg);

        tr.appendChild(el('td', { class: 'cum-x' }, '0'));

        const tdGa  = el('td');
        const inpGa = el('input', { type: 'number', step: 'any', min: '0' });
        inpGa.value = ga;
        inpGa.addEventListener('input', () => {
            state.gauges[i] = parseFloat(inpGa.value) || 0;
            scheduleLivePreview();
        });
        tdGa.appendChild(inpGa);
        tr.appendChild(tdGa);

        const tdAct = el('td', { class: 'center' });
        if (i > 0) {
            tdAct.appendChild(el('button', {
                type: 'button', class: 'btn-del-x', title: 'Hapus segmen',
                onclick: () => {
                    if (state.gauges.length <= 2) return alert('Minimal 1 segmen (2 titik).');
                    state.gauges.splice(i, 1);
                    state.segments.splice(i - 1, 1);
                    renderOuterTable();
                    scheduleLivePreview(80);
                }
            }, 'X'));
        }
        tr.appendChild(tdAct);
        tbody.appendChild(tr);
    });

    updateOuterCumX();
}

/**
 * updateOuterCumX()
 * Menghitung ulang kolom Posisi X Kumulatif dan total lebar pada Tab 1 & lencana tab.
 */
function updateOuterCumX() {
    let cumX = 0;
    document.querySelectorAll('#outerTable tbody tr').forEach((tr, i) => {
        if (i > 0) cumX += (parseFloat(state.segments[i - 1]) || 0);
        tr.querySelector('.cum-x').textContent = fmtNum(cumX);
    });
    const totalText = fmtNum(cumX);
    document.getElementById('totalWidthText').textContent     = totalText;
    document.getElementById('tabTotalWidthBadge').textContent = totalText + ' mm';
}

/**
 * addOuterRow()
 * Menambahkan 1 segmen baru (default lebar 10 mm, GA 1.0 mm) pada kontur luar.
 */
function addOuterRow() {
    state.segments.push(10);
    state.gauges.push(1.0);
    renderOuterTable();
    scheduleLivePreview(80);
}

/**
 * renderCompListTable()
 * Merender tabel Daftar Compound pada Tab 2 (Induk/Sisa, Nama, CODE, COMP'D, LEN, NO., GRAV.).
 */
function renderCompListTable() {
    const tbody = document.querySelector('#compListTable tbody');
    tbody.innerHTML = '';

    state.components.forEach((c, idx) => {
        const tr     = el('tr');
        const tdMain = el('td', { class: 'center' });
        const rad    = el('input', { type: 'radio', name: 'main_comp_radio', style: 'width:auto;height:auto;' });
        rad.checked  = Boolean(c.is_main);
        rad.addEventListener('change', () => {
            state.components.forEach((item, j) => { item.is_main = (j === idx) ? 1 : 0; });
            renderSubTables();
            scheduleLivePreview(80);
        });
        tdMain.appendChild(rad);
        tr.appendChild(tdMain);

        [
            ['name', 'text'], ['code_no', 'text'], ['compd', 'text'],
            ['length', 'number'], ['no', 'number'], ['grav', 'number']
        ].forEach(([key, type]) => {
            const td  = el('td');
            const inp = el('input', { type, step: type === 'number' ? 'any' : null });
            inp.value = c[key] ?? '';
            inp.addEventListener('input', () => {
                c[key] = (type === 'number') ? (parseFloat(inp.value) || 0) : inp.value;
                if (key === 'name') renderSubTables();
                scheduleLivePreview();
            });
            td.appendChild(inp);
            tr.appendChild(td);
        });

        const tdAct = el('td', { class: 'center' });
        tdAct.appendChild(el('button', {
            type: 'button', class: 'btn-del-x', title: 'Hapus compound',
            onclick: () => {
                if (state.components.length <= 1) return alert('Minimal harus ada 1 compound.');
                state.components.splice(idx, 1);
                renderCompListTable();
                renderSubTables();
                scheduleLivePreview(80);
            }
        }, 'X'));
        tr.appendChild(tdAct);
        tbody.appendChild(tr);
    });
    updateTabBadges();
}

/**
 * addCompound()
 * Menambahkan 1 compound baru ke daftar (mewarisi CODE NO. & LENGTH dari compound pertama).
 */
function addCompound() {
    const ref = state.components[0] || { code_no: '', length: 1500 };
    state.components.push({
        name: 'Comp ' + (state.components.length + 1),
        code_no: ref.code_no || '',
        compd: '',
        length: ref.length || 1500,
        no: 2,
        grav: 1.100,
        is_main: 0,
        widths: [0, 15],
        gauges: [0.5, 2.5]
    });
    renderCompListTable();
    renderSubTables();
    scheduleLivePreview(80);
}

/**
 * renderSubTables()
 * Merender sub-tabel potongan (Mulai X, Lebar Segmen, & GA) untuk setiap compound non-induk.
 */
function renderSubTables() {
    const container = document.getElementById('subTablesContainer');
    container.innerHTML = '';

    const nonMain = state.components.filter(c => !c.is_main);
    if (nonMain.length === 0) return;

    container.appendChild(el('h4', { style: 'margin:0 0 5px;font-size:12px;color:#475569;' },
        'Detail Potongan per Compound (#0 = mulai X dari kiri, lalu lebar segmen)'));

    nonMain.forEach((c) => {
        if (!Array.isArray(c.gauges) || c.gauges.length < 2) {
            c.widths = [0, 15];
            c.gauges = [0.5, 2.5];
        }
        while ((c.widths || []).length < c.gauges.length) {
            if (!c.widths) c.widths = [];
            c.widths.push(10);
        }

        const box       = el('div', { class: 'comp-subcard' });
        const head      = el('div', { class: 'comp-subcard-head' });
        const titleWrap = el('div', { class: 'comp-subcard-title' }, 'Potongan: ' + (c.name || '(Tanpa Nama)'));
        const spanInfo  = el('span', { class: 'hint' });
        titleWrap.appendChild(spanInfo);
        head.appendChild(titleWrap);

        head.appendChild(el('button', {
            type: 'button', class: 'btn btn-success btn-sm',
            onclick: () => {
                c.widths.push(10);
                c.gauges.push(1.0);
                renderSubTables();
                scheduleLivePreview(80);
            }
        }, '+ Segmen'));
        box.appendChild(head);

        const tbl   = el('table', { class: 'form-tbl' });
        const thead = el('thead');
        const htr   = el('tr');
        htr.appendChild(el('th', { class: 'center', style: 'width:42px;' }, 'Titik'));
        htr.appendChild(el('th', {}, 'Mulai X (#0) / Lebar'));
        htr.appendChild(el('th', { class: 'center', style: 'width:64px;' }, 'Pos. X'));
        htr.appendChild(el('th', {}, 'GA (mm)'));
        htr.appendChild(el('th', { class: 'center', style: 'width:32px;' }, ''));
        thead.appendChild(htr);
        tbl.appendChild(thead);

        const tbody = el('tbody');
        c.gauges.forEach((ga, i) => {
            const tr = el('tr');
            tr.appendChild(el('td', { class: 'center' }, i === 0 ? '#0' : ('#' + i)));

            const tdW  = el('td');
            const inpW = el('input', {
                type: 'number', step: 'any', min: i === 0 ? '0' : '0.1',
                placeholder: i === 0 ? 'Mulai X' : 'Lebar'
            });
            inpW.value = parseFloat(c.widths[i]) || 0;
            inpW.addEventListener('input', () => {
                c.widths[i] = parseFloat(inpW.value) || 0;
                updateSubCumX(tbl, c, spanInfo);
                scheduleLivePreview();
            });
            tdW.appendChild(inpW);
            tr.appendChild(tdW);

            tr.appendChild(el('td', { class: 'cum-x' }, '0'));

            const tdGa  = el('td');
            const inpGa = el('input', { type: 'number', step: 'any', min: '0' });
            inpGa.value = ga;
            inpGa.addEventListener('input', () => {
                c.gauges[i] = parseFloat(inpGa.value) || 0;
                scheduleLivePreview();
            });
            tdGa.appendChild(inpGa);
            tr.appendChild(tdGa);

            const tdAct = el('td', { class: 'center' });
            if (i > 0) {
                tdAct.appendChild(el('button', {
                    type: 'button', class: 'btn-del-x', title: 'Hapus segmen',
                    onclick: () => {
                        if (c.gauges.length <= 2) return alert('Minimal 1 segmen (2 titik).');
                        c.gauges.splice(i, 1);
                        c.widths.splice(i, 1);
                        renderSubTables();
                        scheduleLivePreview(80);
                    }
                }, 'X'));
            }
            tr.appendChild(tdAct);
            tbody.appendChild(tr);
        });

        tbl.appendChild(tbody);
        box.appendChild(tbl);
        container.appendChild(box);
        updateSubCumX(tbl, c, spanInfo);
    });
}

/**
 * updateSubCumX(tbl, c, spanInfo)
 * Menghitung ulang kolom Posisi X kumulatif dan label rentang "(X: ... | W: ...)"
 * untuk satu sub-tabel potongan compound.
 */
function updateSubCumX(tbl, c, spanInfo) {
    let cumX     = 0;
    const startX = parseFloat(c.widths[0]) || 0;
    tbl.querySelectorAll('tbody tr').forEach((tr, i) => {
        const w = parseFloat(c.widths[i]) || 0;
        cumX    = (i === 0) ? w : (cumX + w);
        tr.querySelector('.cum-x').textContent = fmtNum(cumX);
    });
    spanInfo.textContent = `(X: ${fmtNum(startX)}–${fmtNum(cumX)} | W: ${fmtNum(cumX - startX)})`;
}

/**
 * syncMetaToState()
 * Menyalin seluruh input identitas dokumen, opsi checkbox T1-07, & Non-SS ke `state`.
 */
function syncMetaToState() {
    META_KEYS.forEach(k => {
        state.meta[k] = document.getElementById('m_' + k).value;
    });
    state.show_splice_dim = document.getElementById('chkSpliceDim').checked ? 1 : 0;
    state.color_mode      = document.getElementById('chkColorMode').checked ? 1 : 0;
    syncNonSs(false);
}

/**
 * exportJSON()
 * Mengunduh seluruh state spesifikasi saat ini sebagai file `.json` ke komputer.
 */
function exportJSON() {
    syncMetaToState();
    const blob = new Blob([JSON.stringify(state, null, 2)], { type: 'application/json' });
    const url  = URL.createObjectURL(blob);
    const a    = document.createElement('a');
    a.href     = url;
    a.download = (state.meta.spec_no || 'sidewall-spec') + '.json';
    a.click();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
}

/**
 * importJSON(e)
 * Membaca file `.json` yang dipilih pengguna, mengisi ulang seluruh form, lalu
 * langsung menyinkronkan Live Preview dan lembar T1-07 tanpa reload halaman.
 */
function importJSON(e) {
    const file = e.target.files[0];
    if (!file) return;
    const reader = new FileReader();
    reader.onload = () => {
        try {
            const parsed = JSON.parse(reader.result);
            if (!parsed || !Array.isArray(parsed.gauges) || !Array.isArray(parsed.components)) {
                throw new Error('Format tidak sesuai');
            }
            state = parsed;
            normalizeState();
            renderAll();
            fetchLivePreview();
            generateT107(false);
        } catch (err) {
            alert('File JSON tidak valid.');
        } finally {
            // Reset input file agar file yang sama dapat dimuat ulang jika diperlukan
            e.target.value = '';
        }
    };
    reader.readAsText(file);
}

// Guard: cegah angka input berubah tanpa sengaja saat scroll mouse di atas kolom number
document.addEventListener('wheel', function () {
    if (document.activeElement && document.activeElement.type === 'number') {
        document.activeElement.blur();
    }
}, { passive: true });

// Pantau perubahan ukuran header agar tinggi split view kiri & kanan selalu presisi
window.addEventListener('resize', syncHeaderHeight);
if (typeof ResizeObserver !== 'undefined') {
    new ResizeObserver(syncHeaderHeight).observe(document.getElementById('appStickyHeader'));
}

// Inisialisasi tampilan awal saat halaman selesai dimuat
renderAll();
</script>
</body>
</html>