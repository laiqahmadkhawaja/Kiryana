<?php
// includes/footer.php
?>
</main>
</div> <!-- End app-wrapper -->
<div class="sidebar-backdrop" id="sidebarBackdrop"></div>

<!-- Bootstrap 5.3 Bundle JS with Popper (Local) -->
<script src="assets/vendor/bootstrap/bootstrap.bundle.min.js"></script>
<!-- Tom Select JS (Searchable Select, Local) -->
<script src="assets/vendor/tom-select/tom-select.complete.min.js"></script>
<!-- Chart.js for reports (Local) -->
<script src="assets/vendor/chartjs/chart.umd.min.js"></script>
<!-- App JS -->
<script src="assets/js/app.js?v=<?php echo filemtime(__DIR__ . '/../assets/js/app.js'); ?>"></script>
<!-- Print Utilities: opens clean print-only window (no navbar/sidebar) -->
<script src="assets/js/print-utils.js?v=<?php echo filemtime(__DIR__ . '/../assets/js/print-utils.js'); ?>"></script>

<script>
// Sidebar Toggle for Mobile
(function() {
    const sidebarToggle = document.getElementById('sidebarToggle');
    const sidebar = document.getElementById('appSidebar');
    const backdrop = document.getElementById('sidebarBackdrop');

    function closeSidebar() {
        if (!sidebar) return;
        sidebar.classList.remove('show');
        if (backdrop) backdrop.classList.remove('show');
        if (sidebarToggle) sidebarToggle.setAttribute('aria-expanded', 'false');
        document.body.classList.remove('sidebar-open');
    }

    function openSidebar() {
        if (!sidebar) return;
        sidebar.classList.add('show');
        if (backdrop) backdrop.classList.add('show');
        if (sidebarToggle) sidebarToggle.setAttribute('aria-expanded', 'true');
        document.body.classList.add('sidebar-open');
    }

    if (sidebarToggle && sidebar) {
        sidebarToggle.addEventListener('click', function() {
            if (sidebar.classList.contains('show')) {
                closeSidebar();
            } else {
                openSidebar();
            }
        });
    }

    if (backdrop) {
        backdrop.addEventListener('click', closeSidebar);
    }

    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape' && sidebar && sidebar.classList.contains('show')) {
            closeSidebar();
        }
    });

    window.addEventListener('resize', function() {
        if (window.innerWidth >= 768 && sidebar && sidebar.classList.contains('show')) {
            closeSidebar();
        }
    });
})();

// Live Clock Updater
function updateClock() {
    const el = document.getElementById('liveClock');
    if (el) {
        const now = new Date();
        el.innerText = now.toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' }) + 
                       ', ' + now.toLocaleTimeString('en-US', { hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: true });
    }
}
setInterval(updateClock, 1000);

// Smooth Page Switching Loading Animation
(function() {
    const loader = document.getElementById('pageLoaderOverlay');
    if (!loader) return;

    const showLoader = () => loader.classList.add('active');
    const hideLoader = () => loader.classList.remove('active');

    window.addEventListener('pageshow', hideLoader);
    document.addEventListener('DOMContentLoaded', hideLoader);

    document.addEventListener('click', function(e) {
        if (e.defaultPrevented || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return;
        const link = e.target.closest('a[href]');
        if (!link) return;

        const href = link.getAttribute('href') || '';
        if (
            href === '' ||
            href.startsWith('#') ||
            href.startsWith('javascript:') ||
            link.hasAttribute('download') ||
            link.hasAttribute('data-bs-toggle') ||
            link.getAttribute('target') === '_blank'
        ) {
            return;
        }
        showLoader();
    });

    document.addEventListener('submit', function(e) {
        if (e.defaultPrevented) return;
        const form = e.target;
        if (form && form.tagName === 'FORM' && !form.hasAttribute('data-no-loader') && form.getAttribute('target') !== '_blank') {
            loader.classList.remove('fetch-only');
            showLoader();
        }
    });

    // Show subtle loading bar + pill during fetch() data loading
    if (window.fetch) {
        const origFetch = window.fetch.bind(window);
        let activeFetches = 0;
        let fetchTimer = null;
        window.fetch = function() {
            activeFetches++;
            if (!loader.classList.contains('active') && !fetchTimer) {
                fetchTimer = setTimeout(() => {
                    fetchTimer = null;
                    if (activeFetches > 0 && !loader.classList.contains('active')) {
                        loader.classList.add('fetch-only', 'active');
                    }
                }, 120);
            }
            return origFetch.apply(this, arguments).finally(() => {
                activeFetches = Math.max(0, activeFetches - 1);
                if (activeFetches === 0) {
                    if (fetchTimer) {
                        clearTimeout(fetchTimer);
                        fetchTimer = null;
                    }
                    if (loader.classList.contains('fetch-only')) {
                        loader.classList.remove('active', 'fetch-only');
                    }
                }
            });
        };
    }
})();
// Send sync token to Android APK bridge for background offline <-> online sync
if (window.KiryanaAndroid && typeof window.KiryanaAndroid.saveSyncToken === 'function') {
    window.KiryanaAndroid.saveSyncToken(<?php echo json_encode(get_setting('sync_api_token', '')); ?>);
}
</script>
</body>
</html>
