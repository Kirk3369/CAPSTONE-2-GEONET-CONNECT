<?php
if(!geonet_system_mock_enabled())return;
require_once __DIR__.'/geonet.php';
$mockAccounts=geonet_pdo()->query("SELECT id,display_name,role FROM users WHERE is_active=1 AND role IN ('admin','technician','subscriber') ORDER BY (id=".(int)$_SESSION['system_mock']['owner_id'].") DESC, role,display_name LIMIT 500")->fetchAll();
?>
<link rel="stylesheet" href="assets/system-mock.css?v=<?php echo filemtime(dirname(__DIR__).'/assets/system-mock.css'); ?>">
<section class="system-mock-bar" id="systemMockBar" aria-label="System mock controls" data-csrf="<?php echo htmlspecialchars($_SESSION['profile_csrf_token']); ?>">
<div><strong>SYSTEM MOCK MODE</strong><span> All changes are temporary. SMS is simulated.</span></div>
<label>Preview account<select id="systemMockAccount"><option value="guest" <?php echo ($_SESSION['role']??'')==='guest'?'selected':''; ?>>Public signup / login</option><?php foreach($mockAccounts as $account): ?><option value="<?php echo (int)$account['id']; ?>" <?php echo (int)$account['id']===(int)($_SESSION['user_id']??0)?'selected':''; ?>><?php echo htmlspecialchars(ucfirst($account['role']).' — '.$account['display_name']); ?></option><?php endforeach; ?></select></label>
<button class="btn btn-outline" type="button" id="systemMockSwitch">Open selected account</button><button class="btn btn-danger" type="button" id="systemMockExit">Exit mock mode and discard changes</button><span id="systemMockFeedback" role="status" aria-live="polite"></span></section>
<script src="assets/system-mock.js?v=<?php echo filemtime(dirname(__DIR__).'/assets/system-mock.js'); ?>"></script>
