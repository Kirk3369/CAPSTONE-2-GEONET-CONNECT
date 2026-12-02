(() => {
    const app = document.getElementById('announcementsApp');
    const admin = app.dataset.admin === 'true';
    const form = document.getElementById('announcementForm');
    const list = document.getElementById('announcementList');
    const feedback = document.getElementById('announcementFeedback');
    const draftStatus = document.getElementById('announcementDraftStatus');
    const filter = document.getElementById('announcementFilter');
    let rows = [], editing = null, currentDraftId = null, revision = 0, savedRevision = 0;
    let editorKey = newKey(), timer, sending = false, changing = false, compositionStarted = false, queue = Promise.resolve();
    function newKey() { return Array.from(crypto.getRandomValues(new Uint8Array(16)), byte => byte.toString(16).padStart(2,'0')).join(''); }
    const escape = value => String(value ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    const audiences = {all:'Everyone',subscriber:'Subscribers',technician:'Technicians'};
    function render() {
        const shown = rows.filter(row => !filter || filter.value === 'all' || row.status === filter.value);
        list.innerHTML = shown.map(row => `<article class="card panel announcement-card" id="announcement-${Number(row.id)}"><h3>${escape(row.title || 'Untitled draft')}</h3><p class="side-meta">${escape(audiences[row.audience])} ? ${escape(row.published_at ? 'Published: '+row.published_at : 'Created: '+row.created_at)} (Manila time)${admin ? ' ? '+escape(row.status) : ''}</p><div class="announcement-body">${escape(row.body)}</div>${admin ? `<div class="announcement-actions"><button class="btn btn-outline" type="button" data-edit="${Number(row.id)}">${row.status === 'draft' ? 'Continue draft' : 'Edit announcement'}</button>${row.status === 'draft' ? `<button class="btn btn-danger" type="button" data-delete-draft="${Number(row.id)}">Delete draft</button>` : row.status !== 'archived' ? `<button class="btn btn-outline" type="button" data-archive="${Number(row.id)}">Archive</button>` : ''}</div>` : ''}</article>`).join('') || '<p class="side-meta">No announcements to show.</p>';
    }
    async function request(body) {
        const response = await fetch('api/announcements.php', body ? {method:'POST',credentials:'same-origin',keepalive:true,headers:{'Content-Type':'application/json'},body:JSON.stringify({...body,csrfToken:app.dataset.csrf})} : {credentials:'same-origin'});
        const data = await response.json();
        if (!response.ok || !data.ok) throw new Error(data.error || 'Could not load announcements.');
        rows = data.announcements;
        render();
        return data;
    }
    function enqueue(task) {
        const next = queue.catch(() => {}).then(task);
        queue = next;
        return next;
    }
    function snapshot() {
        return {...Object.fromEntries(new FormData(form)), editorKey, revision:Math.max(1,revision),
            ...(editing ? {id:editing.id,version:editing.version} : {})};
    }
    function reset() {
        clearTimeout(timer); editing=null; currentDraftId=null; revision=0; savedRevision=0; compositionStarted=false; editorKey=newKey();
        form.reset(); draftStatus.textContent=''; document.getElementById('editorTitle').textContent='New announcement';
    }
    function saveDraft() {
        clearTimeout(timer);
        if (!admin || revision <= savedRevision) return queue;
        const draft=snapshot();
        if (!draft.title.trim() && !draft.body.trim() && !currentDraftId && !editing && !compositionStarted) return queue;
        compositionStarted=true;
        draftStatus.textContent='Saving draft?';
        return enqueue(async () => {
            try {
                const data=await request({...draft,action:'save_draft'});
                if (draft.editorKey===editorKey) {
                    currentDraftId=data.savedId;
                    savedRevision=Math.max(savedRevision,draft.revision);
                    draftStatus.textContent=revision===savedRevision ? 'Draft saved.' : 'Unsaved changes?';
                }
            } catch(error) {
                if (draft.editorKey===editorKey) draftStatus.textContent='Draft could not be saved. '+error.message;
                throw error;
            }
        });
    }
    form?.addEventListener('input', () => {
        revision++; draftStatus.textContent='Unsaved changes?'; clearTimeout(timer);
        timer=setTimeout(() => saveDraft().catch(() => {}),600);
    });
    filter?.addEventListener('change', render);
    list.addEventListener('click', async event => {
        const button=event.target.closest('[data-edit],[data-archive],[data-delete-draft]');
        if (!button || !admin || sending || changing) return;
        if (button.hasAttribute('data-delete-draft') && !window.confirm('Delete this draft permanently?')) return;
        changing=true;
        try {
            await saveDraft();
            const id=button.dataset.edit || button.dataset.archive || button.dataset.deleteDraft;
            const row=rows.find(item => String(item.id) === id);
            if (!row) return;
            if (button.hasAttribute('data-delete-draft')) {
                await enqueue(() => request({action:'delete_draft',id:row.id,version:row.version}));
                if (String(currentDraftId)===id || String(editing?.id)===id) reset();
                feedback.textContent='Draft deleted.';
            } else if (button.hasAttribute('data-archive')) {
                await enqueue(() => request({...row,action:'save',status:'archived'}));
                if (String(currentDraftId)===id || String(editing?.id)===id) reset();
                feedback.textContent='Announcement archived.';
            } else {
                reset(); editing={...row}; currentDraftId=row.status==='draft' ? row.id : null;
                for (const key of ['title','body','audience']) form.elements[key].value=row[key];
                document.getElementById('editorTitle').textContent=row.status==='draft' ? 'Continue draft' : 'Edit announcement';
                form.elements.title.focus();
            }
        } catch(error) {feedback.textContent=error.message;}
        finally {changing=false;}
    });
    document.getElementById('newAnnouncement')?.addEventListener('click', async () => {
        if (sending || changing) return;
        changing=true;
        try {await saveDraft(); reset(); form.elements.title.focus();}
        catch(error) {feedback.textContent=error.message;}
        finally {changing=false;}
    });
    form?.addEventListener('submit', async event => {
        event.preventDefault(); if (sending || changing) return;
        clearTimeout(timer); const draft=snapshot(); sending=true;
        const controls=Array.from(form.querySelectorAll('input,textarea,select,button'));
        controls.forEach(control => control.disabled=true);
        try {
            await enqueue(() => request({...draft,action:'send'}));
            reset(); feedback.textContent='Announcement sent.';
        } catch(error) {feedback.textContent=error.message;}
        finally {controls.forEach(control => control.disabled=false); sending=false;}
    });
    if (admin) {
        window.addEventListener('geonet:mock-leaving',event=>event.detail.waitUntil(saveDraft()));
        // Finish saving before ordinary portal navigation. Failed saves keep the
        // editor open so the administrator can retry without losing their text.
        document.addEventListener('click', async event => {
            const link=event.target.closest('a[href]');
            if (!link || event.defaultPrevented || event.button!==0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || link.target==='_blank' || link.hasAttribute('download')) return;
            const url=new URL(link.href,location.href);
            if (url.pathname===location.pathname && url.search===location.search && url.hash) return;
            if (revision<=savedRevision) return;
            event.preventDefault();
            try {await saveDraft(); location.assign(url.href);}
            catch(error) {feedback.textContent='Please wait to leave: '+error.message;}
        });
        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState==='hidden' && !sending) saveDraft().catch(() => {});
        });
        window.addEventListener('pagehide', () => {
            if (sending || revision<=savedRevision) return;
            const draft=snapshot();
            if (!draft.title.trim() && !draft.body.trim() && !currentDraftId && !editing && !compositionStarted) return;
            // This request survives page unload; the editor key and revision make
            // it safe alongside an autosave that is already in flight.
            fetch('api/announcements.php',{method:'POST',credentials:'same-origin',keepalive:true,headers:{'Content-Type':'application/json'},
                body:JSON.stringify({...draft,action:'save_draft',csrfToken:app.dataset.csrf})}).catch(() => {});
        });
    }
    request().then(() => {
        if (/^#announcement-\d+$/.test(location.hash)) document.getElementById(location.hash.slice(1))?.scrollIntoView();
    }).catch(error => { list.textContent='Announcements could not be loaded. Refresh to try again.'; feedback.textContent=error.message; })
        .finally(() => list.setAttribute('aria-busy','false'));
})();
