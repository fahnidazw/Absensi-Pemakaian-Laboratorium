<?php
session_start();
require_once __DIR__ . '/config/koneksi.php';

if (empty($_SESSION['pengguna_id'])) {
    $_SESSION['flash_error'] = 'Sesi login berakhir. Silakan login kembali.';
    header('Location: login.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: dashboard.php');
    exit;
}

$idActor    = (int) $_SESSION['pengguna_id'];
$peranAsli  = $_SESSION['peran'] ?? 'mahasiswa';
$isPengelola = in_array($peranAsli, ['admin', 'petugas', 'asisten'], true);
$idAbsensi  = (int) ($_POST['id_absensi'] ?? 0);

if ($idAbsensi <= 0) {
    $_SESSION['flash_error'] = 'Data sesi absensi tidak valid.';
    header('Location: dashboard.php');
    exit;
}

$stmtSesi = mysqli_prepare(
    $koneksi,
    "SELECT id, id_pengguna, id_lab, id_komputer, waktu_masuk, status_sesi
     FROM absensi
     WHERE id = ?
     LIMIT 1"
);
mysqli_stmt_bind_param($stmtSesi, 'i', $idAbsensi);
mysqli_stmt_execute($stmtSesi);
$sesi = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtSesi));
mysqli_stmt_close($stmtSesi);

if (!$sesi || $sesi['status_sesi'] !== 'aktif') {
    $_SESSION['flash_error'] = 'Sesi absensi sudah selesai atau tidak ditemukan.';
    header('Location: dashboard.php');
    exit;
}

if (!$isPengelola && (int) $sesi['id_pengguna'] !== $idActor) {
    $_SESSION['flash_error'] = 'Anda tidak memiliki hak untuk mengakhiri sesi pengguna lain.';
    header('Location: dashboard.php');
    exit;
}

mysqli_begin_transaction($koneksi);

try {
    $stmtOut = mysqli_prepare(
        $koneksi,
        "UPDATE absensi
         SET waktu_keluar = NOW(),
             durasi_menit = GREATEST(1, TIMESTAMPDIFF(MINUTE, waktu_masuk, NOW())),
             status_sesi = 'selesai'
         WHERE id = ? AND status_sesi = 'aktif'"
    );
    mysqli_stmt_bind_param($stmtOut, 'i', $idAbsensi);
    if (!mysqli_stmt_execute($stmtOut) || mysqli_stmt_affected_rows($stmtOut) === 0) {
        throw new Exception('Gagal memproses check-out sesi.');
    }
    mysqli_stmt_close($stmtOut);

    if (!empty($sesi['id_komputer'])) {
        $idPc = (int) $sesi['id_komputer'];
        $stmtFreePc = mysqli_prepare($koneksi, "UPDATE komputer SET status_pc = 'tersedia' WHERE id = ? AND status_pc = 'dipakai'");
        mysqli_stmt_bind_param($stmtFreePc, 'i', $idPc);
        mysqli_stmt_execute($stmtFreePc);
        mysqli_stmt_close($stmtFreePc);
    }

    $aksiLog = 'CHECK_OUT';
    $entitasLog = 'absensi';
    $idEntitasStr = (string) $idAbsensi;
    $ketLog = 'Check-out sesi absensi #' . $idAbsensi . ' dan pemulihan status PC';
    $stmtLog = mysqli_prepare(
        $koneksi,
        "INSERT INTO log_aktivitas (id_pelaku, aksi, nama_entitas, id_entitas, keterangan) VALUES (?, ?, ?, ?, ?)"
    );
    if ($stmtLog) {
        mysqli_stmt_bind_param($stmtLog, 'issss', $idActor, $aksiLog, $entitasLog, $idEntitasStr, $ketLog);
        mysqli_stmt_execute($stmtLog);
        mysqli_stmt_close($stmtLog);
    }

    mysqli_commit($koneksi);
    $_SESSION['flash_success'] = 'Check-Out berhasil. Durasi pemakaian telah dihitung otomatis dan unit PC tersedia kembali.';
} catch (Throwable $e) {
    mysqli_rollback($koneksi);
    $_SESSION['flash_error'] = $e->getMessage();
}

$kembaliKe = (!empty($_SERVER['HTTP_REFERER']) && str_contains($_SERVER['HTTP_REFERER'], 'absensi.php'))
    ? 'absensi.php'
    : 'dashboard.php';

header('Location: ' . $kembaliKe);
exit;
