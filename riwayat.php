<?php
session_start();
require_once __DIR__ . '/config/koneksi.php';

if (empty($_SESSION['pengguna_id'])) {
    $_SESSION['flash_error'] = 'Silakan login terlebih dahulu untuk mengakses Riwayat & Laporan.';
    header('Location: login.php');
    exit;
}

$idPengguna = (int) $_SESSION['pengguna_id'];
$nomorIndukPengguna = $_SESSION['nomor_induk'] ?? '-';
$namaPengguna = $_SESSION['nama_lengkap'] ?? 'Pengguna Lab';
$peranAsli = $_SESSION['peran'] ?? 'mahasiswa';

$kelompokPeran = in_array($peranAsli, ['admin', 'petugas', 'asisten'], true) ? 'pengelola' : 'pengguna';
$labelKelompokPeran = $kelompokPeran === 'pengelola' ? 'Pengelola Lab (Admin / Petugas / Asisten)' : 'Pengguna Lab (Dosen / Mahasiswa)';
$inisialPengguna = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $namaPengguna), 0, 2) ?: 'US');

// Deteksi kolom metode absensi
$kolomMetodeSql = "'QR Code'";
$qColsAbs = mysqli_query($koneksi, "SHOW COLUMNS FROM absensi");
if ($qColsAbs) {
    $colsAbs = [];
    while ($c = mysqli_fetch_assoc($qColsAbs)) {
        $colsAbs[] = $c['Field'];
    }
    foreach (['metode_absensi', 'metode', 'sumber_absensi', 'tipe_absensi'] as $kandidat) {
        if (in_array($kandidat, $colsAbs, true)) {
            $kolomMetodeSql = "COALESCE(NULLIF(a.{$kandidat}, ''), 'QR Code')";
            break;
        }
    }
}

// Ambil daftar laboratorium
$qLab = mysqli_query($koneksi, "SELECT id, kode_lab, nama_lab FROM laboratorium ORDER BY id ASC");
$daftarLab = [];
if ($qLab) {
    while ($row = mysqli_fetch_assoc($qLab)) {
        $daftarLab[] = $row;
    }
}

// Filter pencarian
$searchQuery = trim($_GET['q'] ?? '');
$labFilterId = isset($_GET['lab']) ? (int) $_GET['lab'] : 0;
$whereClauses = [];
$params = [];
$types = '';

if ($labFilterId > 0) {
    $whereClauses[] = 'a.id_lab = ?';
    $params[] = $labFilterId;
    $types .= 'i';
}

if ($searchQuery !== '') {
    $whereClauses[] = "(p.nama_lengkap LIKE ? OR p.nomor_induk LIKE ? OR a.keperluan LIKE ? OR l.nama_lab LIKE ? OR l.kode_lab LIKE ? OR COALESCE(k.kode_pc, '') LIKE ?)";
    $like = '%' . $searchQuery . '%';
    array_push($params, $like, $like, $like, $like, $like, $like);
    $types .= 'ssssss';
}

// Query riwayat penggunaan laboratorium
$sqlRiwayat = "
    SELECT
        a.id,
        DATE(a.waktu_masuk) AS tanggal_pakai,
        p.nama_lengkap,
        p.nomor_induk,
        l.kode_lab,
        l.nama_lab,
        k.kode_pc,
        a.keperluan,
        DATE_FORMAT(a.waktu_masuk, '%H:%i') AS jam_masuk,
        CASE WHEN a.waktu_keluar IS NOT NULL THEN DATE_FORMAT(a.waktu_keluar, '%H:%i') ELSE NULL END AS jam_keluar,
        a.status_sesi,
        CASE
            WHEN a.waktu_keluar IS NOT NULL THEN GREATEST(1, TIMESTAMPDIFF(MINUTE, a.waktu_masuk, a.waktu_keluar))
            ELSE GREATEST(1, TIMESTAMPDIFF(MINUTE, a.waktu_masuk, NOW()))
        END AS durasi_menit,
        {$kolomMetodeSql} AS metode_label
    FROM absensi a
    JOIN pengguna p ON a.id_pengguna = p.id
    JOIN laboratorium l ON a.id_lab = l.id
    LEFT JOIN komputer k ON a.id_komputer = k.id
";

if (!empty($whereClauses)) {
    $sqlRiwayat .= ' WHERE ' . implode(' AND ', $whereClauses);
}
$sqlRiwayat .= ' ORDER BY a.waktu_masuk DESC, a.id DESC';

$stmtRw = mysqli_prepare($koneksi, $sqlRiwayat);
if (!$stmtRw) {
    die('Gagal menyiapkan query riwayat: ' . mysqli_error($koneksi));
}
if (!empty($params)) {
    mysqli_stmt_bind_param($stmtRw, $types, ...$params);
}
mysqli_stmt_execute($stmtRw);
$resRw = mysqli_stmt_get_result($stmtRw);

$daftarRiwayat = [];
while ($row = mysqli_fetch_assoc($resRw)) {
    $metodeRaw = strtolower(trim((string) $row['metode_label']));
    if (in_array($metodeRaw, ['manual', 'form manual', 'form_manual'], true)) {
        $row['metode_tampil'] = 'Form Manual';
    } elseif (in_array($metodeRaw, ['qr', 'qr_code', 'qr code', 'qrcode'], true)) {
        $row['metode_tampil'] = 'QR Code';
    } else {
        $row['metode_tampil'] = ucwords(str_replace('_', ' ', $row['metode_label']));
    }
    $daftarRiwayat[] = $row;
}
mysqli_stmt_close($stmtRw);

// Export CSV
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="riwayat_penggunaan_lab_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, ['Tanggal', 'Nama Pengguna', 'Nomor Induk', 'Laboratorium', 'Kode PC', 'Keperluan', 'Waktu Masuk', 'Waktu Keluar', 'Durasi (Menit)', 'Metode']);

    foreach ($daftarRiwayat as $r) {
        fputcsv($out, [
            $r['tanggal_pakai'],
            $r['nama_lengkap'],
            $r['nomor_induk'],
            $r['nama_lab'],
            $r['kode_pc'] ?: '-',
            $r['keperluan'] ?: '-',
            $r['jam_masuk'] . ' WIB',
            $r['jam_keluar'] ? ($r['jam_keluar'] . ' WIB') : 'Aktif',
            (int) $r['durasi_menit'],
            $r['metode_tampil']
        ]);
    }
    fclose($out);
    exit;
}

// URL export
$exportParams = [];
if ($searchQuery !== '') $exportParams['q'] = $searchQuery;
if ($labFilterId > 0) $exportParams['lab'] = $labFilterId;
$exportParams['export'] = 'csv';
$exportCsvUrl = 'riwayat.php?' . http_build_query($exportParams);

// Pengaturan layout
$pageTitle = 'Riwayat & Laporan — SIM-LAB TI UNWAHAS';
$pageHeading = 'Riwayat & Laporan';
$pageSubtitle = 'Rekap aktivitas penggunaan laboratorium dan ekspor laporan administrasi';
$activeNav = 'riwayat.php';

$extraStyles = <<<'CSS'
@keyframes cardReveal {
    from { opacity: 0; transform: translateY(12px); }
    to { opacity: 1; transform: translateY(0); }
}
@keyframes livePulse {
    0% { box-shadow: 0 0 0 0 rgba(16, 185, 129, 0.45); }
    70% { box-shadow: 0 0 0 7px rgba(16, 185, 129, 0); }
    100% { box-shadow: 0 0 0 0 rgba(16, 185, 129, 0); }
}
.anim-reveal { animation: cardReveal 0.45s cubic-bezier(0.22, 1, 0.36, 1) both; }
.live-dot {
    width: 8px;
    height: 8px;
    border-radius: 50%;
    background: #10b981;
    display: inline-block;
    animation: livePulse 2s infinite;
}
.clean-card {
    background: #ffffff;
    border: 1px solid #e2e8f0;
    border-radius: 1.1rem;
    box-shadow: 0 6px 20px -12px rgba(15, 23, 42, 0.08);
}
.search-input-wrap { position: relative; }
.search-input-wrap i {
    position: absolute;
    left: 0.85rem;
    top: 50%;
    transform: translateY(-50%);
    color: #94a3b8;
    font-size: 0.88rem;
    pointer-events: none;
}
.search-input-wrap .form-control {
    padding-left: 2.3rem;
    border-radius: 0.65rem;
    border-color: #dbe3e0;
    font-size: 0.85rem;
}
.filter-select {
    border-radius: 0.65rem;
    border-color: #dbe3e0;
    font-size: 0.85rem;
}
.form-control:focus, .filter-select:focus {
    border-color: #059669;
    box-shadow: 0 0 0 0.2rem rgba(5, 150, 105, 0.14);
}
.btn-emerald-export {
    background: linear-gradient(90deg, #059669 0%, #0f766e 100%);
    border: 0;
    color: #ffffff;
    font-weight: 600;
    font-size: 0.83rem;
    border-radius: 0.65rem;
    padding: 0.52rem 0.95rem;
    transition: transform 0.2s ease, box-shadow 0.2s ease;
}
.btn-emerald-export:hover {
    color: #ffffff;
    transform: translateY(-1px);
    box-shadow: 0 8px 16px -6px rgba(5, 150, 105, 0.42);
}
.btn-print-pdf {
    background: #ffffff;
    border: 1px solid #cbd5e1;
    color: #1e293b;
    font-weight: 600;
    font-size: 0.83rem;
    border-radius: 0.65rem;
    padding: 0.52rem 0.95rem;
    transition: background-color 0.2s ease, transform 0.2s ease;
}
.btn-print-pdf:hover { background: #f8fafc; transform: translateY(-1px); }
.riwayat-table thead th {
    font-size: 0.7rem;
    font-weight: 700;
    letter-spacing: 0.04em;
    text-transform: uppercase;
    color: #64748b;
    border-bottom: 1px solid #e2e8f0;
    padding: 0.85rem 0.9rem;
    white-space: nowrap;
}
.riwayat-table tbody td {
    padding: 0.95rem 0.9rem;
    vertical-align: middle;
    border-bottom: 1px solid #f1f5f9;
    font-size: 0.84rem;
}
.riwayat-table tbody tr:hover { background-color: #f9fbfa; }
.pc-chip {
    background: #f1f5f9;
    color: #0f172a;
    border: 1px solid #e2e8f0;
    font-weight: 700;
    font-size: 0.72rem;
    padding: 0.18rem 0.48rem;
    border-radius: 0.4rem;
}
.duration-pill {
    background: #ecfdf5;
    color: #047857;
    border: 1px solid #a7f3d0;
    font-weight: 700;
    font-size: 0.74rem;
    padding: 0.25rem 0.65rem;
    border-radius: 999px;
    white-space: nowrap;
}
@media print {
    .sidebar-wrapper, .topbar, .no-print, .ambient-bg { display: none !important; }
    .main-wrapper { margin-left: 0 !important; }
    body { background: #ffffff !important; }
    .clean-card { box-shadow: none !important; border: 1px solid #cbd5e1 !important; }
}
CSS;

require_once __DIR__ . '/layout_header.php';
?>

<section class="clean-card p-3 p-md-4 anim-reveal">
    <form method="GET" action="riwayat.php" id="formFilterRiwayat" class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-4 no-print">
        <div class="d-flex flex-wrap align-items-center gap-2 flex-grow-1">
            <div class="search-input-wrap" style="min-width: 240px; flex: 1 1 250px; max-width: 340px;">
                <i class="bi bi-search"></i>
                <input type="text" name="q" value="<?= htmlspecialchars($searchQuery) ?>" class="form-control py-2" placeholder="Cari nama, NIM, atau keperluan...">
            </div>
            <select name="lab" class="form-select filter-select py-2" style="width: auto; min-width: 190px;" onchange="document.getElementById('formFilterRiwayat').submit()">
                <option value="0">Semua Laboratorium</option>
                <?php foreach ($daftarLab as $lab): ?>
                    <option value="<?= (int) $lab['id'] ?>" <?= $labFilterId === (int) $lab['id'] ? 'selected' : '' ?>><?= htmlspecialchars($lab['nama_lab']) ?></option>
                <?php endforeach; ?>
            </select>
            <?php if ($searchQuery !== '' || $labFilterId > 0): ?>
                <a href="riwayat.php" class="btn btn-light border btn-sm rounded-3 px-2 py-2 text-muted" title="Reset Filter"><i class="bi bi-x-lg"></i></a>
            <?php endif; ?>
        </div>
        <div class="d-flex flex-wrap align-items-center gap-2">
            <a href="<?= htmlspecialchars($exportCsvUrl) ?>" class="btn btn-emerald-export d-inline-flex align-items-center gap-2 text-decoration-none">
                <i class="bi bi-download"></i> Export CSV / Excel
            </a>
            <button type="button" onclick="window.print()" class="btn btn-print-pdf d-inline-flex align-items-center gap-2">
                <i class="bi bi-printer"></i> Cetak Laporan PDF
            </button>
        </div>
    </form>

    <div class="table-responsive">
        <table class="table riwayat-table mb-0">
            <thead>
                <tr>
                    <th>TANGGAL</th>
                    <th>PENGGUNA</th>
                    <th>LABORATORIUM &amp; PC</th>
                    <th>KEPERLUAN</th>
                    <th>WAKTU MASUK &ndash; KELUAR</th>
                    <th>DURASI</th>
                    <th>METODE</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($daftarRiwayat)): ?>
                    <tr>
                        <td colspan="7" class="text-center py-5 text-muted">
                            <i class="bi bi-inbox fs-3 d-block mb-2 opacity-50"></i>
                            Tidak ada data riwayat pemakaian laboratorium yang sesuai.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($daftarRiwayat as $row): ?>
                        <tr>
                            <td class="text-secondary fw-medium" style="white-space: nowrap;"><?= htmlspecialchars($row['tanggal_pakai']) ?></td>
                            <td>
                                <div class="fw-bold text-dark"><?= htmlspecialchars($row['nama_lengkap']) ?></div>
                                <div class="text-muted" style="font-size: 0.74rem;"><?= htmlspecialchars($row['nomor_induk']) ?></div>
                            </td>
                            <td>
                                <span class="fw-bold text-dark"><?= htmlspecialchars($row['nama_lab']) ?></span>
                                <?php if (!empty($row['kode_pc'])): ?>
                                    <span class="pc-chip ms-1"><?= htmlspecialchars($row['kode_pc']) ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="text-dark"><?= htmlspecialchars($row['keperluan'] ?: '-') ?></td>
                            <td class="text-secondary" style="white-space: nowrap;">
                                <?= htmlspecialchars($row['jam_masuk']) ?> &ndash;
                                <?php if (!empty($row['jam_keluar'])): ?>
                                    <?= htmlspecialchars($row['jam_keluar']) ?> WIB
                                <?php else: ?>
                                    <span class="text-primary fw-semibold">Aktif</span>
                                <?php endif; ?>
                            </td>
                            <td><span class="duration-pill"><?= (int) $row['durasi_menit'] ?> mnt</span></td>
                            <td class="text-secondary" style="white-space: nowrap;"><?= htmlspecialchars($row['metode_tampil']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>

<script>
setInterval(() => {
    const clock = document.getElementById('liveClock');
    if (clock) {
        clock.textContent = new Date().toLocaleTimeString('id-ID', { hour12: false }) + ' WIB';
    }
}, 1000);
</script>

<?php require_once __DIR__ . '/layout_footer.php'; ?>