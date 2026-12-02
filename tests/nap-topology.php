<?php
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$cfg=require dirname(__DIR__).'/config/database.php';if(!in_array($cfg['host'],['127.0.0.1','localhost','::1'],true))throw new RuntimeException('Local MySQL only.');
$db='geonet_topology_test_'.bin2hex(random_bytes(6));$server=new PDO('mysql:host='.$cfg['host'].';port='.$cfg['port'],$cfg['user'],$cfg['pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$server->exec("CREATE DATABASE `{$db}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");putenv('DB_NAME='.$db);
require dirname(__DIR__).'/includes/sms-inbox.php';require dirname(__DIR__).'/includes/outage-clusters.php';require dirname(__DIR__).'/includes/maintenance.php';
function topo_check($value,$message){if(!$value)throw new RuntimeException('FAIL: '.$message);echo 'PASS: '.$message.PHP_EOL;}
function topo_denied($callback,$message){try{$callback();}catch(InvalidArgumentException $e){topo_check(true,$message);return;}throw new RuntimeException('FAIL: '.$message);}
$process=null;$dir=null;$log=null;
try{
 $pdo=geonet_pdo();geonet_run_sql_file($pdo,dirname(__DIR__).'/sql/schema.sql');geonet_ensure_mapping_schema();geonet_ensure_sms_inbox_schema();
 $pdo->exec("INSERT INTO users(id,email,password_hash,display_name,role) VALUES(1,'admin@test.invalid','test','Admin','admin'),(2,'tech@test.invalid','test','Tech','technician')");
 $pdo->exec("INSERT INTO barangays(id,name,lat,lng) VALUES(1,'First',10,122),(2,'Second',11,123)");
 $pdo->exec("INSERT INTO network_assets(id,name,asset_type,barangay_id,lat,lng,map_pin_enabled) VALUES
 (1,'Mother-NAP-1','nap',1,10,122,1),(2,'B3-NAP-1','nap',1,10,122.001,1),(3,'B3-NAP-2','nap',2,10,122.002,1),
 (4,'Sibling NAP','nap',1,10.001,122,1),(5,'Mother-NAP-2','nap',2,11,123,1)");
 $insert=$pdo->prepare("INSERT INTO subscribers(id,public_id,nap_box_id,barangay_id,full_name,address,phone,plan_name,lat,lng,connected_on) VALUES(?,?,?,?,?,'Address',?,'Plan',10,122,CURRENT_DATE)");
 foreach([[1,2,1],[2,3,2],[3,4,1]] as [$id,$nap,$barangay])$insert->execute([$id,'SUB-'.(1000+$id),$nap,$barangay,'Subscriber '.$id,'0917000000'.$id]);
 $current=geonet_nap_topology();$suggestion=geonet_suggest_nap_topology($current,[1,5]);$byId=array_column($suggestion,null,'id');
 topo_check($byId[1]['upstream_kind']==='server'&&$byId[1]['upstream_slot']===1,'mother server connection defaults to slot 1');
 topo_check($byId[2]['parent_nap_id']===1&&$byId[3]['parent_nap_id']===2,'nearest-distance preview creates an outward chain');
 topo_check((int)$pdo->query('SELECT COUNT(*) FROM nap_topology')->fetchColumn()===0,'preview does not save connections');
 $save=function($nodes) {geonet_save_nap_topology(['nodes'=>$nodes,'version'=>geonet_topology_version(geonet_nap_topology()),'detection_mode'=>'occupied']);};
 $save($suggestion);
 topo_check(geonet_nap_link_slots(1)===3&&geonet_nap_link_slots(2)===2&&geonet_nap_link_slots(3)===1,'links consume one slot per endpoint and reserve server slot');
 $payload=geonet_payload();$nap=array_column($payload['landmarks'],null,'id')[2];topo_check($nap['occupiedSlots']===3&&$nap['availableSlots']===13,'map capacity includes subscriber and both NAP links');
 $before=geonet_nap_topology();$bad=$suggestion;$bad[1]['parent_slot']=1;
 topo_denied(fn()=>$save($bad),'server port cannot also host a downstream NAP');
 $bad=$suggestion;$bad[1]['parent_nap_id']=2;topo_denied(fn()=>$save($bad),'NAP cannot connect to itself');
 $bad=$suggestion;$bad[0]['upstream_kind']='nap';$bad[0]['parent_nap_id']=3;$bad[0]['parent_slot']=2;$bad[0]['upstream_slot']=1;
 topo_denied(fn()=>$save($bad),'cycles through multiple NAPs rejected');
 $bad=$suggestion;$bad[2]['upstream_kind']='server';$bad[2]['parent_nap_id']=null;$bad[2]['parent_slot']=null;
 topo_denied(fn()=>$save($bad),'ordinary NAP cannot directly connect to server');
 $bad=$suggestion;$bad[2]['upstream_slot']=17;topo_denied(fn()=>$save($bad),'invalid physical slot rejected');
 topo_check($before===geonet_nap_topology(),'failed save rolls back every topology change');
 $stale=['nodes'=>$suggestion,'version'=>geonet_topology_version($before)];$pdo->exec("UPDATE network_assets SET name='B3-NAP-2 renamed' WHERE id=3");
 topo_denied(fn()=>geonet_save_nap_topology($stale),'stale topology preview cannot overwrite changed network data');
 $sms=function($id,$command='DOWN'){return geonet_process_incoming_sms('0917000000'.$id,$command.' SUB-'.(1000+$id),bin2hex(random_bytes(8)),'simulation');};
 $sms(2);$clusters=geonet_report_clusters();
 topo_check(count($clusters)===1&&$clusters[0]['naps'][0]['id']===3,'all occupied leaf connections down localizes below six reports');
 $sms(1);$clusters=geonet_report_clusters();
 topo_check(count($clusters)===1&&$clusters[0]['naps'][0]['id']===2&&$clusters[0]['naps'][0]['downstreamNapIds']===[3],'fully affected child branch groups at B3-NAP-1 across barangays');
 topo_check($clusters[0]['reports']===2,'shared branch reports are not duplicated at downstream NAPs');
 $sms(3);$clusters=geonet_report_clusters();
 topo_check(count($clusters)===1&&$clusters[0]['naps'][0]['id']===1,'all occupied branches down groups at mother NAP');
 $sms(3,'RESTORED');$clusters=geonet_report_clusters();topo_check($clusters[0]['naps'][0]['id']===1&&$clusters[0]['restoration']['confirmed']===1,'one confirmation retains the original branch until the restoration threshold');
 $sms(1,'RESTORED');$clusters=geonet_report_clusters();topo_check($clusters[0]['naps'][0]['id']===1&&$clusters[0]['restoration']['confirmed']===2,'small branch requires all three affected subscribers to confirm');
 $sms(2,'RESTORED');topo_check(!geonet_report_clusters(),'restoring all reports clears topology highlights');
 // Central dispatch keeps one work item for the shared physical branch.
 $pdo->exec("INSERT INTO technicians(id,public_id,user_id,full_name,phone,job_title,photo_initials) VALUES(1,'TECH-TEST',2,'Test Technician','09179999999','Technician','TT')");
 $sms(1);$sms(2);
 $reportIds=$pdo->query("SELECT id FROM service_interruptions WHERE status<>'resolved' ORDER BY subscriber_id")->fetchAll(PDO::FETCH_COLUMN);
 topo_denied(fn()=>geonet_interruption_action($reportIds[0],'admin',1,'assign',['technicianId'=>1]),'branch member cannot be assigned separately');
 topo_denied(fn()=>geonet_assign_nap_branch(1,1,1),'healthy upstream NAP cannot be assigned as the failed branch');
 $jobId=geonet_assign_nap_branch(2,1,1);
 topo_check(count(geonet_nap_branch_jobs('technician',2))===1,'two reports create one technician NAP branch assignment');
 topo_check(count(array_filter(geonet_interruption_list('technician',2),fn($r)=>!empty($r['branch'])))===2,'branch members identify their central NAP');
 topo_denied(fn()=>geonet_interruption_action($reportIds[0],'technician',2,'accept'),'technician cannot update a branch member separately');
 topo_denied(fn()=>geonet_nap_branch_action($jobId,2,'decline'),'declining a branch requires a reason');
 geonet_nap_branch_action($jobId,2,'decline','Need another technician');
 topo_check(geonet_nap_branch_jobs()[0]['status']==='returned'&&(int)$pdo->query("SELECT COUNT(*) FROM service_interruptions WHERE status='reported'")->fetchColumn()===2,'declining returns the complete branch for centralized reassignment');
 topo_check(geonet_assign_nap_branch(2,1,1)===$jobId,'reassignment reuses one central branch job');
 geonet_nap_branch_action($jobId,2,'accept');geonet_nap_branch_action($jobId,2,'en_route');geonet_nap_branch_action($jobId,2,'complete');
 topo_denied(fn()=>geonet_assign_nap_branch(2,1,1),'branch reassignment cannot reset subscriber confirmation deadlines');
 topo_check((int)$pdo->query("SELECT COUNT(*) FROM service_interruptions WHERE status='awaiting_confirmation'")->fetchColumn()===2,'one branch completion starts separate subscriber confirmation windows');
 require_once dirname(__DIR__).'/includes/completion-sms.php';geonet_ensure_completion_sms();
 $completion=geonet_completion_assignments(2);
 topo_check(count($completion)===1&&$completion[0]['kind']==='nap_branch'&&count($completion[0]['recipients'])===2,'completion SMS groups branch recipients without duplicate individual work items');
 $firstDeadline=$pdo->query("SELECT confirmation_due_at FROM service_interruptions WHERE status='awaiting_confirmation' AND subscriber_id=1")->fetchColumn();
 $sms(2);$reopened=geonet_nap_branch_jobs();topo_check($reopened[0]['status']==='accepted','still-down response reopens the centralized branch repair');
 geonet_nap_branch_action($jobId,2,'en_route');geonet_nap_branch_action($jobId,2,'complete');
 topo_check($pdo->query("SELECT confirmation_due_at FROM service_interruptions WHERE status='awaiting_confirmation' AND subscriber_id=1")->fetchColumn()===$firstDeadline,'retrying the branch preserves other subscribers existing confirmation deadlines');
 $sms(1,'RESTORED');
 topo_check(count(geonet_nap_branch_jobs())===1&&geonet_nap_branch_jobs()[0]['open_count']===1,'one subscriber restoration keeps the central job for remaining reports');
 $sms(2,'RESTORED');topo_check(!geonet_nap_branch_jobs(),'central branch job closes when all affected subscribers restore');
 $pdo->exec("UPDATE subscribers SET status='offline' WHERE id=2");topo_check(!geonet_report_clusters(),'offline record without active report does not mark a branch down');
 // Empty sibling on mother 2 remains unknown, not a false outage.
 topo_check(!geonet_topology_outage_evidence()['clusters'],'empty NAPs and unused slots do not create outages');
 $pending=$pdo->prepare("INSERT INTO subscription_requests(full_name,email,password_hash,barangay_id,nap_box_id,address,phone,plan_name,lat,lng) VALUES('Pending',?,'test',1,2,'Address','09170000000','Plan',10,122)");
 for($i=0;$i<13;$i++)$pending->execute(['pending'.$i.'@test.invalid']);
 $edit=['name'=>'Subscriber 3','barangay'=>'First','address'=>'Address','phone'=>'09170000003','plan'=>'Plan','status'=>'online','nap_box_id'=>2];
 topo_denied(fn()=>geonet_update_subscriber('SUB-1003',$edit),'subscriber reassignment cannot consume reserved network link slots');
 $bad=$suggestion;$bad[3]['parent_nap_id']=2;$bad[3]['parent_slot']=3;
 topo_denied(fn()=>$save($bad),'new topology links cannot overfill occupied capacity');
 topo_denied(fn()=>geonet_delete_nap_pin(1),'connected mother NAP cannot be deleted');
 $pdo->exec('DELETE FROM subscription_requests');
 // Edit the mother server slot without changing downstream reservations.
 $edited=geonet_nap_topology();$edited[0]['upstream_slot']=8;$save($edited);
 topo_check(geonet_nap_topology()[0]['upstream_slot']===8,'mother server slot can be edited');
 $snapshot=function()use($pdo){$state=[];foreach(['subscribers','users','service_interruptions','service_interruption_events','sms_logs','notifications'] as $table)$state[$table]=$pdo->query('SELECT * FROM '.$table.' ORDER BY id')->fetchAll();$state['topology']=$pdo->query('SELECT * FROM nap_topology ORDER BY nap_id')->fetchAll();return $state;};
 $baseline=$snapshot();$_SESSION=['role'=>'admin'];
 geonet_update_nap_mock(['action'=>'toggle','enabled'=>true]);$mock=geonet_payload();
 $fake=array_values(array_filter($mock['subscribers'],fn($s)=>!empty($s['mock'])));
 topo_check(count($fake)===69&&$mock['napMock']['subscribersAdded']===69,'map mock mode fills only unused subscriber capacity');
 foreach($mock['landmarks'] as $nap)if($nap['type']==='nap')topo_check($nap['occupiedSlots']===16,'mock fills free capacity after reserving links on '.$nap['name']);
 topo_check(!in_array(8,array_column(array_filter($fake,fn($s)=>$s['napBoxId']===1),'mockSlot'),true),'mock subscribers do not occupy the configured mother server slot');
 topo_check(array_column($fake,'name')===array_column(array_filter(geonet_payload()['subscribers'],fn($s)=>!empty($s['mock'])),'name'),'mock subscriber identities remain stable across refreshes');
 geonet_update_nap_mock(['action'=>'down','napId'=>2]);$down=geonet_payload();
 topo_check(count($down['reportClusters'])===1&&$down['reportClusters'][0]['naps'][0]['id']===2,'mock branch outage uses the same upstream localization rules');
 topo_check($down['napMock']['downNapIds']===[2,3],'mock outage follows downstream connections');
 geonet_update_nap_mock(['action'=>'restore','napId'=>2]);topo_check(!geonet_payload()['reportClusters'],'restoring mock branch clears simulated outage evidence');
 topo_check($snapshot()===$baseline,'mock actions do not change real subscribers, reports, accounts, notifications, SMS or topology');
 $_SESSION['role']='technician';topo_check(count(geonet_payload()['subscribers'])===3,'another role never sees administrator mock subscribers');$_SESSION['role']='admin';
 geonet_update_nap_mock(['action'=>'toggle','enabled'=>false]);$live=geonet_payload();
 topo_check(!$live['napMock']['enabled']&&count($live['subscribers'])===3&&!isset($_SESSION['nap_map_mock']),'turning mock mode off removes every temporary subscriber and scenario');
 topo_check($snapshot()===$baseline,'turning mock mode off preserves every live record');$_SESSION=[];
 $socket=stream_socket_server('tcp://127.0.0.1:0',$errno,$error);$address=stream_socket_get_name($socket,false);fclose($socket);$log=tempnam(sys_get_temp_dir(),'topology-');$dir=sys_get_temp_dir().'/topology-sessions-'.bin2hex(random_bytes(6));mkdir($dir);
 $sessions=[];foreach([1=>'admin',2=>'technician'] as $uid=>$role){$sid=bin2hex(random_bytes(16));$session='';foreach(['logged_in'=>true,'user_id'=>$uid,'role'=>$role,'display_name'=>'Test','profile_csrf_token'=>'test-csrf'] as $k=>$v)$session.=$k.'|'.serialize($v);file_put_contents($dir.'/sess_'.$sid,$session);$sessions[$uid]=$sid;}
 $process=proc_open([PHP_BINARY,'-d','session.save_path='.$dir,'-S',$address,'-t',dirname(__DIR__)],[0=>['pipe','r'],1=>['file',$log,'a'],2=>['file',$log,'a']],$pipes);fclose($pipes[0]);for($i=0;$i<30;$i++){$probe=@stream_socket_client('tcp://'.$address,$errno,$error,.1);if($probe){fclose($probe);break;}usleep(100000);}
 putenv('TOPOLOGY_TEST_BASE=http://'.$address);putenv('TOPOLOGY_TEST_ADMIN='.$sessions[1]);putenv('TOPOLOGY_TEST_TECH='.$sessions[2]);
 $browser=proc_open(['node',dirname(__DIR__).'/tests/nap-topology-ui.cjs'],[0=>['pipe','r'],1=>STDOUT,2=>STDERR],$p);fclose($p[0]);topo_check(proc_close($browser)===0,'topology browser and API permissions checks pass');
}finally{
 if(is_resource($process)&&isset($address,$sessions[1])){
  $context=stream_context_create(['http'=>['method'=>'POST','header'=>"Content-Type: application/json\r\nCookie: PHPSESSID=".$sessions[1]."\r\n",'content'=>json_encode(['action'=>'stop','csrfToken'=>'test-csrf']),'ignore_errors'=>true,'timeout'=>10]]);
  @file_get_contents('http://'.$address.'/api/system-mock.php',false,$context);
 }
 if(is_resource($process)){proc_terminate($process);proc_close($process);}if($dir){foreach(glob($dir.'/sess_*') as $f)unlink($f);rmdir($dir);}if($log)unlink($log);
 if(!preg_match('/^geonet_topology_test_[a-f0-9]{12}$/D',$db))throw new RuntimeException('Unsafe test database');$server->exec("DROP DATABASE `{$db}`");echo "Temporary test database removed.\n";
}
