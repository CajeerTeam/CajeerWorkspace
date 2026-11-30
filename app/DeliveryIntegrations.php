<?php
declare(strict_types=1);
namespace Workspace;
use PDO;

// Native operations remain authoritative. A delivery is a confirmed project release;
// each target has its own receipt and correlation, never a project-wide health proxy.
function deliveryIntegrationAccess(PDO $db,array $user,int $p): array {
    if(!mfaFresh())throw new Problem('Подтвердите второй фактор.',403);
    $u=organizationUser($db,$user);requireProjectRight($db,$u,$p,'connections');
    if(isset($_SESSION['uid']))requireIdentitySession($db,$u);
    return $u;
}
function deliveryIntegrationHash(array $value): string {
    return hash('sha256',json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
}
function deliveryIntegrationRow(string $provider,int $target,string $state,?int $at,array $identity,array $proof=[],string $action='',string $page='',array $args=[]): array {
    $valid=$state==='confirmed'&&$at!==null&&$at>0&&$at<=time();
    return ['provider'=>$provider,'target'=>$target,'state'=>$state==='confirmed'&&!$valid?'unverified':$state,
        'at'=>$valid?$at:null,'identity'=>deliveryIntegrationHash($identity),'proof'=>$valid?deliveryIntegrationHash($proof):null,
        'action'=>$action,'page'=>$page,'args'=>$args,'last'=>null];
}
function deliveryIntegrationKey(array $r): string {return $r['provider'].':'.$r['target'];}
function deliveryIntegrationFingerprint(array $r): string {
    return deliveryIntegrationHash([$r['provider'],$r['target'],$r['state'],$r['identity'],$r['action'],$r['proof']]);
}
function deliveryIntegrationRows(PDO $db,array $user,int $p,int $rid,?int $job): array {
    $u=deliveryIntegrationAccess($db,$user,$p);$trace=traceLocal($db,$u,$p,$rid,$job);$r=$trace['traceRelease'];
    $hash=$r['evidence_hash'];$valid=$trace['traceGithubEvidence']!==null&&$r['state']==='confirmed';
    $owner=$u['role']==='owner';$role=projectRole($db,$u,$p);$manager=roleAllows($role,'manage');$canOperate=$manager||roleAllows($role,'operations');$rows=[];
    $add=static function(array $row)use(&$rows){$rows[deliveryIntegrationKey($row)]=$row;};
    $add(deliveryIntegrationRow('github',$rid,$valid?'confirmed':'blocked',$valid?(int)$r['confirmed_at']:null,[$hash,$r['repository_generation']],[$trace['traceGithubEvidence'],$r['commit_sha']],$valid&&$canOperate?'github':'','releases',['id'=>$rid]));
    $d=$trace['traceJob'];$t=$trace['traceTarget'];
    foreach(['aapanel','servers'] as $provider){
        $o=$trace['traceInventory'][$provider]??null;
        $state=!$d?'unbound':(!$valid||!$d['identity_matches']?'blocked':($o['state']??'unavailable'));
        if($state==='observed')$state='confirmed';
        $row=deliveryIntegrationRow($provider,$d?(int)$d['id']:0,$state,$o['observed_at']??null,[$hash,$t,$provider],[$o['data']??null,$o['observed_at']??null],$owner&&$valid&&$d&&$d['identity_matches']?'infra':'','infrastructure',[]);
        if($d&&$valid&&$d['identity_matches'])try{
            $h=infraHost($db,$u,(int)$t['host_id']);$prefix=$provider==='aapanel'?'panel':'servers';infraConfig($db,$u,$h[$prefix.'_key'],$provider,$h[$prefix.'_hash']);
            $old=infraReadObs($db,(int)$h['id'])[$provider]??null;
            if($old&&$old['success_at']!==null&&(int)$old['success_at']<=time()){
                $prior=traceInventory($t,[$provider=>array_replace($old,['fresh'=>true])],(int)$old['success_at'])[$provider];
                if($prior['state']==='observed')$row['native_last']=['at'=>(int)$prior['observed_at'],'proof'=>deliveryIntegrationHash([$prior['data'],$prior['observed_at']])];
            }
        }catch(Problem|\RuntimeException){}
        $row['detail']=$d?'Deployment #'.$d['id'].' · '.$t['kind'].' · '.$t['site_name']:'';$add($row);
    }
    // Book links and editorial routes are pinned to this release, not to the latest project publication.
    $links=query($db,'SELECT * FROM book_release_links WHERE project_id=? AND release_id=? ORDER BY id LIMIT 101',[$p,$rid])->fetchAll();
    foreach(array_slice($links,0,100) as $l){
        $id=(int)$l['id'];$ok=false;
        if($valid&&$l['release_hash']===$hash&&$l['commit_sha']===$r['commit_sha'])try{
            $e=bookEdition($db,$u,$p,(int)$l['edition_id']);bookSourceConfig($db,$u,bookSource($db,$u,$p,(int)$l['source_id']));
            $ok=hash_equals($l['snapshot_hash'],$e['snapshot_hash'])&&hash_equals($e['snapshot_hash'],hash('sha256',$e['snapshot']))&&bookReviewState($e,bookReviews($db,$e))==='approved';
        }catch(Problem|\RuntimeException){}
        $add(deliveryIntegrationRow('book',$id,$ok?'confirmed':'blocked',(int)$l['linked_at'],[$hash,$l['source_id'],$l['edition_id'],$l['snapshot_hash']],[$l['snapshot_hash'],$l['linked_at']],'','book',['edition'=>(int)$l['edition_id']]));
    }
    if(!$links)$add(deliveryIntegrationRow('book',0,'unbound',null,[$hash],[],'','book'));
    $routes=query($db,'SELECT * FROM editorial_releases WHERE project_id=? AND release_id=? ORDER BY id LIMIT 101',[$p,$rid])->fetchAll();
    $kinds=[];
    foreach(array_slice($routes,0,100) as $route){
        $id=(int)$route['id'];$kind=$route['engine_publication_id']!==null?'engine':'lite';$kinds[$kind]=true;$kinds['forum']=true;
        $identity=[$hash,$route['plan_hash'],$route['snapshot_hash'],$route['page_hash']];$args=['id'=>$id];
        $cmsState=$forumState='blocked';$cmsAt=$forumAt=null;$cmsProof=$forumProof=[];$cmsAction=$forumAction='';$cmsNative=null;$cmsDetail='';$forumDetail='';
        // Do not bypass the native route's read permission or personal Forum ACL.
        if($valid&&$manager&&$route['abandoned_at']===null)try{
            editorialReadAccess($db,$u,$route);
            $link=$rows['book:'.$route['book_link_id']]??null;
            if(!$link||$link['state']!=='confirmed')throw new Problem('Book не подтверждён.',409);
            $c=editorialCmsState($db,$u,$route);$cmsState=$c['state'];
            $cmsDetail='Book #'.$route['edition_id'].' · page SHA-256 '.$route['page_hash'];
            $native=null;$actual=false;$observed=null;
            if($kind==='engine'){
                $native=enginePublication($db,$u,$p,(int)$route['engine_publication_id']);
                $cmsDetail.=' · publication #'.$native['id'].' · revision '.($native['result_revision']??'—');
                $observed=(int)$native['updated_at'];$actual=$native['public_url']!==null&&$c['url']===$route['cms_url']&&in_array($native['state'],['published','observed'],true)&&$observed>=time()-INFRA_TTL;
            }elseif($c['id']!==null){
                $site=liteSite($db,$u,$p,(int)$route['lite_site_id']);$native=liteJob($db,$u,$p,(int)$site['id'],(int)$c['id']);
                $cmsDetail.=' · job #'.$native['id'].' · published SHA-256 '.($native['after_hash']??'—').' · site #'.$site['id'];
                $page=editorialPinnedPage(bookEdition($db,$u,$p,(int)$route['edition_id']),$route['page_key']);
                $actual=editorialLiteObservation($native,$site,$page,time());$observed=(int)$site['inspected_at'];
                if(!$actual&&$native['state']==='published')$cmsDetail.=' · требуется lite:inspect';
            }
            $pinned=$route['cms_url']!==null&&$route['cms_confirmed_at']!==null&&$native!==null;
            if($pinned){
                $cmsProof=[$c['id'],$route['page_hash'],hash('sha256',$route['cms_url']),$native['result_revision']??$native['after_hash']??null];
                $cmsNative=['at'=>(int)$route['cms_confirmed_at'],'proof'=>deliveryIntegrationHash($cmsProof)];
                if($actual){$cmsState='confirmed';$cmsAt=$observed;}elseif(in_array($cmsState,['published','observed'],true))$cmsState='stale';
            }
            $own=(int)$route['actor_id']===(int)$u['id'];
            if($own&&in_array($c['state'],['ready','sending','uncertain','published','observed'],true))$cmsAction='cms';
            try{
                if(!$own)throw new Problem('Требуется автор маршрута Forum.',403);
                $s=forumSource($db,$u,$p,(int)$route['forum_source_id']);editorialForumLocal($db,$u,$s);
                $f=editorialForumState($db,$route);$forumState=$f['state'];$forumDetail='Source #'.$s['id'].($f['topic']?' · topic #'.$f['topic']['id']:'');
                $event=query($db,"SELECT state,created_at FROM editorial_events WHERE editorial_id=? AND project_id=? AND step='forum' ORDER BY id DESC LIMIT 1",[$id,$p])->fetch();
                // 'linked' is only emitted after the native first-post verification.
                if($f['state']==='linked'&&$event&&$event['state']==='linked'&&($f['operation']['state']??null)==='accepted'){
                    $forumState='confirmed';$forumAt=(int)$event['created_at'];$forumProof=[$f['topic']['id'],$f['topic']['thread_id'],$f['operation']['request_key'],$f['operation']['payload_hash']];
                }elseif($f['state']==='linked')$forumState='unverified';
                if($own&&$pinned&&in_array($c['state'],['published','observed'],true)&&in_array($f['state'],['ready','pending','sending','linked','rejected'],true))$forumAction=$f['state']==='rejected'?'forum_retry':'forum';
            }catch(Problem|\RuntimeException){$forumState='blocked';}
        }catch(Problem|\RuntimeException){$cmsState='blocked';}
        $row=deliveryIntegrationRow($kind,$id,$cmsState,$cmsAt,$identity,$cmsProof,$cmsAction,'editorial',$args);$row['native_last']=$cmsNative;$row['detail']=$cmsDetail;$add($row);
        $row=deliveryIntegrationRow('forum',$id,$forumState,$forumAt,[...$identity,$route['forum_source_id'],$route['forum_key'],$route['forum_attempt']],$forumProof,$forumAction,'editorial',$args);$row['detail']=$forumDetail;$add($row);
    }
    foreach(['engine','lite','forum'] as $kind)if(!isset($kinds[$kind]))$add(deliveryIntegrationRow($kind,0,'unbound',null,[$hash],[],'','editorial'));
    $b=logsBinding($db,$p);$logs=[];$logsValid=$valid&&$b&&(int)$b['active']&&(int)$b['organization_id']===(int)$u['organization_id']&&ecosystemAllowed(fn()=>logsBoundConfig($b));
    if($logsValid){
        $corr=ecosystemCorrelation($db,$p,$rid);
        $logs=query($db,'SELECT * FROM logs_outbox WHERE project_id=? AND organization_id=? AND release_id=? AND correlation_id=? AND expires_at>? ORDER BY id DESC LIMIT 101',[$p,$u['organization_id'],$rid,$corr,time()])->fetchAll();
        foreach(array_slice($logs,0,100) as $l){
            $id=(int)$l['id'];$ok=$l['state']==='delivered'&&$l['remote_event']!==null;$action='';
            if($owner&&$l['state']==='failed')$action=in_array($l['error_code'],['retry_budget','preflight_409'],true)&&(int)$l['created_at']>time()-LOG_RETRY_WINDOW?'logs_retry':'logs_verify';
            // Outbox has no delivered_at; created_at identifies the event, not acknowledgement time.
            $at=$ok?min(time(),(int)$l['expires_at']-1):null;
            $row=deliveryIntegrationRow('logs',$id,$ok?'confirmed':$l['state'],$at,[$hash,$b['identity_hash'],$l['event_key']],[$l['event_key'],$l['remote_event'],$l['correlation_id']],$action,'logs',['release'=>$rid]);
            $row['expires']=(int)$l['expires_at'];$row['detail']=$l['event'].' · request '.$l['event_key'].($l['error_code']!==''?' · '.$l['error_code']:'');$add($row);
        }
    }
    if(!$logs)$add(deliveryIntegrationRow('logs',0,$logsValid?'unverified':($b?'blocked':'unbound'),null,[$hash],[],'','logs',['release'=>$rid]));
    $b=botsBinding($db,$p);$messages=query($db,"SELECT * FROM bots_messages WHERE project_id=? AND organization_id=? AND release_id=? AND state<>'cancelled' ORDER BY id DESC LIMIT 101",[$p,$u['organization_id'],$rid])->fetchAll();
    foreach(array_slice($messages,0,100) as $m){
        $id=(int)$m['id'];$ok=$valid&&$b&&(int)$b['active']&&$m['identity_hash']===$b['identity_hash']&&$m['release_hash']===$hash&&ecosystemAllowed(fn()=>botsBound($b));
        $state=$ok?$m['state']:'blocked';$action='';
        if($ok&&$state==='sent'&&$m['provider_message_id']!==null)$state='confirmed';
        if($ok&&$manager){if(in_array($m['state'],['pending','sending','uncertain'],true))$action='bots_check';elseif($m['state']==='retryable'||($m['state']==='failed'&&$m['command']==='create'))$action='bots_retry';}
        $row=deliveryIntegrationRow('bots',$id,$state,(int)$m['updated_at'],[$hash,$m['identity_hash'],$m['preview_hash']],[$m['remote_id'],$m['provider_message_id'],$m['message_hash']],$action,'bots',['id'=>$id]);$row['detail']=$m['error_code'];$add($row);
    }
    if(!$messages)$add(deliveryIntegrationRow('bots',0,'unbound',null,[$hash],[],'','bots'));
    // Stored receipts contain only digests and times, not remote message content or credentials.
    if($valid)foreach(query($db,'SELECT * FROM delivery_integration_receipts WHERE project_id=? AND release_id=? AND release_hash=? AND (expires_at IS NULL OR expires_at>?)',[$p,$rid,$hash,time()])->fetchAll() as $old){
        $key=$old['provider'].':'.$old['target_id'];if(isset($rows[$key])&& !($old['provider']==='forum'&&$rows[$key]['state']==='blocked')){$rows[$key]['last']=$old;if($old['provider']==='logs'&&$rows[$key]['proof']===$old['receipt_hash'])$rows[$key]['at']=(int)$old['confirmed_at'];}
    }
    $check=$valid?query($db,'SELECT state,checked_at FROM delivery_integration_checks WHERE project_id=? AND release_id=? AND release_hash=?',[$p,$rid,$hash])->fetch():false;
    if($check&&$check['state']==='matched'&&$rows['github:'.$rid]['last']){
        $rows['github:'.$rid]['at']=(int)$rows['github:'.$rid]['last']['confirmed_at'];$rows['github:'.$rid]['proof']=$rows['github:'.$rid]['last']['receipt_hash'];
    }
    if($check&&$check['state']!=='matched'){
        $rows['github:'.$rid]['state']=$check['state'];$rows['github:'.$rid]['at']=null;$rows['github:'.$rid]['proof']=null;
        if($check['state']==='not_verified')foreach($rows as &$step)if(($step['action']==='cms'&&$step['state']==='ready')||($step['action']==='forum'&&$step['state']==='ready')||in_array($step['action'],['forum_retry','bots_retry'],true))$step['action']='';unset($step);
    }
    return ['deliveryCanOperate'=>$canOperate,'deliveryGithubCheck'=>$check?:null,'project'=>$trace['project'],'deliveryRelease'=>$r,'deliveryJob'=>$d,'deliveryJobs'=>$trace['traceJobs'],'deliveryRows'=>$rows,'deliveryCorrelation'=>$valid?substr(deliveryIntegrationHash([$p,$rid,$hash]),0,32):null,'deliveryLogsCorrelation'=>$trace['traceCorrelation'],'deliveryTruncated'=>count($links)>100||count($routes)>100||count($logs)>100||count($messages)>100||$trace['traceJobsMore']];
}
function deliveryIntegrationSave(PDO $db,array $u,int $p,int $rid,array $data): void {
    $hash=$data['deliveryRelease']['evidence_hash'];if($data['deliveryCorrelation']===null)return;
    query($db,'DELETE FROM delivery_integration_receipts WHERE project_id=? AND release_id=? AND expires_at IS NOT NULL AND expires_at<=?',[$p,$rid,time()]);
    foreach($data['deliveryRows'] as $row){
        $proof=$row['proof'];$at=$row['at'];if($proof===null&&isset($row['native_last'])){$proof=$row['native_last']['proof'];$at=$row['native_last']['at'];}if($proof===null||$at===null||$at<=0||$at>time()|| (isset($row['expires'])&&$row['expires']<=time()))continue;
        // An identical receipt remains one record; the first observation time is preserved.
        query($db,'INSERT INTO delivery_integration_receipts(project_id,release_id,release_hash,provider,target_id,identity_hash,receipt_hash,confirmed_at,expires_at) VALUES(?,?,?,?,?,?,?,?,?) ON CONFLICT(project_id,release_id,release_hash,provider,target_id) DO UPDATE SET identity_hash=excluded.identity_hash,receipt_hash=excluded.receipt_hash,confirmed_at=excluded.confirmed_at,expires_at=excluded.expires_at WHERE excluded.confirmed_at>=delivery_integration_receipts.confirmed_at AND (delivery_integration_receipts.receipt_hash<>excluded.receipt_hash OR delivery_integration_receipts.identity_hash<>excluded.identity_hash)',[$p,$rid,$hash,$row['provider'],$row['target'],$row['identity'],$proof,$at,$row['expires']??null]);
    }
}
function deliveryIntegrationPage(PDO $db,array $u,int $p,int $rid,?int $job): array {
    return atomic($db,fn()=>deliveryIntegrationRows($db,$u,$p,$rid,$job));
}
function deliveryIntegrationAction(PDO $db,array $user,int $p,int $rid,?int $job,string $step,string $fingerprint,?GitHubApp $app=null): void {
    $u=deliveryIntegrationAccess($db,$user,$p);$data=deliveryIntegrationPage($db,$u,$p,$rid,$job);
    if(!$data['deliveryCanOperate'])throw new Problem('Недостаточно полномочий для координации поставки.',403);
    if($data['deliveryCorrelation']===null)throw new Problem('Требуется подтверждённый выпуск.',409);
    $job=$data['deliveryJob']===null?null:(int)$data['deliveryJob']['id'];
    if($step==='snapshot'){atomic($db,function()use($db,$u,$p,$rid,$job){$fresh=deliveryIntegrationRows($db,$u,$p,$rid,$job);deliveryIntegrationSave($db,$u,$p,$rid,$fresh);});return;}
    $row=$data['deliveryRows'][$step]??null;
    if(!$row||$row['action']===''||!hash_equals(deliveryIntegrationFingerprint($row),$fingerprint))throw new Problem('Шаг изменился или недоступен. Обновите карточку.',409);
    $id=$row['target'];$action=$row['action'];
    $forumKey=in_array($action,['forum','forum_retry'],true)?editorialRow($db,$u,$p,$id)['forum_key']:null;
    authThrottle($db,'delivery-integrations:'.$u['id'],30);
    // Save existing evidence before a native operation; failure must not erase it.
    atomic($db,function()use($db,$u,$p,$rid,$job,$step,$fingerprint){$fresh=deliveryIntegrationRows($db,$u,$p,$rid,$job);$row=$fresh['deliveryRows'][$step]??null;if(!$row||!hash_equals(deliveryIntegrationFingerprint($row),$fingerprint))throw new Problem('Шаг изменился.',409);deliveryIntegrationSave($db,$u,$p,$rid,$fresh);});
    if($action==='github'){
        $live=tracePage($db,$u,$p,$rid,$job,'github',$app)['traceLive'];
        $state=$live['state']??'unavailable';if(!in_array($state,['matched','not_verified','unavailable'],true))$state='unavailable';
        atomic($db,function()use($db,$u,$p,$rid,$job,$live,$data,$state){
            $fresh=deliveryIntegrationRows($db,$u,$p,$rid,$job);if($fresh['deliveryRelease']!==$data['deliveryRelease'])throw new Problem('Выпуск изменился.',409);
            $hash=$fresh['deliveryRelease']['evidence_hash'];$at=(int)$live['observed_at'];
            query($db,'INSERT INTO delivery_integration_checks(project_id,release_id,release_hash,state,checked_at) VALUES(?,?,?,?,?) ON CONFLICT(project_id,release_id,release_hash) DO UPDATE SET state=excluded.state,checked_at=excluded.checked_at WHERE excluded.checked_at>=delivery_integration_checks.checked_at',[$p,$rid,$hash,$state,$at]);
            if($state==='matched'){$row=&$fresh['deliveryRows']['github:'.$rid];$row['state']='confirmed';$row['at']=$at;$row['proof']=deliveryIntegrationHash([$live['ref'],$live['release_id'],$live['asset_id'],$live['sha256'],$at]);deliveryIntegrationSave($db,$u,$p,$rid,$fresh);}
        });
        if($state!=='matched')throw new Problem('GitHub не подтвердил текущие метаданные выпуска.',409);
        return;
    }
    switch($action){
        case 'infra':atomic($db,function()use($db,$u,$p,$rid,$job,$data){$fresh=deliveryIntegrationRows($db,$u,$p,$rid,$job);if(!$fresh['deliveryJob']||!$fresh['deliveryJob']['identity_matches']||$fresh['deliveryRelease']!==$data['deliveryRelease'])throw new Problem('Цель изменилась.',409);$d=entity($db,'SELECT target_snapshot FROM deployments WHERE project_id=? AND release_id=? AND id=?',[$p,$rid,$job]);$target=json_decode($d['target_snapshot'],true,32,JSON_THROW_ON_ERROR);relQueueHost($db,$u,$p,(int)$target['host_id']);});break;
        case 'cms':editorialCms($db,$u,$p,$id);break;
        case 'forum':case 'forum_retry':$route=editorialRow($db,$u,$p,$id);if((int)$route['release_id']!==$rid)throw new Problem('Другой выпуск.',409);editorialForum($db,$u,$p,$id,$action==='forum_retry'?'retry':'advance',$forumKey);break;
        case 'logs_retry':relRetry($db,$u,$p,'logs',$id);break;
        case 'logs_verify':relLogsVerify($db,$u,$p,$id);break;
        case 'bots_check':case 'bots_retry':$m=botsRow($db,$p,$id);if((int)$m['release_id']!==$rid)throw new Problem('Другой выпуск.',409);botsCommand($db,$u,$p,$id,$action==='bots_check'?'check':'retry',$m['preview_hash']);break;
        default:throw new Problem('Неизвестный шаг.',409);
    }
    atomic($db,function()use($db,$u,$p,$rid,$job,$step,$action){$fresh=deliveryIntegrationRows($db,$u,$p,$rid,$job);deliveryIntegrationSave($db,$u,$p,$rid,$fresh);auditEvent($db,$u,$p,'release.integration',$rid,'Продолжение '.$step.' · '.$action);});
}
