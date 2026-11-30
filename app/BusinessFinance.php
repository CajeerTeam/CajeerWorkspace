<?php
declare(strict_types=1);
namespace Workspace;
use PDO;

// Weekly allocations are distributed deterministically across calendar days, including partial weeks.
function businessMonthMinutes(int $minutes,string $week,string $start,string $end): int {
    $sum=0;$d=new \DateTimeImmutable($week,new \DateTimeZone('UTC'));
    for($i=0;$i<7;$i++,$d=$d->modify('+1 day'))if($d->format('Y-m-d')>=$start&&$d->format('Y-m-d')<=$end)$sum+=intdiv($minutes,7)+($i<$minutes%7?1:0);
    return $sum;
}
function businessAccumulate(array &$target,array $values): void {
    foreach($values as $k=>$v)$target[$k]=accountingAdd($target[$k]??0,$v);
}
function businessHours(PDO $db,int $p,string $month,string $end,string $today): array {
    $out=['plan'=>0,'actual'=>0,'approved'=>0,'allocated_users_weeks'=>0];
    $first=(new \DateTimeImmutable($month))->modify('-6 days')->format('Y-m-d');
    foreach(query($db,'SELECT week_on,minutes FROM project_availability WHERE project_id=? AND week_on>=? AND week_on<=?',[$p,$first,$end])->fetchAll() as $a){$out['plan']=accountingAdd($out['plan'],businessMonthMinutes((int)$a['minutes'],$a['week_on'],$month,$end));$out['allocated_users_weeks']++;}
    foreach(query($db,"SELECT s.status,SUM(e.minutes) minutes FROM time_entries e JOIN timesheets s ON s.id=e.sheet_id AND s.project_id=e.project_id WHERE e.project_id=? AND e.worked_on>=? AND e.worked_on<=? GROUP BY s.status",[$p,$month,min($end,$today)])->fetchAll() as $r){$n=bookReportInteger($r['minutes']);$out['actual']=accountingAdd($out['actual'],$n);if($r['status']==='approved')$out['approved']=accountingAdd($out['approved'],$n);}
    return $out;
}
function businessOverview(PDO $db,array $user,string $month,string $horizon): array {
    $today=gmdate('Y-m-d');portfolioPeriod($month,$horizon,$today);$end=(new \DateTimeImmutable($month))->format('Y-m-t');
    return atomic($db,function()use($db,$user,$month,$horizon,$today,$end){
        $u=portfolioOwner($db,$user);$org=(int)$u['organization_id'];$groups=[];
        $entities=array_column(query($db,'SELECT id,name FROM legal_entities WHERE organization_id=? ORDER BY name,id',[$org])->fetchAll(),'name','id');
        foreach(rightProjects($db,$u,'finance') as $id=>$title){$p=(int)$id;$eid=bookProjectEntity($db,$p)??0;$r=econReport($db,$p,$month,$horizon,$today);$hours=businessHours($db,$p,$month,$end,$today);
            $groups[$eid]??=['name'=>$entities[$eid]??'Без закреплённого юрлица','hours'=>[],'money'=>[],'projects'=>[]];$g=&$groups[$eid];businessAccumulate($g['hours'],$hours);$money=[];
            foreach($r['totals'] as $c=>$t){$b=$r['budgets'][$c]??null;$row=[];foreach(['revenue','labor','direct','margin','unknown','cash_in','cash_out','current','forecast_in','forecast_out'] as $k)$row[$k]=(int)$t[$k];
                $row['budget_revenue']=(int)($b['revenue_minor']??0);$row['budget_labor']=(int)($b['labor_minor']??0);$row['budget_direct']=(int)($b['direct_minor']??0);$row['budget_margin']=accountingAdd(accountingAdd($row['budget_revenue'],-$row['budget_labor']),-$row['budget_direct']);$row['budget_count']=$b?1:0;
                
                // Remove invoice expectations from the project forecast; issuer-level debt is calculated separately.
                foreach($r['forecast'] as $f)if($f['kind']==='invoice'&&$f['currency']===$c){$row['forecast_in']=accountingAdd($row['forecast_in'],-$f['remaining']);}
                $row['missing_budget']=!$b&&array_filter($row)?1:0; if(!$b&&!array_filter($row))continue;
                $money[$c]=$row; $g['money'][$c]??=[];businessAccumulate($g['money'][$c],$row);
            }
            $g['projects'][]=['id'=>$p,'title'=>$title,'hours'=>$hours,'money'=>$money,'missing_minutes'=>$r['missingMinutes'],'missing_revenue_minutes'=>$r['missingRevenueMinutes'],'unknown_count'=>$r['unknownCount'],'mode'=>$r['settings']['mode'],'fixed_count'=>$r['fixedCount']];unset($g);
        }
        // Issued invoice debt is attributed to the issuer even when the project is not assigned to a book.
        foreach(query($db,"SELECT * FROM invoices WHERE organization_id=? AND state='issued' AND issued_on<=? ORDER BY id",[$org,$today])->fetchAll() as $i){$eid=(int)$i['entity_id'];$g=&$groups[$eid];$g??=['name'=>$entities[$eid],'hours'=>[],'money'=>[],'projects'=>[]];$c=$i['currency'];$g['invoice_debt'][$c]??=['outstanding'=>0,'due'=>0];$b=invoiceBalance($i,array_values(array_filter(invoiceMovements($db,(int)$i['id']),fn($m)=>$m['booked_on']<=$today)));$g['invoice_debt'][$c]['outstanding']=accountingAdd($g['invoice_debt'][$c]['outstanding'],$b['outstanding']);if($i['due_on']<=$horizon)$g['invoice_debt'][$c]['due']=accountingAdd($g['invoice_debt'][$c]['due'],$b['outstanding']);unset($g);}
        foreach($entities as $eid=>$name){$groups[$eid]??=['name'=>$name,'hours'=>[],'money'=>[],'projects'=>[]];$groups[$eid]['payable']=bookPayableAt($db,(int)$eid,$today)['totals'];foreach(query($db,"SELECT b.currency,SUM(b.amount_minor-COALESCE(m.paid,0)) outstanding FROM supplier_bills b LEFT JOIN accounting_entries j ON j.id=b.cancelled_entry_id LEFT JOIN (SELECT s.bill_id,SUM(CASE WHEN s.kind='payment' THEN r.amount_minor ELSE -r.amount_minor END) paid FROM supplier_payments s JOIN payment_requests r ON r.id=s.request_id WHERE r.status='posted' AND r.booked_on<=? GROUP BY s.bill_id) m ON m.bill_id=b.id WHERE b.entity_id=? AND b.booked_on<=? AND b.due_on<=? AND (j.id IS NULL OR j.booked_on>?) GROUP BY b.currency",[$today,$eid,$today,$horizon,$today])->fetchAll() as $bill)$groups[$eid]['supplier_due'][$bill['currency']]=bookReportInteger($bill['outstanding']);$trial=bookTrial($db,$org,(int)$eid,$month,$today);foreach($trial as $c=>$accounts)if(isset($accounts['1000']))$groups[$eid]['ledger_cash'][$c]=$accounts['1000']['closing'];}
        $unassigned=bookTrial($db,$org,0,$month,$today);foreach($unassigned as $c=>$accounts)if(isset($accounts['1000'])){$groups[0]??=['name'=>'Без закреплённого юрлица','hours'=>[],'money'=>[],'projects'=>[]];$groups[0]['ledger_cash'][$c]=$accounts['1000']['closing'];}
        foreach($groups as &$g)foreach($g['ledger_cash']??[] as $c=>$cash){$g['committed_closing'][$c]=accountingAdd(accountingAdd($cash,$g['invoice_debt'][$c]['due']??0),-($g['supplier_due'][$c]??0));}unset($g);
        ksort($groups);return compact('groups','month','horizon','today','end');
    });
}
function businessRights(PDO $db,array $user,int $p): array {
    $u=organizationUser($db,$user);if(!mfaFresh()||(staffHandle()!==null&&!staffSessionValid($db,$u)))throw new Problem('Подтвердите второй фактор.',403);
    $role=projectRole($db,$u,$p);$finance=roleAllows($role,'finance');$legal=roleAllows($role,'legal');if(!$finance&&!$legal)throw new Problem('Нет финансового или юридического доступа к проекту.',403);
    return [$u,$finance,$legal];
}
function businessLink(PDO $db,array $user,int $p,int $order,string $key,array $f): int {
    $kind=choice($f['kind']??'',['contract'=>'','change'=>'','act'=>'']);$rev=numberId($f['revision']??0);$object=$kind==='contract'?0:numberId($f['object']??0);$delivery=$kind==='act'?numberId($f['delivery']??0):null;$reason=word($f['reason']??'',500,'Основание');
    return atomic($db,function()use($db,$user,$p,$order,$key,$kind,$rev,$object,$delivery,$reason){$u=portfolioOwner($db,$user);requireProjectRight($db,$u,$p,'legal');requireProjectRight($db,$u,$p,'finance');
        $o=entity($db,'SELECT * FROM client_orders WHERE project_id=? AND organization_id=? AND id=?',[$p,$u['organization_id'],$order]);
        $r=entity($db,'SELECT r.*,c.entity_id,c.counterparty_id FROM contract_revisions r JOIN contracts c ON c.id=r.contract_id AND c.project_id=r.project_id WHERE r.project_id=? AND c.organization_id=? AND r.id=? AND r.activated_at IS NOT NULL',[$p,$u['organization_id'],$rev]);
        if((int)$o['counterparty_id']!==(int)$r['counterparty_id'])throw new Problem('Контрагент договора не совпадает с заказом.',409);bookCheckEntity($db,$p,(int)$r['entity_id']);
        $actor=(int)$u['id'];$now=time();if(!preg_match('/\A[a-f0-9]{32}\z/',$key))throw new Problem('Обновите форму.');$hash=companyHash([$u['organization_id'],$p,$order,$kind,$rev,$object,$delivery,$reason]);$old=query($db,'SELECT fingerprint,object_id FROM action_log WHERE actor_id=? AND request_key=?',[$actor,$key])->fetch();if($old){if(!hash_equals($old['fingerprint'],$hash))throw new Problem('Повтор изменённого запроса.',409);return (int)$old['object_id'];}
        if($kind==='contract'){
            if(query($db,'SELECT 1 FROM business_order_contracts WHERE (order_id=? AND contract_id<>?) OR (contract_id=? AND order_id<>?)',[$order,$r['contract_id'],$r['contract_id'],$order])->fetchColumn())throw new Problem('Договор или заказ уже связан с другой карточкой.',409);
            query($db,'INSERT INTO business_order_contracts(project_id,order_id,contract_id,revision_id,actor_id,created_at,reason) VALUES(?,?,?,?,?,?,?) ON CONFLICT(order_id,revision_id) DO NOTHING',[$p,$order,$r['contract_id'],$rev,$actor,$now,$reason]);
        }else{
            entity($db,'SELECT revision_id FROM business_order_contracts WHERE project_id=? AND order_id=? AND revision_id=?',[$p,$order,$rev]);
            if($kind==='change'){
                $change=entity($db,"SELECT * FROM pm_changes WHERE project_id=? AND order_id=? AND number=? AND status='applied'",[$p,$order,$object]);if($change['currency']!==$r['currency'])throw new Problem('Валюта изменения отличается от договора.',409);
                $existing=query($db,'SELECT order_id,revision_id FROM business_order_changes WHERE project_id=? AND change_number=?',[$p,$object])->fetch();if($existing&&((int)$existing['order_id']!==$order||(int)$existing['revision_id']!==$rev))throw new Problem('Изменение уже связано с другой редакцией.',409);
                query($db,'INSERT INTO business_order_changes VALUES(?,?,?,?,?,?,?) ON CONFLICT(project_id,change_number) DO NOTHING',[$p,$order,$rev,$object,$actor,$now,$reason]);
            }else{
                $a=prepApprovedAct($db,$u,$p,$object);$d=entity($db,"SELECT d.id,d.stage_id FROM client_deliveries d JOIN client_stages s ON s.id=d.stage_id AND s.project_id=d.project_id WHERE d.project_id=? AND s.order_id=? AND d.id=? AND d.status='accepted'",[$p,$order,$delivery]);
                if(query($db,'SELECT 1 FROM business_order_acts WHERE preparation_id=? AND (order_id<>? OR delivery_id<>?)',[$object,$order,$delivery])->fetchColumn())throw new Problem('Акт уже относится к другой приёмке.',409);
                $existing=query($db,'SELECT * FROM business_order_acts WHERE preparation_revision_id=?',[$a['id']])->fetch();if($existing&&(int)$existing['revision_id']!==$rev)throw new Problem('Редакция акта уже связана с другим договором.',409);
                query($db,'INSERT INTO business_order_acts VALUES(?,?,?,?,?,?,?,?,?,?) ON CONFLICT(preparation_revision_id) DO NOTHING',[$p,$order,$rev,$object,$a['id'],$delivery,$d['stage_id'],$actor,$now,$reason]);
            }
        }
        query($db,'INSERT INTO action_log(actor_id,request_key,fingerprint,action,object_id) VALUES(?,?,?,?,?)',[$actor,$key,$hash,'business.link',$order]);auditEvent($db,$u,$p,'business.link',$order,$kind.' #'.$rev.' / '.$object.' · '.$reason);return $order;
    });
}
function businessTrace(PDO $db,array $user,?int $p,?int $order): array {
    return atomic($db,function()use($db,$user,$p,$order){
        $u=organizationUser($db,$user);if(!mfaFresh()||(staffHandle()!==null&&!staffSessionValid($db,$u)))throw new Problem('Подтвердите второй фактор.',403);
        $options=rightProjects($db,$u,'finance')+rightProjects($db,$u,'legal');if(!$options)throw new Problem('Нет доступа к разделу.',403);
        $orders=[];$trace=null;$finance=false;$legal=false;$owner=false;
        if($p!==null){[$u,$finance,$legal]=businessRights($db,$u,$p);$owner=$u['role']==='owner';$orders=array_column(query($db,'SELECT id,title FROM client_orders WHERE project_id=? AND organization_id=? ORDER BY id DESC',[$p,$u['organization_id']])->fetchAll(),'title','id');}
        if($order!==null){if($p===null||!isset($orders[$order]))throw new Problem('Заказ не найден.',404);
            $contracts=query($db,'SELECT l.*,r.revision,r.currency,r.document_id,r.document_revision,r.activated_at,c.reference,c.entity_id FROM business_order_contracts l JOIN contract_revisions r ON r.id=l.revision_id AND r.project_id=l.project_id JOIN contracts c ON c.id=l.contract_id AND c.project_id=l.project_id WHERE l.project_id=? AND l.order_id=? ORDER BY r.revision',[$p,$order])->fetchAll();
            $changes=query($db,'SELECT m.number,m.title,m.status,m.currency,m.amount_minor,m.invoice_id,m.applied_at,m.proposed_scope,l.revision_id,l.reason FROM pm_changes m LEFT JOIN business_order_changes l ON l.project_id=m.project_id AND l.change_number=m.number WHERE m.project_id=? AND m.order_id=? ORDER BY m.number',[$p,$order])->fetchAll();
            $deliveries=query($db,'SELECT d.id,d.revision,d.status,d.decided_at,d.accepted_minutes,d.document_id,d.document_revision,s.title,s.id stage_id FROM client_deliveries d JOIN client_stages s ON s.id=d.stage_id AND s.project_id=d.project_id WHERE d.project_id=? AND s.order_id=? ORDER BY s.id,d.revision',[$p,$order])->fetchAll();
            $acts=query($db,'SELECT l.*,r.revision,r.document_id,r.document_revision,c.title FROM business_order_acts l JOIN preparation_revisions r ON r.id=l.preparation_revision_id JOIN preparations c ON c.id=l.preparation_id WHERE l.project_id=? AND l.order_id=? ORDER BY l.preparation_id,r.revision',[$p,$order])->fetchAll();
            // Collect only explicit invoice relationships. Contract obligations carry their pinned revision.
            $sources=[];foreach(query($db,'SELECT b.invoice_id,b.slot FROM freelance_bills b JOIN freelance_agreements a ON a.offer_id=b.offer_id AND a.project_id=b.project_id WHERE a.project_id=? AND a.order_id=? ORDER BY b.invoice_id',[$p,$order])->fetchAll() as $b)$sources[(int)$b['invoice_id']][]='Предложение: '.$b['slot'];
            foreach($changes as $m)if($m['invoice_id']!==null)$sources[(int)$m['invoice_id']][]='Изменение #'.$m['number'];
            foreach(query($db,'SELECT o.invoice_id,o.id,o.revision_id FROM contract_obligations o JOIN business_order_contracts l ON l.project_id=o.project_id AND l.revision_id=o.revision_id AND l.contract_id=o.contract_id WHERE l.project_id=? AND l.order_id=? AND o.invoice_id IS NOT NULL ORDER BY o.id',[$p,$order])->fetchAll() as $o)$sources[(int)$o['invoice_id']][]='Обязательство #'.$o['id'].' / редакция #'.$o['revision_id'];
            $invoices=[];foreach($sources as $id=>$links){$i=entity($db,'SELECT * FROM invoices WHERE project_id=? AND organization_id=? AND id=?',[$p,$u['organization_id'],$id]);$row=['id'=>$id,'sources'=>$links,'entity_conflict'=>false];foreach($contracts as $contract)if((int)$contract['entity_id']!==(int)$i['entity_id'])$row['entity_conflict']=true;if($finance){$row['invoice']=array_intersect_key($i,array_flip(['id','entity_id','number_year','number_seq','state','total_minor','currency','due_on']));$row['movements']=invoiceMovements($db,$id);$row['balance']=invoiceBalance($i,$row['movements']);foreach($row['movements'] as &$m){$m['ledger']=[];if($m['cash_entry_id']!==null)$m['ledger']=query($db,'SELECT e.id,e.booked_on,e.amount_minor,e.currency,e.reversal_of,d.code debit,c.code credit,fp.closed_at,(SELECT MAX(bp.closed_at) FROM finance_book_periods bp JOIN finance_book_projects bpj ON bpj.entity_id=bp.entity_id AND bpj.organization_id=bp.organization_id WHERE bpj.project_id=e.project_id AND bp.organization_id=e.organization_id AND bp.starts_on<=e.booked_on AND bp.ends_on>=e.booked_on) book_closed_at FROM accounting_entries e JOIN accounting_accounts d ON d.id=e.debit_id AND d.organization_id=e.organization_id JOIN accounting_accounts c ON c.id=e.credit_id AND c.organization_id=e.organization_id JOIN accounting_periods fp ON fp.id=e.period_id AND fp.organization_id=e.organization_id WHERE e.organization_id=? AND e.project_id=? AND (e.cash_id=? OR e.reversal_of IN (SELECT id FROM accounting_entries WHERE organization_id=? AND project_id=? AND cash_id=?)) ORDER BY e.id',[$u['organization_id'],$p,$m['cash_entry_id'],$u['organization_id'],$p,$m['cash_entry_id']])->fetchAll();}unset($m);}$invoices[]=$row;}
            $candidates=[];$actOptions=[];if($owner){$candidates=query($db,'SELECT r.id,r.revision,c.reference FROM contract_revisions r JOIN contracts c ON c.id=r.contract_id JOIN client_orders o ON o.project_id=c.project_id AND o.counterparty_id=c.counterparty_id AND o.organization_id=c.organization_id WHERE o.id=? AND c.project_id=? AND r.activated_at IS NOT NULL ORDER BY c.id,r.revision',[$order,$p])->fetchAll();$actOptions=query($db,"SELECT id,title FROM preparations WHERE project_id=? AND kind='acceptance' AND state='approved' ORDER BY id",[$p])->fetchAll();}
            // No legal document metadata or scope in finance-only responses; no monetary amounts in legal-only responses.
            if(!$legal){foreach($contracts as &$c)$c=array_intersect_key($c,array_flip(['revision_id','contract_id','revision']));unset($c);foreach($changes as &$c)unset($c['proposed_scope'],$c['reason']);unset($c);foreach($deliveries as &$d)unset($d['document_id'],$d['document_revision']);unset($d);}
            if(!$finance){foreach($invoices as &$invoice)unset($invoice['entity_conflict']);unset($invoice);foreach($changes as &$c)unset($c['amount_minor'],$c['currency']);unset($c);}
            $trace=compact('contracts','changes','deliveries','acts','invoices','candidates','actOptions');
        }
        return compact('options','orders','p','order','trace','finance','legal','owner');
    });
}

// Exact historical approved act, never silently replaced by the current revision.
function businessActBytes(PDO $db,array $user,int $p,int $order,int $revision): string {
    return atomic($db,function()use($db,$user,$p,$order,$revision){[$u]=businessRights($db,$user,$p);
        $r=entity($db,"SELECT r.* FROM business_order_acts l JOIN preparation_revisions r ON r.id=l.preparation_revision_id AND r.project_id=l.project_id AND r.preparation_id=l.preparation_id WHERE l.project_id=? AND l.order_id=? AND l.preparation_revision_id=? AND r.kind='acceptance'",[$p,$order,$revision]);
        $approve=entity($db,"SELECT * FROM preparation_events WHERE project_id=? AND revision_id=? AND decision='approve' ORDER BY id DESC LIMIT 1",[$p,$revision]);
        $legal=entity($db,"SELECT * FROM preparation_events WHERE project_id=? AND revision_id=? AND decision='legal_accept' AND id<? ORDER BY id DESC LIMIT 1",[$p,$revision,$approve['id']]);
        $route=json_decode($approve['route_snapshot'],true,16,JSON_THROW_ON_ERROR);
        if(!is_array($route)||!array_is_list($route)||count($route)!==3||count(array_unique($route))!==3||(int)$approve['actor_id']!==(int)$route[2]||(int)$legal['actor_id']!==(int)$route[1]||!hash_equals($approve['route_snapshot'],$legal['route_snapshot'])||!hash_equals($r['evidence_hash'],$approve['evidence_hash'])||!hash_equals($r['evidence_hash'],$legal['evidence_hash']))throw new Problem('История согласования акта повреждена.',409);
        prepVerify($db,$r);$bytes=retentionDocumentBytes($db,(int)$r['document_id'],(int)$r['document_revision']);retentionLog($db,(int)$r['document_id'],(int)$r['document_revision'],null,(int)$u['id'],null,null,'approved_act',$bytes);return $bytes;
    });
}
