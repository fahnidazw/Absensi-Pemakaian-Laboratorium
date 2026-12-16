<?php
session_start();
require_once __DIR__ . '/config/koneksi.php';

if (empty($_SESSION['pengguna_id'])) {
    $_SESSION['flash_error'] = 'Silakan login terlebih dahulu untuk mengakses Maintenance Fasilitas.';
    header('Location: login.php');
    exit;
}

$idPengguna         = (int) $_SESSION['pengguna_id'];
$nomorIndukPengguna = $_SESSION['nomor_induk'] ?? '-';
$namaPengguna       = $_SESSION['nama_lengkap'] ?? 'Budi Santoso, S.Kom';
$peranAsli          = $_SESSION['peran'] ?? 'petugas';
$kelompokPeran      = in_array($peranAsli, ['admin', 'petugas', 'asisten'], true) ? 'pengelola' : 'pengguna';

$labelPeranTopbar = match ($peranAsli) {
    'admin' => 'Admin',
    'petugas' => 'Petugas / Laboran',
    'asisten' => 'Asisten Lab',
    'dosen' => 'Dosen',
    default => 'Mahasiswa',
};
$labelKelompokPeran = $kelompokPeran === 'pengelola' ? 'Petugas / Laboran' : ucfirst($peranAsli);
$inisialPengguna    = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $namaPengguna), 0, 2) ?: 'BS');

function catatLogKerusakan(mysqli $db, int $pelakuId, string $aksi, string $idEntitas, string $ket): void
{
    $stmt = mysqli_prepare(
        $db,
        "INSERT INTO log_aktivitas (id_pelaku, aksi, nama_entitas, id_entitas, keterangan) VALUES (?, ?, 'laporan_kerusakan', ?, ?)"
    );
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, 'isss', $pelakuId, $aksi, $idEntitas, $ket);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
    }
}

$colsDmg = [];
$qColsDmg = mysqli_query($koneksi, "SHOW COLUMNS FROM laporan_kerusakan");
if ($qColsDmg) {
    while ($cRow = mysqli_fetch_assoc($qColsDmg)) {
        $colsDmg[] = $cRow['Field'];
    }
}

$kolPelaporDmg = 'id_pelapor';
foreach (['id_pelapor', 'id_pengguna', 'id_user', 'id_pemohon'] as $kandidat) {
    if (in_array($kandidat, $colsDmg, true)) {
        $kolPelaporDmg = $kandidat;
        break;
    }
}

$hasIdKomputerDmg = in_array('id_komputer', $colsDmg, true);
$hasFasilitasDmg  = in_array('fasilitas', $colsDmg, true);
$kolUrgensiDmg    = in_array('tingkat_urgensi', $colsDmg, true) ? 'tingkat_urgensi' : (in_array('urgensi', $colsDmg, true) ? 'urgensi' : '');
$kolDeskripsiDmg  = in_array('deskripsi_kendala', $colsDmg, true) ? 'deskripsi_kendala' : (in_array('deskripsi', $colsDmg, true) ? 'deskripsi' : '');
$kolStatusDmg     = in_array('status_perbaikan', $colsDmg, true) ? 'status_perbaikan' : (in_array('status_laporan', $colsDmg, true) ? 'status_laporan' : 'status');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['aksi'] ?? '') === 'lapor_kerusakan') {
    $idLabDmg      = (int) ($_POST['id_lab'] ?? 0);
    $targetUnitRaw = trim($_POST['target_unit'] ?? '');
    $urgensiRaw    = trim($_POST['tingkat_urgensi'] ?? 'sedang');
    $deskripsiKend = trim($_POST['deskripsi_kendala'] ?? '');

    $urgensiDb = match (strtolower($urgensiRaw)) {
        'rendah', 'low' => 'rendah',
        'tinggi', 'high', 'kritis' => 'tinggi',
        default => 'sedang',
    };

    if ($idLabDmg <= 0 || $targetUnitRaw === '' || $deskripsiKend === '') {
        $_SESSION['flash_error'] = 'Laboratorium, unit PC / fasilitas, dan deskripsi kendala wajib diisi.';
        header('Location: kerusakan.php');
        exit;
    }

    $idKomputerVal = null;
    $fasilitasVal  = null;
    $labelTarget   = $targetUnitRaw;

    if (str_starts_with($targetUnitRaw, 'pc:')) {
        $idPcCandidate = (int) substr($targetUnitRaw, 3);
        $stmtPc = mysqli_prepare($koneksi, "SELECT id, kode_pc, status_pc FROM komputer WHERE id = ? AND id_lab = ? LIMIT 1");
        mysqli_stmt_bind_param($stmtPc, 'ii', $idPcCandidate, $idLabDmg);
        mysqli_stmt_execute($stmtPc);
        $pcFound = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtPc));
        mysqli_stmt_close($stmtPc);

        if ($pcFound) {
            $idKomputerVal = (int) $pcFound['id'];
            $labelTarget = $pcFound['kode_pc'];
            if ($hasFasilitasDmg) {
                $fasilitasVal = $pcFound['kode_pc'];
            }
        }
    } elseif (str_starts_with($targetUnitRaw, 'fas:')) {
        $fasilitasVal = trim(substr($targetUnitRaw, 4));
        $labelTarget = $fasilitasVal;
    } else {
        $fasilitasVal = $targetUnitRaw;
    }

    $insertCols = ['id_lab', $kolPelaporDmg];
    $insertTypes = 'ii';
    $insertParams = [$idLabDmg, $idPengguna];

    if ($hasIdKomputerDmg) {
        $insertCols[] = 'id_komputer';
        $insertTypes .= 'i';
        $insertParams[] = $idKomputerVal;
    }
    if ($hasFasilitasDmg) {
        $insertCols[] = 'fasilitas';
        $insertTypes .= 's';
        $insertParams[] = $fasilitasVal;
    }
    if ($kolUrgensiDmg !== '') {
        $insertCols[] = $kolUrgensiDmg;
        $insertTypes .= 's';
        $insertParams[] = $urgensiDb;
    }
    if ($kolDeskripsiDmg !== '') {
        $insertCols[] = $kolDeskripsiDmg;
        $insertTypes .= 's';
        $insertParams[] = $deskripsiKend;
    }
    if (in_array($kolStatusDmg, $colsDmg, true)) {
        $insertCols[] = $kolStatusDmg;
        $insertTypes .= 's';
        $insertParams[] = 'dilaporkan';
    }

    $placeholders = implode(', ', array_fill(0, count($insertCols), '?'));
    $sqlInsDmg = 'INSERT INTO laporan_kerusakan (' . implode(', ', $insertCols) . ') VALUES (' . $placeholders . ')';
    $stmtInsDmg = mysqli_prepare($koneksi, $sqlInsDmg);

    if ($stmtInsDmg) {
        mysqli_stmt_bind_param($stmtInsDmg, $insertTypes, ...$insertParams);
        $okDmg = mysqli_stmt_execute($stmtInsDmg);
        $idDmgBaru = mysqli_insert_id($koneksi);
        mysqli_stmt_close($stmtInsDmg);
    } else {
        $okDmg = false;
        $idDmgBaru = 0;
    }

    if ($okDmg) {
        if ($idKomputerVal !== null) {
            $stmtSesiPc = mysqli_prepare($koneksi, "SELECT COUNT(*) AS jml FROM absensi WHERE id_komputer = ? AND status_sesi = 'aktif'");
            mysqli_stmt_bind_param($stmtSesiPc, 'i', $idKomputerVal);
            mysqli_stmt_execute($stmtSesiPc);
            $sesiPcAktif = (int) (mysqli_fetch_assoc(mysqli_stmt_get_result($stmtSesiPc))['jml'] ?? 0);
            mysqli_stmt_close($stmtSesiPc);

            if ($sesiPcAktif === 0) {
                $stmtUpdPc = mysqli_prepare($koneksi, "UPDATE komputer SET status_pc = 'perbaikan' WHERE id = ?");
                mysqli_stmt_bind_param($stmtUpdPc, 'i', $idKomputerVal);
                mysqli_stmt_execute($stmtUpdPc);
                mysqli_stmt_close($stmtUpdPc);
            }
        }

        catatLogKerusakan(
            $koneksi,
            $idPengguna,
            'LAPOR_KERUSAKAN',
            (string) $idDmgBaru,
            'Laporan kerusakan #' . $idDmgBaru . ' pada ' . $labelTarget . ' (urgensi: ' . $urgensiDb . ')'
        );

        $_SESSION['flash_success'] = 'Laporan kerusakan untuk ' . $labelTarget . ' berhasil dikirim.' . ($idKomputerVal !== null ? ' Status PC otomatis ditandai Dalam Perbaikan.' : '');
    } else {
        $_SESSION['flash_error'] = 'Gagal mengirim laporan kerusakan: ' . mysqli_error($koneksi);
    }

    header('Location: kerusakan.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['aksi'] ?? '') === 'ubah_status_perbaikan') {
    if ($kelompokPeran !== 'pengelola') {
        $_SESSION['flash_error'] = 'Hanya Pengelola Lab yang dapat mengubah status tiket perbaikan.';
        header('Location: kerusakan.php');
        exit;
    }

    $idDmgTarget = (int) ($_POST['id_laporan'] ?? 0);
    $statusBaru  = $_POST['status_baru'] ?? '';
    $statusValid = ['dilaporkan', 'diproses', 'selesai'];

    if ($idDmgTarget <= 0 || !in_array($statusBaru, $statusValid, true)) {
        $_SESSION['flash_error'] = 'Data tiket atau status perbaikan tidak valid.';
        header('Location: kerusakan.php');
        exit;
    }

    $selectIdPc = $hasIdKomputerDmg ? ', id_komputer' : '';
    $stmtGetDmg = mysqli_prepare($koneksi, "SELECT id{$selectIdPc} FROM laporan_kerusakan WHERE id = ? LIMIT 1");
    mysqli_stmt_bind_param($stmtGetDmg, 'i', $idDmgTarget);
    mysqli_stmt_execute($stmtGetDmg);
    $dmgRow = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtGetDmg));
    mysqli_stmt_close($stmtGetDmg);

    if (!$dmgRow) {
        $_SESSION['flash_error'] = 'Tiket laporan kerusakan tidak ditemukan.';
        header('Location: kerusakan.php');
        exit;
    }

    $stmtUpdDmg = mysqli_prepare($koneksi, "UPDATE laporan_kerusakan SET {$kolStatusDmg} = ? WHERE id = ?");
    mysqli_stmt_bind_param($stmtUpdDmg, 'si', $statusBaru, $idDmgTarget);

    if (mysqli_stmt_execute($stmtUpdDmg)) {
        $idPcTerkait = !empty($dmgRow['id_komputer']) ? (int) $dmgRow['id_komputer'] : 0;
        if ($idPcTerkait > 0) {
            if ($statusBaru === 'selesai') {
                $stmtSisaDmg = mysqli_prepare(
                    $koneksi,
                    "SELECT COUNT(*) AS jml FROM laporan_kerusakan WHERE id_komputer = ? AND {$kolStatusDmg} != 'selesai'"
                );
                mysqli_stmt_bind_param($stmtSisaDmg, 'i', $idPcTerkait);
                mysqli_stmt_execute($stmtSisaDmg);
                $sisaDmg = (int) (mysqli_fetch_assoc(mysqli_stmt_get_result($stmtSisaDmg))['jml'] ?? 0);
                mysqli_stmt_close($stmtSisaDmg);

                if ($sisaDmg === 0) {
                    $stmtRestorePc = mysqli_prepare(
                        $koneksi,
                        "UPDATE komputer SET status_pc = 'tersedia' WHERE id = ? AND status_pc = 'perbaikan'"
                    );
                    mysqli_stmt_bind_param($stmtRestorePc, 'i', $idPcTerkait);
                    mysqli_stmt_execute($stmtRestorePc);
                    mysqli_stmt_close($stmtRestorePc);
                }
            } elseif ($statusBaru === 'diproses') {
                $stmtSetProc = mysqli_prepare(
                    $koneksi,
                    "UPDATE komputer SET status_pc = 'perbaikan' WHERE id = ? AND status_pc != 'rusak'"
                );
                mysqli_stmt_bind_param($stmtSetProc, 'i', $idPcTerkait);
                mysqli_stmt_execute($stmtSetProc);
                mysqli_stmt_close($stmtSetProc);
            }
        }

        catatLogKerusakan(
            $koneksi,
            $idPengguna,
            'UPDATE_PERBAIKAN_' . strtoupper($statusBaru),
            (string) $idDmgTarget,
            'Tiket kerusakan #' . $idDmgTarget . ' diubah menjadi ' . $statusBaru
        );

        $_SESSION['flash_success'] = 'Status tiket #' . $idDmgTarget . ' diperbarui menjadi ' . strtoupper($statusBaru) . '.';
    } else {
        $_SESSION['flash_error'] = 'Gagal memperbarui status tiket perbaikan.';
    }
    mysqli_stmt_close($stmtUpdDmg);

    header('Location: kerusakan.php');
    exit;
}

$flashSukses = $_SESSION['flash_success'] ?? '';
$flashError = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

$qLab = mysqli_query($koneksi, "SELECT id, kode_lab, nama_lab FROM laboratorium ORDER BY id ASC");
$daftarLab = [];
if ($qLab) {
    while ($row = mysqli_fetch_assoc($qLab)) {
        $daftarLab[] = $row;
    }
}

$qPcAll = mysqli_query($koneksi, "SELECT id, id_lab, kode_pc FROM komputer ORDER BY id_lab ASC, kode_pc ASC, id ASC");
$pcByLab = [];
if ($qPcAll) {
    while ($pcRow = mysqli_fetch_assoc($qPcAll)) {
        $pcByLab[(int) $pcRow['id_lab']][] = [
            'id' => (int) $pcRow['id'],
            'kode_pc' => $pcRow['kode_pc'],
        ];
    }
}

$selIdPc = $hasIdKomputerDmg ? 'lk.id_komputer' : 'NULL AS id_komputer';
$selFas  = $hasFasilitasDmg ? 'lk.fasilitas' : 'NULL AS fasilitas';
$selUrg  = $kolUrgensiDmg !== '' ? "lk.{$kolUrgensiDmg} AS urgensi_val" : "'sedang' AS urgensi_val";
$selDesc = $kolDeskripsiDmg !== '' ? "lk.{$kolDeskripsiDmg} AS deskripsi_val" : "'' AS deskripsi_val";
$selStat = "lk.{$kolStatusDmg} AS status_val";
$selWaktu = in_array('dibuat_pada', $colsDmg, true)
    ? "DATE_FORMAT(lk.dibuat_pada, '%Y-%m-%d %H:%i') AS waktu_lapor"
    : "DATE_FORMAT(NOW(), '%Y-%m-%d %H:%i') AS waktu_lapor";
$orderByDmg = in_array('dibuat_pada', $colsDmg, true) ? 'lk.dibuat_pada DESC, lk.id DESC' : 'lk.id DESC';

$sqlListDmg = "
    SELECT
        lk.id,
        lk.id_lab,
        {$selIdPc},
        {$selFas},
        {$selUrg},
        {$selDesc},
        {$selStat},
        {$selWaktu},
        l.kode_lab,
        l.nama_lab,
        k.kode_pc,
        p.nama_lengkap AS nama_pelapor
    FROM laporan_kerusakan lk
    JOIN laboratorium l ON lk.id_lab = l.id
    LEFT JOIN komputer k ON lk.id_komputer = k.id
    JOIN pengguna p ON lk.{$kolPelaporDmg} = p.id
    ORDER BY {$orderByDmg}
";
$resListDmg = mysqli_query($koneksi, $sqlListDmg);
$daftarLaporan = [];
$statDilaporkan = 0;
$statDiproses   = 0;
$statSelesai    = 0;
if ($resListDmg) {
    while ($rDmg = mysqli_fetch_assoc($resListDmg)) {
        $stVal = strtolower(trim((string) $rDmg['status_val']));
        if ($stVal === 'diproses') $statDiproses++;
        elseif ($stVal === 'selesai') $statSelesai++;
        else $statDilaporkan++;
        $daftarLaporan[] = $rDmg;
    }
}

$jmlPendingRes = 0;
$qPendingRes = mysqli_query($koneksi, "SELECT COUNT(*) AS jml FROM reservasi WHERE status_persetujuan = 'menunggu'");
if ($qPendingRes) {
    $jmlPendingRes = (int) (mysqli_fetch_assoc($qPendingRes)['jml'] ?? 0);
}
$jmlPendingDmg = $statDilaporkan + $statDiproses;
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Maintenance Fasilitas — SIM-LAB TI UNWAHAS</title>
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
        .kpi-mini { background: #fff; border: 1px solid #e2e8f0; border-radius: .95rem; padding: .85rem 1rem; }
        .form-control, .form-select { border-color: #dbe3e0; border-radius: .65rem; font-size: .86rem; }
        .form-control:focus, .form-select:focus { border-color: #059669; box-shadow: 0 0 0 .2rem rgba(5,150,105,.14); }
        .btn-crimson-report { background: #e11d48; border: 0; color: #fff; font-weight: 700; font-size: .88rem; border-radius: .7rem; padding: .68rem 1rem; transition: all .2s ease; }
        .btn-crimson-report:hover { background: #be123c; color: #fff; transform: translateY(-1px); box-shadow: 0 10px 18px -6px rgba(225,29,72,.42); }
        .ticket-card { background: #fff; border: 1px solid #e2e8f0; border-radius: .95rem; padding: 1rem 1.1rem; transition: all .2s ease; }
        .ticket-card:hover { transform: translateY(-2px); border-color: #cbd5e1; box-shadow: 0 10px 20px -12px rgba(15,23,42,.12); }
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
                    <div class="rounded-3 d-flex align-items-center justify-content-center text-white fw-bold shadow-sm float-slow" style="width: 40px; height: 40px; background: linear-gradient(135deg, #059669, #0f766e);">
                        <i class="bi bi-cpu-fill fs-5"></i>
                    </div>
                    <div>
                        <div class="d-flex align-items-center gap-2">
                            <span class="fw-bold text-white fs-6">SIM-LAB TI</span>
                            <span class="badge text-white border border-success border-opacity-40" style="font-size: .63rem; background: rgba(16,185,129,.28);">v2.0</span>
                        </div>
                        <small class="text-secondary d-block" style="font-size: .7rem;">Teknik Informatika UNWAHAS</small>
                    </div>
                </div>

                <div class="profile-box-dark p-2 rounded-3 mb-3">
                    <small class="text-uppercase text-secondary fw-bold d-block px-2 pt-1" style="font-size: .62rem; letter-spacing: .06em;">Sesi Aktif</small>
                    <div class="d-flex align-items-center gap-2 p-2">
                        <div class="rounded-circle text-white fw-bold d-flex align-items-center justify-content-center flex-shrink-0" style="width: 36px; height: 36px; font-size: .82rem; background: linear-gradient(135deg, #059669, #0f766e);">
                            <?= htmlspecialchars($inisialPengguna) ?>
                        </div>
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
                    <a href="jadwal_reservasi.php" class="nav-sidebar-link">
                        <span><i class="bi bi-calendar-check me-2"></i> Jadwal &amp; Reservasi</span>
                        <?php if ($kelompokPeran === 'pengelola' && $jmlPendingRes > 0): ?><span class="badge rounded-pill bg-warning text-dark" style="font-size: .68rem;"><?= $jmlPendingRes ?></span><?php endif; ?>
                    </a>
                    <a href="riwayat.php" class="nav-sidebar-link"><span><i class="bi bi-file-earmark-bar-graph me-2"></i> Riwayat &amp; Laporan</span></a>
                    <a href="kerusakan.php" class="nav-sidebar-link active gear-spin-hover">
                        <span><i class="bi bi-tools me-2"></i> Maintenance Fasilitas</span>
                        <?php if ($jmlPendingDmg > 0): ?><span class="badge rounded-pill bg-danger" style="font-size: .68rem;"><?= $jmlPendingDmg ?></span><?php endif; ?>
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
                    <h1 class="h5 fw-bold mb-0 text-dark" style="font-size: 1.08rem;">Maintenance Fasilitas</h1>
                    <small class="text-muted d-none d-sm-block" style="font-size: .76rem;">Pelaporan kendala perangkat keras dan pelacakan status perbaikan oleh laboran</small>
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
                <div class="col-4"><div class="kpi-mini"><small class="text-muted fw-bold d-block" style="font-size:.68rem;">DILAPORKAN</small><span class="h5 fw-bold text-danger mb-0"><?= $statDilaporkan ?></span></div></div>
                <div class="col-4"><div class="kpi-mini"><small class="text-muted fw-bold d-block" style="font-size:.68rem;">DIPROSES</small><span class="h5 fw-bold text-warning-emphasis mb-0"><?= $statDiproses ?></span></div></div>
                <div class="col-4"><div class="kpi-mini"><small class="text-muted fw-bold d-block" style="font-size:.68rem;">SELESAI</small><span class="h5 fw-bold text-success mb-0"><?= $statSelesai ?></span></div></div>
            </div>

            <div class="row g-4 align-items-start anim-reveal">
                <div class="col-lg-5">
                    <div class="clean-card p-4">
                        <h2 class="h6 fw-bold text-dark mb-1">Laporkan Kerusakan Komputer / Fasilitas</h2>
                        <small class="text-muted d-block mb-3" style="font-size: .78rem;">PC yang dilaporkan otomatis ditandai &ldquo;Dalam Perbaikan&rdquo; agar tidak dipilih pengguna lain</small>

                        <form action="kerusakan.php" method="POST">
                            <input type="hidden" name="aksi" value="lapor_kerusakan">
                            <div class="mb-3">
                                <label for="selectLabKerusakan" class="form-label fw-semibold small text-dark">Laboratorium</label>
                                <select name="id_lab" id="selectLabKerusakan" class="form-select py-2" onchange="muatUnitLab()" required>
                                    <?php foreach ($daftarLab as $lab): ?>
                                        <option value="<?= (int) $lab['id'] ?>"><?= htmlspecialchars($lab['nama_lab']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="row g-2.5 mb-3">
                                <div class="col-sm-6">
                                    <label for="selectUnitKerusakan" class="form-label fw-semibold small text-dark">Unit PC / Fasilitas</label>
                                    <select name="target_unit" id="selectUnitKerusakan" class="form-select py-2" required></select>
                                </div>
                                <div class="col-sm-6">
                                    <label for="selectUrgensi" class="form-label fw-semibold small text-dark">Tingkat Urgensi</label>
                                    <select name="tingkat_urgensi" id="selectUrgensi" class="form-select py-2" required>
                                        <option value="rendah">Rendah (Minor)</option>
                                        <option value="sedang" selected>Sedang (Mengganggu)</option>
                                        <option value="tinggi">Tinggi (Kritis / Mati)</option>
                                    </select>
                                </div>
                            </div>
                            <div class="mb-3">
                                <label for="deskripsiKendala" class="form-label fw-semibold small text-dark">Deskripsi Kendala</label>
                                <textarea name="deskripsi_kendala" id="deskripsiKendala" rows="3" class="form-control" placeholder="Jelaskan kendala perangkat keras, jaringan, atau software..." required></textarea>
                            </div>
                            <button type="submit" class="btn btn-crimson-report w-100 rounded-3"><i class="bi bi-exclamation-circle me-1"></i> Kirim Laporan Kerusakan</button>
                        </form>
                    </div>
                </div>

                <div class="col-lg-7">
                    <div class="clean-card p-4">
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                            <div>
                                <h2 class="h6 fw-bold text-dark mb-0.5">Daftar Tiket Pemeliharaan &amp; Perbaikan</h2>
                                <small class="text-muted" style="font-size: .78rem;">Pelacakan status oleh Petugas Lab / Asisten Lab</small>
                            </div>
                            <div class="d-flex align-items-center gap-2">
                                <select id="filterStatusTiket" class="form-select form-select-sm rounded-3" style="width: auto;" onchange="filterTiket()">
                                    <option value="">Semua Status</option>
                                    <option value="dilaporkan">Dilaporkan</option>
                                    <option value="diproses">Diproses</option>
                                    <option value="selesai">Selesai</option>
                                </select>
                                <span class="badge bg-light text-dark border px-3 py-2 rounded-pill fw-semibold" style="font-size: .76rem;"><?= count($daftarLaporan) ?> Laporan</span>
                            </div>
                        </div>

                        <div class="d-flex flex-column gap-3" style="max-height: 580px; overflow-y: auto;">
                            <?php if (empty($daftarLaporan)): ?>
                                <div class="text-center py-5 text-muted small border rounded-3 bg-light bg-opacity-50"><i class="bi bi-tools fs-3 d-block mb-2 opacity-50"></i>Belum ada tiket laporan kerusakan fasilitas.</div>
                            <?php else: ?>
                                <?php foreach ($daftarLaporan as $lap): ?>
                                    <?php
                                    $stLap = strtolower(trim((string) $lap['status_val']));
                                    $badgeLap = match ($stLap) {
                                        'diproses' => '<span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle rounded-pill px-2.5 py-1 fw-bold" style="font-size:.68rem;">DIPROSES</span>',
                                        'selesai' => '<span class="badge bg-success-subtle text-success border border-success-subtle rounded-pill px-2.5 py-1 fw-bold" style="font-size:.68rem;">SELESAI</span>',
                                        default => '<span class="badge bg-danger-subtle text-danger border border-danger-subtle rounded-pill px-2.5 py-1 fw-bold" style="font-size:.68rem;">DILAPORKAN</span>',
                                    };
                                    $urgLabel = match (strtolower(trim((string) $lap['urgensi_val']))) {
                                        'rendah', 'low' => 'Rendah',
                                        'tinggi', 'high', 'kritis' => 'Tinggi',
                                        default => 'Sedang',
                                    };
                                    $unitText = !empty($lap['kode_pc']) ? $lap['kode_pc'] : (!empty($lap['fasilitas']) ? $lap['fasilitas'] : 'Fasilitas Lab');
                                    ?>
                                    <div class="ticket-card tiket-item d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-3" data-status="<?= htmlspecialchars($stLap) ?>">
                                        <div>
                                            <div class="d-flex flex-wrap align-items-center gap-2 mb-1.5">
                                                <span class="badge bg-dark text-white rounded-2 px-2.5 py-1" style="font-size:.7rem;"><?= htmlspecialchars($lap['kode_lab']) ?> &bull; <?= htmlspecialchars($unitText) ?></span>
                                                <?= $badgeLap ?>
                                                <span class="text-muted fw-semibold" style="font-size:.74rem;">Urgensi: <?= htmlspecialchars($urgLabel) ?></span>
                                            </div>
                                            <div class="fw-semibold text-dark mb-1" style="font-size:.88rem;"><?= htmlspecialchars($lap['deskripsi_val']) ?></div>
                                            <div class="text-muted" style="font-size:.74rem;">Pelapor: <?= htmlspecialchars($lap['nama_pelapor']) ?> &bull; <?= htmlspecialchars($lap['waktu_lapor']) ?></div>
                                        </div>

                                        <?php if ($kelompokPeran === 'pengelola' && $stLap !== 'selesai'): ?>
                                            <div class="d-flex flex-wrap gap-2 flex-shrink-0">
                                                <?php if ($stLap === 'dilaporkan'): ?>
                                                    <form action="kerusakan.php" method="POST" class="d-inline">
                                                        <input type="hidden" name="aksi" value="ubah_status_perbaikan">
                                                        <input type="hidden" name="id_laporan" value="<?= (int) $lap['id'] ?>">
                                                        <input type="hidden" name="status_baru" value="diproses">
                                                        <button type="submit" class="btn btn-warning text-dark btn-sm rounded-3 fw-bold px-3">Proses Perbaikan</button>
                                                    </form>
                                                <?php endif; ?>
                                                <form action="kerusakan.php" method="POST" class="d-inline">
                                                    <input type="hidden" name="aksi" value="ubah_status_perbaikan">
                                                    <input type="hidden" name="id_laporan" value="<?= (int) $lap['id'] ?>">
                                                    <input type="hidden" name="status_baru" value="selesai">
                                                    <button type="submit" class="btn btn-success btn-sm rounded-3 fw-bold px-3">Tandai Selesai</button>
                                                </form>
                                            </div>
                                        <?php endif; ?>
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
        const dataPcPerLab = <?= json_encode($pcByLab, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
        function toggleSidebar() { document.getElementById('sidebarMenu').classList.toggle('show-mobile'); document.getElementById('mobileBackdrop').classList.toggle('d-none'); }
        function muatUnitLab() {
            const labSelect = document.getElementById('selectLabKerusakan');
            const unitSelect = document.getElementById('selectUnitKerusakan');
            if (!labSelect || !unitSelect) return;
            unitSelect.innerHTML = '';
            (dataPcPerLab[labSelect.value] || []).forEach((pc) => {
                const opt = document.createElement('option');
                opt.value = 'pc:' + pc.id;
                opt.textContent = pc.kode_pc;
                unitSelect.appendChild(opt);
            });
            ['Proyektor / LCD Utama', 'AC Ruangan Lab', 'Switch / Jaringan Lab', 'Meja & Kursi Praktikum'].forEach((fas) => {
                const opt = document.createElement('option');
                opt.value = 'fas:' + fas;
                opt.textContent = fas;
                unitSelect.appendChild(opt);
            });
        }
        function filterTiket() {
            const st = (document.getElementById('filterStatusTiket')?.value || '').toLowerCase();
            document.querySelectorAll('.tiket-item').forEach((el) => {
                el.style.display = (!st || el.getAttribute('data-status') === st) ? '' : 'none';
            });
        }
        muatUnitLab();
        setInterval(() => { document.getElementById('liveClock').textContent = new Date().toLocaleTimeString('id-ID', { hour12: false }) + ' WIB'; }, 1000);
    </script>
</body>
</html>
