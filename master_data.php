<?php
session_start();
require_once __DIR__ . '/config/koneksi.php';

if (empty($_SESSION['pengguna_id'])) {
    $_SESSION['flash_error'] = 'Silakan login terlebih dahulu untuk mengakses Master Lab & Pengguna.';
    header('Location: login.php');
    exit;
}

$peranUser = strtolower((string) ($_SESSION['peran'] ?? 'mahasiswa'));
if (!in_array($peranUser, ['admin', 'petugas'], true)) {
    $_SESSION['flash_error'] = 'Akses Master Lab & Pengguna hanya untuk Admin atau Petugas Lab.';
    header('Location: index.php');
    exit;
}

if (empty($_SESSION['csrf_master'])) {
    $_SESSION['csrf_master'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_master'];
$idPelaku = (int) $_SESSION['pengguna_id'];
$namaPelaku = $_SESSION['nama_lengkap'] ?? 'Admin Lab';

function ambilKolomTabel(mysqli $koneksi, string $tabel): array
{
    $kolom = [];
    try {
        $res = mysqli_query($koneksi, "SHOW COLUMNS FROM `{$tabel}`");
        if ($res) {
            while ($row = mysqli_fetch_assoc($res)) {
                $kolom[] = (string) $row['Field'];
            }
        }
    } catch (Throwable $e) {
        // Abaikan
    }
    return $kolom;
}

function pilihKolom(array $tersedia, array $kandidat): string
{
    foreach ($kandidat as $k) {
        if (in_array($k, $tersedia, true)) {
            return $k;
        }
    }
    return '';
}

function catatAuditLog(mysqli $koneksi, int $pelakuId, string $aksi, string $entitasId, string $keterangan): void
{
    try {
        $stmt = mysqli_prepare(
            $koneksi,
            "INSERT INTO log_aktivitas (id_pelaku, aksi, nama_entitas, id_entitas, keterangan) VALUES (?, ?, 'master_data', ?, ?)"
        );
        if ($stmt) {
            mysqli_stmt_bind_param($stmt, 'isss', $pelakuId, $aksi, $entitasId, $keterangan);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
        }
    } catch (Throwable $e) {
        // Abaikan jika struktur log berbeda
    }
}

$kolLab = ambilKolomTabel($koneksi, 'laboratorium');
$colKodeLab = pilihKolom($kolLab, ['kode_lab', 'kode']);
$colNamaLab = pilihKolom($kolLab, ['nama_lab', 'nama_ruangan', 'nama']);
$colLokasiLab = pilihKolom($kolLab, ['lokasi', 'gedung', 'letak']);
$colKapasitasLab = pilihKolom($kolLab, ['kapasitas', 'jumlah_pc', 'kapasitas_pc']);
$colTokenQr = pilihKolom($kolLab, ['token_qr', 'qr_token', 'kode_qr', 'token']);

$kolPengguna = ambilKolomTabel($koneksi, 'pengguna');
$colNim = pilihKolom($kolPengguna, ['nomor_induk', 'nim', 'nip', 'nidn', 'username']);
$colNamaUsr = pilihKolom($kolPengguna, ['nama_lengkap', 'nama']);
$colEmailUsr = pilihKolom($kolPengguna, ['email', 'email_institusi']);
$colPeranUsr = pilihKolom($kolPengguna, ['peran', 'role']);
$colStatusUsr = pilihKolom($kolPengguna, ['status_akun', 'status', 'aktif']);
$colPassUsr = pilihKolom($kolPengguna, ['password', 'kata_sandi', 'password_hash']);

// Proses POST Aksi Master Data
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $tokenPost = (string) ($_POST['csrf_token'] ?? '');
    if ($tokenPost === '' || !hash_equals($csrfToken, $tokenPost)) {
        $_SESSION['flash_error'] = 'Token keamanan tidak valid. Silakan muat ulang halaman.';
        header('Location: master_data.php');
        exit;
    }

    $aksi = $_POST['aksi'] ?? '';

    try {
        if ($aksi === 'tambah_lab' && $colKodeLab !== '' && $colNamaLab !== '') {
            $kodeLab = strtoupper(trim($_POST['kode_lab'] ?? ''));
            $namaLab = trim($_POST['nama_lab'] ?? '');
            $lokasiLab = trim($_POST['lokasi'] ?? 'Gedung Fakultas Teknik');
            $kapasitasLab = max(0, (int) ($_POST['kapasitas'] ?? 20));
            $tokenBaru = 'QR-' . preg_replace('/[^A-Z0-9]/', '', $kodeLab ?: 'LAB') . '-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(2)));

            if ($kodeLab === '' || $namaLab === '') {
                $_SESSION['flash_error'] = 'Kode lab dan nama laboratorium wajib diisi.';
                header('Location: master_data.php');
                exit;
            }

            $fields = ["`{$colKodeLab}`", "`{$colNamaLab}`"];
            $placeholders = ['?', '?'];
            $types = 'ss';
            $params = [$kodeLab, $namaLab];

            if ($colLokasiLab !== '') {
                $fields[] = "`{$colLokasiLab}`";
                $placeholders[] = '?';
                $types .= 's';
                $params[] = $lokasiLab;
            }
            if ($colKapasitasLab !== '') {
                $fields[] = "`{$colKapasitasLab}`";
                $placeholders[] = '?';
                $types .= 'i';
                $params[] = $kapasitasLab;
            }
            if ($colTokenQr !== '') {
                $fields[] = "`{$colTokenQr}`";
                $placeholders[] = '?';
                $types .= 's';
                $params[] = $tokenBaru;
            }

            $sql = "INSERT INTO `laboratorium` (" . implode(', ', $fields) . ") VALUES (" . implode(', ', $placeholders) . ")";
            $stmt = mysqli_prepare($koneksi, $sql);
            if ($stmt) {
                mysqli_stmt_bind_param($stmt, $types, ...$params);
                if (mysqli_stmt_execute($stmt)) {
                    $idBaru = (string) mysqli_insert_id($koneksi);
                    catatAuditLog($koneksi, $idPelaku, 'TAMBAH_LAB', $idBaru, "{$namaPelaku} menambahkan ruangan {$kodeLab} - {$namaLab}");
                    $_SESSION['flash_success'] = "Ruangan laboratorium {$kodeLab} berhasil ditambahkan.";
                } else {
                    $_SESSION['flash_error'] = 'Gagal menambah ruangan lab: ' . mysqli_stmt_error($stmt);
                }
                mysqli_stmt_close($stmt);
            }
            header('Location: master_data.php');
            exit;
        }

        if ($aksi === 'reset_token_qr' && $colTokenQr !== '') {
            $idLab = (int) ($_POST['id_lab'] ?? 0);
            if ($idLab > 0) {
                $qKode = mysqli_prepare($koneksi, "SELECT " . ($colKodeLab !== '' ? "`{$colKodeLab}` AS kode" : "'LAB' AS kode") . " FROM `laboratorium` WHERE id = ? LIMIT 1");
                $kodeStr = 'LAB';
                if ($qKode) {
                    mysqli_stmt_bind_param($qKode, 'i', $idLab);
                    mysqli_stmt_execute($qKode);
                    $rKode = mysqli_fetch_assoc(mysqli_stmt_get_result($qKode));
                    mysqli_stmt_close($qKode);
                    if (!empty($rKode['kode'])) {
                        $kodeStr = strtoupper(preg_replace('/[^A-Z0-9]/', '', (string) $rKode['kode']));
                    }
                }

                $tokenReset = 'QR-' . $kodeStr . '-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(2)));
                $stmt = mysqli_prepare($koneksi, "UPDATE `laboratorium` SET `{$colTokenQr}` = ? WHERE id = ?");
                if ($stmt) {
                    mysqli_stmt_bind_param($stmt, 'si', $tokenReset, $idLab);
                    mysqli_stmt_execute($stmt);
                    mysqli_stmt_close($stmt);
                }
                catatAuditLog($koneksi, $idPelaku, 'RESET_TOKEN_QR', (string) $idLab, "{$namaPelaku} mereset Token QR lab #{$idLab} -> {$tokenReset}");
                $_SESSION['flash_success'] = "Token QR ruangan berhasil diperbarui menjadi {$tokenReset}.";
            }
            header('Location: master_data.php');
            exit;
        }

        if ($aksi === 'tambah_akun' && $colNamaUsr !== '' && $colPeranUsr !== '') {
            $nim = trim($_POST['nomor_induk'] ?? '');
            $nama = trim($_POST['nama_lengkap'] ?? '');
            $email = trim($_POST['email'] ?? '');
            $peran = strtolower(trim($_POST['peran'] ?? 'mahasiswa'));
            $passMentah = (string) ($_POST['password'] ?? '123456');

            if (!in_array($peran, ['admin', 'petugas', 'asisten', 'dosen', 'mahasiswa'], true)) {
                $peran = 'mahasiswa';
            }

            if ($nama === '' || ($colNim !== '' && $nim === '')) {
                $_SESSION['flash_error'] = 'Nomor induk dan nama lengkap wajib diisi.';
                header('Location: master_data.php');
                exit;
            }

            $fields = ["`{$colNamaUsr}`", "`{$colPeranUsr}`"];
            $placeholders = ['?', '?'];
            $types = 'ss';
            $params = [$nama, $peran];

            if ($colNim !== '') {
                $fields[] = "`{$colNim}`";
                $placeholders[] = '?';
                $types .= 's';
                $params[] = $nim;
            }
            if ($colEmailUsr !== '') {
                $fields[] = "`{$colEmailUsr}`";
                $placeholders[] = '?';
                $types .= 's';
                $params[] = $email;
            }
            if ($colStatusUsr !== '') {
                $fields[] = "`{$colStatusUsr}`";
                $placeholders[] = '?';
                $types .= 's';
                $params[] = 'aktif';
            }
            if ($colPassUsr !== '') {
                $fields[] = "`{$colPassUsr}`";
                $placeholders[] = '?';
                $types .= 's';
                $params[] = password_hash($passMentah, PASSWORD_DEFAULT);
            }

            $sql = "INSERT INTO `pengguna` (" . implode(', ', $fields) . ") VALUES (" . implode(', ', $placeholders) . ")";
            $stmt = mysqli_prepare($koneksi, $sql);
            if ($stmt) {
                mysqli_stmt_bind_param($stmt, $types, ...$params);
                if (mysqli_stmt_execute($stmt)) {
                    $idBaru = (string) mysqli_insert_id($koneksi);
                    catatAuditLog($koneksi, $idPelaku, 'TAMBAH_AKUN', $idBaru, "{$namaPelaku} menambahkan akun {$nama} ({$peran})");
                    $_SESSION['flash_success'] = "Akun {$nama} berhasil ditambahkan.";
                } else {
                    $_SESSION['flash_error'] = 'Gagal menambah akun: ' . mysqli_stmt_error($stmt);
                }
                mysqli_stmt_close($stmt);
            }
            header('Location: master_data.php');
            exit;
        }

        if ($aksi === 'atur_peran' && $colPeranUsr !== '') {
            $idTarget = (int) ($_POST['id_pengguna'] ?? 0);
            $peranBaru = strtolower(trim($_POST['peran_baru'] ?? 'mahasiswa'));
            $statusBaru = strtolower(trim($_POST['status_baru'] ?? 'aktif'));

            if ($idTarget > 0 && in_array($peranBaru, ['admin', 'petugas', 'asisten', 'dosen', 'mahasiswa'], true)) {
                $sets = ["`{$colPeranUsr}` = ?"];
                $types = 's';
                $params = [$peranBaru];

                if ($colStatusUsr !== '' && in_array($statusBaru, ['aktif', 'nonaktif'], true)) {
                    $sets[] = "`{$colStatusUsr}` = ?";
                    $types .= 's';
                    $params[] = $statusBaru;
                }

                $types .= 'i';
                $params[] = $idTarget;

                $sql = "UPDATE `pengguna` SET " . implode(', ', $sets) . " WHERE id = ?";
                $stmt = mysqli_prepare($koneksi, $sql);
                if ($stmt) {
                    mysqli_stmt_bind_param($stmt, $types, ...$params);
                    mysqli_stmt_execute($stmt);
                    mysqli_stmt_close($stmt);
                }
                catatAuditLog($koneksi, $idPelaku, 'ATUR_PERAN_RBAC', (string) $idTarget, "{$namaPelaku} mengubah peran pengguna #{$idTarget} -> {$peranBaru}");
                $_SESSION['flash_success'] = "Peran dan status akun #{$idTarget} berhasil diperbarui.";
            }
            header('Location: master_data.php');
            exit;
        }
    } catch (Throwable $e) {
        $_SESSION['flash_error'] = 'Terjadi kendala pada Master Data: ' . $e->getMessage();
        header('Location: master_data.php');
        exit;
    }
}

$flashSukses = $_SESSION['flash_success'] ?? '';
$flashError = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

$cariAkun = trim($_GET['q_akun'] ?? '');
$filterPeran = strtolower(trim($_GET['peran'] ?? 'semua'));

// Ambil data ruangan laboratorium
$daftarRuangan = [];
$totalKapasitasPc = 0;
try {
    $selKode = $colKodeLab !== '' ? "`{$colKodeLab}` AS kode_lab" : "'LAB' AS kode_lab";
    $selNama = $colNamaLab !== '' ? "`{$colNamaLab}` AS nama_lab" : "'Laboratorium' AS nama_lab";
    $selLok = $colLokasiLab !== '' ? "`{$colLokasiLab}` AS lokasi" : "'Gedung Fakultas Teknik' AS lokasi";
    $selKap = $colKapasitasLab !== '' ? "COALESCE(`{$colKapasitasLab}`, 0) AS kapasitas" : "0 AS kapasitas";
    $selQr = $colTokenQr !== '' ? "COALESCE(`{$colTokenQr}`, '') AS token_qr" : "'' AS token_qr";

    $resLab = mysqli_query($koneksi, "SELECT id, {$selKode}, {$selNama}, {$selLok}, {$selKap}, {$selQr} FROM `laboratorium` ORDER BY id ASC");
    if ($resLab) {
        while ($r = mysqli_fetch_assoc($resLab)) {
            if (trim((string) $r['token_qr']) === '') {
                $r['token_qr'] = 'QR-' . strtoupper(preg_replace('/[^A-Z0-9]/', '', (string) $r['kode_lab'])) . '-' . date('Y');
            }
            $totalKapasitasPc += (int) $r['kapasitas'];
            $daftarRuangan[] = $r;
        }
    }
} catch (Throwable $e) {
    // Abaikan
}

// Ambil data akun pengguna
$semuaAkun = [];
$jumlahAkunAktif = 0;
try {
    $selNim = $colNim !== '' ? "COALESCE(`{$colNim}`, '-') AS nomor_induk" : "'-' AS nomor_induk";
    $selNamaU = $colNamaUsr !== '' ? "COALESCE(`{$colNamaUsr}`, 'Pengguna') AS nama_lengkap" : "'Pengguna' AS nama_lengkap";
    $selEmailU = $colEmailUsr !== '' ? "COALESCE(`{$colEmailUsr}`, '-') AS email" : "'-' AS email";
    $selPeranU = $colPeranUsr !== '' ? "COALESCE(NULLIF(`{$colPeranUsr}`, ''), 'mahasiswa') AS peran" : "'mahasiswa' AS peran";
    $selStatusU = $colStatusUsr !== '' ? "COALESCE(NULLIF(`{$colStatusUsr}`, ''), 'aktif') AS status_akun" : "'aktif' AS status_akun";

    $resUsr = mysqli_query($koneksi, "SELECT id, {$selNim}, {$selNamaU}, {$selEmailU}, {$selPeranU}, {$selStatusU} FROM `pengguna` ORDER BY id ASC");
    if ($resUsr) {
        while ($r = mysqli_fetch_assoc($resUsr)) {
            $stLow = strtolower(trim((string) $r['status_akun']));
            $isAktif = !in_array($stLow, ['nonaktif', 'non-aktif', 'inactive', 'blokir'], true);
            if ($isAktif) {
                $jumlahAkunAktif++;
            }
            $r['is_aktif'] = $isAktif;
            $r['peran_low'] = strtolower(trim((string) $r['peran']));
            $semuaAkun[] = $r;
        }
    }
} catch (Throwable $e) {
    // Abaikan
}

$akunTersaring = array_values(array_filter($semuaAkun, static function (array $u) use ($cariAkun, $filterPeran): bool {
    $cocokPeran = ($filterPeran === 'semua' || $filterPeran === $u['peran_low']);
    if (!$cocokPeran) {
        return false;
    }
    if ($cariAkun === '') {
        return true;
    }
    $haystack = strtolower($u['nomor_induk'] . ' ' . $u['nama_lengkap'] . ' ' . $u['email'] . ' ' . $u['peran']);
    return strpos($haystack, strtolower($cariAkun)) !== false;
}));

// Ambil notifikasi terbaru
$daftarNotifikasi = [];
try {
    $kolNotif = ambilKolomTabel($koneksi, 'notifikasi');
    if (!empty($kolNotif)) {
        $cJudul = pilihKolom($kolNotif, ['judul', 'title', 'nama_notifikasi']);
        $cPesan = pilihKolom($kolNotif, ['pesan', 'isi', 'deskripsi', 'keterangan']);
        $cWaktu = pilihKolom($kolNotif, ['created_at', 'waktu_dibuat', 'waktu', 'tanggal']);
        if ($cJudul !== '' || $cPesan !== '') {
            $pJudul = $cJudul !== '' ? "COALESCE(`{$cJudul}`, 'Notifikasi Sistem') AS judul" : "'Notifikasi Sistem' AS judul";
            $pPesan = $cPesan !== '' ? "COALESCE(`{$cPesan}`, '') AS pesan" : "'' AS pesan";
            $pWaktu = $cWaktu !== '' ? "`{$cWaktu}` AS waktu" : "'' AS waktu";
            $qNotif = mysqli_query($koneksi, "SELECT {$pJudul}, {$pPesan}, {$pWaktu} FROM `notifikasi` ORDER BY id DESC LIMIT 5");
            if ($qNotif) {
                while ($n = mysqli_fetch_assoc($qNotif)) {
                    $daftarNotifikasi[] = $n;
                }
            }
        }
    }
} catch (Throwable $e) {
    // Abaikan
}

// Ambil audit log aktivitas
$totalAuditLog = 0;
$daftarAuditLog = [];
try {
    $qCntLog = mysqli_query($koneksi, "SELECT COUNT(*) AS jml FROM `log_aktivitas`");
    if ($qCntLog) {
        $rCnt = mysqli_fetch_assoc($qCntLog);
        $totalAuditLog = (int) ($rCnt['jml'] ?? 0);
    }

    $qLog = mysqli_query($koneksi, "
        SELECT
            la.id,
            COALESCE(la.aksi, 'AKTIVITAS') AS aksi,
            COALESCE(la.keterangan, '') AS keterangan,
            COALESCE(la.created_at, la.waktu, '') AS waktu,
            COALESCE(p.nama_lengkap, 'Sistem') AS nama_pelaku,
            COALESCE(p.peran, 'admin') AS peran_pelaku
        FROM `log_aktivitas` la
        LEFT JOIN `pengguna` p ON la.id_pelaku = p.id
        ORDER BY la.id DESC
        LIMIT 8
    ");
    if ($qLog) {
        while ($l = mysqli_fetch_assoc($qLog)) {
            $daftarAuditLog[] = $l;
        }
    }
} catch (Throwable $e) {
    // Abaikan
}

$pageTitle = 'Master Lab & Pengguna — SIM-LAB TI UNWAHAS';
$pageHeading = 'Master Lab & Pengguna';
$pageSubtitle = 'Pengelolaan data ruangan, unit komputer, dan hak akses akun pengguna';
$activeNav = 'master_data';

$extraStyles = <<<'CSS'
.md-kpi-card {
    background: #ffffff;
    border: 1px solid #e2e8f0;
    border-radius: 12px;
    padding: 15px 17px;
    display: flex;
    align-items: center;
    gap: 13px;
    height: 100%;
    box-shadow: 0 2px 8px -4px rgba(15, 23, 42, 0.08);
}

.md-kpi-icon {
    width: 42px;
    height: 42px;
    border-radius: 10px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 1.1rem;
    flex-shrink: 0;
}

.md-kpi-label {
    font-size: 0.67rem;
    font-weight: 700;
    letter-spacing: 0.04em;
    text-transform: uppercase;
    color: #64748b;
    margin-bottom: 2px;
}

.md-kpi-val {
    font-size: 1.12rem;
    font-weight: 800;
    color: #0f172a;
    line-height: 1.2;
}

.md-section-card {
    background: #ffffff;
    border: 1px solid #e2e8f0;
    border-radius: 12px;
    padding: 18px 20px;
    box-shadow: 0 2px 8px -4px rgba(15, 23, 42, 0.08);
    margin-bottom: 18px;
}

.md-section-head {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding-bottom: 12px;
    margin-bottom: 14px;
    border-bottom: 1px solid #f1f5f9;
}

.md-section-title {
    font-size: 0.96rem;
    font-weight: 700;
    color: #0f172a;
    margin: 0 0 2px 0;
}

.md-section-sub {
    font-size: 0.76rem;
    color: #64748b;
    margin: 0;
}

.btn-md-emerald {
    background: #059669;
    border: 1px solid #047857;
    color: #ffffff;
    font-size: 0.78rem;
    font-weight: 600;
    border-radius: 8px;
    padding: 6px 12px;
    white-space: nowrap;
}

.btn-md-emerald:hover {
    background: #047857;
    color: #ffffff;
}

.btn-md-outline {
    background: #ffffff;
    border: 1px solid #cbd5e1;
    color: #334155;
    font-size: 0.75rem;
    font-weight: 600;
    border-radius: 7px;
    padding: 4px 10px;
    white-space: nowrap;
}

.btn-md-outline:hover {
    background: #f8fafc;
    color: #0f172a;
}

.md-table th {
    font-size: 0.68rem;
    font-weight: 700;
    letter-spacing: 0.04em;
    text-transform: uppercase;
    color: #64748b;
    border-top: 0;
    border-bottom: 1px solid #e2e8f0;
    padding: 9px 10px;
    white-space: nowrap;
}

.md-table td {
    font-size: 0.81rem;
    color: #1e293b;
    padding: 11px 10px;
    vertical-align: middle;
    border-bottom: 1px solid #f1f5f9;
}

.qr-chip {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    border-radius: 7px;
    padding: 3px 8px;
    font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
    font-size: 0.72rem;
    color: #0f172a;
}

.qr-copy-btn {
    border: 0;
    background: transparent;
    color: #64748b;
    padding: 0 2px;
    cursor: pointer;
}

.qr-copy-btn:hover {
    color: #059669;
}

.role-pill {
    display: inline-block;
    padding: 2px 9px;
    border-radius: 999px;
    font-size: 0.7rem;
    font-weight: 700;
    text-transform: capitalize;
}

.role-admin { background: #dcfce7; color: #15803d; }
.role-petugas { background: #dbeafe; color: #1d4ed8; }
.role-dosen { background: #e0e7ff; color: #4338ca; }
.role-asisten { background: #fef3c7; color: #b45309; }
.role-mahasiswa { background: #f1f5f9; color: #475569; }

.log-aksi-tag {
    display: inline-block;
    background: #f1f5f9;
    color: #0f172a;
    border: 1px solid #e2e8f0;
    border-radius: 6px;
    padding: 1px 7px;
    font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
    font-size: 0.69rem;
    font-weight: 700;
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

<!-- 4 KARTU RINGKASAN ATAS -->
<div class="row g-3 mb-4">
    <div class="col-6 col-xl-3">
        <div class="md-kpi-card">
            <span class="md-kpi-icon bg-success-subtle text-success">
                <i class="bi bi-building"></i>
            </span>
            <div>
                <div class="md-kpi-label">RUANGAN LAB AKTIF</div>
                <div class="md-kpi-val"><?= count($daftarRuangan) ?> Ruangan</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="md-kpi-card">
            <span class="md-kpi-icon bg-info-subtle text-info">
                <i class="bi bi-pc-display"></i>
            </span>
            <div>
                <div class="md-kpi-label">TOTAL KAPASITAS PC</div>
                <div class="md-kpi-val"><?= (int) $totalKapasitasPc ?> Unit</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="md-kpi-card">
            <span class="md-kpi-icon bg-primary-subtle text-primary">
                <i class="bi bi-people-fill"></i>
            </span>
            <div>
                <div class="md-kpi-label">AKUN PENGGUNA AKTIF</div>
                <div class="md-kpi-val"><?= (int) $jumlahAkunAktif ?> / <?= count($semuaAkun) ?> Akun</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="md-kpi-card">
            <span class="md-kpi-icon bg-warning-subtle text-warning-emphasis">
                <i class="bi bi-journal-check"></i>
            </span>
            <div>
                <div class="md-kpi-label">AUDIT LOG TERCATAT</div>
                <div class="md-kpi-val"><?= (int) $totalAuditLog ?> Aktivitas</div>
            </div>
        </div>
    </div>
</div>

<!-- MASTER DATA RUANGAN LABORATORIUM TI -->
<section class="md-section-card">
    <div class="md-section-head">
        <div>
            <h2 class="md-section-title">Master Data Ruangan Laboratorium TI</h2>
            <p class="md-section-sub">Daftar ruangan aktif, kapasitas unit PC, dan token QR validasi.</p>
        </div>
        <button type="button" class="btn btn-md-emerald" data-bs-toggle="modal" data-bs-target="#modalTambahLab">
            + Tambah Ruangan Lab
        </button>
    </div>

    <div class="table-responsive">
        <table class="table md-table mb-0">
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
                <?php if (empty($daftarRuangan)): ?>
                    <tr>
                        <td colspan="6" class="text-center text-muted py-4">Belum ada data ruangan laboratorium.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($daftarRuangan as $rm): ?>
                        <tr>
                            <td class="fw-bold"><?= htmlspecialchars($rm['kode_lab']) ?></td>
                            <td><?= htmlspecialchars($rm['nama_lab']) ?></td>
                            <td class="text-muted"><?= htmlspecialchars($rm['lokasi']) ?></td>
                            <td><?= (int) $rm['kapasitas'] ?> Unit PC</td>
                            <td>
                                <span class="qr-chip">
                                    <span><?= htmlspecialchars($rm['token_qr']) ?></span>
                                    <button type="button" class="qr-copy-btn" title="Salin Token QR" onclick="salinTokenQr(<?= json_encode($rm['token_qr'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)">
                                        <i class="bi bi-copy"></i>
                                    </button>
                                </span>
                            </td>
                            <td class="text-end">
                                <form method="POST" action="master_data.php" class="d-inline" onsubmit="return confirm('Reset Token QR untuk ruangan ini?');">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                    <input type="hidden" name="aksi" value="reset_token_qr">
                                    <input type="hidden" name="id_lab" value="<?= (int) $rm['id'] ?>">
                                    <button type="submit" class="btn btn-md-outline">Reset Token QR</button>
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
<section class="md-section-card">
    <div class="md-section-head">
        <div>
            <h2 class="md-section-title">Manajemen Akun Pengguna &amp; Hak Akses (RBAC)</h2>
            <p class="md-section-sub">Pengaturan peran Dosen, Mahasiswa, Petugas Lab, Asisten, dan Admin.</p>
        </div>

        <form method="GET" action="master_data.php" class="d-flex flex-wrap align-items-center gap-2">
            <input
                type="text"
                name="q_akun"
                value="<?= htmlspecialchars($cariAkun) ?>"
                class="form-control form-control-sm rounded-3"
                style="width: 185px;"
                placeholder="Cari NIM/nama/email..."
            >
            <select name="peran" class="form-select form-select-sm rounded-3" style="width: auto;" onchange="this.form.submit()">
                <option value="semua" <?= $filterPeran === 'semua' ? 'selected' : '' ?>>Semua Peran</option>
                <option value="admin" <?= $filterPeran === 'admin' ? 'selected' : '' ?>>Admin</option>
                <option value="petugas" <?= $filterPeran === 'petugas' ? 'selected' : '' ?>>Petugas Lab</option>
                <option value="dosen" <?= $filterPeran === 'dosen' ? 'selected' : '' ?>>Dosen</option>
                <option value="asisten" <?= $filterPeran === 'asisten' ? 'selected' : '' ?>>Asisten Lab</option>
                <option value="mahasiswa" <?= $filterPeran === 'mahasiswa' ? 'selected' : '' ?>>Mahasiswa</option>
            </select>
            <?php if ($cariAkun !== '' || $filterPeran !== 'semua'): ?>
                <a href="master_data.php" class="btn btn-md-outline">Reset</a>
            <?php endif; ?>
            <button type="button" class="btn btn-md-emerald" data-bs-toggle="modal" data-bs-target="#modalTambahAkun">
                + Tambah Akun
            </button>
        </form>
    </div>

    <div class="table-responsive">
        <table class="table md-table mb-0">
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
                <?php if (empty($akunTersaring)): ?>
                    <tr>
                        <td colspan="6" class="text-center text-muted py-4">Tidak ada data akun yang sesuai filter.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($akunTersaring as $ak): ?>
                        <?php
                        $pLow = $ak['peran_low'];
                        $roleClass = in_array($pLow, ['admin', 'petugas', 'dosen', 'asisten'], true) ? 'role-' . $pLow : 'role-mahasiswa';
                        $roleLabel = $pLow === 'petugas' ? 'Petugas Lab' : ($pLow === 'asisten' ? 'Asisten Lab' : ucfirst($pLow));
                        ?>
                        <tr>
                            <td class="fw-semibold"><?= htmlspecialchars($ak['nomor_induk']) ?></td>
                            <td><?= htmlspecialchars($ak['nama_lengkap']) ?></td>
                            <td class="text-muted"><?= htmlspecialchars($ak['email']) ?></td>
                            <td><span class="role-pill <?= $roleClass ?>"><?= htmlspecialchars($roleLabel) ?></span></td>
                            <td>
                                <?php if ($ak['is_aktif']): ?>
                                    <span class="text-success fw-semibold" style="font-size: 0.76rem;">&bull; Aktif</span>
                                <?php else: ?>
                                    <span class="text-secondary fw-semibold" style="font-size: 0.76rem;">&bull; Nonaktif</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-end">
                                <button
                                    type="button"
                                    class="btn btn-md-outline"
                                    data-bs-toggle="modal"
                                    data-bs-target="#modalAturPeran"
                                    data-id="<?= (int) $ak['id'] ?>"
                                    data-nama="<?= htmlspecialchars($ak['nama_lengkap'], ENT_QUOTES) ?>"
                                    data-peran="<?= htmlspecialchars($pLow, ENT_QUOTES) ?>"
                                    data-aktif="<?= $ak['is_aktif'] ? 'aktif' : 'nonaktif' ?>"
                                    onclick="isiModalPeran(this)"
                                >
                                    <i class="bi bi-key me-1"></i>Atur Peran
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
<div class="row g-3">
    <div class="col-12 col-lg-6">
        <section class="md-section-card h-100 mb-0">
            <div class="md-section-head">
                <div>
                    <h2 class="md-section-title">Notifikasi Sistem Terbaru</h2>
                    <p class="md-section-sub">Pembaruan status reservasi, tiket PC, dan sesi absensi.</p>
                </div>
            </div>

            <?php if (empty($daftarNotifikasi)): ?>
                <div class="text-muted small py-3">Belum ada notifikasi sistem terbaru.</div>
            <?php else: ?>
                <div class="d-flex flex-column gap-3">
                    <?php foreach ($daftarNotifikasi as $nf): ?>
                        <div class="d-flex justify-content-between align-items-start gap-3 pb-2 border-bottom">
                            <div>
                                <div class="fw-semibold small text-dark"><?= htmlspecialchars($nf['judul']) ?></div>
                                <div class="text-muted" style="font-size: 0.77rem;"><?= htmlspecialchars($nf['pesan']) ?></div>
                            </div>
                            <?php if (!empty($nf['waktu'])): ?>
                                <span class="text-muted" style="font-size: 0.72rem; white-space: nowrap;"><?= htmlspecialchars($nf['waktu']) ?></span>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    </div>

    <div class="col-12 col-lg-6">
        <section class="md-section-card h-100 mb-0">
            <div class="md-section-head">
                <div>
                    <h2 class="md-section-title">Audit Log Aktivitas Sistem</h2>
                    <p class="md-section-sub">Jejak perubahan data dan tindakan penting pengguna.</p>
                </div>
            </div>

            <?php if (empty($daftarAuditLog)): ?>
                <div class="text-muted small py-3">Belum ada audit log tercatat.</div>
            <?php else: ?>
                <div class="d-flex flex-column gap-2.5">
                    <?php foreach ($daftarAuditLog as $lg): ?>
                        <div class="d-flex justify-content-between align-items-start gap-2 pb-2 border-bottom">
                            <div>
                                <div class="d-flex flex-wrap align-items-center gap-1.5 mb-0.5">
                                    <span class="log-aksi-tag"><?= htmlspecialchars($lg['aksi']) ?></span>
                                    <span class="fw-semibold small text-dark"><?= htmlspecialchars($lg['nama_pelaku']) ?></span>
                                    <span class="text-muted" style="font-size: 0.72rem;">(<?= htmlspecialchars($lg['peran_pelaku']) ?>)</span>
                                </div>
                                <div class="text-muted" style="font-size: 0.76rem;"><?= htmlspecialchars($lg['keterangan']) ?></div>
                            </div>
                            <?php if (!empty($lg['waktu'])): ?>
                                <span class="text-muted" style="font-size: 0.72rem; white-space: nowrap;"><?= htmlspecialchars($lg['waktu']) ?></span>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    </div>
</div>

<!-- MODAL TAMBAH RUANGAN LAB -->
<div class="modal fade" id="modalTambahLab" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" action="master_data.php" class="modal-content rounded-3">
            <div class="modal-header">
                <h5 class="modal-title fs-6 fw-bold">Tambah Ruangan Laboratorium</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                <input type="hidden" name="aksi" value="tambah_lab">

                <div class="mb-3">
                    <label class="form-label small fw-semibold">Kode Lab</label>
                    <input type="text" name="kode_lab" class="form-control form-control-sm" placeholder="Contoh: LAB-AI" required>
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Nama Laboratorium</label>
                    <input type="text" name="nama_lab" class="form-control form-control-sm" placeholder="Contoh: Laboratorium Kecerdasan Buatan" required>
                </div>
                <div class="row g-2">
                    <div class="col-7">
                        <label class="form-label small fw-semibold">Lokasi</label>
                        <input type="text" name="lokasi" class="form-control form-control-sm" value="Gedung Fakultas Teknik Lt. 3">
                    </div>
                    <div class="col-5">
                        <label class="form-label small fw-semibold">Kapasitas PC</label>
                        <input type="number" name="kapasitas" class="form-control form-control-sm" min="0" value="24">
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light btn-sm" data-bs-dismiss="modal">Batal</button>
                <button type="submit" class="btn btn-md-emerald">Simpan Ruangan</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL TAMBAH AKUN -->
<div class="modal fade" id="modalTambahAkun" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" action="master_data.php" class="modal-content rounded-3">
            <div class="modal-header">
                <h5 class="modal-title fs-6 fw-bold">Tambah Akun Pengguna</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                <input type="hidden" name="aksi" value="tambah_akun">

                <div class="mb-3">
                    <label class="form-label small fw-semibold">NIM / NIDN / NPP</label>
                    <input type="text" name="nomor_induk" class="form-control form-control-sm" required>
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Nama Lengkap</label>
                    <input type="text" name="nama_lengkap" class="form-control form-control-sm" required>
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Email Institusi</label>
                    <input type="email" name="email" class="form-control form-control-sm" placeholder="nama@unwahas.ac.id">
                </div>
                <div class="row g-2">
                    <div class="col-6">
                        <label class="form-label small fw-semibold">Peran (Role)</label>
                        <select name="peran" class="form-select form-select-sm">
                            <option value="mahasiswa">Mahasiswa</option>
                            <option value="asisten">Asisten Lab</option>
                            <option value="dosen">Dosen</option>
                            <option value="petugas">Petugas Lab</option>
                            <option value="admin">Admin</option>
                        </select>
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-semibold">Password Awal</label>
                        <input type="text" name="password" class="form-control form-control-sm" value="123456">
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light btn-sm" data-bs-dismiss="modal">Batal</button>
                <button type="submit" class="btn btn-md-emerald">Simpan Akun</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL ATUR PERAN RBAC -->
<div class="modal fade" id="modalAturPeran" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" action="master_data.php" class="modal-content rounded-3">
            <div class="modal-header">
                <h5 class="modal-title fs-6 fw-bold">Atur Peran &amp; Status Akun</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                <input type="hidden" name="aksi" value="atur_peran">
                <input type="hidden" name="id_pengguna" id="rbacIdPengguna">

                <div class="mb-3">
                    <label class="form-label small fw-semibold">Nama Pengguna</label>
                    <input type="text" id="rbacNamaPengguna" class="form-control form-control-sm bg-light" readonly>
                </div>
                <div class="row g-2">
                    <div class="col-6">
                        <label class="form-label small fw-semibold">Peran (Role)</label>
                        <select name="peran_baru" id="rbacPeranSelect" class="form-select form-select-sm">
                            <option value="admin">Admin</option>
                            <option value="petugas">Petugas Lab</option>
                            <option value="dosen">Dosen</option>
                            <option value="asisten">Asisten Lab</option>
                            <option value="mahasiswa">Mahasiswa</option>
                        </select>
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-semibold">Status Akun</label>
                        <select name="status_baru" id="rbacStatusSelect" class="form-select form-select-sm">
                            <option value="aktif">Aktif</option>
                            <option value="nonaktif">Nonaktif</option>
                        </select>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light btn-sm" data-bs-dismiss="modal">Batal</button>
                <button type="submit" class="btn btn-md-emerald">Simpan Perubahan</button>
            </div>
        </form>
    </div>
</div>

<script>
function salinTokenQr(teks) {
    if (!teks) return;
    if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(teks).then(() => {
            alert('Token QR disalin: ' + teks);
        }).catch(() => {});
    }
}

function isiModalPeran(btn) {
    document.getElementById('rbacIdPengguna').value = btn.getAttribute('data-id') || '';
    document.getElementById('rbacNamaPengguna').value = btn.getAttribute('data-nama') || '';
    document.getElementById('rbacPeranSelect').value = btn.getAttribute('data-peran') || 'mahasiswa';
    document.getElementById('rbacStatusSelect').value = btn.getAttribute('data-aktif') || 'aktif';
}
</script>

<?php require_once __DIR__ . '/layout_footer.php'; ?>
