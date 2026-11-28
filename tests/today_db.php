<?php
declare(strict_types=1);namespace Workspace;
require __DIR__.'/today_unit.php';
function todayKey():string{return bin2hex(random_bytes(16));}
function todayClean(string $dir):void{foreach(new \FilesystemIterator($dir) as $f){if($f->isDir()&&!$f->isLink())todayClean($f->getPathname());else unlink($f->getPathname());}rmdir($dir);}
function todayScenario(\PDO $db,array $o,array $d,array $manager,array $other,int $t,int $pre,int $review,int $invoice,int $offer,int $delivery,int $secret):void {
    $date='2026-11-28';
    $r=todayPage($db,$d,null,false,$date);todayCheck($r['todayMode']==='developer'&&count($r['todayGroups']['tasks'])===1&&$r['todayGroups']['tasks'][0]['id']===$t,'personal assignment');
    $b=$r['todayGroups']['blocked'][0];todayCheck(str_contains($b['reason'],'Waiting for API')&&$b['due']==='2026-11-25'&&$b['next']==='Manager'&&str_contains($b['actionHref'],'id='.$pre),'blocker data and action');todayCheck(!str_contains(json_encode($r),'Secret'),'private project and tenant hidden');
    $r=todayPage($db,$manager,'team',false,$date);todayCheck(count($r['todayGroups']['review'])===1&&$r['todayGroups']['review'][0]['id']===$review,'team review');todayCheck($r['todayGroups']['review'][0]['next']==='Manager','reviewer identified');
    $r=todayPage($db,$o,'company',false,$date);todayCheck($r['todayRestricted']&&!isset($r['todayGroups']['invoices'])&&!isset($r['todayGroups']['offers']),'MFA hides protected queues');
    $r=todayPage($db,$o,'company',true,$date);todayCheck($r['todayGroups']['invoices'][0]['id']===$invoice&&$r['todayGroups']['offers'][0]['id']===$offer&&$r['todayGroups']['acceptance'][0]['id']===$delivery,'company financial and client queues');
    $r=todayPage($db,$o,'freelancer',true,$date);todayCheck($r['todayFocus']['id']===$invoice&&$r['todayFocus']['kind']==='invoices','freelancer priority');
    $r=todayPage($db,$other,'company',true,$date);todayCheck(count($r['todayGroups']['tasks'])===1&&$r['todayGroups']['tasks'][0]['id']===$secret&&!$r['todayGroups']['invoices'],'second organization isolation');
}
$dir=sys_get_temp_dir().'/cw-today-'.todayKey();mkdir($dir,0700);putenv('WORKSPACE_DATA='.$dir);putenv('WORKSPACE_DB=sqlite');putenv('WORKSPACE_CONFIG');
try{
$db=database(true);foreach(['owner','developer','manager'] as $i=>$role)addUser($db,'today'.$i.'@example.test',['Owner','Developer','Manager'][$i],$role,'sample-password-only',$i===0);
$o=organizationUser($db,['id'=>1]);$d=organizationUser($db,['id'=>2]);$m=organizationUser($db,['id'=>3]);$p=createProject($db,$o,todayKey(),['title'=>'Client','kind'=>'client']);$priv=createProject($db,$o,todayKey(),['title'=>'Secret private','kind'=>'internal']);foreach([2,3] as $i)changeMembership($db,$o,'project',$p,$i,true);
$t=createTask($db,$o,todayKey(),$p,['title'=>'Implement','assignee'=>'2','due_on'=>'2026-12-01','result_customer'=>'Owner','acceptance_criteria'=>'Done']);$pre=createTask($db,$o,todayKey(),$p,['title'=>'API','assignee'=>'3','due_on'=>'2026-11-25','result_customer'=>'Owner','acceptance_criteria'=>'Done']);
createTask($db,$o,todayKey(),$priv,['title'=>'Secret task','result_customer'=>'Owner','acceptance_criteria'=>'Done']);changeDependency($db,$o,todayKey(),$t,1,$pre,true);query($db,"UPDATE lead_waits SET reason='Waiting for API' WHERE task_id=?",[$t]);
$repo=insertId($db,'INSERT INTO github_repositories(project_id,repository_id,installation_id,full_name) VALUES(?,?,?,?)',[$p,40,30,'owner/example']);ghManage($db,$o,$p,'github.link',['task_id'=>$t,'version'=>0,'kind'=>'pull','number'=>7]);$sha=str_repeat('a',40);query($db,'UPDATE github_task_links SET snapshot=?,synced_at=? WHERE task_id=?',[json_encode(['state'=>'open','merged'=>false,'head_sha'=>$sha]),time(),$t]);$review=leadReview($db,$o,$p,todayKey(),['task_id'=>$t,'operation'=>'assign','reviewer_id'=>3,'note'=>'Review request','head_sha'=>$sha,'pin_hash'=>leadPinHash(leadPin(leadLink($db,$p,$t),time()))]);
$party=insertId($db,'INSERT INTO counterparties(organization_id,name) VALUES(1,?)',['Payer']);$contact=insertId($db,'INSERT INTO counterparty_contacts(organization_id,counterparty_id,name,email) VALUES(1,?,?,?)',[$party,'Client contact','client@example.test']);
$mkOrder=fn($title)=>insertId($db,'INSERT INTO client_orders(organization_id,project_id,counterparty_id,contact_id,title,request_text,client_name,contact_name,contact_email,created_by,created_at) VALUES(1,?,?,?,?,?,?,?,?,1,?)',[$p,$party,$contact,$title,'Request','Payer','Client contact','client@example.test',time()]);
$order=$mkOrder('Offered order');$offer=insertId($db,"INSERT INTO client_offers(order_id,revision,scope,currency,status,offered_at) VALUES(?,1,'scope','EUR','offered',?)",[$order,time()]);$stage=insertId($db,"INSERT INTO client_stages(order_id,offer_id,project_id,title,scope,due_on,amount_minor) VALUES(?,?,?,'Stage','scope','2026-12-05',100)",[$order,$offer,$p]);
$acceptedOrder=$mkOrder('Accepted order');$doc=storeDocument($db,$o,todayKey(),$p,null,0,['title'=>'Proposal','kind'=>'contract'],"%PDF-1.4\n%%EOF\n");
$guest=insertId($db,'INSERT INTO guest_invites(organization_id,project_id,document_id,revision,email,token_hash,created_by,expires_at,issuer,subject,accepted_at,access_until) VALUES(1,?,?,1,?,?,1,?,?,?,?,?)',[$p,$doc,'client@example.test',str_repeat('b',64),time()+3600,'https://issuer.example.test','client',time(),time()+3600]);
query($db,'INSERT INTO client_order_guests(guest_id,project_id,order_id) VALUES(?,?,?)',[$guest,$p,$acceptedOrder]);
$acceptedOffer=insertId($db,"INSERT INTO client_offers(order_id,revision,scope,currency,status,offered_at,decided_at,decided_guest) VALUES(?,1,'scope','EUR','accepted',?,?,?)",[$acceptedOrder,time(),time(),$guest]);
$acceptedStage=insertId($db,"INSERT INTO client_stages(order_id,offer_id,project_id,title,scope,due_on,amount_minor) VALUES(?,?,?,'Accepted stage','scope','2026-12-05',100)",[$acceptedOrder,$acceptedOffer,$p]);
$delivery=insertId($db,"INSERT INTO client_deliveries(stage_id,project_id,revision,result_text,submitted_by,submitted_at) VALUES(?,?,1,'Result',1,?)",[$acceptedStage,$p,time()]);
$entity=insertId($db,'INSERT INTO legal_entities(organization_id,name,registration,address) VALUES(1,?,?,?)',['Seller','R1','Address']);$invoice=insertId($db,"INSERT INTO invoices(organization_id,project_id,entity_id,counterparty_id,currency,due_on,terms,state,number_year,number_seq,issued_on,issuer_snapshot,client_snapshot,total_minor,created_by,issued_by,created_at) VALUES(1,?,?,?,'EUR','2026-11-24','terms','issued',2026,1,'2026-11-20','{}','{}',100,1,1,?)",[$p,$entity,$party,time()]);
$org=createOrganization($db,$o,'Second org');$other=organizationUser($db,['id'=>1],$org);$pp=createProject($db,$other,todayKey(),['title'=>'Secret tenant','kind'=>'internal']);$secret=createTask($db,$other,todayKey(),$pp,['title'=>'Secret tenant task','result_customer'=>'Owner','acceptance_criteria'=>'Done']);
todayScenario($db,$o,$d,$m,$other,$t,$pre,$review,$invoice,$order,$delivery,$secret);
if(in_array('--postgres',$argv,true)){migrateToPostgres($dir.'/source.sqlite');$pg=postgresConnect();todayScenario($pg,$o,$d,$m,$other,$t,$pre,$review,$invoice,$order,$delivery,$secret);$pg=null;}
// The queue follows posted movements and refunds, not just invoice state.
$cash=insertId($db,"INSERT INTO cash_entries(project_id,direction,amount_minor,currency,booked_on,memo,actor_id) VALUES(?,'income',100,'EUR','2026-11-28','receipt',1)",[$p]);
$req=insertId($db,"INSERT INTO payment_requests(project_id,direction,amount_minor,currency,booked_on,memo,created_by,dual_control,status,decided_by,decided_at,cash_entry_id) VALUES(?,'income',100,'EUR','2026-11-28','receipt',1,0,'posted',1,'2026-11-28',?)",[$p,$cash]);
$movement=insertId($db,"INSERT INTO invoice_movements(invoice_id,project_id,entity_id,request_id,kind,reference) VALUES(?,?,?,?,'receipt','receipt')",[$invoice,$p,$entity,$req]);
todayCheck(!todayPage($db,$o,'freelancer',true)['todayGroups']['invoices'],'fully paid invoice disappears');
$cash=insertId($db,"INSERT INTO cash_entries(project_id,direction,amount_minor,currency,booked_on,memo,actor_id) VALUES(?,'expense',10,'EUR','2026-11-28','refund',1)",[$p]);
$req=insertId($db,"INSERT INTO payment_requests(project_id,direction,amount_minor,currency,booked_on,memo,created_by,dual_control,status,decided_by,decided_at,cash_entry_id) VALUES(?,'expense',10,'EUR','2026-11-28','refund',1,0,'posted',1,'2026-11-28',?)",[$p,$cash]);
query($db,"INSERT INTO invoice_movements(invoice_id,project_id,entity_id,request_id,kind,reference,original_id) VALUES(?,?,?,?,'refund','refund',?)",[$invoice,$p,$entity,$req,$movement]);
todayCheck(todayPage($db,$o,'freelancer',true)['todayGroups']['invoices'][0]['id']===$invoice,'refund reopens invoice waiting');
query($db,'UPDATE github_task_links SET snapshot=? WHERE task_id=?',[json_encode(['state'=>'open','merged'=>false,'head_sha'=>str_repeat('c',40)]),$t]);
todayCheck(todayPage($db,$m,'team',false)['todayGroups']['review'][0]['next']==='Менеджер проекта','changed SHA requires manager');
// Revocation and completed dependencies take effect immediately.
changeTask($db,$o,todayKey(),$pre,1,'done');todayCheck(!todayPage($db,$d,'developer',false)['todayGroups']['blocked'],'completed dependency disappears');changeMembership($db,$o,'project',$p,2,false);$r=todayPage($db,$d,'developer',false);todayCheck(!$r['todayGroups']['tasks']&&!$r['todayGroups']['review']&&!$r['recent'],'revocation removes objects');
echo "OK · $n today DB checks (including unit)\n";
}finally{$db=null;todayClean($dir);}
