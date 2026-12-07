<?php
// ==========================================
// 1. LOGIKA BACKEND PHP (CAPTURE SESSION & CLEANUP)
// ==========================================

$upload_dir = __DIR__ . '/tmp/';
$max_age_seconds = 600; // 10 Menit

if (!is_dir($upload_dir)) {
    mkdir($upload_dir, 0755, true);
    file_put_contents($upload_dir . '.htaccess', "Deny from all\n");
}

// Auto cleanup file strip & session kedaluwarsa
$now = time();
foreach (glob($upload_dir . '*') ?: [] as $file) {
    if (!is_file($file) || basename($file) === '.htaccess') {
        continue;
    }
    $name = basename($file);
    if (preg_match('/^(?:strip|session)_(\d+)(?:_[a-f0-9]+)?\.(?:png|json)$/', $name, $m)) {
        if ($now - (int) $m[1] > $max_age_seconds) {
            @unlink($file);
        }
    }
}

$action = $_GET['action'] ?? '';

// Endpoint: Simpan 8 foto mentah ke session sementara lalu arahkan ke download.php
if ($action === 'save_session' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    $raw = file_get_contents('php://input');
    $payload = json_decode($raw, true);

    if (!is_array($payload) || empty($payload['photos']) || !is_array($payload['photos']) || count($payload['photos']) < 8) {
        echo json_encode(['success' => false, 'error' => 'Data 8 foto tidak lengkap.']);
        exit;
    }

    $photos = array_slice($payload['photos'], 0, 8);
    foreach ($photos as $p) {
        if (!is_string($p) || strpos($p, 'data:image/') !== 0) {
            echo json_encode(['success' => false, 'error' => 'Format foto tidak valid.']);
            exit;
        }
    }

    $timestamp = time();
    $rand = bin2hex(random_bytes(4));
    $sessionId = 'session_' . $timestamp . '_' . $rand . '.json';
    $target = $upload_dir . $sessionId;

    if (file_put_contents($target, json_encode(['photos' => $photos, 'created_at' => $timestamp])) !== false) {
        echo json_encode([
            'success' => true,
            'session' => $sessionId,
            'redirect' => 'download.php?session=' . urlencode($sessionId),
        ]);
    } else {
        echo json_encode(['success' => false, 'error' => 'Gagal menyimpan sesi foto.']);
    }
    exit;
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>StudioBooth — Web Photobooth</title>
  <script src="https://cdn.tailwindcss.com"></script>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@400;500;600&family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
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
    .flash-overlay {
      position: absolute;
      inset: 0;
      background: #FFFFFF;
      opacity: 0;
      pointer-events: none;
      transition: opacity 75ms ease-out;
      z-index: 20;
    }
    .flash-overlay.active { opacity: 1; }
    .countdown-overlay {
      position: absolute;
      inset: 0;
      display: flex;
      align-items: center;
      justify-content: center;
      background: rgba(9, 9, 11, 0.45);
      backdrop-filter: blur(2px);
      z-index: 30;
      color: #FFFFFF;
      pointer-events: none;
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
          <span class="text-[11px] font-medium text-zinc-500">8 Pose • 2 Strip (4+4)</span>
        </div>
      </a>
      <div class="inline-flex items-center gap-1.5 px-3 py-1.5 bg-zinc-100 border border-zinc-200 text-zinc-700 text-xs font-medium">
        <svg class="w-4 h-4 text-emerald-600" fill="none" viewBox="0 0 24 24" stroke-width="1.75" stroke="currentColor">
          <path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75 11.25 15 15 9.75m-3-7.036A11.959 11.959 0 0 1 3.598 6 11.99 11.99 0 0 0 3 9.749c0 5.592 3.824 10.29 9 11.623 5.176-1.332 9-6.03 9-11.622 0-1.31-.21-2.571-.598-3.751h-.152c-3.196 0-6.1-1.248-8.25-3.285Z" />
        </svg>
        <span>Privasi Terjaga</span>
      </div>
    </div>
  </header>

  <main id="appContainer" class="flex-1 flex flex-col">

    <!-- 1. LANDING SCREEN -->
    <section id="landingScreen" class="flex-1 max-w-6xl w-full mx-auto px-4 sm:px-6 py-10 lg:py-14 grid grid-cols-1 lg:grid-cols-12 gap-8 lg:gap-12 items-center">
      <div class="lg:col-span-6 space-y-6">
        <div class="inline-flex items-center gap-2 px-3 py-1 bg-rose-50 text-rose-700 border border-rose-200 text-xs font-semibold">
          <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" d="M9.813 15.904 9 18.75l-.813-2.846a4.5 4.5 0 0 0-3.09-3.09L2.25 12l2.846-.813a4.5 4.5 0 0 0 3.09-3.09L9 5.25l.813 2.846a4.5 4.5 0 0 0 3.09 3.09L15.75 12l-2.846.813a4.5 4.5 0 0 0-3.09 3.09Z" />
          </svg>
          <span>Instant Double Strip</span>
        </div>

        <h1 class="text-4xl sm:text-5xl font-extrabold tracking-tight text-zinc-900 leading-[1.1]">
          8 Pose.<br>2 Strip (4 &amp; 4).<br>Tanpa Retake.
        </h1>

        <p class="text-zinc-600 text-sm sm:text-base max-w-lg leading-relaxed">
          Ambil 8 foto beruntun langsung dari browser. Setelah selesai, Anda otomatis masuk ke halaman download untuk pilih frame, tema Natal Story IG, QR Code, dan unduh.
        </p>

        <div class="grid grid-cols-3 gap-3 max-w-lg pt-1">
          <div class="bg-white border border-zinc-300 p-3.5">
            <div class="text-xs font-mono font-bold text-rose-600 mb-1">01</div>
            <div class="text-xs font-bold text-zinc-900">8x Jepret</div>
            <div class="text-[11px] text-zinc-500 mt-0.5">Countdown 3 detik</div>
          </div>
          <div class="bg-white border border-zinc-300 p-3.5">
            <div class="text-xs font-mono font-bold text-rose-600 mb-1">02</div>
            <div class="text-xs font-bold text-zinc-900">Pilih Frame</div>
            <div class="text-[11px] text-zinc-500 mt-0.5">Zoom &amp; tema Natal</div>
          </div>
          <div class="bg-white border border-zinc-300 p-3.5">
            <div class="text-xs font-mono font-bold text-rose-600 mb-1">03</div>
            <div class="text-xs font-bold text-zinc-900">Unduh / QR</div>
            <div class="text-[11px] text-zinc-500 mt-0.5">Satuan atau Story IG</div>
          </div>
        </div>

        <div class="pt-2 flex flex-col sm:flex-row sm:items-center gap-4">
          <button
            id="startBtn"
            type="button"
            class="inline-flex items-center justify-center gap-2.5 bg-zinc-900 hover:bg-rose-600 text-white font-bold text-base px-8 py-4 shadow-sm transition-colors active:translate-y-px"
          >
            <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
              <path stroke-linecap="round" stroke-linejoin="round" d="M6.827 6.175A2.31 2.31 0 0 1 5.186 7.23c-.38.054-.757.112-1.134.175C2.999 7.58 2.25 8.507 2.25 9.574V18a2.25 2.25 0 0 0 2.25 2.25h15A2.25 2.25 0 0 0 21.75 18V9.574c0-1.067-.75-1.994-1.802-2.169a47.865 47.865 0 0 0-1.134-.175 2.31 2.31 0 0 1-1.64-1.055l-.822-1.316a2.192 2.192 0 0 0-1.736-1.039 48.774 48.774 0 0 0-5.232 0 2.192 2.192 0 0 0-1.736 1.039l-.821 1.316Z" />
              <path stroke-linecap="round" stroke-linejoin="round" d="M16.5 12.75a4.5 4.5 0 1 1-9 0 4.5 4.5 0 0 1 9 0ZM18.75 10.5h.008v.008h-.008V10.5Z" />
            </svg>
            <span>Mulai Sesi Foto</span>
          </button>
          <p class="text-xs text-zinc-500 flex items-center gap-1.5">
            <svg class="w-4 h-4 text-zinc-400 shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="1.75" stroke="currentColor">
              <path stroke-linecap="round" stroke-linejoin="round" d="M16.5 10.5V6.75a4.5 4.5 0 1 0-9 0v3.75m-.75 11.25h10.5a2.25 2.25 0 0 0 2.25-2.25v-6.75a2.25 2.25 0 0 0-2.25-2.25H6.75a2.25 2.25 0 0 0-2.25 2.25v6.75a2.25 2.25 0 0 0 2.25 2.25Z" />
            </svg>
            <span>Foto diproses lokal di perangkat Anda.</span>
          </p>
        </div>
      </div>

      <div class="lg:col-span-6">
        <div class="bg-white p-3 border border-zinc-300 shadow-md">
          <div class="relative bg-zinc-950 overflow-hidden aspect-[4/3]">
            <video id="cameraPreview" autoplay playsinline muted class="w-full h-full object-cover scale-x-[-1] hidden"></video>
            <div class="absolute top-3 left-3 z-10 inline-flex items-center gap-2 px-2.5 py-1 bg-zinc-900/80 text-white text-xs font-medium border border-white/15">
              <span id="camStatusDot" class="w-2 h-2 bg-amber-400"></span>
              <span id="camStatusText">Menyiapkan kamera</span>
            </div>
            <div class="absolute top-3 right-3 z-10 inline-flex items-center gap-1 px-2.5 py-1 bg-zinc-900/80 text-zinc-300 text-[11px] font-mono border border-white/15">
              MIRROR
            </div>
            <div id="cameraPlaceholder" class="absolute inset-0 flex flex-col items-center justify-center text-zinc-300 text-center p-6">
              <div class="w-12 h-12 bg-zinc-800 text-zinc-300 flex items-center justify-center mb-3">
                <svg class="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke-width="1.75" stroke="currentColor">
                  <path stroke-linecap="round" stroke-linejoin="round" d="m15.75 10.5 4.72-4.72a.75.75 0 0 1 1.28.53v11.38a.75.75 0 0 1-1.28.53l-4.72-4.72M4.5 18.75h9a2.25 2.25 0 0 0 2.25-2.25v-9a2.25 2.25 0 0 0-2.25-2.25h-9A2.25 2.25 0 0 0 2.25 7.5v9a2.25 2.25 0 0 0 2.25 2.25Z" />
                </svg>
              </div>
              <p class="text-sm font-medium text-white">Preview kamera akan tampil di sini</p>
              <p class="text-xs text-zinc-400 mt-1">Izinkan akses kamera pada browser untuk memulai.</p>
            </div>
          </div>
        </div>
      </div>
    </section>

    <!-- 2. CAPTURE SCREEN -->
    <section id="captureScreen" class="hidden flex-1 max-w-2xl w-full mx-auto px-4 sm:px-6 py-4 flex-col items-center justify-center gap-4">
      <div class="w-full flex items-center justify-between">
        <div>
          <h2 class="text-lg sm:text-xl font-bold text-zinc-900">Bersiap &amp; Berpose</h2>
          <p class="text-xs text-zinc-500">Total 8 pose (Strip 1: 1–4, Strip 2: 5–8).</p>
        </div>
        <div class="inline-flex items-center gap-2 px-3.5 py-1.5 bg-zinc-900 text-white text-xs sm:text-sm font-mono font-semibold">
          <span id="progressText">0 / 8</span>
        </div>
      </div>

      <div class="w-full max-w-lg mx-auto bg-white p-2.5 border border-zinc-300 shadow-md">
        <div class="relative bg-zinc-950 overflow-hidden aspect-[4/3]">
          <video id="capturePreview" autoplay playsinline muted class="w-full h-full object-cover scale-x-[-1]"></video>
          <img id="capturedShotPreview" alt="Hasil Jepretan" class="hidden absolute inset-0 w-full h-full object-cover z-25">
          <div id="capturedShotBadge" class="hidden absolute top-2.5 left-2.5 z-30 px-2.5 py-1 bg-emerald-600 text-white text-[11px] font-mono font-semibold">
            TERSIMPAN
          </div>
          <div id="countdownOverlay" class="countdown-overlay hidden">
            <span id="countdownText" class="text-6xl sm:text-7xl font-extrabold font-mono tracking-tight">3</span>
          </div>
          <div id="flashOverlay" class="flash-overlay"></div>
          <!-- Loading redirect overlay setelah 8 foto selesai -->
          <div id="savingOverlay" class="hidden absolute inset-0 bg-zinc-950/85 z-40 flex flex-col items-center justify-center text-white p-6 text-center">
            <div class="w-8 h-8 border-2 border-white border-t-transparent animate-spin mb-3"></div>
            <p class="text-sm font-bold">Menyimpan 8 foto...</p>
            <p class="text-xs text-zinc-400 mt-1">Mengalihkan ke halaman download</p>
          </div>
        </div>
      </div>

      <!-- 8 Kotak Status: Sudah vs Belum Dijepret -->
      <div class="w-full bg-white border border-zinc-300 p-3 space-y-2">
        <div class="flex items-center justify-between text-[11px] text-zinc-500 font-medium">
          <span>Hasil Jepretan (1–8)</span>
          <div class="flex items-center gap-3">
            <span class="inline-flex items-center gap-1"><span class="w-2.5 h-2.5 bg-zinc-900 inline-block"></span> Sudah</span>
            <span class="inline-flex items-center gap-1"><span class="w-2.5 h-2.5 border border-dashed border-zinc-400 bg-zinc-100 inline-block"></span> Belum</span>
          </div>
        </div>
        <div id="thumbnailsRow" class="grid grid-cols-4 sm:grid-cols-8 gap-2"></div>
      </div>
    </section>

  </main>

  <script>
    const ICONS = {
      error: '<svg class="w-4 h-4 text-rose-400" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m9-.75a9 9 0 1 1-18 0 9 9 0 0 1 18 0Zm-9 3.75h.008v.008H12v-.008Z" /></svg>',
      info: '<svg class="w-4 h-4 text-zinc-300" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="m11.25 11.25.041-.02a.75.75 0 0 1 1.063.852l-.708 2.836a.75.75 0 0 0 1.063.853l.041-.021M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Zm-9-3.75h.008v.008H12V8.25Z" /></svg>'
    };

    const TOTAL_PHOTOS = 8;
    const state = {
      photos: [],
      stream: null,
      isCapturing: false,
      activeVideo: null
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

    function showScreen(name) {
      $('landingScreen').classList.toggle('hidden', name !== 'landing');
      $('captureScreen').classList.toggle('hidden', name !== 'capture');
      $('captureScreen').classList.toggle('flex', name === 'capture');
    }

    async function initCamera() {
      try {
        const stream = await navigator.mediaDevices.getUserMedia({
          video: { facingMode: 'user', width: { ideal: 1280 }, height: { ideal: 960 } },
          audio: false
        });
        state.stream = stream;
        const lp = $('cameraPreview');
        lp.srcObject = stream;
        lp.classList.remove('hidden');
        $('cameraPlaceholder').classList.add('hidden');
        $('camStatusDot').className = 'w-2 h-2 bg-emerald-400 animate-pulse';
        $('camStatusText').textContent = 'Kamera Aktif';
      } catch (err) {
        $('camStatusDot').className = 'w-2 h-2 bg-rose-500';
        $('camStatusText').textContent = 'Akses Ditolak';
        $('cameraPlaceholder').innerHTML = `
          <div class="w-12 h-12 bg-rose-500/15 text-rose-400 flex items-center justify-center mb-3">
            <svg class="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke-width="1.75" stroke="currentColor">
              <path stroke-linecap="round" stroke-linejoin="round" d="m15.75 10.5 4.72-4.72a.75.75 0 0 1 1.28.53v11.38a.75.75 0 0 1-1.28.53l-4.72-4.72M4.5 18.75h9a2.25 2.25 0 0 0 2.25-2.25v-9a2.25 2.25 0 0 0-2.25-2.25h-9A2.25 2.25 0 0 0 2.25 7.5v9a2.25 2.25 0 0 0 2.25 2.25Z" />
            </svg>
          </div>
          <p class="text-sm font-semibold text-white">Akses kamera tidak diizinkan</p>
          <p class="text-xs text-zinc-400 mt-1 mb-4 max-w-xs">Aktifkan izin kamera di browser lalu klik Coba Lagi.</p>
          <button type="button" onclick="initCamera()" class="px-4 py-2 bg-white text-zinc-900 text-xs font-semibold hover:bg-zinc-200 transition">Coba Lagi</button>
        `;
        $('cameraPlaceholder').classList.remove('hidden');
        $('cameraPreview').classList.add('hidden');
      }
    }

    function stopCamera() {
      if (state.stream) {
        state.stream.getTracks().forEach(t => t.stop());
        state.stream = null;
      }
      const lp = $('cameraPreview');
      if (lp) lp.srcObject = null;
      const cp = $('capturePreview');
      if (cp) cp.srcObject = null;
      state.activeVideo = null;
    }

    function startCountdown(cb) {
      let n = 3;
      const ov = $('countdownOverlay');
      const txt = $('countdownText');
      txt.textContent = n;
      ov.classList.remove('hidden');
      const iv = setInterval(() => {
        n--;
        if (n > 0) {
          txt.textContent = n;
        } else {
          clearInterval(iv);
          ov.classList.add('hidden');
          cb();
        }
      }, 1000);
    }

    function triggerFlash() {
      const f = $('flashOverlay');
      f.classList.add('active');
      setTimeout(() => f.classList.remove('active'), 140);
    }

    function playShutter() {
      try {
        const ctx = new (window.AudioContext || window.webkitAudioContext)();
        const o = ctx.createOscillator();
        const g = ctx.createGain();
        o.type = 'triangle';
        o.frequency.setValueAtTime(1600, ctx.currentTime);
        o.frequency.exponentialRampToValueAtTime(600, ctx.currentTime + 0.08);
        g.gain.setValueAtTime(0.22, ctx.currentTime);
        g.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + 0.12);
        o.connect(g);
        g.connect(ctx.destination);
        o.start();
        o.stop(ctx.currentTime + 0.12);
      } catch (e) {}
    }

    function capturePhoto() {
      const video = state.activeVideo || $('capturePreview');
      if (!video || !video.videoWidth) return null;
      const c = document.createElement('canvas');
      c.width = video.videoWidth;
      c.height = video.videoHeight;
      const ctx = c.getContext('2d');
      ctx.translate(c.width, 0);
      ctx.scale(-1, 1);
      ctx.drawImage(video, 0, 0, c.width, c.height);
      return c;
    }

    async function finishAndGoToDownload() {
      $('savingOverlay').classList.remove('hidden');
      try {
        const photosData = state.photos.map(c => c.toDataURL('image/jpeg', 0.92));
        const res = await fetch('?action=save_session', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ photos: photosData })
        });
        const data = await res.json();
        if (!data.success || !data.redirect) {
          throw new Error(data.error || 'Gagal menyimpan sesi foto.');
        }
        window.location.href = data.redirect;
      } catch (err) {
        $('savingOverlay').classList.add('hidden');
        toast(err.message || 'Gagal memproses sesi foto.', 'error');
      }
    }

    async function startSession() {
      if (state.isCapturing) return;
      if (!state.stream) await initCamera();
      if (!state.stream) return;

      state.photos = [];
      $('capturedShotPreview').classList.add('hidden');
      $('capturedShotBadge').classList.add('hidden');
      $('savingOverlay').classList.add('hidden');
      state.isCapturing = true;
      showScreen('capture');

      const cp = $('capturePreview');
      cp.srcObject = state.stream;
      state.activeVideo = cp;
      await cp.play().catch(() => {});
      await new Promise(r => setTimeout(r, 450));

      $('progressText').textContent = `0 / ${TOTAL_PHOTOS}`;

      const row = $('thumbnailsRow');
      row.innerHTML = '';
      for (let i = 0; i < TOTAL_PHOTOS; i++) {
        const slot = document.createElement('div');
        slot.id = `thumb-slot-${i}`;
        slot.className = 'aspect-[4/3] border-2 border-dashed border-zinc-400 bg-zinc-100 flex flex-col items-center justify-center text-zinc-500';
        slot.innerHTML = `<span class="text-xs font-mono font-bold">${i + 1}</span><span class="text-[9px] uppercase tracking-wider text-zinc-400">Belum</span>`;
        row.appendChild(slot);
      }

      const captureNext = async (index) => {
        if (index >= TOTAL_PHOTOS) {
          state.isCapturing = false;
          stopCamera();
          await finishAndGoToDownload();
          return;
        }

        const activeSlot = $(`thumb-slot-${index}`);
        if (activeSlot) {
          activeSlot.className = 'aspect-[4/3] border-2 border-rose-600 bg-rose-50 flex flex-col items-center justify-center text-rose-600';
          activeSlot.innerHTML = `<span class="text-xs font-mono font-bold">${index + 1}</span><span class="text-[9px] uppercase tracking-wider">Siap</span>`;
        }
        $('progressText').textContent = `${index} / ${TOTAL_PHOTOS}`;

        startCountdown(async () => {
          triggerFlash();
          playShutter();
          await new Promise(r => setTimeout(r, 80));
          const photo = capturePhoto();
          if (photo) {
            state.photos.push(photo);

            const shotImg = $('capturedShotPreview');
            const shotBadge = $('capturedShotBadge');
            shotImg.src = photo.toDataURL('image/jpeg', 0.9);
            shotImg.classList.remove('hidden');
            shotBadge.textContent = `FOTO ${index + 1} / ${TOTAL_PHOTOS}`;
            shotBadge.classList.remove('hidden');

            const slot = $(`thumb-slot-${index}`);
            if (slot) {
              slot.innerHTML = '';
              slot.className = 'relative aspect-[4/3] overflow-hidden border-2 border-zinc-900 bg-white shadow-sm';
              const thumb = document.createElement('canvas');
              thumb.width = 160;
              thumb.height = 120;
              thumb.className = 'w-full h-full object-cover';
              thumb.getContext('2d').drawImage(photo, 0, 0, 160, 120);
              const badge = document.createElement('span');
              badge.className = 'absolute top-0 left-0 bg-zinc-900 text-white text-[9px] font-mono font-bold px-1 leading-tight';
              badge.textContent = index + 1;
              slot.appendChild(thumb);
              slot.appendChild(badge);
            }
            $('progressText').textContent = `${index + 1} / ${TOTAL_PHOTOS}`;
          }

          setTimeout(() => {
            $('capturedShotPreview').classList.add('hidden');
            $('capturedShotBadge').classList.add('hidden');
            captureNext(index + 1);
          }, 1500);
        });
      };
      captureNext(0);
    }

    window.addEventListener('DOMContentLoaded', () => {
      $('startBtn').addEventListener('click', startSession);
      if (navigator.mediaDevices?.getUserMedia) {
        initCamera();
      }
    });
  </script>
</body>
</html>
