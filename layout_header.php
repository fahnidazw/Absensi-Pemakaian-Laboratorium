
<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/config/koneksi.php';

$pageTitle    = $pageTitle ?? 'SIM-LAB TI UNWAHAS';
$pageHeading  = $pageHeading ?? 'SIM-LAB TI';
$pageSubtitle = $pageSubtitle ?? 'Sistem Informasi Manajemen Laboratorium Teknik Informatika UNWAHAS';

/* DETEKSI MENU AKTIF */
$halamanAktif = basename($_SERVER['PHP_SELF'], '.php');

$daftarMenuAktif = [
    'dashboard'        => 'dashboard',
    'absensi'          => 'absensi',
    'monitoring_pc'    => 'monitoring_pc',
    'jadwal_reservasi' => 'jadwal_reservasi',
    'riwayat'          => 'riwayat',
    'kerusakan'        => 'kerusakan',
    'master_data'      => 'master_data',
];

$activeNav = $daftarMenuAktif[$halamanAktif] ?? ($activeNav ?? '');
$extraStyles = $extraStyles ?? '';

$idPengguna         = (int) ($_SESSION['pengguna_id'] ?? 0);
$nomorIndukPengguna = $_SESSION['nomor_induk'] ?? '-';
$namaPengguna       = $_SESSION['nama_lengkap'] ?? 'Budi Santoso, S.Kom';
$peranAsli          = $_SESSION['peran'] ?? 'petugas';

$kelompokPeran = in_array($peranAsli, ['admin', 'petugas', 'asisten'], true)
    ? 'pengelola'
    : 'pengguna';

$labelPeranTopbar = match ($peranAsli) {
    'admin' => 'Admin',
    'petugas' => 'Petugas / Laboran',
    'asisten' => 'Asisten Lab',
    'dosen' => 'Dosen',
    default => 'Mahasiswa',
};

$labelKelompokPeran = $kelompokPeran === 'pengelola'
    ? 'Petugas / Laboran'
    : ucfirst($peranAsli);

$inisialPengguna = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $namaPengguna), 0, 2) ?: 'BS');

$jmlPendingRes = 0;
if (isset($koneksi) && $koneksi instanceof mysqli) {
    $qResBadge = mysqli_query($koneksi, "SELECT COUNT(*) AS jml FROM reservasi WHERE status_persetujuan = 'menunggu'");
    if ($qResBadge) {
        $jmlPendingRes = (int) (mysqli_fetch_assoc($qResBadge)['jml'] ?? 0);
    }
}

$jmlPendingDmg = 2;
if (isset($koneksi) && $koneksi instanceof mysqli) {
    $qColsDmgLayout = mysqli_query($koneksi, "SHOW COLUMNS FROM laporan_kerusakan");
    if ($qColsDmgLayout) {
        $colsDmgL = [];
        while ($cL = mysqli_fetch_assoc($qColsDmgLayout)) {
            $colsDmgL[] = $cL['Field'];
        }
        $kolStL = in_array('status_perbaikan', $colsDmgL, true)
            ? 'status_perbaikan'
            : (in_array('status_laporan', $colsDmgL, true) ? 'status_laporan' : 'status');

        if (in_array($kolStL, $colsDmgL, true)) {
            $qDmgBadge = mysqli_query($koneksi, "SELECT COUNT(*) AS jml FROM laporan_kerusakan WHERE {$kolStL} != 'selesai'");
            if ($qDmgBadge) {
                $jmlPendingDmg = (int) (mysqli_fetch_assoc($qDmgBadge)['jml'] ?? 0);
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($pageTitle) ?> — SIM-LAB TI UNWAHAS</title>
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
            --sidebar-width: 262px;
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
            padding: 0.66rem 0.92rem;
            border-radius: 0.72rem;
            display: flex;
            align-items: center;
            justify-content: space-between;
            text-decoration: none;
            font-weight: 500;
            font-size: 0.86rem;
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
            background: rgba(255, 255, 255, 0.95);
            backdrop-filter: blur(12px);
            border-bottom: 1px solid #e2e8f0;
            min-height: 74px;
            position: sticky;
            top: 0;
            z-index: 1030;
        }

        .topbar-pill {
            font-size: 0.75rem;
            font-weight: 600;
            border-radius: 999px;
            padding: 0.38rem 0.78rem;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 0.35rem;
            transition: all 0.2s ease;
        }

        .topbar-pill:hover {
            transform: translateY(-1px);
        }

        .topbar-role-badge {
            background: #ecfdf5;
            color: #047857;
            border: 1px solid #a7f3d0;
            border-radius: 999px;
            padding: 0.38rem 0.85rem;
            font-size: 0.75rem;
            font-weight: 700;
            display: inline-flex;
            align-items: center;
            gap: 0.4rem;
        }

        .clean-card {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 1.1rem;
            box-shadow: 0 6px 20px -12px rgba(15, 23, 42, 0.08);
        }

        @media print {
            .sidebar-wrapper, .topbar, .no-print, .ambient-bg { display: none !important; }
            .main-wrapper { margin-left: 0 !important; }
            body { background: #ffffff !important; }
            .clean-card { box-shadow: none !important; border: 1px solid #cbd5e1 !important; }
        }

        <?= $extraStyles ?>
    </style>
</head>
<body>

    <div class="ambient-bg">
        <div class="blob blob-1"></div>
        <div class="blob blob-2"></div>
    </div>

    <div id="mobileBackdrop" class="position-fixed top-0 start-0 w-100 h-100 bg-dark bg-opacity-50 d-none" style="z-index: 1035;" onclick="toggleSidebar()"></div>

    <aside id="sidebarMenu" class="sidebar-wrapper p-3 no-print">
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
                    <small class="text-uppercase text-secondary fw-bold d-block px-2 pt-1" style="font-size: 0.62rem; letter-spacing: 0.06em;">Sesi Aktif</small>
                    <div class="d-flex align-items-center gap-2 p-2">
                        <div class="rounded-circle text-white fw-bold d-flex align-items-center justify-content-center flex-shrink-0" style="width: 36px; height: 36px; font-size: 0.82rem; background: linear-gradient(135deg, #059669, #0f766e);">
                            <?= htmlspecialchars($inisialPengguna) ?>
                        </div>
                        <div class="overflow-hidden">
                            <div class="text-white fw-semibold text-truncate" style="font-size: 0.83rem;"><?= htmlspecialchars($namaPengguna) ?></div>
                            <small class="text-secondary d-block text-truncate" style="font-size: 0.7rem;">
                                <?= htmlspecialchars($labelKelompokPeran) ?>
                            </small>
                        </div>
                    </div>
                </div>

                <nav class="flex-grow-1">
                    <a href="index.php" class="nav-sidebar-link <?= $activeNav === 'dashboard' ? 'active' : '' ?>">
                        <span><i class="bi bi-grid-1x2-fill me-2"></i> Dashboard Utama</span>
                    </a>

                    <a href="absensi.php" class="nav-sidebar-link <?= $activeNav === 'absensi' ? 'active' : '' ?>">
                        <span><i class="bi bi-qr-code-scan me-2"></i> Absensi Check-In/Out</span>
                    </a>

                    <a href="monitoring_pc.php" class="nav-sidebar-link <?= $activeNav === 'monitoring_pc' ? 'active' : '' ?>">
                        <span><i class="bi bi-pc-display me-2"></i> Monitoring Komputer</span>
                    </a>

                    <a href="jadwal_reservasi.php" class="nav-sidebar-link <?= $activeNav === 'jadwal_reservasi' ? 'active' : '' ?>">
                        <span><i class="bi bi-calendar-check me-2"></i> Jadwal &amp; Reservasi</span>
                        <?php if ($kelompokPeran === 'pengelola' && $jmlPendingRes > 0 && $activeNav !== 'jadwal_reservasi'): ?>
                            <span class="badge rounded-pill bg-warning text-dark" style="font-size: 0.68rem;"><?= $jmlPendingRes ?></span>
                        <?php endif; ?>
                    </a>

                    <a href="riwayat.php" class="nav-sidebar-link <?= $activeNav === 'riwayat' ? 'active' : '' ?>">
                        <span><i class="bi bi-file-earmark-bar-graph me-2"></i> Riwayat &amp; Laporan</span>
                    </a>

                    <a href="kerusakan.php" class="nav-sidebar-link gear-spin-hover <?= $activeNav === 'kerusakan' ? 'active' : '' ?>">
                        <span><i class="bi bi-tools me-2"></i> Maintenance Fasilitas</span>
                        <?php if ($jmlPendingDmg > 0): ?>
                            <span class="badge rounded-pill bg-danger" style="font-size: 0.68rem;"><?= $jmlPendingDmg ?></span>
                        <?php endif; ?>
                    </a>

                    <?php if ($kelompokPeran === 'pengelola'): ?>
                        <a href="master_data.php" class="nav-sidebar-link <?= $activeNav === 'master_data' ? 'active' : '' ?>">
                            <span><i class="bi bi-database-fill-gear me-2"></i> Master Lab &amp; Pengguna</span>
                        </a>
                    <?php endif; ?>
                </nav>
            </div>

            <div class="pt-3 mt-3 border-top border-secondary border-opacity-25 d-flex flex-column gap-2">
                <a href="index.php" class="btn btn-outline-light btn-sm rounded-3 text-start opacity-85" style="font-size: 0.8rem;">
                    <i class="bi bi-display me-2"></i> Mode Display Pintu Lab
                </a>

                <a href="master_data.php#sql-db" class="btn btn-dark btn-sm rounded-3 text-start border border-secondary border-opacity-25 text-light opacity-85" style="font-size: 0.8rem;">
                    <i class="bi bi-code-slash me-2 text-info"></i> SQL &amp; PHP (db_absensi_lab)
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
                    <h1 class="h5 fw-bold mb-0 text-dark" style="font-size: 1.08rem;"><?= htmlspecialchars($pageHeading) ?></h1>
                    <small class="text-muted d-none d-sm-block" style="font-size: 0.76rem;"><?= htmlspecialchars($pageSubtitle) ?></small>
                </div>
            </div>

            <div class="d-flex flex-wrap align-items-center gap-2">
                <span class="topbar-pill bg-success-subtle text-success border border-success-subtle">
                    <span class="live-dot"></span>
                    <span id="liveClock"><?= date('H:i:s') ?> WIB</span>
                </span>

                <a href="<?= $idPengguna > 0 ? 'logout.php' : 'login.php' ?>" class="topbar-pill bg-white text-dark border">
                    <i class="bi bi-box-arrow-in-right"></i>
                    <span><?= $idPengguna > 0 ? 'Keluar' : 'Login' ?></span>
                </a>

                <a href="master_data.php#sql-db" class="topbar-pill bg-primary-subtle text-primary border border-primary-subtle d-none d-md-inline-flex">
                    <i class="bi bi-database"></i>
                    <span>SQL/PHP</span>
                </a>

                <span class="topbar-role-badge">
                    <i class="bi bi-shield-check"></i>
                    <span>Peran: <?= htmlspecialchars($labelPeranTopbar) ?></span>
                </span>
            </div>
        </header>

        <main class="p-3 p-lg-4 flex-grow-1">
