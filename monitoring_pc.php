<?php
session_start();
require_once __DIR__ . '/config/koneksi.php';

if (empty($_SESSION['pengguna_id'])) {
    $_SESSION['flash_error'] = 'Silakan login terlebih dahulu untuk mengakses Monitoring Komputer.';
    header('Location: login.php');
    exit;
}

if (empty($_SESSION['csrf_monitoring_pc'])) {
    $_SESSION['csrf_monitoring_pc'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_monitoring_pc'];

$idPengguna = (int) $_SESSION['pengguna_id'];
$namaPengguna = $_SESSION['nama_lengkap'] ?? 'Budi Santoso, S.Kom';
$peranAsli = $_SESSION['peran'] ?? 'petugas';
$kelompokPeran = in_array($peranAsli, ['admin', 'petugas', 'asisten'], true) ? 'pengelola' : 'pengguna';

$labelPeranTopbar = match ($peranAsli) {
    'admin' => 'Admin',
    'petugas' => 'Petugas / Laboran',
    'asisten' => 'Asisten Lab',
    'dosen' => 'Dosen',
    default => 'Mahasiswa',
};

$labelKelompokPeran = $kelompokPeran === 'pengelola' ? 'Petugas / Laboran' : ucfirst($peranAsli);
$inisialPengguna = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $namaPengguna), 0, 2) ?: 'BS');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['aksi'] ?? '') === 'ubah_status_pc') {
    $labRedirect = (int) ($_POST['lab_id'] ?? 0);
    $tokenPost = (string) ($_POST['csrf_token'] ?? '');

    if ($tokenPost === '' || !hash_equals($csrfToken, $tokenPost)) {
        $_SESSION['flash_error'] = 'Token keamanan tidak valid. Silakan muat ulang halaman lalu coba lagi.';
        header('Location: monitoring_pc.php' . ($labRedirect > 0 ? '?lab=' . $labRedirect : ''));
        exit;
    }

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
                (SELECT COUNT(*) FROM absensi a
                 WHERE a.id_komputer = k.id AND a.status_sesi = 'aktif') AS sesi_aktif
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

            $stmtLog = mysqli_prepare(
                $koneksi,
                "INSERT INTO log_aktivitas
                (id_pelaku, aksi, nama_entitas, id_entitas, keterangan)
                VALUES (?, 'UPDATE_STATUS_PC', 'komputer', ?, ?)"
            );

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
           a.id AS id_absensi_aktif,
           p.nama_lengkap AS pengguna_aktif,
           p.nomor_induk AS nim_aktif,
           a.keperluan AS keperluan_aktif,
           DATE_FORMAT(a.waktu_masuk, '%H:%i') AS jam_masuk_aktif,
           (SELECT COUNT(*) FROM absensi a2
            WHERE a2.id_komputer = k.id AND DATE(a2.waktu_masuk) = CURDATE()) AS sesi_hari_ini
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
$totalSesiHariIniLab = 0;

while ($row = mysqli_fetch_assoc($resPc)) {
    $statusEfektif = !empty($row['id_absensi_aktif']) ? 'dipakai' : $row['status_pc'];
    $row['status_efektif'] = $statusEfektif;
    $row['sesi_hari_ini'] = (int) ($row['sesi_hari_ini'] ?? 0);
    $totalSesiHariIniLab += $row['sesi_hari_ini'];
    $daftarPcLab[] = $row;

    if ($statusEfektif === 'tersedia') {
        $countTersedia++;
    } elseif ($statusEfektif === 'dipakai') {
        $countDigunakan++;
    } elseif ($statusEfektif === 'perbaikan') {
        $countPerbaikan++;
    } else {
        $countRusak++;
    }
}

mysqli_stmt_close($stmtPc);

$totalUnitLab = count($daftarPcLab);
$persenSiap = $totalUnitLab > 0 ? (int) round(($countTersedia / $totalUnitLab) * 100) : 0;

$qPendingRes = mysqli_query(
    $koneksi,
    "SELECT COUNT(*) AS jml FROM reservasi WHERE status_persetujuan = 'menunggu'"
);
$jmlPendingRes = $qPendingRes ? (int) (mysqli_fetch_assoc($qPendingRes)['jml'] ?? 0) : 0;

$jmlPendingDmg = 0;
$qCekDmg = mysqli_query($koneksi, "SHOW TABLES LIKE 'kerusakan'");
if ($qCekDmg && mysqli_num_rows($qCekDmg) > 0) {
    $qDmg = mysqli_query($koneksi, "SELECT COUNT(*) AS jml FROM kerusakan WHERE status_laporan IN ('menunggu', 'baru', 'diproses')");
    if ($qDmg) {
        $jmlPendingDmg = (int) (mysqli_fetch_assoc($qDmg)['jml'] ?? 0);
    }
}

/* Pengaturan halaman untuk layout utama */
$pageTitle = 'Monitoring Komputer — SIM-LAB TI UNWAHAS';
$pageHeading = 'Monitoring Komputer';
$pageSubtitle = 'Pemantauan status real-time unit komputer di setiap laboratorium';
$activeNav = 'monitoring_pc';

$extraStyles = <<<'CSS'
@keyframes cardReveal {
    from { opacity: 0; transform: translateY(12px); }
    to { opacity: 1; transform: translateY(0); }
}

@keyframes livePulse {
    0% { box-shadow: 0 0 0 0 rgba(16,185,129,.45); }
    70% { box-shadow: 0 0 0 7px rgba(16,185,129,0); }
    100% { box-shadow: 0 0 0 0 rgba(16,185,129,0); }
}

@keyframes floatGentle {
    0%, 100% { transform: translateY(0); }
    50% { transform: translateY(-4px); }
}

@keyframes spinSlow {
    from { transform: rotate(0); }
    to { transform: rotate(360deg); }
}

.anim-reveal {
    animation: cardReveal .45s cubic-bezier(.22,1,.36,1) both;
}

.live-dot {
    width: 8px;
    height: 8px;
    border-radius: 50%;
    background: #10b981;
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

.clean-card {
    background: #fff;
    border: 1px solid #e2e8f0;
    border-radius: 1.1rem;
    box-shadow: 0 6px 20px -12px rgba(15,23,42,.08);
}

.pc-stat-strip {
    background: #ffffff;
    border: 1px solid #e2e8f0;
    border-radius: 1rem;
    padding: 0.9rem 1rem;
    box-shadow: 0 6px 18px -12px rgba(15, 23, 42, 0.09);
    display: flex;
    align-items: center;
    gap: 0.75rem;
    height: 100%;
}

.pc-stat-icon {
    width: 40px;
    height: 40px;
    border-radius: 0.78rem;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 1.05rem;
    flex-shrink: 0;
}

.lab-tab-btn {
    background: #f8fafc;
    color: #334155;
    border: 1px solid #e2e8f0;
    border-radius: .72rem;
    padding: .5rem .95rem;
    font-size: .84rem;
    font-weight: 600;
    text-decoration: none;
    transition: all .2s ease;
}

.lab-tab-btn:hover {
    background: #ecfdf5;
    color: #047857;
    border-color: #a7f3d0;
}

.lab-tab-btn.active {
    background: linear-gradient(90deg, #059669 0%, #0f766e 100%);
    color: #fff;
    border-color: transparent;
    box-shadow: 0 6px 14px -4px rgba(5,150,105,.38);
}

.filter-pill-btn {
    border: 1px solid #e2e8f0;
    background: #f8fafc;
    color: #475569;
    border-radius: 999px;
    padding: 0.32rem 0.78rem;
    font-size: 0.75rem;
    font-weight: 600;
    cursor: pointer;
    transition: all 0.15s ease;
}

.filter-pill-btn:hover {
    border-color: #a7f3d0;
    background: #ecfdf5;
    color: #047857;
}

.filter-pill-btn.active {
    background: #064e3b;
    color: #ffffff;
    border-color: #064e3b;
}

.pc-card {
    background: #fff;
    border: 1px solid #e2e8f0;
    border-radius: 1rem;
    padding: 1.05rem;
    cursor: pointer;
    transition: all .22s ease;
    text-align: left;
    width: 100%;
}

.pc-card:hover {
    transform: translateY(-3px);
    box-shadow: 0 12px 22px -12px rgba(15,23,42,.14);
}

.pc-card.status-tersedia {
    border-color: #bbf7d0;
    background: linear-gradient(180deg, #fff 0%, #f8fdf9 100%);
}

.pc-card.status-dipakai {
    border-color: #bfdbfe;
    background: linear-gradient(180deg, #fff 0%, #f5f9ff 100%);
}

.pc-card.status-perbaikan {
    border-color: #fde68a;
    background: linear-gradient(180deg, #fff 0%, #fffdf5 100%);
}

.pc-card.status-rusak {
    border-color: #fecaca;
    background: linear-gradient(180deg, #fff 0%, #fff8f8 100%);
}

.sesi-badge {
    font-size: 0.68rem;
    font-weight: 600;
    color: #475569;
    background: #f1f5f9;
    border: 1px solid #e2e8f0;
    border-radius: 999px;
    padding: 0.14rem 0.5rem;
}

/* Modal Detail PC Mandiri */
#pcModalOverlay {
    position: fixed;
    inset: 0;
    z-index: 99999;
    background: rgba(15, 23, 42, 0.56);
    backdrop-filter: blur(2px);
    display: none;
    align-items: center;
    justify-content: center;
    padding: 1rem;
}

#pcModalOverlay.is-open {
    display: flex !important;
}

#pcModalCard {
    width: 100%;
    max-width: 470px;
    background: #ffffff;
    border-radius: 1.15rem;
    overflow: hidden;
    box-shadow: 0 24px 60px rgba(15, 23, 42, 0.32);
    border: 1px solid #e2e8f0;
}

#pcModalHeader {
    background: linear-gradient(120deg, #064e3b 0%, #0f766e 100%);
    color: #ffffff;
    padding: 1rem 1.25rem;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.75rem;
}

#pcModalClose {
    width: 32px;
    height: 32px;
    border-radius: 999px;
    border: 1px solid rgba(255, 255, 255, 0.35);
    background: rgba(255, 255, 255, 0.16);
    color: #ffffff;
    font-size: 1.15rem;
    line-height: 1;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    flex-shrink: 0;
}

#pcModalClose:hover {
    background: rgba(255, 255, 255, 0.28);
}
CSS;

require_once __DIR__ . '/layout_header.php';
?>

<?php if ($flashSukses !== ''): ?>
    <div class="alert alert-success alert-dismissible fade show rounded-3 anim-reveal mb-3" role="alert">
        <i class="bi bi-check-circle-fill me-2"></i>
        <?= htmlspecialchars($flashSukses) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
<?php endif; ?>

<?php if ($flashError !== ''): ?>
    <div class="alert alert-danger alert-dismissible fade show rounded-3 anim-reveal mb-3" role="alert">
        <i class="bi bi-exclamation-triangle-fill me-2"></i>
        <?= htmlspecialchars($flashError) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
<?php endif; ?>

<!-- RINGKASAN UNIT LAB AKTIF -->
<div class="row g-3 mb-4 anim-reveal">
    <div class="col-6 col-xl-3">
        <div class="pc-stat-strip">
            <span class="pc-stat-icon bg-success-subtle text-success"><i class="bi bi-check2-circle"></i></span>
            <div>
                <small class="text-muted fw-bold d-block" style="font-size: 0.68rem;">TERSEDIA</small>
                <span class="fw-bold fs-5 text-dark"><?= $countTersedia ?> <small class="text-muted fw-semibold" style="font-size: 0.74rem;">/ <?= $totalUnitLab ?></small></span>
            </div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="pc-stat-strip">
            <span class="pc-stat-icon bg-primary-subtle text-primary"><i class="bi bi-person-workspace"></i></span>
            <div>
                <small class="text-muted fw-bold d-block" style="font-size: 0.68rem;">DIGUNAKAN</small>
                <span class="fw-bold fs-5 text-dark"><?= $countDigunakan ?></span>
                <small class="text-muted d-block" style="font-size: 0.7rem;"><?= $totalSesiHariIniLab ?> sesi hari ini</small>
            </div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="pc-stat-strip">
            <span class="pc-stat-icon bg-warning-subtle text-warning-emphasis"><i class="bi bi-wrench-adjustable"></i></span>
            <div>
                <small class="text-muted fw-bold d-block" style="font-size: 0.68rem;">PERBAIKAN &amp; RUSAK</small>
                <span class="fw-bold fs-5 text-dark"><?= $countPerbaikan + $countRusak ?></span>
                <small class="text-muted d-block" style="font-size: 0.7rem;"><?= $countPerbaikan ?> perbaikan &bull; <?= $countRusak ?> rusak</small>
            </div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="pc-stat-strip flex-column align-items-stretch justify-content-center gap-1.5">
            <div class="d-flex justify-content-between align-items-center">
                <small class="text-muted fw-bold" style="font-size: 0.68rem;">KESIAPAN UNIT</small>
                <span class="badge bg-success-subtle text-success rounded-pill" style="font-size: 0.72rem;"><?= $persenSiap ?>%</span>
            </div>
            <div class="progress rounded-pill" style="height: 7px;">
                <div class="progress-bar bg-success" role="progressbar" style="width: <?= $persenSiap ?>%;"></div>
            </div>
        </div>
    </div>
</div>

<!-- PILIHAN LABORATORIUM & INFO RUANGAN -->
<section class="clean-card p-3 p-md-4 mb-4 anim-reveal">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
        <div class="d-flex flex-wrap gap-2">
            <?php foreach ($daftarLab as $lab): ?>
                <a
                    href="monitoring_pc.php?lab=<?= (int) $lab['id'] ?>"
                    class="lab-tab-btn <?= ((int) $lab['id'] === $labDipilihId) ? 'active' : '' ?>"
                >
                    <?= htmlspecialchars($lab['nama_lab']) ?>
                </a>
            <?php endforeach; ?>
        </div>

        <div class="d-flex flex-wrap align-items-center gap-2 small">
            <?php if (!empty($labAktifInfo['lokasi'])): ?>
                <span class="badge bg-light text-dark border rounded-pill px-3 py-2">
                    <i class="bi bi-geo-alt-fill text-success me-1"></i><?= htmlspecialchars($labAktifInfo['lokasi']) ?>
                </span>
            <?php endif; ?>
            <?php if (!empty($labAktifInfo['kapasitas'])): ?>
                <span class="badge bg-light text-dark border rounded-pill px-3 py-2">
                    <i class="bi bi-people text-primary me-1"></i>Kap. <?= (int) $labAktifInfo['kapasitas'] ?>
                </span>
            <?php endif; ?>
        </div>
    </div>
</section>

<!-- DENAH UNIT KOMPUTER -->
<section class="clean-card p-4 anim-reveal" style="animation-delay: .06s;">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-3">
        <div>
            <h2 class="h5 fw-bold text-dark mb-1">
                Denah Unit Komputer &mdash; <?= htmlspecialchars($labAktifInfo['nama_lab'] ?? 'Laboratorium') ?>
            </h2>
            <small class="text-muted">
                Klik kartu PC untuk melihat spesifikasi perangkat<?= $kelompokPeran === 'pengelola' ? ' atau mengubah status operasional' : ' dan status pemakaian aktif' ?>
            </small>
        </div>

        <div class="d-flex flex-wrap align-items-center gap-2">
            <div class="d-flex align-items-center gap-1">
                <input
                    type="text"
                    id="cariPcInput"
                    class="form-control form-control-sm rounded-3"
                    style="width: 195px;"
                    placeholder="Cari PC / pengguna..."
                    oninput="terapkanFilterPc()"
                >
                <button
                    type="button"
                    id="btnResetFilterPc"
                    class="btn btn-light border btn-sm rounded-3 d-none"
                    onclick="resetFilterPc()"
                    title="Reset Pencarian & Filter"
                >
                    <i class="bi bi-x-lg"></i>
                </button>
            </div>
            <span class="badge bg-light text-secondary border px-3 py-2 rounded-3 fw-semibold">
                <i class="bi bi-easel2 me-1 text-success"></i>
                Meja Dosen / Papan Tulis
            </span>
        </div>
    </div>

    <!-- FILTER STATUS CEPAT -->
    <div class="d-flex flex-wrap align-items-center gap-2 mb-4">
        <button type="button" class="filter-pill-btn active" data-filter="semua" onclick="pilihFilterStatus(this, 'semua')">
            Semua (<?= $totalUnitLab ?>)
        </button>
        <button type="button" class="filter-pill-btn" data-filter="tersedia" onclick="pilihFilterStatus(this, 'tersedia')">
            <span class="text-success">&bull;</span> Tersedia (<?= $countTersedia ?>)
        </button>
        <button type="button" class="filter-pill-btn" data-filter="dipakai" onclick="pilihFilterStatus(this, 'dipakai')">
            <span class="text-primary">&bull;</span> Digunakan (<?= $countDigunakan ?>)
        </button>
        <button type="button" class="filter-pill-btn" data-filter="perbaikan" onclick="pilihFilterStatus(this, 'perbaikan')">
            <span class="text-warning">&bull;</span> Perbaikan (<?= $countPerbaikan ?>)
        </button>
        <button type="button" class="filter-pill-btn" data-filter="rusak" onclick="pilihFilterStatus(this, 'rusak')">
            <span class="text-danger">&bull;</span> Rusak (<?= $countRusak ?>)
        </button>
    </div>

    <?php if (empty($daftarPcLab)): ?>
        <div class="text-center py-5 text-muted">
            <i class="bi bi-pc-display fs-2 d-block mb-2"></i>
            Belum ada unit komputer terdaftar pada laboratorium ini.
        </div>
    <?php else: ?>
        <div class="row g-3" id="gridDaftarPc">
            <?php foreach ($daftarPcLab as $pc): ?>
                <?php
                $st = $pc['status_efektif'];

                if ($st === 'tersedia') {
                    $badgeClass = 'bg-success text-white';
                    $badgeText = 'Tersedia';
                    $iconColor = 'text-success';
                    $subText = 'Siap Digunakan';
                } elseif ($st === 'dipakai') {
                    $badgeClass = 'bg-primary text-white';
                    $badgeText = 'Digunakan';
                    $iconColor = 'text-primary';
                    $subText = $pc['pengguna_aktif'] ?: 'Sedang Digunakan';
                } elseif ($st === 'perbaikan') {
                    $badgeClass = 'bg-warning text-dark';
                    $badgeText = 'Perbaikan';
                    $iconColor = 'text-warning';
                    $subText = 'Dalam Perbaikan';
                } else {
                    $badgeClass = 'bg-danger text-white';
                    $badgeText = 'Rusak';
                    $iconColor = 'text-danger';
                    $subText = 'Perlu Penanganan';
                }

                $searchAttr = strtolower(
                    $pc['kode_pc'] . ' ' .
                    $subText . ' ' .
                    ($pc['spesifikasi'] ?? '') . ' ' .
                    ($pc['pengguna_aktif'] ?? '')
                );

                $dataPc = [
                    'id' => (int) $pc['id'],
                    'kode_pc' => $pc['kode_pc'],
                    'spesifikasi' => $pc['spesifikasi'] ?: 'Spesifikasi standar lab TI',
                    'status_efektif' => $st,
                    'badge_text' => $badgeText,
                    'pengguna_aktif' => $pc['pengguna_aktif'] ?? '',
                    'nim_aktif' => $pc['nim_aktif'] ?? '',
                    'keperluan_aktif' => $pc['keperluan_aktif'] ?? '',
                    'jam_masuk_aktif' => $pc['jam_masuk_aktif'] ?? '',
                    'sesi_hari_ini' => (int) ($pc['sesi_hari_ini'] ?? 0),
                ];
                ?>

                <div
                    class="col-sm-6 col-md-4 col-xl-3 pc-grid-item"
                    data-status="<?= htmlspecialchars($st) ?>"
                    data-search="<?= htmlspecialchars($searchAttr) ?>"
                >
                    <button
                        type="button"
                        class="pc-card status-<?= htmlspecialchars($st) ?> h-100 d-flex flex-column justify-content-between"
                        onclick='bukaDetailPc(<?= json_encode($dataPc, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)'
                    >
                        <div class="w-100">
                            <div class="d-flex justify-content-between align-items-center gap-2 mb-2">
                                <div class="d-flex align-items-center gap-2 min-w-0">
                                    <i class="bi bi-pc-display fs-5 <?= $iconColor ?> flex-shrink-0"></i>
                                    <span class="fw-bold text-dark text-truncate"><?= htmlspecialchars($pc['kode_pc']) ?></span>
                                </div>

                                <span class="badge <?= $badgeClass ?> rounded-pill px-2.5 py-1 flex-shrink-0" style="font-size: .72rem;">
                                    <?= htmlspecialchars($badgeText) ?>
                                </span>
                            </div>

                            <div class="fw-semibold small text-dark text-truncate mb-2">
                                <?= htmlspecialchars($subText) ?>
                            </div>
                        </div>

                        <div class="w-100 pt-2 border-top border-light-subtle">
                            <div class="text-muted text-truncate mb-1.5" style="font-size: .75rem;">
                                <?= htmlspecialchars($pc['spesifikasi'] ?: 'Spesifikasi standar lab TI') ?>
                            </div>
                            <span class="sesi-badge">
                                <i class="bi bi-clock me-1"></i><?= (int) ($pc['sesi_hari_ini'] ?? 0) ?> sesi hari ini
                            </span>
                        </div>
                    </button>
                </div>
            <?php endforeach; ?>
        </div>

        <div id="pcFilterKosong" class="text-center py-4 text-muted small d-none">
            <i class="bi bi-search fs-5 d-block mb-1 opacity-50"></i>
            Tidak ada unit PC yang cocok dengan filter atau kata kunci pencarian.
        </div>
    <?php endif; ?>
</section>

<!-- MODAL DETAIL PC MANDIRI -->
<div id="pcModalOverlay" role="dialog" aria-modal="true" onclick="if(event.target===this) tutupDetailPc()">
    <div id="pcModalCard">
        <div id="pcModalHeader">
            <div class="min-w-0">
                <h5 class="fw-bold mb-0 small text-white text-truncate" id="modalPcJudul">Detail Unit PC</h5>
                <small class="text-white-50 d-block text-truncate" style="font-size: 0.74rem;"><?= htmlspecialchars($labAktifInfo['nama_lab'] ?? '') ?></small>
            </div>
            <button type="button" id="pcModalClose" onclick="tutupDetailPc()" aria-label="Tutup">&times;</button>
        </div>

        <div class="p-4 bg-white">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <div>
                    <span class="text-muted small fw-semibold d-block">Status Saat Ini</span>
                    <small id="modalPcSesiHariIni" class="text-muted" style="font-size: 0.72rem;"></small>
                </div>
                <span id="modalPcBadge" class="badge rounded-pill px-3 py-1">-</span>
            </div>

            <div class="p-3 rounded-3 bg-light border mb-3">
                <small class="text-uppercase text-muted fw-bold d-block mb-1" style="font-size: .68rem;">
                    Spesifikasi Perangkat
                </small>
                <div id="modalPcSpek" class="small fw-semibold text-dark">-</div>
            </div>

            <div id="modalSesiAktifBox" class="p-3 rounded-3 bg-primary-subtle border border-primary-subtle mb-3 d-none">
                <small class="text-uppercase text-primary fw-bold d-block mb-1" style="font-size: .68rem;">
                    Sedang Digunakan Oleh
                </small>
                <div id="modalPcUser" class="fw-bold small text-dark"></div>
                <div id="modalPcMeta" class="text-muted" style="font-size: .76rem;"></div>
            </div>

            <?php if ($kelompokPeran === 'pengelola'): ?>
                <form action="monitoring_pc.php" method="POST" id="formUbahStatusPc" class="pt-2 border-top">
                    <input type="hidden" name="aksi" value="ubah_status_pc">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="lab_id" value="<?= (int) $labDipilihId ?>">
                    <input type="hidden" name="id_pc" id="modalIdPcInput" value="">

                    <label for="modalStatusPcSelect" class="form-label small fw-bold text-dark">
                        Ubah Status Operasional PC
                    </label>

                    <div class="d-flex gap-2 mb-2">
                        <select name="status_pc" id="modalStatusPcSelect" class="form-select form-select-sm">
                            <option value="tersedia">Tersedia (Siap Digunakan)</option>
                            <option value="perbaikan">Perbaikan (Dalam Maintenance)</option>
                            <option value="rusak">Rusak (Tidak Dapat Digunakan)</option>
                        </select>

                        <button type="submit" id="btnSimpanStatusPc" class="btn btn-success btn-sm fw-semibold px-3 rounded-3">
                            Simpan
                        </button>
                    </div>

                    <div class="d-flex flex-wrap gap-1.5 mt-2" id="quickStatusActionRow">
                        <button type="button" class="btn btn-outline-success btn-sm rounded-pill py-0.5 px-2.5" style="font-size: 0.72rem;" onclick="submitStatusCepat('tersedia')">
                            Set Tersedia
                        </button>
                        <button type="button" class="btn btn-outline-warning btn-sm rounded-pill py-0.5 px-2.5 text-dark" style="font-size: 0.72rem;" onclick="submitStatusCepat('perbaikan')">
                            Set Perbaikan
                        </button>
                        <button type="button" class="btn btn-outline-danger btn-sm rounded-pill py-0.5 px-2.5" style="font-size: 0.72rem;" onclick="submitStatusCepat('rusak')">
                            Set Rusak
                        </button>
                    </div>

                    <small id="catatanStatusAktif" class="text-danger d-none mt-2 d-block" style="font-size: .74rem;">
                        PC sedang dipakai sesi aktif; selesaikan Check-Out sebelum mengubah status.
                    </small>
                </form>
            <?php endif; ?>

            <div class="mt-3 pt-3 border-top d-flex justify-content-between align-items-center gap-2">
                <a href="kerusakan.php" class="btn btn-outline-secondary btn-sm rounded-3" style="font-size: 0.76rem;">
                    <i class="bi bi-tools me-1"></i>Menu Kerusakan<?= $jmlPendingDmg > 0 ? ' (' . $jmlPendingDmg . ')' : '' ?>
                </a>
                <button type="button" class="btn btn-light btn-sm border rounded-3 px-3" onclick="tutupDetailPc()">
                    Tutup
                </button>
            </div>
        </div>
    </div>
</div>

<script>
let statusFilterAktif = 'semua';

function pilihFilterStatus(btn, status) {
    statusFilterAktif = status;
    document.querySelectorAll('.filter-pill-btn').forEach((b) => b.classList.remove('active'));
    if (btn) btn.classList.add('active');
    terapkanFilterPc();
}

function terapkanFilterPc() {
    const inputCari = document.getElementById('cariPcInput');
    const q = (inputCari?.value || '').toLowerCase().trim();
    const btnReset = document.getElementById('btnResetFilterPc');
    const emptyBox = document.getElementById('pcFilterKosong');

    if (btnReset) {
        btnReset.classList.toggle('d-none', !(q !== '' || statusFilterAktif !== 'semua'));
    }

    let jumlahTampil = 0;
    document.querySelectorAll('.pc-grid-item').forEach((el) => {
        const stItem = (el.getAttribute('data-status') || '').toLowerCase();
        const txtItem = (el.getAttribute('data-search') || '').toLowerCase();
        const cocokStatus = (statusFilterAktif === 'semua' || stItem === statusFilterAktif);
        const cocokCari = (!q || txtItem.includes(q));
        const tampil = (cocokStatus && cocokCari);
        el.style.display = tampil ? '' : 'none';
        if (tampil) jumlahTampil++;
    });

    if (emptyBox) {
        emptyBox.classList.toggle('d-none', jumlahTampil > 0);
    }
}

function resetFilterPc() {
    const inputCari = document.getElementById('cariPcInput');
    if (inputCari) inputCari.value = '';
    statusFilterAktif = 'semua';
    document.querySelectorAll('.filter-pill-btn').forEach((b) => {
        b.classList.toggle('active', b.getAttribute('data-filter') === 'semua');
    });
    terapkanFilterPc();
}

function bukaDetailPc(pc) {
    document.getElementById('modalPcJudul').textContent = 'Detail Unit ' + pc.kode_pc;
    document.getElementById('modalPcSpek').textContent = pc.spesifikasi;

    const sesiHariIniEl = document.getElementById('modalPcSesiHariIni');
    if (sesiHariIniEl) {
        sesiHariIniEl.textContent = (pc.sesi_hari_ini || 0) + ' sesi tercatat hari ini';
    }

    const badge = document.getElementById('modalPcBadge');
    badge.textContent = pc.badge_text;

    badge.className = 'badge rounded-pill px-3 py-1 ' + (
        pc.status_efektif === 'tersedia' ? 'bg-success text-white' :
        pc.status_efektif === 'dipakai' ? 'bg-primary text-white' :
        pc.status_efektif === 'perbaikan' ? 'bg-warning text-dark' :
        'bg-danger text-white'
    );

    const sesiBox = document.getElementById('modalSesiAktifBox');

    if (pc.status_efektif === 'dipakai' && pc.pengguna_aktif) {
        sesiBox.classList.remove('d-none');

        document.getElementById('modalPcUser').textContent =
            pc.pengguna_aktif + (pc.nim_aktif ? ' (' + pc.nim_aktif + ')' : '');

        document.getElementById('modalPcMeta').textContent =
            'Keperluan: ' + (pc.keperluan_aktif || '-') +
            ' • Masuk: ' + (pc.jam_masuk_aktif || '-') + ' WIB';
    } else {
        sesiBox.classList.add('d-none');
    }

    const idInput = document.getElementById('modalIdPcInput');
    const statusSelect = document.getElementById('modalStatusPcSelect');
    const btnSimpan = document.getElementById('btnSimpanStatusPc');
    const quickRow = document.getElementById('quickStatusActionRow');
    const catatanAktif = document.getElementById('catatanStatusAktif');

    if (idInput && statusSelect && btnSimpan && catatanAktif) {
        idInput.value = pc.id;

        if (pc.status_efektif === 'dipakai') {
            statusSelect.disabled = true;
            btnSimpan.disabled = true;
            if (quickRow) quickRow.classList.add('d-none');
            catatanAktif.classList.remove('d-none');
        } else {
            statusSelect.disabled = false;
            btnSimpan.disabled = false;
            if (quickRow) quickRow.classList.remove('d-none');

            statusSelect.value = ['tersedia', 'perbaikan', 'rusak'].includes(pc.status_efektif)
                ? pc.status_efektif
                : 'tersedia';

            catatanAktif.classList.add('d-none');
        }
    }

    const ov = document.getElementById('pcModalOverlay');
    if (ov) {
        if (ov.parentElement !== document.body) {
            document.body.appendChild(ov);
        }
        ov.classList.add('is-open');
    }
}

function tutupDetailPc() {
    const ov = document.getElementById('pcModalOverlay');
    if (ov) {
        ov.classList.remove('is-open');
    }
}

function submitStatusCepat(statusBaru) {
    const form = document.getElementById('formUbahStatusPc');
    const sel = document.getElementById('modalStatusPcSelect');
    if (!form || !sel || sel.disabled) return;
    sel.value = statusBaru;
    form.submit();
}

document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') tutupDetailPc();
});
</script>

<?php require_once __DIR__ . '/layout_footer.php'; ?>
