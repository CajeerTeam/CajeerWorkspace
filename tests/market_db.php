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
    mkCheck(marketFinish($db,$job+$feed,$n)==='ok'&&marketFinish($db,$job+$feed,$n)==='superseded','atomic observation');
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
    marketFinish($db,$feedJob+['status'=>'ok','items'=>[$item]],$n+1801);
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
    mkPersonal($db,$d,$o);mkMarket($db,$d,$o,$project);mkAdditionalSource($db,$o,$tmp);
    echo "OK · $checks market and combined profile checks\n";
} finally {
    $db=null;
    foreach(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($tmp,\FilesystemIterator::SKIP_DOTS),\RecursiveIteratorIterator::CHILD_FIRST) as $f){if($f->isDir())rmdir($f->getPathname());else unlink($f->getPathname());}
    rmdir($tmp);
}
