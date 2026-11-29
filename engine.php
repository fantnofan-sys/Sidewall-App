<?php
declare(strict_types=1);

class SidewallEngine
{
    public const FILL_COLORS = [
        '#dbeafe', '#fef3c7', '#dcfce7', '#fce7f3', '#ede9fe', '#ffedd5', '#cffafe', '#e2e8f0'
    ];

    public const LINE_COLORS = [
        '#2563eb', '#d97706', '#059669', '#db2777', '#7c3aed', '#ea580c', '#0891b2', '#475569'
    ];

    /**
     * Bangun koordinat (x, y) langsung dari daftar Lebar (baris #0 = posisi awal X) dan GA
     */
    public static function buildCurveFromRows(array $widths, array $gauges): array
    {
        $pts = [];
        $x = 0.0;
        foreach ($gauges as $i => $ga) {
            $w = (float)($widths[$i] ?? 0.0);
            $x = ($i === 0) ? $w : ($x + $w);
            $pts[] = [
                'x' => round($x, 6),
                'y' => round((float)$ga, 6),
            ];
        }
        return $pts;
    }

    /**
     * Interpolasi linear y(x) pada kurva terurut (0 jika di luar rentang X)
     */
    public static function evalCurve(array $pts, float $x): float
    {
        $n = count($pts);
        if ($n === 0) return 0.0;
        if ($x < $pts[0]['x'] - 1e-6 || $x > $pts[$n - 1]['x'] + 1e-6) return 0.0;
        if ($x <= $pts[0]['x']) return $pts[0]['y'];
        if ($x >= $pts[$n - 1]['x']) return $pts[$n - 1]['y'];

        for ($i = 0; $i < $n - 1; $i++) {
            $p1 = $pts[$i];
            $p2 = $pts[$i + 1];
            if ($x >= $p1['x'] - 1e-9 && $x <= $p2['x'] + 1e-9) {
                $dx = $p2['x'] - $p1['x'];
                if (abs($dx) < 1e-9) return max($p1['y'], $p2['y']);
                $ratio = ($x - $p1['x']) / $dx;
                return $p1['y'] + $ratio * ($p2['y'] - $p1['y']);
            }
        }
        return 0.0;
    }

    /**
     * Cek apakah kurva $lower berada di bawah kurva $upper pada rentang X yang beririsan
     */
    private static function isUnderneath(array $lower, array $upper): bool
    {
        if (count($lower) < 2 || count($upper) < 2) return false;

        $xStart = max($lower[0]['x'], $upper[0]['x']);
        $xEnd   = min($lower[count($lower) - 1]['x'], $upper[count($upper) - 1]['x']);
        if ($xEnd - $xStart < 1e-5) return false;

        $xs = [$xStart, $xEnd];
        foreach ($lower as $p) {
            if ($p['x'] > $xStart && $p['x'] < $xEnd) $xs[] = $p['x'];
        }
        foreach ($upper as $p) {
            if ($p['x'] > $xStart && $p['x'] < $xEnd) $xs[] = $p['x'];
        }
        $xs = array_values(array_unique(array_map(static fn($v) => round($v, 6), $xs)));
        sort($xs);

        $hasStrictGap = false;
        for ($i = 0; $i < count($xs); $i++) {
            $checkPoints = [$xs[$i]];
            if ($i < count($xs) - 1) {
                $checkPoints[] = 0.5 * ($xs[$i] + $xs[$i + 1]);
            }
            foreach ($checkPoints as $cx) {
                $yl = self::evalCurve($lower, $cx);
                $yu = self::evalCurve($upper, $cx);
                if ($yl > $yu + 0.02) {
                    return false;
                }
                if ($yu - $yl > 0.02) {
                    $hasStrictGap = true;
                }
            }
        }
        return $hasStrictGap;
    }

    /**
     * Hitung luas eksak (mm^2) di antara kurva atas dan kurva bawah
     */
    public static function integrateBetween(array $topPts, array $botPts): float
    {
        if (count($topPts) < 2 || count($botPts) < 2) return 0.0;

        $xs = [];
        foreach ($topPts as $p) $xs[] = round($p['x'], 6);
        foreach ($botPts as $p) $xs[] = round($p['x'], 6);
        $xs = array_values(array_unique($xs));
        sort($xs);

        $xMin = max($topPts[0]['x'], $botPts[0]['x']);
        $xMax = min($topPts[count($topPts) - 1]['x'], $botPts[count($botPts) - 1]['x']);

        $area = 0.0;
        for ($i = 0; $i < count($xs) - 1; $i++) {
            $a = max($xs[$i], $xMin);
            $b = min($xs[$i + 1], $xMax);
            if ($b - $a < 1e-7) continue;

            $h1 = max(0.0, self::evalCurve($topPts, $a) - self::evalCurve($botPts, $a));
            $h2 = max(0.0, self::evalCurve($topPts, $b) - self::evalCurve($botPts, $b));
            $area += 0.5 * ($h1 + $h2) * ($b - $a);
        }
        return $area;
    }

    /**
     * Proses seluruh perhitungan tabel & deteksi otomatis batas/tumpukan/splice
     */
    public static function calculate(array $input): array
    {
        $errors   = [];
        $segments = array_values($input['segments'] ?? []);
        $gauges   = array_values($input['gauges'] ?? []);
        $comps    = array_values($input['components'] ?? []);
        $showDim  = !empty($input['show_splice_dim']);

        if (count($segments) < 1 || count($gauges) !== count($segments) + 1) {
            $errors[] = 'Kontur luar: jumlah titik GA. Total harus tepat (Jumlah Segmen + 1).';
        }
        if (count($comps) < 1) {
            $errors[] = 'Minimal harus ada 1 compound.';
        }

        $outerWidths = array_merge([0.0], $segments);
        $outerPts    = self::buildCurveFromRows($outerWidths, $gauges);
        $totalWidth  = empty($outerPts) ? 0.0 : $outerPts[count($outerPts) - 1]['x'];
        $maxGauge    = empty($outerPts) ? 0.0 : max(array_column($outerPts, 'y'));

        if ($totalWidth <= 0) {
            $errors[] = 'Total lebar kontur luar harus lebih besar dari 0.';
        }

        $floorLine    = [['x' => 0.0, 'y' => 0.0], ['x' => $totalWidth, 'y' => 0.0]];
        $totalAreaMm2 = self::integrateBetween($outerPts, $floorLine);

        $mainCount = 0;
        foreach ($comps as $c) {
            if (!empty($c['is_main'])) $mainCount++;
        }
        if ($mainCount > 1) {
            $errors[] = 'Hanya boleh memilih 1 compound sebagai Induk / Sisa (misal BSW atau SW).';
        }

        // Tahap 1: Bangun kurva atas untuk semua compound selain Induk/Sisa
        $topCurves = [];
        foreach ($comps as $idx => $c) {
            if (!empty($c['is_main'])) continue;

            $name    = $c['name'] ?: ('Compound #' . ($idx + 1));
            $cWidths = array_values($c['widths'] ?? []);
            $cGas    = array_values($c['gauges'] ?? []);

            if (count($cGas) < 2 || count($cWidths) !== count($cGas)) {
                $errors[] = "{$name}: minimal harus memiliki 2 baris (titik #0 dan #1).";
                $topCurves[$idx] = [];
                continue;
            }

            $pts = self::buildCurveFromRows($cWidths, $cGas);
            for ($k = 1; $k < count($pts); $k++) {
                if ($pts[$k]['x'] <= $pts[$k - 1]['x']) {
                    $errors[] = "{$name}: lebar segmen pada baris #{$k} harus lebih besar dari 0.";
                    break;
                }
            }

            $xMin = $pts[0]['x'];
            $xMax = $pts[count($pts) - 1]['x'];
            if ($xMin < -1e-4 || $xMax > $totalWidth + 1e-4) {
                $errors[] = "{$name}: posisi X ({$xMin} - {$xMax} mm) melewati batas kontur luar (0 - {$totalWidth} mm).";
            }
            $topCurves[$idx] = $pts;
        }

        // Tahap 2: Deteksi otomatis batas bawah (tumpukan antar compound + sambungan miring)
        $resolved = [];
        $sumNonMainArea = 0.0;
        $allX = array_column($outerPts, 'x');

        foreach ($comps as $idx => $c) {
            if (!empty($c['is_main'])) {
                $resolved[$idx] = array_merge($c, [
                    'top_pts'  => [],
                    'bot_pts'  => [],
                    'dim_span' => null,
                    'area_mm2' => 0.0,
                    'width_mm' => 0.0,
                ]);
                continue;
            }

            $topPts = $topCurves[$idx] ?? [];
            $botPts = [];
            $nPts   = count($topPts);
            $dimSpan = null;

            if ($nPts >= 2) {
                $xMin = $topPts[0]['x'];
                $xMax = $topPts[$nPts - 1]['x'];

                // Cari semua compound lain yang posisinya berada di bawah compound ini
                $underCurves = [];
                foreach ($topCurves as $otherIdx => $otherPts) {
                    if ($otherIdx === $idx || empty($otherPts)) continue;
                    if (self::isUnderneath($otherPts, $topPts)) {
                        $underCurves[] = $otherPts;
                    }
                }

                // Kumpulkan titik X kritis untuk batas bawah
                $xs = array_column($topPts, 'x');
                foreach ($underCurves as $uc) {
                    foreach ($uc as $up) {
                        if ($up['x'] >= $xMin - 1e-6 && $up['x'] <= $xMax + 1e-6) {
                            $xs[] = $up['x'];
                        }
                    }
                }
                $xs = array_values(array_unique(array_map(static fn($v) => round($v, 6), $xs)));
                sort($xs);

                $evalUnder = static function (float $x) use ($underCurves): float {
                    $y = 0.0;
                    foreach ($underCurves as $uc) {
                        if ($x >= $uc[0]['x'] - 1e-6 && $x <= $uc[count($uc) - 1]['x'] + 1e-6) {
                            $y = max($y, self::evalCurve($uc, $x));
                        }
                    }
                    return $y;
                };

                // Deteksi otomatis apakah ujung kiri atau kanan menggantung (membentuk splice miring)
                $yUnderStart = $evalUnder($xMin);
                $yUnderEnd   = $evalUnder($xMax);
                $hasLeftSlant  = ($xMin > 1e-4) && ($topPts[0]['y'] > $yUnderStart + 0.02);
                $hasRightSlant = ($xMax < $totalWidth - 1e-4) && ($topPts[$nPts - 1]['y'] > $yUnderEnd + 0.02);

                $xSecond = $topPts[1]['x'];
                $yUnderSecond = $evalUnder($xSecond);
                $xPrevLast = $topPts[$nPts - 2]['x'];
                $yUnderPrevLast = $evalUnder($xPrevLast);

                foreach ($xs as $xv) {
                    $yb = $evalUnder($xv);

                    if ($hasLeftSlant && $xv <= $xSecond + 1e-6 && ($xSecond - $xMin) > 1e-6) {
                        $t = ($xv - $xMin) / ($xSecond - $xMin);
                        $ySlant = $topPts[0]['y'] + $t * ($yUnderSecond - $topPts[0]['y']);
                        $yb = max($yb, $ySlant);
                    }
                    if ($hasRightSlant && $xv >= $xPrevLast - 1e-6 && ($xMax - $xPrevLast) > 1e-6) {
                        $t = ($xv - $xPrevLast) / ($xMax - $xPrevLast);
                        $ySlant = $yUnderPrevLast + $t * ($topPts[$nPts - 1]['y'] - $yUnderPrevLast);
                        $yb = max($yb, $ySlant);
                    }

                    $botPts[] = ['x' => $xv, 'y' => round($yb, 6)];
                }

                // Deteksi otomatis panah dimensi splice bawah (untuk compound sisi kanan)
                if ($showDim && abs($xMax - $totalWidth) < 1e-3 && $xMin > 1e-3) {
                    $wFirst = $topPts[1]['x'] - $topPts[0]['x'];
                    if ($wFirst > 1e-6) {
                        $dimSpan = ['x1' => $topPts[0]['x'], 'x2' => $topPts[1]['x'], 'w' => $wFirst];
                    }
                }
            }

            $areaMm2 = self::integrateBetween($topPts, $botPts);
            $widthMm = ($nPts >= 2) ? ($topPts[$nPts - 1]['x'] - $topPts[0]['x']) : 0.0;
            $sumNonMainArea += $areaMm2;

            foreach ($topPts as $p) $allX[] = $p['x'];
            foreach ($botPts as $p) $allX[] = $p['x'];

            $resolved[$idx] = array_merge($c, [
                'top_pts'  => $topPts,
                'bot_pts'  => $botPts,
                'dim_span' => $dimSpan,
                'area_mm2' => $areaMm2,
                'width_mm' => $widthMm,
            ]);
        }

        // Tahap 3: Validasi overlap & hitung rentang lebar eksak compound Induk/Sisa
        $allX = array_values(array_unique(array_map(static fn($v) => round($v, 6), $allX)));
        sort($allX);
        $mainMinX = null;
        $mainMaxX = null;

        if (empty($errors) && count($allX) >= 2) {
            for ($i = 0; $i < count($allX) - 1; $i++) {
                $x1 = $allX[$i];
                $x2 = $allX[$i + 1];
                if ($x2 - $x1 < 1e-6) continue;

                $mid  = 0.5 * ($x1 + $x2);
                $yTot = self::evalCurve($outerPts, $mid);
                $intervals = [];
                $usedH = 0.0;

                foreach ($resolved as $r) {
                    if (!empty($r['is_main']) || empty($r['top_pts'])) continue;
                    $xStart = $r['top_pts'][0]['x'];
                    $xEnd   = $r['top_pts'][count($r['top_pts']) - 1]['x'];
                    if ($mid <= $xStart + 1e-6 || $mid >= $xEnd - 1e-6) continue;

                    $yt = self::evalCurve($r['top_pts'], $mid);
                    $yb = self::evalCurve($r['bot_pts'], $mid);

                    if ($yt > $yTot + 0.02) {
                        $errors[] = "{$r['name']}: GA (" . round($yt, 2) . ") melebihi GA Total (" . round($yTot, 2) . ") di sekitar X = " . round($mid, 1) . " mm.";
                        break 2;
                    }

                    $intervals[] = ['name' => $r['name'], 'b' => $yb, 't' => $yt];
                    $usedH += max(0.0, $yt - $yb);
                }

                for ($a = 0; $a < count($intervals); $a++) {
                    for ($b = $a + 1; $b < count($intervals); $b++) {
                        $ov = min($intervals[$a]['t'], $intervals[$b]['t']) - max($intervals[$a]['b'], $intervals[$b]['b']);
                        if ($ov > 0.02) {
                            $errors[] = "Kurva {$intervals[$a]['name']} dan {$intervals[$b]['name']} saling bersilangan di sekitar X = " . round($mid, 1) . " mm.";
                            break 3;
                        }
                    }
                }

                if ($yTot - $usedH > 1e-4) {
                    if ($mainMinX === null) $mainMinX = $x1;
                    $mainMaxX = $x2;
                }
            }
        }

        // Tahap 4: Hitung Sec.Area, Volume, Weight
        $computed = [];
        foreach ($resolved as $r) {
            if (!empty($r['is_main'])) {
                $r['area_mm2'] = max(0.0, $totalAreaMm2 - $sumNonMainArea);
                $r['width_mm'] = ($mainMinX !== null && $mainMaxX !== null) ? ($mainMaxX - $mainMinX) : 0.0;
            }

            $secAreaCm2 = $r['area_mm2'] / 100.0;
            $lengthMm   = (float)($r['length'] ?? 0.0);
            $grav       = (float)($r['grav'] ?? 0.0);
            $volumeCc   = $secAreaCm2 * ($lengthMm / 10.0);
            $weightKg   = ($volumeCc * $grav) / 1000.0;

            $computed[] = array_merge($r, [
                'sec_area_cm2' => $secAreaCm2,
                'volume_cc'    => $volumeCc,
                'weight_kg'    => $weightKg,
            ]);
        }

        return [
            'errors'         => $errors,
            'outer_pts'      => $outerPts,
            'segments'       => $segments,
            'total_width'    => $totalWidth,
            'total_area_cm2' => $totalAreaMm2 / 100.0,
            'max_gauge'      => $maxGauge,
            'components'     => $computed,
        ];
    }
}

class SidewallSvgRenderer
{
    public static function renderT107(array $result, bool $colorMode = false): string
    {
        if (!empty($result['errors']) || $result['total_width'] <= 0) {
            return '<div style="padding:18px;color:#b91c1c;">Kontur belum dapat digambar. Periksa peringatan di atas.</div>';
        }

        $pts        = $result['outer_pts'];
        $segments   = $result['segments'];
        $comps      = $result['components'];
        $totalWidth = $result['total_width'];
        $maxGauge   = max($result['max_gauge'], 0.5);

        $svgW   = 820;
        $svgH   = 230;
        $padL   = 18;
        $padR   = 48;
        $drawW  = $svgW - $padL - $padR;
        $scaleX = $drawW / $totalWidth;

        $baseY  = 150;
        $maxH   = 44;
        $scaleY = $maxH / $maxGauge;

        $tx = static fn(float $x): float => round($padL + $x * $scaleX, 2);
        $ty = static fn(float $y): float => round($baseY - $y * $scaleY, 2);

        $svg = [];
        $svg[] = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $svgW . ' ' . $svgH . '" width="100%" style="display:block;font-family:Arial,Helvetica,sans-serif;">';
        $svg[] = '<defs>
            <marker id="arr-end" viewBox="0 0 10 10" refX="9" refY="5" markerWidth="6" markerHeight="6" orient="auto"><path d="M 0 1.5 L 10 5 L 0 8.5 z" fill="#111"/></marker>
            <marker id="arr-start" viewBox="0 0 10 10" refX="1" refY="5" markerWidth="6" markerHeight="6" orient="auto"><path d="M 10 1.5 L 0 5 L 10 8.5 z" fill="#111"/></marker>
        </defs>';

        // 1. Garis Dimensi Total Atas + Panah Ekstensi Kanan
        $xStart = $tx(0);
        $xEnd   = $tx($totalWidth);
        $dimY   = 28;
        $svg[] = "<line x1='{$xStart}' y1='20' x2='{$xStart}' y2='{$baseY}' stroke='#111' stroke-width='0.9'/>";
        $svg[] = "<line x1='{$xEnd}' y1='20' x2='{$xEnd}' y2='{$baseY}' stroke='#111' stroke-width='0.9'/>";
        $svg[] = "<line x1='{$xStart}' y1='{$dimY}' x2='{$xEnd}' y2='{$dimY}' stroke='#111' stroke-width='1.1' marker-start='url(#arr-start)' marker-end='url(#arr-end)'/>";
        $svg[] = "<line x1='{$xEnd}' y1='{$dimY}' x2='" . ($xEnd + 34) . "' y2='{$dimY}' stroke='#111' stroke-width='1.1' marker-end='url(#arr-end)'/>";

        $totLabel = rtrim(rtrim(number_format($totalWidth, 2, '.', ''), '0'), '.');
        $svg[] = "<text x='" . round(($xStart + $xEnd) / 2, 2) . "' y='22' text-anchor='middle' font-size='12' font-weight='bold' fill='#111'>{$totLabel}</text>";

        // 2. Lebar Segmen & Pemisah Vertikal
        $segTextY = 58;
        for ($i = 0; $i < count($segments); $i++) {
            $px1 = $tx($pts[$i]['x']);
            $px2 = $tx($pts[$i + 1]['x']);
            $cx  = round(($px1 + $px2) / 2, 2);
            $segLabel = rtrim(rtrim(number_format((float)$segments[$i], 2, '.', ''), '0'), '.');
            $segFont = (($px2 - $px1) < 18) ? '9.5' : '11.5';
            $svg[] = "<text x='{$cx}' y='{$segTextY}' text-anchor='middle' font-size='{$segFont}' fill='#111'>{$segLabel}</text>";
            if ($i > 0) {
                $svg[] = "<line x1='{$px1}' y1='45' x2='{$px1}' y2='62' stroke='#111' stroke-width='0.9'/>";
            }
        }

        // Poligon Kontur Luar
        $outerPoly = [$tx(0) . ',' . $baseY];
        foreach ($pts as $pt) $outerPoly[] = $tx($pt['x']) . ',' . $ty($pt['y']);
        $outerPoly[] = $tx($totalWidth) . ',' . $baseY;

        // 3. Mode Warna Opsional
        if ($colorMode) {
            foreach ($comps as $idx => $c) {
                if (!empty($c['is_main'])) {
                    $fill = SidewallEngine::FILL_COLORS[$idx % count(SidewallEngine::FILL_COLORS)];
                    $svg[] = '<polygon points="' . implode(' ', $outerPoly) . '" fill="' . $fill . '" stroke="none"/>';
                    break;
                }
            }
            foreach ($comps as $idx => $c) {
                if (!empty($c['is_main']) || empty($c['top_pts'])) continue;
                $poly = [];
                foreach ($c['top_pts'] as $p) $poly[] = $tx($p['x']) . ',' . $ty($p['y']);
                foreach (array_reverse($c['bot_pts']) as $p) $poly[] = $tx($p['x']) . ',' . $ty($p['y']);
                $fill = SidewallEngine::FILL_COLORS[$idx % count(SidewallEngine::FILL_COLORS)];
                $svg[] = '<polygon points="' . implode(' ', $poly) . '" fill="' . $fill . '" stroke="none"/>';
            }
        }

        // 4. Garis Potongan per Compound
        foreach ($comps as $c) {
            if (!empty($c['is_main']) || empty($c['top_pts'])) continue;
            $poly = [];
            foreach ($c['top_pts'] as $p) $poly[] = $tx($p['x']) . ',' . $ty($p['y']);
            foreach (array_reverse($c['bot_pts']) as $p) $poly[] = $tx($p['x']) . ',' . $ty($p['y']);
            $svg[] = '<polygon points="' . implode(' ', $poly) . '" fill="none" stroke="#111" stroke-width="1.05"/>';
        }

        // 5. Garis Kontur Luar
        $svg[] = '<polygon points="' . implode(' ', $outerPoly) . '" fill="none" stroke="#111" stroke-width="1.35"/>';

        // 6. Angka Ketebalan GA.
        $gaY   = 173;
        $lastX = -999.0;
        foreach ($pts as $pt) {
            $gx = $tx($pt['x']);
            $gaText = number_format($pt['y'], 1, '.', '');
            $fontSize = 11.0;
            if (($gx - $lastX) < 22) {
                $gx = $lastX + 21;
                $fontSize = 9.5;
            }
            $lastX = $gx;
            $svg[] = "<text x='{$gx}' y='{$gaY}' text-anchor='middle' font-size='{$fontSize}' fill='#111'>{$gaText}</text>";
        }

        // 7. Dimensi Splice Bawah (Otomatis)
        $tier = 0;
        foreach ($comps as $c) {
            if (empty($c['dim_span'])) continue;
            $ds = $c['dim_span'];
            $x1 = $tx($ds['x1']);
            $x2 = $tx($ds['x2']);
            $yLine = 207 + ($tier * 16);
            $svg[] = "<line x1='{$x1}' y1='182' x2='{$x1}' y2='" . ($yLine + 6) . "' stroke='#111' stroke-width='0.9'/>";
            $svg[] = "<line x1='{$x2}' y1='182' x2='{$x2}' y2='" . ($yLine + 6) . "' stroke='#111' stroke-width='0.9'/>";
            $svg[] = "<line x1='{$x1}' y1='{$yLine}' x2='{$x2}' y2='{$yLine}' stroke='#111' stroke-width='1.0' marker-start='url(#arr-start)' marker-end='url(#arr-end)'/>";
            $wLabel = rtrim(rtrim(number_format($ds['w'], 2, '.', ''), '0'), '.');
            $svg[] = "<text x='" . round(($x1 + $x2) / 2, 2) . "' y='" . ($yLine - 4) . "' text-anchor='middle' font-size='11' fill='#111'>{$wLabel}</text>";
            $tier++;
        }

        $svg[] = '</svg>';
        return implode("\n", $svg);
    }

    public static function renderPreviewChart(array $result): string
    {
        if (!empty($result['errors']) || $result['total_width'] <= 0) return '';

        $pts        = $result['outer_pts'];
        $comps      = $result['components'];
        $totalWidth = $result['total_width'];
        $maxY       = max(7.0, ceil($result['max_gauge'] + 1.5));

        $w = 920; $h = 310;
        $padL = 46; $padR = 22; $padT = 30; $padB = 58;
        $plotW = $w - $padL - $padR;
        $plotH = $h - $padT - $padB;

        $tx = static fn(float $x): float => round($padL + ($x / $totalWidth) * $plotW, 2);
        $ty = static fn(float $y): float => round($padT + $plotH - ($y / $maxY) * $plotH, 2);

        $svg = [];
        $svg[] = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $w . ' ' . $h . '" width="100%" style="display:block;background:#fff;font-family:Segoe UI,Arial,sans-serif;">';

        for ($y = 0; $y <= $maxY; $y++) {
            $py = $ty((float)$y);
            $svg[] = "<line x1='{$padL}' y1='{$py}' x2='" . ($w - $padR) . "' y2='{$py}' stroke='#e2e8f0' stroke-width='1'/>";
            $svg[] = "<text x='" . ($padL - 8) . "' y='" . ($py + 4) . "' text-anchor='end' font-size='10' fill='#64748b'>{$y}</text>";
        }

        $stepX = ($totalWidth > 200) ? 20 : 10;
        for ($x = 0; $x <= $totalWidth; $x += $stepX) {
            $px = $tx((float)$x);
            $svg[] = "<line x1='{$px}' y1='{$padT}' x2='{$px}' y2='" . ($padT + $plotH) . "' stroke='#f1f5f9' stroke-width='1'/>";
            $svg[] = "<text x='{$px}' y='" . ($padT + $plotH + 15) . "' text-anchor='middle' font-size='10' fill='#64748b'>{$x}</text>";
        }
        $svg[] = "<line x1='{$padL}' y1='{$ty(0)}' x2='" . ($w - $padR) . "' y2='{$ty(0)}' stroke='#64748b' stroke-width='1.2'/>";

        $outerPoly = [$tx(0) . ',' . $ty(0)];
        foreach ($pts as $pt) $outerPoly[] = $tx($pt['x']) . ',' . $ty($pt['y']);
        $outerPoly[] = $tx($totalWidth) . ',' . $ty(0);

        foreach ($comps as $idx => $c) {
            if (!empty($c['is_main'])) {
                $fill = SidewallEngine::FILL_COLORS[$idx % count(SidewallEngine::FILL_COLORS)];
                $svg[] = '<polygon points="' . implode(' ', $outerPoly) . '" fill="' . $fill . '" fill-opacity="0.7" stroke="none"/>';
            }
        }
        foreach ($comps as $idx => $c) {
            if (!empty($c['is_main']) || empty($c['top_pts'])) continue;
            $poly = [];
            foreach ($c['top_pts'] as $p) $poly[] = $tx($p['x']) . ',' . $ty($p['y']);
            foreach (array_reverse($c['bot_pts']) as $p) $poly[] = $tx($p['x']) . ',' . $ty($p['y']);
            $fill   = SidewallEngine::FILL_COLORS[$idx % count(SidewallEngine::FILL_COLORS)];
            $stroke = SidewallEngine::LINE_COLORS[$idx % count(SidewallEngine::LINE_COLORS)];
            $svg[] = '<polygon points="' . implode(' ', $poly) . '" fill="' . $fill . '" fill-opacity="0.85" stroke="' . $stroke . '" stroke-width="1.8"/>';
        }

        $linePts = [];
        foreach ($pts as $pt) $linePts[] = $tx($pt['x']) . ',' . $ty($pt['y']);
        $svg[] = '<polyline points="' . implode(' ', $linePts) . '" fill="none" stroke="#ea580c" stroke-width="2"/>';
        foreach ($pts as $pt) {
            $cx = $tx($pt['x']); $cy = $ty($pt['y']);
            $lbl = number_format($pt['y'], 1, '.', '');
            $svg[] = "<circle cx='{$cx}' cy='{$cy}' r='3' fill='#ea580c'/>";
            $svg[] = "<text x='{$cx}' y='" . ($cy - 7) . "' text-anchor='middle' font-size='9.5' font-weight='600' fill='#9a3412'>{$lbl}</text>";
        }

        $legX = $padL;
        $legY = $h - 14;
        foreach ($comps as $idx => $c) {
            $fill   = SidewallEngine::FILL_COLORS[$idx % count(SidewallEngine::FILL_COLORS)];
            $stroke = SidewallEngine::LINE_COLORS[$idx % count(SidewallEngine::LINE_COLORS)];
            $name   = htmlspecialchars((string)($c['name'] ?? ''), ENT_QUOTES, 'UTF-8');
            $area   = number_format((float)$c['sec_area_cm2'], 3, '.', '');
            $svg[]  = "<rect x='{$legX}' y='" . ($legY - 10) . "' width='12' height='12' fill='{$fill}' stroke='{$stroke}' stroke-width='1.4'/>";
            $svg[]  = "<text x='" . ($legX + 16) . "' y='{$legY}' font-size='11' fill='#1e293b'>{$name} ({$area} cm&#178;)</text>";
            $legX  += 165;
        }

        $svg[] = '</svg>';
        return implode("\n", $svg);
    }
}