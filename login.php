<?php
session_start();
require_once __DIR__ . '/config/koneksi.php';

if (!empty($_SESSION['pengguna_id'])) {
    header('Location: index.php');
    exit;
}

$pesanError =$_SESSION['flash_error'] ?? '';
$pesanSukses =$_SESSION['flash_success'] ?? '';
unset($_SESSION['flash_error'],$_SESSION['flash_success']);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login — SIM-LAB TI UNWAHAS</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        body {
            font-family: 'Plus Jakarta Sans', sans-serif;
            min-height: 100vh;
            background: radial-gradient(circle at top left, #d1fae5 0%, #eef5f2 48%, #ccfbf1 100%);
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 1.25rem;
        }
        @keyframes cardEnter {
            from { opacity: 0; transform: translateY(18px) scale(0.99); }
            to { opacity: 1; transform: translateY(0) scale(1); }
        }
        @keyframes floatGlow {
            0%, 100% { transform: translateY(0px); }
            50% { transform: translateY(-6px); }
        }
        .login-card {
            max-width: 920px;
            width: 100%;
            border: 1px solid rgba(5, 150, 105, 0.16);
            border-radius: 1.35rem;
            overflow: hidden;
            background: rgba(255, 255, 255, 0.96);
            box-shadow: 0 22px 45px -15px rgba(6, 78, 59, 0.2);
            animation: cardEnter 0.55s cubic-bezier(0.22, 1, 0.36, 1) both;
        }
        .brand-side {
            background: linear-gradient(135deg, #064e3b 0%, #047857 55%, #0d9488 100%);
            color: #ffffff;
        }
        .float-icon {
            animation: floatGlow 3.8s ease-in-out infinite;
        }
        .form-control:focus {
            border-color: #059669;
            box-shadow: 0 0 0 0.22rem rgba(5, 150, 105, 0.16);
        }
        .btn-emerald {
            background: linear-gradient(90deg, #059669 0%, #0d9488 100%);
            border: 0;
            color: #fff;
            font-weight: 700;
            transition: transform 0.2s ease, box-shadow 0.2s ease;
        }
        .btn-emerald:hover {
            color: #fff;
            transform: translateY(-2px);
            box-shadow: 0 10px 20px -6px rgba(5, 150, 105, 0.45);
        }
    </style>
</head>
<body>
    <div class="login-card row g-0">
        <div class="col-lg-5 brand-side p-4 p-md-5 d-flex flex-column justify-content-between">
            <div>
                <div class="d-flex align-items-center gap-2 mb-4">
                    <span class="badge bg-white bg-opacity-20 text-white px-3 py-2 rounded-3">
                        <i class="bi bi-cpu-fill fs-5"></i>
                    </span>
                    <div>
                        <div class="fw-bold fs-6">SIM-LAB TI UNWAHAS</div>
                        <small class="text-white-50" style="font-size: 0.75rem;">Teknik Informatika</small>
                    </div>
                </div>

                <h1 class="h3 fw-bold mb-3">Masuk ke Sistem Manajemen Lab</h1>
                <p class="text-white-50 small mb-4">
                    Gunakan akun terdaftar (NIM / NIP / NIDN atau email kampus) untuk mengakses dashboard, absensi QR/PC, reservasi, dan pemantauan lab.
                </p>
            </div>

            <div class="p-3 rounded-4 bg-white bg-opacity-10 border border-white border-opacity-15 d-flex align-items-center gap-3">
                <i class="bi bi-shield-lock-fill fs-2 text-warning float-icon"></i>
                <div class="small">
                    <div class="fw-semibold">Hak Akses Terintegrasi</div>
                    <span class="text-white-50">Pengelola Lab (Admin/Petugas/Asisten) &amp; Pengguna (Dosen/Mahasiswa)</span>
                </div>
            </div>
        </div>

        <div class="col-lg-7 p-4 p-md-5 d-flex flex-column justify-content-center">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <div>
                    <h2 class="h4 fw-bold text-dark mb-1">Login Pengguna</h2>
                    <small class="text-muted">Database aktif: <code>db_absensi_lab</code></small>
                </div>
                <a href="index.php" class="btn btn-outline-secondary btn-sm rounded-pill px-3">
                    <i class="bi bi-arrow-left me-1"></i> Beranda
                </a>
            </div>

            <?php if ($pesanError !== ''): ?>
                <div class="alert alert-danger alert-dismissible fade show rounded-3 small" role="alert">
                    <i class="bi bi-exclamation-triangle-fill me-1"></i> <?= htmlspecialchars($pesanError) ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <?php if ($pesanSukses !== ''): ?>
                <div class="alert alert-success alert-dismissible fade show rounded-3 small" role="alert">
                    <i class="bi bi-check-circle-fill me-1"></i> <?= htmlspecialchars($pesanSukses) ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <form action="proses_login.php" method="POST" class="mt-2">
                <div class="mb-3">
                    <label for="identitas" class="form-label fw-semibold small">NIM / NIP / NIDN atau Email</label>
                    <div class="input-group">
                        <span class="input-group-text bg-light"><i class="bi bi-person-vcard text-success"></i></span>
                        <input type="text" id="identitas" name="identitas" class="form-control py-2" placeholder="Contoh: ADM001 atau rani.ti@unwahas.ac.id" required autofocus>
                    </div>
                </div>

                <div class="mb-4">
                    <label for="kata_sandi" class="form-label fw-semibold small">Kata Sandi</label>
                    <div class="input-group">
                        <span class="input-group-text bg-light"><i class="bi bi-key text-success"></i></span>
                        <input type="password" id="kata_sandi" name="kata_sandi" class="form-control py-2" placeholder="Masukkan kata sandi" required>
                        <button type="button" class="btn btn-outline-secondary" onclick="togglePassword()" aria-label="Tampilkan sandi">
                            <i id="eyeIcon" class="bi bi-eye"></i>
                        </button>
                    </div>
                </div>

                <div class="mb-4 form-check">
                    <input type="checkbox" class="form-check-input" id="ingat_saya" name="ingat_saya" value="1">
                    <label class="form-check-label small" for="ingat_saya">Ingat saya</label>
                </div>

                <button type="submit" class="btn btn-emerald w-100 py-2.5 rounded-3 shadow-sm">
                    <i class="bi bi-box-arrow-in-right me-1"></i> Masuk ke Dashboard
                </button>
            </form>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        function togglePassword() {
            const input = document.getElementById('kata_sandi');
            const icon = document.getElementById('eyeIcon');
            if (input.type === 'password') {
                input.type = 'text';
                icon.className = 'bi bi-eye-slash';
            } else {
                input.type = 'password';
                icon.className = 'bi bi-eye';
            }
        }
    </script>
</body>
</html>