<?php
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$cfg=require dirname(__DIR__).'/config/database.php';if(!in_array($cfg['host'],['127.0.0.1','localhost','::1'],true))throw new RuntimeException('Local MySQL only.');
$db='geonet_system_test_'.bin2hex(random_bytes(6));$server=new PDO('mysql:host='.$cfg['host'].';port='.$cfg['port'],$cfg['user'],$cfg['pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$server->exec("CREATE DATABASE `{$db}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");putenv('DB_NAME='.$db);
require dirname(__DIR__).'/includes/geonet.php';require dirname(__DIR__).'/includes/sms-inbox.php';require dirname(__DIR__).'/includes/maintenance.php';require dirname(__DIR__).'/includes/announcements.php';require dirname(__DIR__).'/includes/completion-sms.php';require dirname(__DIR__).'/includes/settings.php';
function mock_check($value,$message){if(!$value)throw new RuntimeException('FAIL: '.$message);echo 'PASS: '.$message.PHP_EOL;}
$process=null;$dir=null;$log=null;
try{
 $live=geonet_live_pdo();geonet_run_sql_file($live,dirname(__DIR__).'/sql/schema.sql');geonet_ensure_mapping_schema();geonet_ensure_work_orders();geonet_ensure_announcements();geonet_ensure_completion_sms();geonet_ensure_sms_inbox_schema();
 $live->exec("INSERT INTO users(id,email,password_hash,display_name,role) VALUES(1,'admin@test.invalid','test','Live Admin','admin'),(2,'sub@test.invalid','test','Live Subscriber','subscriber')");
 $live->exec("INSERT INTO barangays(id,name,lat,lng) VALUES(1,'First',10,122)");
 $live->exec("INSERT INTO network_assets(id,name,asset_type,barangay_id,lat,lng,map_pin_enabled) VALUES(1,'Mother-NAP-1','nap',1,10,122,1),(2,'Branch NAP','nap',1,10.001,122,1)");
 $live->exec("INSERT INTO nap_topology(nap_id,is_mother,upstream_kind,parent_nap_id,upstream_slot,parent_slot) VALUES(1,1,'server',NULL,1,NULL),(2,0,'nap',1,1,2)");
 $live->exec("INSERT INTO subscribers(id,public_id,user_id,barangay_id,nap_box_id,full_name,address,phone,plan_name,status,lat,lng,connected_on,map_pin_enabled) VALUES(1,'SUB-1001',2,1,1,'Live Subscriber','Live address','09170000001','Plan','online',10,122,CURRENT_DATE,1)");
 geonet_set_setting('smsgate_password','live-secret');geonet_set_setting('smsgate_username','live-user');geonet_set_setting('sms_provider','smsgate');geonet_set_setting('sms_mock_mode','0');
 $snapshot=function()use($live){$data=[];foreach($live->query("SHOW FULL TABLES WHERE Table_type='BASE TABLE'")->fetchAll(PDO::FETCH_NUM) as [$table]){$rows=$live->query('SELECT * FROM `'.$table.'`')->fetchAll();usort($rows,fn($a,$b)=>strcmp(json_encode($a),json_encode($b)));$data[$table]=$rows;}return $data;};
 $baseline=$snapshot();$_SESSION=['logged_in'=>true,'user_id'=>1,'username'=>'admin@test.invalid','display_name'=>'Live Admin','role'=>'admin','profile_csrf_token'=>'test-csrf'];
 geonet_start_system_mock();$sandbox=$_SESSION['system_mock']['database'];$pdo=geonet_pdo();
 mock_check($pdo->query('SELECT DATABASE()')->fetchColumn()===$sandbox && $sandbox!==$db,'all application queries route to a separate mock database');
 mock_check($live->query('SELECT DATABASE()')->fetchColumn()===$db,'live connection remains pinned to the original database');
 mock_check(geonet_setting('smsgate_password')===''&&geonet_setting('smsgate_username')==='','gateway secrets are removed from the mock copy');
 mock_check(geonet_sms_config()['mock_mode']===true,'system mock forces SMS mock mode even when live is configured');
 mock_check(count($_SESSION['system_mock']['synthetic_ids'])===27,'sample application reserves capacity before test subscribers fill remaining slots');
 mock_check((int)$pdo->query('SELECT COUNT(*) FROM subscribers')->fetchColumn()===28,'mock subscribers are usable records in the isolated copy');
 foreach(['subscription_requests','maintenance_work_orders','announcements','jobs','tickets'] as $table)mock_check((int)$pdo->query('SELECT COUNT(*) FROM '.$table)->fetchColumn()>0,'mock environment has sample '.$table);
 geonet_rename_nap_box(1,'Mock renamed mother');mock_check($live->query('SELECT name FROM network_assets WHERE id=1')->fetchColumn()==='Mother-NAP-1','editing a NAP name cannot change live topology');
 geonet_save_restoration_settings(['minutes'=>2]);mock_check(geonet_restoration_confirmation_minutes()===2,'settings are editable inside mock mode');
 geonet_update_subscriber('SUB-1001',['name'=>'Mock edited subscriber','barangay'=>'First','address'=>'Changed in mock','phone'=>'09170000001','plan'=>'Mock plan','status'=>'online','nap_box_id'=>1]);
 mock_check($live->query('SELECT full_name FROM subscribers WHERE id=1')->fetchColumn()==='Live Subscriber','existing subscriber edits remain in mock copy');
 $sample=$pdo->query("SELECT * FROM subscribers WHERE full_name LIKE 'Mock %' AND id<>1 ORDER BY id LIMIT 1")->fetch();
 geonet_process_incoming_sms($sample['phone'],'DOWN '.$sample['public_id'],'system-test-down','simulation');$report=(int)$pdo->query('SELECT MAX(id) FROM service_interruptions')->fetchColumn();
 $tech=$pdo->query("SELECT * FROM technicians WHERE full_name='Mock Technician'")->fetch();
 geonet_interruption_action($report,'admin',1,'assign',['technicianId'=>$tech['id']]);
 mock_check(geonet_switch_system_mock_user($tech['user_id'])==='technician.php'&&$_SESSION['role']==='technician','mock role switching opens technician workflows');
 geonet_interruption_action($report,'technician',$tech['user_id'],'accept');geonet_interruption_action($report,'technician',$tech['user_id'],'en_route');geonet_interruption_action($report,'technician',$tech['user_id'],'complete');
 geonet_set_setting('sms_mock_mode','0');geonet_set_setting('smsgate_username','must-not-send');geonet_set_setting('smsgate_password','must-not-send');
 $previews=geonet_completion_preview($tech['user_id'],geonet_sms_config());$item=array_values(array_filter($previews,fn($item)=>$item['key']==='interruption:'.$report))[0];
 $sent=geonet_send_completion_sms($tech['user_id'],['key'=>$item['key'],'revision'=>$item['revision'],'expectedMock'=>true],geonet_sms_config());
 mock_check($sent[0]['status']==='logged'&&geonet_sms_config()['mock_mode'],'completion SMS is simulated even after trying to disable mock sending');
 mock_check(geonet_switch_system_mock_user($sample['user_id'])==='subscriber.php'&&$_SESSION['role']==='subscriber','mock role switching opens subscriber workflows');
 geonet_interruption_action($report,'subscriber',$sample['user_id'],'confirm');mock_check($pdo->query('SELECT status FROM service_interruptions WHERE id='.$report)->fetchColumn()==='resolved','subscriber restoration confirmation works end to end in mock mode');
 geonet_switch_system_mock_user(1);geonet_save_announcement(['title'=>'Changed in mock','body'=>'A temporary notice','audience'=>'all','status'=>'published'],1);
 mock_check($snapshot()===$baseline,'all mock workflows preserve every live table');
 geonet_stop_system_mock();mock_check(!geonet_system_mock_enabled()&&$_SESSION['user_id']===1&&$_SESSION['display_name']==='Live Admin','exit restores original administrator identity');
 $q=$server->prepare('SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME=?');$q->execute([$sandbox]);mock_check(!$q->fetchColumn(),'exit permanently removes the temporary mock database');
 mock_check($snapshot()===$baseline,'discarding mock mode leaves the complete live database unchanged');
 // Real HTTP sessions and browser behavior.
 $socket=stream_socket_server('tcp://127.0.0.1:0',$errno,$error);$address=stream_socket_get_name($socket,false);fclose($socket);$log=tempnam(sys_get_temp_dir(),'system-mock-');$dir=sys_get_temp_dir().'/system-mock-sessions-'.bin2hex(random_bytes(6));mkdir($dir);$sid=bin2hex(random_bytes(16));$encoded='';foreach($_SESSION as $k=>$v)$encoded.=$k.'|'.serialize($v);file_put_contents($dir.'/sess_'.$sid,$encoded);
 $process=proc_open([PHP_BINARY,'-d','session.save_path='.$dir,'-S',$address,'-t',dirname(__DIR__)],[0=>['pipe','r'],1=>['file',$log,'a'],2=>['file',$log,'a']],$pipes);fclose($pipes[0]);for($i=0;$i<30;$i++){$probe=@stream_socket_client('tcp://'.$address,$errno,$error,.1);if($probe){fclose($probe);break;}usleep(100000);}
 putenv('SYSTEM_MOCK_TEST_BASE=http://'.$address);putenv('SYSTEM_MOCK_TEST_SESSION='.$sid);
 $browser=proc_open(['node',dirname(__DIR__).'/tests/system-mock-ui.cjs'],[0=>['pipe','r'],1=>STDOUT,2=>STDERR],$p);fclose($p[0]);mock_check(proc_close($browser)===0,'system mock browser lifecycle and role switching pass');
 mock_check($snapshot()===$baseline,'browser mock changes and cleanup also leave all live tables unchanged');
}finally{
 if(geonet_system_mock_enabled())geonet_stop_system_mock();
 if(is_resource($process)&&isset($address,$sid)){
  $context=stream_context_create(['http'=>['method'=>'POST','header'=>"Content-Type: application/json\r\nCookie: PHPSESSID=".$sid."\r\n",'content'=>json_encode(['action'=>'stop','csrfToken'=>'test-csrf']),'ignore_errors'=>true,'timeout'=>10]]);
  @file_get_contents('http://'.$address.'/api/system-mock.php',false,$context);
 }
 if(is_resource($process)){proc_terminate($process);proc_close($process);}if($dir){foreach(glob($dir.'/sess_*') as $f)unlink($f);rmdir($dir);}if($log)unlink($log);
 if(!preg_match('/^geonet_system_test_[a-f0-9]{12}$/D',$db))throw new RuntimeException('Unsafe test database');$server->exec("DROP DATABASE `{$db}`");echo "Temporary test database removed.\n";
}
