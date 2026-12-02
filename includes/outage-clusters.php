<?php
require_once __DIR__ . '/interruptions.php';

function geonet_report_cluster_threshold()
{
    return 6; // More than five distinct active reporting connections.
}

// Derive the current evidence from open reports, never from seeded outage rows
// or offline status alone. DISTINCT prevents repeat reports/history from
// inflating the number of affected connections. Current assignments determine
// localization; a missing or mismatched NAP must not be guessed geographically.
function geonet_detect_report_clusters($simulation = null)
{
    geonet_ensure_interruption_schema();
    geonet_ensure_nap_topology();
    $topology=geonet_topology_outage_evidence($simulation['subscribers']??null);
    $rows=$simulation['reportRows'] ?? geonet_pdo()->query("SELECT DISTINCT s.id,b.id AS barangay_id,b.name AS barangay,b.lat AS barangay_lat,b.lng AS barangay_lng,
        n.id AS nap_id,n.name AS nap_name,n.lat AS nap_lat,n.lng AS nap_lng
        FROM service_interruptions r JOIN subscribers s ON s.id=r.subscriber_id
        JOIN barangays b ON b.id=s.barangay_id
        LEFT JOIN network_assets n ON n.id=s.nap_box_id AND n.asset_type='nap' AND n.barangay_id=s.barangay_id
        WHERE r.status<>'resolved' AND s.status='offline'
        ORDER BY b.id,n.id,s.id")->fetchAll();
    $groups=[];$threshold=geonet_report_cluster_threshold();
    foreach ($rows as $row) {
        if(isset($topology['covered'][(int)$row['id']]))continue;
        $id=(int)$row['barangay_id'];
        if (!isset($groups[$id])) $groups[$id]=['id'=>'reports-'.$id,'barangayId'=>$id,'barangay'=>$row['barangay'],
            'lat'=>(float)$row['barangay_lat'],'lng'=>(float)$row['barangay_lng'],'subscriberIds'=>[],'reports'=>0,'unassignedReports'=>0,'naps'=>[]];
        $cluster=&$groups[$id];$cluster['reports']++;$cluster['subscriberIds'][]=(int)$row['id'];
        if ($row['nap_id']===null) $cluster['unassignedReports']++;
        else {
            $napId=(int)$row['nap_id'];
            if (!isset($cluster['naps'][$napId])) $cluster['naps'][$napId]=['id'=>$napId,'name'=>$row['nap_name'],
                'lat'=>(float)$row['nap_lat'],'lng'=>(float)$row['nap_lng'],'reports'=>0];
            $cluster['naps'][$napId]['reports']++;
        }
        unset($cluster);
    }
    $clusters=[];
    foreach ($groups as $cluster) {
        if ($cluster['reports']<$threshold) continue;
        $cluster['suspectedNapCount']=0;
        $cluster['naps']=array_values($cluster['naps']);
        foreach ($cluster['naps'] as &$nap) {
            $nap['suspected']=$nap['reports']>=$threshold && !isset($topology['configured'][$nap['id']]);
            if ($nap['suspected']) $cluster['suspectedNapCount']++;
        }
        unset($nap);
        usort($cluster['naps'],static fn($a,$b)=>($b['reports']<=>$a['reports']) ?: ($a['id']<=>$b['id']));
        $clusters[]=$cluster;
    }
    $clusters=array_merge($topology['clusters'],$clusters);
    usort($clusters,static fn($a,$b)=>($b['reports']<=>$a['reports']) ?: ($a['barangayId']<=>$b['barangayId']));
    return $clusters;
}
