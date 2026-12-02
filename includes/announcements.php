<?php
require_once __DIR__ . '/geonet.php';

function geonet_ensure_announcements()
{
    geonet_pdo()->exec("SET time_zone = '+08:00'");
    geonet_ensure_notifications_schema();
    geonet_pdo()->exec("CREATE TABLE IF NOT EXISTS announcements (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(120) NOT NULL,
        body TEXT NOT NULL,
        audience ENUM('all','subscriber','technician') NOT NULL DEFAULT 'all',
        status ENUM('draft','published','archived') NOT NULL DEFAULT 'draft',
        version INT UNSIGNED NOT NULL DEFAULT 1,
        created_by INT UNSIGNED NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        published_at DATETIME NULL,
        KEY idx_announcement_status (status, published_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    geonet_pdo()->exec("CREATE TABLE IF NOT EXISTS announcement_compositions (
        editor_key CHAR(32) PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        draft_id BIGINT UNSIGNED NULL,
        draft_version INT UNSIGNED NULL,
        source_id BIGINT UNSIGNED NULL,
        source_version INT UNSIGNED NULL,
        revision INT UNSIGNED NOT NULL DEFAULT 0,
        sent_id BIGINT UNSIGNED NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function geonet_announcements($role)
{
    if (!in_array($role, ['admin','subscriber','technician'], true)) throw new InvalidArgumentException('Access denied.');
    $q = geonet_pdo()->prepare("SELECT id,title,body,audience,status,version,created_at,updated_at,published_at FROM announcements " .
        ($role === 'admin' ? '' : "WHERE status='published' AND audience IN ('all',?) ") .
        'ORDER BY COALESCE(published_at,created_at) DESC,id DESC');
    $q->execute($role === 'admin' ? [] : [$role]);
    return $q->fetchAll();
}

function geonet_delete_announcement_draft($input, $userId)
{
    $id=filter_var($input['id']??null,FILTER_VALIDATE_INT);
    if (!$id || $id<1) throw new InvalidArgumentException('Invalid draft.');
    $pdo=geonet_pdo();$pdo->beginTransaction();
    try {
        $q=$pdo->prepare("SELECT id FROM users WHERE id=? AND role='admin' AND is_active=1");$q->execute([$userId]);
        if (!$q->fetchColumn()) throw new InvalidArgumentException('Administrator access required.');
        $q=$pdo->prepare('SELECT status,version FROM announcements WHERE id=? FOR UPDATE');$q->execute([$id]);$draft=$q->fetch();
        if (!$draft || (string)$draft['version']!==(string)($input['version']??'')) throw new InvalidArgumentException('This draft changed. Refresh before deleting it.');
        if ($draft['status']!=='draft') throw new InvalidArgumentException('Only drafts can be deleted.');
        $pdo->prepare('DELETE FROM announcements WHERE id=?')->execute([$id]);
        // Keep composition references: a delayed autosave must fail against the
        // deleted draft ID rather than starting a new draft with the old text.
        $pdo->commit();
    } catch (Throwable $e) {if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}

function geonet_save_announcement($input, $userId)
{
    $title = $input['title'] ?? null;
    $body = $input['body'] ?? null;
    $audience = $input['audience'] ?? null;
    $status = $input['status'] ?? null;
    if (!is_string($title) || strlen(trim($title)) > 120 ||
        !is_string($body) || strlen(trim($body)) > 10000 ||
        ($status !== 'draft' && (trim($title) === '' || trim($body) === '')) ||
        !in_array($audience, ['all','subscriber','technician'], true) ||
        !in_array($status, ['draft','published','archived'], true)) {
        throw new InvalidArgumentException('Sending requires a title (up to 120 bytes) and message (up to 10,000 bytes). Drafts may contain just a title or message.');
    }
    $id = $input['id'] ?? null;
    if ($id !== null && (!filter_var($id, FILTER_VALIDATE_INT) || (int)$id < 1)) throw new InvalidArgumentException('Invalid announcement.');
    $pdo = geonet_pdo();
    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) $pdo->beginTransaction();
    try {
        $account = $pdo->prepare("SELECT id FROM users WHERE id=? AND role='admin' AND is_active=1");
        $account->execute([$userId]);
        if (!$account->fetchColumn()) throw new InvalidArgumentException('Administrator access required.');
        $old = null;
        if ($id !== null) {
            $q = $pdo->prepare('SELECT * FROM announcements WHERE id=? FOR UPDATE'); $q->execute([$id]); $old=$q->fetch();
            if (!$old || (string)$old['version'] !== (string)($input['version'] ?? '')) throw new InvalidArgumentException('This announcement changed. Reload it before saving.');
            $q = $pdo->prepare("UPDATE announcements SET title=?,body=?,audience=?,status=?,version=version+1,updated_at=NOW(),
                published_at=IF(?='published',COALESCE(published_at,NOW()),published_at) WHERE id=?");
            $q->execute([trim($title),trim($body),$audience,$status,$status,$id]);
        } else {
            $q = $pdo->prepare("INSERT INTO announcements(title,body,audience,status,created_by,published_at) VALUES(?,?,?,?,?,IF(?='published',NOW(),NULL))");
            $q->execute([trim($title),trim($body),$audience,$status,$userId,$status]); $id=(int)$pdo->lastInsertId();
        }
        if ($status === 'published' && (!$old || $old['status'] !== 'published' || $old['audience'] !== $audience)) {
            $roles = $audience === 'all' ? ['admin','subscriber','technician'] : [$audience];
            foreach ($roles as $role) geonet_notify_role($role, 'announcement', trim($title), 'A network announcement has been published. Open Announcements to read it.', 'announcements.php#announcement-' . $id);
        }
        if ($ownsTransaction) $pdo->commit();
        return (int)$id;
    } catch (Throwable $e) {
        if ($ownsTransaction && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

// A composition makes unload retries idempotent. Revisions prevent a delayed
// autosave from replacing newer text or turning a sent announcement into a draft.
// Edits to a published notice live in a separate draft until explicitly sent.
function geonet_save_announcement_composition($input, $userId, $send = false)
{
    $key=$input['editorKey'] ?? '';
    $revision=filter_var($input['revision'] ?? null,FILTER_VALIDATE_INT);
    if (!is_string($key) || !preg_match('/^[a-f0-9]{32}$/D',$key) || !$revision || $revision<1) throw new InvalidArgumentException('Invalid announcement editor. Reload this page.');
    $pdo=geonet_pdo();$pdo->beginTransaction();
    try {
        $q=$pdo->prepare('INSERT IGNORE INTO announcement_compositions(editor_key,user_id) VALUES(?,?)');$q->execute([$key,$userId]);
        $q=$pdo->prepare('SELECT * FROM announcement_compositions WHERE editor_key=? FOR UPDATE');$q->execute([$key]);$composition=$q->fetch();
        if ((int)$composition['user_id']!==(int)$userId) throw new InvalidArgumentException('This draft belongs to another editor.');
        if ($composition['sent_id']) { $pdo->commit();return (int)$composition['sent_id']; }
        if (!$composition['draft_id'] && !$composition['source_id'] && isset($input['id'])) {
            $q=$pdo->prepare('SELECT * FROM announcements WHERE id=? FOR UPDATE');$q->execute([$input['id']]);$source=$q->fetch();
            if (!$source || (string)$source['version']!==(string)($input['version']??'')) throw new InvalidArgumentException('This announcement changed. Reload it before saving.');
            if ($source['status']==='draft') {
                $composition['draft_id']=$source['id'];$composition['draft_version']=$source['version'];
                $q=$pdo->prepare('SELECT source_id,source_version FROM announcement_compositions WHERE draft_id=? AND source_id IS NOT NULL LIMIT 1');
                $q->execute([$source['id']]);$origin=$q->fetch();
                if ($origin) {$composition['source_id']=$origin['source_id'];$composition['source_version']=$origin['source_version'];}
            }
            else { $composition['source_id']=$source['id'];$composition['source_version']=$source['version']; }
        }
        if ($revision>(int)$composition['revision']) {
            $draft=['title'=>$input['title']??'', 'body'=>$input['body']??'', 'audience'=>$input['audience']??'all','status'=>'draft'];
            if ($composition['draft_id']) { $draft['id']=$composition['draft_id'];$draft['version']=$composition['draft_version']; }
            $composition['draft_id']=geonet_save_announcement($draft,$userId);
            $q=$pdo->prepare('SELECT version FROM announcements WHERE id=?');$q->execute([$composition['draft_id']]);$composition['draft_version']=$q->fetchColumn();
            $composition['revision']=$revision;
        }
        $sentId=null;
        if ($send) {
            if ($revision!==(int)$composition['revision']) throw new InvalidArgumentException('A newer draft exists. Reload it before sending.');
            $q=$pdo->prepare('SELECT * FROM announcements WHERE id=? FOR UPDATE');$q->execute([$composition['draft_id']]);$draft=$q->fetch();
            if (!$draft || $draft['status']!=='draft' || (string)$draft['version']!==(string)$composition['draft_version']) throw new InvalidArgumentException('This draft changed. Reload it before sending.');
            $publish=['title'=>$draft['title'],'body'=>$draft['body'],'audience'=>$draft['audience'],'status'=>'published',
                'id'=>$composition['source_id'] ?: $draft['id'],'version'=>$composition['source_id'] ? $composition['source_version'] : $draft['version']];
            $sentId=geonet_save_announcement($publish,$userId);
            if ($composition['source_id']) $pdo->prepare("UPDATE announcements SET status='archived',version=version+1,updated_at=NOW() WHERE id=?")->execute([$draft['id']]);
        }
        $q=$pdo->prepare('UPDATE announcement_compositions SET draft_id=?,draft_version=?,source_id=?,source_version=?,revision=?,sent_id=? WHERE editor_key=?');
        $q->execute([$composition['draft_id'],$composition['draft_version'],$composition['source_id'],$composition['source_version'],$composition['revision'],$sentId,$key]);
        $pdo->commit();return (int)($sentId ?: $composition['draft_id']);
    } catch (Throwable $e) {if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}
