<?php
$pageExtraScripts = $pageExtraScripts ?? '';
?>
        </main>
    </div>

    <!-- MODAL LIHAT SEMUA NOTIFIKASI (FILTER & PENCARIAN RAPI) -->
    <div class="modal fade" id="modalSemuaNotifikasi" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
            <div class="modal-content border-0 rounded-4 shadow-lg overflow-hidden">
                <div class="modal-header modal-header-clean text-white border-0 d-flex align-items-center justify-content-between gap-3">
                    <div class="d-flex align-items-center gap-3 min-w-0">
                        <div class="rounded-3 bg-white bg-opacity-15 d-flex align-items-center justify-content-center flex-shrink-0" style="width: 40px; height: 40px;">
                            <i class="bi bi-bell-fill fs-5 text-white"></i>
                        </div>
                        <div class="min-w-0">
                            <h5 class="modal-title fw-bold mb-0 text-truncate">Semua Notifikasi &amp; Aktivitas Lab</h5>
                            <small class="text-white-50 d-block text-truncate">Persetujuan, check-in/out, kendala &amp; panggilan teknisi</small>
                        </div>
                    </div>

                    <div class="d-flex align-items-center gap-2 flex-shrink-0">
                        <button type="button" id="btnTandaiSemuaModal" class="btn btn-light btn-sm fw-bold rounded-pill px-3 py-1.5 text-nowrap">
                            <i class="bi bi-check2-all me-1 text-success"></i> Tandai Semua Dibaca
                        </button>
                        <button type="button" class="btn-close btn-close-white ms-1" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                </div>

                <div class="notif-filter-bar">
                    <div id="filterNotifTabs">
                        <button type="button" class="btn btn-success btn-sm active" data-filter-tipe="semua">Semua</button>
                        <button type="button" class="btn btn-outline-success btn-sm" data-filter-tipe="unread">Belum Dibaca</button>
                        <button type="button" class="btn btn-outline-success btn-sm" data-filter-tipe="persetujuan">Persetujuan</button>
                        <button type="button" class="btn btn-outline-success btn-sm" data-filter-tipe="absensi">Absensi</button>
                        <button type="button" class="btn btn-outline-success btn-sm" data-filter-tipe="kendala">Kendala</button>
                    </div>

                    <div class="position-relative" style="width: 225px; max-width: 100%;">
                        <input type="text" id="cariNotifModal" class="form-control form-control-sm rounded-pill ps-3 pe-4" placeholder="Cari notifikasi...">
                    </div>
                </div>

                <div class="modal-body p-0" id="daftarSemuaNotifBody">
                    <?php foreach ($semuaNotifikasi ?? [] as $sn): ?>
                        <?php
                        $snId   = htmlspecialchars($sn['id']);
                        $snTipe = htmlspecialchars($sn['tipe'] ?? 'umum');
                        $tone   = htmlspecialchars($sn['tone'] ?? 'success');
                        $isRead = !empty($sn['sudah_dibaca']);
                        ?>
                        <div class="notif-item-box <?= $isRead ? '' : 'unread' ?>" data-notif-id="<?= $snId ?>" data-notif-tipe="<?= $snTipe ?>" data-read="<?= $isRead ? '1' : '0' ?>">
                            <a href="<?= htmlspecialchars($sn['link']) ?>" class="notif-item-main" data-notif-link="<?= $snId ?>">
                                <span class="notif-icon-circle tone-<?= $tone ?>">
                                    <i class="bi <?= htmlspecialchars($sn['ikon']) ?>"></i>
                                </span>
                                <div class="flex-grow-1 min-w-0">
                                    <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                                        <span class="badge bg-light text-dark border rounded-pill px-2 py-0.5" style="font-size: 0.65rem;"><?= htmlspecialchars($sn['label_tipe']) ?></span>
                                        <span class="notif-time"><?= htmlspecialchars($sn['jam']) ?></span>
                                    </div>
                                    <div class="notif-title"><?= htmlspecialchars($sn['judul']) ?></div>
                                    <div class="notif-sub"><?= htmlspecialchars($sn['detail']) ?></div>
                                </div>
                            </a>

                            <div class="notif-row-actions">
                                <?php if (!$isRead): ?>
                                    <button type="button" class="btn-mark-read" data-mark-read-id="<?= $snId ?>">
                                        Tandai Dibaca
                                    </button>
                                <?php else: ?>
                                    <span class="badge bg-success-subtle text-success border border-success-subtle rounded-pill notif-read-pill" style="font-size: 0.66rem;">Dibaca</span>
                                <?php endif; ?>

                                <a href="<?= htmlspecialchars($sn['link']) ?>" class="btn btn-outline-secondary btn-sm rounded-pill px-2.5 py-0.5 fw-semibold text-decoration-none" style="font-size: 0.7rem;" data-notif-link="<?= $snId ?>">
                                    Buka &rarr;
                                </a>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>

                <div class="modal-footer bg-light border-top px-4 py-2.5 d-flex justify-content-between align-items-center">
                    <a href="kerusakan.php#panel-panggilan-teknisi" class="small fw-bold text-success text-decoration-none">
                        <i class="bi bi-tools me-1"></i> Buka Riwayat Kendala &amp; Teknisi
                    </a>
                    <button type="button" class="btn btn-secondary btn-sm rounded-3 px-3" data-bs-dismiss="modal">Tutup</button>
                </div>
            </div>
        </div>
    </div>

    <!-- MODAL LAPORKAN KENDALA / PANGGIL TEKNISI -->
    <div class="modal fade" id="modalPanggilTeknisi" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content border-0 rounded-4 shadow-lg overflow-hidden">
                <form method="POST">
                    <input type="hidden" name="aksi_panggil_teknisi" value="kirim_panggilan_pc">
                    <div class="modal-header text-white border-0 py-3 px-4" style="background: linear-gradient(120deg, #09171c 0%, #881337 100%);">
                        <div class="d-flex align-items-center gap-3">
                            <svg width="56" height="56" viewBox="0 0 64 64" fill="none" aria-hidden="true">
                                <circle cx="32" cy="32" r="28" fill="rgba(255,255,255,0.1)" />
                                <path d="M46 16C50 20 50 26 46 30" stroke="#fda4af" stroke-width="2.4" stroke-linecap="round">
                                    <animate attributeName="opacity" values="0.2;1;0.2" dur="1.2s" repeatCount="indefinite" />
                                </path>
                                <path d="M51 12C57 18 57 28 51 34" stroke="#fecdd3" stroke-width="2.4" stroke-linecap="round">
                                    <animate attributeName="opacity" values="0.1;0.9;0.1" dur="1.2s" begin="0.25s" repeatCount="indefinite" />
                                </path>
                                <g>
                                    <animateTransform attributeName="transform" type="translate" values="0,0; 3,-2; 0,0" dur="1s" repeatCount="indefinite" />
                                    <circle cx="27" cy="18" r="5" fill="#ffffff" />
                                    <path d="M20 35L27 25L34 35" stroke="#ffffff" stroke-width="3.2" stroke-linecap="round" stroke-linejoin="round" />
                                    <path d="M27 25V39L21 49M27 39L34 49" stroke="#fda4af" stroke-width="3" stroke-linecap="round" />
                                    <circle cx="38" cy="27" r="3.5" fill="#fb7185" />
                                </g>
                            </svg>
                            <div>
                                <h5 class="modal-title fw-bold mb-0">Laporkan Kendala &amp; Panggil Teknisi</h5>
                                <small class="text-white-50">Laporan masuk ke riwayat teknisi &amp; status PC diperbarui</small>
                            </div>
                        </div>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>

                    <div class="modal-body p-4">
                        <div class="mb-3">
                            <label class="form-label fw-semibold small d-block">Jenis Kendala / Aksi</label>
                            <div class="btn-group w-100" role="group">
                                <input type="radio" class="btn-check" name="mode_panggil" id="modeRusak" value="rusak" checked>
                                <label class="btn btn-outline-danger btn-sm fw-semibold py-2" for="modeRusak">
                                    <i class="bi bi-pc-display-x me-1"></i> PC Rusak (Tandai Rusak)
                                </label>

                                <input type="radio" class="btn-check" name="mode_panggil" id="modePanggil" value="panggil">
                                <label class="btn btn-outline-dark btn-sm fw-semibold py-2" for="modePanggil">
                                    <i class="bi bi-person-walking me-1"></i> Panggil Teknisi ke Meja
                                </label>
                            </div>
                        </div>

                        <div class="row g-2.5 mb-3">
                            <div class="col-sm-6">
                                <label for="panggilSelectLab" class="form-label fw-semibold small">Ruang Laboratorium</label>
                                <select name="id_lab_panggil" id="panggilSelectLab" class="form-select rounded-3" required>
                                    <?php foreach ($labPanggilList ?? [] as $lp): ?>
                                        <option value="<?= (int) $lp['id'] ?>"><?= htmlspecialchars($lp['nama_lab']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-sm-6">
                                <label for="panggilSelectPc" class="form-label fw-semibold small">Unit PC</label>
                                <select name="id_pc_panggil" id="panggilSelectPc" class="form-select rounded-3"></select>
                            </div>
                        </div>

                        <div>
                            <label for="catatanPcPanggil" class="form-label fw-semibold small">Detail Kendala / Catatan</label>
                            <input type="text" name="catatan_pc" id="catatanPcPanggil" class="form-control rounded-3" placeholder="Contoh: Monitor blank / mouse error / butuh bantuan instalasi">
                        </div>
                    </div>

                    <div class="modal-footer bg-light border-top px-4 py-2.5">
                        <button type="button" class="btn btn-light border btn-sm rounded-3" data-bs-dismiss="modal">Batal</button>
                        <button type="submit" class="btn btn-danger btn-sm fw-bold rounded-3 px-3">
                            <i class="bi bi-broadcast me-1"></i> Kirim Laporan Kendala
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        (function () {
            const pcPanggilByLab = <?= json_encode($pcPanggilByLab ?? [], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
            let tipeAktifModal = 'semua';

            window.toggleSidebar = function () {
                const sb = document.getElementById('sidebarMenu');
                const bd = document.getElementById('mobileBackdrop');
                if (sb) sb.classList.toggle('show-mobile');
                if (bd) bd.classList.toggle('d-none');
            };

            window.sinkronPcPanggil = function () {
                const labSel = document.getElementById('panggilSelectLab');
                const pcSel = document.getElementById('panggilSelectPc');
                if (!labSel || !pcSel) return;
                pcSel.innerHTML = '<option value="0">Umum / Area Ruangan</option>';
                const listPc = Array.isArray(pcPanggilByLab[labSel.value]) ? pcPanggilByLab[labSel.value] : [];
                listPc.forEach((pc) => {
                    const opt = document.createElement('option');
                    opt.value = pc.id;
                    opt.textContent = pc.kode_pc + (pc.status_pc ? ' (' + pc.status_pc + ')' : '');
                    pcSel.appendChild(opt);
                });
            };

            window.terapkanFilterNotifModal = function () {
                const q = (document.getElementById('cariNotifModal')?.value || '').trim().toLowerCase();
                const body = document.getElementById('daftarSemuaNotifBody');
                if (!body) return;
                body.querySelectorAll('.notif-item-box').forEach((row) => {
                    const tipe = (row.getAttribute('data-notif-tipe') || '').toLowerCase();
                    const isRead = row.getAttribute('data-read') === '1';
                    const teks = (row.textContent || '').toLowerCase();

                    let cocokTipe = true;
                    if (tipeAktifModal === 'unread') {
                        cocokTipe = !isRead;
                    } else if (tipeAktifModal !== 'semua') {
                        cocokTipe = tipe === tipeAktifModal;
                    }
                    const cocokCari = !q || teks.includes(q);
                    row.style.display = (cocokTipe && cocokCari) ? '' : 'none';
                });
            };

            function initFooterControls() {
                window.sinkronPcPanggil();

                const labSel = document.getElementById('panggilSelectLab');
                if (labSel && !labSel.dataset.bound) {
                    labSel.dataset.bound = '1';
                    labSel.addEventListener('change', window.sinkronPcPanggil);
                }

                const cariInput = document.getElementById('cariNotifModal');
                if (cariInput && !cariInput.dataset.bound) {
                    cariInput.dataset.bound = '1';
                    cariInput.addEventListener('input', window.terapkanFilterNotifModal);
                }

                document.querySelectorAll('#filterNotifTabs [data-filter-tipe]').forEach((btn) => {
                    if (btn.dataset.bound) return;
                    btn.dataset.bound = '1';
                    btn.addEventListener('click', function () {
                        tipeAktifModal = this.getAttribute('data-filter-tipe') || 'semua';
                        document.querySelectorAll('#filterNotifTabs [data-filter-tipe]').forEach((b) => {
                            b.classList.remove('active', 'btn-success');
                            b.classList.add('btn-outline-success');
                        });
                        this.classList.remove('btn-outline-success');
                        this.classList.add('active', 'btn-success');
                        window.terapkanFilterNotifModal();
                    });
                });
            }

            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', initFooterControls);
            } else {
                initFooterControls();
            }

            setInterval(() => {
                const now = new Date();
                const clockEl = document.getElementById('liveClock');
                if (clockEl) {
                    clockEl.textContent = now.toLocaleTimeString('id-ID', { hour12: false }) + ' WIB';
                }
            }, 1000);
        })();
    </script>
    <?= $pageExtraScripts ?>
</body>
</html>
