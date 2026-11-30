<?php
declare(strict_types=1);
namespace Workspace;
use PDO;

const MARKET_DEFAULT_SOURCES=[
    'spigot'=>['name'=>'SpigotMC.RU','host'=>'spigotmc.ru','path'=>'/forums/poisk-sotrudnikov-ili-frilanserov.108/'],
    'black'=>['name'=>'Black-Minecraft','host'=>'black-minecraft.com','path'=>'/forums/nabor-sotrudnikov.80/'],
];
const MARKET_KINDS=['new'=>'Тема впервые замечена','edit'=>'Объявление изменено','replies'=>'Изменились ответы','post'=>'Изменилось сообщение'];

// Additional XenForo sections are configured by the installation operator.
function marketSources(): array {
    $file=getenv('WORKSPACE_MARKET_SOURCES');
    if ($file===false || $file==='') return MARKET_DEFAULT_SOURCES;
    static $cache=[];
    if (isset($cache[$file])) return $cache[$file];
    if (!str_starts_with($file,'/') || !is_file($file) || !is_readable($file)) throw new Problem('Файл площадок недоступен.',503);
    $json=file_get_contents($file,false,null,0,65537);
    if ($json===false || strlen($json)>65536) throw new Problem('Не удалось прочитать каталог площадок.',503);
    try { $entries=json_decode($json,true,8,JSON_THROW_ON_ERROR); }
    catch (\JsonException) { throw new Problem('Проверьте JSON каталога площадок.',503); }
    if (!is_array($entries) || !array_is_list($entries) || count($entries)>32) throw new Problem('Ожидался список до 32 дополнительных площадок.',503);
    $sources=MARKET_DEFAULT_SOURCES;
    $seen=[];
    foreach ($sources as $source) $seen[$source['host'].$source['path']]=true;
    foreach ($entries as $entry) {
        $forum=$entry['forum']??null;
        if (!is_string($forum) || strlen($forum)>800 || !preg_match('~\Ahttps://([a-z0-9.-]+)(/forums/(?:[A-Za-z0-9_%.-]+\.)?[1-9][0-9]*/)\z~D',$forum,$m)) throw new Problem('Нужен HTTPS-адрес раздела XenForo.',503);
        [, $host, $path]=$m;
        if (!filter_var($host,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME) || !preg_match('/\.[a-z]{2,63}$/D',$host) || preg_match('/\.(?:local|localhost|internal|test|invalid)$/D',$host)) throw new Problem('Нужно публичное доменное имя площадки.',503);
        if (isset($seen[$host.$path])) throw new Problem('Раздел площадки указан дважды.',503);
        $seen[$host.$path]=true;
        $name=word($entry['name']??'',80,'Название площадки');
        $key='xf_'.substr(hash('sha256',$host.$path),0,24);
        $sources[$key]=['name'=>$name,'host'=>$host,'path'=>$path];
    }
    return $cache[$file]=$sources;
}

function marketSubscribe(PDO $db,array $user,string $key,bool $enable): void {
    choice($key,marketSources());
    atomic($db,function() use($db,$user,$key,$enable) {
        $u=organizationUser($db,$user);
        $scope=[$u['organization_id'],$u['id'],$key];
        if (!$enable) {
            query($db,'DELETE FROM market_subscriptions WHERE organization_id=? AND user_id=? AND source_key=?',$scope);
            query($db,'UPDATE market_digest_settings SET next_at=0 WHERE organization_id=? AND user_id=? AND NOT EXISTS(SELECT 1 FROM market_notifications n WHERE n.organization_id=market_digest_settings.organization_id AND n.user_id=market_digest_settings.user_id AND n.delivered_at=0)',array_slice($scope,0,2));
            return;
        }
        $last=(int)$db->query('SELECT COALESCE(MAX(id),0) FROM market_events')->fetchColumn();
        query($db,'INSERT INTO market_subscriptions(organization_id,user_id,source_key,read_event) VALUES(?,?,?,?) ON CONFLICT DO NOTHING',[...$scope,$last]);
        query($db,'INSERT INTO market_polls(source_key,remote_id) VALUES(?,0) ON CONFLICT DO NOTHING',[$key]);
    });
}

const MARKET_DISPLAY_TITLE = "CASE WHEN f.topic_id IS NOT NULL THEN COALESCE(t.thread_title,t.title) ELSE t.title END";

function marketTopicFor(PDO $db,array $member,int $id): array {
    $topic=entity($db,'SELECT t.*,'.MARKET_DISPLAY_TITLE.' AS display_title FROM market_topics t JOIN market_subscriptions s ON s.source_key=t.source_key LEFT JOIN market_follows f ON f.topic_id=t.id AND f.organization_id=s.organization_id AND f.user_id=s.user_id WHERE s.organization_id=? AND s.user_id=? AND t.id=?',[$member['organization_id'],$member['id'],$id]);
    if (!isset(marketSources()[$topic['source_key']])) throw new Problem('Площадка отключена.',404);
    return $topic;
}

function marketFollow(PDO $db,array $user,int $id,bool $enable): void {
    atomic($db,function() use($db,$user,$id,$enable) {
        $u=organizationUser($db,$user);
        $t=marketTopicFor($db,$u,$id);
        if (!$enable) {
            query($db,'DELETE FROM market_follows WHERE organization_id=? AND user_id=? AND topic_id=?',[$u['organization_id'],$u['id'],$id]);
            return;
        }
        if (!query($db,'SELECT 1 FROM market_follows WHERE topic_id=?',[$id])->fetchColumn()) {
            query($db,'DELETE FROM market_post_state WHERE topic_id=?',[$id]);
            query($db,'UPDATE market_topics SET thread_title=NULL WHERE id=?',[$id]);
            query($db,"UPDATE market_polls SET snapshot='',next_at=0,lease='',lease_until=0,last_ok=0,last_error='' WHERE source_key=? AND remote_id=?",[$t['source_key'],$t['remote_id']]);
        }
        $cursor=(int)$db->query('SELECT COALESCE(MAX(id),0) FROM market_events')->fetchColumn();
        query($db,'INSERT INTO market_follows(organization_id,user_id,source_key,topic_id,after_event) VALUES(?,?,?,?,?) ON CONFLICT DO NOTHING',[$u['organization_id'],$u['id'],$t['source_key'],$id,$cursor]);
        query($db,'INSERT INTO market_polls(source_key,remote_id) VALUES(?,?) ON CONFLICT DO NOTHING',[$t['source_key'],$t['remote_id']]);
    });
}

// Detailed observations belong in the inbox of people following that topic.
const MARKET_EVENT_VISIBLE = "(e.stream='feed' OR (e.stream='summary' AND (f.topic_id IS NULL OR e.id<=f.after_event)) OR (e.stream='thread' AND f.topic_id IS NOT NULL AND e.id>f.after_event))";

function marketRead(PDO $db,array $user,int $event): void {
    atomic($db,function() use($db,$user,$event) {
        $u=organizationUser($db,$user);
        $e=entity($db,'SELECT e.id,t.source_key FROM market_events e JOIN market_topics t ON t.id=e.topic_id JOIN market_subscriptions s ON s.source_key=t.source_key LEFT JOIN market_follows f ON f.topic_id=t.id AND f.user_id=s.user_id AND f.organization_id=s.organization_id WHERE s.organization_id=? AND s.user_id=? AND e.id=? AND '.MARKET_EVENT_VISIBLE,[$u['organization_id'],$u['id'],$event]);
        if (!isset(marketSources()[$e['source_key']])) throw new Problem('Площадка отключена.',404);
        query($db,'UPDATE market_subscriptions SET read_event=? WHERE organization_id=? AND user_id=? AND source_key=? AND read_event<?',[$event,$u['organization_id'],$u['id'],$e['source_key'],$event]);
    });
}

function marketTask(PDO $db,array $user,int $topic,int $project,string $key): int {
    return atomic($db,function() use($db,$user,$topic,$project,$key) {
        $u=organizationUser($db,$user);
        $t=marketTopicFor($db,$u,$topic);
        requireProjectRight($db,$u,$project,'manage');
        $existing=query($db,'SELECT task_id FROM market_task_links WHERE project_id=? AND topic_id=?',[$project,$topic])->fetchColumn();
        if ($existing!==false) return (int)$existing;
        preg_match('/^.{1,180}/us',$t['display_title'],$m);
        $id=createTask($db,$u,$key,$project,['title'=>$m[0],'result_customer'=>$u['name']??'Команда проекта','acceptance_criteria'=>'Оценить условия заказа и зафиксировать решение. Источник: '.$t['url']]);
        query($db,'INSERT INTO market_task_links(project_id,topic_id,task_id) VALUES(?,?,?)',[$project,$topic,$id]);
        return $id;
    });
}

function marketPage(PDO $db,array $user,array $input): array {
    $u=organizationUser($db,$user);
    $args=[$u['organization_id'],$u['id']];
    $sources=marketSources();
    $marks=implode(',',array_fill(0,count($sources),'?'));
    $args=[...$args,...array_keys($sources)];
    $subscriptions=[];
    foreach(query($db,'SELECT s.*,p.last_ok,p.last_error,p.next_at FROM market_subscriptions s LEFT JOIN market_polls p ON p.source_key=s.source_key AND p.remote_id=0 WHERE s.organization_id=? AND s.user_id=? AND s.source_key IN ('.$marks.')',$args) as $s) $subscriptions[$s['source_key']]=$s;
    $source=choice($input['source']??'',[''=>'Все']+$sources);
    $term=word($input['q']??'',100,'Поиск',false);
    $watch=choice($input['followed']??'0',['0'=>'Все','1'=>'Отслеживаемые'])==='1';
    $unread=choice($input['unread']??'0',['0'=>'Все','1'=>'Непрочитанные'])==='1';
    $where="s.organization_id=? AND s.user_id=? AND s.source_key IN ($marks)";
    if ($source!=='') { $where.=' AND s.source_key=?'; $args[]=$source; }
    if ($term!=='') { $where.=' AND '.planningSearchSql($db,[MARKET_DISPLAY_TITLE]); $args[]=planningLike($term); }
    if ($watch) $where.=' AND f.topic_id IS NOT NULL';
    $base=' FROM market_topics t JOIN market_subscriptions s ON s.source_key=t.source_key LEFT JOIN market_follows f ON f.topic_id=t.id AND f.organization_id=s.organization_id AND f.user_id=s.user_id';
    $topicId=optionalId($input['topic']??'');
    if ($topicId!==null) { marketTopicFor($db,$u,$topicId); $where.=' AND t.id=?'; $args[]=$topicId; }
    $before=optionalId($input['before']??'');
    $eventArgs=$args;
    $cond=$where.' AND '.MARKET_EVENT_VISIBLE.($unread?' AND e.id>s.read_event':'');
    if ($before!==null) { $cond.=' AND e.id<?'; $eventArgs[]=$before; }
    $events=query($db,'SELECT e.*,ep.post_id,'.MARKET_DISPLAY_TITLE.' AS title,t.url,t.source_key,s.read_event '.$base.' JOIN market_events e ON e.topic_id=t.id LEFT JOIN market_event_posts ep ON ep.event_id=e.id WHERE '.$cond.' ORDER BY e.id DESC LIMIT 31',$eventArgs)->fetchAll();
    $next=count($events)>30?(int)$events[29]['id']:null;
    $topicBefore=optionalId($input['topics_before']??'');
    $topicArgs=$args;
    if ($topicBefore!==null) { $where.=' AND t.id<?'; $topicArgs[]=$topicBefore; }
    $topics=query($db,'SELECT t.*,'.MARKET_DISPLAY_TITLE.' AS display_title,f.topic_id followed,p.last_ok thread_ok,p.last_error thread_error '.$base.' LEFT JOIN market_polls p ON p.source_key=t.source_key AND p.remote_id=t.remote_id WHERE '.$where.' ORDER BY t.id DESC LIMIT 31',$topicArgs)->fetchAll();
    [$manage,$ma]=projectRightScope($db,$u,'manage');
    $projects=query($db,"SELECT p.id,p.title FROM projects p WHERE ($manage) ORDER BY p.title,p.id",$ma)->fetchAll();
    $aiMarketProjects=[];if(aiEnabled()){try{$cfg=aiConfig();if(in_array('market_context',aiPolicy($db,(int)$u['organization_id'],$cfg)['data'],true))$aiMarketProjects=array_intersect_key(rightProjects($db,$u,'work'),$cfg['projects']);}catch(Problem){}}
    $excerptPermissions=array_column(query($db,'SELECT topic_id,project_id FROM market_excerpt_permissions WHERE organization_id=? AND user_id=?',[$u['organization_id'],$u['id']])->fetchAll(),'project_id','topic_id');
    return ['aiMarketProjects'=>$aiMarketProjects,'excerptPermissions'=>$excerptPermissions]+marketNotificationPage($db,$u,$input)+['marketSources'=>$sources,'subscriptions'=>$subscriptions,'events'=>array_slice($events,0,30),'topics'=>array_slice($topics,0,30),'marketProjects'=>$projects,'nextEvent'=>$next,'nextTopic'=>count($topics)>30?(int)$topics[29]['id']:null,'marketFilter'=>['topic'=>$topicId,'q'=>$term,'source'=>$source,'followed'=>$watch?'1':'0','unread'=>$unread?'1':'0']];
}

// Network work runs outside the DB lock. Expired or superseded results cannot overwrite a newer observation.
const MARKET_ACTIVE_POLL = "((p.remote_id=0 AND EXISTS(SELECT 1 FROM market_subscriptions s JOIN users u ON u.id=s.user_id AND u.enabled=1 WHERE s.source_key=p.source_key)) OR (p.remote_id<>0 AND EXISTS(SELECT 1 FROM market_follows f JOIN users u ON u.id=f.user_id AND u.enabled=1 WHERE f.topic_id=t.id)))";

function marketClaim(PDO $db,int $now): ?array {
    return atomic($db,function() use($db,$now) {
        marketExcerptPurge($db,$now);
        $sources=marketSources();
        $marks=implode(',',array_fill(0,count($sources),'?'));
        $row=query($db,"SELECT p.*,t.url FROM market_polls p LEFT JOIN market_topics t ON t.source_key=p.source_key AND t.remote_id=p.remote_id
          WHERE p.source_key IN ($marks) AND p.next_at<=? AND p.lease_until<=? AND NOT EXISTS(SELECT 1 FROM market_polls active WHERE active.source_key=p.source_key AND active.lease_until>?) AND NOT EXISTS(SELECT 1 FROM market_polls hold WHERE hold.source_key=p.source_key AND hold.remote_id=0 AND hold.last_error IN ('HTTP 403','HTTP 429','HTTP 503') AND hold.next_at>?) AND ".MARKET_ACTIVE_POLL."
          ORDER BY p.next_at,p.remote_id,p.source_key LIMIT 1",[...array_keys($sources),$now,$now,$now,$now])->fetch();
        if (!$row) return null;
        $key=$row['source_key']; $id=(int)$row['remote_id']; $source=$sources[$key];
        $token=bin2hex(random_bytes(16));
        query($db,'UPDATE market_polls SET lease=?,lease_until=? WHERE source_key=? AND remote_id=?',[$token,$now+300,$key,$id]);
        return ['source'=>$key,'host'=>$source['host'],'feed_path'=>$source['path'].'index.rss','remote'=>$id,'lease'=>$token,'url'=>$id?$row['url']:'https://'.$source['host'].$source['path'].'index.rss','etag'=>$row['etag'],'modified'=>$row['modified'],'middle'=>(int)(json_decode($row['snapshot'],true)['middle']??2)];
    });
}

function marketEvent(PDO $db,int $id,string $kind,string $detail,int $now,string $stream='feed',?int $post=null,string $text=''): void {
    $event=insertId($db,'INSERT INTO market_events(topic_id,kind,detail,observed_at,stream) VALUES(?,?,?,?,?)',[$id,$kind,$detail,$now,$stream]);
    if($post!==null)query($db,'INSERT INTO market_event_posts(event_id,post_id) VALUES(?,?)',[$event,$post]);
    marketQueueNotification($db,$event,$id,$stream,$now,$text);
}

function marketDigest(mixed $value): string {
    if (!is_string($value)||!preg_match('/\A[a-f0-9]{64}\z/',$value)) throw new Problem('Некорректный отпечаток наблюдения.');
    return $value;
}

function marketFeed(PDO $db,string $key,array $items,int $now): void {
    if (!array_is_list($items)||count($items)>100) throw new Problem('Некорректный список RSS.');
    foreach ($items as $item) {
        $remote=numberId($item['id']??0);
        $title=word($item['title']??'',400,'Заголовок');
        $url=$item['url']??'';
        $host=preg_quote(marketSources()[$key]['host'],'~');
        if (!is_string($url)||strlen($url)>1500||!preg_match('~\Ahttps://'.$host.'/threads/(?:[A-Za-z0-9_%.-]+\.)?'.$remote.'/\z~D',$url)) throw new Problem('Некорректная ссылка на тему.');
        $hash=marketDigest($item['hash']??null);
        $text=word($item['text']??'',500,'Текст для поиска',false);
        $replies=$item['replies']??null; $published=$item['published']??null;
        if (!is_int($replies)||$replies<0||!is_int($published)||$published<0) throw new Problem('Некорректные данные RSS.');
        $old=query($db,'SELECT * FROM market_topics WHERE source_key=? AND remote_id=?',[$key,$remote])->fetch();
        if (!$old) {
            $id=insertId($db,'INSERT INTO market_topics(source_key,remote_id,url,title,feed_hash,replies,published_at,changed_at) VALUES(?,?,?,?,?,?,?,?)',[$key,$remote,$url,$title,$hash,$replies,$published,$now]);
            marketEvent($db,$id,'new','Впервые получена из RSS',$now,'feed',null,$text);
            continue;
        }
        $id=(int)$old['id'];
        if ($old['title']===$title && $old['feed_hash']===$hash && (int)$old['replies']===$replies && $old['url']===$url) continue;
        $watch=query($db,"SELECT 1 FROM market_polls p WHERE p.source_key=? AND p.remote_id=? AND p.snapshot<>'' AND p.last_error='' AND EXISTS(SELECT 1 FROM market_follows WHERE topic_id=?)",[$key,$remote,$id])->fetchColumn();
        $stream=$watch?'summary':'feed';
        query($db,'UPDATE market_topics SET title=?,url=?,feed_hash=?,replies=?,changed_at=? WHERE id=?',[$title,$url,$hash,$replies,$now,$id]);
        if ($old['title']!==$title || $old['feed_hash']!==$hash) marketEvent($db,$id,'edit','Изменился заголовок или текст в RSS',$now,$stream,null,$text);
        if ((int)$old['replies']!==$replies) marketEvent($db,$id,'replies','Число ответов: '.$old['replies'].' → '.$replies,$now,$stream,null,$text);
    }
}

function marketThread(PDO $db,array $poll,array $body,int $now): string {
    $postMap=$body['posts']??null;
    if (!is_array($postMap)||!$postMap||count($postMap)>200) throw new Problem('Нет сообщений для наблюдения.');
    $texts=$body['texts']??[];
    if(!is_array($texts)||count($texts)>200)throw new Problem('Некорректный текст наблюдения.');
    $posts=[];
    foreach ($postMap as $post=>$hash) $posts[numberId($post)]=marketDigest($hash);
    $last=numberId($body['last']??1);
    $sample=(int)($body['sample']??0);
    if ($sample<0 || ($sample && ($sample<2 || $sample>=$last))) throw new Problem('Некорректная страница темы.');
    $current=['title'=>word($body['title']??'',400,'Заголовок темы'),'highest'=>max(array_keys($posts)),'middle'=>$sample && $sample+1<$last?$sample+1:2];
    $t=entity($db,'SELECT id FROM market_topics WHERE source_key=? AND remote_id=?',[$poll['source_key'],$poll['remote_id']]);
    $id=(int)$t['id'];
    $old=$poll['snapshot']===''?null:json_decode($poll['snapshot'],true,16,JSON_THROW_ON_ERROR);
    $marks=implode(',',array_fill(0,count($posts),'?'));
    $known=query($db,"SELECT post_id,digest FROM market_post_state WHERE topic_id=? AND post_id IN ($marks)",[$id,...array_keys($posts)])->fetchAll(PDO::FETCH_KEY_PAIR);
    if (!$old || $old['title']!==$current['title']) query($db,'UPDATE market_topics SET thread_title=? WHERE id=?',[$current['title'],$id]);
    marketExcerptCapture($db,$id,$posts,$texts,$now,isset($poll['lease_until'])?min($now,(int)$poll['lease_until']-300):$now);
    foreach ($posts as $post=>$digest) {
        if (($known[$post]??null)===$digest) continue;
        if ($old && isset($known[$post])) marketEvent($db,$id,'post','Отредактировано сообщение #'.$post,$now,'thread',$post,word($texts[$post]??'',500,'Текст сообщения',false));
        query($db,'INSERT INTO market_post_state(topic_id,post_id,digest) VALUES(?,?,?) ON CONFLICT(topic_id,post_id) DO UPDATE SET digest=excluded.digest',[$id,$post,$digest]);
    }
    if ($old) {
        if ($old['title']!==$current['title']) marketEvent($db,$id,'edit','Новый заголовок или префикс: '.$current['title'],$now,'thread');
        if ($current['highest']>$old['highest']) {
            $newPosts=array_keys($posts);sort($newPosts,SORT_NUMERIC);
            foreach($newPosts as $post) if($post>$old['highest']) marketEvent($db,$id,'replies','Новый ответ в теме, сообщение #'.$post,$now,'thread',$post,word($texts[$post]??'',500,'Текст сообщения',false));
        }
        $current['highest']=max($current['highest'],$old['highest']);
    }
    return json_encode($current,JSON_THROW_ON_ERROR);
}

function marketFinish(PDO $db,array $r,int $now): string {
    $key=$r['source']??null;
    if (!is_string($key) || !isset(marketSources()[$key])) return 'superseded';
    $id=$r['remote']??null;
    if (!is_int($id)||$id<0 || !is_string($r['lease']??null)||!preg_match('/\A[a-f0-9]{32}\z/',$r['lease'])) throw new Problem('Некорректное задание.');
    return atomic($db,function() use($db,$r,$key,$id,$now) {
        $row=query($db,'SELECT * FROM market_polls WHERE source_key=? AND remote_id=? AND lease=? AND lease_until>?',[$key,$id,$r['lease'],$now])->fetch();
        if (!$row) return 'superseded';
        $status=choice($r['status']??null,['ok'=>'','same'=>'','error'=>'']);
        if ($status==='same' && ($id!==0 || ($row['etag']==='' && $row['modified']===''))) throw new Problem('Ответ без изменений не подтверждён условным RSS-запросом.');
        if ($status==='error') {
            $n=min(8,(int)$row['failures']+1);
            $delay=max(min(86400,900*(2**($n-1))),min(max(0,253402300799-$now),max(0,(int)($r['retry']??0))));
            query($db,"UPDATE market_polls SET failures=?,last_error=?,next_at=?,lease='',lease_until=0 WHERE source_key=? AND remote_id=?",[$n,word($r['error']??'',180,'Ошибка'),$now+$delay,$key,$id]);
            if (($r['site_pause']??false)===true) {
                query($db,'UPDATE market_polls SET next_at=? WHERE source_key=? AND next_at<?',[$now+$delay,$key,$now+$delay]);
                query($db,'UPDATE market_polls SET last_error=? WHERE source_key=? AND remote_id=0',[$r['error'],$key]);
            }
            return 'error';
        }
        $snapshot=$row['snapshot'];
        if ($status==='ok') {
            if ($id===0) marketFeed($db,$key,$r['items']??[],$now);
            else $snapshot=marketThread($db,$row,$r,$now);
        }
        query($db,"UPDATE market_polls SET last_ok=?,next_at=?,etag=?,modified=?,snapshot=?,failures=0,last_error='',lease='',lease_until=0 WHERE source_key=? AND remote_id=?",[$now,$now+900,$status==='same'?$row['etag']:word($r['etag']??'',220,'ETag',false),$status==='same'?$row['modified']:word($r['modified']??'',120,'Last-Modified',false),$snapshot,$key,$id]);
        return $status;
    });
}

// Installation operator only (CLI); report active jobs, not abandoned subscriptions.
function marketStatus(PDO $db,int $now): array {
    return atomic($db,function()use($db,$now){
        $sources=marketSources();$keys=array_keys($sources);$marks=implode(',',array_fill(0,count($keys),'?'));
        $report=[];foreach($sources as $key=>$site)$report[$key]=['name'=>$site['name'],'active'=>0,'due'=>0,'ready'=>0,'leased'=>0,'paused'=>0,'scheduled'=>0,'errors'=>0,'oldest_due_seconds'=>0,'oldest_success_age_seconds'=>null,'never_checked'=>0,'last_error'=>null,'retry_at'=>null,'feed_last_ok'=>null,'max_detection_delay_seconds'=>null,'error_jobs'=>[],'blocked_by_source_lease'=>0];
        $rows=query($db,"SELECT p.*,t.url FROM market_polls p LEFT JOIN market_topics t ON t.source_key=p.source_key AND t.remote_id=p.remote_id WHERE p.source_key IN ($marks) AND ".MARKET_ACTIVE_POLL." ORDER BY p.source_key,p.remote_id",$keys)->fetchAll();
        $holds=[];$leases=[];
        foreach($rows as $r){$k=$r['source_key'];if((int)$r['lease_until']>$now)$leases[$k]=true;if((int)$r['remote_id']===0&&in_array($r['last_error'],['HTTP 403','HTTP 429','HTTP 503'],true)&&(int)$r['next_at']>$now)$holds[$k]=(int)$r['next_at'];}
        foreach($rows as $r){$key=$r['source_key'];$d=&$report[$key];$d['active']++;$due=(int)$r['next_at']<=$now;$leased=(int)$r['lease_until']>$now;$paused=isset($holds[$key]);
            if($due){$d['due']++;if((int)$r['next_at']>0)$d['oldest_due_seconds']=max($d['oldest_due_seconds'],$now-(int)$r['next_at']);}
            if($leased)$d['leased']++;elseif($paused)$d['paused']++;elseif($due&&!isset($leases[$key]))$d['ready']++;elseif(!$due)$d['scheduled']++;else $d['blocked_by_source_lease']++;
            if((int)$r['last_ok']>0)$d['oldest_success_age_seconds']=max($d['oldest_success_age_seconds']??0,max(0,$now-(int)$r['last_ok']));else $d['never_checked']++;
            if($r['last_error']!==''){$d['errors']++;$d['last_error']=$r['last_error'];$d['retry_at']=max($d['retry_at']??0,(int)$r['next_at']);if(count($d['error_jobs'])<100)$d['error_jobs'][]=['remote_id'=>(int)$r['remote_id'],'error'=>$r['last_error'],'failures'=>(int)$r['failures'],'retry_at'=>(int)$r['next_at']];}
            if((int)$r['remote_id']===0)$d['feed_last_ok']=(int)$r['last_ok']?:null;
            unset($d);
        }
        foreach(query($db,"SELECT source_key,MAX(CASE WHEN first_seen.observed_at>t.published_at THEN first_seen.observed_at-t.published_at ELSE 0 END) AS lag FROM market_topics t JOIN market_events first_seen ON first_seen.topic_id=t.id AND first_seen.kind='new' WHERE t.source_key IN ($marks) AND first_seen.observed_at>=? GROUP BY source_key",[...$keys,$now-86400]) as $r)$report[$r['source_key']]['max_detection_delay_seconds']=(int)$r['lag'];
        $pending=(int)$db->query('SELECT COUNT(*) FROM market_notifications n JOIN users u ON u.id=n.user_id AND u.enabled=1 WHERE n.delivered_at=0')->fetchColumn();
        return ['at'=>$now,'sources'=>$report,'pending_digest_events'=>$pending];
    });
}
