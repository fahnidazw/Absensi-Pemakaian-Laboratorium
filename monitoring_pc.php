<?php
session_start();
require_once __DIR__ . '/config/koneksi.php';

if (empty($_SESSION['pengguna_id'])) {
    $_SESSION['flash_error'] = 'Silakan login terlebih dahulu untuk mengakses Monitoring Komputer.';
    header('Location: login.php');
    exit;
}

$idPengguna   = (int) $_SESSION['pengguna_id'];
$namaPengguna = $_SESSION['nama_lengkap'] ?? 'Budi Santoso, S.Kom';
$peranAsli    = $_SESSION['peran'] ?? 'petugas';
$kelompokPeran = in_array($peranAsli, ['admin', 'petugas', 'asisten'], true) ? 'pengelola' : 'pengguna';

$labelPeranTopbar = match ($peranAsli) {
    'admin' => 'Admin',
    'petugas' => 'Petugas / Laboran',
    'asisten' => 'Asisten Lab',
    'dosen' => 'Dosen',
    default => 'Mahasiswa',
};
$labelKelompokPeran = $kelompokPeran === 'pengelola' ? 'Petugas / Laboran' : ucfirst($peranAsli);
$inisialPengguna    = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $namaPengguna), 0, 2) ?: 'BS');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['aksi'] ?? '') === 'ubah_status_pc') {
    $labRedirect = (int) ($_POST['lab_id'] ?? 0);

    if ($kelompokPeran !== 'pengelola') {
        $_SESSION['flash_error'] = 'Hanya Pengelola Lab yang dapat mengubah status operasional unit komputer.';
        header('Location: monitoring_pc.php' . ($labRedirect > 0 ? '?lab=' . $labRedirect : ''));
        exit;
    }

    $idPcTarget = (int) ($_POST['id_pc'] ?? 0);
    $statusBaru = $_POST['status_pc'] ?? '';
    $statusDiizinkan = ['tersedia', 'perbaikan', 'rusak'];

    if ($idPcTarget <= 0 || !in_array($statusBaru, $statusDiizinkan, true)) {
        $_SESSION['flash_error'] = 'Data unit komputer atau status baru tidak valid.';
        header('Location: monitoring_pc.php' . ($labRedirect > 0 ? '?lab=' . $labRedirect : ''));
        exit;
    }

    $stmtCek = mysqli_prepare(
        $koneksi,
        "SELECT k.id, k.kode_pc, k.status_pc, l.kode_lab,
                (SELECT COUNT(*) FROM absensi a WHERE a.id_komputer = k.id AND a.status_sesi = 'aktif') AS sesi_aktif
         FROM komputer k
         JOIN laboratorium l ON k.id_lab = l.id
         WHERE k.id = ? LIMIT 1"
    );
    mysqli_stmt_bind_param($stmtCek, 'i', $idPcTarget);
    mysqli_stmt_execute($stmtCek);
    $dataPcTarget = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtCek));
    mysqli_stmt_close($stmtCek);

    if (!$dataPcTarget) {
        $_SESSION['flash_error'] = 'Unit komputer tidak ditemukan.';
    } elseif ((int) $dataPcTarget['sesi_aktif'] > 0) {
        $_SESSION['flash_error'] = 'Unit ' . $dataPcTarget['kode_pc'] . ' sedang dipakai pada sesi aktif. Lakukan Check-Out terlebih dahulu.';
    } else {
        $stmtUpd = mysqli_prepare($koneksi, "UPDATE komputer SET status_pc = ? WHERE id = ?");
        mysqli_stmt_bind_param($stmtUpd, 'si', $statusBaru, $idPcTarget);
        if (mysqli_stmt_execute($stmtUpd)) {
            $ketLog = 'Ubah status ' . $dataPcTarget['kode_pc'] . ' (' . $dataPcTarget['kode_lab'] . ') menjadi ' . $statusBaru;
            $stmtLog = mysqli_prepare($koneksi, "INSERT INTO log_aktivitas (id_pelaku, aksi, nama_entitas, id_entitas, keterangan) VALUES (?, 'UPDATE_STATUS_PC', 'komputer', ?, ?)");
            if ($stmtLog) {
                $idStr = (string) $idPcTarget;
                mysqli_stmt_bind_param($stmtLog, 'iss', $idPengguna, $idStr, $ketLog);
                mysqli_stmt_execute($stmtLog);
                mysqli_stmt_close($stmtLog);
            }
            $_SESSION['flash_success'] = 'Status ' . $dataPcTarget['kode_pc'] . ' berhasil diubah menjadi ' . strtoupper($statusBaru) . '.';
        } else {
            $_SESSION['flash_error'] = 'Gagal memperbarui status komputer.';
        }
        mysqli_stmt_close($stmtUpd);
    }

    header('Location: monitoring_pc.php' . ($labRedirect > 0 ? '?lab=' . $labRedirect : ''));
    exit;
}

$flashSukses = $_SESSION['flash_success'] ?? '';
$flashError = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

$qLab = mysqli_query($koneksi, "SELECT id, kode_lab, nama_lab, lokasi, kapasitas FROM laboratorium ORDER BY id ASC");
$daftarLab = [];
if ($qLab) {
    while ($row = mysqli_fetch_assoc($qLab)) {
        $daftarLab[] = $row;
    }
}

$labDipilihId = isset($_GET['lab']) ? (int) $_GET['lab'] : 0;
if ($labDipilihId <= 0 && !empty($daftarLab)) {
    $labDipilihId = (int) $daftarLab[0]['id'];
}

$labAktifInfo = null;
foreach ($daftarLab as $labItem) {
    if ((int) $labItem['id'] === $labDipilihId) {
        $labAktifInfo = $labItem;
        break;
    }
}
if ($labAktifInfo === null && !empty($daftarLab)) {
    $labAktifInfo = $daftarLab[0];
    $labDipilihId = (int) $labAktifInfo['id'];
}

$sqlPcLab = "
    SELECT k.id, k.id_lab, k.kode_pc, k.spesifikasi, k.status_pc,
           a.id AS id_absensi_aktif, p.nama_lengkap AS pengguna_aktif, p.nomor_induk AS nim_aktif,
           a.keperluan AS keperluan_aktif, DATE_FORMAT(a.waktu_masuk, '%H:%i') AS jam_masuk_aktif
    FROM komputer k
    LEFT JOIN absensi a ON a.id_komputer = k.id AND a.status_sesi = 'aktif'
    LEFT JOIN pengguna p ON a.id_pengguna = p.id
    WHERE k.id_lab = ?
    ORDER BY k.kode_pc ASC, k.id ASC
";
$stmtPc = mysqli_prepare($koneksi, $sqlPcLab);
mysqli_stmt_bind_param($stmtPc, 'i', $labDipilihId);
mysqli_stmt_execute($stmtPc);
$resPc = mysqli_stmt_get_result($stmtPc);

$daftarPcLab = [];
$countTersedia = 0;
$countDigunakan = 0;
$countPerbaikan = 0;
$countRusak = 0;

while ($row = mysqli_fetch_assoc($resPc)) {
    $statusEfektif = (!empty($row['id_absensi_aktif'])) ? 'dipakai' : $row['status_pc'];
    $row['status_efektif'] = $statusEfektif;
    $daftarPcLab[] = $row;
    if ($statusEfektif === 'tersedia') $countTersedia++;
    elseif ($statusEfektif === 'dipakai') $countDigunakan++;
    elseif ($statusEfektif === 'perbaikan') $countPerbaikan++;
    else $countRusak++;
}
mysqli_stmt_close($stmtPc);

$qPendingRes = mysqli_query($koneksi, "SELECT COUNT(*) AS jml FROM reservasi WHERE status_persetujuan = 'menunggu'");
$jmlPendingRes = $qPendingRes ? (int) (mysqli_fetch_assoc($qPendingRes)['jml'] ?? 0) : 0;
$jmlPendingDmg = 2;
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Monitoring Komputer — SIM-LAB TI UNWAHAS</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root { --emerald-main: #059669; --emerald-glow: #10b981; --teal-soft: #0f766e; --sidebar-width: 262px; }
        body { font-family: 'Plus Jakarta Sans', sans-serif; background-color: #f3f6f4; color: #1e293b; overflow-x: hidden; }
        .ambient-bg { position: fixed; inset: 0; z-index: -1; pointer-events: none; background: linear-gradient(160deg, #f2f7f4 0%, #f7f9f8 55%, #eef4f6 100%); }
        @keyframes cardReveal { from { opacity: 0; transform: translateY(12px); } to { opacity: 1; transform: translateY(0); } }
        @keyframes livePulse { 0% { box-shadow: 0 0 0 0 rgba(16,185,129,.45); } 70% { box-shadow: 0 0 0 7px rgba(16,185,129,0); } 100% { box-shadow: 0 0 0 0 rgba(16,185,129,0); } }
        @keyframes floatGentle { 0%, 100% { transform: translateY(0); } 50% { transform: translateY(-4px); } }
        @keyframes spinSlow { from { transform: rotate(0); } to { transform: rotate(360deg); } }
        .anim-reveal { animation: cardReveal 0.45s cubic-bezier(0.22, 1, 0.36, 1) both; }
        .live-dot { width: 8px; height: 8px; border-radius: 50%; background: var(--emerald-glow); display: inline-block; animation: livePulse 2s infinite; }
        .float-slow { animation: floatGentle 4.2s ease-in-out infinite; }
        .gear-spin-hover:hover i { display: inline-block; animation: spinSlow 2.6s linear infinite; }

        .sidebar-wrapper { width: var(--sidebar-width); background: linear-gradient(180deg, #09171c 0%, #0d2026 60%, #092522 100%); color: #cbd5e1; min-height: 100vh; position: fixed; top: 0; left: 0; z-index: 1040; display: flex; flex-direction: column; overflow: hidden; border-right: 1px solid rgba(52,211,153,.14); transition: transform .32s cubic-bezier(.22,1,.36,1); }
        .sidebar-pattern-bg { position: absolute; inset: -24px; z-index: 0; pointer-events: none; background-image: radial-gradient(rgba(52,211,153,.15) 1.25px, transparent 1.25px), linear-gradient(to right, rgba(255,255,255,.03) 1px, transparent 1px), linear-gradient(to bottom, rgba(255,255,255,.03) 1px, transparent 1px); background-size: 24px 24px, 48px 48px, 48px 48px; opacity: .78; }
        .sidebar-content { position: relative; z-index: 1; display: flex; flex-direction: column; justify-content: space-between; height: 100%; }
        .nav-sidebar-link { color: #94a3b8; padding: .66rem .92rem; border-radius: .72rem; display: flex; align-items: center; justify-content: space-between; text-decoration: none; font-weight: 500; font-size: .86rem; transition: all .22s ease; margin-bottom: .22rem; }
        .nav-sidebar-link:hover { background: rgba(255,255,255,.06); color: #f1f5f9; transform: translateX(4px); }
        .nav-sidebar-link.active { background: linear-gradient(90deg, #047857 0%, #0f766e 100%); color: #fff; font-weight: 600; box-shadow: 0 6px 16px -4px rgba(4,120,87,.45); }
        .profile-box-dark { background: rgba(255,255,255,.045); border: 1px solid rgba(255,255,255,.08); }

        .main-wrapper { margin-left: var(--sidebar-width); min-height: 100vh; display: flex; flex-direction: column; }
        @media (max-width: 991.98px) { .sidebar-wrapper { transform: translateX(-100%); } .sidebar-wrapper.show-mobile { transform: translateX(0); } .main-wrapper { margin-left: 0; } }

        .topbar { background: rgba(255,255,255,.95); backdrop-filter: blur(12px); border-bottom: 1px solid #e2e8f0; min-height: 74px; position: sticky; top: 0; z-index: 1030; }
        .topbar-pill { font-size: .75rem; font-weight: 600; border-radius: 999px; padding: .38rem .78rem; text-decoration: none; display: inline-flex; align-items: center; gap: .35rem; }
        .topbar-role-badge { background: #ecfdf5; color: #047857; border: 1px solid #a7f3d0; border-radius: 999px; padding: .38rem .85rem; font-size: .75rem; font-weight: 700; display: inline-flex; align-items: center; gap: .4rem; }

        .clean-card { background: #fff; border: 1px solid #e2e8f0; border-radius: 1.1rem; box-shadow: 0 6px 20px -12px rgba(15,23,42,.08); }
        .lab-tab-btn { background: #f8fafc; color: #334155; border: 1px solid #e2e8f0; border-radius: .72rem; padding: .5rem .95rem; font-size: .84rem; font-weight: 600; text-decoration: none; transition: all .2s ease; }
        .lab-tab-btn:hover { background: #ecfdf5; color: #047857; border-color: #a7f3d0; }
        .lab-tab-btn.active { background: linear-gradient(90deg, #059669 0%, #0f766e 100%); color: #fff; border-color: transparent; box-shadow: 0 6px 14px -4px rgba(5,150,105,.38); }
        .pc-card { background: #fff; border: 1px solid #e2e8f0; border-radius: 1rem; padding: 1.05rem; cursor: pointer; transition: all .22s ease; }
        .pc-card:hover { transform: translateY(-3px); box-shadow: 0 12px 22px -12px rgba(15,23,42,.14); }
        .pc-card.status-tersedia { border-color: #bbf7d0; background: linear-gradient(180deg, #fff 0%, #f8fdf9 100%); }
        .pc-card.status-dipakai { border-color: #bfdbfe; background: linear-gradient(180deg, #fff 0%, #f5f9ff 100%); }
        .pc-card.status-perbaikan { border-color: #fde68a; background: linear-gradient(180deg, #fff 0%, #fffdf5 100%); }
        .pc-card.status-rusak { border-color: #fecaca; background: linear-gradient(180deg, #fff 0%, #fff8f8 100%); }
    </style>
</head>
<body>
    <div class="ambient-bg"></div>
    <div id="mobileBackdrop" class="position-fixed top-0 start-0 w-100 h-100 bg-dark bg-opacity-50 d-none" style="z-index: 1035;" onclick="toggleSidebar()"></div>

    <aside id="sidebarMenu" class="sidebar-wrapper p-3">
        <div class="sidebar-pattern-bg"></div>
        <div class="sidebar-content">
            <div>
                <div class="d-flex align-items-center gap-3 px-2 py-2 mb-3">
                    <div class="rounded-3 d-flex align-items-center justify-content-center text-white fw-bold shadow-sm float-slow" style="width: 40px; height: 40px; background: linear-gradient(135deg, #059669, #0f766e);"><i class="bi bi-cpu-fill fs-5"></i></div>
                    <div>
                        <div class="d-flex align-items-center gap-2"><span class="fw-bold text-white fs-6">SIM-LAB TI</span><span class="badge text-white border border-success border-opacity-40" style="font-size: .63rem; background: rgba(16,185,129,.28);">v2.0</span></div>
                        <small class="text-secondary d-block" style="font-size: .7rem;">Teknik Informatika UNWAHAS</small>
                    </div>
                </div>

                <div class="profile-box-dark p-2 rounded-3 mb-3">
                    <small class="text-uppercase text-secondary fw-bold d-block px-2 pt-1" style="font-size: .62rem; letter-spacing: .06em;">Sesi Aktif</small>
                    <div class="d-flex align-items-center gap-2 p-2">
                        <div class="rounded-circle text-white fw-bold d-flex align-items-center justify-content-center flex-shrink-0" style="width: 36px; height: 36px; font-size: .82rem; background: linear-gradient(135deg, #059669, #0f766e);"><?= htmlspecialchars($inisialPengguna) ?></div>
                        <div class="overflow-hidden">
                            <div class="text-white fw-semibold text-truncate" style="font-size: .83rem;"><?= htmlspecialchars($namaPengguna) ?></div>
                            <small class="text-secondary d-block text-truncate" style="font-size: .7rem;"><?= htmlspecialchars($labelKelompokPeran) ?></small>
                        </div>
                    </div>
                </div>

                <nav class="flex-grow-1">
                    <a href="dashboard.php" class="nav-sidebar-link"><span><i class="bi bi-grid-1x2-fill me-2"></i> Dashboard Utama</span></a>
                    <a href="absensi.php" class="nav-sidebar-link"><span><i class="bi bi-qr-code-scan me-2"></i> Absensi Check-In/Out</span></a>
                    <a href="monitoring_pc.php" class="nav-sidebar-link active"><span><i class="bi bi-pc-display me-2"></i> Monitoring Komputer</span></a>
                    <a href="jadwal_reservasi.php" class="nav-sidebar-link">
                        <span><i class="bi bi-calendar-check me-2"></i> Jadwal &amp; Reservasi</span>
                        <?php if ($kelompokPeran === 'pengelola' && $jmlPendingRes > 0): ?><span class="badge rounded-pill bg-warning text-dark" style="font-size: .68rem;"><?= $jmlPendingRes ?></span><?php endif; ?>
                    </a>
                    <a href="riwayat.php" class="nav-sidebar-link"><span><i class="bi bi-file-earmark-bar-graph me-2"></i> Riwayat &amp; Laporan</span></a>
                    <a href="kerusakan.php" class="nav-sidebar-link gear-spin-hover">
                        <span><i class="bi bi-tools me-2"></i> Maintenance Fasilitas</span>
                        <span class="badge rounded-pill bg-danger" style="font-size: .68rem;"><?= $jmlPendingDmg ?></span>
                    </a>
                    <?php if ($kelompokPeran === 'pengelola'): ?>
                        <a href="master_data.php" class="nav-sidebar-link"><span><i class="bi bi-database-fill-gear me-2"></i> Master Lab &amp; Pengguna</span></a>
                    <?php endif; ?>
                </nav>
            </div>

            <div class="pt-3 mt-3 border-top border-secondary border-opacity-25 d-flex flex-column gap-2">
                <a href="index.php" class="btn btn-outline-light btn-sm rounded-3 text-start opacity-85" style="font-size: .8rem;"><i class="bi bi-display me-2"></i> Mode Display Pintu Lab</a>
                <a href="master_data.php#sql-db" class="btn btn-dark btn-sm rounded-3 text-start border border-secondary border-opacity-25 text-light opacity-85" style="font-size: .8rem;"><i class="bi bi-code-slash me-2 text-info"></i> SQL &amp; PHP (db_absensi_lab)</a>
            </div>
        </div>
    </aside>

    <div class="main-wrapper">
        <header class="topbar px-3 px-lg-4 py-2 d-flex flex-wrap align-items-center justify-content-between gap-2">
            <div class="d-flex align-items-center gap-2">
                <button class="btn btn-light border d-lg-none rounded-3" onclick="toggleSidebar()"><i class="bi bi-list fs-5"></i></button>
                <div>
                    <h1 class="h5 fw-bold mb-0 text-dark" style="font-size: 1.08rem;">Monitoring Komputer</h1>
                    <small class="text-muted d-none d-sm-block" style="font-size: .76rem;">Pemantauan status real-time unit komputer di setiap laboratorium</small>
                </div>
            </div>
            <div class="d-flex flex-wrap align-items-center gap-2">
                <span class="topbar-pill bg-success-subtle text-success border border-success-subtle"><span class="live-dot"></span><span id="liveClock"><?= date('H:i:s') ?> WIB</span></span>
                <a href="logout.php" class="topbar-pill bg-white text-dark border"><i class="bi bi-box-arrow-in-right"></i><span>Keluar</span></a>
                <a href="master_data.php#sql-db" class="topbar-pill bg-primary-subtle text-primary border border-primary-subtle d-none d-md-inline-flex"><i class="bi bi-database"></i><span>SQL/PHP</span></a>
                <span class="topbar-role-badge"><i class="bi bi-shield-check"></i><span>Peran: <?= htmlspecialchars($labelPeranTopbar) ?></span></span>
            </div>
        </header>

        <main class="p-3 p-lg-4 flex-grow-1">
            <?php if ($flashSukses !== ''): ?>
                <div class="alert alert-success alert-dismissible fade show rounded-3 anim-reveal mb-3" role="alert"><i class="bi bi-check-circle-fill me-1"></i> <?= htmlspecialchars($flashSukses) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
            <?php endif; ?>
            <?php if ($flashError !== ''): ?>
                <div class="alert alert-danger alert-dismissible fade show rounded-3 anim-reveal mb-3" role="alert"><i class="bi bi-exclamation-triangle-fill me-1"></i> <?= htmlspecialchars($flashError) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
            <?php endif; ?>

            <section class="clean-card p-3 p-md-4 mb-4 anim-reveal">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
                    <div class="d-flex flex-wrap gap-2">
                        <?php foreach ($daftarLab as $lab): ?>
                            <a href="monitoring_pc.php?lab=<?= (int) $lab['id'] ?>" class="lab-tab-btn <?= ((int) $lab['id'] === $labDipilihId) ? 'active' : '' ?>"><?= htmlspecialchars($lab['nama_lab']) ?></a>
                        <?php endforeach; ?>
                    </div>

                    <div class="d-flex flex-wrap gap-2 small">
                        <span class="badge bg-success-subtle text-success border border-success-subtle rounded-pill px-3 py-2">&bull; Tersedia (<?= $countTersedia ?>)</span>
                        <span class="badge bg-primary-subtle text-primary border border-primary-subtle rounded-pill px-3 py-2">&bull; Digunakan (<?= $countDigunakan ?>)</span>
                        <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle rounded-pill px-3 py-2">&bull; Perbaikan (<?= $countPerbaikan ?>)</span>
                        <span class="badge bg-danger-subtle text-danger border border-danger-subtle rounded-pill px-3 py-2">&bull; Rusak (<?= $countRusak ?>)</span>
                    </div>
                </div>
            </section>

            <section class="clean-card p-4 anim-reveal" style="animation-delay: .06s;">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
                    <div>
                        <h2 class="h5 fw-bold text-dark mb-1">Denah Unit Komputer &mdash; <?= htmlspecialchars($labAktifInfo['nama_lab'] ?? 'Laboratorium') ?></h2>
                        <small class="text-muted">Klik kartu PC untuk melihat spesifikasi perangkat<?= $kelompokPeran === 'pengelola' ? ' atau mengubah status operasional' : ' dan status pemakaian aktif' ?></small>
                    </div>
                    <div class="d-flex align-items-center gap-2">
                        <input type="text" id="cariPcInput" class="form-control form-control-sm rounded-3" style="width: 190px;" placeholder="Cari PC / pengguna..." onkeyup="filterPc()">
                        <span class="badge bg-light text-secondary border px-3 py-2 rounded-3 fw-semibold"><i class="bi bi-easel2 me-1 text-success"></i> Meja Dosen / Papan Tulis</span>
                    </div>
                </div>

                <?php if (empty($daftarPcLab)): ?>
                    <div class="text-center py-5 text-muted"><i class="bi bi-pc-display fs-2 d-block mb-2"></i>Belum ada unit komputer terdaftar pada laboratorium ini.</div>
                <?php else: ?>
                    <div class="row g-3" id="gridDaftarPc">
                        <?php foreach ($daftarPcLab as $pc): ?>
                            <?php
                            $st = $pc['status_efektif'];
                            if ($st === 'tersedia') { $badgeClass = 'bg-success text-white'; $badgeText = 'Tersedia'; $iconColor = 'text-success'; $subText = 'Siap Digunakan'; }
                            elseif ($st === 'dipakai') { $badgeClass = 'bg-primary text-white'; $badgeText = 'Digunakan'; $iconColor = 'text-primary'; $subText = $pc['pengguna_aktif'] ?: 'Sedang Digunakan'; }
                            elseif ($st === 'perbaikan') { $badgeClass = 'bg-warning text-dark'; $badgeText = 'Perbaikan'; $iconColor = 'text-warning'; $subText = 'Dalam Perbaikan'; }
                            else { $badgeClass = 'bg-danger text-white'; $badgeText = 'Rusak'; $iconColor = 'text-danger'; $subText = 'Perlu Penanganan'; }
                            $searchAttr = strtolower($pc['kode_pc'] . ' ' . $subText . ' ' . ($pc['spesifikasi'] ?? ''));
                            ?>
                            <div class="col-sm-6 col-md-4 col-xl-3 pc-grid-item" data-search="<?= htmlspecialchars($searchAttr) ?>">
                                <div class="pc-card status-<?= htmlspecialchars($st) ?> h-100 d-flex flex-column justify-content-between"
                                     onclick='bukaDetailPc(<?= json_encode([
                                         'id' => (int) $pc['id'],
                                         'kode_pc' => $pc['kode_pc'],
                                         'spesifikasi' => $pc['spesifikasi'] ?: 'Spesifikasi standar lab TI',
                                         'status_efektif' => $st,
                                         'badge_text' => $badgeText,
                                         'pengguna_aktif' => $pc['pengguna_aktif'] ?? '',
                                         'nim_aktif' => $pc['nim_aktif'] ?? '',
                                         'keperluan_aktif' => $pc['keperluan_aktif'] ?? '',
                                         'jam_masuk_aktif' => $pc['jam_masuk_aktif'] ?? '',
                                     ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)'>
                                    <div>
                                        <div class="d-flex justify-content-between align-items-center mb-2">
                                            <div class="d-flex align-items-center gap-2"><i class="bi bi-pc-display fs-5 <?= $iconColor ?>"></i><span class="fw-bold text-dark"><?= htmlspecialchars($pc['kode_pc']) ?></span></div>
                                            <span class="badge <?= $badgeClass ?> rounded-pill px-2.5 py-1" style="font-size: .72rem;"><?= htmlspecialchars($badgeText) ?></span>
                                        </div>
                                        <div class="fw-semibold small text-dark text-truncate mb-1"><?= htmlspecialchars($subText) ?></div>
                                    </div>
                                    <div class="text-muted text-truncate" style="font-size: .76rem;"><?= htmlspecialchars($pc['spesifikasi'] ?: 'Spesifikasi standar lab TI') ?></div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </section>
        </main>
    </div>

    <div class="modal fade" id="modalDetailPc" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content border-0 rounded-4 shadow-lg">
                <div class="modal-header border-bottom">
                    <div>
                        <h5 class="modal-title fw-bold mb-0" id="modalPcJudul">Detail Unit PC</h5>
                        <small class="text-muted"><?= htmlspecialchars($labAktifInfo['nama_lab'] ?? '') ?></small>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body p-4">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <span class="text-muted small fw-semibold">Status Saat Ini</span>
                        <span id="modalPcBadge" class="badge rounded-pill px-3 py-1">-</span>
                    </div>
                    <div class="p-3 rounded-3 bg-light border mb-3">
                        <small class="text-uppercase text-muted fw-bold d-block mb-1" style="font-size: .68rem;">Spesifikasi Perangkat</small>
                        <div id="modalPcSpek" class="small fw-semibold text-dark">-</div>
                    </div>
                    <div id="modalSesiAktifBox" class="p-3 rounded-3 bg-primary-subtle border border-primary-subtle mb-3 d-none">
                        <small class="text-uppercase text-primary fw-bold d-block mb-1" style="font-size: .68rem;">Sedang Digunakan Oleh</small>
                        <div id="modalPcUser" class="fw-bold small text-dark"></div>
                        <div id="modalPcMeta" class="text-muted" style="font-size: .76rem;"></div>
                    </div>
                    <?php if ($kelompokPeran === 'pengelola'): ?>
                        <form action="monitoring_pc.php" method="POST" class="pt-2 border-top">
                            <input type="hidden" name="aksi" value="ubah_status_pc">
                            <input type="hidden" name="lab_id" value="<?= (int) $labDipilihId ?>">
                            <input type="hidden" name="id_pc" id="modalIdPcInput" value="">
                            <label for="modalStatusPcSelect" class="form-label small fw-bold text-dark">Ubah Status Operasional PC</label>
                            <div class="d-flex gap-2">
                                <select name="status_pc" id="modalStatusPcSelect" class="form-select">
                                    <option value="tersedia">Tersedia (Siap Digunakan)</option>
                                    <option value="perbaikan">Perbaikan (Dalam Maintenance)</option>
                                    <option value="rusak">Rusak (Tidak Dapat Digunakan)</option>
                                </select>
                                <button type="submit" id="btnSimpanStatusPc" class="btn btn-success fw-semibold px-3 rounded-3">Simpan</button>
                            </div>
                            <small id="catatanStatusAktif" class="text-danger d-none mt-1" style="font-size: .74rem;">PC sedang dipakai sesi aktif; selesaikan Check-Out sebelum mengubah status.</small>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        const bsModalDetail = new bootstrap.Modal(document.getElementById('modalDetailPc'));
        function toggleSidebar() { document.getElementById('sidebarMenu').classList.toggle('show-mobile'); document.getElementById('mobileBackdrop').classList.toggle('d-none'); }
        function filterPc() {
            const q = (document.getElementById('cariPcInput')?.value || '').toLowerCase().trim();
            document.querySelectorAll('.pc-grid-item').forEach((el) => { el.style.display = (!q || (el.getAttribute('data-search') || '').includes(q)) ? '' : 'none'; });
        }
        function bukaDetailPc(pc) {
            document.getElementById('modalPcJudul').textContent = 'Detail Unit ' + pc.kode_pc;
            document.getElementById('modalPcSpek').textContent = pc.spesifikasi;
            const badge = document.getElementById('modalPcBadge');
            badge.textContent = pc.badge_text;
            badge.className = 'badge rounded-pill px-3 py-1 ' + (pc.status_efektif === 'tersedia' ? 'bg-success text-white' : pc.status_efektif === 'dipakai' ? 'bg-primary text-white' : pc.status_efektif === 'perbaikan' ? 'bg-warning text-dark' : 'bg-danger text-white');
            const sesiBox = document.getElementById('modalSesiAktifBox');
            if (pc.status_efektif === 'dipakai' && pc.pengguna_aktif) {
                sesiBox.classList.remove('d-none');
                document.getElementById('modalPcUser').textContent = pc.pengguna_aktif + (pc.nim_aktif ? ' (' + pc.nim_aktif + ')' : '');
                document.getElementById('modalPcMeta').textContent = 'Keperluan: ' + (pc.keperluan_aktif || '-') + ' • Masuk: ' + (pc.jam_masuk_aktif || '-') + ' WIB';
            } else { sesiBox.classList.add('d-none'); }
            const idInput = document.getElementById('modalIdPcInput');
            const statusSelect = document.getElementById('modalStatusPcSelect');
            const btnSimpan = document.getElementById('btnSimpanStatusPc');
            const catatanAktif = document.getElementById('catatanStatusAktif');
            if (idInput && statusSelect && btnSimpan && catatanAktif) {
                idInput.value = pc.id;
                if (pc.status_efektif === 'dipakai') { statusSelect.disabled = true; btnSimpan.disabled = true; catatanAktif.classList.remove('d-none'); }
                else { statusSelect.disabled = false; btnSimpan.disabled = false; statusSelect.value = ['tersedia','perbaikan','rusak'].includes(pc.status_efektif) ? pc.status_efektif : 'tersedia'; catatanAktif.classList.add('d-none'); }
            }
            bsModalDetail.show();
        }
        setInterval(() => { document.getElementById('liveClock').textContent = new Date().toLocaleTimeString('id-ID', { hour12: false }) + ' WIB'; }, 1000);
    </script>
</body>
</html>
