<?php
declare(strict_types=1);
namespace Workspace;
use PDO;

const MARKET_WORK_TYPES=[''=>'Любой тип','development'=>'Разработка','design'=>'Дизайн','operations'=>'Администрирование / DevOps','testing'=>'Тестирование','management'=>'Управление / контент','other'=>'Другое'];
const MARKET_INTERVALS=['15'=>'15 минут','60'=>'1 час','1440'=>'24 часа'];

// Literal, case-insensitive terms (AND); no executable user-supplied regex or SQL wildcards.
function marketTerms(string $keywords): array {
    $terms=preg_split('/[\s,]+/u',trim($keywords),-1,PREG_SPLIT_NO_EMPTY);
    if ($terms===false||count($terms)>10) throw new Problem('Не более 10 слов через пробел или запятую.');
    return array_values(array_unique(array_map(__NAMESPACE__.'\\planningFold',$terms)));
}
function marketWorkTypes(string $text): array {
    $patterns=[
        'development'=>'разработ|программ|код|плагин|plugin|developer|frontend|backend|full.?stack|\b(?:php|java|python|javascript|typescript|react|vue|kotlin|sql)\b',
        'design'=>'дизайн|дизайнер|график|иллюстр|моделир|design|\b(?:ui|ux|figma|blender)\b',
        'operations'=>'админ|настройк|хостинг|devops|sysadmin|linux|docker|kubernetes|серверн|системн',
        'testing'=>'тестир|тестировщик|\b(?:qa|tester|testing)\b',
        'management'=>'менедж|модератор|копирайт|контент|управлен|manager|moderator|content|community',
    ];
    $types=[];
    foreach($patterns as $type=>$pattern) if(preg_match('~'.$pattern.'~iu',$text)) $types[]=$type;
    return $types?:['other'];
}
function marketRuleMatches(array $rule,string $source,string $text,array $types): bool {
    if ($rule['source_key']!==''&&$rule['source_key']!==$source) return false;
    if ($rule['work_type']!==''&&!in_array($rule['work_type'],$types,true)) return false;
    $text=planningFold($text);
    foreach(marketTerms($rule['keywords']) as $term) if(!str_contains($text,$term)) return false;
    return true;
}
function marketDefaultDigest(): array {return ['interval_minutes'=>60,'timezone'=>'UTC','quiet_start'=>'','quiet_end'=>'','include_followed'=>0,'next_at'=>0];}
function marketEnsureDigest(PDO $db,array $u): void {
    query($db,"INSERT INTO market_digest_settings(organization_id,user_id,interval_minutes,timezone,quiet_start,quiet_end,include_followed) VALUES(?,?,60,'UTC','','',0) ON CONFLICT DO NOTHING",[$u['organization_id'],$u['id']]);
}
function marketSaveQuery(PDO $db,array $user,array $input): void {
    $name=word($input['name']??'',80,'Название запроса');
    $keywords=word($input['keywords']??'',240,'Ключевые слова',false); marketTerms($keywords);
    $type=choice($input['work_type']??'',MARKET_WORK_TYPES);
    $source=choice($input['source_key']??'',[''=>'Все']+marketSources());
    atomic($db,function()use($db,$user,$input,$name,$keywords,$type,$source){
        $u=organizationUser($db,$user);$scope=[$u['organization_id'],$u['id']];
        if($source!==''&&!query($db,'SELECT 1 FROM market_subscriptions WHERE organization_id=? AND user_id=? AND source_key=?',[...$scope,$source])->fetchColumn()) throw new Problem('Сначала подключите площадку.',409);
        $id=optionalId($input['id']??'');
        $existing=query($db,'SELECT id FROM market_queries WHERE organization_id=? AND user_id=? AND name=?',[...$scope,$name])->fetchColumn();
        if($id!==null){
            entity($db,'SELECT id FROM market_queries WHERE organization_id=? AND user_id=? AND id=?',[...$scope,$id]);
            if($existing!==false&&(int)$existing!==$id)throw new Problem('Название запроса уже занято.',409);
            query($db,'UPDATE market_queries SET name=?,keywords=?,work_type=?,source_key=? WHERE organization_id=? AND user_id=? AND id=?',[$name,$keywords,$type,$source,...$scope,$id]);
        }else{
            if($existing!==false){
                // A replay of the create form is safe; a changed rule is an explicit edit.
                $old=entity($db,'SELECT * FROM market_queries WHERE id=?',[(int)$existing]);
                if($old['keywords']!==$keywords||$old['work_type']!==$type||$old['source_key']!==$source)throw new Problem('Название запроса уже занято.',409);
            }else{
                if((int)query($db,'SELECT COUNT(*) FROM market_queries WHERE organization_id=? AND user_id=?',$scope)->fetchColumn()>=30)throw new Problem('Максимум 30 сохранённых запросов.',409);
                query($db,'INSERT INTO market_queries(organization_id,user_id,name,keywords,work_type,source_key) VALUES(?,?,?,?,?,?)',[...$scope,$name,$keywords,$type,$source]);
            }
        }
        marketEnsureDigest($db,$u);
    });
}
function marketDeleteQuery(PDO $db,array $user,int $id): void {
    atomic($db,function()use($db,$user,$id){$u=organizationUser($db,$user);query($db,'DELETE FROM market_queries WHERE organization_id=? AND user_id=? AND id=?',[$u['organization_id'],$u['id'],$id]);});
}
function marketClock(mixed $v): string {
    if(!is_string($v)||($v!==''&&!preg_match('/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\z/',$v)))throw new Problem('Укажите время в формате ЧЧ:ММ.');
    return $v;
}
function marketSaveDigest(PDO $db,array $user,array $input,int $now): void {
    $interval=(int)choice($input['interval_minutes']??null,MARKET_INTERVALS);
    $tz=word($input['timezone']??'',80,'Часовой пояс');
    if($tz!=='UTC'&&!in_array($tz,\DateTimeZone::listIdentifiers(),true))throw new Problem('Укажите часовой пояс IANA, например Europe/Moscow.');
    $start=marketClock($input['quiet_start']??'');$end=marketClock($input['quiet_end']??'');
    if(($start==='')!==($end==='')||($start!==''&&$start===$end))throw new Problem('Укажите две разные границы тихих часов или оставьте обе пустыми.');
    $follow=choice($input['include_followed']??'0',['0'=>'','1'=>'']);
    atomic($db,function()use($db,$user,$interval,$tz,$start,$end,$follow,$now){
        $u=organizationUser($db,$user);$scope=[$u['organization_id'],$u['id']];marketEnsureDigest($db,$u);
        $oldest=query($db,'SELECT MIN(queued_at) FROM market_notifications WHERE organization_id=? AND user_id=? AND delivered_at=0',$scope)->fetchColumn();
        $next=$oldest===null||$oldest===false?0:max($now,(int)$oldest+$interval*60);
        query($db,'UPDATE market_digest_settings SET interval_minutes=?,timezone=?,quiet_start=?,quiet_end=?,include_followed=?,next_at=? WHERE organization_id=? AND user_id=?',[$interval,$tz,$start,$end,(int)$follow,$next,...$scope]);
    });
}
function marketQuiet(array $settings,int $now): bool {
    $a=$settings['quiet_start'];$b=$settings['quiet_end'];if($a==='')return false;
    $clock=(new \DateTimeImmutable('@'.$now))->setTimezone(new \DateTimeZone($settings['timezone']))->format('H:i');
    return $a<$b?($clock>=$a&&$clock<$b):($clock>=$a||$clock<$b);
}
function marketNextAllowed(array $settings,int $now): int {
    if(!marketQuiet($settings,$now))return $now;
    // Walk real elapsed minutes: handles skipped and repeated local times at DST transitions.
    for($t=$now-$now%60+60;$t<=$now+172800;$t+=60)if(!marketQuiet($settings,$t))return $t;
    return $now+3600;
}
// Called inside the observation transaction. Text is used only in memory; no forum bodies stored.
function marketQueueNotification(PDO $db,int $event,int $topic,string $stream,int $now,string $text=''): void {
    $t=entity($db,'SELECT source_key,title,thread_title FROM market_topics WHERE id=?',[$topic]);
    $title=$stream==='thread'?($t['thread_title']??$t['title']):$t['title'];
    $haystack=$title.' '.$text;$types=marketWorkTypes($haystack);
    $rows=query($db,"SELECT d.*,f.topic_id AS followed,q.id AS query_id,q.name,q.keywords,q.work_type,q.source_key AS rule_source
      FROM market_subscriptions s JOIN market_digest_settings d ON d.organization_id=s.organization_id AND d.user_id=s.user_id
      JOIN users u ON u.id=s.user_id AND u.enabled=1
      LEFT JOIN market_follows f ON f.topic_id=? AND f.organization_id=s.organization_id AND f.user_id=s.user_id
      LEFT JOIN market_queries q ON q.organization_id=s.organization_id AND q.user_id=s.user_id AND (q.source_key='' OR q.source_key=s.source_key)
      WHERE s.source_key=? AND (?='feed' OR (?='summary' AND (f.topic_id IS NULL OR ?<=f.after_event)) OR (?='thread' AND f.topic_id IS NOT NULL AND ?>f.after_event))
      ORDER BY d.organization_id,d.user_id,q.id",[$topic,$t['source_key'],$stream,$stream,$event,$stream,$event]);
    $recipients=[];
    foreach($rows as $r){
        $key=$r['organization_id'].':'.$r['user_id'];
        if(!isset($recipients[$key]))$recipients[$key]=['scope'=>[$r['organization_id'],$r['user_id']],'interval'=>(int)$r['interval_minutes'],'matches'=>($r['followed']!==null&&(int)$r['include_followed']===1)?['Отслеживаемая тема']:[]];
        if($r['query_id']!==null&&marketRuleMatches(['source_key'=>$r['rule_source'],'work_type'=>$r['work_type'],'keywords'=>$r['keywords']],$t['source_key'],$haystack,$types))$recipients[$key]['matches'][]=$r['name'];
    }
    foreach($recipients as $r){
        if(!$r['matches'])continue;
        $scope=$r['scope'];
        $insert=query($db,'INSERT INTO market_notifications(organization_id,user_id,source_key,event_id,title,work_type,matches,queued_at) VALUES(?,?,?,?,?,?,?,?) ON CONFLICT DO NOTHING',[...$scope,$t['source_key'],$event,$title,implode(',',$types),json_encode(array_values(array_unique($r['matches'])),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$now]);
        if($insert->rowCount())query($db,'UPDATE market_digest_settings SET next_at=? WHERE organization_id=? AND user_id=? AND next_at=0',[$now+$r['interval']*60,...$scope]);
    }
}
// Shared visibility gate for queued and delivered thread observations. Revoked follows must not leak.
const MARKET_NOTIFICATION_JOIN=" FROM market_notifications n JOIN market_events e ON e.id=n.event_id LEFT JOIN market_event_posts ep ON ep.event_id=e.id JOIN market_topics t ON t.id=e.topic_id LEFT JOIN market_follows f ON f.topic_id=t.id AND f.organization_id=n.organization_id AND f.user_id=n.user_id ";
function marketNotificationFilter(): array {
    $keys=array_keys(marketSources());return ['n.source_key IN ('.implode(',',array_fill(0,count($keys),'?')).') AND '.MARKET_EVENT_VISIBLE,$keys];
}
function marketDeliverDigests(PDO $db,int $now,int $limit=100): array {
    if($limit<1||$limit>1000)throw new Problem('Лимит дайджестов 1–1000.');
    return atomic($db,function()use($db,$now,$limit){
        $settings=query($db,"SELECT d.* FROM market_digest_settings d JOIN users u ON u.id=d.user_id AND u.enabled=1 WHERE d.next_at>0 AND d.next_at<=? ORDER BY d.next_at,d.organization_id,d.user_id LIMIT $limit",[$now])->fetchAll();
        $delivered=0;$digests=0;$deferred=0;
        [$visible,$keys]=marketNotificationFilter();
        foreach($settings as $s){
            $scope=[$s['organization_id'],$s['user_id']];
            $next=marketNextAllowed($s,$now);
            if($next>$now){query($db,'UPDATE market_digest_settings SET next_at=? WHERE organization_id=? AND user_id=?',[$next,...$scope]);$deferred++;continue;}
            // Discard pending events no longer accessible; leave previously delivered history behind the same visibility gate.
            query($db,'DELETE FROM market_notifications WHERE organization_id=? AND user_id=? AND delivered_at=0 AND event_id NOT IN (SELECT n.event_id'.MARKET_NOTIFICATION_JOIN.' WHERE n.organization_id=? AND n.user_id=? AND '.$visible.')',[...$scope,...$scope,...$keys]);
            $count=query($db,'UPDATE market_notifications SET delivered_at=? WHERE organization_id=? AND user_id=? AND delivered_at=0',[$now,...$scope])->rowCount();
            query($db,'UPDATE market_digest_settings SET next_at=0 WHERE organization_id=? AND user_id=?',$scope);
            $delivered+=$count;if($count)$digests++;
        }
        return ['digests'=>$digests,'events'=>$delivered,'quiet_deferred'=>$deferred];
    });
}
function marketEventUrl(array $event): string {
    $post=(int)($event['post_id']??0);
    if(!$post&&($event['stream']??'')==='thread'&&in_array($event['kind']??'', ['post','replies'],true)&&preg_match('/#([1-9][0-9]*)$/D',$event['detail']??'',$m))$post=(int)$m[1];
    // XenForo's canonical /posts/id/ redirect locates a message even after pagination changes.
    if($post>0&&isset(marketSources()[$event['source_key']]))return 'https://'.marketSources()[$event['source_key']]['host'].'/posts/'.$post.'/';
    return $event['url'];
}
function marketNotificationPage(PDO $db,array $u,array $input): array {
    $scope=[$u['organization_id'],$u['id']];[$visible,$keys]=marketNotificationFilter();
    $base=MARKET_NOTIFICATION_JOIN.' WHERE n.organization_id=? AND n.user_id=? AND '.$visible;
    $args=[...$scope,...$keys];
    $pending=(int)query($db,'SELECT COUNT(*)'.$base.' AND n.delivered_at=0',$args)->fetchColumn();
    $unread=(int)query($db,'SELECT COUNT(*)'.$base.' AND n.delivered_at>0 AND n.read_at=0',$args)->fetchColumn();
    $before=optionalId($input['digest_before']??'');
    $rows=query($db,'SELECT n.*,e.kind,e.detail,e.observed_at,ep.post_id,t.url'.$base.' AND n.delivered_at>0'.($before!==null?' AND n.event_id<?':'').' ORDER BY n.event_id DESC LIMIT 51',$before!==null?[...$args,$before]:$args)->fetchAll();
    return ['marketQueries'=>query($db,'SELECT * FROM market_queries WHERE organization_id=? AND user_id=? ORDER BY id',$scope)->fetchAll(),'digestSettings'=>query($db,'SELECT * FROM market_digest_settings WHERE organization_id=? AND user_id=?',$scope)->fetch()?:marketDefaultDigest(),'digestEvents'=>array_slice($rows,0,50),'digestNext'=>count($rows)>50?(int)$rows[49]['event_id']:null,'digestPending'=>$pending,'digestUnread'=>$unread];
}
function marketNotificationRead(PDO $db,array $user,int $event,int $now): void {
    atomic($db,function()use($db,$user,$event,$now){$u=organizationUser($db,$user);[$visible,$keys]=marketNotificationFilter();$scope=[$u['organization_id'],$u['id'],$event];
        entity($db,'SELECT n.event_id'.MARKET_NOTIFICATION_JOIN.' WHERE n.organization_id=? AND n.user_id=? AND n.event_id=? AND n.delivered_at>0 AND '.$visible,[...$scope,...$keys]);
        query($db,'UPDATE market_notifications SET read_at=? WHERE organization_id=? AND user_id=? AND event_id=? AND read_at=0',[$now,...$scope]);
    });
}
