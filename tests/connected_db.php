<?php
declare(strict_types=1);namespace Workspace;
require __DIR__.'/connected_unit.php';
function ck():string{return bin2hex(random_bytes(16));}
function connectedClean(string $dir):void{foreach(new \FilesystemIterator($dir) as $f){if($f->isDir()&&!$f->isLink())connectedClean($f->getPathname());else unlink($f->getPathname());}rmdir($dir);}
$dir=sys_get_temp_dir().'/cw-connected-'.ck();mkdir($dir,0700);putenv('WORKSPACE_DATA='.$dir);putenv('WORKSPACE_DB=sqlite');putenv('WORKSPACE_CONFIG');
try{
$db=database(true);foreach(['owner','developer','developer'] as $i=>$role)addUser($db,'connected'.$i.'@example.test',['Owner','Dev A','Dev B'][$i],$role,'sample-password-only',$i===0);
$o=organizationUser($db,['id'=>1]);$a=organizationUser($db,['id'=>2]);$b=organizationUser($db,['id'=>3]);
$p=createProject($db,$o,ck(),['title'=>'Connected project','kind'=>'client']);foreach([2,3] as $i)changeMembership($db,$o,'project',$p,$i,true);
$t=createTask($db,$o,ck(),$p,['title'=>'Build API','assignee'=>'2','due_on'=>'2026-12-01','result_customer'=>'Owner','acceptance_criteria'=>'Done']);
$dep=createTask($db,$o,ck(),$p,['title'=>'Review API','assignee'=>'3','result_customer'=>'Owner','acceptance_criteria'=>'Done']);changeDependency($db,$o,ck(),$t,1,$dep,true);
$repo=insertId($db,'INSERT INTO github_repositories(project_id,repository_id,installation_id,full_name) VALUES(?,?,?,?)',[$p,40,30,'owner/example']);ghManage($db,$o,$p,'github.link',['task_id'=>$t,'version'=>0,'kind'=>'pull','number'=>7]);
$doc=storeDocument($db,$o,ck(),$p,null,0,['title'=>'Agreement','kind'=>'contract'],"%PDF-1.4\n%%EOF\n");
$payment=insertId($db,"INSERT INTO payment_requests(project_id,direction,amount_minor,currency,booked_on,memo,created_by,dual_control,status) VALUES(?,'income',100,'EUR','2026-11-28','Deposit',1,1,'pending')",[$p]);
$party=insertId($db,'INSERT INTO counterparties(organization_id,name) VALUES(1,?)',['Payer']);
$contact=insertId($db,'INSERT INTO counterparty_contacts(organization_id,counterparty_id,name,email) VALUES(1,?,?,?)',[$party,'Contact','client@example.test']);
$order=insertId($db,'INSERT INTO client_orders(organization_id,project_id,counterparty_id,contact_id,title,request_text,client_name,contact_name,contact_email,created_by,created_at) VALUES(1,?,?,?,?,?,?,?,?,1,?)',[$p,$party,$contact,'Order','Request','Payer','Contact','client@example.test',time()]);
$offer=insertId($db,"INSERT INTO client_offers(order_id,revision,scope,currency) VALUES(?,1,'scope','EUR')",[$order]);
$stage=insertId($db,"INSERT INTO client_stages(order_id,offer_id,project_id,title,scope,due_on,amount_minor) VALUES(?,?,?,'Stage','scope','2026-12-05',100)",[$order,$offer,$p]);
query($db,'INSERT INTO client_stage_tasks(stage_id,project_id,task_id) VALUES(?,?,?)',[$stage,$p,$t]);
$relId=insertId($db,'INSERT INTO project_releases(project_id,repository_binding,repository_generation,tag,commit_sha,changelog,artifact_name,artifact_sha256,required_checks,responsible_id,creator_id,request_key,created_at) VALUES(?,?,1,?,?,?,?,?,?,1,1,?,?)',[$p,$repo,'v1',str_repeat('a',40),'notes','build.zip',str_repeat('b',64),'[]',ck(),time()]);
query($db,'INSERT INTO project_release_tasks(release_id,project_id,task_id,task_version,link_version,pr_number) VALUES(?,?,?,?,?,?)',[$relId,$p,$dep,1,1,7]);
$org=createOrganization($db,$o,'Second org');$other=organizationUser($db,['id'=>1],$org);$secret=createProject($db,$other,ck(),['title'=>'Hidden project','kind'=>'internal']);$hidden=createTask($db,$other,ck(),$secret,['title'=>'Hidden task','result_customer'=>'Owner','acceptance_criteria'=>'Done']);
if(in_array('--postgres',$argv,true)){migrateToPostgres($dir.'/source.sqlite');$db=postgresConnect();}
$anchor=connectedObject($db,$a,$p,'tasks',$t,null,false);$rel=connectedRelations($db,$a,$anchor,false);cc(count($rel['rows'])===2,'dependency and PR');cc(count(connectedRelations($db,$a,$anchor,false,'Review','tasks')['rows'])===1,'related search');
cc(connectedObject($db,$a,$p,'releases',$relId,null,false)['title']==='v1','release resolve');cc(connectedObject($db,$o,$p,'orders',$order,null,true)['title']==='Order','order resolve');connectedDenied(fn()=>connectedObject($db,$o,$p,'orders',$order,null,false),'order MFA');connectedDenied(fn()=>connectedObject($db,$a,$p,'orders',$order,null,true),'order role');cc(count(connectedRelations($db,$o,connectedObject($db,$o,$p,'orders',$order,null,true),true)['rows'])===1,'order to task');cc(count(connectedRelations($db,$a,connectedObject($db,$a,$p,'releases',$relId,null,false),false)['rows'])===2,'release to task and PR');
cc(connectedObject($db,$a,$p,'prs',7,40,false)['id']===7,'PR resolve');connectedDenied(fn()=>connectedObject($db,$a,$p,'prs',7,41,false),'wrong repo');
cc(count(discoverySearch($db,$a,'owner/example',$p,'prs',1,false)['matches']['prs'])===1,'PR discovery');
connectedDenied(fn()=>connectedObject($db,$a,$p,'documents',$doc,null,false),'document role');cc(connectedObject($db,$o,$p,'documents',$doc,null,false)['title']==='Agreement','document resolve');
cc(connectedObject($db,$o,$p,'payments',$payment,null,false)['id']===$payment,'payment resolve');connectedDenied(fn()=>connectedObject($db,$a,$p,'payments',$payment,null,false),'payment role');
connectedDenied(fn()=>connectedObject($db,$o,$secret,'tasks',$hidden,null,false),'tenant scope');connectedDenied(fn()=>connectedObject($db,$a,$p,'tasks',$hidden,null,false),'project scope');
connectedSave($db,$a,['name'=>'Related API','project'=>(string)$p,'anchor'=>'tasks','anchor_id'=>(string)$t,'q'=>'Review','kind'=>'tasks'],false);cc(count(connectedSaved($db,$a,false))===1&&!connectedSaved($db,$b,false),'personal queries');
$v=(int)planningTask($db,$a,$t)['version'];$key=ck();cc(connectedHandoff($db,$a,$key,$t,$v,3,'Please review')===$t,'handoff');cc(connectedHandoff($db,$a,$key,$t,$v,3,'Please review')===$t,'replay');cc((int)planningTask($db,$b,$t)['assignee_id']===3,'assignment');
$inbox=connectedHandoffs($db,$b,null,null,true);cc(count($inbox)===1&&$inbox[0]['note']==='Please review','mention');connectedDenied(fn()=>connectedRead($db,$a,(int)$inbox[0]['id']),'recipient only');connectedRead($db,$b,(int)$inbox[0]['id']);cc(!connectedHandoffs($db,$b,null,null,true),'ack');cc(count(connectedHandoffs($db,$a,$p,$t))===1,'task history');
connectedDenied(fn()=>connectedHandoff($db,$b,ck(),$t,$v,2,'Stale'),'stale version');cc(in_array('task.handoff',array_column(connectedHistory($db,$o,$p,true,null)['historyRows'],'event'),true),'audit timeline');
ghManage($db,$o,$p,'github.unlink',['task_id'=>$t,'version'=>1]);cc(connectedObject($db,$a,$p,'prs',7,40,false)['id']===7,'PR survives unlink');
changeMembership($db,$o,'project',$p,2,false);cc(!connectedSaved($db,$a,false)&&!connectedHandoffs($db,$a,$p,$t),'revoked access');connectedDenied(fn()=>connectedObject($db,$a,$p,'tasks',$t,null,false),'revoked link');
echo "OK · $n connected checks (including unit)\n";
}finally{$db=null;connectedClean($dir);}
