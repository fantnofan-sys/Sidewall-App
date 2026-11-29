<?php
declare(strict_types=1);
require_once __DIR__ . '/engine.php';

// State awal bersih (siap langsung ditambah menjadi 2, 3, 4, 5+ compound)
$data = [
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
    'show_splice_dim' => 1,
    'color_mode'      => 0,
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['payload_json'])) {
    $decoded = json_decode((string)$_POST['payload_json'], true);
    if (is_array($decoded)) {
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
    }
}

$result     = SidewallEngine::calculate($data);
$svgT107    = SidewallSvgRenderer::renderT107($result, (bool)$data['color_mode']);
$svgPreview = SidewallSvgRenderer::renderPreviewChart($result);
$h          = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Sidewall Contour Spec Generator</title>
<style>
    * { box-sizing: border-box; }
    body { margin: 0; font-family: 'Segoe UI', Arial, sans-serif; background: #f1f5f9; color: #0f172a; font-size: 13px; }
    .container { max-width: 1260px; margin: 18px auto; padding: 0 16px 40px; }

    .card { background: #fff; border: 1px solid #cbd5e1; border-radius: 8px; padding: 16px; margin-bottom: 18px; box-shadow: 0 1px 3px rgba(0,0,0,.05); }
    .card-header { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px; border-bottom: 1px solid #e2e8f0; padding-bottom: 10px; margin-bottom: 12px; }
    .card-header h2 { margin: 0; font-size: 15px; color: #0f172a; }
    .grid-meta { display: grid; grid-template-columns: repeat(auto-fill, minmax(185px, 1fr)); gap: 10px; }
    label { display: block; font-size: 11.5px; font-weight: 600; color: #475569; margin-bottom: 3px; }
    input { width: 100%; padding: 6px 8px; border: 1px solid #cbd5e1; border-radius: 4px; font-size: 13px; }
    input[readonly] { background: #f1f5f9; color: #475569; }

    table.form-tbl { width: 100%; border-collapse: collapse; font-size: 13px; }
    table.form-tbl th, table.form-tbl td { border: 1px solid #e2e8f0; padding: 5px 6px; text-align: left; }
    table.form-tbl th { background: #f8fafc; font-size: 12px; color: #334155; }
    .cum-x { font-weight: 700; text-align: center !important; background: #f8fafc; width: 150px; }
    .center { text-align: center !important; }

    .btn { padding: 6px 12px; border: none; border-radius: 5px; font-size: 12.5px; font-weight: 600; cursor: pointer; text-decoration: none; display: inline-block; }
    .btn-primary { background: #2563eb; color: #fff; }
    .btn-success { background: #059669; color: #fff; }
    .btn-dark    { background: #334155; color: #fff; }
    .btn-danger  { background: #dc2626; color: #fff; padding: 4px 9px; font-size: 12px; }
    .btn-outline { background: #fff; border: 1px solid #94a3b8; color: #1e293b; }

    .comp-subcard { border: 1px solid #cbd5e1; border-left: 4px solid #2563eb; border-radius: 6px; padding: 12px; margin-top: 12px; background: #fcfcfd; }
    .comp-subcard-head { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; margin-bottom: 10px; }
    .comp-subcard-title { font-weight: 700; font-size: 14px; color: #1e293b; }
    .hint { font-size: 11.5px; color: #64748b; font-weight: normal; margin-left: 8px; }
    .toolbar { display: flex; flex-wrap: wrap; gap: 12px; align-items: center; margin-top: 16px; }
    .alert-err { background: #fef2f2; border: 1px solid #ef4444; color: #991b1b; padding: 12px; border-radius: 6px; margin-bottom: 16px; }
    .badge-info { display: inline-block; background: #f1f5f9; border: 1px solid #cbd5e1; border-radius: 4px; padding: 2px 8px; font-size: 11.5px; color: #334155; }

    /* Lembar Output Cetak Standar T1-07 */
    .sheet-wrapper { background: #fff; padding: 22px; border: 1px solid #94a3b8; }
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

    @media print {
        body { background: #fff; }
        .no-print { display: none !important; }
        .container { max-width: 100%; margin: 0; padding: 0; }
        .sheet-wrapper { border: none; padding: 0; }
        @page { size: A4 landscape; margin: 10mm; }
    }
</style>
</head>
<body>
<div class="container">

    <form method="POST" id="mainForm" class="no-print" onsubmit="return packPayload()">
        <input type="hidden" name="payload_json" id="payloadJson">

        <!-- BAGIAN 1: IDENTITAS DOKUMEN -->
        <div class="card">
            <div class="card-header">
                <h2>1. Identitas Dokumen</h2>
                <div style="display:flex;gap:6px;flex-wrap:wrap;">
                    <button type="button" class="btn btn-outline" onclick="exportJSON()">Simpan JSON</button>
                    <label class="btn btn-outline" style="margin:0;cursor:pointer;">
                        Muat JSON <input type="file" accept=".json" onchange="importJSON(event)" style="display:none;">
                    </label>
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

        <!-- BAGIAN 2: KONTUR LUAR -->
        <div class="card">
            <div class="card-header">
                <h2>2. Width Total &amp; Ga Total — Total: <span id="totalWidthText">0</span> mm</h2>
                <button type="button" class="btn btn-success" onclick="addOuterRow()">+ Tambah Segmen</button>
            </div>
            <table class="form-tbl" id="outerTable">
                <thead>
                    <tr>
                        <th style="width:65px;">Titik</th>
                        <th>Lebar Segmen (mm)</th>
                        <th class="center" style="width:160px;">Posisi X Kumulatif (mm)</th>
                        <th>Ketebalan GA. Total (mm)</th>
                        <th style="width:80px;">Aksi</th>
                    </tr>
                </thead>
                <tbody></tbody>
            </table>
        </div>

        <!-- BAGIAN 3: DAFTAR COMPOUND & SUB-TABEL POTONGAN -->
        <div class="card">
            <div class="card-header">
                <h2>3. Daftar Compound</h2>
                <button type="button" class="btn btn-success" onclick="addCompound()">+ Tambah Compound</button>
            </div>
            <table class="form-tbl" id="compListTable">
                <thead>
                    <tr>
                        <th class="center" style="width:90px;">Induk / Sisa</th>
                        <th>Nama Compound</th>
                        <th style="width:105px;">CODE NO.</th>
                        <th style="width:115px;">COMP'D</th>
                        <th style="width:105px;">LENGTH (mm)</th>
                        <th style="width:65px;">NO.</th>
                        <th style="width:95px;">GRAV.</th>
                        <th style="width:75px;">Aksi</th>
                    </tr>
                </thead>
                <tbody></tbody>
            </table>

            <div id="subTablesContainer" style="margin-top:16px;"></div>

            <div class="toolbar">
                <button type="submit" class="btn btn-primary">Generate Tabel &amp; Kontur</button>
                <button type="button" class="btn btn-dark" onclick="window.print()">Cetak Formulir T1-07 / PDF</button>
                <label style="display:flex;align-items:center;gap:6px;margin:0;cursor:pointer;">
                    <input type="checkbox" id="chkSpliceDim" style="width:auto;">
                    Tampilkan Dimensi Splice di T1-07
                </label>
                <label style="display:flex;align-items:center;gap:6px;margin:0;cursor:pointer;">
                    <input type="checkbox" id="chkColorMode" style="width:auto;">
                    Warna Komponen di T1-07
                </label>
            </div>
        </div>
    </form>

    <?php if (!empty($result['errors'])): ?>
        <div class="alert-err no-print">
            <strong>Periksa kembali input Anda:</strong>
            <ul style="margin:6px 0 0;padding-left:18px;">
                <?php foreach ($result['errors'] as $err): ?>
                    <li><?= $h($err) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <?php if ($svgPreview !== ''): ?>
        <div class="card no-print">
            <div class="card-header">
                <h2>Pratinjau Potongan per Compound — Total Luas: <?= number_format($result['total_area_cm2'], 3, '.', '') ?> cm&sup2;</h2>
                
            </div>
            <?= $svgPreview ?>
        </div>
    <?php endif; ?>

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
                <tbody>
                    <?php
                    $rows = $result['components'];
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
                    <div><?= $h($data['meta']['assembly']) ?></div>
                    <div>DIE NO. : &nbsp;&nbsp;<?= $h($data['meta']['die_no']) ?></div>
                    <div>CODE NO. &nbsp;<?= $h($data['meta']['code_no']) ?></div>
                    <div class="ga-label">GA.</div>
                </div>
                <div class="contour-svg"><?= $svgT107 ?></div>
            </div>

            <table class="footer-table">
                <tr>
                    <td rowspan="2" style="width:5%;"><?= $h($data['meta']['gt']) ?></td>
                    <td style="width:15%;">DATE</td>
                    <td style="width:40%;">SIZE</td>
                    <td style="width:24%;">DESIGN</td>
                    <td style="width:16%;">SPEC. NO.</td>
                </tr>
                <tr>
                    <td><?= $h($data['meta']['date']) ?></td>
                    <td><?= $h($data['meta']['size']) ?></td>
                    <td><?= $h($data['meta']['design']) ?></td>
                    <td><?= $h($data['meta']['spec_no']) ?></td>
                </tr>
            </table>
        </div>
        <div class="rev-note"><?= $h($data['meta']['rev_no']) ?></div>
    </div>
</div>

<script>
let state = <?= json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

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

function renderAll() {
    ['assembly','die_no','code_no','gt','date','size','design','spec_no','rev_no'].forEach(k => {
        document.getElementById('m_' + k).value = state.meta[k] ?? '';
    });
    document.getElementById('chkSpliceDim').checked = Boolean(state.show_splice_dim);
    document.getElementById('chkColorMode').checked = Boolean(state.color_mode);
    renderOuterTable();
    renderCompListTable();
    renderSubTables();
}

function renderOuterTable() {
    const tbody = document.querySelector('#outerTable tbody');
    tbody.innerHTML = '';
    let cumX = 0;

    state.gauges.forEach((ga, i) => {
        const seg = (i === 0) ? 0 : (parseFloat(state.segments[i - 1]) || 0);
        cumX += seg;

        const tr = el('tr');
        tr.appendChild(el('td', {}, '#' + i));

        const tdSeg = el('td');
        const inpSeg = el('input', { type: 'number', step: 'any', min: i === 0 ? '0' : '0.1', readonly: i === 0 });
        inpSeg.value = seg;
        if (i > 0) {
            inpSeg.addEventListener('input', () => {
                state.segments[i - 1] = parseFloat(inpSeg.value) || 0;
                updateOuterCumX();
            });
        }
        tdSeg.appendChild(inpSeg);
        tr.appendChild(tdSeg);

        tr.appendChild(el('td', { class: 'cum-x' }, String(Number(cumX.toFixed(2)))));

        const tdGa = el('td');
        const inpGa = el('input', { type: 'number', step: 'any', min: '0' });
        inpGa.value = ga;
        inpGa.addEventListener('input', () => { state.gauges[i] = parseFloat(inpGa.value) || 0; });
        tdGa.appendChild(inpGa);
        tr.appendChild(tdGa);

        const tdAct = el('td');
        if (i > 0) {
            tdAct.appendChild(el('button', {
                type: 'button', class: 'btn btn-danger',
                onclick: () => {
                    if (state.gauges.length <= 2) return alert('Minimal 1 segmen (2 titik).');
                    state.gauges.splice(i, 1);
                    state.segments.splice(i - 1, 1);
                    renderOuterTable();
                }
            }, 'Hapus'));
        }
        tr.appendChild(tdAct);
        tbody.appendChild(tr);
    });
    document.getElementById('totalWidthText').textContent = Number(cumX.toFixed(2));
}

function updateOuterCumX() {
    let cumX = 0;
    document.querySelectorAll('#outerTable tbody tr').forEach((tr, i) => {
        if (i > 0) cumX += (parseFloat(state.segments[i - 1]) || 0);
        tr.querySelector('.cum-x').textContent = Number(cumX.toFixed(2));
    });
    document.getElementById('totalWidthText').textContent = Number(cumX.toFixed(2));
}

function addOuterRow() {
    state.segments.push(10);
    state.gauges.push(1.0);
    renderOuterTable();
}

function renderCompListTable() {
    const tbody = document.querySelector('#compListTable tbody');
    tbody.innerHTML = '';

    state.components.forEach((c, idx) => {
        const tr = el('tr');

        const tdMain = el('td', { class: 'center' });
        const rad = el('input', { type: 'radio', name: 'main_comp_radio', style: 'width:auto;' });
        rad.checked = Boolean(c.is_main);
        rad.addEventListener('change', () => {
            state.components.forEach((item, j) => { item.is_main = (j === idx) ? 1 : 0; });
            renderSubTables();
        });
        tdMain.appendChild(rad);
        tr.appendChild(tdMain);

        [
            ['name', 'text'], ['code_no', 'text'], ['compd', 'text'],
            ['length', 'number'], ['no', 'number'], ['grav', 'number']
        ].forEach(([key, type]) => {
            const td = el('td');
            const inp = el('input', { type, step: type === 'number' ? 'any' : null });
            inp.value = c[key] ?? '';
            inp.addEventListener('input', () => {
                c[key] = (type === 'number') ? (parseFloat(inp.value) || 0) : inp.value;
                if (key === 'name') renderSubTables();
            });
            td.appendChild(inp);
            tr.appendChild(td);
        });

        const tdAct = el('td');
        tdAct.appendChild(el('button', {
            type: 'button', class: 'btn btn-danger',
            onclick: () => {
                if (state.components.length <= 1) return alert('Minimal harus ada 1 compound.');
                state.components.splice(idx, 1);
                renderCompListTable();
                renderSubTables();
            }
        }, 'Hapus'));
        tr.appendChild(tdAct);
        tbody.appendChild(tr);
    });
}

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
}

function renderSubTables() {
    const container = document.getElementById('subTablesContainer');
    container.innerHTML = '';

    const nonMain = state.components.filter(c => !c.is_main);
    if (nonMain.length === 0) return;

    container.appendChild(el('h3', { style: 'margin:0 0 6px;font-size:14px;color:#334155;' },
        'Detail Potongan per Compound (Baris #0 = jarak mulai dari kiri, lalu lebar tiap segmen)'));

    nonMain.forEach((c) => {
        if (!Array.isArray(c.gauges) || c.gauges.length < 2) {
            c.widths = [0, 15];
            c.gauges = [0.5, 2.5];
        }
        while ((c.widths || []).length < c.gauges.length) {
            if (!c.widths) c.widths = [];
            c.widths.push(10);
        }

        const box = el('div', { class: 'comp-subcard' });

        const head = el('div', { class: 'comp-subcard-head' });
        const titleWrap = el('div', { class: 'comp-subcard-title' }, 'Potongan: ' + (c.name || '(Tanpa Nama)'));
        const spanInfo = el('span', { class: 'hint' });
        titleWrap.appendChild(spanInfo);
        head.appendChild(titleWrap);

        head.appendChild(el('button', {
            type: 'button', class: 'btn btn-success',
            onclick: () => {
                c.widths.push(10);
                c.gauges.push(1.0);
                renderSubTables();
            }
        }, '+ Tambah Segmen ' + (c.name || '')));
        box.appendChild(head);

        const tbl = el('table', { class: 'form-tbl' });
        const thead = el('thead');
        const htr = el('tr');
        htr.appendChild(el('th', { style: 'width:65px;' }, 'Titik'));
        htr.appendChild(el('th', {}, 'Mulai X (#0) / Lebar Segmen (mm)'));
        htr.appendChild(el('th', { class: 'center', style: 'width:150px;' }, 'Posisi X (mm)'));
        htr.appendChild(el('th', {}, 'GA (mm)'));
        htr.appendChild(el('th', { style: 'width:75px;' }, 'Aksi'));
        thead.appendChild(htr);
        tbl.appendChild(thead);

        const tbody = el('tbody');
        let cumX = 0;

        c.gauges.forEach((ga, i) => {
            const w = parseFloat(c.widths[i]) || 0;
            cumX = (i === 0) ? w : (cumX + w);

            const tr = el('tr');
            tr.appendChild(el('td', {}, i === 0 ? '#0 (Awal)' : ('#' + i)));

            const tdW = el('td');
            const inpW = el('input', {
                type: 'number', step: 'any', min: i === 0 ? '0' : '0.1',
                placeholder: i === 0 ? '0 jika dari ujung kiri' : 'Lebar segmen'
            });
            inpW.value = w;
            inpW.addEventListener('input', () => {
                c.widths[i] = parseFloat(inpW.value) || 0;
                updateSubCumX(tbl, c, spanInfo);
            });
            tdW.appendChild(inpW);
            tr.appendChild(tdW);

            tr.appendChild(el('td', { class: 'cum-x' }, String(Number(cumX.toFixed(2)))));

            const tdGa = el('td');
            const inpGa = el('input', { type: 'number', step: 'any', min: '0' });
            inpGa.value = ga;
            inpGa.addEventListener('input', () => { c.gauges[i] = parseFloat(inpGa.value) || 0; });
            tdGa.appendChild(inpGa);
            tr.appendChild(tdGa);

            const tdAct = el('td');
            if (i > 0) {
                tdAct.appendChild(el('button', {
                    type: 'button', class: 'btn btn-danger',
                    onclick: () => {
                        if (c.gauges.length <= 2) return alert('Minimal 1 segmen (2 titik).');
                        c.gauges.splice(i, 1);
                        c.widths.splice(i, 1);
                        renderSubTables();
                    }
                }, 'Hapus'));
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

function updateSubCumX(tbl, c, spanInfo) {
    let cumX = 0;
    let startX = parseFloat(c.widths[0]) || 0;
    tbl.querySelectorAll('tbody tr').forEach((tr, i) => {
        const w = parseFloat(c.widths[i]) || 0;
        cumX = (i === 0) ? w : (cumX + w);
        tr.querySelector('.cum-x').textContent = Number(cumX.toFixed(2));
    });
    spanInfo.textContent = `(Rentang X: ${Number(startX.toFixed(2))} – ${Number(cumX.toFixed(2))} mm | Lebar: ${Number((cumX - startX).toFixed(2))} mm)`;
}

function syncMetaToState() {
    ['assembly','die_no','code_no','gt','date','size','design','spec_no','rev_no'].forEach(k => {
        state.meta[k] = document.getElementById('m_' + k).value;
    });
    state.show_splice_dim = document.getElementById('chkSpliceDim').checked ? 1 : 0;
    state.color_mode      = document.getElementById('chkColorMode').checked ? 1 : 0;
}

function packPayload() {
    syncMetaToState();
    document.getElementById('payloadJson').value = JSON.stringify(state);
    return true;
}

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
            renderAll();
            packPayload();
            document.getElementById('mainForm').submit();
        } catch (err) {
            alert('File JSON tidak valid.');
        }
    };
    reader.readAsText(file);
}

renderAll();
</script>
</body>
</html>