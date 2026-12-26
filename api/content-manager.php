<?php
declare(strict_types=1);
// Additive content-manager state, isolated from bookings, existing users and billing.
const CM_VERSION = '0.6.3';
const CM_LIMITS = ['pages'=>5,'posts'=>20,'media'=>100,'bytes'=>104857600,'file'=>5242880,'blocks'=>40];

function cmInit(PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS cb_manager (id INTEGER PRIMARY KEY CHECK(id=1), revision INTEGER NOT NULL, draft TEXT, published TEXT NOT NULL);
        INSERT OR IGNORE INTO cb_manager VALUES (1,1,NULL,'{\"pages\":[],\"footer\":[],\"homeBlocks\":[]}');
        CREATE TABLE IF NOT EXISTS cb_manager_media (id TEXT PRIMARY KEY, name TEXT NOT NULL, size INTEGER NOT NULL, mime TEXT NOT NULL);");
}
function cmRead(PDO $db): array {
    $r=$db->query('SELECT revision,draft,published FROM cb_manager WHERE id=1')->fetch(PDO::FETCH_ASSOC);
    $p=json_decode($r['published'],true,512,JSON_THROW_ON_ERROR);
    $d=$r['draft']===null? ['native'=>siteContent($db), ...$p]:json_decode($r['draft'],true,512,JSON_THROW_ON_ERROR);
    return ['version'=>CM_VERSION,'revision'=>(int)$r['revision'],'draft'=>$d,'published'=>$p,'hasDraft'=>$r['draft']!==null,'limits'=>CM_LIMITS];
}
function cmPublic(PDO $db): array {
    $p=cmRead($db)['published']; $p['pages']=array_values(array_filter($p['pages'],static fn($page)=>$page['visible']===true)); return $p;
}
function cmString(mixed $v,int $max,bool $required=false): string {
    if(!is_string($v)||mb_strlen($v)>$max||($required&&trim($v)===''))fail('Bitte Inhalte vollständig und in zulässiger Länge eingeben.');
    return trim($v);
}
function cmNative(array $input): array {
    $saved=[];
    foreach(defaultSiteContent() as $key=>$fallback){
        $maximum=in_array($key,['handover_text_1','handover_text_2','handover_note','trailer_terms','wood_terms'],true)?2000:500;
        $saved[$key]=field($input,$key,$maximum,true);
    }
    if(!filter_var($saved['contact_email'],FILTER_VALIDATE_EMAIL))fail('Bitte eine gültige Kontakt-E-Mail-Adresse eingeben.');
    if(!preg_match('/^[0-9+() .\/-]{6,40}$/',$saved['contact_phone']))fail('Bitte eine gültige Telefonnummer eingeben.');
    if(!preg_match('/^[0-9]{6,20}$/',$saved['whatsapp_number']))fail('Bitte WhatsApp-Nummer mit Landesvorwahl eingeben.');
    foreach(['wood_soft_srm','wood_soft_ster','wood_hard_srm','wood_hard_ster'] as $price) if(!preg_match('/^\d{1,5}(?:[,.]\d{1,2})?$/',$saved[$price]))fail('Bitte gültige Holzpreise eingeben.');
    return $saved;
}
function cmBlocks(PDO $db,mixed $raw): array {
    if(!is_array($raw)||!array_is_list($raw)||count($raw)>CM_LIMITS['blocks'])fail('Zu viele Inhaltsblöcke.');
    $out=[];
    foreach($raw as $b){
        if(!is_array($b))fail('Ungültiger Block.');
        $type=$b['type']??'';
        if(!in_array($type,['heading','text','image','video'],true))fail('Unbekannter Block.');
        $entry=['type'=>$type,'title'=>cmString($b['title']??'',180)];
        if($type==='heading'||$type==='text')$entry['text']=cmString($b['text']??'',5000,true);
        else if($type==='image') {
            $id=cmString($b['media']??'',50,true);
            $q=$db->prepare('SELECT COUNT(*) FROM cb_manager_media WHERE id=?');$q->execute([$id]);if(!$q->fetchColumn())fail('Mediendatei nicht gefunden.');
            $entry['media']=$id;$entry['alt']=cmString($b['alt']??'',200,true);
        } else {
            // Link only; no third-party player, cookies or automatic requests.
            $url=cmString($b['url']??'',500,true);$u=parse_url($url);
            if(!is_array($u)||($u['scheme']??'')!=='https'||!in_array(strtolower($u['host']??''),['youtube.com','www.youtube.com','youtu.be','vimeo.com','www.vimeo.com'],true)||isset($u['user'])||isset($u['pass']))fail('Nur HTTPS-Videolinks zu YouTube oder Vimeo.');
            $entry['url']=$url;
        }
        $out[]=$entry;
    }return $out;
}
function cmValidate(PDO $db,array $data): array {
    if(!is_array($data['native']??null))fail('Grunddaten fehlen.');
    $native=cmNative($data['native']);$pages=[];$ids=[];$slugs=[];$counts=['page'=>1,'post'=>0];
    $raw=$data['pages']??null;
    if(!is_array($raw)||!array_is_list($raw)||count($raw)>24)fail('Seitenlimit erreicht.');
    foreach($raw as $p){
        if(!is_array($p))fail('Ungültige Seite.');
        $id=cmString($p['id']??'',64,true);$slug=cmString($p['slug']??'',80,true);
        $kind=$p['kind']??''; if(!isset($counts[$kind])||!preg_match('/^[a-z0-9-]{1,64}$/D',$id)||!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D',$slug)||$slug==='blog'||isset($ids[$id])||isset($slugs[$slug]))fail('ID oder Seitenadresse ungültig/doppelt.');
        $ids[$id]=true;$slugs[$slug]=true;$counts[$kind]++;
        $pages[]=['id'=>$id,'slug'=>$slug,'kind'=>$kind,'title'=>cmString($p['title']??'',150,true),'visible'=>($p['visible']??false)===true,'blocks'=>cmBlocks($db,$p['blocks']??[])];
    }
    if($counts['page']>CM_LIMITS['pages']||$counts['post']>CM_LIMITS['posts'])fail('Paketgrenze erreicht.');
    $footer=$data['footer']??null;if(!is_array($footer)||!array_is_list($footer)||count($footer)>10)fail('Zu viele Fußzeilenlinks.');
    $links=[];
    foreach($footer as $id){if(!is_string($id)||!isset($ids[$id])||in_array($id,$links,true))fail('Fußzeilenlink ungültig.');$links[]=$id;}
    $homeBlocks=cmBlocks($db,$data['homeBlocks']??[]);
    return ['native'=>$native,'pages'=>$pages,'footer'=>$links,'homeBlocks'=>$homeBlocks];
}
function cmSave(PDO $db,array $input,bool $publish): array {
    $data=$input['draft']??null;
    if(!is_int($input['revision']??null)||!is_array($data))fail('Ungültiger Entwurf.');
    $db->exec('BEGIN IMMEDIATE');
    try{
       $d=cmValidate($db,$data);
       $draft=json_encode($d,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
       $old=cmRead($db);if($old['revision']!==$input['revision']){$db->exec('ROLLBACK');fail('Eine neuere Änderung liegt vor. Bitte Entwurf erneut laden.',409);}
       if($publish){
           // A page must not disappear while still referenced by an active footer. Removing the link in the same publish is safe.
           $p=['pages'=>$d['pages'],'footer'=>$d['footer'],'homeBlocks'=>$d['homeBlocks']];
           foreach($p['footer'] as $id){$ok=false;foreach($p['pages'] as $page)if($page['id']===$id&&$page['visible'])$ok=true;
              if(!$ok){$db->exec('ROLLBACK');fail('Website-Einstellungen: Bitte zuerst den Fußzeilenlink entfernen oder die Seite sichtbar schalten.',409);}}
           $db->prepare('UPDATE site_content SET content=?,updated_at=? WHERE id=1')->execute([json_encode($d['native'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),date(DATE_ATOM)]);
           $db->prepare('UPDATE cb_manager SET revision=revision+1,draft=NULL,published=? WHERE id=1')->execute([json_encode($p,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)]);
       } else $db->prepare('UPDATE cb_manager SET revision=revision+1,draft=? WHERE id=1')->execute([$draft]);
       $db->exec('COMMIT');
    }catch(Throwable $e){try{$db->exec('ROLLBACK');}catch(Throwable){}throw $e;}
    return cmRead($db);
}
function cmMedia(PDO $db): array {
    return $db->query('SELECT id,name,size,mime FROM cb_manager_media ORDER BY rowid DESC')->fetchAll(PDO::FETCH_ASSOC);
}
function cmUpload(PDO $db,string $dir): array {
    $file=$_FILES['image']??null;
    if(!is_array($file)||($file['error']??1)!==UPLOAD_ERR_OK||!is_uploaded_file($file['tmp_name'])||$file['size']<1||$file['size']>CM_LIMITS['file'])fail('Bild bis 5 MB wählen.');
    $type=(new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);$img=@getimagesize($file['tmp_name']);
    if(!in_array($type,['image/jpeg','image/png','image/webp','image/avif'],true)||!$img||$img[0]*$img[1]>40000000)fail('Ungültiges Bild.');
    $name=cmString(basename((string)$file['name']),160,true);
    if(!is_dir($dir.'/cb-media')&&!mkdir($dir.'/cb-media',0750,true))fail('Medienspeicher nicht verfügbar.',500);
    $id=bin2hex(random_bytes(16));$path=$dir.'/cb-media/'.$id;
    $db->exec('BEGIN IMMEDIATE');
    try{
        $stats=$db->query('SELECT COUNT(*) AS count,COALESCE(SUM(size),0) AS bytes FROM cb_manager_media')->fetch(PDO::FETCH_ASSOC);
        if((int)$stats['count']>=CM_LIMITS['media']||(int)$stats['bytes']+$file['size']>CM_LIMITS['bytes']){$db->exec('ROLLBACK');fail('Medienlimit erreicht.',409);}
        if(!move_uploaded_file($file['tmp_name'],$path))throw new RuntimeException('Upload failed');
        $db->prepare('INSERT INTO cb_manager_media VALUES (?,?,?,?)')->execute([$id,$name,$file['size'],$type]);
        $db->exec('COMMIT');
    }catch(Throwable $e){try{$db->exec('ROLLBACK');}catch(Throwable){}if(is_file($path))unlink($path);throw $e;}
    return ['id'=>$id,'name'=>$name,'size'=>$file['size'],'mime'=>$type];
}
function cmIsPublishedMedia(PDO $db,string $id): bool{
    $p=cmPublic($db);$blocks=$p['homeBlocks'];foreach($p['pages'] as $page)if($page['visible'])array_push($blocks,...$page['blocks']);
    foreach($blocks as $b)if($b['type']==='image'&&$b['media']===$id)return true;return false;
}
function cmServeMedia(PDO $db,string $dir,string $id): never {
    if(!preg_match('/^[a-f0-9]{32}$/D',$id))fail('Bild nicht gefunden.',404);
    if(!cmIsPublishedMedia($db,$id)){
        if(empty($_COOKIE[session_name()]))fail('Bild nicht gefunden.',404);
        session_start();$q=$db->prepare('SELECT COUNT(*) FROM admin_users WHERE id=?');$q->execute([(int)($_SESSION['user_id']??0)]);
        if(empty($_SESSION['admin'])||($_SESSION['active']??0)<time()-3600||!$q->fetchColumn())fail('Bild nicht gefunden.',404);
    }
    $q=$db->prepare('SELECT mime,size FROM cb_manager_media WHERE id=?');$q->execute([$id]);$m=$q->fetch(PDO::FETCH_ASSOC);
    $path=$dir.'/cb-media/'.$id;if(!$m||!is_file($path))fail('Bild nicht gefunden.',404);
    header('Content-Type: '.$m['mime']);header('Cache-Control: no-store');header('Content-Length: '.filesize($path));readfile($path);exit;
}


function cmDeleteMedia(PDO $db,string $dir,array $input): array {
    $id=cmString($input['id']??'',32,true);
    if(!preg_match('/^[a-f0-9]{32}$/D',$id))fail('Mediendatei nicht gefunden.',404);
    $db->exec('BEGIN IMMEDIATE');
    try{
       $state=cmRead($db);
       foreach([$state['draft'],$state['published']] as $group){
           $blocks=$group['homeBlocks'];
           foreach($group['pages'] as $page)array_push($blocks,...$page['blocks']);
           foreach($blocks as $block)if($block['type']==='image'&&$block['media']===$id){$db->exec('ROLLBACK');fail('Das Bild wird noch verwendet. Entferne zuerst den Bildblock und veröffentliche gegebenenfalls.',409);}
       }
       $q=$db->prepare('DELETE FROM cb_manager_media WHERE id=?');$q->execute([$id]);if(!$q->rowCount()){$db->exec('ROLLBACK');fail('Mediendatei nicht gefunden.',404);}
       $db->exec('COMMIT');
    }catch(Throwable $e){try{$db->exec('ROLLBACK');}catch(Throwable){}throw $e;}
    $path=$dir.'/cb-media/'.$id;if(is_file($path))@unlink($path);
    return ['ok'=>true];
}
