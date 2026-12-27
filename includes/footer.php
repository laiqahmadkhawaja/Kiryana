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
        window.__kiryanaOrigFetch = origFetch;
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
// Send sync token & run WebView-side offline <-> online sync (bypasses InfinityFree/host anti-bot JS)
(function() {
    const ka = window.KiryanaAndroid;
    if (!ka) return;
    if (typeof ka.saveSyncToken === 'function') {
        ka.saveSyncToken(<?php echo json_encode(get_setting('sync_api_token', '')); ?>);
    }

    const isLocal = (location.hostname === '127.0.0.1' || location.hostname === 'localhost');
    const isFallback = (typeof ka.isOfflineFallback === 'function') ? ka.isOfflineFallback() : false;
    if (isLocal || isFallback || typeof ka.saveOfflineSnapshot !== 'function') return;

    const bgFetch = window.__kiryanaOrigFetch || window.fetch.bind(window);
    const now = Date.now();
    const lastSync = parseInt(sessionStorage.getItem('kiryana_last_snap_ms') || '0', 10);

    async function runWebViewSync() {
        let pushed = false;
        try {
            if (typeof ka.getPendingSyncJson === 'function') {
                const pendingRaw = ka.getPendingSyncJson();
                const pendingObj = JSON.parse(pendingRaw || '{}');
                if (pendingObj.items && pendingObj.items.length > 0) {
                    const pushRes = await bgFetch('ajax/sync.php?action=push_batch', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ items: pendingObj.items })
                    });
                    const pushTxt = await pushRes.text();
                    const pushJson = JSON.parse(pushTxt || '{}');
                    if (pushJson.success && typeof ka.markSyncedJson === 'function') {
                        ka.markSyncedJson(pushTxt);
                        pushed = true;
                    }
                }
            }
        } catch (e) {}

        if (pushed || (now - lastSync > 90000)) {
            try {
                const snapRes = await bgFetch('ajax/sync.php?action=export_snapshot');
                const snapTxt = await snapRes.text();
                const snapObj = JSON.parse(snapTxt || '{}');
                if (snapObj.success) {
                    ka.saveOfflineSnapshot(snapTxt);
                    sessionStorage.setItem('kiryana_last_snap_ms', String(Date.now()));
                }
            } catch (e) {}
        }
    }

    setTimeout(runWebViewSync, 800);
})();
</script>
</body>
</html>
