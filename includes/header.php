<?php
// includes/header.php
if (!defined('APP_INIT')) {
    require_once __DIR__ . '/../config/app.php';
}

$current_user = $_SESSION['user_full_name'] ?? 'User';
$current_role = $_SESSION['user_role'] ?? 'cashier';
$lang = get_current_lang();
$is_rtl = is_rtl();
$active_shift = get_active_shift();
$store_name = $lang === 'ur' ? get_setting('store_name_ur', 'المدینہ کریانہ اسٹور') : get_setting('store_name_en', 'Al-Madina Kiryana Store');
$currency = get_setting('currency_symbol', 'Rs.');
?>
<!DOCTYPE html>
<html lang="<?php echo $lang; ?>" dir="<?php echo $is_rtl ? 'rtl' : 'ltr'; ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($store_name); ?> - Kiryana POS & Management</title>
    <!-- Local Offline Fonts: Inter & Gulzar (Compact Nastaliq Urdu) -->
    <link rel="stylesheet" href="assets/vendor/fonts/fonts.css">
    <!-- Bootstrap 5.3 CSS (Local) -->
    <link href="assets/vendor/bootstrap/bootstrap.min.css" rel="stylesheet">
    <!-- Bootstrap Icons (Local) -->
    <link rel="stylesheet" href="assets/vendor/bootstrap-icons/bootstrap-icons.min.css">
    <!-- Tom Select (Searchable Select, Local) -->
    <link rel="stylesheet" href="assets/vendor/tom-select/tom-select.bootstrap5.min.css">
    <!-- App Custom CSS -->
    <link rel="stylesheet" href="assets/css/style.css?v=<?php echo filemtime(__DIR__ . '/../assets/css/style.css'); ?>">
    <?php if ($is_rtl): ?>
    <link rel="stylesheet" href="assets/css/rtl.css?v=<?php echo filemtime(__DIR__ . '/../assets/css/rtl.css'); ?>">
    <?php endif; ?>
</head>
<body dir="<?php echo $is_rtl ? 'rtl' : 'ltr'; ?>">

<!-- Smooth Page Switching Loader -->
<div id="pageLoaderOverlay" class="page-loader-overlay" aria-hidden="true">
    <div class="page-loader-bar"></div>
    <div class="page-loader-pill shadow-sm">
        <div class="spinner-border spinner-border-sm text-success" role="status"></div>
        <span>لوڈ ہو رہا ہے...</span>
    </div>
</div>

<!-- Top Navigation Bar -->
<header class="top-navbar px-2 px-md-3 d-flex align-items-center justify-content-between gap-2">
    <div class="d-flex align-items-center gap-2 gap-md-3" style="min-width: 0;">
        <button class="btn btn-sm btn-outline-secondary d-md-none flex-shrink-0" type="button" id="sidebarToggle" aria-label="Toggle navigation" aria-controls="appSidebar" aria-expanded="false">
            <i class="bi bi-list fs-5"></i>
        </button>
        <a href="index.php" class="text-decoration-none d-flex align-items-center gap-2" style="min-width: 0;">
            <span class="fs-4 text-success flex-shrink-0"><i class="bi bi-shop"></i></span>
            <span class="brand-text text-truncate"><?php echo htmlspecialchars($store_name); ?></span>
        </a>
    </div>

    <!-- Middle Info: Live Clock & Shift Status -->
    <div class="d-none d-md-flex align-items-center gap-3">
        <?php if ($active_shift): ?>
            <span class="badge bg-success-subtle text-success border border-success-subtle px-3 py-2 rounded-pill">
                <i class="bi bi-clock-history me-1"></i> 
                <?php echo __('shifts'); ?>: #<?php echo $active_shift['id']; ?> (<?php echo __('active'); ?>)
            </span>
        <?php else: ?>
            <a href="shifts.php" class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle px-3 py-2 rounded-pill text-decoration-none">
                <i class="bi bi-exclamation-triangle me-1"></i> <?php echo __('open_shift'); ?>
            </a>
        <?php endif; ?>

        <div class="text-muted small">
            <i class="bi bi-calendar3 me-1"></i>
            <span id="liveClock"><?php echo date('d M Y, h:i A'); ?></span>
        </div>
    </div>

    <!-- Right Controls -->
    <div class="d-flex align-items-center gap-1 gap-sm-2 flex-shrink-0">
        <!-- Android Hybrid Server/Mode Switcher (shown only inside APK) -->
        <button type="button" id="androidServerBtn" onclick="if(window.KiryanaAndroid && window.KiryanaAndroid.openServerSettings){window.KiryanaAndroid.openServerSettings();}" class="btn btn-outline-primary btn-sm d-none" title="سرور / آف لائن موڈ">
            <i class="bi bi-hdd-network"></i>
        </button>
        <script>
        if (window.KiryanaAndroid && typeof window.KiryanaAndroid.openServerSettings === 'function') {
            document.getElementById('androidServerBtn').classList.remove('d-none');
        }
        </script>
        <!-- POS Quick Button -->
        <a href="pos.php" class="btn btn-success btn-sm fw-bold px-2 px-sm-3 shadow-sm d-flex align-items-center gap-1">
            <i class="bi bi-calculator"></i>
            <span class="d-none d-sm-inline"><?php echo __('pos'); ?></span>
        </a>

        <!-- Language Toggle -->
        <div class="dropdown">
            <button class="btn btn-outline-secondary btn-sm dropdown-toggle" type="button" data-bs-toggle="dropdown">
                <i class="bi bi-translate"></i> <?php echo $lang === 'ur' ? 'اردو' : 'English'; ?>
            </button>
            <ul class="dropdown-menu dropdown-menu-end shadow-sm">
                <li><a class="dropdown-item <?php echo $lang === 'ur' ? 'active' : ''; ?>" href="?lang=ur">اردو (Urdu)</a></li>
                <li><a class="dropdown-item <?php echo $lang === 'en' ? 'active' : ''; ?>" href="?lang=en">English</a></li>
            </ul>
        </div>

        <!-- User Menu -->
        <div class="dropdown">
            <button class="btn btn-light btn-sm rounded-circle border" type="button" data-bs-toggle="dropdown">
                <i class="bi bi-person-circle fs-5 text-secondary"></i>
            </button>
            <ul class="dropdown-menu dropdown-menu-end shadow-sm">
                <li class="px-3 py-2 border-bottom">
                    <div class="fw-bold"><?php echo htmlspecialchars($current_user); ?></div>
                    <div class="text-muted small text-capitalize"><?php echo htmlspecialchars($current_role); ?></div>
                </li>
                <li><a class="dropdown-item py-2" href="settings.php"><i class="bi bi-gear me-2"></i> <?php echo __('settings'); ?></a></li>
                <li><a class="dropdown-item py-2" href="backup.php"><i class="bi bi-database-down me-2"></i> <?php echo __('backup'); ?></a></li>
                <li><hr class="dropdown-divider"></li>
                <li><a class="dropdown-item py-2 text-danger" href="logout.php"><i class="bi bi-box-arrow-right me-2"></i> <?php echo __('logout'); ?></a></li>
            </ul>
        </div>
    </div>
</header>

<div class="app-wrapper">
