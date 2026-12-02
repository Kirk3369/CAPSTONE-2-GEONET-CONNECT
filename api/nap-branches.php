<?php
require_once dirname(__DIR__).'/includes/auth.php';
require_once dirname(__DIR__).'/includes/geonet.php';
header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
function branch_reply($code,$data){http_response_code($code);echo json_encode($data);exit;}
$role=$_SESSION['role']??'';$userId=$_SESSION['user_id']??0;
if(empty($_SESSION['logged_in']))branch_reply(401,['ok'=>false,'error'=>'Sign in first.']);
if(!in_array($role,['admin','technician'],true))branch_reply(403,['ok'=>false,'error'=>'Access denied.']);
try{
    $q=geonet_pdo()->prepare('SELECT id FROM users WHERE id=? AND role=? AND is_active=1');$q->execute([$userId,$role]);
    if(!$q->fetchColumn())branch_reply(403,['ok'=>false,'error'=>'Active account required.']);
    geonet_ensure_mapping_schema();
    $method=$_SERVER['REQUEST_METHOD']??'GET';
    if($method==='POST'){
        $input=json_decode(file_get_contents('php://input'),true);
        if(!is_array($input))branch_reply(400,['ok'=>false,'error'=>'Expected a JSON object.']);
        $token=$input['csrfToken']??null;
        if(!is_string($token)||empty($_SESSION['profile_csrf_token'])||!hash_equals($_SESSION['profile_csrf_token'],$token))branch_reply(403,['ok'=>false,'error'=>'Refresh the page and try again.']);
        $action=$input['action']??null;if(!is_string($action))throw new InvalidArgumentException('Choose an action.');
        if($role==='admin'&&$action==='assign')geonet_assign_nap_branch($input['napId']??null,$input['technicianId']??null,$userId);
        elseif($role==='technician'){
            $id=filter_var($input['id']??null,FILTER_VALIDATE_INT);if(!$id)throw new InvalidArgumentException('Choose a NAP branch job.');
            geonet_nap_branch_action($id,$userId,$action,$input['note']??'');
        }else branch_reply(403,['ok'=>false,'error'=>'Your account cannot perform this action.']);
    }elseif($method!=='GET'){header('Allow: GET, POST');branch_reply(405,['ok'=>false,'error'=>'Method not allowed.']);}
    branch_reply(200,['ok'=>true,'jobs'=>geonet_nap_branch_jobs($role,$userId)]);
}catch(InvalidArgumentException $e){branch_reply(422,['ok'=>false,'error'=>$e->getMessage()]);}
catch(Throwable $e){error_log('NAP branch: '.$e->getMessage());branch_reply(500,['ok'=>false,'error'=>'Could not update the NAP branch repair.']);}
