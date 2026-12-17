<?php
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/config/koneksi.php';

if (empty($_SESSION['pengguna_id'])) {
    $_SESSION['flash_error'] = 'Silakan login terlebih dahulu untuk mengakses Maintenance Fasilitas.';
    header('Location: login.php');
    exit;
}

$idPengguna = (int) $_SESSION['pengguna_id'];
$peranAsli = $_SESSION['peran'] ?? 'petugas';
$kelompokPeran = in_array($peranAsli, ['admin', 'petugas', 'asisten'], true) ? 'pengelola' : 'pengguna';

function catatLogKerusakan(mysqli $db, int $pelakuId, string $aksi, string $idEntitas, string $ket): void
{
    $stmt = mysqli_prepare($db, "INSERT INTO log_aktivitas (id_pelaku, aksi, nama_entitas, id_entitas, keterangan) VALUES (?, ?, 'laporan_kerusakan', ?, ?)");
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, 'isss', $pelakuId, $aksi, $idEntitas, $ket);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
    }
}

$colsDmg = [];
$qColsDmg = mysqli_query($koneksi, "SHOW COLUMNS FROM laporan_kerusakan");
if ($qColsDmg) {
    while ($cRow = mysqli_fetch_assoc($qColsDmg)) $colsDmg[] = $cRow['Field'];
}

$kolPelaporDmg = 'id_pelapor';
foreach (['id_pelapor', 'id_pengguna', 'id_user', 'id_pemohon'] as $kandidat) {
    if (in_array($kandidat, $colsDmg, true)) {
        $kolPelaporDmg = $kandidat;
        break;
    }
}

$hasIdKomputerDmg = in_array('id_komputer', $colsDmg, true);
$hasFasilitasDmg = in_array('fasilitas', $colsDmg, true);
$kolUrgensiDmg = in_array('tingkat_urgensi', $colsDmg, true) ? 'tingkat_urgensi' : (in_array('urgensi', $colsDmg, true) ? 'urgensi' : '');
$kolDeskripsiDmg = in_array('deskripsi_kendala', $colsDmg, true) ? 'deskripsi_kendala' : (in_array('deskripsi', $colsDmg, true) ? 'deskripsi' : '');
$kolStatusDmg = in_array('status_perbaikan', $colsDmg, true) ? 'status_perbaikan' : (in_array('status_laporan', $colsDmg, true) ? 'status_laporan' : 'status');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['aksi'] ?? '') === 'lapor_kerusakan') {
    $idLabDmg = (int) ($_POST['id_lab'] ?? 0);
    $targetUnitRaw = trim($_POST['target_unit'] ?? '');
    $urgensiRaw = trim($_POST['tingkat_urgensi'] ?? 'sedang');
    $deskripsiKend = trim($_POST['deskripsi_kendala'] ?? '');

    $urgensiDb = match (strtolower($urgensiRaw)) {
        'rendah', 'low' => 'rendah',
        'tinggi', 'high', 'kritis' => 'tinggi',
        default => 'sedang',
    };

    if ($idLabDmg <= 0 || $targetUnitRaw === '' || $deskripsiKend === '') {
        $_SESSION['flash_error'] = 'Laboratorium, unit PC / fasilitas, dan deskripsi kendala wajib diisi.';
        header('Location: kerusakan.php');
        exit;
    }

    $idKomputerVal = null;
    $fasilitasVal = null;
    $labelTarget = $targetUnitRaw;

    if (str_starts_with($targetUnitRaw, 'pc:')) {
        $idPcCandidate = (int) substr($targetUnitRaw, 3);
        $stmtPc = mysqli_prepare($koneksi, "SELECT id, kode_pc, status_pc FROM komputer WHERE id = ? AND id_lab = ? LIMIT 1");
        mysqli_stmt_bind_param($stmtPc, 'ii', $idPcCandidate, $idLabDmg);
        mysqli_stmt_execute($stmtPc);
        $pcFound = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtPc));
        mysqli_stmt_close($stmtPc);

        if ($pcFound) {
            $idKomputerVal = (int) $pcFound['id'];
            $labelTarget = $pcFound['kode_pc'];
            if ($hasFasilitasDmg) $fasilitasVal = $pcFound['kode_pc'];
        }
    } elseif (str_starts_with($targetUnitRaw, 'fas:')) {
        $fasilitasVal = trim(substr($targetUnitRaw, 4));
        $labelTarget = $fasilitasVal;
    } else {
        $fasilitasVal = $targetUnitRaw;
    }

    $insertCols = ['id_lab', $kolPelaporDmg];
    $insertTypes = 'ii';
    $insertParams = [$idLabDmg, $idPengguna];

    if ($hasIdKomputerDmg) {
        $insertCols[] = 'id_komputer';
        $insertTypes .= 'i';
        $insertParams[] = $idKomputerVal;
    }
    if ($hasFasilitasDmg) {
        $insertCols[] = 'fasilitas';
        $insertTypes .= 's';
        $insertParams[] = $fasilitasVal;
    }
    if ($kolUrgensiDmg !== '') {
        $insertCols[] = $kolUrgensiDmg;
        $insertTypes .= 's';
        $insertParams[] = $urgensiDb;
    }
    if ($kolDeskripsiDmg !== '') {
        $insertCols[] = $kolDeskripsiDmg;
        $insertTypes .= 's';
        $insertParams[] = $deskripsiKend;
    }
    if (in_array($kolStatusDmg, $colsDmg, true)) {
        $insertCols[] = $kolStatusDmg;
        $insertTypes .= 's';
        $insertParams[] = 'dilaporkan';
    }

    $placeholders = implode(', ', array_fill(0, count($insertCols), '?'));
    $sqlInsDmg = 'INSERT INTO laporan_kerusakan (' . implode(', ', $insertCols) . ') VALUES (' . $placeholders . ')';
    $stmtInsDmg = mysqli_prepare($koneksi, $sqlInsDmg);

    if ($stmtInsDmg) {
        mysqli_stmt_bind_param($stmtInsDmg, $insertTypes, ...$insertParams);
        $okDmg = mysqli_stmt_execute($stmtInsDmg);
        $idDmgBaru = mysqli_insert_id($koneksi);
        mysqli_stmt_close($stmtInsDmg);
    } else {
        $okDmg = false;
        $idDmgBaru = 0;
    }

    if ($okDmg) {
        if ($idKomputerVal !== null) {
            $stmtSesiPc = mysqli_prepare($koneksi, "SELECT COUNT(*) AS jml FROM absensi WHERE id_komputer = ? AND status_sesi = 'aktif'");
            mysqli_stmt_bind_param($stmtSesiPc, 'i', $idKomputerVal);
            mysqli_stmt_execute($stmtSesiPc);
            $sesiPcAktif = (int) (mysqli_fetch_assoc(mysqli_stmt_get_result($stmtSesiPc))['jml'] ?? 0);
            mysqli_stmt_close($stmtSesiPc);

            if ($sesiPcAktif === 0) {
                $stmtUpdPc = mysqli_prepare($koneksi, "UPDATE komputer SET status_pc = 'perbaikan' WHERE id = ?");
                mysqli_stmt_bind_param($stmtUpdPc, 'i', $idKomputerVal);
                mysqli_stmt_execute($stmtUpdPc);
                mysqli_stmt_close($stmtUpdPc);
            }
        }

        catatLogKerusakan($koneksi, $idPengguna, 'LAPOR_KERUSAKAN', (string) $idDmgBaru, 'Laporan kerusakan #' . $idDmgBaru . ' pada ' . $labelTarget . ' (urgensi: ' . $urgensiDb . ')');
        $_SESSION['flash_success'] = 'Laporan kerusakan untuk ' . $labelTarget . ' berhasil dikirim.' . ($idKomputerVal !== null ? ' Status PC otomatis ditandai Dalam Perbaikan.' : '');
    } else {
        $_SESSION['flash_error'] = 'Gagal mengirim laporan kerusakan: ' . mysqli_error($koneksi);
    }

    header('Location: kerusakan.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['aksi'] ?? '') === 'ubah_status_perbaikan') {
    if ($kelompokPeran !== 'pengelola') {
        $_SESSION['flash_error'] = 'Hanya Pengelola Lab yang dapat mengubah status tiket perbaikan.';
        header('Location: kerusakan.php');
        exit;
    }

    $idDmgTarget = (int) ($_POST['id_laporan'] ?? 0);
    $statusBaru = $_POST['status_baru'] ?? '';
    $statusValid = ['dilaporkan', 'diproses', 'selesai'];

    if ($idDmgTarget <= 0 || !in_array($statusBaru, $statusValid, true)) {
        $_SESSION['flash_error'] = 'Data tiket atau status perbaikan tidak valid.';
        header('Location: kerusakan.php');
        exit;
    }

    $selectIdPc = $hasIdKomputerDmg ? ', id_komputer' : '';
    $stmtGetDmg = mysqli_prepare($koneksi, "SELECT id{$selectIdPc} FROM laporan_kerusakan WHERE id = ? LIMIT 1");
    mysqli_stmt_bind_param($stmtGetDmg, 'i', $idDmgTarget);
    mysqli_stmt_execute($stmtGetDmg);
    $dmgRow = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtGetDmg));
    mysqli_stmt_close($stmtGetDmg);

    if (!$dmgRow) {
        $_SESSION['flash_error'] = 'Tiket laporan kerusakan tidak ditemukan.';
        header('Location: kerusakan.php');
        exit;
    }

    $stmtUpdDmg = mysqli_prepare($koneksi, "UPDATE laporan_kerusakan SET {$kolStatusDmg} = ? WHERE id = ?");
    mysqli_stmt_bind_param($stmtUpdDmg, 'si', $statusBaru, $idDmgTarget);

    if (mysqli_stmt_execute($stmtUpdDmg)) {
        $idPcTerkait = !empty($dmgRow['id_komputer']) ? (int) $dmgRow['id_komputer'] : 0;
        if ($idPcTerkait > 0) {
            if ($statusBaru === 'selesai') {
                $stmtSisaDmg = mysqli_prepare($koneksi, "SELECT COUNT(*) AS jml FROM laporan_kerusakan WHERE id_komputer = ? AND {$kolStatusDmg} != 'selesai'");
                mysqli_stmt_bind_param($stmtSisaDmg, 'i', $idPcTerkait);
                mysqli_stmt_execute($stmtSisaDmg);
                $sisaDmg = (int) (mysqli_fetch_assoc(mysqli_stmt_get_result($stmtSisaDmg))['jml'] ?? 0);
                mysqli_stmt_close($stmtSisaDmg);

                if ($sisaDmg === 0) {
                    $stmtRestorePc = mysqli_prepare($koneksi, "UPDATE komputer SET status_pc = 'tersedia' WHERE id = ? AND status_pc = 'perbaikan'");
                    mysqli_stmt_bind_param($stmtRestorePc, 'i', $idPcTerkait);
                    mysqli_stmt_execute($stmtRestorePc);
                    mysqli_stmt_close($stmtRestorePc);
                }
            } elseif ($statusBaru === 'diproses') {
                $stmtSetProc = mysqli_prepare($koneksi, "UPDATE komputer SET status_pc = 'perbaikan' WHERE id = ? AND status_pc != 'rusak'");
                mysqli_stmt_bind_param($stmtSetProc, 'i', $idPcTerkait);
                mysqli_stmt_execute($stmtSetProc);
                mysqli_stmt_close($stmtSetProc);
            }
        }

        catatLogKerusakan($koneksi, $idPengguna, 'UPDATE_PERBAIKAN_' . strtoupper($statusBaru), (string) $idDmgTarget, 'Tiket kerusakan #' . $idDmgTarget . ' diubah menjadi ' . $statusBaru);
        $_SESSION['flash_success'] = 'Status tiket #' . $idDmgTarget . ' diperbarui menjadi ' . strtoupper($statusBaru) . '.';
    } else {
        $_SESSION['flash_error'] = 'Gagal memperbarui status tiket perbaikan.';
    }
    mysqli_stmt_close($stmtUpdDmg);

    header('Location: kerusakan.php');
    exit;
}

$flashSukses = $_SESSION['flash_success'] ?? '';
$flashError = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

$qLab = mysqli_query($koneksi, "SELECT id, kode_lab, nama_lab FROM laboratorium ORDER BY id ASC");
$daftarLab = [];
if ($qLab) {
    while ($row = mysqli_fetch_assoc($qLab)) $daftarLab[] = $row;
}

$qPcAll = mysqli_query($koneksi, "SELECT id, id_lab, kode_pc FROM komputer ORDER BY id_lab ASC, kode_pc ASC, id ASC");
$pcByLab = [];
if ($qPcAll) {
    while ($pcRow = mysqli_fetch_assoc($qPcAll)) {
        $pcByLab[(int) $pcRow['id_lab']][] = ['id' => (int) $pcRow['id'], 'kode_pc' => $pcRow['kode_pc']];
    }
}

$selIdPc = $hasIdKomputerDmg ? 'lk.id_komputer' : 'NULL AS id_komputer';
$selFas = $hasFasilitasDmg ? 'lk.fasilitas' : 'NULL AS fasilitas';
$selUrg = $kolUrgensiDmg !== '' ? "lk.{$kolUrgensiDmg} AS urgensi_val" : "'sedang' AS urgensi_val";
$selDesc = $kolDeskripsiDmg !== '' ? "lk.{$kolDeskripsiDmg} AS deskripsi_val" : "'' AS deskripsi_val";
$selStat = "lk.{$kolStatusDmg} AS status_val";
$selWaktu = in_array('dibuat_pada', $colsDmg, true) ? "DATE_FORMAT(lk.dibuat_pada, '%Y-%m-%d %H:%i') AS waktu_lapor" : "DATE_FORMAT(NOW(), '%Y-%m-%d %H:%i') AS waktu_lapor";
$orderByDmg = in_array('dibuat_pada', $colsDmg, true) ? 'lk.dibuat_pada DESC, lk.id DESC' : 'lk.id DESC';

$sqlListDmg = "
    SELECT lk.id, lk.id_lab, {$selIdPc}, {$selFas}, {$selUrg}, {$selDesc}, {$selStat}, {$selWaktu},
        l.kode_lab, l.nama_lab, k.kode_pc, p.nama_lengkap AS nama_pelapor
    FROM laporan_kerusakan lk
    JOIN laboratorium l ON lk.id_lab = l.id
    LEFT JOIN komputer k ON lk.id_komputer = k.id
    JOIN pengguna p ON lk.{$kolPelaporDmg} = p.id
    ORDER BY {$orderByDmg}
";
$resListDmg = mysqli_query($koneksi, $sqlListDmg);
$daftarLaporan = [];
$statDilaporkan = 0;
$statDiproses = 0;
$statSelesai = 0;
if ($resListDmg) {
    while ($rDmg = mysqli_fetch_assoc($resListDmg)) {
        $stVal = strtolower(trim((string) $rDmg['status_val']));
        if ($stVal === 'diproses') $statDiproses++;
        elseif ($stVal === 'selesai') $statSelesai++;
        else $statDilaporkan++;
        $daftarLaporan[] = $rDmg;
    }
}

$jmlPendingDmg = $statDilaporkan + $statDiproses;

$pageTitle = 'Maintenance Fasilitas';
$pageHeading = 'Maintenance Fasilitas';
$pageSubtitle = 'Pelaporan kendala perangkat keras dan pelacakan status perbaikan oleh laboran';
$activeNav = 'kerusakan.php';
$extraStyles = <<<'CSS'
.ambient-bg { position: fixed; inset: 0; z-index: -1; pointer-events: none; background: linear-gradient(160deg, #f2f7f4 0%, #f7f9f8 55%, #eef4f6 100%); }
@keyframes cardReveal { from { opacity: 0; transform: translateY(12px); } to { opacity: 1; transform: translateY(0); } }
@keyframes livePulse { 0% { box-shadow: 0 0 0 0 rgba(16,185,129,.45); } 70% { box-shadow: 0 0 0 7px rgba(16,185,129,0); } 100% { box-shadow: 0 0 0 0 rgba(16,185,129,0); } }
@keyframes floatGentle { 0%, 100% { transform: translateY(0); } 50% { transform: translateY(-4px); } }
@keyframes spinSlow { from { transform: rotate(0); } to { transform: rotate(360deg); } }
.anim-reveal { animation: cardReveal .45s cubic-bezier(.22,1,.36,1) both; }
.live-dot { width: 8px; height: 8px; border-radius: 50%; background: #10b981; display: inline-block; animation: livePulse 2s infinite; }
.float-slow { animation: floatGentle 4.2s ease-in-out infinite; }
.gear-spin-hover:hover i { display: inline-block; animation: spinSlow 2.6s linear infinite; }
.clean-card { background: #fff; border: 1px solid #e2e8f0; border-radius: 1.1rem; box-shadow: 0 6px 20px -12px rgba(15,23,42,.08); }
.kpi-mini { background: #fff; border: 1px solid #e2e8f0; border-radius: .95rem; padding: .85rem 1rem; }
.form-control, .form-select { border-color: #dbe3e0; border-radius: .65rem; font-size: .86rem; }
.form-control:focus, .form-select:focus { border-color: #059669; box-shadow: 0 0 0 .2rem rgba(5,150,105,.14); }
.btn-crimson-report { background: #e11d48; border: 0; color: #fff; font-weight: 700; font-size: .88rem; border-radius: .7rem; padding: .68rem 1rem; transition: all .2s ease; }
.btn-crimson-report:hover { background: #be123c; color: #fff; transform: translateY(-1px); box-shadow: 0 10px 18px -6px rgba(225,29,72,.42); }
.ticket-card { background: #fff; border: 1px solid #e2e8f0; border-radius: .95rem; padding: 1rem 1.1rem; transition: all .2s ease; }
.ticket-card:hover { transform: translateY(-2px); border-color: #cbd5e1; box-shadow: 0 10px 20px -12px rgba(15,23,42,.12); }
CSS;

require_once __DIR__ . '/layout_header.php';
?>

<div class="ambient-bg"></div>

<?php if ($flashSukses !== ''): ?>
    <div class="alert alert-success alert-dismissible fade show rounded-3 anim-reveal mb-3" role="alert"><i class="bi bi-check-circle-fill me-1"></i> <?= htmlspecialchars($flashSukses) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
<?php endif; ?>
<?php if ($flashError !== ''): ?>
    <div class="alert alert-danger alert-dismissible fade show rounded-3 anim-reveal mb-3" role="alert"><i class="bi bi-exclamation-triangle-fill me-1"></i> <?= htmlspecialchars($flashError) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
<?php endif; ?>

<div class="row g-3 mb-4 anim-reveal">
    <div class="col-4"><div class="kpi-mini"><small class="text-muted fw-bold d-block" style="font-size:.68rem;">DILAPORKAN</small><span class="h5 fw-bold text-danger mb-0"><?= $statDilaporkan ?></span></div></div>
    <div class="col-4"><div class="kpi-mini"><small class="text-muted fw-bold d-block" style="font-size:.68rem;">DIPROSES</small><span class="h5 fw-bold text-warning-emphasis mb-0"><?= $statDiproses ?></span></div></div>
    <div class="col-4"><div class="kpi-mini"><small class="text-muted fw-bold d-block" style="font-size:.68rem;">SELESAI</small><span class="h5 fw-bold text-success mb-0"><?= $statSelesai ?></span></div></div>
</div>

<div class="row g-4 align-items-start anim-reveal">
    <div class="col-lg-5">
        <div class="clean-card p-4">
            <h2 class="h6 fw-bold text-dark mb-1">Laporkan Kerusakan Komputer / Fasilitas</h2>
            <small class="text-muted d-block mb-3" style="font-size:.78rem;">PC yang dilaporkan otomatis ditandai &ldquo;Dalam Perbaikan&rdquo; agar tidak dipilih pengguna lain</small>
            <form action="kerusakan.php" method="POST">
                <input type="hidden" name="aksi" value="lapor_kerusakan">
                <div class="mb-3">
                    <label for="selectLabKerusakan" class="form-label fw-semibold small text-dark">Laboratorium</label>
                    <select name="id_lab" id="selectLabKerusakan" class="form-select py-2" onchange="muatUnitLab()" required>
                        <?php foreach ($daftarLab as $lab): ?>
                            <option value="<?= (int) $lab['id'] ?>"><?= htmlspecialchars($lab['nama_lab']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="row g-2 mb-3">
                    <div class="col-sm-6">
                        <label for="selectUnitKerusakan" class="form-label fw-semibold small text-dark">Unit PC / Fasilitas</label>
                        <select name="target_unit" id="selectUnitKerusakan" class="form-select py-2" required></select>
                    </div>
                    <div class="col-sm-6">
                        <label for="selectUrgensi" class="form-label fw-semibold small text-dark">Tingkat Urgensi</label>
                        <select name="tingkat_urgensi" id="selectUrgensi" class="form-select py-2" required>
                            <option value="rendah">Rendah (Minor)</option>
                            <option value="sedang" selected>Sedang (Mengganggu)</option>
                            <option value="tinggi">Tinggi (Kritis / Mati)</option>
                        </select>
                    </div>
                </div>
                <div class="mb-3">
                    <label for="deskripsiKendala" class="form-label fw-semibold small text-dark">Deskripsi Kendala</label>
                    <textarea name="deskripsi_kendala" id="deskripsiKendala" rows="3" class="form-control" placeholder="Jelaskan kendala perangkat keras, jaringan, atau software..." required></textarea>
                </div>
                <button type="submit" class="btn btn-crimson-report w-100 rounded-3"><i class="bi bi-exclamation-circle me-1"></i> Kirim Laporan Kerusakan</button>
            </form>
        </div>
    </div>

    <div class="col-lg-7">
        <div class="clean-card p-4">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                <div>
                    <h2 class="h6 fw-bold text-dark mb-0">Daftar Tiket Pemeliharaan &amp; Perbaikan</h2>
                    <small class="text-muted" style="font-size:.78rem;">Pelacakan status oleh Petugas Lab / Asisten Lab</small>
                </div>
                <div class="d-flex align-items-center gap-2">
                    <select id="filterStatusTiket" class="form-select form-select-sm rounded-3" style="width:auto;" onchange="filterTiket()">
                        <option value="">Semua Status</option>
                        <option value="dilaporkan">Dilaporkan</option>
                        <option value="diproses">Diproses</option>
                        <option value="selesai">Selesai</option>
                    </select>
                    <span class="badge bg-light text-dark border px-3 py-2 rounded-pill fw-semibold" style="font-size:.76rem;"><?= count($daftarLaporan) ?> Laporan</span>
                </div>
            </div>

            <div class="d-flex flex-column gap-3" style="max-height:580px;overflow-y:auto;">
                <?php if (empty($daftarLaporan)): ?>
                    <div class="text-center py-5 text-muted small border rounded-3 bg-light bg-opacity-50"><i class="bi bi-tools fs-3 d-block mb-2 opacity-50"></i>Belum ada tiket laporan kerusakan fasilitas.</div>
                <?php else: ?>
                    <?php foreach ($daftarLaporan as $lap): ?>
                        <?php
                        $stLap = strtolower(trim((string) $lap['status_val']));
                        $badgeLap = match ($stLap) {
                            'diproses' => '<span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle rounded-pill px-2 py-1 fw-bold" style="font-size:.68rem;">DIPROSES</span>',
                            'selesai' => '<span class="badge bg-success-subtle text-success border border-success-subtle rounded-pill px-2 py-1 fw-bold" style="font-size:.68rem;">SELESAI</span>',
                            default => '<span class="badge bg-danger-subtle text-danger border border-danger-subtle rounded-pill px-2 py-1 fw-bold" style="font-size:.68rem;">DILAPORKAN</span>',
                        };
                        $urgLabel = match (strtolower(trim((string) $lap['urgensi_val']))) {
                            'rendah', 'low' => 'Rendah',
                            'tinggi', 'high', 'kritis' => 'Tinggi',
                            default => 'Sedang',
                        };
                        $unitText = !empty($lap['kode_pc']) ? $lap['kode_pc'] : (!empty($lap['fasilitas']) ? $lap['fasilitas'] : 'Fasilitas Lab');
                        ?>
                        <div class="ticket-card tiket-item d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-3" data-status="<?= htmlspecialchars($stLap) ?>">
                            <div>
                                <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                                    <span class="badge bg-dark text-white rounded-2 px-2 py-1" style="font-size:.7rem;"><?= htmlspecialchars($lap['kode_lab']) ?> &bull; <?= htmlspecialchars($unitText) ?></span>
                                    <?= $badgeLap ?>
                                    <span class="text-muted fw-semibold" style="font-size:.74rem;">Urgensi: <?= htmlspecialchars($urgLabel) ?></span>
                                </div>
                                <div class="fw-semibold text-dark mb-1" style="font-size:.88rem;"><?= htmlspecialchars($lap['deskripsi_val']) ?></div>
                                <div class="text-muted" style="font-size:.74rem;">Pelapor: <?= htmlspecialchars($lap['nama_pelapor']) ?> &bull; <?= htmlspecialchars($lap['waktu_lapor']) ?></div>
                            </div>
                            <?php if ($kelompokPeran === 'pengelola' && $stLap !== 'selesai'): ?>
                                <div class="d-flex flex-wrap gap-2 flex-shrink-0">
                                    <?php if ($stLap === 'dilaporkan'): ?>
                                        <form action="kerusakan.php" method="POST" class="d-inline">
                                            <input type="hidden" name="aksi" value="ubah_status_perbaikan">
                                            <input type="hidden" name="id_laporan" value="<?= (int) $lap['id'] ?>">
                                            <input type="hidden" name="status_baru" value="diproses">
                                            <button type="submit" class="btn btn-warning text-dark btn-sm rounded-3 fw-bold px-3">Proses Perbaikan</button>
                                        </form>
                                    <?php endif; ?>
                                    <form action="kerusakan.php" method="POST" class="d-inline">
                                        <input type="hidden" name="aksi" value="ubah_status_perbaikan">
                                        <input type="hidden" name="id_laporan" value="<?= (int) $lap['id'] ?>">
                                        <input type="hidden" name="status_baru" value="selesai">
                                        <button type="submit" class="btn btn-success btn-sm rounded-3 fw-bold px-3">Tandai Selesai</button>
                                    </form>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<script>
const dataPcPerLab = <?= json_encode($pcByLab, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
function muatUnitLab() {
    const labSelect = document.getElementById('selectLabKerusakan');
    const unitSelect = document.getElementById('selectUnitKerusakan');
    if (!labSelect || !unitSelect) return;
    unitSelect.innerHTML = '';
    (dataPcPerLab[labSelect.value] || []).forEach((pc) => {
        const opt = document.createElement('option');
        opt.value = 'pc:' + pc.id;
        opt.textContent = pc.kode_pc;
        unitSelect.appendChild(opt);
    });
    ['Proyektor / LCD Utama', 'AC Ruangan Lab', 'Switch / Jaringan Lab', 'Meja & Kursi Praktikum'].forEach((fas) => {
        const opt = document.createElement('option');
        opt.value = 'fas:' + fas;
        opt.textContent = fas;
        unitSelect.appendChild(opt);
    });
}
function filterTiket() {
    const st = (document.getElementById('filterStatusTiket')?.value || '').toLowerCase();
    document.querySelectorAll('.tiket-item').forEach((el) => {
        el.style.display = (!st || el.getAttribute('data-status') === st) ? '' : 'none';
    });
}
muatUnitLab();
</script>

<?php require_once __DIR__ . '/layout_footer.php'; ?>