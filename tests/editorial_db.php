<?php
declare(strict_types=1);namespace Workspace;
require dirname(__DIR__).'/app/bootstrap.php';require ROOT.'/app/Web.php';
function rk():string{return bin2hex(random_bytes(16));}
function rc(bool $ok,string $label):void{if(!$ok)throw new \RuntimeException($label);++$GLOBALS['checks'];}
function re(callable $f,int $status):void{try{$f();}catch(Problem $e){rc($e->status===$status,'expected '.$status.' got '.$e->status.': '.$e->getMessage());return;}throw new \RuntimeException('Expected rejection '.$status);}
function ru(int $n):string{return sprintf('00000000-0000-4000-8000-%012d',$n);}
function editorialTestClean(string $dir):void{foreach(new \FilesystemIterator($dir) as $e){if($e->isDir()&&!$e->isLink())editorialTestClean($e->getPathname());else unlink($e->getPathname());}rmdir($dir);}
$dir=sys_get_temp_dir().'/cw-editorial-'.rk();mkdir($dir,0700);putenv('WORKSPACE_DATA='.$dir);putenv('WORKSPACE_DB=sqlite');putenv('WORKSPACE_CONFIG='.$dir.'/connections.json');putenv('WORKSPACE_FORUM_IDENTITIES='.$dir.'/identities.json');putenv('WORKSPACE_EDITORIAL_ORIGIN=https://workspace.example.test');$checks=0;
$config=['book'=>['base_url'=>'https://docs.example.test','installed_version'=>'1.2.0'],'engine'=>['base_url'=>'https://cms.example.test','installed_version'=>'2.1.0','secret_env'=>'WORKSPACE_ENGINE_TOKEN'],'forum'=>['base_url'=>'https://forum.example.test','installed_version'=>'1.6.0']];file_put_contents($dir.'/connections.json',json_encode($config));putenv('WORKSPACE_FORUM_TEST_1=ce_'.str_repeat('1',32));file_put_contents($dir.'/identities.json',json_encode(['forum'=>['1:1'=>['user_id'=>ru(1),'token_env'=>'WORKSPACE_FORUM_TEST_1']]]));
try{
$db=database(true);addUser($db,'owner@example.test','Owner','owner','sample-password-only',true);addUser($db,'one@example.test','One','manager','sample-password-only');addUser($db,'two@example.test','Two','developer','sample-password-only');$u=organizationUser($db,['id'=>1,'name'=>'Owner']);$a=organizationUser($db,['id'=>2]);$b=organizationUser($db,['id'=>3]);$p=createProject($db,$u,rk(),['title'=>'Editorial','kind'=>'client']);$p2=createProject($db,$u,rk(),['title'=>'Other','kind'=>'client']);changeMembership($db,$u,'project',$p,2,true);changeMembership($db,$u,'project',$p,3,true);
$key='handbook/1.0/start';$page=['id'=>str_repeat('a',32),'title'=>'Release guide','section'=>'Guide','order'=>10,'locale'=>'en','updated'=>'2026-11-25T12:00:00+00:00','media'=>[],'body'=>"Release text\n<safe literal>"];
$book=fn($c,$path)=>$path==='/pages'?[$key=>array_diff_key($page,['body'=>true])]:$page;
$bs=bookBind($db,$u,$p,'book','handbook/1.0','Handbook',$book);$ed=bookCapture($db,$u,$p,$bs,rk(),['title'=>'Guide','reviewer_a'=>2,'reviewer_b'=>3,'pages'=>[$key]],$book);$eh=bookEdition($db,$u,$p,$ed)['snapshot_hash'];
$repo=insertId($db,'INSERT INTO github_repositories(project_id,repository_id,installation_id,full_name) VALUES(?,?,?,?)',[$p,40,30,'owner/example']);$evidence='{}';$makeRelease=fn($tag)=>insertId($db,"INSERT INTO project_releases(project_id,repository_binding,repository_generation,tag,commit_sha,changelog,artifact_name,artifact_sha256,required_checks,responsible_id,creator_id,request_key,state,evidence,evidence_hash,verified_at,confirmed_at,confirmed_by,created_at) VALUES(?,?,1,?,?,?,?,?,?,1,1,?,'confirmed',?,?,1,1,1,1)",[$p,$repo,$tag,str_repeat('a',40),'notes','app.zip',str_repeat('b',64),'[\"CI\"]',rk(),$evidence,hash('sha256',$evidence)]);
$rel=$makeRelease('v1.0');$rel2=$makeRelease('v1.1');$rel3=$makeRelease('v1.2');$rel4=$makeRelease('v1.3');
$entry=ru(20);$row=['id'=>$entry,'type'=>'pages','title'=>$page['title'],'slug'=>'guide','locale'=>'en','translation_group'=>'test','status'=>'draft','revision'=>1,'data'=>['body'=>$page['body']]];$history=[1=>$row];$ew=0;$lostEngine=false;
$engine=function($c,$method,$path,$body)use(&$row,&$history,&$ew,&$lostEngine,$entry){if($path==='/content-types')return ['data'=>[['handle'=>'pages','name'=>'Pages']]];if(str_starts_with($path,'/content/pages?')){parse_str(parse_url($path,PHP_URL_QUERY),$q);return ['data'=>[$row+['public_path'=>$row['status']==='published'?'/guide':null]],'meta'=>['limit'=>(int)$q['limit'],'offset'=>(int)$q['offset'],'total'=>1]];}if($path==='/content/pages/'.$entry.'/revisions')return ['data'=>array_values($history)];if($path==='/content/pages/'.$entry&&$method==='GET')return ['data'=>$row];if($path==='/content/pages/'.$entry&&$method==='PATCH'){++$ew;if($body['expected_revision']!==$row['revision'])throw new Problem('conflict',409);$row['status']='published';$row['revision']++;$history[$row['revision']]=$row;if($lostEngine)throw new Problem('lost',503);return ['data'=>$row];}throw new \RuntimeException('Unexpected Engine '.$path);};
$site=engineBind($db,$u,$p,'engine','CMS',$engine);
$prepare=function()use($db,$u,$p,$site,$entry,&$row,$engine){return enginePrepare($db,$u,$p,$site,'pages',$entry,$row['revision'],engineHash(engineSnapshot($row)),$engine);};
$pub=$prepare();$board=ru(10);$fw=0;$mode='reject';$remote=[];$submission=null;$permission=true;$createPermission=true;
$forum=function($c,$method,$path,$body)use(&$fw,&$mode,&$remote,&$submission,&$permission,&$createPermission,$board){$url=parse_url($path,PHP_URL_PATH);$actor=$c['forum_actor'];$b=['id'=>$board,'name'=>'Board','permissions'=>['thread:read'=>$permission,'thread:create'=>$permission&&$createPermission]];
    if($url==='/api/v1/auth/me')return ['data'=>['user_id'=>$actor,'session'=>false,'suspended'=>false]];if($url==='/api/v1/health')return ['version'=>'2.1.0','edition_version'=>'1.6.0','engine_api_version'=>'1.1'];if($url==='/api/v1/forum/boards/'.$board)return ['data'=>['board'=>$b,'threads'=>[]]];
    if($url==='/api/v1/forum/boards/'.$board.'/threads'&&$method==='POST'){++$fw;if($mode==='reject')throw new Problem('denied',403);$id=ru(100+$fw);$remote[$id]=['thread'=>['id'=>$id,'board_id'=>$board,'title'=>$body['title']],'first_post_id'=>ru(300+$fw),'posts'=>[['id'=>ru(300+$fw),'body'=>$body['body'],'author_id'=>$actor]]];if($mode==='pending'){$submission=['id'=>ru(200+$fw),'author_id'=>$actor,'board_id'=>$board,'status'=>'pending','result_id'=>$id];return ['data'=>['pending_review'=>true,'submission_id'=>$submission['id']]];}if($mode==='lost')throw new Problem('lost',503);return ['data'=>['id'=>$id]];}
    if($url==='/api/v1/forum/submissions')return ['data'=>$submission?[$submission]:[]];foreach($remote as $id=>$r)if($url==='/api/v1/forum/threads/'.$id)return ['data'=>$r+['board'=>$b]];throw new Problem('missing',404);};
$fs=forumBind($db,$u,$p,'forum',$board,$forum);
$form=['release_id'=>$rel,'edition_id'=>$ed,'page_key'=>$key,'forum_source_id'=>$fs,'cms'=>'engine','engine_publication_id'=>$pub,'engine_field'=>'body'];$request=rk();re(fn()=>editorialCreate($db,$u,$p,$request,$form),409);bookReview($db,$a,$p,$ed,$eh,'approve','OK');bookReview($db,$b,$p,$ed,$eh,'approve','OK');re(fn()=>editorialCreate($db,$b,$p,rk(),$form),403);re(fn()=>editorialCreate($db,$u,$p,rk(),array_replace($form,['engine_field'=>'wrong'])),409);
$id=editorialCreate($db,$u,$p,$request,$form);rc(editorialCreate($db,$u,$p,$request,$form)===$id,'create idempotent');rc($ew===0&&$fw===0,'create has no writes');re(fn()=>editorialCreate($db,$u,$p,rk(),$form),409);re(fn()=>editorialCreate($db,$u,$p,$request,array_replace($form,['release_id'=>$rel2])),409);re(fn()=>editorialRow($db,$u,$p2,$id),404);re(fn()=>editorialCms($db,$a,$p,$id,$engine),403);
$get=fn($id)=>editorialRow($db,$u,$p,$id);$step=fn($id,$action='advance')=>editorialForum($db,$u,$p,$id,$action,$get($id)['forum_key'],$forum,$engine);
re(fn()=>$step($id),409);rc(editorialCms($db,$u,$p,$id,$engine)['state']==='published'&&$ew===1,'CMS published');rc($get($id)['cms_url']==='https://cms.example.test/guide','CMS route persisted');rc(editorialCms($db,$u,$p,$id,$engine)['state']==='published'&&$ew===1,'CMS no repeat');
// A stale CMS revision blocks the initial announcement while Forum is still ready.
rc(editorialCompareRoute($db,$u,$get($id),'book',null,$book)['equal'],'Book comparison');
rc(editorialCompareRoute($db,$u,$get($id),'cms',null,null,$engine)['equal'],'CMS comparison');
$oldRow=$row;$initialKey=$get($id)['forum_key'];
$row['data']['body']='later edit';$row['revision']++;
rc(!editorialCompareRoute($db,$u,$get($id),'cms',null,null,$engine)['equal'],'changed revision');
rc(editorialForumState($db,$get($id))['state']==='ready','Forum ready before stale announcement');
re(fn()=>$step($id),409);
$blocked=editorialForumState($db,$get($id));
rc($fw===0&&$ew===1&&$blocked['state']==='ready'&&$blocked['topic']===null,'stale initial announcement creates no topic or POST');
rc($get($id)['forum_key']===$initialKey,'blocked initial attempt preserves key');
$row=$oldRow;
// Fresh CMS permits exactly one POST, but a definitive Forum rejection is not retried automatically.
rc($step($id)==='rejected'&&$fw===1,'Forum rejects after successful CMS');
rc($get($id)['cms_url']==='https://cms.example.test/guide'&&$ew===1,'CMS persists after Forum failure');
$rejected=editorialForumState($db,$get($id));$oldKey=$get($id)['forum_key'];$oldAttempt=(int)$get($id)['forum_attempt'];
rc($rejected['state']==='rejected'&&$rejected['topic']['thread_id']===null,'definite rejection without thread');
$topicId=$rejected['topic']['id'];
$operations=fn()=> (int)query($db,'SELECT COUNT(*) FROM forum_operations WHERE topic_id=?',[$topicId])->fetchColumn();
rc($operations()===1,'one rejected attempt');
rc($step($id)==='rejected'&&$fw===1&&$operations()===1,'ordinary advance cannot retry rejected');
// A changed revision after rejection blocks explicit retry, without rotating the key or reserving a new attempt.
$row['data']['body']='edited after rejection';$row['revision']++;
rc(!editorialCompareRoute($db,$u,$get($id),'cms',null,null,$engine)['equal'],'changed revision after rejection');
$mode='ok';
rc($step($id)==='rejected'&&$fw===1&&$operations()===1,'stale CMS ordinary advance remains rejected');
re(fn()=>$step($id,'retry'),409);
rc($fw===1&&$ew===1&&$operations()===1&&editorialForumState($db,$get($id))['state']==='rejected','stale explicit retry does not send or reserve');
rc($get($id)['forum_key']===$oldKey&&(int)$get($id)['forum_attempt']===$oldAttempt,'stale retry preserves key and attempt');
$row=$oldRow;
rc(editorialCompareRoute($db,$u,$get($id),'cms',null,null,$engine)['equal'],'fresh revision restored in fixture');
$createPermission=false;re(fn()=>$step($id,'retry'),403);rc($get($id)['forum_key']===$oldKey&&(int)$get($id)['forum_attempt']===$oldAttempt&&$fw===1,'revoked create permission preserves rejected attempt');$createPermission=true;
rc($step($id,'retry')==='linked'&&$fw===2&&$ew===1,'explicit fresh retry only Forum');
rc($get($id)['forum_key']!==$oldKey&&(int)$get($id)['forum_attempt']===$oldAttempt+1,'successful retry rotates key once');
re(fn()=>editorialForum($db,$u,$p,$id,'retry',$oldKey,$forum,$engine),409);
rc($step($id)==='linked'&&$fw===2,'linked verification no POST');
rc($operations()===2&&editorialForumState($db,$get($id))['topic']['id']===$topicId,'two attempts on same topic');
rc(str_contains(array_values($remote)[0]['posts'][0]['body'],'https://workspace.example.test/?p=releases'),'backlink');
$pg=editorialPage($db,$u,$p,['id'=>$id],$forum,$book,$engine);rc($pg['verified']&&count($pg['events'])>=5,'history verified');rc(editorialCompareRoute($db,$u,$get($id),'forum',null,null,null,$forum)['equal'],'Forum exact comparison');bookToggle($db,$u,$p,$bs,false);re(fn()=>editorialPage($db,$u,$p,['id'=>$id],$forum,$book,$engine),403);rc(!editorialPage($db,$u,$p,[], $forum,$book,$engine)['runs'],'revoked Book hides routes');bookToggle($db,$u,$p,$bs,true);rc(editorialPage($db,$a,$p,['id'=>$id])['discussion']===null,'other manager cannot read discussion state');$permission=false;$denied=editorialPage($db,$u,$p,['id'=>$id],$forum,$book,$engine);rc(!$denied['verified']&&$denied['discussion']===null&&!$denied['forumAllowed']&&!array_filter($denied['events'],fn($e)=>$e['step']==='forum'),'revoked Forum ACL hides history');re(fn()=>$step($id),404);$permission=true;rc($step($id)==='linked','live ACL restored');
// Lost Engine response: read-only reconciliation and pending moderation; no automatic replay.
$row['revision']++;$row['status']='draft';$history[$row['revision']]=$row;$pub2=$prepare();$id2=editorialCreate($db,$u,$p,rk(),array_replace($form,['release_id'=>$rel2,'engine_publication_id'=>$pub2]));$lostEngine=true;rc(editorialCms($db,$u,$p,$id2,$engine)['state']==='uncertain','uncertain CMS');re(fn()=>$step($id2),409);$lostEngine=false;rc(editorialCms($db,$u,$p,$id2,$engine)['state']==='observed'&&$ew===2,'Engine read-only recovery');$mode='pending';rc($step($id2)==='pending','Forum moderation pending');rc($step($id2)==='pending'&&$fw===3,'pending only read');$submission['status']='approved';rc($step($id2)==='linked'&&$fw===3,'approved moderation confirmed');
// Lost Forum response: no retry, manual native recovery plus exact post verification.
$row['revision']++;$row['status']='draft';$history[$row['revision']]=$row;$pub3=$prepare();$id3=editorialCreate($db,$u,$p,rk(),array_replace($form,['release_id'=>$rel3,'engine_publication_id'=>$pub3]));editorialCms($db,$u,$p,$id3,$engine);$mode='lost';rc($step($id3)==='uncertain'&&$fw===4,'uncertain Forum');re(fn()=>$step($id3,'retry'),409);rc($step($id3)==='uncertain'&&$fw===4,'no duplicate POST');$found=array_key_last($remote);$remote[$found]['posts'][0]['body']='wrong';re(fn()=>editorialRecoverForum($db,$u,$p,$id3,$get($id3)['forum_key'],$found,$forum),409);rc(editorialForumState($db,$get($id3))['state']==='uncertain','wrong first post not attached');[$t,$text]=editorialForumPayload($get($id3),releaseRow($db,$p,$rel3));$remote[$found]['posts'][0]['body']=$text;editorialRecoverForum($db,$u,$p,$id3,$get($id3)['forum_key'],$found,$forum);rc($step($id3)==='linked'&&$fw===4,'manual recovered exact topic');
$row['revision']++;$row['status']='draft';$history[$row['revision']]=$row;$pub4=$prepare();$id4=editorialCreate($db,$u,$p,rk(),array_replace($form,['release_id'=>$rel4,'engine_publication_id'=>$pub4]));changeMembership($db,$u,'project',$p,3,false);re(fn()=>editorialCms($db,$u,$p,$id4,$engine),404);rc($ew===3,'revoked reviewer no write');changeMembership($db,$u,'project',$p,3,true);
re(fn()=>editorialAbandon($db,$u,$p,$id),409);engineCancel($db,$u,$p,$pub4);editorialAbandon($db,$u,$p,$id4);rc($get($id4)['abandoned_at']!==null,'terminal route can close');re(fn()=>editorialCms($db,$u,$p,$id4,$engine),409);$row['revision']++;$history[$row['revision']]=$row;$pub5=$prepare();$id5=editorialCreate($db,$u,$p,rk(),array_replace($form,['release_id'=>$rel4,'engine_publication_id'=>$pub5]));rc($id5!==$id4,'new route same release after definite failure');re(fn()=>forumCreate($db,$u,$p,$fs,'release',$rel4,rk(),'Unrelated','Unrelated',$forum),409);rc($fw===4,'native Forum bypass blocked');
$_SESSION=['csrf'=>'test'];ob_start();pageView('editorial','Editorial',$u,editorialPage($db,$u,$p,['id'=>$id],$forum,$book,$engine));$html=ob_get_clean();rc(str_contains($html,'https://cms.example.test/guide')&&str_contains($html,'Редакторский выпуск'),'render route');rc(sensitiveAction('editorial.create')&&sensitiveAction('editorial.cms')&&sensitiveAction('editorial.retry'),'MFA');
if(in_array('--postgres',$argv,true)){$report=migrateToPostgres($dir.'/source.sqlite');$pg=postgresConnect();rc($report['tables']['editorial_releases']['rows']===5,'PG transfer');rc(editorialRow($pg,$u,$p,$id)['cms_url']==='https://cms.example.test/guide','PG read');$pg=null;}
echo "OK · $checks проверок Editorial\n";
}finally{$db=null;editorialTestClean($dir);}
