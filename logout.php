<?php
session_start();
require_once __DIR__ . '/config/koneksi.php';

if (!empty($_SESSION['pengguna_id'])) {
    $actorId = (int)$_SESSION['pengguna_id'];
    $namaUser =$_SESSION['nama_lengkap'] ?? 'Pengguna';
    $aksiLog = 'LOGOUT';$entitasLog = 'pengguna';
    $idEntitasLog = (string)$actorId;
    $ketLog = 'Logout dari sistem oleh ' .$namaUser;

    $stmtLog = mysqli_prepare($koneksi,
        "INSERT INTO log_aktivitas (id_pelaku, aksi, nama_entitas, id_entitas, keterangan) VALUES (?, ?, ?, ?, ?)"
    );
    if ($stmtLog) {
        mysqli_stmt_bind_param($stmtLog, 'issss',$actorId, $aksiLog,$entitasLog, $idEntitasLog,$ketLog);
        mysqli_stmt_execute($stmtLog);
        mysqli_stmt_close($stmtLog);
    }
}

$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(
        session_name(),
        '',
        time() - 42000,
        $params['path'],$params['domain'],
        $params['secure'],$params['httponly']
    );
}
session_destroy();

session_start();
$_SESSION['flash_success'] = 'Anda telah berhasil keluar dari sistem.';
header('Location: login.php');
exit;
