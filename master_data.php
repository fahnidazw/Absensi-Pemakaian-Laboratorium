<?php
session_start();
require_once __DIR__ . '/config/koneksi.php';

if (empty($_SESSION['pengguna_id'])) {
    $_SESSION['flash_error'] = 'Silakan login terlebih dahulu untuk mengakses Master Lab & Pengguna.';
    header('Location: login.php');
    exit;
}

$idPengguna         = (int) $_SESSION['pengguna_id'];
$nomorIndukPengguna = $_SESSION['nomor_induk'] ?? '-';
$namaPengguna       = $_SESSION['nama_lengkap'] ?? 'Budi Santoso, S.Kom';
$peranAsli          = $_SESSION['peran'] ?? 'petugas';

$kelompokPeran = in_array($peranAsli, ['admin', 'petugas', 'asisten'], true)
    ? 'pengelola'
    : 'pengguna';

if ($kelompokPeran !== 'pengelola') {
    $_SESSION['flash_error'] = 'Halaman Master Lab & Pengguna khusus untuk Pengelola Lab.';
    header('Location: dashboard.php');
    exit;
}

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

function catatLogAktivitas(mysqli $db, int $pelakuId, string $aksi, string $entitas, string $idEntitas, string $keterangan): void
{
    $stmt = mysqli_prepare(
        $db,
        "INSERT INTO log_aktivitas (id_pelaku, aksi, nama_entitas, id_entitas, keterangan) VALUES (?, ?, ?, ?, ?)"
    );
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, 'issss', $pelakuId, $aksi, $entitas, $idEntitas, $keterangan);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
    }
}

// Deteksi kolom opsional pada tabel laboratorium
$colsLab = [];
$qColsLab = mysqli_query($koneksi, "SHOW COLUMNS FROM laboratorium");
if ($qColsLab) {
    while ($cL = mysqli_fetch_assoc($qColsLab)) {
        $colsLab[] = $cL['Field'];
    }
}
$kolTokenQr = null;
foreach (['token_qr', 'qr_token', 'kode_qr', 'token_validasi'] as $candQr) {
    if (in_array($candQr, $colsLab, true)) {
        $kolTokenQr = $candQr;
        break;
    }
}
$hasStatusLab = in_array('status_lab', $colsLab, true);

// Handle POST Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $aksi = $_POST['aksi'] ?? '';

    if ($aksi === 'reset_token_qr') {
        $idLabTarget = (int) ($_POST['id_lab'] ?? 0);
        if ($idLabTarget > 0) {
            $stmtLab = mysqli_prepare($koneksi, "SELECT id, kode_lab FROM laboratorium WHERE id = ? LIMIT 1");
            mysqli_stmt_bind_param($stmtLab, 'i', $idLabTarget);
            mysqli_stmt_execute($stmtLab);
            $labRow = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtLab));
            mysqli_stmt_close($stmtLab);

            if ($labRow) {
                $prefix = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $labRow['kode_lab']), -3) ?: 'LAB');
                $tokenBaru = $prefix . '-' . date('dm') . '-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 3));

                if ($kolTokenQr !== null) {
                    $stmtUpdQr = mysqli_prepare($koneksi, "UPDATE laboratorium SET {$kolTokenQr} = ? WHERE id = ?");
                    mysqli_stmt_bind_param($stmtUpdQr, 'si', $tokenBaru, $idLabTarget);
                    mysqli_stmt_execute($stmtUpdQr);
                    mysqli_stmt_close($stmtUpdQr);
                }

                catatLogAktivitas(
                    $koneksi,
                    $idPengguna,
                    'RESET_TOKEN_QR',
                    'laboratorium',
                    (string) $idLabTarget,
                    'Reset token QR ' . $labRow['kode_lab'] . ' menjadi ' . $tokenBaru
                );
                $_SESSION['flash_success'] = 'Token QR untuk ' . $labRow['kode_lab'] . ' diperbarui menjadi ' . $tokenBaru . '.';
            }
        }
        header('Location: master_data.php');
        exit;
    }

    if ($aksi === 'tambah_lab') {
        $kodeLab   = strtoupper(trim($_POST['kode_lab'] ?? ''));
        $namaLab   = trim($_POST['nama_lab'] ?? '');
        $lokasiLab = trim($_POST['lokasi'] ?? '');
        $kapasitas = max(1, (int) ($_POST['kapasitas'] ?? 16));

        if ($kodeLab === '' || $namaLab === '' || $lokasiLab === '') {
            $_SESSION['flash_error'] = 'Kode lab, nama laboratorium, dan lokasi wajib diisi.';
        } else {
            $prefix = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $kodeLab), -3) ?: 'LAB');
            $tokenAwal = $prefix . '-' . date('dm') . '-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 3));

            $colsIns = ['kode_lab', 'nama_lab', 'lokasi', 'kapasitas'];
            $typesIns = 'sssi';
            $paramsIns = [$kodeLab, $namaLab, $lokasiLab, $kapasitas];

            if ($kolTokenQr !== null) {
                $colsIns[] = $kolTokenQr;
                $typesIns .= 's';
                $paramsIns[] = $tokenAwal;
            }
            if ($hasStatusLab) {
                $colsIns[] = 'status_lab';
                $typesIns .= 's';
                $paramsIns[] = 'aktif';
            }

            $ph = implode(', ', array_fill(0, count($colsIns), '?'));
            $stmtInsLab = mysqli_prepare($koneksi, 'INSERT INTO laboratorium (' . implode(', ', $colsIns) . ') VALUES (' . $ph . ')');
            if ($stmtInsLab) {
                mysqli_stmt_bind_param($stmtInsLab, $typesIns, ...$paramsIns);
                if (mysqli_stmt_execute($stmtInsLab)) {
                    $newLabId = mysqli_insert_id($koneksi);
                    // Otomatis generate unit PC sesuai kapasitas (maks 40 agar aman)
                    $jmlPcGenerate = min($kapasitas, 40);
                    $stmtPcGen = mysqli_prepare($koneksi, "INSERT INTO komputer (id_lab, kode_pc, spesifikasi, status_pc) VALUES (?, ?, 'Core i7 / 16GB RAM / SSD 512GB', 'tersedia')");
                    if ($stmtPcGen) {
                        for ($i = 1; $i <= $jmlPcGenerate; $i++) {
                            $kodePc = sprintf('PC-%02d', $i);
                            mysqli_stmt_bind_param($stmtPcGen, 'is', $newLabId, $kodePc);
                            mysqli_stmt_execute($stmtPcGen);
                        }
                        mysqli_stmt_close($stmtPcGen);
                    }
                    catatLogAktivitas($koneksi, $idPengguna, 'TAMBAH_LAB', 'laboratorium', (string) $newLabId, 'Menambahkan ruangan ' . $kodeLab . ' (' . $namaLab . ')');
                    $_SESSION['flash_success'] = 'Ruangan ' . $kodeLab . ' berhasil ditambahkan beserta ' . $jmlPcGenerate . ' unit PC.';
                } else {
                    $_SESSION['flash_error'] = 'Gagal menambah ruangan lab: ' . mysqli_error($koneksi);
                }
                mysqli_stmt_close($stmtInsLab);
            }
        }
        header('Location: master_data.php');
        exit;
    }

    if ($aksi === 'tambah_pengguna') {
        $nim       = trim($_POST['nomor_induk'] ?? '');
        $namaLkp   = trim($_POST['nama_lengkap'] ?? '');
        $emailInst = trim($_POST['email'] ?? '');
        $peranBaru = strtolower(trim($_POST['peran'] ?? 'mahasiswa'));
        $passRaw   = (string) ($_POST['password'] ?? 'unwahas123');

        $allowedRoles = ['admin', 'petugas', 'asisten', 'dosen', 'mahasiswa'];
        if (!in_array($peranBaru, $allowedRoles, true)) {
            $peranBaru = 'mahasiswa';
        }

        if ($nim === '' || $namaLkp === '') {
            $_SESSION['flash_error'] = 'NIM / NIDN / NPP dan Nama Lengkap wajib diisi.';
        } else {
            $passHash = password_hash($passRaw !== '' ? $passRaw : 'unwahas123', PASSWORD_DEFAULT);
            $aktifVal = 1;
            $stmtInsUsr = mysqli_prepare(
                $koneksi,
                "INSERT INTO pengguna (nomor_induk, nama_lengkap, email, password, peran, status_aktif) VALUES (?, ?, ?, ?, ?, ?)"
            );
            if ($stmtInsUsr) {
                mysqli_stmt_bind_param($stmtInsUsr, 'sssssi', $nim, $namaLkp, $emailInst, $passHash, $peranBaru, $aktifVal);
                if (mysqli_stmt_execute($stmtInsUsr)) {
                    $newUsrId = mysqli_insert_id($koneksi);
                    catatLogAktivitas($koneksi, $idPengguna, 'TAMBAH_PENGGUNA', 'pengguna', (string) $newUsrId, 'Tambah akun ' . $namaLkp . ' (' . $peranBaru . ')');
                    $_SESSION['flash_success'] = 'Akun pengguna "' . $namaLkp . '" berhasil dibuat dengan peran ' . strtoupper($peranBaru) . '.';
                } else {
                    $_SESSION['flash_error'] = 'Gagal membuat akun pengguna: ' . mysqli_error($koneksi);
                }
                mysqli_stmt_close($stmtInsUsr);
            }
        }
        header('Location: master_data.php');
        exit;
    }

    if ($aksi === 'update_rbac_pengguna') {
        $targetUsrId = (int) ($_POST['id_pengguna'] ?? 0);
        $roleBaru    = strtolower(trim($_POST['peran'] ?? ''));
        $statusBaru  = isset($_POST['status_aktif']) ? (int) $_POST['status_aktif'] : 1;
        $allowedRoles = ['admin', 'petugas', 'asisten', 'dosen', 'mahasiswa'];

        if ($targetUsrId > 0 && in_array($roleBaru, $allowedRoles, true)) {
            $statusClean = ($statusBaru === 1) ? 1 : 0;
            if ($targetUsrId === $idPengguna && $statusClean === 0) {
                $_SESSION['flash_error'] = 'Anda tidak dapat menonaktifkan akun sendiri yang sedang aktif.';
            } else {
                $stmtUpdUsr = mysqli_prepare($koneksi, "UPDATE pengguna SET peran = ?, status_aktif = ? WHERE id = ?");
                mysqli_stmt_bind_param($stmtUpdUsr, 'sii', $roleBaru, $statusClean, $targetUsrId);
                if (mysqli_stmt_execute($stmtUpdUsr)) {
                    catatLogAktivitas(
                        $koneksi,
                        $idPengguna,
                        'UPDATE_RBAC',
                        'pengguna',
                        (string) $targetUsrId,
                        'Ubah peran akun #' . $targetUsrId . ' menjadi ' . $roleBaru . ' (' . ($statusClean ? 'Aktif' : 'Nonaktif') . ')'
                    );
                    $_SESSION['flash_success'] = 'Hak akses & status akun berhasil diperbarui.';
                } else {
                    $_SESSION['flash_error'] = 'Gagal memperbarui akun pengguna.';
                }
                mysqli_stmt_close($stmtUpdUsr);
            }
        }
        header('Location: master_data.php');
        exit;
    }
}

$flashSukses = $_SESSION['flash_success'] ?? '';
$flashError = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

// Data Master Lab
$selTokenField = $kolTokenQr !== null ? "l.{$kolTokenQr} AS token_qr_val" : "NULL AS token_qr_val";
$qMasterLab = mysqli_query(
    $koneksi,
    "SELECT l.id, l.kode_lab, l.nama_lab, l.lokasi, l.kapasitas, {$selTokenField},
            (SELECT COUNT(*) FROM komputer k WHERE k.id_lab = l.id) AS jumlah_pc
     FROM laboratorium l
     ORDER BY l.id ASC"
);
$daftarMasterLab = [];
$totalKapasitasPc = 0;
if ($qMasterLab) {
    $idxLab = 1;
    $suffixContoh = ['84K', '39M', '72P', '51Q'];
    while ($mRow = mysqli_fetch_assoc($qMasterLab)) {
        $pref = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $mRow['kode_lab']), -3) ?: 'LAB');
        $fallbackToken = $pref . '-' . date('dm') . '-' . ($suffixContoh[($idxLab - 1) % count($suffixContoh)]);
        $mRow['token_tampil'] = !empty($mRow['token_qr_val']) ? $mRow['token_qr_val'] : $fallbackToken;
        $totalKapasitasPc += max((int) $mRow['kapasitas'], (int) $mRow['jumlah_pc']);
        $daftarMasterLab[] = $mRow;
        $idxLab++;
    }
}

// Data Pengguna
$qPengguna = mysqli_query(
    $koneksi,
    "SELECT id, nomor_induk, nama_lengkap, email, peran, status_aktif
     FROM pengguna
     ORDER BY id ASC"
);
$daftarPengguna = [];
$jumlahAkunAktif = 0;
if ($qPengguna) {
    while ($uRow = mysqli_fetch_assoc($qPengguna)) {
        if ((int) ($uRow['status_aktif'] ?? 1) === 1) {
            $jumlahAkunAktif++;
        }
        $daftarPengguna[] = $uRow;
    }
}

// Data Audit Log
$qLog = mysqli_query(
    $koneksi,
    "SELECT la.id, la.aksi, la.keterangan, DATE_FORMAT(la.dibuat_pada, '%H:%i') AS jam_log,
            p.nama_lengkap, p.peran
     FROM log_aktivitas la
     LEFT JOIN pengguna p ON la.id_pelaku = p.id
     ORDER BY la.id DESC
     LIMIT 5"
);
$daftarLog = [];
if ($qLog) {
    while ($lRow = mysqli_fetch_assoc($qLog)) {
        $daftarLog[] = $lRow;
    }
}

$totalLogAll = 0;
$qCountLog = mysqli_query($koneksi, "SELECT COUNT(*) AS jml FROM log_aktivitas");
if ($qCountLog) {
    $totalLogAll = (int) (mysqli_fetch_assoc($qCountLog)['jml'] ?? 0);
}

// Notifikasi dinamis dari database
$notifikasiDinamis = [];
$qNotifRes = mysqli_query(
    $koneksi,
    "SELECT r.judul_kegiatan, DATE_FORMAT(r.waktu_mulai, '%d %b %Y') AS tgl_res,
            DATE_FORMAT(COALESCE(r.dibuat_pada, r.waktu_mulai), '%H:%i') AS jam_notif
     FROM reservasi r
     WHERE r.status_persetujuan = 'menunggu'
     ORDER BY r.id DESC LIMIT 1"
);
if ($qNotifRes && ($nr = mysqli_fetch_assoc($qNotifRes))) {
    $notifikasiDinamis[] = [
        'judul' => 'Reservasi Menunggu Verifikasi',
        'jam'   => ($nr['jam_notif'] ?: '09:10') . ' WIB',
        'teks'  => $nr['judul_kegiatan'] . ' (' . $nr['tgl_res'] . ') menunggu persetujuan.',
    ];
}

$kolStDmg = in_array('status_perbaikan', array_map(fn($c) => $c, [])) ? 'status_perbaikan' : 'status';
$qColsDmgAll = mysqli_query($koneksi, "SHOW COLUMNS FROM laporan_kerusakan");
$colsDmgList = [];
if ($qColsDmgAll) {
    while ($cd = mysqli_fetch_assoc($qColsDmgAll)) {
        $colsDmgList[] = $cd['Field'];
    }
}
$kolStDmg = in_array('status_perbaikan', $colsDmgList, true)
    ? 'status_perbaikan'
    : (in_array('status_laporan', $colsDmgList, true) ? 'status_laporan' : 'status');
$kolDescDmg = in_array('deskripsi_kendala', $colsDmgList, true) ? 'deskripsi_kendala' : (in_array('deskripsi', $colsDmgList, true) ? 'deskripsi' : '');

if (in_array($kolStDmg, $colsDmgList, true)) {
    $selDescPart = $kolDescDmg !== '' ? ", lk.{$kolDescDmg} AS desc_dmg" : ", 'Kendala perangkat terdeteksi' AS desc_dmg";
    $qNotifDmg = mysqli_query(
        $koneksi,
        "SELECT lk.id, l.nama_lab, k.kode_pc{$selDescPart}
         FROM laporan_kerusakan lk
         JOIN laboratorium l ON lk.id_lab = l.id
         LEFT JOIN komputer k ON lk.id_komputer = k.id
         WHERE lk.{$kolStDmg} != 'selesai'
         ORDER BY lk.id DESC LIMIT 1"
    );
    if ($qNotifDmg && ($nd = mysqli_fetch_assoc($qNotifDmg))) {
        $unitLabel = $nd['kode_pc'] ? ($nd['kode_pc'] . ' di ' . $nd['nama_lab']) : $nd['nama_lab'];
        $notifikasiDinamis[] = [
            'judul' => 'Laporan Kerusakan ' . ($nd['kode_pc'] ?: 'Fasilitas'),
            'jam'   => '09:25 WIB',
            'teks'  => $nd['desc_dmg'] . ' pada ' . $unitLabel . '.',
        ];
    }
}

$qNotifOut = mysqli_query(
    $koneksi,
    "SELECT p.nama_lengkap, k.kode_pc, l.nama_lab,
            GREATEST(1, TIMESTAMPDIFF(MINUTE, a.waktu_masuk, a.waktu_keluar)) AS durasi_mnt,
            DATE_FORMAT(a.waktu_keluar, '%H:%i') AS jam_out
     FROM absensi a
     JOIN pengguna p ON a.id_pengguna = p.id
     JOIN laboratorium l ON a.id_lab = l.id
     LEFT JOIN komputer k ON a.id_komputer = k.id
     WHERE a.waktu_keluar IS NOT NULL
     ORDER BY a.id DESC LIMIT 1"
);
if ($qNotifOut && ($no = mysqli_fetch_assoc($qNotifOut))) {
    $pcPart = $no['kode_pc'] ? ($no['kode_pc'] . ', ') : '';
    $notifikasiDinamis[] = [
        'judul' => 'Check-Out Otomatis Terhitung',
        'jam'   => ($no['jam_out'] ?: '09:15') . ' WIB',
        'teks'  => 'Sesi ' . $no['nama_lengkap'] . ' (' . $pcPart . $no['nama_lab'] . ') selesai dengan durasi ' . (int) $no['durasi_mnt'] . ' menit.',
    ];
}

if (empty($notifikasiDinamis)) {
    $notifikasiDinamis = [
        [
            'judul' => 'Reservasi Menunggu Verifikasi',
            'jam'   => '09:10 WIB',
            'teks'  => 'Workshop Computer Vision & Deep Learning (16 Des 2026) menunggu persetujuan.',
        ],
        [
            'judul' => 'Laporan Kerusakan PC-14',
            'jam'   => '09:25 WIB',
            'teks'  => 'Port LAN PC-14 di Lab Jarkom dilaporkan bermasalah dan unit otomatis dikunci.',
        ],
        [
            'judul' => 'Check-Out Otomatis Terhitung',
            'jam'   => '09:15 WIB',
            'teks'  => 'Sesi Aulia Zahra (PC-01, Lab RPL) selesai dengan durasi 105 menit.',
        ],
    ];
}

$qPendingRes = mysqli_query($koneksi, "SELECT COUNT(*) AS jml FROM reservasi WHERE status_persetujuan = 'menunggu'");
$jmlPendingRes = $qPendingRes ? (int) (mysqli_fetch_assoc($qPendingRes)['jml'] ?? 0) : 0;

$jmlPendingDmg = 0;
if (in_array($kolStDmg, $colsDmgList, true)) {
    $qDmgBadge = mysqli_query($koneksi, "SELECT COUNT(*) AS jml FROM laporan_kerusakan WHERE {$kolStDmg} != 'selesai'");
    if ($qDmgBadge) {
        $jmlPendingDmg = (int) (mysqli_fetch_assoc($qDmgBadge)['jml'] ?? 0);
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Master Lab &amp; Pengguna — SIM-LAB TI UNWAHAS</title>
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
        .kpi-card {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 1rem;
            padding: 1rem 1.15rem;
            transition: transform 0.2s ease, box-shadow 0.2s ease;
        }
        .kpi-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 12px 22px -14px rgba(15, 23, 42, 0.14);
        }
        .kpi-icon {
            width: 40px;
            height: 40px;
            border-radius: 0.75rem;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.1rem;
            flex-shrink: 0;
        }

        .btn-emerald-pro {
            background: linear-gradient(90deg, #059669 0%, #0f766e 100%);
            border: 0;
            color: #ffffff;
            font-weight: 600;
            font-size: 0.8rem;
            border-radius: 0.65rem;
            padding: 0.46rem 0.88rem;
            transition: transform 0.2s ease, box-shadow 0.2s ease;
        }
        .btn-emerald-pro:hover {
            color: #ffffff;
            transform: translateY(-1px);
            box-shadow: 0 8px 16px -6px rgba(5, 150, 105, 0.45);
        }

        .master-table thead th {
            font-size: 0.69rem;
            font-weight: 700;
            letter-spacing: 0.04em;
            text-transform: uppercase;
            color: #64748b;
            border-bottom: 1px solid #e2e8f0;
            padding: 0.75rem 0.85rem;
            white-space: nowrap;
        }
        .master-table tbody td {
            padding: 0.82rem 0.85rem;
            vertical-align: middle;
            border-bottom: 1px solid #f1f5f9;
            font-size: 0.83rem;
        }
        .master-table tbody tr:hover {
            background-color: #f9fbfa;
        }
        .token-mono {
            font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
            font-size: 0.78rem;
            color: #334155;
        }
        .btn-reset-qr {
            background: #ffffff;
            border: 1px solid #cbd5e1;
            color: #1e293b;
            font-weight: 600;
            font-size: 0.76rem;
            border-radius: 0.55rem;
            padding: 0.34rem 0.72rem;
            transition: all 0.18s ease;
        }
        .btn-reset-qr:hover {
            background: #ecfdf5;
            border-color: #6ee7b7;
            color: #047857;
        }
        .notif-item {
            border-bottom: 1px solid #f1f5f9;
            padding-bottom: 0.8rem;
            margin-bottom: 0.8rem;
        }
        .notif-item:last-child {
            border-bottom: 0;
            padding-bottom: 0;
            margin-bottom: 0;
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
                    <a href="riwayat.php" class="nav-sidebar-link">
                        <span><i class="bi bi-file-earmark-bar-graph me-2"></i> Riwayat &amp; Laporan</span>
                    </a>
                    <a href="kerusakan.php" class="nav-sidebar-link gear-spin-hover">
                        <span><i class="bi bi-tools me-2"></i> Maintenance Fasilitas</span>
                        <?php if ($jmlPendingDmg > 0): ?>
                            <span class="badge rounded-pill bg-danger" style="font-size: 0.68rem;"><?= $jmlPendingDmg ?></span>
                        <?php endif; ?>
                    </a>
                    <a href="master_data.php" class="nav-sidebar-link active">
                        <span><i class="bi bi-database-fill-gear me-2"></i> Master Lab &amp; Pengguna</span>
                    </a>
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
                    <h1 class="h5 fw-bold mb-0 text-dark" style="font-size: 1.08rem;">Master Lab &amp; Pengguna</h1>
                    <small class="text-muted d-none d-sm-block" style="font-size: 0.76rem;">Pengelolaan data ruangan, unit komputer, dan hak akses akun pengguna</small>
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
            <?php if ($flashSukses !== ''): ?>
                <div class="alert alert-success alert-dismissible fade show rounded-3 shadow-2xs anim-reveal mb-3" role="alert">
                    <i class="bi bi-check-circle-fill me-1"></i> <?= htmlspecialchars($flashSukses) ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <?php if ($flashError !== ''): ?>
                <div class="alert alert-danger alert-dismissible fade show rounded-3 shadow-2xs anim-reveal mb-3" role="alert">
                    <i class="bi bi-exclamation-triangle-fill me-1"></i> <?= htmlspecialchars($flashError) ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <!-- RINGKASAN KPI -->
            <div class="row g-3 mb-4 anim-reveal">
                <div class="col-sm-6 col-xl-3">
                    <div class="kpi-card d-flex align-items-center gap-3">
                        <div class="kpi-icon bg-success-subtle text-success"><i class="bi bi-building-check"></i></div>
                        <div>
                            <div class="text-muted fw-semibold" style="font-size: 0.72rem;">RUANGAN LAB AKTIF</div>
                            <div class="h5 fw-bold text-dark mb-0"><?= count($daftarMasterLab) ?> Ruangan</div>
                        </div>
                    </div>
                </div>
                <div class="col-sm-6 col-xl-3">
                    <div class="kpi-card d-flex align-items-center gap-3">
                        <div class="kpi-icon bg-primary-subtle text-primary"><i class="bi bi-pc-display-horizontal"></i></div>
                        <div>
                            <div class="text-muted fw-semibold" style="font-size: 0.72rem;">TOTAL KAPASITAS PC</div>
                            <div class="h5 fw-bold text-dark mb-0"><?= $totalKapasitasPc ?> Unit</div>
                        </div>
                    </div>
                </div>
                <div class="col-sm-6 col-xl-3">
                    <div class="kpi-card d-flex align-items-center gap-3">
                        <div class="kpi-icon bg-info-subtle text-info-emphasis"><i class="bi bi-people-fill"></i></div>
                        <div>
                            <div class="text-muted fw-semibold" style="font-size: 0.72rem;">AKUN PENGGUNA AKTIF</div>
                            <div class="h5 fw-bold text-dark mb-0"><?= $jumlahAkunAktif ?> / <?= count($daftarPengguna) ?> Akun</div>
                        </div>
                    </div>
                </div>
                <div class="col-sm-6 col-xl-3">
                    <div class="kpi-card d-flex align-items-center gap-3">
                        <div class="kpi-icon bg-warning-subtle text-warning-emphasis"><i class="bi bi-journal-code"></i></div>
                        <div>
                            <div class="text-muted fw-semibold" style="font-size: 0.72rem;">AUDIT LOG TERCATAT</div>
                            <div class="h5 fw-bold text-dark mb-0"><?= $totalLogAll ?> Aktivitas</div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- MASTER DATA RUANGAN LABORATORIUM TI -->
            <section class="clean-card p-4 mb-4 anim-reveal" style="animation-delay: 0.05s;">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                    <div>
                        <h2 class="h6 fw-bold text-dark mb-0.5">Master Data Ruangan Laboratorium TI</h2>
                        <small class="text-muted" style="font-size: 0.78rem;">Daftar ruangan aktif, kapasitas unit PC, dan token QR validasi</small>
                    </div>
                    <button type="button" class="btn btn-emerald-pro d-inline-flex align-items-center gap-1.5" data-bs-toggle="modal" data-bs-target="#modalTambahLab">
                        <i class="bi bi-plus-lg"></i> Tambah Ruangan Lab
                    </button>
                </div>

                <div class="table-responsive">
                    <table class="table master-table mb-0">
                        <thead>
                            <tr>
                                <th>KODE</th>
                                <th>NAMA LABORATORIUM</th>
                                <th>LOKASI</th>
                                <th>KAPASITAS</th>
                                <th>TOKEN QR AKTIF</th>
                                <th class="text-end">AKSI</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($daftarMasterLab)): ?>
                                <tr>
                                    <td colspan="6" class="text-center py-4 text-muted">Belum ada data ruangan laboratorium.</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($daftarMasterLab as $ml): ?>
                                    <tr>
                                        <td class="fw-bold text-dark" style="white-space: nowrap;"><?= htmlspecialchars($ml['kode_lab']) ?></td>
                                        <td class="fw-semibold text-dark"><?= htmlspecialchars($ml['nama_lab']) ?></td>
                                        <td class="text-secondary"><?= htmlspecialchars($ml['lokasi'] ?: 'Gedung Lab TI UNWAHAS') ?></td>
                                        <td class="text-secondary" style="white-space: nowrap;"><?= (int) $ml['kapasitas'] ?> Unit PC</td>
                                        <td style="white-space: nowrap;">
                                            <span class="token-mono me-1"><?= htmlspecialchars($ml['token_tampil']) ?></span>
                                            <button type="button" class="btn btn-link btn-sm p-0 text-secondary" title="Salin Token QR" onclick="salinToken('<?= htmlspecialchars($ml['token_tampil'], ENT_QUOTES) ?>', this)">
                                                <i class="bi bi-copy"></i>
                                            </button>
                                        </td>
                                        <td class="text-end" style="white-space: nowrap;">
                                            <form action="master_data.php" method="POST" class="d-inline">
                                                <input type="hidden" name="aksi" value="reset_token_qr">
                                                <input type="hidden" name="id_lab" value="<?= (int) $ml['id'] ?>">
                                                <button type="submit" class="btn-reset-qr">Reset Token QR</button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>

            <!-- MANAJEMEN AKUN PENGGUNA & HAK AKSES (RBAC) -->
            <section class="clean-card p-4 mb-4 anim-reveal" style="animation-delay: 0.1s;">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                    <div>
                        <h2 class="h6 fw-bold text-dark mb-0.5">Manajemen Akun Pengguna &amp; Hak Akses (RBAC)</h2>
                        <small class="text-muted" style="font-size: 0.78rem;">Pengaturan peran Dosen, Mahasiswa, Petugas Lab, Asisten, dan Admin</small>
                    </div>
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <input type="text" id="filterUserInput" class="form-control form-control-sm rounded-3" style="width: 195px;" placeholder="Cari NIM / nama / email..." onkeyup="filterTabelUser()">
                        <select id="filterRoleSelect" class="form-select form-select-sm rounded-3" style="width: auto;" onchange="filterTabelUser()">
                            <option value="">Semua Peran</option>
                            <option value="admin">Admin</option>
                            <option value="petugas">Petugas Lab</option>
                            <option value="asisten">Asisten Lab</option>
                            <option value="dosen">Dosen</option>
                            <option value="mahasiswa">Mahasiswa</option>
                        </select>
                        <button type="button" class="btn btn-emerald-pro d-inline-flex align-items-center gap-1.5" data-bs-toggle="modal" data-bs-target="#modalTambahUser">
                            <i class="bi bi-person-plus-fill"></i> Tambah Akun
                        </button>
                    </div>
                </div>

                <div class="table-responsive">
                    <table class="table master-table mb-0" id="tabelPenggunaRbac">
                        <thead>
                            <tr>
                                <th>NIM / NIDN / NPP</th>
                                <th>NAMA LENGKAP</th>
                                <th>EMAIL INSTITUSI</th>
                                <th>PERAN (ROLE)</th>
                                <th>STATUS AKUN</th>
                                <th class="text-end">KELOLA RBAC</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($daftarPengguna)): ?>
                                <tr>
                                    <td colspan="6" class="text-center py-4 text-muted">Belum ada akun pengguna terdaftar.</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($daftarPengguna as $usr): ?>
                                    <?php
                                    $roleSlug = strtolower(trim((string) $usr['peran']));
                                    [$roleBadgeClass, $roleLabel] = match ($roleSlug) {
                                        'admin' => ['bg-success-subtle text-success border border-success-subtle', 'Admin'],
                                        'petugas' => ['bg-info-subtle text-info-emphasis border border-info-subtle', 'Petugas Lab'],
                                        'dosen' => ['bg-primary-subtle text-primary border border-primary-subtle', 'Dosen'],
                                        'asisten' => ['bg-warning-subtle text-warning-emphasis border border-warning-subtle', 'Asisten Lab'],
                                        default => ['bg-light text-secondary border', 'Mahasiswa'],
                                    };
                                    $isAktif = ((int) ($usr['status_aktif'] ?? 1)) === 1;
                                    ?>
                                    <tr class="user-row" data-role="<?= htmlspecialchars($roleSlug) ?>" data-search="<?= htmlspecialchars(strtolower($usr['nomor_induk'] . ' ' . $usr['nama_lengkap'] . ' ' . ($usr['email'] ?? ''))) ?>">
                                        <td class="token-mono" style="white-space: nowrap;"><?= htmlspecialchars($usr['nomor_induk']) ?></td>
                                        <td class="fw-bold text-dark"><?= htmlspecialchars($usr['nama_lengkap']) ?></td>
                                        <td class="text-secondary"><?= htmlspecialchars($usr['email'] ?: '-') ?></td>
                                        <td style="white-space: nowrap;">
                                            <span class="badge <?= $roleBadgeClass ?> rounded-pill px-2.5 py-1 fw-semibold" style="font-size: 0.72rem;">
                                                <?= htmlspecialchars($roleLabel) ?>
                                            </span>
                                        </td>
                                        <td style="white-space: nowrap;">
                                            <?php if ($isAktif): ?>
                                                <span class="text-success fw-semibold" style="font-size: 0.78rem;">&bull; Aktif</span>
                                            <?php else: ?>
                                                <span class="text-danger fw-semibold" style="font-size: 0.78rem;">&bull; Nonaktif</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-end" style="white-space: nowrap;">
                                            <button type="button" class="btn-reset-qr" onclick='bukaModalRbac(<?= json_encode([
                                                'id' => (int) $usr['id'],
                                                'nama' => $usr['nama_lengkap'],
                                                'nim' => $usr['nomor_induk'],
                                                'peran' => $roleSlug,
                                                'status_aktif' => $isAktif ? 1 : 0,
                                            ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)'>
                                                <i class="bi bi-sliders me-1"></i>Atur Peran
                                            </button>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>

            <!-- NOTIFIKASI SISTEM TERBARU & AUDIT LOG AKTIVITAS SISTEM -->
            <div id="sql-db" class="row g-4 anim-reveal" style="animation-delay: 0.14s;">
                <div class="col-lg-6">
                    <div class="clean-card p-4 h-100">
                        <h2 class="h6 fw-bold text-dark mb-0.5">Notifikasi Sistem Terbaru</h2>
                        <small class="text-muted d-block mb-3" style="font-size: 0.78rem;">Pembaruan status reservasi, tiket PC, dan sesi absensi</small>

                        <?php foreach ($notifikasiDinamis as $ntf): ?>
                            <div class="notif-item">
                                <div class="d-flex justify-content-between align-items-baseline gap-2">
                                    <span class="fw-bold text-dark" style="font-size: 0.84rem;"><?= htmlspecialchars($ntf['judul']) ?></span>
                                    <span class="text-muted" style="font-size: 0.72rem;"><?= htmlspecialchars($ntf['jam']) ?></span>
                                </div>
                                <div class="text-secondary mt-0.5" style="font-size: 0.78rem;">
                                    <?= htmlspecialchars($ntf['teks']) ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div class="col-lg-6">
                    <div class="clean-card p-4 h-100">
                        <h2 class="h6 fw-bold text-dark mb-0.5">Audit Log Aktivitas Sistem</h2>
                        <small class="text-muted d-block mb-3" style="font-size: 0.78rem;">Jejak perubahan data dan tindakan penting pengguna</small>

                        <?php if (!empty($daftarLog)): ?>
                            <?php foreach ($daftarLog as $lg): ?>
                                <div class="notif-item">
                                    <div class="d-flex justify-content-between align-items-baseline gap-2">
                                        <div class="d-flex flex-wrap align-items-center gap-1.5">
                                            <span class="badge bg-light text-dark border rounded-2 px-2 py-0.5" style="font-family: ui-monospace, monospace; font-size: 0.68rem;">
                                                <?= htmlspecialchars($lg['aksi']) ?>
                                            </span>
                                            <span class="fw-bold text-dark" style="font-size: 0.82rem;">
                                                <?= htmlspecialchars($lg['nama_lengkap'] ?: 'Sistem') ?>
                                            </span>
                                            <?php if (!empty($lg['peran'])): ?>
                                                <span class="text-muted" style="font-size: 0.74rem;">(<?= ucfirst(htmlspecialchars($lg['peran'])) ?>)</span>
                                            <?php endif; ?>
                                        </div>
                                        <span class="text-muted" style="font-size: 0.72rem; white-space: nowrap;"><?= htmlspecialchars($lg['jam_log']) ?> WIB</span>
                                    </div>
                                    <div class="text-secondary mt-1" style="font-size: 0.78rem;">
                                        <?= htmlspecialchars($lg['keterangan']) ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <div class="notif-item">
                                <div class="d-flex justify-content-between align-items-baseline gap-2">
                                    <div>
                                        <span class="badge bg-light text-dark border rounded-2 px-2 py-0.5" style="font-family: ui-monospace, monospace; font-size: 0.68rem;">UPDATE_PC_STATUS</span>
                                        <span class="fw-bold text-dark" style="font-size: 0.82rem;">Budi Santoso, S.Kom</span>
                                        <span class="text-muted" style="font-size: 0.74rem;">(Petugas Lab)</span>
                                    </div>
                                    <span class="text-muted" style="font-size: 0.72rem;">08:45 WIB</span>
                                </div>
                                <div class="text-secondary mt-1" style="font-size: 0.78rem;">
                                    Status diubah menjadi PERBAIKAN sesuai tiket MNT-01 &mdash; LAB-RPL / PC-11
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </main>
    </div>

    <!-- MODAL TAMBAH RUANGAN LAB -->
    <div class="modal fade" id="modalTambahLab" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content border-0 rounded-4 shadow-lg">
                <form action="master_data.php" method="POST">
                    <input type="hidden" name="aksi" value="tambah_lab">
                    <div class="modal-header border-bottom">
                        <h5 class="modal-title fw-bold">Tambah Ruangan Laboratorium</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body p-4">
                        <div class="mb-3">
                            <label class="form-label fw-semibold small">Kode Laboratorium</label>
                            <input type="text" name="kode_lab" class="form-control rounded-3" placeholder="Contoh: LAB-SE" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label fw-semibold small">Nama Laboratorium</label>
                            <input type="text" name="nama_lab" class="form-control rounded-3" placeholder="Contoh: Lab Rekayasa Perangkat Lunak" required>
                        </div>
                        <div class="row g-2.5">
                            <div class="col-sm-7">
                                <label class="form-label fw-semibold small">Lokasi Gedung / Lantai</label>
                                <input type="text" name="lokasi" class="form-control rounded-3" placeholder="Gedung Dekanat Lt. 2" required>
                            </div>
                            <div class="col-sm-5">
                                <label class="form-label fw-semibold small">Kapasitas Unit PC</label>
                                <input type="number" name="kapasitas" class="form-control rounded-3" min="1" max="40" value="16" required>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer border-top">
                        <button type="button" class="btn btn-light border rounded-3" data-bs-dismiss="modal">Batal</button>
                        <button type="submit" class="btn btn-emerald-pro">Simpan Ruangan</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- MODAL TAMBAH AKUN PENGGUNA -->
    <div class="modal fade" id="modalTambahUser" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content border-0 rounded-4 shadow-lg">
                <form action="master_data.php" method="POST">
                    <input type="hidden" name="aksi" value="tambah_pengguna">
                    <div class="modal-header border-bottom">
                        <h5 class="modal-title fw-bold">Tambah Akun Pengguna</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body p-4">
                        <div class="mb-3">
                            <label class="form-label fw-semibold small">NIM / NIDN / NPP</label>
                            <input type="text" name="nomor_induk" class="form-control rounded-3" placeholder="Contoh: 22106051099" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label fw-semibold small">Nama Lengkap</label>
                            <input type="text" name="nama_lengkap" class="form-control rounded-3" placeholder="Nama lengkap pengguna" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label fw-semibold small">Email Institusi</label>
                            <input type="email" name="email" class="form-control rounded-3" placeholder="nama@unwahas.ac.id">
                        </div>
                        <div class="row g-2.5">
                            <div class="col-sm-6">
                                <label class="form-label fw-semibold small">Peran (Role)</label>
                                <select name="peran" class="form-select rounded-3">
                                    <option value="mahasiswa">Mahasiswa</option>
                                    <option value="dosen">Dosen</option>
                                    <option value="asisten">Asisten Lab</option>
                                    <option value="petugas">Petugas Lab</option>
                                    <option value="admin">Admin</option>
                                </select>
                            </div>
                            <div class="col-sm-6">
                                <label class="form-label fw-semibold small">Password Awal</label>
                                <input type="password" name="password" class="form-control rounded-3" value="unwahas123">
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer border-top">
                        <button type="button" class="btn btn-light border rounded-3" data-bs-dismiss="modal">Batal</button>
                        <button type="submit" class="btn btn-emerald-pro">Buat Akun</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- MODAL ATUR RBAC PENGGUNA -->
    <div class="modal fade" id="modalRbacUser" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content border-0 rounded-4 shadow-lg">
                <form action="master_data.php" method="POST">
                    <input type="hidden" name="aksi" value="update_rbac_pengguna">
                    <input type="hidden" name="id_pengguna" id="rbacIdPengguna" value="">
                    <div class="modal-header border-bottom">
                        <div>
                            <h5 class="modal-title fw-bold mb-0">Pengaturan Hak Akses (RBAC)</h5>
                            <small class="text-muted" id="rbacInfoPengguna">-</small>
                        </div>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body p-4">
                        <div class="mb-3">
                            <label class="form-label fw-semibold small">Peran (Role)</label>
                            <select name="peran" id="rbacSelectPeran" class="form-select rounded-3">
                                <option value="admin">Admin</option>
                                <option value="petugas">Petugas Lab</option>
                                <option value="asisten">Asisten Lab</option>
                                <option value="dosen">Dosen</option>
                                <option value="mahasiswa">Mahasiswa</option>
                            </select>
                        </div>
                        <div>
                            <label class="form-label fw-semibold small">Status Akun</label>
                            <select name="status_aktif" id="rbacSelectStatus" class="form-select rounded-3">
                                <option value="1">Aktif</option>
                                <option value="0">Nonaktif</option>
                            </select>
                        </div>
                    </div>
                    <div class="modal-footer border-top">
                        <button type="button" class="btn btn-light border rounded-3" data-bs-dismiss="modal">Batal</button>
                        <button type="submit" class="btn btn-emerald-pro">Simpan Perubahan</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        function toggleSidebar() {
            document.getElementById('sidebarMenu').classList.toggle('show-mobile');
            document.getElementById('mobileBackdrop').classList.toggle('d-none');
        }

        function salinToken(token, btn) {
            if (navigator.clipboard) {
                navigator.clipboard.writeText(token);
            }
            const icon = btn.querySelector('i');
            if (icon) {
                icon.className = 'bi bi-check2 text-success fw-bold';
                setTimeout(() => { icon.className = 'bi bi-copy'; }, 1400);
            }
        }

        function filterTabelUser() {
            const q = (document.getElementById('filterUserInput')?.value || '').toLowerCase().trim();
            const role = (document.getElementById('filterRoleSelect')?.value || '').toLowerCase().trim();
            document.querySelectorAll('#tabelPenggunaRbac tbody tr.user-row').forEach((tr) => {
                const hay = tr.getAttribute('data-search') || '';
                const r = tr.getAttribute('data-role') || '';
                const matchQ = q === '' || hay.includes(q);
                const matchR = role === '' || r === role;
                tr.style.display = (matchQ && matchR) ? '' : 'none';
            });
        }

        const bsRbacModal = new bootstrap.Modal(document.getElementById('modalRbacUser'));
        function bukaModalRbac(usr) {
            document.getElementById('rbacIdPengguna').value = usr.id;
            document.getElementById('rbacInfoPengguna').textContent = usr.nama + ' (' + usr.nim + ')';
            document.getElementById('rbacSelectPeran').value = usr.peran || 'mahasiswa';
            document.getElementById('rbacSelectStatus').value = String(usr.status_aktif ?? 1);
            bsRbacModal.show();
        }

        setInterval(() => {
            const now = new Date();
            document.getElementById('liveClock').textContent = now.toLocaleTimeString('id-ID', { hour12: false }) + ' WIB';
        }, 1000);
    </script>
</body>
</html>
