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

        $tokenByLab[(int) $row['id']] = $tok;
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

if ($qPcAvail) {
    while ($pRow = mysqli_fetch_assoc($qPcAvail)) {
        $pcAvailByLab[(int) $pRow['id_lab']][] = [
            'id' => (int) $pRow['id'],
            'kode_pc' => $pRow['kode_pc']
        ];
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

if ($qAktif) {
    while ($sRow = mysqli_fetch_assoc($qAktif)) {
        $sesiAktifList[] = $sRow;
    }
}

/* PENGATURAN LAYOUT */
$pageTitle    = 'Absensi Check-In/Out';
$pageHeading  = 'Absensi Check-In / Check-Out';
$pageSubtitle = 'Validasi kehadiran laboratorium via QR Token atau Form Manual dan kelola sesi aktif';
$activeNav    = 'absensi.php';

$extraStyles = <<<'CSS'
.form-control,
.form-select {
    border-color: #dbe3e0;
    border-radius: .65rem;
    font-size: .86rem;
}

.form-control:focus,
.form-select:focus {
    border-color: #059669;
    box-shadow: 0 0 0 .2rem rgba(5,150,105,.14);
}

.btn-emerald-save {
    background: linear-gradient(90deg, #059669 0%, #0f766e 100%);
    border: 0;
    color: #fff;
    font-weight: 700;
    font-size: .88rem;
    border-radius: .7rem;
    padding: .68rem 1rem;
    transition: all .2s ease;
}

.btn-emerald-save:hover {
    color: #fff;
    transform: translateY(-1px);
    box-shadow: 0 10px 20px -6px rgba(5,150,105,.42);
}

.qr-preview-box {
    background: #f8fafc;
    border: 1px dashed #cbd5e1;
    border-radius: .9rem;
    padding: .9rem 1rem;
}

.sesi-card {
    background: #fff;
    border: 1px solid #e2e8f0;
    border-radius: .95rem;
    padding: .95rem 1.05rem;
    transition: all .2s ease;
}

.sesi-card:hover {
    transform: translateY(-2px);
    border-color: #cbd5e1;
    box-shadow: 0 10px 20px -12px rgba(15,23,42,.12);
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

<!-- KONTEN ABSENSI -->
<div class="row g-4 align-items-start anim-reveal">

    <!-- FORM CHECK-IN -->
    <div class="col-lg-5">
        <div class="clean-card p-4">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <div>
                    <h2 class="h6 fw-bold text-dark mb-1">Check-In Laboratorium</h2>
                    <small class="text-muted" style="font-size:.78rem;">
                        Pengguna: <?= htmlspecialchars($namaPengguna) ?>
                        (<?= htmlspecialchars($nomorIndukPengguna) ?>)
                    </small>
                </div>
            </div>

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
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <small class="fw-bold text-success">
                            <i class="bi bi-upc-scan me-1"></i>
                            Token QR Ruangan Aktif
                        </small>

                        <span
                            class="badge bg-success-subtle text-success border border-success-subtle font-monospace"
                            id="badgeTokenLab"
                        >-</span>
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
                    <?= count($sesiAktifList) ?> Sesi Aktif
                </span>
            </div>

            <div class="d-flex flex-column gap-3" style="max-height:560px;overflow-y:auto;">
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
                        ?>

                        <div class="sesi-card d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-3">
                            <div>
                                <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                                    <span class="fw-bold text-dark" style="font-size:.9rem;">
                                        <?= htmlspecialchars($sesi['nama_lengkap']) ?>
                                    </span>

                                    <span class="text-muted" style="font-size:.75rem;">
                                        (<?= htmlspecialchars($sesi['nomor_induk']) ?>)
                                    </span>

                                    <span class="badge bg-dark text-white rounded-2 px-2 py-1" style="font-size:.69rem;">
                                        <?= htmlspecialchars($sesi['kode_lab']) ?>
                                        <?= !empty($sesi['kode_pc']) ? ' &bull; ' . htmlspecialchars($sesi['kode_pc']) : '' ?>
                                    </span>
                                </div>

                                <div class="text-secondary small mb-1">
                                    <?= htmlspecialchars($sesi['keperluan'] ?: '-') ?>
                                </div>

                                <div class="text-muted" style="font-size:.74rem;">
                                    Masuk <?= htmlspecialchars($sesi['jam_masuk']) ?> WIB
                                    &bull; Durasi berjalan
                                    <strong class="text-success">
                                        <?= (int) $sesi['durasi_mnt'] ?> mnt
                                    </strong>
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

<!-- JAVASCRIPT HALAMAN -->
<script>
const pcAvailByLab = <?= json_encode($pcAvailByLab, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
const tokenByLab = <?= json_encode($tokenByLab, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

function sinkronLabAbsensi() {
    const labId = document.getElementById('selectLabAbsensi').value;
    const pcSelect = document.getElementById('selectPcAbsensi');
    const badgeTok = document.getElementById('badgeTokenLab');
    const inputTok = document.getElementById('inputTokenQr');

    const tok = tokenByLab[labId] || 'LAB-QR';

    if (badgeTok) {
        badgeTok.textContent = tok;
    }

    if (inputTok && !inputTok.dataset.userEdited) {
        inputTok.value = tok;
    }

    pcSelect.innerHTML =
        '<option value="0">Tanpa Pilih PC Spesifik (Umum / Ruang)</option>';

    (pcAvailByLab[labId] || []).forEach((pc) => {
        const opt = document.createElement('option');
        opt.value = pc.id;
        opt.textContent = pc.kode_pc + ' (Tersedia)';
        pcSelect.appendChild(opt);
    });
}

function toggleMetodeField() {
    const isQr = document.getElementById('metodeQr').checked;

    document.getElementById('boxTokenQr').classList.toggle('d-none', !isQr);
}

document.getElementById('inputTokenQr')?.addEventListener('input', function () {
    this.dataset.userEdited = '1';
});

sinkronLabAbsensi();
toggleMetodeField();
</script>

<?php require_once __DIR__ . '/layout_footer.php'; ?>