(() => {
    const escape=value=>String(value??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    const states=new WeakMap();
    const progress=cluster=>cluster.restoration?`<p><strong>Restoration confirmations: ${Number(cluster.restoration.confirmed)} / ${Number(cluster.restoration.required)}</strong><br>Five distinct subscribers must confirm restoration, or all affected subscribers when fewer than five. Technician completion and timeouts do not count.</p>`:'';
    function popup(cluster,nap) {
        return (cluster.mockPreview ? '<strong>MOCK PREVIEW</strong><br>' : '') + `<strong>${escape(nap ? 'Suspected NAP outage: '+nap.name : 'Reported outage cluster: '+cluster.barangay)}</strong><br>`+
            `${nap ? Number(nap.reports)+(cluster.restoration?.confirmed?' connections affected when localized. ':nap.allOccupiedDown?' active reports in this NAP branch. ':' active reports share this NAP. ') : ''}${Number(cluster.reports)} distinct reporting connections in ${escape(cluster.scopeLabel || cluster.barangay)}.<br>`+
            (nap ? (nap.allOccupiedDown ? (cluster.restoration?.confirmed ? 'Branch outage remains active until the subscriber restoration threshold is reached.' : 'All occupied subscriber connections and downstream branches report down. Unused and upstream slots are excluded. Technician verification is required.') : 'Based on registered NAP assignments; technician verification is required.') : 'No NAP can be localized from the current evidence. Check the per-NAP counts and saved connections.') + progress(cluster) + (window.GeoNetNapBranches?.form(cluster)||'');
    }
    function render(container,clusters) {
        if (!container) return;
        container.innerHTML=clusters.map(cluster=>`<article class="report-cluster-card">${cluster.mockPreview ? '<p class="side-meta">MOCK PREVIEW</p>' : ''}<h4>${escape(cluster.barangay)} <span class="badge offline">${Number(cluster.reports)} active reports</span></h4><p>${cluster.suspectedNapCount ? (cluster.topologyBased?(cluster.restoration?.confirmed?'Branch outage awaiting subscriber restoration confirmations.':'All occupied service branches report down; downstream NAPs are grouped at the suspected upstream box.'):Number(cluster.suspectedNapCount)+' suspected NAP location(s); technician verification required.') : 'Barangay-level alert: no NAP localized from current evidence.'}</p>${progress(cluster)}<ul>${cluster.naps.map(nap=>`<li>${escape(nap.name)}: ${Number(nap.reports)} reports${nap.suspected ? ' — suspected outage' : ''}${nap.suspected ? ` <button class="btn btn-outline" type="button" data-cluster="${escape(cluster.id)}" data-cluster-nap="${Number(nap.id)}">Locate NAP</button>` : ''}</li>`).join('')}${cluster.unassignedReports ? `<li>${Number(cluster.unassignedReports)} reports without a valid NAP assignment in this barangay.</li>` : ''}</ul><button class="btn btn-outline" type="button" data-cluster="${escape(cluster.id)}">Locate barangay cluster</button> <a class="btn btn-outline" href="interruptions.php">Review interruption reports</a>${window.GeoNetNapBranches?.form(cluster)||''}</article>`).join('')||'<p class="side-meta">No qualifying report clusters or fully affected NAP branches.</p>';
    }
    function updateMap(map,clusters,visible=true) {
        if (!map) return;
        let state=states.get(map);
        if (!state) {state={group:L.layerGroup().addTo(map),signature:null,markers:new Map()};states.set(map,state);}
        const signature=JSON.stringify([visible,clusters]);
        if (signature===state.signature) return;
        state.signature=signature;state.group.clearLayers();state.markers.clear();
        if (!visible) return;
        for (const cluster of clusters) {
            const suspected=cluster.naps.filter(nap=>nap.suspected);
            const targets=suspected.length ? suspected : [null];
            for (const nap of targets) {
                const lat=nap?nap.lat:cluster.lat,lng=nap?nap.lng:cluster.lng;
                const title=nap ? 'Suspected NAP outage: '+nap.name : 'Reported outage cluster: '+cluster.barangay;
                const marker=L.marker([lat,lng],{title,zIndexOffset:1200,icon:L.divIcon({className:'report-cluster-pin',
                    html:'<span aria-hidden="true">!</span>',iconSize:[30,30],iconAnchor:[15,30]})})
                    .bindPopup(popup(cluster,nap)).bindTooltip(escape(title)).addTo(state.group);
                state.markers.set(cluster.id+':'+(nap?nap.id:'barangay'),marker);
            }
        }
    }
    function locate(map,cluster,napId) {
        const state=states.get(map);
        const nap=cluster.naps.find(item=>String(item.id)===String(napId) && item.suspected);
        if (nap) {
            map.flyTo([nap.lat,nap.lng],17);
            state?.markers.get(cluster.id+':'+nap.id)?.openPopup();
        } else {
            const points=[[cluster.lat,cluster.lng],...cluster.naps.filter(item=>item.suspected).map(item=>[item.lat,item.lng])];
            map.fitBounds(points,{padding:[40,40],maxZoom:15});
            state?.markers.get(cluster.id+':barangay')?.openPopup();
        }
    }
    window.GeoNetReportClusters={render,updateMap,locate,popup};
})();
