<?php
declare(strict_types=1);
namespace Workspace;
use PDO;

// Read model only: never turn a health check into proof of write permission or replay a mutation.
const ECOSYSTEM_OPERATIONS = [
 'github'=>'Repository access / PR queue', 'aapanel'=>'Site / SSL inventory', 'servers'=>'Asset inventory',
 'logs'=>'Event ingestion', 'engine'=>'Revision publication', 'forum'=>'Thread / moderation',
 'book'=>'Public Reader snapshot', 'lite'=>'Native publication / restore', 'bots'=>'Message delivery',
];
function ecosystemTime(mixed $v): ?int {return $v===null||$v===false?null:(int)$v;}
function ecosystemState(bool $bound, bool $valid, ?int $confirmed, bool $failed, int $now, int $ttl=900): string {
    if(!$bound)return 'unbound';
    if(!$valid)return 'blocked';
    if($failed)return 'unavailable';
    if($confirmed===null||$confirmed>$now)return 'unverified';
    return $confirmed<$now-$ttl?'stale':'confirmed';
}
function ecosystemQueue(PDO $db,string $sql,array $args,int $now): array {
    // SQL is defined by the native adapter below; no identifiers or states supplied by clients.
    $r=query($db,$sql,$args)->fetch();$old=ecosystemTime($r['oldest']);
    return ['pending'=>(int)$r['pending'],'age'=>$old===null?null:max(0,$now-$old),'oldest'=>$old];
}
function ecosystemRow(string $provider,string $scope,string $target,bool $bound,bool $valid,?int $at,bool $failed,int $now,?array $queue=null,?array $observation=null,?string $version=null,?int $versionAt=null): array {
    return ['provider'=>$provider,'operation'=>ECOSYSTEM_OPERATIONS[$provider],'scope'=>$scope,'target'=>$target,
        'state'=>ecosystemState($bound,$valid,$at,$failed||($observation['health']??null)==='unavailable',$now),'confirmed_at'=>$valid?$at:null,
        'queue'=>$valid?$queue:null,'health'=>$valid?($observation['health']??null):null,'health_at'=>$valid?($observation['health_at']??null):null,
        'version'=>$valid?($version??$observation['version']??null):null,'version_at'=>$valid?($versionAt??$observation['version_at']??null):null];
}
function ecosystemAllowed(callable $check): bool {try{$check();return true;}catch(\Throwable){return false;}}
function ecosystemObservation(PDO $db,array $c,int $now): array {
    $last=query($db,'SELECT ok,checked_at FROM connection_checks WHERE connection_key=? AND target_hash=? ORDER BY id DESC LIMIT 1',[$c['id'],$c['hash']])->fetch();
    $version=query($db,'SELECT observed_version,checked_at FROM connection_checks WHERE connection_key=? AND target_hash=? AND observed_version IS NOT NULL ORDER BY id DESC LIMIT 1',[$c['id'],$c['hash']])->fetch();
    $at=$last?ecosystemTime($last['checked_at']):null;
    return ['health'=>$at===null||$at>$now?'unverified':($at<$now-300?'stale':((int)$last['ok']?'confirmed':'unavailable')),'health_at'=>$at,
        'version'=>$version?$version['observed_version']:null,'version_at'=>$version?ecosystemTime($version['checked_at']):null];
}
function ecosystemProjectObservations(PDO $db,array $u,int $p,array $cfg,string $type,string $origin,int $now): ?array {
    // Only an explicitly linked, authorized, exact origin is eligible. No guessing between aliases.
    $matches=[];foreach(query($db,'SELECT connection_key FROM project_connections WHERE project_id=?',[$p])->fetchAll(PDO::FETCH_COLUMN) as $key){
        $c=$cfg[$key]??null;if(!$c||$c['type']!==$type||!$c['configured']||rtrim((string)$c['base'],'/')!==$origin||!connectionAllowed($db,$u,$key))continue;$matches[]=$c;
    }return count($matches)===1?ecosystemObservation($db,$matches[0],$now):null;
}
function ecosystemService(PDO $db,array $user,int $p,int $service,int $now): array {
    $u=catalogAccess($db,$user,$p);$s=catalogRow($db,$p,$service);$org=(int)$u['organization_id'];
    try{$cfg=connections();}catch(\Throwable){$cfg=[];}
    $out=[];$repo=entity($db,'SELECT * FROM github_repositories WHERE id=? AND project_id=?',[$s['repository_binding'],$p]);
    $active=(bool)$repo['active'];$lastJob=query($db,"SELECT state,last_error FROM github_jobs WHERE repository_binding=? AND generation=? AND state<>'cancelled' ORDER BY id DESC LIMIT 1",[$repo['id'],$repo['generation']])->fetch();$q=ecosystemQueue($db,"SELECT COUNT(*) AS pending,MIN(created_at) AS oldest FROM github_jobs WHERE repository_binding=? AND generation=? AND state IN ('pending','running')",[$repo['id'],$repo['generation']],$now);
    $out[]=ecosystemRow('github','service','repo #'.$repo['repository_id'],true,$active,ecosystemTime($repo['checked_at']),$repo['last_error']!==''||($lastJob&&$lastJob['last_error']!==''),$now,$q);
    $hosts=query($db,'SELECT h.*,s.id AS site_id,s.remote_id,s.site_name,e.kind FROM catalog_sites c JOIN infra_sites s ON s.id=c.site_id AND s.project_id=c.project_id JOIN infra_hosts h ON h.id=s.host_id AND h.organization_id=s.organization_id JOIN infra_environments e ON e.id=s.environment_id AND e.project_id=s.project_id WHERE c.project_id=? AND c.service_id=? AND h.organization_id=? ORDER BY s.id LIMIT 101',[$p,$service,$org])->fetchAll();
    foreach(['aapanel','servers'] as $type){
        if(!$hosts)$out[]=ecosystemRow($type,'service','—',false,false,null,false,$now);
        foreach(array_slice($hosts,0,100) as $h){$prefix=$type==='aapanel'?'panel':'servers';$key=$h[$prefix.'_key'];$valid=ecosystemAllowed(fn()=>infraConfig($db,$u,$key,$type,$h[$prefix.'_hash']));
            $all=infraReadObs($db,(int)$h['id']);$obs=$all[$type]??null;$siteState=traceInventory($h,$all,$now,$h['sync_token']!==null)[$type]['state'];
            $q=ecosystemQueue($db,"SELECT COUNT(*) AS pending,MIN(created_at) AS oldest FROM integration_jobs WHERE project_id=? AND host_id=? AND state IN ('pending','running')",[$p,$h['id']],$now);
            $out[]=ecosystemRow($type,'site','site #'.$h['site_id'].' / host #'.$h['id'],true,$valid,$obs?ecosystemTime($obs['success_at']):null,$h['sync_token']!==null||($obs&&($obs['error']!==''||($obs['fresh']&&$siteState!=='observed'))),$now,$q,$valid&&isset($cfg[$key])?ecosystemObservation($db,$cfg[$key],$now):null);
        }
        if(count($hosts)>100)$out[]=['provider'=>$type,'truncated'=>true];
    }
    // The following adapters are project-scoped, not falsely attributed to one deployment or service.
    foreach(['engine'=>'engine_sites','book'=>'book_sources','forum'=>'forum_sources','lite'=>'lite_sites'] as $type=>$table){
        $rows=query($db,"SELECT * FROM $table WHERE project_id=? AND organization_id=? ORDER BY id LIMIT 101",[$p,$org])->fetchAll();
        if(!$rows)$out[]=ecosystemRow($type,'project','—',false,false,null,false,$now);
        foreach(array_slice($rows,0,100) as $r){$id=(int)$r['id'];$at=null;$failed=false;$q=null;$version=null;$forumActor=null;$key=$r['connection_key']??null;
            $valid=ecosystemAllowed(function()use($db,$u,$p,$r,$type,&$forumActor){if(!(int)$r['active'])throw new Problem('Inactive');switch($type){case 'engine':engineSiteConfig($db,$u,$r);break;case 'book':bookSourceConfig($db,$u,$r);break;case 'forum':$c=forumConfig($db,$u,$r['connection_key']);if(!hash_equals($r['config_hash'],$c['hash']))throw new Problem('Changed');$forumActor=forumIdentity($c,$u)['forum_actor'];break;case 'lite':liteConfig($r);break;}});
            if($valid)switch($type){
                case 'engine':
                    $at=ecosystemTime(query($db,"SELECT MAX(updated_at) FROM engine_publications WHERE project_id=? AND site_id=? AND state IN ('published','observed')",[$p,$id])->fetchColumn());
                    $last=query($db,'SELECT state FROM engine_publications WHERE project_id=? AND site_id=? ORDER BY updated_at DESC,id DESC LIMIT 1',[$p,$id])->fetchColumn();$failed=in_array($last,['conflict','uncertain'],true);
                    $q=ecosystemQueue($db,"SELECT COUNT(*) AS pending,MIN(created_at) AS oldest FROM engine_publications WHERE project_id=? AND site_id=? AND state IN ('sending','uncertain')",[$p,$id],$now);break;
                case 'book':
                    $at=ecosystemTime(query($db,'SELECT MAX(created_at) FROM book_editions WHERE project_id=? AND source_id=?',[$p,$id])->fetchColumn());break;
                case 'forum':
                    // A stored receipt proves a historical project operation, not the current user's remote ACL.
                    $at=ecosystemTime(query($db,"SELECT MAX(updated_at) FROM forum_operations WHERE project_id=? AND source_id=? AND actor_id=? AND forum_actor=? AND state='accepted'",[$p,$id,$u['id'],$forumActor])->fetchColumn());
                    $last=query($db,'SELECT state FROM forum_operations WHERE project_id=? AND source_id=? AND actor_id=? AND forum_actor=? ORDER BY updated_at DESC,id DESC LIMIT 1',[$p,$id,$u['id'],$forumActor])->fetchColumn();$failed=in_array($last,['rejected','uncertain'],true);
                    $q=ecosystemQueue($db,"SELECT COUNT(*) AS pending,MIN(created_at) AS oldest FROM forum_operations WHERE project_id=? AND source_id=? AND actor_id=? AND forum_actor=? AND state IN ('sending','pending','uncertain')",[$p,$id,$u['id'],$forumActor],$now);break;
                case 'lite':
                    $at=ecosystemTime($r['inspected_at']);$jobAt=ecosystemTime(query($db,"SELECT MAX(updated_at) FROM lite_jobs WHERE project_id=? AND site_id=? AND state IN ('published','restored')",[$p,$id])->fetchColumn());if($jobAt!==null)$at=max($at??0,$jobAt);if($at!==null)$version='1.6.0'; // Native inspection or successful native job verifies the pinned version.
                    $last=query($db,'SELECT state FROM lite_jobs WHERE project_id=? AND site_id=? ORDER BY updated_at DESC,id DESC LIMIT 1',[$p,$id])->fetchColumn();$failed=in_array($last,['conflict','uncertain','restore_uncertain'],true);
                    $q=ecosystemQueue($db,"SELECT COUNT(*) AS pending,MIN(created_at) AS oldest FROM lite_jobs WHERE project_id=? AND site_id=? AND state IN ('queued','running','uncertain','restore_queued','restoring','restore_uncertain')",[$p,$id],$now);break;
            }
            $out[]=ecosystemRow($type,$type==='forum'?'personal':'project','#'.$id,true,$valid,$at,$failed,$now,$q,$valid&&$key!==null&&isset($cfg[$key])?ecosystemObservation($db,$cfg[$key],$now):null,$version,$version===null?null:$at);
        }
        if(count($rows)>100)$out[]=['provider'=>$type,'truncated'=>true];
    }
    foreach(['logs','bots'] as $type){$b=$type==='logs'?logsBinding($db,$p):botsBinding($db,$p);$bound=$b&&(int)$b['organization_id']===$org;
        $valid=$bound&&(int)$b['active']&&ecosystemAllowed(function()use($type,$b){$type==='logs'?logsBoundConfig($b):botsBound($b);});$at=null;$failed=false;$q=null;$obs=null;
        if($valid){$obs=ecosystemProjectObservations($db,$u,$p,$cfg,$type,$b['origin'],$now);
            if($type==='logs'){
                $at=ecosystemTime(query($db,"SELECT MAX(j.created_at) FROM integration_journal j JOIN logs_outbox o ON o.id=j.object_id AND o.project_id=j.project_id WHERE j.project_id=? AND o.organization_id=? AND j.provider='logs' AND j.outcome='recovered' AND j.code='verified' AND o.state='delivered' AND o.expires_at>?",[$p,$org,$now])->fetchColumn());
                $last=query($db,"SELECT outcome FROM integration_journal WHERE project_id=? AND provider='logs' ORDER BY id DESC LIMIT 1",[$p])->fetchColumn();$failed=in_array($last,['retry','dead','uncertain'],true);
                $q=ecosystemQueue($db,"SELECT COUNT(*) AS pending,MIN(created_at) AS oldest FROM logs_outbox WHERE project_id=? AND organization_id=? AND expires_at>? AND state IN ('pending','sending')",[$p,$org,$now],$now);
            }else{
                $at=ecosystemTime(query($db,"SELECT MAX(updated_at) FROM bots_messages WHERE project_id=? AND organization_id=? AND identity_hash=? AND state='sent'",[$p,$org,$b['identity_hash']])->fetchColumn());
                $last=query($db,"SELECT state FROM bots_messages WHERE project_id=? AND organization_id=? AND identity_hash=? AND state<>'draft' ORDER BY updated_at DESC,id DESC LIMIT 1",[$p,$org,$b['identity_hash']])->fetchColumn();$failed=in_array($last,['failed','uncertain','retryable'],true);
                $q=ecosystemQueue($db,"SELECT COUNT(*) AS pending,MIN(created_at) AS oldest FROM bots_messages WHERE project_id=? AND organization_id=? AND identity_hash=? AND state IN ('queued','processing','pending','sending','retryable','uncertain')",[$p,$org,$b['identity_hash']],$now);
            }
        }
        $out[]=ecosystemRow($type,'project','—',(bool)$bound,(bool)$valid,$at,$failed,$now,$q,$obs);
    }
    return $out;
}
// Existing release-level namespace is immutable; retain compatibility with already stored Logs receipts.
function ecosystemCorrelation(PDO $db,int $project,int $release): ?string {
    $b=logsBinding($db,$project);return $b?logsCorrelation($b,$release,null,''):null;
}
function ecosystemDeployments(PDO $db,array $u,int $p,int $service): array {
    catalogAccess($db,$u,$p);catalogRow($db,$p,$service);
    $rows=query($db,"SELECT d.id,d.release_id,d.state,d.finished_at,r.commit_sha,s.site_name FROM catalog_sites c JOIN infra_sites s ON s.project_id=c.project_id AND s.id=c.site_id JOIN deployments d ON d.project_id=c.project_id AND d.site_id=c.site_id JOIN project_releases r ON r.project_id=d.project_id AND r.id=d.release_id WHERE c.project_id=? AND c.service_id=? AND d.state<>'cancelled' AND d.id=(SELECT MAX(x.id) FROM deployments x WHERE x.project_id=c.project_id AND x.site_id=c.site_id AND x.state<>'cancelled') ORDER BY s.id LIMIT 101",[$p,$service])->fetchAll();
    foreach($rows as &$row)$row['correlation']=ecosystemCorrelation($db,$p,(int)$row['release_id']);unset($row);
    return $rows;
}
