<?php
session_start();
require_once __DIR__ . '/config/koneksi.php';

if (empty($_SESSION['pengguna_id'])) {
    $_SESSION['flash_error'] = 'Silakan login terlebih dahulu untuk mengakses dashboard.';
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

$qTotalLab = mysqli_query($koneksi, "SELECT COUNT(*) AS total, SUM(CASE WHEN status_lab = 'buka' THEN 1 ELSE 0 END) AS buka FROM laboratorium");
$dLab = $qTotalLab ? mysqli_fetch_assoc($qTotalLab) : ['total' => 0, 'buka' => 0];

$qAktif = mysqli_query($koneksi, "SELECT COUNT(*) AS total FROM absensi WHERE status_sesi = 'aktif'");
$dAktif = $qAktif ? mysqli_fetch_assoc($qAktif) : ['total' => 0];

$qPc = mysqli_query($koneksi, "SELECT COUNT(*) AS total_pc, SUM(CASE WHEN status_pc = 'tersedia' THEN 1 ELSE 0 END) AS tersedia FROM komputer");
$dPc = $qPc ? mysqli_fetch_assoc($qPc) : ['total_pc' => 0, 'tersedia' => 0];

$qDurasi = mysqli_query($koneksi, "SELECT COALESCE(ROUND(AVG(durasi_menit)), 0) AS rata_menit FROM absensi WHERE status_sesi = 'selesai' AND durasi_menit IS NOT NULL");
$dDurasi = $qDurasi ? mysqli_fetch_assoc($qDurasi) : ['rata_menit' => 0];
$rataJam = round(((int) ($dDurasi['rata_menit'] ?? 0)) / 60, 1);

$sqlKartuLab = "
    SELECT
        l.id,
        l.kode_lab,
        l.nama_lab,
        l.lokasi,
        l.kapasitas,
        l.status_lab,
        COUNT(k.id) AS total_pc,
        SUM(CASE WHEN k.status_pc = 'dipakai' THEN 1 ELSE 0 END) AS pc_dipakai,
        SUM(CASE WHEN k.status_pc = 'tersedia' THEN 1 ELSE 0 END) AS pc_tersedia,
        SUM(CASE WHEN k.status_pc IN ('perbaikan', 'rusak') THEN 1 ELSE 0 END) AS pc_kendala
    FROM laboratorium l
    LEFT JOIN komputer k ON k.id_lab = l.id
    GROUP BY l.id, l.kode_lab, l.nama_lab, l.lokasi, l.kapasitas, l.status_lab
    ORDER BY l.id ASC
";
$resKartuLab = mysqli_query($koneksi, $sqlKartuLab);
$daftarLab = [];
if ($resKartuLab) {
    while ($row = mysqli_fetch_assoc($resKartuLab)) {
        $daftarLab[] = $row;
    }
}

$sqlSesiAktif = "
    SELECT
        a.id AS id_absensi,
        a.id_pengguna,
        p.nama_lengkap,
        p.nomor_induk,
        l.nama_lab,
        k.kode_pc,
        a.keperluan,
        a.metode_masuk,
        DATE_FORMAT(a.waktu_masuk, '%H:%i') AS jam_masuk
    FROM absensi a
    JOIN pengguna p ON a.id_pengguna = p.id
    JOIN laboratorium l ON a.id_lab = l.id
    LEFT JOIN komputer k ON a.id_komputer = k.id
    WHERE a.status_sesi = 'aktif'
    ORDER BY a.waktu_masuk DESC
";
$resSesiAktif = mysqli_query($koneksi, $sqlSesiAktif);
$daftarAktif = [];
if ($resSesiAktif) {
    while ($row = mysqli_fetch_assoc($resSesiAktif)) {
        $daftarAktif[] = $row;
    }
}

$sqlGrafikLab = "
    SELECT
        l.kode_lab,
        COUNT(a.id) AS jumlah_kunjungan
    FROM laboratorium l
    LEFT JOIN absensi a ON a.id_lab = l.id AND a.waktu_masuk >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)
    GROUP BY l.id, l.kode_lab
    ORDER BY l.id ASC
";
$resGrafikLab = mysqli_query($koneksi, $sqlGrafikLab);
$labelGrafikLab = [];
$dataGrafikLab = [];
if ($resGrafikLab) {
    while ($row = mysqli_fetch_assoc($resGrafikLab)) {
        $labelGrafikLab[] = $row['kode_lab'];
        $dataGrafikLab[] = (int) $row['jumlah_kunjungan'];
    }
}

$sqlJamSibuk = "
    SELECT
        HOUR(waktu_masuk) AS jam,
        COUNT(*) AS total
    FROM absensi
    WHERE HOUR(waktu_masuk) BETWEEN 8 AND 17
    GROUP BY HOUR(waktu_masuk)
    ORDER BY jam ASC
";
$resJamSibuk = mysqli_query($koneksi, $sqlJamSibuk);
$mapJam = array_fill(8, 10, 0);
if ($resJamSibuk) {
    while ($row = mysqli_fetch_assoc($resJamSibuk)) {
        $j = (int) $row['jam'];
        if (isset($mapJam[$j])) {
            $mapJam[$j] = (int) $row['total'];
        }
    }
}
$labelJam = [];
$dataJam = [];
foreach ($mapJam as $jam => $jml) {
    $labelJam[] = sprintf('%02d:00', $jam);
    $dataJam[] = $jml;
}

$qPendingRes = mysqli_query($koneksi, "SELECT COUNT(*) AS jml FROM reservasi WHERE status_persetujuan = 'menunggu'");
$jmlPendingRes = $qPendingRes ? (int) (mysqli_fetch_assoc($qPendingRes)['jml'] ?? 0) : 0;

$qPendingDmg = mysqli_query($koneksi, "SELECT COUNT(*) AS jml FROM laporan_kerusakan WHERE status_perbaikan != 'selesai'");
$jmlPendingDmg = $qPendingDmg ? (int) (mysqli_fetch_assoc($qPendingDmg)['jml'] ?? 0) : 0;

$totalLabVal = (int) ($dLab['total'] ?? 0);
$labBukaVal = (int) ($dLab['buka'] ?? 0);
$aktifVal = (int) ($dAktif['total'] ?? 0);
$pcTersediaVal = (int) ($dPc['tersedia'] ?? 0);
$totalPcVal = (int) ($dPc['total_pc'] ?? 0);
$rataMenitVal = (int) ($dDurasi['rata_menit'] ?? 0);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard Utama — SIM-LAB TI UNWAHAS</title>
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
            --sidebar-width: 270px;
        }

        body {
            font-family: 'Plus Jakarta Sans', sans-serif;
            background-color: #f3f6f4;
            color: #1e293b;
            overflow-x: hidden;
        }

        /* Latar Belakang Lembut Tanpa Silau */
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
            opacity: 0.16;
        }
        .blob-1 {
            width: 360px;
            height: 360px;
            background: #6ee7b7;
            top: -120px;
            right: -70px;
            animation: blobDriftA 16s ease-in-out infinite;
        }
        .blob-2 {
            width: 320px;
            height: 320px;
            background: #99f6e4;
            bottom: -110px;
            left: 20%;
            animation: blobDriftB 18s ease-in-out infinite;
        }

        /* Keyframes Animasi */
        @keyframes blobDriftA {
            0%, 100% { transform: translate(0, 0) scale(1); }
            50% { transform: translate(-24px, 18px) scale(1.06); }
        }
        @keyframes blobDriftB {
            0%, 100% { transform: translate(0, 0) scale(1); }
            50% { transform: translate(22px, -18px) scale(1.05); }
        }
        @keyframes cardReveal {
            0% { opacity: 0; transform: translateY(16px); }
            100% { opacity: 1; transform: translateY(0); }
        }
        @keyframes livePulse {
            0% { box-shadow: 0 0 0 0 rgba(16, 185, 129, 0.45); }
            70% { box-shadow: 0 0 0 7px rgba(16, 185, 129, 0); }
            100% { box-shadow: 0 0 0 0 rgba(16, 185, 129, 0); }
        }
        @keyframes barGlide {
            0% { background-position: 0% 50%; }
            50% { background-position: 100% 50%; }
            100% { background-position: 0% 50%; }
        }
        @keyframes floatGentle {
            0%, 100% { transform: translateY(0px); }
            50% { transform: translateY(-4px); }
        }
        @keyframes spinSlow {
            from { transform: rotate(0deg); }
            to { transform: rotate(360deg); }
        }
        @keyframes sidebarPatternDrift {
            0% { transform: translate(0, 0) scale(1); }
            100% { transform: translate(12px, -14px) scale(1.04); }
        }
        @keyframes sidebarOrbFloat {
            0%, 100% { transform: translate(0, 0); opacity: 0.7; }
            50% { transform: translate(22px, -18px); opacity: 1; }
        }

        .anim-reveal {
            animation: cardReveal 0.55s cubic-bezier(0.22, 1, 0.36, 1) both;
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

        /* Sidebar Mewah dengan Pola Samar & Cahaya Gerak */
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
            padding: 0.72rem 1rem;
            border-radius: 0.72rem;
            display: flex;
            align-items: center;
            justify-content: space-between;
            text-decoration: none;
            font-weight: 500;
            font-size: 0.89rem;
            position: relative;
            transition: all 0.22s ease;
            margin-bottom: 0.25rem;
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
            backdrop-filter: blur(6px);
        }

        /* Main Area */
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

        /* Topbar */
        .topbar {
            background: rgba(255, 255, 255, 0.92);
            backdrop-filter: blur(12px);
            border-bottom: 1px solid #e2e8f0;
            height: 72px;
            position: sticky;
            top: 0;
            z-index: 1030;
        }

        /* Hero Banner */
        .hero-banner {
            background: linear-gradient(125deg, #064e3b 0%, #065f46 55%, #115e59 100%);
            border-radius: 1.25rem;
            color: #f8fafc;
            position: relative;
            overflow: hidden;
            box-shadow: 0 12px 28px -12px rgba(6, 78, 59, 0.35);
        }
        .hero-ring {
            position: absolute;
            right: -45px;
            top: -50px;
            width: 210px;
            height: 210px;
            border-radius: 50%;
            border: 1.5px solid rgba(255, 255, 255, 0.12);
            background: radial-gradient(circle, rgba(167, 243, 208, 0.16) 0%, rgba(255, 255, 255, 0) 70%);
            animation: floatGentle 6s ease-in-out infinite;
            pointer-events: none;
        }
        .hero-pattern {
            position: absolute;
            inset: 0;
            background-image: radial-gradient(rgba(255, 255, 255, 0.08) 1px, transparent 1px);
            background-size: 20px 20px;
            opacity: 0.6;
            pointer-events: none;
        }

        /* Cards */
        .clean-card {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 1.1rem;
            position: relative;
            overflow: hidden;
            transition: transform 0.26s cubic-bezier(0.22, 1, 0.36, 1), box-shadow 0.26s ease, border-color 0.26s ease;
        }
        .clean-card:hover {
            transform: translateY(-4px);
            border-color: #cbd5e1;
            box-shadow: 0 12px 24px -10px rgba(15, 23, 42, 0.1);
        }

        .icon-orb {
            width: 48px;
            height: 48px;
            border-radius: 0.85rem;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.3rem;
            background-color: #ecfdf5;
            color: #047857;
            border: 1px solid #d1fae5;
            transition: transform 0.25s ease;
        }
        .clean-card:hover .icon-orb {
            transform: scale(1.08);
        }

        .progress-emerald {
            height: 7px;
            border-radius: 999px;
            background-color: #e2e8f0;
            overflow: hidden;
        }
        .progress-emerald .progress-bar {
            background: linear-gradient(90deg, #059669, #10b981, #0d9488);
            background-size: 200% 200%;
            animation: barGlide 4s ease infinite;
        }

        .btn-pop {
            transition: transform 0.2s ease, box-shadow 0.2s ease;
        }
        .btn-pop:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 16px -6px rgba(15, 23, 42, 0.18);
        }
        .btn-pop:active {
            transform: scale(0.98);
        }

        .table-hover tbody tr {
            transition: background-color 0.18s ease;
        }
        .table-hover tbody tr:hover {
            background-color: #f8fafc;
        }
    </style>
</head>
<body>

    <div class="ambient-bg">
        <div class="blob blob-1"></div>
        <div class="blob blob-2"></div>
    </div>

    <div id="mobileBackdrop" class="position-fixed top-0 start-0 w-100 h-100 bg-dark bg-opacity-50 d-none" style="z-index: 1035;" onclick="toggleSidebar()"></div>

    <!-- SIDEBAR -->
    <aside id="sidebarMenu" class="sidebar-wrapper p-3">
        <div class="sidebar-pattern-bg"></div>
        <div class="sidebar-glow-orb"></div>

        <div class="sidebar-content">
            <div>
                <div class="d-flex align-items-center gap-3 px-2 py-2 mb-3">
                    <div class="rounded-3 d-flex align-items-center justify-content-center text-white fw-bold shadow-sm float-slow" style="width: 42px; height: 42px; background: linear-gradient(135deg, #059669, #0f766e);">
                        <i class="bi bi-cpu-fill fs-5"></i>
                    </div>
                    <div>
                        <div class="d-flex align-items-center gap-2">
                            <span class="fw-bold text-white fs-6">SIM-LAB TI</span>
                            <span class="badge text-white border border-success border-opacity-40" style="font-size: 0.65rem; background: rgba(16, 185, 129, 0.28);">v2.0</span>
                        </div>
                        <small class="text-secondary d-block" style="font-size: 0.72rem;">Teknik Informatika UNWAHAS</small>
                    </div>
                </div>

                <div class="profile-box-dark p-2 rounded-3 mb-4">
                    <small class="text-uppercase text-secondary fw-bold d-block px-2 pt-2" style="font-size: 0.65rem; letter-spacing: 0.06em;">Sesi Login Aktif</small>
                    <div class="d-flex align-items-center gap-2 p-2">
                        <div class="rounded-circle text-white fw-bold d-flex align-items-center justify-content-center flex-shrink-0" style="width: 38px; height: 38px; font-size: 0.85rem; background: linear-gradient(135deg, #059669, #0f766e);">
                            <?= htmlspecialchars($inisialPengguna) ?>
                        </div>
                        <div class="overflow-hidden">
                            <div class="text-white fw-semibold text-truncate" style="font-size: 0.85rem;"><?= htmlspecialchars($namaPengguna) ?></div>
                            <small class="text-success d-block text-truncate" style="font-size: 0.72rem;">
                                <?= htmlspecialchars($labelKelompokPeran) ?>
                            </small>
                        </div>
                    </div>
                </div>

                <nav class="flex-grow-1">
                    <a href="dashboard.php" class="nav-sidebar-link active">
                        <span><i class="bi bi-grid-1x2-fill me-2"></i> Dashboard Utama</span>
                        <i class="bi bi-chevron-right small opacity-75"></i>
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
                            <span class="badge rounded-pill bg-warning text-dark" style="font-size: 0.7rem;"><?= $jmlPendingRes ?></span>
                        <?php endif; ?>
                    </a>
                    <a href="riwayat.php" class="nav-sidebar-link">
                        <span><i class="bi bi-file-earmark-bar-graph me-2"></i> Riwayat &amp; Laporan</span>
                    </a>
                    <a href="kerusakan.php" class="nav-sidebar-link gear-spin-hover">
                        <span><i class="bi bi-tools me-2"></i> Maintenance Fasilitas</span>
                        <?php if ($kelompokPeran === 'pengelola' && $jmlPendingDmg > 0): ?>
                            <span class="badge rounded-pill bg-danger" style="font-size: 0.7rem;"><?= $jmlPendingDmg ?></span>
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
                <a href="index.php" class="btn btn-outline-light btn-sm rounded-3 text-start opacity-80 btn-pop">
                    <i class="bi bi-display me-2"></i> Mode Display Pintu Lab
                </a>
                <a href="logout.php" class="btn btn-danger btn-sm rounded-3 text-start bg-opacity-80 btn-pop">
                    <i class="bi bi-box-arrow-left me-2"></i> Keluar Sistem
                </a>
            </div>
        </div>
    </aside>

    <!-- MAIN CONTENT -->
    <div class="main-wrapper">
        <header class="topbar px-3 px-lg-4 d-flex align-items-center justify-content-between">
            <div class="d-flex align-items-center gap-3">
                <button class="btn btn-light border d-lg-none rounded-3" onclick="toggleSidebar()">
                    <i class="bi bi-list fs-5"></i>
                </button>
                <div>
                    <h1 class="h5 fw-bold mb-0 text-dark">Dashboard Utama</h1>
                    <small class="text-muted d-none d-sm-block">Ringkasan kondisi ruangan, pengguna aktif, dan analitik Laboratorium TI UNWAHAS</small>
                </div>
            </div>

            <div class="d-flex align-items-center gap-2 gap-md-3">
                <div class="badge bg-success-subtle text-success border border-success-subtle px-3 py-2 rounded-pill d-flex align-items-center gap-2">
                    <span class="live-dot"></span>
                    <span id="liveClock" class="fw-semibold"><?= date('H:i:s') ?> WIB</span>
                </div>
                <span class="badge bg-light text-secondary border px-3 py-2 rounded-pill d-none d-md-inline-flex align-items-center gap-1">
                    <i class="bi bi-database-check text-success"></i> db_absensi_lab
                </span>
                <span class="badge bg-light text-dark border px-3 py-2 rounded-pill d-none d-sm-inline-flex align-items-center gap-1">
                    <i class="bi bi-person-badge text-success"></i> <?= htmlspecialchars($labelKelompokPeran) ?>
                </span>
            </div>
        </header>

        <main class="p-3 p-lg-4 flex-grow-1">
            <!-- HERO -->
            <section class="hero-banner p-4 p-md-5 mb-4 anim-reveal">
                <div class="hero-pattern"></div>
                <div class="hero-ring"></div>
                <div class="row align-items-center g-3 position-relative">
                    <div class="col-lg-8">
                        <span class="badge bg-white bg-opacity-10 text-light border border-white border-opacity-20 rounded-pill px-3 py-1 mb-2 fw-medium" style="font-size: 0.76rem;">
                            <i class="bi bi-stars me-1"></i> Portal Terpadu Laboratorium TI UNWAHAS
                        </span>
                        <h2 class="h3 fw-bold mb-1 text-white">Selamat Datang, <?= htmlspecialchars($namaPengguna) ?></h2>
                        <p class="mb-0 text-white-50 small">
                            ID Akun: <strong class="text-white"><?= htmlspecialchars($nomorIndukPengguna) ?></strong> &bull;
                            Kelompok Akses: <strong class="text-white"><?= htmlspecialchars($labelKelompokPeran) ?></strong>
                        </p>
                    </div>
                    <div class="col-lg-4 d-flex flex-wrap justify-content-lg-end gap-2">
                        <a href="absensi.php" class="btn btn-light text-dark fw-bold px-3 py-2 rounded-3 shadow-sm btn-pop">
                            <i class="bi bi-qr-code-scan me-1 text-success"></i> Check-In Sekarang
                        </a>
                        <a href="jadwal_reservasi.php" class="btn btn-outline-light fw-semibold px-3 py-2 rounded-3 btn-pop">
                            <i class="bi bi-calendar-plus me-1"></i> Reservasi Lab
                        </a>
                    </div>
                </div>
            </section>

            <!-- KPI CARDS -->
            <section class="row g-3 mb-4">
                <div class="col-sm-6 col-xl-3 anim-reveal" style="animation-delay: 0.05s;">
                    <div class="clean-card p-3 p-md-4 h-100 d-flex justify-content-between align-items-center">
                        <div>
                            <small class="text-uppercase text-muted fw-bold d-block mb-1" style="font-size: 0.7rem; letter-spacing: 0.04em;">Total Laboratorium</small>
                            <div class="d-flex align-items-baseline gap-1">
                                <span class="h2 fw-bold mb-0 text-dark count-up" data-target="<?= $totalLabVal ?>">0</span>
                                <span class="text-muted small">Ruangan</span>
                            </div>
                            <small class="text-success fw-medium" style="font-size: 0.75rem;">
                                <?= $labBukaVal ?> lab berstatus buka
                            </small>
                        </div>
                        <div class="icon-orb">
                            <i class="bi bi-building-check"></i>
                        </div>
                    </div>
                </div>

                <div class="col-sm-6 col-xl-3 anim-reveal" style="animation-delay: 0.1s;">
                    <div class="clean-card p-3 p-md-4 h-100 d-flex justify-content-between align-items-center">
                        <div>
                            <small class="text-uppercase text-muted fw-bold d-block mb-1" style="font-size: 0.7rem; letter-spacing: 0.04em;">Pengguna Aktif</small>
                            <div class="d-flex align-items-baseline gap-1">
                                <span class="h2 fw-bold mb-0 text-dark count-up" data-target="<?= $aktifVal ?>">0</span>
                                <span class="text-muted small">Sesi</span>
                            </div>
                            <small class="text-muted fw-medium" style="font-size: 0.75rem;">
                                Sedang berada di dalam lab
                            </small>
                        </div>
                        <div class="icon-orb">
                            <i class="bi bi-people-fill"></i>
                        </div>
                    </div>
                </div>

                <div class="col-sm-6 col-xl-3 anim-reveal" style="animation-delay: 0.15s;">
                    <div class="clean-card p-3 p-md-4 h-100 d-flex justify-content-between align-items-center">
                        <div>
                            <small class="text-uppercase text-muted fw-bold d-block mb-1" style="font-size: 0.7rem; letter-spacing: 0.04em;">PC Tersedia</small>
                            <div class="d-flex align-items-baseline gap-1">
                                <span class="h2 fw-bold mb-0 text-dark count-up" data-target="<?= $pcTersediaVal ?>">0</span>
                                <span class="text-muted small">/ <?= $totalPcVal ?> Unit</span>
                            </div>
                            <small class="text-success fw-medium" style="font-size: 0.75rem;">
                                Siap digunakan check-in
                            </small>
                        </div>
                        <div class="icon-orb">
                            <i class="bi bi-pc-display"></i>
                        </div>
                    </div>
                </div>

                <div class="col-sm-6 col-xl-3 anim-reveal" style="animation-delay: 0.2s;">
                    <div class="clean-card p-3 p-md-4 h-100 d-flex justify-content-between align-items-center">
                        <div>
                            <small class="text-uppercase text-muted fw-bold d-block mb-1" style="font-size: 0.7rem; letter-spacing: 0.04em;">Rata-Rata Durasi</small>
                            <div class="d-flex align-items-baseline gap-1">
                                <span class="h2 fw-bold mb-0 text-dark count-up" data-target="<?= $rataMenitVal ?>">0</span>
                                <span class="text-muted small">Menit</span>
                            </div>
                            <small class="text-muted fw-medium" style="font-size: 0.75rem;">
                                &plusmn; <?= $rataJam ?> jam per sesi selesai
                            </small>
                        </div>
                        <div class="icon-orb">
                            <i class="bi bi-stopwatch-fill"></i>
                        </div>
                    </div>
                </div>
            </section>

            <!-- STATUS TIAP LAB -->
            <section class="mb-4 anim-reveal" style="animation-delay: 0.24s;">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h3 class="h6 fw-bold text-uppercase text-secondary mb-0" style="letter-spacing: 0.05em;">Status Kondisi Tiap Laboratorium</h3>
                    <a href="monitoring_pc.php" class="text-success text-decoration-none fw-semibold small">
                        Lihat Denah Semua PC <i class="bi bi-arrow-right"></i>
                    </a>
                </div>

                <div class="row g-3">
                    <?php if (empty($daftarLab)): ?>
                        <div class="col-12">
                            <div class="clean-card p-4 text-center text-muted">Belum ada data laboratorium.</div>
                        </div>
                    <?php else: ?>
                        <?php foreach ($daftarLab as $idx => $lab): ?>
                            <?php
                            $totalPc = (int) $lab['total_pc'];
                            $dipakai = (int) $lab['pc_dipakai'];
                            $tersedia = (int) $lab['pc_tersedia'];
                            $kendala = (int) $lab['pc_kendala'];
                            $persenPakai = $totalPc > 0 ? round(($dipakai / $totalPc) * 100) : 0;

                            $statusBadge = match ($lab['status_lab']) {
                                'buka' => '<span class="badge bg-success-subtle text-success rounded-pill px-3"><span class="live-dot me-1" style="width:6px;height:6px;"></span>Buka</span>',
                                'perbaikan' => '<span class="badge bg-warning-subtle text-warning-emphasis rounded-pill px-3">&bull; Perbaikan</span>',
                                default => '<span class="badge bg-secondary-subtle text-secondary rounded-pill px-3">&bull; Tutup</span>',
                            };
                            ?>
                            <div class="col-md-6 col-xl-4 anim-reveal" style="animation-delay: <?= 0.26 + ($idx * 0.05) ?>s;">
                                <div class="clean-card p-3 p-md-4 h-100 d-flex flex-column justify-content-between">
                                    <div>
                                        <div class="d-flex justify-content-between align-items-center mb-2">
                                            <span class="badge bg-success-subtle text-success fw-bold px-2 py-1"><?= htmlspecialchars($lab['kode_lab']) ?></span>
                                            <?= $statusBadge ?>
                                        </div>
                                        <h4 class="h6 fw-bold mb-1 text-dark"><?= htmlspecialchars($lab['nama_lab']) ?></h4>
                                        <p class="text-muted small mb-3"><i class="bi bi-geo-alt me-1 text-success"></i><?= htmlspecialchars($lab['lokasi']) ?></p>
                                    </div>
                                    <div>
                                        <div class="d-flex justify-content-between small mb-1">
                                            <span class="text-muted">Terpakai: <strong class="text-dark"><?= $dipakai ?>/<?= $totalPc ?></strong></span>
                                            <span class="text-success fw-semibold"><?= $tersedia ?> Tersedia</span>
                                        </div>
                                        <div class="progress progress-emerald mb-3">
                                            <div class="progress-bar" style="width: <?= $persenPakai ?>%;"></div>
                                        </div>
                                        <div class="d-flex justify-content-between align-items-center pt-2 border-top small">
                                            <span class="<?= $kendala > 0 ? 'text-warning-emphasis fw-semibold' : 'text-muted' ?>">
                                                Kendala PC: <?= $kendala ?> unit
                                            </span>
                                            <a href="monitoring_pc.php?lab=<?= (int) $lab['id'] ?>" class="text-success fw-semibold text-decoration-none">
                                                Cek PC &rarr;
                                            </a>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </section>

            <!-- TABEL AKTIF & GRAFIK -->
            <section class="row g-4 anim-reveal" style="animation-delay: 0.34s;">
                <div class="col-lg-7">
                    <div class="clean-card p-3 p-md-4 h-100">
                        <div class="d-flex justify-content-between align-items-start mb-3">
                            <div>
                                <h3 class="h6 fw-bold mb-1">Pengguna Sedang Aktif di Laboratorium</h3>
                                <small class="text-muted">Klik Check-Out untuk mengakhiri sesi dan menghitung durasi otomatis</small>
                            </div>
                            <span class="badge bg-success-subtle text-success rounded-pill px-3 py-2 fw-bold">
                                <span class="live-dot me-1" style="width:7px;height:7px;"></span><?= count($daftarAktif) ?> Aktif
                            </span>
                        </div>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead class="table-light small text-uppercase text-muted">
                                    <tr>
                                        <th>Pengguna</th>
                                        <th>Lab &amp; PC</th>
                                        <th>Keperluan</th>
                                        <th>Masuk</th>
                                        <th class="text-end">Aksi</th>
                                    </tr>
                                </thead>
                                <tbody class="small">
                                    <?php if (empty($daftarAktif)): ?>
                                        <tr>
                                            <td colspan="5" class="text-center py-4 text-muted">
                                                Belum ada pengguna yang sedang check-in di laboratorium.
                                            </td>
                                        </tr>
                                    <?php else: ?>
                                        <?php foreach ($daftarAktif as $sesi): ?>
                                            <?php $bolehCheckout = ($kelompokPeran === 'pengelola') || ((int) $sesi['id_pengguna'] === $idPengguna); ?>
                                            <tr>
                                                <td>
                                                    <div class="fw-bold text-dark"><?= htmlspecialchars($sesi['nama_lengkap']) ?></div>
                                                    <div class="text-muted" style="font-size: 0.75rem;">
                                                        <?= htmlspecialchars($sesi['nomor_induk']) ?> &bull;
                                                        <?= strtoupper(htmlspecialchars($sesi['metode_masuk'])) ?>
                                                    </div>
                                                </td>
                                                <td>
                                                    <div class="fw-semibold text-dark"><?= htmlspecialchars($sesi['nama_lab']) ?></div>
                                                    <?php if (!empty($sesi['kode_pc'])): ?>
                                                        <span class="badge bg-success-subtle text-success"><?= htmlspecialchars($sesi['kode_pc']) ?></span>
                                                    <?php else: ?>
                                                        <span class="text-muted" style="font-size: 0.75rem;">Tanpa PC</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td><?= htmlspecialchars($sesi['keperluan']) ?></td>
                                                <td>
                                                    <span class="fw-semibold"><?= htmlspecialchars($sesi['jam_masuk']) ?></span>
                                                    <small class="text-muted d-block">WIB</small>
                                                </td>
                                                <td class="text-end">
                                                    <?php if ($bolehCheckout): ?>
                                                        <form action="proses_checkout.php" method="POST" class="d-inline" onsubmit="return confirm('Akhiri sesi ini dan hitung durasi otomatis?');">
                                                            <input type="hidden" name="id_absensi" value="<?= (int) $sesi['id_absensi'] ?>">
                                                            <button type="submit" class="btn btn-outline-danger btn-sm rounded-3 fw-semibold px-2 py-1 btn-pop">
                                                                Check-Out
                                                            </button>
                                                        </form>
                                                    <?php else: ?>
                                                        <span class="badge bg-light text-muted border">Aktif</span>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <div class="col-lg-5 d-flex flex-column gap-4">
                    <div class="clean-card p-3 p-md-4">
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <div>
                                <h3 class="h6 fw-bold mb-0">Kunjungan Mingguan per Lab</h3>
                                <small class="text-muted">Total sesi 7 hari terakhir</small>
                            </div>
                            <span class="badge bg-success-subtle text-success p-2 rounded-3"><i class="bi bi-bar-chart-fill"></i></span>
                        </div>
                        <div style="height: 185px;">
                            <canvas id="chartKunjunganLab"></canvas>
                        </div>
                    </div>

                    <div class="clean-card p-3 p-md-4">
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <div>
                                <h3 class="h6 fw-bold mb-0">Distribusi Jam Tersibuk</h3>
                                <small class="text-muted">Kepadatan berdasarkan jam masuk</small>
                            </div>
                            <span class="badge bg-success-subtle text-success p-2 rounded-3"><i class="bi bi-graph-up"></i></span>
                        </div>
                        <div style="height: 185px;">
                            <canvas id="chartJamSibuk"></canvas>
                        </div>
                    </div>
                </div>
            </section>
        </main>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>
    <script>
        function toggleSidebar() {
            document.getElementById('sidebarMenu').classList.toggle('show-mobile');
            document.getElementById('mobileBackdrop').classList.toggle('d-none');
        }

        setInterval(() => {
            const now = new Date();
            document.getElementById('liveClock').textContent = now.toLocaleTimeString('id-ID', { hour12: false }) + ' WIB';
        }, 1000);

        document.querySelectorAll('.count-up').forEach((el) => {
            const target = parseInt(el.getAttribute('data-target') || '0', 10);
            const duration = 700;
            const startTime = performance.now();

            function updateCounter(currentTime) {
                const elapsed = currentTime - startTime;
                const progress = Math.min(elapsed / duration, 1);
                const eased = 1 - Math.pow(1 - progress, 3);
                el.textContent = Math.round(eased * target).toLocaleString('id-ID');
                if (progress < 1) {
                    requestAnimationFrame(updateCounter);
                }
            }
            requestAnimationFrame(updateCounter);
        });

        new Chart(document.getElementById('chartKunjunganLab').getContext('2d'), {
            type: 'bar',
            data: {
                labels: <?= json_encode($labelGrafikLab) ?>,
                datasets: [{
                    label: 'Jumlah Sesi',
                    data: <?= json_encode($dataGrafikLab) ?>,
                    backgroundColor: ['#059669', '#0f766e', '#10b981', '#047857'],
                    borderRadius: 8,
                    barThickness: 28
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                animation: { duration: 900, easing: 'easeOutQuart' },
                plugins: { legend: { display: false } },
                scales: {
                    y: { beginAtZero: true, ticks: { precision: 0 }, grid: { color: '#f1f5f9' } },
                    x: { grid: { display: false } }
                }
            }
        });

        const ctxJam = document.getElementById('chartJamSibuk').getContext('2d');
        const gradientJam = ctxJam.createLinearGradient(0, 0, 0, 180);
        gradientJam.addColorStop(0, 'rgba(5, 150, 105, 0.22)');
        gradientJam.addColorStop(1, 'rgba(5, 150, 105, 0.0)');

        new Chart(ctxJam, {
            type: 'line',
            data: {
                labels: <?= json_encode($labelJam) ?>,
                datasets: [{
                    label: 'Pengguna Masuk',
                    data: <?= json_encode($dataJam) ?>,
                    borderColor: '#059669',
                    borderWidth: 2.2,
                    backgroundColor: gradientJam,
                    fill: true,
                    tension: 0.42,
                    pointBackgroundColor: '#059669',
                    pointRadius: 3.5,
                    pointHoverRadius: 5.5
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                animation: { duration: 950, easing: 'easeOutQuart' },
                plugins: { legend: { display: false } },
                scales: {
                    y: { beginAtZero: true, ticks: { precision: 0 }, grid: { color: '#f1f5f9' } },
                    x: { grid: { display: false } }
                }
            }
        });
    </script>
</body>
</html>
