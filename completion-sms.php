<?php
require_once __DIR__.'/includes/auth.php';
geonet_require_login('technician');header('Cache-Control: no-store');
$_SESSION['profile_csrf_token']=$_SESSION['profile_csrf_token']??bin2hex(random_bytes(32));
?>
<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Completion SMS | GeoNet Connect</title>
<link rel="stylesheet" href="assets/vendor/fontawesome/css/all.min.css"><link rel="stylesheet" href="assets/app.css"><link rel="stylesheet" href="assets/design-system.css?v=<?php echo filemtime(__DIR__.'/assets/design-system.css'); ?>"><link rel="stylesheet" href="assets/announcements.css?v=<?php echo filemtime(__DIR__.'/assets/announcements.css'); ?>"><?php require __DIR__.'/includes/mock-context.php'; ?>
</head>
<body><div class="app"><?php require_once __DIR__.'/includes/technician-sidebar.php';geonet_technician_sidebar('completion-sms'); ?>
<div class="main"><header class="topbar"><div><h2>Completion SMS</h2><p class="topbar-sub">Notify subscribers after completing your assigned work</p></div><div class="topbar-right"><a class="btn btn-outline" href="technician.php#jobs">My jobs</a><a class="btn btn-danger" href="logout.php">Logout</a></div></header>
<main class="content" id="completionSmsApp" data-csrf="<?php echo htmlspecialchars($_SESSION['profile_csrf_token']); ?>">
<p class="side-meta">Complete your assignment first, then review the message and recipients here. Repair notices ask the subscriber to confirm restoration. Maintenance without a linked subscriber has no SMS recipient.</p>
<p id="completionMode" role="status"></p><p id="completionFeedback" role="status" aria-live="polite"></p>
<button type="button" class="btn btn-outline" id="refreshCompletion">Refresh assignments</button>
<div id="completionList" aria-busy="true" style="margin-top:20px"><p>Loading completed assignments…</p></div>
</main></div></div><script src="assets/completion-sms.js?v=<?php echo filemtime(__DIR__.'/assets/completion-sms.js'); ?>"></script><script src="assets/movable-navigation.js?v=<?php echo filemtime(__DIR__ . '/assets/movable-navigation.js'); ?>" data-account="<?php echo (int) ($_SESSION['user_id'] ?? 0); ?>"></script>
<script src="assets/accessibility.js?v=<?php echo filemtime(__DIR__.'/assets/accessibility.js'); ?>"></script><?php require __DIR__.'/includes/mock-banner.php'; ?>
</body></html>
