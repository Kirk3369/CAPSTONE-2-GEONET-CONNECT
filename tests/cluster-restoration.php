<?php
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$cfg=require dirname(__DIR__).'/config/database.php';
if(!in_array($cfg['host'],['127.0.0.1','localhost','::1'],true))throw new RuntimeException('Local MySQL only.');
$db='geonet_restoration_test_'.bin2hex(random_bytes(6));
$server=new PDO('mysql:host='.$cfg['host'].';port='.$cfg['port'],$cfg['user'],$cfg['pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$server->exec("CREATE DATABASE `{$db}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");putenv('DB_NAME='.$db);
require dirname(__DIR__).'/includes/sms-inbox.php';
function restoration_check($condition,$message){if(!$condition)throw new RuntimeException('FAIL: '.$message);echo 'PASS: '.$message.PHP_EOL;}
try{
    $pdo=geonet_pdo();geonet_run_sql_file($pdo,dirname(__DIR__).'/sql/schema.sql');geonet_ensure_mapping_schema();geonet_ensure_sms_inbox_schema();
    $pdo->exec("INSERT INTO users(id,email,password_hash,display_name,role) VALUES(1,'admin@test.invalid','test','Admin','admin'),(2,'subscriber@test.invalid','test','Subscriber','subscriber')");
    $pdo->exec("INSERT INTO barangays(id,name,lat,lng) VALUES(1,'First',10,122),(2,'Small',11,123)");
    $pdo->exec("INSERT INTO network_assets(id,name,asset_type,barangay_id,lat,lng) VALUES(1,'NAP large','nap',1,10,122),(2,'NAP small','nap',2,11,123)");
    $pdo->exec("INSERT INTO nap_topology(nap_id,is_mother,upstream_kind,upstream_slot) VALUES(1,1,'server',1),(2,1,'server',1)");
    $q=$pdo->prepare("INSERT INTO subscribers(id,public_id,user_id,nap_box_id,barangay_id,full_name,address,phone,plan_name,lat,lng,connected_on) VALUES(?,?,?,?,?,?,'Address',?,'Plan',10,122,CURRENT_DATE)");
    for($id=1;$id<=9;$id++)$q->execute([$id,'SUB-'.(1000+$id),$id===2?2:null,$id<=6?1:2,$id<=6?1:2,'Subscriber '.$id,'0917000000'.$id]);
    $sms=function($id,$command='DOWN'){return geonet_process_incoming_sms('0917000000'.$id,$command.' SUB-'.(1000+$id),bin2hex(random_bytes(8)),'simulation');};
    for($id=1;$id<=6;$id++)$sms($id);
    $cluster=geonet_report_clusters()[0];$incident=$cluster['restoration']['incidentId'];
    restoration_check($cluster['restoration']['required']===5&&$cluster['restoration']['confirmed']===0,'six affected subscribers require five explicit confirmations');
    $pdo->exec("UPDATE service_interruptions SET status='awaiting_confirmation',completed_at=NOW(),confirmation_due_at=DATE_SUB(NOW(),INTERVAL 1 SECOND) WHERE status<>'resolved'");
    restoration_check(geonet_expire_interruption_confirmations()===0,'timeouts cannot restore clustered subscribers before five confirmations');
    restoration_check(geonet_report_clusters()[0]['restoration']['confirmed']===0,'technician completion and expired deadlines do not count as confirmation');
    $sms(1,'RESTORED');$sms(1,'RESTORED');
    restoration_check(geonet_report_clusters()[0]['restoration']['confirmed']===1,'repeated RESTORED messages count one distinct subscriber');
    $report=$pdo->query("SELECT id FROM service_interruptions WHERE subscriber_id=2 AND status<>'resolved'")->fetchColumn();
    geonet_interruption_action($report,'subscriber',2,'confirm');
    restoration_check(geonet_report_clusters()[0]['restoration']['confirmed']===2,'portal confirmations count alongside registered SMS confirmations');
    $sms(3,'RESTORED');$sms(4,'RESTORED');
    restoration_check(geonet_report_clusters()[0]['restoration']['confirmed']===4,'four confirmations retain the cluster despite falling below the detection threshold');
    $sms(1);
    restoration_check(geonet_report_clusters()[0]['restoration']['confirmed']===3,'a new DOWN withdraws that subscriber confirmation while the incident is active');
    $sms(1,'RESTORED');$sms(5,'RESTORED');
    restoration_check(!geonet_report_clusters(),'the fifth distinct subscriber restores the cluster');
    restoration_check($pdo->query('SELECT status FROM subscribers WHERE id=6')->fetchColumn()==='offline','restoring the cluster does not falsely mark an unconfirmed subscriber online');
    restoration_check(geonet_expire_interruption_confirmations()===1,'existing expired individual repair can close after the cluster reaches five confirmations');
    restoration_check(geonet_cluster_confirmation_progress($incident)['confirmed']===5,'automatic closure never adds an explicit subscriber vote');
    for($id=1;$id<=6;$id++)$sms($id);
    restoration_check(geonet_report_clusters()[0]['restoration']['confirmed']===0,'a later incident cannot reuse confirmations from a previous outage');
    for($id=1;$id<=5;$id++)$sms($id,'RESTORED');
    restoration_check(!geonet_report_clusters(),'five confirmations restore a later incident independently');
    for($id=7;$id<=9;$id++)$sms($id);
    restoration_check(geonet_report_clusters()[0]['restoration']['required']===3,'a branch with fewer than five subscribers requires every affected subscriber');
    $sms(7,'RESTORED');$sms(8,'RESTORED');
    restoration_check(geonet_report_clusters()[0]['restoration']['confirmed']===2,'two confirmations cannot restore a three-subscriber branch');
    $sms(9,'RESTORED');restoration_check(!geonet_report_clusters(),'all three confirmations restore the smaller branch');
}finally{
    if(!preg_match('/^geonet_restoration_test_[a-f0-9]{12}$/D',$db))throw new RuntimeException('Unsafe test database');
    $server->exec("DROP DATABASE `{$db}`");echo "Temporary test database removed.\n";
}
