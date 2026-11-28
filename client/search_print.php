<?php
/**
 * ============================================================================
 * YUHU PHOTOBOOTH - CLIENT PRINT VISUAL SEARCH (files.yuhu.co.id/client/)
 * ============================================================================
 * Menggunakan mesin pencocokan yang SAMA PERSIS dengan Bot WhatsApp (v5.0)
 * melalui scan/yuhu_matcher_core.php.
 * ============================================================================
 */

header('Content-Type: application/json; charset=utf-8');
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
@ini_set('memory_limit', '1024M');
@set_time_limit(90);

$startTime = microtime(true);

require_once '../config.php';
if (session_status() === PHP_SESSION_ACTIVE) {
    @session_write_close();
}
define('LUMABOOTH_SKIP_AUTOSYNC', true);
require_once __DIR__ . '/../lumabooth_sync.php';
require_once __DIR__ . '/../scan/yuhu_matcher_core.php';

// 1. Validasi Parameter Client Event
$raw_param = $_REQUEST['client'] ?? ($_REQUEST['c'] ?? '');
if (empty($raw_param) && !empty($_SERVER['HTTP_REFERER'])) {
    $ref_path = parse_url($_SERVER['HTTP_REFERER'], PHP_URL_PATH);
    if (preg_match('#/client/([^/?#]+)#i', $ref_path, $m)) {
        $raw_param = urldecode($m[1]);
    }
}
$client_name = trim(str_replace(['..', '/', '\\', "\0"], '', $raw_param));

if (empty($client_name)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Parameter event (client) harus diisi. Silahkan muat ulang halaman galeri.']);
    exit;
}

$photos_root = __DIR__ . '/photos';
$req_clean = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $client_name));

$db_client = null;
try {
    $stmt = $pdo->query("SELECT * FROM clients ORDER BY id DESC");
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $c_name = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $row['nama_client']));
        $c_slug = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $row['slug']));
        $c_folder = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', extractLumaboothFolderFromUrl($row['folder_foto_path'] ?? '')));
        if ($req_clean !== '' && ($c_name === $req_clean || $c_slug === $req_clean || ($c_folder !== '' && $c_folder === $req_clean))) {
            $db_client = $row;
            break;
        }
    }
} catch (Exception $e) {}

$resolved_folder = $client_name;
if (!is_dir($photos_root . '/' . $resolved_folder)) {
    $search_candidates = [$req_clean];
    if ($db_client) {
        $search_candidates[] = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $db_client['nama_client']));
        $f_hint = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', extractLumaboothFolderFromUrl($db_client['folder_foto_path'] ?? '')));
        if ($f_hint !== '') $search_candidates[] = $f_hint;
    }
    foreach (@scandir($photos_root) ?: [] as $dir) {
        if ($dir !== '.' && $dir !== '..' && is_dir($photos_root . '/' . $dir)) {
            $dir_clean = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $dir));
            if ($dir_clean !== '' && in_array($dir_clean, $search_candidates, true)) {
                $resolved_folder = $dir;
                break;
            }
        }
    }
}

$target_dir = $photos_root . '/' . $resolved_folder;
if (!is_dir($target_dir)) {
    http_response_code(404);
    echo json_encode(['success' => false, 'error' => "Folder event '$resolved_folder' tidak ditemukan."]);
    exit;
}

// Cek apakah fitur visual search diizinkan untuk event ini
$search_enabled = true;
$cfg_file = $target_dir . '/config.json';
if (file_exists($cfg_file)) {
    $cfg = @json_decode(@file_get_contents($cfg_file), true);
    if (isset($cfg['enable_visual_search'])) $search_enabled = (bool)$cfg['enable_visual_search'];
}
if ($search_enabled && $db_client && isset($db_client['enable_visual_search']) && (int)$db_client['enable_visual_search'] === 0) {
    $search_enabled = false;
}
if (!$search_enabled) {
    http_response_code(403);
    echo json_encode(['success' => false, 'match_found' => false, 'message' => 'Fitur pencarian foto cetak dinonaktifkan untuk event ini.']);
    exit;
}

// 2. Ambil Data Gambar yang Diunggah Tamu
$rawImageData = null;
if (!empty($_FILES['photo']['tmp_name']) && is_uploaded_file($_FILES['photo']['tmp_name'])) {
    $rawImageData = @file_get_contents($_FILES['photo']['tmp_name']);
} elseif (!empty($_POST['image_base64'])) {
    $base64 = $_POST['image_base64'];
    if (preg_match('/^data:image\/(\w+);base64,/', $base64)) {
        $base64 = substr($base64, strpos($base64, ',') + 1);
    }
    $rawImageData = @base64_decode($base64);
}

if (!$rawImageData || strlen($rawImageData) < 100) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Tidak ada foto yang diterima untuk dicocokkan. Silahkan ambil foto cetakan Anda.']);
    exit;
}

if (!extension_loaded('gd')) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Ekstensi PHP GD belum aktif di server.']);
    exit;
}

// 3. Muat Gambar Query Tamu & Tangani Orientasi EXIF
$queryImg = @imagecreatefromstring($rawImageData);
if (!$queryImg) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Format foto tidak valid atau rusak. Silahkan coba foto ulang.']);
    exit;
}

if (function_exists('exif_read_data')) {
    $exif = null;
    if (!empty($_FILES['photo']['tmp_name']) && file_exists($_FILES['photo']['tmp_name'])) {
        $exif = @exif_read_data($_FILES['photo']['tmp_name']);
    }
    if (!$exif && strlen($rawImageData) > 100) {
        $exif = @exif_read_data('data://image/jpeg;base64,' . base64_encode(substr($rawImageData, 0, 131072)));
    }
    if ($exif && !empty($exif['Orientation'])) {
        switch ((int)$exif['Orientation']) {
            case 3:
                $rotated = @imagerotate($queryImg, 180, 0);
                if ($rotated) { imagedestroy($queryImg); $queryImg = $rotated; }
                break;
            case 6:
                $rotated = @imagerotate($queryImg, -90, 0);
                if ($rotated) { imagedestroy($queryImg); $queryImg = $rotated; }
                break;
            case 8:
                $rotated = @imagerotate($queryImg, 90, 0);
                if ($rotated) { imagedestroy($queryImg); $queryImg = $rotated; }
                break;
        }
    }
}

// 4. Muat Indeks untuk Event Ini (dari Indeks Global atau Cache Lokal)
$printsDir = null;
foreach (['Prints', 'prints', 'Print', 'print', 'photos', 'Photos'] as $sub) {
    if (is_dir($target_dir . '/' . $sub)) {
        $printsDir = $target_dir . '/' . $sub;
        break;
    }
}
if (!$printsDir) $printsDir = $target_dir;

$eventIndex = [];
$indexCandidates = [
    '/home/yuht9976/public_html/wafiles.yuhu.co.id/photo_index.json',
    dirname(__DIR__, 2) . '/wafiles.yuhu.co.id/photo_index.json',
    '/tmp/yuhu_photo_index.json',
    __DIR__ . '/../scan/photo_index.json',
    $target_dir . '/.search_cache_v5.json'
];
foreach ($indexCandidates as $idxPath) {
    if (file_exists($idxPath) && filesize($idxPath) > 50) {
        $decoded = @json_decode(@file_get_contents($idxPath), true);
        if (!empty($decoded['photos'])) {
            foreach ($decoded['photos'] as $pPath => $item) {
                if (($item['f'] ?? '') === $resolved_folder) {
                    $eventIndex[$pPath] = $item;
                }
            }
            if (!empty($eventIndex)) break;
        }
    }
}

// Real-Time Delta Check untuk foto baru di event ini
$deltaAdded = 0;
foreach (@scandir($printsDir) ?: [] as $pf) {
    if ($pf === '.' || $pf === '..' || !preg_match('/\.(jpe?g|png|webp)$/i', $pf)) continue;
    $pPath = str_replace('\\', '/', $printsDir) . '/' . $pf;
    $fMtime = @filemtime($pPath) ?: 0;
    if (isset($eventIndex[$pPath]) && ($eventIndex[$pPath]['m'] ?? 0) === $fMtime && !empty($eventIndex[$pPath]['fg'])) {
        continue;
    }
    $img = yuhuLoadGdFast($pPath);
    if (!$img) continue;
    $w = imagesx($img); $h = imagesy($img);
    $inImg = @imagecrop($img, [
        'x' => (int)($w * 0.13), 'y' => (int)($h * 0.18),
        'width' => max(20, (int)($w * 0.74)), 'height' => max(20, (int)($h * 0.60))
    ]);
    $fg = yuhuPackFineGrid($img, 12, 16);
    $ig = $inImg ? yuhuPackFineGrid($inImg, 12, 12) : yuhuPackFineGrid($img, 12, 12);
    if ($inImg) imagedestroy($inImg);

    $sessionId = preg_match('/^(\d{8}_\d{6}_\d{3})/', $pf, $m) ? $m[1] :
        (preg_match('/^(\d{8}_\d{6})/', $pf, $m) ? $m[1] : preg_replace('/(_\d+x|\.[a-zA-Z0-9]+)$/i', '', $pf));

    $eventIndex[$pPath] = [
        'e'  => $resolved_folder,
        'f'  => $resolved_folder,
        'fn' => $pf,
        's'  => $sessionId,
        'v'  => null,
        'm'  => $fMtime,
        'ar' => round($w / max(1, $h), 3),
        'h'  => yuhuCalcDHash($img),
        'c'  => yuhuCalcColorSig($img),
        'sh' => ($h > $w) ? yuhuCalcStripDHash($img) : '',
        'sc' => ($h > $w) ? yuhuCalcStripColorSig($img) : [],
        'fg' => $fg,
        'ig' => $ig
    ];
    imagedestroy($img);
    $deltaAdded++;
}

if ($deltaAdded > 0) {
    @file_put_contents($target_dir . '/.search_cache_v5.json', json_encode([
        'updated_at' => time(),
        'photos' => $eventIndex
    ]));
}

if (empty($eventIndex)) {
    imagedestroy($queryImg);
    echo json_encode(['success' => true, 'match_found' => false, 'message' => 'Belum ada foto master cetakan yang diunggah pada galeri event ini.']);
    exit;
}

// 5. Jalankan Pencocokan Visual (Mesin Bot WhatsApp v5.0)
$matchRes = yuhuRunVisualMatch($queryImg, $eventIndex, $startTime);
$bestMatch = null;
$isHighMatch = false;
$isPossibleMatch = false;

if ($matchRes['match_found'] && $matchRes['best_match']) {
    $bm = $matchRes['best_match'];
    $item = $bm['item'];
    $pPathNorm = str_replace('\\', '/', $bm['path']);
    $dirNorm = rtrim(str_replace('\\', '/', $target_dir), '/') . '/';
    $relFile = (strpos($pPathNorm, $dirNorm) === 0) ? substr($pPathNorm, strlen($dirNorm)) : ('Prints/' . $item['fn']);
    $encodedClient = rawurlencode($resolved_folder);
    $encodedPath = implode('/', array_map('rawurlencode', explode('/', $relFile)));
    $baseId = $item['s'] ?: preg_replace('/(_\d+x|\.[a-zA-Z0-9]+)$/i', '', $item['fn']);

    $score = $bm['score'];
    $isHighMatch = ($score >= 60.0);
    $isPossibleMatch = ($score >= 45.0);

    $bestMatch = [
        'file'    => $relFile,
        'path'    => 'photos/' . $encodedClient . '/' . $encodedPath,
        'base_id' => $baseId,
        'score'   => $score
    ];
}

echo json_encode([
    'success'          => true,
    'match_found'      => ($bestMatch !== null),
    'confidence_level' => $isHighMatch ? 'high' : ($isPossibleMatch ? 'medium' : 'low'),
    'best_match'       => $bestMatch,
    'highest_score'    => $matchRes['highest_score'],
    'top_candidates'   => []
]);
exit;
