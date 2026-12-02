<?php
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/announcements.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
function announcement_reply($code, $body) { http_response_code($code); echo json_encode($body); exit; }
$role=$_SESSION['role'] ?? '';
$userId=$_SESSION['user_id'] ?? null;
if (empty($_SESSION['logged_in']) || !$userId) announcement_reply(401,['ok'=>false,'error'=>'Sign in first.']);
try {
    $q=geonet_pdo()->prepare('SELECT id FROM users WHERE id=? AND role=? AND is_active=1'); $q->execute([$userId,$role]);
    if (!$q->fetchColumn() || !in_array($role,['admin','subscriber','technician'],true)) announcement_reply(403,['ok'=>false,'error'=>'Access denied.']);
    geonet_ensure_announcements();
    $method=$_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method==='POST') {
        if ($role!=='admin') announcement_reply(403,['ok'=>false,'error'=>'Administrator access required.']);
        $input=json_decode(file_get_contents('php://input'),true);
        if (!is_array($input)) announcement_reply(400,['ok'=>false,'error'=>'Expected a JSON object.']);
        $token=$input['csrfToken'] ?? null;
        if (!is_string($token) || empty($_SESSION['profile_csrf_token']) || !hash_equals($_SESSION['profile_csrf_token'],$token)) announcement_reply(403,['ok'=>false,'error'=>'Refresh the page and try again.']);
        $action=$input['action']??'save';
        if (in_array($action,['save_draft','send'],true)) $savedId=geonet_save_announcement_composition($input,$userId,$action==='send');
        elseif ($action==='save') $savedId=geonet_save_announcement($input,$userId);
        elseif ($action==='delete_draft') geonet_delete_announcement_draft($input,$userId);
        else announcement_reply(422,['ok'=>false,'error'=>'Choose a valid announcement action.']);
    } elseif ($method!=='GET') {
        header('Allow: GET, POST'); announcement_reply(405,['ok'=>false,'error'=>'Method not allowed.']);
    }
    announcement_reply(200,['ok'=>true,'savedId'=>$savedId??null,'announcements'=>geonet_announcements($role)]);
} catch (InvalidArgumentException $e) { announcement_reply(422,['ok'=>false,'error'=>$e->getMessage()]); }
catch (Throwable $e) { error_log('Announcements: '.$e->getMessage()); announcement_reply(500,['ok'=>false,'error'=>'Could not load or save announcements.']); }
