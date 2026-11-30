<?php
declare(strict_types=1);
namespace Workspace;
use PDO;

function companyJson(array $value): string {return json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);}
function companyHash(array $value): string {return hash('sha256',companyJson($value));}
function companyScenarioInput(array $f): array {
    $raw=$f['projects']??null;if(!is_array($raw)||count($raw)<1||count($raw)>30)throw new Problem('Выберите 1–30 проектов.');
    $projects=array_values(array_unique(array_map(fn($v)=>numberId($v),$raw)));sort($projects,SORT_NUMERIC);
    $start=weekStart($f['start']??'');$end=weekStart($f['end']??'');
    if($end<$start||$end>(new \DateTimeImmutable($start))->modify('+12 weeks')->format('Y-m-d'))throw new Problem('Выберите до 13 недель.');
    return ['projects'=>$projects,'team'=>optionalId($f['team']??''),'start'=>$start,'end'=>$end];
}
function companyScenario(PDO $db,array $u,array $f): array {
    $s=companyScenarioInput($f);$org=(int)$u['organization_id'];$team=$s['team'];
    $teamName=$team===null?'Все команды':entity($db,'SELECT name FROM teams WHERE id=? AND organization_id=?',[$team,$org])['name'];
    $last=(new \DateTimeImmutable($s['end']))->modify('+6 days')->format('Y-m-d');
    $firstMonth=substr($s['start'],0,7).'-01';$lastMonth=substr($last,0,7).'-01';
    $months=[];for($m=new \DateTimeImmutable($firstMonth);$m->format('Y-m-d')<=$lastMonth;$m=$m->modify('+1 month'))$months[]=$m->format('Y-m-d');
    $rows=[];$totals=[];
    foreach($s['projects'] as $p){
        requireProjectRight($db,$u,$p,'finance');$project=allowedProject($db,$u,$p);
        $budgets=query($db,'SELECT id,version,month_on,currency,revenue_minor,direct_minor,labor_minor FROM economics_budgets WHERE project_id=? AND month_on>=? AND month_on<=? ORDER BY month_on,currency',[$p,$firstMonth,$lastMonth])->fetchAll();
        $budgetMonths=array_unique(array_column($budgets,'month_on'));$unknownMonths=array_values(array_diff($months,$budgetMonths));
        $params=[$org,$p,$s['start'],$s['end']];if($team!==null)$params[]=$team;
        $alloc=query($db,'SELECT a.user_id,a.week_on,a.minutes,a.version,t.team_id FROM project_availability a LEFT JOIN capacity_teams t ON t.project_id=a.project_id AND t.user_id=a.user_id AND t.week_on=a.week_on AND t.organization_id=? WHERE a.project_id=? AND a.week_on>=? AND a.week_on<=? AND a.minutes>0'.($team!==null?' AND t.team_id=?':'').' ORDER BY a.week_on,a.user_id',$params)->fetchAll();
        $curr=[];$unknown=0;$minutes=0;$unverified=0;$evidence=[];
        foreach($budgets as $b){$c=$b['currency'];$curr[$c]??=['revenue'=>0,'direct'=>0,'labor'=>0,'budget_labor'=>0,'budget'=>false];$curr[$c]['budget']=true;foreach(['revenue','direct','labor'] as $k){$field=$k==='labor'?'budget_labor':$k;$curr[$c][$field]=accountingAdd($curr[$c][$field],(int)$b[$k.'_minor']);}}
        foreach($alloc as $a){$uid=(int)$a['user_id'];$n=(int)$a['minutes'];$week=$a['week_on'];$minutes+=$n;$calendar=capacityCalendar($db,$org,$uid,$week);$allocated=capacityAllocated($db,$org,$uid,$week);
            $canWork=false;try{$canWork=roleAllows(projectRole($db,['id'=>$uid,'organization_id'=>$org],$p),'work');}catch(Problem $e){if(!in_array($e->status,[403,404],true))throw $e;}
            $valid=$calendar!==null&&$allocated<=capacityTotal($calendar)&&$canWork;
            if($a['team_id']!==null&&!query($db,'SELECT 1 FROM team_members WHERE organization_id=? AND team_id=? AND user_id=?',[$org,$a['team_id'],$uid])->fetchColumn())$valid=false;
            if(!$valid)$unverified+=$n;
            $rate=query($db,'SELECT id,currency,hourly_minor,effective_on FROM economics_labor_rates WHERE project_id=? AND user_id=? AND effective_on<=? ORDER BY effective_on DESC LIMIT 1',[$p,$uid,$week])->fetch()?:null;
            $change=query($db,'SELECT 1 FROM economics_labor_rates WHERE project_id=? AND user_id=? AND effective_on>? AND effective_on<=? LIMIT 1',[$p,$uid,$week,(new \DateTimeImmutable($week))->modify('+6 days')->format('Y-m-d')])->fetchColumn();
            if(!$rate||$change){$unknown+=$n;$rate=null;}else{$c=$rate['currency'];$curr[$c]??=['revenue'=>0,'direct'=>0,'labor'=>0,'budget_labor'=>0,'budget'=>false];$curr[$c]['labor']=accountingAdd($curr[$c]['labor'],timeCost($n,(int)$rate['hourly_minor']));}
            $evidence[]=['allocation'=>$a,'rate'=>$rate,'calendar'=>$calendar,'allocated'=>$allocated,'valid'=>$valid];
        }
        ksort($curr);foreach($curr as $c=>&$r){$r['margin']=accountingAdd(accountingAdd($r['revenue'],-$r['direct']),-$r['labor']);$totals[$c]??=['revenue'=>0,'direct'=>0,'labor'=>0,'margin'=>0];foreach($totals[$c] as $k=>$v)$totals[$c][$k]=accountingAdd($v,$r[$k]);}unset($r);
        $rows[]=['project'=>$p,'title'=>$project['title'],'currencies'=>$curr,'minutes'=>$minutes,'unknown_minutes'=>$unknown,'unverified_minutes'=>$unverified,'missing_months'=>$unknownMonths,'budgets'=>$budgets,'allocations'=>$evidence];
    }
    ksort($totals);return ['input'=>$s,'team_name'=>$teamName,'months'=>$months,'rows'=>$rows,'totals'=>$totals];
}
function companyCompare(PDO $db,array $user,array $f): array {
    return atomic($db,function()use($db,$user,$f){$u=portfolioOwner($db,$user);if(!is_array($f['a']??null)||!is_array($f['b']??null))throw new Problem('Заполните два варианта.');return [companyScenario($db,$u,$f['a']),companyScenario($db,$u,$f['b'])];});
}
function companyApprove(PDO $db,array $user,string $key,array $f): int {
    if(!preg_match('/\A[a-f0-9]{32}\z/',$key))throw new Problem('Обновите форму.');$selected=(int)choice($f['selected']??'',['1'=>'A','2'=>'B']);$note=word($f['note']??'',1000,'Основание');
    return atomic($db,function()use($db,$user,$key,$f,$selected,$note){$u=portfolioOwner($db,$user);$org=(int)$u['organization_id'];$snapshot=companyCompare($db,$u,$f);$digest=companyHash($snapshot);
        if(!hash_equals($digest,(string)($f['fingerprint']??'')))throw new Problem('Исходные данные изменились. Сравните варианты заново.',409);
        $old=query($db,'SELECT * FROM portfolio_scenarios WHERE actor_id=? AND request_key=?',[$u['id'],$key])->fetch();if($old){if((int)$old['organization_id']!==$org||!hash_equals($old['sha256'],$digest)||(int)$old['selected']!==$selected||$old['note']!==$note)throw new Problem('Повтор изменённого запроса.',409);return (int)$old['id'];}
        $id=insertId($db,'INSERT INTO portfolio_scenarios(organization_id,actor_id,request_key,selected,note,snapshot_json,sha256,created_at) VALUES(?,?,?,?,?,?,?,?)',[$org,$u['id'],$key,$selected,$note,companyJson($snapshot),$digest,time()]);auditEvent($db,$u,null,'company.scenario',$id);return $id;
    });
}
function companyPortfolioPage(PDO $db,array $user,array $f): array {
    $u=portfolioOwner($db,$user);$org=(int)$u['organization_id'];$options=rightProjects($db,$u,'finance');$teams=array_column(query($db,'SELECT id,name FROM teams WHERE organization_id=? ORDER BY name,id',[$org])->fetchAll(),'name','id');
    $comparison=isset($f['a'],$f['b'])?companyCompare($db,$u,$f):null;$history=query($db,'SELECT id,selected,note,sha256,created_at FROM portfolio_scenarios WHERE organization_id=? ORDER BY id DESC LIMIT 50',[$org])->fetchAll();
    $saved=null;if(isset($f['snapshot'])){$r=entity($db,'SELECT * FROM portfolio_scenarios WHERE organization_id=? AND id=?',[$org,numberId($f['snapshot'])]);$saved=json_decode($r['snapshot_json'],true,512,JSON_THROW_ON_ERROR);if(!hash_equals($r['sha256'],companyHash($saved)))throw new Problem('Снимок повреждён.',409);}
    return compact('options','teams','comparison','history','saved');
}

// A review grant never creates organization or project membership.
function accountantOwner(PDO $db,array $user): array {return portfolioOwner($db,$user);}
function accountantIssue(PDO $db,array $user,string $key,array $f): int {
    if(!preg_match('/\A[a-f0-9]{32}\z/',$key))throw new Problem('Обновите форму.');
    return atomic($db,function()use($db,$user,$key,$f){$u=accountantOwner($db,$user);$org=(int)$u['organization_id'];$period=entity($db,'SELECT * FROM finance_book_periods WHERE organization_id=? AND id=?',[$org,numberId($f['period']??0)]);$reviewer=entity($db,'SELECT id FROM users WHERE LOWER(email)=? AND enabled=1',[normalizedEmail($f['email']??'')]);$uid=(int)$reviewer['id'];
        if($uid===(int)$u['id']||query($db,'SELECT 1 FROM organization_members WHERE organization_id=? AND user_id=?',[$org,$uid])->fetchColumn())throw new Problem('Выберите внешнего пользователя без членства в организации.',409);
        $days=workloadInt($f['days']??'',1,30);$now=time();$digest=companyHash(['company.grant',$org,(int)$period['id'],$uid,$days]);
        $old=query($db,'SELECT fingerprint,object_id FROM action_log WHERE actor_id=? AND request_key=?',[$u['id'],$key])->fetch();if($old){if(!hash_equals($old['fingerprint'],$digest))throw new Problem('Повтор изменённого запроса.',409);return (int)$old['object_id'];}
        $existing=query($db,'SELECT id FROM accountant_grants WHERE organization_id=? AND period_id=? AND reviewer_id=? AND revoked_at IS NULL AND expires_at>? ORDER BY id DESC LIMIT 1',[$org,$period['id'],$uid,$now])->fetchColumn();if($existing)$id=(int)$existing;else{$id=insertId($db,'INSERT INTO accountant_grants(organization_id,entity_id,period_id,reviewer_id,issued_by,issued_at,expires_at) VALUES(?,?,?,?,?,?,?)',[$org,$period['entity_id'],$period['id'],$uid,$u['id'],$now,$now+$days*86400]);auditEvent($db,$u,null,'company.accountant.issue',$id);}
        query($db,'INSERT INTO action_log(actor_id,request_key,fingerprint,action,object_id) VALUES(?,?,?,?,?)',[$u['id'],$key,$digest,'company.grant',$id]);return $id;
    });
}
function accountantRevoke(PDO $db,array $user,int $id): void {
    atomic($db,function()use($db,$user,$id){$u=accountantOwner($db,$user);$n=query($db,'UPDATE accountant_grants SET revoked_at=? WHERE organization_id=? AND id=? AND revoked_at IS NULL',[time(),$u['organization_id'],$id])->rowCount();if($n)auditEvent($db,$u,null,'company.accountant.revoke',$id);});
}
function accountantGrant(PDO $db,array $u,int $id): array {
    if(!mfaFresh()||!staffSessionValid($db,$u)||!in_array($u['auth_kind']??'', ['local','oidc'],true))throw new Problem('Войдите и подтвердите второй фактор.',403);
    requireIdentitySession($db,$u);
    $g=entity($db,'SELECT g.*,p.starts_on,p.ends_on,p.closed_at,e.name entity_name FROM accountant_grants g JOIN finance_book_periods p ON p.id=g.period_id AND p.entity_id=g.entity_id AND p.organization_id=g.organization_id JOIN legal_entities e ON e.id=g.entity_id AND e.organization_id=g.organization_id WHERE g.id=? AND g.reviewer_id=? AND g.revoked_at IS NULL AND g.expires_at>?',[$id,$u['id'],time()]);
    requireOrganizationAuth($db,(int)$g['organization_id'],$u['auth_kind'],(int)$u['id']);if(query($db,'SELECT 1 FROM organization_members WHERE organization_id=? AND user_id=?',[$g['organization_id'],$u['id']])->fetchColumn())throw new Problem('Внешний допуск больше не применим.',403);return $g;
}
function accountantEvidence(PDO $db,array $g): array {
    $org=(int)$g['organization_id'];$entity=(int)$g['entity_id'];$start=$g['starts_on'];$end=$g['ends_on'];
    $report=bookTrialReport($db,$org,$entity,$start,$end);$payables=bookPayableAt($db,$entity,$end);
    $entries=query($db,'SELECT e.id,e.project_id,e.booked_on,e.currency,e.amount_minor,e.kind,e.reversal_of,d.code debit_code,c.code credit_code FROM accounting_entries e JOIN accounting_accounts d ON d.id=e.debit_id AND d.organization_id=e.organization_id JOIN accounting_accounts c ON c.id=e.credit_id AND c.organization_id=e.organization_id LEFT JOIN finance_book_projects p ON p.project_id=e.project_id AND p.organization_id=e.organization_id LEFT JOIN finance_book_allocations a ON a.entry_id=e.id AND a.organization_id=e.organization_id WHERE e.organization_id=? AND COALESCE(p.entity_id,a.entity_id,0)=CAST(? AS BIGINT) AND e.booked_on>=? AND e.booked_on<=? ORDER BY e.id',[$org,$entity,$start,$end])->fetchAll();
    return ['period'=>['id'=>(int)$g['period_id'],'entity'=>$entity,'start'=>$start,'end'=>$end,'closed_at'=>$g['closed_at']],'report'=>$report,'payables'=>$payables,'control'=>bookPayableControl($report['trial'],$payables),'entries'=>$entries];
}
function accountantPage(PDO $db,array $u,int $id): array {
    return atomic($db,function()use($db,$u,$id){$grant=accountantGrant($db,$u,$id);$evidence=accountantEvidence($db,$grant);$fingerprint=companyHash($evidence);$reviews=query($db,'SELECT * FROM accountant_reviews WHERE grant_id=? ORDER BY id DESC LIMIT 50',[$id])->fetchAll();return compact('grant','evidence','fingerprint','reviews');});
}
function accountantSubmit(PDO $db,array $u,int $id,array $f): void {
    atomic($db,function()use($db,$u,$id,$f){$g=accountantGrant($db,$u,$id);$evidence=accountantEvidence($db,$g);$hash=companyHash($evidence);$decision=choice($f['decision']??'',['confirmed'=>'','discrepancy'=>'']);$note=word($f['note']??'',1000,'Заключение');if(!hash_equals($hash,(string)($f['fingerprint']??'')))throw new Problem('Данные изменились. Повторите проверку.',409);
        if($decision==='confirmed'){if(!$evidence['report']['entries'])throw new Problem('Пустая книга не подтверждается.',409);foreach([...array_values($evidence['report']['balances']),...array_values($evidence['control'])] as $row)if(!$row['ok'])throw new Problem('Есть расхождения.',409);}
        $old=query($db,'SELECT decision,note FROM accountant_reviews WHERE grant_id=? AND fingerprint=?',[$id,$hash])->fetch();if($old){if($old['decision']!==$decision||$old['note']!==$note)throw new Problem('Заключение уже сохранено для этого снимка.',409);return;}
        query($db,'INSERT INTO accountant_reviews(grant_id,fingerprint,decision,note,created_at) VALUES(?,?,?,?,?)',[$id,$hash,$decision,$note,time()]);auditEvent($db,['id'=>$u['id'],'organization_id'=>$g['organization_id']],null,'company.accountant.review',$id,$decision);
    });
}
function accountantAdminPage(PDO $db,array $user): array {
    $u=accountantOwner($db,$user);$org=(int)$u['organization_id'];$periods=query($db,'SELECT p.id,p.starts_on,p.ends_on,e.name FROM finance_book_periods p JOIN legal_entities e ON e.id=p.entity_id AND e.organization_id=p.organization_id WHERE p.organization_id=? ORDER BY p.starts_on DESC,p.id',[$org])->fetchAll();
    $grants=query($db,'SELECT g.*,u.email,e.name,p.starts_on,p.ends_on FROM accountant_grants g JOIN users u ON u.id=g.reviewer_id JOIN legal_entities e ON e.id=g.entity_id JOIN finance_book_periods p ON p.id=g.period_id WHERE g.organization_id=? ORDER BY g.id DESC LIMIT 100',[$org])->fetchAll();foreach($grants as &$g){$g['reviews']=query($db,'SELECT * FROM accountant_reviews WHERE grant_id=? ORDER BY id DESC LIMIT 10',[$g['id']])->fetchAll();}unset($g);return compact('periods','grants');
}

// Package contents are selected from authoritative revisions; no draft documents or tokens.
function companyClosePackage(PDO $db,array $user,int $project): array {
    return atomic($db,function()use($db,$user,$project){$u=portfolioOwner($db,$user);requireProjectRight($db,$u,$project,'finance');requireProjectRight($db,$u,$project,'legal');$p=allowedProject($db,$u,$project);$org=(int)$u['organization_id'];
        $files=[];$size=0;$issues=[];
        $attach=function(int $id,int $rev,?string $expected=null)use($db,$project,&$files,&$size,&$issues):void{
            $d=entity($db,'SELECT d.id,d.title,v.revision,v.sha256 FROM documents d JOIN document_versions v ON v.document_id=d.id WHERE d.project_id=? AND d.id=? AND v.revision=?',[$project,$id,$rev]);
            if($expected!==null&&!hash_equals($expected,$d['sha256']))throw new Problem('Контрольная сумма редакции не совпадает.',409);
            $key='document-'.$id.'-v'.$rev.'.pdf';if(isset($files[$key]))return;
            try{$bytes=retentionDocumentBytes($db,$id,$rev);}catch(Problem $e){if($e->status!==410)throw $e;$issues[]='PDF удалён по регламенту: '.$key;return;}
            $size+=strlen($bytes);if($size>24*1024*1024)throw new Problem('Пакет превышает 24 МиБ PDF. Используйте отдельные документы.',413);
            $files[$key]=['sha256'=>$d['sha256'],'bytes_base64'=>base64_encode($bytes)];
        };
        $contracts=[];foreach(query($db,'SELECT id,reference,entity_id,counterparty_id FROM contracts WHERE project_id=? AND organization_id=? ORDER BY id',[$project,$org])->fetchAll() as $c){$r=contractLatest($db,(int)$c['id'],true);if(!$r){$issues[]='Договор #'.$c['id'].' без действующей редакции';continue;}$attach((int)$r['document_id'],(int)$r['document_revision'],$r['document_hash']);
            $attachments=query($db,'SELECT document_id,document_revision,document_hash,label FROM contract_attachments WHERE project_id=? AND revision_id=? ORDER BY id',[$project,$r['id']])->fetchAll();foreach($attachments as $a)$attach((int)$a['document_id'],(int)$a['document_revision'],$a['document_hash']);
            $obligations=query($db,'SELECT id,title,due_on,state,invoice_id,plan_id FROM contract_obligations WHERE project_id=? AND revision_id=? ORDER BY id',[$project,$r['id']])->fetchAll();foreach($obligations as &$o){$o['settlement']=contractSettlement($db,$project,$o);if($o['state']==='open')$issues[]='Открытое обязательство #'.$o['id'];elseif($o['state']==='completed'&&!$o['settlement']['settled'])$issues[]='Расчёты по обязательству #'.$o['id'].' изменились';}unset($o);$activation=query($db,'SELECT * FROM contract_activation_evidence WHERE revision_id=? AND project_id=? AND contract_id=?',[$r['id'],$project,$c['id']])->fetch()?:null;if(!$activation)$issues[]='Нет сохранённого подтверждения полномочий для договора #'.$c['id'];$contracts[]=['contract'=>$c,'revision'=>$r,'activation'=>$activation,'attachments'=>$attachments,'obligations'=>$obligations];
        }
        $acts=[];foreach(query($db,"SELECT id,title FROM preparations WHERE project_id=? AND kind='acceptance' AND state='approved' ORDER BY id",[$project])->fetchAll() as $a){$r=prepApprovedAct($db,$u,$project,(int)$a['id']);$attach((int)$r['document_id'],(int)$r['document_revision'],$r['document_hash']);$acts[]=['id'=>$a['id'],'title'=>$a['title'],'revision'=>$r['revision'],'revision_id'=>$r['id'],'document_id'=>$r['document_id'],'document_revision'=>$r['document_revision'],'sha256'=>$r['document_hash'],'evidence_hash'=>$r['evidence_hash']];}
        $deliveries=query($db,"SELECT d.*,s.order_id,s.title,s.amount_minor,o.currency FROM client_deliveries d JOIN client_stages s ON s.id=d.stage_id AND s.project_id=d.project_id JOIN client_offers o ON o.id=s.offer_id WHERE d.project_id=? AND d.status='accepted' ORDER BY d.id",[$project])->fetchAll();foreach($deliveries as $d)if($d['document_id']!==null)$attach((int)$d['document_id'],(int)$d['document_revision']);
        $pending=query($db,"SELECT s.id FROM client_stages s JOIN client_offers o ON o.id=s.offer_id WHERE s.project_id=? AND o.status='accepted' AND NOT EXISTS(SELECT 1 FROM client_deliveries d WHERE d.stage_id=s.id AND d.status='accepted') ORDER BY s.id",[$project])->fetchAll(PDO::FETCH_COLUMN);foreach($pending as $id)$issues[]='Этап #'.$id.' не принят';
        $invoices=[];$totals=[];foreach(query($db,"SELECT * FROM invoices WHERE project_id=? AND organization_id=? AND state<>'draft' ORDER BY id",[$project,$org])->fetchAll() as $i){$m=invoiceMovements($db,(int)$i['id']);$b=invoiceBalance($i,$m);$c=$i['currency'];$totals[$c]??=['issued'=>0,'received'=>0,'refunded'=>0,'outstanding'=>0];if($i['state']==='issued')$totals[$c]['issued']=accountingAdd($totals[$c]['issued'],(int)$i['total_minor']);foreach(['received','refunded','outstanding'] as $k)$totals[$c][$k]=accountingAdd($totals[$c][$k],$b[$k]);if($b['outstanding']||$b['pending_receipt']||$b['pending_refund'])$issues[]='Счёт #'.$i['id'].' не закрыт расчётами';$invoices[]=['invoice'=>$i,'lines'=>query($db,'SELECT * FROM invoice_lines WHERE invoice_id=? ORDER BY id',[$i['id']])->fetchAll(),'movements'=>$m,'balance'=>$b];}
        $signed=[];foreach(query($db,"SELECT s.id,s.state,s.preparation_id,s.revision_id,s.test_mode,s.evidence_hash,s.remote_id,a.pdf_sha256,a.status_sha256,a.archived_at FROM signing_packages s JOIN signing_archive a ON a.package_id=s.id WHERE s.project_id=? AND s.state='archived' ORDER BY s.id",[$project])->fetchAll() as $s){$r=entity($db,'SELECT * FROM preparation_revisions WHERE id=? AND preparation_id=? AND project_id=?',[$s['revision_id'],$s['preparation_id'],$project]);if(!hash_equals($s['evidence_hash'],$r['evidence_hash']))throw new Problem('Снимок пакета подписи повреждён.',409);prepVerify($db,$r);$attach((int)$r['document_id'],(int)$r['document_revision'],$r['document_hash']);$a=entity($db,'SELECT * FROM signing_archive WHERE package_id=?',[$s['id']]);$key='signed-'.$s['id'].'.pdf';if(($a['storage_state']??'')==='purged'){$issues[]='Подписанный PDF удалён: '.$key;continue;}[, $bytes]=signArchive($db,$s);$size+=strlen($bytes);if($size>24*1024*1024)throw new Problem('Пакет превышает 24 МиБ PDF.',413);$files[$key]=['sha256'=>$s['pdf_sha256'],'bytes_base64'=>base64_encode($bytes)];$s['status_json']=$a['status_json'];$s['callbacks']=[];foreach(signCallbackRows($db,(int)$s['id'],(int)query($db,'SELECT COALESCE(MAX(id),0) FROM signing_callbacks WHERE package_id=?',[$s['id']])->fetchColumn()) as $cb)$s['callbacks'][]=$cb;$s['receipts']=query($db,'SELECT payload_sha256,payload,received_at FROM signing_receipts WHERE package_id=? ORDER BY id',[$s['id']])->fetchAll();foreach($s['receipts'] as $receipt)if(!hash_equals($receipt['payload_sha256'],hash('sha256',$receipt['payload'])))throw new Problem('Квитанция подписи повреждена.',409);if((int)$s['test_mode'])$issues[]='Пакет подписи #'.$s['id'].' тестовый';$signed[]=$s;}
        foreach(query($db,"SELECT id,state FROM signing_packages WHERE project_id=? AND state NOT IN ('archived','cancelled') ORDER BY id",[$project])->fetchAll() as $pendingSignature)$issues[]='Подписание #'.$pendingSignature['id'].' не завершено: '.$pendingSignature['state'];
        if(!$contracts)$issues[]='Нет действующего договора';if(!$acts&&!$deliveries)$issues[]='Нет подтверждённой приёмки';if(!$invoices)$issues[]='Нет выставленных счетов';
        $journal=query($db,'SELECT id,booked_on,currency,amount_minor,direction,reversal_of FROM cash_entries WHERE project_id=? ORDER BY id',[$project])->fetchAll();
        $ledger=query($db,'SELECT id,period_id,booked_on,currency,amount_minor,debit_id,credit_id,cash_id,reversal_of FROM accounting_entries WHERE project_id=? AND organization_id=? ORDER BY id',[$project,$org])->fetchAll();
        $bank=query($db,'SELECT a.id,a.cash_id,a.statement_id,a.row_id,a.component,a.equivalent_minor,a.variance_minor,a.rate_id,r.booked_on,s.digest statement_digest FROM bank_allocations a JOIN bank_rows r ON r.id=a.row_id AND r.statement_id=a.statement_id JOIN bank_statements s ON s.id=a.statement_id AND s.organization_id=a.organization_id WHERE a.project_id=? AND a.organization_id=? ORDER BY a.id',[$project,$org])->fetchAll();
        $businessLinks=['contracts'=>query($db,'SELECT l.*,r.document_id,r.document_revision,r.document_hash FROM business_order_contracts l JOIN contract_revisions r ON r.id=l.revision_id WHERE l.project_id=? ORDER BY l.order_id,l.revision_id',[$project])->fetchAll(),'changes'=>query($db,'SELECT * FROM business_order_changes WHERE project_id=? ORDER BY change_number',[$project])->fetchAll(),'acts'=>query($db,'SELECT l.*,r.document_id,r.document_revision,r.document_hash FROM business_order_acts l JOIN preparation_revisions r ON r.id=l.preparation_revision_id WHERE l.project_id=? ORDER BY l.preparation_revision_id',[$project])->fetchAll()];
        foreach([...$businessLinks['contracts'],...$businessLinks['acts']] as $link)$attach((int)$link['document_id'],(int)$link['document_revision'],$link['document_hash']);
        $manifest=['format'=>1,'business_links'=>$businessLinks,'project'=>['id'=>$project,'title'=>$p['title'],'organization_id'=>$org],'contracts'=>$contracts,'acts'=>$acts,'deliveries'=>$deliveries,'invoices'=>$invoices,'cash'=>$journal,'ledger'=>$ledger,'bank_allocations'=>$bank,'signed'=>$signed,'totals'=>$totals,'issues'=>$issues,'files'=>array_map(fn($f)=>$f['sha256'],$files)];
        return ['manifest'=>$manifest,'sha256'=>companyHash($manifest),'files'=>$files];
    });
}
