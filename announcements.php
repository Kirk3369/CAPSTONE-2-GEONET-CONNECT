<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/geonet.php';
geonet_require_login(['admin','technician','subscriber']);
header('Cache-Control: no-store');
$_SESSION['profile_csrf_token']=$_SESSION['profile_csrf_token'] ?? bin2hex(random_bytes(32));
$role=$_SESSION['role'];
$home=geonet_home($role);
$navigation=$role==='admin' ? [
    ['dashboard.php#profile','fa-id-card','Profile'],
    ['dashboard.php#dashboard','fa-map-location-dot','Network Map'],
    ['dashboard.php#subscribers','fa-users','Subscribers'],
    ['dashboard.php#technicians','fa-helmet-safety','Technicians'],
    ['dashboard.php#maintenance','fa-screwdriver-wrench','Maintenance Support'],
    ['interruptions.php','fa-wrench','Interruption reports'],
    ['dashboard.php#analytics','fa-chart-line','Analytics'],
    ['dashboard.php#sms','fa-comment-sms','SMS messages'],
    ['dashboard.php#settings','fa-gear','Settings'],
] : [
    ['subscriber.php#profile','fa-id-card','Profile'],
    ['subscriber.php#account','fa-house','My account'],
    ['interruptions.php','fa-wrench','My interruption reports'],
];
$navigation[]=['announcements.php','fa-bullhorn','Announcements'];
?>
<!DOCTYPE html>
<html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Announcements | GeoNet Connect</title>
<link rel="stylesheet" href="assets/vendor/fontawesome/css/all.min.css"><link rel="stylesheet" href="assets/app.css"><link rel="stylesheet" href="assets/design-system.css?v=<?php echo filemtime(__DIR__.'/assets/design-system.css'); ?>">
<link rel="stylesheet" href="assets/announcements.css?v=<?php echo filemtime(__DIR__.'/assets/announcements.css'); ?>"><?php require __DIR__.'/includes/mock-context.php'; ?>
</head>
<body><div class="app">
<?php if ($role==='technician'): require_once __DIR__.'/includes/technician-sidebar.php'; geonet_technician_sidebar('announcements'); else: ?>
<aside class="sidebar"><div class="brand"><div class="brand-icon"><i class="fa-solid <?php echo $role==='admin'?'fa-location-dot':'fa-wifi'; ?>" aria-hidden="true"></i></div><div><h1>GeoNet Connect</h1><p><?php echo $role==='admin'?'R-Link Data and Solutions':'Subscriber portal'; ?></p></div></div>
<nav class="nav" aria-label="Portal navigation">
<?php foreach ($navigation as [$href,$icon,$label]): ?>
<a class="nav-item<?php echo $href==='announcements.php'?' active':''; ?>" href="<?php echo htmlspecialchars($href); ?>"<?php if ($href==='announcements.php'): ?> aria-current="page"<?php endif; ?>><i class="fa-solid <?php echo $icon; ?>" aria-hidden="true"></i> <?php echo htmlspecialchars($label); ?></a>
<?php endforeach; ?>
</nav><div class="sidebar-foot">San Miguel, Iloilo &middot; <?php echo $role==='admin'?'GIS ops':'R-Link'; ?></div></aside>
<?php endif; ?>
<div class="main"><header class="topbar"><div><h2>Announcements</h2><p class="topbar-sub">Network news and service advisories</p></div><div class="topbar-right"><a class="btn btn-outline" href="<?php echo htmlspecialchars($home); ?>">Back to portal</a><a class="btn btn-danger" href="logout.php">Logout</a></div></header>
<main class="content" id="announcementsApp" data-admin="<?php echo $role==='admin'?'true':'false'; ?>" data-csrf="<?php echo htmlspecialchars($_SESSION['profile_csrf_token']); ?>">
<p id="announcementFeedback" role="status" aria-live="polite"></p>
<?php if ($role==='admin'): ?>
<section class="card panel announcement-editor"><h3 id="editorTitle">New announcement</h3><p class="side-meta">Send your announcement to the selected audience. Unsent changes save automatically as a draft, including when you leave this page.</p>
<form id="announcementForm"><label>Title<input name="title" maxlength="120" required></label><label>Message<textarea name="body" rows="6" maxlength="10000" required></textarea></label>
<label>Audience<select name="audience"><option value="all">Everyone</option><option value="subscriber">Subscribers</option><option value="technician">Technicians</option></select></label>
<p id="announcementDraftStatus" class="side-meta" role="status" aria-live="polite"></p>
<div class="announcement-actions"><button class="btn btn-primary" type="submit">Send announcement</button><button class="btn btn-outline" type="button" id="newAnnouncement">New announcement</button></div></form></section>
<label class="announcement-filter">Show<select id="announcementFilter"><option value="all">All announcements</option><option value="published">Published</option><option value="draft">Drafts</option><option value="archived">Archived</option></select></label>
<?php endif; ?>
<div id="announcementList" aria-busy="true"><p>Loading announcements…</p></div>
</main></div></div><script src="assets/announcements.js?v=<?php echo filemtime(__DIR__.'/assets/announcements.js'); ?>"></script><script src="assets/movable-navigation.js?v=<?php echo filemtime(__DIR__ . '/assets/movable-navigation.js'); ?>" data-account="<?php echo (int) ($_SESSION['user_id'] ?? 0); ?>"></script>
<script src="assets/accessibility.js?v=<?php echo filemtime(__DIR__.'/assets/accessibility.js'); ?>"></script><?php require __DIR__.'/includes/mock-banner.php'; ?>
</body></html>
