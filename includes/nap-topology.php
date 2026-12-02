<?php
// Loaded by geonet.php. A node has at most one upstream connection; its
// downstream connections are the nodes that name it as their parent.
function geonet_ensure_nap_topology()
{
    static $ready=false;if($ready)return;
    geonet_pdo()->exec("CREATE TABLE IF NOT EXISTS nap_topology (
        nap_id INT UNSIGNED PRIMARY KEY,
        is_mother TINYINT(1) NOT NULL DEFAULT 0,
        upstream_kind ENUM('none','server','nap') NOT NULL DEFAULT 'none',
        parent_nap_id INT UNSIGNED NULL,
        upstream_slot TINYINT UNSIGNED NULL,
        parent_slot TINYINT UNSIGNED NULL,
        FOREIGN KEY(nap_id) REFERENCES network_assets(id) ON DELETE CASCADE,
        FOREIGN KEY(parent_nap_id) REFERENCES network_assets(id) ON DELETE RESTRICT
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $ready=true;
}

function geonet_nap_link_slots($id)
{
    $q=geonet_pdo()->prepare("SELECT (SELECT COUNT(*) FROM nap_topology WHERE nap_id=? AND upstream_kind<>'none')+
        (SELECT COUNT(*) FROM nap_topology WHERE parent_nap_id=? AND upstream_kind='nap')");
    $q->execute([$id,$id]);return (int)$q->fetchColumn();
}

function geonet_nap_topology()
{
    $rows=geonet_pdo()->query("SELECT n.id,n.name,n.lat,n.lng,n.barangay_id,b.name AS barangay,
        t.is_mother,t.upstream_kind,t.parent_nap_id,t.upstream_slot,t.parent_slot,
        (SELECT COUNT(*) FROM subscribers s WHERE s.nap_box_id=n.id) AS subscribers,
        (SELECT COUNT(*) FROM subscription_requests r WHERE r.nap_box_id=n.id AND r.status='pending') AS pending
        FROM network_assets n LEFT JOIN nap_topology t ON t.nap_id=n.id LEFT JOIN barangays b ON b.id=n.barangay_id
        WHERE n.asset_type='nap' ORDER BY n.id")->fetchAll();
    foreach($rows as &$row){
        foreach(['id','subscribers','pending'] as $key)$row[$key]=(int)$row[$key];
        foreach(['lat','lng'] as $key)$row[$key]=(float)$row[$key];
        foreach(['parent_nap_id','upstream_slot','parent_slot','barangay_id'] as $key)$row[$key]=$row[$key]===null?null:(int)$row[$key];
        $row['is_mother']=$row['is_mother']===null?(bool)preg_match('/mother\s*-?\s*nap/i',$row['name']):(bool)$row['is_mother'];
        $row['upstream_kind']=$row['upstream_kind']??'none';
        $row['link_slots']=geonet_nap_link_slots($row['id']);
        $row['occupied']=$row['subscribers']+$row['pending']+$row['link_slots'];
        $row['available']=max(0,geonet_nap_box_capacity()-$row['occupied']);
    }unset($row);
    return $rows;
}

function geonet_topology_version($rows)
{
    return hash('sha256',json_encode($rows));
}

function geonet_validate_nap_topology($nodes,$current)
{
    if(!is_array($nodes)||count($nodes)!==count($current))throw new InvalidArgumentException('Reload the topology: include every current NAP box.');
    $assets=array_column($current,null,'id');$plan=[];$ports=[];
    foreach($nodes as $node){
        if(!is_array($node))throw new InvalidArgumentException('Invalid NAP connection.');
        $id=filter_var($node['id']??null,FILTER_VALIDATE_INT);
        if(!$id||!isset($assets[$id])||isset($plan[$id])||!is_bool($node['is_mother']??null))throw new InvalidArgumentException('Invalid or duplicate NAP box.');
        $kind=$node['upstream_kind']??null;
        if(!in_array($kind,['none','server','nap'],true))throw new InvalidArgumentException('Choose an upstream connection for each NAP.');
        $parent=$kind==='nap'?filter_var($node['parent_nap_id']??null,FILTER_VALIDATE_INT):null;
        $up=$kind==='none'?null:filter_var($node['upstream_slot']??null,FILTER_VALIDATE_INT);
        $down=$kind==='nap'?filter_var($node['parent_slot']??null,FILTER_VALIDATE_INT):null;
        if($kind!=='none'&&(!$up||$up<1||$up>geonet_nap_box_capacity()))throw new InvalidArgumentException('Upstream slots must be 1 to 16.');
        if($kind==='nap'&&(!$parent||!isset($assets[$parent])||$parent===$id||!$down||$down<1||$down>geonet_nap_box_capacity()))throw new InvalidArgumentException('Choose another NAP and a parent slot from 1 to 16.');
        if($kind==='server'&&!$node['is_mother'])throw new InvalidArgumentException('Only mother NAPs can connect directly to the server.');
        $plan[$id]=['id'=>$id,'is_mother'=>$node['is_mother'],'upstream_kind'=>$kind,'parent_nap_id'=>$parent,'upstream_slot'=>$up,'parent_slot'=>$down];
        if($up!==null)$ports[$id][$up]=true;
    }
    foreach($plan as $node){
        if($node['upstream_kind']==='nap'){
            $parent=$node['parent_nap_id'];$slot=$node['parent_slot'];
            if(isset($ports[$parent][$slot]))throw new InvalidArgumentException('A slot on '.$assets[$parent]['name'].' is used by more than one connection.');
            $ports[$parent][$slot]=true;
        }
        $seen=[];$cursor=$node['id'];
        while($cursor!==null){
            if(isset($seen[$cursor]))throw new InvalidArgumentException('NAP connections cannot form a loop.');
            $seen[$cursor]=true;$cursor=$plan[$cursor]['parent_nap_id'];
        }
    }
    foreach($assets as $id=>$asset){
        if(count($ports[$id]??[])+$asset['subscribers']+$asset['pending']>geonet_nap_box_capacity())throw new InvalidArgumentException($asset['name'].' has insufficient free slots for these links and its subscribers/pending requests.');
    }
    return array_values($plan);
}

// Assign every branch to its closest mother, then use the closest earlier node
// in that mother's distance ordering. Parents are always closer to the mother,
// preventing loops. Geometry is a suggestion, not a record of physical wiring.
function geonet_suggest_nap_topology($current,$motherIds)
{
    if(!is_array($motherIds)||!$motherIds)throw new InvalidArgumentException('Select at least one mother NAP for the connection preview.');
    $assets=array_column($current,null,'id');$mothers=[];$plan=[];$ports=[];$groups=[];
    foreach($motherIds as $raw){$id=filter_var($raw,FILTER_VALIDATE_INT);if(!$id||!isset($assets[$id]))throw new InvalidArgumentException('Invalid mother NAP.');$mothers[$id]=$assets[$id];}
    foreach($current as $row){
        $mother=isset($mothers[$row['id']]);$slot=$mother&&$row['upstream_kind']==='server'?$row['upstream_slot']:1;
        $plan[$row['id']]=['id'=>$row['id'],'is_mother'=>$mother,'upstream_kind'=>$mother?'server':'none','parent_nap_id'=>null,'upstream_slot'=>$mother?$slot:null,'parent_slot'=>null];
        if($mother)$ports[$row['id']][$slot]=true;
        else{
            $distances=[];foreach($mothers as $id=>$root)$distances[$id]=geonet_distance_meters($row['lat'],$row['lng'],$root['lat'],$root['lng']);
            asort($distances,SORT_NUMERIC);$root=array_key_first($distances);$groups[$root][]=['id'=>$row['id'],'distance'=>$distances[$root]];
        }
    }
    foreach($groups as $root=>$group){
        usort($group,static fn($a,$b)=>($a['distance']<=>$b['distance'])?:($a['id']<=>$b['id']));$connected=[$root];
        foreach($group as $branch){
            $id=$branch['id'];$child=$assets[$id];$candidates=[];
            foreach($connected as $parent)$candidates[$parent]=geonet_distance_meters($child['lat'],$child['lng'],$assets[$parent]['lat'],$assets[$parent]['lng']);
            asort($candidates,SORT_NUMERIC);$chosen=null;
            foreach($candidates as $parent=>$distance){
                if(count($ports[$parent]??[])+$assets[$parent]['subscribers']+$assets[$parent]['pending']>=geonet_nap_box_capacity())continue;
                $chosen=$parent;break;
            }
            if($chosen===null||$child['subscribers']+$child['pending']>=geonet_nap_box_capacity())throw new InvalidArgumentException('Not enough link slots to connect '.$child['name'].'. Free slots or edit the connections manually.');
            $slot=1;while(isset($ports[$chosen][$slot]))$slot++;
            $ports[$chosen][$slot]=true;$ports[$id][1]=true;
            $plan[$id]=['id'=>$id,'is_mother'=>false,'upstream_kind'=>'nap','parent_nap_id'=>$chosen,'upstream_slot'=>1,'parent_slot'=>$slot];$connected[]=$id;
        }
    }
    return geonet_validate_nap_topology(array_values($plan),$current);
}

function geonet_save_nap_topology($input)
{
    $mode=$input['detection_mode']??'occupied';
    if($mode!=='occupied')throw new InvalidArgumentException('Outage detection uses occupied service connections, excluding unused and upstream slots.');
    $pdo=geonet_pdo();$pdo->beginTransaction();
    try{
        // Capacity writers lock the target NAP as well. Serialize all topology
        // changes and check occupancy against the latest committed assignments.
        $pdo->query("SELECT id FROM network_assets WHERE asset_type='nap' ORDER BY id FOR UPDATE")->fetchAll();
        $current=geonet_nap_topology();
        if(!is_string($input['version']??null)||!hash_equals(geonet_topology_version($current),$input['version']))throw new InvalidArgumentException('NAPs, connections or occupancy changed. Reload and review the topology before saving.');
        $nodes=geonet_validate_nap_topology($input['nodes']??null,$current);
        $q=$pdo->prepare("INSERT INTO nap_topology(nap_id,is_mother,upstream_kind,parent_nap_id,upstream_slot,parent_slot) VALUES(?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE is_mother=VALUES(is_mother),upstream_kind=VALUES(upstream_kind),parent_nap_id=VALUES(parent_nap_id),upstream_slot=VALUES(upstream_slot),parent_slot=VALUES(parent_slot)");
        foreach($nodes as $node)$q->execute([$node['id'],(int)$node['is_mother'],$node['upstream_kind'],$node['parent_nap_id'],$node['upstream_slot'],$node['parent_slot']]);
        geonet_set_setting('nap_topology_detection_mode',$mode);
        geonet_notify_role('admin','network_map','NAP connections updated','Mother NAPs, server links and downstream slot connections were updated.','nap-topology.php');
        $pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}

function geonet_topology_outage_evidence($simulationRows = null)
{
    $nodes=array_column(geonet_nap_topology(),null,'id');$children=[];$configured=[];$direct=[];$active=[];
    foreach($nodes as $id=>$node){
        if($node['upstream_kind']!=='none')$configured[$id]=true;
        if($node['upstream_kind']==='nap'&&isset($nodes[$node['parent_nap_id']])){$children[$node['parent_nap_id']][]=$id;$configured[$node['parent_nap_id']]=true;}
    }
    $rows=$simulationRows ?? geonet_pdo()->query("SELECT s.id,s.nap_box_id,s.barangay_id,s.status,
        EXISTS(SELECT 1 FROM service_interruptions r WHERE r.subscriber_id=s.id AND r.status<>'resolved') AS reported
        FROM subscribers s WHERE s.nap_box_id IS NOT NULL ORDER BY s.id")->fetchAll();
    foreach($rows as $row){$direct[(int)$row['nap_box_id']][]=$row;if($row['status']==='offline'&&$row['reported'])$active[(int)$row['id']]=true;}
    $memo=[];$visiting=[];
    $walk=function($id)use(&$walk,&$memo,&$visiting,$nodes,$children,$direct,$active){
        if(isset($memo[$id]))return $memo[$id];
        if(isset($visiting[$id]))return ['allDown'=>false,'reports'=>[],'connections'=>0,'downstream'=>[]];
        $visiting[$id]=true;$reports=[];$count=0;$slots=count($direct[$id]??[])+count($children[$id]??[]);$allDown=$slots>0;$downstream=[];
        foreach($direct[$id]??[] as $subscriber){$count++;if(isset($active[(int)$subscriber['id']]))$reports[]=(int)$subscriber['id'];else $allDown=false;}
        foreach($children[$id]??[] as $child){$branch=$walk($child);$allDown=$allDown&&$branch['allDown'];$reports=array_merge($reports,$branch['reports']);$count+=$branch['connections'];$downstream=array_merge($downstream,[$child],$branch['downstream']);}
        // An empty downstream branch has no evidence of failure and therefore
        // does not justify declaring its parent down. Pending applications also
        // provide no service outage evidence. Unused and upstream slots never count.
        unset($visiting[$id]);return $memo[$id]=['allDown'=>$allDown,'reports'=>array_values(array_unique($reports)),'connections'=>$count,'downstream'=>$downstream];
    };
    foreach($configured as $id=>$_)$walk($id);
    $clusters=[];$covered=[];
    foreach($configured as $id=>$_){
        $state=$memo[$id];if(!$state['allDown'])continue;
        $cursor=$nodes[$id]['parent_nap_id'];$ancestorDown=false;$seen=[];
        while($cursor!==null&&isset($nodes[$cursor])&&!isset($seen[$cursor])){if(($memo[$cursor]['allDown']??false)){$ancestorDown=true;break;}$seen[$cursor]=true;$cursor=$nodes[$cursor]['parent_nap_id'];}
        if($ancestorDown)continue;
        foreach($state['reports'] as $subscriber)$covered[$subscriber]=true;
        $node=$nodes[$id];$reports=count($state['reports']);
        $clusters[]=['id'=>'topology-'.$id,'barangayId'=>$node['barangay_id'],'barangay'=>$node['barangay']??'Network branch',
            'lat'=>$node['lat'],'lng'=>$node['lng'],'reports'=>$reports,'unassignedReports'=>0,'suspectedNapCount'=>1,
            'subscriberIds'=>array_values($state['reports']),'topologyBased'=>true,'scopeLabel'=>'the branch supplied by '.$node['name'],
            'naps'=>[['id'=>$id,'name'=>$node['name'],'lat'=>$node['lat'],'lng'=>$node['lng'],'reports'=>$reports,'suspected'=>true,
                'allOccupiedDown'=>true,'affectedConnections'=>$state['connections'],'downstreamNapIds'=>$state['downstream']]]];
    }
    return ['clusters'=>$clusters,'covered'=>$covered,'configured'=>$configured];
}
