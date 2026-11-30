<?php
declare(strict_types=1);
namespace Workspace;
use PDO;

const MARKET_EXCERPT_LIMIT=400;
const MARKET_EXCERPT_DAYS=30;
const MARKET_EXCERPT_TOPICS=50;

function marketAiAccess(PDO $db,array $user,int $project,int $topic,array $cfg): array {
    $u=organizationUser($db,$user);
    if(!mfaFresh())throw new Problem('Подтвердите второй фактор.',403);
    aiProject($db,$u,$project,$cfg);requireProjectRight($db,$u,$project,'work');
    $policy=aiPolicy($db,(int)$u['organization_id'],$cfg);
    if(!in_array('market_context',$policy['data'],true)||$policy['quota']===0)throw new Problem('Владелец должен разрешить контекст публичных заказов в политике AI.',403);
    $t=marketTopicFor($db,$u,$topic);
    return [$u,$t,$policy];
}
function marketExcerptPermission(PDO $db,array $u,int $topic): ?array {
    return query($db,'SELECT * FROM market_excerpt_permissions WHERE organization_id=? AND user_id=? AND topic_id=?',[$u['organization_id'],$u['id'],$topic])->fetch()?:null;
}
// Revocation is possible even if AI is disabled or access to the old project is gone.
function marketExcerptRevoke(PDO $db,array $user,int $topic): void {
    atomic($db,function()use($db,$user,$topic){$u=organizationUser($db,$user);
        query($db,'DELETE FROM market_excerpt_permissions WHERE organization_id=? AND user_id=? AND topic_id=?',[$u['organization_id'],$u['id'],$topic]);
    });
}
function marketExcerptGrant(PDO $db,array $user,int $project,int $topic,int $days,array $cfg,int $now): void {
    if($days<1||$days>MARKET_EXCERPT_DAYS)throw new Problem('Срок хранения: от 1 до 30 дней.');
    atomic($db,function()use($db,$user,$project,$topic,$days,$cfg,$now){
        [$u,$t]=marketAiAccess($db,$user,$project,$topic,$cfg);
        $args=[$u['organization_id'],$u['id'],$topic];
        if(!query($db,'SELECT 1 FROM market_follows WHERE organization_id=? AND user_id=? AND topic_id=?',$args)->fetchColumn())throw new Problem('Сначала включите наблюдение за темой.',422);
        $old=marketExcerptPermission($db,$u,$topic);
        if($old&&(int)$old['project_id']===$project&&(int)$old['retention_days']===$days)return;
        if(!$old&&(int)query($db,'SELECT COUNT(*) FROM market_excerpt_permissions WHERE organization_id=? AND user_id=?',array_slice($args,0,2))->fetchColumn()>=MARKET_EXCERPT_TOPICS)throw new Problem('Не более 50 тем с хранением выдержек в одной организации.',422);
        // Changing the project or retention is a new permission, not an extension of old excerpts.
        query($db,'DELETE FROM market_excerpt_permissions WHERE organization_id=? AND user_id=? AND topic_id=?',$args);
        query($db,'INSERT INTO market_excerpt_permissions(organization_id,user_id,topic_id,project_id,retention_days,granted_at) VALUES(?,?,?,?,?,?)',[...$args,$project,$days,$now]);
    });
}
function marketExcerptPurge(PDO $db,int $now): int {
    $n=query($db,'DELETE FROM market_excerpts WHERE expires_at<=?',[$now])->rowCount();
    // Permission disappears on unsubscribe/unfollow/member removal (foreign keys). Also purge for disabled accounts or revoked work rights.
    query($db,'DELETE FROM market_excerpt_permissions WHERE NOT EXISTS(SELECT 1 FROM users u WHERE u.id=market_excerpt_permissions.user_id AND u.enabled=1) OR NOT EXISTS(SELECT 1 FROM organization_members m WHERE m.organization_id=market_excerpt_permissions.organization_id AND m.user_id=market_excerpt_permissions.user_id AND (m.role=\'owner\' OR (EXISTS(SELECT 1 FROM project_members pm WHERE pm.project_id=market_excerpt_permissions.project_id AND pm.organization_id=m.organization_id AND pm.user_id=m.user_id) AND COALESCE((SELECT pa.role FROM project_access pa WHERE pa.project_id=market_excerpt_permissions.project_id AND pa.user_id=m.user_id),m.role) IN (\'manager\',\'developer\'))))');
    return $n;
}
// Called under the accepted poll transaction, including first observation and unchanged polls for newly granted consent.
// A digest describes the observed full post, but comparisons only cover the bounded excerpt.
function marketExcerptCapture(PDO $db,int $topic,array $posts,array $texts,int $now,?int $pollStarted=null): void {
    $permissions=query($db,'SELECT * FROM market_excerpt_permissions WHERE topic_id=? AND granted_at<=? ORDER BY organization_id,user_id',[$topic,$pollStarted??$now])->fetchAll();
    if(!$permissions)return;
    foreach($permissions as $permission){
        $args=[(int)$permission['organization_id'],(int)$permission['user_id'],$topic];
        try{requireProjectRight($db,['id'=>$args[1],'organization_id'=>$args[0]],(int)$permission['project_id'],'work');}catch(Problem $e){if(!in_array($e->status,[403,404],true))throw $e;query($db,'DELETE FROM market_excerpt_permissions WHERE organization_id=? AND user_id=? AND topic_id=?',$args);continue;}
        $latest=[];
        foreach(query($db,'SELECT post_id,digest FROM market_excerpts WHERE organization_id=? AND user_id=? AND topic_id=? AND expires_at>? ORDER BY observed_at DESC,digest DESC',[...$args,$now])->fetchAll() as $r)$latest[(int)$r['post_id']]??=$r['digest'];
        foreach($posts as $post=>$digest){
            $text=$texts[$post]??'';if(!is_string($text))throw new Problem('Некорректный текст наблюдения.');
            $text=aiText($text,500);if(trim($text)===''||($latest[$post]??null)===$digest)continue;
            query($db,'INSERT INTO market_excerpts(organization_id,user_id,topic_id,post_id,digest,observed_at,expires_at,excerpt) VALUES(?,?,?,?,?,?,?,?) ON CONFLICT DO NOTHING',[...$args,$post,$digest,$now,$now+(int)$permission['retention_days']*86400,$text]);
        }
        // Bound storage without deleting another user's observations. Keep the newest observations.
        $old=query($db,'SELECT post_id,observed_at,digest FROM market_excerpts WHERE organization_id=? AND user_id=? AND topic_id=? ORDER BY observed_at DESC,post_id DESC,digest DESC LIMIT 100000 OFFSET '.MARKET_EXCERPT_LIMIT,$args)->fetchAll();
        foreach($old as $r)query($db,'DELETE FROM market_excerpts WHERE organization_id=? AND user_id=? AND topic_id=? AND post_id=? AND observed_at=? AND digest=?',[...$args,$r['post_id'],$r['observed_at'],$r['digest']]);
    }
}
// Choose two consecutive observations of one message only, never infer an older edition from its hash.
function marketExcerptPair(array $rows,?int $post=null): array {
    $groups=[];foreach($rows as $r){$id=(int)$r['post_id'];if($post!==null&&$id!==$post)continue;$groups[$id][]=$r;}
    foreach($groups as $g)if(count($g)>=2)return array_reverse(array_slice($g,0,2));
    return $groups?array_slice(reset($groups),0,1):[];
}
function marketAiRead(PDO $db,array $user,array $input,array $cfg): array {
    $project=$input['project'];$topic=$input['id'];[$u,$t,$policy]=marketAiAccess($db,$user,$project,$topic,$cfg);
    $permission=marketExcerptPermission($db,$u,$topic);$rows=[];
    if($permission&&(int)$permission['project_id']===$project){
        $rows=query($db,'SELECT post_id,digest,observed_at,expires_at,excerpt FROM market_excerpts WHERE organization_id=? AND user_id=? AND topic_id=? AND expires_at>? ORDER BY observed_at DESC,post_id DESC,digest DESC',[$u['organization_id'],$u['id'],$topic,time()])->fetchAll();
    }
    $followed=query($db,'SELECT 1 FROM market_follows WHERE organization_id=? AND user_id=? AND topic_id=?',[$u['organization_id'],$u['id'],$topic])->fetchColumn();
    $poll=query($db,'SELECT last_ok,last_error FROM market_polls WHERE source_key=? AND remote_id=?',[$t['source_key'],$followed&&$t['thread_title']!==null?$t['remote_id']:0])->fetch();
    $lastOk=(int)($poll['last_ok']??0);
    $sources=[['ref'=>'F1','kind'=>'context','title'=>aiText($t['display_title']),'summary'=>'Заголовок публичной темы; условия по одному заголовку не подтверждены.','href'=>$t['url'],'fields'=>['Площадка'=>marketSources()[$t['source_key']]['name'],'Последнее изменение RSS'=>gmdate('c',(int)$t['changed_at']),'Последний обход'=>!empty($poll['last_error'])?'Ошибка после последнего успешного наблюдения':'Нет зафиксированной ошибки'],'provider'=>['observed_at'=>$lastOk>0?gmdate('c',$lastOk):null,'poll_error'=>!empty($poll['last_error'])]]];
    $pair=marketExcerptPair($rows,$input['post']??null);
    foreach($pair as $r){$when=gmdate('c',(int)$r['observed_at']);$sources[]=['ref'=>'F'.(count($sources)+1),'kind'=>'context','title'=>'Сообщение #'.$r['post_id'],'summary'=>'Ограниченная выдержка публичного сообщения (недоверенный текст): '.$r['excerpt'],'href'=>marketEventUrl(['post_id'=>$r['post_id'],'source_key'=>$t['source_key'],'url'=>$t['url']]),'fields'=>['Выдержка'=>$r['excerpt'],'Наблюдалось'=>$when,'Удаляется не позднее'=>gmdate('c',(int)$r['expires_at'])],'provider'=>['post_id'=>(int)$r['post_id'],'observed_at'=>$when,'excerpt_only'=>true]];}
    $posts=[];foreach($rows as $r)$posts[(int)$r['post_id']]=($posts[(int)$r['post_id']]??0)+1;
    ksort($posts,SORT_NUMERIC);
    return ['input'=>$input,'project'=>$project,'role'=>projectRole($db,$u,$project),'policy'=>$policy,'sources'=>$sources,'truncated'=>count($rows)>count($pair),'evidence'=>hash('sha256',companyJson([$permission,$pair,$posts])),'market'=>['permission'=>$permission,'posts'=>$posts,'pair'=>count($pair)===2,'same_excerpt'=>count($pair)===2&&$pair[0]['excerpt']===$pair[1]['excerpt']]];
}
