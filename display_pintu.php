<?php
session_start();
require_once __DIR__ . '/config/koneksi.php';

if (empty($_SESSION['pengguna_id'])) {
    $_SESSION['flash_error'] = 'Silakan login terlebih dahulu untuk membuka Mode Display Pintu Lab.';
    header('Location: login.php');
    exit;
}

if (empty($_SESSION['csrf_display_pintu'])) {
    $_SESSION['csrf_display_pintu'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_display_pintu'];

$idPengguna = (int) $_SESSION['pengguna_id'];
$namaPengguna = $_SESSION['nama_lengkap'] ?? 'Pengguna Lab';
$peranUser = strtolower((string) ($_SESSION['peran'] ?? 'mahasiswa'));
$bisaKelolaToken = in_array($peranUser, ['admin', 'petugas', 'asisten'], true);

function ambilKolomDisplay(mysqli $koneksi, string $tabel): array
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

function cariKolomDisplay(array $tersedia, array $kandidat): string
{
    foreach ($kandidat as $k) {
        if (in_array($k, $tersedia, true)) {
            return $k;
        }
    }
    return '';
}

$kolLab = ambilKolomDisplay($koneksi, 'laboratorium');
$colKodeLab = cariKolomDisplay($kolLab, ['kode_lab', 'kode']);
$colNamaLab = cariKolomDisplay($kolLab, ['nama_lab', 'nama_ruangan', 'nama']);
$colLokasiLab = cariKolomDisplay($kolLab, ['lokasi', 'gedung', 'letak']);
$colKapasitas = cariKolomDisplay($kolLab, ['kapasitas', 'jumlah_pc', 'kapasitas_pc']);
$colTokenQr = cariKolomDisplay($kolLab, ['token_qr', 'qr_token', 'kode_qr', 'token']);

// Tangani aksi Reset Token QR
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['aksi'] ?? '') === 'reset_token') {
    $tokenPost = (string) ($_POST['csrf_token'] ?? '');
    if ($tokenPost === '' || !hash_equals($csrfToken, $tokenPost)) {
        $_SESSION['flash_error'] = 'Token keamanan tidak valid.';
        header('Location: display_pintu.php');
        exit;
    }

    if (!$bisaKelolaToken) {
        $_SESSION['flash_error'] = 'Hanya Admin, Petugas Lab, atau Asisten yang dapat mereset Token QR.';
        header('Location: display_pintu.php');
        exit;
    }

    $idTargetLab = (int) ($_POST['id_lab'] ?? 0);
    if ($idTargetLab > 0 && $colTokenQr !== '') {
        $kodeBersih = 'LAB';
        if ($colKodeLab !== '') {
            $qK = mysqli_prepare($koneksi, "SELECT `{$colKodeLab}` AS kd FROM `laboratorium` WHERE id = ? LIMIT 1");
            if ($qK) {
                mysqli_stmt_bind_param($qK, 'i', $idTargetLab);
                mysqli_stmt_execute($qK);
                $rK = mysqli_fetch_assoc(mysqli_stmt_get_result($qK));
                mysqli_stmt_close($qK);
                if (!empty($rK['kd'])) {
                    $kodeBersih = strtoupper(preg_replace('/[^A-Z0-9]/', '', (string) $rK['kd'])) ?: 'LAB';
                }
            }
        }

        $tokenBaru = 'QR-' . $kodeBersih . '-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
        $stmtUpd = mysqli_prepare($koneksi, "UPDATE `laboratorium` SET `{$colTokenQr}` = ? WHERE id = ?");
        if ($stmtUpd) {
            mysqli_stmt_bind_param($stmtUpd, 'si', $tokenBaru, $idTargetLab);
            mysqli_stmt_execute($stmtUpd);
            mysqli_stmt_close($stmtUpd);
        }

        try {
            $stmtLog = mysqli_prepare(
                $koneksi,
                "INSERT INTO log_aktivitas (id_pelaku, aksi, nama_entitas, id_entitas, keterangan) VALUES (?, 'RESET_QR_PINTU', 'laboratorium', ?, ?)"
            );
            if ($stmtLog) {
                $idStr = (string) $idTargetLab;
                $ket = "{$namaPengguna} mereset Token QR pintu lab #{$idTargetLab} -> {$tokenBaru}";
                mysqli_stmt_bind_param($stmtLog, 'iss', $idPengguna, $idStr, $ket);
                mysqli_stmt_execute($stmtLog);
                mysqli_stmt_close($stmtLog);
            }
        } catch (Throwable $e) {
            // Abaikan
        }

        $_SESSION['flash_success'] = "Token QR pintu lab berhasil diperbarui: {$tokenBaru}";
    }

    header('Location: display_pintu.php?lab=' . $idTargetLab);
    exit;
}

$flashSukses = $_SESSION['flash_success'] ?? '';
$flashError = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

// Ambil daftar lab
$daftarLab = [];
try {
    $pKode = $colKodeLab !== '' ? "`{$colKodeLab}` AS kode_lab" : "'LAB' AS kode_lab";
    $pNama = $colNamaLab !== '' ? "`{$colNamaLab}` AS nama_lab" : "'Laboratorium' AS nama_lab";
    $pLok = $colLokasiLab !== '' ? "`{$colLokasiLab}` AS lokasi" : "'Gedung Fakultas Teknik' AS lokasi";
    $pKap = $colKapasitas !== '' ? "COALESCE(`{$colKapasitas}`, 0) AS kapasitas" : "0 AS kapasitas";
    $pQr = $colTokenQr !== '' ? "COALESCE(`{$colTokenQr}`, '') AS token_qr" : "'' AS token_qr";

    $resLab = mysqli_query($koneksi, "SELECT id, {$pKode}, {$pNama}, {$pLok}, {$pKap}, {$pQr} FROM `laboratorium` ORDER BY id ASC");
    if ($resLab) {
        while ($row = mysqli_fetch_assoc($resLab)) {
            $kdClean = strtoupper(preg_replace('/[^A-Z0-9]/', '', (string) $row['kode_lab'])) ?: 'LAB';
            if (trim((string) $row['token_qr']) === '') {
                $row['token_qr'] = 'QR-' . $kdClean . '-' . date('Y') . '-ACTIVE';
            }
            $daftarLab[] = $row;
        }
    }
} catch (Throwable $e) {
    // Abaikan
}

$idLabDipilih = (int) ($_GET['lab'] ?? ($daftarLab[0]['id'] ?? 0));
$labAktif = null;
foreach ($daftarLab as $lb) {
    if ((int) $lb['id'] === $idLabDipilih) {
        $labAktif = $lb;
        break;
    }
}
if ($labAktif === null && !empty($daftarLab)) {
    $labAktif = $daftarLab[0];
    $idLabDipilih = (int) $labAktif['id'];
}

// Statistik unit PC pada lab terpilih
$pcTotal = 0;
$pcTersedia = 0;
$pcTerpakai = 0;
$pcBermasalah = 0;

if ($idLabDipilih > 0) {
    try {
        $qPc = mysqli_prepare($koneksi, "SELECT LOWER(COALESCE(status_pc, 'tersedia')) AS st, COUNT(*) AS jml FROM `komputer` WHERE id_lab = ? GROUP BY LOWER(COALESCE(status_pc, 'tersedia'))");
        if ($qPc) {
            mysqli_stmt_bind_param($qPc, 'i', $idLabDipilih);
            mysqli_stmt_execute($qPc);
            $resPc = mysqli_stmt_get_result($qPc);
            while ($rPc = mysqli_fetch_assoc($resPc)) {
                $jml = (int) $rPc['jml'];
                $pcTotal += $jml;
                if ($rPc['st'] === 'tersedia') {
                    $pcTersedia += $jml;
                } elseif (in_array($rPc['st'], ['digunakan', 'terpakai', 'aktif'], true)) {
                    $pcTerpakai += $jml;
                } else {
                    $pcBermasalah += $jml;
                }
            }
            mysqli_stmt_close($qPc);
        }
    } catch (Throwable $e) {
        // Abaikan
    }
}

// Sesi absensi aktif pada lab terpilih
$sesiAktif = [];
if ($idLabDipilih > 0) {
    try {
        $qSesi = mysqli_prepare($koneksi, "
            SELECT
                COALESCE(p.nama_lengkap, 'Pengguna Lab') AS nama_pengguna,
                COALESCE(p.peran, 'mahasiswa') AS peran,
                COALESCE(k.kode_pc, '-') AS kode_pc,
                COALESCE(a.waktu_checkin, a.created_at, '') AS waktu_masuk
            FROM `absensi` a
            LEFT JOIN `pengguna` p ON a.id_pengguna = p.id
            LEFT JOIN `komputer` k ON a.id_komputer = k.id
            WHERE a.id_lab = ? AND LOWER(COALESCE(a.status_sesi, '')) = 'aktif'
            ORDER BY a.id DESC
            LIMIT 6
        ");
        if ($qSesi) {
            mysqli_stmt_bind_param($qSesi, 'i', $idLabDipilih);
            mysqli_stmt_execute($qSesi);
            $resSesi = mysqli_stmt_get_result($qSesi);
            while ($rS = mysqli_fetch_assoc($resSesi)) {
                $sesiAktif[] = $rS;
            }
            mysqli_stmt_close($qSesi);
        }
    } catch (Throwable $e) {
        // Abaikan jika struktur tabel absensi berbeda
    }
}

$kodeLabTampil = $labAktif['kode_lab'] ?? 'LAB-TI';
$namaLabTampil = $labAktif['nama_lab'] ?? 'Laboratorium Komputer TI';
$lokasiLabTampil = $labAktif['lokasi'] ?? 'Gedung Fakultas Teknik';
$kapasitasLabTampil = (int) ($labAktif['kapasitas'] ?? $pcTotal);
$tokenQrTampil = $labAktif['token_qr'] ?? 'QR-LABTI-2026';

$protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
$baseDir = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/\\');
$urlCheckin = $protocol . '://' . $host . ($baseDir ? $baseDir : '') . '/absensi.php?lab=' . $idLabDipilih . '&token=' . urlencode($tokenQrTampil);

$statusRuangLabel = 'TERSEDIA';
$statusRuangWarna = 'status-open';
if ($pcTotal > 0 && $pcTersedia === 0 && $pcBermasalah >= $pcTotal) {
    $statusRuangLabel = 'MAINTENANCE';
    $statusRuangWarna = 'status-maint';
} elseif ($pcTotal > 0 && $pcTersedia === 0) {
    $statusRuangLabel = 'PENUH';
    $statusRuangWarna = 'status-full';
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Mode Display Pintu Lab — <?= htmlspecialchars($kodeLabTampil) ?> | SIM-LAB TI</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/qrcodejs@1.0.0/qrcode.min.js"></script>
    <style>
        :root {
            --emerald-dark: #042f2e;
            --emerald-mid: #065f46;
            --emerald-main: #059669;
            --emerald-soft: #ecfdf5;
            --border-soft: #e2e8f0;
        }

        body {
            background: #f1f5f9;
            color: #0f172a;
            font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
            min-height: 100vh;
            margin: 0;
        }

        .door-topbar {
            background: linear-gradient(90deg, var(--emerald-dark) 0%, var(--emerald-mid) 100%);
            color: #ffffff;
            padding: 14px 22px;
            box-shadow: 0 4px 16px rgba(4, 47, 46, 0.22);
        }

        .door-brand-badge {
            background: rgba(255, 255, 255, 0.14);
            border: 1px solid rgba(255, 255, 255, 0.24);
            border-radius: 999px;
            padding: 4px 12px;
            font-size: 0.74rem;
            font-weight: 700;
            letter-spacing: 0.03em;
        }

        .door-clock-box {
            background: rgba(15, 23, 42, 0.32);
            border: 1px solid rgba(255, 255, 255, 0.2);
            border-radius: 10px;
            padding: 6px 14px;
            font-weight: 700;
            font-size: 0.9rem;
            font-variant-numeric: tabular-nums;
        }

        .door-card {
            background: #ffffff;
            border: 1px solid var(--border-soft);
            border-radius: 16px;
            padding: 22px;
            box-shadow: 0 8px 24px -14px rgba(15, 23, 42, 0.16);
        }

        .qr-frame {
            background: #ffffff;
            border: 2px solid #a7f3d0;
            border-radius: 18px;
            padding: 18px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            box-shadow: 0 10px 25px -16px rgba(5, 150, 105, 0.45);
        }

        .token-pill {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            background: var(--emerald-soft);
            color: #065f46;
            border: 1px solid #a7f3d0;
            border-radius: 10px;
            padding: 7px 14px;
            font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
            font-size: 0.85rem;
            font-weight: 700;
        }

        .status-pill {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            padding: 5px 14px;
            border-radius: 999px;
            font-size: 0.75rem;
            font-weight: 800;
            letter-spacing: 0.04em;
        }

        .status-open {
            background: #dcfce7;
            color: #15803d;
            border: 1px solid #86efac;
        }

        .status-full {
            background: #fef3c7;
            color: #b45309;
            border: 1px solid #fcd34d;
        }

        .status-maint {
            background: #fee2e2;
            color: #b91c1c;
            border: 1px solid #fca5a5;
        }

        .stat-mini-box {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            padding: 13px 15px;
            height: 100%;
        }

        .stat-mini-label {
            font-size: 0.68rem;
            font-weight: 700;
            text-transform: uppercase;
            color: #64748b;
            margin-bottom: 3px;
        }

        .stat-mini-num {
            font-size: 1.45rem;
            font-weight: 800;
            color: #0f172a;
            line-height: 1.1;
        }

        .btn-door-emerald {
            background: #059669;
            border: 1px solid #047857;
            color: #ffffff;
            font-weight: 600;
            border-radius: 10px;
        }

        .btn-door-emerald:hover {
            background: #047857;
            color: #ffffff;
        }

        @media print {
            .no-print { display: none !important; }
            body { background: #ffffff; }
            .door-card { box-shadow: none; border: 1px solid #cbd5e1; }
        }
    </style>
</head>
<body>

<header class="door-topbar no-print d-flex flex-wrap justify-content-between align-items-center gap-3">
    <div class="d-flex flex-wrap align-items-center gap-2.5">
        <span class="fw-bold fs-6"><i class="bi bi-door-open-fill me-1"></i>MODE DISPLAY PINTU LAB</span>
        <span class="door-brand-badge">SIM-LAB TI UNWAHAS</span>
    </div>

    <div class="d-flex flex-wrap align-items-center gap-2">
        <form method="GET" action="display_pintu.php" class="d-flex align-items-center gap-2 m-0">
            <select name="lab" class="form-select form-select-sm rounded-3" style="width: auto;" onchange="this.form.submit()">
                <?php foreach ($daftarLab as $lbOpt): ?>
                    <option value="<?= (int) $lbOpt['id'] ?>" <?= (int) $lbOpt['id'] === $idLabDipilih ? 'selected' : '' ?>>
                        <?= htmlspecialchars($lbOpt['kode_lab'] . ' — ' . $lbOpt['nama_lab']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </form>

        <div class="door-clock-box" id="jamWibDisplay">--:--:-- WIB</div>

        <button type="button" class="btn btn-outline-light btn-sm rounded-3" onclick="toggleFullscreen()" title="Layar Penuh">
            <i class="bi bi-arrows-fullscreen"></i>
        </button>
        <button type="button" class="btn btn-outline-light btn-sm rounded-3" onclick="window.print()" title="Cetak QR">
            <i class="bi bi-printer"></i>
        </button>
        <a href="kerusakan.php" class="btn btn-warning btn-sm rounded-3 fw-semibold text-dark">
            <i class="bi bi-exclamation-triangle-fill me-1"></i>Lapor Kendala
        </a>
        <a href="index.php" class="btn btn-light btn-sm rounded-3 fw-semibold">
            <i class="bi bi-grid-1x2 me-1"></i>Dashboard
        </a>
    </div>
</header>

<main class="container-fluid py-4 px-3 px-md-4" style="max-width: 1280px;">
    <?php if ($flashSukses !== ''): ?>
        <div class="alert alert-success alert-dismissible fade show rounded-3 no-print" role="alert">
            <i class="bi bi-check-circle-fill me-2"></i><?= htmlspecialchars($flashSukses) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <?php if ($flashError !== ''): ?>
        <div class="alert alert-danger alert-dismissible fade show rounded-3 no-print" role="alert">
            <i class="bi bi-exclamation-triangle-fill me-2"></i><?= htmlspecialchars($flashError) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <div class="row g-4 align-items-stretch">
        <!-- PANEL KIRI: QR CODE VALIDASI PINTU LAB -->
        <div class="col-12 col-lg-5">
            <div class="door-card text-center h-100 d-flex flex-column justify-content-between">
                <div>
                    <div class="d-flex justify-content-center align-items-center gap-2 mb-2">
                        <span class="badge bg-success-subtle text-success border border-success-subtle rounded-pill px-3 py-1">
                            <?= htmlspecialchars($kodeLabTampil) ?>
                        </span>
                        <span class="status-pill <?= $statusRuangWarna ?>">
                            <i class="bi bi-circle-fill" style="font-size: 0.55rem;"></i>
                            <span><?= htmlspecialchars($statusRuangLabel) ?></span>
                        </span>
                    </div>

                    <h1 class="h5 fw-bold text-dark mb-1"><?= htmlspecialchars($namaLabTampil) ?></h1>
                    <p class="text-muted small mb-3">
                        <i class="bi bi-geo-alt me-1"></i><?= htmlspecialchars($lokasiLabTampil) ?>
                    </p>

                    <div class="qr-frame my-2">
                        <div id="qrcodeContainer"></div>
                    </div>

                    <div class="mt-3">
                        <div class="text-muted small mb-1">Scan QR untuk Check-In / Validasi Ruang Lab</div>
                        <div class="token-pill">
                            <i class="bi bi-qr-code-scan"></i>
                            <span id="teksTokenQr"><?= htmlspecialchars($tokenQrTampil) ?></span>
                            <button type="button" class="btn btn-link btn-sm p-0 text-success no-print" title="Salin Token" onclick="salinToken()">
                                <i class="bi bi-copy"></i>
                            </button>
                        </div>
                    </div>
                </div>

                <div class="pt-3 mt-3 border-top no-print">
                    <div class="d-flex flex-wrap justify-content-center align-items-center gap-2 mb-2">
                        <span class="badge bg-light text-secondary border rounded-pill">
                            <i class="bi bi-arrow-repeat me-1"></i>Sinkronisasi otomatis tiap <span id="countdownSync">30</span>d
                        </span>
                        <a href="<?= htmlspecialchars($urlCheckin) ?>" class="btn btn-sm btn-door-emerald">
                            <i class="bi bi-box-arrow-in-right me-1"></i>Buka Link Check-In
                        </a>
                    </div>

                    <?php if ($bisaKelolaToken && $colTokenQr !== ''): ?>
                        <form method="POST" action="display_pintu.php" class="d-inline" onsubmit="return confirm('Generate Token QR baru untuk pintu lab ini?');">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                            <input type="hidden" name="aksi" value="reset_token">
                            <input type="hidden" name="id_lab" value="<?= (int) $idLabDipilih ?>">
                            <button type="submit" class="btn btn-outline-secondary btn-sm rounded-3">
                                <i class="bi bi-shield-lock me-1"></i>Reset Token QR Pintu
                            </button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- PANEL KANAN: STATUS UNIT PC & SESI AKTIF RUANGAN -->
        <div class="col-12 col-lg-7 d-flex flex-column gap-4">
            <div class="door-card">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 pb-3 mb-3 border-bottom">
                    <div>
                        <h2 class="h6 fw-bold text-dark mb-0">Ringkasan Kesiapan Ruangan &amp; Unit PC</h2>
                        <small class="text-muted">Kapasitas ruangan: <strong><?= (int) $kapasitasLabTampil ?> Unit</strong></small>
                    </div>
                    <a href="komputer.php" class="btn btn-outline-secondary btn-sm rounded-3 no-print">
                        <i class="bi bi-pc-display me-1"></i>Monitoring PC
                    </a>
                </div>

                <div class="row g-3">
                    <div class="col-6 col-sm-3">
                        <div class="stat-mini-box">
                            <div class="stat-mini-label">TERDATA</div>
                            <div class="stat-mini-num"><?= (int) $pcTotal ?></div>
                        </div>
                    </div>
                    <div class="col-6 col-sm-3">
                        <div class="stat-mini-box">
                            <div class="stat-mini-label text-success">TERSEDIA</div>
                            <div class="stat-mini-num text-success"><?= (int) $pcTersedia ?></div>
                        </div>
                    </div>
                    <div class="col-6 col-sm-3">
                        <div class="stat-mini-box">
                            <div class="stat-mini-label text-primary">TERPAKAI</div>
                            <div class="stat-mini-num text-primary"><?= (int) $pcTerpakai ?></div>
                        </div>
                    </div>
                    <div class="col-6 col-sm-3">
                        <div class="stat-mini-box">
                            <div class="stat-mini-label text-danger">RUSAK / PERBAIKAN</div>
                            <div class="stat-mini-num text-danger"><?= (int) $pcBermasalah ?></div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="door-card flex-grow-1">
                <div class="d-flex justify-content-between align-items-center pb-3 mb-3 border-bottom">
                    <div>
                        <h2 class="h6 fw-bold text-dark mb-0">Sesi Praktikum / Penggunaan Aktif</h2>
                        <small class="text-muted">Pengguna yang sedang check-in di <?= htmlspecialchars($kodeLabTampil) ?></small>
                    </div>
                    <span class="badge bg-success-subtle text-success rounded-pill px-3 py-2">
                        <?= count($sesiAktif) ?> Sesi Aktif
                    </span>
                </div>

                <?php if (empty($sesiAktif)): ?>
                    <div class="text-center text-muted py-4 border border-dashed rounded-3 bg-light">
                        <i class="bi bi-calendar-check fs-3 d-block mb-2 opacity-60"></i>
                        Belum ada sesi check-in aktif di ruangan ini saat ini.
                    </div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th>Pengguna</th>
                                    <th>Peran</th>
                                    <th>Unit PC</th>
                                    <th class="text-end">Waktu Masuk</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($sesiAktif as $sa): ?>
                                    <tr>
                                        <td class="fw-semibold"><?= htmlspecialchars($sa['nama_pengguna']) ?></td>
                                        <td><span class="badge bg-light text-dark border"><?= htmlspecialchars(ucfirst((string) $sa['peran'])) ?></span></td>
                                        <td><span class="badge bg-success-subtle text-success"><?= htmlspecialchars($sa['kode_pc']) ?></span></td>
                                        <td class="text-end text-muted small"><?= htmlspecialchars($sa['waktu_masuk']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</main>

<script>
const payloadQr = <?= json_encode($urlCheckin, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

new QRCode(document.getElementById('qrcodeContainer'), {
    text: payloadQr,
    width: 210,
    height: 210,
    colorDark: '#042f2e',
    colorLight: '#ffffff',
    correctLevel: QRCode.CorrectLevel.H
});

function updateJamWib() {
    const el = document.getElementById('jamWibDisplay');
    if (!el) return;
    const now = new Date();
    const wib = now.toLocaleTimeString('id-ID', {
        timeZone: 'Asia/Jakarta',
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit',
        hour12: false
    });
    el.textContent = wib + ' WIB';
}
updateJamWib();
setInterval(updateJamWib, 1000);

let sisaDetik = 30;
const elCountdown = document.getElementById('countdownSync');
setInterval(() => {
    sisaDetik--;
    if (sisaDetik <= 0) {
        window.location.reload();
        return;
    }
    if (elCountdown) elCountdown.textContent = String(sisaDetik);
}, 1000);

function salinToken() {
    const teks = document.getElementById('teksTokenQr')?.textContent?.trim() || '';
    if (!teks) return;
    if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(teks).then(() => {
            alert('Token QR disalin: ' + teks);
        }).catch(() => {});
    }
}

function toggleFullscreen() {
    if (!document.fullscreenElement) {
        document.documentElement.requestFullscreen?.().catch(() => {});
    } else {
        document.exitFullscreen?.().catch(() => {});
    }
}
</script>
</body>
</html>
