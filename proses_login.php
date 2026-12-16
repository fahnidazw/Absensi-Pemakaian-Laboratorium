<?php
session_start();
require_once __DIR__ . '/config/koneksi.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: login.php');
    exit;
}

$identitas = trim($_POST['identitas'] ?? '');
$kataSandi = $_POST['kata_sandi'] ?? '';

if ($identitas === '' || $kataSandi === '') {
    $_SESSION['flash_error'] = 'Identitas dan kata sandi wajib diisi.';
    header('Location: login.php');
    exit;
}

$stmt = mysqli_prepare(
    $koneksi,
    "SELECT id, nomor_induk, nama_lengkap, email, kata_sandi, peran, status_aktif
     FROM pengguna
     WHERE nomor_induk = ? OR email = ?
     LIMIT 1"
);

if (!$stmt) {
    $_SESSION['flash_error'] = 'Terjadi kesalahan query database.';
    header('Location: login.php');
    exit;
}

mysqli_stmt_bind_param($stmt, 'ss', $identitas, $identitas);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);
$user = $result ? mysqli_fetch_assoc($result) : null;
mysqli_stmt_close($stmt);

if (!$user || !password_verify($kataSandi, (string) $user['kata_sandi'])) {
    $_SESSION['flash_error'] = 'Identitas atau kata sandi tidak sesuai.';
    header('Location: login.php');
    exit;
}

if ((int) $user['status_aktif'] !== 1) {
    $_SESSION['flash_error'] = 'Akun Anda sedang nonaktif. Hubungi admin atau petugas laboratorium.';
    header('Location: login.php');
    exit;
}

session_regenerate_id(true);
$_SESSION['pengguna_id'] = (int) $user['id'];
$_SESSION['nomor_induk'] = $user['nomor_induk'];
$_SESSION['nama_lengkap'] = $user['nama_lengkap'];
$_SESSION['email'] = $user['email'];
$_SESSION['peran'] = $user['peran'];

$aksiLog = 'LOGIN';
$entitasLog = 'pengguna';
$idEntitasLog = (string) $user['id'];
$ketLog = 'Login berhasil oleh ' . $user['nama_lengkap'] . ' (' . $user['peran'] . ')';

$stmtLog = mysqli_prepare(
    $koneksi,
    "INSERT INTO log_aktivitas (id_pelaku, aksi, nama_entitas, id_entitas, keterangan) VALUES (?, ?, ?, ?, ?)"
);
if ($stmtLog) {
    $actorId = (int) $user['id'];
    mysqli_stmt_bind_param($stmtLog, 'issss', $actorId, $aksiLog, $entitasLog, $idEntitasLog, $ketLog);
    mysqli_stmt_execute($stmtLog);
    mysqli_stmt_close($stmtLog);
}

header('Location: dashboard.php');
exit;
