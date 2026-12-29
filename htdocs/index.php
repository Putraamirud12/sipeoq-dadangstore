<?php
session_start();

require_once __DIR__ . '/inc/config.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    $conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, DB_PORT);
    $conn->set_charset('utf8mb4');
} catch (mysqli_sql_exception $e) {
    if (defined('APP_DEBUG') && APP_DEBUG) {
        die("Koneksi basis data gagal: " . htmlspecialchars($e->getMessage()));
    }
    http_response_code(500);
    die("Tidak dapat terhubung ke basis data. Periksa pengaturan di inc/config.php.");
}

// Pengganti transaksi InnoDB untuk tabel MyISAM di InfinityFree
function kunci_proses($conn, $nama = 'sipeoq_trx') {
    $st = $conn->prepare("SELECT GET_LOCK(?, 10) AS lck");
    $st->bind_param("s", $nama);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    return ((int)($row['lck'] ?? 0) === 1);
}

function lepas_kunci($conn, $nama = 'sipeoq_trx') {
    try {
        $st = $conn->prepare("SELECT RELEASE_LOCK(?)");
        $st->bind_param("s", $nama);
        $st->execute();
    } catch (Throwable $ignore) {}
}

function pesan_error_aman($label, $e) {
    if (defined('APP_DEBUG') && APP_DEBUG) {
        return $label . ": " . $e->getMessage();
    }
    return $label . ". Silakan coba kembali atau periksa data masukan Anda.";
}

function akses_penuh() {
    return ($_SESSION['user']['username'] ?? '') === 'admin';
}

// Sesi PHP tersimpan terpisah dari database. Kalau database di-import ulang atau akun
// diubah setelah login, id_pengguna di sesi bisa sudah tidak ada di tabel pengguna dan
// menyebabkan error foreign key saat menyimpan transaksi_stok / pesanan_pembelian.
function sinkron_sesi_pengguna($conn) {
    $username = $_SESSION['user']['username'] ?? '';
    if ($username === '') return false;

    $stmt = $conn->prepare("SELECT id_pengguna, nama, username, peran FROM pengguna WHERE username = ?");
    $stmt->bind_param("s", $username);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    if (!$row) return false;

    $_SESSION['user'] = [
        'id_pengguna' => $row['id_pengguna'],
        'nama'        => $row['nama'],
        'username'    => $row['username'],
        'peran'       => $row['peran']
    ];
    return true;
}

function wajib_login($peran_diizinkan = []) {
    global $conn;
    if (!isset($_SESSION['user'])) {
        header("Location: index.php");
        exit;
    }
    if (!sinkron_sesi_pengguna($conn)) {
        $_SESSION = [];
        session_destroy();
        header("Location: index.php?err=sesi");
        exit;
    }
    if (!akses_penuh() && !empty($peran_diizinkan) && !in_array($_SESSION['user']['peran'], $peran_diizinkan)) {
        header("Location: ?hal=dashboard&err=akses_ditolak");
        exit;
    }
}

function label_peran($peran) {
    $map = [
        'admin_gudang' => 'Admin Gudang',
        'penjualan'    => 'Bagian Penjualan',
        'pembelian'    => 'Staf Pembelian',
        'pemilik'      => 'Pemilik'
    ];
    return $map[$peran] ?? $peran;
}

function rupiah($angka) {
    return 'Rp' . number_format((float)$angka, 0, ',', '.');
}

function ambil_stok_barang($conn, $id_barang) {
    $st = $conn->prepare("SELECT stok FROM barang WHERE id_barang = ?");
    $st->bind_param("s", $id_barang);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    return $row ? (int)$row['stok'] : 0;
}

// Mengecek apakah kolom subtotal pada tabel detail_po perlu diisi manual
// (aman untuk kolom regular NOT NULL maupun GENERATED column).
function detail_po_perlu_subtotal($conn) {
    $res = $conn->query("SHOW COLUMNS FROM detail_po LIKE 'subtotal'");
    if (!$res || $res->num_rows === 0) return false;
    $col = $res->fetch_assoc();
    $extra = strtolower($col['Extra'] ?? '');
    return (strpos($extra, 'generated') === false);
}

// Menghitung metrik EOQ, ROP, dan Total Biaya untuk satu barang.
// Menggunakan LEFT JOIN agar barang tetap muncul meski relasi pemasok belum lengkap.
// Jika transaksi keluar 365 hari terakhir kosong, otomatis memakai seluruh riwayat
// transaksi keluar sebagai fallback agar perhitungan EOQ tetap bisa berjalan.
function hitung_metrik_eoq($conn, $id_barang) {
    $sql = "SELECT b.*, COALESCE(p.lead_time, 0) AS lead_time, COALESCE(p.nama_pemasok, '-') AS nama_pemasok,
                   COALESCE((SELECT SUM(t.jumlah) FROM transaksi_stok t
                             WHERE t.id_barang = b.id_barang AND t.jenis = 'keluar'
                               AND t.tanggal >= DATE_SUB(CURDATE(), INTERVAL 365 DAY)), 0) AS D_365,
                   COALESCE((SELECT SUM(t.jumlah) FROM transaksi_stok t
                             WHERE t.id_barang = b.id_barang AND t.jenis = 'keluar'), 0) AS D_ALL
            FROM barang b
            LEFT JOIN pemasok p ON b.id_pemasok = p.id_pemasok
            WHERE b.id_barang = ?";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("s", $id_barang);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    if (!$row) return null;

    $D_365 = (int)$row['D_365'];
    $D_ALL = (int)$row['D_ALL'];
    $pakai_fallback = ($D_365 <= 0 && $D_ALL > 0);
    $D = $pakai_fallback ? $D_ALL : $D_365;

    $S  = (float)$row['biaya_pesan'];
    $H  = (float)$row['biaya_simpan'];
    $L  = max(0, (int)$row['lead_time']);
    $SS = max(0, (int)$row['safety_stock']);

    $d   = $D > 0 ? ($D / 365.0) : 0.0;
    $eoq = ($D > 0 && $S > 0 && $H > 0) ? (int)round(sqrt((2 * $D * $S) / $H)) : 0;
    $rop = (int)round(($d * $L) + $SS);
    $tc  = ($D > 0 && $S > 0 && $H > 0) ? round(sqrt(2 * $D * $S * $H), 2) : 0.0;

    $row['D']              = $D;
    $row['D_365']          = $D_365;
    $row['D_ALL']          = $D_ALL;
    $row['pakai_fallback'] = $pakai_fallback;
    $row['d']              = round($d, 2);
    $row['eoq']            = $eoq;
    $row['rop']            = $rop;
    $row['tc']             = $tc;
    $row['frekuensi']      = $eoq > 0 ? round($D / $eoq, 1) : 0;
    $row['perlu_pesan']    = ((int)$row['stok'] <= $rop);
    return $row;
}

function simpan_hasil_eoq($conn, $metrik) {
    $id_hasil = kode_otomatis($conn, 'hasil_eoq', 'id_hasil', 'HSL-', 3);
    $id_barang = $metrik['id_barang'];
    $D = (int)$metrik['D'];
    $eoq = (int)$metrik['eoq'];
    $rop = (int)$metrik['rop'];
    $ss = (int)$metrik['safety_stock'];
    $tc = (float)$metrik['tc'];

    $ins_eoq = $conn->prepare("INSERT INTO hasil_eoq (id_hasil, id_barang, tanggal_hitung, permintaan_tahunan, eoq, rop, safety_stock, total_biaya) VALUES (?, ?, CURDATE(), ?, ?, ?, ?, ?)");
    $ins_eoq->bind_param("ssiiiid", $id_hasil, $id_barang, $D, $eoq, $rop, $ss, $tc);
    $ins_eoq->execute();
    return $id_hasil;
}

// $lebar = jumlah digit nomor urut, mengikuti data di db_persediaan_eoq.sql:
// SUP-01 (2), BRG-001 (3), HSL-001 (3), TRX-0001 (4), PO-0001 (4)
function kode_otomatis($conn, $tabel, $kolom, $prefix, $lebar = 3) {
    $r = $conn->query("SELECT MAX(CAST(SUBSTRING_INDEX($kolom,'-',-1) AS UNSIGNED)) AS n FROM $tabel")->fetch_assoc();
    $n = (int)($r['n'] ?? 0);
    return $prefix . str_pad((string)($n + 1), $lebar, '0', STR_PAD_LEFT);
}

// ===== Bagian atas dan bawah halaman =====
function ikon_menu($file) {
    switch ($file) {
        case 'dashboard.php':
            return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/></svg>';
        case 'data_barang.php':
            return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16Z"/><path d="m3.3 7 8.7 5 8.7-5"/><path d="M12 22V12"/></svg>';
        case 'data_pemasok.php':
            return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>';
        case 'rekomendasi_eoq.php':
            return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="2" width="16" height="20" rx="2"/><line x1="8" y1="6" x2="16" y2="6"/><line x1="8" y1="10" x2="10" y2="10"/><line x1="14" y1="10" x2="16" y2="10"/><line x1="8" y1="14" x2="10" y2="14"/><line x1="14" y1="14" x2="16" y2="14"/><line x1="8" y1="18" x2="16" y2="18"/></svg>';
        case 'pesanan_pembelian.php':
            return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>';
        case 'laporan.php':
            return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg>';
        default:
            return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="4"/></svg>';
    }
}

function atas($page_title) {
$user = $_SESSION['user'];
$peran = $user['peran'];
$nama_user = $user['nama'] ?? ($user['username'] ?? 'Pengguna');
$inisial = strtoupper(substr($nama_user, 0, 1));
$current = $GLOBALS['hal'] . '.php';

$menus = [
    ['file' => 'dashboard.php', 'label' => 'Dashboard Stok', 'roles' => ['admin_gudang', 'penjualan', 'pembelian', 'pemilik']],
    ['file' => 'data_barang.php', 'label' => 'Data Barang', 'roles' => ['admin_gudang', 'penjualan']],
    ['file' => 'data_pemasok.php', 'label' => 'Data Pemasok', 'roles' => ['admin_gudang']],
    ['file' => 'rekomendasi_eoq.php', 'label' => 'Rekomendasi EOQ', 'roles' => ['pembelian']],
    ['file' => 'pesanan_pembelian.php', 'label' => 'Pemesanan Stok (PO)', 'roles' => ['pembelian']],
    ['file' => 'laporan.php', 'label' => 'Laporan', 'roles' => ['pemilik']],
];

$label = $peran;
foreach ($menus as $m) { if (akses_penuh() && $m['file'] === $current) $label = $m['roles'][0]; }
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dadang Store &middot; <?= htmlspecialchars($page_title ?? 'SIPEOQ') ?></title>
    <link rel="stylesheet" href="assets/style.css?v=<?= @filemtime(__DIR__ . '/assets/style.css') ?: '3' ?>">
</head>
<body>
<div class="app-layout">
    <aside class="sidebar no-print">
        <div class="brand">
            <div class="brand-mark">DS</div>
            <div class="brand-text">
                <strong>Dadang Store</strong>
                <span>SIPEOQ &middot; Persediaan</span>
            </div>
        </div>
        <div class="nav-label">Menu Utama</div>
        <nav class="sidebar-nav">
            <?php foreach ($menus as $m): if (akses_penuh() || in_array($peran, $m['roles'])): ?>
                <a href="?hal=<?= basename($m['file'], '.php') ?>" class="<?= $current === $m['file'] ? 'active' : '' ?>">
                    <?= ikon_menu($m['file']) ?>
                    <span><?= htmlspecialchars($m['label']) ?></span>
                </a>
            <?php endif; endforeach; ?>
        </nav>
        <div class="sidebar-footer">
            <div class="user-chip">
                <div class="user-avatar"><?= htmlspecialchars($inisial) ?></div>
                <div class="user-meta">
                    <strong><?= htmlspecialchars($nama_user) ?></strong>
                    <span><?= htmlspecialchars(label_peran($label)) ?></span>
                </div>
            </div>
            <a href="?hal=logout" class="btn-logout">Keluar</a>
        </div>
    </aside>
    <div class="main-area">
        <header class="topbar no-print">
            <div class="topbar-title">
                <h1><?= htmlspecialchars($page_title ?? 'SIPEOQ') ?></h1>
                <p>Sistem Informasi Persediaan &amp; EOQ &middot; Dadang Store</p>
            </div>
            <div class="topbar-right">
                <span class="date-pill"><?= date('d M Y') ?></span>
            </div>
        </header>
        <main class="content">
<?php
}

function bawah() {
$u = $_SESSION['user'] ?? [];
$nama_u = $u['nama'] ?? ($u['username'] ?? 'Pengguna');
?>
        </main>
        <footer class="mobile-footer no-print">
            <span class="mobile-user"><?= htmlspecialchars($nama_u) ?></span>
            <a href="?hal=logout" class="btn-logout-bottom">Keluar</a>
        </footer>
    </div>
</div>
<script src="assets/script.js"></script>
</body>
</html>
<?php }

$hal = $_GET['hal'] ?? 'dashboard';
if ($hal === 'barang_masuk') {
    $qs = !empty($_GET['id_po']) ? '&id_po=' . urlencode($_GET['id_po']) : '';
    header('Location: ?hal=data_barang&tab=masuk' . $qs);
    exit;
}
if ($hal === 'barang_keluar') {
    $qs = !empty($_GET['id_barang']) ? '&id_barang=' . urlencode($_GET['id_barang']) : '';
    header('Location: ?hal=data_barang&tab=keluar' . $qs);
    exit;
}

if ($hal === 'logout') {
    session_destroy();
    header('Location: index.php');
    exit;
}

// ===== Login =====
// Akun mengikuti tabel pengguna di db_persediaan_eoq.sql (admin, jual, beli, pemilik).
if (!isset($_SESSION['user'])) {

$error = '';
if (($_GET['err'] ?? '') === 'sesi') {
    $error = "Sesi Anda tidak valid lagi (akun tidak ditemukan di basis data). Silakan masuk kembali.";
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    $stmt = $conn->prepare("SELECT * FROM pengguna WHERE username = ?");
    $stmt->bind_param("s", $username);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();

    if ($user && hash_equals($user['password_hash'], hash('sha256', $password))) {
        $_SESSION['user'] = [
            'id_pengguna' => $user['id_pengguna'],
            'nama'        => $user['nama'],
            'username'    => $user['username'],
            'peran'       => $user['peran']
        ];
        header("Location: ?hal=dashboard");
        exit;
    } else {
        $error = "Nama pengguna atau kata sandi tidak valid.";
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dadang Store &middot; Masuk SIPEOQ</title>
    <link rel="stylesheet" href="assets/style.css?v=<?= @filemtime(__DIR__ . '/assets/style.css') ?: '3' ?>">
</head>
<body>
<div class="login-page">
    <div class="login-card">
        <div class="login-brand">
            <div class="brand-mark">DS</div>
            <div class="brand-text">
                <strong style="color:#0f172a;">Dadang Store</strong>
                <span style="color:#64748b;">Sistem Persediaan &amp; EOQ</span>
            </div>
        </div>
        <h2>Masuk ke SIPEOQ</h2>
        <p class="login-sub">Gunakan akun terdaftar untuk mengelola stok dan pemesanan barang.</p>
        <?php if ($error): ?>
            <div class="alert-box alert-err g2"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>
        <form method="post">
            <div class="field">
                <label for="username">Nama pengguna</label>
                <input type="text" id="username" name="username" placeholder="Masukkan username" autocomplete="username" required>
            </div>
            <div class="field">
                <label for="password">Kata sandi</label>
                <input type="password" id="password" name="password" placeholder="Masukkan kata sandi" autocomplete="current-password" required>
            </div>
            <button type="submit" class="btn">Masuk</button>
        </form>
        <div class="login-foot">SIPEOQ &middot; Dadang Store</div>
    </div>
</div>
</body>
</html>
<?php
    exit;
}

// ===== dashboard =====
if ($hal === 'dashboard') {
wajib_login();
$page_title = 'Dashboard Stok';
$tahun_ini = (int)date('Y');

$res_barang = $conn->query("SELECT id_barang, harga_beli FROM barang ORDER BY id_barang ASC");
$daftar = [];
$perlu_dipesan = 0;
$total_stok = 0;
$nilai_persediaan = 0.0;
while ($r = $res_barang->fetch_assoc()) {
    $m = hitung_metrik_eoq($conn, $r['id_barang']);
    if (!$m) continue;
    if ($m['perlu_pesan']) $perlu_dipesan++;
    $total_stok += (int)$m['stok'];
    $nilai_persediaan += (int)$m['stok'] * (float)$r['harga_beli'];
    $daftar[] = $m;
}

$total_barang = count($daftar);
$po_berjalan = (int)$conn->query("SELECT COUNT(*) AS c FROM pesanan_pembelian WHERE status_po IN ('dibuat','dikirim')")->fetch_assoc()['c'];

$rekap_dash = $conn->query("SELECT
    COALESCE(SUM(CASE WHEN jenis = 'masuk' THEN jumlah ELSE 0 END), 0) AS t_masuk,
    COALESCE(SUM(CASE WHEN jenis = 'keluar' THEN jumlah ELSE 0 END), 0) AS t_keluar
    FROM transaksi_stok")->fetch_assoc();
$total_masuk = (int)($rekap_dash['t_masuk'] ?? 0);
$total_keluar = (int)($rekap_dash['t_keluar'] ?? 0);

// Data grafik bulanan (tahun berjalan)
$bulanan = [];
for ($b = 1; $b <= 12; $b++) {
    $bulanan[$b] = ['masuk' => 0, 'keluar' => 0];
}
$stmt_bln = $conn->prepare("SELECT MONTH(tanggal) AS bln,
    COALESCE(SUM(CASE WHEN jenis = 'masuk' THEN jumlah ELSE 0 END), 0) AS masuk,
    COALESCE(SUM(CASE WHEN jenis = 'keluar' THEN jumlah ELSE 0 END), 0) AS keluar
    FROM transaksi_stok
    WHERE YEAR(tanggal) = ?
    GROUP BY MONTH(tanggal)");
$stmt_bln->bind_param("i", $tahun_ini);
$stmt_bln->execute();
$res_bln = $stmt_bln->get_result();
$max_bar = 1;
while ($rb = $res_bln->fetch_assoc()) {
    $idx = (int)$rb['bln'];
    if ($idx >= 1 && $idx <= 12) {
        $bulanan[$idx]['masuk'] = (int)$rb['masuk'];
        $bulanan[$idx]['keluar'] = (int)$rb['keluar'];
        $max_bar = max($max_bar, (int)$rb['masuk'], (int)$rb['keluar']);
    }
}
$nama_bulan = [1=>'Jan','Feb','Mar','Apr','Mei','Jun','Jul','Agu','Sep','Okt','Nov','Des'];

// Aktivitas gudang terbaru
$aktivitas = $conn->query("SELECT t.id_transaksi, t.tanggal, t.jenis, t.jumlah, b.nama_barang, u.nama
    FROM transaksi_stok t
    JOIN barang b ON t.id_barang = b.id_barang
    LEFT JOIN pengguna u ON t.id_pengguna = u.id_pengguna
    ORDER BY t.tanggal DESC, t.id_transaksi DESC
    LIMIT 6")->fetch_all(MYSQLI_ASSOC);

atas($page_title);
?>
<?php if (isset($_GET['err']) && $_GET['err'] === 'akses_ditolak'): ?>
    <div class="alert-box alert-err g3">Akses halaman dibatasi sesuai peran pengguna.</div>
<?php endif; ?>

<section class="hero-banner">
    <div class="hero-content">
        <div class="hero-kicker">Sistem Informasi Persediaan &middot; Dadang Store</div>
        <h2>Pantau Stok &amp; Pemesanan dengan Mudah</h2>
        <p>Ringkasan stok real-time, pergerakan barang masuk dan keluar, serta pemantauan titik pemesanan ulang agar persediaan toko tetap terkendali.</p>
    </div>
    <div class="hero-badge">Tahun <?= $tahun_ini ?></div>
</section>

<div class="kpi-grid">
    <div class="stat-card accent-teal">
        <div class="label">Jenis Barang</div>
        <div class="val"><?= $total_barang ?></div>
        <div class="sub">item terdaftar</div>
    </div>
    <div class="stat-card accent-blue">
        <div class="label">Total Stok</div>
        <div class="val"><?= number_format($total_stok, 0, ',', '.') ?></div>
        <div class="sub">unit tersedia</div>
    </div>
    <div class="stat-card accent-teal">
        <div class="label">Barang Masuk</div>
        <div class="val text-teal"><?= number_format($total_masuk, 0, ',', '.') ?></div>
        <div class="sub">akumulasi tercatat</div>
    </div>
    <div class="stat-card accent-amber">
        <div class="label">Barang Keluar</div>
        <div class="val text-amber"><?= number_format($total_keluar, 0, ',', '.') ?></div>
        <div class="sub">akumulasi tercatat</div>
    </div>
</div>

<div class="cards-3">
    <div class="stat-card">
        <div class="label">Nilai Persediaan</div>
        <div class="val"><?= rupiah($nilai_persediaan) ?></div>
        <div class="sub">berdasarkan harga beli</div>
    </div>
    <div class="stat-card accent-red">
        <div class="label">Perlu Pesan Ulang</div>
        <div class="val <?= $perlu_dipesan > 0 ? 'text-red' : '' ?>"><?= $perlu_dipesan ?></div>
        <div class="sub">barang stok &le; batas ROP</div>
    </div>
    <div class="stat-card">
        <div class="label">PO Berjalan</div>
        <div class="val"><?= $po_berjalan ?></div>
        <div class="sub">status dibuat / dikirim</div>
    </div>
</div>

<div class="panel-grid">
    <div class="panel-card">
        <div class="panel-head">
            <div>
                <h3>Pergerakan Barang Bulanan</h3>
                <p>Perbandingan kuantitas masuk dan keluar tahun <?= $tahun_ini ?></p>
            </div>
        </div>
        <div class="bar-chart">
            <?php for ($m_idx = 1; $m_idx <= 12; $m_idx++):
                $in_val = $bulanan[$m_idx]['masuk'];
                $out_val = $bulanan[$m_idx]['keluar'];
                $h_in = $in_val > 0 ? max(6, round(($in_val / $max_bar) * 145)) : 4;
                $h_out = $out_val > 0 ? max(6, round(($out_val / $max_bar) * 145)) : 4;
            ?>
            <div class="bar-col" title="<?= $nama_bulan[$m_idx] ?>: Masuk <?= $in_val ?>, Keluar <?= $out_val ?>">
                <div class="bar-pair">
                    <div class="bar bar-in" style="height:<?= $h_in ?>px;"></div>
                    <div class="bar bar-out" style="height:<?= $h_out ?>px;"></div>
                </div>
                <span class="bar-label"><?= $nama_bulan[$m_idx] ?></span>
            </div>
            <?php endfor; ?>
        </div>
        <div class="chart-legend">
            <span><i class="dot dot-in"></i>Barang masuk</span>
            <span><i class="dot dot-out"></i>Barang keluar</span>
        </div>
    </div>

    <div class="panel-card">
        <div class="panel-head">
            <div>
                <h3>Status Stok Barang</h3>
                <p>Perbandingan stok terhadap batas ROP</p>
            </div>
        </div>
        <table>
            <thead>
                <tr>
                    <th>Barang</th>
                    <th>Stok</th>
                    <th>ROP</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach (array_slice($daftar, 0, 6) as $item): ?>
                <tr>
                    <td><?= htmlspecialchars($item['nama_barang']) ?></td>
                    <td><strong><?= (int)$item['stok'] ?></strong></td>
                    <td><?= (int)$item['rop'] ?></td>
                    <td>
                        <?php if ($item['perlu_pesan']): ?>
                            <span class="badge badge-warn">Perlu dipesan</span>
                        <?php else: ?>
                            <span class="badge badge-ok">Aman</span>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($daftar)): ?>
                <tr><td colspan="4">Belum ada data barang.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="panel-card">
    <div class="panel-head">
        <div>
            <h3>Aktivitas Gudang Terbaru</h3>
            <p>Riwayat keluar masuk barang terakhir yang tercatat oleh sistem</p>
        </div>
        <?php if (akses_penuh() || in_array($_SESSION['user']['peran'] ?? '', ['admin_gudang', 'penjualan'])): ?>
            <a href="?hal=data_barang&tab=history" class="btn btn-outline btn-sm">Lihat semua</a>
        <?php endif; ?>
    </div>
    <table>
        <thead>
            <tr>
                <th>Tanggal</th>
                <th>Keterangan</th>
                <th>Nama Barang</th>
                <th>Jumlah</th>
                <th>Petugas</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($aktivitas as $ak): ?>
            <tr>
                <td><?= date('d-m-Y', strtotime($ak['tanggal'])) ?></td>
                <td>
                    <?php if ($ak['jenis'] === 'masuk'): ?>
                        <span class="badge badge-ok">Barang Masuk</span>
                    <?php else: ?>
                        <span class="badge badge-out">Barang Keluar</span>
                    <?php endif; ?>
                </td>
                <td><?= htmlspecialchars($ak['nama_barang']) ?></td>
                <td><strong><?= (int)$ak['jumlah'] ?></strong></td>
                <td><?= htmlspecialchars($ak['nama'] ?? '-') ?></td>
            </tr>
            <?php endforeach; ?>
            <?php if (empty($aktivitas)): ?>
            <tr><td colspan="5">Belum ada aktivitas gudang tercatat.</td></tr>
            <?php endif; ?>
        </tbody>
    </table>
</div>
<?php
    bawah();
    exit;
}

// ===== data_barang (Terpadu: Daftar Barang, Barang Masuk, Barang Keluar, History) =====
if ($hal === 'data_barang') {
wajib_login(['admin_gudang', 'penjualan']);
$peran_aktif = $_SESSION['user']['peran'] ?? '';
$bisa_kelola = akses_penuh() || $peran_aktif === 'admin_gudang';
$bisa_keluar = akses_penuh() || $peran_aktif === 'penjualan';

$tab = $_GET['tab'] ?? ($bisa_kelola ? 'daftar' : 'keluar');
$tab_valid = ['daftar', 'masuk', 'keluar', 'history'];
if (!in_array($tab, $tab_valid, true)) {
    $tab = $bisa_kelola ? 'daftar' : 'keluar';
}
if (!$bisa_kelola && in_array($tab, ['daftar', 'masuk'], true)) {
    $tab = 'keluar';
}
$page_title = 'Data Barang';

$pesan = '';
$error = '';

// --- Aksi POST untuk Tab Daftar Barang (tambah/ubah barang) ---
if ($tab === 'daftar' && $bisa_kelola && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $aksi         = $_POST['aksi'] ?? '';
    $id_barang    = trim($_POST['id_barang'] ?? '');
    $id_pemasok   = trim($_POST['id_pemasok'] ?? '');
    $nama_barang  = trim($_POST['nama_barang'] ?? '');
    $kategori     = trim($_POST['kategori'] ?? 'Sembako');
    $satuan       = trim($_POST['satuan'] ?? '');
    $harga_beli   = (float)($_POST['harga_beli'] ?? 0);
    $stok         = (int)($_POST['stok'] ?? 0);
    $biaya_pesan  = (float)($_POST['biaya_pesan'] ?? 0);
    $biaya_simpan = (float)($_POST['biaya_simpan'] ?? 0);
    $safety_stock = (int)($_POST['safety_stock'] ?? 0);

    if ($id_barang === '' || $nama_barang === '' || $id_pemasok === '' || $satuan === '') {
        $error = "Kode barang, pemasok, nama barang, dan satuan wajib diisi.";
    } elseif ($harga_beli < 0 || $stok < 0 || $biaya_pesan < 0 || $biaya_simpan <= 0 || $safety_stock < 0) {
        $error = "Harga, stok, biaya pesan, dan safety stock tidak boleh negatif, serta biaya simpan (H) harus lebih dari 0.";
    } else {
        try {
            if ($aksi === 'tambah') {
                $stmt = $conn->prepare("INSERT INTO barang (id_barang, id_pemasok, nama_barang, kategori, satuan, harga_beli, stok, biaya_pesan, biaya_simpan, safety_stock) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $stmt->bind_param("sssssdiddi", $id_barang, $id_pemasok, $nama_barang, $kategori, $satuan, $harga_beli, $stok, $biaya_pesan, $biaya_simpan, $safety_stock);
                $stmt->execute();
                $pesan = "Data barang $id_barang berhasil ditambahkan.";
            } elseif ($aksi === 'ubah') {
                $stmt = $conn->prepare("UPDATE barang SET id_pemasok=?, nama_barang=?, kategori=?, satuan=?, harga_beli=?, stok=?, biaya_pesan=?, biaya_simpan=?, safety_stock=? WHERE id_barang=?");
                $stmt->bind_param("ssssdiddis", $id_pemasok, $nama_barang, $kategori, $satuan, $harga_beli, $stok, $biaya_pesan, $biaya_simpan, $safety_stock, $id_barang);
                $stmt->execute();
                $pesan = "Data barang $id_barang berhasil diperbarui.";
            } else {
                $error = "Aksi formulir tidak dikenali.";
            }
        } catch (mysqli_sql_exception $e) {
            $error = pesan_error_aman("Gagal menyimpan data barang", $e);
        }
    }
}

// --- Aksi Hapus Barang ---
if ($tab === 'daftar' && $bisa_kelola && isset($_GET['hapus'])) {
    $id_hapus = trim($_GET['hapus']);
    try {
        $cek_trx = $conn->prepare("SELECT COUNT(*) AS c FROM transaksi_stok WHERE id_barang = ?");
        $cek_trx->bind_param("s", $id_hapus);
        $cek_trx->execute();
        $jml_trx = (int)$cek_trx->get_result()->fetch_assoc()['c'];

        $cek_po = $conn->prepare("SELECT COUNT(*) AS c FROM detail_po WHERE id_barang = ?");
        $cek_po->bind_param("s", $id_hapus);
        $cek_po->execute();
        $jml_po = (int)$cek_po->get_result()->fetch_assoc()['c'];

        if ($jml_trx > 0 || $jml_po > 0) {
            $error = "Barang yang sudah memiliki riwayat transaksi atau pemesanan stok (PO) tidak dapat dihapus.";
        } else {
            $del_eoq = $conn->prepare("DELETE FROM hasil_eoq WHERE id_barang = ?");
            $del_eoq->bind_param("s", $id_hapus);
            $del_eoq->execute();
            $del = $conn->prepare("DELETE FROM barang WHERE id_barang = ?");
            $del->bind_param("s", $id_hapus);
            $del->execute();
            $pesan = "Data barang $id_hapus berhasil dihapus.";
        }
    } catch (mysqli_sql_exception $e) {
        $error = pesan_error_aman("Barang tidak dapat dihapus karena masih digunakan di data lain", $e);
    }
}

// --- Aksi POST untuk Tab Barang Masuk ---
if ($tab === 'masuk' && $bisa_kelola && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $aksi   = $_POST['aksi'] ?? '';
    $id_po  = trim($_POST['id_po'] ?? '');
    $jumlah = (int)($_POST['jumlah_diterima'] ?? 0);
    $sesuai = isset($_POST['sesuai']);

    $stmt = $conn->prepare("SELECT d.id_barang, d.jumlah_pesan FROM detail_po d JOIN pesanan_pembelian p ON d.id_po = p.id_po WHERE p.id_po = ? AND p.status_po = 'dikirim'");
    $stmt->bind_param("s", $id_po);
    $stmt->execute();
    $po_detail = $stmt->get_result()->fetch_assoc();

    if (!$po_detail) {
        $error = "PO tidak ditemukan atau belum berstatus dikirim.";
    } elseif ($aksi === 'tolak' || !$sesuai) {
        $pesan = "Barang pada $id_po ditolak karena tidak sesuai pesanan. Stok tidak berubah dan retur ditangani di luar sistem.";
    } elseif ($jumlah <= 0) {
        $error = "Jumlah diterima harus lebih dari 0.";
    } elseif ($aksi === 'simpan') {
        kunci_proses($conn);
        try {
            $stok_sebelum = ambil_stok_barang($conn, $po_detail['id_barang']);
            $id_trx = kode_otomatis($conn, 'transaksi_stok', 'id_transaksi', 'TRX-', 4);
            $id_user = $_SESSION['user']['id_pengguna'];
            $ins = $conn->prepare("INSERT INTO transaksi_stok (id_transaksi, id_barang, id_pengguna, tanggal, jenis, jumlah) VALUES (?, ?, ?, CURDATE(), 'masuk', ?)");
            $ins->bind_param("sssi", $id_trx, $po_detail['id_barang'], $id_user, $jumlah);
            $ins->execute();

            $stok_sesudah = ambil_stok_barang($conn, $po_detail['id_barang']);
            if ($stok_sesudah === $stok_sebelum) {
                $upd_stok = $conn->prepare("UPDATE barang SET stok = stok + ? WHERE id_barang = ?");
                $upd_stok->bind_param("is", $jumlah, $po_detail['id_barang']);
                $upd_stok->execute();
                $stok_sesudah = $stok_sebelum + $jumlah;
            }

            $upd = $conn->prepare("UPDATE pesanan_pembelian SET status_po = 'diterima' WHERE id_po = ?");
            $upd->bind_param("s", $id_po);
            $upd->execute();

            lepas_kunci($conn);
            $pesan = "Penerimaan $jumlah unit tersimpan ($id_trx). Stok bertambah menjadi $stok_sesudah unit dan status $id_po diterima.";
        } catch (mysqli_sql_exception $e) {
            lepas_kunci($conn);
            $error = pesan_error_aman("Gagal menyimpan barang masuk", $e);
        }
    }
}

// --- Aksi POST untuk Tab Barang Keluar ---
$barang_opsi = $conn->query("SELECT id_barang, nama_barang, stok FROM barang ORDER BY id_barang ASC")->fetch_all(MYSQLI_ASSOC);
$selected_id = $_POST['id_barang'] ?? ($_GET['id_barang'] ?? ($barang_opsi[0]['id_barang'] ?? ''));

if ($tab === 'keluar' && $bisa_keluar && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $jumlah = (int)($_POST['jumlah'] ?? 0);
    $stok_sebelum = ambil_stok_barang($conn, $selected_id);

    if ($selected_id === '') {
        $error = "Silakan pilih barang terlebih dahulu.";
    } elseif ($jumlah <= 0) {
        $error = "Jumlah keluar harus lebih dari 0.";
    } elseif ($jumlah > $stok_sebelum) {
        $error = "Stok tidak mencukupi. Stok tersedia saat ini: $stok_sebelum unit.";
    } else {
        kunci_proses($conn);
        try {
            $id_trx = kode_otomatis($conn, 'transaksi_stok', 'id_transaksi', 'TRX-', 4);
            $id_user = $_SESSION['user']['id_pengguna'];
            $stmt = $conn->prepare("INSERT INTO transaksi_stok (id_transaksi, id_barang, id_pengguna, tanggal, jenis, jumlah) VALUES (?, ?, ?, CURDATE(), 'keluar', ?)");
            $stmt->bind_param("sssi", $id_trx, $selected_id, $id_user, $jumlah);
            $stmt->execute();

            $stok_sesudah = ambil_stok_barang($conn, $selected_id);
            if ($stok_sesudah === $stok_sebelum) {
                $upd_stok = $conn->prepare("UPDATE barang SET stok = stok - ? WHERE id_barang = ?");
                $upd_stok->bind_param("is", $jumlah, $selected_id);
                $upd_stok->execute();
            }

            $metrik = hitung_metrik_eoq($conn, $selected_id);
            if ($metrik) {
                simpan_hasil_eoq($conn, $metrik);
            }

            lepas_kunci($conn);

            if ($metrik && $metrik['perlu_pesan']) {
                $pesan = "Tersimpan ($id_trx). Stok {$metrik['stok']} ≤ ROP {$metrik['rop']}, rekomendasi EOQ ({$metrik['eoq']} unit) tersedia di menu Rekomendasi EOQ.";
            } elseif ($metrik) {
                $pesan = "Tersimpan ($id_trx). Stok tersisa {$metrik['stok']} unit (masih di atas ROP {$metrik['rop']}).";
            } else {
                $pesan = "Transaksi keluar $id_trx berhasil disimpan.";
            }
        } catch (mysqli_sql_exception $e) {
            lepas_kunci($conn);
            $error = pesan_error_aman("Gagal menyimpan transaksi keluar", $e);
        }
    }
}

// --- Hitung total ringkasan barang masuk & keluar ---
$rekap_total = $conn->query("SELECT
    COALESCE(SUM(CASE WHEN jenis = 'masuk' THEN jumlah ELSE 0 END), 0) AS total_masuk,
    COALESCE(SUM(CASE WHEN jenis = 'keluar' THEN jumlah ELSE 0 END), 0) AS total_keluar,
    COUNT(*) AS total_trx
    FROM transaksi_stok")->fetch_assoc();
$total_masuk_all  = (int)($rekap_total['total_masuk'] ?? 0);
$total_keluar_all = (int)($rekap_total['total_keluar'] ?? 0);
$total_trx_all    = (int)($rekap_total['total_trx'] ?? 0);

// --- Rekap masuk & keluar per barang ---
$rekap_per_barang = [];
$res_rekap = $conn->query("SELECT id_barang,
    COALESCE(SUM(CASE WHEN jenis = 'masuk' THEN jumlah ELSE 0 END), 0) AS jml_masuk,
    COALESCE(SUM(CASE WHEN jenis = 'keluar' THEN jumlah ELSE 0 END), 0) AS jml_keluar
    FROM transaksi_stok GROUP BY id_barang");
while ($rk = $res_rekap->fetch_assoc()) {
    $rekap_per_barang[$rk['id_barang']] = [
        'masuk' => (int)$rk['jml_masuk'],
        'keluar' => (int)$rk['jml_keluar'],
    ];
}

atas($page_title);
?>
<div class="toolbar" style="margin-bottom:16px;flex-wrap:wrap;gap:8px;">
    <div style="display:flex;gap:8px;flex-wrap:wrap;">
        <?php if ($bisa_kelola): ?>
            <a href="?hal=data_barang&tab=daftar" class="btn <?= $tab === 'daftar' ? '' : 'btn-outline' ?>">Daftar Barang</a>
            <a href="?hal=data_barang&tab=masuk" class="btn <?= $tab === 'masuk' ? '' : 'btn-outline' ?>">Barang Masuk</a>
        <?php endif; ?>
        <?php if ($bisa_keluar): ?>
            <a href="?hal=data_barang&tab=keluar" class="btn <?= $tab === 'keluar' ? '' : 'btn-outline' ?>">Barang Keluar</a>
        <?php endif; ?>
        <a href="?hal=data_barang&tab=history" class="btn <?= $tab === 'history' ? '' : 'btn-outline' ?>">History Mutasi</a>
    </div>
</div>

<?php if ($pesan): ?><div class="alert-box g3"><?= htmlspecialchars($pesan) ?></div><?php endif; ?>
<?php if ($error): ?><div class="alert-box alert-err g3"><?= htmlspecialchars($error) ?></div><?php endif; ?>

<?php if ($tab === 'daftar' && $bisa_kelola):
    $edit_item = null;
    if (isset($_GET['ubah'])) {
        $st = $conn->prepare("SELECT * FROM barang WHERE id_barang = ?");
        $st->bind_param("s", $_GET['ubah']);
        $st->execute();
        $edit_item = $st->get_result()->fetch_assoc();
    }

    $cari = trim($_GET['cari'] ?? '');
    if ($cari !== '') {
        $like = "%$cari%";
        $stmt = $conn->prepare("SELECT * FROM barang WHERE id_barang LIKE ? OR nama_barang LIKE ? ORDER BY id_barang ASC");
        $stmt->bind_param("ss", $like, $like);
        $stmt->execute();
        $barang_list = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    } else {
        $barang_list = $conn->query("SELECT * FROM barang ORDER BY id_barang ASC")->fetch_all(MYSQLI_ASSOC);
    }

    $pemasok_list = $conn->query("SELECT id_pemasok, nama_pemasok FROM pemasok ORDER BY id_pemasok")->fetch_all(MYSQLI_ASSOC);
    $tampil_form = isset($_GET['tambah']) || $edit_item !== null;

    $history_terbaru = $conn->query("SELECT t.id_transaksi, t.tanggal, t.jenis, t.jumlah, b.id_barang, b.nama_barang, u.nama
        FROM transaksi_stok t
        JOIN barang b ON t.id_barang = b.id_barang
        LEFT JOIN pengguna u ON t.id_pengguna = u.id_pengguna
        ORDER BY t.tanggal DESC, t.id_transaksi DESC
        LIMIT 10")->fetch_all(MYSQLI_ASSOC);
?>
<div class="toolbar">
    <form method="get" class="g6">
        <input type="hidden" name="hal" value="data_barang">
        <input type="hidden" name="tab" value="daftar">
        <input type="text" name="cari" placeholder="Cari barang..." value="<?= htmlspecialchars($cari) ?>" class="g7">
    </form>
    <a href="?hal=data_barang&tab=daftar&tambah=1" class="btn">+ Tambah barang</a>
</div>

<?php if ($tampil_form): ?>
<div class="modal-card">
    <h3 class="g5"><?= $edit_item ? 'Ubah Data Barang' : 'Tambah Data Barang' ?></h3>
    <?php if (empty($pemasok_list)): ?>
        <div class="alert-box alert-err g3">Belum ada data pemasok. Silakan tambahkan pemasok terlebih dahulu di menu <b>Data Pemasok</b>.</div>
    <?php else: ?>
    <form method="post" action="?hal=data_barang&tab=daftar" class="form-grid">
        <input type="hidden" name="aksi" value="<?= $edit_item ? 'ubah' : 'tambah' ?>">
        <div class="form-row">
            <label>Kode Barang</label>
            <input type="text" name="id_barang" value="<?= htmlspecialchars($edit_item['id_barang'] ?? kode_otomatis($conn, 'barang', 'id_barang', 'BRG-')) ?>" <?= $edit_item ? 'readonly' : 'required' ?>>
        </div>
        <div class="form-row">
            <label>Pemasok Utama</label>
            <select name="id_pemasok" required>
                <?php foreach ($pemasok_list as $p): ?>
                    <option value="<?= htmlspecialchars($p['id_pemasok']) ?>" <?= ($edit_item['id_pemasok'] ?? '') === $p['id_pemasok'] ? 'selected' : '' ?>>
                        <?= htmlspecialchars($p['id_pemasok'] . ' - ' . $p['nama_pemasok']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="form-row">
            <label>Nama Barang</label>
            <input type="text" name="nama_barang" value="<?= htmlspecialchars($edit_item['nama_barang'] ?? '') ?>" required>
        </div>
        <div class="form-row">
            <label>Kategori &amp; Satuan</label>
            <div class="g8">
                <input type="text" name="kategori" placeholder="Kategori" value="<?= htmlspecialchars($edit_item['kategori'] ?? 'Sembako') ?>" required>
                <input type="text" name="satuan" placeholder="Satuan (mis. karung)" value="<?= htmlspecialchars($edit_item['satuan'] ?? 'karung') ?>" required>
            </div>
        </div>
        <div class="form-row">
            <label>Harga Beli &amp; Stok</label>
            <div class="g8">
                <input type="number" name="harga_beli" step="any" min="0" placeholder="Harga beli" value="<?= htmlspecialchars($edit_item['harga_beli'] ?? '65000') ?>" required>
                <input type="number" name="stok" min="0" placeholder="Stok awal" value="<?= htmlspecialchars($edit_item['stok'] ?? '200') ?>" required>
            </div>
        </div>
        <div class="form-row">
            <label>Biaya Pesan (S)</label>
            <input type="number" name="biaya_pesan" step="any" min="0" value="<?= htmlspecialchars($edit_item['biaya_pesan'] ?? '150000') ?>" required>
        </div>
        <div class="form-row">
            <label>Biaya Simpan (H)</label>
            <input type="number" name="biaya_simpan" step="any" min="0.01" value="<?= htmlspecialchars($edit_item['biaya_simpan'] ?? '6000') ?>" required>
        </div>
        <div class="form-row">
            <label>Safety Stock (SS)</label>
            <input type="number" name="safety_stock" min="0" value="<?= htmlspecialchars($edit_item['safety_stock'] ?? '20') ?>" required>
        </div>
        <div class="g8">
            <button type="submit" class="btn">Simpan</button>
            <a href="?hal=data_barang&tab=daftar" class="btn btn-outline">Batal</a>
        </div>
    </form>
    <?php endif; ?>
</div>
<?php endif; ?>

<table>
    <thead>
        <tr>
            <th>Kode</th>
            <th>Nama</th>
            <th>Satuan</th>
            <th>Stok</th>
            <th>Masuk</th>
            <th>Keluar</th>
            <th>Harga beli</th>
            <th>S</th>
            <th>H</th>
            <th>SS</th>
            <th>Aksi</th>
        </tr>
    </thead>
    <tbody>
        <?php foreach ($barang_list as $b):
            $rk = $rekap_per_barang[$b['id_barang']] ?? ['masuk' => 0, 'keluar' => 0];
        ?>
        <tr>
            <td><?= htmlspecialchars($b['id_barang']) ?></td>
            <td><?= htmlspecialchars($b['nama_barang']) ?></td>
            <td><?= htmlspecialchars($b['satuan']) ?></td>
            <td><?= (int)$b['stok'] ?></td>
            <td><?= $rk['masuk'] ?></td>
            <td><?= $rk['keluar'] ?></td>
            <td><?= number_format((float)$b['harga_beli'], 0, ',', '.') ?></td>
            <td><?= number_format((float)$b['biaya_pesan'], 0, ',', '.') ?></td>
            <td><?= number_format((float)$b['biaya_simpan'], 0, ',', '.') ?></td>
            <td><?= (int)$b['safety_stock'] ?></td>
            <td>
                <a href="?hal=data_barang&tab=daftar&ubah=<?= urlencode($b['id_barang']) ?>" class="g9">Ubah</a> &middot;
                <a href="?hal=data_barang&tab=daftar&hapus=<?= urlencode($b['id_barang']) ?>" data-konfirmasi="Hapus barang ini?" class="g9">Hapus</a>
            </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($barang_list)): ?>
        <tr><td colspan="11">Belum ada data barang.</td></tr>
        <?php endif; ?>
    </tbody>
</table>

<div class="g18" style="margin-top:16px;display:flex;justify-content:space-between;flex-wrap:wrap;gap:12px;">
    <span><strong>Total Barang Masuk:</strong> <?= number_format($total_masuk_all, 0, ',', '.') ?> unit</span>
    <span><strong>Total Barang Keluar:</strong> <?= number_format($total_keluar_all, 0, ',', '.') ?> unit</span>
    <span><strong>Total Transaksi Tercatat:</strong> <?= number_format($total_trx_all, 0, ',', '.') ?> kali</span>
</div>

<div class="toolbar" style="margin-top:20px;margin-bottom:8px;">
    <h3 style="margin:0;">Riwayat Mutasi Barang Terbaru (Masuk &amp; Keluar)</h3>
    <a href="?hal=data_barang&tab=history" class="btn btn-outline">Lihat semua history</a>
</div>
<table>
    <thead>
        <tr>
            <th>ID Transaksi</th>
            <th>Tanggal</th>
            <th>Keterangan</th>
            <th>Barang</th>
            <th>Jumlah</th>
            <th>Petugas</th>
        </tr>
    </thead>
    <tbody>
        <?php foreach ($history_terbaru as $h): ?>
        <tr>
            <td><?= htmlspecialchars($h['id_transaksi']) ?></td>
            <td><?= date('d-m-Y', strtotime($h['tanggal'])) ?></td>
            <td><strong><?= $h['jenis'] === 'masuk' ? 'Barang Masuk' : 'Barang Keluar' ?></strong></td>
            <td><?= htmlspecialchars($h['id_barang'] . ' · ' . $h['nama_barang']) ?></td>
            <td><?= (int)$h['jumlah'] ?></td>
            <td><?= htmlspecialchars($h['nama'] ?? '-') ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($history_terbaru)): ?>
        <tr><td colspan="6">Belum ada riwayat barang masuk maupun keluar.</td></tr>
        <?php endif; ?>
    </tbody>
</table>

<?php elseif ($tab === 'masuk' && $bisa_kelola):
    $po_list = $conn->query("SELECT p.id_po, pm.nama_pemasok, b.nama_barang, d.jumlah_pesan
                             FROM pesanan_pembelian p
                             JOIN pemasok pm ON p.id_pemasok = pm.id_pemasok
                             JOIN detail_po d ON p.id_po = d.id_po
                             JOIN barang b ON d.id_barang = b.id_barang
                             WHERE p.status_po = 'dikirim'
                             ORDER BY p.id_po ASC")->fetch_all(MYSQLI_ASSOC);

    $selected_po = $po_list[0] ?? null;
    if (isset($_GET['id_po'])) {
        foreach ($po_list as $item) {
            if ($item['id_po'] === $_GET['id_po']) {
                $selected_po = $item;
                break;
            }
        }
    }
?>
<h3 class="g5">Catat Barang Masuk (Penerimaan PO)</h3>
<?php if ($selected_po): ?>
<form method="post" action="?hal=data_barang&tab=masuk" class="form-grid">
    <div class="form-row">
        <label>Nomor PO</label>
        <select name="id_po" data-pilih="id_po">
            <?php foreach ($po_list as $po): ?>
                <option value="<?= htmlspecialchars($po['id_po']) ?>" <?= $po['id_po'] === $selected_po['id_po'] ? 'selected' : '' ?>>
                    <?= htmlspecialchars($po['id_po'] . ' · ' . $po['nama_pemasok']) ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="form-row">
        <label>Barang</label>
        <input type="text" value="<?= htmlspecialchars($selected_po['nama_barang']) ?>" readonly>
    </div>
    <div class="form-row">
        <label>Jumlah dipesan</label>
        <input type="number" value="<?= (int)$selected_po['jumlah_pesan'] ?>" readonly>
    </div>
    <div class="form-row">
        <label>Jumlah diterima</label>
        <input type="number" name="jumlah_diterima" value="<?= (int)$selected_po['jumlah_pesan'] ?>" min="1" required>
    </div>
    <div class="form-row">
        <label></label>
        <label class="g10">
            <input type="checkbox" name="sesuai" checked class="g11">
            Barang sesuai pesanan
        </label>
    </div>
    <div class="form-row">
        <label></label>
        <div class="g12">
            <button type="submit" name="aksi" value="simpan" class="btn">Simpan penerimaan</button>
            <button type="submit" name="aksi" value="tolak" class="btn btn-outline">Tolak barang</button>
        </div>
    </div>
</form>
<?php else: ?>
<div class="alert-box g5">Tidak ada pemesanan stok (PO) berstatus <b>dikirim</b> yang menunggu penerimaan.</div>
<?php endif; ?>

<?php elseif ($tab === 'keluar' && $bisa_keluar):
    $stok_tersedia = $selected_id !== '' ? ambil_stok_barang($conn, $selected_id) : 0;
?>
<h3 class="g5">Catat Barang Keluar</h3>
<?php if (empty($barang_opsi)): ?>
    <div class="alert-box g5">Belum ada data barang. Silakan tambahkan barang terlebih dahulu di tab <b>Daftar Barang</b>.</div>
<?php else: ?>
<form method="post" action="?hal=data_barang&tab=keluar" class="form-grid">
    <div class="form-row">
        <label>Barang</label>
        <select name="id_barang" data-pilih="id_barang">
            <?php foreach ($barang_opsi as $b): ?>
                <option value="<?= htmlspecialchars($b['id_barang']) ?>" <?= $b['id_barang'] === $selected_id ? 'selected' : '' ?>>
                    <?= htmlspecialchars($b['id_barang'] . ' · ' . $b['nama_barang']) ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="form-row">
        <label>Stok tersedia</label>
        <div class="g13"><?= $stok_tersedia ?></div>
    </div>
    <div class="form-row">
        <label>Jumlah keluar</label>
        <input type="number" name="jumlah" value="<?= $stok_tersedia > 0 ? min(50, $stok_tersedia) : 1 ?>" min="1" max="<?= max(1, $stok_tersedia) ?>" class="g14" required>
    </div>
    <div class="form-row">
        <label></label>
        <div>
            <button type="submit" class="btn">Simpan transaksi</button>
        </div>
    </div>
</form>
<?php endif; ?>

<?php else: // tab history
    $filter_jenis  = $_GET['jenis'] ?? 'semua';
    $filter_barang = trim($_GET['barang'] ?? '');

    $where = [];
    $types = '';
    $params = [];
    if ($filter_jenis === 'masuk' || $filter_jenis === 'keluar') {
        $where[] = "t.jenis = ?";
        $types .= 's';
        $params[] = $filter_jenis;
    }
    if ($filter_barang !== '') {
        $where[] = "t.id_barang = ?";
        $types .= 's';
        $params[] = $filter_barang;
    }
    $sql_where = $where ? (' WHERE ' . implode(' AND ', $where)) : '';
    $sql_hist = "SELECT t.id_transaksi, t.tanggal, t.jenis, t.jumlah, b.id_barang, b.nama_barang, u.nama
                 FROM transaksi_stok t
                 JOIN barang b ON t.id_barang = b.id_barang
                 LEFT JOIN pengguna u ON t.id_pengguna = u.id_pengguna"
                 . $sql_where . " ORDER BY t.tanggal DESC, t.id_transaksi DESC";
    $stmt_h = $conn->prepare($sql_hist);
    if ($types !== '') {
        $stmt_h->bind_param($types, ...$params);
    }
    $stmt_h->execute();
    $history_all = $stmt_h->get_result()->fetch_all(MYSQLI_ASSOC);

    $sum_masuk_f = 0;
    $sum_keluar_f = 0;
    foreach ($history_all as $row_h) {
        if ($row_h['jenis'] === 'masuk') $sum_masuk_f += (int)$row_h['jumlah'];
        else $sum_keluar_f += (int)$row_h['jumlah'];
    }
?>
<div class="toolbar">
    <form method="get" class="g17" style="flex-wrap:wrap;">
        <input type="hidden" name="hal" value="data_barang">
        <input type="hidden" name="tab" value="history">
        <select name="jenis" onchange="this.form.submit()">
            <option value="semua" <?= $filter_jenis === 'semua' ? 'selected' : '' ?>>Keterangan: Semua (Masuk &amp; Keluar)</option>
            <option value="masuk" <?= $filter_jenis === 'masuk' ? 'selected' : '' ?>>Keterangan: Barang Masuk</option>
            <option value="keluar" <?= $filter_jenis === 'keluar' ? 'selected' : '' ?>>Keterangan: Barang Keluar</option>
        </select>
        <select name="barang" onchange="this.form.submit()">
            <option value="">Barang: Semua</option>
            <?php foreach ($barang_opsi as $b): ?>
                <option value="<?= htmlspecialchars($b['id_barang']) ?>" <?= $filter_barang === $b['id_barang'] ? 'selected' : '' ?>>
                    <?= htmlspecialchars($b['id_barang'] . ' · ' . $b['nama_barang']) ?>
                </option>
            <?php endforeach; ?>
        </select>
        <button type="submit" class="btn">Filter</button>
    </form>
</div>

<p style="margin:0 0 12px 0;">History ini mencatat seluruh pergerakan keluar dan masuk barang sehingga kerja sistem dapat dilacak dengan jelas.</p>

<table>
    <thead>
        <tr>
            <th>ID Transaksi</th>
            <th>Tanggal</th>
            <th>Keterangan</th>
            <th>Kode Barang</th>
            <th>Nama Barang</th>
            <th>Jumlah</th>
            <th>Petugas</th>
        </tr>
    </thead>
    <tbody>
        <?php foreach ($history_all as $h): ?>
        <tr>
            <td><?= htmlspecialchars($h['id_transaksi']) ?></td>
            <td><?= date('d-m-Y', strtotime($h['tanggal'])) ?></td>
            <td><strong><?= $h['jenis'] === 'masuk' ? 'Barang Masuk' : 'Barang Keluar' ?></strong></td>
            <td><?= htmlspecialchars($h['id_barang']) ?></td>
            <td><?= htmlspecialchars($h['nama_barang']) ?></td>
            <td><?= (int)$h['jumlah'] ?></td>
            <td><?= htmlspecialchars($h['nama'] ?? '-') ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($history_all)): ?>
        <tr><td colspan="7">Belum ada data history sesuai filter yang dipilih.</td></tr>
        <?php endif; ?>
    </tbody>
</table>

<div class="g18" style="margin-top:16px;display:flex;justify-content:space-between;flex-wrap:wrap;gap:12px;">
    <span><strong>Total Masuk (sesuai filter):</strong> <?= number_format($sum_masuk_f, 0, ',', '.') ?> unit</span>
    <span><strong>Total Keluar (sesuai filter):</strong> <?= number_format($sum_keluar_f, 0, ',', '.') ?> unit</span>
    <span><strong>Jumlah Riwayat:</strong> <?= count($history_all) ?> transaksi</span>
</div>
<?php endif; ?>

<?php
    bawah();
    exit;
}

// ===== data_pemasok =====
if ($hal === 'data_pemasok') {
wajib_login(['admin_gudang']);
$page_title = 'Data Pemasok';

$pesan = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $aksi         = $_POST['aksi'] ?? '';
    $id_pemasok   = trim($_POST['id_pemasok'] ?? '');
    $nama_pemasok = trim($_POST['nama_pemasok'] ?? '');
    $alamat       = trim($_POST['alamat'] ?? '');
    $no_telepon   = trim($_POST['no_telepon'] ?? '');
    $lead_time    = (int)($_POST['lead_time'] ?? 0);

    if ($id_pemasok === '' || $nama_pemasok === '') {
        $error = "Kode pemasok dan nama pemasok wajib diisi.";
    } elseif ($lead_time <= 0) {
        $error = "Lead time harus lebih dari 0 hari.";
    } else {
        try {
            if ($aksi === 'tambah') {
                $stmt = $conn->prepare("INSERT INTO pemasok (id_pemasok, nama_pemasok, alamat, no_telepon, lead_time) VALUES (?, ?, ?, ?, ?)");
                $stmt->bind_param("ssssi", $id_pemasok, $nama_pemasok, $alamat, $no_telepon, $lead_time);
                $stmt->execute();
                $pesan = "Data pemasok $id_pemasok berhasil ditambahkan.";
            } elseif ($aksi === 'ubah') {
                $stmt = $conn->prepare("UPDATE pemasok SET nama_pemasok=?, alamat=?, no_telepon=?, lead_time=? WHERE id_pemasok=?");
                $stmt->bind_param("sssis", $nama_pemasok, $alamat, $no_telepon, $lead_time, $id_pemasok);
                $stmt->execute();
                $pesan = "Data pemasok $id_pemasok berhasil diperbarui.";
            } else {
                $error = "Aksi formulir tidak dikenali.";
            }
        } catch (mysqli_sql_exception $e) {
            $error = pesan_error_aman("Gagal menyimpan data pemasok", $e);
        }
    }
}

$edit_item = null;
if (isset($_GET['ubah'])) {
    $st = $conn->prepare("SELECT * FROM pemasok WHERE id_pemasok = ?");
    $st->bind_param("s", $_GET['ubah']);
    $st->execute();
    $edit_item = $st->get_result()->fetch_assoc();
}

$cari = trim($_GET['cari'] ?? '');
if ($cari !== '') {
    $like = "%$cari%";
    $stmt = $conn->prepare("SELECT * FROM pemasok WHERE id_pemasok LIKE ? OR nama_pemasok LIKE ? ORDER BY id_pemasok ASC");
    $stmt->bind_param("ss", $like, $like);
    $stmt->execute();
    $pemasok_list = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
} else {
    $pemasok_list = $conn->query("SELECT * FROM pemasok ORDER BY id_pemasok ASC")->fetch_all(MYSQLI_ASSOC);
}

$tampil_form = isset($_GET['tambah']) || $edit_item !== null;

atas($page_title);
?>
<div class="alert-box g3">Halaman ini menampilkan daftar <strong>Pemesanan Stok / Purchase Order (PO)</strong> ke pemasok (bukan pesanan dari pelanggan), mulai dari status <b>dibuat</b>, <b>dikirim</b>, hingga <b>diterima</b> di gudang.</div>
<?php if ($pesan): ?><div class="alert-box g3"><?= htmlspecialchars($pesan) ?></div><?php endif; ?>
<?php if ($error): ?><div class="alert-box alert-err g3"><?= htmlspecialchars($error) ?></div><?php endif; ?>

<div class="toolbar">
    <form method="get" class="g6">
        <input type="hidden" name="hal" value="data_pemasok">
        <input type="text" name="cari" placeholder="Cari pemasok..." value="<?= htmlspecialchars($cari) ?>" class="g7">
    </form>
    <a href="?hal=data_pemasok&tambah=1" class="btn">+ Tambah pemasok</a>
</div>

<?php if ($tampil_form): ?>
<div class="modal-card">
    <h3 class="g5"><?= $edit_item ? 'Ubah Data Pemasok' : 'Tambah Data Pemasok' ?></h3>
    <form method="post" class="form-grid">
        <input type="hidden" name="aksi" value="<?= $edit_item ? 'ubah' : 'tambah' ?>">
        <div class="form-row">
            <label>Kode Pemasok</label>
            <input type="text" name="id_pemasok" value="<?= htmlspecialchars($edit_item['id_pemasok'] ?? kode_otomatis($conn, 'pemasok', 'id_pemasok', 'SUP-', 2)) ?>" <?= $edit_item ? 'readonly' : 'required' ?>>
        </div>
        <div class="form-row">
            <label>Nama Pemasok</label>
            <input type="text" name="nama_pemasok" value="<?= htmlspecialchars($edit_item['nama_pemasok'] ?? '') ?>" required>
        </div>
        <div class="form-row">
            <label>Alamat</label>
            <input type="text" name="alamat" value="<?= htmlspecialchars($edit_item['alamat'] ?? '') ?>" required>
        </div>
        <div class="form-row">
            <label>Nomor Telepon</label>
            <input type="text" name="no_telepon" value="<?= htmlspecialchars($edit_item['no_telepon'] ?? '') ?>" required>
        </div>
        <div class="form-row">
            <label>Lead Time (hari)</label>
            <input type="number" name="lead_time" min="1" value="<?= htmlspecialchars($edit_item['lead_time'] ?? '4') ?>" required>
        </div>
        <div class="g8">
            <button type="submit" class="btn">Simpan</button>
            <a href="?hal=data_pemasok" class="btn btn-outline">Batal</a>
        </div>
    </form>
</div>
<?php endif; ?>

<table>
    <thead>
        <tr>
            <th>Kode</th>
            <th>Nama</th>
            <th>Alamat</th>
            <th>Telepon</th>
            <th>Lead time</th>
            <th>Aksi</th>
        </tr>
    </thead>
    <tbody>
        <?php foreach ($pemasok_list as $p): ?>
        <tr>
            <td><?= htmlspecialchars($p['id_pemasok']) ?></td>
            <td><?= htmlspecialchars($p['nama_pemasok']) ?></td>
            <td><?= htmlspecialchars($p['alamat']) ?></td>
            <td><?= htmlspecialchars($p['no_telepon']) ?></td>
            <td><?= (int)$p['lead_time'] ?> hari</td>
            <td><a href="?hal=data_pemasok&ubah=<?= urlencode($p['id_pemasok']) ?>" class="g9">Ubah</a></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($pemasok_list)): ?>
        <tr><td colspan="6">Belum ada data pemasok.</td></tr>
        <?php endif; ?>
    </tbody>
</table>
<?php
    bawah();
    exit;
}

// ===== rekomendasi_eoq =====
if ($hal === 'rekomendasi_eoq') {
wajib_login(['pembelian']);
$page_title = 'Rekomendasi EOQ';

$pesan = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $aksi = $_POST['aksi'] ?? '';
    $id_barang = trim($_POST['id_barang'] ?? '');

    try {
        if ($aksi === 'hitung_semua') {
            $res_all = $conn->query("SELECT id_barang FROM barang ORDER BY id_barang ASC");
            $jumlah_hitung = 0;
            kunci_proses($conn);
            while ($row = $res_all->fetch_assoc()) {
                $met = hitung_metrik_eoq($conn, $row['id_barang']);
                if ($met) {
                    simpan_hasil_eoq($conn, $met);
                    $jumlah_hitung++;
                }
            }
            lepas_kunci($conn);
            $pesan = "Perhitungan EOQ selesai untuk $jumlah_hitung barang dan telah disimpan ke tabel hasil_eoq.";
        } elseif ($aksi === 'hitung_satu' && $id_barang !== '') {
            $m = hitung_metrik_eoq($conn, $id_barang);
            if ($m) {
                $id_hasil = simpan_hasil_eoq($conn, $m);
                $pesan = "EOQ {$m['nama_barang']} berhasil dihitung dan disimpan ($id_hasil): EOQ = {$m['eoq']}, ROP = {$m['rop']}, Total Biaya = " . rupiah($m['tc']) . ".";
            } else {
                $error = "Data barang tidak ditemukan.";
            }
        } elseif ($aksi === 'abaikan' && $id_barang !== '') {
            $m = hitung_metrik_eoq($conn, $id_barang);
            if ($m) {
                $_SESSION['abaikan'][$id_barang] = (int)$m['stok'];
                $pesan = "Rekomendasi pemesanan untuk {$m['nama_barang']} diabaikan.";
            }
        } elseif ($aksi === 'reset_abaikan') {
            unset($_SESSION['abaikan']);
            $pesan = "Daftar rekomendasi yang diabaikan telah direset.";
        } elseif ($aksi === 'buat_po' && $id_barang !== '') {
            $m = hitung_metrik_eoq($conn, $id_barang);
            if (!$m) {
                $error = "Data barang tidak ditemukan.";
            } elseif ($m['eoq'] <= 0) {
                $error = "EOQ untuk {$m['nama_barang']} masih 0 karena belum ada data permintaan (transaksi keluar) atau biaya simpan (H) = 0. Tambahkan transaksi barang keluar terlebih dahulu.";
            } elseif (empty($m['id_pemasok'])) {
                $error = "Barang {$m['nama_barang']} belum memiliki pemasok utama.";
            } else {
                kunci_proses($conn);
                try {
                    $id_po = kode_otomatis($conn, 'pesanan_pembelian', 'id_po', 'PO-', 4);
                    $id_user = $_SESSION['user']['id_pengguna'];
                    $eoq_qty = (int)$m['eoq'];
                    $harga_beli = (float)$m['harga_beli'];
                    $subtotal = $eoq_qty * $harga_beli;

                    $ins_po = $conn->prepare("INSERT INTO pesanan_pembelian (id_po, id_pemasok, id_pengguna, tanggal_po, total_biaya, status_po) VALUES (?, ?, ?, CURDATE(), ?, 'dibuat')");
                    $ins_po->bind_param("sssd", $id_po, $m['id_pemasok'], $id_user, $subtotal);
                    $ins_po->execute();

                    if (detail_po_perlu_subtotal($conn)) {
                        $ins_det = $conn->prepare("INSERT INTO detail_po (id_po, id_barang, jumlah_pesan, harga_satuan, subtotal) VALUES (?, ?, ?, ?, ?)");
                        $ins_det->bind_param("ssidd", $id_po, $id_barang, $eoq_qty, $harga_beli, $subtotal);
                    } else {
                        $ins_det = $conn->prepare("INSERT INTO detail_po (id_po, id_barang, jumlah_pesan, harga_satuan) VALUES (?, ?, ?, ?)");
                        $ins_det->bind_param("ssid", $id_po, $id_barang, $eoq_qty, $harga_beli);
                    }
                    $ins_det->execute();

                    lepas_kunci($conn);
                    header("Location: ?hal=pesanan_pembelian&id_po=" . urlencode($id_po));
                    exit;
                } catch (mysqli_sql_exception $e) {
                    lepas_kunci($conn);
                    $error = pesan_error_aman("Gagal membuat pemesanan stok (PO)", $e);
                }
            }
        }
    } catch (mysqli_sql_exception $e) {
        if ($conn->errno) {
            try { lepas_kunci($conn); } catch (Throwable $ignore) {}
        }
        $error = pesan_error_aman("Proses EOQ gagal", $e);
    }
}

$res = $conn->query("SELECT id_barang FROM barang ORDER BY id_barang ASC");
$semua_metrik = [];
$rekomendasi = [];
$ada_fallback = false;
while ($r = $res->fetch_assoc()) {
    $m = hitung_metrik_eoq($conn, $r['id_barang']);
    if (!$m) continue;
    if ($m['pakai_fallback']) $ada_fallback = true;

    $po = $conn->prepare("SELECT 1 FROM detail_po d JOIN pesanan_pembelian p ON p.id_po = d.id_po WHERE d.id_barang = ? AND p.status_po <> 'diterima' LIMIT 1");
    $po->bind_param("s", $r['id_barang']);
    $po->execute();
    $ada_po = (bool)$po->get_result()->fetch_row();
    $diabaikan = ($_SESSION['abaikan'][$r['id_barang']] ?? null) === (int)$m['stok'];

    $m['ada_po'] = $ada_po;
    $m['diabaikan'] = $diabaikan;
    $semua_metrik[] = $m;

    if ($m['perlu_pesan'] && !$ada_po && !$diabaikan) {
        $rekomendasi[] = $m;
    }
}

atas($page_title);
?>
<?php if ($pesan): ?><div class="alert-box g3"><?= htmlspecialchars($pesan) ?></div><?php endif; ?>
<?php if ($error): ?><div class="alert-box alert-err g3"><?= htmlspecialchars($error) ?></div><?php endif; ?>
<?php if ($ada_fallback): ?>
    <div class="alert-box g3">Catatan: Sebagian barang belum memiliki transaksi keluar dalam 365 hari terakhir, sehingga perhitungan D memakai seluruh riwayat transaksi keluar yang tersedia.</div>
<?php endif; ?>

<div class="toolbar">
    <h3 class="g5">Rekomendasi Pemesanan (Stok &le; ROP)</h3>
    <div class="g8">
        <form method="post" class="inline-form">
            <button type="submit" name="aksi" value="hitung_semua" class="btn">Hitung ulang EOQ semua barang</button>
        </form>
        <?php if (!empty($_SESSION['abaikan'])): ?>
        <form method="post" class="inline-form">
            <button type="submit" name="aksi" value="reset_abaikan" class="btn btn-outline">Reset diabaikan</button>
        </form>
        <?php endif; ?>
    </div>
</div>

<table>
    <thead>
        <tr>
            <th>Barang</th>
            <th>D</th>
            <th>EOQ</th>
            <th>ROP</th>
            <th>Stok</th>
            <th>Total biaya</th>
            <th>Aksi</th>
        </tr>
    </thead>
    <tbody>
        <?php foreach ($rekomendasi as $item): ?>
        <tr>
            <td><?= htmlspecialchars($item['nama_barang']) ?></td>
            <td><?= number_format($item['D'], 0, ',', '.') ?></td>
            <td><?= (int)$item['eoq'] ?></td>
            <td><?= (int)$item['rop'] ?></td>
            <td><?= (int)$item['stok'] ?></td>
            <td><?= rupiah($item['tc']) ?></td>
            <td>
                <form method="post" class="g8 inline-form">
                    <input type="hidden" name="id_barang" value="<?= htmlspecialchars($item['id_barang']) ?>">
                    <button type="submit" name="aksi" value="buat_po" class="btn btn-sm">Buat PO</button>
                    <button type="submit" name="aksi" value="abaikan" class="btn btn-outline btn-sm">Abaikan</button>
                </form>
            </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($rekomendasi)): ?>
        <tr><td colspan="7">Tidak ada rekomendasi pemesanan baru.</td></tr>
        <?php endif; ?>
    </tbody>
</table>

<h3 class="section-title">Hasil Perhitungan EOQ Semua Barang</h3>
<table>
    <thead>
        <tr>
            <th>Kode</th>
            <th>Barang</th>
            <th>D</th>
            <th>S</th>
            <th>H</th>
            <th>EOQ</th>
            <th>ROP</th>
            <th>Stok</th>
            <th>Total biaya</th>
            <th>Status</th>
            <th>Aksi</th>
        </tr>
    </thead>
    <tbody>
        <?php foreach ($semua_metrik as $item): ?>
        <tr>
            <td><?= htmlspecialchars($item['id_barang']) ?></td>
            <td><?= htmlspecialchars($item['nama_barang']) ?></td>
            <td><?= number_format($item['D'], 0, ',', '.') ?></td>
            <td><?= number_format((float)$item['biaya_pesan'], 0, ',', '.') ?></td>
            <td><?= number_format((float)$item['biaya_simpan'], 0, ',', '.') ?></td>
            <td><?= (int)$item['eoq'] ?></td>
            <td><?= (int)$item['rop'] ?></td>
            <td><?= (int)$item['stok'] ?></td>
            <td><?= rupiah($item['tc']) ?></td>
            <td>
                <?php if ($item['ada_po']): ?>
                    <span class="badge badge-info">PO berjalan</span>
                <?php elseif ($item['perlu_pesan']): ?>
                    <span class="badge badge-warn">Perlu dipesan</span>
                <?php else: ?>
                    <span class="badge badge-ok">Aman</span>
                <?php endif; ?>
            </td>
            <td>
                <form method="post" class="inline-form">
                    <input type="hidden" name="id_barang" value="<?= htmlspecialchars($item['id_barang']) ?>">
                    <button type="submit" name="aksi" value="hitung_satu" class="btn btn-outline btn-sm">Simpan EOQ</button>
                </form>
            </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($semua_metrik)): ?>
        <tr><td colspan="11">Belum ada data barang.</td></tr>
        <?php endif; ?>
    </tbody>
</table>
<?php
    bawah();
    exit;
}

// ===== pesanan_pembelian =====
if ($hal === 'pesanan_pembelian') {
wajib_login(['pembelian']);
$page_title = 'Pemesanan Stok (PO)';

$pesan = '';
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['kirim_po'])) {
    $id_po = trim($_POST['id_po'] ?? '');
    try {
        $upd = $conn->prepare("UPDATE pesanan_pembelian SET status_po = 'dikirim' WHERE id_po = ? AND status_po = 'dibuat'");
        $upd->bind_param("s", $id_po);
        $upd->execute();
        if ($upd->affected_rows > 0) {
            $pesan = "Pemesanan stok (PO) $id_po berhasil dikirim ke pemasok.";
        } else {
            $error = "PO $id_po tidak dapat dikirim (sudah dikirim atau tidak ditemukan).";
        }
    } catch (mysqli_sql_exception $e) {
        $error = pesan_error_aman("Gagal mengirim PO", $e);
    }
}

$po_all = $conn->query("SELECT p.*, pm.nama_pemasok, b.nama_barang, d.jumlah_pesan, d.harga_satuan, d.subtotal
                        FROM pesanan_pembelian p
                        JOIN pemasok pm ON p.id_pemasok = pm.id_pemasok
                        JOIN detail_po d ON p.id_po = d.id_po
                        JOIN barang b ON d.id_barang = b.id_barang
                        ORDER BY p.id_po DESC")->fetch_all(MYSQLI_ASSOC);

$selected = $po_all[0] ?? null;
if (isset($_GET['id_po'])) {
    foreach ($po_all as $row) {
        if ($row['id_po'] === $_GET['id_po']) {
            $selected = $row;
            break;
        }
    }
}

atas($page_title);
?>
<?php if ($pesan): ?><div class="alert-box g3"><?= htmlspecialchars($pesan) ?></div><?php endif; ?>
<?php if ($error): ?><div class="alert-box alert-err g3"><?= htmlspecialchars($error) ?></div><?php endif; ?>

<?php if ($selected): ?>
    <?php if (count($po_all) > 1): ?>
    <div class="toolbar">
        <label>Pilih Nomor PO:</label>
        <select data-pilih="id_po">
            <?php foreach ($po_all as $r): ?>
                <option value="<?= htmlspecialchars($r['id_po']) ?>" <?= $r['id_po'] === $selected['id_po'] ? 'selected' : '' ?>>
                    <?= htmlspecialchars($r['id_po'] . ' (' . $r['status_po'] . ')') ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>
    <?php endif; ?>

    <div class="g16">
        <div><strong>Nomor: <?= htmlspecialchars($selected['id_po']) ?></strong></div>
        <div>Pemesan: Dadang Store</div>
        <div>Pemasok: <?= htmlspecialchars($selected['nama_pemasok']) ?></div>
        <div>Tanggal: <?= date('d-m-Y', strtotime($selected['tanggal_po'])) ?></div>
        <div>Status: <?= htmlspecialchars($selected['status_po']) ?></div>
    </div>

    <table>
        <thead>
            <tr>
                <th>Barang</th>
                <th>Jumlah</th>
                <th>Harga satuan</th>
                <th>Subtotal</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td><?= htmlspecialchars($selected['nama_barang']) ?></td>
                <td><?= (int)$selected['jumlah_pesan'] ?></td>
                <td><?= rupiah($selected['harga_satuan']) ?></td>
                <td><?= rupiah($selected['subtotal'] ?? ((int)$selected['jumlah_pesan'] * (float)$selected['harga_satuan'])) ?></td>
            </tr>
        </tbody>
    </table>

    <?php if ($selected['status_po'] === 'dibuat'): ?>
    <form method="post" class="right-actions">
        <input type="hidden" name="id_po" value="<?= htmlspecialchars($selected['id_po']) ?>">
        <button type="submit" name="kirim_po" class="btn">Kirim ke pemasok</button>
    </form>
    <?php endif; ?>
<?php else: ?>
    <div class="alert-box g5">Belum ada pemesanan stok (PO). Buat PO dari menu <b>Rekomendasi EOQ</b>.</div>
<?php endif; ?>
<?php
    bawah();
    exit;
}

// ===== laporan =====
if ($hal === 'laporan') {
wajib_login(['pemilik']);
$page_title = 'Laporan';

$jenis       = ($_GET['jenis'] ?? 'persediaan') === 'pemesanan' ? 'pemesanan' : 'persediaan';
$periode_int = (int)($_GET['periode'] ?? date('Y'));
$periode     = (string)$periode_int;

// Rekap transaksi masuk & keluar pada periode tahun yang dipilih
$mutasi_periode = [];
$stmt_mut = $conn->prepare("SELECT id_barang,
    COALESCE(SUM(CASE WHEN jenis = 'masuk' THEN jumlah ELSE 0 END), 0) AS masuk_thn,
    COALESCE(SUM(CASE WHEN jenis = 'keluar' THEN jumlah ELSE 0 END), 0) AS keluar_thn
    FROM transaksi_stok
    WHERE YEAR(tanggal) = ?
    GROUP BY id_barang");
$stmt_mut->bind_param("i", $periode_int);
$stmt_mut->execute();
$res_mut = $stmt_mut->get_result();
while ($rm = $res_mut->fetch_assoc()) {
    $mutasi_periode[$rm['id_barang']] = [
        'masuk' => (int)$rm['masuk_thn'],
        'keluar' => (int)$rm['keluar_thn'],
    ];
}

$res_barang = $conn->query("SELECT id_barang FROM barang ORDER BY id_barang ASC");
$data_persediaan = [];
$total_biaya_all = 0;
$total_masuk_periode = 0;
$total_keluar_periode = 0;
while ($r = $res_barang->fetch_assoc()) {
    $m = hitung_metrik_eoq($conn, $r['id_barang']);
    if (!$m) continue;
    $mp = $mutasi_periode[$r['id_barang']] ?? ['masuk' => 0, 'keluar' => 0];
    $m['masuk_thn']  = $mp['masuk'];
    $m['keluar_thn'] = $mp['keluar'];
    $total_masuk_periode  += $mp['masuk'];
    $total_keluar_periode += $mp['keluar'];
    $total_biaya_all += $m['tc'];
    $data_persediaan[] = $m;
}

$stmt_po = $conn->prepare("SELECT p.id_po, p.tanggal_po, pm.nama_pemasok, p.total_biaya, p.status_po
                           FROM pesanan_pembelian p
                           JOIN pemasok pm ON p.id_pemasok = pm.id_pemasok
                           WHERE YEAR(p.tanggal_po) = ?
                           ORDER BY p.id_po DESC");
$stmt_po->bind_param("i", $periode_int);
$stmt_po->execute();
$data_po = $stmt_po->get_result()->fetch_all(MYSQLI_ASSOC);

atas($page_title);
?>
<form method="get" class="toolbar no-print">
    <input type="hidden" name="hal" value="laporan">
    <div class="g17">
        <select name="jenis" onchange="this.form.submit()">
            <option value="persediaan" <?= $jenis === 'persediaan' ? 'selected' : '' ?>>Jenis: Persediaan</option>
            <option value="pemesanan" <?= $jenis === 'pemesanan' ? 'selected' : '' ?>>Jenis: Pemesanan Stok (PO)</option>
        </select>
        <select name="periode" onchange="this.form.submit()">
            <?php for ($t = (int)date('Y'); $t >= (int)date('Y') - 4; $t--): ?>
                <option value="<?= $t ?>" <?= $periode_int === $t ? 'selected' : '' ?>>Periode: <?= $t ?></option>
            <?php endfor; ?>
        </select>
        <button type="submit" class="btn">Tampilkan</button>
    </div>
    <button type="button" data-cetak class="btn">Unduh PDF</button>
</form>

<h3>Dadang Store &middot; Laporan <?= $jenis === 'persediaan' ? 'Persediaan' : 'Pemesanan Stok (PO)' ?> Tahun <?= $periode_int ?></h3>
<?php if ($jenis === 'persediaan'): ?>
<table>
    <thead>
        <tr>
            <th>Kode</th>
            <th>Nama</th>
            <th>Stok</th>
            <th>Masuk (<?= $periode_int ?>)</th>
            <th>Keluar (<?= $periode_int ?>)</th>
            <th>EOQ</th>
            <th>ROP</th>
            <th>Total biaya</th>
        </tr>
    </thead>
    <tbody>
        <?php foreach ($data_persediaan as $row): ?>
        <tr>
            <td><?= htmlspecialchars($row['id_barang']) ?></td>
            <td><?= htmlspecialchars($row['nama_barang']) ?></td>
            <td><?= (int)$row['stok'] ?></td>
            <td><?= (int)$row['masuk_thn'] ?></td>
            <td><?= (int)$row['keluar_thn'] ?></td>
            <td><?= (int)$row['eoq'] ?></td>
            <td><?= (int)$row['rop'] ?></td>
            <td><?= rupiah($row['tc']) ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($data_persediaan)): ?>
        <tr><td colspan="8">Belum ada data barang.</td></tr>
        <?php endif; ?>
    </tbody>
</table>
<div class="g18" style="display:flex;justify-content:space-between;flex-wrap:wrap;gap:12px;">
    <span>Total Masuk (<?= $periode_int ?>): <?= number_format($total_masuk_periode, 0, ',', '.') ?> unit</span>
    <span>Total Keluar (<?= $periode_int ?>): <?= number_format($total_keluar_periode, 0, ',', '.') ?> unit</span>
    <span>Total biaya persediaan: <?= rupiah($total_biaya_all) ?></span>
</div>
<?php else: ?>
<table>
    <thead>
        <tr>
            <th>Nomor PO</th>
            <th>Tanggal</th>
            <th>Pemasok</th>
            <th>Status</th>
            <th>Total nilai PO</th>
        </tr>
    </thead>
    <tbody>
        <?php $sum_po = 0; foreach ($data_po as $po): $sum_po += (float)$po['total_biaya']; ?>
        <tr>
            <td><?= htmlspecialchars($po['id_po']) ?></td>
            <td><?= date('d-m-Y', strtotime($po['tanggal_po'])) ?></td>
            <td><?= htmlspecialchars($po['nama_pemasok']) ?></td>
            <td><?= htmlspecialchars($po['status_po']) ?></td>
            <td><?= rupiah($po['total_biaya']) ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($data_po)): ?>
        <tr><td colspan="5">Tidak ada data pemesanan stok (PO) pada periode <?= htmlspecialchars($periode) ?>.</td></tr>
        <?php endif; ?>
    </tbody>
</table>
<div class="g18">
    Total nilai pemesanan: <?= rupiah($sum_po) ?>
</div>
<?php endif; ?>
<?php
    bawah();
    exit;
}

header('Location: ?hal=dashboard');
