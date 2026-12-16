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

$kelompokPeran = in_array($peranAsli, ['admin', 'petugas', 'asisten'], true)
    ? 'pengelola'
    : 'pengguna';

$labelKelompokPeran = $kelompokPeran === 'pengelola'
    ? 'Pengelola Lab (Admin / Petugas / Asisten)'
    : 'Pengguna Lab (Dosen / Mahasiswa)';

$inisialPengguna = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $namaPengguna), 0, 2) ?: 'US');

// Deteksi nama kolom metode absensi jika tersedia di tabel absensi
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

$qLab = mysqli_query($koneksi, "SELECT id, kode_lab, nama_lab FROM laboratorium ORDER BY id ASC");
$daftarLab = [];
if ($qLab) {
    while ($row = mysqli_fetch_assoc($qLab)) {
        $daftarLab[] = $row;
    }
}

$searchQuery = trim($_GET['q'] ?? '');
$labFilterId = isset($_GET['lab']) ? (int) $_GET['lab'] : 0;

$whereClauses = [];
$params = [];
$types = '';

if ($labFilterId > 0) {
    $whereClauses[] = 'a.id_lab = ?';
    $params[] = $labFilterId;
    $types .= 'i';
}

if ($searchQuery !== '') {
    $whereClauses[] = '(p.nama_lengkap LIKE ? OR p.nomor_induk LIKE ? OR a.keperluan LIKE ? OR l.nama_lab LIKE ? OR l.kode_lab LIKE ? OR COALESCE(k.kode_pc, \'\') LIKE ?)';
    $like = '%' . $searchQuery . '%';
    array_push($params, $like, $like, $like, $like, $like, $like);
    $types .= 'ssssss';
}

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
        CASE
            WHEN a.waktu_keluar IS NOT NULL THEN DATE_FORMAT(a.waktu_keluar, '%H:%i')
            ELSE NULL
        END AS jam_keluar,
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
if (!empty($params)) {
    mysqli_stmt_bind_param($stmtRw, $types, ...$params);
}
mysqli_stmt_execute($stmtRw);
$resRw = mysqli_stmt_get_result($stmtRw);

$daftarRiwayat = [];
while ($row = mysqli_fetch_assoc($resRw)) {
    $metodeRaw = strtolower(trim((string) $row['metode_label']));
    if (in_array($metodeRaw, ['manual', 'form manual', 'form_manual'], true)) {
        $row['metode_tampil'] = 'Form Manual';
    } elseif (in_array($metodeRaw, ['qr', 'qr_code', 'qr code', 'qrcode'], true)) {
        $row['metode_tampil'] = 'QR Code';
    } else {
        $row['metode_tampil'] = ucwords(str_replace('_', ' ', $row['metode_label']));
    }
    $daftarRiwayat[] = $row;
}
mysqli_stmt_close($stmtRw);

// Export CSV / Excel jika diminta
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="riwayat_penggunaan_lab_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, ['Tanggal', 'Nama Pengguna', 'Nomor Induk', 'Laboratorium', 'Kode PC', 'Keperluan', 'Waktu Masuk', 'Waktu Keluar', 'Durasi (Menit)', 'Metode']);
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
            $r['metode_tampil'],
        ]);
    }
    fclose($out);
    exit;
}

$qPendingRes = mysqli_query($koneksi, "SELECT COUNT(*) AS jml FROM reservasi WHERE status_persetujuan = 'menunggu'");
$jmlPendingRes = $qPendingRes ? (int) (mysqli_fetch_assoc($qPendingRes)['jml'] ?? 0) : 0;

$qPendingDmg = mysqli_query($koneksi, "SELECT COUNT(*) AS jml FROM laporan_kerusakan WHERE status_perbaikan != 'selesai'");
$jmlPendingDmg = $qPendingDmg ? (int) (mysqli_fetch_assoc($qPendingDmg)['jml'] ?? 0) : 0;

$exportParams = [];
if ($searchQuery !== '') {
    $exportParams['q'] = $searchQuery;
}
if ($labFilterId > 0) {
    $exportParams['lab'] = $labFilterId;
}
$exportParams['export'] = 'csv';
$exportCsvUrl = 'riwayat.php?' . http_build_query($exportParams);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Riwayat &amp; Laporan — SIM-LAB TI UNWAHAS</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --emerald-deep: #064e3b;
            --emerald-mid: #047857;
            --emerald-main: #059669;
            --emerald-glow: #10b981;
            --teal-soft: #0f766e;
            --sidebar-bg: #09171c;
            --sidebar-width: 264px;
        }
        body {
            font-family: 'Plus Jakarta Sans', sans-serif;
            background-color: #f3f6f4;
            color: #1e293b;
            overflow-x: hidden;
        }
        .ambient-bg {
            position: fixed;
            inset: 0;
            z-index: -1;
            overflow: hidden;
            pointer-events: none;
            background: linear-gradient(160deg, #f2f7f4 0%, #f7f9f8 55%, #eef4f6 100%);
        }
        .blob {
            position: absolute;
            border-radius: 50%;
            filter: blur(95px);
            opacity: 0.14;
        }
        .blob-1 {
            width: 340px;
            height: 340px;
            background: #6ee7b7;
            top: -110px;
            right: -60px;
            animation: blobDriftA 16s ease-in-out infinite;
        }
        .blob-2 {
            width: 300px;
            height: 300px;
            background: #99f6e4;
            bottom: -100px;
            left: 22%;
            animation: blobDriftB 18s ease-in-out infinite;
        }
        @keyframes blobDriftA {
            0%, 100% { transform: translate(0, 0) scale(1); }
            50% { transform: translate(-22px, 16px) scale(1.05); }
        }
        @keyframes blobDriftB {
            0%, 100% { transform: translate(0, 0) scale(1); }
            50% { transform: translate(20px, -16px) scale(1.05); }
        }
        @keyframes cardReveal {
            from { opacity: 0; transform: translateY(12px); }
            to { opacity: 1; transform: translateY(0); }
        }
        @keyframes livePulse {
            0% { box-shadow: 0 0 0 0 rgba(16, 185, 129, 0.45); }
            70% { box-shadow: 0 0 0 7px rgba(16, 185, 129, 0); }
            100% { box-shadow: 0 0 0 0 rgba(16, 185, 129, 0); }
        }
        @keyframes floatGentle {
            0%, 100% { transform: translateY(0px); }
            50% { transform: translateY(-4px); }
        }
        @keyframes sidebarPatternDrift {
            0% { transform: translate(0, 0) scale(1); }
            100% { transform: translate(12px, -14px) scale(1.04); }
        }
        @keyframes sidebarOrbFloat {
            0%, 100% { transform: translate(0, 0); opacity: 0.7; }
            50% { transform: translate(22px, -18px); opacity: 1; }
        }
        @keyframes spinSlow {
            from { transform: rotate(0deg); }
            to { transform: rotate(360deg); }
        }

        .anim-reveal {
            animation: cardReveal 0.45s cubic-bezier(0.22, 1, 0.36, 1) both;
        }
        .live-dot {
            width: 8px;
            height: 8px;
            border-radius: 50%;
            background: var(--emerald-glow);
            display: inline-block;
            animation: livePulse 2s infinite;
        }
        .float-slow {
            animation: floatGentle 4.2s ease-in-out infinite;
        }
        .gear-spin-hover:hover i {
            display: inline-block;
            animation: spinSlow 2.6s linear infinite;
        }

        .sidebar-wrapper {
            width: var(--sidebar-width);
            background: linear-gradient(180deg, #09171c 0%, #0d2026 60%, #092522 100%);
            color: #cbd5e1;
            min-height: 100vh;
            position: fixed;
            top: 0;
            left: 0;
            z-index: 1040;
            display: flex;
            flex-direction: column;
            overflow: hidden;
            border-right: 1px solid rgba(52, 211, 153, 0.14);
            box-shadow: 8px 0 28px rgba(6, 19, 24, 0.16);
            transition: transform 0.32s cubic-bezier(0.22, 1, 0.36, 1);
        }
        .sidebar-pattern-bg {
            position: absolute;
            inset: -24px;
            z-index: 0;
            pointer-events: none;
            background-image:
                radial-gradient(rgba(52, 211, 153, 0.15) 1.25px, transparent 1.25px),
                linear-gradient(to right, rgba(255, 255, 255, 0.03) 1px, transparent 1px),
                linear-gradient(to bottom, rgba(255, 255, 255, 0.03) 1px, transparent 1px);
            background-size: 24px 24px, 48px 48px, 48px 48px;
            opacity: 0.78;
            animation: sidebarPatternDrift 18s ease-in-out infinite alternate;
        }
        .sidebar-glow-orb {
            position: absolute;
            width: 240px;
            height: 240px;
            bottom: 45px;
            left: -60px;
            border-radius: 50%;
            background: radial-gradient(circle, rgba(16, 185, 129, 0.18) 0%, rgba(16, 185, 129, 0) 70%);
            filter: blur(18px);
            z-index: 0;
            pointer-events: none;
            animation: sidebarOrbFloat 9s ease-in-out infinite;
        }
        .sidebar-content {
            position: relative;
            z-index: 1;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            height: 100%;
        }
        .nav-sidebar-link {
            color: #94a3b8;
            padding: 0.68rem 0.95rem;
            border-radius: 0.72rem;
            display: flex;
            align-items: center;
            justify-content: space-between;
            text-decoration: none;
            font-weight: 500;
            font-size: 0.88rem;
            transition: all 0.22s ease;
            margin-bottom: 0.22rem;
        }
        .nav-sidebar-link:hover {
            background: rgba(255, 255, 255, 0.06);
            color: #f1f5f9;
            transform: translateX(4px);
        }
        .nav-sidebar-link.active {
            background: linear-gradient(90deg, #047857 0%, #0f766e 100%);
            color: #ffffff;
            font-weight: 600;
            box-shadow: 0 6px 16px -4px rgba(4, 120, 87, 0.45);
        }
        .profile-box-dark {
            background: rgba(255, 255, 255, 0.045);
            border: 1px solid rgba(255, 255, 255, 0.08);
        }

        .main-wrapper {
            margin-left: var(--sidebar-width);
            min-height: 100vh;
            display: flex;
            flex-direction: column;
        }
        @media (max-width: 991.98px) {
            .sidebar-wrapper { transform: translateX(-100%); }
            .sidebar-wrapper.show-mobile { transform: translateX(0); }
            .main-wrapper { margin-left: 0; }
        }

        .topbar {
            background: rgba(255, 255, 255, 0.94);
            backdrop-filter: blur(12px);
            border-bottom: 1px solid #e2e8f0;
            min-height: 72px;
            position: sticky;
            top: 0;
            z-index: 1030;
        }

        .clean-card {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 1.1rem;
            box-shadow: 0 6px 20px -12px rgba(15, 23, 42, 0.08);
        }

        .search-input-wrap {
            position: relative;
        }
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
            font-size: 0.85rem;
        }
        .filter-select {
            border-radius: 0.65rem;
            border-color: #dbe3e0;
            font-size: 0.85rem;
        }
        .form-control:focus, .filter-select:focus {
            border-color: #059669;
            box-shadow: 0 0 0 0.2rem rgba(5, 150, 105, 0.14);
        }

        .btn-emerald-export {
            background: linear-gradient(90deg, #059669 0%, #0f766e 100%);
            border: 0;
            color: #ffffff;
            font-weight: 600;
            font-size: 0.83rem;
            border-radius: 0.65rem;
            padding: 0.52rem 0.95rem;
            transition: transform 0.2s ease, box-shadow 0.2s ease;
        }
        .btn-emerald-export:hover {
            color: #ffffff;
            transform: translateY(-1px);
            box-shadow: 0 8px 16px -6px rgba(5, 150, 105, 0.42);
        }
        .btn-print-pdf {
            background: #ffffff;
            border: 1px solid #cbd5e1;
            color: #1e293b;
            font-weight: 600;
            font-size: 0.83rem;
            border-radius: 0.65rem;
            padding: 0.52rem 0.95rem;
            transition: background-color 0.2s ease, transform 0.2s ease;
        }
        .btn-print-pdf:hover {
            background: #f8fafc;
            transform: translateY(-1px);
        }

        .riwayat-table thead th {
            font-size: 0.7rem;
            font-weight: 700;
            letter-spacing: 0.04em;
            text-transform: uppercase;
            color: #64748b;
            border-bottom: 1px solid #e2e8f0;
            padding: 0.85rem 0.9rem;
            white-space: nowrap;
        }
        .riwayat-table tbody td {
            padding: 0.95rem 0.9rem;
            vertical-align: middle;
            border-bottom: 1px solid #f1f5f9;
            font-size: 0.84rem;
        }
        .riwayat-table tbody tr:hover {
            background-color: #f9fbfa;
        }

        .pc-chip {
            background: #f1f5f9;
            color: #0f172a;
            border: 1px solid #e2e8f0;
            font-weight: 700;
            font-size: 0.72rem;
            padding: 0.18rem 0.48rem;
            border-radius: 0.4rem;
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

        @media print {
            .sidebar-wrapper, .topbar, .no-print, .ambient-bg { display: none !important; }
            .main-wrapper { margin-left: 0 !important; }
            body { background: #ffffff !important; }
            .clean-card { box-shadow: none !important; border: 1px solid #cbd5e1 !important; }
        }
    </style>
</head>
<body>

    <div class="ambient-bg">
        <div class="blob blob-1"></div>
        <div class="blob blob-2"></div>
    </div>

    <div id="mobileBackdrop" class="position-fixed top-0 start-0 w-100 h-100 bg-dark bg-opacity-50 d-none" style="z-index: 1035;" onclick="toggleSidebar()"></div>

    <aside id="sidebarMenu" class="sidebar-wrapper p-3">
        <div class="sidebar-pattern-bg"></div>
        <div class="sidebar-glow-orb"></div>

        <div class="sidebar-content">
            <div>
                <div class="d-flex align-items-center gap-3 px-2 py-2 mb-3">
                    <div class="rounded-3 d-flex align-items-center justify-content-center text-white fw-bold shadow-sm float-slow" style="width: 40px; height: 40px; background: linear-gradient(135deg, #059669, #0f766e);">
                        <i class="bi bi-cpu-fill fs-5"></i>
                    </div>
                    <div>
                        <div class="d-flex align-items-center gap-2">
                            <span class="fw-bold text-white fs-6">SIM-LAB TI</span>
                            <span class="badge text-white border border-success border-opacity-40" style="font-size: 0.63rem; background: rgba(16, 185, 129, 0.28);">v2.0</span>
                        </div>
                        <small class="text-secondary d-block" style="font-size: 0.7rem;">Teknik Informatika UNWAHAS</small>
                    </div>
                </div>

                <div class="profile-box-dark p-2 rounded-3 mb-3">
                    <small class="text-uppercase text-secondary fw-bold d-block px-2 pt-1" style="font-size: 0.62rem; letter-spacing: 0.06em;">Sesi Login Aktif</small>
                    <div class="d-flex align-items-center gap-2 p-2">
                        <div class="rounded-circle text-white fw-bold d-flex align-items-center justify-content-center flex-shrink-0" style="width: 36px; height: 36px; font-size: 0.82rem; background: linear-gradient(135deg, #059669, #0f766e);">
                            <?= htmlspecialchars($inisialPengguna) ?>
                        </div>
                        <div class="overflow-hidden">
                            <div class="text-white fw-semibold text-truncate" style="font-size: 0.83rem;"><?= htmlspecialchars($namaPengguna) ?></div>
                            <small class="text-success d-block text-truncate" style="font-size: 0.7rem;">
                                <?= htmlspecialchars($labelKelompokPeran) ?>
                            </small>
                        </div>
                    </div>
                </div>

                <nav class="flex-grow-1">
                    <a href="dashboard.php" class="nav-sidebar-link">
                        <span><i class="bi bi-grid-1x2-fill me-2"></i> Dashboard Utama</span>
                    </a>
                    <a href="absensi.php" class="nav-sidebar-link">
                        <span><i class="bi bi-qr-code-scan me-2"></i> Absensi Check-In/Out</span>
                    </a>
                    <a href="monitoring_pc.php" class="nav-sidebar-link">
                        <span><i class="bi bi-pc-display me-2"></i> Monitoring Komputer</span>
                    </a>
                    <a href="jadwal_reservasi.php" class="nav-sidebar-link">
                        <span><i class="bi bi-calendar-check me-2"></i> Jadwal &amp; Reservasi</span>
                        <?php if ($kelompokPeran === 'pengelola' && $jmlPendingRes > 0): ?>
                            <span class="badge rounded-pill bg-warning text-dark" style="font-size: 0.68rem;"><?= $jmlPendingRes ?></span>
                        <?php endif; ?>
                    </a>
                    <a href="riwayat.php" class="nav-sidebar-link active">
                        <span><i class="bi bi-file-earmark-bar-graph me-2"></i> Riwayat &amp; Laporan</span>
                        <i class="bi bi-chevron-right small opacity-75"></i>
                    </a>
                    <a href="kerusakan.php" class="nav-sidebar-link gear-spin-hover">
                        <span><i class="bi bi-tools me-2"></i> Maintenance Fasilitas</span>
                        <?php if ($kelompokPeran === 'pengelola' && $jmlPendingDmg > 0): ?>
                            <span class="badge rounded-pill bg-danger" style="font-size: 0.68rem;"><?= $jmlPendingDmg ?></span>
                        <?php endif; ?>
                    </a>
                    <?php if ($kelompokPeran === 'pengelola'): ?>
                        <a href="master_data.php" class="nav-sidebar-link">
                            <span><i class="bi bi-database-fill-gear me-2"></i> Master Lab &amp; Pengguna</span>
                        </a>
                    <?php endif; ?>
                </nav>
            </div>

            <div class="pt-3 mt-3 border-top border-secondary border-opacity-25 d-flex flex-column gap-2">
                <a href="index.php" class="btn btn-outline-light btn-sm rounded-3 text-start opacity-85">
                    <i class="bi bi-display me-2"></i> Mode Display Pintu Lab
                </a>
                <a href="logout.php" class="btn btn-danger btn-sm rounded-3 text-start bg-opacity-85">
                    <i class="bi bi-box-arrow-left me-2"></i> Keluar Sistem
                </a>
            </div>
        </div>
    </aside>

    <div class="main-wrapper">
        <header class="topbar px-3 px-lg-4 py-2 d-flex flex-wrap align-items-center justify-content-between gap-2">
            <div class="d-flex align-items-center gap-2">
                <button class="btn btn-light border d-lg-none rounded-3" onclick="toggleSidebar()">
                    <i class="bi bi-list fs-5"></i>
                </button>
                <div>
                    <h1 class="h6 fw-bold mb-0 text-dark">Riwayat &amp; Laporan</h1>
                    <small class="text-muted d-none d-sm-block" style="font-size: 0.76rem;">Rekap aktivitas penggunaan laboratorium dan ekspor laporan administrasi</small>
                </div>
            </div>

            <div class="d-flex flex-wrap align-items-center gap-2">
                <div class="badge bg-success-subtle text-success border border-success-subtle px-3 py-2 rounded-pill d-flex align-items-center gap-2" style="font-size: 0.76rem;">
                    <span class="live-dot"></span>
                    <span id="liveClock" class="fw-semibold"><?= date('H:i:s') ?> WIB</span>
                </div>
                <span class="badge bg-light text-secondary border px-3 py-2 rounded-pill d-none d-xl-inline-flex align-items-center gap-1" style="font-size: 0.76rem;">
                    <i class="bi bi-database-check text-success"></i> db_absensi_lab
                </span>
                <span class="badge bg-light text-dark border px-3 py-2 rounded-pill d-none d-md-inline-flex align-items-center gap-1" style="font-size: 0.76rem;">
                    <i class="bi bi-person-badge text-success"></i> <?= htmlspecialchars($labelKelompokPeran) ?>
                </span>
            </div>
        </header>

        <main class="p-3 p-lg-4 flex-grow-1">
            <section class="clean-card p-3 p-md-4 anim-reveal">
                <!-- BAR FILTER & AKSI EKSPOR -->
                <form method="GET" action="riwayat.php" id="formFilterRiwayat" class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-4 no-print">
                    <div class="d-flex flex-wrap align-items-center gap-2.5 flex-grow-1">
                        <div class="search-input-wrap" style="min-width: 240px; flex: 1 1 250px; max-width: 340px;">
                            <i class="bi bi-search"></i>
                            <input type="text" name="q" value="<?= htmlspecialchars($searchQuery) ?>" class="form-control py-2" placeholder="Cari nama, NIM, atau keperluan...">
                        </div>

                        <select name="lab" class="form-select filter-select py-2" style="width: auto; min-width: 190px;" onchange="document.getElementById('formFilterRiwayat').submit()">
                            <option value="0">Semua Laboratorium</option>
                            <?php foreach ($daftarLab as $lab): ?>
                                <option value="<?= (int) $lab['id'] ?>" <?= $labFilterId === (int) $lab['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($lab['nama_lab']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>

                        <?php if ($searchQuery !== '' || $labFilterId > 0): ?>
                            <a href="riwayat.php" class="btn btn-light border btn-sm rounded-3 px-2.5 py-2 text-muted" title="Reset Filter">
                                <i class="bi bi-x-lg"></i>
                            </a>
                        <?php endif; ?>
                    </div>

                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <a href="<?= htmlspecialchars($exportCsvUrl) ?>" class="btn btn-emerald-export d-inline-flex align-items-center gap-2 text-decoration-none">
                            <i class="bi bi-download"></i> Export CSV / Excel
                        </a>
                        <button type="button" onclick="window.print()" class="btn btn-print-pdf d-inline-flex align-items-center gap-2">
                            <i class="bi bi-printer"></i> Cetak Laporan PDF
                        </button>
                    </div>
                </form>

                <!-- TABEL RIWAYAT -->
                <div class="table-responsive">
                    <table class="table riwayat-table mb-0">
                        <thead>
                            <tr>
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
                            <?php if (empty($daftarRiwayat)): ?>
                                <tr>
                                    <td colspan="7" class="text-center py-5 text-muted">
                                        <i class="bi bi-inbox fs-3 d-block mb-2 opacity-50"></i>
                                        Tidak ada data riwayat pemakaian laboratorium yang sesuai.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($daftarRiwayat as $row): ?>
                                    <tr>
                                        <td class="text-secondary fw-medium" style="white-space: nowrap;">
                                            <?= htmlspecialchars($row['tanggal_pakai']) ?>
                                        </td>
                                        <td>
                                            <div class="fw-bold text-dark"><?= htmlspecialchars($row['nama_lengkap']) ?></div>
                                            <div class="text-muted" style="font-size: 0.74rem;"><?= htmlspecialchars($row['nomor_induk']) ?></div>
                                        </td>
                                        <td>
                                            <span class="fw-bold text-dark"><?= htmlspecialchars($row['nama_lab']) ?></span>
                                            <?php if (!empty($row['kode_pc'])): ?>
                                                <span class="pc-chip ms-1"><?= htmlspecialchars($row['kode_pc']) ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-dark">
                                            <?= htmlspecialchars($row['keperluan'] ?: '-') ?>
                                        </td>
                                        <td class="text-secondary" style="white-space: nowrap;">
                                            <?= htmlspecialchars($row['jam_masuk']) ?> &ndash;
                                            <?php if (!empty($row['jam_keluar'])): ?>
                                                <?= htmlspecialchars($row['jam_keluar']) ?> WIB
                                            <?php else: ?>
                                                <span class="text-primary fw-semibold">Aktif</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <span class="duration-pill"><?= (int) $row['durasi_menit'] ?> mnt</span>
                                        </td>
                                        <td class="text-secondary" style="white-space: nowrap;">
                                            <?= htmlspecialchars($row['metode_tampil']) ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        </main>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        function toggleSidebar() {
            document.getElementById('sidebarMenu').classList.toggle('show-mobile');
            document.getElementById('mobileBackdrop').classList.toggle('d-none');
        }

        setInterval(() => {
            const now = new Date();
            document.getElementById('liveClock').textContent = now.toLocaleTimeString('id-ID', { hour12: false }) + ' WIB';
        }, 1000);
    </script>
</body>
</html>
