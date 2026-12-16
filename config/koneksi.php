<?php
date_default_timezone_set('Asia/Jakarta');

$dbHost = 'localhost';$dbUser = 'root';
$dbPass = '';$dbName = 'db_absensi_lab';

$koneksi = mysqli_connect($dbHost,$dbUser, $dbPass,$dbName);

if (!$koneksi) {
    error_log('Koneksi database gagal: ' . mysqli_connect_error());
    http_response_code(500);
    exit('Koneksi database gagal. Silakan periksa pengaturan MySQL.');
}

mysqli_set_charset($koneksi, 'utf8mb4');
