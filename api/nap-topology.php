<?php
require_once dirname(__DIR__).'/includes/auth.php';require_once dirname(__DIR__).'/includes/geonet.php';
header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
function topology_reply($code,$data){http_response_code($code);echo json_encode($data);exit;}
if(empty($_SESSION['logged_in']))topology_reply(401,['ok'=>false,'error'=>'Sign in first.']);
if(($_SESSION['role']??'')!=='admin')topology_reply(403,['ok'=>false,'error'=>'Administrator access required.']);
try{
    $q=geonet_pdo()->prepare("SELECT id FROM users WHERE id=? AND role='admin' AND is_active=1");$q->execute([$_SESSION['user_id']??0]);if(!$q->fetchColumn())topology_reply(403,['ok'=>false,'error'=>'Active administrator access required.']);
    geonet_ensure_mapping_schema();geonet_ensure_notifications_schema();
    $method=$_SERVER['REQUEST_METHOD']??'GET';$suggestion=null;
    if($method==='POST'){
        $input=json_decode(file_get_contents('php://input'),true);if(!is_array($input))topology_reply(400,['ok'=>false,'error'=>'Expected a JSON object.']);
        $token=$input['csrfToken']??null;if(!is_string($token)||empty($_SESSION['profile_csrf_token'])||!hash_equals($_SESSION['profile_csrf_token'],$token))topology_reply(403,['ok'=>false,'error'=>'Refresh the page and try again.']);
        if(($input['action']??'')==='preview')$suggestion=geonet_suggest_nap_topology(geonet_nap_topology(),$input['motherIds']??[]);
        elseif(($input['action']??'')==='save'){
            if(geonet_nap_mock_enabled()&&!geonet_system_mock_enabled())topology_reply(409,['ok'=>false,'error'=>'Turn off Network Map mock mode before changing live connections.']);
            geonet_save_nap_topology($input);
        }
        else topology_reply(422,['ok'=>false,'error'=>'Choose preview or save.']);
    }elseif($method!=='GET'){header('Allow: GET, POST');topology_reply(405,['ok'=>false,'error'=>'Method not allowed.']);}
    $nodes=geonet_nap_topology();topology_reply(200,['ok'=>true,'nodes'=>$nodes,'version'=>geonet_topology_version($nodes),'suggestion'=>$suggestion,'capacity'=>geonet_nap_box_capacity()]);
}catch(InvalidArgumentException $e){topology_reply(422,['ok'=>false,'error'=>$e->getMessage()]);}
catch(Throwable $e){error_log('NAP topology: '.$e->getMessage());topology_reply(500,['ok'=>false,'error'=>'Could not load or save NAP connections.']);}
