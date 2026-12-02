<?php
require_once dirname(__DIR__).'/includes/auth.php';require_once dirname(__DIR__).'/includes/geonet.php';
header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
function nap_mock_reply($code,$data){http_response_code($code);echo json_encode($data);exit;}
if(empty($_SESSION['logged_in']))nap_mock_reply(401,['ok'=>false,'error'=>'Sign in first.']);
if(($_SESSION['role']??'')!=='admin')nap_mock_reply(403,['ok'=>false,'error'=>'Administrator access required.']);
if(($_SERVER['REQUEST_METHOD']??'')!=='POST'){header('Allow: POST');nap_mock_reply(405,['ok'=>false,'error'=>'Use POST.']);}
$input=json_decode(file_get_contents('php://input'),true);if(!is_array($input))nap_mock_reply(400,['ok'=>false,'error'=>'Expected a JSON object.']);
$token=$input['csrfToken']??null;if(!is_string($token)||empty($_SESSION['profile_csrf_token'])||!hash_equals($_SESSION['profile_csrf_token'],$token))nap_mock_reply(403,['ok'=>false,'error'=>'Refresh the page and try again.']);
try{
    $q=geonet_pdo()->prepare("SELECT id FROM users WHERE id=? AND role='admin' AND is_active=1");$q->execute([$_SESSION['user_id']??0]);if(!$q->fetchColumn())nap_mock_reply(403,['ok'=>false,'error'=>'Active administrator access required.']);
    geonet_ensure_mapping_schema();
    if(($input['action']??'')==='toggle'){
        if(!is_bool($input['enabled']??null))throw new InvalidArgumentException('Choose whether mock mode is enabled.');
        if($input['enabled'])geonet_start_system_mock();else geonet_stop_system_mock();
    }else geonet_update_nap_mock($input);
    nap_mock_reply(200,['ok'=>true,'reload'=>($input['action']??'')==='toggle','geonet'=>geonet_payload()]);
}catch(InvalidArgumentException $e){nap_mock_reply(422,['ok'=>false,'error'=>$e->getMessage()]);}
catch(Throwable $e){error_log('Map mock mode: '.$e->getMessage());nap_mock_reply(500,['ok'=>false,'error'=>'Could not update mock map data. Refresh and try again.']);}
