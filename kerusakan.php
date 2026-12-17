<?php
session_start();
require_once __DIR__ . '/config/koneksi.php';

if (empty($_SESSION['pengguna_id'])) {
    $_SESSION['flash_error'] = 'Silakan login terlebih dahulu untuk mengakses Maintenance & Panggilan Teknisi.';
    header('Location: login.php');
    exit;
}

if (empty($_SESSION['csrf_kerusakan'])) {
    $_SESSION['csrf_kerusakan'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_kerusakan'];

$idPengguna = (int) $_SESSION['pengguna_id'];
$nomorIndukPengguna = $_SESSION['nomor_induk'] ?? '-';
$namaPengguna = $_SESSION['nama_lengkap'] ?? 'Pengguna Lab';
$peranAsli = $_SESSION['peran'] ?? 'mahasiswa';

$kelompokPeran = in_array($peranAsli, ['admin', 'petugas', 'asisten'], true) ? 'pengelola' : 'pengguna';
$labelKelompokPeran = $kelompokPeran === 'pengelola' ? 'Pengelola Lab (Admin / Petugas / Asisten)' : 'Pengguna Lab (Dosen / Mahasiswa)';
$inisialPengguna = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $namaPengguna), 0, 2) ?: 'US');

function ambilSemuaTabelDb(mysqli $koneksi): array
{
    $tables = [];
    try {
        $res = mysqli_query($koneksi, 'SHOW TABLES');
        if ($res) {
            while ($row = mysqli_fetch_array($res, MYSQLI_NUM)) {
                if (!empty($row[0])) {
                    $tables[] = (string) $row[0];
                }
            }
        }
    } catch (Throwable $e) {
        // Abaikan jika gagal membaca daftar tabel
    }
    return $tables;
}

function ambilStrukturKolom(mysqli $koneksi, string $namaTabel): array
{
    $detail = [];
    try {
        $res = mysqli_query($koneksi, "SHOW COLUMNS FROM `{$namaTabel}`");
        if ($res) {
            while ($row = mysqli_fetch_assoc($res)) {
                $detail[$row['Field']] = $row;
            }
        }
    } catch (Throwable $e) {
        // Abaikan jika gagal membaca kolom
    }
    return $detail;
}

function cariKolomDariKandidat(array $kolomTersedia, array $kandidat): string
{
    foreach ($kandidat as $k) {
        if (in_array($k, $kolomTersedia, true)) {
            return $k;
        }
    }
    return '';
}

function normalisasiUrgensiKeDb(string $input, array $infoKolom = []): string
{
    $low = strtolower(trim($input));
    $tipe = strtolower((string) ($infoKolom['Type'] ?? ''));
    $pakaiBerat = strpos($tipe, "'berat'") !== false;

    if ($low === 'kritis' || $low === 'berat' || $low === 'tinggi') {
        return $pakaiBerat ? 'berat' : 'kritis';
    }
    if ($low === 'ringan' || $low === 'rendah') {
        return 'ringan';
    }
    return 'sedang';
}

$semuaTabelDb = ambilSemuaTabelDb($koneksi);

// 1. Pastikan tabel panggilan_teknisi ada dan baca kolom aslinya
$tabelPanggilanAda = in_array('panggilan_teknisi', $semuaTabelDb, true);
if (!$tabelPanggilanAda) {
    try {
        $sqlBuatPt = "
            CREATE TABLE IF NOT EXISTS `panggilan_teknisi` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `id_pengguna` INT NOT NULL,
                `id_lab` INT NOT NULL,
                `id_komputer` INT NULL DEFAULT NULL,
                `pesan` TEXT NOT NULL,
                `balasan_teknisi` TEXT NULL DEFAULT NULL,
                `status_panggilan` VARCHAR(25) NOT NULL DEFAULT 'menunggu',
                `waktu_dibuat` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `waktu_diperbarui` DATETIME NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_pt_lab` (`id_lab`),
                KEY `idx_pt_pc` (`id_komputer`),
                KEY `idx_pt_status` (`status_panggilan`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ";
        if (mysqli_query($koneksi, $sqlBuatPt)) {
            $tabelPanggilanAda = true;
            $semuaTabelDb[] = 'panggilan_teknisi';
        }
    } catch (Throwable $e) {
        // Abaikan
    }
}
$strukturPt = $tabelPanggilanAda ? ambilStrukturKolom($koneksi, 'panggilan_teknisi') : [];
$kolPt = array_keys($strukturPt);

// 2. Deteksi tabel kerusakan (prioritas laporan_kerusakan / kerusakan)
$namaTabelKerusakan = '';
foreach (['laporan_kerusakan', 'kerusakan', 'tiket_kerusakan', 'pengaduan_kerusakan', 'maintenance_lab', 'pemeliharaan'] as $calon) {
    if (in_array($calon, $semuaTabelDb, true)) {
        $namaTabelKerusakan = $calon;
        break;
    }
}

$strukturKr = $namaTabelKerusakan !== '' ? ambilStrukturKolom($koneksi, $namaTabelKerusakan) : [];
$kolKr = array_keys($strukturKr);

// Pemetaan kolom kerusakan sesuai skema db_absensi_lab & variasi umum
$krColPelapor = cariKolomDariKandidat($kolKr, ['id_pelapor', 'id_pengguna', 'id_user', 'user_id', 'pengguna_id']);
$krColPenanganan = cariKolomDariKandidat($kolKr, ['id_penanganan', 'id_teknisi', 'id_petugas']);
$krColLab = cariKolomDariKandidat($kolKr, ['id_lab', 'id_laboratorium', 'lab_id', 'laboratorium_id']);
$krColPc = cariKolomDariKandidat($kolKr, ['id_komputer', 'id_pc', 'komputer_id', 'pc_id', 'id_unit']);
$krColUrgensi = cariKolomDariKandidat($kolKr, ['tingkat_kerusakan', 'tingkat_urgensi', 'urgensi', 'prioritas']);
$krColDeskripsi = cariKolomDariKandidat($kolKr, [
    'deskripsi_masalah', 'deskripsi', 'keluhan', 'kendala', 'uraian', 'detail', 'keterangan', 'pesan', 'isi_laporan', 'catatan'
]);
$krColBalasan = cariKolomDariKandidat($kolKr, ['balasan_teknisi', 'balasan', 'tanggapan', 'tindak_lanjut', 'catatan_teknisi']);
$krColStatus = cariKolomDariKandidat($kolKr, ['status_perbaikan', 'status_laporan', 'status', 'status_tiket', 'status_kerusakan']);
$krColWaktu = cariKolomDariKandidat($kolKr, ['dilaporkan_pada', 'waktu_lapor', 'created_at', 'tanggal_lapor', 'waktu_dibuat']);
$krColSelesai = cariKolomDariKandidat($kolKr, ['diselesaikan_pada', 'waktu_selesai', 'tanggal_selesai', 'completed_at']);

// Pemetaan kolom panggilan_teknisi
$ptColPelapor = cariKolomDariKandidat($kolPt, ['id_pengguna', 'id_pelapor', 'id_user', 'user_id']);
$ptColLab = cariKolomDariKandidat($kolPt, ['id_lab', 'id_laboratorium', 'lab_id']);
$ptColPc = cariKolomDariKandidat($kolPt, ['id_komputer', 'id_pc', 'komputer_id', 'pc_id']);
$ptColPesan = cariKolomDariKandidat($kolPt, ['pesan', 'deskripsi', 'keluhan', 'keterangan', 'catatan']);
$ptColBalasan = cariKolomDariKandidat($kolPt, ['balasan_teknisi', 'balasan', 'tanggapan', 'tindak_lanjut']);
$ptColStatus = cariKolomDariKandidat($kolPt, ['status_panggilan', 'status', 'status_tiket']);
$ptColWaktu = cariKolomDariKandidat($kolPt, ['waktu_dibuat', 'created_at', 'waktu_panggil']);

function nilaiFallbackKolomWajib(string $namaKolom, array $infoKolom, int $idPengguna, int $labId, ?int $pcId, string $urgensi, string $deskripsi): array
{
    $tipe = strtolower((string) ($infoKolom['Type'] ?? ''));
    $extra = strtolower((string) ($infoKolom['Extra'] ?? ''));
    if (strpos($extra, 'auto_increment') !== false) {
        return [null, null];
    }

    if ($namaKolom === 'id_pelapor' || $namaKolom === 'id_pengguna' || $namaKolom === 'id_user' || $namaKolom === 'user_id' || $namaKolom === 'pengguna_id') {
        return ['i', $idPengguna];
    }
    if ($namaKolom === 'id_lab' || $namaKolom === 'id_laboratorium' || $namaKolom === 'lab_id' || $namaKolom === 'laboratorium_id') {
        return ['i', $labId];
    }
    if ($namaKolom === 'id_komputer' || $namaKolom === 'id_pc' || $namaKolom === 'komputer_id' || $namaKolom === 'pc_id') {
        return ['i', $pcId];
    }
    if (strpos($namaKolom, 'urgensi') !== false || strpos($namaKolom, 'kerusakan') !== false || strpos($namaKolom, 'prioritas') !== false) {
        return ['s', normalisasiUrgensiKeDb($urgensi, $infoKolom)];
    }
    if (strpos($namaKolom, 'status') !== false) {
        return ['s', 'dilaporkan'];
    }
    if (
        strpos($namaKolom, 'deskripsi') !== false ||
        strpos($namaKolom, 'keluhan') !== false ||
        strpos($namaKolom, 'kendala') !== false ||
        strpos($namaKolom, 'keterangan') !== false ||
        strpos($namaKolom, 'pesan') !== false
    ) {
        return ['s', $deskripsi];
    }
    if (strpos($tipe, 'int') !== false || strpos($tipe, 'decimal') !== false || strpos($tipe, 'float') !== false || strpos($tipe, 'double') !== false) {
        return ['i', 0];
    }
    if (strpos($tipe, 'date') !== false || strpos($tipe, 'time') !== false) {
        return ['RAW_NOW', null];
    }
    return ['s', '-'];
}

function catatLogMaintenance(mysqli $koneksi, int $idPelaku, string $aksi, string $idEntitas, string $keterangan): void
{
    try {
        $stmtLog = mysqli_prepare(
            $koneksi,
            "INSERT INTO log_aktivitas (id_pelaku, aksi, nama_entitas, id_entitas, keterangan) VALUES (?, ?, 'maintenance', ?, ?)"
        );
        if ($stmtLog) {
            mysqli_stmt_bind_param($stmtLog, 'isss', $idPelaku, $aksi, $idEntitas, $keterangan);
            mysqli_stmt_execute($stmtLog);
            mysqli_stmt_close($stmtLog);
        }
    } catch (Throwable $e) {
        // Abaikan jika log_aktivitas tidak tersedia
    }
}

function setStatusPcAman(mysqli $koneksi, int $idPc, string $statusBaru): void
{
    if ($idPc <= 0) {
        return;
    }
    try {
        $stmtCek = mysqli_prepare(
            $koneksi,
            "SELECT COUNT(*) AS aktif FROM absensi WHERE id_komputer = ? AND status_sesi = 'aktif'"
        );
        if ($stmtCek) {
            mysqli_stmt_bind_param($stmtCek, 'i', $idPc);
            mysqli_stmt_execute($stmtCek);
            $r = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtCek));
            mysqli_stmt_close($stmtCek);
            if ((int) ($r['aktif'] ?? 0) > 0) {
                return;
            }
        }
        $stmtUpd = mysqli_prepare($koneksi, "UPDATE komputer SET status_pc = ? WHERE id = ?");
        if ($stmtUpd) {
            mysqli_stmt_bind_param($stmtUpd, 'si', $statusBaru, $idPc);
            mysqli_stmt_execute($stmtUpd);
            mysqli_stmt_close($stmtUpd);
        }
    } catch (Throwable $e) {
        // Abaikan jika gagal
    }
}

$daftarLab = [];
try {
    $qLab = mysqli_query($koneksi, "SELECT id, kode_lab, nama_lab FROM laboratorium ORDER BY id ASC");
    if ($qLab) {
        while ($r = mysqli_fetch_assoc($qLab)) {
            $daftarLab[] = $r;
        }
    }
} catch (Throwable $e) {
    // Abaikan
}

$daftarPc = [];
try {
    $qPc = mysqli_query($koneksi, "SELECT id, id_lab, kode_pc, status_pc FROM komputer ORDER BY id_lab ASC, kode_pc ASC, id ASC");
    if ($qPc) {
        while ($r = mysqli_fetch_assoc($qPc)) {
            $daftarPc[] = $r;
        }
    }
} catch (Throwable $e) {
    // Abaikan
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $tokenPost = (string) ($_POST['csrf_token'] ?? '');
    if ($tokenPost === '' || !hash_equals($csrfToken, $tokenPost)) {
        $_SESSION['flash_error'] = 'Token keamanan tidak valid. Silakan muat ulang halaman.';
        header('Location: kerusakan.php');
        exit;
    }

    $aksi = $_POST['aksi'] ?? '';

    try {
        if ($aksi === 'lapor_kerusakan') {
            if ($namaTabelKerusakan === '' || $krColDeskripsi === '') {
                $_SESSION['flash_error'] = 'Tabel `laporan_kerusakan` atau kolom `deskripsi_masalah` tidak ditemukan.';
                header('Location: kerusakan.php');
                exit;
            }

            $labId = (int) ($_POST['id_lab'] ?? 0);
            $pcId = (int) ($_POST['id_komputer'] ?? 0);
            $urgensiMentah = trim($_POST['tingkat_urgensi'] ?? 'sedang');
            $infoUrg = $krColUrgensi !== '' ? ($strukturKr[$krColUrgensi] ?? []) : [];
            $urgensi = normalisasiUrgensiKeDb($urgensiMentah, $infoUrg);
            $deskripsi = trim($_POST['deskripsi'] ?? '');
            $setPerbaikanPc = !empty($_POST['set_status_perbaikan']);

            if ($labId <= 0 || $deskripsi === '') {
                $_SESSION['flash_error'] = 'Pilih laboratorium dan isi deskripsi kendala terlebih dahulu.';
                header('Location: kerusakan.php');
                exit;
            }

            $pcVal = $pcId > 0 ? $pcId : null;
            $fields = [];
            $placeholders = [];
            $types = '';
            $vals = [];

            if ($krColPelapor !== '') {
                $fields[] = "`{$krColPelapor}`";
                $placeholders[] = '?';
                $types .= 'i';
                $vals[] = $idPengguna;
            }
            if ($krColLab !== '') {
                $fields[] = "`{$krColLab}`";
                $placeholders[] = '?';
                $types .= 'i';
                $vals[] = $labId;
            }
            if ($krColPc !== '') {
                $fields[] = "`{$krColPc}`";
                $placeholders[] = '?';
                $types .= 'i';
                $vals[] = $pcVal;
            }
            if ($krColUrgensi !== '') {
                $fields[] = "`{$krColUrgensi}`";
                $placeholders[] = '?';
                $types .= 's';
                $vals[] = $urgensi;
            }

            $fields[] = "`{$krColDeskripsi}`";
            $placeholders[] = '?';
            $types .= 's';
            $vals[] = $deskripsi;

            if ($krColStatus !== '') {
                $fields[] = "`{$krColStatus}`";
                $placeholders[] = '?';
                $types .= 's';
                $vals[] = 'dilaporkan';
            }
            if ($krColWaktu !== '') {
                $fields[] = "`{$krColWaktu}`";
                $placeholders[] = 'NOW()';
            }

            $fieldNamesOnly = array_map(static fn($f) => trim($f, '`'), $fields);
            foreach ($strukturKr as $namaKol => $infoKol) {
                if (in_array($namaKol, $fieldNamesOnly, true)) {
                    continue;
                }
                $isNull = strtoupper((string) ($infoKol['Null'] ?? 'YES')) === 'YES';
                $hasDefault = array_key_exists('Default', $infoKol) && $infoKol['Default'] !== null;
                if (!$isNull && !$hasDefault) {
                    [$fbType, $fbVal] = nilaiFallbackKolomWajib($namaKol, $infoKol, $idPengguna, $labId, $pcVal, $urgensi, $deskripsi);
                    if ($fbType === 'RAW_NOW') {
                        $fields[] = "`{$namaKol}`";
                        $placeholders[] = 'NOW()';
                    } elseif ($fbType !== null) {
                        $fields[] = "`{$namaKol}`";
                        $placeholders[] = '?';
                        $types .= $fbType;
                        $vals[] = $fbVal;
                    }
                }
            }

            $sqlIns = "INSERT INTO `{$namaTabelKerusakan}` (" . implode(', ', $fields) . ") VALUES (" . implode(', ', $placeholders) . ")";
            $stmtIns = mysqli_prepare($koneksi, $sqlIns);
            if (!$stmtIns) {
                $_SESSION['flash_error'] = 'Gagal menyiapkan query laporan kerusakan: ' . mysqli_error($koneksi);
                header('Location: kerusakan.php');
                exit;
            }

            if ($types !== '') {
                mysqli_stmt_bind_param($stmtIns, $types, ...$vals);
            }

            if (mysqli_stmt_execute($stmtIns)) {
                $newId = (string) mysqli_insert_id($koneksi);
                if ($setPerbaikanPc && $pcId > 0) {
                    setStatusPcAman($koneksi, $pcId, 'perbaikan');
                }
                catatLogMaintenance($koneksi, $idPengguna, 'LAPOR_KERUSAKAN', $newId, "Laporan kerusakan #{$newId}: {$deskripsi}");
                $_SESSION['flash_success'] = "Laporan kerusakan #{$newId} berhasil disimpan.";
            } else {
                $_SESSION['flash_error'] = 'Gagal menyimpan laporan kerusakan: ' . mysqli_stmt_error($stmtIns);
            }
            mysqli_stmt_close($stmtIns);

            header('Location: kerusakan.php');
            exit;
        }

        if ($aksi === 'update_tiket_kerusakan' && $namaTabelKerusakan !== '' && $krColStatus !== '') {
            if ($kelompokPeran !== 'pengelola') {
                $_SESSION['flash_error'] = 'Hanya Pengelola Lab yang dapat memproses tiket kerusakan.';
                header('Location: kerusakan.php');
                exit;
            }

            $idTiketKr = (int) ($_POST['id_tiket'] ?? 0);
            $statusBaru = trim($_POST['status_baru'] ?? 'diproses');
            $balasanKr = trim($_POST['balasan_kerusakan'] ?? '');
            $kembalikanPc = !empty($_POST['kembalikan_pc_tersedia']);

            if ($idTiketKr > 0 && in_array($statusBaru, ['dilaporkan', 'diproses', 'selesai'], true)) {
                $sets = ["`{$krColStatus}` = ?"];
                $types = 's';
                $params = [$statusBaru];

                if ($krColPenanganan !== '') {
                    $sets[] = "`{$krColPenanganan}` = ?";
                    $types .= 'i';
                    $params[] = $idPengguna;
                }
                if ($balasanKr !== '' && $krColBalasan !== '') {
                    $sets[] = "`{$krColBalasan}` = ?";
                    $types .= 's';
                    $params[] = $namaPengguna . ' (Teknisi): ' . $balasanKr;
                }
                if ($statusBaru === 'selesai' && $krColSelesai !== '') {
                    $sets[] = "`{$krColSelesai}` = NOW()";
                }

                $types .= 'i';
                $params[] = $idTiketKr;

                $sqlUpd = "UPDATE `{$namaTabelKerusakan}` SET " . implode(', ', $sets) . " WHERE id = ?";
                $stmtUpd = mysqli_prepare($koneksi, $sqlUpd);
                if ($stmtUpd) {
                    mysqli_stmt_bind_param($stmtUpd, $types, ...$params);
                    mysqli_stmt_execute($stmtUpd);
                    mysqli_stmt_close($stmtUpd);
                }

                if ($statusBaru === 'selesai' && $kembalikanPc && $krColPc !== '') {
                    $qPcTarget = mysqli_prepare($koneksi, "SELECT `{$krColPc}` AS id_pc FROM `{$namaTabelKerusakan}` WHERE id = ? LIMIT 1");
                    if ($qPcTarget) {
                        mysqli_stmt_bind_param($qPcTarget, 'i', $idTiketKr);
                        mysqli_stmt_execute($qPcTarget);
                        $rowPcTarget = mysqli_fetch_assoc(mysqli_stmt_get_result($qPcTarget));
                        mysqli_stmt_close($qPcTarget);
                        if (!empty($rowPcTarget['id_pc'])) {
                            setStatusPcAman($koneksi, (int) $rowPcTarget['id_pc'], 'tersedia');
                        }
                    }
                }

                catatLogMaintenance($koneksi, $idPengguna, 'UPDATE_TIKET_KERUSAKAN', (string) $idTiketKr, "Status tiket #{$idTiketKr} -> {$statusBaru}");
                $_SESSION['flash_success'] = "Tiket kerusakan #{$idTiketKr} diperbarui menjadi " . strtoupper($statusBaru) . '.';
            }
            header('Location: kerusakan.php');
            exit;
        }

        if ($aksi === 'buat_panggilan' && $tabelPanggilanAda && $ptColPesan !== '') {
            $labId = (int) ($_POST['id_lab'] ?? 0);
            $pcId = (int) ($_POST['id_komputer'] ?? 0);
            $modePanggil = trim($_POST['mode_panggilan'] ?? 'panggil_teknisi');
            if (!in_array($modePanggil, ['pc_rusak', 'panggil_teknisi'], true)) {
                $modePanggil = 'panggil_teknisi';
            }
            $catatan = trim($_POST['catatan'] ?? '');

            if ($labId <= 0) {
                $_SESSION['flash_error'] = 'Pilih laboratorium terlebih dahulu.';
                header('Location: kerusakan.php');
                exit;
            }

            if ($modePanggil === 'pc_rusak') {
                $pesanFinal = $namaPengguna . ' melaporkan PC Rusak / bermasalah' . ($catatan !== '' ? " ({$catatan})." : '.');
                if ($pcId > 0) {
                    setStatusPcAman($koneksi, $pcId, 'rusak');
                }
            } else {
                $pesanFinal = $namaPengguna . ' menekan Panggil Teknisi ke PC — teknisi menuju lokasi' . ($catatan !== '' ? " ({$catatan})." : '.');
            }

            $fields = [];
            $placeholders = [];
            $types = '';
            $vals = [];

            if ($ptColPelapor !== '') {
                $fields[] = "`{$ptColPelapor}`";
                $placeholders[] = '?';
                $types .= 'i';
                $vals[] = $idPengguna;
            }
            if ($ptColLab !== '') {
                $fields[] = "`{$ptColLab}`";
                $placeholders[] = '?';
                $types .= 'i';
                $vals[] = $labId;
            }
            if ($ptColPc !== '') {
                $fields[] = "`{$ptColPc}`";
                $placeholders[] = '?';
                $types .= 'i';
                $vals[] = ($pcId > 0 ? $pcId : null);
            }

            $fields[] = "`{$ptColPesan}`";
            $placeholders[] = '?';
            $types .= 's';
            $vals[] = $pesanFinal;

            if ($ptColStatus !== '') {
                $fields[] = "`{$ptColStatus}`";
                $placeholders[] = '?';
                $types .= 's';
                $vals[] = 'menunggu';
            }
            if ($ptColWaktu !== '') {
                $fields[] = "`{$ptColWaktu}`";
                $placeholders[] = 'NOW()';
            }

            $sqlIns = "INSERT INTO `panggilan_teknisi` (" . implode(', ', $fields) . ") VALUES (" . implode(', ', $placeholders) . ")";
            $stmtIns = mysqli_prepare($koneksi, $sqlIns);
            if ($stmtIns) {
                if ($types !== '') {
                    mysqli_stmt_bind_param($stmtIns, $types, ...$vals);
                }
                if (mysqli_stmt_execute($stmtIns)) {
                    $newId = (string) mysqli_insert_id($koneksi);
                    catatLogMaintenance($koneksi, $idPengguna, 'PANGGIL_TEKNISI', $newId, $pesanFinal);
                    $_SESSION['flash_success'] = "Panggilan teknisi #{$newId} berhasil dikirim.";
                } else {
                    $_SESSION['flash_error'] = 'Gagal mengirim panggilan teknisi: ' . mysqli_stmt_error($stmtIns);
                }
                mysqli_stmt_close($stmtIns);
            }
            header('Location: kerusakan.php');
            exit;
        }

        if ($aksi === 'balas_tiket' && $tabelPanggilanAda) {
            if ($kelompokPeran !== 'pengelola') {
                $_SESSION['flash_error'] = 'Hanya Pengelola Lab yang dapat membalas panggilan teknisi.';
                header('Location: kerusakan.php');
                exit;
            }

            $idTiket = (int) ($_POST['id_panggilan'] ?? 0);
            $balasanText = trim($_POST['balasan'] ?? '');

            if ($idTiket <= 0 || $balasanText === '') {
                $_SESSION['flash_error'] = 'Balasan tidak boleh kosong.';
                header('Location: kerusakan.php');
                exit;
            }

            $formattedBalasan = $namaPengguna . ' (Teknisi): ' . $balasanText;
            $sets = [];
            $types = '';
            $params = [];

            if ($ptColBalasan !== '') {
                $sets[] = "`{$ptColBalasan}` = ?";
                $types .= 's';
                $params[] = $formattedBalasan;
            }
            if ($ptColStatus !== '') {
                $sets[] = "`{$ptColStatus}` = ?";
                $types .= 's';
                $params[] = 'ditanggapi';
            }

            if (!empty($sets)) {
                $types .= 'i';
                $params[] = $idTiket;
                $sqlUpd = "UPDATE `panggilan_teknisi` SET " . implode(', ', $sets) . " WHERE id = ?";
                $stmtUpd = mysqli_prepare($koneksi, $sqlUpd);
                if ($stmtUpd) {
                    mysqli_stmt_bind_param($stmtUpd, $types, ...$params);
                    if (mysqli_stmt_execute($stmtUpd)) {
                        catatLogMaintenance($koneksi, $idPengguna, 'BALAS_TEKNISI', (string) $idTiket, "Balas #{$idTiket}: {$balasanText}");
                        $_SESSION['flash_success'] = "Balasan panggilan teknisi #{$idTiket} berhasil dikirim.";
                    }
                    mysqli_stmt_close($stmtUpd);
                }
            }
            header('Location: kerusakan.php');
            exit;
        }

        if ($aksi === 'selesai_tiket' && $tabelPanggilanAda) {
            if ($kelompokPeran !== 'pengelola') {
                $_SESSION['flash_error'] = 'Hanya Pengelola Lab yang dapat menandai panggilan selesai.';
                header('Location: kerusakan.php');
                exit;
            }

            $idTiket = (int) ($_POST['id_panggilan'] ?? 0);
            $balasanOpsional = trim($_POST['balasan'] ?? '');

            if ($idTiket > 0) {
                $sets = [];
                $types = '';
                $params = [];

                if ($balasanOpsional !== '' && $ptColBalasan !== '') {
                    $sets[] = "`{$ptColBalasan}` = ?";
                    $types .= 's';
                    $params[] = $namaPengguna . ' (Teknisi): ' . $balasanOpsional;
                }
                if ($ptColStatus !== '') {
                    $sets[] = "`{$ptColStatus}` = ?";
                    $types .= 's';
                    $params[] = 'selesai';
                }

                if (!empty($sets)) {
                    $types .= 'i';
                    $params[] = $idTiket;
                    $sqlSel = "UPDATE `panggilan_teknisi` SET " . implode(', ', $sets) . " WHERE id = ?";
                    $stmtSel = mysqli_prepare($koneksi, $sqlSel);
                    if ($stmtSel) {
                        mysqli_stmt_bind_param($stmtSel, $types, ...$params);
                        mysqli_stmt_execute($stmtSel);
                        mysqli_stmt_close($stmtSel);
                    }
                }
                catatLogMaintenance($koneksi, $idPengguna, 'SELESAI_TEKNISI', (string) $idTiket, "Panggilan teknisi #{$idTiket} ditandai selesai");
                $_SESSION['flash_success'] = "Panggilan teknisi #{$idTiket} ditandai selesai.";
            }
            header('Location: kerusakan.php');
            exit;
        }
    } catch (Throwable $e) {
        $_SESSION['flash_error'] = 'Terjadi kendala saat menyimpan data: ' . $e->getMessage();
        header('Location: kerusakan.php');
        exit;
    }
}

$flashSukses = $_SESSION['flash_success'] ?? '';
$flashError = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

$filterStatusKerusakan = trim($_GET['status_kr'] ?? 'semua');
$filterStatusPanggilan = trim($_GET['status_pt'] ?? 'semua');
$cariKata = trim($_GET['q'] ?? '');

$cntDilaporkan = 0;
$cntDiproses = 0;
$cntSelesaiKerusakan = 0;
$daftarTiketKerusakan = [];

if ($namaTabelKerusakan !== '' && $krColDeskripsi !== '') {
    try {
        $exprUrg = $krColUrgensi !== '' ? "COALESCE(NULLIF(lk.`{$krColUrgensi}`, ''), 'sedang')" : "'sedang'";
        $exprBal = $krColBalasan !== '' ? "COALESCE(lk.`{$krColBalasan}`, '')" : "''";
        $exprSt = $krColStatus !== '' ? "COALESCE(NULLIF(lk.`{$krColStatus}`, ''), 'dilaporkan')" : "'dilaporkan'";
        $exprWkt = $krColWaktu !== '' ? "lk.`{$krColWaktu}`" : "NOW()";
        $joinP = $krColPelapor !== '' ? "LEFT JOIN pengguna p ON lk.`{$krColPelapor}` = p.id" : "LEFT JOIN pengguna p ON 1=0";
        $joinT = $krColPenanganan !== '' ? "LEFT JOIN pengguna t ON lk.`{$krColPenanganan}` = t.id" : "LEFT JOIN pengguna t ON 1=0";
        $joinL = $krColLab !== '' ? "LEFT JOIN laboratorium l ON lk.`{$krColLab}` = l.id" : "LEFT JOIN laboratorium l ON 1=0";
        $joinK = $krColPc !== '' ? "LEFT JOIN komputer k ON lk.`{$krColPc}` = k.id" : "LEFT JOIN komputer k ON 1=0";

        $sqlKr = "
            SELECT
                lk.id,
                {$exprUrg} AS tingkat_urgensi,
                lk.`{$krColDeskripsi}` AS deskripsi,
                {$exprBal} AS balasan_teknisi,
                {$exprSt} AS status_laporan,
                {$exprWkt} AS waktu_lapor,
                COALESCE(NULLIF(p.nama_lengkap, ''), 'Pengguna Lab') AS nama_pelapor,
                COALESCE(t.nama_lengkap, '') AS nama_teknisi,
                COALESCE(NULLIF(l.kode_lab, ''), 'LAB') AS kode_lab,
                COALESCE(NULLIF(l.nama_lab, ''), 'Laboratorium') AS nama_lab,
                COALESCE(k.kode_pc, '') AS kode_pc
            FROM `{$namaTabelKerusakan}` lk
            {$joinP}
            {$joinT}
            {$joinL}
            {$joinK}
            ORDER BY lk.id DESC
            LIMIT 100
        ";
        $resKr = mysqli_query($koneksi, $sqlKr);
        if ($resKr) {
            while ($r = mysqli_fetch_assoc($resKr)) {
                $stNorm = strtolower(trim((string) $r['status_laporan']));
                if (in_array($stNorm, ['selesai', 'resolved', 'ditutup'], true)) {
                    $stClean = 'selesai';
                    $cntSelesaiKerusakan++;
                } elseif (in_array($stNorm, ['diproses', 'proses', 'ditanggapi', 'perbaikan'], true)) {
                    $stClean = 'diproses';
                    $cntDiproses++;
                } else {
                    $stClean = 'dilaporkan';
                    $cntDilaporkan++;
                }
                $r['status_clean'] = $stClean;

                $urgLabel = strtolower(trim((string) $r['tingkat_urgensi']));
                $r['urgensi_label'] = ($urgLabel === 'berat' || $urgLabel === 'kritis') ? 'Kritis / Berat' : ucfirst($urgLabel);

                $balasanGabung = trim((string) $r['balasan_teknisi']);
                if ($balasanGabung === '' && !empty($r['nama_teknisi']) && $stClean !== 'dilaporkan') {
                    $balasanGabung = $r['nama_teknisi'] . ' (Teknisi): Tiket sedang ditangani.';
                }
                $r['balasan_tampil'] = $balasanGabung;

                $cocokSt = ($filterStatusKerusakan === 'semua' || $filterStatusKerusakan === $stClean);
                $haystack = strtolower($r['nama_pelapor'] . ' ' . $r['kode_lab'] . ' ' . $r['nama_lab'] . ' ' . $r['kode_pc'] . ' ' . $r['deskripsi'] . ' ' . $balasanGabung);
                $cocokQ = ($cariKata === '' || strpos($haystack, strtolower($cariKata)) !== false);

                if ($cocokSt && $cocokQ) {
                    $daftarTiketKerusakan[] = $r;
                }
            }
        }
    } catch (Throwable $e) {
        // Abaikan
    }
}

$cntPanggilanTotal = 0;
$cntPanggilanAktif = 0;
$daftarPanggilan = [];

if ($tabelPanggilanAda && $ptColPesan !== '') {
    try {
        $exprPtBal = $ptColBalasan !== '' ? "COALESCE(pt.`{$ptColBalasan}`, '')" : "''";
        $exprPtSt = $ptColStatus !== '' ? "COALESCE(NULLIF(pt.`{$ptColStatus}`, ''), 'menunggu')" : "'menunggu'";
        $exprPtWkt = $ptColWaktu !== '' ? "pt.`{$ptColWaktu}`" : "NOW()";
        $joinPtP = $ptColPelapor !== '' ? "LEFT JOIN pengguna p ON pt.`{$ptColPelapor}` = p.id" : "LEFT JOIN pengguna p ON 1=0";
        $joinPtL = $ptColLab !== '' ? "LEFT JOIN laboratorium l ON pt.`{$ptColLab}` = l.id" : "LEFT JOIN laboratorium l ON 1=0";
        $joinPtK = $ptColPc !== '' ? "LEFT JOIN komputer k ON pt.`{$ptColPc}` = k.id" : "LEFT JOIN komputer k ON 1=0";

        $sqlPt = "
            SELECT
                pt.id,
                pt.`{$ptColPesan}` AS pesan,
                {$exprPtBal} AS balasan_teknisi,
                {$exprPtSt} AS status_panggilan,
                {$exprPtWkt} AS waktu_dibuat,
                COALESCE(NULLIF(p.nama_lengkap, ''), 'Pengguna Lab') AS nama_pelapor,
                COALESCE(NULLIF(l.kode_lab, ''), 'LAB') AS kode_lab,
                COALESCE(NULLIF(l.nama_lab, ''), 'Laboratorium') AS nama_lab,
                COALESCE(k.kode_pc, '') AS kode_pc
            FROM `panggilan_teknisi` pt
            {$joinPtP}
            {$joinPtL}
            {$joinPtK}
            ORDER BY pt.id DESC
            LIMIT 100
        ";
        $resPt = mysqli_query($koneksi, $sqlPt);
        if ($resPt) {
            while ($r = mysqli_fetch_assoc($resPt)) {
                $stNorm = strtolower(trim((string) $r['status_panggilan']));
                if (in_array($stNorm, ['selesai', 'resolved', 'ditutup'], true)) {
                    $stClean = 'selesai';
                } elseif (in_array($stNorm, ['ditanggapi', 'diproses', 'proses', 'menuju'], true)) {
                    $stClean = 'ditanggapi';
                    $cntPanggilanAktif++;
                } else {
                    $stClean = 'menunggu';
                    $cntPanggilanAktif++;
                }
                $cntPanggilanTotal++;

                $r['status_clean'] = $stClean;
                $r['status_label'] = strtoupper($stClean);

                $cocokSt = ($filterStatusPanggilan === 'semua' || $filterStatusPanggilan === $stClean);
                $haystack = strtolower($r['nama_pelapor'] . ' ' . $r['kode_lab'] . ' ' . $r['nama_lab'] . ' ' . $r['kode_pc'] . ' ' . $r['pesan'] . ' ' . $r['balasan_teknisi']);
                $cocokQ = ($cariKata === '' || strpos($haystack, strtolower($cariKata)) !== false);

                if ($cocokSt && $cocokQ) {
                    $daftarPanggilan[] = $r;
                }
            }
        }
    } catch (Throwable $e) {
        // Abaikan
    }
}

$pintasanTeknisi = [
    'Tolong ganti PC terlebih dahulu, saya belum bisa ke sana sekarang.',
    'Sedang menangani lab lain, pindah ke unit PC kosong terdekat dulu ya.',
    'Sebentar lagi saya menuju lokasi ruang lab.',
    'Perlu pengecekan lanjutan setelah jam praktikum selesai.',
];

$pageTitle = 'Maintenance & Panggilan Teknisi — SIM-LAB TI UNWAHAS';
$pageHeading = 'Maintenance & Panggilan Teknisi';
$pageSubtitle = 'Pelaporan kendala, pemanggilan teknisi, komentar & pintasan balasan';
$activeNav = 'kerusakan';

$extraStyles = <<<'CSS'
@keyframes pulseDot {
    0% { box-shadow: 0 0 0 0 rgba(52, 211, 153, 0.65); }
    70% { box-shadow: 0 0 0 8px rgba(52, 211, 153, 0); }
    100% { box-shadow: 0 0 0 0 rgba(52, 211, 153, 0); }
}

.maint-hero-banner {
    background: linear-gradient(125deg, #064e3b 0%, #0f766e 55%, #115e59 100%);
    color: #ffffff;
    border-radius: 18px;
    padding: 18px 22px;
    box-shadow: 0 14px 30px -16px rgba(6, 78, 59, 0.55);
    margin-bottom: 18px;
}

.maint-hero-sub {
    color: #ecfdf5;
    font-size: 0.82rem;
    opacity: 0.94;
}

.maint-live-pill {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    background: rgba(255, 255, 255, 0.16);
    border: 1px solid rgba(255, 255, 255, 0.28);
    border-radius: 999px;
    padding: 5px 13px;
    font-size: 0.76rem;
    font-weight: 700;
    color: #ffffff;
}

.maint-role-pill {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    background: rgba(15, 23, 42, 0.28);
    border: 1px solid rgba(255, 255, 255, 0.22);
    border-radius: 999px;
    padding: 5px 13px;
    font-size: 0.74rem;
    font-weight: 600;
    color: #f8fafc;
}

.maint-live-dot {
    width: 8px;
    height: 8px;
    border-radius: 50%;
    background: #34d399;
    animation: pulseDot 2s infinite;
}

.maint-kpi-card {
    background: #ffffff;
    border: 1px solid #e2e8f0;
    border-radius: 16px;
    padding: 16px 18px;
    box-shadow: 0 6px 20px -14px rgba(15, 23, 42, 0.14);
    transition: transform 0.18s ease, box-shadow 0.18s ease, border-color 0.18s ease;
    height: 100%;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 14px;
}

.maint-kpi-card:hover {
    transform: translateY(-2px);
    box-shadow: 0 14px 26px -16px rgba(15, 23, 42, 0.22);
    border-color: #cbd5e1;
}

.maint-kpi-label {
    font-size: 0.68rem;
    font-weight: 800;
    letter-spacing: 0.05em;
    text-transform: uppercase;
    color: #64748b;
    margin-bottom: 4px;
}

.maint-kpi-num {
    font-size: 1.65rem;
    font-weight: 800;
    color: #0f172a;
    line-height: 1.1;
}

.maint-kpi-icon {
    width: 46px;
    height: 46px;
    border-radius: 13px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 1.2rem;
    flex-shrink: 0;
}

.maint-panel {
    background: #ffffff;
    border: 1px solid #e2e8f0;
    border-radius: 18px;
    padding: 20px 22px;
    box-shadow: 0 10px 24px -16px rgba(15, 23, 42, 0.14);
}

.maint-panel-head {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-start;
    justify-content: space-between;
    gap: 12px;
    padding-bottom: 13px;
    margin-bottom: 16px;
    border-bottom: 1px solid #f1f5f9;
}

.panel-heading-row {
    display: inline-flex;
    align-items: center;
    gap: 9px;
    margin-bottom: 3px;
}

.panel-heading-icon {
    width: 28px;
    height: 28px;
    border-radius: 8px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 0.92rem;
    flex-shrink: 0;
}

.maint-panel-title {
    font-size: 0.98rem;
    font-weight: 700;
    color: #0f172a;
    margin: 0;
    line-height: 1.3;
}

.maint-panel-sub {
    font-size: 0.78rem;
    color: #64748b;
    margin: 0;
    line-height: 1.4;
}

.mode-switch-group {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    background: #f1f5f9;
    padding: 4px;
    border-radius: 12px;
    gap: 6px;
    margin-bottom: 14px;
}

.mode-switch-btn {
    border: 0;
    background: transparent;
    color: #475569;
    font-size: 0.8rem;
    font-weight: 700;
    padding: 8px 12px;
    border-radius: 9px;
    cursor: pointer;
    transition: all 0.16s ease;
}

.mode-switch-btn.active-danger {
    background: linear-gradient(135deg, #dc2626 0%, #b91c1c 100%);
    color: #ffffff;
    box-shadow: 0 6px 14px -6px rgba(220, 38, 38, 0.55);
}

.mode-switch-btn.active-dark {
    background: linear-gradient(135deg, #0f172a 0%, #1e293b 100%);
    color: #ffffff;
    box-shadow: 0 6px 14px -6px rgba(15, 23, 42, 0.5);
}

.btn-kirim-merah {
    background: linear-gradient(135deg, #ef4444 0%, #dc2626 100%);
    border: 0;
    color: #ffffff;
    font-weight: 700;
    font-size: 0.84rem;
    border-radius: 11px;
    padding: 10px 14px;
    width: 100%;
    box-shadow: 0 8px 18px -8px rgba(220, 38, 38, 0.55);
    transition: transform 0.14s ease, filter 0.14s ease;
}

.btn-kirim-merah:hover {
    filter: brightness(0.96);
    transform: translateY(-1px);
    color: #ffffff;
}

.btn-kirim-gelap {
    background: linear-gradient(135deg, #1e293b 0%, #0f172a 100%);
    border: 0;
    color: #ffffff;
    font-weight: 700;
    font-size: 0.84rem;
    border-radius: 11px;
    padding: 10px 14px;
    width: 100%;
    box-shadow: 0 8px 18px -8px rgba(15, 23, 42, 0.45);
    transition: transform 0.14s ease, filter 0.14s ease;
}

.btn-kirim-gelap:hover {
    filter: brightness(1.06);
    transform: translateY(-1px);
    color: #ffffff;
}

.empty-state-box {
    border: 1px dashed #cbd5e1;
    border-radius: 14px;
    padding: 32px 18px;
    text-align: center;
    color: #64748b;
    font-size: 0.84rem;
    background: #f8fafc;
}

.badge-panggilan-pink {
    background: #ffe4e6;
    color: #be123c;
    font-size: 0.72rem;
    font-weight: 700;
    padding: 5px 12px;
    border-radius: 999px;
    white-space: nowrap;
}

.teknisi-scroll-list {
    max-height: 620px;
    overflow-y: auto;
    padding-right: 4px;
}

.teknisi-card {
    background: #ffffff;
    border: 1px solid #e2e8f0;
    border-radius: 15px;
    padding: 15px 17px;
    box-shadow: 0 6px 18px -14px rgba(15, 23, 42, 0.16);
    transition: border-color 0.16s ease, box-shadow 0.16s ease;
}

.teknisi-card:hover {
    border-color: #cbd5e1;
    box-shadow: 0 12px 24px -16px rgba(15, 23, 42, 0.22);
}

.teknisi-header {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 8px 12px;
    margin-bottom: 7px;
}

.teknisi-user-meta {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
}

.teknisi-nama {
    font-weight: 700;
    font-size: 0.92rem;
    color: #0f172a;
}

.teknisi-lokasi-badge {
    background: #ecfdf5;
    color: #047857;
    border: 1px solid #a7f3d0;
    font-size: 0.7rem;
    font-weight: 700;
    padding: 2px 9px;
    border-radius: 999px;
    white-space: nowrap;
}

.teknisi-status-row {
    display: flex;
    align-items: center;
    gap: 10px;
    margin-left: auto;
}

.badge-ditanggapi {
    background: #dbeafe;
    color: #1d4ed8;
    font-size: 0.69rem;
    font-weight: 700;
    padding: 3px 10px;
    border-radius: 999px;
    text-transform: uppercase;
    white-space: nowrap;
}

.badge-menunggu {
    background: #fef3c7;
    color: #b45309;
    font-size: 0.69rem;
    font-weight: 700;
    padding: 3px 10px;
    border-radius: 999px;
    text-transform: uppercase;
    white-space: nowrap;
}

.badge-selesai {
    background: #dcfce7;
    color: #15803d;
    font-size: 0.69rem;
    font-weight: 700;
    padding: 3px 10px;
    border-radius: 999px;
    text-transform: uppercase;
    white-space: nowrap;
}

.teknisi-waktu {
    font-size: 0.75rem;
    color: #64748b;
    white-space: nowrap;
}

.teknisi-pesan {
    font-size: 0.85rem;
    color: #1e293b;
    line-height: 1.48;
    margin-bottom: 10px;
}

.teknisi-respon-box {
    background: #f0f9ff;
    border: 1px solid #bae6fd;
    border-left: 3.5px solid #0284c7;
    border-radius: 11px;
    padding: 9px 12px;
    font-size: 0.81rem;
    color: #0f172a;
    margin-bottom: 11px;
    display: flex;
    align-items: flex-start;
    gap: 9px;
}

.teknisi-respon-box i {
    color: #0284c7;
    margin-top: 2px;
    flex-shrink: 0;
}

.quick-reply-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 7px;
    margin-bottom: 11px;
}

@media (max-width: 575.98px) {
    .quick-reply-grid {
        grid-template-columns: 1fr;
    }
}

.quick-reply-btn {
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    color: #1e293b;
    border-radius: 10px;
    padding: 7px 10px;
    font-size: 0.75rem;
    font-weight: 500;
    text-align: left;
    line-height: 1.32;
    display: flex;
    align-items: flex-start;
    gap: 7px;
    cursor: pointer;
    transition: all 0.15s ease;
}

.quick-reply-btn:hover {
    background: #ecfdf5;
    border-color: #10b981;
    color: #047857;
    transform: translateY(-1px);
}

.quick-reply-btn .bolt {
    color: #f59e0b;
    flex-shrink: 0;
    margin-top: 1px;
}

.balasan-form-stack {
    display: flex;
    flex-direction: column;
    gap: 8px;
}

.balasan-input {
    border-radius: 10px;
    border: 1px solid #cbd5e1;
    font-size: 0.83rem;
    padding: 8px 12px;
    width: 100%;
    transition: border-color 0.15s ease, box-shadow 0.15s ease;
}

.balasan-input:focus {
    border-color: #059669;
    box-shadow: 0 0 0 3px rgba(5, 150, 105, 0.15);
    outline: none;
}

.balasan-actions {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    gap: 8px;
}

.btn-kirim-balas {
    background: #ffffff;
    border: 1px solid #cbd5e1;
    color: #1e293b;
    border-radius: 10px;
    padding: 6px 13px;
    font-size: 0.79rem;
    font-weight: 600;
    cursor: pointer;
    transition: background-color 0.15s ease;
}

.btn-kirim-balas:hover {
    background: #f1f5f9;
}

.btn-selesai-tiket {
    background: linear-gradient(135deg, #10b981 0%, #059669 100%);
    border: 0;
    color: #ffffff;
    border-radius: 10px;
    padding: 6px 15px;
    font-size: 0.79rem;
    font-weight: 700;
    display: inline-flex;
    align-items: center;
    gap: 6px;
    cursor: pointer;
    box-shadow: 0 6px 14px -6px rgba(5, 150, 105, 0.55);
    transition: filter 0.15s ease;
}

.btn-selesai-tiket:hover {
    filter: brightness(0.96);
}
CSS;

require_once __DIR__ . '/layout_header.php';
?>

<?php if ($flashSukses !== ''): ?>
    <div class="alert alert-success alert-dismissible fade show rounded-3 mb-3" role="alert">
        <i class="bi bi-check-circle-fill me-2"></i><?= htmlspecialchars($flashSukses) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
<?php endif; ?>

<?php if ($flashError !== ''): ?>
    <div class="alert alert-danger alert-dismissible fade show rounded-3 mb-3" role="alert">
        <i class="bi bi-exclamation-triangle-fill me-2"></i><?= htmlspecialchars($flashError) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
<?php endif; ?>

<!-- BANNER RINGKAS & PENCARIAN CEPAT -->
<div class="maint-hero-banner d-flex flex-wrap justify-content-between align-items-center gap-3">
    <div>
        <div class="d-flex flex-wrap align-items-center gap-2 mb-1.5">
            <span class="maint-live-pill">
                <span class="maint-live-dot"></span>
                <span><?= $cntPanggilanAktif ?> Panggilan Aktif</span>
            </span>
            <span class="maint-role-pill">
                <i class="bi bi-shield-check"></i>
                <span><?= htmlspecialchars($labelKelompokPeran) ?></span>
            </span>
        </div>
        <div class="maint-hero-sub">
            Kelola laporan kerusakan unit PC, panggil teknisi darurat, dan balas tiket dengan pintasan sekali klik.
        </div>
    </div>

    <form method="GET" action="kerusakan.php" class="d-flex flex-wrap align-items-center gap-2">
        <input type="hidden" name="status_kr" value="<?= htmlspecialchars($filterStatusKerusakan) ?>">
        <input type="hidden" name="status_pt" value="<?= htmlspecialchars($filterStatusPanggilan) ?>">
        <input
            type="text"
            name="q"
            value="<?= htmlspecialchars($cariKata) ?>"
            class="form-control form-control-sm rounded-3 border-0 shadow-sm"
            style="width: 215px;"
            placeholder="Cari PC, lab, nama, pesan..."
        >
        <button type="submit" class="btn btn-light btn-sm fw-semibold rounded-3 px-3">Cari</button>
        <?php if ($cariKata !== '' || $filterStatusKerusakan !== 'semua' || $filterStatusPanggilan !== 'semua'): ?>
            <a href="kerusakan.php" class="btn btn-outline-light btn-sm rounded-3 px-3">Reset</a>
        <?php endif; ?>
    </form>
</div>

<!-- 4 KARTU RINGKASAN ATAS -->
<div class="row g-3 mb-4">
    <div class="col-6 col-md-3">
        <div class="maint-kpi-card">
            <div>
                <div class="maint-kpi-label">DILAPORKAN</div>
                <div class="maint-kpi-num"><?= $cntDilaporkan ?></div>
            </div>
            <span class="maint-kpi-icon bg-danger-subtle text-danger">
                <i class="bi bi-exclamation-circle-fill"></i>
            </span>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="maint-kpi-card">
            <div>
                <div class="maint-kpi-label">DIPROSES</div>
                <div class="maint-kpi-num"><?= $cntDiproses ?></div>
            </div>
            <span class="maint-kpi-icon bg-primary-subtle text-primary">
                <i class="bi bi-gear-wide-connected"></i>
            </span>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="maint-kpi-card">
            <div>
                <div class="maint-kpi-label">SELESAI</div>
                <div class="maint-kpi-num"><?= $cntSelesaiKerusakan ?></div>
            </div>
            <span class="maint-kpi-icon bg-success-subtle text-success">
                <i class="bi bi-patch-check-fill"></i>
            </span>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="maint-kpi-card">
            <div>
                <div class="maint-kpi-label">PANGGILAN TEKNISI</div>
                <div class="maint-kpi-num"><?= $cntPanggilanTotal ?></div>
            </div>
            <span class="maint-kpi-icon bg-warning-subtle text-warning-emphasis">
                <i class="bi bi-headset"></i>
            </span>
        </div>
    </div>
</div>

<!-- GRID UTAMA -->
<div class="row g-4 align-items-start">
    <!-- KOLOM KIRI -->
    <div class="col-12 col-lg-5 d-flex flex-column gap-4">
        <section class="maint-panel">
            <div class="maint-panel-head">
                <div>
                    <div class="panel-heading-row">
                        <span class="panel-heading-icon bg-danger-subtle text-danger">
                            <i class="bi bi-tools"></i>
                        </span>
                        <h2 class="maint-panel-title">Laporkan Kerusakan Komputer / Fasilitas</h2>
                    </div>
                    <p class="maint-panel-sub">PC yang dilaporkan otomatis ditandai &ldquo;Dalam Perbaikan&rdquo; agar tidak dipilih pengguna.</p>
                </div>
            </div>

            <form method="POST" action="kerusakan.php">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                <input type="hidden" name="aksi" value="lapor_kerusakan">

                <div class="mb-3">
                    <label class="form-label small fw-semibold text-dark mb-1">Laboratorium</label>
                    <select name="id_lab" id="labKerusakanSelect" class="form-select form-select-sm rounded-3" onchange="syncPcDropdown('labKerusakanSelect', 'pcKerusakanSelect')">
                        <?php foreach ($daftarLab as $lab): ?>
                            <option value="<?= (int) $lab['id'] ?>"><?= htmlspecialchars($lab['nama_lab']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="row g-2 mb-3">
                    <div class="col-6">
                        <label class="form-label small fw-semibold text-dark mb-1">Unit PC / Fasilitas</label>
                        <select name="id_komputer" id="pcKerusakanSelect" class="form-select form-select-sm rounded-3">
                            <option value="">-- Umum / Fasilitas --</option>
                            <?php foreach ($daftarPc as $pc): ?>
                                <option value="<?= (int) $pc['id'] ?>" data-lab="<?= (int) $pc['id_lab'] ?>">
                                    <?= htmlspecialchars($pc['kode_pc']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-semibold text-dark mb-1">Tingkat Urgensi</label>
                        <select name="tingkat_urgensi" class="form-select form-select-sm rounded-3">
                            <option value="ringan">Ringan</option>
                            <option value="sedang" selected>Sedang (Mengganggu)</option>
                            <option value="berat">Berat / Kritis (Tidak Bisa Dipakai)</option>
                        </select>
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label small fw-semibold text-dark mb-1">Deskripsi Kendala</label>
                    <textarea name="deskripsi" rows="3" class="form-control form-control-sm rounded-3" placeholder="Jelaskan kendala perangkat keras, jaringan, atau software..." required></textarea>
                </div>

                <div class="form-check mb-3">
                    <input class="form-check-input" type="checkbox" name="set_status_perbaikan" value="1" id="chkPerbaikanPc" checked>
                    <label class="form-check-label small text-muted" for="chkPerbaikanPc">
                        Ubah status unit PC terpilih menjadi <strong>Perbaikan</strong>
                    </label>
                </div>

                <button type="submit" class="btn-kirim-merah">
                    <i class="bi bi-exclamation-triangle-fill me-2"></i>Kirim Laporan Kerusakan
                </button>
            </form>
        </section>

        <section class="maint-panel">
            <div class="maint-panel-head">
                <div>
                    <div class="panel-heading-row">
                        <span class="panel-heading-icon bg-danger-subtle text-danger">
                            <i class="bi bi-megaphone-fill"></i>
                        </span>
                        <h2 class="maint-panel-title">Panggil Teknisi Cepat</h2>
                    </div>
                    <p class="maint-panel-sub">Kirim panggilan darurat ke meja/PC langsung ke daftar tindak lanjut.</p>
                </div>
            </div>

            <form method="POST" action="kerusakan.php">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                <input type="hidden" name="aksi" value="buat_panggilan">
                <input type="hidden" name="mode_panggilan" id="modePanggilanInput" value="pc_rusak">

                <div class="mode-switch-group">
                    <button type="button" id="btnTabPcRusak" class="mode-switch-btn active-danger" onclick="pilihModePanggilan('pc_rusak')">
                        PC Rusak
                    </button>
                    <button type="button" id="btnTabPanggilTeknisi" class="mode-switch-btn" onclick="pilihModePanggilan('panggil_teknisi')">
                        Panggil Teknisi
                    </button>
                </div>

                <div class="row g-2 mb-3">
                    <div class="col-6">
                        <label class="form-label small fw-semibold text-dark mb-1">Lab</label>
                        <select name="id_lab" id="labPanggilSelect" class="form-select form-select-sm rounded-3" onchange="syncPcDropdown('labPanggilSelect', 'pcPanggilSelect')">
                            <?php foreach ($daftarLab as $lab): ?>
                                <option value="<?= (int) $lab['id'] ?>"><?= htmlspecialchars($lab['kode_lab']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-semibold text-dark mb-1">Unit PC</label>
                        <select name="id_komputer" id="pcPanggilSelect" class="form-select form-select-sm rounded-3">
                            <option value="">Umum / Area Ruangan</option>
                            <?php foreach ($daftarPc as $pc): ?>
                                <option value="<?= (int) $pc['id'] ?>" data-lab="<?= (int) $pc['id_lab'] ?>">
                                    <?= htmlspecialchars($pc['kode_pc']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="mb-3">
                    <input
                        type="text"
                        name="catatan"
                        id="catatanPanggilInput"
                        class="form-control form-control-sm rounded-3 py-2"
                        placeholder="Catatan kendala PC rusak (opsional)..."
                    >
                </div>

                <button type="submit" id="btnSubmitPanggilan" class="btn-kirim-merah">
                    <i class="bi bi-exclamation-octagon-fill me-2"></i>Kirim Laporan PC Rusak
                </button>
            </form>
        </section>
    </div>

    <!-- KOLOM KANAN -->
    <div class="col-12 col-lg-7 d-flex flex-column gap-4">
        <section class="maint-panel">
            <div class="maint-panel-head">
                <div>
                    <div class="panel-heading-row">
                        <span class="panel-heading-icon bg-primary-subtle text-primary">
                            <i class="bi bi-card-checklist"></i>
                        </span>
                        <h2 class="maint-panel-title">Daftar Tiket Pemeliharaan &amp; Perbaikan</h2>
                    </div>
                    <p class="maint-panel-sub">Tanggapi dengan komentar atau pintasan balasan teknisi.</p>
                </div>
                <form method="GET" action="kerusakan.php" class="d-flex align-items-center gap-2">
                    <input type="hidden" name="status_pt" value="<?= htmlspecialchars($filterStatusPanggilan) ?>">
                    <input type="hidden" name="q" value="<?= htmlspecialchars($cariKata) ?>">
                    <select name="status_kr" class="form-select form-select-sm rounded-3" style="width: auto;" onchange="this.form.submit()">
                        <option value="semua" <?= $filterStatusKerusakan === 'semua' ? 'selected' : '' ?>>Semua Status</option>
                        <option value="dilaporkan" <?= $filterStatusKerusakan === 'dilaporkan' ? 'selected' : '' ?>>Dilaporkan</option>
                        <option value="diproses" <?= $filterStatusKerusakan === 'diproses' ? 'selected' : '' ?>>Diproses</option>
                        <option value="selesai" <?= $filterStatusKerusakan === 'selesai' ? 'selected' : '' ?>>Selesai</option>
                    </select>
                    <span class="badge bg-light text-dark border rounded-pill px-3 py-2"><?= count($daftarTiketKerusakan) ?> Laporan</span>
                </form>
            </div>

            <?php if (empty($daftarTiketKerusakan)): ?>
                <div class="empty-state-box">
                    <i class="bi bi-wrench-adjustable fs-3 d-block mb-2 opacity-60"></i>
                    Tidak ada data laporan kerusakan fasilitas.
                </div>
            <?php else: ?>
                <div class="d-flex flex-column gap-3" style="max-height: 360px; overflow-y: auto; padding-right: 4px;">
                    <?php foreach ($daftarTiketKerusakan as $tk): ?>
                        <?php
                        $stKr = $tk['status_clean'];
                        $badgeKr = $stKr === 'selesai' ? 'badge-selesai' : ($stKr === 'diproses' ? 'badge-ditanggapi' : 'badge-menunggu');
                        $lokKr = $tk['kode_lab'] . (!empty($tk['kode_pc']) ? ' • ' . $tk['kode_pc'] : '');
                        ?>
                        <div class="border rounded-3 p-3 bg-white">
                            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-1.5">
                                <div class="d-flex align-items-center gap-2">
                                    <span class="fw-bold small text-dark">#<?= (int) $tk['id'] ?> &bull; <?= htmlspecialchars($tk['nama_pelapor']) ?></span>
                                    <span class="teknisi-lokasi-badge"><?= htmlspecialchars($lokKr) ?></span>
                                    <span class="badge bg-light text-secondary border rounded-pill" style="font-size: 0.68rem;">
                                        <?= htmlspecialchars((string) $tk['urgensi_label']) ?>
                                    </span>
                                </div>
                                <div class="d-flex align-items-center gap-2">
                                    <span class="<?= $badgeKr ?>"><?= htmlspecialchars(strtoupper($stKr)) ?></span>
                                    <span class="teknisi-waktu"><?= htmlspecialchars($tk['waktu_lapor']) ?></span>
                                </div>
                            </div>

                            <div class="small text-dark mb-2"><?= htmlspecialchars($tk['deskripsi']) ?></div>

                            <?php if (!empty($tk['balasan_tampil'])): ?>
                                <div class="teknisi-respon-box mb-2">
                                    <i class="bi bi-chat-dots-fill"></i>
                                    <div><?= htmlspecialchars($tk['balasan_tampil']) ?></div>
                                </div>
                            <?php endif; ?>

                            <?php if ($kelompokPeran === 'pengelola' && $stKr !== 'selesai'): ?>
                                <form method="POST" action="kerusakan.php" class="d-flex flex-wrap align-items-center gap-2 pt-2 border-top">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                    <input type="hidden" name="aksi" value="update_tiket_kerusakan">
                                    <input type="hidden" name="id_tiket" value="<?= (int) $tk['id'] ?>">
                                    <input type="text" name="balasan_kerusakan" class="form-control form-control-sm rounded-3 flex-grow-1" style="min-width: 180px;" placeholder="Catatan tindak lanjut teknisi...">
                                    <select name="status_baru" class="form-select form-select-sm rounded-3" style="width: auto;">
                                        <option value="diproses" <?= $stKr === 'diproses' ? 'selected' : '' ?>>Diproses</option>
                                        <option value="selesai">Selesai</option>
                                    </select>
                                    <div class="form-check m-0">
                                        <input class="form-check-input" type="checkbox" name="kembalikan_pc_tersedia" value="1" id="chkPcSelesai<?= (int) $tk['id'] ?>" checked>
                                        <label class="form-check-label" style="font-size: 0.74rem;" for="chkPcSelesai<?= (int) $tk['id'] ?>">PC Tersedia</label>
                                    </div>
                                    <button type="submit" class="btn btn-success btn-sm rounded-3 px-3 fw-semibold">Simpan</button>
                                </form>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

        <section class="maint-panel">
            <div class="maint-panel-head">
                <div>
                    <div class="panel-heading-row">
                        <span class="panel-heading-icon bg-danger-subtle text-danger">
                            <i class="bi bi-telephone-inbound-fill"></i>
                        </span>
                        <h2 class="maint-panel-title">Riwayat &amp; Tindak Lanjut Panggilan Teknisi</h2>
                    </div>
                    <p class="maint-panel-sub">Klik pintasan balasan atau tulis komentar lalu klik Kirim Balasan / Selesai.</p>
                </div>

                <form method="GET" action="kerusakan.php" class="d-flex align-items-center gap-2">
                    <input type="hidden" name="status_kr" value="<?= htmlspecialchars($filterStatusKerusakan) ?>">
                    <input type="hidden" name="q" value="<?= htmlspecialchars($cariKata) ?>">
                    <select name="status_pt" class="form-select form-select-sm rounded-3" style="width: auto;" onchange="this.form.submit()">
                        <option value="semua" <?= $filterStatusPanggilan === 'semua' ? 'selected' : '' ?>>Semua Status</option>
                        <option value="menunggu" <?= $filterStatusPanggilan === 'menunggu' ? 'selected' : '' ?>>Menunggu</option>
                        <option value="ditanggapi" <?= $filterStatusPanggilan === 'ditanggapi' ? 'selected' : '' ?>>Ditanggapi</option>
                        <option value="selesai" <?= $filterStatusPanggilan === 'selesai' ? 'selected' : '' ?>>Selesai</option>
                    </select>
                    <span class="badge-panggilan-pink"><?= $cntPanggilanAktif ?> Panggilan</span>
                </form>
            </div>

            <div class="teknisi-scroll-list d-flex flex-column gap-3">
                <?php if (empty($daftarPanggilan)): ?>
                    <div class="empty-state-box">
                        <i class="bi bi-inbox fs-3 d-block mb-2 opacity-60"></i>
                        Belum ada riwayat panggilan teknisi.
                    </div>
                <?php else: ?>
                    <?php foreach ($daftarPanggilan as $ptItem): ?>
                        <?php
                        $stPt = $ptItem['status_clean'];
                        $badgePt = $stPt === 'selesai' ? 'badge-selesai' : ($stPt === 'ditanggapi' ? 'badge-ditanggapi' : 'badge-menunggu');
                        $lokPt = $ptItem['kode_lab'] . (!empty($ptItem['kode_pc']) ? ' • ' . $ptItem['kode_pc'] : '');
                        ?>
                        <div class="teknisi-card">
                            <div class="teknisi-header">
                                <div class="teknisi-user-meta">
                                    <span class="teknisi-nama"><?= htmlspecialchars($ptItem['nama_pelapor']) ?></span>
                                    <span class="teknisi-lokasi-badge"><?= htmlspecialchars($lokPt) ?></span>
                                </div>
                                <div class="teknisi-status-row">
                                    <span class="<?= $badgePt ?>"><?= htmlspecialchars($ptItem['status_label']) ?></span>
                                    <span class="teknisi-waktu"><?= htmlspecialchars($ptItem['waktu_dibuat']) ?></span>
                                </div>
                            </div>

                            <div class="teknisi-pesan">
                                <?= htmlspecialchars($ptItem['pesan']) ?>
                            </div>

                            <?php if (!empty($ptItem['balasan_teknisi'])): ?>
                                <div class="teknisi-respon-box">
                                    <i class="bi bi-chat-dots-fill"></i>
                                    <div><?= htmlspecialchars($ptItem['balasan_teknisi']) ?></div>
                                </div>
                            <?php endif; ?>

                            <?php if ($kelompokPeran === 'pengelola' && $stPt !== 'selesai'): ?>
                                <div class="quick-reply-grid">
                                    <?php foreach ($pintasanTeknisi as $ptTip): ?>
                                        <button type="button" class="quick-reply-btn" onclick="pakaiPintasanTeknisi(this, <?= json_encode($ptTip, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)">
                                            <i class="bi bi-lightning-charge-fill bolt"></i>
                                            <span><?= htmlspecialchars($ptTip) ?></span>
                                        </button>
                                    <?php endforeach; ?>
                                </div>

                                <form method="POST" action="kerusakan.php" class="balasan-form-stack">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                    <input type="hidden" name="id_panggilan" value="<?= (int) $ptItem['id'] ?>">
                                    <input
                                        type="text"
                                        name="balasan"
                                        class="balasan-input"
                                        placeholder="Tulis balasan teknisi atau klik pintasan di atas..."
                                    >
                                    <div class="balasan-actions">
                                        <button type="submit" name="aksi" value="balas_tiket" class="btn-kirim-balas">
                                            Kirim Balasan
                                        </button>
                                        <button type="submit" name="aksi" value="selesai_tiket" class="btn-selesai-tiket">
                                            <i class="bi bi-check2"></i>
                                            <span>Selesai</span>
                                        </button>
                                    </div>
                                </form>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </section>
    </div>
</div>

<script>
function pakaiPintasanTeknisi(btnEl, teks) {
    const card = btnEl.closest('.teknisi-card');
    if (!card) return;
    const inp = card.querySelector('input[name="balasan"]');
    if (inp) {
        inp.value = teks;
        inp.focus();
    }
}

function pilihModePanggilan(mode) {
    const inpMode = document.getElementById('modePanggilanInput');
    const btnPc = document.getElementById('btnTabPcRusak');
    const btnTk = document.getElementById('btnTabPanggilTeknisi');
    const btnSubmit = document.getElementById('btnSubmitPanggilan');
    const catatan = document.getElementById('catatanPanggilInput');

    if (inpMode) inpMode.value = mode;

    if (mode === 'pc_rusak') {
        btnPc?.classList.add('active-danger');
        btnPc?.classList.remove('active-dark');
        btnTk?.classList.remove('active-danger', 'active-dark');
        if (btnSubmit) {
            btnSubmit.className = 'btn-kirim-merah';
            btnSubmit.innerHTML = '<i class="bi bi-exclamation-octagon-fill me-2"></i>Kirim Laporan PC Rusak';
        }
        if (catatan) catatan.placeholder = 'Catatan kendala PC rusak (opsional)...';
    } else {
        btnTk?.classList.add('active-dark');
        btnTk?.classList.remove('active-danger');
        btnPc?.classList.remove('active-danger', 'active-dark');
        if (btnSubmit) {
            btnSubmit.className = 'btn-kirim-gelap';
            btnSubmit.innerHTML = '<i class="bi bi-send-fill me-2"></i>Kirim Panggilan Teknisi';
        }
        if (catatan) catatan.placeholder = 'Catatan singkat (opsional)...';
    }
}

function syncPcDropdown(labSelectId, pcSelectId) {
    const labVal = document.getElementById(labSelectId)?.value || '';
    const pcSel = document.getElementById(pcSelectId);
    if (!pcSel) return;
    pcSel.value = '';
    Array.from(pcSel.options).forEach((opt) => {
        if (!opt.value) {
            opt.hidden = false;
            return;
        }
        const optLab = opt.getAttribute('data-lab') || '';
        opt.hidden = (labVal !== '' && optLab !== labVal);
    });
}

syncPcDropdown('labKerusakanSelect', 'pcKerusakanSelect');
syncPcDropdown('labPanggilSelect', 'pcPanggilSelect');
</script>

<?php require_once __DIR__ . '/layout_footer.php'; ?>
