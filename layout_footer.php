<?php
$pageExtraScripts = $pageExtraScripts ?? '';
?>
        </main>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        function toggleSidebar() {
            const sb = document.getElementById('sidebarMenu');
            const bd = document.getElementById('mobileBackdrop');
            if (sb) sb.classList.toggle('show-mobile');
            if (bd) bd.classList.toggle('d-none');
        }

        setInterval(() => {
            const now = new Date();
            const clockEl = document.getElementById('liveClock');
            if (clockEl) {
                clockEl.textContent = now.toLocaleTimeString('id-ID', { hour12: false }) + ' WIB';
            }
        }, 1000);
    </script>
    <?= $pageExtraScripts ?>
</body>
</html>
