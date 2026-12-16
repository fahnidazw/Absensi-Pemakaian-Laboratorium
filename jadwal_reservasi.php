<?php
session_start();
require_once __DIR__ . '/config/koneksi.php';

if (empty($_SESSION['pengguna_id'])) {
    $_SESSION['flash_error'] = 'Silakan login terlebih dahulu untuk mengakses Jadwal & Reservasi.';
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

function catatLogReservasi(mysqli $db, int $pelakuId, string $aksi, string $idEntitas, string $ket): void
{
    $stmt = mysqli_prepare(
        $db,
        "INSERT INTO log_aktivitas (id_pelaku, aksi, nama_entitas, id_entitas, keterangan) VALUES (?, ?, 'reservasi', ?, ?)"
    );
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, 'isss', $pelakuId, $aksi, $idEntitas, $ket);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['aksi'] ?? '') === 'ajukan_reservasi') {
    $idLabTujuan   = (int) ($_POST['id_lab'] ?? 0);
    $judulKegiatan = trim($_POST['judul_kegiatan'] ?? '');
    $jenisKegiatan = trim($_POST['jenis_kegiatan'] ?? 'praktikum');
    $tanggalPakai  = trim($_POST['tanggal_penggunaan'] ?? '');
    $jumlahPeserta = (int) ($_POST['jumlah_peserta'] ?? 0);
    $jamMulai      = trim($_POST['jam_mulai'] ?? '');
    $jamSelesai    = trim($_POST['jam_selesai'] ?? '');

    if ($idLabTujuan <= 0 || $judulKegiatan === '' || $tanggalPakai === '' || $jumlahPeserta <= 0 || $jamMulai === '' || $jamSelesai === '') {
        $_SESSION['flash_error'] = 'Semua kolom reservasi wajib diisi dengan benar.';
        header('Location: jadwal_reservasi.php');
        exit;
    }

    $waktuMulai   = date('Y-m-d H:i:s', strtotime($tanggalPakai . ' ' . $jamMulai));
    $waktuSelesai = date('Y-m-d H:i:s', strtotime($tanggalPakai . ' ' . $jamSelesai));

    if (strtotime($waktuSelesai) <= strtotime($waktuMulai)) {
        $_SESSION['flash_error'] = 'Jam selesai harus lebih besar dari jam mulai.';
        header('Location: jadwal_reservasi.php');
        exit;
    }

    $stmtLab = mysqli_prepare($koneksi, "SELECT id, kode_lab, nama_lab, kapasitas FROM laboratorium WHERE id = ? LIMIT 1");
    mysqli_stmt_bind_param($stmtLab, 'i', $idLabTujuan);
    mysqli_stmt_execute($stmtLab);
    $labTujuan = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtLab));
    mysqli_stmt_close($stmtLab);

    if (!$labTujuan) {
        $_SESSION['flash_error'] = 'Laboratorium tujuan tidak ditemukan.';
        header('Location: jadwal_reservasi.php');
        exit;
    }

    if ($jumlahPeserta > (int) $labTujuan['kapasitas']) {
        $_SESSION['flash_error'] = 'Jumlah peserta (' . $jumlahPeserta . ') melebihi kapasitas ' . $labTujuan['nama_lab'] . ' (' . (int) $labTujuan['kapasitas'] . ' peserta).';
        header('Location: jadwal_reservasi.php');
        exit;
    }

    $stmtBentrok = mysqli_prepare(
        $koneksi,
        "SELECT id, judul_kegiatan, DATE_FORMAT(waktu_mulai, '%d-%m-%Y %H:%i') AS mulai, DATE_FORMAT(waktu_selesai, '%H:%i') AS selesai, status_persetujuan
         FROM reservasi
         WHERE id_lab = ? AND status_persetujuan IN ('disetujui', 'menunggu') AND (? < waktu_selesai AND ? > waktu_mulai)
         LIMIT 1"
    );
    mysqli_stmt_bind_param($stmtBentrok, 'iss', $idLabTujuan, $waktuMulai, $waktuSelesai);
    mysqli_stmt_execute($stmtBentrok);
    $bentrok = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtBentrok));
    mysqli_stmt_close($stmtBentrok);

    if ($bentrok) {
        $_SESSION['flash_error'] = 'Jadwal bentrok pada ' . $bentrok['mulai'] . '–' . $bentrok['selesai'] . ' WIB dengan "' . $bentrok['judul_kegiatan'] . '" (' . strtoupper($bentrok['status_persetujuan']) . ').';
        header('Location: jadwal_reservasi.php');
        exit;
    }

    $statusAwal  = ($kelompokPeran === 'pengelola') ? 'disetujui' : 'menunggu';
    $idPenyetuju = ($kelompokPeran === 'pengelola') ? $idPengguna : null;

    $stmtIns = mysqli_prepare(
        $koneksi,
        "INSERT INTO reservasi (id_lab, id_pengaju, id_penyetuju, judul_kegiatan, jenis_kegiatan, waktu_mulai, waktu_selesai, jumlah_peserta, status_persetujuan)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    mysqli_stmt_bind_param($stmtIns, 'iiissssis', $idLabTujuan, $idPengguna, $idPenyetuju, $judulKegiatan, $jenisKegiatan, $waktuMulai, $waktuSelesai, $jumlahPeserta, $statusAwal);

    if (mysqli_stmt_execute($stmtIns)) {
        $idResBaru = mysqli_insert_id($koneksi);
        catatLogReservasi($koneksi, $idPengguna, 'AJUKAN_RESERVASI', (string) $idResBaru, 'Reservasi ' . $labTujuan['kode_lab'] . ' "' . $judulKegiatan . '" status: ' . $statusAwal);
        $_SESSION['flash_success'] = ($statusAwal === 'disetujui')
            ? 'Jadwal reservasi berhasil ditambahkan dan langsung berstatus DISETUJUI.'
            : 'Pengajuan reservasi berhasil dikirim dan masuk ke antrean MENUNGGU persetujuan.';
    } else {
        $_SESSION['flash_error'] = 'Gagal menyimpan pengajuan reservasi: ' . mysqli_error($koneksi);
    }
    mysqli_stmt_close($stmtIns);
    header('Location: jadwal_reservasi.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['aksi'] ?? '') === 'ubah_status_reservasi') {
    $idResTarget = (int) ($_POST['id_reservasi'] ?? 0);
    $statusBaru  = $_POST['status_baru'] ?? '';
    $catatan     = trim($_POST['catatan_keputusan'] ?? '');

    if ($idResTarget <= 0 || !in_array($statusBaru, ['disetujui', 'ditolak', 'dibatalkan'], true)) {
        $_SESSION['flash_error'] = 'Permintaan perubahan status reservasi tidak valid.';
        header('Location: jadwal_reservasi.php');
        exit;
    }

    $stmtRes = mysqli_prepare($koneksi, "SELECT id, id_pengaju, id_lab, judul_kegiatan, waktu_mulai, waktu_selesai FROM reservasi WHERE id = ? LIMIT 1");
    mysqli_stmt_bind_param($stmtRes, 'i', $idResTarget);
    mysqli_stmt_execute($stmtRes);
    $dataRes = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtRes));
    mysqli_stmt_close($stmtRes);

    if (!$dataRes) {
        $_SESSION['flash_error'] = 'Data reservasi tidak ditemukan.';
        header('Location: jadwal_reservasi.php');
        exit;
    }

    $isPemilik = ((int) $dataRes['id_pengaju'] === $idPengguna);
    if ($statusBaru === 'dibatalkan') {
        if ($kelompokPeran !== 'pengelola' && !$isPemilik) {
            $_SESSION['flash_error'] = 'Anda tidak berhak membatalkan reservasi ini.';
            header('Location: jadwal_reservasi.php');
            exit;
        }
    } elseif ($kelompokPeran !== 'pengelola') {
        $_SESSION['flash_error'] = 'Hanya Pengelola Lab yang dapat menyetujui atau menolak reservasi.';
        header('Location: jadwal_reservasi.php');
        exit;
    }

    if ($statusBaru === 'disetujui') {
        $stmtCek = mysqli_prepare(
            $koneksi,
            "SELECT id, judul_kegiatan FROM reservasi WHERE id_lab = ? AND status_persetujuan = 'disetujui' AND id != ? AND (? < waktu_selesai AND ? > waktu_mulai) LIMIT 1"
        );
        mysqli_stmt_bind_param($stmtCek, 'iiss', $dataRes['id_lab'], $idResTarget, $dataRes['waktu_mulai'], $dataRes['waktu_selesai']);
        mysqli_stmt_execute($stmtCek);
        $bentrokSetuju = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtCek));
        mysqli_stmt_close($stmtCek);

        if ($bentrokSetuju) {
            $_SESSION['flash_error'] = 'Tidak dapat menyetujui karena bentrok dengan jadwal "' . $bentrokSetuju['judul_kegiatan'] . '" yang sudah disetujui.';
            header('Location: jadwal_reservasi.php');
            exit;
        }
    }

    $idPenyetujuUpd = ($kelompokPeran === 'pengelola') ? $idPengguna : null;
    $catatanVal = ($catatan !== '') ? $catatan : null;

    $stmtUpd = mysqli_prepare(
        $koneksi,
        "UPDATE reservasi SET status_persetujuan = ?, id_penyetuju = COALESCE(?, id_penyetuju), catatan_keputusan = COALESCE(?, catatan_keputusan) WHERE id = ?"
    );
    mysqli_stmt_bind_param($stmtUpd, 'sisi', $statusBaru, $idPenyetujuUpd, $catatanVal, $idResTarget);

    if (mysqli_stmt_execute($stmtUpd)) {
        catatLogReservasi($koneksi, $idPengguna, 'UPDATE_RESERVASI_' . strtoupper($statusBaru), (string) $idResTarget, 'Reservasi #' . $idResTarget . ' ("' . $dataRes['judul_kegiatan'] . '") diubah menjadi ' . $statusBaru);
        $_SESSION['flash_success'] = 'Status reservasi "' . $dataRes['judul_kegiatan'] . '" diperbarui menjadi ' . strtoupper($statusBaru) . '.';
    } else {
        $_SESSION['flash_error'] = 'Gagal memperbarui status reservasi.';
    }
    mysqli_stmt_close($stmtUpd);
    header('Location: jadwal_reservasi.php');
    exit;
}

$flashSukses = $_SESSION['flash_success'] ?? '';
$flashError = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

$qLab = mysqli_query($koneksi, "SELECT id, kode_lab, nama_lab, kapasitas FROM laboratorium ORDER BY id ASC");
$daftarLab = [];
if ($qLab) {
    while ($row = mysqli_fetch_assoc($qLab)) {
        $daftarLab[] = $row;
    }
}

$sqlReservasi = "
    SELECT r.id, r.id_pengaju, r.id_lab, r.judul_kegiatan, r.jenis_kegiatan,
           DATE_FORMAT(r.waktu_mulai, '%Y-%m-%d') AS tanggal_penggunaan,
           DATE_FORMAT(r.waktu_mulai, '%H:%i') AS mulai,
           DATE_FORMAT(r.waktu_selesai, '%H:%i') AS selesai,
           r.jumlah_peserta, r.status_persetujuan, r.catatan_keputusan,
           l.kode_lab, l.nama_lab, p.nama_lengkap AS nama_pengaju, p.peran AS peran_pengaju
    FROM reservasi r
    JOIN laboratorium l ON r.id_lab = l.id
    JOIN pengguna p ON r.id_pengaju = p.id
    ORDER BY r.waktu_mulai DESC, r.id DESC
";
$resReservasi = mysqli_query($koneksi, $sqlReservasi);
$daftarReservasi = [];
$resDisetujui = 0;
$resMenunggu  = 0;
$resLainnya   = 0;

if ($resReservasi) {
    while ($row = mysqli_fetch_assoc($resReservasi)) {
        if ($row['status_persetujuan'] === 'disetujui') $resDisetujui++;
        elseif ($row['status_persetujuan'] === 'menunggu') $resMenunggu++;
        else $resLainnya++;
        $daftarReservasi[] = $row;
    }
}
$jmlPendingRes = $resMenunggu;
$jmlPendingDmg = 2;
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Jadwal &amp; Reservasi — SIM-LAB TI UNWAHAS</title>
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
        .kpi-card { background: #fff; border: 1px solid #e2e8f0; border-radius: .95rem; padding: .85rem 1rem; }
        .form-control, .form-select { border-color: #dbe3e0; border-radius: .65rem; font-size: .86rem; }
        .form-control:focus, .form-select:focus { border-color: #059669; box-shadow: 0 0 0 .2rem rgba(5,150,105,.14); }
        .applicant-pill { background: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46; border-radius: .7rem; padding: .62rem .9rem; font-size: .82rem; font-weight: 600; }
        .btn-emerald-save { background: linear-gradient(90deg, #059669 0%, #0f766e 100%); border: 0; color: #fff; font-weight: 700; font-size: .88rem; transition: all .2s ease; }
        .btn-emerald-save:hover { color: #fff; transform: translateY(-1px); box-shadow: 0 10px 20px -6px rgba(5,150,105,.42); }
        .agenda-card { background: #fff; border: 1px solid #e2e8f0; border-radius: .95rem; padding: .95rem 1.05rem; transition: all .2s ease; }
        .agenda-card:hover { transform: translateY(-2px); border-color: #cbd5e1; box-shadow: 0 10px 20px -12px rgba(15,23,42,.12); }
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
                    <a href="monitoring_pc.php" class="nav-sidebar-link"><span><i class="bi bi-pc-display me-2"></i> Monitoring Komputer</span></a>
                    <a href="jadwal_reservasi.php" class="nav-sidebar-link active"><span><i class="bi bi-calendar-check me-2"></i> Jadwal &amp; Reservasi</span></a>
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
                    <h1 class="h5 fw-bold mb-0 text-dark" style="font-size: 1.08rem;">Jadwal &amp; Reservasi</h1>
                    <small class="text-muted d-none d-sm-block" style="font-size: .76rem;">Kalender praktikum, pengajuan peminjaman ruangan, dan deteksi bentrok otomatis</small>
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

            <div class="row g-3 mb-4 anim-reveal">
                <div class="col-6 col-xl-3"><div class="kpi-card"><small class="text-muted fw-bold d-block" style="font-size:.68rem;">TOTAL AGENDA</small><div class="h5 fw-bold text-dark mb-0"><?= count($daftarReservasi) ?> Jadwal</div></div></div>
                <div class="col-6 col-xl-3"><div class="kpi-card"><small class="text-muted fw-bold d-block" style="font-size:.68rem;">DISETUJUI</small><div class="h5 fw-bold text-success mb-0"><?= $resDisetujui ?> Jadwal</div></div></div>
                <div class="col-6 col-xl-3"><div class="kpi-card"><small class="text-muted fw-bold d-block" style="font-size:.68rem;">MENUNGGU VERIFIKASI</small><div class="h5 fw-bold text-warning-emphasis mb-0"><?= $resMenunggu ?> Jadwal</div></div></div>
                <div class="col-6 col-xl-3"><div class="kpi-card"><small class="text-muted fw-bold d-block" style="font-size:.68rem;">DITOLAK / DIBATALKAN</small><div class="h5 fw-bold text-secondary mb-0"><?= $resLainnya ?> Jadwal</div></div></div>
            </div>

            <div class="row g-4 align-items-start anim-reveal" style="animation-delay: .05s;">
                <div class="col-lg-5">
                    <div class="clean-card p-4">
                        <h2 class="h6 fw-bold text-dark mb-1">Ajukan Reservasi Laboratorium</h2>
                        <small class="text-muted d-block mb-3" style="font-size: .78rem;">Sistem otomatis memeriksa bentrok jadwal pada tanggal &amp; jam yang sama</small>

                        <form action="jadwal_reservasi.php" method="POST">
                            <input type="hidden" name="aksi" value="ajukan_reservasi">
                            <div class="mb-2.5">
                                <label for="idLabTujuan" class="form-label fw-semibold small text-dark">Laboratorium Tujuan</label>
                                <select name="id_lab" id="idLabTujuan" class="form-select py-2" required>
                                    <?php foreach ($daftarLab as $lab): ?>
                                        <option value="<?= (int) $lab['id'] ?>"><?= htmlspecialchars($lab['nama_lab']) ?> (Kap. <?= (int) $lab['kapasitas'] ?>)</option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="mb-2.5">
                                <label for="judulKegiatan" class="form-label fw-semibold small text-dark">Nama Kegiatan / Mata Kuliah</label>
                                <input type="text" name="judul_kegiatan" id="judulKegiatan" class="form-control py-2" placeholder="Contoh: Praktikum Basis Data Lanjut" required>
                            </div>
                            <div class="mb-2.5">
                                <label for="jenisKegiatan" class="form-label fw-semibold small text-dark">Jenis Kegiatan</label>
                                <select name="jenis_kegiatan" id="jenisKegiatan" class="form-select py-2" required>
                                    <option value="praktikum">Praktikum</option>
                                    <option value="kelas">Kelas / Perkuliahan</option>
                                    <option value="penelitian">Penelitian</option>
                                    <option value="kegiatan">Kegiatan / Workshop</option>
                                </select>
                            </div>
                            <div class="row g-2.5 mb-2.5">
                                <div class="col-sm-6">
                                    <label for="tanggalPenggunaan" class="form-label fw-semibold small text-dark">Tanggal Penggunaan</label>
                                    <input type="date" name="tanggal_penggunaan" id="tanggalPenggunaan" class="form-control py-2" value="<?= date('Y-m-d') ?>" required>
                                </div>
                                <div class="col-sm-6">
                                    <label for="jumlahPeserta" class="form-label fw-semibold small text-dark">Jumlah Peserta</label>
                                    <input type="number" name="jumlah_peserta" id="jumlahPeserta" class="form-control py-2" min="1" value="15" required>
                                </div>
                            </div>
                            <div class="row g-2.5 mb-3">
                                <div class="col-sm-6">
                                    <label for="jamMulai" class="form-label fw-semibold small text-dark">Jam Mulai</label>
                                    <input type="time" name="jam_mulai" id="jamMulai" class="form-control py-2" value="10:30" required>
                                </div>
                                <div class="col-sm-6">
                                    <label for="jamSelesai" class="form-label fw-semibold small text-dark">Jam Selesai</label>
                                    <input type="time" name="jam_selesai" id="jamSelesai" class="form-control py-2" value="12:00" required>
                                </div>
                            </div>
                            <div class="applicant-pill mb-3">
                                <i class="bi bi-person-check-fill me-1"></i> Pengaju: <?= htmlspecialchars($namaPengguna) ?> (<?= htmlspecialchars($kelompokPeran === 'pengelola' ? 'Pengelola Lab' : ucfirst($peranAsli)) ?>)
                            </div>
                            <button type="submit" class="btn btn-emerald-save w-100 py-2.5 rounded-3"><i class="bi bi-calendar-check me-1"></i> Cek Ketersediaan &amp; Ajukan Reservasi</button>
                        </form>
                    </div>
                </div>

                <div class="col-lg-7">
                    <div class="clean-card p-4">
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                            <div>
                                <h2 class="h6 fw-bold text-dark mb-0.5">Daftar Jadwal &amp; Pengajuan Reservasi</h2>
                                <small class="text-muted" style="font-size: .78rem;">Status persetujuan: Menunggu, Disetujui, Ditolak, atau Dibatalkan</small>
                            </div>
                            <div class="d-flex align-items-center gap-2">
                                <select id="filterStatusRes" class="form-select form-select-sm rounded-3" style="width: auto;" onchange="filterReservasi()">
                                    <option value="">Semua Status</option>
                                    <option value="menunggu">Menunggu</option>
                                    <option value="disetujui">Disetujui</option>
                                    <option value="ditolak">Ditolak</option>
                                    <option value="dibatalkan">Dibatalkan</option>
                                </select>
                                <span class="badge bg-light text-dark border px-3 py-2 rounded-pill fw-semibold" style="font-size: .76rem;"><?= count($daftarReservasi) ?> Agenda</span>
                            </div>
                        </div>

                        <div class="d-flex flex-column gap-3" style="max-height: 560px; overflow-y: auto;">
                            <?php if (empty($daftarReservasi)): ?>
                                <div class="text-center py-5 text-muted small border rounded-3 bg-light bg-opacity-50"><i class="bi bi-calendar-event fs-3 d-block mb-2 opacity-50"></i>Belum ada jadwal atau pengajuan reservasi laboratorium.</div>
                            <?php else: ?>
                                <?php foreach ($daftarReservasi as $res): ?>
                                    <?php
                                    $stRes = $res['status_persetujuan'];
                                    $badgeRes = match ($stRes) {
                                        'disetujui' => '<span class="badge bg-success-subtle text-success border border-success-subtle rounded-pill px-2.5 py-1 fw-bold" style="font-size:.68rem;">DISETUJUI</span>',
                                        'ditolak' => '<span class="badge bg-danger-subtle text-danger border border-danger-subtle rounded-pill px-2.5 py-1 fw-bold" style="font-size:.68rem;">DITOLAK</span>',
                                        'dibatalkan' => '<span class="badge bg-secondary-subtle text-secondary border border-secondary-subtle rounded-pill px-2.5 py-1 fw-bold" style="font-size:.68rem;">DIBATALKAN</span>',
                                        default => '<span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle rounded-pill px-2.5 py-1 fw-bold" style="font-size:.68rem;">MENUNGGU</span>',
                                    };
                                    $bolehBatal = ($stRes === 'menunggu' || $stRes === 'disetujui') && ($kelompokPeran === 'pengelola' || (int) $res['id_pengaju'] === $idPengguna);
                                    ?>
                                    <div class="agenda-card res-item d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-3" data-status="<?= htmlspecialchars($stRes) ?>">
                                        <div>
                                            <div class="d-flex flex-wrap align-items-center gap-1.5 mb-1.5">
                                                <span class="badge bg-dark text-white rounded-2 px-2 py-1" style="font-size:.7rem;"><?= htmlspecialchars($res['kode_lab']) ?></span>
                                                <?= $badgeRes ?>
                                                <span class="badge bg-light text-secondary border rounded-pill px-2 py-1" style="font-size:.68rem;"><?= ucfirst(htmlspecialchars($res['jenis_kegiatan'])) ?></span>
                                            </div>
                                            <h3 class="h6 fw-bold text-dark mb-1" style="font-size:.92rem;"><?= htmlspecialchars($res['judul_kegiatan']) ?></h3>
                                            <div class="text-muted mb-1" style="font-size:.78rem;">
                                                <i class="bi bi-calendar3 me-1 text-success"></i><?= htmlspecialchars($res['tanggal_penggunaan']) ?> &bull; <?= htmlspecialchars($res['mulai']) ?>&ndash;<?= htmlspecialchars($res['selesai']) ?> WIB &bull; <?= (int) $res['jumlah_peserta'] ?> Peserta
                                            </div>
                                            <div class="text-muted" style="font-size:.74rem;">Pengaju: <?= htmlspecialchars($res['nama_pengaju']) ?> (<?= ucfirst(htmlspecialchars($res['peran_pengaju'])) ?>)</div>
                                            <?php if (!empty($res['catatan_keputusan'])): ?><div class="text-info-emphasis mt-1" style="font-size:.74rem;"><i class="bi bi-chat-left-text me-1"></i><?= htmlspecialchars($res['catatan_keputusan']) ?></div><?php endif; ?>
                                        </div>

                                        <div class="d-flex flex-wrap gap-2 flex-shrink-0">
                                            <?php if ($kelompokPeran === 'pengelola' && $stRes === 'menunggu'): ?>
                                                <form action="jadwal_reservasi.php" method="POST" class="d-inline">
                                                    <input type="hidden" name="aksi" value="ubah_status_reservasi">
                                                    <input type="hidden" name="id_reservasi" value="<?= (int) $res['id'] ?>">
                                                    <input type="hidden" name="status_baru" value="disetujui">
                                                    <button type="submit" class="btn btn-success btn-sm rounded-3 fw-semibold px-3">Setujui</button>
                                                </form>
                                                <form action="jadwal_reservasi.php" method="POST" class="d-inline">
                                                    <input type="hidden" name="aksi" value="ubah_status_reservasi">
                                                    <input type="hidden" name="id_reservasi" value="<?= (int) $res['id'] ?>">
                                                    <input type="hidden" name="status_baru" value="ditolak">
                                                    <button type="submit" class="btn btn-outline-danger btn-sm rounded-3 fw-semibold px-3">Tolak</button>
                                                </form>
                                            <?php endif; ?>
                                            <?php if ($bolehBatal): ?>
                                                <form action="jadwal_reservasi.php" method="POST" class="d-inline" onsubmit="return confirm('Batalkan jadwal reservasi ini?');">
                                                    <input type="hidden" name="aksi" value="ubah_status_reservasi">
                                                    <input type="hidden" name="id_reservasi" value="<?= (int) $res['id'] ?>">
                                                    <input type="hidden" name="status_baru" value="dibatalkan">
                                                    <button type="submit" class="btn btn-light border btn-sm rounded-3 fw-semibold px-3 text-dark">Batalkan</button>
                                                </form>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        </main>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        function toggleSidebar() { document.getElementById('sidebarMenu').classList.toggle('show-mobile'); document.getElementById('mobileBackdrop').classList.toggle('d-none'); }
        function filterReservasi() {
            const st = (document.getElementById('filterStatusRes')?.value || '').toLowerCase();
            document.querySelectorAll('.res-item').forEach((el) => { el.style.display = (!st || el.getAttribute('data-status') === st) ? '' : 'none'; });
        }
        setInterval(() => { document.getElementById('liveClock').textContent = new Date().toLocaleTimeString('id-ID', { hour12: false }) + ' WIB'; }, 1000);
    </script>
</body>
</html>
