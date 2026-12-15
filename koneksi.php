<?php
date_default_timezone_set('Asia/Jakarta');

$koneksi = mysqli_connect("localhost", "root", "", "db_absensi_lab");

if (mysqli_connect_errno()) {
    echo "Koneksi Database gagal : ".mysqli_connect_error();
}

?>