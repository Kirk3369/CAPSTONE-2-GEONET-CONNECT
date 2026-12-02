<?php
require_once dirname(__DIR__).'/includes/auth.php';
require_once dirname(__DIR__).'/includes/completion-sms.php';
header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
function completion_reply($code,$body) { http_response_code($code);echo json_encode($body);exit; }
$userId=$_SESSION['user_id']??null;
if (empty($_SESSION['logged_in']) || !$userId) completion_reply(401,['ok'=>false,'error'=>'Sign in first.']);
if (($_SESSION['role']??'')!=='technician') completion_reply(403,['ok'=>false,'error'=>'Technician access required.']);
try {
    $q=geonet_pdo()->prepare("SELECT id FROM users WHERE id=? AND role='technician' AND is_active=1");$q->execute([$userId]);
    if (!$q->fetchColumn()) completion_reply(403,['ok'=>false,'error'=>'Your technician account is inactive.']);
    geonet_ensure_completion_sms();$config=geonet_sms_config();$results=[];
    $method=$_SERVER['REQUEST_METHOD']??'GET';
    if ($method==='POST') {
        $input=json_decode(file_get_contents('php://input'),true);
        if (!is_array($input)) completion_reply(400,['ok'=>false,'error'=>'Expected a JSON object.']);
        $token=$input['csrfToken']??null;
        if (!is_string($token) || empty($_SESSION['profile_csrf_token']) || !hash_equals($_SESSION['profile_csrf_token'],$token)) completion_reply(403,['ok'=>false,'error'=>'Refresh the page and try again.']);
        $results=geonet_send_completion_sms($userId,$input,$config);
    } elseif ($method!=='GET') { header('Allow: GET, POST');completion_reply(405,['ok'=>false,'error'=>'Method not allowed.']); }
    completion_reply(200,['ok'=>true,'mock'=>!empty($config['mock_mode']),'enabled'=>!empty($config['enabled']),
        'assignments'=>geonet_completion_preview($userId,$config),'results'=>$results]);
} catch (InvalidArgumentException $e) { completion_reply(422,['ok'=>false,'error'=>$e->getMessage()]); }
catch (Throwable $e) { error_log('Completion SMS: '.$e->getMessage());completion_reply(500,['ok'=>false,'error'=>'Could not load or save completion SMS. If you tried sending, ask the administrator to check the delivery history before trying again.']); }
