<?php
function geonet_ensure_cluster_restoration()
{
    static $ready=false;if($ready)return;
    $pdo=geonet_pdo();
    $pdo->exec("CREATE TABLE IF NOT EXISTS report_cluster_incidents (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        active_key VARCHAR(80) NULL UNIQUE,
        payload_json LONGTEXT NOT NULL,
        state ENUM('active','restored','superseded') NOT NULL DEFAULT 'active',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        restored_at DATETIME NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS report_cluster_members (
        incident_id BIGINT UNSIGNED NOT NULL,
        subscriber_id INT UNSIGNED NOT NULL,
        report_id BIGINT UNSIGNED NOT NULL,
        PRIMARY KEY(incident_id,subscriber_id),
        FOREIGN KEY(incident_id) REFERENCES report_cluster_incidents(id) ON DELETE CASCADE,
        FOREIGN KEY(subscriber_id) REFERENCES subscribers(id) ON DELETE CASCADE,
        FOREIGN KEY(report_id) REFERENCES service_interruptions(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $ready=true;
}

function geonet_cluster_confirmation_progress($incidentId)
{
    $q=geonet_pdo()->prepare("SELECT COUNT(*) AS affected,
        COALESCE(SUM(r.status='resolved' AND r.resolution_method IN ('subscriber_portal','subscriber_sms')),0) AS confirmed,
        COALESCE(SUM(r.status<>'resolved'),0) AS open_reports
        FROM report_cluster_members m JOIN service_interruptions r ON r.id=m.report_id WHERE m.incident_id=?");
    $q->execute([$incidentId]);$row=$q->fetch();
    return ['incidentId'=>(int)$incidentId,'affected'=>(int)$row['affected'],'confirmed'=>(int)$row['confirmed'],
        'required'=>min(5,(int)$row['affected']),'openReports'=>(int)$row['open_reports']];
}

// Persist the original affected group so one confirmation cannot make a
// cluster disappear merely because it falls below the detection threshold.
function geonet_cluster_restoration_sync($detected)
{
    geonet_ensure_cluster_restoration();$pdo=geonet_pdo();
    $active=$pdo->query("SELECT * FROM report_cluster_incidents WHERE state='active' ORDER BY id")->fetchAll();
    $memberQuery=$pdo->prepare('SELECT subscriber_id,report_id FROM report_cluster_members WHERE incident_id=?');
    $groups=[];
    foreach($active as $row){
        $memberQuery->execute([$row['id']]);$row['members']=$memberQuery->fetchAll(PDO::FETCH_KEY_PAIR);
        $row['payload']=json_decode($row['payload_json'],true);$groups[(int)$row['id']]=$row;
    }
    $upsert=$pdo->prepare('INSERT INTO report_cluster_members(incident_id,subscriber_id,report_id) VALUES(?,?,?) ON DUPLICATE KEY UPDATE report_id=GREATEST(report_id,VALUES(report_id))');
    foreach($detected as $cluster){
        $subscribers=array_values(array_unique(array_map('intval',$cluster['subscriberIds']??[])));if(!$subscribers)continue;
        $q=$pdo->prepare("SELECT subscriber_id,COALESCE(MAX(IF(active_subscriber_id=subscriber_id,id,NULL)),MAX(id)) FROM service_interruptions WHERE status<>'resolved' AND subscriber_id IN (".implode(',',array_fill(0,count($subscribers),'?')).') GROUP BY subscriber_id');
        $q->execute($subscribers);$reports=$q->fetchAll(PDO::FETCH_KEY_PAIR);if(!$reports)continue;
        $matches=[];
        foreach($groups as $id=>$group)if(array_intersect_key($reports,$group['members']))$matches[]=$id;
        if(!$matches){
            // Leftover reports from a restored incident do not create another
            // incident until there is a genuinely new report in that group.
            $q=$pdo->prepare("SELECT m.report_id FROM report_cluster_members m JOIN report_cluster_incidents i ON i.id=m.incident_id WHERE i.state='restored' AND m.report_id IN (".implode(',',array_fill(0,count($reports),'?')).')');
            $q->execute(array_values($reports));if(!array_diff(array_values($reports),$q->fetchAll(PDO::FETCH_COLUMN)))continue;
            $pdo->prepare('INSERT INTO report_cluster_incidents(active_key,payload_json) VALUES(?,?) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)')->execute([$cluster['id'],json_encode($cluster)]);
            $id=(int)$pdo->lastInsertId();$groups[$id]=['id'=>$id,'members'=>[],'payload'=>$cluster];$matches=[$id];
        }
        $id=$matches[0];$group=&$groups[$id];$old=$group['payload'];
        foreach(array_slice($matches,1) as $other){
            foreach($groups[$other]['members'] as $subscriber=>$report){$upsert->execute([$id,$subscriber,$report]);$group['members'][$subscriber]=$report;}
            $pdo->prepare("UPDATE report_cluster_incidents SET state='superseded',active_key=NULL WHERE id=?")->execute([$other]);unset($groups[$other]);
        }
        $promotes=!empty($cluster['topologyBased']) && (empty($old['topologyBased']) || in_array($old['naps'][0]['id'],$cluster['naps'][0]['downstreamNapIds']??[],true));
        if(($cluster['id']===$old['id']&&!array_diff_key($group['members'],$reports))||$promotes)$group['payload']=$cluster;
        foreach($reports as $subscriber=>$report){$upsert->execute([$id,$subscriber,$report]);$group['members'][$subscriber]=$report;}
        $pdo->prepare('UPDATE report_cluster_incidents SET active_key=?,payload_json=? WHERE id=?')->execute([$group['payload']['id'],json_encode($group['payload']),$id]);
        unset($group);
    }
    $clusters=[];
    foreach($groups as $id=>$group){
        // A fresh DOWN from an already-confirmed subscriber withdraws that
        // connection's vote while this incident is still awaiting restoration.
        $q=$pdo->prepare("SELECT r.subscriber_id,COALESCE(MAX(IF(r.active_subscriber_id=r.subscriber_id,r.id,NULL)),MAX(r.id)) FROM service_interruptions r JOIN report_cluster_members m ON m.subscriber_id=r.subscriber_id AND m.incident_id=? WHERE r.status<>'resolved' GROUP BY r.subscriber_id");
        $q->execute([$id]);foreach($q->fetchAll(PDO::FETCH_KEY_PAIR) as $subscriber=>$report)$upsert->execute([$id,$subscriber,$report]);
        $progress=geonet_cluster_confirmation_progress($id);
        if($progress['confirmed']>=$progress['required']){
            $pdo->prepare("UPDATE report_cluster_incidents SET state='restored',active_key=NULL,restored_at=NOW() WHERE id=? AND state='active'")->execute([$id]);
            continue;
        }
        $cluster=$group['payload'];$cluster['restoration']=$progress;$cluster['reports']=$progress['openReports'];
        $cluster['subscriberIds']=array_map('intval',array_keys($group['members']));$clusters[]=$cluster;
    }
    return $clusters;
}

function geonet_report_clusters($simulation=null)
{
    require_once __DIR__.'/outage-clusters.php';
    $detected=geonet_detect_report_clusters($simulation);
    if($simulation!==null)return $detected;
    $pdo=geonet_pdo();$ownsTransaction=!$pdo->inTransaction();if($ownsTransaction)$pdo->beginTransaction();
    try{$clusters=geonet_cluster_restoration_sync($detected);if($ownsTransaction)$pdo->commit();return $clusters;}
    catch(Throwable $e){if($ownsTransaction&&$pdo->inTransaction())$pdo->rollBack();throw $e;}
}

function geonet_cluster_holds_automatic_restoration($reportId)
{
    $q=geonet_pdo()->prepare("SELECT m.incident_id FROM report_cluster_members m JOIN report_cluster_incidents i ON i.id=m.incident_id WHERE m.report_id=? AND i.state='active'");
    $q->execute([$reportId]);
    foreach($q->fetchAll(PDO::FETCH_COLUMN) as $id){$p=geonet_cluster_confirmation_progress($id);if($p['confirmed']<$p['required'])return true;}
    return false;
}
