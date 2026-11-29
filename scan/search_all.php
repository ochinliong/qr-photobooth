<?php
/**
 * ============================================================================
 * YUHU PHOTOBOOTH - GLOBAL VISUAL SEARCH ENGINE (files.yuhu.co.id/scan/)
 * ============================================================================
 * Menggunakan mesin pencocokan yang SAMA PERSIS dengan Bot WhatsApp (v5.0):
 * 1. Multi-Scale, Shifted & Rotation-Invariant Crops (4x6 Portrait 2:3,
 *    6x4 Landscape 3:2 dalam foto HP berdiri 9:16, Strip 1:3, Auto-Crop,
 *    Rotasi 0° / -90° / +90° / 180°).
 * 2. Memanfaatkan Indeks Global bersama (wafiles.yuhu.co.id/photo_index.json
 *    & scan/photo_index.json) + Real-Time Delta Check untuk foto terbaru.
 * 3. Stage 1 RGB+Luminance ZNCC Menyeluruh + Stage 2 High-Res Verification
 *    (4-Kuadran, Skin-Tone Spatial Map, Pose Atas/Bawah, Fine Tilt).
 * 4. Hormati pengaturan On/Off per event & Privasi 100% (hanya 1 sesi).
 * ============================================================================
 */

header('Content-Type: application/json; charset=utf-8');
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
@ini_set('memory_limit', '1024M');
@set_time_limit(120);

$startTime = microtime(true);

require_once __DIR__ . '/../config.php';
if (session_status() === PHP_SESSION_ACTIVE) {
    @session_write_close();
}
define('LUMABOOTH_SKIP_AUTOSYNC', true);
require_once __DIR__ . '/../lumabooth_sync.php';
require_once __DIR__ . '/yuhu_matcher_core.php';

$app_base_url = rtrim($base_url ?? 'https://files.yuhu.co.id', '/');

// 1. Ambil Data Gambar yang Diunggah Tamu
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
    echo json_encode([
        'success' => false,
        'error' => 'Tidak ada foto yang diterima untuk dipindai. Silahkan ambil foto cetakan Anda.'
    ]);
    exit;
}

if (!extension_loaded('gd')) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Ekstensi PHP GD belum aktif di server.'
    ]);
    exit;
}

// 2. Muat Gambar Query Tamu ke GD Resource & Tangani Orientasi EXIF
$queryImg = @imagecreatefromstring($rawImageData);
if (!$queryImg) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => 'Format foto tidak valid atau rusak. Silahkan coba foto ulang.'
    ]);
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

// 3. Kumpulkan Event Aktif (Sesuai Database & Pengaturan On/Off)
$photos_root = realpath(__DIR__ . '/../client/photos') ?: (__DIR__ . '/../client/photos');
$db_clients_map = [];
try {
    $stmt = $pdo->query("SELECT * FROM clients ORDER BY id DESC");
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $c_name = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $row['nama_client'] ?? ''));
        $c_slug = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $row['slug'] ?? ''));
        $c_folder = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', extractLumaboothFolderFromUrl($row['folder_foto_path'] ?? '')));
        if ($c_name !== '') $db_clients_map[$c_name] = $row;
        if ($c_slug !== '') $db_clients_map[$c_slug] = $row;
        if ($c_folder !== '') $db_clients_map[$c_folder] = $row;
    }
} catch (Exception $e) {}

$scoped_param = trim($_POST['event'] ?? ($_GET['event'] ?? ($_POST['client'] ?? ($_GET['client'] ?? ''))));
$scoped_param = str_replace(['..', '/', '\\', "\0"], '', $scoped_param);
$scoped_clean = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $scoped_param));

$all_events = [];
$matched_scoped_dir = null;

function buildEventMeta($d, $photos_root, $db_clients_map, $app_base_url) {
    $d_clean = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $d));
    $db_info = $db_clients_map[$d_clean] ?? null;

    $is_enabled = true;
    if ($db_info && isset($db_info['enable_visual_search']) && (int)$db_info['enable_visual_search'] === 0) {
        $is_enabled = false;
    }
    $cfg_path = $photos_root . '/' . $d . '/config.json';
    $cfg = [];
    if (file_exists($cfg_path)) {
        $cfg = @json_decode(@file_get_contents($cfg_path), true) ?: [];
        if (isset($cfg['enable_visual_search'])) {
            $is_enabled = (bool)$cfg['enable_visual_search'];
        }
    }
    if (!$is_enabled) return null;

    $event_title = $db_info ? $db_info['nama_client'] : str_replace('_', ' ', $d);
    if (!empty($cfg['title'])) $event_title = $cfg['title'];
    $event_location = ($db_info && !empty(trim($db_info['lokasi'] ?? '')) && trim($db_info['lokasi']) !== '-') ? trim($db_info['lokasi']) : '';
    $event_date = '';
    if ($db_info && !empty($db_info['tanggal_event']) && $db_info['tanggal_event'] !== '0000-00-00') {
        $tgl_obj = strtotime($db_info['tanggal_event']);
        $bulan_indo = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
        $event_date = date('d', $tgl_obj) . ' ' . $bulan_indo[(int)date('m', $tgl_obj) - 1] . ' ' . date('Y', $tgl_obj);
    }

    $dirPath = $photos_root . '/' . $d;
    $printsDir = null;
    foreach (['Prints', 'prints', 'Print', 'print', 'photos', 'Photos'] as $sub) {
        if (is_dir($dirPath . '/' . $sub)) {
            $printsDir = $dirPath . '/' . $sub;
            break;
        }
    }
    if (!$printsDir) $printsDir = $dirPath;

    return [
        'folder' => $d,
        'title' => $event_title,
        'location' => $event_location,
        'date' => $event_date,
        'url' => $app_base_url . '/client/' . rawurlencode($d),
        'dir_path' => $dirPath,
        'prints_dir' => $printsDir
    ];
}

if ($scoped_clean !== '') {
    if (is_dir($photos_root . '/' . $scoped_param)) {
        $matched_scoped_dir = $scoped_param;
    } else {
        $db_match = $db_clients_map[$scoped_clean] ?? null;
        $candidates = [$scoped_clean];
        if ($db_match) {
            $candidates[] = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $db_match['nama_client']));
            $f_hint = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', extractLumaboothFolderFromUrl($db_match['folder_foto_path'] ?? '')));
            if ($f_hint !== '') $candidates[] = $f_hint;
        }
        foreach (@scandir($photos_root) ?: [] as $d) {
            if ($d === '.' || $d === '..' || !is_dir($photos_root . '/' . $d)) continue;
            $d_c = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $d));
            if (in_array($d_c, $candidates, true)) {
                $matched_scoped_dir = $d;
                break;
            }
        }
    }

    if (!$matched_scoped_dir || !is_dir($photos_root . '/' . $matched_scoped_dir)) {
        imagedestroy($queryImg);
        echo json_encode(['success' => false, 'match_found' => false, 'message' => 'Folder galeri acara tidak ditemukan di server.']);
        exit;
    }

    $evMeta = buildEventMeta($matched_scoped_dir, $photos_root, $db_clients_map, $app_base_url);
    if (!$evMeta) {
        imagedestroy($queryImg);
        echo json_encode(['success' => false, 'match_found' => false, 'message' => 'Fitur pencarian foto cetak dinonaktifkan untuk acara ini.']);
        exit;
    }
    $all_events[$matched_scoped_dir] = $evMeta;
} else {
    foreach (@scandir($photos_root) ?: [] as $d) {
        if ($d === '.' || $d === '..' || !is_dir($photos_root . '/' . $d)) continue;
        $evMeta = buildEventMeta($d, $photos_root, $db_clients_map, $app_base_url);
        if ($evMeta) $all_events[$d] = $evMeta;
    }
}

// 4. Muat Indeks Global Bersama (dari Bot WhatsApp atau Cache Lokal) + Real-Time Delta Check
$indexCandidates = [
    '/home/yuht9976/public_html/wafiles.yuhu.co.id/photo_index.json',
    dirname(__DIR__, 2) . '/wafiles.yuhu.co.id/photo_index.json',
    '/tmp/yuhu_photo_index.json',
    __DIR__ . '/photo_index.json'
];

$globalIndex = [];
foreach ($indexCandidates as $idxPath) {
    if (file_exists($idxPath) && filesize($idxPath) > 100) {
        $decoded = @json_decode(@file_get_contents($idxPath), true);
        if (!empty($decoded['photos'])) {
            $globalIndex = $decoded['photos'];
            break;
        }
    }
}

// Filter indeks agar hanya mencakup acara yang aktif (dan hormati scoped_event)
$activeIndex = [];
$pathToEvent = [];
foreach ($all_events as $folder => $ev) {
    $dirNorm = rtrim(str_replace('\\', '/', $ev['dir_path']), '/') . '/';
    $pathToEvent[$folder] = $ev;
}

foreach ($globalIndex as $pPath => $item) {
    $f = $item['f'] ?? '';
    if ($f !== '' && isset($all_events[$f])) {
        $activeIndex[$pPath] = $item;
    }
}

// Real-Time Delta Check: Urutkan dari acara & file PALING BARU agar acara hari ini (live) selalu terindeks dulu
$eventsSorted = $all_events;
uasort($eventsSorted, function($a, $b) {
    return (@filemtime($b['prints_dir']) ?: 0) <=> (@filemtime($a['prints_dir']) ?: 0);
});
$deltaAdded = 0;
$deltaBudget = 25.0;
foreach ($eventsSorted as $folder => $ev) {
    $pDir = $ev['prints_dir'];
    if (!is_dir($pDir)) continue;
    $pFiles = @scandir($pDir) ?: [];
    rsort($pFiles);
    foreach ($pFiles as $pf) {
        if ($pf === '.' || $pf === '..' || !preg_match('/\.(jpe?g|png|webp)$/i', $pf)) continue;
        $pPath = str_replace('\\', '/', $pDir) . '/' . $pf;
        $fMtime = @filemtime($pPath) ?: 0;

        if (isset($activeIndex[$pPath]) && ($activeIndex[$pPath]['m'] ?? 0) === $fMtime && !empty($activeIndex[$pPath]['fg'])) {
            continue;
        }
        if ((microtime(true) - $startTime) > $deltaBudget) break 2;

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

        $entry = [
            'e'  => $ev['title'],
            'f'  => $folder,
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

        $activeIndex[$pPath] = $entry;
        $globalIndex[$pPath] = $entry;
        $deltaAdded++;
    }
}

if ($deltaAdded > 0) {
    @file_put_contents(__DIR__ . '/photo_index.json', json_encode([
        'updated_at' => time(),
        'total_photos' => count($globalIndex),
        'photos' => $globalIndex
    ]));
}

if (empty($activeIndex)) {
    imagedestroy($queryImg);
    echo json_encode([
        'success' => true,
        'match_found' => false,
        'message' => 'Belum ada foto cetakan di server yang siap dipindai.',
        'scoped_event' => $matched_scoped_dir,
        'total_events_searched' => count($all_events),
        'total_photos_searched' => 0
    ]);
    exit;
}

// Helper untuk mengumpulkan seluruh file (Foto Cetak, Video, Foto Satuan) HANYA untuk sesi ini
function collectSessionMedia($dirPath, $baseId, $app_base_url, $folderName) {
    $encodedFolder = rawurlencode($folderName);
    $mediaList = [];
    if (!is_dir($dirPath) || empty($baseId)) return $mediaList;

    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dirPath, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );

    foreach ($it as $item) {
        if ($item->isFile()) {
            $fname = $item->getFilename();
            if (strpos($fname, $baseId) !== false && strpos($fname, '.part_') === false && strpos($fname, 'thumb') === false) {
                $ext = strtolower($item->getExtension());
                $rel_lower = strtolower($item->getPathname());
                if (strpos($rel_lower, 'animated') !== false && in_array($ext, ['jpg', 'jpeg', 'png'])) continue;

                if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'mp4', 'mov', 'webm', 'gif'])) {
                    $rel = str_replace('\\', '/', substr($item->getPathname(), strlen($dirPath) + 1));
                    $encodedPath = implode('/', array_map('rawurlencode', explode('/', $rel)));
                    $url = $app_base_url . '/client/photos/' . $encodedFolder . '/' . $encodedPath;
                    $isVid = in_array($ext, ['mp4', 'mov', 'webm']);
                    $isPrint = (strpos(strtolower($rel), 'prints/') !== false || strpos(strtolower($rel), 'print') !== false);

                    $label = 'Foto Satuan';
                    if ($isPrint) $label = 'Foto Cetak (Strip)';
                    elseif ($isVid) $label = 'Video Animasi';
                    elseif (strpos(strtolower($rel), 'animated/') !== false) $label = 'Animasi GIF';

                    $mediaList[] = [
                        'folder' => $folderName,
                        'file' => $rel,
                        'name' => $fname,
                        'url' => $url,
                        'is_video' => $isVid,
                        'is_print' => $isPrint,
                        'label' => $label,
                        'ext' => $ext
                    ];
                }
            }
        }
    }

    $hasHdVideo = false;
    foreach ($mediaList as $m) {
        if (!empty($m['is_video'])) { $hasHdVideo = true; break; }
    }
    if ($hasHdVideo) {
        $mediaList = array_values(array_filter($mediaList, function($m) { return ($m['ext'] ?? '') !== 'gif'; }));
    }

    $has1x = false;
    foreach ($mediaList as $m) {
        if (preg_match('/_1x\.(jpg|jpeg|png)$/i', $m['name'])) { $has1x = true; break; }
    }
    if ($has1x) {
        $mediaList = array_values(array_filter($mediaList, function($m) { return !preg_match('/_2x\.(jpg|jpeg|png)$/i', $m['name']); }));
    }

    usort($mediaList, function($a, $b) {
        $priorityA = $a['is_print'] ? 1 : ($a['is_video'] ? 2 : 3);
        $priorityB = $b['is_print'] ? 1 : ($b['is_video'] ? 2 : 3);
        return $priorityA <=> $priorityB;
    });

    return $mediaList;
}

// 5. Jalankan Pencocokan Visual (Mesin Bot WhatsApp v5.0)
$matchRes = yuhuRunVisualMatch($queryImg, $activeIndex, $startTime);
$bestMatch = null;
$isHighMatch = false;
$isPossibleMatch = false;

if ($matchRes['match_found'] && $matchRes['best_match']) {
    $bm = $matchRes['best_match'];
    $item = $bm['item'];
    $evFolder = $item['f'];
    $ev = $all_events[$evFolder] ?? null;

    if ($ev) {
        $pPathNorm = str_replace('\\', '/', $bm['path']);
        $dirNorm = rtrim(str_replace('\\', '/', $ev['dir_path']), '/') . '/';
        $relFile = (strpos($pPathNorm, $dirNorm) === 0) ? substr($pPathNorm, strlen($dirNorm)) : ('Prints/' . $item['fn']);
        $encodedClient = rawurlencode($evFolder);
        $encodedPath = implode('/', array_map('rawurlencode', explode('/', $relFile)));
        $fullPhotoUrl = $app_base_url . '/client/photos/' . $encodedClient . '/' . $encodedPath;

        $baseId = $item['s'] ?: preg_replace('/(_\d+x|\.[a-zA-Z0-9]+)$/i', '', $item['fn']);
        $score = $bm['score'];
        $isHighMatch = ($score >= 60.0);
        $isPossibleMatch = ($score >= 45.0);

        $bestMatch = [
            'event_title'    => $ev['title'],
            'event_folder'   => $evFolder,
            'event_location' => $ev['location'],
            'event_date'     => $ev['date'],
            'file'           => $relFile,
            'photo_url'      => $fullPhotoUrl,
            'base_id'        => $baseId,
            'score'          => $score,
            'session_files'  => collectSessionMedia($ev['dir_path'], $baseId, $app_base_url, $evFolder)
        ];
    }
}

echo json_encode([
    'success'               => true,
    'match_found'           => ($bestMatch !== null),
    'confidence_level'      => $isHighMatch ? 'high' : ($isPossibleMatch ? 'medium' : 'low'),
    'best_match'            => $bestMatch,
    'highest_score'         => $matchRes['highest_score'],
    'top_candidates'        => [],
    'scoped_event'          => $matched_scoped_dir,
    'total_events_searched' => count($all_events),
    'total_photos_searched' => count($activeIndex)
]);
exit;
