<?php
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
$config=require dirname(__DIR__).'/config/database.php';
if (!in_array($config['host'],['127.0.0.1','localhost','::1'],true)) throw new RuntimeException('Local MySQL only.');
$testDb='geonet_features_test_'.bin2hex(random_bytes(6));
$server=new PDO('mysql:host='.$config['host'].';port='.$config['port'],$config['user'],$config['pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$server->exec("CREATE DATABASE `{$testDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");putenv('DB_NAME='.$testDb);
require dirname(__DIR__).'/includes/announcements.php';require dirname(__DIR__).'/includes/completion-sms.php';
function feature_check($value,$message) {if(!$value)throw new RuntimeException('FAIL: '.$message);echo 'PASS: '.$message.PHP_EOL;}
function feature_denied($callback,$message) {try{$callback();}catch(InvalidArgumentException $e){feature_check(true,$message);return;}throw new RuntimeException('FAIL: '.$message);}
$process=null;$sessionDirectory=null;$httpLog=null;
try {
    $pdo=geonet_pdo();geonet_run_sql_file($pdo,dirname(__DIR__).'/sql/schema.sql');geonet_ensure_announcements();geonet_ensure_completion_sms();
    $pdo->exec("SET SESSION sql_mode='STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION'");
    $pdo->exec("INSERT INTO users(id,email,password_hash,display_name,role) VALUES
        (1,'admin@test.invalid','test','Admin','admin'),(2,'tech@test.invalid','test','Tech','technician'),
        (3,'sub@test.invalid','test','Subscriber','subscriber'),(4,'other@test.invalid','test','Other tech','technician')");
    $pdo->exec("INSERT INTO barangays(id,name,lat,lng) VALUES(1,'First',10,122)");
    $pdo->exec("INSERT INTO technicians(id,public_id,user_id,full_name,phone,job_title,photo_initials) VALUES(1,'TECH-1',2,'Tech','09170000000','Tech','T'),(2,'TECH-2',4,'Other','09170000001','Tech','O')");
    $pdo->exec("INSERT INTO subscribers(id,public_id,user_id,barangay_id,full_name,address,phone,plan_name,lat,lng,connected_on) VALUES(1,'SUB-1008',3,1,'Subscriber','Address','09170000000','Plan',10,122,CURRENT_DATE)");
    $draft=['title'=>'Service advisory','body'=>'Maintenance tomorrow. <script>alert(1)</script>','audience'=>'subscriber','status'=>'draft'];
    $id=geonet_save_announcement($draft,1);
    feature_check(count(geonet_announcements('admin'))===1 && !geonet_announcements('subscriber'),'draft is visible only to admins');
    feature_check((int)$pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn()===0,'draft does not notify users');
    feature_denied(fn()=>geonet_save_announcement($draft,2),'technician cannot create announcements');
    feature_denied(fn()=>geonet_save_announcement(array_replace($draft,['body'=>'','status'=>'published']),1),'sending an incomplete announcement rejected');
    $published=array_replace($draft,['id'=>$id,'version'=>1,'status'=>'published']);geonet_save_announcement($published,1);
    feature_check(count(geonet_announcements('subscriber'))===1 && !geonet_announcements('technician'),'published audience filtering enforced');
    feature_check((int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE user_id=3 AND type='announcement'")->fetchColumn()===1,'publishing creates audience notification');
    feature_denied(fn()=>geonet_save_announcement($published,1),'stale edit rejected');
    geonet_save_announcement(array_replace($published,['version'=>2,'title'=>'Updated advisory']),1);
    feature_check((int)$pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn()===1,'editing a published announcement does not duplicate notifications');
    geonet_save_announcement(array_replace($published,['version'=>3,'status'=>'archived']),1);
    feature_check(!geonet_announcements('subscriber'),'archived announcement removed from subscriber feed');
    geonet_save_announcement(array_replace($draft,['status'=>'published','audience'=>'all','title'=>'Everyone advisory']),1);
    feature_check(count(geonet_announcements('subscriber'))===1 && count(geonet_announcements('technician'))===1,'everyone announcement reaches both reader roles');
    $pdo->exec("INSERT INTO service_interruptions(id,subscriber_id,active_subscriber_id,status,assigned_technician_id,completed_at,confirmation_due_at)
        VALUES(1,1,1,'awaiting_confirmation',1,NOW(),DATE_ADD(NOW(),INTERVAL 5 HOUR))");
    $pdo->exec("INSERT INTO subscription_requests(id,full_name,email,password_hash,barangay_id,address,phone,plan_name,lat,lng,assigned_technician_id,technician_response,technician_work_status,dispatched_at)
        VALUES(1,'Applicant','app@test.invalid','test',1,'Address','09170000002','Plan',10,122,1,'accepted','completed',NOW()),
        (2,'Unfinished','new@test.invalid','test',1,'Address','09170000003','Plan',10,122,1,'accepted','en_route',NOW())");
    $work=geonet_create_work_order(['title'=>'Linked inspection','barangay_id'=>1,'technician_id'=>1,'interruption_id'=>1,'due_at'=>'2026-12-01T12:00']);
    geonet_update_work_order(['id'=>$work,'status'=>'in_progress'],1);geonet_update_work_order(['id'=>$work,'status'=>'completed','findings'=>'Inspected'],1);
    $pdo->exec("INSERT INTO outages(id,public_id,barangay_id,status,severity,started_at,resolved_at,source,suspected,lat,lng) VALUES(1,'OUT-1',1,'resolved','low',NOW(),NOW(),'Test','Test',10,122)");
    $pdo->exec("INSERT INTO outage_subscribers VALUES(1,1)");$pdo->exec("INSERT INTO jobs(public_id,outage_id,technician_id,status,assigned_at) VALUES('JOB-1',1,1,'resolved',NOW())");
    $mock=geonet_sms_config();$mock['enabled']=true;$mock['mock_mode']=true;
    $items=geonet_completion_preview(2,$mock);
    feature_check(count($items)===4,'completed repair, subscription, maintenance and outage assignments available');
    feature_check(!geonet_completion_preview(4,$mock),'other technicians cannot view completion recipients');
    $repair=array_values(array_filter($items,fn($item)=>$item['kind']==='interruption'))[0];
    feature_check($repair['recipients'][0]['phone']==='••••0000' && str_contains($repair['message'],'Confirm restoration'),'preview masks phone and requests subscriber confirmation');
    $send=['key'=>$repair['key'],'revision'=>$repair['revision'],'expectedMock'=>true];
    feature_denied(fn()=>geonet_send_completion_sms(4,$send,$mock),'other technician cannot send for assigned repair');
    feature_denied(fn()=>geonet_send_completion_sms(2,array_replace($send,['expectedMock'=>false]),$mock),'mode changes require a new preview');
    feature_denied(fn()=>geonet_send_completion_sms(2,$send,array_replace($mock,['enabled'=>false])),'disabled SMS cannot send');
    $result=geonet_send_completion_sms(2,$send,$mock);
    feature_check(count($result)===1 && $result[0]['status']==='logged','mock send logged without carrier request');
    feature_check(!geonet_send_completion_sms(2,$send,$mock),'repeated request cannot duplicate mock SMS');
    feature_check((int)$pdo->query("SELECT COUNT(*) FROM sms_logs WHERE context='completion'")->fetchColumn()===1,'completion logged in existing SMS history');
    feature_check($pdo->query('SELECT status FROM service_interruptions WHERE id=1')->fetchColumn()==='awaiting_confirmation','completion SMS does not resolve repair');
    $live=array_replace($mock,['mock_mode'=>false]);
    feature_check(geonet_completion_preview(2,$live)[0]['canSend'],'mock receipt does not consume live send');
    $pdo->exec("UPDATE completion_sms SET status='unknown'");
    feature_check(!geonet_send_completion_sms(2,$send,$mock),'unknown result cannot be blindly retried');
    $pdo->exec("UPDATE completion_sms SET status='failed'");
    feature_check(count(geonet_send_completion_sms(2,$send,$mock))===1,'definite rejection can be deliberately retried');
    $pdo->exec("UPDATE service_interruptions SET completed_at=DATE_ADD(completed_at,INTERVAL 1 SECOND) WHERE id=1");
    feature_denied(fn()=>geonet_send_completion_sms(2,$send,$mock),'stale completion preview rejected');
    $new=geonet_completion_preview(2,$mock)[0];
    feature_check(count(geonet_send_completion_sms(2,['key'=>$new['key'],'revision'=>$new['revision'],'expectedMock'=>true],$mock))===1,'new repair completion gets its own notification');
    $pdo->exec("UPDATE service_interruptions SET status='accepted',completed_at=NULL WHERE id=1");
    feature_denied(fn()=>geonet_send_completion_sms(2,$send,$mock),'reopened repair cannot send old completion');
    $pdo->exec("UPDATE subscription_requests SET phone='invalid' WHERE id=1");
    $app=array_values(array_filter(geonet_completion_preview(2,$mock),fn($item)=>$item['kind']==='subscription'))[0];
    feature_check(!$app['canSend'] && $app['recipients'][0]['status']==='invalid','invalid registered number is not eligible');

    // Real HTTP endpoints: session authorization, CSRF, audience visibility and sends.
    $socket=stream_socket_server('tcp://127.0.0.1:0',$errno,$error);$address=stream_socket_get_name($socket,false);fclose($socket);
    $httpLog=tempnam(sys_get_temp_dir(),'geonet-features-');$sessionDirectory=sys_get_temp_dir().'/geonet-feature-sessions-'.bin2hex(random_bytes(6));mkdir($sessionDirectory);
    $sessions=[];
    foreach ([1=>'admin',2=>'technician',3=>'subscriber',4=>'technician'] as $uid=>$role) {
        $sid=bin2hex(random_bytes(16));$payload='';
        foreach (['logged_in'=>true,'user_id'=>$uid,'role'=>$role,'display_name'=>'Test user','profile_csrf_token'=>'test-csrf','tech_id'=>$uid===2?'TECH-1':'TECH-2'] as $key=>$value) $payload.=$key.'|'.serialize($value);
        file_put_contents($sessionDirectory.'/sess_'.$sid,$payload);$sessions[$uid]='PHPSESSID='.$sid;
    }
    $process=proc_open([PHP_BINARY,'-d','session.save_path='.$sessionDirectory,'-S',$address,'-t',dirname(__DIR__)],[0=>['pipe','r'],1=>['file',$httpLog,'a'],2=>['file',$httpLog,'a']],$pipes);fclose($pipes[0]);
    for($i=0;$i<30;$i++) {$probe=@stream_socket_client('tcp://'.$address,$errno,$error,.1);if($probe){fclose($probe);break;}usleep(100000);}
    $http=function($path,$uid=null,$body=null,$method=null)use($address,$sessions) {
        $context=stream_context_create(['http'=>['method'=>$method??($body===null?'GET':'POST'),'header'=>"Content-Type: application/json\r\n".($uid?'Cookie: '.$sessions[$uid]."\r\n":''),'content'=>$body===null?'':json_encode($body),'ignore_errors'=>true,'timeout'=>10]]);
        $text=file_get_contents('http://'.$address.'/'.$path,false,$context);preg_match('/\s(\d{3})\s/',$http_response_header[0],$match);
        return [(int)$match[1],json_decode($text,true)??$text];
    };
    foreach(['announcements','completion-sms'] as $endpoint) {
        feature_check($http('api/'.$endpoint.'.php')[0]===401,$endpoint.' API requires login');
        feature_check($http('api/'.$endpoint.'.php',$endpoint==='announcements'?1:2,['key'=>'test'])[0]===403,$endpoint.' API requires CSRF on mutations');
        feature_check($http('api/'.$endpoint.'.php',$endpoint==='announcements'?1:2,null,'DELETE')[0]===405,$endpoint.' API rejects unsupported methods');
    }
    feature_check($http('api/announcements.php',2,$draft+['csrfToken'=>'test-csrf'])[0]===403,'HTTP technician cannot publish');
    feature_check($http('api/completion-sms.php',3)[0]===403,'HTTP subscriber cannot access completion SMS');
    feature_check($http('api/completion-sms.php',1)[0]===403,'HTTP admin cannot impersonate technician sender');
    [$status,$body]=$http('api/announcements.php',1,array_replace($draft,['status'=>'published','csrfToken'=>'test-csrf']));
    feature_check($status===200,'HTTP admin can publish announcement');
    [$status,$body]=$http('api/announcements.php',3);
    feature_check($status===200 && count($body['announcements'])===2,'HTTP subscriber sees only published audience announcements');
    $pdo->exec("UPDATE subscription_requests SET phone='09170000002' WHERE id=1");
    [$status,$body]=$http('api/completion-sms.php',2);$item=$body['assignments'][0];
    [$status,$body]=$http('api/completion-sms.php',2,['key'=>$item['key'],'revision'=>$item['revision'],'expectedMock'=>true,'csrfToken'=>'test-csrf']);
    feature_check($status===200 && count($body['results'])===1 && $body['results'][0]['status']==='logged','HTTP technician can submit mock completion SMS');
    $pdo->exec('UPDATE users SET is_active=0 WHERE id=4');
    feature_check($http('api/completion-sms.php',4)[0]===403 && $http('api/announcements.php',4)[0]===403,'inactive accounts cannot access either API');
    putenv('FEATURE_TEST_BASE=http://'.$address);putenv('FEATURE_TEST_ADMIN='.$sessions[1]);putenv('FEATURE_TEST_TECH='.$sessions[2]);putenv('FEATURE_TEST_SUB='.$sessions[3]);
    $pdo->exec("UPDATE subscription_requests SET technician_work_status='en_route' WHERE id=1");
    $pdo->exec('DELETE FROM completion_sms');
    $browser=proc_open(['node',dirname(__DIR__).'/tests/announcements-completion-ui.cjs'],[0=>['pipe','r'],1=>STDOUT,2=>STDERR],$browserPipes);fclose($browserPipes[0]);
    feature_check(proc_close($browser)===0,'browser announcement and completion SMS workflows pass');
    $composition=['editorKey'=>bin2hex(random_bytes(16)),'revision'=>1,'title'=>'Partial autosaved title','body'=>'','audience'=>'subscriber'];
    $before=(int)$pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn();
    $draftId=geonet_save_announcement_composition($composition,1);
    $record=function($id)use($pdo){$q=$pdo->prepare('SELECT * FROM announcements WHERE id=?');$q->execute([$id]);return $q->fetch();};
    feature_check($record($draftId)['status']==='draft' && $record($draftId)['body']==='','partial announcement autosaves as a draft');
    feature_check(geonet_save_announcement_composition($composition,1)===$draftId,'duplicate unload save does not create another draft');
    feature_check((int)$pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn()===$before,'autosaving a draft does not notify readers');
    feature_denied(fn()=>geonet_save_announcement_composition($composition,2),'another editor cannot overwrite a composition');
    feature_denied(fn()=>geonet_save_announcement_composition($composition,1,true),'partial draft cannot be sent');
    $finished=array_replace($composition,['revision'=>2,'body'=>'Ready to send']);
    geonet_save_announcement_composition($finished,1);
    geonet_save_announcement_composition($composition,1);
    feature_check($record($draftId)['body']==='Ready to send','delayed autosave cannot overwrite newer text');
    feature_check(geonet_save_announcement_composition($finished,1,true)===$draftId && $record($draftId)['status']==='published','send publishes the existing draft');
    $sentNotifications=(int)$pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn();
    geonet_save_announcement_composition($finished,1,true);
    geonet_save_announcement_composition(array_replace($finished,['revision'=>3,'body'=>'Late unload']),1);
    feature_check($record($draftId)['status']==='published' && $record($draftId)['body']==='Ready to send','late unload cannot turn a sent announcement back into a draft');
    feature_check((int)$pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn()===$sentNotifications,'duplicate send does not duplicate notifications');
    $update=['editorKey'=>bin2hex(random_bytes(16)),'revision'=>1,'id'=>$draftId,'version'=>$record($draftId)['version'],'title'=>'Edited published title','body'=>'Unsent update','audience'=>'subscriber'];
    $updateDraft=geonet_save_announcement_composition($update,1);
    feature_check($updateDraft!==$draftId && $record($draftId)['body']==='Ready to send','published edits autosave privately without changing the live notice');
    $resume=['editorKey'=>bin2hex(random_bytes(16)),'revision'=>1,'id'=>$updateDraft,'version'=>$record($updateDraft)['version'],'title'=>'Edited published title','body'=>'Final update','audience'=>'subscriber'];
    $updatedId=geonet_save_announcement_composition($resume,1,true);
    feature_check($updatedId===$draftId && $record($draftId)['body']==='Final update' && $record($updateDraft)['status']==='archived','continuing an edit draft updates the original published announcement when sent');
    $discard=['editorKey'=>bin2hex(random_bytes(16)),'revision'=>1,'title'=>'Discard me','body'=>'','audience'=>'subscriber'];
    $discardId=geonet_save_announcement_composition($discard,1);
    $delete=['id'=>$discardId,'version'=>$record($discardId)['version']];
    feature_denied(fn()=>geonet_delete_announcement_draft($delete,2),'technician cannot delete a draft');
    feature_denied(fn()=>geonet_delete_announcement_draft(array_replace($delete,['version'=>999]),1),'stale delete cannot remove a changed draft');
    feature_denied(fn()=>geonet_delete_announcement_draft(['id'=>$draftId,'version'=>$record($draftId)['version']],1),'published announcement cannot be deleted as a draft');
    feature_check($http('api/announcements.php',1,['action'=>'delete_draft']+$delete)[0]===403,'draft deletion requires CSRF');
    feature_check($http('api/announcements.php',3,['action'=>'delete_draft','csrfToken'=>'test-csrf']+$delete)[0]===403,'subscriber cannot delete a draft');
    feature_check($http('api/announcements.php',1,['action'=>'delete_draft','csrfToken'=>'test-csrf']+$delete)[0]===200 && !$record($discardId),'administrator can delete a draft through the API');
    feature_denied(fn()=>geonet_save_announcement_composition(array_replace($discard,['revision'=>2]),1),'pending autosave cannot recreate a deleted draft');
    feature_denied(fn()=>geonet_save_announcement_composition($discard,1,true),'deleted draft cannot be sent');
    feature_check(!$record($discardId) && $record($draftId)['status']==='published','deleting a draft preserves published notices');
} finally {
    if(is_resource($process)){proc_terminate($process);proc_close($process);}
    if($sessionDirectory){foreach(glob($sessionDirectory.'/sess_*') as $file)unlink($file);rmdir($sessionDirectory);}
    if($httpLog && is_file($httpLog))unlink($httpLog);
    if(!preg_match('/^geonet_features_test_[a-f0-9]{12}$/D',$testDb))throw new RuntimeException('Unsafe test database name');
    $server->exec("DROP DATABASE `{$testDb}`");echo "Temporary test database removed.\n";
}
