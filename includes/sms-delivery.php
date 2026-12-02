<?php
require_once __DIR__ . '/geonet.php';

function geonet_sms_delivery_phone($phone)
{
    $digits=preg_replace('/\D/','',(string)$phone);
    if (preg_match('/^09\d{9}$/D',$digits)) $digits='63'.substr($digits,1);
    elseif (preg_match('/^9\d{9}$/D',$digits)) $digits='63'.$digits;
    return preg_match('/^639\d{9}$/D',$digits) ? $digits : null;
}

// Provider acceptance is queued, never proof of carrier delivery. Never retry
// ambiguous failures automatically: the gateway may already have accepted them.
function geonet_deliver_sms($config, $phones, $message)
{
    if (empty($config['enabled'])) throw new InvalidArgumentException('SMS is disabled in administrator Settings.');
    if(geonet_system_mock_enabled())return ['status'=>'logged','note'=>'System mock mode; no carrier send.'];
    if (!empty($config['mock_mode'])) return ['status'=>'logged','note'=>'Mock mode; no carrier send.'];
    if (empty($config['username']) || empty($config['password'])) throw new InvalidArgumentException('SMSGate credentials are not configured.');
    if (!function_exists('curl_init')) throw new RuntimeException('The PHP cURL extension is required for live SMS.');
    $request=['textMessage'=>['text'=>$message],'phoneNumbers'=>array_map(fn($phone)=>'+'.$phone,$phones)];
    if ($config['device_id']!=='') $request['deviceId']=$config['device_id'];
    $ch=curl_init('https://api.sms-gate.app/3rdparty/v1/messages');
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,CURLOPT_HTTPAUTH=>CURLAUTH_BASIC,
        CURLOPT_USERPWD=>$config['username'].':'.$config['password'],CURLOPT_HTTPHEADER=>['Content-Type: application/json','Accept: application/json'],
        CURLOPT_POSTFIELDS=>json_encode($request),CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>30,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2]);
    $response=curl_exec($ch); $httpCode=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
    if ($response===false) return ['status'=>'unknown','note'=>'No response from SMSGate. Check its dashboard before retrying.'];
    if ($httpCode<200 || $httpCode>=300) return ['status'=>($httpCode>=500 || $httpCode===408)?'unknown':'failed','note'=>'SMSGate returned HTTP '.$httpCode.'. Check credentials, device status and dashboard.'];
    $data=json_decode($response,true);
    if (!is_array($data) || !is_string($data['id']??null) || $data['id']==='') return ['status'=>'unknown','note'=>'SMSGate returned no message ID. Check its dashboard before retrying.'];
    return ['status'=>'queued','note'=>'SMSGate message ID: '.substr($data['id'],0,100).'. Queued; check the SMSGate dashboard for delivery.'];
}
