<?php
declare(strict_types=1);namespace Workspace;
require __DIR__.'/catalog_unit.php';
function catKey():string{return bin2hex(random_bytes(16));}
function catDeny(callable $f,int $status):void{try{$f();}catch(Problem $e){catCheck($e->status===$status,'expected '.$status.' got '.$e->status);return;}throw new \RuntimeException('Expected rejection');}
function catClean(string $dir):void{foreach(new \FilesystemIterator($dir) as $f){if($f->isDir()&&!$f->isLink())catClean($f->getPathname());else unlink($f->getPathname());}rmdir($dir);}
$dir=sys_get_temp_dir().'/cw-catalog-'.catKey();mkdir($dir,0700);putenv('WORKSPACE_DATA='.$dir);putenv('WORKSPACE_DB=sqlite');putenv('WORKSPACE_CONFIG');
try{
$db=database(true);foreach(['owner','developer','developer','manager','viewer'] as $i=>$role)addUser($db,'cat'.$i.'@example.test','User '.$i,$role,'sample-password-only',$i===0);
$o=organizationUser($db,['id'=>1]);$d=organizationUser($db,['id'=>2]);$r=organizationUser($db,['id'=>3]);$m=organizationUser($db,['id'=>4]);$v=organizationUser($db,['id'=>5]);
$p=createProject($db,$o,catKey(),['title'=>'Catalog A','kind'=>'internal']);$p2=createProject($db,$o,catKey(),['title'=>'Catalog B','kind'=>'internal']);foreach([2,3,4,5] as $i)changeMembership($db,$o,'project',$p,$i,true);changeMembership($db,$o,'project',$p2,4,true);
$repo=insertId($db,'INSERT INTO github_repositories(project_id,repository_id,installation_id,full_name) VALUES(?,?,?,?)',[$p,40,30,'owner/a']);$repo2=insertId($db,'INSERT INTO github_repositories(project_id,repository_id,installation_id,full_name) VALUES(?,?,?,?)',[$p2,41,30,'owner/b']);
$t=createTask($db,$o,catKey(),$p,['title'=>'Review A','assignee'=>'2','result_customer'=>'Owner','acceptance_criteria'=>'Done']);$t2=createTask($db,$o,catKey(),$p2,['title'=>'Review B','result_customer'=>'Owner','acceptance_criteria'=>'Done']);
$sha=str_repeat('a',40);foreach([[$p,$t],[$p2,$t2]] as [$pr,$task]){ghManage($db,$o,$pr,'github.link',['task_id'=>$task,'version'=>0,'kind'=>'pull','number'=>7]);query($db,'UPDATE github_task_links SET snapshot=?,synced_at=? WHERE task_id=?',[json_encode(['state'=>'open','merged'=>false,'head_sha'=>$sha]),time(),$task]);}
$_SESSION=['mfa_at'=>time()];$f=['name'=>'API','owner_id'=>1,'backup_id'=>3,'oncall_id'=>1,'runbook'=>"Inspect logs\nRestore service"];
if(in_array('--postgres',$argv,true)){migrateToPostgres($dir.'/source.sqlite');$db=postgresConnect();}
$k=catKey();$s=catalogSave($db,$o,$p,$k,$f);catCheck(catalogSave($db,$o,$p,$k,$f)===$s,'save replay');
$s2=catalogSave($db,$o,$p2,catKey(),array_replace($f,['name'=>'Worker','backup_id'=>4]));
catDeny(fn()=>catalogSave($db,$d,$p,catKey(),$f),403);
catDeny(fn()=>catalogSave($db,$o,$p,catKey(),array_replace($f,['backup_id'=>2,'owner_id'=>2])),422);
$review=fn($p,$t,$reviewer)=>leadReview($db,$o,$p,catKey(),['task_id'=>$t,'operation'=>'assign','reviewer_id'=>$reviewer,'note'=>'Review','head_sha'=>$sha,'pin_hash'=>leadPinHash(leadPin(leadLink($db,$p,$t),time()))]);
$rid=$review($p,$t,1);$rid2=$review($p2,$t2,1);
$page=catalogPage($db,$o,null,null,time());catCheck(count($page['queue'])===2,'two projects');catCheck(count(catalogPage($db,$d,null,null,time())['queue'])===1,'project scope');catCheck(catalogPage($db,$v,null,null,time())['queue']===[],'viewer scope');
$hash=leadPinHash(leadPin(leadLink($db,$p,$t),time()));$k=catKey();$replaced=catalogReplaceReview($db,$o,$p,$k,$s,1,$t,$rid,$sha,$hash,'Substitute');catCheck(catalogReplaceReview($db,$o,$p,$k,$s,1,$t,$rid,$sha,$hash,'Substitute')===$replaced,'review replay');catCheck((int)leadLatestReview($db,$p,$t)['reviewer_id']===3,'reserve reviewer');
catDeny(fn()=>catalogReplaceReview($db,$o,$p,catKey(),$s,1,$t,$rid,$sha,$hash,'Again'),409);
$host=insertId($db,"INSERT INTO infra_hosts(organization_id,name,panel_key,panel_target,panel_hash,panel_api,servers_key,servers_target,servers_hash,workspace_uuid,asset_uuid) VALUES(1,'host','panel',?,?,'v2','servers',?,?,?,?)",[str_repeat('1',64),str_repeat('2',64),str_repeat('3',64),str_repeat('4',64),str_repeat('1',36),str_repeat('2',36)]);
$env=insertId($db,"INSERT INTO infra_environments(organization_id,project_id,kind,name) VALUES(1,?,'prod','Production')",[$p]);
$site=insertId($db,"INSERT INTO infra_sites(organization_id,project_id,environment_id,host_id,remote_id,site_name) VALUES(1,?,?,?,1,'site')",[$p,$env,$host]);
$k=catKey();catCheck(catalogAttach($db,$o,$p,$k,$s,1,$site)===$s&&catalogAttach($db,$o,$p,$k,$s,1,$site)===$s,'attachment replay');
$ops=insertId($db,"INSERT INTO ops_services(project_id,site_id,name,recovery_minutes,target_bp,created_at) VALUES(?,?,'Ops',60,9000,?)",[$p,$site,time()]);
$incident=insertId($db,"INSERT INTO incidents(organization_id,project_id,source,fingerprint,condition_code,object_id,environment,responsible_id,severity,detected_at,first_signal_at,last_signal_at,response_due,state) VALUES(1,?,'servers',?,'servers.offline',?,'prod',1,'error',100,100,100,200,'open')",[$p,str_repeat('a',64),$site]);
query($db,'INSERT INTO ops_service_incidents(project_id,service_id,incident_id,recovery_minutes,linked_at) VALUES(?,?,?,60,?)',[$p,$ops,$incident,time()]);
$k=catKey();$shift=catalogShift($db,$o,$p,$k,$s,2,4,'Follow logs');catCheck(catalogShift($db,$o,$p,$k,$s,2,4,'Follow logs')===$shift,'shift replay');catCheck((int)catalogRow($db,$p,$s)['oncall_id']===4,'new duty');catCheck((int)incidentRow($db,$o,$p,$incident)['responsible_id']===4,'incident reassigned');catCheck((int)query($db,"SELECT COUNT(*) FROM incident_events WHERE incident_id=? AND event='assigned'",[$incident])->fetchColumn()===1,'one audit event');catDeny(fn()=>catalogShift($db,$o,$p,catKey(),$s,1,1,'Stale'),409);catDeny(fn()=>catalogShift($db,$d,$p,catKey(),$s,3,1,'Unauthorized'),403);
catCheck(catalogQuality($db,$p,$s,time())['success_bp']===null,'no fabricated quality');
changeMembership($db,$o,'project',$p,3,false);$page=catalogPage($db,$o,$p,null,time());catCheck(!$page['services'][0]['backup_id_valid']&&$page['queue'][0]['status']==='reviewer_unavailable','revoked access');
$_SESSION['mfa_at']=0;catDeny(fn()=>catalogPage($db,$o,null,null,time()),403);
echo "OK · catalog DB workflow\n";
}finally{catClean($dir);}
