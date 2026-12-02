<?php
require_once dirname(__DIR__).'/includes/auth.php';require_once dirname(__DIR__).'/includes/geonet.php';
header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
function system_mock_reply($code,$body){http_response_code($code);echo json_encode($body);exit;}
if(empty($_SESSION['logged_in'])&&!geonet_system_mock_enabled())system_mock_reply(401,['ok'=>false,'error'=>'Sign in first.']);
if(!geonet_system_mock_enabled())system_mock_reply(403,['ok'=>false,'error'=>'System mock mode is not enabled.']);
if(($_SERVER['REQUEST_METHOD']??'')!=='POST'){header('Allow: POST');system_mock_reply(405,['ok'=>false]);}
$input=json_decode(file_get_contents('php://input'),true);$token=is_array($input)?($input['csrfToken']??null):null;
if(!is_string($token)||empty($_SESSION['profile_csrf_token'])||!hash_equals($_SESSION['profile_csrf_token'],$token))system_mock_reply(403,['ok'=>false,'error'=>'Refresh the page and try again.']);
try{
    if(($input['action']??'')==='stop'){
        $active=geonet_system_mock_owner();geonet_stop_system_mock();if(!$active){$_SESSION=[];system_mock_reply(200,['ok'=>true,'redirect'=>'index.php']);}
        system_mock_reply(200,['ok'=>true,'redirect'=>'dashboard.php#settings']);
    }
    if(!geonet_system_mock_owner())system_mock_reply(403,['ok'=>false,'error'=>'The mock owner is no longer an active administrator.']);
    if(($input['action']??'')==='switch')system_mock_reply(200,['ok'=>true,'redirect'=>geonet_switch_system_mock_user($input['userId']??null)]);
    system_mock_reply(422,['ok'=>false,'error'=>'Choose a valid mock action.']);
}catch(InvalidArgumentException $e){system_mock_reply(422,['ok'=>false,'error'=>$e->getMessage()]);}
catch(Throwable $e){error_log('System mock control: '.$e->getMessage());system_mock_reply(500,['ok'=>false,'error'=>'Could not update the mock environment.']);}
