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
<script src="assets/js/app.js"></script>
<!-- Print Utilities: opens clean print-only window (no navbar/sidebar) -->
<script src="assets/js/print-utils.js"></script>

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
</script>
</body>
</html>
