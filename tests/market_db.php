<?php
declare(strict_types=1);
namespace Workspace;
use PDO;
require dirname(__DIR__).'/app/bootstrap.php';
require ROOT.'/app/Web.php';

function mkCheck(bool $value,string $why): void {
    if (!$value) throw new \RuntimeException($why);
    ++$GLOBALS['checks'];
}
function mkDenied(callable $fn,int $status): void {
    try { $fn(); } catch(Problem $p) { mkCheck($p->status===$status,'unexpected rejection '.$p->status); return; }
    throw new \RuntimeException('Expected rejection '.$status);
}
function mkPersonal(PDO $db,array $dev,array $owner): void {
    saveWorkModes($db,$dev,['team','developer','freelancer','company'],'developer');
    $home=todayPage($db,$dev,null,true);
    mkCheck($home['selectedModes']===array_keys(WORK_MODES),'all four together');
    mkCheck(!isset($home['todayGroups']['payments'])&&!isset($home['todayGroups']['invoices']),'modes cannot grant commercial data');
    mkCheck(isset($home['todayGroups']['my_prs'],$home['todayGroups']['unassigned'],$home['todayGroups']['project_risks']),'per-profile queues');
    mkCheck(storedWorkModes($db,$owner)===['company'],'individual settings');
    mkDenied(fn()=>saveWorkModes($db,$dev,['team'],'developer'),409);
    mkDenied(fn()=>saveWorkModes($db,$dev,[],'developer'),422);
    $_SESSION['mfa_at']=0;
    mkDenied(fn()=>personalWorkspace($db,$dev,'Studio'),403);
    $_SESSION['mfa_at']=time();
    $own=personalWorkspace($db,$dev,'Studio');
    mkCheck($own!==(int)$dev['organization_id']&&personalWorkspace($db,$dev,'Studio')===$own,'independent workspace, replay');
    $member=organizationUser($db,$dev,$own);
    mkCheck($member['role']==='owner'&&organizationUser($db,$dev)['role']==='developer','isolated ownership');
    mkCheck(storedWorkModes($db,$member)===['company'],'per-organization settings');
}
function mkMarket(PDO $db,array $dev,array $owner,int $project): void {
    $n=2000000000;
    marketSubscribe($db,$dev,'spigot',true);
    $job=marketClaim($db,$n);
    mkCheck($job['source']==='spigot'&&$job['remote']===0&&marketClaim($db,$n)===null,'single feed lease');
    $item=['id'=>17,'url'=>'https://spigotmc.ru/threads/task.17/','title'=>'Заказ PHP','hash'=>hash('sha256','body'),'replies'=>0,'published'=>$n-900];
    $feed=['status'=>'ok','items'=>[$item],'etag'=>'"a"'];
    mkCheck(marketFinish($db,array_replace($job,$feed),$n)==='ok'&&marketFinish($db,array_replace($job,$feed),$n)==='superseded','atomic observation');
    $page=marketPage($db,$dev,['q'=>'заказ']);
    $id=(int)$page['topics'][0]['id'];
    mkCheck(count($page['events'])===1&&$page['events'][0]['kind']==='new','new topic and Unicode search');
    mkCheck(!marketPage($db,$owner,[])['topics'],'subscription private');
    mkDenied(fn()=>marketFollow($db,$owner,$id,true),404);
    marketSubscribe($db,$owner,'spigot',true);
    mkDenied(fn()=>marketTask($db,$dev,$id,$project,bin2hex(random_bytes(16))),403);
    $task=marketTask($db,$owner,$id,$project,bin2hex(random_bytes(16)));
    mkCheck($task===marketTask($db,$owner,$id,$project,bin2hex(random_bytes(16))),'one task per project and topic');
    marketFollow($db,$dev,$id,true);
    $job=marketClaim($db,$n+1);
    mkCheck($job['remote']===17,'follow polls thread');
    mkDenied(fn()=>marketFinish($db,$job+['status'=>'same'],$n+1),422);
    $first=['status'=>'ok','title'=>'Открыт · PHP','posts'=>[101=>hash('sha256','v1')]];
    marketFinish($db,$job+$first,$n+1);
    $feedJob=marketClaim($db,$n+901);
    mkCheck($feedJob['remote']===0&&$feedJob['etag']==='"a"','conditional feed uses stored response ETag');
    mkCheck(marketClaim($db,$n+901)===null,'one active lease per source across feed and followed topics');
    marketFinish($db,$feedJob+['status'=>'same'],$n+901);
    $again=marketClaim($db,$n+901);
    $first['title']='Закрыт · PHP';
    $first['posts']=[101=>hash('sha256','v2'),102=>hash('sha256','reply')];
    marketFinish($db,$again+$first,$n+901);
    $events=marketPage($db,$dev,['followed'=>'1','unread'=>'1'])['events'];
    mkCheck(array_column($events,'kind')===['replies','edit','post','new'],'edit and reply are distinct');
    mkCheck(count(marketPage($db,$dev,['q'=>'закрыт'])['topics'])===1 && marketTopicFor($db,$dev,$id)['display_title']==='Закрыт · PHP','latest followed title remains usable outside the feed');
    mkCheck(!marketPage($db,$owner,['q'=>'закрыт'])['topics'],'unfollowed topic uses the public feed title');
    mkCheck(!marketPage($db,$owner,['unread'=>'1'])['events'],'non-follower cannot see tracked post observations');
    mkDenied(fn()=>marketRead($db,$owner,(int)$events[0]['id']),404);
    marketRead($db,$dev,(int)$events[0]['id']);
    mkCheck(!marketPage($db,$dev,['unread'=>'1'])['events'],'read cursor');
    $feedJob=marketClaim($db,$n+1801);
    $item['hash']=hash('sha256','changed');$item['replies']=1;
    marketFinish($db,array_replace($feedJob,['status'=>'ok','items'=>[$item],'etag'=>'','modified'=>'']),$n+1801);
    mkCheck(query($db,"SELECT etag FROM market_polls WHERE source_key='spigot' AND remote_id=0")->fetchColumn()==='', 'response without validators clears prior ETag');
    mkCheck(count(marketPage($db,$owner,['unread'=>'1'])['events'])===2,'RSS changes reach non-followers');
    mkCheck(!marketPage($db,$dev,['unread'=>'1'])['events'],'no repeated RSS signals for follower');
    $again=marketClaim($db,$n+1801);
    marketFinish($db,$again+['status'=>'error','error'=>'HTTP 429','retry'=>3600,'site_pause'=>true],$n+1801);
    mkCheck(marketClaim($db,$n+2800)===null&&count(marketPage($db,$dev,[])['topics'])===1,'rate limit preserves last successful records');
    $newOrg=personalWorkspace($db,$dev,'Studio');
    mkCheck(!marketPage($db,organizationUser($db,$dev,$newOrg),[])['topics'],'tenant isolation');
    marketSubscribe($db,$dev,'spigot',false);
    mkCheck(!marketPage($db,$dev,[])['events']&&!query($db,'SELECT 1 FROM market_follows WHERE user_id=?',[$dev['id']])->fetchColumn(),'unsubscribe removes private follows');
}
function mkNotifications(PDO $db,array $dev,array $owner): void {
    // Use the independent Black-Minecraft section; previous scenario retains Spigot backoff.
    $now=(new \DateTimeImmutable('2034-01-01 22:00:00 UTC'))->getTimestamp();
    marketSubscribe($db,$dev,'black',true);marketSubscribe($db,$owner,'black',true);
    $php=['name'=>'PHP','keywords'=>'PHP, плагин','work_type'=>'development','source_key'=>'black'];
    marketSaveQuery($db,$dev,$php);marketSaveQuery($db,$dev,$php);
    marketSaveQuery($db,$dev,['name'=>'Все разработки','keywords'=>'','work_type'=>'development','source_key'=>'black']);
    marketSaveQuery($db,$owner,['name'=>'Дизайн','keywords'=>'','work_type'=>'design','source_key'=>'black']);
    marketSaveDigest($db,$dev,['interval_minutes'=>'15','timezone'=>'UTC','quiet_start'=>'22:00','quiet_end'=>'07:00','include_followed'=>'1'],$now);
    marketSaveDigest($db,$owner,['interval_minutes'=>'15','timezone'=>'UTC','quiet_start'=>'','quiet_end'=>''],$now);
    $rule=marketPage($db,$dev,[])['marketQueries'][0];
    mkDenied(fn()=>marketSaveQuery($db,$owner,array_replace($php,['id'=>$rule['id']])),404);
    marketDeleteQuery($db,$owner,(int)$rule['id']);
    mkCheck(count(marketPage($db,$dev,[])['marketQueries'])===2,'private query CRUD and replay');
    // Directly claim this source by scheduling all older Spigot work in the future.
    query($db,"UPDATE market_polls SET next_at=? WHERE source_key='spigot'",[$now+86400]);
    $job=marketClaim($db,$now);mkCheck($job['source']==='black'&&$job['remote']===0,'new feed claim');
    $item=['id'=>91,'url'=>'https://black-minecraft.com/threads/job.91/','title'=>'Нужен специалист','text'=>'ПЛАГИН на PHP','hash'=>hash('sha256','body'),'published'=>$now-120,'replies'=>0];
    $design=array_replace($item,['id'=>92,'url'=>'https://black-minecraft.com/threads/job.92/','title'=>'Дизайн','text'=>'Figma','hash'=>hash('sha256','design')]);
    $observation=array_replace($job,['status'=>'ok','items'=>[$item,$design],'etag'=>'"b"']);
    mkCheck(marketFinish($db,$observation,$now)==='ok'&&marketFinish($db,$observation,$now)==='superseded','fenced delivery');
    mkCheck(marketPage($db,$dev,[])['digestPending']===1&&marketPage($db,$owner,[])['digestPending']===1,'distinct personal matches, overlap deduplicated');
    mkCheck(marketDeliverDigests($db,$now+899)['events']===0,'interval not elapsed');
    $delivery=marketDeliverDigests($db,$now+900);mkCheck($delivery['events']===1&&$delivery['quiet_deferred']===1,'one delivered, one quiet');
    $ownerPage=marketPage($db,$owner,[]);mkCheck($ownerPage['digestEvents'][0]['title']==='Дизайн'&&$ownerPage['digestUnread']===1,'personal result');
    mkCheck(marketDeliverDigests($db,$now+900)['events']===0,'repeated digest is idempotent');
    $end=$now+9*3600;mkCheck(marketDeliverDigests($db,$end)['events']===1,'quiet hours release');
    $devPage=marketPage($db,$dev,[]);$event=$devPage['digestEvents'][0];
    mkCheck(count(json_decode($event['matches'],true))===2&&$event['title']==='Нужен специалист','two matching rules, one event');
    mkDenied(fn()=>marketNotificationRead($db,$owner,(int)$event['event_id'],$end),404);
    marketNotificationRead($db,$dev,(int)$event['event_id'],$end);marketNotificationRead($db,$dev,(int)$event['event_id'],$end);
    mkCheck(marketPage($db,$dev,[])['digestUnread']===0,'individual read idempotent');
    $topic=(int)query($db,"SELECT id FROM market_topics WHERE source_key='black' AND remote_id=91")->fetchColumn();
    marketFollow($db,$dev,$topic,true);
    $feed=marketClaim($db,$end); // feed is due before the thread only if it has an earlier next_at
    if($feed['remote']===0){marketFinish($db,$feed+['status'=>'same'],$end);$feed=marketClaim($db,$end);}
    mkCheck($feed['remote']===91,'thread claim');
    marketFinish($db,$feed+['status'=>'ok','title'=>'Нужен специалист','posts'=>[101=>hash('sha256','original')]],$end);
    $job=marketClaim($db,$end+900);if($job['remote']===0){marketFinish($db,$job+['status'=>'same'],$end+900);$job=marketClaim($db,$end+900);}
    marketFinish($db,$job+['status'=>'ok','title'=>'Нужен специалист','posts'=>[101=>hash('sha256','edited'),102=>hash('sha256','reply')]],$end+900);
    mkCheck(marketPage($db,$dev,[])['digestPending']===2&&marketPage($db,$owner,[])['digestPending']===0,'followed messages private');
    marketDeliverDigests($db,$end+1800);$page=marketPage($db,$dev,[]);
    mkCheck(marketEventUrl($page['digestEvents'][0])==='https://black-minecraft.com/posts/102/'&&marketEventUrl($page['digestEvents'][1])==='https://black-minecraft.com/posts/101/','exact new and edited post links');
    marketFollow($db,$dev,$topic,false);mkCheck(count(marketPage($db,$dev,[])['digestEvents'])===1,'unfollow hides thread notifications');
    $job=marketClaim($db,$end+1800);mkCheck($job['source']==='black'&&$job['remote']===0,'feed due');
    marketFinish($db,$job+['status'=>'error','error'=>'HTTP 429','retry'=>3600,'site_pause'=>true],$end+1800);
    $stats=marketStatus($db,$end+1801)['sources']['black'];mkCheck($stats['errors']===1&&$stats['paused']===1&&$stats['ready']===0&&$stats['retry_at']===$end+5400,'operator reports backoff');
    mkCheck(marketClaim($db,$end+5399)===null,'no early retry');
    $job=marketClaim($db,$end+5400);mkCheck($job['source']==='black','retry allowed at deadline');
    marketFinish($db,$job+['status'=>'same'],$end+5400);
    marketSubscribe($db,$dev,'black',false);mkCheck(!marketPage($db,$dev,[])['digestEvents'],'unsubscribe removes notifications');
    marketSubscribe($db,$owner,'black',false);
}
function mkAdditionalSource(PDO $db,array $owner,string $tmp): void {
    $url='https://jobs.example.org/forums/jobs.25/';
    $config=$tmp.'/forums.json';
    file_put_contents($config,json_encode([['name'=>'Jobs board','forum'=>$url]],JSON_THROW_ON_ERROR));
    putenv('WORKSPACE_MARKET_SOURCES='.$config);
    $key='xf_'.substr(hash('sha256','jobs.example.org/forums/jobs.25/'),0,24);
    $page=marketPage($db,$owner,[]);
    mkCheck(isset($page['marketSources'][$key]),'operator-provided section is offered');
    marketSubscribe($db,$owner,$key,true);
    $job=marketClaim($db,1000);
    mkCheck($job['source']===$key&&$job['url']===$url.'index.rss'&&$job['host']==='jobs.example.org','trusted read endpoint');
    $item=['id'=>19,'url'=>'https://jobs.example.org/threads/19/','title'=>'Extra section','hash'=>hash('sha256','x'),'published'=>800,'replies'=>0];
    marketFinish($db,$job+['status'=>'ok','items'=>[$item]],1001);
    $extra=marketPage($db,$owner,['source'=>$key]);
    mkCheck(count($extra['topics'])===1,'additional section imports a task lead');
    $id=(int)$extra['topics'][0]['id'];
    putenv('WORKSPACE_MARKET_SOURCES');
    mkCheck(!isset(marketPage($db,$owner,[])['subscriptions'][$key])&&marketClaim($db,3000)===null,'disabled endpoint is not scheduled');
    mkDenied(fn()=>marketFollow($db,$owner,$id,true),404);
    $bad=$tmp.'/bad-forums.json';
    file_put_contents($bad,'[{"name":"Local","forum":"https://127.0.0.1/forums/private.25/"}]');
    putenv('WORKSPACE_MARKET_SOURCES='.$bad);
    mkDenied(fn()=>marketSources(),503);
    putenv('WORKSPACE_MARKET_SOURCES');
}
$checks=0;
$tmp=sys_get_temp_dir().'/cw-markets-'.bin2hex(random_bytes(8));mkdir($tmp,0700);
putenv('WORKSPACE_DATA='.$tmp);putenv('WORKSPACE_DB=sqlite');
try {
    $db=database(true);addUser($db,'owner@example.test','Owner','owner','sample-password-only',true);addUser($db,'dev@example.test','Dev','developer','sample-password-only');
    $o=organizationUser($db,['id'=>1,'name'=>'Owner']);$d=organizationUser($db,['id'=>2,'name'=>'Dev']);
    $project=createProject($db,$o,bin2hex(random_bytes(16)),['title'=>'Agency','kind'=>'internal']);changeMembership($db,$o,'project',$project,2,true);
    if(in_array('--postgres',$argv,true)){migrateToPostgres($tmp.'/previous.sqlite');$db=postgresConnect();}
    mkPersonal($db,$d,$o);mkMarket($db,$d,$o,$project);mkAdditionalSource($db,$o,$tmp);mkNotifications($db,$d,$o);
    echo "OK · $checks market and combined profile checks\n";
} finally {
    $db=null;
    foreach(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($tmp,\FilesystemIterator::SKIP_DOTS),\RecursiveIteratorIterator::CHILD_FIRST) as $f){if($f->isDir())rmdir($f->getPathname());else unlink($f->getPathname());}
    rmdir($tmp);
}
