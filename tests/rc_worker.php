<?php
declare(strict_types=1);namespace Workspace;
require __DIR__.'/../app/bootstrap.php';
if(PHP_SAPI!=='cli'||getenv('WORKSPACE_RC_DISPOSABLE')!=='1'||getenv('WORKSPACE_DB')!=='sqlite'||!getenv('WORKSPACE_DATA'))throw new \RuntimeException('Disposable SQLite fixture required');
$db=database();
function must(bool $ok,string $why):void{if(!$ok)throw new \RuntimeException($why);}
if(($argv[1]??'')==='claim'){
    $j=ghClaim($db);must($j!==null,'No queued job');echo json_encode($j,JSON_THROW_ON_ERROR)."\n";flush();sleep(120);exit(1);
}
if(($argv[1]??'')==='recover'){
    $old=json_decode(stream_get_contents(STDIN),true,32,JSON_THROW_ON_ERROR);
    must(ghClaim($db)===null,'Concurrent worker must not acquire leased repository');
    // Advance only the disposable job lease instead of sleeping for GH_LEASE.
    query($db,'UPDATE github_jobs SET lease_until=? WHERE id=?',[time()-1,$old['id']]);
    $j=ghClaim($db);must($j!==null&&(int)$j['id']===(int)$old['id']&&$j['claim']!==$old['claim']&&(int)$j['attempts']===(int)$old['attempts']+1,'Lease not reclaimed');
    must(ghFinish($db,$old,['name'=>'wrong/repo'],null)==='superseded','Stale worker accepted');
    must(ghFinish($db,$j,null,null,new GitHubFailure(503))==='retry','Provider failure must retry');
    $repo=entity($db,'SELECT * FROM github_repositories WHERE id=?',[$j['repository_binding']]);
    must($repo['full_name']==='owner/example','Last confirmed repository was overwritten');
    query($db,'UPDATE github_jobs SET available_at=0 WHERE id=?',[$j['id']]);
    $retry=ghClaim($db);must($retry!==null&&(int)$retry['id']===(int)$j['id'],'Retry missing');
    // ghManage queued a task-link job; use actual compatible snapshot if so.
    $snapshot=['state'=>'open','merged'=>false,'head_sha'=>str_repeat('a',40)];
    must(ghFinish($db,$retry,['name'=>'owner/example'],$snapshot)==='done','Retry did not complete');
    must(ghFinish($db,$retry,['name'=>'wrong/repo'],$snapshot)==='superseded','Duplicate completion accepted');
    echo "OK · worker lease, crash, provider 503, retry, fencing\n";exit;
}
throw new \RuntimeException('Unknown command');
