<?php
function geonet_ensure_nap_branches()
{
    static $ready=false;if($ready)return;
    require_once __DIR__.'/interruptions.php';geonet_ensure_interruption_schema();geonet_ensure_nap_topology();
    geonet_pdo()->exec("CREATE TABLE IF NOT EXISTS nap_branch_jobs (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        nap_id INT UNSIGNED NOT NULL,
        technician_id INT UNSIGNED NOT NULL,
        status ENUM('assigned','accepted','en_route','completed','returned','closed','superseded') NOT NULL DEFAULT 'assigned',
        version INT UNSIGNED NOT NULL DEFAULT 1,
        assigned_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        completed_at DATETIME NULL,
        note VARCHAR(2000) NOT NULL DEFAULT '',
        FOREIGN KEY(nap_id) REFERENCES network_assets(id) ON DELETE RESTRICT,
        FOREIGN KEY(technician_id) REFERENCES technicians(id) ON DELETE RESTRICT
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    geonet_pdo()->exec("CREATE TABLE IF NOT EXISTS nap_branch_members (
        report_id BIGINT UNSIGNED PRIMARY KEY,
        job_id BIGINT UNSIGNED NOT NULL,
        completion_version INT UNSIGNED NULL,
        FOREIGN KEY(report_id) REFERENCES service_interruptions(id) ON DELETE CASCADE,
        FOREIGN KEY(job_id) REFERENCES nap_branch_jobs(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");$ready=true;
}

function geonet_nap_branch_jobs($role='admin',$userId=null)
{
    geonet_ensure_nap_branches();$pdo=geonet_pdo();
    $rows=$pdo->prepare("SELECT j.*,n.name AS nap_name,n.lat,n.lng,t.full_name AS technician_name,t.user_id AS technician_user_id
        FROM nap_branch_jobs j JOIN network_assets n ON n.id=j.nap_id JOIN technicians t ON t.id=j.technician_id
        WHERE j.status NOT IN ('closed','superseded')".($role==='technician'?' AND t.user_id=?':'').' ORDER BY j.id DESC');
    $rows->execute($role==='technician'?[$userId]:[]);$jobs=[];
    foreach($rows->fetchAll() as $job){
        $q=$pdo->prepare("SELECT r.*,s.public_id AS connection_id,s.full_name FROM nap_branch_members m
            JOIN service_interruptions r ON r.id=m.report_id JOIN subscribers s ON s.id=r.subscriber_id WHERE m.job_id=? ORDER BY r.id");$q->execute([$job['id']]);$reports=$q->fetchAll();
        $open=array_filter($reports,fn($r)=>$r['status']!=='resolved');
        if(!$open){$pdo->prepare("UPDATE nap_branch_jobs SET status='closed' WHERE id=?")->execute([$job['id']]);continue;}
        if($job['status']==='completed' && array_filter($open,fn($r)=>in_array($r['status'],['accepted','en_route'],true))){
            $pdo->prepare("UPDATE nap_branch_jobs SET status='accepted',version=version+1 WHERE id=?")->execute([$job['id']]);$job['status']='accepted';$job['version']++;
        }
        foreach(['id','nap_id','technician_id','version','technician_user_id'] as $key)$job[$key]=(int)$job[$key];
        $progressQuery=$pdo->prepare("SELECT i.id,i.state FROM report_cluster_incidents i JOIN report_cluster_members cm ON cm.incident_id=i.id JOIN nap_branch_members bm ON bm.report_id=cm.report_id WHERE bm.job_id=? ORDER BY (i.state='active') DESC,i.id DESC LIMIT 1");
        $progressQuery->execute([$job['id']]);$incident=$progressQuery->fetch();
        $job['restoration']=$incident?array_merge(geonet_cluster_confirmation_progress($incident['id']),['restored'=>$incident['state']==='restored']):null;
        $job['reports']=$reports;$job['open_count']=count($open);$job['affected_count']=count($reports);$jobs[]=$job;
    }
    return $jobs;
}

function geonet_nap_branch_contexts()
{
    geonet_ensure_nap_branches();$map=[];
    foreach(geonet_report_clusters() as $cluster){
        if(empty($cluster['topologyBased']))continue;
        $nap=$cluster['naps'][0];foreach($cluster['subscriberIds'] as $id)$map[(int)$id]=['napId'=>$nap['id'],'name'=>$nap['name'],'jobId'=>null,'technicianId'=>null,'technicianName'=>null];
    }
    foreach(geonet_nap_branch_jobs() as $job)foreach($job['reports'] as $report)if($report['status']!=='resolved')
        $map[(int)$report['subscriber_id']]=['napId'=>$job['nap_id'],'name'=>$job['nap_name'],'jobId'=>$job['id'],
            'technicianId'=>$job['status']==='returned'?null:$job['technician_id'],'technicianName'=>$job['status']==='returned'?null:$job['technician_name']];
    return $map;
}

function geonet_nap_branch_activity($userId)
{
    $groups=[];
    foreach(geonet_nap_branch_contexts() as $subscriberId=>$branch){
        $id=$branch['napId'];if(!isset($groups[$id]))$groups[$id]=['branch'=>$branch,'subscribers'=>[]];
        $groups[$id]['subscribers'][]=$subscriberId;
    }
    $items=[];$pdo=geonet_pdo();
    foreach($groups as $id=>$group){
        $branch=$group['branch'];$ids=$group['subscribers'];
        $q=$pdo->prepare("SELECT MAX(COALESCE(e.created_at,r.reported_at)) AS updated_at,
            SUM(r.status<>'awaiting_confirmation') AS assignable
            FROM service_interruptions r LEFT JOIN service_interruption_events e ON e.id=(SELECT MAX(h.id) FROM service_interruption_events h WHERE h.interruption_id=r.id)
            WHERE r.status<>'resolved' AND r.subscriber_id IN (".implode(',',array_fill(0,count($ids),'?')).')');
        $q->execute($ids);$state=$q->fetch();if(!$state['updated_at'])continue;
        $q=$pdo->prepare('SELECT cleared_at FROM notification_clears WHERE user_id=?');$q->execute([$userId]);$clear=$q->fetchColumn();
        if($clear&&$state['updated_at']<=$clear)continue;
        $items[]=['id'=>null,'activity_key'=>'branch:'.$id,'type'=>'nap_branch',
            'title'=>'NAP branch outage: '.$branch['name'],
            'message'=>count($ids).' open subscriber reports · '.($branch['technicianName']??'Needs centralized NAP assignment'),
            'link'=>'dashboard.php?napBranch='.$id.'#dashboard','created_at'=>str_replace(' ','T',$state['updated_at']),'unread'=>0,
            'assigned_technician'=>$branch['technicianId']?['id'=>$branch['technicianId'],'name'=>$branch['technicianName']]:null,
            'assignment'=>(int)$state['assignable']===count($ids)?['kind'=>'nap_branch','id'=>$id,'assigned'=>(bool)$branch['technicianId']]:null];
    }
    return $items;
}

function geonet_assign_nap_branch($napId,$technicianId,$actor)
{
    geonet_ensure_nap_branches();$napId=filter_var($napId,FILTER_VALIDATE_INT);$technicianId=filter_var($technicianId,FILTER_VALIDATE_INT);$pdo=geonet_pdo();
    $q=$pdo->prepare("SELECT id FROM users WHERE id=? AND role='admin' AND is_active=1");$q->execute([$actor]);if(!$q->fetchColumn())throw new InvalidArgumentException('Administrator access required.');
    $pdo->beginTransaction();
    try{
        $pdo->query("SELECT id FROM network_assets WHERE asset_type='nap' ORDER BY id FOR UPDATE")->fetchAll();
        $q=$pdo->prepare("SELECT t.id,t.user_id FROM technicians t JOIN users u ON u.id=t.user_id WHERE t.id=? AND u.is_active=1 AND u.role='technician'");$q->execute([$technicianId]);$tech=$q->fetch();if(!$tech)throw new InvalidArgumentException('Choose an active technician.');
        $clusters=array_filter(geonet_report_clusters(),fn($c)=>!empty($c['topologyBased']));$subscriberIds=[];
        foreach($clusters as $cluster)if($cluster['naps'][0]['id']===$napId)$subscriberIds=$cluster['subscriberIds'];
        $existing=null;foreach(geonet_nap_branch_jobs() as $job)if($job['nap_id']===$napId){$existing=$job;break;}
        if($existing)foreach($existing['reports'] as $report)if($report['status']!=='resolved')$subscriberIds[]=(int)$report['subscriber_id'];
        $subscriberIds=array_values(array_unique($subscriberIds));if(!$subscriberIds)throw new InvalidArgumentException('No active branch outage is available at this NAP.');
        $q=$pdo->prepare("SELECT id,status FROM service_interruptions WHERE status<>'resolved' AND subscriber_id IN (".implode(',',array_fill(0,count($subscriberIds),'?')).') ORDER BY subscriber_id,id');$q->execute($subscriberIds);$reports=$q->fetchAll();
        foreach($reports as $report)if($report['status']==='awaiting_confirmation')throw new InvalidArgumentException('This branch has repairs awaiting subscriber confirmation. Their deadlines cannot be reset by reassignment.');
        $reportIds=array_map('intval',array_column($reports,'id'));if(!$reportIds)throw new InvalidArgumentException('No open branch reports remain.');
        $q=$pdo->prepare('SELECT DISTINCT j.* FROM nap_branch_jobs j JOIN nap_branch_members m ON m.job_id=j.id WHERE m.report_id IN ('.implode(',',array_fill(0,count($reportIds),'?')).") AND j.status NOT IN ('closed','superseded')");$q->execute($reportIds);
        foreach($q->fetchAll() as $old){
            if($existing&&(int)$old['id']===$existing['id'])continue;
            $q2=$pdo->prepare("SELECT r.id FROM nap_branch_members m JOIN service_interruptions r ON r.id=m.report_id WHERE m.job_id=? AND r.status<>'resolved'");$q2->execute([$old['id']]);
            if(array_diff(array_map('intval',$q2->fetchAll(PDO::FETCH_COLUMN)),$reportIds))throw new InvalidArgumentException('Some reports already belong to another centralized NAP job. Reassign that NAP job first.');
            $pdo->prepare("UPDATE nap_branch_jobs SET status='superseded' WHERE id=?")->execute([$old['id']]);
        }
        if($existing){$jobId=$existing['id'];$pdo->prepare("UPDATE nap_branch_jobs SET technician_id=?,status='assigned',version=version+1,assigned_at=NOW(),completed_at=NULL,note='' WHERE id=?")->execute([$technicianId,$jobId]);}
        else{$pdo->prepare('INSERT INTO nap_branch_jobs(nap_id,technician_id) VALUES(?,?)')->execute([$napId,$technicianId]);$jobId=(int)$pdo->lastInsertId();}
        $member=$pdo->prepare('INSERT INTO nap_branch_members(report_id,job_id) VALUES(?,?) ON DUPLICATE KEY UPDATE job_id=VALUES(job_id),completion_version=NULL');
        foreach($reports as $report){$member->execute([$report['id'],$jobId]);geonet_interruption_action($report['id'],'admin',$actor,'assign',['technicianId'=>$technicianId],$jobId);}
        $q=$pdo->prepare('SELECT name FROM network_assets WHERE id=?');$q->execute([$napId]);$name=$q->fetchColumn();
        geonet_notify_user($tech['user_id'],'service','NAP branch assigned',$name.': '.count($reports).' subscriber reports grouped into one branch repair.','technician.php#jobs');
        geonet_notify_role('admin','service','NAP branch assigned',$name.': centralized technician assignment updated.','dashboard.php?napBranch='.$napId.'#dashboard');
        $pdo->commit();return $jobId;
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}

function geonet_nap_branch_action($jobId,$userId,$action,$note='')
{
    geonet_ensure_nap_branches();$pdo=geonet_pdo();$pdo->beginTransaction();
    try{
        $pdo->query("SELECT id FROM network_assets WHERE asset_type='nap' ORDER BY id FOR UPDATE")->fetchAll();
        $q=$pdo->prepare('SELECT j.*,n.name AS nap_name FROM nap_branch_jobs j JOIN network_assets n ON n.id=j.nap_id JOIN technicians t ON t.id=j.technician_id WHERE j.id=? AND t.user_id=? FOR UPDATE');$q->execute([$jobId,$userId]);$job=$q->fetch();
        if(!$job)throw new InvalidArgumentException('This NAP branch is not assigned to you.');
        $transitions=['accept'=>['assigned','accepted'],'en_route'=>['accepted','en_route'],'complete'=>['en_route','completed'],'decline'=>['assigned','returned'],'not_completed'=>['accepted','returned']];
        if(!isset($transitions[$action])||($job['status']!==$transitions[$action][0]&&!($action==='not_completed'&&$job['status']==='en_route')))throw new InvalidArgumentException('Refresh the page; this branch action is no longer available.');
        if(!is_string($note)||strlen($note)>2000||(in_array($action,['decline','not_completed'],true)&&trim($note)===''))throw new InvalidArgumentException('Enter a reason of up to 2,000 bytes.');
        $q=$pdo->prepare('SELECT r.id,r.status FROM nap_branch_members m JOIN service_interruptions r ON r.id=m.report_id WHERE m.job_id=? ORDER BY r.subscriber_id,r.id');$q->execute([$jobId]);$reports=$q->fetchAll();$changed=0;$nextVersion=(int)$job['version']+1;
        foreach($reports as $report){
            $eligible=$action==='complete'?['en_route']:($action==='accept'||$action==='decline'?['assigned']:($action==='en_route'?['accepted']:['accepted','en_route']));
            if(!in_array($report['status'],$eligible,true))continue;
            geonet_interruption_action($report['id'],'technician',$userId,$action,['note'=>$note],(int)$jobId);$changed++;
            if($action==='complete')$pdo->prepare('UPDATE nap_branch_members SET completion_version=? WHERE report_id=?')->execute([$nextVersion,$report['id']]);
        }
        if(!$changed)throw new InvalidArgumentException('No reports in this branch are eligible for that action. Refresh first.');
        $pdo->prepare("UPDATE nap_branch_jobs SET status=?,version=?,note=?,completed_at=IF(?='completed',NOW(),completed_at) WHERE id=?")->execute([$transitions[$action][1],$nextVersion,trim($note),$transitions[$action][1],$jobId]);
        geonet_notify_role('admin','service','NAP branch updated',$job['nap_name'].': '.$transitions[$action][1].'.','dashboard.php?napBranch='.$job['nap_id'].'#dashboard');
        $pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}
