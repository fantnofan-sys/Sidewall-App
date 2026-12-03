<?php
declare(strict_types=1);

/**
 * ============================================================================
 * BAGIAN PHP (SERVER-SIDE CONTROLLER + AJAX LIVE PREVIEW ENDPOINT)
 * ============================================================================
 * Mendukung 2 mode request:
 * 1. Normal GET / POST : merender halaman lengkap Split-Screen Workspace.
 * 2. AJAX POST (ajax=1): mengembalikan JSON hasil kalkulasi & SVG terbaru
 *    agar pratinjau kanan berubah secara real-time saat angka diketik.
 */
require_once __DIR__ . '/engine.php';

// 1. State awal bawaan (saat halaman dibuka pertama kali tanpa POST)
$data = [
    'sidewall_type' => 'black', // Pilihan mode: 'black' atau 'white'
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

// 2. Tangkap data kiriman form (POST / AJAX) dan sanitasi tipe data
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['payload_json'])) {
    $decoded = json_decode((string)$_POST['payload_json'], true);
    if (is_array($decoded)) {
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
    }
}

// 3. Eksekusi perhitungan & pembuatan kedua diagram SVG
$result     = SidewallEngine::calculate($data);
$svgT107    = SidewallSvgRenderer::renderT107($result, (bool)$data['color_mode']);
$svgPreview = SidewallSvgRenderer::renderPreviewChart($result);

// 4. Jika request berasal dari AJAX Live Update, kirim JSON lalu selesai
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ajax'] ?? '') === '1') {
    header('Content-Type: application/json; charset=utf-8');
    $cleanRows = [];
    foreach ($result['table_rows'] as $idx => $row) {
        $isNonSs = !empty($row['is_non_ss']);
        $isPocket = !empty($row['is_top_pocket']);
        $fill = $isNonSs
            ? '#cbd5e1'
            : ($isPocket ? '#ffffff' : SidewallEngine::FILL_COLORS[$idx % count(SidewallEngine::FILL_COLORS)]);
        $line = $isNonSs
            ? '#1e3a8a'
            : ($isPocket ? '#dc2626' : SidewallEngine::LINE_COLORS[$idx % count(SidewallEngine::LINE_COLORS)]);

        $cleanRows[] = [
            'name'         => (string)($row['name'] ?? ''),
            'code_no'      => (string)($row['code_no'] ?? ''),
            'compd'        => (string)($row['compd'] ?? ''),
            'width_mm'     => (float)($row['width_mm'] ?? 0),
            'length'       => (float)($row['length'] ?? 0),
            'sec_area_cm2' => (float)($row['sec_area_cm2'] ?? 0),
            'volume_cc'    => (float)($row['volume_cc'] ?? 0),
            'weight_kg'    => (float)($row['weight_kg'] ?? 0),
            'no'           => (int)($row['no'] ?? 0),
            'grav'         => (float)($row['grav'] ?? 0),
            'is_main'      => !empty($row['is_main']),
            'is_non_ss'    => $isNonSs,
            'fill_color'   => $fill,
            'line_color'   => $line,
        ];
    }

    echo json_encode([
        'errors'          => $result['errors'],
        'total_width'     => $result['total_width'],
        'total_area_cm2'  => $result['total_area_cm2'],
        'non_ss_area_cm2' => $result['non_ss']['sec_area_cm2'] ?? null,
        'svg_preview'     => $svgPreview,
        'svg_t107'        => $svgT107,
        'table_rows'      => $cleanRows,
        'meta'            => $data['meta'],
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// Helper keamanan XSS
$h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Sidewall Contour Spec Generator</title>
<style>
    /* --- RESET & VARIABEL TEMA --- */
    :root {
        --bg: #f1f5f9;
        --surface: #ffffff;
        --surface-soft: #f8fafc;
        --border: #cbd5e1;
        --border-soft: #e2e8f0;
        --text: #0f172a;
        --text-muted: #64748b;
        --primary: #2563eb;
        --primary-hover: #1d4ed8;
        --success: #059669;
        --success-soft: #ecfdf5;
        --danger: #dc2626;
        --danger-soft: #fef2f2;
        --dark: #1e293b;
        --radius: 10px;
    }
    * { box-sizing: border-box; }
    body {
        margin: 0;
        font-family: 'Segoe UI', system-ui, -apple-system, Arial, sans-serif;
        background: var(--bg);
        color: var(--text);
        font-size: 13px;
        line-height: 1.4;
    }

    /* --- STICKY TOP HEADER BAR --- */
    .app-topbar {
        position: sticky;
        top: 0;
        z-index: 50;
        background: var(--surface);
        border-bottom: 1px solid var(--border);
        padding: 9px 16px;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        flex-wrap: wrap;
        box-shadow: 0 1px 4px rgba(15, 23, 42, 0.05);
    }
    .topbar-left {
        display: flex;
        align-items: center;
        gap: 12px;
        flex-wrap: wrap;
        min-width: 0;
    }
    .app-title {
        margin: 0;
        font-size: 16px;
        font-weight: 700;
        letter-spacing: -0.01em;
        color: var(--text);
        white-space: nowrap;
    }
    .doc-pill {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        background: var(--surface-soft);
        border: 1px solid var(--border);
        border-radius: 7px;
        padding: 4px 6px 4px 10px;
        font-size: 12.5px;
        color: #334155;
        max-width: 100%;
    }
    .doc-pill-text {
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
        max-width: 380px;
        font-weight: 500;
    }
    .badge-mode {
        display: inline-block;
        padding: 2px 7px;
        border-radius: 4px;
        font-size: 11px;
        font-weight: 700;
        border: 1px solid #94a3b8;
        background: #f1f5f9;
        color: #1e293b;
        white-space: nowrap;
    }
    .badge-mode.white {
        background: #eff6ff;
        border-color: #93c5fd;
        color: #1d4ed8;
    }
    .topbar-actions {
        display: flex;
        align-items: center;
        gap: 7px;
        flex-wrap: wrap;
    }

    /* --- COLLAPSIBLE DOCUMENT IDENTITY DRAWER --- */
    .meta-drawer {
        display: none;
        background: var(--surface);
        border-bottom: 1px solid var(--border);
        padding: 12px 16px 14px;
        box-shadow: 0 6px 16px rgba(15, 23, 42, 0.06);
    }
    .meta-drawer.open { display: block; }
    .meta-drawer-head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 10px;
        flex-wrap: wrap;
        margin-bottom: 10px;
        padding-bottom: 8px;
        border-bottom: 1px solid var(--border-soft);
    }
    .meta-drawer-title {
        font-size: 13.5px;
        font-weight: 700;
        color: var(--text);
        display: flex;
        align-items: center;
        gap: 12px;
        flex-wrap: wrap;
    }
    .grid-meta {
        display: grid;
        grid-template-columns: repeat(auto-fill, minmax(175px, 1fr));
        gap: 9px 12px;
    }

    /* --- TOMBOL & FORM CONTROLS --- */
    label.field-lbl {
        display: block;
        font-size: 11px;
        font-weight: 600;
        color: #475569;
        margin-bottom: 3px;
        text-transform: uppercase;
        letter-spacing: 0.02em;
    }
    input[type="text"],
    input[type="number"],
    input:not([type]) {
        width: 100%;
        padding: 5px 8px;
        border: 1px solid var(--border);
        border-radius: 6px;
        font-size: 13px;
        color: var(--text);
        background: #fff;
        transition: border-color 0.15s, box-shadow 0.15s;
    }
    input:focus {
        outline: none;
        border-color: var(--primary);
        box-shadow: 0 0 0 2px rgba(37, 99, 235, 0.14);
    }
    input[readonly] {
        background: var(--surface-soft);
        color: var(--text-muted);
        border-color: var(--border-soft);
    }

    .btn {
        padding: 6px 12px;
        border: 1px solid transparent;
        border-radius: 7px;
        font-size: 12.5px;
        font-weight: 600;
        cursor: pointer;
        text-decoration: none;
        display: inline-flex;
        align-items: center;
        gap: 5px;
        transition: background 0.15s, border-color 0.15s, color 0.15s;
        white-space: nowrap;
    }
    .btn-sm { padding: 4px 9px; font-size: 12px; border-radius: 6px; }
    .btn-primary { background: var(--primary); color: #fff; }
    .btn-primary:hover { background: var(--primary-hover); }
    .btn-dark { background: var(--dark); color: #fff; }
    .btn-dark:hover { background: #0f172a; }
    .btn-outline { background: #fff; border-color: var(--border); color: #1e293b; }
    .btn-outline:hover { background: var(--surface-soft); border-color: #94a3b8; }
    .btn-success-soft {
        background: var(--success-soft);
        border-color: #6ee7b7;
        color: #047857;
    }
    .btn-success-soft:hover { background: #d1fae5; border-color: #34d399; }

    /* Ikon hapus minimalis '×' */
    .btn-icon-del {
        width: 26px;
        height: 26px;
        padding: 0;
        border: 1px solid transparent;
        border-radius: 6px;
        background: transparent;
        color: #94a3b8;
        font-size: 17px;
        line-height: 1;
        cursor: pointer;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        transition: all 0.15s;
    }
    .btn-icon-del:hover {
        background: var(--danger-soft);
        border-color: #fecaca;
        color: var(--danger);
    }

    /* Mode Switcher (Black / White Sidewall) */
    .mode-switch {
        display: inline-flex;
        background: #e2e8f0;
        padding: 2px;
        border-radius: 7px;
        gap: 2px;
    }
    .mode-btn {
        padding: 4px 12px;
        border: none;
        border-radius: 5px;
        font-size: 12px;
        font-weight: 600;
        cursor: pointer;
        background: transparent;
        color: #334155;
    }
    .mode-btn.active { background: #0f172a; color: #fff; }
    .mode-btn.active.white-mode { background: var(--primary); color: #fff; }

    /* --- SPLIT-SCREEN WORKSPACE LAYOUT --- */
    .workspace {
        max-width: 1720px;
        margin: 0 auto;
        padding: 12px 14px 28px;
        display: grid;
        grid-template-columns: minmax(430px, 43%) minmax(0, 1fr);
        gap: 14px;
        align-items: start;
    }

    .panel-card {
        background: var(--surface);
        border: 1px solid var(--border);
        border-radius: var(--radius);
        box-shadow: 0 1px 3px rgba(15, 23, 42, 0.04);
        overflow: hidden;
    }

    /* Panel Kiri (Scroll independen pada layar desktop) */
    .left-panel {
        display: flex;
        flex-direction: column;
    }
    @media (min-width: 1120px) {
        .left-panel {
            position: sticky;
            top: 64px;
            max-height: calc(100vh - 78px);
        }
        .left-panel-body {
            overflow-y: auto;
            flex: 1;
        }
        .right-panel {
            position: sticky;
            top: 64px;
        }
    }

    /* --- NAVIGASI TAB --- */
    .tab-bar {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 8px;
        padding: 0 14px;
        border-bottom: 1px solid var(--border-soft);
        background: var(--surface);
        flex-wrap: wrap;
    }
    .tab-group {
        display: flex;
        gap: 4px;
    }
    .tab-btn {
        padding: 11px 12px;
        border: none;
        border-bottom: 2.5px solid transparent;
        background: transparent;
        color: var(--text-muted);
        font-size: 13px;
        font-weight: 600;
        cursor: pointer;
        transition: color 0.15s, border-color 0.15s;
        display: inline-flex;
        align-items: center;
        gap: 6px;
    }
    .tab-btn:hover { color: var(--text); }
    .tab-btn.active {
        color: var(--primary);
        border-bottom-color: var(--primary);
    }
    .tab-badge {
        font-size: 11px;
        font-weight: 600;
        padding: 1px 6px;
        border-radius: 99px;
        background: #f1f5f9;
        border: 1px solid var(--border);
        color: #334155;
    }
    .tab-pane { display: none; padding: 12px 14px 16px; }
    .tab-pane.active { display: block; }

    /* --- TABEL INPUT BERSIH (PROFIL TOTAL & POTONGAN) --- */
    table.clean-tbl {
        width: 100%;
        border-collapse: collapse;
        font-size: 13px;
    }
    table.clean-tbl th {
        background: var(--surface-soft);
        color: #475569;
        font-size: 11.5px;
        font-weight: 600;
        padding: 7px 8px;
        border-top: 1px solid var(--border-soft);
        border-bottom: 1px solid var(--border);
        text-align: left;
    }
    table.clean-tbl td {
        padding: 5px 8px;
        border-bottom: 1px solid var(--border-soft);
        vertical-align: middle;
    }
    table.clean-tbl tbody tr:hover { background: #f8fafc; }
    .col-idx {
        width: 44px;
        font-weight: 600;
        color: var(--text-muted);
    }
    .col-cumx {
        width: 92px;
        text-align: center !important;
        font-weight: 600;
        color: #475569;
        font-variant-numeric: tabular-nums;
    }
    .col-act {
        width: 38px;
        text-align: center !important;
    }

    .section-row-head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 8px;
        margin-bottom: 10px;
        flex-wrap: wrap;
    }
    .section-title {
        font-size: 13.5px;
        font-weight: 700;
        color: var(--text);
        display: flex;
        align-items: center;
        gap: 8px;
    }
    .stat-pill {
        font-size: 11.5px;
        font-weight: 600;
        padding: 2px 8px;
        border-radius: 5px;
        background: var(--surface-soft);
        border: 1px solid var(--border);
        color: #334155;
    }

    /* --- KARTU DAFTAR COMPOUND (PADAT & TANPA SCROLL HORIZONTAL) --- */
    .comp-item {
        border: 1px solid var(--border);
        border-left: 4px solid #2563eb;
        border-radius: 8px;
        padding: 9px 10px;
        margin-bottom: 9px;
        background: #fff;
    }
    .comp-item-top {
        display: flex;
        align-items: center;
        gap: 8px;
        margin-bottom: 8px;
    }
    .comp-dot {
        width: 11px;
        height: 11px;
        border-radius: 3px;
        flex-shrink: 0;
        border: 1.5px solid #2563eb;
        background: #dbeafe;
    }
    .radio-pill {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        padding: 3px 7px;
        border-radius: 5px;
        border: 1px solid var(--border);
        background: var(--surface-soft);
        font-size: 11px;
        font-weight: 600;
        color: #334155;
        cursor: pointer;
        white-space: nowrap;
        flex-shrink: 0;
    }
    .radio-pill.is-main {
        background: #eff6ff;
        border-color: #93c5fd;
        color: #1d4ed8;
    }
    .radio-pill input { width: auto; margin: 0; cursor: pointer; }
    .comp-name-inp {
        font-weight: 700 !important;
        padding: 4px 8px !important;
    }
    .comp-fields-grid {
        display: grid;
        grid-template-columns: 1fr 1fr 0.9fr 0.55fr 0.85fr;
        gap: 6px;
    }
    .comp-fields-grid label {
        display: block;
        font-size: 10px;
        font-weight: 600;
        color: var(--text-muted);
        margin-bottom: 2px;
    }
    .comp-fields-grid input {
        padding: 4px 6px;
        font-size: 12.5px;
    }

    /* --- SUB-TAB POTONGAN COMPOUND --- */
    .sub-section {
        margin-top: 14px;
        padding-top: 12px;
        border-top: 1px solid var(--border-soft);
    }
    .sub-pill-bar {
        display: flex;
        flex-wrap: wrap;
        gap: 6px;
        margin-bottom: 10px;
    }
    .sub-pill {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 5px 10px;
        border-radius: 7px;
        border: 1px solid var(--border);
        background: var(--surface-soft);
        color: #334155;
        font-size: 12px;
        font-weight: 600;
        cursor: pointer;
        transition: all 0.15s;
    }
    .sub-pill:hover { border-color: #94a3b8; background: #fff; }
    .sub-pill.active {
        background: #fff;
        border-color: var(--primary);
        color: var(--primary);
        box-shadow: 0 0 0 1px var(--primary);
    }
    .sub-editor-box {
        border: 1px solid var(--border);
        border-left: 4px solid #2563eb;
        border-radius: 8px;
        padding: 10px;
        background: #fcfcfd;
    }
    .hint-text {
        font-size: 11.5px;
        color: var(--text-muted);
        font-weight: 500;
    }

    /* --- PANEL NON-STAINING SHEET (WHITE SIDEWALL) --- */
    .nonss-box {
        margin-top: 14px;
        border: 1px solid var(--border);
        border-left: 4px solid #1e3a8a;
        border-radius: 8px;
        padding: 10px 12px;
        background: var(--surface-soft);
    }
    .nonss-disabled { opacity: 0.48; pointer-events: none; }
    .nonss-grid {
        display: grid;
        grid-template-columns: repeat(3, 1fr);
        gap: 7px 8px;
        margin-top: 8px;
    }

    /* --- PANEL KANAN (PRATINJAU LIVE + RINGKASAN + T1-07) --- */
    .right-panel {
        display: flex;
        flex-direction: column;
        gap: 12px;
    }
    .preview-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 10px;
        padding: 10px 14px;
        border-bottom: 1px solid var(--border-soft);
        flex-wrap: wrap;
    }
    .preview-title-wrap {
        display: flex;
        align-items: center;
        gap: 8px;
        flex-wrap: wrap;
    }
    .preview-title {
        margin: 0;
        font-size: 14.5px;
        font-weight: 700;
        color: var(--text);
    }
    .live-indicator {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        font-size: 11.5px;
        font-weight: 600;
        padding: 2px 8px;
        border-radius: 99px;
        border: 1px solid #cbd5e1;
        background: #f8fafc;
        color: #334155;
    }
    .live-dot {
        width: 7px;
        height: 7px;
        border-radius: 50%;
        background: #10b981;
    }
    .live-indicator.loading .live-dot {
        background: #f59e0b;
    }
    .preview-body {
        padding: 10px 14px 12px;
        background: #fff;
    }

    .alert-err {
        background: var(--danger-soft);
        border: 1px solid #f87171;
        color: #991b1b;
        padding: 10px 14px;
        border-radius: 8px;
        font-size: 12.5px;
    }
    .alert-err ul { margin: 5px 0 0; padding-left: 18px; }

    /* Tabel Ringkasan Komponen di Panel Kanan */
    table.summary-tbl {
        width: 100%;
        border-collapse: collapse;
        font-size: 13px;
    }
    table.summary-tbl th {
        background: var(--surface-soft);
        color: #334155;
        font-size: 12px;
        font-weight: 600;
        padding: 8px 10px;
        border-bottom: 1px solid var(--border);
        text-align: right;
    }
    table.summary-tbl th:first-child { text-align: left; }
    table.summary-tbl td {
        padding: 8px 10px;
        border-bottom: 1px solid var(--border-soft);
        text-align: right;
        font-variant-numeric: tabular-nums;
    }
    table.summary-tbl td:first-child { text-align: left; font-weight: 600; }
    table.summary-tbl tbody tr:last-child td { border-bottom: none; }
    .comp-label-cell {
        display: inline-flex;
        align-items: center;
        gap: 8px;
    }
    .mini-tag {
        font-size: 10.5px;
        font-weight: 600;
        padding: 1px 6px;
        border-radius: 4px;
        border: 1px solid #cbd5e1;
        background: #f8fafc;
        color: #475569;
    }

    /* Toolbar Opsi Cetak T1-07 */
    .t107-toolbar {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        flex-wrap: wrap;
        padding: 8px 14px;
        background: var(--surface-soft);
        border-bottom: 1px solid var(--border-soft);
        font-size: 12.5px;
    }
    .chk-wrap {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        cursor: pointer;
        color: #334155;
        font-weight: 500;
        margin: 0;
    }
    .chk-wrap input { width: auto; margin: 0; cursor: pointer; }

    /* --- STYLE LEMBAR OUTPUT CETAK STANDAR FORMULIR T1-07 (DIPERTAHANKAN UTUH) --- */
    .sheet-wrapper {
        background: #fff;
        padding: 16px;
        overflow-x: auto;
    }
    .spec-sheet {
        width: 100%;
        min-width: 720px;
        border: 1.5px solid #111;
        font-family: Arial, Helvetica, sans-serif;
        color: #111;
    }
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

    /* Responsif untuk layar kecil / tablet */
    @media (max-width: 1119px) {
        .workspace { grid-template-columns: 1fr; }
    }

    /* --- PENGATURAN CETAK / SAVE AS PDF (Selalu cetak T1-07 walau tab lain aktif) --- */
    @media print {
        body { background: #fff !important; }
        .no-print { display: none !important; }
        .workspace {
            display: block !important;
            max-width: 100% !important;
            margin: 0 !important;
            padding: 0 !important;
        }
        .right-panel {
            position: static !important;
            display: block !important;
        }
        .panel-card {
            border: none !important;
            box-shadow: none !important;
            overflow: visible !important;
        }
        #rightPaneT107 {
            display: block !important;
            padding: 0 !important;
        }
        .sheet-wrapper {
            border: none !important;
            padding: 0 !important;
            overflow: visible !important;
        }
        .spec-sheet { min-width: 0 !important; }
        @page { size: A4 landscape; margin: 10mm; }
    }
</style>
</head>
<body>

<form method="POST" id="mainForm" onsubmit="return handleFormSubmit(event)">
    <input type="hidden" name="payload_json" id="payloadJson">

    <!-- ======================================================================
         STICKY TOP HEADER BAR
         ====================================================================== -->
    <header class="app-topbar no-print">
        <div class="topbar-left">
            <h1 class="app-title">Sidewall Contour Spec Generator</h1>

            <div class="doc-pill" title="Identitas Dokumen">
                <span id="topModeBadge" class="badge-mode">BSW</span>
                <span id="docSummaryText" class="doc-pill-text">Identitas Dokumen belum diisi</span>
                <button type="button" id="btnToggleMeta" class="btn btn-outline btn-sm" onclick="toggleMetaDrawer()">
                    &#9998; Edit
                </button>
            </div>
        </div>

        <div class="topbar-actions">
            <button type="button" class="btn btn-outline" onclick="exportJSON()">Simpan JSON</button>
            <label class="btn btn-outline" style="margin:0;cursor:pointer;">
                Muat JSON
                <input type="file" accept=".json" onchange="importJSON(event)" style="display:none;">
            </label>
            <button type="submit" class="btn btn-primary">Generate</button>
            <button type="button" class="btn btn-dark" onclick="printT107()">Cetak T1-07</button>
        </div>
    </header>

    <!-- ======================================================================
         COLLAPSIBLE PANEL: IDENTITAS DOKUMEN & MODE BLACK/WHITE SIDEWALL
         ====================================================================== -->
    <section id="metaDrawer" class="meta-drawer no-print">
        <div class="meta-drawer-head">
            <div class="meta-drawer-title">
                <span>Identitas Dokumen &amp; Mode Sidewall</span>
                <div class="mode-switch">
                    <button type="button" id="btnModeBlack" class="mode-btn" onclick="setSidewallType('black')">Black Sidewall</button>
                    <button type="button" id="btnModeWhite" class="mode-btn white-mode" onclick="setSidewallType('white')">White Sidewall</button>
                </div>
            </div>
            <button type="button" class="btn btn-outline btn-sm" onclick="toggleMetaDrawer(false)">Tutup &#9650;</button>
        </div>
        <div class="grid-meta">
            <div><label class="field-lbl">ASSEMBLY</label><input id="m_assembly" oninput="onMetaInput()"></div>
            <div><label class="field-lbl">DIE NO.</label><input id="m_die_no" oninput="onMetaInput()"></div>
            <div><label class="field-lbl">CODE NO. (Kontur)</label><input id="m_code_no" oninput="onMetaInput()"></div>
            <div><label class="field-lbl">KODE KIRI BAWAH</label><input id="m_gt" oninput="onMetaInput()"></div>
            <div><label class="field-lbl">DATE</label><input id="m_date" oninput="onMetaInput()"></div>
            <div><label class="field-lbl">SIZE</label><input id="m_size" oninput="onMetaInput()"></div>
            <div><label class="field-lbl">DESIGN</label><input id="m_design" oninput="onMetaInput()"></div>
            <div><label class="field-lbl">SPEC. NO.</label><input id="m_spec_no" oninput="onMetaInput()"></div>
            <div><label class="field-lbl">REV. NO.</label><input id="m_rev_no" oninput="onMetaInput()"></div>
        </div>
    </section>

    <!-- ======================================================================
         MAIN SPLIT-SCREEN WORKSPACE (KIRI: INPUT | KANAN: LIVE PREVIEW & T1-07)
         ====================================================================== -->
    <main class="workspace">

        <!-- ==================================================================
             PANEL KIRI: AREA INPUT BERBASIS TAB
             ================================================================== -->
        <aside class="panel-card left-panel no-print">
            <div class="tab-bar">
                <div class="tab-group">
                    <button type="button" class="tab-btn active" id="tabBtnOuter" onclick="switchLeftTab('outer')">
                        Profil Total (GA)
                        <span class="tab-badge" id="badgeTotalWidth">0 mm</span>
                    </button>
                    <button type="button" class="tab-btn" id="tabBtnComp" onclick="switchLeftTab('comp')">
                        Compound &amp; Potongan
                        <span class="tab-badge" id="badgeCompCount">0</span>
                    </button>
                </div>
            </div>

            <div class="left-panel-body">
                <!-- TAB 1: WIDTH TOTAL & GA TOTAL -->
                <div class="tab-pane active" id="leftPaneOuter">
                    <div class="section-row-head">
                        <div class="section-title">
                            <span>Width Total &amp; GA Total</span>
                            <span class="stat-pill">Total: <strong id="totalWidthText">0</strong> mm</span>
                        </div>
                        <button type="button" class="btn btn-success-soft btn-sm" onclick="addOuterRow()">+ Tambah Segmen</button>
                    </div>

                    <table class="clean-tbl" id="outerTable">
                        <thead>
                            <tr>
                                <th class="col-idx">#</th>
                                <th>Lebar (mm)</th>
                                <th class="col-cumx">Posisi X</th>
                                <th>GA (mm)</th>
                                <th class="col-act"></th>
                            </tr>
                        </thead>
                        <tbody></tbody>
                    </table>

                    <div style="margin-top:12px;">
                        <button type="button" class="btn btn-success-soft" onclick="addOuterRow()">+ Tambah Segmen</button>
                    </div>
                </div>

                <!-- TAB 2: DAFTAR COMPOUND, POTONGAN, & NON-STAINING SHEET -->
                <div class="tab-pane" id="leftPaneComp">
                    <div class="section-row-head">
                        <div class="section-title">Daftar Compound</div>
                        <button type="button" class="btn btn-success-soft btn-sm" onclick="addCompound()">+ Tambah Compound</button>
                    </div>

                    <div id="compListContainer"></div>

                    <!-- DETAIL POTONGAN PER COMPOUND (SUB-TAB PILLS) -->
                    <div id="subTablesSection" class="sub-section"></div>

                    <!-- PANEL NON-STAINING SHEET (KHUSUS WHITE SIDEWALL) -->
                    <div id="nonSsCard" class="nonss-box" style="display:none;">
                        <div class="section-row-head" style="margin-bottom:4px;">
                            <label class="chk-wrap" style="font-weight:700;color:#0f172a;font-size:13px;">
                                <input type="checkbox" id="ns_enabled" onchange="toggleNonSsEnabled()">
                                Non-Staining Sheet (Di Atas GA Total)
                            </label>
                            <button type="button" class="btn btn-outline btn-sm" onclick="autoCenterNonSs()">Auto-Center WSW</button>
                        </div>
                        <div id="nsRangeHint" class="hint-text"></div>

                        <div id="nonSsFieldsWrap" class="nonss-grid">
                            <div><label class="field-lbl">Nama</label><input id="ns_name" oninput="syncNonSs(true)"></div>
                            <div><label class="field-lbl">CODE NO.</label><input id="ns_code_no" oninput="syncNonSs(true)"></div>
                            <div><label class="field-lbl">COMP'D</label><input id="ns_compd" oninput="syncNonSs(true)"></div>
                            <div><label class="field-lbl">LENGTH (mm)</label><input type="number" step="any" id="ns_length" oninput="syncNonSs(true)"></div>
                            <div><label class="field-lbl">NO.</label><input type="number" id="ns_no" oninput="syncNonSs(true)"></div>
                            <div><label class="field-lbl">GRAV.</label><input type="number" step="any" id="ns_grav" oninput="syncNonSs(true)"></div>
                            <div><label class="field-lbl">Mulai X (mm)</label><input type="number" step="any" min="0" id="ns_start_x" oninput="syncNonSs(true)"></div>
                            <div><label class="field-lbl">Width (mm)</label><input type="number" step="any" min="0.1" id="ns_width" oninput="syncNonSs(true)"></div>
                            <div><label class="field-lbl">Gauge (mm)</label><input type="number" step="any" min="0.05" id="ns_gauge" oninput="syncNonSs(true)"></div>
                        </div>
                    </div>
                </div>
            </div>
        </aside>

        <!-- ==================================================================
             PANEL KANAN: PRATINJAU KONTUR LIVE + RINGKASAN + FORMULIR T1-07
             ================================================================== -->
        <section class="right-panel">

            <!-- KOTAK ERROR VALIDASI (MUNCUL OTOMATIS JIKA ADA KESALAHAN INPUT) -->
            <div id="liveErrorBox" class="alert-err no-print" style="<?= empty($result['errors']) ? 'display:none;' : '' ?>">
                <strong>Periksa kembali input Anda:</strong>
                <ul id="liveErrorList">
                    <?php foreach ($result['errors'] as $err): ?>
                        <li><?= $h($err) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>

            <!-- KARTU 1: PRATINJAU KONTUR LIVE -->
            <div class="panel-card no-print">
                <div class="preview-header">
                    <div class="preview-title-wrap">
                        <h2 class="preview-title">Pratinjau Kontur (Live)</h2>
                        <span class="stat-pill" id="liveAreaSummary">
                            Luas Badan: <?= number_format($result['total_area_cm2'], 3, '.', '') ?> cm&sup2;
                            <?php if (!empty($result['non_ss'])): ?>
                                | Non SS: <?= number_format($result['non_ss']['sec_area_cm2'], 3, '.', '') ?> cm&sup2;
                            <?php endif; ?>
                        </span>
                    </div>
                    <span id="liveIndicator" class="live-indicator">
                        <span class="live-dot"></span>
                        <span id="liveIndicatorText">Tersinkron</span>
                    </span>
                </div>
                <div class="preview-body" id="liveSvgPreview">
                    <?= $svgPreview !== '' ? $svgPreview : '<div style="padding:24px;text-align:center;color:#64748b;">Grafik pratinjau belum dapat ditampilkan. Periksa peringatan di atas.</div>' ?>
                </div>
            </div>

            <!-- KARTU 2: TAB RINGKASAN KOMPONEN & LEMBAR CETAK T1-07 -->
            <div class="panel-card">
                <div class="tab-bar no-print">
                    <div class="tab-group">
                        <button type="button" class="tab-btn active" id="rightTabBtnSummary" onclick="switchRightTab('summary')">
                            Ringkasan Komponen
                        </button>
                        <button type="button" class="tab-btn" id="rightTabBtnT107" onclick="switchRightTab('t107')">
                            Lembar Cetak T1-07
                        </button>
                    </div>
                    <div style="display:flex;align-items:center;gap:12px;padding:6px 0;flex-wrap:wrap;">
                        <label class="chk-wrap">
                            <input type="checkbox" id="chkSpliceDim" onchange="onOptionChange()">
                            Dimensi Splice T1-07
                        </label>
                        <label class="chk-wrap">
                            <input type="checkbox" id="chkColorMode" onchange="onOptionChange()">
                            Warna Komponen T1-07
                        </label>
                    </div>
                </div>

                <!-- RIGHT TAB 1: RINGKASAN KOMPONEN KOMPAK -->
                <div class="tab-pane active no-print" id="rightPaneSummary" style="padding:0;">
                    <table class="summary-tbl">
                        <thead>
                            <tr>
                                <th>Komponen</th>
                                <th>Width (mm)</th>
                                <th>Sec.Area (cm&sup2;)</th>
                                <th>Volume (cc)</th>
                                <th>Weight (kg)</th>
                            </tr>
                        </thead>
                        <tbody id="liveSummaryBody">
                            <?php foreach ($result['table_rows'] as $idx => $row):
                                $isNonSs  = !empty($row['is_non_ss']);
                                $isPocket = !empty($row['is_top_pocket']);
                                $fill = $isNonSs ? '#cbd5e1' : ($isPocket ? '#ffffff' : SidewallEngine::FILL_COLORS[$idx % count(SidewallEngine::FILL_COLORS)]);
                                $line = $isNonSs ? '#1e3a8a' : ($isPocket ? '#dc2626' : SidewallEngine::LINE_COLORS[$idx % count(SidewallEngine::LINE_COLORS)]);
                            ?>
                            <tr>
                                <td>
                                    <span class="comp-label-cell">
                                        <span class="comp-dot" style="background:<?= $h($fill) ?>;border-color:<?= $h($line) ?>;"></span>
                                        <span><?= $h($row['name']) ?></span>
                                        <?php if (!empty($row['is_main'])): ?>
                                            <span class="mini-tag">Induk</span>
                                        <?php elseif ($isNonSs): ?>
                                            <span class="mini-tag">Non SS</span>
                                        <?php endif; ?>
                                    </span>
                                </td>
                                <td><?= number_format($row['width_mm'], 1, '.', '') ?></td>
                                <td><?= number_format($row['sec_area_cm2'], 3, '.', '') ?></td>
                                <td><?= number_format($row['volume_cc'], 3, '.', '') ?></td>
                                <td><?= number_format($row['weight_kg'], 3, '.', '') ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <!-- RIGHT TAB 2: LEMBAR CETAK STANDAR FORMULIR T1-07 (SELALU TERCETAK SAAT PRINT) -->
                <div class="tab-pane" id="rightPaneT107" style="padding:0;">
                    <div class="sheet-wrapper">
                        <div class="spec-sheet">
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
                                <tbody id="t107TableBody">
                                    <?php
                                    $rows = $result['table_rows'];
                                    $minRows = max(5, count($rows));
                                    for ($r = 0; $r < $minRows; $r++):
                                        $row = $rows[$r] ?? null;
                                    ?>
                                    <tr>
                                        <?php if ($row): ?>
                                            <td class="left"><?= $h($row['name']) ?></td>
                                            <td><?= $h($row['code_no']) ?></td>
                                            <td><?= $h($row['compd']) ?></td>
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

                            <div class="contour-box">
                                <div class="contour-info">
                                    <div>ASSEMBLY</div>
                                    <div id="t107Assembly"><?= $h($data['meta']['assembly']) ?></div>
                                    <div>DIE NO. : &nbsp;&nbsp;<span id="t107DieNo"><?= $h($data['meta']['die_no']) ?></span></div>
                                    <div>CODE NO. &nbsp;<span id="t107CodeNo"><?= $h($data['meta']['code_no']) ?></span></div>
                                    <div class="ga-label">GA.</div>
                                </div>
                                <div class="contour-svg" id="t107SvgContainer"><?= $svgT107 ?></div>
                            </div>

                            <table class="footer-table">
                                <tr>
                                    <td rowspan="2" style="width:5%;" id="t107Gt"><?= $h($data['meta']['gt']) ?></td>
                                    <td style="width:15%;">DATE</td>
                                    <td style="width:40%;">SIZE</td>
                                    <td style="width:24%;">DESIGN</td>
                                    <td style="width:16%;">SPEC. NO.</td>
                                </tr>
                                <tr>
                                    <td id="t107Date"><?= $h($data['meta']['date']) ?></td>
                                    <td id="t107Size"><?= $h($data['meta']['size']) ?></td>
                                    <td id="t107Design"><?= $h($data['meta']['design']) ?></td>
                                    <td id="t107SpecNo"><?= $h($data['meta']['spec_no']) ?></td>
                                </tr>
                            </table>
                        </div>
                        <div class="rev-note" id="t107RevNo"><?= $h($data['meta']['rev_no']) ?></div>
                    </div>
                </div>
            </div>

        </section>
    </main>
</form>

<script>
/**
 * ============================================================================
 * [BAGIAN JAVASCRIPT: SPLIT-SCREEN WORKSPACE + LIVE UPDATE AJAX]
 * ============================================================================
 */
const FILL_COLORS = <?= json_encode(SidewallEngine::FILL_COLORS) ?>;
const LINE_COLORS = <?= json_encode(SidewallEngine::LINE_COLORS) ?>;

const DEFAULT_NON_SS = {
    enabled: 1, name: 'Non SS', code_no: '', compd: '',
    length: 1500, no: 2, grav: 1.100, start_x: 10, width: 30, gauge: 0.6
};

let state = <?= json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
let activeSubCompIdx = null;
let liveTimer = null;
let activeFetchCtrl = null;

function normalizeState() {
    if (state.sidewall_type !== 'white') state.sidewall_type = 'black';
    if (!state.non_ss || typeof state.non_ss !== 'object') {
        state.non_ss = { ...DEFAULT_NON_SS };
    }
}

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

function escapeHtml(str) {
    return String(str ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

function getCompColors(idx) {
    return {
        fill: FILL_COLORS[idx % FILL_COLORS.length],
        line: LINE_COLORS[idx % LINE_COLORS.length]
    };
}

/* --- NAVIGASI TAB & DRAWER --- */
function switchLeftTab(tab) {
    const isOuter = (tab === 'outer');
    document.getElementById('tabBtnOuter').classList.toggle('active', isOuter);
    document.getElementById('tabBtnComp').classList.toggle('active', !isOuter);
    document.getElementById('leftPaneOuter').classList.toggle('active', isOuter);
    document.getElementById('leftPaneComp').classList.toggle('active', !isOuter);
}

function switchRightTab(tab) {
    const isSummary = (tab === 'summary');
    document.getElementById('rightTabBtnSummary').classList.toggle('active', isSummary);
    document.getElementById('rightTabBtnT107').classList.toggle('active', !isSummary);
    document.getElementById('rightPaneSummary').classList.toggle('active', isSummary);
    document.getElementById('rightPaneT107').classList.toggle('active', !isSummary);
}

function toggleMetaDrawer(forceState = null) {
    const drawer = document.getElementById('metaDrawer');
    const willOpen = (forceState === null) ? !drawer.classList.contains('open') : Boolean(forceState);
    drawer.classList.toggle('open', willOpen);
}

function updateDocSummaryPill() {
    const m = state.meta || {};
    const parts = [m.design, m.size, m.die_no ? ('DIE ' + m.die_no) : '', m.spec_no]
        .map(s => String(s || '').trim())
        .filter(Boolean);
    document.getElementById('docSummaryText').textContent =
        parts.length ? parts.join(' • ') : 'Identitas Dokumen belum diisi';
}

function onMetaInput() {
    syncMetaToState();
    updateDocSummaryPill();
    updateT107MetaDom(state.meta);
}

function onOptionChange() {
    syncMetaToState();
    scheduleLiveUpdate(50);
}

/* --- RENDER UTAMA --- */
function renderAll() {
    normalizeState();
    ['assembly','die_no','code_no','gt','date','size','design','spec_no','rev_no'].forEach(k => {
        document.getElementById('m_' + k).value = state.meta[k] ?? '';
    });
    document.getElementById('chkSpliceDim').checked = Boolean(state.show_splice_dim);
    document.getElementById('chkColorMode').checked = Boolean(state.color_mode);

    updateDocSummaryPill();
    renderModeUI();
    renderOuterTable();
    renderCompList();
    renderSubTables();
    renderNonSsFields();
}

function setSidewallType(type) {
    state.sidewall_type = (type === 'white') ? 'white' : 'black';
    renderModeUI();
    scheduleLiveUpdate(80);
}

function renderModeUI() {
    const isWhite = (state.sidewall_type === 'white');
    document.getElementById('btnModeBlack').classList.toggle('active', !isWhite);
    document.getElementById('btnModeWhite').classList.toggle('active', isWhite);
    document.getElementById('nonSsCard').style.display = isWhite ? 'block' : 'none';

    const badge = document.getElementById('topModeBadge');
    badge.textContent = isWhite ? 'WSW' : 'BSW';
    badge.classList.toggle('white', isWhite);
}

/* --- NON-STAINING SHEET --- */
function renderNonSsFields() {
    const ns = state.non_ss;
    document.getElementById('ns_enabled').checked = Boolean(ns.enabled);
    ['name','code_no','compd','length','no','grav','start_x','width','gauge'].forEach(k => {
        document.getElementById('ns_' + k).value = ns[k] ?? '';
    });
    toggleNonSsEnabled(false);
    updateNonSsHint();
}

function toggleNonSsEnabled(triggerLive = true) {
    const enabled = document.getElementById('ns_enabled').checked;
    state.non_ss.enabled = enabled ? 1 : 0;
    document.getElementById('nonSsFieldsWrap').classList.toggle('nonss-disabled', !enabled);
    if (triggerLive) scheduleLiveUpdate(80);
}

function syncNonSs(triggerLive = false) {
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
    if (triggerLive) scheduleLiveUpdate();
}

function updateNonSsHint() {
    const sx = parseFloat(state.non_ss.start_x) || 0;
    const w  = parseFloat(state.non_ss.width) || 0;
    const ex = sx + w;
    document.getElementById('nsRangeHint').textContent =
        `Rentang X: ${Number(sx.toFixed(2))} – ${Number(ex.toFixed(2))} mm • Tebal: ${Number((parseFloat(state.non_ss.gauge) || 0).toFixed(2))} mm`;
}

function autoCenterNonSs() {
    const MARGIN = 10;
    const totalW = state.segments.reduce((acc, v) => acc + (parseFloat(v) || 0), 0);
    if (totalW <= 0) return;

    let wswSpan = null;
    let fallbackMiddle = null;

    for (const c of state.components) {
        if (c.is_main || !Array.isArray(c.widths) || c.widths.length < 2) continue;

        const xStart = parseFloat(c.widths[0]) || 0;
        let xEnd = xStart;
        for (let i = 1; i < c.widths.length; i++) {
            xEnd += (parseFloat(c.widths[i]) || 0);
        }

        if (xStart > 0.1 && xEnd < totalW - 0.1) {
            if (!fallbackMiddle) fallbackMiddle = { xStart, xEnd };

            const gas = Array.isArray(c.gauges) ? c.gauges.map(v => parseFloat(v) || 0) : [];
            if (gas.length >= 3 && gas[0] > 0.2 && gas[gas.length - 1] > 0.2) {
                const edgeMin = Math.min(gas[0], gas[gas.length - 1]);
                const hasDip = gas.slice(1, -1).some(g => g < edgeMin - 0.1);
                if (hasDip) {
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
    const newWidth = Math.max(0, newEnd - newStart);

    state.non_ss.start_x = Number(newStart.toFixed(2));
    state.non_ss.width   = Number(newWidth.toFixed(2));

    document.getElementById('ns_start_x').value = state.non_ss.start_x;
    document.getElementById('ns_width').value   = state.non_ss.width;
    updateNonSsHint();
    scheduleLiveUpdate(80);
}

/* --- TABEL PROFIL TOTAL (GA) --- */
function renderOuterTable() {
    const tbody = document.querySelector('#outerTable tbody');
    tbody.innerHTML = '';
    let cumX = 0;

    state.gauges.forEach((ga, i) => {
        const seg = (i === 0) ? 0 : (parseFloat(state.segments[i - 1]) || 0);
        cumX += seg;

        const tr = el('tr');
        tr.appendChild(el('td', { class: 'col-idx' }, '#' + i));

        const tdSeg = el('td');
        const inpSeg = el('input', { type: 'number', step: 'any', min: i === 0 ? '0' : '0.1', readonly: i === 0 });
        inpSeg.value = seg;
        if (i > 0) {
            inpSeg.addEventListener('input', () => {
                state.segments[i - 1] = parseFloat(inpSeg.value) || 0;
                updateOuterCumX();
                scheduleLiveUpdate();
            });
        }
        tdSeg.appendChild(inpSeg);
        tr.appendChild(tdSeg);

        tr.appendChild(el('td', { class: 'col-cumx cum-x' }, String(Number(cumX.toFixed(2)))));

        const tdGa = el('td');
        const inpGa = el('input', { type: 'number', step: 'any', min: '0' });
        inpGa.value = ga;
        inpGa.addEventListener('input', () => {
            state.gauges[i] = parseFloat(inpGa.value) || 0;
            scheduleLiveUpdate();
        });
        tdGa.appendChild(inpGa);
        tr.appendChild(tdGa);

        const tdAct = el('td', { class: 'col-act' });
        if (i > 0) {
            tdAct.appendChild(el('button', {
                type: 'button',
                class: 'btn-icon-del',
                title: 'Hapus segmen #' + i,
                onclick: () => {
                    if (state.gauges.length <= 2) return alert('Minimal 1 segmen (2 titik).');
                    state.gauges.splice(i, 1);
                    state.segments.splice(i - 1, 1);
                    renderOuterTable();
                    scheduleLiveUpdate(80);
                }
            }, '×'));
        }
        tr.appendChild(tdAct);
        tbody.appendChild(tr);
    });

    const totalText = Number(cumX.toFixed(2));
    document.getElementById('totalWidthText').textContent = totalText;
    document.getElementById('badgeTotalWidth').textContent = totalText + ' mm';
}

function updateOuterCumX() {
    let cumX = 0;
    document.querySelectorAll('#outerTable tbody tr').forEach((tr, i) => {
        if (i > 0) cumX += (parseFloat(state.segments[i - 1]) || 0);
        tr.querySelector('.cum-x').textContent = Number(cumX.toFixed(2));
    });
    const totalText = Number(cumX.toFixed(2));
    document.getElementById('totalWidthText').textContent = totalText;
    document.getElementById('badgeTotalWidth').textContent = totalText + ' mm';
}

function addOuterRow() {
    state.segments.push(10);
    state.gauges.push(1.0);
    renderOuterTable();
    scheduleLiveUpdate(80);
}

/* --- DAFTAR COMPOUND (KARTU PADAT BERSINKRON WARNA) --- */
function renderCompList() {
    const wrap = document.getElementById('compListContainer');
    wrap.innerHTML = '';
    document.getElementById('badgeCompCount').textContent = String(state.components.length);

    state.components.forEach((c, idx) => {
        const col = getCompColors(idx);
        const card = el('div', { class: 'comp-item', style: `border-left-color:${col.line};` });

        // Baris atas kartu: titik warna, radio Induk, input Nama, tombol hapus ×
        const top = el('div', { class: 'comp-item-top' });
        top.appendChild(el('span', {
            class: 'comp-dot',
            style: `background:${col.fill};border-color:${col.line};`
        }));

        const radWrap = el('label', { class: 'radio-pill' + (c.is_main ? ' is-main' : ''), title: 'Jadikan Compound Induk / Sisa' });
        const rad = el('input', { type: 'radio', name: 'main_comp_radio' });
        rad.checked = Boolean(c.is_main);
        rad.addEventListener('change', () => {
            state.components.forEach((item, j) => { item.is_main = (j === idx) ? 1 : 0; });
            renderCompList();
            renderSubTables();
            scheduleLiveUpdate(80);
        });
        radWrap.appendChild(rad);
        radWrap.appendChild(document.createTextNode('Induk'));
        top.appendChild(radWrap);

        const inpName = el('input', {
            type: 'text',
            class: 'comp-name-inp',
            placeholder: 'Nama Compound'
        });
        inpName.value = c.name ?? '';
        inpName.addEventListener('input', () => {
            c.name = inpName.value;
            renderSubTables();
            scheduleLiveUpdate();
        });
        top.appendChild(inpName);

        top.appendChild(el('button', {
            type: 'button',
            class: 'btn-icon-del',
            title: 'Hapus compound',
            onclick: () => {
                if (state.components.length <= 1) return alert('Minimal harus ada 1 compound.');
                state.components.splice(idx, 1);
                if (activeSubCompIdx === idx) activeSubCompIdx = null;
                renderCompList();
                renderSubTables();
                scheduleLiveUpdate(80);
            }
        }, '×'));
        card.appendChild(top);

        // Baris bawah kartu: 5 kolom ringkas (CODE NO, COMP'D, LENGTH, NO, GRAV)
        const grid = el('div', { class: 'comp-fields-grid' });
        [
            ['code_no', 'CODE NO.', 'text'],
            ['compd', "COMP'D", 'text'],
            ['length', 'LENGTH', 'number'],
            ['no', 'NO.', 'number'],
            ['grav', 'GRAV.', 'number']
        ].forEach(([key, lbl, type]) => {
            const box = el('div');
            box.appendChild(el('label', {}, lbl));
            const inp = el('input', { type, step: type === 'number' ? 'any' : null });
            inp.value = c[key] ?? '';
            inp.addEventListener('input', () => {
                c[key] = (type === 'number') ? (parseFloat(inp.value) || 0) : inp.value;
                scheduleLiveUpdate();
            });
            box.appendChild(inp);
            grid.appendChild(box);
        });
        card.appendChild(grid);

        wrap.appendChild(card);
    });
}

function addCompound() {
    const ref = state.components[0] || { code_no: '', length: 1500 };
    const newIdx = state.components.length;
    state.components.push({
        name: 'Comp ' + (newIdx + 1),
        code_no: ref.code_no || '',
        compd: '',
        length: ref.length || 1500,
        no: 2,
        grav: 1.100,
        is_main: 0,
        widths: [0, 15],
        gauges: [0.5, 2.5]
    });
    activeSubCompIdx = newIdx;
    renderCompList();
    renderSubTables();
    scheduleLiveUpdate(80);
}

/* --- DETAIL POTONGAN PER COMPOUND (SUB-TAB RINGKAS) --- */
function renderSubTables() {
    const container = document.getElementById('subTablesSection');
    container.innerHTML = '';

    const nonMainEntries = state.components
        .map((c, idx) => ({ c, idx }))
        .filter(item => !item.c.is_main);

    if (nonMainEntries.length === 0) return;

    // Pastikan tab compound yang aktif valid
    if (!nonMainEntries.some(item => item.idx === activeSubCompIdx)) {
        activeSubCompIdx = nonMainEntries[0].idx;
    }

    const headRow = el('div', { class: 'section-row-head', style: 'margin-bottom:8px;' });
    headRow.appendChild(el('div', { class: 'section-title' }, 'Detail Potongan Compound'));
    container.appendChild(headRow);

    // Baris tombol pill pemilih compound
    const pillBar = el('div', { class: 'sub-pill-bar' });
    nonMainEntries.forEach(({ c, idx }) => {
        const col = getCompColors(idx);
        const pill = el('button', {
            type: 'button',
            class: 'sub-pill' + (idx === activeSubCompIdx ? ' active' : ''),
            onclick: () => {
                activeSubCompIdx = idx;
                renderSubTables();
            }
        });
        pill.appendChild(el('span', {
            class: 'comp-dot',
            style: `background:${col.fill};border-color:${col.line};width:9px;height:9px;`
        }));
        pill.appendChild(document.createTextNode(c.name || '(Tanpa Nama)'));
        pillBar.appendChild(pill);
    });
    container.appendChild(pillBar);

    // Render hanya editor potongan untuk compound yang sedang dipilih
    const activeEntry = nonMainEntries.find(item => item.idx === activeSubCompIdx) || nonMainEntries[0];
    const c = activeEntry.c;
    const col = getCompColors(activeEntry.idx);

    if (!Array.isArray(c.gauges) || c.gauges.length < 2) {
        c.widths = [0, 15];
        c.gauges = [0.5, 2.5];
    }
    while ((c.widths || []).length < c.gauges.length) {
        if (!c.widths) c.widths = [];
        c.widths.push(10);
    }

    const box = el('div', { class: 'sub-editor-box', style: `border-left-color:${col.line};` });

    const subHead = el('div', { class: 'section-row-head', style: 'margin-bottom:8px;' });
    const titleWrap = el('div');
    titleWrap.appendChild(el('div', { style: 'font-weight:700;font-size:13px;color:#0f172a;' }, 'Potongan: ' + (c.name || '(Tanpa Nama)')));
    const spanInfo = el('div', { class: 'hint-text' });
    titleWrap.appendChild(spanInfo);
    subHead.appendChild(titleWrap);

    subHead.appendChild(el('button', {
        type: 'button',
        class: 'btn btn-success-soft btn-sm',
        onclick: () => {
            c.widths.push(10);
            c.gauges.push(1.0);
            renderSubTables();
            scheduleLiveUpdate(80);
        }
    }, '+ Titik'));
    box.appendChild(subHead);

    const tbl = el('table', { class: 'clean-tbl' });
    const thead = el('thead');
    const htr = el('tr');
    htr.appendChild(el('th', { class: 'col-idx' }, '#'));
    htr.appendChild(el('th', {}, 'Mulai X (#0) / Lebar'));
    htr.appendChild(el('th', { class: 'col-cumx' }, 'Posisi X'));
    htr.appendChild(el('th', {}, 'GA (mm)'));
    htr.appendChild(el('th', { class: 'col-act' }, ''));
    thead.appendChild(htr);
    tbl.appendChild(thead);

    const tbody = el('tbody');
    let cumX = 0;

    c.gauges.forEach((ga, i) => {
        const w = parseFloat(c.widths[i]) || 0;
        cumX = (i === 0) ? w : (cumX + w);

        const tr = el('tr');
        tr.appendChild(el('td', { class: 'col-idx' }, i === 0 ? '#0' : ('#' + i)));

        const tdW = el('td');
        const inpW = el('input', {
            type: 'number',
            step: 'any',
            min: i === 0 ? '0' : '0.1',
            placeholder: i === 0 ? 'Start X (0 = kiri)' : 'Lebar segmen'
        });
        inpW.value = w;
        inpW.addEventListener('input', () => {
            c.widths[i] = parseFloat(inpW.value) || 0;
            updateSubCumX(tbl, c, spanInfo);
            scheduleLiveUpdate();
        });
        tdW.appendChild(inpW);
        tr.appendChild(tdW);

        tr.appendChild(el('td', { class: 'col-cumx cum-x' }, String(Number(cumX.toFixed(2)))));

        const tdGa = el('td');
        const inpGa = el('input', { type: 'number', step: 'any', min: '0' });
        inpGa.value = ga;
        inpGa.addEventListener('input', () => {
            c.gauges[i] = parseFloat(inpGa.value) || 0;
            scheduleLiveUpdate();
        });
        tdGa.appendChild(inpGa);
        tr.appendChild(tdGa);

        const tdAct = el('td', { class: 'col-act' });
        if (i > 0) {
            tdAct.appendChild(el('button', {
                type: 'button',
                class: 'btn-icon-del',
                title: 'Hapus titik #' + i,
                onclick: () => {
                    if (c.gauges.length <= 2) return alert('Minimal 1 segmen (2 titik).');
                    c.gauges.splice(i, 1);
                    c.widths.splice(i, 1);
                    renderSubTables();
                    scheduleLiveUpdate(80);
                }
            }, '×'));
        }
        tr.appendChild(tdAct);
        tbody.appendChild(tr);
    });

    tbl.appendChild(tbody);
    box.appendChild(tbl);
    container.appendChild(box);
    updateSubCumX(tbl, c, spanInfo);
}

function updateSubCumX(tbl, c, spanInfo) {
    let cumX = 0;
    const startX = parseFloat(c.widths[0]) || 0;
    tbl.querySelectorAll('tbody tr').forEach((tr, i) => {
        const w = parseFloat(c.widths[i]) || 0;
        cumX = (i === 0) ? w : (cumX + w);
        tr.querySelector('.cum-x').textContent = Number(cumX.toFixed(2));
    });
    spanInfo.textContent = `Rentang X: ${Number(startX.toFixed(2))} – ${Number(cumX.toFixed(2))} mm • Lebar: ${Number((cumX - startX).toFixed(2))} mm`;
}

/* --- SINKRONISASI STATE & LIVE UPDATE (AJAX KE PHP ENGINE) --- */
function syncMetaToState() {
    ['assembly','die_no','code_no','gt','date','size','design','spec_no','rev_no'].forEach(k => {
        state.meta[k] = document.getElementById('m_' + k).value;
    });
    state.show_splice_dim = document.getElementById('chkSpliceDim').checked ? 1 : 0;
    state.color_mode      = document.getElementById('chkColorMode').checked ? 1 : 0;
    syncNonSs(false);
}

function packPayload() {
    syncMetaToState();
    document.getElementById('payloadJson').value = JSON.stringify(state);
    return true;
}

function setLiveStatus(isLoading, label) {
    const ind = document.getElementById('liveIndicator');
    ind.classList.toggle('loading', isLoading);
    document.getElementById('liveIndicatorText').textContent = label;
}

function scheduleLiveUpdate(delayMs = 240) {
    clearTimeout(liveTimer);
    setLiveStatus(true, 'Menghitung...');
    liveTimer = setTimeout(runLiveUpdate, delayMs);
}

async function runLiveUpdate() {
    syncMetaToState();
    if (activeFetchCtrl) activeFetchCtrl.abort();
    activeFetchCtrl = new AbortController();

    setLiveStatus(true, 'Menghitung...');
    try {
        const fd = new FormData();
        fd.append('ajax', '1');
        fd.append('payload_json', JSON.stringify(state));

        const res = await fetch(window.location.href, {
            method: 'POST',
            body: fd,
            signal: activeFetchCtrl.signal
        });
        if (!res.ok) throw new Error('HTTP ' + res.status);
        const data = await res.json();
        applyLiveResult(data);
        setLiveStatus(false, 'Tersinkron');
    } catch (err) {
        if (err.name === 'AbortError') return;
        setLiveStatus(true, 'Gagal sync — klik Generate');
    }
}

function applyLiveResult(res) {
    // 1. Peringatan error
    const errBox = document.getElementById('liveErrorBox');
    const errList = document.getElementById('liveErrorList');
    if (Array.isArray(res.errors) && res.errors.length > 0) {
        errList.innerHTML = res.errors.map(e => `<li>${escapeHtml(e)}</li>`).join('');
        errBox.style.display = 'block';
    } else {
        errBox.style.display = 'none';
        errList.innerHTML = '';
    }

    // 2. Info luas total
    let areaText = `Luas Badan: ${Number(res.total_area_cm2 || 0).toFixed(3)} cm²`;
    if (res.non_ss_area_cm2 !== null && res.non_ss_area_cm2 !== undefined) {
        areaText += ` | Non SS: ${Number(res.non_ss_area_cm2).toFixed(3)} cm²`;
    }
    document.getElementById('liveAreaSummary').textContent = areaText;

    // 3. SVG Pratinjau & SVG T1-07
    document.getElementById('liveSvgPreview').innerHTML =
        res.svg_preview || '<div style="padding:24px;text-align:center;color:#64748b;">Grafik pratinjau belum dapat ditampilkan. Periksa peringatan di atas.</div>';
    document.getElementById('t107SvgContainer').innerHTML = res.svg_t107 || '';

    // 4. Tabel Ringkasan Komponen (Panel Kanan)
    const rows = Array.isArray(res.table_rows) ? res.table_rows : [];
    document.getElementById('liveSummaryBody').innerHTML = rows.map(r => {
        const tag = r.is_main ? '<span class="mini-tag">Induk</span>'
            : (r.is_non_ss ? '<span class="mini-tag">Non SS</span>' : '');
        return `<tr>
            <td>
                <span class="comp-label-cell">
                    <span class="comp-dot" style="background:${escapeHtml(r.fill_color)};border-color:${escapeHtml(r.line_color)};"></span>
                    <span>${escapeHtml(r.name)}</span>${tag}
                </span>
            </td>
            <td>${Number(r.width_mm).toFixed(1)}</td>
            <td>${Number(r.sec_area_cm2).toFixed(3)}</td>
            <td>${Number(r.volume_cc).toFixed(3)}</td>
            <td>${Number(r.weight_kg).toFixed(3)}</td>
        </tr>`;
    }).join('');

    // 5. Tabel Spesifikasi T1-07 (minimal 5 baris)
    const minRows = Math.max(5, rows.length);
    let t107Html = '';
    for (let i = 0; i < minRows; i++) {
        const r = rows[i];
        if (r) {
            t107Html += `<tr>
                <td class="left">${escapeHtml(r.name)}</td>
                <td>${escapeHtml(r.code_no)}</td>
                <td>${escapeHtml(r.compd)}</td>
                <td>${Number(r.width_mm).toFixed(1)}</td>
                <td>${Number(r.length).toFixed(0)}</td>
                <td>${Number(r.sec_area_cm2).toFixed(3)}</td>
                <td>${Number(r.volume_cc).toFixed(3)}</td>
                <td>${Number(r.weight_kg).toFixed(3)}</td>
                <td>${parseInt(r.no, 10) || 0}</td>
                <td>${Number(r.grav).toFixed(3)}</td>
            </tr>`;
        } else {
            t107Html += '<tr><td>&nbsp;</td><td></td><td></td><td></td><td></td><td></td><td></td><td></td><td></td><td></td></tr>';
        }
    }
    document.getElementById('t107TableBody').innerHTML = t107Html;

    // 6. Meta teks pada formulir T1-07
    if (res.meta) updateT107MetaDom(res.meta);
}

function updateT107MetaDom(m) {
    document.getElementById('t107Assembly').textContent = m.assembly ?? '';
    document.getElementById('t107DieNo').textContent    = m.die_no ?? '';
    document.getElementById('t107CodeNo').textContent   = m.code_no ?? '';
    document.getElementById('t107Gt').textContent       = m.gt ?? '';
    document.getElementById('t107Date').textContent     = m.date ?? '';
    document.getElementById('t107Size').textContent     = m.size ?? '';
    document.getElementById('t107Design').textContent   = m.design ?? '';
    document.getElementById('t107SpecNo').textContent   = m.spec_no ?? '';
    document.getElementById('t107RevNo').textContent    = m.rev_no ?? '';
}

function handleFormSubmit(e) {
    e.preventDefault();
    packPayload();
    runLiveUpdate();
    return false;
}

async function printT107() {
    clearTimeout(liveTimer);
    await runLiveUpdate();
    window.print();
}

/* --- SIMPAN & MUAT JSON (100% KOMPATIBEL DENGAN FILE JSON LAMA) --- */
function exportJSON() {
    syncMetaToState();
    const blob = new Blob([JSON.stringify(state, null, 2)], { type: 'application/json' });
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = (state.meta.spec_no || 'sidewall-spec') + '.json';
    a.click();
}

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
            activeSubCompIdx = null;
            normalizeState();
            renderAll();
            runLiveUpdate();
        } catch (err) {
            alert('File JSON tidak valid.');
        } finally {
            e.target.value = '';
        }
    };
    reader.readAsText(file);
}

// Render awal saat halaman selesai dimuat
renderAll();
</script>
</body>
</html>