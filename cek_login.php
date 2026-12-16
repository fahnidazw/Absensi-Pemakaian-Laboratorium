<?php
require_once __DIR__ . '/config/koneksi.php';

$identitasTes = '2310501099'; // ganti sesuai akun yang ingin dicek
$passwordTes  = 'LabTI2026!';  // ganti sesuai password yang ingin dicek

// 1. Update hash password secara bersih menggunakan password_hash() di server ini
$hashBaru = password_hash($passwordTes, PASSWORD_DEFAULT);

$stmtUpd = mysqli_prepare($koneksi, "UPDATE pengguna SET kata_sandi = ?, status_aktif = 1 WHERE nomor_induk = ? OR email = ?");
mysqli_stmt_bind_param($stmtUpd, 'sss', $hashBaru, $identitasTes, $identitasTes);
mysqli_stmt_execute($stmtUpd);

// 2. Ambil ulang data user dan uji password_verify()
$stmtCek = mysqli_prepare($koneksi, "SELECT id, nomor_induk, nama_lengkap, email, kata_sandi, peran, status_aktif FROM pengguna WHERE nomor_induk = ? OR email = ? LIMIT 1");
mysqli_stmt_bind_param($stmtCek, 'ss', $identitasTes, $identitasTes);
mysqli_stmt_execute($stmtCek);
$res = mysqli_stmt_get_result($stmtCek);
$user = $res ? mysqli_fetch_assoc($res) : null;

if (!$user) {
    exit("User dengan identitas '{$identitasTes}' tidak ditemukan di tabel pengguna.");
}

echo "ID: " . (int)$user['id'] . "<br>";
echo "Nomor Induk: " . htmlspecialchars($user['nomor_induk']) . "<br>";
echo "Nama: " . htmlspecialchars($user['nama_lengkap']) . "<br>";
echo "Panjang hash tersimpan: " . strlen($user['kata_sandi']) . " karakter<br>";
echo "Hasil password_verify(): " . (password_verify($passwordTes, $user['kata_sandi']) ? "<b style='color:green'>TRUE (COCOK)</b>" : "<b style='color:red'>FALSE (TIDAK COCOK)</b>") . "<br>";
echo "<br><a href='login.php'>Coba login sekarang di login.php</a>";
