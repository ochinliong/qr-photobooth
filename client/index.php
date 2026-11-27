<?php
require_once '../config.php';
if (session_status() === PHP_SESSION_ACTIVE) {
    @session_write_close();
}
define('LUMABOOTH_SKIP_AUTOSYNC', true);
require_once __DIR__ . '/../lumabooth_sync.php';

// Dukung parameter ?client= (standar LumaBooth Cloud) maupun ?c= (standar Portal)
$raw_param = $_GET['client'] ?? ($_GET['c'] ?? '');
$client_name = trim(str_replace(['..', '/', '\\', "\0"], '', $raw_param));

if (empty($client_name)) {
    header("Location: https://www.yuhu.co.id");
    exit;
}

// Cari kecocokan dengan Database Portal (clients) untuk mengambil judul/lokasi/jadwal resmi jika ada
$db_client = null;
$req_clean = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $client_name));
try {
    $stmt = $pdo->prepare("SELECT * FROM clients WHERE slug = ? OR nama_client = ? LIMIT 1");
    $stmt->execute([$client_name, $client_name]);
    $db_client = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

    if (!$db_client) {
        $stmt_all = $pdo->query("SELECT * FROM clients ORDER BY id DESC LIMIT 100");
        foreach ($stmt_all->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $c_name = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $row['nama_client']));
            $c_slug = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $row['slug']));
            $c_folder = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', extractLumaboothFolderFromUrl($row['folder_foto_path'] ?? '')));
            if ($req_clean !== '' && ($c_name === $req_clean || $c_slug === $req_clean || ($c_folder !== '' && $c_folder === $req_clean))) {
                $db_client = $row;
                break;
            }
        }
    }
} catch (Exception $e) {}

// Pencarian cerdas (Fuzzy Matching) pada direktori photos/
$photos_root = __DIR__ . '/photos';
if (!is_dir($photos_root)) {
    @mkdir($photos_root, 0777, true);
}

$resolved_folder = $client_name;
if (!is_dir($photos_root . '/' . $resolved_folder)) {
    // Coba cocokkan dengan nama_client / folder_foto_path dari DB jika tadi dipanggil pakai slug
    $search_candidates = [$req_clean];
    if ($db_client) {
        $search_candidates[] = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $db_client['nama_client']));
        $f_hint = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', extractLumaboothFolderFromUrl($db_client['folder_foto_path'] ?? '')));
        if ($f_hint !== '') $search_candidates[] = $f_hint;
    }
    $dirs = @scandir($photos_root) ?: [];
    foreach ($dirs as $dir) {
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

// Verifikasi apakah event terdaftar (ada di database clients ATAU memiliki folder foto di photos/)
$event_exists = ($db_client !== null) || is_dir($target_dir);

if (!$event_exists) {
    if (isset($_GET['ajax']) && $_GET['ajax'] === '1') {
        http_response_code(404);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'session_count' => 0,
            'total_files' => 0,
            'zip_total_files' => 0,
            'zip_total_mb' => 0,
            'sessions' => [],
            'error' => 'event_not_found',
            'message' => 'Tautan acara tidak terdaftar atau link salah.'
        ]);
        exit;
    }

    http_response_code(404);
    $app_base_url = rtrim($base_url ?? 'https://files.yuhu.co.id', '/');

    // Cari saran nama acara serupa jika ada kemungkinan salah ketik / typo
    $similar_events = [];
    try {
        $stmt_all = $pdo->query("SELECT nama_client, slug, tanggal_event FROM clients ORDER BY id DESC LIMIT 60");
        foreach ($stmt_all->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $c_clean = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $row['nama_client']));
            if ($c_clean === '') continue;

            $sim = 0;
            similar_text($req_clean, $c_clean, $sim);
            $lev = (strlen($req_clean) <= 255 && strlen($c_clean) <= 255) ? levenshtein($req_clean, $c_clean) : 99;

            if ($sim >= 55 || $lev <= 3 || (strlen($req_clean) >= 4 && (strpos($c_clean, $req_clean) !== false || strpos($req_clean, $c_clean) !== false))) {
                $year = (!empty($row['tanggal_event']) && $row['tanggal_event'] !== '0000-00-00') ? date('Y', strtotime($row['tanggal_event'])) : '';
                $clean_name = preg_replace('/\s+/', '', $row['nama_client']);
                $url = $year ? ($app_base_url . '/' . $year . '/' . $clean_name) : ($app_base_url . '/client/' . rawurlencode($row['nama_client']));
                $similar_events[$row['nama_client']] = $url;
            }
        }
    } catch (Exception $e) {}

    if (is_dir($photos_root)) {
        foreach (@scandir($photos_root) ?: [] as $d) {
            if ($d !== '.' && $d !== '..' && is_dir($photos_root . '/' . $d)) {
                $d_clean = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $d));
                if ($d_clean === '') continue;
                $sim = 0;
                similar_text($req_clean, $d_clean, $sim);
                $lev = (strlen($req_clean) <= 255 && strlen($d_clean) <= 255) ? levenshtein($req_clean, $d_clean) : 99;
                if ($sim >= 55 || $lev <= 3 || (strlen($req_clean) >= 4 && (strpos($d_clean, $req_clean) !== false || strpos($req_clean, $d_clean) !== false))) {
                    $d_title = str_replace('_', ' ', $d);
                    if (!isset($similar_events[$d_title])) {
                        $similar_events[$d_title] = $app_base_url . '/client/' . rawurlencode($d);
                    }
                }
            }
        }
    }

    $similar_events = array_slice($similar_events, 0, 3, true);

    include __DIR__ . '/not_found_view.php';
    exit;
}

// Membaca Judul Custom & Pengaturan Visibility (Jika ada di config.json atau Database)
$display_title = $db_client ? $db_client['nama_client'] : str_replace('_', ' ', $resolved_folder);
$display_subtitle = "Terima kasih telah merayakan bersama kami!";
if ($db_client && !empty(trim($db_client['lokasi'] ?? '')) && trim($db_client['lokasi']) !== '-') {
    $display_subtitle = trim($db_client['lokasi']);
}
$display_keterangan = ($db_client && !empty(trim($db_client['keterangan'] ?? ''))) ? trim($db_client['keterangan']) : '';
$display_tab_title = "Galeri - " . $display_title;
$visible_folders = ['Prints', 'Animated'];
$hidden_files = [];
$pinned_sessions = [];
$is_vip_mode = isset($_GET['vip']) && $_GET['vip'] === '1';
$is_admin_or_op = (!empty($_SESSION['admin_id']) || !empty($_SESSION['operator_logged_in']));
$is_single_view_param = !empty($_GET['single_file']) ? trim($_GET['single_file']) : (!empty($_GET['file']) ? trim($_GET['file']) : '');

$enable_visual_search = true;
if ($db_client && isset($db_client['enable_visual_search'])) {
    $enable_visual_search = ((int)$db_client['enable_visual_search'] === 1);
}

$config_path = $target_dir . '/config.json';
if (file_exists($config_path)) {
    $json = json_decode(file_get_contents($config_path), true);
    if (!empty($json['title'])) {
        $display_title = $json['title'];
        $display_tab_title = "Galeri - " . $display_title;
    }
    if (!empty(trim($json['subtitle'] ?? ''))) {
        $display_subtitle = $json['subtitle'];
    }
    if (!empty(trim($json['tab_title'] ?? ''))) {
        $display_tab_title = trim($json['tab_title']);
    }
    if (isset($json['visible_folders']) && is_array($json['visible_folders'])) {
        $visible_folders = $json['visible_folders'];
    }
    if (isset($json['hidden_files']) && is_array($json['hidden_files'])) {
        $hidden_files = $json['hidden_files'];
    }
    if (isset($json['pinned_sessions']) && is_array($json['pinned_sessions'])) {
        $pinned_sessions = $json['pinned_sessions'];
    }
    if (isset($json['enable_visual_search'])) {
        $enable_visual_search = (bool)$json['enable_visual_search'];
    }
}

// Cek Penguncian Galeri setelah Acara Selesai (Fitur Kerahasiaan File)
// Default: Tidak terkunci (0) agar tidak mengganggu operasional live event
$lock_setting = isset($db_client['lock_after_event']) ? (int)$db_client['lock_after_event'] : 0;
$is_event_locked = false;
if ($lock_setting === 1 && $db_client && !empty($db_client['tanggal_event']) && !empty($db_client['jam_selesai'])) {
    try {
        $tz = new DateTimeZone('Asia/Jakarta');
        $now_dt = new DateTime('now', $tz);
        $end_dt = new DateTime($db_client['tanggal_event'] . ' ' . $db_client['jam_selesai'], $tz);
        if (!empty($db_client['jam_mulai'])) {
            $start_dt = new DateTime($db_client['tanggal_event'] . ' ' . $db_client['jam_mulai'], $tz);
            if ($end_dt < $start_dt) {
                $end_dt->modify('+1 day');
            }
        }
        // Beri kelonggaran waktu (grace period) 12 jam setelah jam acara selesai sebelum galeri dikunci
        $end_dt->modify('+12 hours');
        if ($now_dt > $end_dt) {
            $is_event_locked = true;
        }
    } catch (Exception $e) {}
}

// Tamu umum tidak dapat mengakses galeri jika acara sudah selesai (kecuali VIP atau link single-file dari operator)
if ($is_event_locked && !$is_vip_mode && !$is_admin_or_op && empty($is_single_view_param)) {
    if (isset($_GET['ajax']) && $_GET['ajax'] === '1') {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'session_count' => 0,
            'total_files' => 0,
            'zip_total_files' => 0,
            'zip_total_mb' => 0,
            'sessions' => [],
            'error' => 'gallery_locked',
            'message' => 'Akses galeri umum telah selesai.'
        ]);
        exit;
    }
    include __DIR__ . '/locked_view.php';
    exit;
}

// Endpoint AJAX: Toggle Pin Foto Favorit (Khusus Pengantin VIP / Admin)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'toggle_pin') {
    header('Content-Type: application/json; charset=utf-8');
    if (!$is_vip_mode && !$is_admin_or_op) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Akses ditolak. Fitur pin favorit khusus Pengantin (VIP).']);
        exit;
    }
    $sess_id = trim($_POST['session_id'] ?? '');
    if ($sess_id === '') {
        echo json_encode(['success' => false, 'error' => 'ID sesi tidak valid']);
        exit;
    }
    $cfg = file_exists($config_path) ? (@json_decode(file_get_contents($config_path), true) ?: []) : [];
    $cur_pinned = $cfg['pinned_sessions'] ?? [];
    if (!is_array($cur_pinned)) $cur_pinned = [];

    $pos = array_search($sess_id, $cur_pinned);
    $now_pinned = false;
    if ($pos !== false) {
        array_splice($cur_pinned, $pos, 1);
        $now_pinned = false;
    } else {
        $cur_pinned[] = $sess_id;
        $now_pinned = true;
    }
    $cfg['pinned_sessions'] = array_values(array_unique($cur_pinned));
    @file_put_contents($config_path, json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    @unlink($target_dir . '/.cache_sessions.json');
    @touch($target_dir . '/.last_updated');

    echo json_encode([
        'success' => true,
        'session_id' => $sess_id,
        'is_pinned' => $now_pinned,
        'pinned_sessions' => $cfg['pinned_sessions']
    ]);
    exit;
}

// Cache Cepat Galeri: Jika belum ada perubahan file di disk, gunakan cache JSON instan (<0.1ms)
$cache_file = $target_dir . '/.cache_sessions.json';
$last_upd_file = $target_dir . '/.last_updated';
$last_upd_time = file_exists($last_upd_file) ? (int)@filemtime($last_upd_file) : 0;
$cfg_time = file_exists($config_path) ? (int)@filemtime($config_path) : 0;
if ($cfg_time > $last_upd_time) $last_upd_time = $cfg_time;
$use_cache = false;
$files_data = [];
$zip_total_files = 0;
$zip_total_bytes = 0;
$sessions = [];

if (file_exists($cache_file) && @filemtime($cache_file) >= $last_upd_time && empty($is_single_view_param)) {
    $cached = @json_decode(@file_get_contents($cache_file), true);
    if ($cached && isset($cached['sessions']) && is_array($cached['sessions'])) {
        $sessions = $cached['sessions'];
        $files_data = $cached['files_data'] ?? [];
        $zip_total_files = $cached['zip_total_files'] ?? count($files_data);
        $zip_total_mb = $cached['zip_total_mb'] ?? 0;
        $use_cache = true;
    }
}

if (!$use_cache) {
    // Membaca file rekursif dari photos/{EventName}/{Prints,Animated,Singles,...}
    clearstatcache(true);
    if (is_dir($target_dir)) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($target_dir));
        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $fname_only = $file->getFilename();
                if (
                    strpos($fname_only, '.part_') !== false ||
                    strpos($fname_only, '.cache_') === 0 ||
                    strpos($fname_only, '.tmp_zip_') === 0 ||
                    $fname_only === 'config.json' ||
                    $fname_only === '.deleted_by_admin' ||
                    substr($fname_only, -5) === '.lock'
                ) {
                    continue;
                }

                $ext = strtolower($file->getExtension());
                if (in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'mp4', 'mov', 'webm'])) {
                    $path = str_replace('\\', '/', $file->getPathname());
                    $target_norm = str_replace('\\', '/', $target_dir);
                    $rel_path = ltrim( substr($path, strlen($target_norm)), '/' );

                    $parts = explode('/', $rel_path);
                    $parent_folder = count($parts) > 1 ? $parts[0] : '';

                    // Aturan khusus dslrBooth / LumaBooth:
                    // 1. Abaikan folder 'thumb', 'settings', dan 'templates'
                    $rel_path_lower = strtolower($rel_path);
                    if (strpos($rel_path_lower, 'thumb') !== false ||
                        strpos($rel_path_lower, 'settings') !== false ||
                        strpos($rel_path_lower, 'template') !== false) {
                        continue;
                    }

                    // 2. Di folder Animated, abaikan file JPG thumbnail pendamping MP4
                    if (strtolower($parent_folder) === 'animated' && in_array($ext, ['jpg', 'jpeg', 'png'])) {
                        continue;
                    }

                    // 3. Sembunyikan file jika masuk daftar hidden_files
                    if (in_array($rel_path, $hidden_files)) {
                        continue;
                    }

                    $f_size = @$file->getSize() ?: 0;
                    if ($f_size > 0) {
                        $zip_total_files++;
                        $zip_total_bytes += $f_size;
                    }

                    if ($parent_folder === '' || in_array($parent_folder, $visible_folders)) {
                        $encoded_client = rawurlencode($resolved_folder);
                        $encoded_rel_path = implode('/', array_map('rawurlencode', explode('/', $rel_path)));
                        $files_data[] = [
                            'file' => $rel_path,
                            'path' => 'photos/' . $encoded_client . '/' . $encoded_rel_path,
                            'ext'  => $ext,
                            'time' => $file->getMTime()
                        ];
                    }
                }
            }
        }
    }
    $zip_total_mb = round($zip_total_bytes / (1024 * 1024), 1);

    // =========================================================================
    // ALGORITMA GROUPING PER SESI LUMABOOTH (STRICT SESSION ISOLATION)
    // Setiap sesi LumaBooth memiliki ID unik (berdasarkan timestamp YYYYMMDD_HHMMSS_mmm).
    // Mendukung 2-5+ komputer booth sekaligus tanpa risiko sesi tertukar/tertelan.
    // =========================================================================
    $sessions_map = [];

    $extractSessionId = function($filename) {
        if (preg_match('/^(\d{8}_\d{6}_\d{3})/', $filename, $m)) {
            return $m[1];
        }
        if (preg_match('/^(\d{8}_\d{6})/', $filename, $m)) {
            return $m[1];
        }
        // Fallback untuk file tanpa timestamp LumaBooth standar
        $clean = preg_replace('/(_\d+x|_mp4|_gif|\.[a-zA-Z0-9]+)$/i', '', $filename);
        return $clean !== '' ? $clean : $filename;
    };

    $extractTs = function($fname, $fallback_time) {
        if (preg_match('/(\d{4})(\d{2})(\d{2})_(\d{2})(\d{2})(\d{2})/', $fname, $m)) {
            return strtotime("{$m[1]}-{$m[2]}-{$m[3]} {$m[4]}:{$m[5]}:{$m[6]}");
        }
        return $fallback_time;
    };

    // Kelompokkan setiap file ke dalam sesi miliknya secara presisi
    foreach ($files_data as $data) {
        $filename = basename($data['file']);
        $base_id = $extractSessionId($filename);
        $ts = $extractTs($filename, $data['time']);

        if (!isset($sessions_map[$base_id])) {
            $sessions_map[$base_id] = [
                'id' => 'session_' . $base_id,
                'time' => $ts,
                'files' => []
            ];
        }

        // Cegah penambahan file duplikat persis ke dalam sesi yang sama
        $already_exists = false;
        foreach ($sessions_map[$base_id]['files'] as $existing_f) {
            if ($existing_f['file'] === $data['file']) {
                $already_exists = true;
                break;
            }
        }

        if (!$already_exists) {
            $sessions_map[$base_id]['files'][] = $data;
            if ($ts > $sessions_map[$base_id]['time']) {
                $sessions_map[$base_id]['time'] = $ts;
            }
        }
    }

    // Tandai status is_pinned pada setiap sesi
    foreach ($sessions_map as &$session_ref) {
        $session_ref['is_pinned'] = in_array($session_ref['id'], $pinned_sessions, true);
    }
    unset($session_ref);

    // Urutkan sesi: Sesi Favorit Pengantin (Pinned) selalu paling atas, lalu urut waktu terbaru
    usort($sessions_map, function($a, $b) {
        $a_pin = !empty($a['is_pinned']) ? 1 : 0;
        $b_pin = !empty($b['is_pinned']) ? 1 : 0;
        if ($a_pin !== $b_pin) {
            return $b_pin - $a_pin;
        }
        return $b['time'] - $a['time'];
    });

    // Mode Tampilan File Tunggal (Khusus jika dibuka via QR Code Operator per-file)
    $is_single_view_active = false;
    $single_view_session = null;
    if (!empty($is_single_view_param)) {
        $needle_clean = strtolower(basename($is_single_view_param));
        foreach ($sessions_map as $s_check) {
            foreach ($s_check['files'] as $f_check) {
                if (strtolower(basename($f_check['file'])) === $needle_clean || strtolower($f_check['file']) === strtolower($is_single_view_param)) {
                    $single_view_session = $s_check;
                    $is_single_view_active = true;
                    break 2;
                }
            }
        }
        if ($is_single_view_active && $single_view_session) {
            $sessions_map = [$single_view_session['id'] => $single_view_session];
        }
    }

    // Pembersihan, Deduplikasi & Pengurutan isi file dalam tiap sesi
    foreach ($sessions_map as &$session) {
        // 1. Jika sesi memiliki video MP4/MOV/WebM asli, singkirkan file GIF resolusi rendah agar tidak boros
        $has_hd_video = false;
        foreach ($session['files'] as $f) {
            $f_ext = strtolower($f['ext'] ?? '');
            if (in_array($f_ext, ['mp4', 'mov', 'webm'])) {
                $has_hd_video = true;
                break;
            }
        }
        if ($has_hd_video) {
            $session['files'] = array_values(array_filter($session['files'], function($f) {
                return strtolower($f['ext'] ?? '') !== 'gif';
            }));
        }

        // 2. SOLUSI FOTO DOUBLE DI SESI SAMA:
        //    LumaBooth mencetak 2 strip potong (2x) dan menyimpan strip tunggal (1x).
        //    Jika dalam sesi terdapat _1x (strip tunggal tajam untuk HP) dan _2x (lembar print ganda),
        //    utamakan _1x dan singkirkan _2x agar tamu tidak melihat foto yang sama 2 kali.
        $has_1x = false;
        foreach ($session['files'] as $f) {
            $f_lower = strtolower($f['file']);
            if (strpos($f_lower, 'prints/') !== false && preg_match('/_1x\.[a-z0-9]+$/i', $f_lower)) {
                $has_1x = true;
                break;
            }
        }
        if ($has_1x) {
            $session['files'] = array_values(array_filter($session['files'], function($f) {
                $f_lower = strtolower($f['file']);
                if (strpos($f_lower, 'prints/') !== false && preg_match('/_2x\.[a-z0-9]+$/i', $f_lower)) {
                    return false;
                }
                return true;
            }));
        }

        // 3. Singkirkan duplikasi file yang memiliki varian hash (misal file_a1b2.jpg saat file.jpg sudah ada)
        $has_base_photo = false;
        foreach ($session['files'] as $f) {
            $base_name = pathinfo($f['file'], PATHINFO_FILENAME);
            if (!preg_match('/_[a-f0-9]{4}$/i', $base_name)) {
                $has_base_photo = true;
                break;
            }
        }
        if ($has_base_photo) {
            $session['files'] = array_values(array_filter($session['files'], function($f) {
                $base_name = pathinfo($f['file'], PATHINFO_FILENAME);
                return !preg_match('/_[a-f0-9]{4}$/i', $base_name);
            }));
        }

        // 4. Urutkan prioritas tampilan: 1. Prints (Foto Cetak / Cover), 2. Video Animated (MP4), 3. Animasi GIF, 4. Singles
        usort($session['files'], function($a, $b) {
            $getPriority = function($f) {
                $path_lower = strtolower($f['file']);
                $ext = strtolower($f['ext'] ?? '');
                if (strpos($path_lower, 'prints/') !== false) return 4;
                if (in_array($ext, ['mp4', 'mov', 'webm'])) return 3; // Video MP4/MOV kualitas asli selalu diutamakan!
                if ($ext === 'gif' || strpos($path_lower, 'animated/') !== false || strpos($path_lower, 'videos/') !== false) return 2;
                return 1;
            };
            $pA = $getPriority($a);
            $pB = $getPriority($b);
            if ($pA !== $pB) return $pB - $pA;
            return $a['time'] - $b['time'];
        });
    }
    unset($session);

    $sessions = array_values(array_filter($sessions_map, function($s) {
        return !empty($s['files']);
    }));

    if (empty($is_single_view_param) && is_dir($target_dir)) {
        @file_put_contents($cache_file, json_encode([
            'sessions' => $sessions,
            'files_data' => $files_data,
            'zip_total_files' => $zip_total_files,
            'zip_total_mb' => $zip_total_mb
        ], JSON_UNESCAPED_SLASHES));
    }
}

// Jika dipanggil via AJAX untuk live auto-refresh tanpa kedip
if (isset($_GET['ajax']) && $_GET['ajax'] === '1') {
    header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
    header("Cache-Control: post-check=0, pre-check=0", false);
    header("Pragma: no-cache");
    header("Expires: Wed, 11 Jan 1984 05:00:00 GMT");
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'session_count' => count($sessions),
        'total_files' => count($files_data),
        'zip_total_files' => $zip_total_files,
        'zip_total_mb' => $zip_total_mb,
        'sessions' => $sessions
    ]);
    exit;
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no, viewport-fit=cover">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="format-detection" content="telephone=no">
    <title><?php echo htmlspecialchars($display_tab_title); ?></title>
    <link rel="icon" href="https://qr.yuhu.co.id/2025/icon.png" type="image/png">
    <link rel="apple-touch-icon" href="https://qr.yuhu.co.id/2025/icon.png">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700&family=Poppins:wght@700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="style.css?v=<?php echo @filemtime(__DIR__ . '/style.css') ?: '2'; ?>">
    <script>
        let gallerySessions = <?php echo json_encode($sessions); ?>;
        let totalFilesCount = <?php echo count($files_data); ?>;
        const isVipMode = <?php echo $is_vip_mode ? 'true' : 'false'; ?>;
        const isAdminOrOp = <?php echo $is_admin_or_op ? 'true' : 'false'; ?>;
    </script>
</head>
<body>

    <header class="gallery-header">
        <div class="logo">
            <a href="https://www.yuhu.co.id" title="YUHU PhotoBooth">
                <img src="https://qr.yuhu.co.id/client/logo.png" onerror="this.src='logo.png'" alt="YUHU PhotoBooth Logo">
            </a>
        </div>
        <div class="event-info">
            <h1><?php echo htmlspecialchars($display_title); ?></h1>
            <p class="event-location"><?php echo nl2br(htmlspecialchars($display_subtitle)); ?></p>
            <?php if (!empty($display_keterangan)): ?>
                <div class="event-keterangan">
                    <span>📝 <?php echo nl2br(htmlspecialchars($display_keterangan)); ?></span>
                </div>
            <?php endif; ?>
        </div>

        <?php if ($is_vip_mode): ?>
        <div class="vip-download-box">
            <div class="vip-badge">👑 PORTAL KHUSUS CLIENT</div>
            <p class="vip-info-text">
                Tersedia <strong id="vipTotalFiles"><?php echo (int)$zip_total_files; ?></strong> file (<strong id="vipTotalMb"><?php echo $zip_total_mb; ?> MB</strong>) yang siap diunduh sekaligus dalam 1 file <strong>.ZIP</strong> utuh.
            </p>
            <button type="button" id="btnDownloadAllZip" onclick="downloadAllFilesZip()" class="btn-download-zip" <?php echo $zip_total_files === 0 ? 'disabled' : ''; ?>>
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="7 10 12 15 17 10"></polyline><line x1="12" y1="15" x2="12" y2="3"></line></svg>
                <span id="btnDownloadAllZipText">Download Semua File (.ZIP)</span>
            </button>
            <div id="zipStatusMsg" class="vip-status-msg" style="display:none;"></div>
        </div>
        <?php endif; ?>

        <?php if ($enable_visual_search): ?>
        <!-- Tombol Pencarian Visual dari Foto Cetak Fisik -->
        <div class="visual-search-banner">
            <button type="button" onclick="openVisualSearchModal()" class="btn-visual-search">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"></path><circle cx="12" cy="13" r="4"></circle></svg>
                <span>Cari Foto dari Hasil Cetak</span>
            </button>
            <p class="visual-search-subtext">Punya cetakan fisik? Foto cetakanmu untuk menemukan softfile & video aslinya!</p>
        </div>
        <?php endif; ?>
    </header>

    <main class="gallery-container">
        <?php if ($is_single_view_active && !empty($sessions)): ?>
            <?php $single_sess = $sessions[0]; ?>
            <div class="single-showcase-wrap">
                <div class="single-showcase-card">
                    <div class="single-showcase-badge">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
                        <span>Akses Khusus File Anda</span>
                    </div>

                    <div class="single-showcase-media" onclick="openSession(0)" style="cursor:pointer;">
                        <?php $single_cover = $single_sess['files'][0]; ?>
                        <?php if (in_array($single_cover['ext'], ['mp4', 'mov', 'webm'])): ?>
                            <video src="<?php echo $single_cover['path']; ?>" controls loop playsinline></video>
                        <?php else: ?>
                            <img src="<?php echo $single_cover['path']; ?>" alt="Foto Photobooth Anda">
                        <?php endif; ?>
                    </div>

                    <div class="single-actions-wrap">
                        <button type="button" class="btn-download" onclick="openSession(0)" style="width:100%; max-width:320px;">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="7 10 12 15 17 10"></polyline><line x1="12" y1="15" x2="12" y2="3"></line></svg>
                            <span>Buka & Simpan File (<?php echo count($single_sess['files']); ?> Media)</span>
                        </button>
                        <p style="font-size:12px; color:#64748b; margin-top:6px;">
                            🔒 Kerahasiaan terjaga: QR ini khusus menampilkan file sesi foto Anda.
                        </p>
                    </div>
                </div>
            </div>
        <?php else: ?>
            <div id="emptyState" class="empty-state" style="<?php echo empty($sessions) ? '' : 'display:none;'; ?>">
                <p>Belum ada foto yang tersedia untuk acara ini.</p>
            </div>

            <div id="masonryGrid" class="masonry-grid" style="<?php echo empty($sessions) ? 'display:none;' : ''; ?>">
                <?php foreach ($sessions as $index => $session): ?>
                    <?php $cover = $session['files'][0]; ?>
                    <div class="grid-item" onclick="openSession(<?php echo $index; ?>)">
                        <?php if (!empty($session['is_pinned'])): ?>
                            <div class="pin-badge">
                                <svg viewBox="0 0 24 24" fill="currentColor"><path d="M12 17.27L18.18 21l-1.64-7.03L22 9.24l-7.19-.61L12 2 9.19 8.63 2 9.24l5.46 4.73L5.82 21z"/></svg>
                                <span>FAVORITE</span>
                            </div>
                        <?php endif; ?>

                        <?php if (in_array($cover['ext'], ['mp4', 'mov', 'webm'])): ?>
                            <video src="<?php echo $cover['path']; ?>" muted loop autoplay playsinline></video>
                            <div class="play-icon">▶</div>
                        <?php else: ?>
                            <img src="<?php echo $cover['path']; ?>" alt="Photobooth Session Cover" loading="lazy">
                        <?php endif; ?>

                        <div class="session-badge">
                            <?php echo count($session['files']); ?> Media
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </main>

    <!-- Modal / Lightbox Multi-file per Sesi -->
    <div id="mediaModal" class="modal">
        <!-- Icon Bintang Favorite di Pojok Kiri Atas Modal -->
        <button type="button" id="modalStarBtn" class="modal-star-btn" <?php echo ($is_vip_mode || $is_admin_or_op) ? 'onclick="togglePinCurrentSession(event)"' : 'style="pointer-events:none;"'; ?> title="Favorite">
            <svg id="starSvg" viewBox="0 0 24 24">
                <path d="M12 17.27L18.18 21l-1.64-7.03L22 9.24l-7.19-.61L12 2 9.19 8.63 2 9.24l5.46 4.73L5.82 21z"/>
            </svg>
        </button>

        <!-- Tombol Close di Pojok Kanan Atas Modal -->
        <span class="close-btn" onclick="closeModal()">&times;</span>

        <div class="modal-content-wrapper">
            <a class="nav-btn prev-btn" onclick="changeSlide(-1)">&#10094;</a>
            <div id="modalMediaContainer"></div>
            <a class="nav-btn next-btn" onclick="changeSlide(1)">&#10095;</a>

            <div class="modal-actions">
                <div class="slide-dots" id="slideDots"></div>

                <button type="button" id="downloadBtn" class="btn-download" onclick="handleMediaDownload(event)">
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="7 10 12 15 17 10"></polyline><line x1="12" y1="15" x2="12" y2="3"></line></svg>
                    <span id="downloadBtnText">Download File Ini</span>
                </button>
                <div id="iosHint" class="ios-hint" style="display: none;">
                    💡 Tips iPhone: Pilih <strong>"Simpan Gambar"</strong> / <strong>"Save Video"</strong> pada menu untuk langsung masuk ke Photos
                </div>
                <div class="slide-indicator" id="slideIndicator">1 / 1</div>
            </div>
        </div>
    </div>

    <?php if ($enable_visual_search): ?>
    <!-- Modal Pencarian Visual dari Cetakan Fisik -->
    <div id="visualSearchModal" class="visual-modal-overlay" style="display:none;">
        <div class="visual-modal-card">
            <button type="button" class="visual-modal-close" onclick="closeVisualSearchModal()">&times;</button>
            
            <!-- Step 1: Inisiasi Pilihan Input Foto -->
            <div id="visualSearchStepInit" class="visual-search-step">
                <div class="visual-search-header">
                    <div class="visual-icon-badge">📸</div>
                    <h3>Cari Foto dari Cetakan Fisik</h3>
                    <p>Sistem akan memindai foto cetakan photobooth Anda dan mencari softfile aslinya secara otomatis tanpa barcode.</p>
                </div>

                <div class="visual-search-tips">
                    <div class="tip-item"><span>📐</span> Pegang cetakan tegak lurus</div>
                    <div class="tip-item"><span>💡</span> Hindari pantulan kilau lampu</div>
                    <div class="tip-item"><span>🔍</span> Usahakan cetakan memenuhi layar</div>
                </div>

                <input type="file" id="visualCameraInput" accept="image/*" capture="environment" style="display:none;" onchange="handleVisualSearchFile(this)">
                <input type="file" id="visualGalleryInput" accept="image/*" style="display:none;" onchange="handleVisualSearchFile(this)">

                <div class="visual-action-buttons">
                    <button type="button" onclick="document.getElementById('visualCameraInput').click()" class="btn-visual-action btn-camera">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"></path><circle cx="12" cy="13" r="4"></circle></svg>
                        Ambil Foto dengan Kamera
                    </button>
                    <button type="button" onclick="document.getElementById('visualGalleryInput').click()" class="btn-visual-action btn-gallery">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2" ry="2"></rect><circle cx="8.5" cy="8.5" r="1.5"></circle><polyline points="21 15 16 10 5 21"></polyline></svg>
                        Pilih dari Galeri HP
                    </button>
                </div>
            </div>

            <!-- Step 2: Sedang Menganalisis / Scanning -->
            <div id="visualSearchStepLoading" class="visual-search-step" style="display:none;">
                <div class="scanning-preview-container">
                    <img id="visualPreviewImg" src="" alt="Preview Cetakan">
                    <div class="scanning-laser"></div>
                </div>
                <div class="scanning-text">
                    <div class="visual-spinner"></div>
                    <h4>Sedang Mencocokkan Foto...</h4>
                    <p>Menganalisis kontur visual dan mencari di seluruh galeri acara</p>
                </div>
            </div>

            <!-- Step 3: Hasil Berhasil Ditemukan -->
            <div id="visualSearchStepSuccess" class="visual-search-step" style="display:none;">
                <div class="match-success-badge" id="matchBadgeTitle">🎉 Foto Berhasil Ditemukan!</div>
                <div class="match-score-badge" id="matchScoreText">Tingkat Kemiripan 94%</div>
                
                <div class="match-result-preview">
                    <img id="matchResultImg" src="" alt="Foto Ditemukan">
                </div>

                <div class="visual-action-buttons">
                    <button type="button" id="btnOpenMatchedSession" class="btn-visual-action btn-camera">
                        ✨ Buka Sesi Lengkap (Foto & Video)
                    </button>
                    <a id="btnDownloadMatchedFile" href="#" download class="btn-visual-action btn-gallery" style="text-align:center; text-decoration:none;">
                        ⬇️ Download Foto Ini
                    </a>
                </div>

                <button type="button" onclick="resetVisualSearch()" class="btn-visual-text" style="margin-top:12px;">
                    Cari Cetakan Lain
                </button>
            </div>

            <!-- Step 4: Tidak Ditemukan -->
            <div id="visualSearchStepFail" class="visual-search-step" style="display:none;">
                <div class="match-fail-badge">❌ Foto Belum Ditemukan</div>
                <p class="match-fail-desc" id="matchFailMsg">
                    Pastikan foto cetakan diambil tegak lurus dan pencahayaan cukup.
                </p>
                <div class="visual-action-buttons">
                    <button type="button" onclick="resetVisualSearch()" class="btn-visual-action btn-camera">
                        📸 Coba Foto Ulang Cetakan
                    </button>
                    <?php
                    $wa_client_search_msg = "Halo YUHU Photobooth, saya mencari foto dari cetakan fisik pada acara " . ($db_client['nama_client'] ?? $resolved_folder) . " tetapi belum ditemukan di galeri. Mohon dibantu, berikut foto cetakan saya:";
                    $wa_client_search_url = "https://wa.me/6285645471053?text=" . rawurlencode($wa_client_search_msg);
                    ?>
                    <a href="<?php echo htmlspecialchars($wa_client_search_url); ?>" target="_blank" class="btn-visual-action" style="background:#10b981; color:#fff; text-decoration:none; display:inline-flex; align-items:center; justify-content:center; gap:8px;">
                        <span>💬 Bantuan Admin (+62 856-4547-1053)</span>
                    </a>
                    <button type="button" onclick="closeVisualSearchModal()" class="btn-visual-text">
                        Tutup & Cari Manual di Galeri
                    </button>
                </div>
            </div>

        </div>
    </div>
    <?php endif; ?>

    <script>
        const CURRENT_CLIENT_FOLDER = <?php echo json_encode($resolved_folder); ?>;
    </script>
    <script src="script.js?v=<?php echo @filemtime(__DIR__ . '/script.js') ?: '2'; ?>"></script>
    <script>
        async function downloadAllFilesZip() {
            const btn = document.getElementById('btnDownloadAllZip');
            const btnText = document.getElementById('btnDownloadAllZipText');
            const statusBox = document.getElementById('zipStatusMsg');
            if (!btn) return;

            btn.disabled = true;
            btnText.innerText = 'Menyiapkan & Memverifikasi ZIP...';
            if (statusBox) {
                statusBox.style.display = 'block';
                statusBox.className = 'vip-status-msg preparing';
                statusBox.innerText = '⏳ Sedang membungkus seluruh foto & video menjadi 1 file .ZIP utuh (anti-corrupt). Mohon tunggu sebentar...';
            }

            try {
                const res = await fetch(`download_zip.php?client=<?php echo rawurlencode($resolved_folder); ?>&action=prepare`);
                const data = await res.json();
                if (data && data.ok && data.download_url) {
                    btnText.innerText = `Mengunduh ZIP (${data.zip_size_mb} MB)...`;
                    if (statusBox) {
                        statusBox.className = 'vip-status-msg ready';
                        statusBox.innerText = `✅ Arsip ZIP Terverifikasi (${data.file_count} File • ${data.zip_size_mb} MB)! Unduhan sedang dimulai otomatis...`;
                    }
                    window.location.href = data.download_url;
                    setTimeout(() => {
                        btn.disabled = false;
                        btnText.innerText = 'Download Semua File (.ZIP)';
                    }, 4000);
                } else {
                    throw new Error((data && data.error) ? data.error : 'Gagal menyiapkan file ZIP.');
                }
            } catch (err) {
                if (statusBox) {
                    statusBox.className = 'vip-status-msg error';
                    statusBox.innerText = '⚠️ ' + (err.message || 'Terjadi kesalahan jaringan, silahkan coba lagi.');
                }
                btn.disabled = false;
                btnText.innerText = 'Download Semua File (.ZIP)';
            }
        }

        function renderGridHtml() {
            const grid = document.getElementById('masonryGrid');
            const empty = document.getElementById('emptyState');
            if (!grid) return;
            if (gallerySessions.length === 0) {
                grid.style.display = 'none';
                if (empty) empty.style.display = 'block';
            } else {
                if (empty) empty.style.display = 'none';
                grid.style.display = 'grid';
                grid.innerHTML = gallerySessions.map((session, idx) => {
                    const cover = session.files[0];
                    const isVid = ['mp4', 'mov', 'webm'].includes(cover.ext);
                    const pinTag = session.is_pinned
                        ? `<div class="pin-badge"><svg viewBox="0 0 24 24" fill="currentColor" style="width:13px;height:13px;"><path d="M12 17.27L18.18 21l-1.64-7.03L22 9.24l-7.19-.61L12 2 9.19 8.63 2 9.24l5.46 4.73L5.82 21z"/></svg><span>FAVORITE</span></div>`
                        : '';
                    const mediaTag = isVid
                        ? `<video src="${cover.path}" muted loop autoplay playsinline></video><div class="play-icon">▶</div>`
                        : `<img src="${cover.path}" alt="Photobooth Session Cover" loading="lazy">`;
                    return `
                        <div class="grid-item" onclick="openSession(${idx})">
                            ${pinTag}
                            ${mediaTag}
                            <div class="session-badge">${session.files.length} Media</div>
                        </div>
                    `;
                }).join('');
            }
        }

        // Auto-Sync Real-time setiap 4 detik: otomatis memunculkan foto baru atau menyembunyikan foto yang di-hide Admin tanpa refresh
        setInterval(async () => {
            try {
                // Gunakan URL absolut ke /client/index.php dengan anti-cache query parameter (_t)
                const syncUrl = new URL('/client/index.php', window.location.origin);
                syncUrl.searchParams.set('client', <?php echo json_encode($resolved_folder); ?>);
                syncUrl.searchParams.set('ajax', '1');
                syncUrl.searchParams.set('_t', Date.now().toString());
                <?php if ($is_vip_mode): ?>
                syncUrl.searchParams.set('vip', '1');
                <?php endif; ?>
                <?php if (!empty($is_single_view_param)): ?>
                syncUrl.searchParams.set('single_file', <?php echo json_encode($is_single_view_param); ?>);
                <?php endif; ?>

                const res = await fetch(syncUrl.toString(), {
                    cache: 'no-store'
                });
                if (!res.ok) return;

                const data = await res.json();
                // Validasi ketat: jangan pernah memproses data jika terjadi error atau format sesi tidak valid
                if (!data || data.error || !Array.isArray(data.sessions)) {
                    return;
                }

                // Pengaman: Jangan pernah mengosongkan galeri jika sebelumnya sudah ada foto yang tampil
                if (data.sessions.length === 0 && Array.isArray(gallerySessions) && gallerySessions.length > 0) {
                    return;
                }

                const vipFilesEl = document.getElementById('vipTotalFiles');
                const vipMbEl = document.getElementById('vipTotalMb');
                if (vipFilesEl && typeof data.zip_total_files !== 'undefined') vipFilesEl.innerText = data.zip_total_files;
                if (vipMbEl && typeof data.zip_total_mb !== 'undefined') vipMbEl.innerText = data.zip_total_mb + ' MB';

                // Update galeri hanya jika ada penambahan/perubahan foto sesi nyata
                if (JSON.stringify(data.sessions) !== JSON.stringify(gallerySessions)) {
                    const currentOpenId = (modal && modal.classList.contains('active') && gallerySessions[currentSessionIndex])
                        ? gallerySessions[currentSessionIndex].id
                        : null;

                    totalFilesCount = data.total_files || data.sessions.length;
                    gallerySessions = data.sessions;

                    // Sinkronkan indeks sesi yang sedang dibuka jika ada foto baru masuk di urutan teratas
                    if (currentOpenId) {
                        const newIdx = gallerySessions.findIndex(s => s.id === currentOpenId);
                        if (newIdx !== -1) currentSessionIndex = newIdx;
                    }

                    renderGridHtml();
                }
            } catch (e) {
                // Abaikan kesalahan koneksi sesaat agar galeri tetap stabil
            }
        }, 4000);
    </script>
</body>
</html>
