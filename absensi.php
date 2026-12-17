<?php
session_start();
require_once __DIR__ . '/config/koneksi.php';

if (empty($_SESSION['pengguna_id'])) {
    $_SESSION['flash_error'] = 'Silakan login terlebih dahulu untuk mengakses Absensi Check-In/Out.';
    header('Location: login.php');
    exit;
}

$idPengguna         = (int) $_SESSION['pengguna_id'];
$nomorIndukPengguna = $_SESSION['nomor_induk'] ?? '-';
$namaPengguna       = $_SESSION['nama_lengkap'] ?? 'Budi Santoso, S.Kom';
$peranAsli          = $_SESSION['peran'] ?? 'petugas';
$kelompokPeran      = in_array($peranAsli, ['admin', 'petugas', 'asisten'], true) ? 'pengelola' : 'pengguna';

/* Deteksi kolom metode absensi */
$colsAbs = [];
$qColsAbs = mysqli_query($koneksi, "SHOW COLUMNS FROM absensi");

if ($qColsAbs) {
    while ($cA = mysqli_fetch_assoc($qColsAbs)) {
        $colsAbs[] = $cA['Field'];
    }
}

$kolMetodeAbs = null;

foreach (['metode_absensi', 'metode', 'sumber_absensi', 'tipe_absensi'] as $candM) {
    if (in_array($candM, $colsAbs, true)) {
        $kolMetodeAbs = $candM;
        break;
    }
}

/* Deteksi kolom token QR */
$colsLab = [];
$qColsLab = mysqli_query($koneksi, "SHOW COLUMNS FROM laboratorium");

if ($qColsLab) {
    while ($cL = mysqli_fetch_assoc($qColsLab)) {
        $colsLab[] = $cL['Field'];
    }
}

$kolTokenQr = null;

foreach (['token_qr', 'qr_token', 'kode_qr', 'token_validasi'] as $candQr) {
    if (in_array($candQr, $colsLab, true)) {
        $kolTokenQr = $candQr;
        break;
    }
}

/* PROSES CHECK-IN DAN CHECK-OUT */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $aksi = $_POST['aksi'] ?? '';

    if ($aksi === 'checkin') {
        $idLab      = (int) ($_POST['id_lab'] ?? 0);
        $idPcRaw    = trim($_POST['id_komputer'] ?? '');
        $keperluan  = trim($_POST['keperluan'] ?? '');
        $metodeIn   = ($_POST['metode'] ?? 'qr_code') === 'manual' ? 'Form Manual' : 'QR Code';
        $tokenInput = strtoupper(trim($_POST['token_qr'] ?? ''));

        if ($idLab <= 0 || $keperluan === '') {
            $_SESSION['flash_error'] = 'Laboratorium dan keperluan penggunaan wajib diisi.';
            header('Location: absensi.php');
            exit;
        }

        // Cek apakah pengguna sudah punya sesi aktif
        $stmtCekUser = mysqli_prepare(
            $koneksi,
            "SELECT id FROM absensi WHERE id_pengguna = ? AND status_sesi = 'aktif' LIMIT 1"
        );

        mysqli_stmt_bind_param($stmtCekUser, 'i', $idPengguna);
        mysqli_stmt_execute($stmtCekUser);
        $adaSesiUser = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtCekUser));
        mysqli_stmt_close($stmtCekUser);

        if ($adaSesiUser) {
            $_SESSION['flash_error'] = 'Anda masih memiliki sesi Check-In aktif. Lakukan Check-Out terlebih dahulu.';
            header('Location: absensi.php');
            exit;
        }

        $selTok = $kolTokenQr !== null ? ", {$kolTokenQr} AS tok_db" : ", NULL AS tok_db";

        $stmtLab = mysqli_prepare(
            $koneksi,
            "SELECT id, kode_lab, nama_lab{$selTok} FROM laboratorium WHERE id = ? LIMIT 1"
        );

        mysqli_stmt_bind_param($stmtLab, 'i', $idLab);
        mysqli_stmt_execute($stmtLab);
        $labData = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtLab));
        mysqli_stmt_close($stmtLab);

        if (!$labData) {
            $_SESSION['flash_error'] = 'Laboratorium tidak ditemukan.';
            header('Location: absensi.php');
            exit;
        }

        if (
            $metodeIn === 'QR Code' &&
            $tokenInput !== '' &&
            !empty($labData['tok_db']) &&
            strtoupper($tokenInput) !== strtoupper($labData['tok_db'])
        ) {
            $_SESSION['flash_error'] = 'Token QR tidak sesuai dengan ruangan ' . $labData['nama_lab'] . '.';
            header('Location: absensi.php');
            exit;
        }

        // Validasi komputer
        $idPcVal = null;

        if ($idPcRaw !== '' && $idPcRaw !== '0') {
            $idPcCand = (int) $idPcRaw;

            $stmtPc = mysqli_prepare(
                $koneksi,
                "SELECT k.id, k.kode_pc, k.status_pc,
                        (SELECT COUNT(*) FROM absensi a WHERE a.id_komputer = k.id AND a.status_sesi = 'aktif') AS dipakai
                 FROM komputer k
                 WHERE k.id = ? AND k.id_lab = ?
                 LIMIT 1"
            );

            mysqli_stmt_bind_param($stmtPc, 'ii', $idPcCand, $idLab);
            mysqli_stmt_execute($stmtPc);
            $pcInfo = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtPc));
            mysqli_stmt_close($stmtPc);

            if (!$pcInfo || $pcInfo['status_pc'] !== 'tersedia' || (int) $pcInfo['dipakai'] > 0) {
                $_SESSION['flash_error'] = 'Unit PC yang dipilih tidak tersedia atau sedang digunakan.';
                header('Location: absensi.php');
                exit;
            }

            $idPcVal = (int) $pcInfo['id'];
        }

        // Simpan data absensi
        $colsIns = ['id_pengguna', 'id_lab', 'id_komputer', 'keperluan', 'waktu_masuk', 'status_sesi'];
        $typesIns = 'iiisss';
        $nowStr = date('Y-m-d H:i:s');
        $stAktif = 'aktif';

        $paramsIns = [
            $idPengguna,
            $idLab,
            $idPcVal,
            $keperluan,
            $nowStr,
            $stAktif
        ];

        if ($kolMetodeAbs !== null) {
            $colsIns[] = $kolMetodeAbs;
            $typesIns .= 's';
            $paramsIns[] = $metodeIn;
        }

        $ph = implode(', ', array_fill(0, count($colsIns), '?'));

        $stmtIns = mysqli_prepare(
            $koneksi,
            'INSERT INTO absensi (' . implode(', ', $colsIns) . ') VALUES (' . $ph . ')'
        );

        mysqli_stmt_bind_param($stmtIns, $typesIns, ...$paramsIns);

        if (mysqli_stmt_execute($stmtIns)) {
            $idAbsBaru = mysqli_insert_id($koneksi);

            $ketLog = 'Check-In (' . $metodeIn . ') di ' .
                $labData['kode_lab'] . ' - keperluan: ' . $keperluan;

            $stmtLog = mysqli_prepare(
                $koneksi,
                "INSERT INTO log_aktivitas
                (id_pelaku, aksi, nama_entitas, id_entitas, keterangan)
                VALUES (?, 'CHECK_IN', 'absensi', ?, ?)"
            );

            if ($stmtLog) {
                $idStr = (string) $idAbsBaru;

                mysqli_stmt_bind_param($stmtLog, 'iss', $idPengguna, $idStr, $ketLog);
                mysqli_stmt_execute($stmtLog);
                mysqli_stmt_close($stmtLog);
            }

            $_SESSION['flash_success'] = 'Check-In berhasil dicatat untuk ' .
                $labData['nama_lab'] . ' (' . $metodeIn . ').';
        } else {
            $_SESSION['flash_error'] = 'Gagal mencatat Check-In: ' . mysqli_error($koneksi);
        }

        mysqli_stmt_close($stmtIns);
        header('Location: absensi.php');
        exit;
    }

    if ($aksi === 'checkout') {
        $idAbsTarget = (int) ($_POST['id_absensi'] ?? 0);

        if ($idAbsTarget > 0) {
            $stmtGet = mysqli_prepare(
                $koneksi,
                "SELECT a.id, a.id_pengguna, p.nama_lengkap, l.kode_lab,
                        GREATEST(1, TIMESTAMPDIFF(MINUTE, a.waktu_masuk, NOW())) AS durasi_mnt
                 FROM absensi a
                 JOIN pengguna p ON a.id_pengguna = p.id
                 JOIN laboratorium l ON a.id_lab = l.id
                 WHERE a.id = ? AND a.status_sesi = 'aktif'
                 LIMIT 1"
            );

            mysqli_stmt_bind_param($stmtGet, 'i', $idAbsTarget);
            mysqli_stmt_execute($stmtGet);
            $sesiRow = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtGet));
            mysqli_stmt_close($stmtGet);

            if ($sesiRow && ($kelompokPeran === 'pengelola' || (int) $sesiRow['id_pengguna'] === $idPengguna)) {
                $stmtOut = mysqli_prepare(
                    $koneksi,
                    "UPDATE absensi
                     SET waktu_keluar = NOW(), status_sesi = 'selesai'
                     WHERE id = ?"
                );

                mysqli_stmt_bind_param($stmtOut, 'i', $idAbsTarget);

                if (mysqli_stmt_execute($stmtOut)) {
                    $ketLog = 'Check-Out sesi ' . $sesiRow['nama_lengkap'] .
                        ' (' . $sesiRow['kode_lab'] . ') durasi ' .
                        (int) $sesiRow['durasi_mnt'] . ' menit';

                    $stmtLog = mysqli_prepare(
                        $koneksi,
                        "INSERT INTO log_aktivitas
                        (id_pelaku, aksi, nama_entitas, id_entitas, keterangan)
                        VALUES (?, 'CHECK_OUT', 'absensi', ?, ?)"
                    );

                    if ($stmtLog) {
                        $idStr = (string) $idAbsTarget;

                        mysqli_stmt_bind_param($stmtLog, 'iss', $idPengguna, $idStr, $ketLog);
                        mysqli_stmt_execute($stmtLog);
                        mysqli_stmt_close($stmtLog);
                    }

                    $_SESSION['flash_success'] = 'Check-Out berhasil. Durasi sesi: ' .
                        (int) $sesiRow['durasi_mnt'] . ' menit.';
                }

                mysqli_stmt_close($stmtOut);
            } else {
                $_SESSION['flash_error'] = 'Sesi aktif tidak ditemukan atau Anda tidak berhak melakukan Check-Out.';
            }
        }

        header('Location: absensi.php');
        exit;
    }
}

/* DATA NOTIFIKASI */
$flashSukses = $_SESSION['flash_success'] ?? '';
$flashError = $_SESSION['flash_error'] ?? '';

unset($_SESSION['flash_success'], $_SESSION['flash_error']);

/* DATA LABORATORIUM DAN TOKEN QR */
$selTokList = $kolTokenQr !== null
    ? ", l.{$kolTokenQr} AS token_qr_val"
    : ", NULL AS token_qr_val";

$qLab = mysqli_query(
    $koneksi,
    "SELECT l.id, l.kode_lab, l.nama_lab{$selTokList}
     FROM laboratorium l
     ORDER BY l.id ASC"
);

$daftarLab = [];
$tokenByLab = [];
$labMetaById = [];
$idx = 1;
$suffixes = ['84K', '39M', '72P', '51Q'];

if ($qLab) {
    while ($row = mysqli_fetch_assoc($qLab)) {
        $pref = strtoupper(
            substr(
                preg_replace('/[^A-Za-z0-9]/', '', $row['kode_lab']),
                -3
            ) ?: 'LAB'
        );

        $tok = !empty($row['token_qr_val'])
            ? $row['token_qr_val']
            : ($pref . '-' . date('dm') . '-' . $suffixes[($idx - 1) % count($suffixes)]);

        $labIdInt = (int) $row['id'];
        $tokenByLab[$labIdInt] = $tok;
        $labMetaById[$labIdInt] = [
            'kode_lab' => $row['kode_lab'],
            'nama_lab' => $row['nama_lab'],
            'token'    => $tok,
        ];
        $row['token_tampil'] = $tok;
        $daftarLab[] = $row;

        $idx++;
    }
}

/* DATA KOMPUTER TERSEDIA */
$qPcAvail = mysqli_query(
    $koneksi,
    "SELECT k.id, k.id_lab, k.kode_pc
     FROM komputer k
     WHERE k.status_pc = 'tersedia'
       AND NOT EXISTS (
           SELECT 1
           FROM absensi a
           WHERE a.id_komputer = k.id
           AND a.status_sesi = 'aktif'
       )
     ORDER BY k.id_lab ASC, k.kode_pc ASC, k.id ASC"
);

$pcAvailByLab = [];
$totalPcTersedia = 0;

if ($qPcAvail) {
    while ($pRow = mysqli_fetch_assoc($qPcAvail)) {
        $pcAvailByLab[(int) $pRow['id_lab']][] = [
            'id' => (int) $pRow['id'],
            'kode_pc' => $pRow['kode_pc']
        ];
        $totalPcTersedia++;
    }
}

/* DATA SESI AKTIF */
$qAktif = mysqli_query(
    $koneksi,
    "SELECT
        a.id,
        a.id_pengguna,
        p.nama_lengkap,
        p.nomor_induk,
        l.kode_lab,
        l.nama_lab,
        k.kode_pc,
        a.keperluan,
        DATE_FORMAT(a.waktu_masuk, '%H:%i') AS jam_masuk,
        GREATEST(1, TIMESTAMPDIFF(MINUTE, a.waktu_masuk, NOW())) AS durasi_mnt
     FROM absensi a
     JOIN pengguna p ON a.id_pengguna = p.id
     JOIN laboratorium l ON a.id_lab = l.id
     LEFT JOIN komputer k ON a.id_komputer = k.id
     WHERE a.status_sesi = 'aktif'
     ORDER BY a.waktu_masuk DESC"
);

$sesiAktifList = [];
$sesiUserSendiri = null;

if ($qAktif) {
    while ($sRow = mysqli_fetch_assoc($qAktif)) {
        $sesiAktifList[] = $sRow;
        if ((int) $sRow['id_pengguna'] === $idPengguna && $sesiUserSendiri === null) {
            $sesiUserSendiri = $sRow;
        }
    }
}

/* PENGATURAN LAYOUT */
$pageTitle    = 'Absensi Check-In/Out';
$pageHeading  = 'Absensi Check-In / Check-Out';
$pageSubtitle = 'Validasi kehadiran laboratorium via QR Token atau Form Manual dan kelola sesi aktif';
$activeNav    = 'absensi';

$extraStyles = <<<'CSS'
.abs-kpi-card {
    background: #ffffff;
    border: 1px solid #e2e8f0;
    border-radius: 1rem;
    padding: 0.85rem 1rem;
    box-shadow: 0 6px 18px -12px rgba(15, 23, 42, 0.1);
    display: flex;
    align-items: center;
    gap: 0.78rem;
}

.abs-kpi-icon {
    width: 40px;
    height: 40px;
    border-radius: 0.78rem;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 1.05rem;
    flex-shrink: 0;
}

.abs-hero-banner {
    background: linear-gradient(125deg, #064e3b 0%, #047857 58%, #0f766e 100%);
    color: #ffffff;
    border-radius: 1rem;
    padding: 0.95rem 1.15rem;
    margin-bottom: 1.15rem;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.85rem;
}

.abs-hero-pill {
    display: inline-flex;
    align-items: center;
    gap: 0.35rem;
    background: rgba(255, 255, 255, 0.18);
    border: 1px solid rgba(255, 255, 255, 0.28);
    color: #ffffff;
    border-radius: 999px;
    padding: 0.2rem 0.65rem;
    font-size: 0.66rem;
    font-weight: 700;
    margin-bottom: 0.35rem;
}

.qr-btn-clean {
    background-color: #ffffff !important;
    background-image: none !important;
    color: #064e3b !important;
    border: 2px solid #ffffff !important;
    border-radius: 0.85rem;
    padding: 0.32rem;
    cursor: pointer !important;
    flex-shrink: 0;
    box-shadow: 0 6px 16px rgba(0, 0, 0, 0.2);
    transition: transform 0.15s ease;
    line-height: 0;
}

.qr-btn-clean:hover {
    transform: scale(1.05);
}

.qr-btn-clean canvas {
    display: block;
    background-color: #ffffff !important;
    pointer-events: none;
}

.form-control,
.form-select {
    border-color: #dbe3e0;
    border-radius: 0.7rem;
    font-size: 0.86rem;
}

.form-control:focus,
.form-select:focus {
    border-color: #059669;
    box-shadow: 0 0 0 0.22rem rgba(5, 150, 105, 0.15);
}

.btn-emerald-save {
    background: linear-gradient(90deg, #059669 0%, #0f766e 100%);
    border: 0;
    color: #fff;
    font-weight: 700;
    font-size: 0.9rem;
    border-radius: 0.75rem;
    padding: 0.72rem 1rem;
    transition: all 0.2s ease;
}

.btn-emerald-save:hover {
    color: #fff;
    transform: translateY(-1px);
    box-shadow: 0 12px 22px -8px rgba(5, 150, 105, 0.48);
}

.qr-preview-box {
    background: #f0fdf4;
    border: 1px dashed #6ee7b7;
    border-radius: 0.9rem;
    padding: 0.9rem 1rem;
}

.qr-card-frame {
    background-color: #ffffff !important;
    background-image: none !important;
    border: 1px solid #a7f3d0;
    border-radius: 0.85rem;
    padding: 0.55rem;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    box-shadow: 0 4px 12px rgba(5, 150, 105, 0.1);
    cursor: pointer !important;
    line-height: 0;
    transition: transform 0.15s ease;
}

.qr-card-frame:hover {
    transform: scale(1.03);
}

.qr-card-frame canvas {
    display: block;
    background-color: #ffffff !important;
    pointer-events: none;
}

.purpose-chip {
    border: 1px solid #cbd5e1;
    background: #f8fafc;
    color: #334155;
    font-size: 0.71rem;
    font-weight: 600;
    border-radius: 999px;
    padding: 0.24rem 0.65rem;
    cursor: pointer;
    transition: all 0.15s ease;
}

.purpose-chip:hover {
    background: #ecfdf5;
    border-color: #10b981;
    color: #047857;
}

.sesi-card {
    background: #fff;
    border: 1px solid #e2e8f0;
    border-radius: 1rem;
    padding: 0.95rem 1.1rem;
    transition: all 0.2s ease;
}

.sesi-card:hover {
    transform: translateY(-2px);
    border-color: #a7f3d0;
    box-shadow: 0 12px 22px -12px rgba(15, 23, 42, 0.14);
}

.sesi-avatar {
    width: 40px;
    height: 40px;
    border-radius: 0.8rem;
    background: linear-gradient(135deg, #ecfdf5, #d1fae5);
    color: #047857;
    border: 1px solid #a7f3d0;
    font-weight: 800;
    font-size: 0.82rem;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
}

/* Modal QR Mandiri (anti-backdrop nyangkut) */
#qrOverlayModal {
    position: fixed;
    inset: 0;
    z-index: 99999;
    background: rgba(15, 23, 42, 0.58);
    backdrop-filter: blur(3px);
    display: none;
    align-items: center;
    justify-content: center;
    padding: 1rem;
}

#qrOverlayModal.is-open {
    display: flex !important;
}

#qrOverlayCard {
    width: 100%;
    max-width: 340px;
    background: #ffffff;
    border-radius: 1.15rem;
    overflow: hidden;
    box-shadow: 0 24px 60px rgba(15, 23, 42, 0.35);
    border: 1px solid #e2e8f0;
    position: relative;
}

#qrOverlayHeader {
    background: linear-gradient(120deg, #064e3b 0%, #047857 100%);
    color: #ffffff;
    padding: 0.9rem 1.1rem;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.75rem;
}

#qrOverlayClose {
    width: 32px;
    height: 32px;
    border-radius: 999px;
    border: 1px solid rgba(255, 255, 255, 0.35);
    background: rgba(255, 255, 255, 0.16);
    color: #ffffff;
    font-size: 1.15rem;
    line-height: 1;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    flex-shrink: 0;
}

#qrOverlayClose:hover {
    background: rgba(255, 255, 255, 0.28);
}
CSS;

require_once __DIR__ . '/layout_header.php';
?>

<!-- FLASH MESSAGE -->
<?php if ($flashSukses !== ''): ?>
    <div class="alert alert-success alert-dismissible fade show rounded-3 anim-reveal mb-3" role="alert">
        <i class="bi bi-check-circle-fill me-1"></i>
        <?= htmlspecialchars($flashSukses) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
<?php endif; ?>

<?php if ($flashError !== ''): ?>
    <div class="alert alert-danger alert-dismissible fade show rounded-3 anim-reveal mb-3" role="alert">
        <i class="bi bi-exclamation-triangle-fill me-1"></i>
        <?= htmlspecialchars($flashError) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
<?php endif; ?>

<!-- RINGKASAN KPI -->
<div class="row g-3 mb-4 anim-reveal">
    <div class="col-6 col-xl-3">
        <div class="abs-kpi-card">
            <span class="abs-kpi-icon bg-success-subtle text-success"><i class="bi bi-people-fill"></i></span>
            <div>
                <small class="text-muted fw-bold d-block" style="font-size: 0.68rem;">SESI AKTIF</small>
                <span class="fw-extrabold fs-5 text-dark"><?= count($sesiAktifList) ?></span>
            </div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="abs-kpi-card">
            <span class="abs-kpi-icon bg-primary-subtle text-primary"><i class="bi bi-pc-display"></i></span>
            <div>
                <small class="text-muted fw-bold d-block" style="font-size: 0.68rem;">PC TERSEDIA</small>
                <span class="fw-extrabold fs-5 text-dark"><?= $totalPcTersedia ?></span>
            </div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="abs-kpi-card">
            <span class="abs-kpi-icon bg-warning-subtle text-warning-emphasis"><i class="bi bi-door-open-fill"></i></span>
            <div>
                <small class="text-muted fw-bold d-block" style="font-size: 0.68rem;">RUANG LAB</small>
                <span class="fw-extrabold fs-5 text-dark"><?= count($daftarLab) ?></span>
            </div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="abs-kpi-card">
            <span class="abs-kpi-icon bg-info-subtle text-info-emphasis"><i class="bi bi-qr-code-scan"></i></span>
            <div>
                <small class="text-muted fw-bold d-block" style="font-size: 0.68rem;">VALIDASI</small>
                <span class="fw-bold small text-dark">QR &amp; Manual</span>
            </div>
        </div>
    </div>
</div>

<!-- KONTEN ABSENSI -->
<div class="row g-4 align-items-start anim-reveal">

    <!-- FORM CHECK-IN -->
    <div class="col-lg-5">
        <div class="clean-card p-4">
            <div class="abs-hero-banner">
                <div class="min-w-0">
                    <span class="abs-hero-pill">
                        <i class="bi bi-shield-check"></i> Portal Kehadiran Lab
                    </span>
                    <h2 class="h6 fw-bold text-white mb-0.5">Check-In Laboratorium</h2>
                    <small class="text-white-50 d-block text-truncate" style="font-size: 0.76rem;">
                        <?= htmlspecialchars($namaPengguna) ?> &bull; <?= htmlspecialchars($nomorIndukPengguna) ?>
                    </small>
                </div>
                <button type="button" class="qr-btn-clean" onclick="bukaQrOverlay()" title="Klik untuk memperbesar QR Code">
                    <canvas id="canvasQrMini" width="54" height="54"></canvas>
                </button>
            </div>

            <?php if ($sesiUserSendiri): ?>
                <div class="alert alert-info border-0 bg-info-subtle text-info-emphasis rounded-3 py-2.5 px-3 mb-3 d-flex align-items-center justify-content-between gap-2 small">
                    <div>
                        <i class="bi bi-info-circle-fill me-1"></i>
                        Anda sedang aktif di <strong><?= htmlspecialchars($sesiUserSendiri['kode_lab']) ?></strong> (<?= (int) $sesiUserSendiri['durasi_mnt'] ?> mnt).
                    </div>
                    <form action="absensi.php" method="POST" class="m-0">
                        <input type="hidden" name="aksi" value="checkout">
                        <input type="hidden" name="id_absensi" value="<?= (int) $sesiUserSendiri['id'] ?>">
                        <button type="submit" class="btn btn-sm btn-danger rounded-pill px-2.5 py-0.5 fw-semibold" style="font-size: 0.7rem;">
                            Check-Out
                        </button>
                    </form>
                </div>
            <?php endif; ?>

            <form action="absensi.php" method="POST">
                <input type="hidden" name="aksi" value="checkin">

                <div class="mb-3">
                    <label class="form-label fw-semibold small text-dark d-block">
                        Metode Absensi
                    </label>

                    <div class="btn-group w-100" role="group">
                        <input
                            type="radio"
                            class="btn-check"
                            name="metode"
                            id="metodeQr"
                            value="qr_code"
                            checked
                            onchange="toggleMetodeField()"
                        >
                        <label class="btn btn-outline-success btn-sm fw-semibold py-2" for="metodeQr">
                            <i class="bi bi-qr-code me-1"></i>
                            QR Code Ruangan
                        </label>

                        <input
                            type="radio"
                            class="btn-check"
                            name="metode"
                            id="metodeManual"
                            value="manual"
                            onchange="toggleMetodeField()"
                        >
                        <label class="btn btn-outline-secondary btn-sm fw-semibold py-2" for="metodeManual">
                            <i class="bi bi-pencil-square me-1"></i>
                            Form Manual
                        </label>
                    </div>
                </div>

                <div class="mb-3">
                    <label for="selectLabAbsensi" class="form-label fw-semibold small text-dark">
                        Laboratorium
                    </label>

                    <select
                        name="id_lab"
                        id="selectLabAbsensi"
                        class="form-select py-2"
                        onchange="sinkronLabAbsensi()"
                        required
                    >
                        <?php foreach ($daftarLab as $lab): ?>
                            <option value="<?= (int) $lab['id'] ?>">
                                <?= htmlspecialchars($lab['nama_lab']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div id="boxTokenQr" class="qr-preview-box mb-3">
                    <div class="d-flex align-items-center gap-3 mb-2.5">
                        <button type="button" class="qr-card-frame" onclick="bukaQrOverlay()" title="Klik untuk memperbesar QR">
                            <canvas id="canvasQrKartu" width="84" height="84"></canvas>
                        </button>

                        <div class="flex-grow-1 min-w-0">
                            <div class="d-flex justify-content-between align-items-center gap-1 mb-1">
                                <small class="fw-bold text-success">
                                    <i class="bi bi-qr-code-scan me-1"></i>QR Token Ruangan
                                </small>
                                <button type="button" class="btn btn-outline-success btn-sm rounded-pill py-0 px-2" style="font-size: 0.68rem;" onclick="bukaQrOverlay()">
                                    <i class="bi bi-arrows-fullscreen me-1"></i>Perbesar
                                </button>
                            </div>

                            <div class="text-muted mb-1.5" style="font-size: 0.72rem;" id="labelNamaLabQr">
                                Scan QR atau gunakan kode token ruangan
                            </div>

                            <div class="d-flex align-items-center gap-1.5">
                                <span
                                    class="badge bg-success-subtle text-success border border-success-subtle font-monospace"
                                    id="badgeTokenLab"
                                >-</span>
                                <button type="button" class="btn btn-outline-secondary btn-sm rounded-pill py-0 px-2" style="font-size: 0.68rem;" onclick="salinTokenQr()" title="Salin Token">
                                    <i class="bi bi-clipboard"></i>
                                </button>
                            </div>
                        </div>
                    </div>

                    <input
                        type="text"
                        name="token_qr"
                        id="inputTokenQr"
                        class="form-control form-control-sm font-monospace text-uppercase"
                        placeholder="Masukkan / isi otomatis token QR"
                    >
                </div>

                <div class="mb-3">
                    <label for="selectPcAbsensi" class="form-label fw-semibold small text-dark">
                        Unit Komputer (Opsional)
                    </label>

                    <select name="id_komputer" id="selectPcAbsensi" class="form-select py-2"></select>
                </div>

                <div class="mb-3">
                    <label for="keperluanAbsensi" class="form-label fw-semibold small text-dark">
                        Keperluan Penggunaan
                    </label>

                    <div class="d-flex flex-wrap gap-1.5 mb-2">
                        <button type="button" class="purpose-chip" onclick="setKeperluan('Praktikum Kelas')">Praktikum Kelas</button>
                        <button type="button" class="purpose-chip" onclick="setKeperluan('Mengerjakan Tugas')">Mengerjakan Tugas</button>
                        <button type="button" class="purpose-chip" onclick="setKeperluan('Tugas Akhir / Skripsi')">Tugas Akhir</button>
                        <button type="button" class="purpose-chip" onclick="setKeperluan('Riset & Eksperimen')">Riset</button>
                    </div>

                    <input
                        type="text"
                        name="keperluan"
                        id="keperluanAbsensi"
                        class="form-control py-2"
                        placeholder="Contoh: Praktikum Basis Data / Mengerjakan Tugas"
                        required
                    >
                </div>

                <button type="submit" class="btn btn-emerald-save w-100 rounded-3">
                    <i class="bi bi-box-arrow-in-right me-1"></i>
                    Konfirmasi Check-In
                </button>
            </form>
        </div>
    </div>

    <!-- DAFTAR SESI AKTIF -->
    <div class="col-lg-7">
        <div class="clean-card p-4">
            <div class="d-flex justify-content-between align-items-start gap-2 mb-3">
                <div>
                    <h2 class="h6 fw-bold text-dark mb-1">
                        Sesi Pemakaian Aktif
                    </h2>

                    <small class="text-muted" style="font-size:.78rem;">
                        Pengguna yang sedang berada di dalam laboratorium
                    </small>
                </div>

                <span class="badge bg-success-subtle text-success border border-success-subtle px-3 py-2 rounded-pill fw-semibold" style="font-size:.76rem;">
                    <span class="live-dot me-1"></span><?= count($sesiAktifList) ?> Sesi Aktif
                </span>
            </div>

            <div class="d-flex flex-column gap-3" style="max-height:580px;overflow-y:auto;">
                <?php if (empty($sesiAktifList)): ?>
                    <div class="text-center py-5 text-muted small border rounded-3 bg-light bg-opacity-50">
                        <i class="bi bi-person-check fs-3 d-block mb-2 opacity-50"></i>
                        Tidak ada sesi pemakaian laboratorium yang sedang berlangsung.
                    </div>
                <?php else: ?>
                    <?php foreach ($sesiAktifList as $sesi): ?>
                        <?php
                        $bolehCheckout = (
                            $kelompokPeran === 'pengelola' ||
                            (int) $sesi['id_pengguna'] === $idPengguna
                        );
                        $inisialSesi = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $sesi['nama_lengkap'] ?? 'U'), 0, 2) ?: 'US');
                        ?>

                        <div class="sesi-card d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-3">
                            <div class="d-flex align-items-start gap-3 min-w-0">
                                <span class="sesi-avatar"><?= htmlspecialchars($inisialSesi) ?></span>

                                <div class="min-w-0">
                                    <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                                        <span class="fw-bold text-dark" style="font-size:.9rem;">
                                            <?= htmlspecialchars($sesi['nama_lengkap']) ?>
                                        </span>

                                        <span class="text-muted" style="font-size:.75rem;">
                                            (<?= htmlspecialchars($sesi['nomor_induk']) ?>)
                                        </span>

                                        <span class="badge bg-dark text-white rounded-pill px-2.5 py-1" style="font-size:.69rem;">
                                            <i class="bi bi-geo-alt-fill me-0.5 text-success"></i>
                                            <?= htmlspecialchars($sesi['kode_lab']) ?>
                                            <?= !empty($sesi['kode_pc']) ? ' &bull; ' . htmlspecialchars($sesi['kode_pc']) : '' ?>
                                        </span>
                                    </div>

                                    <div class="text-secondary small mb-1">
                                        <?= htmlspecialchars($sesi['keperluan'] ?: '-') ?>
                                    </div>

                                    <div class="text-muted" style="font-size:.74rem;">
                                        <i class="bi bi-clock me-1"></i>Masuk <?= htmlspecialchars($sesi['jam_masuk']) ?> WIB
                                        &bull; Durasi berjalan
                                        <span class="badge bg-success-subtle text-success border border-success-subtle rounded-pill ms-1">
                                            <?= (int) $sesi['durasi_mnt'] ?> mnt
                                        </span>
                                    </div>
                                </div>
                            </div>

                            <?php if ($bolehCheckout): ?>
                                <form action="absensi.php" method="POST" class="flex-shrink-0">
                                    <input type="hidden" name="aksi" value="checkout">
                                    <input type="hidden" name="id_absensi" value="<?= (int) $sesi['id'] ?>">

                                    <button type="submit" class="btn btn-outline-danger btn-sm rounded-3 fw-semibold px-3">
                                        <i class="bi bi-box-arrow-right me-1"></i>
                                        Check-Out
                                    </button>
                                </form>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- OVERLAY QR BESAR (DI LUAR CONTAINER ANIMASI) -->
<div id="qrOverlayModal" role="dialog" aria-modal="true" onclick="if(event.target===this) tutupQrOverlay()">
    <div id="qrOverlayCard">
        <div id="qrOverlayHeader">
            <div class="min-w-0">
                <div class="fw-bold small text-truncate" id="qrOverlayJudul">QR Code Ruangan</div>
                <small class="text-white-50 d-block text-truncate" id="qrOverlaySub" style="font-size: 0.72rem;">Scan untuk Check-In</small>
            </div>
            <button type="button" id="qrOverlayClose" onclick="tutupQrOverlay()" aria-label="Tutup">&times;</button>
        </div>
        <div class="p-4 text-center bg-white">
            <div class="bg-white p-3 rounded-4 border d-inline-block shadow-sm mb-3">
                <canvas id="canvasQrBesar" width="188" height="188"></canvas>
            </div>
            <div class="font-monospace fw-bold text-success fs-6" id="qrOverlayToken">-</div>
            <small class="text-muted d-block mt-1" style="font-size: 0.72rem;">Klik luar kartu, tombol &times;, atau Esc untuk menutup</small>
        </div>
    </div>
</div>

<!-- JAVASCRIPT HALAMAN -->
<script>
const pcAvailByLab = <?= json_encode($pcAvailByLab, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
const tokenByLab = <?= json_encode($tokenByLab, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
const labMetaById = <?= json_encode($labMetaById, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

function gambarQrKeCanvas(canvasId, teksData) {
    const canvas = document.getElementById(canvasId);
    if (!canvas) return;
    const ctx = canvas.getContext('2d');
    if (!ctx) return;

    const size = 21;
    const pad = Math.max(2, Math.floor(canvas.width * 0.06));
    const cell = (canvas.width - pad * 2) / size;

    ctx.fillStyle = '#ffffff';
    ctx.fillRect(0, 0, canvas.width, canvas.height);

    const grid = Array.from({ length: size }, () => Array(size).fill(false));

    function drawFinder(r0, c0) {
        for (let r = -1; r <= 7; r++) {
            for (let c = -1; c <= 7; c++) {
                const rr = r0 + r;
                const cc = c0 + c;
                if (rr < 0 || rr >= size || cc < 0 || cc >= size) continue;
                const onBorder = (r === 0 || r === 6 || c === 0 || c === 6) && r >= 0 && r <= 6 && c >= 0 && c <= 6;
                const onCenter = (r >= 2 && r <= 4 && c >= 2 && c <= 4);
                grid[rr][cc] = onBorder || onCenter;
            }
        }
    }

    drawFinder(0, 0);
    drawFinder(0, size - 7);
    drawFinder(size - 7, 0);

    for (let i = 8; i < size - 8; i++) {
        grid[6][i] = (i % 2 === 0);
        grid[i][6] = (i % 2 === 0);
    }

    const str = String(teksData || 'SIMLAB');
    let hash = 2166136261;
    for (let i = 0; i < str.length; i++) {
        hash ^= str.charCodeAt(i);
        hash = Math.imul(hash, 16777619);
    }

    for (let r = 0; r < size; r++) {
        for (let c = 0; c < size; c++) {
            const inTopLeft = r <= 7 && c <= 7;
            const inTopRight = r <= 7 && c >= size - 8;
            const inBottomLeft = r >= size - 8 && c <= 7;
            const inTiming = r === 6 || c === 6;
            if (inTopLeft || inTopRight || inBottomLeft || inTiming) continue;

            const mix = (hash ^ Math.imul(r + 3, 73856093) ^ Math.imul(c + 7, 19349663)) >>> 0;
            grid[r][c] = (mix % 3) !== 0;
        }
    }

    ctx.fillStyle = '#064e3b';
    for (let r = 0; r < size; r++) {
        for (let c = 0; c < size; c++) {
            if (grid[r][c]) {
                ctx.fillRect(
                    Math.round(pad + c * cell),
                    Math.round(pad + r * cell),
                    Math.ceil(cell),
                    Math.ceil(cell)
                );
            }
        }
    }
}

function sinkronLabAbsensi() {
    const labId = document.getElementById('selectLabAbsensi').value;
    const pcSelect = document.getElementById('selectPcAbsensi');
    const badgeTok = document.getElementById('badgeTokenLab');
    const inputTok = document.getElementById('inputTokenQr');
    const labelLab = document.getElementById('labelNamaLabQr');

    const meta = labMetaById[labId] || {};
    const tok = meta.token || tokenByLab[labId] || 'LAB-QR';
    const qrPayload = 'SIMLAB|' + (meta.kode_lab || labId) + '|' + tok;

    if (badgeTok) badgeTok.textContent = tok;
    if (labelLab && meta.nama_lab) labelLab.textContent = meta.kode_lab + ' — ' + meta.nama_lab;
    if (inputTok && !inputTok.dataset.userEdited) inputTok.value = tok;

    gambarQrKeCanvas('canvasQrMini', qrPayload);
    gambarQrKeCanvas('canvasQrKartu', qrPayload);
    gambarQrKeCanvas('canvasQrBesar', qrPayload);

    const mJudul = document.getElementById('qrOverlayJudul');
    const mSub = document.getElementById('qrOverlaySub');
    const mTok = document.getElementById('qrOverlayToken');
    if (mJudul) mJudul.textContent = 'QR ' + (meta.kode_lab || 'Laboratorium');
    if (mSub) mSub.textContent = meta.nama_lab || 'Scan untuk Check-In';
    if (mTok) mTok.textContent = tok;

    pcSelect.innerHTML = '<option value="0">Tanpa Pilih PC Spesifik (Umum / Ruang)</option>';
    (pcAvailByLab[labId] || []).forEach((pc) => {
        const opt = document.createElement('option');
        opt.value = pc.id;
        opt.textContent = pc.kode_pc + ' (Tersedia)';
        pcSelect.appendChild(opt);
    });
}

function bukaQrOverlay() {
    const labId = document.getElementById('selectLabAbsensi')?.value;
    const meta = labMetaById[labId] || {};
    const tok = (document.getElementById('inputTokenQr')?.value || meta.token || 'LAB-QR').trim().toUpperCase();

    gambarQrKeCanvas('canvasQrBesar', 'SIMLAB|' + (meta.kode_lab || labId) + '|' + tok);
    const mJudul = document.getElementById('qrOverlayJudul');
    const mSub = document.getElementById('qrOverlaySub');
    const mTok = document.getElementById('qrOverlayToken');
    if (mJudul) mJudul.textContent = 'QR ' + (meta.kode_lab || 'Laboratorium');
    if (mSub) mSub.textContent = meta.nama_lab || 'Scan untuk Check-In';
    if (mTok) mTok.textContent = tok;

    const ov = document.getElementById('qrOverlayModal');
    if (ov) {
        if (ov.parentElement !== document.body) {
            document.body.appendChild(ov);
        }
        ov.classList.add('is-open');
    }
}

function tutupQrOverlay() {
    const ov = document.getElementById('qrOverlayModal');
    if (ov) {
        ov.classList.remove('is-open');
    }
}

document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') tutupQrOverlay();
});

function toggleMetodeField() {
    const isQr = document.getElementById('metodeQr').checked;
    document.getElementById('boxTokenQr').classList.toggle('d-none', !isQr);
}

function setKeperluan(teks) {
    const inp = document.getElementById('keperluanAbsensi');
    if (!inp) return;
    inp.value = teks;
    inp.focus();
}

function salinTokenQr() {
    const inp = document.getElementById('inputTokenQr');
    const val = (inp?.value || '').trim();
    if (!val) return;
    if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(val).catch(() => {});
    }
    inp.select();
}

document.getElementById('inputTokenQr')?.addEventListener('input', function () {
    this.dataset.userEdited = '1';
    const labId = document.getElementById('selectLabAbsensi')?.value;
    const meta = labMetaById[labId] || {};
    const val = (this.value || '').trim().toUpperCase() || (meta.token || 'LAB-QR');
    gambarQrKeCanvas('canvasQrKartu', 'SIMLAB|' + (meta.kode_lab || labId) + '|' + val);
    gambarQrKeCanvas('canvasQrBesar', 'SIMLAB|' + (meta.kode_lab || labId) + '|' + val);
    const mTok = document.getElementById('qrOverlayToken');
    if (mTok) mTok.textContent = val;
});

sinkronLabAbsensi();
toggleMetodeField();
</script>

<?php require_once __DIR__ . '/layout_footer.php'; ?>
