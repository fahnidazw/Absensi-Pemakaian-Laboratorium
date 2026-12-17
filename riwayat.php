<?php
session_start();
require_once __DIR__ . '/config/koneksi.php';

if (empty($_SESSION['pengguna_id'])) {
    $_SESSION['flash_error'] = 'Silakan login terlebih dahulu untuk mengakses Riwayat & Laporan.';
    header('Location: login.php');
    exit;
}

$idPengguna = (int) $_SESSION['pengguna_id'];
$nomorIndukPengguna = $_SESSION['nomor_induk'] ?? '-';
$namaPengguna = $_SESSION['nama_lengkap'] ?? 'Pengguna Lab';
$peranAsli = $_SESSION['peran'] ?? 'mahasiswa';

$kelompokPeran = in_array($peranAsli, ['admin', 'petugas', 'asisten'], true) ? 'pengelola' : 'pengguna';
$labelKelompokPeran = $kelompokPeran === 'pengelola' ? 'Pengelola Lab (Admin / Petugas / Asisten)' : 'Pengguna Lab (Dosen / Mahasiswa)';
$inisialPengguna = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $namaPengguna), 0, 2) ?: 'US');

// Deteksi kolom metode absensi
$kolomMetodeSql = "'QR Code'";
$qColsAbs = mysqli_query($koneksi, "SHOW COLUMNS FROM absensi");
if ($qColsAbs) {
    $colsAbs = [];
    while ($c = mysqli_fetch_assoc($qColsAbs)) {
        $colsAbs[] = $c['Field'];
    }
    foreach (['metode_absensi', 'metode', 'sumber_absensi', 'tipe_absensi'] as $kandidat) {
        if (in_array($kandidat, $colsAbs, true)) {
            $kolomMetodeSql = "COALESCE(NULLIF(a.{$kandidat}, ''), 'QR Code')";
            break;
        }
    }
}

// Ambil daftar laboratorium
$qLab = mysqli_query($koneksi, "SELECT id, kode_lab, nama_lab FROM laboratorium ORDER BY id ASC");
$daftarLab = [];
$namaLabFilter = 'Semua Laboratorium';
if ($qLab) {
    while ($row = mysqli_fetch_assoc($qLab)) {
        $daftarLab[] = $row;
    }
}

// Filter pencarian, periode cepat, tanggal & status
$searchQuery = trim($_GET['q'] ?? '');
$labFilterId = isset($_GET['lab']) ? (int) $_GET['lab'] : 0;
$periodePreset = trim($_GET['periode'] ?? '');
$tglDari = trim($_GET['tgl_dari'] ?? '');
$tglSampai = trim($_GET['tgl_sampai'] ?? '');
$statusFilter = trim($_GET['status_sesi'] ?? '');
$showAllMode = (isset($_GET['tampil']) && $_GET['tampil'] === 'semua');
$halSekarang = max(1, (int) ($_GET['hal'] ?? 1));
$perHalaman = 10;

$hariIniStr = date('Y-m-d');
if ($periodePreset === 'hari') {
    $tglDari = $hariIniStr;
    $tglSampai = $hariIniStr;
    $labelPeriode = 'Hari Ini (' . $hariIniStr . ')';
} elseif ($periodePreset === 'minggu') {
    $tglDari = date('Y-m-d', strtotime('-6 days'));
    $tglSampai = $hariIniStr;
    $labelPeriode = '7 Hari Terakhir (' . $tglDari . ' s/d ' . $tglSampai . ')';
} elseif ($periodePreset === 'bulan') {
    $tglDari = date('Y-m-d', strtotime('-29 days'));
    $tglSampai = $hariIniStr;
    $labelPeriode = '30 Hari Terakhir (' . $tglDari . ' s/d ' . $tglSampai . ')';
} else {
    $periodePreset = '';
    if ($tglDari !== '' && $tglSampai !== '') {
        $labelPeriode = $tglDari . ' s/d ' . $tglSampai;
    } elseif ($tglDari !== '') {
        $labelPeriode = 'Mulai ' . $tglDari;
    } elseif ($tglSampai !== '') {
        $labelPeriode = 'Sampai ' . $tglSampai;
    } else {
        $labelPeriode = 'Semua Periode';
    }
}

if ($labFilterId > 0) {
    foreach ($daftarLab as $lItem) {
        if ((int) $lItem['id'] === $labFilterId) {
            $namaLabFilter = $lItem['nama_lab'];
            break;
        }
    }
}

$whereClauses = [];
$params = [];
$types = '';

if ($labFilterId > 0) {
    $whereClauses[] = 'a.id_lab = ?';
    $params[] = $labFilterId;
    $types .= 'i';
}

if ($tglDari !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $tglDari)) {
    $whereClauses[] = 'DATE(a.waktu_masuk) >= ?';
    $params[] = $tglDari;
    $types .= 's';
} else {
    $tglDari = '';
}

if ($tglSampai !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $tglSampai)) {
    $whereClauses[] = 'DATE(a.waktu_masuk) <= ?';
    $params[] = $tglSampai;
    $types .= 's';
} else {
    $tglSampai = '';
}

if (in_array($statusFilter, ['aktif', 'selesai'], true)) {
    $whereClauses[] = 'a.status_sesi = ?';
    $params[] = $statusFilter;
    $types .= 's';
} else {
    $statusFilter = '';
}

if ($searchQuery !== '') {
    $whereClauses[] = "(p.nama_lengkap LIKE ? OR p.nomor_induk LIKE ? OR a.keperluan LIKE ? OR l.nama_lab LIKE ? OR l.kode_lab LIKE ? OR COALESCE(k.kode_pc, '') LIKE ?)";
    $like = '%' . $searchQuery . '%';
    array_push($params, $like, $like, $like, $like, $like, $like);
    $types .= 'ssssss';
}

// Query riwayat penggunaan laboratorium
$sqlRiwayat = "
    SELECT
        a.id,
        DATE(a.waktu_masuk) AS tanggal_pakai,
        p.nama_lengkap,
        p.nomor_induk,
        l.kode_lab,
        l.nama_lab,
        k.kode_pc,
        a.keperluan,
        DATE_FORMAT(a.waktu_masuk, '%H:%i') AS jam_masuk,
        CASE WHEN a.waktu_keluar IS NOT NULL THEN DATE_FORMAT(a.waktu_keluar, '%H:%i') ELSE NULL END AS jam_keluar,
        a.status_sesi,
        CASE
            WHEN a.waktu_keluar IS NOT NULL THEN GREATEST(1, TIMESTAMPDIFF(MINUTE, a.waktu_masuk, a.waktu_keluar))
            ELSE GREATEST(1, TIMESTAMPDIFF(MINUTE, a.waktu_masuk, NOW()))
        END AS durasi_menit,
        {$kolomMetodeSql} AS metode_label
    FROM absensi a
    JOIN pengguna p ON a.id_pengguna = p.id
    JOIN laboratorium l ON a.id_lab = l.id
    LEFT JOIN komputer k ON a.id_komputer = k.id
";

if (!empty($whereClauses)) {
    $sqlRiwayat .= ' WHERE ' . implode(' AND ', $whereClauses);
}
$sqlRiwayat .= ' ORDER BY a.waktu_masuk DESC, a.id DESC';

$stmtRw = mysqli_prepare($koneksi, $sqlRiwayat);
if (!$stmtRw) {
    die('Gagal menyiapkan query riwayat: ' . mysqli_error($koneksi));
}
if (!empty($params)) {
    mysqli_stmt_bind_param($stmtRw, $types, ...$params);
}
mysqli_stmt_execute($stmtRw);
$resRw = mysqli_stmt_get_result($stmtRw);

$daftarRiwayat = [];
$totalDurasiMenit = 0;
$jumlahSesiAktif = 0;
$jumlahSesiSelesai = 0;

while ($row = mysqli_fetch_assoc($resRw)) {
    $metodeRaw = strtolower(trim((string) $row['metode_label']));
    if (in_array($metodeRaw, ['manual', 'form manual', 'form_manual'], true)) {
        $row['metode_tampil'] = 'Form Manual';
    } elseif (in_array($metodeRaw, ['qr', 'qr_code', 'qr code', 'qrcode'], true)) {
        $row['metode_tampil'] = 'QR Code';
    } else {
        $row['metode_tampil'] = ucwords(str_replace('_', ' ', $row['metode_label']));
    }
    $durMnt = (int) $row['durasi_menit'];
    $totalDurasiMenit += $durMnt;
    if (($row['status_sesi'] ?? '') === 'aktif') {
        $jumlahSesiAktif++;
    } else {
        $jumlahSesiSelesai++;
    }
    $daftarRiwayat[] = $row;
}
mysqli_stmt_close($stmtRw);

$totalDataRiwayat = count($daftarRiwayat);
$totalHalaman = max(1, (int) ceil($totalDataRiwayat / $perHalaman));
if ($halSekarang > $totalHalaman) {
    $halSekarang = $totalHalaman;
}

$offsetMulai = ($halSekarang - 1) * $perHalaman;
$daftarTampil = $showAllMode
    ? $daftarRiwayat
    : array_slice($daftarRiwayat, $offsetMulai, $perHalaman);

$rataDurasiMenit = $totalDataRiwayat > 0 ? (int) round($totalDurasiMenit / $totalDataRiwayat) : 0;
$totalJamBulat = floor($totalDurasiMenit / 60);
$sisaMenitTotal = $totalDurasiMenit % 60;

// Helper bangun URL query
function buildRiwayatUrl(array $override = []): string
{
    global $searchQuery, $labFilterId, $periodePreset, $tglDari, $tglSampai, $statusFilter, $showAllMode, $halSekarang;
    $q = [];
    if ($searchQuery !== '') $q['q'] = $searchQuery;
    if ($labFilterId > 0) $q['lab'] = $labFilterId;
    if ($periodePreset !== '') $q['periode'] = $periodePreset;
    if ($tglDari !== '') $q['tgl_dari'] = $tglDari;
    if ($tglSampai !== '') $q['tgl_sampai'] = $tglSampai;
    if ($statusFilter !== '') $q['status_sesi'] = $statusFilter;
    if ($showAllMode) $q['tampil'] = 'semua';
    if ($halSekarang > 1) $q['hal'] = $halSekarang;

    foreach ($override as $k => $v) {
        if ($v === null || $v === '') {
            unset($q[$k]);
        } else {
            $q[$k] = $v;
        }
    }
    return 'riwayat.php' . (!empty($q) ? '?' . http_build_query($q) : '');
}

$exportCsvUrl = buildRiwayatUrl(['export' => 'csv', 'hal' => null, 'tampil' => null]);
$adaFilterAktif = ($searchQuery !== '' || $labFilterId > 0 || $periodePreset !== '' || $tglDari !== '' || $tglSampai !== '' || $statusFilter !== '');

// Export CSV
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="riwayat_penggunaan_lab_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, ['Tanggal', 'Nama Pengguna', 'Nomor Induk', 'Laboratorium', 'Kode PC', 'Keperluan', 'Waktu Masuk', 'Waktu Keluar', 'Durasi (Menit)', 'Status Sesi', 'Metode']);

    foreach ($daftarRiwayat as $r) {
        fputcsv($out, [
            $r['tanggal_pakai'],
            $r['nama_lengkap'],
            $r['nomor_induk'],
            $r['nama_lab'],
            $r['kode_pc'] ?: '-',
            $r['keperluan'] ?: '-',
            $r['jam_masuk'] . ' WIB',
            $r['jam_keluar'] ? ($r['jam_keluar'] . ' WIB') : 'Aktif',
            (int) $r['durasi_menit'],
            ucfirst((string) ($r['status_sesi'] ?? 'selesai')),
            $r['metode_tampil']
        ]);
    }
    fclose($out);
    exit;
}

// Pengaturan layout
$pageTitle = 'Riwayat & Laporan — SIM-LAB TI UNWAHAS';
$pageHeading = 'Riwayat & Laporan';
$pageSubtitle = 'Rekap aktivitas penggunaan laboratorium dan ekspor laporan administrasi';
$navAktifRiwayat = 'riwayat';

$extraStyles = <<<'CSS'
@keyframes livePulse {
    0% { box-shadow: 0 0 0 0 rgba(16, 185, 129, 0.45); }
    70% { box-shadow: 0 0 0 7px rgba(16, 185, 129, 0); }
    100% { box-shadow: 0 0 0 0 rgba(16, 185, 129, 0); }
}
.live-dot {
    width: 8px;
    height: 8px;
    border-radius: 50%;
    background: #10b981;
    display: inline-block;
    animation: livePulse 2s infinite;
}
.clean-card {
    background: #ffffff;
    border: 1px solid #e2e8f0;
    border-radius: 1.1rem;
    box-shadow: 0 6px 20px -12px rgba(15, 23, 42, 0.08);
    opacity: 1 !important;
    visibility: visible !important;
}
.rw-kpi-card {
    background: #ffffff;
    border: 1px solid #e2e8f0;
    border-radius: 0.95rem;
    padding: 0.85rem 1rem;
    box-shadow: 0 6px 18px -12px rgba(15, 23, 42, 0.08);
    display: flex;
    align-items: center;
    gap: 0.75rem;
}
.rw-kpi-icon {
    width: 38px;
    height: 38px;
    border-radius: 0.75rem;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 1.02rem;
    flex-shrink: 0;
}
.filter-toolbar-box {
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    border-radius: 0.95rem;
    padding: 1rem 1.1rem;
}
.periode-btn {
    border: 1px solid #cbd5e1;
    background: #ffffff;
    color: #334155;
    border-radius: 999px;
    padding: 0.34rem 0.82rem;
    font-size: 0.76rem;
    font-weight: 600;
    text-decoration: none;
    white-space: nowrap;
    transition: all 0.15s ease;
}
.periode-btn:hover {
    background: #ecfdf5;
    border-color: #10b981;
    color: #047857;
}
.periode-btn.active {
    background: linear-gradient(90deg, #059669 0%, #0f766e 100%);
    color: #ffffff;
    border-color: transparent;
}
.search-input-wrap { position: relative; }
.search-input-wrap i {
    position: absolute;
    left: 0.85rem;
    top: 50%;
    transform: translateY(-50%);
    color: #94a3b8;
    font-size: 0.88rem;
    pointer-events: none;
}
.search-input-wrap .form-control {
    padding-left: 2.3rem;
    border-radius: 0.65rem;
    border-color: #dbe3e0;
    font-size: 0.84rem;
    background-color: #ffffff;
}
.filter-select, .filter-date {
    border-radius: 0.65rem;
    border-color: #dbe3e0;
    font-size: 0.84rem;
    background-color: #ffffff;
}
.form-control:focus, .filter-select:focus, .filter-date:focus {
    border-color: #059669;
    box-shadow: 0 0 0 0.2rem rgba(5, 150, 105, 0.14);
}
.aksi-btn-group {
    display: inline-flex;
    align-items: center;
    gap: 0.55rem;
}
.btn-emerald-export {
    background: linear-gradient(90deg, #059669 0%, #0f766e 100%);
    border: 0;
    color: #ffffff;
    font-weight: 600;
    font-size: 0.82rem;
    border-radius: 0.65rem;
    padding: 0.52rem 1rem;
    display: inline-flex;
    align-items: center;
    gap: 0.45rem;
    white-space: nowrap;
    transition: transform 0.2s ease, box-shadow 0.2s ease;
}
.btn-emerald-export:hover {
    color: #ffffff;
    transform: translateY(-1px);
    box-shadow: 0 8px 16px -6px rgba(5, 150, 105, 0.42);
}
.btn-print-main {
    background: #ffffff;
    border: 1px solid #cbd5e1;
    color: #1e293b;
    font-weight: 600;
    font-size: 0.82rem;
    border-radius: 0.65rem 0 0 0.65rem;
    padding: 0.52rem 0.95rem;
    display: inline-flex;
    align-items: center;
    gap: 0.45rem;
    white-space: nowrap;
    transition: background-color 0.2s ease;
}
.btn-print-main:hover { background: #f1f5f9; }
.btn-print-split {
    background: #ffffff;
    border: 1px solid #cbd5e1;
    border-left: 0;
    color: #1e293b;
    font-size: 0.82rem;
    border-radius: 0 0.65rem 0.65rem 0;
    padding: 0.52rem 0.65rem;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    transition: background-color 0.2s ease;
}
.btn-print-split:hover { background: #f1f5f9; }
.riwayat-table-wrap {
    width: 100%;
    overflow-x: auto;
    border: 1px solid #e2e8f0;
    border-radius: 0.85rem;
    background: #ffffff;
}
.riwayat-table {
    width: 100%;
    border-collapse: collapse;
    margin-bottom: 0;
}
.riwayat-table thead th {
    font-size: 0.7rem;
    font-weight: 700;
    letter-spacing: 0.04em;
    text-transform: uppercase;
    color: #475569;
    background-color: #f8fafc;
    border-bottom: 1px solid #e2e8f0;
    padding: 0.8rem 0.9rem;
    white-space: nowrap;
}
.riwayat-table tbody tr {
    background-color: #ffffff;
}
.riwayat-table tbody td {
    padding: 0.9rem 0.9rem;
    vertical-align: middle;
    border-bottom: 1px solid #f1f5f9;
    font-size: 0.84rem;
    color: #1e293b;
}
.riwayat-table tbody tr:last-child td {
    border-bottom: 0;
}
.riwayat-table tbody tr:hover { background-color: #f8fafc; }
.pc-chip {
    background: #f1f5f9;
    color: #0f172a;
    border: 1px solid #e2e8f0;
    font-weight: 700;
    font-size: 0.72rem;
    padding: 0.18rem 0.48rem;
    border-radius: 0.4rem;
    display: inline-block;
    margin-top: 0.2rem;
}
.duration-pill {
    background: #ecfdf5;
    color: #047857;
    border: 1px solid #a7f3d0;
    font-weight: 700;
    font-size: 0.74rem;
    padding: 0.25rem 0.65rem;
    border-radius: 999px;
    white-space: nowrap;
}
.print-kop-box {
    display: none;
}
@media print {
    .sidebar-wrapper, .topbar, .no-print, .ambient-bg { display: none !important; }
    .main-wrapper { margin-left: 0 !important; }
    body { background: #ffffff !important; }
    .clean-card { box-shadow: none !important; border: 1px solid #cbd5e1 !important; }
    .print-kop-box { display: block !important; margin-bottom: 1rem; padding-bottom: 0.75rem; border-bottom: 2px solid #064e3b; }
}
CSS;

require_once __DIR__ . '/layout_header.php';
?>

<!-- RINGKASAN KPI RIWAYAT -->
<div class="row g-3 mb-4 no-print">
    <div class="col-6 col-xl-3">
        <div class="rw-kpi-card">
            <span class="rw-kpi-icon bg-success-subtle text-success"><i class="bi bi-journal-check"></i></span>
            <div>
                <small class="text-muted fw-bold d-block" style="font-size: 0.68rem;">TOTAL RECORD</small>
                <span class="fw-extrabold fs-5 text-dark"><?= $totalDataRiwayat ?></span>
            </div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="rw-kpi-card">
            <span class="rw-kpi-icon bg-primary-subtle text-primary"><i class="bi bi-clock-history"></i></span>
            <div>
                <small class="text-muted fw-bold d-block" style="font-size: 0.68rem;">TOTAL DURASI</small>
                <span class="fw-extrabold fs-6 text-dark">
                    <?= $totalJamBulat > 0 ? ($totalJamBulat . 'j ' . $sisaMenitTotal . 'm') : ($totalDurasiMenit . ' mnt') ?>
                </span>
            </div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="rw-kpi-card">
            <span class="rw-kpi-icon bg-info-subtle text-info-emphasis"><i class="bi bi-speedometer2"></i></span>
            <div>
                <small class="text-muted fw-bold d-block" style="font-size: 0.68rem;">RATA-RATA SESI</small>
                <span class="fw-extrabold fs-6 text-dark"><?= $rataDurasiMenit ?> mnt</span>
            </div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="rw-kpi-card">
            <span class="rw-kpi-icon bg-warning-subtle text-warning-emphasis"><i class="bi bi-activity"></i></span>
            <div>
                <small class="text-muted fw-bold d-block" style="font-size: 0.68rem;">AKTIF / SELESAI</small>
                <span class="fw-bold small text-dark"><?= $jumlahSesiAktif ?> Aktif &bull; <?= $jumlahSesiSelesai ?> Selesai</span>
            </div>
        </div>
    </div>
</div>

<section class="clean-card p-3 p-md-4">
    <!-- KOP KHUSUS CETAK PDF -->
    <div class="print-kop-box">
        <div class="d-flex justify-content-between align-items-start">
            <div>
                <h2 class="h6 fw-bold text-dark mb-0.5">LAPORAN RIWAYAT PENGGUNAAN LABORATORIUM — SIM-LAB TI UNWAHAS</h2>
                <small class="text-muted">
                    Periode: <?= htmlspecialchars($labelPeriode) ?> &bull;
                    Lab: <?= htmlspecialchars($namaLabFilter) ?> &bull;
                    Mode: <?= $showAllMode ? 'Semua Data (' . $totalDataRiwayat . ')' : ('Halaman ' . $halSekarang . ' / ' . $totalHalaman . ' (Maks. 10/hal)') ?>
                </small>
            </div>
            <small class="text-muted"><?= date('d/m/Y H:i') ?> WIB</small>
        </div>
    </div>

    <form method="GET" action="riwayat.php" id="formFilterRiwayat" class="filter-toolbar-box no-print mb-4">
        <input type="hidden" name="hal" value="1">
        <?php if ($showAllMode): ?>
            <input type="hidden" name="tampil" value="semua">
        <?php endif; ?>

        <!-- BARIS 1: PENCARIAN, FILTER LAB, STATUS & AKSI CETAK/EXPORT -->
        <div class="row g-2 align-items-center pb-3 mb-3 border-bottom">
            <div class="col-12 col-md-4">
                <div class="search-input-wrap">
                    <i class="bi bi-search"></i>
                    <input type="text" name="q" value="<?= htmlspecialchars($searchQuery) ?>" class="form-control py-1.5" placeholder="Cari nama, NIM, PC, keperluan...">
                </div>
            </div>
            <div class="col-6 col-md-3">
                <select name="lab" class="form-select filter-select py-1.5" onchange="document.getElementById('formFilterRiwayat').submit()">
                    <option value="0">Semua Laboratorium</option>
                    <?php foreach ($daftarLab as $lab): ?>
                        <option value="<?= (int) $lab['id'] ?>" <?= $labFilterId === (int) $lab['id'] ? 'selected' : '' ?>><?= htmlspecialchars($lab['nama_lab']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <select name="status_sesi" class="form-select filter-select py-1.5" onchange="document.getElementById('formFilterRiwayat').submit()">
                    <option value="">Semua Status</option>
                    <option value="selesai" <?= $statusFilter === 'selesai' ? 'selected' : '' ?>>Selesai</option>
                    <option value="aktif" <?= $statusFilter === 'aktif' ? 'selected' : '' ?>>Aktif</option>
                </select>
            </div>
            <div class="col-12 col-md-3 d-flex justify-content-md-end">
                <div class="aksi-btn-group">
                    <div class="btn-group">
                        <button type="button" onclick="window.print()" class="btn-print-main">
                            <i class="bi bi-printer"></i>
                            <span>Cetak</span>
                        </button>
                        <button type="button" class="btn-print-split dropdown-toggle dropdown-toggle-split" data-bs-toggle="dropdown" aria-expanded="false" title="Pilih Periode Cetak Cepat">
                            <span class="visually-hidden">Pilih Periode Cetak</span>
                        </button>
                        <ul class="dropdown-menu dropdown-menu-end shadow-sm rounded-3" style="font-size: 0.82rem;">
                            <li><h6 class="dropdown-header text-uppercase" style="font-size: 0.68rem;">Cetak Cepat Periode</h6></li>
                            <li><button type="button" class="dropdown-item" onclick="cetakDenganPeriode('hari')">Cetak Sehari (Hari Ini)</button></li>
                            <li><button type="button" class="dropdown-item" onclick="cetakDenganPeriode('minggu')">Cetak Seminggu (7 Hari)</button></li>
                            <li><button type="button" class="dropdown-item" onclick="cetakDenganPeriode('bulan')">Cetak Sebulan (30 Hari)</button></li>
                            <li><hr class="dropdown-divider"></li>
                            <li><button type="button" class="dropdown-item" onclick="window.print()">Cetak Data yang Sedang Tampil</button></li>
                        </ul>
                    </div>
                    <a href="<?= htmlspecialchars($exportCsvUrl) ?>" class="btn-emerald-export text-decoration-none">
                        <i class="bi bi-download"></i>
                        <span>CSV</span>
                    </a>
                </div>
            </div>
        </div>

        <!-- BARIS 2: CHIP PERIODE CEPAT -->
        <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
            <span class="text-muted small fw-semibold"><i class="bi bi-calendar3 me-1 text-success"></i>Periode Cepat:</span>
            <a href="<?= htmlspecialchars(buildRiwayatUrl(['periode' => 'hari', 'tgl_dari' => null, 'tgl_sampai' => null, 'hal' => 1])) ?>" class="periode-btn <?= $periodePreset === 'hari' ? 'active' : '' ?>">
                Sehari (Hari Ini)
            </a>
            <a href="<?= htmlspecialchars(buildRiwayatUrl(['periode' => 'minggu', 'tgl_dari' => null, 'tgl_sampai' => null, 'hal' => 1])) ?>" class="periode-btn <?= $periodePreset === 'minggu' ? 'active' : '' ?>">
                Seminggu (7 Hari)
            </a>
            <a href="<?= htmlspecialchars(buildRiwayatUrl(['periode' => 'bulan', 'tgl_dari' => null, 'tgl_sampai' => null, 'hal' => 1])) ?>" class="periode-btn <?= $periodePreset === 'bulan' ? 'active' : '' ?>">
                Sebulan (30 Hari)
            </a>
            <a href="<?= htmlspecialchars(buildRiwayatUrl(['periode' => null, 'tgl_dari' => null, 'tgl_sampai' => null, 'hal' => 1])) ?>" class="periode-btn <?= ($periodePreset === '' && $tglDari === '' && $tglSampai === '') ? 'active' : '' ?>">
                Semua Waktu
            </a>
        </div>

        <!-- BARIS 3: FILTER TANGGAL MANUAL DI BAWAH -->
        <div class="d-flex flex-wrap align-items-center gap-2 pt-2 border-top">
            <span class="text-muted small fw-semibold"><i class="bi bi-calendar-range me-1 text-success"></i>Filter Tanggal:</span>
            <input type="date" name="tgl_dari" value="<?= htmlspecialchars($tglDari) ?>" class="form-control form-control-sm filter-date" style="width: auto;" title="Tanggal Mulai">
            <span class="text-muted small fw-semibold">s/d</span>
            <input type="date" name="tgl_sampai" value="<?= htmlspecialchars($tglSampai) ?>" class="form-control form-control-sm filter-date" style="width: auto;" title="Tanggal Akhir">
            <button type="submit" class="btn btn-outline-success btn-sm rounded-3 px-3 fw-semibold">Terapkan</button>
            <?php if ($adaFilterAktif): ?>
                <a href="riwayat.php" class="btn btn-light border btn-sm rounded-3 px-3 text-muted fw-semibold" title="Reset Semua Filter">
                    <i class="bi bi-x-lg me-1"></i>Reset
                </a>
            <?php endif; ?>
        </div>
    </form>

    <!-- BAR INFO HALAMAN & TOMBOL NEXT / SLIDE / TAMPIL SEMUA -->
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-3 no-print">
        <div class="text-muted small">
            <?php if ($totalDataRiwayat === 0): ?>
                Menampilkan <strong>0</strong> data
            <?php elseif ($showAllMode): ?>
                Menampilkan <strong>semua <?= $totalDataRiwayat ?></strong> data
            <?php else: ?>
                Menampilkan <strong><?= $offsetMulai + 1 ?>&ndash;<?= min($totalDataRiwayat, $offsetMulai + $perHalaman) ?></strong> dari <strong><?= $totalDataRiwayat ?></strong> data (Halaman <strong><?= $halSekarang ?></strong> / <strong><?= $totalHalaman ?></strong>)
            <?php endif; ?>
        </div>

        <div class="d-flex flex-wrap align-items-center gap-2">
            <?php if ($totalDataRiwayat > 0): ?>
                <?php if ($showAllMode): ?>
                    <a href="<?= htmlspecialchars(buildRiwayatUrl(['tampil' => null, 'hal' => 1])) ?>" class="btn btn-outline-success btn-sm rounded-3 px-3 fw-semibold" style="font-size: 0.78rem;">
                        <i class="bi bi-layout-three-columns me-1"></i>10 Data / Halaman
                    </a>
                <?php else: ?>
                    <a href="<?= htmlspecialchars(buildRiwayatUrl(['hal' => max(1, $halSekarang - 1), 'tampil' => null])) ?>" class="btn btn-outline-secondary btn-sm rounded-3 px-3 <?= $halSekarang <= 1 ? 'disabled' : '' ?>" style="font-size: 0.78rem;">
                        <i class="bi bi-chevron-left"></i> Prev
                    </a>

                    <?php
                    $startHal = max(1, $halSekarang - 2);
                    $endHal = min($totalHalaman, $startHal + 4);
                    $startHal = max(1, $endHal - 4);
                    for ($p = $startHal; $p <= $endHal; $p++):
                    ?>
                        <a href="<?= htmlspecialchars(buildRiwayatUrl(['hal' => $p, 'tampil' => null])) ?>" class="btn btn-sm rounded-3 px-2.5 fw-semibold <?= $p === $halSekarang ? 'btn-success' : 'btn-light border text-dark' ?>" style="font-size: 0.78rem;">
                            <?= $p ?>
                        </a>
                    <?php endfor; ?>

                    <a href="<?= htmlspecialchars(buildRiwayatUrl(['hal' => min($totalHalaman, $halSekarang + 1), 'tampil' => null])) ?>" class="btn btn-outline-secondary btn-sm rounded-3 px-3 <?= $halSekarang >= $totalHalaman ? 'disabled' : '' ?>" style="font-size: 0.78rem;">
                        Next <i class="bi bi-chevron-right"></i>
                    </a>

                    <a href="<?= htmlspecialchars(buildRiwayatUrl(['tampil' => 'semua', 'hal' => null])) ?>" class="btn btn-outline-primary btn-sm rounded-3 px-3 fw-semibold" style="font-size: 0.78rem;">
                        <i class="bi bi-list-ul me-1"></i>Tampilkan Semua
                    </a>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>

    <div class="riwayat-table-wrap">
        <table class="table riwayat-table">
            <thead>
                <tr>
                    <th>NO</th>
                    <th>TANGGAL</th>
                    <th>PENGGUNA</th>
                    <th>LABORATORIUM &amp; PC</th>
                    <th>KEPERLUAN</th>
                    <th>WAKTU MASUK &ndash; KELUAR</th>
                    <th>DURASI</th>
                    <th>METODE</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($daftarTampil)): ?>
                    <tr>
                        <td colspan="8" class="text-center py-5 text-muted">
                            <i class="bi bi-inbox fs-3 d-block mb-2 opacity-50"></i>
                            Tidak ada data riwayat pemakaian laboratorium yang sesuai.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($daftarTampil as $idxTampil => $row): ?>
                        <?php
                        $noUrut = ($showAllMode ? 0 : $offsetMulai) + $idxTampil + 1;
                        $mntRow = (int) $row['durasi_menit'];
                        $jamRow = floor($mntRow / 60);
                        $sisaRow = $mntRow % 60;
                        ?>
                        <tr>
                            <td class="text-muted fw-semibold"><?= $noUrut ?></td>
                            <td class="text-secondary fw-medium" style="white-space: nowrap;"><?= htmlspecialchars($row['tanggal_pakai']) ?></td>
                            <td>
                                <div class="fw-bold text-dark"><?= htmlspecialchars($row['nama_lengkap']) ?></div>
                                <div class="text-muted" style="font-size: 0.74rem;"><?= htmlspecialchars($row['nomor_induk']) ?></div>
                            </td>
                            <td>
                                <div class="fw-bold text-dark"><?= htmlspecialchars($row['nama_lab']) ?></div>
                                <?php if (!empty($row['kode_pc'])): ?>
                                    <span class="pc-chip"><?= htmlspecialchars($row['kode_pc']) ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="text-dark"><?= htmlspecialchars($row['keperluan'] ?: '-') ?></td>
                            <td class="text-secondary" style="white-space: nowrap;">
                                <?= htmlspecialchars($row['jam_masuk']) ?> &ndash;
                                <?php if (!empty($row['jam_keluar'])): ?>
                                    <?= htmlspecialchars($row['jam_keluar']) ?> WIB
                                <?php else: ?>
                                    <span class="badge bg-primary-subtle text-primary rounded-pill px-2 py-0.5">Aktif</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="duration-pill"><?= $mntRow ?> mnt</span>
                                <?php if ($jamRow > 0): ?>
                                    <div class="text-muted mt-0.5" style="font-size: 0.69rem;"><?= $jamRow ?>j <?= $sisaRow ?>m</div>
                                <?php endif; ?>
                            </td>
                            <td class="text-secondary" style="white-space: nowrap;"><?= htmlspecialchars($row['metode_tampil']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>

<script>
function cetakDenganPeriode(kodePeriode) {
    const url = new URL(window.location.href);
    url.searchParams.set('periode', kodePeriode);
    url.searchParams.delete('tgl_dari');
    url.searchParams.delete('tgl_sampai');
    url.searchParams.set('hal', '1');
    window.history.replaceState({}, '', url.toString());
    setTimeout(() => window.print(), 120);
}

setInterval(() => {
    const clock = document.getElementById('liveClock');
    if (clock) {
        clock.textContent = new Date().toLocaleTimeString('id-ID', { hour12: false }) + ' WIB';
    }
}, 1000);
</script>

<?php require_once __DIR__ . '/layout_footer.php'; ?>
