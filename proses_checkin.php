<?php
session_start();
require_once __DIR__ . '/config/koneksi.php';

if (empty($_SESSION['pengguna_id'])) {
    $_SESSION['flash_error'] = 'Sesi login berakhir. Silakan login kembali.';
    header('Location: login.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: absensi.php');
    exit;
}

$idPengguna  = (int) $_SESSION['pengguna_id'];
$idLab       = (int) ($_POST['id_lab'] ?? 0);
$idKomputer  = !empty($_POST['id_komputer']) ? (int) $_POST['id_komputer'] : null;
$keperluan   = trim($_POST['keperluan'] ?? '');
$metodeMasuk = ($_POST['metode_masuk'] ?? 'form') === 'qr' ? 'qr' : 'form';
$tokenQr     = trim($_POST['token_qr'] ?? '');

if ($idLab <= 0 || $keperluan === '') {
    $_SESSION['flash_error'] = 'Laboratorium dan keperluan penggunaan wajib diisi.';
    header('Location: absensi.php');
    exit;
}

// Cek apakah pengguna masih memiliki sesi aktif
$stmtCekSesi = mysqli_prepare($koneksi, "SELECT id FROM absensi WHERE id_pengguna = ? AND status_sesi = 'aktif' LIMIT 1");
mysqli_stmt_bind_param($stmtCekSesi, 'i', $idPengguna);
mysqli_stmt_execute($stmtCekSesi);
$adaSesiAktif = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtCekSesi));
mysqli_stmt_close($stmtCekSesi);

if ($adaSesiAktif) {
    $_SESSION['flash_error'] = 'Anda masih memiliki sesi absensi aktif. Silakan Check-Out terlebih dahulu.';
    header('Location: absensi.php');
    exit;
}

// Validasi status lab dan token QR jika metode QR
$stmtLab = mysqli_prepare($koneksi, "SELECT id, kode_lab, nama_lab, status_lab, token_qr, kadaluarsa_qr FROM laboratorium WHERE id = ? LIMIT 1");
mysqli_stmt_bind_param($stmtLab, 'i', $idLab);
mysqli_stmt_execute($stmtLab);
$lab = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtLab));
mysqli_stmt_close($stmtLab);

if (!$lab || $lab['status_lab'] !== 'buka') {
    $_SESSION['flash_error'] = 'Laboratorium tidak tersedia atau sedang ditutup/perbaikan.';
    header('Location: absensi.php');
    exit;
}

if ($metodeMasuk === 'qr') {
    $qrValid = hash_equals((string) $lab['token_qr'], $tokenQr);
    $belumKadaluarsa = empty($lab['kadaluarsa_qr']) || strtotime((string) $lab['kadaluarsa_qr']) >= time();
    if ($tokenQr === '' || !$qrValid || !$belumKadaluarsa) {
        $_SESSION['flash_error'] = 'Token QR Code tidak valid atau sudah kadaluarsa untuk laboratorium ini.';
        header('Location: absensi.php');
        exit;
    }
}

// Validasi unit komputer jika dipilih
if ($idKomputer !== null) {
    $stmtPc = mysqli_prepare($koneksi, "SELECT id, id_lab, kode_pc, status_pc FROM komputer WHERE id = ? LIMIT 1");
    mysqli_stmt_bind_param($stmtPc, 'i', $idKomputer);
    mysqli_stmt_execute($stmtPc);
    $pc = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtPc));
    mysqli_stmt_close($stmtPc);

    if (!$pc || (int) $pc['id_lab'] !== $idLab || $pc['status_pc'] !== 'tersedia') {
        $_SESSION['flash_error'] = 'Unit komputer tidak tersedia atau tidak sesuai dengan laboratorium yang dipilih.';
        header('Location: absensi.php');
        exit;
    }
}

mysqli_begin_transaction($koneksi);

try {
    $stmtIns = mysqli_prepare(
        $koneksi,
        "INSERT INTO absensi (id_pengguna, id_lab, id_komputer, keperluan, metode_masuk, waktu_masuk, status_sesi)
         VALUES (?, ?, ?, ?, ?, NOW(), 'aktif')"
    );
    mysqli_stmt_bind_param($stmtIns, 'iiiss', $idPengguna, $idLab, $idKomputer, $keperluan, $metodeMasuk);
    if (!mysqli_stmt_execute($stmtIns)) {
        throw new Exception('Gagal menyimpan data absensi masuk.');
    }
    $idAbsensiBaru = mysqli_insert_id($koneksi);
    mysqli_stmt_close($stmtIns);

    if ($idKomputer !== null) {
        $stmtUpdPc = mysqli_prepare($koneksi, "UPDATE komputer SET status_pc = 'dipakai' WHERE id = ? AND status_pc = 'tersedia'");
        mysqli_stmt_bind_param($stmtUpdPc, 'i', $idKomputer);
        if (!mysqli_stmt_execute($stmtUpdPc) || mysqli_stmt_affected_rows($stmtUpdPc) === 0) {
            throw new Exception('Gagal memperbarui status komputer menjadi dipakai.');
        }
        mysqli_stmt_close($stmtUpdPc);
    }

    $aksiLog = 'CHECK_IN';
    $entitasLog = 'absensi';
    $idEntitasStr = (string) $idAbsensiBaru;
    $ketLog = 'Check-in di ' . $lab['kode_lab'] . ' (' . $keperluan . ') via ' . strtoupper($metodeMasuk);
    $stmtLog = mysqli_prepare(
        $koneksi,
        "INSERT INTO log_aktivitas (id_pelaku, aksi, nama_entitas, id_entitas, keterangan) VALUES (?, ?, ?, ?, ?)"
    );
    if ($stmtLog) {
        mysqli_stmt_bind_param($stmtLog, 'issss', $idPengguna, $aksiLog, $entitasLog, $idEntitasStr, $ketLog);
        mysqli_stmt_execute($stmtLog);
        mysqli_stmt_close($stmtLog);
    }

    mysqli_commit($koneksi);
    $_SESSION['flash_success'] = 'Check-In berhasil dicatat. Selamat beraktivitas di ' . $lab['nama_lab'] . '.';
} catch (Throwable $e) {
    mysqli_rollback($koneksi);
    $_SESSION['flash_error'] = $e->getMessage();
}

header('Location: absensi.php');
exit;
