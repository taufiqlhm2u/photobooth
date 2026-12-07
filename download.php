<?php
// ==========================================
// DOWNLOAD.PHP — STUDIO HASIL, QR CODE & ENDPOINT DOWNLOAD TUNGGAL
// ==========================================

$uploadDir = __DIR__ . '/tmp/';
$maxAgeSeconds = 600; // 10 Menit

function redirectHome(): void
{
    header('Location: index.php');
    exit;
}

if (!is_dir($uploadDir)) {
    mkdir($uploadDir, 0755, true);
    file_put_contents($uploadDir . '.htaccess', "Deny from all\n");
}

// Auto cleanup file kedaluwarsa
$now = time();
foreach (glob($uploadDir . '*') ?: [] as $file) {
    if (!is_file($file) || basename($file) === '.htaccess') {
        continue;
    }
    $name = basename($file);
    if (preg_match('/^(?:strip|session)_(\d+)(?:_[a-f0-9]+)?\.(?:png|json)$/', $name, $m)) {
        if ($now - (int) $m[1] > $maxAgeSeconds) {
            @unlink($file);
        }
    }
}

$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
$basePath = rtrim(dirname($_SERVER['PHP_SELF']), '/\\');
$downloadBaseUrl = $scheme . '://' . $host . ($basePath ? $basePath : '') . '/download.php';

$action = $_GET['action'] ?? '';

// 1. Endpoint Upload Strip/Story PNG ke tmp/ -> Link share mengarah ke /download.php?id=...
if ($action === 'upload' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    if (!isset($_FILES['photo']) || $_FILES['photo']['error'] !== UPLOAD_ERR_OK) {
        echo json_encode(['success' => false, 'error' => 'File foto tidak ditemukan.']);
        exit;
    }

    $timestamp = time();
    $rand = bin2hex(random_bytes(4));
    $filename = 'strip_' . $timestamp . '_' . $rand . '.png';
    $target = $uploadDir . $filename;

    if (move_uploaded_file($_FILES['photo']['tmp_name'], $target)) {
        echo json_encode([
            'success' => true,
            'id' => $filename,
            'url' => $downloadBaseUrl . '?id=' . urlencode($filename),
            'downloadUrl' => 'download.php?id=' . urlencode($filename) . '&dl=1',
        ]);
    } else {
        echo json_encode(['success' => false, 'error' => 'Gagal menyimpan file di server.']);
    }
    exit;
}

// 2. Endpoint Delete Foto Manual
if ($action === 'delete' && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_GET['id'])) {
    header('Content-Type: application/json');
    $id = basename((string) $_GET['id']);
    if (!preg_match('/^strip_(\d+)(?:_[a-f0-9]+)?\.png$/', $id)) {
        echo json_encode(['success' => false, 'error' => 'ID file tidak valid.']);
        exit;
    }

    $filepath = $uploadDir . $id;
    if (is_file($filepath)) {
        if (@unlink($filepath)) {
            echo json_encode(['success' => true]);
        } else {
            echo json_encode(['success' => false, 'error' => 'Gagal menghapus file.']);
        }
    } else {
        echo json_encode(['success' => false, 'error' => 'File tidak ditemukan atau sudah dihapus.']);
    }
    exit;
}

// 3. Cek mode File (?id=strip_...png) — untuk stream file (dl=1 / preview=1) atau halaman QR/Download
$fileId = $_GET['id'] ?? '';
if (is_string($fileId) && $fileId !== '') {
    $filename = basename($fileId);
    if (!preg_match('/^strip_(\d+)(?:_[a-f0-9]+)?\.png$/', $filename, $matches)) {
        redirectHome();
    }
    $filepath = $uploadDir . $filename;
    if (!is_file($filepath) || ($now - (int) $matches[1] > $maxAgeSeconds)) {
        if (is_file($filepath)) {
            @unlink($filepath);
        }
        redirectHome();
    }

    // Jika ?dl=1 atau ?preview=1 -> kirim binary PNG langsung
    $isDownload = isset($_GET['dl']) && $_GET['dl'] === '1';
    $isPreview = isset($_GET['preview']) && $_GET['preview'] === '1';
    if ($isDownload || $isPreview) {
        header('Content-Description: File Transfer');
        header('Content-Type: image/png');
        header('Content-Disposition: ' . ($isPreview ? 'inline' : 'attachment') . '; filename="' . $filename . '"');
        header('Expires: 0');
        header('Cache-Control: must-revalidate');
        header('Pragma: public');
        header('Content-Length: ' . filesize($filepath));
        readfile($filepath);
        exit;
    }

    // Jika dibuka tanpa dl/preview (misal dari scan QR Code) -> tampilkan halaman preview + QR + Download
    $mode = 'shared';
    $shareUrl = $downloadBaseUrl . '?id=' . urlencode($filename);
} else {
    // 4. Cek mode Session (?session=session_...json) setelah foto selesai di index.php
    $sessionParam = $_GET['session'] ?? '';
    if (!is_string($sessionParam) || $sessionParam === '') {
        redirectHome();
    }
    $sessionFile = basename($sessionParam);
    if (!preg_match('/^session_(\d+)(?:_[a-f0-9]+)?\.json$/', $sessionFile, $sm)) {
        redirectHome();
    }
    $sessionPath = $uploadDir . $sessionFile;
    if (!is_file($sessionPath) || ($now - (int) $sm[1] > $maxAgeSeconds)) {
        if (is_file($sessionPath)) {
            @unlink($sessionPath);
        }
        redirectHome();
    }
    $sessionData = json_decode(file_get_contents($sessionPath), true);
    if (!is_array($sessionData) || empty($sessionData['photos']) || count($sessionData['photos']) < 8) {
        redirectHome();
    }
    $mode = 'studio';
    $sessionPhotos = array_slice($sessionData['photos'], 0, 8);
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Download &amp; Share — StudioBooth</title>
  <script src="https://cdn.tailwindcss.com"></script>
  <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@400;500;600&family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <!-- Font untuk background Story (Pacifico, Caveat, Permanent Marker, Playfair) -->
  <link href="https://fonts.googleapis.com/css2?family=Caveat:wght@600;700&family=Pacifico&family=Permanent+Marker&family=Playfair+Display:wght@700;800&display=swap" rel="stylesheet">
  <script>
    tailwind.config = {
      theme: {
        extend: {
          fontFamily: {
            sans: ['"Plus Jakarta Sans"', 'system-ui', 'sans-serif'],
            mono: ['"JetBrains Mono"', 'monospace'],
          }
        }
      }
    }
  </script>
  <style>
    * { border-radius: 0 !important; }
    body {
      font-family: 'Plus Jakarta Sans', system-ui, sans-serif;
      background-color: #F4F4F5;
      color: #18181B;
    }
    @keyframes stripReveal {
      0% { transform: translateY(-12px); opacity: 0; }
      100% { transform: translateY(0); opacity: 1; }
    }
    .strip-slide { animation: stripReveal 0.35s cubic-bezier(0.16, 1, 0.3, 1) forwards; }
    canvas.strip-canvas {
      max-width: 100%;
      max-height: 68vh;
      width: auto;
      height: auto;
      box-shadow: 0 18px 40px -12px rgba(0, 0, 0, 0.22), 0 0 0 1px rgba(0, 0, 0, 0.08);
    }
    .toast {
      position: fixed;
      bottom: 1.5rem;
      left: 50%;
      transform: translateX(-50%) translateY(12px);
      z-index: 120;
      opacity: 0;
      transition: opacity 0.2s ease, transform 0.2s ease;
      pointer-events: none;
    }
    .toast.show {
      opacity: 1;
      transform: translateX(-50%) translateY(0);
    }
  </style>
</head>
<body class="min-h-screen flex flex-col antialiased selection:bg-rose-100 selection:text-rose-900">

  <!-- Toast Notification -->
  <div id="toast" class="toast bg-zinc-900 text-white px-4 py-2.5 shadow-lg text-sm font-medium flex items-center gap-2.5 border border-zinc-700">
    <span id="toastIcon" class="shrink-0"></span>
    <span id="toastMsg"></span>
  </div>

  <!-- Top Navigation -->
  <header class="w-full border-b border-zinc-300 bg-white sticky top-0 z-40">
    <div class="max-w-7xl mx-auto px-4 sm:px-6 h-16 flex items-center justify-between">
      <a href="index.php" class="flex items-center gap-3 group">
        <div class="w-9 h-9 bg-zinc-900 text-white flex items-center justify-center group-hover:bg-rose-600 transition-colors">
          <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke-width="1.75" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" d="M6.827 6.175A2.31 2.31 0 0 1 5.186 7.23c-.38.054-.757.112-1.134.175C2.999 7.58 2.25 8.507 2.25 9.574V18a2.25 2.25 0 0 0 2.25 2.25h15A2.25 2.25 0 0 0 21.75 18V9.574c0-1.067-.75-1.994-1.802-2.169a47.865 47.865 0 0 0-1.134-.175 2.31 2.31 0 0 1-1.64-1.055l-.822-1.316a2.192 2.192 0 0 0-1.736-1.039 48.774 48.774 0 0 0-5.232 0 2.192 2.192 0 0 0-1.736 1.039l-.821 1.316Z" />
            <path stroke-linecap="round" stroke-linejoin="round" d="M16.5 12.75a4.5 4.5 0 1 1-9 0 4.5 4.5 0 0 1 9 0ZM18.75 10.5h.008v.008h-.008V10.5Z" />
          </svg>
        </div>
        <div>
          <span class="font-bold text-base tracking-tight text-zinc-900 block leading-none">StudioBooth</span>
          <span class="text-[11px] font-medium text-zinc-500">Download &amp; Share</span>
        </div>
      </a>
      <a href="index.php" class="inline-flex items-center gap-1.5 px-3.5 py-2 bg-zinc-100 hover:bg-zinc-200 border border-zinc-300 text-zinc-800 text-xs font-semibold transition">
        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke-width="1.75" stroke="currentColor">
          <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" />
        </svg>
        <span>Foto Lagi</span>
      </a>
    </div>
  </header>

  <?php if ($mode === 'shared'): ?>
  <!-- ==================== MODE SHARED (?id=strip_...png dari QR Code) ==================== -->
  <main class="flex-1 flex items-center justify-center p-4 sm:p-6">
    <div class="w-full max-w-2xl bg-white border border-zinc-300 shadow-sm p-6 sm:p-8 flex flex-col items-center">
      <div class="inline-flex items-center gap-1.5 px-3 py-1 bg-amber-50 text-amber-800 border border-amber-300 text-xs font-semibold mb-4">
        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke-width="1.75" stroke="currentColor">
          <path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" />
        </svg>
        <span>Link sementara berlaku 10 menit</span>
      </div>

      <h1 class="text-2xl font-bold tracking-tight text-zinc-900 mb-6">Hasil Foto Photobooth</h1>

      <div class="w-full flex justify-center bg-zinc-100 p-4 sm:p-6 border border-zinc-200 mb-6">
        <img
          src="download.php?id=<?= htmlspecialchars(urlencode($filename), ENT_QUOTES, 'UTF-8') ?>&preview=1"
          alt="Hasil Photobooth"
          class="max-h-[65vh] w-auto shadow-md"
        >
      </div>

      <div class="w-full flex flex-col sm:flex-row items-center justify-center gap-3 mb-6">
        <a
          href="download.php?id=<?= htmlspecialchars(urlencode($filename), ENT_QUOTES, 'UTF-8') ?>&dl=1"
          class="w-full sm:w-auto inline-flex items-center justify-center gap-2 bg-zinc-900 hover:bg-rose-600 text-white font-semibold text-sm px-6 py-3 transition"
        >
          <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke-width="1.75" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75V16.5M16.5 12 12 16.5m0 0L7.5 12m4.5 4.5V3" />
          </svg>
          <span>Download Foto</span>
        </a>

        <button
          id="openDeleteModalBtn"
          type="button"
          class="w-full sm:w-auto inline-flex items-center justify-center gap-2 bg-white hover:bg-red-50 text-red-600 border border-red-300 font-semibold text-sm px-5 py-3 transition"
        >
          <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke-width="1.75" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" d="m14.74 9-.346 9m-4.788 0L9.26 9m9.968-3.21c.342.052.682.107 1.022.166m-1.022-.165L18.16 19.673a2.25 2.25 0 0 1-2.244 2.077H8.084a2.25 2.25 0 0 1-2.244-2.077L4.772 5.79m14.456 0a48.108 48.108 0 0 0-3.478-.397m-12 .562c.34-.059.68-.114 1.022-.165m0 0a48.11 48.11 0 0 1 3.478-.397m7.5 0v-.916c0-1.18-.91-2.164-2.09-2.201a51.964 51.964 0 0 0-3.32 0c-1.18.037-2.09 1.022-2.09 2.201v.916m7.5 0a48.667 48.667 0 0 0-7.5 0" />
          </svg>
          <span>Hapus Foto</span>
        </button>

        <a
          href="index.php"
          class="w-full sm:w-auto inline-flex items-center justify-center gap-2 bg-zinc-100 hover:bg-zinc-200 text-zinc-800 border border-zinc-300 font-semibold text-sm px-5 py-3 transition"
        >
          <span>Buat Strip Sendiri</span>
        </a>
      </div>

      <!-- QR Code untuk link download.php ini -->
      <div class="w-full bg-zinc-50 border border-zinc-300 p-4 flex flex-col sm:flex-row items-center gap-4">
        <div id="sharedQrBox" class="bg-white p-2 border border-zinc-200 shrink-0"></div>
        <div class="flex-1 w-full space-y-1.5">
          <p class="text-xs font-bold text-zinc-800">QR Code Halaman Download</p>
          <p class="text-[11px] text-zinc-500">Scan QR ini dari perangkat lain untuk langsung membuka dan mengunduh foto:</p>
          <input type="text" readonly value="<?= htmlspecialchars($shareUrl, ENT_QUOTES, 'UTF-8') ?>" class="w-full bg-white border border-zinc-300 px-2.5 py-1.5 text-xs font-mono text-zinc-700 focus:outline-none">
        </div>
      </div>
    </div>

    <!-- Delete Confirmation Modal -->
    <div id="deleteModal" class="hidden fixed inset-0 z-50 bg-zinc-950/60 backdrop-blur-sm flex items-center justify-center p-4">
      <div class="bg-white max-w-sm w-full p-6 shadow-xl border border-zinc-300">
        <div class="w-11 h-11 bg-red-50 text-red-600 border border-red-200 flex items-center justify-center mb-4">
          <svg class="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke-width="1.75" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126ZM12 15.75h.007v.008H12v-.008Z" />
          </svg>
        </div>
        <h3 class="text-lg font-bold text-zinc-900">Hapus foto permanen?</h3>
        <p class="text-sm text-zinc-500 mt-1">Foto ini akan langsung dihapus dari server.</p>
        <div class="flex items-center justify-end gap-2.5 mt-6">
          <button id="cancelDeleteBtn" type="button" class="px-4 py-2 text-sm font-semibold text-zinc-700 border border-zinc-300 hover:bg-zinc-100 transition">Batal</button>
          <button id="confirmDeleteBtn" type="button" class="px-4 py-2 text-sm font-semibold bg-red-600 hover:bg-red-700 text-white transition">Ya, Hapus</button>
        </div>
      </div>
    </div>

    <script>
      (function() {
        new QRCode(document.getElementById('sharedQrBox'), {
          text: <?= json_encode($shareUrl) ?>,
          width: 112,
          height: 112,
          colorDark: '#18181B',
          colorLight: '#FFFFFF',
          correctLevel: QRCode.CorrectLevel.M
        });

        const modal = document.getElementById('deleteModal');
        const openBtn = document.getElementById('openDeleteModalBtn');
        const cancelBtn = document.getElementById('cancelDeleteBtn');
        const confirmBtn = document.getElementById('confirmDeleteBtn');
        const fileId = <?= json_encode($filename) ?>;

        openBtn.addEventListener('click', () => modal.classList.remove('hidden'));
        cancelBtn.addEventListener('click', () => modal.classList.add('hidden'));
        modal.addEventListener('click', (e) => { if (e.target === modal) modal.classList.add('hidden'); });

        confirmBtn.addEventListener('click', async () => {
          confirmBtn.disabled = true;
          confirmBtn.textContent = 'Menghapus...';
          try {
            const res = await fetch(`download.php?action=delete&id=${encodeURIComponent(fileId)}`, { method: 'POST' });
            const data = await res.json();
            if (data.success) {
              window.location.href = 'index.php';
            } else {
              modal.classList.add('hidden');
              confirmBtn.disabled = false;
              confirmBtn.textContent = 'Ya, Hapus';
            }
          } catch (err) {
            modal.classList.add('hidden');
            confirmBtn.disabled = false;
            confirmBtn.textContent = 'Ya, Hapus';
          }
        });
      })();
    </script>
  </main>

  <?php else: ?>
  <!-- ==================== MODE STUDIO (?session=...) ==================== -->
  <main class="flex-1 max-w-7xl w-full mx-auto px-4 sm:px-6 py-8">
    <div class="grid grid-cols-1 lg:grid-cols-12 gap-8 items-start">

      <!-- Left: Preview Story IG & 2 Strip -->
      <div class="lg:col-span-7 bg-white border border-zinc-300 p-5 sm:p-6 shadow-sm space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-zinc-200 pb-4">
          <div class="flex items-center gap-1 bg-zinc-100 p-1 border border-zinc-200">
            <button type="button" id="tabStoryBtn" class="px-3.5 py-1.5 text-xs font-bold bg-zinc-900 text-white transition">Preview Story IG</button>
            <button type="button" id="tabStripsBtn" class="px-3.5 py-1.5 text-xs font-bold text-zinc-600 hover:text-zinc-900 transition">2 Strip (4+4)</button>
          </div>
          <button type="button" id="openZoomBtn" class="inline-flex items-center gap-1.5 px-3.5 py-1.5 text-xs font-semibold bg-white border border-zinc-300 hover:bg-zinc-50 text-zinc-800 transition">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke-width="1.75" stroke="currentColor">
              <path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607ZM10.5 7.5v6m3-3h-6" />
            </svg>
            <span>Zoom &amp; Cek Foto</span>
          </button>
        </div>

        <div id="storyPreviewView" class="flex flex-col items-center gap-2 bg-zinc-100 p-4 sm:p-6 border border-zinc-200">
          <span class="text-[11px] font-mono font-semibold text-zinc-500 uppercase tracking-wider">Instagram Story (1080 × 1920)</span>
          <div id="storyCanvasContainer" class="cursor-zoom-in flex justify-center w-full" title="Klik untuk zoom"></div>
        </div>

        <div id="dualStripsView" class="hidden grid grid-cols-2 gap-4 sm:gap-6 items-start justify-items-center bg-zinc-100 p-4 sm:p-6 border border-zinc-200">
          <div class="flex flex-col items-center gap-2 w-full">
            <span class="text-[11px] font-mono font-semibold text-zinc-500 uppercase tracking-wider">Strip 1 (Foto 1–4)</span>
            <div id="strip1Container" class="cursor-zoom-in flex justify-center w-full" title="Klik untuk zoom"></div>
          </div>
          <div class="flex flex-col items-center gap-2 w-full">
            <span class="text-[11px] font-mono font-semibold text-zinc-500 uppercase tracking-wider">Strip 2 (Foto 5–8)</span>
            <div id="strip2Container" class="cursor-zoom-in flex justify-center w-full" title="Klik untuk zoom"></div>
          </div>
        </div>
      </div>

      <!-- Right: Controls Panel -->
      <div class="lg:col-span-5 bg-white border border-zinc-300 p-6 shadow-sm space-y-6 lg:sticky lg:top-24">
        <div class="border-b border-zinc-200 pb-4">
          <div class="inline-flex items-center gap-1.5 px-2.5 py-1 bg-emerald-50 text-emerald-700 border border-emerald-200 text-xs font-semibold mb-2">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
              <path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75 11.25 15 15 9.75M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" />
            </svg>
            <span>8 Foto Siap Diatur</span>
          </div>
          <h1 class="text-2xl font-bold text-zinc-900">Atur Frame &amp; Unduh</h1>
          <p class="text-xs text-zinc-500 mt-1">Klik foto di sebelah kiri kapan saja untuk zoom dan cek detail wajah.</p>
        </div>

        <!-- 1. Frame Selector -->
        <div class="space-y-2.5">
          <span class="text-xs font-bold uppercase tracking-wider text-zinc-600 block">1. Pilih Template Frame</span>
          <div id="resultFrameThumbs" class="grid grid-cols-3 gap-2"></div>
        </div>

        <!-- 2. Posisi Strip Story IG -->
        <div class="space-y-2.5">
          <div class="flex items-center justify-between">
            <span class="text-xs font-bold uppercase tracking-wider text-zinc-600">2. Posisi Strip (Story IG)</span>
            <span class="text-[11px] font-mono text-zinc-500">Default: Acak</span>
          </div>
          <div id="storyLayoutButtons" class="grid grid-cols-3 sm:grid-cols-5 gap-1.5"></div>
        </div>

        <!-- 3. Background Story IG -->
        <div class="space-y-2.5">
          <div class="flex items-center justify-between">
            <span class="text-xs font-bold uppercase tracking-wider text-zinc-600">3. Background Story IG</span>
            <label class="inline-flex items-center gap-1 px-2 py-0.5 border border-zinc-300 bg-zinc-50 hover:bg-zinc-100 cursor-pointer text-[11px] font-semibold text-zinc-700">
              <input id="storyBgPicker" type="color" value="#0F2F24" class="w-3.5 h-3.5 p-0 border-0 bg-transparent cursor-pointer">
              <span>Polos</span>
            </label>
          </div>
          <div id="storyBgButtons" class="grid grid-cols-5 gap-1.5"></div>
        </div>

        <!-- 4. Download -->
        <div class="space-y-2.5 pt-1">
          <span class="text-xs font-bold uppercase tracking-wider text-zinc-600 block">4. Download Foto</span>
          <button
            id="downloadStoryBtn"
            type="button"
            class="w-full inline-flex items-center justify-center gap-2 bg-zinc-900 hover:bg-rose-600 text-white font-semibold text-sm px-5 py-3.5 transition disabled:opacity-60"
          >
            <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke-width="1.75" stroke="currentColor">
              <path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75V16.5M16.5 12 12 16.5m0 0L7.5 12m4.5 4.5V3" />
            </svg>
            <span>Download Story IG (2 Strip)</span>
          </button>

          <div class="grid grid-cols-2 gap-2">
            <button id="downloadStrip1Btn" type="button" class="inline-flex items-center justify-center gap-1.5 bg-zinc-100 hover:bg-zinc-200 border border-zinc-300 text-zinc-900 font-semibold text-xs sm:text-sm px-3 py-3 transition disabled:opacity-60">
              <svg class="w-4 h-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="1.75" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75V16.5M16.5 12 12 16.5m0 0L7.5 12m4.5 4.5V3" />
              </svg>
              <span>Download Strip 1</span>
            </button>
            <button id="downloadStrip2Btn" type="button" class="inline-flex items-center justify-center gap-1.5 bg-zinc-100 hover:bg-zinc-200 border border-zinc-300 text-zinc-900 font-semibold text-xs sm:text-sm px-3 py-3 transition disabled:opacity-60">
              <svg class="w-4 h-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="1.75" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75V16.5M16.5 12 12 16.5m0 0L7.5 12m4.5 4.5V3" />
              </svg>
              <span>Download Strip 2</span>
            </button>
          </div>
        </div>

        <!-- 5. QR Code & Link Share (/download.php?id=...) -->
        <div class="space-y-2.5 border-t border-zinc-200 pt-4">
          <span class="text-xs font-bold uppercase tracking-wider text-zinc-600 block">5. QR Code &amp; Link Download</span>
          <div class="grid grid-cols-3 gap-2">
            <button type="button" data-share-target="story" class="share-qr-btn bg-white hover:bg-zinc-50 border border-zinc-300 text-zinc-800 font-semibold text-xs py-2.5 px-2 transition inline-flex items-center justify-center gap-1">
              <span>QR Story IG</span>
            </button>
            <button type="button" data-share-target="strip1" class="share-qr-btn bg-white hover:bg-zinc-50 border border-zinc-300 text-zinc-800 font-semibold text-xs py-2.5 px-2 transition inline-flex items-center justify-center gap-1">
              <span>QR Strip 1</span>
            </button>
            <button type="button" data-share-target="strip2" class="share-qr-btn bg-white hover:bg-zinc-50 border border-zinc-300 text-zinc-800 font-semibold text-xs py-2.5 px-2 transition inline-flex items-center justify-center gap-1">
              <span>QR Strip 2</span>
            </button>
          </div>

          <div id="shareResultBox" class="hidden bg-zinc-50 border border-zinc-300 p-4 space-y-3">
            <div class="flex items-center justify-between text-xs font-semibold text-zinc-700">
              <span id="shareTargetLabel">QR &amp; Link Download</span>
              <span class="text-emerald-600 font-mono">10 MENIT</span>
            </div>
            <div class="flex flex-col sm:flex-row items-center gap-4">
              <div id="qrCodeContainer" class="bg-white p-2 border border-zinc-200 shrink-0"></div>
              <div class="flex-1 w-full space-y-2">
                <p class="text-[11px] text-zinc-500">Scan QR Code atau salin link <code>download.php</code> ini:</p>
                <div class="flex items-center gap-1.5">
                  <input id="shareUrlInput" type="text" readonly class="flex-1 min-w-0 bg-white border border-zinc-300 px-2.5 py-1.5 text-xs font-mono text-zinc-700 focus:outline-none">
                  <button id="copyShareUrlBtn" type="button" class="inline-flex items-center gap-1 bg-zinc-900 hover:bg-zinc-800 text-white text-xs font-semibold px-3 py-1.5 transition shrink-0">
                    <span>Salin</span>
                  </button>
                </div>
              </div>
            </div>
          </div>
        </div>

        <a href="index.php" class="w-full inline-flex items-center justify-center gap-2 bg-white hover:bg-zinc-50 text-zinc-700 border border-zinc-300 font-semibold text-sm px-4 py-3 transition">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke-width="1.75" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" d="M16.023 9.348h4.992v-.001M2.985 19.644v-4.992m0 0h4.992m-4.993 0 3.181 3.183a8.25 8.25 0 0 0 13.803-3.7M4.031 9.865a8.25 8.25 0 0 1 13.803-3.7l3.181 3.182m0-4.991v4.99" />
          </svg>
          <span>Foto Ulang (Sesi Baru)</span>
        </a>
      </div>
    </div>
  </main>

  <!-- ZOOM LIGHTBOX MODAL -->
  <div id="zoomModal" class="hidden fixed inset-0 z-50 bg-zinc-950/90 flex flex-col">
    <div class="flex items-center justify-between px-4 sm:px-6 h-14 bg-zinc-900 border-b border-zinc-800 text-white shrink-0">
      <div class="flex items-center gap-2">
        <button type="button" data-zoom-target="story" class="zoom-tab-btn px-3 py-1.5 text-xs font-semibold bg-white text-zinc-900">Story IG</button>
        <button type="button" data-zoom-target="strip1" class="zoom-tab-btn px-3 py-1.5 text-xs font-semibold bg-zinc-800 text-zinc-300 hover:text-white">Strip 1</button>
        <button type="button" data-zoom-target="strip2" class="zoom-tab-btn px-3 py-1.5 text-xs font-semibold bg-zinc-800 text-zinc-300 hover:text-white">Strip 2</button>
      </div>
      <div class="flex items-center gap-2">
        <button type="button" id="zoomOutBtn" class="px-2.5 py-1 bg-zinc-800 hover:bg-zinc-700 text-xs font-mono border border-zinc-700">-</button>
        <span id="zoomLevelText" class="text-xs font-mono w-12 text-center">100%</span>
        <button type="button" id="zoomInBtn" class="px-2.5 py-1 bg-zinc-800 hover:bg-zinc-700 text-xs font-mono border border-zinc-700">+</button>
        <button type="button" id="closeZoomBtn" class="ml-3 px-3 py-1 bg-rose-600 hover:bg-rose-700 text-xs font-semibold">Tutup</button>
      </div>
    </div>
    <div class="flex-1 overflow-auto p-6 flex items-start justify-center">
      <img id="zoomImage" alt="Zoom Preview" class="transition-transform duration-150 origin-top shadow-2xl max-w-none">
    </div>
  </div>

  <script>
    const RAW_PHOTOS = <?= json_encode($sessionPhotos) ?>;

    const ICONS = {
      check: '<svg class="w-4 h-4 text-emerald-400" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" /></svg>',
      error: '<svg class="w-4 h-4 text-rose-400" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m9-.75a9 9 0 1 1-18 0 9 9 0 0 1 18 0Zm-9 3.75h.008v.008H12v-.008Z" /></svg>',
      info: '<svg class="w-4 h-4 text-zinc-300" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="m11.25 11.25.041-.02a.75.75 0 0 1 1.063.852l-.708 2.836a.75.75 0 0 0 1.063.853l.041-.021M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Zm-9-3.75h.008v.008H12V8.25Z" /></svg>'
    };

    const state = {
      frameIndex: 0,
      storyBgMode: 'preset',
      storyBgIndex: 0, // diacak saat DOMContentLoaded
      storyBgColor: '#0F2F24',
      storyLayoutIndex: Math.floor(Math.random() * 4), // Default acak (bukan Tegak)
      photos: [],
      canvases: { strip1: null, strip2: null, story: null },
      uploads: { strip1: null, strip2: null, story: null },
      zoomTarget: 'story',
      zoomScale: 1
    };

    const $ = id => document.getElementById(id);

    function toast(msg, type = 'info') {
      const t = $('toast');
      $('toastIcon').innerHTML = ICONS[type] || ICONS.info;
      $('toastMsg').textContent = msg;
      t.classList.add('show');
      clearTimeout(t._to);
      t._to = setTimeout(() => t.classList.remove('show'), 3200);
    }

    function mulberry32(seed) {
      return function() {
        let t = seed += 0x6D2B79F5;
        t = Math.imul(t ^ (t >>> 15), t | 1);
        t ^= t + Math.imul(t ^ (t >>> 7), t | 61);
        return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
      };
    }

    const FRAMES = [
      {
        name: 'Classic White',
        bg: '#FFFFFF',
        photoMat: '#F4F4F5',
        drawDecor: (ctx, w, h, scale) => {
          ctx.strokeStyle = '#E4E4E7';
          ctx.lineWidth = Math.max(2, 4 * scale);
          ctx.strokeRect(12 * scale, 12 * scale, w - 24 * scale, h - 24 * scale);
        }
      },
      {
        name: 'Film Strip',
        bg: '#111113',
        photoMat: '#FFFFFF',
        drawDecor: (ctx, w, h, scale) => {
          const sw = 22 * scale, sh = 14 * scale, step = 38 * scale, padX = 18 * scale;
          ctx.fillStyle = '#27272A';
          for (let y = 24 * scale; y < h - 24 * scale; y += step) {
            ctx.fillRect(padX, y, sw, sh);
            ctx.fillRect(w - padX - sw, y, sw, sh);
          }
        }
      },
      {
        name: 'Crimson',
        bg: '#881337',
        photoMat: '#FFF1F2',
        drawDecor: (ctx, w, h, scale) => {
          const rand = mulberry32(101);
          ctx.strokeStyle = 'rgba(255, 241, 242, 0.28)';
          ctx.lineWidth = Math.max(1.5, 2 * scale);
          ctx.strokeRect(20 * scale, 20 * scale, w - 40 * scale, h - 40 * scale);
          ctx.fillStyle = 'rgba(255, 255, 255, 0.35)';
          for (let i = 0; i < 28; i++) {
            ctx.beginPath();
            ctx.arc(rand() * w, rand() * h, (1.5 + rand() * 2.5) * scale, 0, Math.PI * 2);
            ctx.fill();
          }
        }
      },
      {
        name: 'Warm Cream',
        bg: '#FAF5EE',
        photoMat: '#FFFFFF',
        drawDecor: (ctx, w, h, scale) => {
          const b = 18 * scale;
          ctx.strokeStyle = '#D6C7B2';
          ctx.lineWidth = Math.max(2, 3 * scale);
          ctx.strokeRect(b, b, w - b * 2, h - b * 2);
        }
      },
      {
        name: 'Sage Pine',
        bg: '#143D32',
        photoMat: '#F8FAFC',
        drawDecor: (ctx, w, h, scale) => {
          const rand = mulberry32(202);
          ctx.strokeStyle = 'rgba(212, 175, 55, 0.45)';
          ctx.lineWidth = Math.max(1.5, 2.5 * scale);
          ctx.strokeRect(20 * scale, 20 * scale, w - 40 * scale, h - 40 * scale);
          ctx.fillStyle = 'rgba(212, 175, 55, 0.4)';
          for (let i = 0; i < 24; i++) {
            const x = rand() * w, y = rand() * h, s = (2 + rand() * 3) * scale;
            ctx.beginPath();
            ctx.moveTo(x, y - s); ctx.lineTo(x + s, y); ctx.lineTo(x, y + s); ctx.lineTo(x - s, y);
            ctx.closePath(); ctx.fill();
          }
        }
      },
      {
        name: 'Obsidian Gold',
        bg: '#09090B',
        photoMat: '#FFFFFF',
        drawDecor: (ctx, w, h, scale) => {
          const rand = mulberry32(303);
          ctx.strokeStyle = 'rgba(201, 162, 75, 0.5)';
          ctx.lineWidth = Math.max(1.5, 2.5 * scale);
          ctx.strokeRect(20 * scale, 20 * scale, w - 40 * scale, h - 40 * scale);
          ctx.fillStyle = 'rgba(229, 193, 88, 0.45)';
          for (let i = 0; i < 36; i++) {
            ctx.beginPath();
            ctx.arc(rand() * w, rand() * h, (1.2 + rand() * 2) * scale, 0, Math.PI * 2);
            ctx.fill();
          }
        }
      }
    ];

    const STORY_LAYOUTS = [
      { name: 'Miring A', s1: { x: 325, y: 880, deg: -4.5 }, s2: { x: 760, y: 1055, deg: 4.2 }, w: 455 },
      { name: 'Miring B', s1: { x: 325, y: 1055, deg: 3.8 }, s2: { x: 760, y: 880, deg: -4.5 }, w: 455 },
      { name: 'Silang',   s1: { x: 390, y: 905, deg: -6.5 }, s2: { x: 695, y: 1025, deg: 6.5 }, w: 445 },
      { name: 'Tingkat',  s1: { x: 340, y: 850, deg: -2.5 }, s2: { x: 745, y: 1080, deg: -2.5 }, w: 450 },
      { name: 'Tegak',    s1: { x: 300, y: 960, deg: 0 },    s2: { x: 780, y: 960, deg: 0 },     w: 450 }
    ];

    // ==========================================================
    // BACKGROUND STORY IG — gaya scrapbook / Canva
    // Tiap tema punya 2 layer:
    //   draw(ctx,w,h)       -> layer BELAKANG strip (background)
    //   front(ctx,w,h,A)    -> layer DEPAN strip (stiker, tape, bunga, dll)
    // A.p1(u,v) / A.p2(u,v) -> titik di strip 1 / 2 (u,v: -1..1, 0,0 = tengah)
    // ==========================================================

    function sbRand(seed) {
      return function () {
        let t = seed += 0x6D2B79F5;
        t = Math.imul(t ^ (t >>> 15), t | 1);
        t ^= t + Math.imul(t ^ (t >>> 7), t | 61);
        return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
      };
    }

    function sbDate() {
      return new Date().toLocaleDateString('id-ID', { day: 'numeric', month: 'long', year: 'numeric' });
    }

    function sbAnchor(cfg, dw, dh) {
      const t = (cfg.deg * Math.PI) / 180, c = Math.cos(t), s = Math.sin(t);
      return (u, v) => {
        const lx = (u * dw) / 2, ly = (v * dh) / 2;
        return [cfg.x + lx * c - ly * s, cfg.y + lx * s + ly * c];
      };
    }

    function sbText(ctx, txt, x, y, font, color, deg = 0, align = 'center', stroke = null) {
      ctx.save();
      ctx.translate(x, y);
      ctx.rotate((deg * Math.PI) / 180);
      ctx.font = font;
      ctx.textAlign = align;
      ctx.textBaseline = 'middle';
      if (stroke) {
        ctx.lineWidth = stroke.w; ctx.strokeStyle = stroke.c; ctx.lineJoin = 'round';
        ctx.strokeText(txt, 0, 0);
      }
      ctx.fillStyle = color;
      ctx.fillText(txt, 0, 0);
      ctx.restore();
    }

    function sbGrain(ctx, w, h, seed, alpha = 0.05, n = 5000) {
      const r = sbRand(seed);
      for (let i = 0; i < n; i++) {
        ctx.fillStyle = r() > 0.5 ? `rgba(0,0,0,${alpha})` : `rgba(255,255,255,${alpha})`;
        ctx.fillRect(r() * w, r() * h, 1 + r() * 2.5, 1 + r() * 2.5);
      }
    }

    function sbSparkle(ctx, x, y, r, color, rot = 0) {
      ctx.save(); ctx.translate(x, y); ctx.rotate(rot); ctx.fillStyle = color;
      ctx.beginPath();
      ctx.moveTo(0, -r);
      ctx.quadraticCurveTo(r * 0.12, -r * 0.12, r, 0);
      ctx.quadraticCurveTo(r * 0.12, r * 0.12, 0, r);
      ctx.quadraticCurveTo(-r * 0.12, r * 0.12, -r, 0);
      ctx.quadraticCurveTo(-r * 0.12, -r * 0.12, 0, -r);
      ctx.fill(); ctx.restore();
    }

    function sbStar(ctx, x, y, r, color, rot = 0, outline = 'rgba(0,0,0,0.18)') {
      ctx.save(); ctx.translate(x, y); ctx.rotate(rot);
      ctx.fillStyle = color; ctx.strokeStyle = outline; ctx.lineWidth = r * 0.12; ctx.lineJoin = 'round';
      ctx.beginPath();
      for (let i = 0; i < 10; i++) {
        const a = -Math.PI / 2 + (i * Math.PI) / 5, rr = i % 2 ? r * 0.48 : r;
        const px = Math.cos(a) * rr, py = Math.sin(a) * rr;
        if (i) ctx.lineTo(px, py); else ctx.moveTo(px, py);
      }
      ctx.closePath(); ctx.fill(); ctx.stroke(); ctx.restore();
    }

    function sbHeart(ctx, x, y, s, color, rot = 0) {
      ctx.save(); ctx.translate(x, y); ctx.rotate(rot); ctx.scale(s, s);
      ctx.fillStyle = color;
      ctx.beginPath();
      ctx.moveTo(0, 30);
      ctx.bezierCurveTo(-60, -10, -30, -50, 0, -20);
      ctx.bezierCurveTo(30, -50, 60, -10, 0, 30);
      ctx.fill(); ctx.restore();
    }

    function sbCherry(ctx, x, y, s, rot = 0) {
      ctx.save(); ctx.translate(x, y); ctx.rotate(rot); ctx.scale(s, s);
      ctx.strokeStyle = '#3F7D3A'; ctx.lineWidth = 5; ctx.lineCap = 'round';
      ctx.beginPath();
      ctx.moveTo(-22, 30); ctx.quadraticCurveTo(-18, -20, 10, -50);
      ctx.moveTo(24, 34); ctx.quadraticCurveTo(22, -15, 10, -50);
      ctx.stroke();
      ctx.fillStyle = '#4C9A3E';
      ctx.beginPath(); ctx.ellipse(28, -52, 22, 9, -0.4, 0, Math.PI * 2); ctx.fill();
      [[-22, 38], [24, 42]].forEach(([cx, cy]) => {
        ctx.fillStyle = '#D91E36'; ctx.beginPath(); ctx.arc(cx, cy, 24, 0, Math.PI * 2); ctx.fill();
        ctx.fillStyle = 'rgba(255,255,255,0.55)'; ctx.beginPath(); ctx.ellipse(cx - 8, cy - 9, 6, 4, -0.6, 0, Math.PI * 2); ctx.fill();
      });
      ctx.restore();
    }

    function sbBow(ctx, x, y, s, color = '#F9A8C0', rot = 0) {
      ctx.save(); ctx.translate(x, y); ctx.rotate(rot); ctx.scale(s, s);
      ctx.fillStyle = color; ctx.strokeStyle = 'rgba(0,0,0,0.14)'; ctx.lineWidth = 3; ctx.lineJoin = 'round';
      ctx.beginPath(); ctx.moveTo(-4, 6); ctx.lineTo(-34, 62); ctx.lineTo(-14, 56); ctx.lineTo(-4, 70); ctx.lineTo(6, 6); ctx.closePath(); ctx.fill(); ctx.stroke();
      ctx.beginPath(); ctx.moveTo(4, 6); ctx.lineTo(34, 62); ctx.lineTo(14, 56); ctx.lineTo(4, 70); ctx.lineTo(-6, 6); ctx.closePath(); ctx.fill(); ctx.stroke();
      ctx.beginPath(); ctx.moveTo(0, 0); ctx.bezierCurveTo(-30, -46, -84, -34, -72, 4); ctx.bezierCurveTo(-64, 34, -26, 22, 0, 0); ctx.fill(); ctx.stroke();
      ctx.beginPath(); ctx.moveTo(0, 0); ctx.bezierCurveTo(30, -46, 84, -34, 72, 4); ctx.bezierCurveTo(64, 34, 26, 22, 0, 0); ctx.fill(); ctx.stroke();
      ctx.beginPath(); ctx.ellipse(0, 0, 13, 15, 0, 0, Math.PI * 2); ctx.fill(); ctx.stroke();
      ctx.restore();
    }

    function sbDaisy(ctx, x, y, s, petal = '#FFFFFF', center = '#FACC15', n = 8, rot = 0) {
      ctx.save(); ctx.translate(x, y); ctx.rotate(rot); ctx.scale(s, s);
      ctx.shadowColor = 'rgba(0,0,0,0.2)'; ctx.shadowBlur = 8; ctx.shadowOffsetY = 3;
      ctx.fillStyle = petal; ctx.strokeStyle = 'rgba(0,0,0,0.15)'; ctx.lineWidth = 2;
      for (let i = 0; i < n; i++) {
        ctx.save(); ctx.rotate((i * Math.PI * 2) / n);
        ctx.beginPath(); ctx.ellipse(0, -34, 15, 26, 0, 0, Math.PI * 2); ctx.fill(); ctx.stroke();
        ctx.restore();
      }
      ctx.shadowColor = 'transparent';
      ctx.fillStyle = center; ctx.beginPath(); ctx.arc(0, 0, 18, 0, Math.PI * 2); ctx.fill(); ctx.stroke();
      ctx.restore();
    }

    function sbRose(ctx, x, y, s, rot = 0) {
      ctx.save(); ctx.translate(x, y); ctx.rotate(rot); ctx.scale(s, s);
      ctx.fillStyle = '#3F6B3A';
      ctx.beginPath(); ctx.ellipse(-48, 26, 30, 12, 0.6, 0, Math.PI * 2); ctx.fill();
      ctx.beginPath(); ctx.ellipse(48, 30, 30, 12, -0.6, 0, Math.PI * 2); ctx.fill();
      ctx.fillStyle = '#9B1B30'; ctx.beginPath(); ctx.arc(0, 0, 42, 0, Math.PI * 2); ctx.fill();
      ctx.strokeStyle = '#5E0F1E'; ctx.lineWidth = 4; ctx.lineCap = 'round';
      for (let i = 0; i < 4; i++) { ctx.beginPath(); ctx.arc(0, 0, 36 - i * 9, i * 1.3, i * 1.3 + 4.2); ctx.stroke(); }
      ctx.fillStyle = 'rgba(255,255,255,0.15)'; ctx.beginPath(); ctx.ellipse(-12, -14, 14, 8, -0.6, 0, Math.PI * 2); ctx.fill();
      ctx.restore();
    }

    function sbTape(ctx, x, y, w, h, deg, color = 'rgba(253,224,160,0.85)') {
      ctx.save(); ctx.translate(x, y); ctx.rotate((deg * Math.PI) / 180);
      ctx.shadowColor = 'rgba(0,0,0,0.2)'; ctx.shadowBlur = 8; ctx.shadowOffsetY = 3;
      ctx.fillStyle = color;
      const n = Math.max(3, Math.round(h / 7));
      ctx.beginPath();
      ctx.moveTo(-w / 2, -h / 2); ctx.lineTo(w / 2, -h / 2);
      for (let i = 1; i <= n; i++) ctx.lineTo(w / 2 + (i % 2 ? -5 : 0), -h / 2 + (h * i) / n);
      ctx.lineTo(-w / 2, h / 2);
      for (let i = n - 1; i >= 0; i--) ctx.lineTo(-w / 2 + (i % 2 ? 5 : 0), -h / 2 + (h * i) / n);
      ctx.closePath(); ctx.fill();
      ctx.restore();
    }

    function sbPaper(ctx, x, y, w, h, deg, color, seed = 1, o = {}) {
      const r = sbRand(seed), j = o.jag ?? 7, st = 18;
      ctx.save(); ctx.translate(x, y); ctx.rotate((deg * Math.PI) / 180);
      ctx.shadowColor = 'rgba(0,0,0,0.28)'; ctx.shadowBlur = 16; ctx.shadowOffsetY = 6;
      ctx.fillStyle = color; ctx.beginPath();
      const hw = w / 2, hh = h / 2; let first = true;
      const add = (px, py) => { if (first) { ctx.moveTo(px, py); first = false; } else ctx.lineTo(px, py); };
      for (let px = -hw; px <= hw; px += st) add(px, -hh + (r() - 0.5) * j * 2);
      for (let py = -hh; py <= hh; py += st) add(hw + (r() - 0.5) * j * 2, py);
      for (let px = hw; px >= -hw; px -= st) add(px, hh + (r() - 0.5) * j * 2);
      for (let py = hh; py >= -hh; py -= st) add(-hw + (r() - 0.5) * j * 2, py);
      ctx.closePath(); ctx.fill();
      ctx.restore();
    }

    function sbCloud(ctx, x, y, s, color = '#FFFFFF') {
      ctx.save(); ctx.translate(x, y); ctx.scale(s, s);
      ctx.shadowColor = 'rgba(60,120,200,0.25)'; ctx.shadowBlur = 14; ctx.shadowOffsetY = 5;
      ctx.fillStyle = color; ctx.beginPath();
      [[-52, 14, 30], [-16, -6, 42], [28, 0, 38], [58, 16, 28]].forEach(([cx, cy, r]) => { ctx.moveTo(cx + r, cy); ctx.arc(cx, cy, r, 0, Math.PI * 2); });
      ctx.fill(); ctx.fillRect(-52, 14, 110, 30);
      ctx.restore();
    }

    function sbSpiral(ctx, x, y, r, color, lw = 8) {
      ctx.save(); ctx.strokeStyle = color; ctx.lineWidth = lw; ctx.lineCap = 'round'; ctx.beginPath();
      const max = Math.PI * 6;
      for (let a = 0; a < max; a += 0.15) {
        const rr = (r * a) / max, px = x + Math.cos(a) * rr, py = y + Math.sin(a) * rr;
        if (a === 0) ctx.moveTo(px, py); else ctx.lineTo(px, py);
      }
      ctx.stroke(); ctx.restore();
    }

    function sbWaves(ctx, w, h, c1, c2, period, amp, bandH) {
      ctx.fillStyle = c1; ctx.fillRect(0, 0, w, h); ctx.fillStyle = c2;
      for (let y0 = -bandH; y0 < h + bandH; y0 += bandH * 2) {
        ctx.beginPath();
        for (let x = 0; x <= w; x += 10) {
          const y = y0 + amp * Math.sin((x / period) * Math.PI * 2);
          if (x === 0) ctx.moveTo(x, y); else ctx.lineTo(x, y);
        }
        for (let x = w; x >= 0; x -= 10) ctx.lineTo(x, y0 + bandH + amp * Math.sin((x / period) * Math.PI * 2));
        ctx.closePath(); ctx.fill();
      }
    }

    function sbFilmBand(ctx, x, y, w, h, deg) {
      ctx.save(); ctx.translate(x, y); ctx.rotate((deg * Math.PI) / 180);
      ctx.shadowColor = 'rgba(0,0,0,0.35)'; ctx.shadowBlur = 18; ctx.shadowOffsetY = 6;
      ctx.fillStyle = '#0E0E10'; ctx.fillRect(-w / 2, -h / 2, w, h);
      ctx.shadowColor = 'transparent';
      ctx.fillStyle = '#E5E7EB';
      for (let xx = -w / 2 + 14; xx < w / 2 - 14; xx += 26) {
        ctx.fillRect(xx, -h / 2 + 8, 14, 10); ctx.fillRect(xx, h / 2 - 18, 14, 10);
      }
      const cw = h * 1.15; let k = 0;
      for (let xx = -w / 2 + 10; xx < w / 2 - 10; xx += cw + 10, k++) {
        ctx.fillStyle = ['#7C93B3', '#B8C6D9', '#5F7898'][k % 3];
        ctx.fillRect(xx, -h / 2 + 28, cw, h - 56);
      }
      ctx.restore();
    }

    function sbSnow(ctx, w, h, count, color, seed) {
      const r = sbRand(seed); ctx.fillStyle = color;
      for (let i = 0; i < count; i++) { ctx.beginPath(); ctx.arc(r() * w, r() * h, 2 + r() * 5, 0, Math.PI * 2); ctx.fill(); }
    }

    function sbPine(ctx, cx, baseY, s) {
      ctx.save(); ctx.translate(cx, baseY); ctx.scale(s, s);
      ctx.fillStyle = '#5C3A21'; ctx.fillRect(-16, -34, 32, 34);
      [{ y: -30, w: 120, h: 95, col: '#14532D' }, { y: -88, w: 96, h: 85, col: '#166534' }, { y: -140, w: 72, h: 75, col: '#15803D' }].forEach(l => {
        ctx.fillStyle = l.col; ctx.beginPath(); ctx.moveTo(0, l.y - l.h); ctx.lineTo(l.w / 2, l.y); ctx.lineTo(-l.w / 2, l.y); ctx.closePath(); ctx.fill();
      });
      sbStar(ctx, 0, -224, 22, '#FACC15', 0, 'rgba(0,0,0,0.1)');
      [[-28, -52, '#EF4444'], [26, -48, '#FACC15'], [-18, -110, '#FACC15'], [20, -104, '#EF4444'], [0, -160, '#EF4444']].forEach(([ox, oy, oc]) => {
        ctx.fillStyle = oc; ctx.beginPath(); ctx.arc(ox, oy, 7, 0, Math.PI * 2); ctx.fill();
      });
      ctx.restore();
    }

    function sbHolly(ctx, cx, cy, s, rot = 0) {
      ctx.save(); ctx.translate(cx, cy); ctx.rotate(rot); ctx.scale(s, s);
      ctx.fillStyle = '#15803D';
      ctx.beginPath(); ctx.ellipse(-18, 4, 22, 10, -0.5, 0, Math.PI * 2); ctx.fill();
      ctx.beginPath(); ctx.ellipse(18, 4, 22, 10, 0.5, 0, Math.PI * 2); ctx.fill();
      ctx.fillStyle = '#DC2626';
      ctx.beginPath(); ctx.arc(0, 0, 7, 0, Math.PI * 2); ctx.arc(-9, 8, 6, 0, Math.PI * 2); ctx.arc(9, 8, 6, 0, Math.PI * 2); ctx.fill();
      ctx.restore();
    }

    const STORY_BGS = [
      // 1. CHERRY POP — gelombang pink merah, ceri & pita
      {
        id: 'cherry', name: 'Cherry Pop',
        draw: (ctx, w, h) => {
          sbWaves(ctx, w, h, '#E8355D', '#F76B8A', 420, 40, 110);
          sbGrain(ctx, w, h, 1, 0.05);
          const r = sbRand(7);
          for (let i = 0; i < 14; i++) sbHeart(ctx, r() * w, r() * h, 0.35 + r() * 0.3, 'rgba(255,255,255,0.35)', (r() - 0.5) * 0.8);
          for (let i = 0; i < 10; i++) sbSparkle(ctx, r() * w, r() * h, 14 + r() * 16, '#FFE4EA');
          sbText(ctx, 'Photo Booth', w / 2, 120, '400 118px Pacifico', '#FFF5F7', -2, 'center', { w: 14, c: '#9F1239' });
          sbText(ctx, sbDate(), w / 2, 1845, '700 56px Caveat', '#FFF5F7', 0);
        },
        front: (ctx, w, h, A) => {
          sbBow(ctx, ...A.p1(-0.92, -0.98), 1.5, '#FBC4D4', -0.3);
          sbBow(ctx, ...A.p2(0.92, -0.98), 1.5, '#FBC4D4', 0.3);
          sbCherry(ctx, ...A.p1(-0.95, 0.98), 1.7, -0.2);
          sbCherry(ctx, ...A.p2(0.95, 0.98), 1.7, 0.25);
          sbSparkle(ctx, ...A.p1(1, 0.1), 30, '#FFFFFF');
        }
      },

      // 2. NOIR STAR — hitam abu smoky, kertas sobek, bintang putih
      {
        id: 'noir', name: 'Noir Star',
        draw: (ctx, w, h) => {
          const g = ctx.createLinearGradient(0, 0, w, h);
          g.addColorStop(0, '#101012'); g.addColorStop(0.5, '#2B2B2F'); g.addColorStop(1, '#0B0B0C');
          ctx.fillStyle = g; ctx.fillRect(0, 0, w, h);
          const r = sbRand(5);
          for (let i = 0; i < 7; i++) {
            const x = r() * w, y = r() * h, rad = 250 + r() * 300;
            const rg = ctx.createRadialGradient(x, y, 0, x, y, rad);
            rg.addColorStop(0, 'rgba(255,255,255,0.10)'); rg.addColorStop(1, 'rgba(255,255,255,0)');
            ctx.fillStyle = rg; ctx.fillRect(0, 0, w, h);
          }
          sbGrain(ctx, w, h, 9, 0.06);
          for (let i = 0; i < 12; i++) sbSparkle(ctx, r() * w, r() * h, 10 + r() * 16, 'rgba(255,255,255,0.7)');
          sbPaper(ctx, w / 2, 120, 600, 130, -2, '#ECE9E2', 3, { jag: 8 });
          sbText(ctx, 'photo booth', w / 2, 122, '700 96px Caveat', '#1C1C1E', -2);
          sbText(ctx, sbDate(), w / 2, 1845, '600 50px Caveat', 'rgba(255,255,255,0.8)', 0);
        },
        front: (ctx, w, h, A) => {
          sbTape(ctx, ...A.p1(0, -1), 170, 48, A.d1 - 6);
          sbTape(ctx, ...A.p2(0, -1), 170, 48, A.d2 + 5);
          sbStar(ctx, ...A.p1(-1, -0.55), 40, '#F5F5F5', -0.3);
          sbStar(ctx, ...A.p2(1, 0.6), 46, '#F5F5F5', 0.3);
          sbSparkle(ctx, ...A.p1(1, 0.2), 38, '#FFFFFF');
          sbSparkle(ctx, ...A.p2(-1, -0.3), 30, '#FFFFFF');
          sbSparkle(ctx, ...A.p2(-1, 0.85), 22, '#FFFFFF');
        }
      },

      // 3. DENIM FILM — jeans, roll film, bintang emas
      {
        id: 'denim', name: 'Denim Film',
        draw: (ctx, w, h) => {
          ctx.fillStyle = '#3A5A80'; ctx.fillRect(0, 0, w, h);
          ctx.lineWidth = 2; let k = 0;
          for (let i = -h; i < w; i += 7, k++) {
            ctx.strokeStyle = k % 2 ? 'rgba(255,255,255,0.045)' : 'rgba(0,0,0,0.06)';
            ctx.beginPath(); ctx.moveTo(i, 0); ctx.lineTo(i + h, h); ctx.stroke();
          }
          const rg = ctx.createRadialGradient(w / 2, h / 2, 100, w / 2, h / 2, 1200);
          rg.addColorStop(0, 'rgba(255,255,255,0.10)'); rg.addColorStop(1, 'rgba(0,0,30,0.35)');
          ctx.fillStyle = rg; ctx.fillRect(0, 0, w, h);
          sbGrain(ctx, w, h, 12, 0.05);
          sbPaper(ctx, w / 2, 118, 640, 140, -2, '#F4F1EA', 11, { jag: 9 });
          sbText(ctx, 'say cheese!', w / 2, 122, '400 84px "Permanent Marker"', '#1F2937', -2);
          sbFilmBand(ctx, w / 2, 1830, 1300, 110, -1.5);
        },
        front: (ctx, w, h, A) => {
          sbTape(ctx, ...A.p1(-0.1, -1), 160, 46, A.d1 - 8, 'rgba(255,255,255,0.7)');
          sbTape(ctx, ...A.p2(0.1, -1), 160, 46, A.d2 + 8, 'rgba(255,255,255,0.7)');
          sbStar(ctx, ...A.p2(0.98, 0.7), 62, '#F2B632', 0.3);
          sbStar(ctx, ...A.p1(-1, 0.3), 36, '#F2B632', -0.4);
          sbSparkle(ctx, ...A.p1(1, -0.4), 34, '#FFFFFF');
          sbSparkle(ctx, ...A.p2(-1, 0.4), 26, '#FFFFFF');
        }
      },

      // 4. VINTAGE PAPER — kertas koran, label burgundy, mawar, barcode
      {
        id: 'vintage', name: 'Vintage',
        draw: (ctx, w, h) => {
          ctx.fillStyle = '#E8DDC6'; ctx.fillRect(0, 0, w, h);
          const r = sbRand(4);
          for (let i = 0; i < 6; i++) {
            const x = r() * w, y = r() * h, rad = 200 + r() * 250;
            const rg = ctx.createRadialGradient(x, y, 0, x, y, rad);
            rg.addColorStop(0, 'rgba(120,80,30,0.14)'); rg.addColorStop(1, 'rgba(120,80,30,0)');
            ctx.fillStyle = rg; ctx.fillRect(0, 0, w, h);
          }
          ctx.fillStyle = 'rgba(60,45,30,0.16)';
          for (let y = 40; y < h; y += 26) {
            let x = 30;
            while (x < w - 30) { const ww = 20 + r() * 90; ctx.fillRect(x, y, ww, 6); x += ww + 14; }
          }
          sbGrain(ctx, w, h, 14, 0.05);
          sbPaper(ctx, 120, 1820, 400, 140, 6, '#CDBB98', 2, { jag: 12 });
          sbPaper(ctx, w - 130, 1800, 420, 150, -5, '#D8C8A8', 3, { jag: 12 });
          sbPaper(ctx, w / 2, 120, 640, 120, 0, '#7A1F2B', 6, { jag: 3 });
          ctx.save(); ctx.setLineDash([10, 8]); ctx.strokeStyle = '#F3E3D0'; ctx.lineWidth = 3;
          ctx.strokeRect(w / 2 - 305, 120 - 45, 610, 90); ctx.restore();
          sbText(ctx, 'PHOTO BOOTH', w / 2, 122, '800 62px "Playfair Display"', '#F6E9D8');
          const r2 = sbRand(77);
          sbPaper(ctx, w / 2, 1825, 560, 110, 0, '#F7EFE0', 8, { jag: 3 });
          ctx.fillStyle = '#2B1B12';
          let bx = w / 2 - 250;
          while (bx < w / 2 + 250) { const bw = 2 + Math.floor(r2() * 7); ctx.fillRect(bx, 1785, bw, 70); bx += bw + 2 + Math.floor(r2() * 5); }
        },
        front: (ctx, w, h, A) => {
          sbTape(ctx, ...A.p1(-0.7, -1), 150, 44, A.d1 - 10, 'rgba(190,160,110,0.78)');
          sbTape(ctx, ...A.p2(0.7, -1), 150, 44, A.d2 + 10, 'rgba(190,160,110,0.78)');
          sbRose(ctx, ...A.p2(0.95, 0.95), 1.4, 0.3);
          sbRose(ctx, ...A.p1(-0.95, 0.9), 1.1, -0.3);
        }
      },

      // 5. PEACH SUNSET — gradasi senja, ombak, hati
      {
        id: 'sunset', name: 'Peach Sunset',
        draw: (ctx, w, h) => {
          const g = ctx.createLinearGradient(0, 0, 0, h);
          g.addColorStop(0, '#FFC9A3'); g.addColorStop(0.55, '#FF8FA3'); g.addColorStop(1, '#B25BD1');
          ctx.fillStyle = g; ctx.fillRect(0, 0, w, h);
          ctx.fillStyle = 'rgba(255,240,190,0.28)';
          ctx.beginPath(); ctx.arc(0, 900, 200, 0, Math.PI * 2); ctx.fill();
          ctx.beginPath(); ctx.arc(w, 520, 180, 0, Math.PI * 2); ctx.fill();
          for (let k = 0; k < 3; k++) {
            ctx.fillStyle = `rgba(255,255,255,${0.10 + k * 0.07})`;
            ctx.beginPath(); ctx.moveTo(0, h);
            for (let x = 0; x <= w; x += 10) ctx.lineTo(x, 1700 + k * 55 + Math.sin(x / 170 + k * 1.7) * 26);
            ctx.lineTo(w, h); ctx.closePath(); ctx.fill();
          }
          sbGrain(ctx, w, h, 21, 0.04);
          const r = sbRand(31);
          for (let i = 0; i < 12; i++) sbHeart(ctx, r() * w, r() * h, 0.3 + r() * 0.3, 'rgba(255,255,255,0.45)', (r() - 0.5));
          for (let i = 0; i < 10; i++) sbSparkle(ctx, r() * w, r() * h, 12 + r() * 14, '#FFF4D6');
          sbText(ctx, 'The Moment', w / 2, 120, '400 112px Pacifico', '#FFFFFF', -2, 'center', { w: 12, c: '#E05A7A' });
          sbText(ctx, sbDate(), w / 2, 1845, '700 56px Caveat', '#FFFFFF', 0);
        },
        front: (ctx, w, h, A) => {
          sbHeart(ctx, ...A.p1(-0.95, -0.92), 1.2, '#FF5C8A', -0.3);
          sbHeart(ctx, ...A.p2(0.95, 0.95), 1.4, '#FF5C8A', 0.3);
          sbHeart(ctx, ...A.p2(-0.9, -0.97), 0.8, '#FFD1DC', -0.2);
          sbTape(ctx, ...A.p1(0.4, -1), 150, 44, A.d1 + 6, 'rgba(255,226,236,0.85)');
          sbTape(ctx, ...A.p2(0.4, 1), 150, 44, A.d2 - 6, 'rgba(255,226,236,0.85)');
          sbSparkle(ctx, ...A.p1(1, 0.5), 32, '#FFFFFF');
        }
      },

      // 6. DAISY POP — hijau cerah, bunga daisy, bintang kuning
      {
        id: 'daisy', name: 'Daisy Pop',
        draw: (ctx, w, h) => {
          ctx.fillStyle = '#16B26B'; ctx.fillRect(0, 0, w, h);
          ctx.fillStyle = 'rgba(0,80,40,0.18)';
          for (let y = 0, row = 0; y < h; y += 40, row++) for (let x = row % 2 ? 20 : 0; x < w; x += 40) { ctx.beginPath(); ctx.arc(x, y, 7, 0, Math.PI * 2); ctx.fill(); }
          const r = sbRand(41);
          for (let i = 0; i < 8; i++) sbStar(ctx, r() * w, r() * h, 20 + r() * 18, '#FFD43B', r() * 2);
          sbText(ctx, 'smile!', w / 2, 125, '400 130px "Permanent Marker"', '#FFFFFF', -3, 'center', { w: 16, c: '#0B6B3F' });
          sbText(ctx, sbDate(), w / 2, 1845, '700 56px Caveat', '#FFFFFF', 0);
        },
        front: (ctx, w, h, A) => {
          sbDaisy(ctx, ...A.p1(-0.95, -0.95), 1.5);
          sbDaisy(ctx, ...A.p2(0.95, 0.95), 1.6, '#FFFFFF', '#FACC15', 8, 0.2);
          sbDaisy(ctx, ...A.p1(0.95, 0.9), 1.0, '#FF8FB1', '#FFD43B', 7);
          sbDaisy(ctx, ...A.p2(-0.9, -0.95), 1.1, '#FFF3B0', '#F97316', 8);
          sbStar(ctx, ...A.p1(1, -0.4), 34, '#FFD43B', 0.3);
          sbStar(ctx, ...A.p2(-1, 0.5), 38, '#FFD43B', -0.3);
        }
      },

      // 7. SKY CLOUDS — langit biru, awan
      {
        id: 'sky', name: 'Sky Clouds',
        draw: (ctx, w, h) => {
          const g = ctx.createLinearGradient(0, 0, 0, h);
          g.addColorStop(0, '#6EB6FF'); g.addColorStop(0.55, '#BFE3FF'); g.addColorStop(1, '#F6FBFF');
          ctx.fillStyle = g; ctx.fillRect(0, 0, w, h);
          sbCloud(ctx, 160, 320, 2.2, 'rgba(255,255,255,0.9)');
          sbCloud(ctx, w - 150, 760, 2.4, 'rgba(255,255,255,0.9)');
          sbCloud(ctx, 140, 1240, 2.0, 'rgba(255,255,255,0.95)');
          sbCloud(ctx, w - 160, 1650, 2.3, 'rgba(255,255,255,0.95)');
          const r = sbRand(51);
          for (let i = 0; i < 14; i++) sbSparkle(ctx, r() * w, r() * h, 10 + r() * 16, i % 2 ? '#FFFFFF' : '#FFB3D1');
          sbText(ctx, 'good vibes', w / 2, 120, '400 112px Pacifico', '#FFFFFF', -2, 'center', { w: 14, c: '#3B82F6' });
          sbText(ctx, sbDate(), w / 2, 1845, '700 56px Caveat', '#3B82F6', 0);
        },
        front: (ctx, w, h, A) => {
          sbCloud(ctx, ...A.p1(-0.3, 1.06), 1.4);
          sbCloud(ctx, ...A.p2(0.4, 1.06), 1.5);
          sbCloud(ctx, ...A.p1(0.6, -1.06), 1.2);
          sbSparkle(ctx, ...A.p1(1, 0.3), 38, '#FFB3D1');
          sbSparkle(ctx, ...A.p2(-1, -0.4), 32, '#FFFFFF');
          sbSparkle(ctx, ...A.p2(1, -0.7), 24, '#FFB3D1');
        }
      },

      // 8. Y2K BLACK — hitam, dot grid, sparkle lilac
      {
        id: 'y2k', name: 'Y2K Black',
        draw: (ctx, w, h) => {
          ctx.fillStyle = '#060606'; ctx.fillRect(0, 0, w, h);
          ctx.fillStyle = 'rgba(255,255,255,0.10)';
          for (let y = 20; y < h; y += 36) for (let x = 20; x < w; x += 36) ctx.fillRect(x, y, 3, 3);
          ctx.strokeStyle = 'rgba(196,181,253,0.28)'; ctx.lineWidth = 3;
          [420, 520, 620].forEach(rad => { ctx.beginPath(); ctx.arc(w, 300, rad, 0, Math.PI * 2); ctx.stroke(); });
          [380, 480].forEach(rad => { ctx.beginPath(); ctx.arc(0, 1650, rad, 0, Math.PI * 2); ctx.stroke(); });
          const r = sbRand(61);
          for (let i = 0; i < 14; i++) sbSparkle(ctx, r() * w, r() * h, 10 + r() * 18, i % 3 ? '#FFFFFF' : '#C4B5FD');
          sbText(ctx, 'PHOTO BOOTH', w / 2, 115, '800 100px "Playfair Display"', '#FFFFFF');
          sbText(ctx, 'Presented by : Studio Booth  •  ' + sbDate(), w / 2, 1845, '500 36px "Plus Jakarta Sans"', 'rgba(255,255,255,0.8)');
        },
        front: (ctx, w, h, A) => {
          sbSparkle(ctx, ...A.p1(1, -0.9), 74, '#FFFFFF');
          sbSparkle(ctx, ...A.p2(-1, 0.9), 84, '#C4B5FD');
          sbSparkle(ctx, ...A.p1(-1, 0.4), 40, '#C4B5FD');
          sbSparkle(ctx, ...A.p2(1, -0.5), 46, '#FFFFFF');
          sbSparkle(ctx, ...A.p1(1, 0.05), 26, '#FFFFFF');
        }
      },

      // 9. BLUE STRIPE — garis biru, spiral, hati
      {
        id: 'stripe', name: 'Blue Stripe',
        draw: (ctx, w, h) => {
          ctx.fillStyle = '#EAF4FF'; ctx.fillRect(0, 0, w, h);
          ctx.fillStyle = '#BBDAFB';
          for (let x = 0; x < w; x += 60) if ((x / 60) % 2 === 0) ctx.fillRect(x, 0, 30, h);
          sbSpiral(ctx, 90, 330, 70, '#60A5FA');
          sbSpiral(ctx, w - 90, 900, 80, '#93C5FD');
          sbSpiral(ctx, 100, 1500, 75, '#60A5FA');
          const r = sbRand(71);
          for (let i = 0; i < 10; i++) sbHeart(ctx, r() * w, r() * h, 0.3 + r() * 0.25, 'rgba(96,165,250,0.55)', (r() - 0.5));
          sbText(ctx, 'Stellar Studio', w / 2, 120, '400 100px Pacifico', '#E11D48', -2, 'center', { w: 16, c: '#FFFFFF' });
          sbText(ctx, sbDate(), w / 2, 1845, '700 56px Caveat', '#1D4ED8', 0, 'center', { w: 10, c: '#FFFFFF' });
        },
        front: (ctx, w, h, A) => {
          sbHeart(ctx, ...A.p1(-0.95, -0.95), 1.1, '#EF4444', -0.3);
          sbHeart(ctx, ...A.p2(0.95, 0.95), 1.3, '#3B82F6', 0.3);
          sbSpiral(ctx, ...A.p2(0.9, -1.0), 50, '#2563EB', 7);
          sbTape(ctx, ...A.p1(0.5, 1), 150, 44, A.d1 + 5, 'rgba(255,255,255,0.8)');
          sbSparkle(ctx, ...A.p1(1, 0.3), 30, '#FFFFFF');
        }
      },

      // 10. NATAL — tetap ada satu tema Natal
      {
        id: 'xmas', name: 'Natal',
        draw: (ctx, w, h) => {
          ctx.fillStyle = '#0F2F24'; ctx.fillRect(0, 0, w, h);
          sbSnow(ctx, w, h, 85, 'rgba(255,255,255,0.45)', 11);
          sbGrain(ctx, w, h, 81, 0.04);
          sbPine(ctx, 145, h - 40, 1.35); sbPine(ctx, w - 135, 330, 0.95);
          sbText(ctx, 'Merry Christmas', w / 2, 120, '400 100px Pacifico', '#FFFFFF', -2, 'center', { w: 14, c: '#B91C1C' });
          sbText(ctx, sbDate(), w / 2, 1845, '700 56px Caveat', '#FDE68A', 0);
        },
        front: (ctx, w, h, A) => {
          sbHolly(ctx, ...A.p1(-0.95, -0.95), 1.5, -0.3);
          sbHolly(ctx, ...A.p2(0.95, 0.95), 1.6, 0.3);
          sbHolly(ctx, ...A.p2(0.95, -0.95), 1.2, 0.2);
          sbStar(ctx, ...A.p1(1, 0.2), 30, '#FACC15', 0.3);
        }
      }
    ];

    // ==========================================================
    // RENDER STRIP & STORY
    // ==========================================================

    function renderSingleStrip(photosSlice, frameIndex, width = 1000) {
      const frame = FRAMES[frameIndex];
      const rows = 4, photoAspect = 4 / 3, scale = width / 1200;
      const marginX = Math.round(96 * scale), marginY = Math.round(96 * scale);
      const gap = Math.round(52 * scale), matPad = Math.round(6 * scale);
      const photoW = width - marginX * 2, photoH = photoW / photoAspect;
      const totalH = marginY * 2 + rows * photoH + (rows - 1) * gap;

      const c = document.createElement('canvas');
      c.width = width; c.height = Math.round(totalH);
      const ctx = c.getContext('2d');

      ctx.fillStyle = frame.bg; ctx.fillRect(0, 0, c.width, c.height);
      frame.drawDecor(ctx, c.width, c.height, scale);

      photosSlice.forEach((photo, i) => {
        const x = marginX, y = marginY + i * (photoH + gap);
        const srcAspect = photo.width / photo.height;
        let sx, sy, sw, sh;
        if (srcAspect > photoAspect) {
          sh = photo.height; sw = sh * photoAspect; sx = (photo.width - sw) / 2; sy = 0;
        } else {
          sw = photo.width; sh = sw / photoAspect; sx = 0; sy = (photo.height - sh) / 2;
        }
        ctx.fillStyle = frame.photoMat || '#FFFFFF';
        ctx.fillRect(x - matPad, y - matPad, photoW + matPad * 2, photoH + matPad * 2);
        ctx.drawImage(photo, sx, sy, sw, sh, x, y, photoW, photoH);
        ctx.strokeStyle = 'rgba(0, 0, 0, 0.12)';
        ctx.lineWidth = Math.max(1, scale);
        ctx.strokeRect(x, y, photoW, photoH);
      });

      return c;
    }

    function renderStoryComposite(strip1Canvas, strip2Canvas) {
      const storyW = 1080, storyH = 1920;
      const c = document.createElement('canvas');
      c.width = storyW; c.height = storyH;
      const ctx = c.getContext('2d');

      const bg = state.storyBgMode === 'custom' ? null : (STORY_BGS[state.storyBgIndex] || STORY_BGS[0]);
      if (bg) {
        bg.draw(ctx, storyW, storyH);
      } else {
        ctx.fillStyle = state.storyBgColor || '#0F2F24';
        ctx.fillRect(0, 0, storyW, storyH);
      }

      const layout = STORY_LAYOUTS[state.storyLayoutIndex] || STORY_LAYOUTS[0];
      const stripAspect = strip1Canvas.width / strip1Canvas.height;
      const drawW = layout.w, drawH = drawW / stripAspect;

      function drawRotatedStrip(stripCanvas, cfg) {
        ctx.save();
        ctx.translate(cfg.x, cfg.y);
        ctx.rotate((cfg.deg * Math.PI) / 180);
        ctx.shadowColor = 'rgba(0, 0, 0, 0.32)';
        ctx.shadowBlur = 32; ctx.shadowOffsetX = 6; ctx.shadowOffsetY = 14;
        ctx.drawImage(stripCanvas, -drawW / 2, -drawH / 2, drawW, drawH);
        ctx.restore();
      }

      drawRotatedStrip(strip1Canvas, layout.s1);
      drawRotatedStrip(strip2Canvas, layout.s2);

      // Layer depan: stiker/tape/bunga yang menimpa strip
      if (bg && bg.front) {
        const A = {
          p1: sbAnchor(layout.s1, drawW, drawH),
          p2: sbAnchor(layout.s2, drawW, drawH),
          d1: layout.s1.deg,
          d2: layout.s2.deg
        };
        ctx.save();
        bg.front(ctx, storyW, storyH, A);
        ctx.restore();
      }
      return c;
    }

    function renderAllOutputs() {
      if (state.photos.length < 8) return;
      const s1 = renderSingleStrip(state.photos.slice(0, 4), state.frameIndex, 1000);
      const s2 = renderSingleStrip(state.photos.slice(4, 8), state.frameIndex, 1000);
      const story = renderStoryComposite(s1, s2);

      state.canvases = { strip1: s1, strip2: s2, story: story };
      state.uploads = { strip1: null, strip2: null, story: null };
      $('shareResultBox').classList.add('hidden');

      s1.className = 'strip-canvas strip-slide';
      s2.className = 'strip-canvas strip-slide';
      story.className = 'strip-canvas strip-slide';

      $('strip1Container').innerHTML = ''; $('strip1Container').appendChild(s1);
      $('strip2Container').innerHTML = ''; $('strip2Container').appendChild(s2);
      $('storyCanvasContainer').innerHTML = ''; $('storyCanvasContainer').appendChild(story);
    }

    function refreshStoryOnly() {
      if (!state.canvases.strip1 || !state.canvases.strip2) return;
      const story = renderStoryComposite(state.canvases.strip1, state.canvases.strip2);
      state.canvases.story = story;
      state.uploads.story = null;
      story.className = 'strip-canvas';
      $('storyCanvasContainer').innerHTML = '';
      $('storyCanvasContainer').appendChild(story);
    }

    function buildFrameThumbs() {
      const container = $('resultFrameThumbs');
      container.innerHTML = '';
      FRAMES.forEach((frame, idx) => {
        const isSelected = idx === state.frameIndex;
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = `flex flex-col items-center gap-1.5 p-2 border-2 transition-all text-center bg-white ${
          isSelected ? 'border-zinc-900 ring-2 ring-zinc-900/15' : 'border-zinc-200 hover:border-zinc-400'
        }`;
        const mini = document.createElement('canvas');
        mini.width = 64; mini.height = 84; mini.className = 'w-11 h-14';
        const m = mini.getContext('2d');
        m.fillStyle = frame.bg; m.fillRect(0, 0, 64, 84);
        frame.drawDecor(m, 64, 84, 64 / 1200);
        for (let r = 0; r < 3; r++) {
          const sy = 9 + r * 23;
          m.fillStyle = frame.photoMat || '#FFFFFF'; m.fillRect(8, sy - 1, 48, 20);
          m.fillStyle = 'rgba(161, 161, 170, 0.35)'; m.fillRect(9, sy, 46, 18);
        }
        const label = document.createElement('span');
        label.className = 'text-[11px] font-semibold text-zinc-700 leading-tight truncate w-full';
        label.textContent = frame.name;
        btn.appendChild(mini); btn.appendChild(label);
        btn.addEventListener('click', () => {
          state.frameIndex = idx;
          buildFrameThumbs();
          renderAllOutputs();
        });
        container.appendChild(btn);
      });
    }

    function buildStoryLayoutButtons() {
      const container = $('storyLayoutButtons');
      container.innerHTML = '';
      STORY_LAYOUTS.forEach((lay, idx) => {
        const active = idx === state.storyLayoutIndex;
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = `py-2 px-1.5 text-[11px] font-semibold border transition ${
          active ? 'bg-zinc-900 text-white border-zinc-900' : 'bg-white text-zinc-700 border-zinc-300 hover:bg-zinc-50'
        }`;
        btn.textContent = lay.name;
        btn.addEventListener('click', () => {
          state.storyLayoutIndex = idx;
          buildStoryLayoutButtons();
          refreshStoryOnly();
        });
        container.appendChild(btn);
      });
    }

    function buildStoryBgButtons() {
      const container = $('storyBgButtons');
      container.innerHTML = '';
      STORY_BGS.forEach((bg, idx) => {
        const active = state.storyBgMode === 'preset' && idx === state.storyBgIndex;
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = `flex flex-col items-center gap-1 p-1 border transition text-center ${
          active ? 'border-2 border-zinc-900 bg-zinc-50' : 'border border-zinc-300 bg-white hover:border-zinc-400'
        }`;

        // Thumbnail asli dari background (di-cache supaya tidak digambar ulang)
        if (!bg._thumb) {
          const th = document.createElement('canvas');
          th.width = 108; th.height = 192;
          th.className = 'w-full h-auto border border-zinc-300 block';
          const tc = th.getContext('2d');
          tc.scale(0.1, 0.1);
          try { bg.draw(tc, 1080, 1920); } catch (e) {}
          bg._thumb = th;
        }
        const swatch = bg._thumb;

        const label = document.createElement('span');
        label.className = 'text-[10px] font-semibold text-zinc-700 truncate w-full';
        label.textContent = bg.name;
        btn.appendChild(swatch); btn.appendChild(label);
        btn.addEventListener('click', () => {
          state.storyBgMode = 'preset';
          state.storyBgIndex = idx;
          buildStoryBgButtons();
          refreshStoryOnly();
        });
        container.appendChild(btn);
      });
    }

    async function ensureUploaded(targetKey) {
      if (state.uploads[targetKey]) return state.uploads[targetKey];
      const canvas = state.canvases[targetKey];
      if (!canvas) throw new Error('Foto belum siap.');
      const blob = await new Promise((resolve, reject) => {
        canvas.toBlob(b => b ? resolve(b) : reject(new Error('Gagal memproses gambar.')), 'image/png');
      });
      const formData = new FormData();
      formData.append('photo', blob, 'strip.png');
      const res = await fetch('download.php?action=upload', { method: 'POST', body: formData });
      const data = await res.json();
      if (!data.success || !data.id) throw new Error(data.error || 'Gagal mengunggah foto.');
      state.uploads[targetKey] = { id: data.id, url: data.url };
      return state.uploads[targetKey];
    }

    async function handleDownload(targetKey, btnEl) {
      const originalHtml = btnEl.innerHTML;
      btnEl.disabled = true; btnEl.textContent = 'Menyiapkan...';
      try {
        const { id } = await ensureUploaded(targetKey);
        window.location.href = `download.php?id=${encodeURIComponent(id)}&dl=1`;
        toast('Mengunduh foto...', 'check');
      } catch (err) {
        toast(err.message || 'Gagal mengunduh foto.', 'error');
      } finally {
        btnEl.disabled = false; btnEl.innerHTML = originalHtml;
      }
    }

    async function handleShareQR(targetKey, btnEl) {
      const originalHtml = btnEl.innerHTML;
      btnEl.disabled = true; btnEl.textContent = 'Membuat...';
      try {
        const { url } = await ensureUploaded(targetKey);
        const labels = { story: 'QR & Link Story IG (2 Strip)', strip1: 'QR & Link Strip 1', strip2: 'QR & Link Strip 2' };
        $('shareTargetLabel').textContent = labels[targetKey] || 'QR & Link Download';
        $('shareUrlInput').value = url;

        const qrBox = $('qrCodeContainer');
        qrBox.innerHTML = '';
        new QRCode(qrBox, {
          text: url, width: 132, height: 132,
          colorDark: '#18181B', colorLight: '#FFFFFF',
          correctLevel: QRCode.CorrectLevel.M
        });

        $('shareResultBox').classList.remove('hidden');
        if (navigator.clipboard && navigator.clipboard.writeText) {
          await navigator.clipboard.writeText(url).catch(() => {});
        }
        toast('QR Code & link /download.php siap.', 'check');
      } catch (err) {
        toast(err.message || 'Gagal membuat QR Code.', 'error');
      } finally {
        btnEl.disabled = false; btnEl.innerHTML = originalHtml;
      }
    }

    function openZoomModal(targetKey = 'story') {
      state.zoomTarget = targetKey;
      state.zoomScale = 1;
      updateZoomModalView();
      $('zoomModal').classList.remove('hidden');
    }

    function updateZoomModalView() {
      const canvas = state.canvases[state.zoomTarget];
      if (!canvas) return;
      const img = $('zoomImage');
      img.src = canvas.toDataURL('image/png');
      const baseWidth = state.zoomTarget === 'story' ? 380 : 340;
      img.style.width = `${Math.round(baseWidth * state.zoomScale)}px`;
      $('zoomLevelText').textContent = `${Math.round(state.zoomScale * 100)}%`;

      document.querySelectorAll('.zoom-tab-btn').forEach(btn => {
        const active = btn.dataset.zoomTarget === state.zoomTarget;
        btn.className = `zoom-tab-btn px-3 py-1.5 text-xs font-semibold ${
          active ? 'bg-white text-zinc-900' : 'bg-zinc-800 text-zinc-300 hover:text-white'
        }`;
      });
    }

    window.addEventListener('DOMContentLoaded', async () => {
      // Pastikan font canvas sudah siap sebelum background digambar
      await Promise.all([
        '400 40px Pacifico', '700 40px Caveat', '400 40px "Permanent Marker"', '800 40px "Playfair Display"'
      ].map(f => document.fonts.load(f))).catch(() => {});

      // Tema background acak di setiap sesi
      state.storyBgIndex = Math.floor(Math.random() * STORY_BGS.length);

      // Load 8 raw photos from session into Image objects
      state.photos = await Promise.all(RAW_PHOTOS.map(src => new Promise((resolve, reject) => {
        const img = new Image();
        img.onload = () => resolve(img);
        img.onerror = reject;
        img.src = src;
      })));

      renderAllOutputs();
      buildFrameThumbs();
      buildStoryLayoutButtons();
      buildStoryBgButtons();

      // Auto-generate QR Code for Story IG on load so QR is immediately ready
      handleShareQR('story', document.querySelector('[data-share-target="story"]')).catch(() => {});

      $('tabStripsBtn').addEventListener('click', () => {
        $('dualStripsView').classList.remove('hidden');
        $('storyPreviewView').classList.add('hidden');
        $('storyPreviewView').classList.remove('flex');
        $('tabStripsBtn').className = 'px-3.5 py-1.5 text-xs font-bold bg-zinc-900 text-white transition';
        $('tabStoryBtn').className = 'px-3.5 py-1.5 text-xs font-bold text-zinc-600 hover:text-zinc-900 transition';
      });
      $('tabStoryBtn').addEventListener('click', () => {
        $('dualStripsView').classList.add('hidden');
        $('storyPreviewView').classList.remove('hidden');
        $('storyPreviewView').classList.add('flex');
        $('tabStoryBtn').className = 'px-3.5 py-1.5 text-xs font-bold bg-zinc-900 text-white transition';
        $('tabStripsBtn').className = 'px-3.5 py-1.5 text-xs font-bold text-zinc-600 hover:text-zinc-900 transition';
      });

      $('storyBgPicker').addEventListener('input', (e) => {
        state.storyBgMode = 'custom';
        state.storyBgColor = e.target.value;
        buildStoryBgButtons();
        refreshStoryOnly();
      });

      $('downloadStoryBtn').addEventListener('click', () => handleDownload('story', $('downloadStoryBtn')));
      $('downloadStrip1Btn').addEventListener('click', () => handleDownload('strip1', $('downloadStrip1Btn')));
      $('downloadStrip2Btn').addEventListener('click', () => handleDownload('strip2', $('downloadStrip2Btn')));

      document.querySelectorAll('.share-qr-btn').forEach(btn => {
        btn.addEventListener('click', () => handleShareQR(btn.dataset.shareTarget, btn));
      });

      $('copyShareUrlBtn').addEventListener('click', async () => {
        const val = $('shareUrlInput').value;
        if (!val) return;
        await navigator.clipboard?.writeText(val).catch(() => {});
        toast('Link berhasil disalin.', 'check');
      });

      $('openZoomBtn').addEventListener('click', () => {
        const isStoryActive = !$('storyPreviewView').classList.contains('hidden');
        openZoomModal(isStoryActive ? 'story' : 'strip1');
      });
      $('strip1Container').addEventListener('click', () => openZoomModal('strip1'));
      $('strip2Container').addEventListener('click', () => openZoomModal('strip2'));
      $('storyCanvasContainer').addEventListener('click', () => openZoomModal('story'));
      $('closeZoomBtn').addEventListener('click', () => $('zoomModal').classList.add('hidden'));
      $('zoomInBtn').addEventListener('click', () => {
        state.zoomScale = Math.min(3, +(state.zoomScale + 0.25).toFixed(2));
        updateZoomModalView();
      });
      $('zoomOutBtn').addEventListener('click', () => {
        state.zoomScale = Math.max(0.5, +(state.zoomScale - 0.25).toFixed(2));
        updateZoomModalView();
      });
      document.querySelectorAll('.zoom-tab-btn').forEach(btn => {
        btn.addEventListener('click', () => {
          state.zoomTarget = btn.dataset.zoomTarget;
          state.zoomScale = 1;
          updateZoomModalView();
        });
      });
    });
  </script>
  <?php endif; ?>
</body>
</html>