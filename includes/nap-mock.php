<?php
function geonet_nap_mock_enabled()
{
    if(geonet_system_mock_enabled())return true;
    return ($_SESSION['role']??'')==='admin' && !empty($_SESSION['nap_map_mock']['enabled']);
}

// Session-only test data. No real accounts, reports or carrier messages.
function geonet_apply_nap_mock($payload, $forceOverlay = false)
{
    if(geonet_system_mock_enabled()&&!$forceOverlay){
        $ids=$_SESSION['system_mock']['synthetic_ids']??[];$count=0;
        if($ids){$q=geonet_pdo()->prepare('SELECT COUNT(*) FROM subscribers WHERE id IN ('.implode(',',array_fill(0,count($ids),'?')).')');$q->execute($ids);$count=(int)$q->fetchColumn();}
        $payload['napMock']=['enabled'=>true,'fullSystem'=>true,'subscribersAdded'=>$count,'downNapIds'=>$_SESSION['nap_map_mock']['downNapIds']??[]];
        return $payload;
    }
    $payload['napMock']=['enabled'=>false,'subscribersAdded'=>0,'downNapIds'=>[]];
    if(!geonet_nap_mock_enabled())return $payload;
    $scenario=$_SESSION['nap_map_mock'];$nodes=$payload['napTopology'];$byId=array_column($nodes,null,'id');
    $down=array_fill_keys(array_map('intval',$scenario['downNapIds']??[]),true);$reserved=[];$mock=[];
    foreach($nodes as $node){
        if($node['upstream_kind']!=='none')$reserved[$node['id']][$node['upstream_slot']]=true;
        if($node['upstream_kind']==='nap')$reserved[$node['parent_nap_id']][$node['parent_slot']]=true;
    }
    $names=['Alex','Bea','Carlo','Dani','Ella','Finn','Gina','Hugo','Iris','Jade','Kai','Lena','Milo','Nina','Owen','Pia'];
    foreach($nodes as $node){
        $ports=$reserved[$node['id']]??[];$realReservations=$node['subscribers']+$node['pending'];
        for($slot=1;$slot<=16;$slot++)if(!isset($ports[$slot])&&$realReservations>0){$ports[$slot]=true;$realReservations--;}
        for($slot=1;$slot<=16;$slot++){
            if(isset($ports[$slot]))continue;
            $hash=hash('sha256',$scenario['seed'].':'.$node['id'].':'.$slot);$number=hexdec(substr($hash,0,6));
            $mock[]=['id'=>'MOCK-'.$node['id'].'-'.$slot,'mock'=>true,'mockSlot'=>$slot,
                'name'=>'Mock '.$names[$number%count($names)].' '.substr($hash,6,4),'napBoxId'=>$node['id'],'napBox'=>$node['name'],
                'barangay'=>$node['barangay']??'Not assigned','address'=>'Test connection at slot '.$slot,'phone'=>'','plan'=>'Mock connection',
                'status'=>isset($down[$node['id']])?'offline':'online','lat'=>$node['lat']+(($number%601)-300)/1000000,
                'lng'=>$node['lng']+((hexdec(substr($hash,6,6))%601)-300)/1000000,'mapVisible'=>true,'connected'=>date('Y-m-d')];
        }
    }
    $realRows=geonet_pdo()->query("SELECT s.id,s.public_id,s.nap_box_id,s.barangay_id,s.status,
        EXISTS(SELECT 1 FROM service_interruptions r WHERE r.subscriber_id=s.id AND r.status<>'resolved') AS reported
        FROM subscribers s ORDER BY s.id")->fetchAll();
    $evidence=[];$reportRows=[];$barangays=array_column($payload['barangays'],null,'id');
    foreach($realRows as $row){
        if($row['nap_box_id']!==null&&isset($down[(int)$row['nap_box_id']])){$row['status']='offline';$row['reported']=1;}
        $evidence[]=$row;
        if($row['status']==='offline'&&$row['reported'])$reportRows[]=geonet_mock_report_row($row,$byId,$barangays);
    }
    foreach($mock as $subscriber){
        $node=$byId[$subscriber['napBoxId']];
        $row=['id'=>-($node['id']*100+$subscriber['mockSlot']),'nap_box_id'=>$node['id'],'barangay_id'=>$node['barangay_id'],'status'=>$subscriber['status'],'reported'=>$subscriber['status']==='offline'];
        $evidence[]=$row;if($row['reported'])$reportRows[]=geonet_mock_report_row($row,$byId,$barangays);
    }
    foreach($payload['subscribers'] as &$subscriber)if(isset($down[$subscriber['napBoxId']??0])){$subscriber['status']='offline';$subscriber['mockStatus']=true;}unset($subscriber);
    $payload['subscribers']=array_merge($payload['subscribers'],$mock);$counts=[];$connected=[];
    foreach($mock as $subscriber){$counts[$subscriber['napBoxId']]=($counts[$subscriber['napBoxId']]??0)+1;$connected[$subscriber['napBoxId']][]=['id'=>$subscriber['id'],'name'=>$subscriber['name']];}
    foreach($payload['landmarks'] as &$nap)if($nap['type']==='nap'){
        $extra=$counts[$nap['id']]??0;$nap['mockSubscriberCount']=$extra;$nap['subscriberCount']+=$extra;$nap['occupiedSlots']+=$extra;
        $nap['availableSlots']=max(0,16-$nap['occupiedSlots']);$nap['connectedSubscribers']=array_merge($nap['connectedSubscribers']??[],$connected[$nap['id']]??[]);
    }unset($nap);
    $payload['reportClusters']=geonet_report_clusters(['subscribers'=>$evidence,'reportRows'=>array_values(array_filter($reportRows))]);
    foreach($payload['reportClusters'] as &$cluster)$cluster['mockPreview']=true;unset($cluster);
    $payload['napMock']=['enabled'=>true,'subscribersAdded'=>count($mock),'downNapIds'=>array_keys($down)];return $payload;
}

function geonet_mock_report_row($row,$nodes,$barangays)
{
    $barangay=$barangays[$row['barangay_id']??0]??null;if(!$barangay)return null;$nap=$nodes[$row['nap_box_id']??0]??null;
    if($nap&&$nap['barangay_id']!=$row['barangay_id'])$nap=null;
    return ['id'=>(int)$row['id'],'barangay_id'=>(int)$row['barangay_id'],'barangay'=>$barangay['name'],'barangay_lat'=>$barangay['lat'],'barangay_lng'=>$barangay['lng'],
        'nap_id'=>$nap['id']??null,'nap_name'=>$nap['name']??null,'nap_lat'=>$nap['lat']??null,'nap_lng'=>$nap['lng']??null];
}

function geonet_update_nap_mock($input)
{
    $action=$input['action']??null;
    if($action==='toggle'){
        if(!is_bool($input['enabled']??null))throw new InvalidArgumentException('Choose whether map mock mode is enabled.');
        if(!$input['enabled']){unset($_SESSION['nap_map_mock']);return;}
        if(!geonet_nap_mock_enabled())$_SESSION['nap_map_mock']=['enabled'=>true,'seed'=>bin2hex(random_bytes(16)),'downNapIds'=>[]];return;
    }
    if(!geonet_nap_mock_enabled())throw new InvalidArgumentException('Enable map mock mode first.');
    if($action==='reset'){
        if(geonet_system_mock_enabled())geonet_system_mock_branch_reports($_SESSION['nap_map_mock']['downNapIds'],'RESTORED');
        $_SESSION['nap_map_mock']['downNapIds']=[];return;
    }
    if(!in_array($action,['down','restore'],true))throw new InvalidArgumentException('Choose a valid mock action.');
    $id=filter_var($input['napId']??null,FILTER_VALIDATE_INT);$nodes=geonet_nap_topology();$byId=array_column($nodes,null,'id');
    if(!$id||!isset($byId[$id]))throw new InvalidArgumentException('Choose a NAP box to test.');
    $affected=[$id];$seen=[$id=>true];
    for($i=0;$i<count($affected);$i++)foreach($nodes as $node)if($node['upstream_kind']==='nap'&&$node['parent_nap_id']===$affected[$i]&&!isset($seen[$node['id']])){$affected[]=$node['id'];$seen[$node['id']]=true;}
    $down=array_fill_keys($_SESSION['nap_map_mock']['downNapIds'],true);foreach($affected as $nap){if($action==='down')$down[$nap]=true;else unset($down[$nap]);}
    if(geonet_system_mock_enabled())geonet_system_mock_branch_reports($affected,$action==='down'?'DOWN':'RESTORED');
    $_SESSION['nap_map_mock']['downNapIds']=array_keys($down);
}

function geonet_system_mock_branch_reports($napIds,$command)
{
    if(!geonet_system_mock_enabled()||!$napIds)return;
    require_once __DIR__.'/sms-inbox.php';
    $q=geonet_pdo()->prepare('SELECT id,public_id,phone FROM subscribers WHERE nap_box_id IN ('.implode(',',array_fill(0,count($napIds),'?')).')');$q->execute(array_values($napIds));
    foreach($q->fetchAll() as $subscriber){
        $phone=geonet_sms_phone($subscriber['phone']);
        if(!$phone){$phone='63998'.str_pad((string)($subscriber['id']%10000000),7,'0',STR_PAD_LEFT);geonet_pdo()->prepare('UPDATE subscribers SET phone=? WHERE id=?')->execute([$phone,$subscriber['id']]);}
        geonet_process_incoming_sms($phone,$command.' '.$subscriber['public_id'],'sandbox-'.bin2hex(random_bytes(12)),'simulation');
    }
}
