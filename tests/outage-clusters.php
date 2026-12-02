<?php
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
$config=require dirname(__DIR__).'/config/database.php';
if (!in_array($config['host'],['127.0.0.1','localhost','::1'],true)) throw new RuntimeException('Local MySQL only.');
$testDb='geonet_clusters_test_'.bin2hex(random_bytes(6));
$server=new PDO('mysql:host='.$config['host'].';port='.$config['port'],$config['user'],$config['pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$server->exec("CREATE DATABASE `{$testDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");putenv('DB_NAME='.$testDb);
require dirname(__DIR__).'/includes/sms-inbox.php';
require dirname(__DIR__).'/includes/completion-sms.php';
require dirname(__DIR__).'/includes/outage-clusters.php';
function cluster_check($value,$message) {if(!$value)throw new RuntimeException('FAIL: '.$message);echo 'PASS: '.$message.PHP_EOL;}
$process=null;$sessionDirectory=null;$httpLog=null;
try {
    $pdo=geonet_pdo();geonet_run_sql_file($pdo,dirname(__DIR__).'/sql/schema.sql');geonet_ensure_mapping_schema();geonet_ensure_sms_inbox_schema();
    $pdo->exec("SET SESSION sql_mode='STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION'");
    $pdo->exec("INSERT INTO users(id,email,password_hash,display_name,role) VALUES(1,'admin@test.invalid','test','Admin','admin')");
    $pdo->exec("INSERT INTO barangays(id,name,lat,lng) VALUES(1,'First',10,122),(2,'Second',11,123)");
    $pdo->exec("INSERT INTO network_assets(id,name,asset_type,barangay_id,lat,lng) VALUES(1,'NAP one <test>','nap',1,10.001,122.001),(2,'NAP two','nap',1,10.002,122.002),(3,'NAP three','nap',2,11.001,123.001)");
    $insert=$pdo->prepare("INSERT INTO subscribers(id,public_id,barangay_id,nap_box_id,full_name,address,phone,plan_name,lat,lng,connected_on,map_pin_enabled) VALUES(?,?,?,?,?,'Address',?,'Plan',10,122,CURRENT_DATE,0)");
    for($i=1;$i<=18;$i++)$insert->execute([$i,'SUB-'.(1000+$i),$i<=12?1:2,$i<=6?1:($i<=12?2:3),'Subscriber '.$i,'0917'.str_pad((string)$i,7,'0',STR_PAD_LEFT)]);
    $sms=function($id,$command='DOWN') {return geonet_process_incoming_sms('0917'.str_pad((string)$id,7,'0',STR_PAD_LEFT),$command.' SUB-'.(1000+$id),bin2hex(random_bytes(8)),'simulation');};
    $pdo->exec("UPDATE subscribers SET status='offline' WHERE id=7");
    cluster_check(!geonet_report_clusters(),'offline status without reports does not trigger a cluster');
    for($i=1;$i<=5;$i++)$sms($i);
    cluster_check(!geonet_report_clusters(),'five reports do not reach the more-than-five threshold');
    $sms(6);$clusters=geonet_report_clusters();
    cluster_check(count($clusters)===1 && $clusters[0]['reports']===6,'six distinct active reports in one barangay create a cluster');
    cluster_check($clusters[0]['suspectedNapCount']===1 && $clusters[0]['naps'][0]['id']===1 && $clusters[0]['naps'][0]['suspected'],'shared NAP is identified as suspected');
    cluster_check($clusters[0]['naps'][0]['lat']===10.001 && $clusters[0]['naps'][0]['lng']===122.001,'localization uses actual NAP coordinates');
    for($i=0;$i<6;$i++)$sms(1);
    cluster_check(geonet_report_clusters()[0]['reports']===6,'repeated DOWN texts count one connection');
    $pdo->exec("INSERT INTO service_interruptions(subscriber_id,status) VALUES(1,'reported')");
    cluster_check(geonet_report_clusters()[0]['reports']===6,'multiple report rows for one connection do not inflate the cluster');
    $pdo->exec("UPDATE service_interruptions SET status='resolved' WHERE subscriber_id=1 AND active_subscriber_id IS NULL");
    $sms(1,'RESTORED');
    cluster_check(geonet_report_clusters()[0]['restoration']['confirmed']===1&&geonet_report_clusters()[0]['restoration']['required']===5,'one restoration retains the cluster below its original detection threshold');
    $sms(1);
    cluster_check(geonet_report_clusters()[0]['reports']===6,'a later active report counts without counting resolved history');
    $pdo->exec('UPDATE subscribers SET nap_box_id=2 WHERE id=6');$cluster=geonet_report_clusters()[0];
    cluster_check($cluster['reports']===6 && $cluster['suspectedNapCount']===0 && count($cluster['naps'])===2,'split NAP assignments keep a barangay alert without falsely pinpointing one NAP');
    $pdo->exec('UPDATE subscribers SET nap_box_id=NULL WHERE id=6');$cluster=geonet_report_clusters()[0];
    cluster_check($cluster['unassignedReports']===1 && $cluster['suspectedNapCount']===0,'unassigned reporting connection is counted without guessing a NAP');
    $pdo->exec('UPDATE subscribers SET nap_box_id=3 WHERE id=6');$cluster=geonet_report_clusters()[0];
    cluster_check($cluster['unassignedReports']===1,'NAP assigned to another barangay is not incorrectly localized');
    $pdo->exec('UPDATE subscribers SET nap_box_id=1 WHERE id=6');
    for($i=7;$i<=12;$i++)$sms($i);
    $cluster=geonet_report_clusters()[0];
    cluster_check($cluster['reports']===12 && $cluster['suspectedNapCount']===2,'two qualifying NAPs are both marked as suspected');
    for($i=13;$i<=17;$i++)$sms($i);
    cluster_check(count(geonet_report_clusters())===1,'reports from different barangays are not combined');
    $sms(18);
    cluster_check(count(geonet_report_clusters())===2,'each barangay has an independent threshold');
    $pdo->exec("UPDATE service_interruptions SET status='awaiting_confirmation',completed_at=NOW(),confirmation_due_at=DATE_ADD(NOW(),INTERVAL 5 HOUR) WHERE subscriber_id<=6 AND status<>'resolved'");
    cluster_check(geonet_report_clusters()[0]['reports']===12,'technician completion alone does not clear reports awaiting subscriber confirmation');
    $payload=geonet_payload();
    cluster_check(count($payload['reportClusters'])===2 && $payload['reportClusterThreshold']===6,'network payload exposes current clusters and threshold');
    cluster_check(count($pdo->query('SELECT id FROM outages')->fetchAll())===0,'report clustering does not manufacture legacy outage records or close subscriber repairs');
    $socket=stream_socket_server('tcp://127.0.0.1:0',$errno,$error);$address=stream_socket_get_name($socket,false);fclose($socket);
    $httpLog=tempnam(sys_get_temp_dir(),'geonet-clusters-');$sessionDirectory=sys_get_temp_dir().'/geonet-cluster-sessions-'.bin2hex(random_bytes(6));mkdir($sessionDirectory);
    $sid=bin2hex(random_bytes(16));$session='';
    foreach(['logged_in'=>true,'user_id'=>1,'role'=>'admin','display_name'=>'Admin','profile_csrf_token'=>'test-csrf'] as $key=>$value)$session.=$key.'|'.serialize($value);
    file_put_contents($sessionDirectory.'/sess_'.$sid,$session);
    $process=proc_open([PHP_BINARY,'-d','session.save_path='.$sessionDirectory,'-S',$address,'-t',dirname(__DIR__)],[0=>['pipe','r'],1=>['file',$httpLog,'a'],2=>['file',$httpLog,'a']],$pipes);fclose($pipes[0]);
    for($i=0;$i<30;$i++){$probe=@stream_socket_client('tcp://'.$address,$errno,$error,.1);if($probe){fclose($probe);break;}usleep(100000);}
    putenv('CLUSTER_TEST_BASE=http://'.$address);putenv('CLUSTER_TEST_SESSION='.$sid);
    $browser=proc_open(['node',dirname(__DIR__).'/tests/outage-clusters-ui.cjs'],[0=>['pipe','r'],1=>STDOUT,2=>STDERR],$browserPipes);fclose($browserPipes[0]);
    cluster_check(proc_close($browser)===0,'browser cluster cards, NAP localization and refresh checks pass');
    $pdo->exec("UPDATE service_interruptions SET confirmation_due_at=DATE_SUB(NOW(),INTERVAL 1 SECOND) WHERE subscriber_id<=6 AND status='awaiting_confirmation'");
    geonet_expire_interruption_confirmations();$cluster=geonet_report_clusters()[0];
    cluster_check($cluster['reports']===12&&$cluster['restoration']['confirmed']===0,'automatic timeouts cannot restore a cluster without subscriber confirmations');
    for($i=7;$i<=18;$i++)$sms($i,'RESTORED');
    geonet_expire_interruption_confirmations();
    cluster_check(!geonet_report_clusters(),'five confirmations restore each cluster and release expired individual repairs');
    echo "PASS: incoming reports and completion SMS modules can load together.\n";
    $edit=['name'=>'Subscriber 1','barangay'=>'First','address'=>'Address','phone'=>'09170000001','plan'=>'Plan','status'=>'online','nap_box_id'=>'2'];
    $assignment=fn()=>$pdo->query('SELECT nap_box_id FROM subscribers WHERE id=1')->fetchColumn();
    geonet_update_subscriber('SUB-1001',$edit);
    cluster_check((int)$assignment()===2,'subscriber can be reassigned to another NAP in the barangay');
    geonet_update_subscriber('SUB-1001',array_replace($edit,['nap_box_id'=>'']));
    cluster_check($assignment()===null,'subscriber NAP assignment can be removed');
    geonet_update_subscriber('SUB-1001',array_replace($edit,['nap_box_id'=>'1']));
    $before=$pdo->query('SELECT lat,lng FROM subscribers WHERE id=1')->fetch();
    foreach(['3','999','invalid','0','-1'] as $invalid) {
        try {geonet_update_subscriber('SUB-1001',array_replace($edit,['nap_box_id'=>$invalid]));throw new RuntimeException('Invalid NAP accepted');}
        catch(InvalidArgumentException $e){cluster_check((int)$assignment()===1,'invalid or wrong-barangay NAP rejected: '.$invalid);}
    }
    $pending=$pdo->prepare("INSERT INTO subscription_requests(full_name,email,password_hash,barangay_id,nap_box_id,address,phone,plan_name,lat,lng) VALUES('Pending',?,'test',1,2,'Address','09170000000','Plan',10,122)");
    for($i=0;$i<10;$i++)$pending->execute(['pending'.$i.'@test.invalid']);
    try {geonet_update_subscriber('SUB-1001',$edit);throw new RuntimeException('Full NAP accepted');}
    catch(InvalidArgumentException $e){cluster_check((int)$assignment()===1,'NAP capacity includes pending connection requests');}
    geonet_update_subscriber('SUB-1007',array_replace($edit,['name'=>'Subscriber 7','nap_box_id'=>'2']));
    cluster_check((int)$pdo->query('SELECT nap_box_id FROM subscribers WHERE id=7')->fetchColumn()===2,'existing assignment can be retained when its NAP is full');
    $pdo->exec('DELETE FROM subscription_requests');
    geonet_update_subscriber('SUB-1001',$edit);
    cluster_check($before===$pdo->query('SELECT lat,lng FROM subscribers WHERE id=1')->fetch(),'reassignment preserves the subscriber map coordinates');
    $payload=geonet_payload();$nap=array_values(array_filter($payload['landmarks'],fn($item)=>(int)$item['id']===2))[0];
    cluster_check($nap['subscriberCount']===7,'NAP subscriber count refreshes after reassignment');
} finally {
    if(is_resource($process)){proc_terminate($process);proc_close($process);}
    if($sessionDirectory){foreach(glob($sessionDirectory.'/sess_*') as $file)unlink($file);rmdir($sessionDirectory);}
    if($httpLog && is_file($httpLog))unlink($httpLog);
    if(!preg_match('/^geonet_clusters_test_[a-f0-9]{12}$/D',$testDb))throw new RuntimeException('Unsafe test database name');
    $server->exec("DROP DATABASE `{$testDb}`");echo "Temporary test database removed.\n";
}
