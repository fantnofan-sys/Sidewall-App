<?php
declare(strict_types=1);

/**
 * ============================================================================
 * CLASS 1: SidewallEngine
 * ============================================================================
 * Mesin perhitungan matematika & geometri sidewall (Black & White Sidewall).
 * Tugas utama:
 * 1. Mengubah input tabel (Lebar & GA) menjadi kurva koordinat (X, Y).
 * 2. Mendeteksi otomatis jenis potongan:
 *    - Kantong dari atas (WSW pada mode White Sidewall).
 *    - Tumpukan vertikal (misal RC1 menumpuk di atas RC2).
 *    - Sambungan miring / splice otomatis (misal ujung kanan BEC).
 * 3. Memvalidasi geometri agar tidak ada compound keluar batas atau overlap.
 * 4. Menghitung WIDTH, Sec.Area (cm²), Volume (cc), Weight (kg), dan Non-SS.
 */
class SidewallEngine
{
    /**
     * Warna isi (fill) poligon per compound (berulang otomatis jika > 8 compound).
     */
    public const FILL_COLORS = [
        '#dbeafe', '#fef3c7', '#dcfce7', '#fce7f3', '#ede9fe', '#ffedd5', '#cffafe', '#e2e8f0'
    ];

    /**
     * Warna garis tepi (stroke) poligon per compound pada grafik pratinjau.
     */
    public const LINE_COLORS = [
        '#2563eb', '#d97706', '#059669', '#db2777', '#7c3aed', '#ea580c', '#0891b2', '#475569'
    ];

    /**
     * HELPER: uniqueSortedX()
     * ------------------------------------------------------------------------
     * Membulatkan daftar koordinat X hingga 6 angka desimal, membuang nilai
     * duplikat, lalu mengurutkannya dari kecil ke besar (kiri ke kanan).
     * Dipakai bersama oleh deteksi tumpukan, integrasi luas, dan validasi overlap.
     */
    private static function uniqueSortedX(array $xs): array
    {
        $clean = array_map(static fn($v): float => round((float)$v, 6), $xs);
        $clean = array_values(array_unique($clean));
        sort($clean);
        return $clean;
    }

    /**
     * HELPER: computeMetrics()
     * ------------------------------------------------------------------------
     * Menghitung 3 kolom utama tabel spesifikasi dari luas penampang (mm²):
     * - Sec.Area (cm²) = Luas (mm²) / 100
     * - Volume (cc)    = Sec.Area (cm²) * (LENGTH (mm) / 10)
     * - Weight (kg)    = (Volume (cc) * GRAV.) / 1000
     */
    private static function computeMetrics(float $areaMm2, float $lengthMm, float $grav): array
    {
        $secAreaCm2 = $areaMm2 / 100.0;
        $volumeCc   = $secAreaCm2 * ($lengthMm / 10.0);
        $weightKg   = ($volumeCc * $grav) / 1000.0;

        return [
            'sec_area_cm2' => $secAreaCm2,
            'volume_cc'    => $volumeCc,
            'weight_kg'    => $weightKg,
        ];
    }

    /**
     * FUNGSI: buildCurveFromRows()
     * ------------------------------------------------------------------------
     * Mengubah array baris tabel input menjadi daftar titik koordinat (x, y).
     * - Baris #0 ($i === 0): $widths[0] adalah jarak awal X dari tepi kiri.
     * - Baris #1 dst ($i > 0): $widths[$i] dijumlahkan secara kumulatif ke X.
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
     * FUNGSI: evalCurve()
     * ------------------------------------------------------------------------
     * Mencari nilai ketebalan Y pada posisi horizontal X tertentu menggunakan
     * interpolasi linear di antara dua titik kurva yang mengapitnya.
     * Mengembalikan 0.0 jika X berada di luar rentang [xMin .. xMax] kurva.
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
     * FUNGSI: sliceCurve()
     * ------------------------------------------------------------------------
     * Mengambil irisan kurva pada rentang [xStart .. xEnd].
     * Titik awal dan akhir diinterpolasi otomatis sehingga tetap akurat meski
     * posisinya jatuh di tengah segmen (digunakan untuk atap WSW & alas Non-SS).
     */
    public static function sliceCurve(array $pts, float $xStart, float $xEnd): array
    {
        if (count($pts) < 2 || $xEnd <= $xStart + 1e-6) return [];

        $res = [[
            'x' => round($xStart, 6),
            'y' => round(self::evalCurve($pts, $xStart), 6),
        ]];

        foreach ($pts as $p) {
            if ($p['x'] > $xStart + 1e-6 && $p['x'] < $xEnd - 1e-6) {
                $res[] = $p;
            }
        }

        $res[] = [
            'x' => round($xEnd, 6),
            'y' => round(self::evalCurve($pts, $xEnd), 6),
        ];
        return $res;
    }

    /**
     * FUNGSI: isTopPocket()
     * ------------------------------------------------------------------------
     * Mendeteksi otomatis pola "Kantong dari Atas" (WSW pada White Sidewall).
     * Bernilai TRUE jika:
     * 1. Berada di area tengah (tidak menempel X = 0 maupun X = TotalWidth).
     * 2. Kedua ujungnya menempel/mendekati Ga Total (toleransi <= 0.35 mm).
     * 3. Minimal 1 titik di bagian tengah turun di bawah Ga Total (> 0.15 mm).
     */
    private static function isTopPocket(array $pts, array $outerPts, float $totalWidth): bool
    {
        $n = count($pts);
        if ($n < 3 || count($outerPts) < 2) return false;

        $xMin = $pts[0]['x'];
        $xMax = $pts[$n - 1]['x'];
        if ($xMin <= 1e-4 || $xMax >= $totalWidth - 1e-4) return false;

        $yOuterStart = self::evalCurve($outerPts, $xMin);
        $yOuterEnd   = self::evalCurve($outerPts, $xMax);

        $startNearTop = ($pts[0]['y'] > 0.2) && (abs($pts[0]['y'] - $yOuterStart) <= 0.35);
        $endNearTop   = ($pts[$n - 1]['y'] > 0.2) && (abs($pts[$n - 1]['y'] - $yOuterEnd) <= 0.35);
        if (!$startNearTop || !$endNearTop) return false;

        $hasDip = false;
        for ($i = 1; $i < $n - 1; $i++) {
            $yOuterMid = self::evalCurve($outerPts, $pts[$i]['x']);
            if ($pts[$i]['y'] > $yOuterMid + 0.05) {
                return false;
            }
            if ($yOuterMid - $pts[$i]['y'] > 0.15) {
                $hasDip = true;
            }
        }
        return $hasDip;
    }

    /**
     * FUNGSI: isUnderneath()
     * ------------------------------------------------------------------------
     * Mendeteksi apakah kurva $lower berada di bawah kurva $upper pada rentang
     * X yang beririsan (misal RC2 menopang RC1).
     * Mengembalikan TRUE jika $lower <= $upper di semua titik uji dan ada celah.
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
        $xs = self::uniqueSortedX($xs);

        $hasStrictGap = false;
        for ($i = 0; $i < count($xs); $i++) {
            $checkPoints = [$xs[$i]];
            if ($i < count($xs) - 1) {
                $checkPoints[] = 0.5 * ($xs[$i] + $xs[$i + 1]);
            }
            foreach ($checkPoints as $cx) {
                $yl = self::evalCurve($lower, $cx);
                $yu = self::evalCurve($upper, $cx);
                if ($yl > $yu + 0.02) return false;
                if ($yu - $yl > 0.02) $hasStrictGap = true;
            }
        }
        return $hasStrictGap;
    }

    /**
     * FUNGSI: integrateBetween()
     * ------------------------------------------------------------------------
     * Menghitung luas penampang eksak (mm²) di antara kurva atas ($topPts) dan
     * kurva bawah ($botPts) menggunakan metode trapesium pada tiap irisan X.
     */
    public static function integrateBetween(array $topPts, array $botPts): float
    {
        if (count($topPts) < 2 || count($botPts) < 2) return 0.0;

        $xs = self::uniqueSortedX(array_merge(
            array_column($topPts, 'x'),
            array_column($botPts, 'x')
        ));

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
     * ========================================================================
     * FUNGSI UTAMA: calculate()
     * ========================================================================
     * Memproses seluruh data input form melalui 5 tahap berurutan:
     * - Tahap 1: Membangun kurva kontur luar & kurva tiap compound non-induk.
     * - Tahap 2: Menentukan batas atas & bawah (WSW, tumpukan, splice miring).
     * - Tahap 3: Memvalidasi overlap & mencari rentang lebar compound Induk.
     * - Tahap 4: Menghitung Sec.Area, Volume, & Weight tiap compound badan.
     * - Tahap 5: Menghitung lapisan Non-Staining Sheet (jika mode White aktif).
     */
    public static function calculate(array $input): array
    {
        $errors       = [];
        $sidewallType = (($input['sidewall_type'] ?? 'black') === 'white') ? 'white' : 'black';
        $segments     = array_values($input['segments'] ?? []);
        $gauges       = array_values($input['gauges'] ?? []);
        $comps        = array_values($input['components'] ?? []);
        $showDim      = !empty($input['show_splice_dim']);
        $nonSsInput   = $input['non_ss'] ?? null;

        // Validasi dasar jumlah titik & compound
        if (count($segments) < 1 || count($gauges) !== count($segments) + 1) {
            $errors[] = 'Kontur luar: jumlah titik GA. Total harus tepat (Jumlah Segmen + 1).';
        }
        if (count($comps) < 1) {
            $errors[] = 'Minimal harus ada 1 compound.';
        }

        // Bangun kurva kontur luar (Ga Total) mulai dari X = 0
        $outerPts   = self::buildCurveFromRows(array_merge([0.0], $segments), $gauges);
        $totalWidth = empty($outerPts) ? 0.0 : $outerPts[count($outerPts) - 1]['x'];
        $maxGauge   = empty($outerPts) ? 0.0 : max(array_column($outerPts, 'y'));

        if ($totalWidth <= 0) {
            $errors[] = 'Total lebar kontur luar harus lebih besar dari 0.';
        }

        // Hitung total luas penampang badan sidewall (mm²)
        $floorLine    = [['x' => 0.0, 'y' => 0.0], ['x' => $totalWidth, 'y' => 0.0]];
        $totalAreaMm2 = self::integrateBetween($outerPts, $floorLine);

        // Pastikan maksimal hanya 1 compound dipilih sebagai Induk / Sisa
        $mainCount = 0;
        foreach ($comps as $c) {
            if (!empty($c['is_main'])) $mainCount++;
        }
        if ($mainCount > 1) {
            $errors[] = 'Hanya boleh memilih 1 compound sebagai Induk / Sisa (misal BSW atau SW).';
        }

        // --------------------------------------------------------------------
        // TAHAP 1: Bangun kurva input tiap compound non-induk & cek pola WSW
        // --------------------------------------------------------------------
        $rawCurves   = [];
        $pocketFlags = [];
        foreach ($comps as $idx => $c) {
            if (!empty($c['is_main'])) continue;

            $name    = $c['name'] ?: ('Compound #' . ($idx + 1));
            $cWidths = array_values($c['widths'] ?? []);
            $cGas    = array_values($c['gauges'] ?? []);

            if (count($cGas) < 2 || count($cWidths) !== count($cGas)) {
                $errors[]          = "{$name}: minimal harus memiliki 2 baris (titik #0 dan #1).";
                $rawCurves[$idx]   = [];
                $pocketFlags[$idx] = false;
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

            $rawCurves[$idx]   = $pts;
            $pocketFlags[$idx] = ($sidewallType === 'white') && self::isTopPocket($pts, $outerPts, $totalWidth);
        }

        // --------------------------------------------------------------------
        // TAHAP 2: Tentukan kurva atas (top_pts) & bawah (bot_pts) tiap compound
        // --------------------------------------------------------------------
        $resolved       = [];
        $sumNonMainArea = 0.0;
        $allX           = array_column($outerPts, 'x');

        foreach ($comps as $idx => $c) {
            if (!empty($c['is_main'])) {
                $resolved[$idx] = array_merge($c, [
                    'is_top_pocket' => false,
                    'top_pts'       => [],
                    'bot_pts'       => [],
                    'dim_span'      => null,
                    'area_mm2'      => 0.0,
                    'width_mm'      => 0.0,
                ]);
                continue;
            }

            $inPts    = $rawCurves[$idx] ?? [];
            $nPts     = count($inPts);
            $topPts   = [];
            $botPts   = [];
            $dimSpan  = null;
            $isPocket = !empty($pocketFlags[$idx]);

            if ($nPts >= 2) {
                $xMin = $inPts[0]['x'];
                $xMax = $inPts[$nPts - 1]['x'];

                if ($isPocket) {
                    // Kantong atas (WSW): atap mengikuti Ga Total, alas = kurva input
                    $topPts = self::sliceCurve($outerPts, $xMin, $xMax);
                    $botPts = $inPts;
                } else {
                    // Potongan bawah/samping (BEC, Rim Cushion, RC1, RC2, dll.)
                    $topPts = $inPts;

                    // Cari compound lain yang menopang di bawahnya (tumpukan vertikal)
                    $underCurves = [];
                    foreach ($rawCurves as $otherIdx => $otherPts) {
                        if ($otherIdx === $idx || empty($otherPts) || !empty($pocketFlags[$otherIdx])) continue;
                        if (self::isUnderneath($otherPts, $topPts)) {
                            $underCurves[] = $otherPts;
                        }
                    }

                    // Gabungkan semua titik X penting untuk membentuk garis alas
                    $xs = array_column($topPts, 'x');
                    foreach ($underCurves as $uc) {
                        foreach ($uc as $up) {
                            if ($up['x'] >= $xMin - 1e-6 && $up['x'] <= $xMax + 1e-6) {
                                $xs[] = $up['x'];
                            }
                        }
                    }
                    $xs = self::uniqueSortedX($xs);

                    // Ketinggian alas pada posisi X (0 jika rata lantai, atau Y compound bawahnya)
                    $evalUnder = static function (float $x) use ($underCurves): float {
                        $y = 0.0;
                        foreach ($underCurves as $uc) {
                            if ($x >= $uc[0]['x'] - 1e-6 && $x <= $uc[count($uc) - 1]['x'] + 1e-6) {
                                $y = max($y, self::evalCurve($uc, $x));
                            }
                        }
                        return $y;
                    };

                    // Deteksi otomatis garis miring (splice) pada ujung kiri / kanan yang menggantung
                    $yUnderStart   = $evalUnder($xMin);
                    $yUnderEnd     = $evalUnder($xMax);
                    $hasLeftSlant  = ($xMin > 1e-4) && ($topPts[0]['y'] > $yUnderStart + 0.02);
                    $hasRightSlant = ($xMax < $totalWidth - 1e-4) && ($topPts[$nPts - 1]['y'] > $yUnderEnd + 0.02);

                    $xSecond        = $topPts[1]['x'];
                    $yUnderSecond   = $evalUnder($xSecond);
                    $xPrevLast      = $topPts[$nPts - 2]['x'];
                    $yUnderPrevLast = $evalUnder($xPrevLast);

                    foreach ($xs as $xv) {
                        $yb = $evalUnder($xv);

                        if ($hasLeftSlant && $xv <= $xSecond + 1e-6 && ($xSecond - $xMin) > 1e-6) {
                            $t  = ($xv - $xMin) / ($xSecond - $xMin);
                            $yb = max($yb, $topPts[0]['y'] + $t * ($yUnderSecond - $topPts[0]['y']));
                        }
                        if ($hasRightSlant && $xv >= $xPrevLast - 1e-6 && ($xMax - $xPrevLast) > 1e-6) {
                            $t  = ($xv - $xPrevLast) / ($xMax - $xPrevLast);
                            $yb = max($yb, $yUnderPrevLast + $t * ($topPts[$nPts - 1]['y'] - $yUnderPrevLast));
                        }

                        $botPts[] = ['x' => $xv, 'y' => round($yb, 6)];
                    }

                    // Deteksi otomatis panah dimensi splice bawah (compound tepi kanan seperti Rim Cushion)
                    if ($showDim && abs($xMax - $totalWidth) < 1e-3 && $xMin > 1e-3) {
                        $wFirst = $topPts[1]['x'] - $topPts[0]['x'];
                        if ($wFirst > 1e-6) {
                            $dimSpan = ['x1' => $topPts[0]['x'], 'x2' => $topPts[1]['x'], 'w' => $wFirst];
                        }
                    }
                }
            }

            $areaMm2 = self::integrateBetween($topPts, $botPts);
            $widthMm = ($nPts >= 2) ? ($inPts[$nPts - 1]['x'] - $inPts[0]['x']) : 0.0;
            $sumNonMainArea += $areaMm2;

            foreach ($topPts as $p) $allX[] = $p['x'];
            foreach ($botPts as $p) $allX[] = $p['x'];

            $resolved[$idx] = array_merge($c, [
                'is_top_pocket' => $isPocket,
                'top_pts'       => $topPts,
                'bot_pts'       => $botPts,
                'dim_span'      => $dimSpan,
                'area_mm2'      => $areaMm2,
                'width_mm'      => $widthMm,
            ]);
        }

        // --------------------------------------------------------------------
        // TAHAP 3: Validasi overlap & hitung rentang lebar eksak compound Induk
        // --------------------------------------------------------------------
        $allX     = self::uniqueSortedX($allX);
        $mainMinX = null;
        $mainMaxX = null;

        if (empty($errors) && count($allX) >= 2) {
            for ($i = 0; $i < count($allX) - 1; $i++) {
                $x1 = $allX[$i];
                $x2 = $allX[$i + 1];
                if ($x2 - $x1 < 1e-6) continue;

                $mid       = 0.5 * ($x1 + $x2);
                $yTot      = self::evalCurve($outerPts, $mid);
                $intervals = [];
                $usedH     = 0.0;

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

                // Cek persilangan / overlap antar compound
                for ($a = 0; $a < count($intervals); $a++) {
                    for ($b = $a + 1; $b < count($intervals); $b++) {
                        $ov = min($intervals[$a]['t'], $intervals[$b]['t']) - max($intervals[$a]['b'], $intervals[$b]['b']);
                        if ($ov > 0.02) {
                            $errors[] = "Kurva {$intervals[$a]['name']} dan {$intervals[$b]['name']} saling bersilangan di sekitar X = " . round($mid, 1) . " mm.";
                            break 3;
                        }
                    }
                }

                // Catat batas kiri & kanan ruang sisa untuk compound Induk (SW / BSW)
                if ($yTot - $usedH > 1e-4) {
                    if ($mainMinX === null) $mainMinX = $x1;
                    $mainMaxX = $x2;
                }
            }
        }

        // --------------------------------------------------------------------
        // TAHAP 4: Hitung kolom tabel (Sec.Area, Volume, Weight) badan sidewall
        // --------------------------------------------------------------------
        $computed = [];
        foreach ($resolved as $r) {
            if (!empty($r['is_main'])) {
                $r['area_mm2'] = max(0.0, $totalAreaMm2 - $sumNonMainArea);
                $r['width_mm'] = ($mainMinX !== null && $mainMaxX !== null) ? ($mainMaxX - $mainMinX) : 0.0;
            }

            $metrics    = self::computeMetrics($r['area_mm2'], (float)($r['length'] ?? 0.0), (float)($r['grav'] ?? 0.0));
            $computed[] = array_merge($r, ['is_non_ss' => false], $metrics);
        }

        // --------------------------------------------------------------------
        // TAHAP 5: Hitung lapisan Non-Staining Sheet (khusus mode White Sidewall)
        // --------------------------------------------------------------------
        $nonSsComputed   = null;
        $maxGaugeDisplay = $maxGauge;
        $tableRows       = $computed;

        if ($sidewallType === 'white' && is_array($nonSsInput) && !empty($nonSsInput['enabled'])) {
            $nsName   = trim((string)($nonSsInput['name'] ?? 'Non SS')) ?: 'Non SS';
            $nsStartX = (float)($nonSsInput['start_x'] ?? 0.0);
            $nsWidth  = (float)($nonSsInput['width'] ?? 0.0);
            $nsGauge  = (float)($nonSsInput['gauge'] ?? 0.0);
            $nsEndX   = round($nsStartX + $nsWidth, 6);

            if ($nsWidth <= 0 || $nsGauge <= 0) {
                $errors[] = "{$nsName}: Width dan Gauge Non-Staining Sheet harus lebih besar dari 0.";
            } elseif ($nsStartX < -1e-4 || $nsEndX > $totalWidth + 1e-4) {
                $errors[] = "{$nsName}: rentang posisi X ({$nsStartX} – {$nsEndX} mm) melewati lebar kontur luar (0 – {$totalWidth} mm).";
            } elseif (!empty($outerPts)) {
                // Alas Non-SS menempel mengikuti kontur Ga Total; atapnya terangkat +Gauge
                $botPts = self::sliceCurve($outerPts, $nsStartX, $nsEndX);
                $topPts = [];
                foreach ($botPts as $p) {
                    $ny = round($p['y'] + $nsGauge, 6);
                    $topPts[] = ['x' => $p['x'], 'y' => $ny];
                    if ($ny > $maxGaugeDisplay) {
                        $maxGaugeDisplay = $ny;
                    }
                }

                $nsAreaMm2 = self::integrateBetween($topPts, $botPts);
                $nsLength  = (float)($nonSsInput['length'] ?? 0.0);
                $nsGrav    = (float)($nonSsInput['grav'] ?? 0.0);
                $nsMetrics = self::computeMetrics($nsAreaMm2, $nsLength, $nsGrav);

                $nonSsComputed = array_merge([
                    'is_non_ss' => true,
                    'name'      => $nsName,
                    'code_no'   => trim((string)($nonSsInput['code_no'] ?? '')),
                    'compd'     => trim((string)($nonSsInput['compd'] ?? '')),
                    'length'    => $nsLength,
                    'no'        => (int)($nonSsInput['no'] ?? 2),
                    'grav'      => $nsGrav,
                    'start_x'   => $nsStartX,
                    'end_x'     => $nsEndX,
                    'width_mm'  => $nsWidth,
                    'gauge_mm'  => $nsGauge,
                    'top_pts'   => $topPts,
                    'bot_pts'   => $botPts,
                    'area_mm2'  => $nsAreaMm2,
                ], $nsMetrics);

                $tableRows[] = $nonSsComputed;
            }
        }

        return [
            'errors'            => $errors,
            'sidewall_type'     => $sidewallType,
            'outer_pts'         => $outerPts,
            'segments'          => $segments,
            'total_width'       => $totalWidth,
            'total_area_cm2'    => $totalAreaMm2 / 100.0,
            'max_gauge'         => $maxGauge,
            'max_gauge_display' => $maxGaugeDisplay,
            'components'        => $computed,
            'non_ss'            => $nonSsComputed,
            'table_rows'        => $tableRows,
        ];
    }
}

/**
 * ============================================================================
 * CLASS 2: SidewallSvgRenderer
 * ============================================================================
 * Mengubah hasil perhitungan SidewallEngine menjadi 2 diagram vektor SVG:
 * 1. renderT107()         -> Diagram kontur resmi untuk lembar cetak T1-07.
 * 2. renderPreviewChart() -> Grafik koordinat berwarna untuk QC di Live Workspace.
 */
class SidewallSvgRenderer
{
    /**
     * HELPER: formatDim()
     * ------------------------------------------------------------------------
     * Memformat angka dimensi agar nol di belakang koma yang tidak perlu hilang
     * (contoh: 154.00 -> "154", 2.50 -> "2.5", 0.65 -> "0.65").
     */
    private static function formatDim(float $val): string
    {
        return rtrim(rtrim(number_format($val, 2, '.', ''), '0'), '.');
    }

    /**
     * HELPER: buildOuterPolygon()
     * ------------------------------------------------------------------------
     * Menyusun string atribut `points` SVG untuk poligon kontur terluar
     * (lantai kiri -> seluruh titik kurva atas -> lantai kanan).
     */
    private static function buildOuterPolygon(array $pts, float $totalWidth, callable $tx, callable $ty): string
    {
        $coords = [$tx(0.0) . ',' . $ty(0.0)];
        foreach ($pts as $pt) {
            $coords[] = $tx($pt['x']) . ',' . $ty($pt['y']);
        }
        $coords[] = $tx($totalWidth) . ',' . $ty(0.0);
        return implode(' ', $coords);
    }

    /**
     * HELPER: buildBandPolygon()
     * ------------------------------------------------------------------------
     * Menyusun string atribut `points` SVG untuk poligon tertutup di antara
     * kurva atas ($topPts, kiri -> kanan) dan kurva bawah ($botPts, kanan -> kiri).
     */
    private static function buildBandPolygon(array $topPts, array $botPts, callable $tx, callable $ty): string
    {
        $coords = [];
        foreach ($topPts as $p) {
            $coords[] = $tx($p['x']) . ',' . $ty($p['y']);
        }
        foreach (array_reverse($botPts) as $p) {
            $coords[] = $tx($p['x']) . ',' . $ty($p['y']);
        }
        return implode(' ', $coords);
    }

    /**
     * ========================================================================
     * [DIAGRAM KONTUR SVG T1-07] — renderT107()
     * ========================================================================
     * Merender gambar vektor kontur resmi formulir T1-07 lengkap dengan:
     * - Panah dimensi lebar total & zona WSW (Kiri | WSW | Kanan)
     * - Angka lebar segmen & garis pemisah vertikal (|)
     * - Kontur luar, garis potongan compound, opsi warna, & lapisan Non-SS
     * - Angka ketebalan GA. (anti-tabrakan teks) & panah dimensi splice bawah
     */
    public static function renderT107(array $result, bool $colorMode = false): string
    {
        if (!empty($result['errors']) || $result['total_width'] <= 0) {
            return '<div style="padding:18px;color:#b91c1c;">Kontur belum dapat digambar. Periksa peringatan di atas.</div>';
        }

        $pts          = $result['outer_pts'];
        $segments     = $result['segments'];
        $comps        = $result['components'];
        $nonSs        = $result['non_ss'] ?? null;
        $totalWidth   = $result['total_width'];
        $maxGaugeDisp = max((float)($result['max_gauge_display'] ?? $result['max_gauge']), 0.5);

        // Deteksi kantong WSW untuk menampilkan baris dimensi zona atas
        $pocketSpan = null;
        foreach ($comps as $c) {
            if (!empty($c['is_top_pocket']) && !empty($c['top_pts'])) {
                $pocketSpan = [
                    'x1' => $c['top_pts'][0]['x'],
                    'x2' => $c['top_pts'][count($c['top_pts']) - 1]['x'],
                ];
                break;
            }
        }

        $hasZoneBar = ($pocketSpan !== null);
        $hasNonSs   = ($nonSs !== null && !empty($nonSs['top_pts']));

        // Pengaturan dimensi kanvas & skala pemetaan (mm -> pixel SVG)
        $svgW     = 820;
        $svgH     = ($hasZoneBar || $hasNonSs) ? 268 : 230;
        $padL     = 18;
        $padR     = 48;
        $drawW    = $svgW - $padL - $padR;
        $scaleX   = $drawW / $totalWidth;

        $dimY     = 26;
        $zoneY    = 48;
        $segTextY = $hasZoneBar ? 74 : 58;
        $baseY    = ($hasZoneBar || $hasNonSs) ? 182 : 150;
        $maxH     = ($hasZoneBar || $hasNonSs) ? 50 : 44;
        $scaleY   = $maxH / $maxGaugeDisp;

        $tx = static fn(float $x): float => round($padL + $x * $scaleX, 2);
        $ty = static fn(float $y): float => round($baseY - $y * $scaleY, 2);

        $svg   = [];
        $svg[] = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $svgW . ' ' . $svgH . '" width="100%" style="display:block;font-family:Arial,Helvetica,sans-serif;">';
        $svg[] = '<defs>
            <marker id="arr-end" viewBox="0 0 10 10" refX="9" refY="5" markerWidth="6" markerHeight="6" orient="auto"><path d="M 0 1.5 L 10 5 L 0 8.5 z" fill="#111"/></marker>
            <marker id="arr-start" viewBox="0 0 10 10" refX="1" refY="5" markerWidth="6" markerHeight="6" orient="auto"><path d="M 10 1.5 L 0 5 L 10 8.5 z" fill="#111"/></marker>
        </defs>';

        // LAYER 1: Dimensi Lebar Total + Garis Bantu Vertikal + Panah Ekstensi Kanan
        $xStart   = $tx(0.0);
        $xEnd     = $tx($totalWidth);
        $totLabel = self::formatDim($totalWidth);
        $svg[] = "<line x1='{$xStart}' y1='18' x2='{$xStart}' y2='{$baseY}' stroke='#111' stroke-width='0.9'/>";
        $svg[] = "<line x1='{$xEnd}' y1='18' x2='{$xEnd}' y2='{$baseY}' stroke='#111' stroke-width='0.9'/>";
        $svg[] = "<line x1='{$xStart}' y1='{$dimY}' x2='{$xEnd}' y2='{$dimY}' stroke='#111' stroke-width='1.1' marker-start='url(#arr-start)' marker-end='url(#arr-end)'/>";
        $svg[] = "<line x1='{$xEnd}' y1='{$dimY}' x2='" . ($xEnd + 34) . "' y2='{$dimY}' stroke='#111' stroke-width='1.1' marker-end='url(#arr-end)'/>";
        $svg[] = "<text x='" . round(($xStart + $xEnd) / 2, 2) . "' y='" . ($dimY - 6) . "' text-anchor='middle' font-size='12' font-weight='bold' fill='#111'>{$totLabel}</text>";

        // LAYER 1b: Dimensi Zona White Sidewall (Kiri | WSW | Kanan)
        if ($hasZoneBar) {
            $z1    = $pocketSpan['x1'];
            $z2    = $pocketSpan['x2'];
            $xz1   = $tx($z1);
            $xz2   = $tx($z2);
            $zones = [
                [$xStart, $xz1, $z1],
                [$xz1, $xz2, $z2 - $z1],
                [$xz2, $xEnd, $totalWidth - $z2],
            ];
            $svg[] = "<line x1='{$xz1}' y1='" . ($zoneY - 8) . "' x2='{$xz1}' y2='" . ($zoneY + 6) . "' stroke='#111' stroke-width='0.9'/>";
            $svg[] = "<line x1='{$xz2}' y1='" . ($zoneY - 8) . "' x2='{$xz2}' y2='" . ($zoneY + 6) . "' stroke='#111' stroke-width='0.9'/>";
            foreach ($zones as [$za, $zb, $zv]) {
                if ($zv <= 1e-4) continue;
                $zLbl  = self::formatDim($zv);
                $svg[] = "<line x1='{$za}' y1='{$zoneY}' x2='{$zb}' y2='{$zoneY}' stroke='#111' stroke-width='0.9' marker-start='url(#arr-start)' marker-end='url(#arr-end)'/>";
                $svg[] = "<text x='" . round(($za + $zb) / 2, 2) . "' y='" . ($zoneY - 4) . "' text-anchor='middle' font-size='10.5' font-weight='bold' fill='#111'>{$zLbl}</text>";
            }
        }

        // LAYER 2: Label Lebar Tiap Segmen & Garis Pemisah Vertikal (|)
        for ($i = 0; $i < count($segments); $i++) {
            $px1      = $tx($pts[$i]['x']);
            $px2      = $tx($pts[$i + 1]['x']);
            $cx       = round(($px1 + $px2) / 2, 2);
            $segLabel = self::formatDim((float)$segments[$i]);
            $segFont  = (($px2 - $px1) < 18) ? '9.5' : '11.5';
            $svg[]    = "<text x='{$cx}' y='{$segTextY}' text-anchor='middle' font-size='{$segFont}' fill='#111'>{$segLabel}</text>";
            if ($i > 0) {
                $svg[] = "<line x1='{$px1}' y1='" . ($segTextY - 13) . "' x2='{$px1}' y2='" . ($segTextY + 4) . "' stroke='#111' stroke-width='0.9'/>";
            }
        }

        // Siapkan string poligon luar & tiap potongan compound sekali saja
        $outerPolyStr = self::buildOuterPolygon($pts, $totalWidth, $tx, $ty);
        $compPolys    = [];
        foreach ($comps as $idx => $c) {
            if (!empty($c['is_main']) || empty($c['top_pts'])) continue;
            $compPolys[$idx] = self::buildBandPolygon($c['top_pts'], $c['bot_pts'], $tx, $ty);
        }

        // LAYER 3: Isi Warna Komponen (Opsional)
        if ($colorMode) {
            foreach ($comps as $idx => $c) {
                if (!empty($c['is_main'])) {
                    $fill  = SidewallEngine::FILL_COLORS[$idx % count(SidewallEngine::FILL_COLORS)];
                    $svg[] = '<polygon points="' . $outerPolyStr . '" fill="' . $fill . '" stroke="none"/>';
                    break;
                }
            }
            foreach ($compPolys as $idx => $polyStr) {
                $fill  = !empty($comps[$idx]['is_top_pocket']) ? '#ffffff' : SidewallEngine::FILL_COLORS[$idx % count(SidewallEngine::FILL_COLORS)];
                $svg[] = '<polygon points="' . $polyStr . '" fill="' . $fill . '" stroke="none"/>';
            }
        }

        // LAYER 4: Garis Potongan Internal Tiap Compound
        foreach ($compPolys as $polyStr) {
            $svg[] = '<polygon points="' . $polyStr . '" fill="none" stroke="#111" stroke-width="1.05"/>';
        }

        // LAYER 5: Garis Kontur Luar Badan Sidewall
        $svg[] = '<polygon points="' . $outerPolyStr . '" fill="none" stroke="#111" stroke-width="1.35"/>';

        // LAYER 5b: Lapisan Non-Staining Sheet + Panah Dimensi Lebar & Tebal
        if ($hasNonSs) {
            $nsPolyStr  = self::buildBandPolygon($nonSs['top_pts'], $nonSs['bot_pts'], $tx, $ty);
            $nsFill     = $colorMode ? '#cbd5e1' : '#f8fafc';
            $minSvgY    = min(array_map(static fn($p): float => $ty($p['y']), $nonSs['top_pts']));
            $nx1        = $tx($nonSs['start_x']);
            $nx2        = $tx($nonSs['end_x']);
            $nyDim      = max($segTextY + 18, $minSvgY - 12);
            $nyTopStart = $ty($nonSs['top_pts'][0]['y']);
            $nyTopEnd   = $ty($nonSs['top_pts'][count($nonSs['top_pts']) - 1]['y']);
            $nsWLabel   = self::formatDim($nonSs['width_mm']);
            $nsGLabel   = self::formatDim($nonSs['gauge_mm']);

            $svg[] = '<polygon points="' . $nsPolyStr . '" fill="' . $nsFill . '" stroke="#111" stroke-width="1.15"/>';
            $svg[] = "<line x1='{$nx1}' y1='" . ($nyDim - 3) . "' x2='{$nx1}' y2='{$nyTopStart}' stroke='#111' stroke-width='0.75'/>";
            $svg[] = "<line x1='{$nx2}' y1='" . ($nyDim - 3) . "' x2='{$nx2}' y2='{$nyTopEnd}' stroke='#111' stroke-width='0.75'/>";
            $svg[] = "<line x1='{$nx1}' y1='{$nyDim}' x2='{$nx2}' y2='{$nyDim}' stroke='#111' stroke-width='0.95' marker-start='url(#arr-start)' marker-end='url(#arr-end)'/>";
            $svg[] = "<text x='" . round(($nx1 + $nx2) / 2, 2) . "' y='" . ($nyDim - 4) . "' text-anchor='middle' font-size='10.5' font-weight='bold' fill='#111'>{$nsWLabel} (t={$nsGLabel})</text>";
        }

        // LAYER 6: Deretan Angka Ketebalan (GA.) di Bawah Garis Dasar
        $gaY   = $baseY + 23;
        $lastX = -999.0;
        foreach ($pts as $pt) {
            $gx       = $tx($pt['x']);
            $gaText   = number_format($pt['y'], 1, '.', '');
            $fontSize = 11.0;
            if (($gx - $lastX) < 22) {
                $gx       = $lastX + 21;
                $fontSize = 9.5;
            }
            $lastX = $gx;
            $svg[] = "<text x='{$gx}' y='{$gaY}' text-anchor='middle' font-size='{$fontSize}' fill='#111'>{$gaText}</text>";
        }

        // LAYER 7: Dimensi Lebar Splice Bawah (misal: 20 mm di bawah Rim Cushion)
        $tier = 0;
        foreach ($comps as $c) {
            if (empty($c['dim_span'])) continue;
            $ds     = $c['dim_span'];
            $x1     = $tx($ds['x1']);
            $x2     = $tx($ds['x2']);
            $yLine  = $baseY + 57 + ($tier * 16);
            $wLabel = self::formatDim($ds['w']);
            $svg[]  = "<line x1='{$x1}' y1='" . ($baseY + 32) . "' x2='{$x1}' y2='" . ($yLine + 6) . "' stroke='#111' stroke-width='0.9'/>";
            $svg[]  = "<line x1='{$x2}' y1='" . ($baseY + 32) . "' x2='{$x2}' y2='" . ($yLine + 6) . "' stroke='#111' stroke-width='0.9'/>";
            $svg[]  = "<line x1='{$x1}' y1='{$yLine}' x2='{$x2}' y2='{$yLine}' stroke='#111' stroke-width='1.0' marker-start='url(#arr-start)' marker-end='url(#arr-end)'/>";
            $svg[]  = "<text x='" . round(($x1 + $x2) / 2, 2) . "' y='" . ($yLine - 4) . "' text-anchor='middle' font-size='11' fill='#111'>{$wLabel}</text>";
            $tier++;
        }

        $svg[] = '</svg>';
        return implode("\n", $svg);
    }

    /**
     * ========================================================================
     * [GRAFIK PRATINJAU SVG LIVE WORKSPACE] — renderPreviewChart()
     * ========================================================================
     * Merender grafik koordinat berwarna bergaya Excel (grid X/Y, warna per
     * compound, garis Ga Total + nilai titik, lapisan Non-SS, & legenda).
     */
    public static function renderPreviewChart(array $result): string
    {
        if (!empty($result['errors']) || $result['total_width'] <= 0) return '';

        $pts          = $result['outer_pts'];
        $comps        = $result['components'];
        $nonSs        = $result['non_ss'] ?? null;
        $totalWidth   = $result['total_width'];
        $maxGaugeDisp = (float)($result['max_gauge_display'] ?? $result['max_gauge']);
        $maxY         = max(7.0, ceil($maxGaugeDisp + 1.5));

        // Susun daftar item legenda (nama compound + luas cm²)
        $legendItems = [];
        foreach ($comps as $idx => $c) {
            $legendItems[] = [
                'fill'   => !empty($c['is_top_pocket']) ? '#f8fafc' : SidewallEngine::FILL_COLORS[$idx % count(SidewallEngine::FILL_COLORS)],
                'stroke' => !empty($c['is_top_pocket']) ? '#dc2626' : SidewallEngine::LINE_COLORS[$idx % count(SidewallEngine::LINE_COLORS)],
                'label'  => ($c['name'] ?? '') . ' (' . number_format((float)$c['sec_area_cm2'], 3, '.', '') . ' cm²)',
            ];
        }
        if ($nonSs !== null) {
            $legendItems[] = [
                'fill'   => '#cbd5e1',
                'stroke' => '#1e3a8a',
                'label'  => $nonSs['name'] . ' (' . number_format((float)$nonSs['sec_area_cm2'], 3, '.', '') . ' cm²)',
            ];
        }

        // Hitung dimensi kanvas menyesuaikan jumlah baris legenda (4 kolom per baris)
        $legendRows = max(1, (int)ceil(count($legendItems) / 4));
        $w          = 920;
        $padL       = 46;
        $padR       = 22;
        $padT       = 30;
        $plotH      = 222;
        $padB       = 38 + ($legendRows * 22);
        $h          = $padT + $plotH + $padB;
        $plotW      = $w - $padL - $padR;

        $tx = static fn(float $x): float => round($padL + ($x / $totalWidth) * $plotW, 2);
        $ty = static fn(float $y): float => round($padT + $plotH - ($y / $maxY) * $plotH, 2);

        $svg   = [];
        $svg[] = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $w . ' ' . $h . '" width="100%" style="display:block;background:#fff;font-family:Segoe UI,Arial,sans-serif;">';

        // 1. Grid Horizontal (Sumbu Y / GA)
        for ($y = 0; $y <= $maxY; $y++) {
            $py    = $ty((float)$y);
            $svg[] = "<line x1='{$padL}' y1='{$py}' x2='" . ($w - $padR) . "' y2='{$py}' stroke='#e2e8f0' stroke-width='1'/>";
            $svg[] = "<text x='" . ($padL - 8) . "' y='" . ($py + 4) . "' text-anchor='end' font-size='10' fill='#64748b'>{$y}</text>";
        }

        // 2. Grid Vertikal (Sumbu X / Lebar mm) & Garis Dasar Y=0
        $stepX = ($totalWidth > 200) ? 20 : 10;
        for ($x = 0; $x <= $totalWidth; $x += $stepX) {
            $px    = $tx((float)$x);
            $svg[] = "<line x1='{$px}' y1='{$padT}' x2='{$px}' y2='" . ($padT + $plotH) . "' stroke='#f1f5f9' stroke-width='1'/>";
            $svg[] = "<text x='{$px}' y='" . ($padT + $plotH + 15) . "' text-anchor='middle' font-size='10' fill='#64748b'>{$x}</text>";
        }
        $svg[] = "<line x1='{$padL}' y1='{$ty(0.0)}' x2='" . ($w - $padR) . "' y2='{$ty(0.0)}' stroke='#64748b' stroke-width='1.2'/>";

        // 3. Area Warna Compound Induk (latar belakang penuh)
        $outerPolyStr = self::buildOuterPolygon($pts, $totalWidth, $tx, $ty);
        foreach ($comps as $idx => $c) {
            if (!empty($c['is_main'])) {
                $fill  = SidewallEngine::FILL_COLORS[$idx % count(SidewallEngine::FILL_COLORS)];
                $svg[] = '<polygon points="' . $outerPolyStr . '" fill="' . $fill . '" fill-opacity="0.7" stroke="none"/>';
                break;
            }
        }

        // 4. Area Warna Compound Potongan Lainnya (BEC, RC, RC1, RC2, WSW)
        foreach ($comps as $idx => $c) {
            if (!empty($c['is_main']) || empty($c['top_pts'])) continue;
            $polyStr = self::buildBandPolygon($c['top_pts'], $c['bot_pts'], $tx, $ty);
            $fill    = !empty($c['is_top_pocket']) ? '#ffffff' : SidewallEngine::FILL_COLORS[$idx % count(SidewallEngine::FILL_COLORS)];
            $stroke  = !empty($c['is_top_pocket']) ? '#dc2626' : SidewallEngine::LINE_COLORS[$idx % count(SidewallEngine::LINE_COLORS)];
            $svg[]   = '<polygon points="' . $polyStr . '" fill="' . $fill . '" fill-opacity="0.9" stroke="' . $stroke . '" stroke-width="1.8"/>';
        }

        // 5. Kurva Garis Oranye Ga Total + Titik Marker + Label Angka GA
        $linePts = array_map(static fn($pt): string => $tx($pt['x']) . ',' . $ty($pt['y']), $pts);
        $svg[]   = '<polyline points="' . implode(' ', $linePts) . '" fill="none" stroke="#ea580c" stroke-width="2"/>';
        foreach ($pts as $pt) {
            $cx    = $tx($pt['x']);
            $cy    = $ty($pt['y']);
            $lbl   = number_format($pt['y'], 1, '.', '');
            $svg[] = "<circle cx='{$cx}' cy='{$cy}' r='3' fill='#ea580c'/>";
            $svg[] = "<text x='{$cx}' y='" . ($cy - 7) . "' text-anchor='middle' font-size='9.5' font-weight='600' fill='#9a3412'>{$lbl}</text>";
        }

        // 6. Lapisan Non-Staining Sheet di Atas Ga Total (jika aktif)
        if ($nonSs !== null && !empty($nonSs['top_pts'])) {
            $nsPolyStr = self::buildBandPolygon($nonSs['top_pts'], $nonSs['bot_pts'], $tx, $ty);
            $nsTopLine = array_map(static fn($p): string => $tx($p['x']) . ',' . $ty($p['y']), $nonSs['top_pts']);
            $svg[]     = '<polygon points="' . $nsPolyStr . '" fill="#94a3b8" fill-opacity="0.35" stroke="none"/>';
            $svg[]     = '<polyline points="' . implode(' ', $nsTopLine) . '" fill="none" stroke="#1e3a8a" stroke-width="2"/>';
            foreach ($nonSs['top_pts'] as $p) {
                $svg[] = "<circle cx='{$tx($p['x'])}' cy='{$ty($p['y'])}' r='2.8' fill='#1e3a8a'/>";
            }
        }

        // 7. Legenda Multi-Baris di Bagian Bawah Grafik
        $colW = floor($plotW / 4);
        foreach ($legendItems as $i => $item) {
            $col   = $i % 4;
            $row   = (int)floor($i / 4);
            $lx    = $padL + ($col * $colW);
            $ly    = $padT + $plotH + 40 + ($row * 22);
            $lbl   = htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8');
            $svg[] = "<rect x='{$lx}' y='" . ($ly - 10) . "' width='12' height='12' fill='{$item['fill']}' stroke='{$item['stroke']}' stroke-width='1.5'/>";
            $svg[] = "<text x='" . ($lx + 16) . "' y='{$ly}' font-size='11' fill='#1e293b'>{$lbl}</text>";
        }

        $svg[] = '</svg>';
        return implode("\n", $svg);
    }
}