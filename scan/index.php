<?php
require_once __DIR__ . '/../config.php';
$app_base_url = rtrim($base_url ?? 'https://files.yuhu.co.id', '/');

// Resolusi parameter event (jika dipanggil dari galeri acara / locked view)
$target_event_raw = trim($_GET['event'] ?? ($_GET['client'] ?? ''));
$target_event_clean = str_replace(['..', '/', '\\', "\0"], '', $target_event_raw);

$event_title = '';
$event_folder = '';
$event_gallery_url = '';

if ($target_event_clean !== '') {
    define('LUMABOOTH_SKIP_AUTOSYNC', true);
    require_once __DIR__ . '/../lumabooth_sync.php';

    $photos_root = __DIR__ . '/../client/photos';
    $req_clean = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $target_event_clean));

    // Cocokkan dengan database klien jika ada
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

    $resolved_folder = $target_event_clean;
    if (!is_dir($photos_root . '/' . $resolved_folder)) {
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

    if (is_dir($photos_root . '/' . $resolved_folder)) {
        $event_folder = $resolved_folder;
        $event_title = $db_client ? $db_client['nama_client'] : str_replace('_', ' ', $resolved_folder);
        $cfg_path = $photos_root . '/' . $resolved_folder . '/config.json';
        if (file_exists($cfg_path)) {
            $cfg = @json_decode(@file_get_contents($cfg_path), true);
            if (!empty($cfg['title'])) $event_title = $cfg['title'];
        }
        $event_gallery_url = $app_base_url . '/client/' . rawurlencode($resolved_folder);
    }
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
    <title><?php echo !empty($event_title) ? ('Cari Foto - ' . htmlspecialchars($event_title)) : 'YUHU Photobooth - Pencarian Foto Cetakan'; ?></title>
    <meta name="description" content="Pindai foto cetakan fisik photobooth Anda untuk menemukan softfile dan video aslinya secara otomatis di galeri YUHU Photobooth.">
    <link rel="stylesheet" href="style.css?v=<?php echo @filemtime(__DIR__ . '/style.css') ?: '2'; ?>">
</head>
<body>
    <div class="scan-container">
        <!-- Header -->
        <header class="scan-header">
            <a href="<?php echo htmlspecialchars($event_gallery_url ?: 'https://www.yuhu.co.id'); ?>" class="scan-logo-link">
                <img src="logo-white.png?v=<?php echo @filemtime(__DIR__ . '/logo-white.png') ?: '1'; ?>" alt="YUHU Photobooth" class="scan-logo" onerror="this.onerror=null; this.src='../client/logo.png'; this.classList.add('filter-white');">
            </a>
            <div class="scan-pill-badge">
                <span class="dot"></span>
                <span><?php echo !empty($event_folder) ? 'Pencarian Khusus Acara' : 'Pencarian Cerdas'; ?></span>
            </div>
            <h1 class="scan-title">Pencarian Foto Cetakan</h1>
            <p class="scan-subtitle">
                <?php if (!empty($event_folder)): ?>
                Arahkan kamera ke foto cetakan fisik Anda untuk menemukan softfile asli & video khusus acara <strong><?php echo htmlspecialchars($event_title); ?></strong> secara instan.
                <?php else: ?>
                Arahkan kamera ke foto cetakan fisik Anda untuk menemukan softfile asli dan video dari seluruh arsip galeri YUHU Photobooth.
                <?php endif; ?>
            </p>
        </header>

        <!-- Main Card Container -->
        <main class="scan-card">
            <!-- Step 1: Inisiasi Pilihan Input Foto -->
            <div id="stepInit">
                <div class="viewfinder-box" onclick="document.getElementById('cameraInput').click()">
                    <!-- Corner Brackets (Viewfinder Focus Style) -->
                    <div class="corner-bracket corner-tl"></div>
                    <div class="corner-bracket corner-tr"></div>
                    <div class="corner-bracket corner-bl"></div>
                    <div class="corner-bracket corner-br"></div>

                    <div class="viewfinder-icon">
                        <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"></path>
                            <circle cx="12" cy="13" r="4"></circle>
                        </svg>
                    </div>
                    <div class="viewfinder-text">Ambil Foto Cetakan Fisik</div>
                    <div class="viewfinder-sub">Ketuk di sini untuk membuka kamera</div>
                </div>

                <div class="tips-container">
                    <div class="tip-item">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2" ry="2"></rect><line x1="12" y1="8" x2="12" y2="16"></line></svg>
                        Posisi Tegak Lurus
                    </div>
                    <div class="tip-item">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="5"></circle><line x1="12" y1="1" x2="12" y2="3"></line><line x1="12" y1="21" x2="12" y2="23"></line><line x1="4.22" y1="4.22" x2="5.64" y2="5.64"></line><line x1="18.36" y1="18.36" x2="19.78" y2="19.78"></line><line x1="1" y1="12" x2="3" y2="12"></line><line x1="21" y1="12" x2="23" y2="12"></line><line x1="4.22" y1="19.78" x2="5.64" y2="18.36"></line><line x1="18.36" y1="5.64" x2="19.78" y2="4.22"></line></svg>
                        Cahaya Merata
                    </div>
                    <div class="tip-item">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="15 3 21 3 21 9"></polyline><polyline points="9 21 3 21 3 15"></polyline><line x1="21" y1="3" x2="14" y2="10"></line><line x1="3" y1="21" x2="10" y2="14"></line></svg>
                        Penuhi Bingkai
                    </div>
                </div>

                <!-- Hidden file inputs -->
                <input type="file" id="cameraInput" accept="image/*" capture="environment" style="display:none;" onchange="handleScanFile(this)">
                <input type="file" id="galleryInput" accept="image/*" style="display:none;" onchange="handleScanFile(this)">

                <div class="btn-group">
                    <button type="button" onclick="document.getElementById('cameraInput').click()" class="btn-scan btn-primary">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"></path><circle cx="12" cy="13" r="4"></circle></svg>
                        Buka Kamera Foto
                    </button>
                    <button type="button" onclick="document.getElementById('galleryInput').click()" class="btn-scan btn-secondary">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2" ry="2"></rect><circle cx="8.5" cy="8.5" r="1.5"></circle><polyline points="21 15 16 10 5 21"></polyline></svg>
                        Pilih dari Galeri HP
                    </button>
                    <?php if (!empty($event_gallery_url)): ?>
                    <a href="<?php echo htmlspecialchars($event_gallery_url); ?>" class="btn-link" style="margin-top:6px; color:#94a3b8; font-size:13px; text-decoration:none; display:inline-block; text-align:center;">
                        ← Kembali ke Halaman Acara
                    </a>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Step 2: Sedang Menganalisis / Scanning -->
            <div id="stepLoading" style="display:none;">
                <div class="scanning-box">
                    <img id="scanningPreviewImg" src="" alt="Pratinjau Foto" class="scanning-preview-img">
                    <div class="scan-focus-overlay"></div>
                    <div class="scan-pulse-ring"></div>
                </div>
                <div class="scanning-status">
                    <h3 class="scanning-title"><?php echo !empty($event_folder) ? 'Mencari di Galeri Acara...' : 'Mencari di Seluruh Galeri...'; ?></h3>
                    <p class="scanning-desc"><?php echo !empty($event_folder) ? ('Mencocokkan visual foto Anda dengan arsip acara ' . htmlspecialchars($event_title)) : 'Mencocokkan visual foto Anda dengan arsip acara YUHU Photobooth'; ?></p>
                </div>
            </div>

            <!-- Step 3: Hasil Berhasil Ditemukan -->
            <div id="stepSuccess" style="display:none;">
                <div class="result-top-bar">
                    <button type="button" onclick="resetScan()" class="btn-back-nav">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><line x1="19" y1="12" x2="5" y2="12"></line><polyline points="12 19 5 12 12 5"></polyline></svg>
                        <span>Pindai Lain</span>
                    </button>
                    <div class="auto-reset-badge" id="autoResetBadge" title="Halaman akan kembali otomatis jika tidak ada aktivitas">
                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline></svg>
                        <span>Kembali dlm <strong id="autoResetTimerNum">60</strong>s</span>
                    </div>
                </div>

                <div class="result-header">
                    <div class="badge-success" id="matchBadgeTitle">Foto Berhasil Ditemukan</div>
                    <div class="badge-score" id="matchScoreText">Tingkat Kemiripan 95%</div>
                </div>

                <div class="event-info-card">
                    <div class="event-info-label">Ditemukan pada Acara:</div>
                    <div class="event-info-name" id="matchEventName"><?php echo !empty($event_title) ? htmlspecialchars($event_title) : '-'; ?></div>
                    <div class="event-info-meta" id="matchEventMeta"></div>
                </div>

                <!-- Tabs jika dalam 1 sesi terdapat beberapa media (Foto Cetak, Video, Foto Satuan) -->
                <div class="session-tabs" id="sessionTabs" style="display:none;"></div>

                <!-- Box Tampilan Media (Foto / Video) -->
                <div class="result-image-box" id="resultMediaBox">
                    <img id="matchResultImg" src="" alt="Foto Ditemukan">
                    <video id="matchResultVideo" src="" controls playsinline class="result-video" style="display:none;"></video>
                </div>

                <div class="btn-group">
                    <button type="button" id="btnDownloadCurrent" onclick="handleDownloadOrSaveMedia()" class="btn-scan btn-primary">
                        <svg id="btnDownloadIcon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="7 10 12 15 17 10"></polyline><line x1="12" y1="15" x2="12" y2="3"></line></svg>
                        <span id="btnDownloadText">Simpan Foto ke Galeri</span>
                    </button>
                </div>

                <div class="privacy-badge">
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect><path d="M7 11V7a5 5 0 0 1 10 0v4"></path></svg>
                    <span>Hanya menampilkan sesi foto Anda (Arsip galeri lain dirahasiakan).</span>
                </div>

                <button type="button" onclick="resetScan()" class="btn-link" style="width:100%; margin-top:14px;">
                    Pindai Foto Cetakan Lain
                </button>

                <?php if (!empty($event_gallery_url)): ?>
                <a href="<?php echo htmlspecialchars($event_gallery_url); ?>" class="btn-link" style="width:100%; margin-top:8px; display:inline-block; text-align:center; font-size:12.5px; color:#94a3b8; text-decoration:none;">
                    ← Kembali ke Halaman Acara
                </a>
                <?php endif; ?>
            </div>

            <!-- Step 4: Tidak Ditemukan -->
            <div id="stepFail" style="display:none;">
                <div style="text-align:center;">
                    <div class="badge-fail">Foto Belum Ditemukan</div>
                    <p class="fail-desc" id="failMsg">
                        Pastikan foto cetakan diambil tegak lurus dan pencahayaan ruangan cukup.
                    </p>
                </div>

                <div class="btn-group">
                    <button type="button" onclick="resetScan()" class="btn-scan btn-primary">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="23 4 23 10 17 10"></polyline><path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"></path></svg>
                        Coba Foto Ulang
                    </button>
                    <?php
                    $wa_scan_msg = "Halo YUHU Photobooth, saya sedang mencari foto dari cetakan fisik" . (!empty($event_title) ? " di acara " . $event_title : "") . " tetapi belum ditemukan di pencarian sistem. Mohon bantuannya untuk mencari softfile foto saya, terima kasih!";
                    $wa_scan_url = "https://wa.me/6285645471053?text=" . rawurlencode($wa_scan_msg);
                    ?>
                    <a href="<?php echo htmlspecialchars($wa_scan_url); ?>" target="_blank" class="btn-scan" style="background:linear-gradient(135deg, #10b981 0%, #059669 100%); color:#ffffff; text-decoration:none; display:inline-flex; align-items:center; justify-content:center; gap:8px;">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor"><path d="M.057 24l1.687-6.163c-1.041-1.804-1.588-3.849-1.587-5.946.003-6.556 5.338-11.891 11.893-11.891 3.181.001 6.167 1.24 8.413 3.488 2.245 2.248 3.481 5.236 3.48 8.414-.003 6.557-5.338 11.892-11.893 11.892-1.99-.001-3.951-.5-5.688-1.448l-6.305 1.654zm6.597-3.807c1.676.995 3.276 1.591 5.392 1.592 5.448 0 9.886-4.434 9.889-9.885.002-5.462-4.415-9.89-9.881-9.892-5.452 0-9.887 4.434-9.889 9.884-.001 2.225.651 3.891 1.746 5.634l-.999 3.648 3.742-.981zm11.387-5.464c-.074-.124-.272-.198-.57-.347-.297-.149-1.758-.868-2.031-.967-.272-.099-.47-.149-.669.149-.198.297-.768.967-.941 1.165-.173.198-.347.223-.644.074-.297-.149-1.255-.462-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.297-.347.446-.521.151-.172.2-.296.3-.495.099-.198.05-.372-.025-.521-.075-.148-.669-1.611-.916-2.206-.242-.579-.487-.501-.669-.51l-.57-.01c-.198 0-.52.074-.792.372s-1.04 1.016-1.04 2.479 1.065 2.876 1.213 3.074c.149.198 2.095 3.2 5.076 4.487.709.306 1.263.489 1.694.626.712.226 1.36.194 1.872.118.571-.085 1.758-.719 2.006-1.413.248-.695.248-1.29.173-1.414z"/></svg>
                        <span>Bantuan Admin (+62 856-4547-1053)</span>
                    </a>
                    <?php if (!empty($event_gallery_url)): ?>
                    <a href="<?php echo htmlspecialchars($event_gallery_url); ?>" class="btn-link" style="width:100%; margin-top:10px; display:inline-block; text-align:center; font-size:12.5px; color:#94a3b8; text-decoration:none;">
                        ← Kembali ke Halaman Acara
                    </a>
                    <?php endif; ?>
                </div>
            </div>
        </main>

        <!-- Footer -->
        <footer class="scan-footer">
            <p>&copy; <?= date('Y') ?> <a href="https://www.yuhu.co.id" target="_blank">YUHU Photobooth</a>. Hak Cipta Dilindungi.</p>
        </footer>
    </div>

    <script>
        window.TARGET_EVENT = <?php echo json_encode($event_folder ?: null); ?>;
        window.TARGET_EVENT_TITLE = <?php echo json_encode($event_title ?: null); ?>;
        window.TARGET_EVENT_URL = <?php echo json_encode($event_gallery_url ?: null); ?>;
    </script>
    <script src="script.js?v=<?php echo @filemtime(__DIR__ . '/script.js') ?: '2'; ?>"></script>
</body>
</html>
