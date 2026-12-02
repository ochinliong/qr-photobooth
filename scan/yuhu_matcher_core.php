<?php
/**
 * ============================================================================
 * YUHU PHOTOBOOTH - CORE VISUAL MATCHER (SAMA PERSIS DENGAN MESIN BOT WHATSAPP)
 * ============================================================================
 * Engine v5.0 (9eab3c3):
 * 1. Multi-Scale, Shifted & Rotation-Invariant Crops (4x6 Portrait 2:3,
 *    6x4 Landscape 3:2 dalam foto HP berdiri 9:16, Strip 1:3 68%-100%,
 *    Auto-Crop Kertas Terang, Rotasi 0° / -90° / +90° / 180°).
 * 2. Stage 1: Pencarian RGB+Luminance ZNCC Menyeluruh (12x16 + 12x12 Inner People)
 *    + Filter Rasio Aspek Otomatis.
 * 3. Stage 2: Verifikasi High-Res Top 25 Kandidat (16x48 / 24x36 / 36x24)
 *    + 4-Quadrant Consistency + Skin-Tone Spatial Map + Pose Atas/Bawah
 *    + Fine Tilt (-2.5°, 0°, +2.5°).
 * ============================================================================
 */

function yuhuLoadGdFast($path) {
    if (!file_exists($path)) return null;
    @set_time_limit(0);
    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    if ($ext === 'jpg' || $ext === 'jpeg') {
        $img = @imagecreatefromjpeg($path);
        if ($img) return $img;
    } elseif ($ext === 'png') {
        $img = @imagecreatefrompng($path);
        if ($img) return $img;
    } elseif ($ext === 'webp') {
        $img = @imagecreatefromwebp($path);
        if ($img) return $img;
    }
    $raw = @file_get_contents($path);
    if (!$raw) return null;
    return @imagecreatefromstring($raw);
}

function yuhuCalcDHash($img, $gw = 9, $gh = 8) {
    $thumb = imagecreatetruecolor($gw, $gh);
    imagecopyresized($thumb, $img, 0, 0, 0, 0, $gw, $gh, imagesx($img), imagesy($img));
    $hash = '';
    for ($y = 0; $y < $gh; $y++) {
        for ($x = 0; $x < $gw - 1; $x++) {
            $rgb1 = imagecolorat($thumb, $x, $y);
            $rgb2 = imagecolorat($thumb, $x + 1, $y);
            $lum1 = ((($rgb1 >> 16) & 0xFF) * 299 + (($rgb1 >> 8) & 0xFF) * 587 + ($rgb1 & 0xFF) * 114) / 1000;
            $lum2 = ((($rgb2 >> 16) & 0xFF) * 299 + (($rgb2 >> 8) & 0xFF) * 587 + ($rgb2 & 0xFF) * 114) / 1000;
            $hash .= ($lum1 > $lum2) ? '1' : '0';
        }
    }
    imagedestroy($thumb);
    return $hash;
}

function yuhuCalcStripDHash($img) {
    return yuhuCalcDHash($img, 9, 24);
}

function yuhuHammingDistance($h1, $h2) {
    $dist = 0;
    $len = min(strlen($h1), strlen($h2));
    for ($i = 0; $i < $len; $i++) {
        if ($h1[$i] !== $h2[$i]) $dist++;
    }
    return $dist;
}

function yuhuCalcColorSig($img, $gw = 6, $gh = 8) {
    $thumb = imagecreatetruecolor($gw, $gh);
    imagecopyresized($thumb, $img, 0, 0, 0, 0, $gw, $gh, imagesx($img), imagesy($img));
    $sig = [];
    $sum = 0;
    for ($y = 0; $y < $gh; $y++) {
        for ($x = 0; $x < $gw; $x++) {
            $rgb = imagecolorat($thumb, $x, $y);
            $r = ($rgb >> 16) & 0xFF;
            $g = ($rgb >> 8) & 0xFF;
            $b = $rgb & 0xFF;
            $lum = (int)round(($r + $g + $b) / 3);
            $sig[] = $lum;
            $sum += $lum;
        }
    }
    imagedestroy($thumb);
    $count = count($sig);
    $mean = $count > 0 ? (int)round($sum / $count) : 0;
    $norm = [];
    foreach ($sig as $v) $norm[] = $v - $mean;
    return $norm;
}

function yuhuCalcStripColorSig($img) {
    return yuhuCalcColorSig($img, 6, 24);
}

function yuhuCompareSigs($s1, $s2) {
    if (empty($s1) || empty($s2) || count($s1) !== count($s2)) return 999;
    $diff = 0;
    $n = count($s1);
    for ($i = 0; $i < $n; $i++) $diff += abs($s1[$i] - $s2[$i]);
    return $diff / $n;
}

function yuhuExtractFineGrid($img, $gw, $gh) {
    $thumb = imagecreatetruecolor($gw, $gh);
    imagecopyresampled($thumb, $img, 0, 0, 0, 0, $gw, $gh, imagesx($img), imagesy($img));
    $L = []; $C1 = []; $C2 = [];
    for ($y = 0; $y < $gh; $y++) {
        for ($x = 0; $x < $gw; $x++) {
            $rgb = imagecolorat($thumb, $x, $y);
            $r = ($rgb >> 16) & 0xFF;
            $g = ($rgb >> 8) & 0xFF;
            $b = $rgb & 0xFF;
            $L[]  = 0.299 * $r + 0.587 * $g + 0.114 * $b;
            $C1[] = (float)($r - $g);
            $C2[] = (float)($g - $b);
        }
    }
    imagedestroy($thumb);

    $G = array_fill(0, $gw * $gh, 0.0);
    for ($y = 0; $y < $gh; $y++) {
        $row = $y * $gw;
        for ($x = 0; $x < $gw; $x++) {
            $idx = $row + $x;
            $gx = ($x + 1 < $gw) ? abs($L[$idx + 1] - $L[$idx]) : 0.0;
            $gy = ($y + 1 < $gh) ? abs($L[$idx + $gw] - $L[$idx]) : 0.0;
            $G[$idx] = $gx + $gy;
        }
    }
    return ['L' => $L, 'C1' => $C1, 'C2' => $C2, 'G' => $G];
}

function yuhuCalcZNCC($a, $b, $gw, $gh, $dx = 0, $dy = 0) {
    $xStart = max(0, -$dx);
    $xEnd   = min($gw, $gw - $dx);
    $yStart = max(0, -$dy);
    $yEnd   = min($gh, $gh - $dy);

    $n = 0; $sumA = 0.0; $sumB = 0.0;
    for ($y = $yStart; $y < $yEnd; $y++) {
        $rowA = $y * $gw;
        $rowB = ($y + $dy) * $gw + $dx;
        for ($x = $xStart; $x < $xEnd; $x++) {
            $sumA += $a[$rowA + $x];
            $sumB += $b[$rowB + $x];
            $n++;
        }
    }
    if ($n < 16) return 0.0;
    $meanA = $sumA / $n;
    $meanB = $sumB / $n;

    $num = 0.0; $varA = 0.0; $varB = 0.0;
    for ($y = $yStart; $y < $yEnd; $y++) {
        $rowA = $y * $gw;
        $rowB = ($y + $dy) * $gw + $dx;
        for ($x = $xStart; $x < $xEnd; $x++) {
            $da = $a[$rowA + $x] - $meanA;
            $db = $b[$rowB + $x] - $meanB;
            $num  += $da * $db;
            $varA += $da * $da;
            $varB += $db * $db;
        }
    }
    $den = sqrt($varA * $varB);
    return ($den > 1e-6) ? ($num / $den) : 0.0;
}

function yuhuCompareFineGrids($qGrid, $pGrid, $gw, $gh) {
    $shifts = [[0, 0], [-1, 0], [1, 0], [0, -1], [0, 1], [-2, 0], [2, 0], [0, -2], [0, 2]];
    $best = 0.0;
    foreach ($shifts as $sh) {
        $dx = $sh[0]; $dy = $sh[1];
        $zL  = yuhuCalcZNCC($qGrid['L'],  $pGrid['L'],  $gw, $gh, $dx, $dy);
        $zC1 = yuhuCalcZNCC($qGrid['C1'], $pGrid['C1'], $gw, $gh, $dx, $dy);
        $zC2 = yuhuCalcZNCC($qGrid['C2'], $pGrid['C2'], $gw, $gh, $dx, $dy);
        $zG  = yuhuCalcZNCC($qGrid['G'],  $pGrid['G'],  $gw, $gh, $dx, $dy);
        $score = (0.60 * max(0.0, $zL) + 0.30 * max(0.0, 0.5 * ($zC1 + $zC2)) + 0.10 * max(0.0, $zG)) * 100.0;
        if ($score > $best) $best = $score;
    }
    return $best;
}

function yuhuCompareHighResTexture($qGrid, $pGrid, $gw, $gh) {
    $shifts = [[0,0],[-2,0],[2,0],[0,-2],[0,2],[-1,-1],[1,1],[-1,1],[1,-1],[-3,0],[3,0],[0,-3],[0,3]];
    $bestScore = 0.0;
    $bestEdge = 0.0;
    foreach ($shifts as $sh) {
        $dx = $sh[0]; $dy = $sh[1];
        $zL  = yuhuCalcZNCC($qGrid['L'],  $pGrid['L'],  $gw, $gh, $dx, $dy);
        $zC1 = yuhuCalcZNCC($qGrid['C1'], $pGrid['C1'], $gw, $gh, $dx, $dy);
        $zC2 = yuhuCalcZNCC($qGrid['C2'], $pGrid['C2'], $gw, $gh, $dx, $dy);
        $zG  = yuhuCalcZNCC($qGrid['G'],  $pGrid['G'],  $gw, $gh, $dx, $dy);

        $edgePct = max(0.0, $zG) * 100.0;
        $score = (0.35 * max(0.0, $zL) + 0.25 * max(0.0, 0.5 * ($zC1 + $zC2)) + 0.40 * max(0.0, $zG)) * 100.0;
        if ($score > $bestScore) {
            $bestScore = $score;
            $bestEdge = $edgePct;
        }
    }
    return ['score' => $bestScore, 'edge' => $bestEdge];
}

function yuhuPackFineGrid($img, $gw, $gh) {
    $thumb = imagecreatetruecolor($gw, $gh);
    imagecopyresampled($thumb, $img, 0, 0, 0, 0, $gw, $gh, imagesx($img), imagesy($img));
    $bytes = '';
    for ($y = 0; $y < $gh; $y++) {
        for ($x = 0; $x < $gw; $x++) {
            $rgb = imagecolorat($thumb, $x, $y);
            $r = ($rgb >> 16) & 0xFF;
            $g = ($rgb >> 8) & 0xFF;
            $b = $rgb & 0xFF;
            $lum = max(0, min(255, (int)round(0.299 * $r + 0.587 * $g + 0.114 * $b)));
            $c1  = max(0, min(255, (int)round(($r - $g + 255) * 0.5)));
            $c2  = max(0, min(255, (int)round(($g - $b + 255) * 0.5)));
            $bytes .= chr($lum) . chr($c1) . chr($c2);
        }
    }
    imagedestroy($thumb);
    return base64_encode($bytes);
}

function yuhuUnpackFineGrid($b64) {
    $raw = base64_decode($b64);
    if (!$raw) return null;
    $len = strlen($raw);
    $n = (int)($len / 3);
    $L = []; $C1 = []; $C2 = [];
    for ($i = 0; $i < $n; $i++) {
        $off = $i * 3;
        $L[]  = (float)ord($raw[$off]);
        $C1[] = (float)ord($raw[$off + 1]);
        $C2[] = (float)ord($raw[$off + 2]);
    }
    return ['L' => $L, 'C1' => $C1, 'C2' => $C2];
}

function yuhuFastPackedZNCC($q, $p) {
    $n = count($q['L']);
    if ($n === 0 || count($p['L']) !== $n) return 0.0;

    $sQL = 0.0; $sPL = 0.0; $sQC1 = 0.0; $sPC1 = 0.0; $sQC2 = 0.0; $sPC2 = 0.0;
    for ($i = 0; $i < $n; $i++) {
        $sQL  += $q['L'][$i];  $sPL  += $p['L'][$i];
        $sQC1 += $q['C1'][$i]; $sPC1 += $p['C1'][$i];
        $sQC2 += $q['C2'][$i]; $sPC2 += $p['C2'][$i];
    }
    $mQL = $sQL / $n; $mPL = $sPL / $n;
    $mQC1 = $sQC1 / $n; $mPC1 = $sPC1 / $n;
    $mQC2 = $sQC2 / $n; $mPC2 = $sPC2 / $n;

    $nL = 0.0; $vQL = 0.0; $vPL = 0.0;
    $nC1 = 0.0; $vQC1 = 0.0; $vPC1 = 0.0;
    $nC2 = 0.0; $vQC2 = 0.0; $vPC2 = 0.0;

    for ($i = 0; $i < $n; $i++) {
        $dql = $q['L'][$i] - $mQL;   $dpl = $p['L'][$i] - $mPL;
        $nL += $dql * $dpl; $vQL += $dql * $dql; $vPL += $dpl * $dpl;

        $dqc1 = $q['C1'][$i] - $mQC1; $dpc1 = $p['C1'][$i] - $mPC1;
        $nC1 += $dqc1 * $dpc1; $vQC1 += $dqc1 * $dqc1; $vPC1 += $dpc1 * $dpc1;

        $dqc2 = $q['C2'][$i] - $mQC2; $dpc2 = $p['C2'][$i] - $mPC2;
        $nC2 += $dqc2 * $dpc2; $vQC2 += $dqc2 * $dqc2; $vPC2 += $dpc2 * $dpc2;
    }

    $zL  = ($vQL > 1e-5 && $vPL > 1e-5) ? ($nL / sqrt($vQL * $vPL)) : 0.0;
    $zC1 = ($vQC1 > 1e-5 && $vPC1 > 1e-5) ? ($nC1 / sqrt($vQC1 * $vPC1)) : 0.0;
    $zC2 = ($vQC2 > 1e-5 && $vPC2 > 1e-5) ? ($nC2 / sqrt($vQC2 * $vPC2)) : 0.0;

    return (0.65 * max(0.0, $zL) + 0.35 * max(0.0, 0.5 * ($zC1 + $zC2))) * 100.0;
}

function yuhuCalcQuadrantScore($qGrid, $pGrid) {
    $gw = 24;
    $quads = [[0, 0, 12, 12], [12, 0, 12, 12], [0, 12, 12, 12], [12, 12, 12, 12]];
    $scores = [];
    foreach ($quads as $qd) {
        $qx = $qd[0]; $qy = $qd[1]; $qw = $qd[2]; $qh = $qd[3];
        $subQL = []; $subPL = []; $subQC1 = []; $subPC1 = []; $subQC2 = []; $subPC2 = [];
        for ($y = $qy; $y < $qy + $qh; $y++) {
            $row = $y * $gw;
            for ($x = $qx; $x < $qx + $qw; $x++) {
                $idx = $row + $x;
                $subQL[] = $qGrid['L'][$idx];   $subPL[] = $pGrid['L'][$idx];
                $subQC1[] = $qGrid['C1'][$idx]; $subPC1[] = $pGrid['C1'][$idx];
                $subQC2[] = $qGrid['C2'][$idx]; $subPC2[] = $pGrid['C2'][$idx];
            }
        }
        $scores[] = yuhuFastPackedZNCC(
            ['L' => $subQL, 'C1' => $subQC1, 'C2' => $subQC2],
            ['L' => $subPL, 'C1' => $subPC1, 'C2' => $subPC2]
        );
    }
    rsort($scores);
    return ($scores[0] + $scores[1] + $scores[2]) / 3.0;
}

function yuhuCalcSkinSpatialScore($qGrid, $pGrid) {
    $n = count($qGrid['L']);
    if ($n === 0 || count($pGrid['L']) !== $n) return 0.0;
    $sQ = []; $sP = [];
    for ($i = 0; $i < $n; $i++) {
        $qSkin = ($qGrid['C1'][$i] > 8 && $qGrid['C2'][$i] > 2 && $qGrid['L'][$i] > 65 && $qGrid['L'][$i] < 240)
            ? min(100.0, $qGrid['C1'][$i] * 2.0 + $qGrid['C2'][$i]) : 0.0;
        $pSkin = ($pGrid['C1'][$i] > 8 && $pGrid['C2'][$i] > 2 && $pGrid['L'][$i] > 65 && $pGrid['L'][$i] < 240)
            ? min(100.0, $pGrid['C1'][$i] * 2.0 + $pGrid['C2'][$i]) : 0.0;
        $sQ[] = $qSkin;
        $sP[] = $pSkin;
    }
    $mQ = array_sum($sQ) / $n;
    $mP = array_sum($sP) / $n;
    $num = 0.0; $vQ = 0.0; $vP = 0.0;
    for ($i = 0; $i < $n; $i++) {
        $dq = $sQ[$i] - $mQ; $dp = $sP[$i] - $mP;
        $num += $dq * $dp; $vQ += $dq * $dq; $vP += $dp * $dp;
    }
    $den = sqrt($vQ * $vP);
    return ($den > 1e-5) ? max(0.0, ($num / $den) * 100.0) : 0.0;
}

function yuhuCalcHalfPoseMinScore($qGrid, $pGrid) {
    $gw = 24; $gh = 24;
    $halves = [[0, 12], [12, 24]];
    $bestMin = 0.0;
    for ($dy = -2; $dy <= 2; $dy++) {
        for ($dx = -2; $dx <= 2; $dx++) {
            $scores = [];
            foreach ($halves as $hr) {
                $subQL = []; $subPL = []; $subQC1 = []; $subPC1 = []; $subQC2 = []; $subPC2 = [];
                for ($y = $hr[0]; $y < $hr[1]; $y++) {
                    $qy = $y + $dy;
                    if ($qy < 0 || $qy >= $gh) continue;
                    $pRow = $y * $gw;
                    $qRow = $qy * $gw;
                    for ($x = 0; $x < $gw; $x++) {
                        $qx = $x + $dx;
                        if ($qx < 0 || $qx >= $gw) continue;
                        $pIdx = $pRow + $x;
                        $qIdx = $qRow + $qx;
                        $subQL[] = $qGrid['L'][$qIdx];   $subPL[] = $pGrid['L'][$pIdx];
                        $subQC1[] = $qGrid['C1'][$qIdx]; $subPC1[] = $pGrid['C1'][$pIdx];
                        $subQC2[] = $qGrid['C2'][$qIdx]; $subPC2[] = $pGrid['C2'][$pIdx];
                    }
                }
                $scores[] = (count($subQL) >= 16) ? yuhuFastPackedZNCC(
                    ['L' => $subQL, 'C1' => $subQC1, 'C2' => $subQC2],
                    ['L' => $subPL, 'C1' => $subPC1, 'C2' => $subPC2]
                ) : 0.0;
            }
            $m = min($scores[0], $scores[1]);
            if ($m > $bestMin) $bestMin = $m;
        }
    }
    return $bestMin;
}

function yuhuDetectBrightPaperCrop($img) {
    $w = imagesx($img); $h = imagesy($img);
    $sw = 64; $sh = 64;
    $t = imagecreatetruecolor($sw, $sh);
    imagecopyresampled($t, $img, 0, 0, 0, 0, $sw, $sh, $w, $h);

    $borderLums = [];
    for ($x = 0; $x < $sw; $x++) {
        foreach ([0, $sh - 1] as $y) {
            $rgb = imagecolorat($t, $x, $y);
            $borderLums[] = ((($rgb >> 16) & 0xFF) + (($rgb >> 8) & 0xFF) + ($rgb & 0xFF)) / 3.0;
        }
    }
    for ($y = 1; $y < $sh - 1; $y++) {
        foreach ([0, $sw - 1] as $x) {
            $rgb = imagecolorat($t, $x, $y);
            $borderLums[] = ((($rgb >> 16) & 0xFF) + (($rgb >> 8) & 0xFF) + ($rgb & 0xFF)) / 3.0;
        }
    }
    sort($borderLums);
    $borderMed = $borderLums[(int)(count($borderLums) / 2)];
    $thresh = min(210, $borderMed + 30);

    $minX = $sw; $maxX = -1; $minY = $sh; $maxY = -1;
    $brightCount = 0;
    for ($y = 0; $y < $sh; $y++) {
        for ($x = 0; $x < $sw; $x++) {
            $rgb = imagecolorat($t, $x, $y);
            $lum = ((($rgb >> 16) & 0xFF) + (($rgb >> 8) & 0xFF) + ($rgb & 0xFF)) / 3.0;
            if ($lum >= $thresh) {
                $brightCount++;
                if ($x < $minX) $minX = $x;
                if ($x > $maxX) $maxX = $x;
                if ($y < $minY) $minY = $y;
                if ($y > $maxY) $maxY = $y;
            }
        }
    }
    imagedestroy($t);

    if ($brightCount < 40 || $maxX <= $minX || $maxY <= $minY) return null;
    $bw = ($maxX - $minX + 1) / $sw;
    $bh = ($maxY - $minY + 1) / $sh;
    if ($bw < 0.15 || $bh < 0.25 || ($bw > 0.92 && $bh > 0.92)) return null;

    $cx = (int)(($minX / $sw) * $w);
    $cy = (int)(($minY / $sh) * $h);
    $cw = (int)($bw * $w);
    $ch = (int)($bh * $h);
    if ($cw < 30 || $ch < 30) return null;

    return @imagecrop($img, ['x' => max(0, $cx), 'y' => max(0, $cy), 'width' => min($w - $cx, $cw), 'height' => min($h - $cy, $ch)]);
}

function yuhuGenerateQueryVariations($queryImg) {
    $qw0 = imagesx($queryImg);
    $qh0 = imagesy($queryImg);
    if ($qw0 > 800 || $qh0 > 800) {
        $scale = 800.0 / max($qw0, $qh0);
        $nw = max(60, (int)round($qw0 * $scale));
        $nh = max(60, (int)round($qh0 * $scale));
        $resizedQ = imagecreatetruecolor($nw, $nh);
        imagecopyresampled($resizedQ, $queryImg, 0, 0, 0, 0, $nw, $nh, $qw0, $qh0);
        imagedestroy($queryImg);
        $queryImg = $resizedQ;
    }

    $rawCrops = [$queryImg];

    $paperCrop = yuhuDetectBrightPaperCrop($queryImg);
    if ($paperCrop) {
        $rawCrops[] = $paperCrop;
        $pw = imagesx($paperCrop); $ph = imagesy($paperCrop);
        if ($pw > $ph) {
            $pRot = @imagerotate($paperCrop, -90, 0);
            if ($pRot) $rawCrops[] = $pRot;
            $pRot2 = @imagerotate($paperCrop, 90, 0);
            if ($pRot2) $rawCrops[] = $pRot2;
        }
    }

    $addCropsForOrient = function($src) use (&$rawCrops) {
        $w = imagesx($src);
        $h = imagesy($src);

        foreach ([0.85, 0.70] as $sc) {
            $iw = (int)($w * $sc); $ih = (int)($h * $sc);
            if ($iw > 40 && $ih > 40) {
                $ci = @imagecrop($src, ['x' => (int)(($w - $iw) / 2), 'y' => (int)(($h - $ih) / 2), 'width' => $iw, 'height' => $ih]);
                if ($ci) $rawCrops[] = $ci;
            }
        }

        if ($h > $w) {
            $cardWindows = [
                [0.04, 0.13, 0.92, 0.78],
                [0.06, 0.15, 0.88, 0.76],
                [0.08, 0.16, 0.84, 0.70],
                [0.10, 0.19, 0.80, 0.66],
                [0.06, 0.13, 0.88, 0.72],
                [0.13, 0.21, 0.74, 0.60],
                [0.03, 0.34, 0.94, 0.35],
                [0.06, 0.36, 0.88, 0.33],
                [0.02, 0.30, 0.96, 0.38],
                [0.04, 0.27, 0.92, 0.35],
                [0.04, 0.40, 0.92, 0.35],
            ];
            foreach ($cardWindows as $cw) {
                $rx = (int)($w * $cw[0]); $ry = (int)($h * $cw[1]);
                $rw = (int)($w * $cw[2]); $rh = (int)($h * $cw[3]);
                if ($rw > 40 && $rh > 40) {
                    $cc = @imagecrop($src, ['x' => $rx, 'y' => $ry, 'width' => $rw, 'height' => $rh]);
                    if ($cc) $rawCrops[] = $cc;
                }
            }

            $stripSpecs = [
                [0.90, [0.50], 'center'],
                [0.80, [0.43, 0.50, 0.57], 'both'],
                [0.72, [0.44, 0.52, 0.60], 'both'],
                [0.65, [0.46, 0.54], 'up']
            ];
            foreach ($stripSpecs as $sp) {
                $hFrac = $sp[0]; $xPositions = $sp[1]; $yMode = $sp[2];
                $sh = (int)($h * $hFrac);
                $sw = (int)($sh / 3.0);
                if ($sw >= $w || $sw <= 30 || $sh <= 60) continue;
                $yCentered = (int)(($h - $sh) / 2);
                $yUp = (int)($h * (($hFrac >= 0.78) ? 0.085 : (($hFrac >= 0.70) ? 0.105 : 0.145)));
                $yOffsets = ($yMode === 'center') ? [$yCentered] : (($yMode === 'up') ? [$yUp, $yCentered] : [$yCentered, $yUp]);
                $yOffsets = array_unique($yOffsets);
                foreach ($yOffsets as $yOff) {
                    foreach ($xPositions as $xf) {
                        $xOff = (int)(($w - $sw) * $xf);
                        $cs = @imagecrop($src, ['x' => max(0, $xOff), 'y' => max(0, $yOff), 'width' => $sw, 'height' => $sh]);
                        if ($cs) $rawCrops[] = $cs;
                    }
                }
            }
        } else {
            $sw = (int)($h / 3.0);
            if ($sw < $w && $sw > 30) {
                $cs = @imagecrop($src, ['x' => (int)(($w - $sw) / 2), 'y' => 0, 'width' => $sw, 'height' => $h]);
                if ($cs) $rawCrops[] = $cs;
            }
        }
    };

    $addCropsForOrient($queryImg);

    foreach ([-90, 90, 180] as $angle) {
        $rot = @imagerotate($queryImg, $angle, 0);
        if ($rot) {
            $rawCrops[] = $rot;
            $rw = imagesx($rot); $rh = imagesy($rot);
            if ($angle !== 180 && $rh > $rw) {
                foreach ([0.30, 0.50, 0.70] as $xf) {
                    $sw = (int)($rh / 3.0);
                    if ($sw < $rw && $sw > 30) {
                        $xOff = (int)(($rw - $sw) * $xf);
                        $cs = @imagecrop($rot, ['x' => max(0, $xOff), 'y' => 0, 'width' => $sw, 'height' => $rh]);
                        if ($cs) $rawCrops[] = $cs;
                    }
                }
            } elseif ($angle === 180 && $rh > $rw) {
                $sw = (int)($rh / 3.0);
                if ($sw < $rw && $sw > 30) {
                    $cs = @imagecrop($rot, ['x' => (int)(($rw - $sw) / 2), 'y' => 0, 'width' => $sw, 'height' => $rh]);
                    if ($cs) $rawCrops[] = $cs;
                }
            }
        }
    }

    $variations = [];
    foreach ($rawCrops as $c) {
        $cw = imagesx($c);
        $ch = imagesy($c);
        $isVertical = ($ch > $cw);

        $fgVec = yuhuUnpackFineGrid(yuhuPackFineGrid($c, 12, 16));
        $cIn = @imagecrop($c, [
            'x' => (int)($cw * 0.13), 'y' => (int)($ch * 0.18),
            'width' => max(20, (int)($cw * 0.74)), 'height' => max(20, (int)($ch * 0.60))
        ]);
        $igVec = $cIn ? yuhuUnpackFineGrid(yuhuPackFineGrid($cIn, 12, 12)) : yuhuUnpackFineGrid(yuhuPackFineGrid($c, 12, 12));
        if ($cIn) imagedestroy($cIn);

        $variations[] = [
            'gd'          => $c,
            'ar'          => round($cw / max(1, $ch), 3),
            'is_vertical' => $isVertical,
            'dhash'       => yuhuCalcDHash($c),
            'color'       => yuhuCalcColorSig($c),
            'strip_dhash' => $isVertical ? yuhuCalcStripDHash($c) : '',
            'strip_color' => $isVertical ? yuhuCalcStripColorSig($c) : [],
            'fg_vec'      => $fgVec,
            'ig_vec'      => $igVec
        ];
    }
    return $variations;
}

/**
 * Jalankan pencarian dua tahap (Stage 1 Global ZNCC + Stage 2 High-Res Verification)
 */
function yuhuRunVisualMatch($queryImg, $photoIndex, $startTime) {
    $queryVars = yuhuGenerateQueryVariations($queryImg);

    $candidates = [];
    foreach ($photoIndex as $pPath => $item) {
        $pFg = !empty($item['fg']) ? yuhuUnpackFineGrid($item['fg']) : null;
        $pIg = !empty($item['ig']) ? yuhuUnpackFineGrid($item['ig']) : null;
        $pHash = $item['h'] ?? '';
        $pColor = $item['c'] ?? [];
        $pStripHash = $item['sh'] ?? '';
        $pStripColor = $item['sc'] ?? [];

        $pAr = (float)($item['ar'] ?? 0);
        $varScores = [];
        $maxSim = 0.0;

        foreach ($queryVars as $vIdx => $qVar) {
            $qAr = (float)($qVar['ar'] ?? 0);
            if ($pAr > 0 && $qAr > 0) {
                if ($qAr > 1.25 && $pAr < 0.85) continue;
                if ($qAr < 0.48 && $pAr > 0.85) continue;
            }
            $vSim = 0.0;

            if ($pFg && $pIg && !empty($qVar['fg_vec']) && !empty($qVar['ig_vec'])) {
                $fgSim = yuhuFastPackedZNCC($qVar['fg_vec'], $pFg);
                $igSim = yuhuFastPackedZNCC($qVar['ig_vec'], $pIg);
                $vSim = (0.40 * $fgSim) + (0.60 * $igSim);
            } else {
                if (!empty($pStripHash) && !empty($qVar['strip_dhash'])) {
                    $hDist = yuhuHammingDistance($qVar['strip_dhash'], $pStripHash);
                    $cDist = yuhuCompareSigs($qVar['strip_color'], $pStripColor);
                    $hashScore = max(0, 100 - ($hDist / 192) * 200);
                    $colorScore = max(0, 100 - ($cDist / 40) * 100);
                    $sim = ($hashScore * 0.70) + ($colorScore * 0.30);
                    if ($sim > $vSim) $vSim = $sim;
                }
                $hDistStd = yuhuHammingDistance($qVar['dhash'], $pHash);
                $cDistStd = yuhuCompareSigs($qVar['color'], $pColor);
                $hashScoreStd = max(0, 100 - ($hDistStd / 64) * 200);
                $colorScoreStd = max(0, 100 - ($cDistStd / 40) * 100);
                $simStd = ($hashScoreStd * 0.70) + ($colorScoreStd * 0.30);
                if ($simStd > $vSim) $vSim = $simStd;
            }

            $varScores[$vIdx] = $vSim;
            if ($vSim > $maxSim) $maxSim = $vSim;
        }

        if ($maxSim > 15.0) {
            arsort($varScores);
            $topVarIndices = array_slice(array_keys($varScores), 0, 3);
            $candidates[] = [
                'path' => $pPath,
                'item' => $item,
                'stage1_score' => $maxSim,
                'top_vars' => $topVarIndices
            ];
        }
    }

    usort($candidates, function($a, $b) {
        return $b['stage1_score'] <=> $a['stage1_score'];
    });

    $topCandidates = array_slice($candidates, 0, 60);

    $bestMatch = null;
    $bestScore = 0.0;
    $bestCoreSim = 0.0;
    $bestHalfMin = 0.0;
    $bestEdgeSim = 0.0;
    $STAGE2_THRESHOLD = 52.0;
    $MIN_CORE_PEOPLE_SCORE = 48.0;
    $MIN_HALF_POSE_SCORE = 42.0;
    $MIN_EDGE_TEXTURE_SCORE = 26.0;
    $qFineCache = [];
    $qInnerCache = [];
    $qCoreCache = [];
    $qHiResCache = [];

    foreach ($topCandidates as $cand) {
        $pPath = $cand['path'];
        if (!file_exists($pPath)) continue;
        if ((microtime(true) - $startTime) > 55.0) break;

        $pImg = yuhuLoadGdFast($pPath);
        if (!$pImg) continue;

        $pw = imagesx($pImg);
        $ph = imagesy($pImg);

        if ($ph > $pw * 1.8) {
            $gw = 16; $gh = 48;
        } elseif ($ph > $pw * 1.1) {
            $gw = 24; $gh = 36;
        } else {
            $gw = 36; $gh = 24;
        }

        $pFine = yuhuExtractFineGrid($pImg, $gw, $gh);
        $pInnerImg = @imagecrop($pImg, [
            'x' => (int)($pw * 0.13), 'y' => (int)($ph * 0.18),
            'width' => max(24, (int)($pw * 0.74)), 'height' => max(24, (int)($ph * 0.60))
        ]);
        $pInnerFine = $pInnerImg ? yuhuExtractFineGrid($pInnerImg, 24, 24) : null;
        if ($pInnerImg) imagedestroy($pInnerImg);

        $pCoreImg = @imagecrop($pImg, [
            'x' => (int)($pw * 0.26), 'y' => (int)($ph * 0.22),
            'width' => max(16, (int)($pw * 0.48)), 'height' => max(24, (int)($ph * 0.52))
        ]);
        $pCoreFine = $pCoreImg ? yuhuExtractFineGrid($pCoreImg, 16, 24) : null;
        $pHiResFine = $pCoreImg ? yuhuExtractFineGrid($pCoreImg, 40, 56) : null;
        if ($pCoreImg) imagedestroy($pCoreImg);

        imagedestroy($pImg);

        $maxFineSim = 0.0;
        $maxCoreForCand = 0.0;
        $maxHalfMinForCand = 0.0;
        $maxEdgeForCand = 0.0;
        $varsToTest = array_unique(array_merge($cand['top_vars'], [0, 1]));

        foreach ($varsToTest as $vIdx) {
            if (!isset($queryVars[$vIdx]['gd'])) continue;
            $baseGd = $queryVars[$vIdx]['gd'];
            $tiltAngles = ($vIdx === $cand['top_vars'][0]) ? [0.0, -2.5, 2.5] : [0.0];

            foreach ($tiltAngles as $tAngle) {
                $qGd = ($tAngle === 0.0) ? $baseGd : @imagerotate($baseGd, $tAngle, 0);
                if (!$qGd) continue;

                $cacheKey = "{$gw}x{$gh}_{$vIdx}_{$tAngle}";
                if (!isset($qFineCache[$cacheKey])) {
                    $qFineCache[$cacheKey] = yuhuExtractFineGrid($qGd, $gw, $gh);
                }
                $fullSim = yuhuCompareFineGrids($qFineCache[$cacheKey], $pFine, $gw, $gh);

                $combinedSim = $fullSim;
                $coreSim = $fullSim;
                $halfMin = $fullSim;
                $edgeSim = 50.0;
                if ($pInnerFine) {
                    $inKey = "{$vIdx}_{$tAngle}";
                    if (!isset($qInnerCache[$inKey])) {
                        $qw = imagesx($qGd); $qh = imagesy($qGd);
                        $qIn = @imagecrop($qGd, [
                            'x' => (int)($qw * 0.13), 'y' => (int)($qh * 0.18),
                            'width' => max(24, (int)($qw * 0.74)), 'height' => max(24, (int)($qh * 0.60))
                        ]);
                        $qInnerCache[$inKey] = $qIn ? yuhuExtractFineGrid($qIn, 24, 24) : null;
                        if ($qIn) imagedestroy($qIn);

                        $qCo = @imagecrop($qGd, [
                            'x' => (int)($qw * 0.26), 'y' => (int)($qh * 0.22),
                            'width' => max(16, (int)($qw * 0.48)), 'height' => max(24, (int)($qh * 0.52))
                        ]);
                        $qCoreCache[$inKey] = $qCo ? yuhuExtractFineGrid($qCo, 16, 24) : null;
                        $qHiResCache[$inKey] = $qCo ? yuhuExtractFineGrid($qCo, 40, 56) : null;
                        if ($qCo) imagedestroy($qCo);
                    }
                    if ($qInnerCache[$inKey]) {
                        $innerSim = yuhuCompareFineGrids($qInnerCache[$inKey], $pInnerFine, 24, 24);
                        $skinSim  = yuhuCalcSkinSpatialScore($qInnerCache[$inKey], $pInnerFine);
                        $halfMin  = yuhuCalcHalfPoseMinScore($qInnerCache[$inKey], $pInnerFine);
                        $coreSim  = ($pCoreFine && !empty($qCoreCache[$inKey])) ? yuhuCompareFineGrids($qCoreCache[$inKey], $pCoreFine, 16, 24) : $innerSim;
                        $hiRes    = ($pHiResFine && !empty($qHiResCache[$inKey])) ? yuhuCompareHighResTexture($qHiResCache[$inKey], $pHiResFine, 40, 56) : ['score' => $coreSim, 'edge' => 50.0];
                        $edgeSim  = $hiRes['edge'];
                        $combinedSim = (0.10 * $fullSim) + (0.20 * $innerSim) + (0.45 * $coreSim) + (0.15 * $skinSim) + (0.10 * $halfMin);
                    }
                }

                if ($tAngle !== 0.0) @imagedestroy($qGd);
                if ($combinedSim > $maxFineSim) {
                    $maxFineSim = $combinedSim;
                    $maxCoreForCand = $coreSim;
                    $maxHalfMinForCand = $halfMin;
                    $maxEdgeForCand = $edgeSim;
                }
            }
        }

        if ($maxFineSim > $bestScore) {
            $bestScore = $maxFineSim;
            $bestCoreSim = $maxCoreForCand;
            $bestHalfMin = $maxHalfMinForCand;
            $bestEdgeSim = $maxEdgeForCand;
            $bestMatch = [
                'path' => $pPath,
                'item' => $cand['item'],
                'score' => round($maxFineSim, 1),
                'core_score' => round($maxCoreForCand, 1),
                'edge_score' => round($maxEdgeForCand, 1),
                'half_min' => round($maxHalfMinForCand, 1),
                'stage1_score' => round($cand['stage1_score'], 1)
            ];
        }
    }

    foreach ($queryVars as $qv) {
        if (isset($qv['gd'])) @imagedestroy($qv['gd']);
    }

    $edgeGuardPass = ($bestScore >= 64.0 || $bestCoreSim >= 68.0 || $bestEdgeSim >= $MIN_EDGE_TEXTURE_SCORE);
    $isValid = ($bestMatch !== null && $bestScore >= $STAGE2_THRESHOLD && $bestCoreSim >= $MIN_CORE_PEOPLE_SCORE && $bestHalfMin >= $MIN_HALF_POSE_SCORE && $edgeGuardPass);
    return [
        'match_found' => $isValid,
        'best_match'  => $isValid ? $bestMatch : null,
        'highest_score' => round($bestScore, 1)
    ];
}
