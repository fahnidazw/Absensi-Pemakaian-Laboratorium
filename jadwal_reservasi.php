<?php
session_start();
require_once __DIR__ . '/config/koneksi.php';

if (empty($_SESSION['pengguna_id'])) {
    $_SESSION['flash_error'] = 'Silakan login terlebih dahulu untuk mengakses Jadwal & Reservasi.';
    header('Location: login.php');
    exit;
}

$idPengguna = (int) $_SESSION['pengguna_id'];
$namaPengguna = $_SESSION['nama_lengkap'] ?? 'Budi Santoso, S.Kom';
$peranAsli = $_SESSION['peran'] ?? 'petugas';
$kelompokPeran = in_array($peranAsli, ['admin', 'petugas', 'asisten'], true) ? 'pengelola' : 'pengguna';

$labelPeranTopbar = match ($peranAsli) {
    'admin' => 'Admin',
    'petugas' => 'Petugas / Laboran',
    'asisten' => 'Asisten Lab',
    'dosen' => 'Dosen',
    default => 'Mahasiswa',
};

$labelKelompokPeran = $kelompokPeran === 'pengelola'
    ? 'Petugas / Laboran'
    : ucfirst($peranAsli);

$inisialPengguna = strtoupper(
    substr(preg_replace('/[^A-Za-z]/', '', $namaPengguna), 0, 2) ?: 'BS'
);

function catatLogReservasi(mysqli $db, int $pelakuId, string $aksi, string $idEntitas, string $ket): void
{
    $stmt = mysqli_prepare(
        $db,
        "INSERT INTO log_aktivitas
        (id_pelaku, aksi, nama_entitas, id_entitas, keterangan)
        VALUES (?, ?, 'reservasi', ?, ?)"
    );

    if ($stmt) {
        mysqli_stmt_bind_param($stmt, 'isss', $pelakuId, $aksi, $idEntitas, $ket);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
    }
}

/* =========================================================
   AJUKAN RESERVASI
========================================================= */

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['aksi'] ?? '') === 'ajukan_reservasi') {
    $idLabTujuan = (int) ($_POST['id_lab'] ?? 0);
    $judulKegiatan = trim($_POST['judul_kegiatan'] ?? '');
    $jenisKegiatan = trim($_POST['jenis_kegiatan'] ?? 'praktikum');
    $tanggalPakai = trim($_POST['tanggal_penggunaan'] ?? '');
    $jumlahPeserta = (int) ($_POST['jumlah_peserta'] ?? 0);
    $jamMulai = trim($_POST['jam_mulai'] ?? '');
    $jamSelesai = trim($_POST['jam_selesai'] ?? '');

    if (
        $idLabTujuan <= 0 ||
        $judulKegiatan === '' ||
        $tanggalPakai === '' ||
        $jumlahPeserta <= 0 ||
        $jamMulai === '' ||
        $jamSelesai === ''
    ) {
        $_SESSION['flash_error'] = 'Semua kolom reservasi wajib diisi dengan benar.';
        header('Location: jadwal_reservasi.php');
        exit;
    }

    $waktuMulai = date('Y-m-d H:i:s', strtotime($tanggalPakai . ' ' . $jamMulai));
    $waktuSelesai = date('Y-m-d H:i:s', strtotime($tanggalPakai . ' ' . $jamSelesai));

    if (strtotime($waktuSelesai) <= strtotime($waktuMulai)) {
        $_SESSION['flash_error'] = 'Jam selesai harus lebih besar dari jam mulai.';
        header('Location: jadwal_reservasi.php');
        exit;
    }

    $stmtLab = mysqli_prepare(
        $koneksi,
        "SELECT id, kode_lab, nama_lab, kapasitas
         FROM laboratorium
         WHERE id = ?
         LIMIT 1"
    );

    mysqli_stmt_bind_param($stmtLab, 'i', $idLabTujuan);
    mysqli_stmt_execute($stmtLab);
    $labTujuan = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtLab));
    mysqli_stmt_close($stmtLab);

    if (!$labTujuan) {
        $_SESSION['flash_error'] = 'Laboratorium tujuan tidak ditemukan.';
        header('Location: jadwal_reservasi.php');
        exit;
    }

    if ($jumlahPeserta > (int) $labTujuan['kapasitas']) {
        $_SESSION['flash_error'] = 'Jumlah peserta (' . $jumlahPeserta . ') melebihi kapasitas ' .
            $labTujuan['nama_lab'] . ' (' . (int) $labTujuan['kapasitas'] . ' peserta).';

        header('Location: jadwal_reservasi.php');
        exit;
    }

    $stmtBentrok = mysqli_prepare(
        $koneksi,
        "SELECT id, judul_kegiatan,
                DATE_FORMAT(waktu_mulai, '%d-%m-%Y %H:%i') AS mulai,
                DATE_FORMAT(waktu_selesai, '%H:%i') AS selesai,
                status_persetujuan
         FROM reservasi
         WHERE id_lab = ?
           AND status_persetujuan IN ('disetujui', 'menunggu')
           AND (? < waktu_selesai AND ? > waktu_mulai)
         LIMIT 1"
    );

    mysqli_stmt_bind_param($stmtBentrok, 'iss', $idLabTujuan, $waktuMulai, $waktuSelesai);
    mysqli_stmt_execute($stmtBentrok);
    $bentrok = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtBentrok));
    mysqli_stmt_close($stmtBentrok);

    if ($bentrok) {
        $_SESSION['flash_error'] = 'Jadwal bentrok pada ' . $bentrok['mulai'] .
            '–' . $bentrok['selesai'] . ' WIB dengan "' .
            $bentrok['judul_kegiatan'] . '" (' .
            strtoupper($bentrok['status_persetujuan']) . ').';

        header('Location: jadwal_reservasi.php');
        exit;
    }

    $statusAwal = ($kelompokPeran === 'pengelola') ? 'disetujui' : 'menunggu';
    $idPenyetuju = ($kelompokPeran === 'pengelola') ? $idPengguna : null;

    $stmtIns = mysqli_prepare(
        $koneksi,
        "INSERT INTO reservasi
        (id_lab, id_pengaju, id_penyetuju, judul_kegiatan, jenis_kegiatan,
         waktu_mulai, waktu_selesai, jumlah_peserta, status_persetujuan)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );

    mysqli_stmt_bind_param(
        $stmtIns,
        'iiissssis',
        $idLabTujuan,
        $idPengguna,
        $idPenyetuju,
        $judulKegiatan,
        $jenisKegiatan,
        $waktuMulai,
        $waktuSelesai,
        $jumlahPeserta,
        $statusAwal
    );

    if (mysqli_stmt_execute($stmtIns)) {
        $idResBaru = mysqli_insert_id($koneksi);

        catatLogReservasi(
            $koneksi,
            $idPengguna,
            'AJUKAN_RESERVASI',
            (string) $idResBaru,
            'Reservasi ' . $labTujuan['kode_lab'] . ' "' .
                $judulKegiatan . '" status: ' . $statusAwal
        );

        $_SESSION['flash_success'] = ($statusAwal === 'disetujui')
            ? 'Jadwal reservasi berhasil ditambahkan dan langsung berstatus DISETUJUI.'
            : 'Pengajuan reservasi berhasil dikirim dan masuk ke antrean MENUNGGU persetujuan.';
    } else {
        $_SESSION['flash_error'] = 'Gagal menyimpan pengajuan reservasi: ' . mysqli_error($koneksi);
    }

    mysqli_stmt_close($stmtIns);
    header('Location: jadwal_reservasi.php');
    exit;
}

/* =========================================================
   UBAH STATUS RESERVASI
========================================================= */

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['aksi'] ?? '') === 'ubah_status_reservasi') {
    $idResTarget = (int) ($_POST['id_reservasi'] ?? 0);
    $statusBaru = $_POST['status_baru'] ?? '';
    $catatan = trim($_POST['catatan_keputusan'] ?? '');

    if (
        $idResTarget <= 0 ||
        !in_array($statusBaru, ['disetujui', 'ditolak', 'dibatalkan'], true)
    ) {
        $_SESSION['flash_error'] = 'Permintaan perubahan status reservasi tidak valid.';
        header('Location: jadwal_reservasi.php');
        exit;
    }

    $stmtRes = mysqli_prepare(
        $koneksi,
        "SELECT id, id_pengaju, id_lab, judul_kegiatan, waktu_mulai, waktu_selesai
         FROM reservasi
         WHERE id = ?
         LIMIT 1"
    );

    mysqli_stmt_bind_param($stmtRes, 'i', $idResTarget);
    mysqli_stmt_execute($stmtRes);
    $dataRes = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtRes));
    mysqli_stmt_close($stmtRes);

    if (!$dataRes) {
        $_SESSION['flash_error'] = 'Data reservasi tidak ditemukan.';
        header('Location: jadwal_reservasi.php');
        exit;
    }

    $isPemilik = ((int) $dataRes['id_pengaju'] === $idPengguna);

    if ($statusBaru === 'dibatalkan') {
        if ($kelompokPeran !== 'pengelola' && !$isPemilik) {
            $_SESSION['flash_error'] = 'Anda tidak berhak membatalkan reservasi ini.';
            header('Location: jadwal_reservasi.php');
            exit;
        }
    } elseif ($kelompokPeran !== 'pengelola') {
        $_SESSION['flash_error'] = 'Hanya Pengelola Lab yang dapat menyetujui atau menolak reservasi.';
        header('Location: jadwal_reservasi.php');
        exit;
    }

    if ($statusBaru === 'disetujui') {
        $stmtCek = mysqli_prepare(
            $koneksi,
            "SELECT id, judul_kegiatan
             FROM reservasi
             WHERE id_lab = ?
               AND status_persetujuan = 'disetujui'
               AND id != ?
               AND (? < waktu_selesai AND ? > waktu_mulai)
             LIMIT 1"
        );

        mysqli_stmt_bind_param(
            $stmtCek,
            'iiss',
            $dataRes['id_lab'],
            $idResTarget,
            $dataRes['waktu_mulai'],
            $dataRes['waktu_selesai']
        );

        mysqli_stmt_execute($stmtCek);
        $bentrokSetuju = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtCek));
        mysqli_stmt_close($stmtCek);

        if ($bentrokSetuju) {
            $_SESSION['flash_error'] = 'Tidak dapat menyetujui karena bentrok dengan jadwal "' .
                $bentrokSetuju['judul_kegiatan'] . '" yang sudah disetujui.';

            header('Location: jadwal_reservasi.php');
            exit;
        }
    }

    $idPenyetujuUpd = ($kelompokPeran === 'pengelola') ? $idPengguna : null;
    $catatanVal = ($catatan !== '') ? $catatan : null;

    $stmtUpd = mysqli_prepare(
        $koneksi,
        "UPDATE reservasi
         SET status_persetujuan = ?,
             id_penyetuju = COALESCE(?, id_penyetuju),
             catatan_keputusan = COALESCE(?, catatan_keputusan)
         WHERE id = ?"
    );

    mysqli_stmt_bind_param(
        $stmtUpd,
        'sisi',
        $statusBaru,
        $idPenyetujuUpd,
        $catatanVal,
        $idResTarget
    );

    if (mysqli_stmt_execute($stmtUpd)) {
        catatLogReservasi(
            $koneksi,
            $idPengguna,
            'UPDATE_RESERVASI_' . strtoupper($statusBaru),
            (string) $idResTarget,
            'Reservasi #' . $idResTarget . ' ("' .
                $dataRes['judul_kegiatan'] . '") diubah menjadi ' . $statusBaru .
                ($catatanVal !== null ? ' (' . $catatanVal . ')' : '')
        );

        $_SESSION['flash_success'] = 'Status reservasi "' .
            $dataRes['judul_kegiatan'] . '" diperbarui menjadi ' .
            strtoupper($statusBaru) . '.';
    } else {
        $_SESSION['flash_error'] = 'Gagal memperbarui status reservasi.';
    }

    mysqli_stmt_close($stmtUpd);
    header('Location: jadwal_reservasi.php');
    exit;
}

/* =========================================================
   AMBIL DATA HALAMAN
========================================================= */

$flashSukses = $_SESSION['flash_success'] ?? '';
$flashError = $_SESSION['flash_error'] ?? '';

unset($_SESSION['flash_success'], $_SESSION['flash_error']);

$qLab = mysqli_query(
    $koneksi,
    "SELECT id, kode_lab, nama_lab, kapasitas
     FROM laboratorium
     ORDER BY id ASC"
);

$daftarLab = [];
$kapasitasByLab = [];

if ($qLab) {
    while ($row = mysqli_fetch_assoc($qLab)) {
        $daftarLab[] = $row;
        $kapasitasByLab[(int) $row['id']] = (int) $row['kapasitas'];
    }
}

$sqlReservasi = "
    SELECT r.id, r.id_pengaju, r.id_lab, r.judul_kegiatan, r.jenis_kegiatan,
           DATE_FORMAT(r.waktu_mulai, '%Y-%m-%d') AS tanggal_penggunaan,
           DATE_FORMAT(r.waktu_mulai, '%H:%i') AS mulai,
           DATE_FORMAT(r.waktu_selesai, '%H:%i') AS selesai,
           r.jumlah_peserta, r.status_persetujuan, r.catatan_keputusan,
           l.kode_lab, l.nama_lab,
           p.nama_lengkap AS nama_pengaju,
           p.peran AS peran_pengaju
    FROM reservasi r
    JOIN laboratorium l ON r.id_lab = l.id
    JOIN pengguna p ON r.id_pengaju = p.id
    ORDER BY r.waktu_mulai DESC, r.id DESC
";

$resReservasi = mysqli_query($koneksi, $sqlReservasi);

$daftarReservasi = [];
$resDisetujui = 0;
$resMenunggu = 0;
$resLainnya = 0;

if ($resReservasi) {
    while ($row = mysqli_fetch_assoc($resReservasi)) {
        if ($row['status_persetujuan'] === 'disetujui') {
            $resDisetujui++;
        } elseif ($row['status_persetujuan'] === 'menunggu') {
            $resMenunggu++;
        } else {
            $resLainnya++;
        }

        $daftarReservasi[] = $row;
    }
}

/* =========================================================
   PENGATURAN LAYOUT
========================================================= */

$pageTitle = 'Jadwal & Reservasi — SIM-LAB TI UNWAHAS';
$pageHeading = 'Jadwal & Reservasi';
$pageSubtitle = 'Kalender praktikum, pengajuan peminjaman ruangan, dan deteksi bentrok otomatis';
$activeNav = 'jadwal_reservasi';

$extraStyles = <<<'CSS'
@keyframes cardReveal {
    from { opacity: 0; transform: translateY(12px); }
    to { opacity: 1; transform: translateY(0); }
}

@keyframes livePulse {
    0% { box-shadow: 0 0 0 0 rgba(16,185,129,.45); }
    70% { box-shadow: 0 0 0 7px rgba(16,185,129,0); }
    100% { box-shadow: 0 0 0 0 rgba(16,185,129,0); }
}

@keyframes floatGentle {
    0%, 100% { transform: translateY(0); }
    50% { transform: translateY(-4px); }
}

.anim-reveal {
    animation: cardReveal .45s cubic-bezier(.22,1,.36,1) both;
}

.live-dot {
    width: 8px;
    height: 8px;
    border-radius: 50%;
    background: #10b981;
    display: inline-block;
    animation: livePulse 2s infinite;
}

.float-slow {
    animation: floatGentle 4.2s ease-in-out infinite;
}

.clean-card {
    background: #fff;
    border: 1px solid #e2e8f0;
    border-radius: 1.1rem;
    box-shadow: 0 6px 20px -12px rgba(15,23,42,.08);
}

.kpi-card {
    background: #fff;
    border: 1px solid #e2e8f0;
    border-radius: .95rem;
    padding: .85rem 1rem;
    height: 100%;
    display: flex;
    align-items: center;
    gap: 0.75rem;
}

.kpi-icon-box {
    width: 38px;
    height: 38px;
    border-radius: 0.75rem;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 1.02rem;
    flex-shrink: 0;
}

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

.slot-chip {
    border: 1px solid #cbd5e1;
    background: #f8fafc;
    color: #334155;
    border-radius: 999px;
    padding: 0.22rem 0.62rem;
    font-size: 0.7rem;
    font-weight: 600;
    cursor: pointer;
    transition: all 0.15s ease;
}

.slot-chip:hover {
    background: #ecfdf5;
    border-color: #10b981;
    color: #047857;
}

.applicant-pill {
    background: #ecfdf5;
    border: 1px solid #a7f3d0;
    color: #065f46;
    border-radius: .7rem;
    padding: .62rem .9rem;
    font-size: .82rem;
    font-weight: 600;
}

.btn-emerald-save {
    background: linear-gradient(90deg, #059669 0%, #0f766e 100%);
    border: 0;
    color: #fff;
    font-weight: 700;
    font-size: .88rem;
    transition: all .2s ease;
}

.btn-emerald-save:hover {
    color: #fff;
    transform: translateY(-1px);
    box-shadow: 0 10px 20px -6px rgba(5,150,105,.42);
}

.agenda-card {
    background: #fff;
    border: 1px solid #e2e8f0;
    border-radius: .95rem;
    padding: .95rem 1.05rem;
    transition: all .2s ease;
}

.agenda-card:hover {
    transform: translateY(-2px);
    border-color: #cbd5e1;
    box-shadow: 0 10px 20px -12px rgba(15,23,42,.12);
}
CSS;

require_once __DIR__ . '/layout_header.php';
?>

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

<div class="row g-3 mb-4 anim-reveal">
    <div class="col-6 col-xl-3">
        <div class="kpi-card">
            <span class="kpi-icon-box bg-dark-subtle text-dark"><i class="bi bi-calendar2-week"></i></span>
            <div>
                <small class="text-muted fw-bold d-block" style="font-size:.68rem;">TOTAL AGENDA</small>
                <div class="h5 fw-bold text-dark mb-0">
                    <?= count($daftarReservasi) ?> <span class="fs-6 fw-normal text-muted">Jadwal</span>
                </div>
            </div>
        </div>
    </div>

    <div class="col-6 col-xl-3">
        <div class="kpi-card">
            <span class="kpi-icon-box bg-success-subtle text-success"><i class="bi bi-calendar2-check"></i></span>
            <div>
                <small class="text-muted fw-bold d-block" style="font-size:.68rem;">DISETUJUI</small>
                <div class="h5 fw-bold text-success mb-0">
                    <?= $resDisetujui ?> <span class="fs-6 fw-normal text-muted">Jadwal</span>
                </div>
            </div>
        </div>
    </div>

    <div class="col-6 col-xl-3">
        <div class="kpi-card">
            <span class="kpi-icon-box bg-warning-subtle text-warning-emphasis"><i class="bi bi-hourglass-split"></i></span>
            <div>
                <small class="text-muted fw-bold d-block" style="font-size:.68rem;">MENUNGGU VERIFIKASI</small>
                <div class="h5 fw-bold text-warning-emphasis mb-0">
                    <?= $resMenunggu ?> <span class="fs-6 fw-normal text-muted">Jadwal</span>
                </div>
            </div>
        </div>
    </div>

    <div class="col-6 col-xl-3">
        <div class="kpi-card">
            <span class="kpi-icon-box bg-secondary-subtle text-secondary"><i class="bi bi-calendar2-x"></i></span>
            <div>
                <small class="text-muted fw-bold d-block" style="font-size:.68rem;">DITOLAK / DIBATALKAN</small>
                <div class="h5 fw-bold text-secondary mb-0">
                    <?= $resLainnya ?> <span class="fs-6 fw-normal text-muted">Jadwal</span>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="row g-4 align-items-start anim-reveal" style="animation-delay:.05s;">

    <div class="col-lg-5">
        <div class="clean-card p-4">
            <h2 class="h6 fw-bold text-dark mb-1">Ajukan Reservasi Laboratorium</h2>
            <small class="text-muted d-block mb-3" style="font-size:.78rem;">
                Sistem otomatis memeriksa bentrok jadwal pada tanggal dan jam yang sama.
            </small>

            <form action="jadwal_reservasi.php" method="POST">
                <input type="hidden" name="aksi" value="ajukan_reservasi">

                <div class="mb-3">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <label for="idLabTujuan" class="form-label fw-semibold small text-dark mb-0">
                            Laboratorium Tujuan
                        </label>
                        <span class="badge bg-success-subtle text-success rounded-pill" id="infoKapasitasLab" style="font-size: 0.7rem;">
                            Kap. -
                        </span>
                    </div>

                    <select name="id_lab" id="idLabTujuan" class="form-select py-2" onchange="sinkronKapasitasLab()" required>
                        <?php foreach ($daftarLab as $lab): ?>
                            <option value="<?= (int) $lab['id'] ?>">
                                <?= htmlspecialchars($lab['nama_lab']) ?>
                                (Kap. <?= (int) $lab['kapasitas'] ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="mb-3">
                    <label for="judulKegiatan" class="form-label fw-semibold small text-dark">
                        Nama Kegiatan / Mata Kuliah
                    </label>

                    <div class="d-flex flex-wrap gap-1.5 mb-2">
                        <button type="button" class="slot-chip" onclick="isiJudulCepat('Praktikum Basis Data')">Praktikum Basis Data</button>
                        <button type="button" class="slot-chip" onclick="isiJudulCepat('Praktikum Pemrograman Web')">Pemrograman Web</button>
                        <button type="button" class="slot-chip" onclick="isiJudulCepat('Bimbingan / Riset Lab')">Riset / Bimbingan</button>
                    </div>

                    <input
                        type="text"
                        name="judul_kegiatan"
                        id="judulKegiatan"
                        class="form-control py-2"
                        placeholder="Contoh: Praktikum Basis Data Lanjut"
                        required
                    >
                </div>

                <div class="mb-3">
                    <label for="jenisKegiatan" class="form-label fw-semibold small text-dark">
                        Jenis Kegiatan
                    </label>

                    <select name="jenis_kegiatan" id="jenisKegiatan" class="form-select py-2" required>
                        <option value="praktikum">Praktikum</option>
                        <option value="kelas">Kelas / Perkuliahan</option>
                        <option value="penelitian">Penelitian</option>
                        <option value="kegiatan">Kegiatan / Workshop</option>
                    </select>
                </div>

                <div class="row g-2 mb-3">
                    <div class="col-sm-6">
                        <label for="tanggalPenggunaan" class="form-label fw-semibold small text-dark">
                            Tanggal Penggunaan
                        </label>

                        <input
                            type="date"
                            name="tanggal_penggunaan"
                            id="tanggalPenggunaan"
                            class="form-control py-2"
                            value="<?= date('Y-m-d') ?>"
                            required
                        >
                    </div>

                    <div class="col-sm-6">
                        <label for="jumlahPeserta" class="form-label fw-semibold small text-dark">
                            Jumlah Peserta
                        </label>

                        <input
                            type="number"
                            name="jumlah_peserta"
                            id="jumlahPeserta"
                            class="form-control py-2"
                            min="1"
                            value="15"
                            oninput="cekPeringatanKapasitas()"
                            required
                        >
                    </div>
                </div>

                <div id="peringatanKapasitas" class="alert alert-warning py-1.5 px-2.5 small rounded-3 d-none mb-2.5" style="font-size: 0.74rem;">
                    <i class="bi bi-exclamation-circle me-1"></i> Jumlah peserta melebihi kapasitas ruangan yang dipilih.
                </div>

                <div class="mb-2">
                    <span class="text-muted fw-semibold d-block mb-1.5" style="font-size: 0.72rem;">Pintasan Slot Jam:</span>
                    <div class="d-flex flex-wrap gap-1.5">
                        <button type="button" class="slot-chip" onclick="setSlotJam('08:00', '09:40')">08:00–09:40</button>
                        <button type="button" class="slot-chip" onclick="setSlotJam('10:00', '11:40')">10:00–11:40</button>
                        <button type="button" class="slot-chip" onclick="setSlotJam('13:00', '14:40')">13:00–14:40</button>
                        <button type="button" class="slot-chip" onclick="setSlotJam('15:00', '16:40')">15:00–16:40</button>
                    </div>
                </div>

                <div class="row g-2 mb-3">
                    <div class="col-sm-6">
                        <label for="jamMulai" class="form-label fw-semibold small text-dark">
                            Jam Mulai
                        </label>

                        <input
                            type="time"
                            name="jam_mulai"
                            id="jamMulai"
                            class="form-control py-2"
                            value="10:30"
                            required
                        >
                    </div>

                    <div class="col-sm-6">
                        <label for="jamSelesai" class="form-label fw-semibold small text-dark">
                            Jam Selesai
                        </label>

                        <input
                            type="time"
                            name="jam_selesai"
                            id="jamSelesai"
                            class="form-control py-2"
                            value="12:00"
                            required
                        >
                    </div>
                </div>

                <div class="applicant-pill mb-3">
                    <i class="bi bi-person-check-fill me-1"></i>
                    Pengaju: <?= htmlspecialchars($namaPengguna) ?>
                    (<?= htmlspecialchars($kelompokPeran === 'pengelola' ? 'Pengelola Lab' : ucfirst($peranAsli)) ?>)
                </div>

                <button type="submit" class="btn btn-emerald-save w-100 py-2 rounded-3">
                    <i class="bi bi-calendar-check me-1"></i>
                    Cek Ketersediaan &amp; Ajukan Reservasi
                </button>
            </form>
        </div>
    </div>

    <div class="col-lg-7">
        <div class="clean-card p-4">

            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                <div>
                    <h2 class="h6 fw-bold text-dark mb-1">
                        Daftar Jadwal &amp; Pengajuan Reservasi
                    </h2>

                    <small class="text-muted" style="font-size:.78rem;">
                        Status persetujuan: Menunggu, Disetujui, Ditolak, atau Dibatalkan
                    </small>
                </div>

                <span class="badge bg-light text-dark border px-3 py-2 rounded-pill fw-semibold">
                    <?= count($daftarReservasi) ?> Agenda
                </span>
            </div>

            <!-- PENCARIAN & FILTER -->
            <div class="row g-2 mb-3">
                <div class="col-sm-5">
                    <input
                        type="text"
                        id="cariAgendaInput"
                        class="form-control form-control-sm rounded-3"
                        placeholder="Cari kegiatan / pengaju..."
                        onkeyup="filterReservasi()"
                    >
                </div>
                <div class="col-sm-4">
                    <select
                        id="filterLabRes"
                        class="form-select form-select-sm rounded-3"
                        onchange="filterReservasi()"
                    >
                        <option value="">Semua Lab</option>
                        <?php foreach ($daftarLab as $lab): ?>
                            <option value="<?= (int) $lab['id'] ?>"><?= htmlspecialchars($lab['kode_lab']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-sm-3">
                    <select
                        id="filterStatusRes"
                        class="form-select form-select-sm rounded-3"
                        onchange="filterReservasi()"
                    >
                        <option value="">Semua Status</option>
                        <option value="menunggu">Menunggu</option>
                        <option value="disetujui">Disetujui</option>
                        <option value="ditolak">Ditolak</option>
                        <option value="dibatalkan">Dibatalkan</option>
                    </select>
                </div>
            </div>

            <div class="d-flex flex-column gap-3" style="max-height:560px; overflow-y:auto;">

                <?php if (empty($daftarReservasi)): ?>
                    <div class="text-center py-5 text-muted small border rounded-3 bg-light bg-opacity-50">
                        <i class="bi bi-calendar-event fs-3 d-block mb-2 opacity-50"></i>
                        Belum ada jadwal atau pengajuan reservasi laboratorium.
                    </div>
                <?php else: ?>

                    <?php foreach ($daftarReservasi as $res): ?>
                        <?php
                        $stRes = $res['status_persetujuan'];

                        $badgeRes = match ($stRes) {
                            'disetujui' => '<span class="badge bg-success-subtle text-success border border-success-subtle rounded-pill px-2 py-1 fw-bold">DISETUJUI</span>',
                            'ditolak' => '<span class="badge bg-danger-subtle text-danger border border-danger-subtle rounded-pill px-2 py-1 fw-bold">DITOLAK</span>',
                            'dibatalkan' => '<span class="badge bg-secondary-subtle text-secondary border border-secondary-subtle rounded-pill px-2 py-1 fw-bold">DIBATALKAN</span>',
                            default => '<span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle rounded-pill px-2 py-1 fw-bold">MENUNGGU</span>',
                        };

                        $bolehBatal = (
                            in_array($stRes, ['menunggu', 'disetujui'], true) &&
                            (
                                $kelompokPeran === 'pengelola' ||
                                (int) $res['id_pengaju'] === $idPengguna
                            )
                        );

                        $searchAgenda = strtolower(
                            $res['judul_kegiatan'] . ' ' .
                            $res['kode_lab'] . ' ' .
                            $res['nama_pengaju'] . ' ' .
                            $res['jenis_kegiatan']
                        );
                        ?>

                        <div
                            class="agenda-card res-item"
                            data-status="<?= htmlspecialchars($stRes) ?>"
                            data-lab="<?= (int) $res['id_lab'] ?>"
                            data-search="<?= htmlspecialchars($searchAgenda) ?>"
                        >
                            <div class="d-flex flex-column flex-sm-row justify-content-between align-items-sm-start gap-3">
                                <div>
                                    <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                                        <span class="badge bg-dark text-white rounded-2 px-2 py-1">
                                            <?= htmlspecialchars($res['kode_lab']) ?>
                                        </span>

                                        <?= $badgeRes ?>

                                        <span class="badge bg-light text-secondary border rounded-pill px-2 py-1">
                                            <?= ucfirst(htmlspecialchars($res['jenis_kegiatan'])) ?>
                                        </span>
                                    </div>

                                    <h3 class="h6 fw-bold text-dark mb-1" style="font-size:.92rem;">
                                        <?= htmlspecialchars($res['judul_kegiatan']) ?>
                                    </h3>

                                    <div class="text-muted mb-1" style="font-size:.78rem;">
                                        <i class="bi bi-calendar3 me-1 text-success"></i>
                                        <?= htmlspecialchars($res['tanggal_penggunaan']) ?>
                                        &bull;
                                        <?= htmlspecialchars($res['mulai']) ?>
                                        &ndash;
                                        <?= htmlspecialchars($res['selesai']) ?> WIB
                                        &bull;
                                        <?= (int) $res['jumlah_peserta'] ?> Peserta
                                    </div>

                                    <div class="text-muted" style="font-size:.74rem;">
                                        Pengaju:
                                        <?= htmlspecialchars($res['nama_pengaju']) ?>
                                        (<?= ucfirst(htmlspecialchars($res['peran_pengaju'])) ?>)
                                    </div>

                                    <?php if (!empty($res['catatan_keputusan'])): ?>
                                        <div class="text-info-emphasis mt-1 bg-info-subtle bg-opacity-50 rounded-2 px-2 py-1" style="font-size:.74rem;">
                                            <i class="bi bi-chat-left-text me-1"></i>
                                            <?= htmlspecialchars($res['catatan_keputusan']) ?>
                                        </div>
                                    <?php endif; ?>
                                </div>

                                <div class="d-flex flex-wrap gap-2 flex-shrink-0">
                                    <?php if ($bolehBatal): ?>
                                        <form
                                            action="jadwal_reservasi.php"
                                            method="POST"
                                            class="d-inline"
                                            onsubmit="return confirm('Batalkan jadwal reservasi ini?');"
                                        >
                                            <input type="hidden" name="aksi" value="ubah_status_reservasi">
                                            <input type="hidden" name="id_reservasi" value="<?= (int) $res['id'] ?>">
                                            <input type="hidden" name="status_baru" value="dibatalkan">

                                            <button type="submit" class="btn btn-light border btn-sm rounded-3 fw-semibold px-3 text-dark">
                                                Batalkan
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </div>

                            <?php if ($kelompokPeran === 'pengelola' && $stRes === 'menunggu'): ?>
                                <form action="jadwal_reservasi.php" method="POST" class="mt-2.5 pt-2 border-top d-flex flex-column flex-sm-row gap-2">
                                    <input type="hidden" name="aksi" value="ubah_status_reservasi">
                                    <input type="hidden" name="id_reservasi" value="<?= (int) $res['id'] ?>">
                                    <input
                                        type="text"
                                        name="catatan_keputusan"
                                        class="form-control form-control-sm"
                                        placeholder="Catatan keputusan (opsional)..."
                                    >
                                    <div class="d-flex gap-1.5 flex-shrink-0">
                                        <button type="submit" name="status_baru" value="disetujui" class="btn btn-success btn-sm rounded-3 fw-semibold px-3">
                                            Setujui
                                        </button>
                                        <button type="submit" name="status_baru" value="ditolak" class="btn btn-outline-danger btn-sm rounded-3 fw-semibold px-3">
                                            Tolak
                                        </button>
                                    </div>
                                </form>
                            <?php endif; ?>
                        </div>

                    <?php endforeach; ?>

                <?php endif; ?>

            </div>
        </div>
    </div>

</div>

<script>
const kapasitasByLab = <?= json_encode($kapasitasByLab, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

function sinkronKapasitasLab() {
    const labId = document.getElementById('idLabTujuan')?.value;
    const badge = document.getElementById('infoKapasitasLab');
    const kap = kapasitasByLab[labId] || '-';
    if (badge) {
        badge.textContent = 'Kap. ' + kap + ' Peserta';
    }
    cekPeringatanKapasitas();
}

function cekPeringatanKapasitas() {
    const labId = document.getElementById('idLabTujuan')?.value;
    const kap = parseInt(kapasitasByLab[labId] || '0', 10);
    const jml = parseInt(document.getElementById('jumlahPeserta')?.value || '0', 10);
    const warn = document.getElementById('peringatanKapasitas');
    if (!warn) return;
    warn.classList.toggle('d-none', !(kap > 0 && jml > kap));
}

function isiJudulCepat(teks) {
    const inp = document.getElementById('judulKegiatan');
    if (!inp) return;
    inp.value = teks;
    inp.focus();
}

function setSlotJam(mulai, selesai) {
    const m = document.getElementById('jamMulai');
    const s = document.getElementById('jamSelesai');
    if (m) m.value = mulai;
    if (s) s.value = selesai;
}

function filterReservasi() {
    const status = (document.getElementById('filterStatusRes')?.value || '').toLowerCase();
    const labId = (document.getElementById('filterLabRes')?.value || '').trim();
    const q = (document.getElementById('cariAgendaInput')?.value || '').toLowerCase().trim();

    document.querySelectorAll('.res-item').forEach((element) => {
        const stItem = (element.getAttribute('data-status') || '').toLowerCase();
        const labItem = (element.getAttribute('data-lab') || '').trim();
        const txtItem = (element.getAttribute('data-search') || '').toLowerCase();

        const cocokStatus = (!status || stItem === status);
        const cocokLab = (!labId || labItem === labId);
        const cocokCari = (!q || txtItem.includes(q));

        element.style.display = (cocokStatus && cocokLab && cocokCari) ? '' : 'none';
    });
}

sinkronKapasitasLab();
</script>

<?php require_once __DIR__ . '/layout_footer.php'; ?>
