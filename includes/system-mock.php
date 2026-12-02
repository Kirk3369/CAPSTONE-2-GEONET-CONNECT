<?php
function geonet_system_mock_enabled()
{
    return isset($_SESSION['system_mock']['database'],$_SESSION['system_mock']['owner_id']) &&
        is_string($_SESSION['system_mock']['database']) && preg_match('/^geonet_mock_[a-f0-9]{24}$/D',$_SESSION['system_mock']['database']);
}

function geonet_system_mock_owner()
{
    $id=geonet_system_mock_enabled()?($_SESSION['system_mock']['owner_id']??0):($_SESSION['user_id']??0);
    $q=geonet_live_pdo()->prepare("SELECT id FROM users WHERE id=? AND role='admin' AND is_active=1");$q->execute([$id]);return (bool)$q->fetchColumn();
}

function geonet_start_system_mock()
{
    if(geonet_system_mock_enabled())return;
    if(($_SESSION['role']??'')!=='admin'||!geonet_system_mock_owner())throw new InvalidArgumentException('Active administrator access required.');
    require_once __DIR__.'/maintenance.php';require_once __DIR__.'/announcements.php';require_once __DIR__.'/completion-sms.php';
    require_once __DIR__.'/sms-inbox.php';
    geonet_ensure_mapping_schema();geonet_ensure_work_orders();geonet_ensure_announcements();geonet_ensure_completion_sms();geonet_ensure_sms_inbox_schema();
    $live=geonet_live_pdo();$server=geonet_pdo(false);$name='geonet_mock_'.bin2hex(random_bytes(12));$nonce=bin2hex(random_bytes(24));
    $auth=[];foreach(['logged_in','user_id','username','role','display_name','tech_id','sub_id','profile_csrf_token'] as $key)if(array_key_exists($key,$_SESSION))$auth[$key]=$_SESSION[$key];
    try{
        $server->exec("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $sandbox=geonet_database_connection($name);$sandbox->exec('SET FOREIGN_KEY_CHECKS=0');
        $tables=$live->query("SHOW FULL TABLES WHERE Table_type='BASE TABLE'")->fetchAll(PDO::FETCH_NUM);
        $live->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');$live->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
        foreach($tables as [$table]){
            if(!preg_match('/^[A-Za-z0-9_]+$/D',$table))throw new RuntimeException('Unsupported application table name.');
            $ddl=$live->query('SHOW CREATE TABLE `'.$table.'`')->fetch(PDO::FETCH_NUM)[1];
            $ddl=str_replace('REFERENCES `'.geonet_db_config()['name'].'`.','REFERENCES ',$ddl);
            if(preg_match('/REFERENCES\s+`[^`]+`\s*\./i',$ddl))throw new RuntimeException('Cross-database foreign keys cannot be used in a mock environment.');
            $sandbox->exec($ddl);
        }
        foreach($tables as [$table]){
            $rows=$live->query('SELECT * FROM `'.$table.'`');$insert=null;
            while($row=$rows->fetch(PDO::FETCH_ASSOC)){
                if($insert===null)$insert=$sandbox->prepare('INSERT INTO `'.$table.'` (`'.implode('`,`',array_keys($row)).'`) VALUES ('.implode(',',array_fill(0,count($row),'?')).')');
                $insert->execute(array_values($row));
            }
        }
        $live->commit();$sandbox->exec('SET FOREIGN_KEY_CHECKS=1');
        $sandbox->exec('CREATE TABLE _geonet_mock_owner (nonce CHAR(48) NOT NULL, source_database VARCHAR(128) NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP)');
        $sandbox->prepare('INSERT INTO _geonet_mock_owner(nonce,source_database) VALUES(?,?)')->execute([$nonce,geonet_db_config()['name']]);
        $_SESSION['system_mock']=['database'=>$name,'nonce'=>$nonce,'owner_id'=>$auth['user_id'],'auth'=>$auth];
        $_SESSION['nap_map_mock']=['enabled'=>true,'seed'=>bin2hex(random_bytes(16)),'downNapIds'=>[]];
        // Clone settings cannot enable carrier traffic or reuse gateway secrets.
        foreach(['smsgate_password','smsgate_signing_key','smsgate_username','smsgate_device_id'] as $key)geonet_set_setting($key,'');
        geonet_set_setting('sms_enabled','1');geonet_set_setting('sms_mock_mode','1');geonet_set_setting('sms_provider','smsgate');
        geonet_seed_system_mock();
    }catch(Throwable $e){
        error_log('System mock initialization: '.$e->getMessage());
        if($live->inTransaction())$live->rollBack();unset($_SESSION['system_mock'],$_SESSION['nap_map_mock']);
        // This name was generated immediately above, never accepted from a client.
        if(preg_match('/^geonet_mock_[a-f0-9]{24}$/D',$name))$server->exec("DROP DATABASE IF EXISTS `{$name}`");
        throw new RuntimeException('Could not prepare the temporary mock environment. Live records are unchanged. Check the PHP log and temporary-database permissions.',0,$e);
    }
}

function geonet_stop_system_mock()
{
    if(!geonet_system_mock_enabled()){unset($_SESSION['nap_map_mock']);return;}
    $state=$_SESSION['system_mock'];$name=$state['database'];
    if($name===geonet_db_config()['name']||!preg_match('/^geonet_mock_[a-f0-9]{24}$/D',$name))throw new RuntimeException('Invalid mock database.');
    $actual=geonet_database_connection($name)->query('SELECT nonce,source_database FROM _geonet_mock_owner')->fetch();
    if(!$actual||!hash_equals($state['nonce'],$actual['nonce'])||$actual['source_database']!==geonet_db_config()['name'])throw new RuntimeException('Mock environment ownership could not be verified.');
    geonet_pdo(false)->exec("DROP DATABASE `{$name}`");
    foreach(['logged_in','user_id','username','role','display_name','tech_id','sub_id','profile_csrf_token'] as $key)unset($_SESSION[$key]);
    foreach($state['auth'] as $key=>$value)$_SESSION[$key]=$value;
    unset($_SESSION['system_mock'],$_SESSION['nap_map_mock']);
}

function geonet_switch_system_mock_user($id)
{
    if(!geonet_system_mock_enabled())throw new InvalidArgumentException('Enable system mock mode first.');
    if($id==='guest'){
        foreach(['logged_in','user_id','username','display_name','tech_id','sub_id'] as $key)unset($_SESSION[$key]);
        $_SESSION['role']='guest';return 'signup.php';
    }
    $id=filter_var($id,FILTER_VALIDATE_INT);$q=geonet_pdo()->prepare('SELECT * FROM users WHERE id=? AND is_active=1');$q->execute([$id?:0]);$user=$q->fetch();
    if(!$user||!in_array($user['role'],['admin','technician','subscriber'],true))throw new InvalidArgumentException('Choose an active test account.');
    $profile=geonet_profile_for_user($user);
    foreach(['tech_id','sub_id'] as $key)unset($_SESSION[$key]);
    $_SESSION['logged_in']=true;$_SESSION['user_id']=(int)$user['id'];$_SESSION['username']=$user['email'];$_SESSION['display_name']=$user['display_name'];$_SESSION['role']=$user['role'];
    foreach(['tech_id','sub_id'] as $key)if(!empty($profile[$key]))$_SESSION[$key]=$profile[$key];
    return $profile['home'];
}

function geonet_seed_system_mock()
{
    $pdo=geonet_pdo();$hash=password_hash(bin2hex(random_bytes(24)),PASSWORD_DEFAULT);$tag=bin2hex(random_bytes(5));
    $user=$pdo->prepare('INSERT INTO users(email,password_hash,display_name,role) VALUES(?,?,?,?)');
    $user->execute(['mock-tech-'.$tag.'@tech.rlink.ph',$hash,'Mock Technician','technician']);$techUser=(int)$pdo->lastInsertId();
    $techPublic=geonet_next_public_id('technicians','TECH-');
    $pdo->prepare("INSERT INTO technicians(public_id,user_id,full_name,phone,job_title,photo_initials,availability) VALUES(?,?,'Mock Technician','09980000001','Test technician','MT','available')")->execute([$techPublic,$techUser]);$tech=(int)$pdo->lastInsertId();
    // Reserve a sample installation before filling free subscriber slots.
    $nodes=geonet_nap_topology();$sample=null;
    foreach($nodes as $node)if($node['barangay_id']!==null&&$node['available']>0){$sample=$node;break;}
    $plans=geonet_available_subscriber_plans();$plan=$plans[0]??'Mock Plan';
    if($nodes && !(int)$pdo->query('SELECT COUNT(*) FROM coverage_areas')->fetchColumn()){
        $lats=array_column($nodes,'lat');$lngs=array_column($nodes,'lng');$south=max(-90,min($lats)-.003);$north=min(90,max($lats)+.003);$west=max(-180,min($lngs)-.003);$east=min(180,max($lngs)+.003);
        geonet_add_coverage_area('Mock service coverage',[
            ['lat'=>$south,'lng'=>$west],['lat'=>$south,'lng'=>$east],['lat'=>$north,'lng'=>$east],['lat'=>$north,'lng'=>$west]
        ]);
    }
    if($sample)$pdo->prepare("INSERT INTO subscription_requests(full_name,email,password_hash,barangay_id,nap_box_id,address,phone,plan_name,lat,lng) VALUES('Mock new application',?,?,?,?,?,?,?,?,?)")
        ->execute(['mock-app-'.$tag.'@sub.rlink.ph',$hash,$sample['barangay_id'],$sample['id'],'Mock installation address','09980000002',$plan,$sample['lat'],$sample['lng']]);
    $generated=geonet_apply_nap_mock(geonet_payload(),true);$ids=[];$n=0;
    foreach($generated['subscribers'] as $subscriber){
        if(empty($subscriber['mock']))continue;$node=array_column($nodes,null,'id')[$subscriber['napBoxId']];if($node['barangay_id']===null)continue;
        $n++;$user->execute(['mock-sub-'.$tag.'-'.$n.'@sub.rlink.ph',$hash,$subscriber['name'],'subscriber']);$uid=(int)$pdo->lastInsertId();
        $public=geonet_next_public_id('subscribers','SUB-');$phone='0998'.str_pad((string)(1000000+$n),7,'0',STR_PAD_LEFT);
        $pdo->prepare("INSERT INTO subscribers(public_id,user_id,barangay_id,nap_box_id,full_name,address,phone,plan_name,status,lat,lng,connected_on,map_pin_enabled) VALUES(?,?,?,?,?,?,?,?,'online',?,?,CURRENT_DATE,1)")
            ->execute([$public,$uid,$node['barangay_id'],$node['id'],$subscriber['name'],$subscriber['address'],$phone,$plan,$subscriber['lat'],$subscriber['lng']]);$ids[]=(int)$pdo->lastInsertId();
    }
    $_SESSION['system_mock']['synthetic_ids']=$ids;
    geonet_save_announcement(['title'=>'Mock service advisory','body'=>'This is a temporary announcement. Test editing, publishing and subscriber notifications here.','audience'=>'all','status'=>'published'],$_SESSION['system_mock']['owner_id']);
    if($sample){
        geonet_create_work_order(['title'=>'Mock NAP inspection','barangay_id'=>$sample['barangay_id'],'nap_box_id'=>$sample['id'],'technician_id'=>$tech,'due_at'=>(new DateTimeImmutable('+1 day',new DateTimeZone('Asia/Manila')))->format('Y-m-d\TH:i')]);
        $public=geonet_next_public_id('outages','OUT-');
        $pdo->prepare("INSERT INTO outages(public_id,barangay_id,status,severity,started_at,source,suspected,lat,lng) VALUES(?,?,'active','medium',NOW(),'System mock scenario','Mock outage for dispatch testing',?,?)")->execute([$public,$sample['barangay_id'],$sample['lat'],$sample['lng']]);$outage=(int)$pdo->lastInsertId();
        foreach(array_slice($ids,0,6) as $id)$pdo->prepare('INSERT INTO outage_subscribers(outage_id,subscriber_id) VALUES(?,?)')->execute([$outage,$id]);
        geonet_assign_job($techPublic,$public);
        $pdo->prepare("INSERT INTO tickets(public_id,opened_at,status,priority,component,barangay_id,outage_id,technician_id,action_text,linked_note) VALUES(?,NOW(),'open','medium','Mock network',?,?,?,'Inspect test branch','System mock scenario')")->execute([geonet_next_public_id('tickets','TKT-'),$sample['barangay_id'],$outage,$tech]);
    }
}
