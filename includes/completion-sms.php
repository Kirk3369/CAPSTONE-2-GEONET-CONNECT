<?php
require_once __DIR__ . '/maintenance.php';
require_once __DIR__ . '/sms-delivery.php';

function geonet_ensure_completion_sms()
{
    geonet_ensure_mapping_schema();
    geonet_ensure_work_orders();
    geonet_pdo()->exec("CREATE TABLE IF NOT EXISTS completion_sms (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        event_key CHAR(64) NOT NULL,
        mode ENUM('mock','live') NOT NULL,
        phone VARCHAR(20) NOT NULL,
        status VARCHAR(32) NOT NULL DEFAULT 'processing',
        note TEXT NULL,
        actor_user_id INT UNSIGNED NOT NULL,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_completion_recipient (event_key,mode,phone)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

// The recipient and message are always derived from the assigned work, not
// supplied by the browser. An interruption's completion timestamp separates
// subsequent repair attempts after a subscriber reports that it is still down.
function geonet_completion_assignments($userId)
{
    $pdo=geonet_pdo();
    geonet_ensure_nap_branches();
    $queries=[
        'nap_branch'=>"SELECT j.id,s.full_name AS name,s.phone,n.name AS reference,j.version AS revision
            FROM nap_branch_jobs j JOIN technicians t ON t.id=j.technician_id JOIN network_assets n ON n.id=j.nap_id
            JOIN nap_branch_members m ON m.job_id=j.id AND m.completion_version=j.version
            JOIN service_interruptions r ON r.id=m.report_id JOIN subscribers s ON s.id=r.subscriber_id
            WHERE t.user_id=? AND j.status='completed' AND r.status='awaiting_confirmation' AND (r.confirmation_due_at>NOW() OR EXISTS(SELECT 1 FROM report_cluster_members cm JOIN report_cluster_incidents ci ON ci.id=cm.incident_id WHERE cm.report_id=r.id AND ci.state='active'))",
        'interruption'=>"SELECT r.id, s.full_name AS name,s.phone,s.public_id AS reference,r.completed_at AS revision,r.confirmation_due_at AS confirmation_deadline,
            EXISTS(SELECT 1 FROM report_cluster_members cm JOIN report_cluster_incidents ci ON ci.id=cm.incident_id WHERE cm.report_id=r.id AND ci.state='active') AS cluster_waiting
            FROM service_interruptions r JOIN subscribers s ON s.id=r.subscriber_id
            JOIN technicians t ON t.id=r.assigned_technician_id
            WHERE t.user_id=? AND r.status='awaiting_confirmation' AND (r.confirmation_due_at>NOW() OR EXISTS(SELECT 1 FROM report_cluster_members cm JOIN report_cluster_incidents ci ON ci.id=cm.incident_id WHERE cm.report_id=r.id AND ci.state='active')) AND r.completed_at IS NOT NULL AND NOT EXISTS(SELECT 1 FROM nap_branch_members m JOIN nap_branch_jobs j ON j.id=m.job_id WHERE m.report_id=r.id AND j.status NOT IN ('closed','superseded'))",
        'subscription'=>"SELECT r.id,r.full_name AS name,r.phone,r.status AS approval_status,CONCAT('Application #',r.id) AS reference,COALESCE(r.dispatched_at,r.created_at) AS revision
            FROM subscription_requests r JOIN technicians t ON t.id=r.assigned_technician_id
            WHERE t.user_id=? AND r.technician_response='accepted' AND r.technician_work_status='completed' AND r.status IN ('pending','approved')",
        'maintenance'=>"SELECT w.id,s.full_name AS name,s.phone,CONCAT('Maintenance #',w.id) AS reference,w.completed_at AS revision
            FROM maintenance_work_orders w JOIN technicians t ON t.id=w.technician_id
            JOIN service_interruptions r ON r.id=w.interruption_id JOIN subscribers s ON s.id=r.subscriber_id
            WHERE t.user_id=? AND w.status='completed'",
        'job'=>"SELECT j.id,s.full_name AS name,s.phone,j.public_id AS reference,o.resolved_at AS revision
            FROM jobs j JOIN technicians t ON t.id=j.technician_id JOIN outages o ON o.id=j.outage_id
            JOIN outage_subscribers os ON os.outage_id=o.id JOIN subscribers s ON s.id=os.subscriber_id
            WHERE t.user_id=? AND j.status='resolved' AND o.status='resolved'"
    ];
    $items=[];
    foreach ($queries as $kind=>$sql) {
        $q=$pdo->prepare($sql);$q->execute([$userId]);
        foreach ($q->fetchAll() as $row) {
            $key=$kind.':'.$row['id'];
            if (!isset($items[$key])) {
                $message=$kind==='interruption'
                    ? 'GeoNet: Your technician marked repair '.$row['reference'].' complete. Confirm restoration in your portal or reply RESTORED '.$row['reference'].'. If still down, reply DOWN '.$row['reference'].'. '.(!empty($row['cluster_waiting'])?'The cluster needs five distinct subscriber confirmations, or all affected subscribers when fewer than five.':'Please respond by '.$row['confirmation_deadline'].' (Manila time).')
                    : ($kind==='subscription'
                        ? 'GeoNet: Technician work for '.$row['reference'].' is complete. '.($row['approval_status']==='pending' ? 'Final activation remains subject to administrator approval.' : 'Your application has administrator approval. Check your portal for subscription details.')
                        : ($kind==='maintenance'
                            ? 'GeoNet: Scheduled work for '.$row['reference'].' is complete. This does not confirm restoration of a linked interruption. Check your portal for repair status.'
                            : 'GeoNet: Technician work for outage assignment '.$row['reference'].' is complete. If your connection is still down, report it through SMS or your service contact.'));
                if($kind==='nap_branch')$message='GeoNet: Branch repair at '.$row['reference'].' is complete. Confirm restoration in your portal or reply RESTORED followed by your connection ID. If still down, reply DOWN followed by your connection ID. The cluster needs five distinct subscriber confirmations, or all affected subscribers when fewer than five.';
                $items[$key]=['key'=>$key,'kind'=>$kind,'id'=>(int)$row['id'],'reference'=>$row['reference'],'revision'=>$row['revision'],
                    'event_key'=>hash('sha256',$key.':'.$row['revision']),'message'=>$message,'recipients'=>[]];
            }
            $phone=geonet_sms_delivery_phone($row['phone']);
            $recipientKey=$phone ?? 'invalid:'.$row['name'];
            $items[$key]['recipients'][$recipientKey]=['name'=>$row['name'],'phone'=>$phone];
        }
    }
    return array_values($items);
}

function geonet_completion_preview($userId, $config)
{
    $q=geonet_pdo()->prepare('SELECT phone,status,note FROM completion_sms WHERE event_key=? AND mode=?');
    $items=geonet_completion_assignments($userId);
    foreach ($items as &$item) {
        $q->execute([$item['event_key'],!empty($config['mock_mode'])?'mock':'live']);
        $receipts=array_column($q->fetchAll(),null,'phone');
        $item['canSend']=false;
        foreach ($item['recipients'] as &$recipient) {
            $receipt=$receipts[$recipient['phone']] ?? null;
            $recipient['status']=$recipient['phone'] ? ($receipt['status'] ?? 'ready') : 'invalid';
            $recipient['note']=$receipt['note'] ?? ($recipient['phone'] ? '' : 'No valid registered mobile number.');
            if (in_array($recipient['status'],['ready','failed'],true)) $item['canSend']=true;
            $recipient['phone']=$recipient['phone'] ? '••••'.substr($recipient['phone'],-4) : 'Unavailable';
        }
        unset($recipient);
        $item['recipients']=array_values($item['recipients']);
        unset($item['event_key']);
    }
    unset($item);
    return $items;
}

function geonet_send_completion_sms($userId, $input, $config)
{
    if (empty($config['enabled'])) throw new InvalidArgumentException('SMS is disabled in administrator Settings.');
    if (!isset($input['expectedMock']) || $input['expectedMock'] !== !empty($config['mock_mode'])) throw new InvalidArgumentException('SMS mode changed. Reload the preview before sending.');
    if (empty($config['mock_mode']) && (empty($config['username']) || empty($config['password']) || !function_exists('curl_init'))) throw new InvalidArgumentException('Live SMS is not configured. Ask the administrator to check SMS Settings.');
    $assignment=null;
    foreach (geonet_completion_assignments($userId) as $item) if ($item['key']===($input['key']??null)) $assignment=$item;
    if (!$assignment || (string)$assignment['revision'] !== (string)($input['revision']??'')) throw new InvalidArgumentException('This completed assignment is unavailable or changed. Reload the preview.');
    if (count($assignment['recipients'])>1000) throw new InvalidArgumentException('This assignment exceeds the 1,000-recipient SMS limit. Ask the administrator to notify a smaller group.');
    $pdo=geonet_pdo();$mode=!empty($config['mock_mode'])?'mock':'live';$results=[];$claimed=[];
    foreach ($assignment['recipients'] as $recipient) {
        if (!$recipient['phone']) continue;
        // INSERT IGNORE plus conditional retry is an atomic claim across tabs,
        // users and requests. Unknown/processing/queued claims stay reserved.
        $q=$pdo->prepare('INSERT IGNORE INTO completion_sms(event_key,mode,phone,actor_user_id) VALUES(?,?,?,?)');
        $q->execute([$assignment['event_key'],$mode,$recipient['phone'],$userId]);
        if (!$q->rowCount()) {
            $q=$pdo->prepare("UPDATE completion_sms SET status='processing',note=NULL,actor_user_id=?,updated_at=NOW() WHERE event_key=? AND mode=? AND phone=? AND status='failed'");
            $q->execute([$userId,$assignment['event_key'],$mode,$recipient['phone']]);
            if (!$q->rowCount()) continue;
        }
        $claimed[]=$recipient;
    }
    if (!$claimed) return [];
    try { $result=geonet_deliver_sms($config,array_column($claimed,'phone'),$assignment['message']); }
    catch (Throwable $e) { error_log('Completion SMS transport: '.$e->getMessage()); $result=['status'=>'unknown','note'=>'Sending was interrupted. Ask the administrator to check SMSGate before retrying.']; }
    // Save the durable receipts and delivery logs together, after the external
    // request. A crash leaves processing claims rather than allowing duplicates.
    $pdo->beginTransaction();
    try {
        foreach ($claimed as $recipient) {
            $q=$pdo->prepare('UPDATE completion_sms SET status=?,note=?,updated_at=NOW() WHERE event_key=? AND mode=? AND phone=?');
            $q->execute([$result['status'],$result['note'],$assignment['event_key'],$mode,$recipient['phone']]);
            geonet_log_sms(['id'=>bin2hex(random_bytes(8)),'name'=>$recipient['name'],'role'=>'subscriber','phone'=>$recipient['phone'],
                'context'=>'completion','message'=>$assignment['message'],'status'=>$result['status'],'provider'=>$mode==='mock'?'mock':'smsgate',
                'note'=>$assignment['key'].' / '.$result['note']]);
            $results[]=$result;
        }
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    return $results;
}
