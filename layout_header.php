<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/config/koneksi.php';

if (!isset($_SESSION['notif_dibaca_ids']) || !is_array($_SESSION['notif_dibaca_ids'])) {
    $_SESSION['notif_dibaca_ids'] = [];
}

$pageTitle    = $pageTitle ?? 'SIM-LAB TI UNWAHAS';
$pageHeading  = $pageHeading ?? 'SIM-LAB TI';
$pageSubtitle = $pageSubtitle ?? 'Sistem Informasi Manajemen Laboratorium Teknik Informatika UNWAHAS';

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
    'admin'   => 'Admin',
    'petugas' => 'Petugas / Laboran',
    'asisten' => 'Asisten Lab',
    'dosen'   => 'Dosen',
    default   => 'Mahasiswa',
};

$labelKelompokPeran = $kelompokPeran === 'pengelola'
    ? 'Petugas / Laboran'
    : ucfirst($peranAsli);

$inisialPengguna = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $namaPengguna), 0, 2) ?: 'BS');

// Handle tandai notifikasi sudah dibaca (AJAX JSON / POST)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['aksi_notif'])) {
    $aksiNotif = $_POST['aksi_notif'];
    $allIdsPost = [];
    if (!empty($_POST['semua_id_notif']) && is_array($_POST['semua_id_notif'])) {
        foreach ($_POST['semua_id_notif'] as $sid) {
            $cleanId = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $sid);
            if ($cleanId !== '') {
                $allIdsPost[] = $cleanId;
            }
        }
    }

    if ($aksiNotif === 'baca_satu') {
        $nid = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($_POST['id_notif'] ?? ''));
        if ($nid !== '' && !in_array($nid, $_SESSION['notif_dibaca_ids'], true)) {
            $_SESSION['notif_dibaca_ids'][] = $nid;
        }
    } elseif ($aksiNotif === 'baca_semua') {
        foreach ($allIdsPost as $aid) {
            if (!in_array($aid, $_SESSION['notif_dibaca_ids'], true)) {
                $_SESSION['notif_dibaca_ids'][] = $aid;
            }
        }
    }

    $sisaBelumDibaca = 0;
    if (!empty($allIdsPost)) {
        foreach ($allIdsPost as $aid) {
            if (!in_array($aid, $_SESSION['notif_dibaca_ids'], true)) {
                $sisaBelumDibaca++;
            }
        }
    }

    if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
        header('Content-Type: application/json');
        echo json_encode([
            'ok'           => true,
            'dibaca_ids'   => array_values($_SESSION['notif_dibaca_ids']),
            'belum_dibaca' => $sisaBelumDibaca,
        ]);
        exit;
    }

    header('Location: ' . $_SERVER['REQUEST_URI']);
    exit;
}

// Handle laporkan kendala / panggil teknisi dari tombol header
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['aksi_panggil_teknisi'] ?? '') === 'kirim_panggilan_pc') {
    $idLabPanggil = (int) ($_POST['id_lab_panggil'] ?? 0);
    $idPcPanggil  = (int) ($_POST['id_pc_panggil'] ?? 0);
    $modePanggil  = ($_POST['mode_panggil'] ?? 'rusak') === 'panggil' ? 'panggil' : 'rusak';
    $catatanPc    = trim($_POST['catatan_pc'] ?? '');

    if ($idLabPanggil > 0 && isset($koneksi) && $koneksi instanceof mysqli) {
        $pelakuId = $idPengguna > 0 ? $idPengguna : 1;
        $labelAksi = $modePanggil === 'panggil'
            ? 'Panggil Teknisi ke PC'
            : 'PC Rusak / Kendala Darurat';
        $detailFinal = $catatanPc !== '' ? $catatanPc : ($labelAksi . ' — teknisi diminta segera menuju lokasi.');

        $colsD = [];
        $qCD = mysqli_query($koneksi, "SHOW COLUMNS FROM laporan_kerusakan");
        if ($qCD) {
            while ($rCD = mysqli_fetch_assoc($qCD)) {
                $colsD[] = $rCD['Field'];
            }
        }

        if (!empty($colsD)) {
            $kolPel  = in_array('id_pelapor', $colsD, true) ? 'id_pelapor' : (in_array('id_pengguna', $colsD, true) ? 'id_pengguna' : '');
            $kolUrg  = in_array('tingkat_urgensi', $colsD, true) ? 'tingkat_urgensi' : (in_array('urgensi', $colsD, true) ? 'urgensi' : '');
            $kolDesc = in_array('deskripsi_kendala', $colsD, true) ? 'deskripsi_kendala' : (in_array('deskripsi', $colsD, true) ? 'deskripsi' : '');
            $kolSt   = in_array('status_perbaikan', $colsD, true) ? 'status_perbaikan' : (in_array('status_laporan', $colsD, true) ? 'status_laporan' : (in_array('status', $colsD, true) ? 'status' : ''));

            $insCols  = ['id_lab'];
            $insTypes = 'i';
            $insVals  = [$idLabPanggil];

            if ($kolPel !== '') {
                $insCols[]  = $kolPel;
                $insTypes  .= 'i';
                $insVals[]  = $pelakuId;
            }
            if (in_array('id_komputer', $colsD, true)) {
                $insCols[]  = 'id_komputer';
                $insTypes  .= 'i';
                $insVals[]  = $idPcPanggil > 0 ? $idPcPanggil : null;
            }
            if ($kolUrg !== '') {
                $insCols[]  = $kolUrg;
                $insTypes  .= 's';
                $insVals[]  = 'tinggi';
            }
            if ($kolDesc !== '') {
                $insCols[]  = $kolDesc;
                $insTypes  .= 's';
                $insVals[]  = '[' . strtoupper($modePanggil) . '] ' . $detailFinal;
            }
            if ($kolSt !== '') {
                $insCols[]  = $kolSt;
                $insTypes  .= 's';
                $insVals[]  = 'dilaporkan';
            }

            $ph = implode(', ', array_fill(0, count($insCols), '?'));
            $stmtD = mysqli_prepare($koneksi, 'INSERT INTO laporan_kerusakan (' . implode(', ', $insCols) . ') VALUES (' . $ph . ')');
            if ($stmtD) {
                mysqli_stmt_bind_param($stmtD, $insTypes, ...$insVals);
                mysqli_stmt_execute($stmtD);
                mysqli_stmt_close($stmtD);
            }
        }

        if ($idPcPanggil > 0) {
            $statusBaruPc = $modePanggil === 'rusak' ? 'rusak' : 'perbaikan';
            $stmtPc = mysqli_prepare($koneksi, "UPDATE komputer SET status_pc = ? WHERE id = ?");
            if ($stmtPc) {
                mysqli_stmt_bind_param($stmtPc, 'si', $statusBaruPc, $idPcPanggil);
                mysqli_stmt_execute($stmtPc);
                mysqli_stmt_close($stmtPc);
            }
        }

        $ketLog = $namaPengguna . ' melaporkan kendala (' . $labelAksi . ') — teknisi menuju lokasi (' . $detailFinal . ').';
        $idEnt  = $idPcPanggil > 0 ? (string) $idPcPanggil : (string) $idLabPanggil;
        $stmtLg = mysqli_prepare($koneksi, "INSERT INTO log_aktivitas (id_pelaku, aksi, nama_entitas, id_entitas, keterangan) VALUES (?, 'PANGGIL_TEKNISI', 'komputer', ?, ?)");
        if ($stmtLg) {
            mysqli_stmt_bind_param($stmtLg, 'iss', $pelakuId, $idEnt, $ketLog);
            mysqli_stmt_execute($stmtLg);
            mysqli_stmt_close($stmtLg);
        }

        $_SESSION['flash_teknisi_dispatch'] = [
            'nama'    => $namaPengguna,
            'aksi'    => $labelAksi,
            'catatan' => $detailFinal,
            'waktu'   => date('H:i:s') . ' WIB',
        ];

        header('Location: ' . $_SERVER['REQUEST_URI']);
        exit;
    }
}

$dispatchInfo = $_SESSION['flash_teknisi_dispatch'] ?? null;
unset($_SESSION['flash_teknisi_dispatch']);

$jmlPendingRes = 0;
if (isset($koneksi) && $koneksi instanceof mysqli) {
    $qResBadge = mysqli_query($koneksi, "SELECT COUNT(*) AS jml FROM reservasi WHERE status_persetujuan = 'menunggu'");
    if ($qResBadge) {
        $jmlPendingRes = (int) (mysqli_fetch_assoc($qResBadge)['jml'] ?? 0);
    }
}

$jmlPendingDmg = $jmlPendingDmg ?? 2;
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

$semuaNotifikasi = [];
if (isset($koneksi) && $koneksi instanceof mysqli) {
    $qNotifRes = mysqli_query(
        $koneksi,
        "SELECT r.id, p.nama_lengkap, r.judul_kegiatan, l.kode_lab, DATE_FORMAT(COALESCE(r.dibuat_pada, r.waktu_mulai), '%H:%i') AS jam_n
         FROM reservasi r
         JOIN pengguna p ON r.id_pengaju = p.id
         JOIN laboratorium l ON r.id_lab = l.id
         WHERE r.status_persetujuan = 'menunggu'
         ORDER BY r.id DESC LIMIT 5"
    );
    if ($qNotifRes) {
        while ($nr = mysqli_fetch_assoc($qNotifRes)) {
            $semuaNotifikasi[] = [
                'id'         => 'res_' . (int) $nr['id'],
                'tipe'       => 'persetujuan',
                'label_tipe' => 'Permintaan Persetujuan',
                'ikon'       => 'bi-calendar-check-fill text-warning',
                'tone'       => 'warning',
                'judul'      => $nr['nama_lengkap'] . ' melakukan permintaan persetujuan',
                'detail'     => 'Reservasi "' . $nr['judul_kegiatan'] . '" (' . $nr['kode_lab'] . ')',
                'jam'        => ($nr['jam_n'] ?: date('H:i')) . ' WIB',
                'link'       => 'jadwal_reservasi.php',
            ];
        }
    }

    $qNotifAbs = mysqli_query(
        $koneksi,
        "SELECT a.id, p.nama_lengkap, p.nomor_induk, l.kode_lab, k.kode_pc, a.status_sesi,
                DATE_FORMAT(COALESCE(a.waktu_keluar, a.waktu_masuk), '%H:%i') AS jam_n
         FROM absensi a
         JOIN pengguna p ON a.id_pengguna = p.id
         JOIN laboratorium l ON a.id_lab = l.id
         LEFT JOIN komputer k ON a.id_komputer = k.id
         ORDER BY a.id DESC LIMIT 6"
    );
    if ($qNotifAbs) {
        while ($na = mysqli_fetch_assoc($qNotifAbs)) {
            $aksiSesi = ($na['status_sesi'] === 'selesai') ? 'check-out' : 'check-in';
            $userLabel = !empty($na['nomor_induk']) ? ($na['nama_lengkap'] . ' (' . $na['nomor_induk'] . ')') : $na['nama_lengkap'];
            $unitInfo = $na['kode_lab'] . (!empty($na['kode_pc']) ? ' • ' . $na['kode_pc'] : '');
            $semuaNotifikasi[] = [
                'id'         => 'abs_' . (int) $na['id'],
                'tipe'       => 'absensi',
                'label_tipe' => 'Absensi ' . ucfirst($aksiSesi),
                'ikon'       => 'bi-qr-code-scan text-success',
                'tone'       => 'success',
                'judul'      => $userLabel . ' melakukan ' . $aksiSesi,
                'detail'     => 'Lokasi: ' . $unitInfo,
                'jam'        => ($na['jam_n'] ?: date('H:i')) . ' WIB',
                'link'       => 'absensi.php',
            ];
        }
    }

    $qNotifLog = mysqli_query(
        $koneksi,
        "SELECT la.id, la.keterangan, DATE_FORMAT(la.dibuat_pada, '%H:%i') AS jam_n
         FROM log_aktivitas la
         ORDER BY la.id DESC LIMIT 6"
    );
    if ($qNotifLog) {
        while ($nl = mysqli_fetch_assoc($qNotifLog)) {
            $semuaNotifikasi[] = [
                'id'         => 'log_' . (int) $nl['id'],
                'tipe'       => 'kendala',
                'label_tipe' => 'Kendala & Teknisi',
                'ikon'       => 'bi-tools text-danger',
                'tone'       => 'danger',
                'judul'      => 'Update kendala & pemanggilan teknisi',
                'detail'     => $nl['keterangan'],
                'jam'        => ($nl['jam_n'] ?: date('H:i')) . ' WIB',
                'link'       => 'kerusakan.php#panel-panggilan-teknisi',
            ];
        }
    }
}

if (empty($semuaNotifikasi)) {
    $semuaNotifikasi = [
        [
            'id'         => 'demo_1',
            'tipe'       => 'persetujuan',
            'label_tipe' => 'Permintaan Persetujuan',
            'ikon'       => 'bi-calendar-check-fill text-warning',
            'tone'       => 'warning',
            'judul'      => 'Nadia Putri melakukan permintaan persetujuan',
            'detail'     => 'Reservasi ruang Lab RPL untuk Praktikum Web',
            'jam'        => '09:15 WIB',
            'link'       => 'jadwal_reservasi.php',
        ],
        [
            'id'         => 'demo_2',
            'tipe'       => 'absensi',
            'label_tipe' => 'Absensi Check-In',
            'ikon'       => 'bi-qr-code-scan text-success',
            'tone'       => 'success',
            'judul'      => 'dimas.pratama melakukan check-in',
            'detail'     => 'LAB-RPL • PC-03',
            'jam'        => '09:20 WIB',
            'link'       => 'absensi.php',
        ],
        [
            'id'         => 'demo_3',
            'tipe'       => 'kendala',
            'label_tipe' => 'Kendala & Teknisi',
            'ikon'       => 'bi-tools text-danger',
            'tone'       => 'danger',
            'judul'      => 'PC-09 dilaporkan rusak — teknisi menuju lokasi',
            'detail'     => 'Area Lab Jaringan Komputer',
            'jam'        => '09:24 WIB',
            'link'       => 'kerusakan.php#panel-panggilan-teknisi',
        ],
    ];
}

$dibacaIds = $_SESSION['notif_dibaca_ids'];
$jmlBelumDibaca = 0;
foreach ($semuaNotifikasi as &$itemN) {
    $itemN['sudah_dibaca'] = in_array($itemN['id'], $dibacaIds, true);
    if (!$itemN['sudah_dibaca']) {
        $jmlBelumDibaca++;
    }
}
unset($itemN);

$notifikasiPreview = array_slice($semuaNotifikasi, 0, 5);

$labPanggilList = [];
$pcPanggilByLab = [];
if (isset($koneksi) && $koneksi instanceof mysqli) {
    $qLP = mysqli_query($koneksi, "SELECT id, kode_lab, nama_lab FROM laboratorium ORDER BY id ASC");
    if ($qLP) {
        while ($rLP = mysqli_fetch_assoc($qLP)) {
            $labPanggilList[] = $rLP;
        }
    }
    $qPP = mysqli_query($koneksi, "SELECT id, id_lab, kode_pc, status_pc FROM komputer ORDER BY kode_pc ASC, id ASC");
    if ($qPP) {
        while ($rPP = mysqli_fetch_assoc($qPP)) {
            $pcPanggilByLab[(int) $rPP['id_lab']][] = $rPP;
        }
    }
}

$photoPath = file_exists(__DIR__ . '/asset/img/lab-bg.jpg') ? 'asset/img/lab-bg.jpg' : 'assets/img/lab-bg.jpg';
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
            --header-photo: url('<?= htmlspecialchars($photoPath) ?>');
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
            background:
                linear-gradient(160deg, rgba(242, 247, 244, 0.93) 0%, rgba(247, 249, 248, 0.95) 55%, rgba(238, 244, 246, 0.94) 100%),
                var(--header-photo) center / cover no-repeat;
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

        @keyframes techCallPulse {
            0%, 100% { transform: translateY(0); box-shadow: 0 6px 18px -4px rgba(225, 29, 72, 0.45); }
            50% { transform: translateY(-1px); box-shadow: 0 9px 20px -4px rgba(225, 29, 72, 0.68); }
        }

        @keyframes techWalkBob {
            0%, 100% { transform: translateX(0) rotate(0deg); }
            50% { transform: translateX(2.5px) rotate(-8deg); }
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
            position: relative;
            z-index: 1;
        }

        @media (max-width: 991.98px) {
            .sidebar-wrapper { transform: translateX(-100%); }
            .sidebar-wrapper.show-mobile { transform: translateX(0); }
            .main-wrapper { margin-left: 0; }
        }

        .topbar {
            background:
                linear-gradient(95deg, rgba(6, 24, 21, 0.9) 0%, rgba(10, 36, 33, 0.84) 55%, rgba(7, 20, 26, 0.91) 100%),
                var(--header-photo) center / cover no-repeat;
            backdrop-filter: blur(10px);
            border-bottom: 1px solid rgba(52, 211, 153, 0.28);
            color: #f8fafc;
            min-height: 76px;
            position: sticky;
            top: 0;
            z-index: 1030;
            box-shadow: 0 10px 26px -12px rgba(4, 15, 19, 0.42);
        }

        .topbar-title-group {
            min-width: 0;
            flex: 1 1 auto;
        }

        .topbar-heading {
            font-size: 1.04rem;
            line-height: 1.25;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .topbar-subtitle {
            font-size: 0.72rem;
            line-height: 1.25;
            color: rgba(203, 213, 225, 0.88);
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .topbar-actions {
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: 0.45rem;
            flex-shrink: 0;
        }

        @media (min-width: 1200px) {
            .topbar-actions {
                flex-wrap: nowrap;
            }
        }

        .topbar-pill {
            height: 34px;
            font-size: 0.74rem;
            font-weight: 600;
            border-radius: 999px;
            padding: 0 0.78rem;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 0.36rem;
            line-height: 1;
            white-space: nowrap;
            cursor: pointer;
            transition: all 0.2s ease;
        }

        .topbar-pill:hover {
            transform: translateY(-1px);
        }

        .btn-panggil-teknisi {
            height: 34px;
            background: linear-gradient(135deg, #e11d48 0%, #be123c 100%);
            color: #ffffff;
            border: 1px solid rgba(254, 205, 211, 0.48);
            border-radius: 999px;
            padding: 0 0.88rem;
            font-size: 0.74rem;
            font-weight: 700;
            line-height: 1;
            white-space: nowrap;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 0.4rem;
            cursor: pointer;
            position: relative;
            z-index: 2;
            animation: techCallPulse 2.1s infinite ease-in-out;
        }

        .btn-panggil-teknisi:hover {
            color: #ffffff;
            background: linear-gradient(135deg, #be123c 0%, #9f1239 100%);
        }

        .btn-panggil-teknisi .tech-anim-icon {
            display: inline-flex;
            animation: techWalkBob 0.9s infinite ease-in-out;
        }

        .topbar-role-badge {
            height: 34px;
            background: rgba(16, 185, 129, 0.18);
            color: #a7f3d0;
            border: 1px solid rgba(52, 211, 153, 0.35);
            border-radius: 999px;
            padding: 0 0.82rem;
            font-size: 0.74rem;
            font-weight: 700;
            line-height: 1;
            white-space: nowrap;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 0.38rem;
        }

        .notif-dropdown {
            position: relative;
            display: inline-flex;
            align-items: center;
        }

        .notif-dropdown .dropdown-menu {
            display: none;
            width: 390px;
            max-width: 94vw;
            border-radius: 1rem;
            border: 1px solid #e2e8f0;
            box-shadow: 0 20px 40px -12px rgba(15, 23, 42, 0.28);
            padding: 0;
            overflow: hidden;
            margin-top: 0.55rem !important;
            background: #ffffff;
            z-index: 1080;
        }

        .notif-dropdown .dropdown-menu.show {
            display: block;
            position: absolute;
            right: 0;
            top: 100%;
        }

        .notif-header {
            padding: 0.72rem 1rem;
            background: #f8fafc;
            border-bottom: 1px solid #e2e8f0;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 0.5rem;
        }

        .notif-scroll {
            max-height: 320px;
            overflow-y: auto;
        }

        .notif-item-box {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 0.75rem;
            padding: 0.82rem 1.25rem;
            border-bottom: 1px solid #f1f5f9;
            background: #ffffff;
            transition: background 0.15s ease;
        }

        .notif-item-box:hover {
            background: #f8fafc;
        }

        .notif-item-box.unread {
            background: #f0fdf4;
        }

        .notif-item-box.unread:hover {
            background: #e6faee;
        }

        .notif-item-box:last-child {
            border-bottom: 0;
        }

        .notif-item-main {
            text-decoration: none;
            color: #1e293b;
            display: flex;
            align-items: flex-start;
            gap: 0.72rem;
            flex: 1 1 auto;
            min-width: 0;
        }

        .notif-icon-circle {
            width: 34px;
            height: 34px;
            border-radius: 0.75rem;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            font-size: 0.92rem;
        }

        .notif-icon-circle.tone-success {
            background: #dcfce7;
            color: #15803d;
        }

        .notif-icon-circle.tone-warning {
            background: #fef3c7;
            color: #b45309;
        }

        .notif-icon-circle.tone-danger {
            background: #ffe4e6;
            color: #be123c;
        }

        .notif-title {
            font-size: 0.8rem;
            font-weight: 700;
            color: #0f172a;
            line-height: 1.32;
            white-space: normal;
            word-break: break-word;
        }

        .notif-sub {
            font-size: 0.73rem;
            color: #475569;
            line-height: 1.35;
            margin-top: 0.14rem;
            white-space: normal;
            word-break: break-word;
        }

        .notif-time {
            font-size: 0.68rem;
            color: #64748b;
        }

        .btn-mark-read {
            border: 1px solid #cbd5e1;
            background: #ffffff;
            color: #047857;
            font-size: 0.69rem;
            font-weight: 700;
            border-radius: 999px;
            padding: 0.28rem 0.68rem;
            white-space: nowrap;
            cursor: pointer;
            flex-shrink: 0;
            transition: all 0.15s ease;
        }

        .btn-mark-read:hover {
            background: #047857;
            color: #ffffff;
            border-color: #047857;
        }

        .notif-footer-bar {
            padding: 0.6rem 1rem;
            background: #f8fafc;
            border-top: 1px solid #e2e8f0;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 0.5rem;
        }

        /* Styling khusus modal notifikasi agar rapi dan tidak dempet */
        #modalSemuaNotifikasi .modal-header-clean {
            background: linear-gradient(120deg, #09171c 0%, #047857 100%);
            padding: 1rem 1.35rem;
        }

        #modalSemuaNotifikasi .notif-filter-bar {
            padding: 0.75rem 1.35rem;
            background: #f8fafc;
            border-bottom: 1px solid #e2e8f0;
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 0.65rem;
        }

        #modalSemuaNotifikasi #filterNotifTabs {
            display: flex;
            flex-wrap: wrap;
            gap: 0.38rem;
        }

        #modalSemuaNotifikasi #filterNotifTabs .btn {
            border-radius: 999px !important;
            padding: 0.3rem 0.78rem;
            font-size: 0.74rem;
            font-weight: 600;
        }

        #modalSemuaNotifikasi .notif-row-actions {
            display: flex;
            align-items: center;
            gap: 0.45rem;
            flex-shrink: 0;
        }

        .clean-card {
            background: rgba(255, 255, 255, 0.96);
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
                        <span><i class="bi bi-tools me-2"></i> Maintenance &amp; Panggilan</span>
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
                <a href="display_pintu.php" class="btn btn-outline-light btn-sm rounded-3 text-start opacity-85" style="font-size: 0.8rem;">
                    <i class="bi bi-display me-2"></i> Mode Display Pintu Lab
                </a>

                <a href="master_data.php#sql-db" class="btn btn-dark btn-sm rounded-3 text-start border border-secondary border-opacity-25 text-light opacity-85" style="font-size: 0.8rem;">
                    <i class="bi bi-code-slash me-2 text-info"></i> SQL &amp; PHP (db_absensi_lab)
                </a>
            </div>
        </div>
    </aside>

    <div class="main-wrapper">
        <header class="topbar px-3 px-lg-4 py-2 d-flex align-items-center justify-content-between gap-3 no-print">
            <div class="d-flex align-items-center gap-2 topbar-title-group">
                <button type="button" class="btn btn-outline-light border-opacity-25 d-lg-none rounded-3 flex-shrink-0" onclick="toggleSidebar()">
                    <i class="bi bi-list fs-5"></i>
                </button>

                <div class="min-w-0">
                    <h1 class="fw-bold mb-0 text-white topbar-heading"><?= htmlspecialchars($pageHeading) ?></h1>
                    <small class="d-none d-md-block topbar-subtitle"><?= htmlspecialchars($pageSubtitle) ?></small>
                </div>
            </div>

            <div class="topbar-actions">
                <span class="topbar-pill bg-success bg-opacity-20 text-white border border-success border-opacity-40">
                    <span class="live-dot"></span>
                    <span id="liveClock"><?= date('H:i:s') ?> WIB</span>
                </span>

                <button type="button" id="btnLaporkanKendalaTopbar" class="btn-panggil-teknisi">
                    <span class="tech-anim-icon"><i class="bi bi-exclamation-triangle-fill"></i></span>
                    <span>Laporkan Kendala</span>
                </button>

                <div class="notif-dropdown" id="notifDropdownWrap">
                    <button type="button" id="btnToggleNotifTopbar" class="topbar-pill bg-white text-dark border" aria-expanded="false">
                        <i class="bi bi-bell-fill text-success"></i>
                        <span class="d-none d-sm-inline">Notifikasi</span>
                        <span id="badgeNotifCount" class="badge rounded-pill bg-danger <?= $jmlBelumDibaca > 0 ? '' : 'd-none' ?>" style="font-size: 0.65rem;"><?= $jmlBelumDibaca ?></span>
                        <i class="bi bi-chevron-down" style="font-size: 0.65rem;"></i>
                    </button>

                    <div id="notifDropdownMenu" class="dropdown-menu dropdown-menu-end">
                        <div class="notif-header">
                            <span class="fw-bold small text-dark"><i class="bi bi-bell-fill text-success me-1"></i> Notifikasi Aktivitas</span>
                            <button type="button" id="btnTandaiSemuaTopbar" class="btn btn-link btn-sm p-0 text-success fw-bold text-decoration-none" style="font-size: 0.72rem;">
                                Tandai semua dibaca
                            </button>
                        </div>

                        <div class="notif-scroll" id="notifPreviewList">
                            <?php foreach ($notifikasiPreview as $nt): ?>
                                <?php $nidAttr = htmlspecialchars($nt['id']); ?>
                                <div class="notif-item-box <?= $nt['sudah_dibaca'] ? '' : 'unread' ?>" data-notif-id="<?= $nidAttr ?>">
                                    <a href="<?= htmlspecialchars($nt['link']) ?>" class="notif-item-main" data-notif-link="<?= $nidAttr ?>">
                                        <i class="bi <?= htmlspecialchars($nt['ikon']) ?> fs-6 mt-0.5 flex-shrink-0"></i>
                                        <div class="flex-grow-1">
                                            <div class="notif-title"><?= htmlspecialchars($nt['judul']) ?></div>
                                            <div class="notif-sub"><?= htmlspecialchars($nt['detail']) ?></div>
                                            <div class="notif-time"><?= htmlspecialchars($nt['jam']) ?></div>
                                        </div>
                                    </a>
                                    <?php if (!$nt['sudah_dibaca']): ?>
                                        <button type="button" class="btn-mark-read" data-mark-read-id="<?= $nidAttr ?>">
                                            Dibaca
                                        </button>
                                    <?php else: ?>
                                        <span class="badge bg-light text-muted border" style="font-size: 0.64rem;">Dibaca</span>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>

                        <div class="notif-footer-bar">
                            <span class="text-muted" id="notifTotalLabel" style="font-size: 0.69rem;">Total: <?= count($semuaNotifikasi) ?> aktivitas</span>
                            <button type="button" id="btnLihatSemuaNotif" class="btn btn-success btn-sm fw-bold rounded-pill px-3 py-1" style="font-size: 0.72rem;">
                                Lihat semua notifikasi
                            </button>
                        </div>
                    </div>
                </div>

                <a href="<?= $idPengguna > 0 ? 'logout.php' : 'login.php' ?>" class="topbar-pill bg-white text-dark border">
                    <i class="bi bi-box-arrow-in-right"></i>
                    <span><?= $idPengguna > 0 ? 'Keluar' : 'Login' ?></span>
                </a>

                <span class="topbar-role-badge d-none d-md-inline-flex">
                    <i class="bi bi-shield-check"></i>
                    <span>Role: <?= htmlspecialchars($labelPeranTopbar) ?></span>
                </span>
            </div>
        </header>

        <main class="p-3 p-lg-4 flex-grow-1">
            <?php if ($dispatchInfo): ?>
                <div class="alert alert-danger border-0 shadow-sm rounded-4 d-flex align-items-center justify-content-between gap-3 mb-4 anim-reveal" role="alert">
                    <div class="d-flex align-items-center gap-3">
                        <svg width="46" height="46" viewBox="0 0 56 56" fill="none" class="flex-shrink-0" aria-hidden="true">
                            <circle cx="28" cy="28" r="24" fill="rgba(225,29,72,0.12)" />
                            <g>
                                <animateTransform attributeName="transform" type="translate" values="0,0; 4,-1.5; 0,0" dur="1.1s" repeatCount="indefinite" />
                                <circle cx="25" cy="16" r="4.5" fill="#be123c" />
                                <path d="M19 31L25 22L31 31" stroke="#be123c" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" />
                                <path d="M25 22V34L20 42M25 34L31 42" stroke="#9f1239" stroke-width="2.8" stroke-linecap="round" />
                                <path d="M31 25L38 21" stroke="#e11d48" stroke-width="2.8" stroke-linecap="round" />
                            </g>
                        </svg>
                        <div>
                            <div class="fw-bold small">Kendala Dilaporkan &amp; Teknisi Menuju Lokasi — <?= htmlspecialchars($dispatchInfo['aksi']) ?></div>
                            <div class="small">
                                Dipicu oleh <strong><?= htmlspecialchars($dispatchInfo['nama']) ?></strong> (<?= htmlspecialchars($dispatchInfo['waktu']) ?>):
                                <?= htmlspecialchars($dispatchInfo['catatan']) ?>
                            </div>
                        </div>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>
            <?php endif; ?>

<script>
  (function () {
    const semuaNotifIdsHeader = <?= json_encode(array_column($semuaNotifikasi ?? [], 'id'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
    const dibacaSet = new Set(<?= json_encode($_SESSION['notif_dibaca_ids'] ?? [], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>);

    function bukaModalAman(modalId, fallbackUrl) {
      const modalEl = document.getElementById(modalId);
      if (!modalEl) {
        if (fallbackUrl) window.location.href = fallbackUrl;
        return;
      }
      if (window.bootstrap && typeof window.bootstrap.Modal === 'function') {
        try {
          window.bootstrap.Modal.getOrCreateInstance(modalEl).show();
          return;
        } catch (err) {}
      }
      modalEl.classList.add('show');
      modalEl.style.display = 'block';
      modalEl.removeAttribute('aria-hidden');
      document.querySelectorAll('.modal-backdrop.manual-backdrop').forEach((b) => b.remove());
      const bd = document.createElement('div');
      bd.className = 'modal-backdrop fade show manual-backdrop';
      bd.addEventListener('click', function () {
        modalEl.classList.remove('show');
        modalEl.style.display = 'none';
        bd.remove();
      });
      document.body.appendChild(bd);
    }

    window.toggleNotifMenu = function (e) {
      if (e) {
        e.preventDefault();
        e.stopPropagation();
      }
      const menu = document.getElementById('notifDropdownMenu');
      if (!menu) return;
      const sedangBuka = menu.classList.contains('show');
      document.querySelectorAll('.notif-dropdown .dropdown-menu.show').forEach((m) => m.classList.remove('show'));
      if (!sedangBuka) {
        menu.classList.add('show');
      }
    };

    window.bukaModalDaruratManual = function () {
      if (typeof window.sinkronPcPanggil === 'function') {
        try { window.sinkronPcPanggil(); } catch (err) {}
      }
      bukaModalAman('modalPanggilTeknisi', 'kerusakan.php#form-panggilan-teknisi');
    };

    window.bukaModalSemuaNotifikasi = function () {
      document.querySelectorAll('.notif-dropdown .dropdown-menu.show').forEach((m) => m.classList.remove('show'));
      bukaModalAman('modalSemuaNotifikasi', 'kerusakan.php#panel-panggilan-teknisi');
    };

    function sinkronBadgeNotifUi() {
      let unreadCount = 0;
      semuaNotifIdsHeader.forEach((idItem) => {
        if (!dibacaSet.has(idItem)) unreadCount++;
      });
      const badgeEl = document.getElementById('badgeNotifCount');
      if (badgeEl) {
        badgeEl.textContent = unreadCount;
        badgeEl.classList.toggle('d-none', unreadCount <= 0);
      }
      document.querySelectorAll('[data-notif-id]').forEach((box) => {
        const nid = box.getAttribute('data-notif-id');
        const isRead = dibacaSet.has(nid);
        box.classList.toggle('unread', !isRead);
        box.setAttribute('data-read', isRead ? '1' : '0');

        const btn = box.querySelector('.btn-mark-read');
        const existingBadge = box.querySelector('.notif-read-pill');
        if (isRead) {
          if (btn) btn.remove();
          if (!existingBadge) {
            const actionsWrap = box.querySelector('.notif-row-actions');
            const span = document.createElement('span');
            span.className = 'badge bg-success-subtle text-success border border-success-subtle rounded-pill notif-read-pill';
            span.style.fontSize = '0.66rem';
            span.textContent = 'Dibaca';
            if (actionsWrap) {
              actionsWrap.prepend(span);
            } else {
              box.appendChild(span);
            }
          }
        }
      });
      if (typeof window.terapkanFilterNotifModal === 'function') {
        window.terapkanFilterNotifModal();
      }
    }

    window.tandaiNotifDibaca = function (idNotif, markAll = false, silentNavigate = false) {
      if (markAll) {
        semuaNotifIdsHeader.forEach((idItem) => dibacaSet.add(idItem));
      } else if (idNotif) {
        dibacaSet.add(idNotif);
      }
      sinkronBadgeNotifUi();

      const formData = new URLSearchParams();
      formData.append('aksi_notif', markAll ? 'baca_semua' : 'baca_satu');
      if (idNotif) formData.append('id_notif', idNotif);
      semuaNotifIdsHeader.forEach((idItem) => formData.append('semua_id_notif[]', idItem));

      fetch(window.location.href, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/x-www-form-urlencoded',
          'X-Requested-With': 'XMLHttpRequest'
        },
        body: formData.toString(),
        keepalive: silentNavigate
      })
        .then((res) => res.json())
        .then((data) => {
          if (data && Array.isArray(data.dibaca_ids)) {
            dibacaSet.clear();
            data.dibaca_ids.forEach((d) => dibacaSet.add(d));
            sinkronBadgeNotifUi();
          }
        })
        .catch(() => {});
    };

    document.addEventListener('click', function (e) {
      const btnLap = e.target.closest('#btnLaporkanKendalaTopbar');
      if (btnLap) {
        e.preventDefault();
        window.bukaModalDaruratManual();
        return;
      }

      const btnToggle = e.target.closest('#btnToggleNotifTopbar');
      if (btnToggle) {
        window.toggleNotifMenu(e);
        return;
      }

      const btnSemua = e.target.closest('#btnTandaiSemuaTopbar, #btnTandaiSemuaModal');
      if (btnSemua) {
        e.preventDefault();
        window.tandaiNotifDibaca('', true, false);
        return;
      }

      const btnLihatSemua = e.target.closest('#btnLihatSemuaNotif');
      if (btnLihatSemua) {
        e.preventDefault();
        window.bukaModalSemuaNotifikasi();
        return;
      }

      const btnBacaSatu = e.target.closest('[data-mark-read-id]');
      if (btnBacaSatu) {
        e.preventDefault();
        e.stopPropagation();
        const idTarget = btnBacaSatu.getAttribute('data-mark-read-id');
        window.tandaiNotifDibaca(idTarget, false, false);
        return;
      }

      const linkNotif = e.target.closest('[data-notif-link]');
      if (linkNotif) {
        const idLink = linkNotif.getAttribute('data-notif-link');
        window.tandaiNotifDibaca(idLink, false, true);
        return;
      }

      if (!e.target.closest('#notifDropdownWrap')) {
        document.querySelectorAll('.notif-dropdown .dropdown-menu.show').forEach((m) => m.classList.remove('show'));
      }
    }, true);
  })();
</script>
