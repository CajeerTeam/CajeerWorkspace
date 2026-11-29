<?php
declare(strict_types=1);
namespace Workspace;
use PDO;

// Convert a brief into a draft package and a priced offer, in one transaction.
// Publishing and client acceptance remain separate explicit operations.
function clientEstimate(PDO $db,array $user,string $key,array $f): int {
    if(!preg_match('/\A[a-f0-9]{32}\z/',$key))throw new Problem('Обновите форму.');
    return atomic($db,function()use($db,$user,$key,$f){
        $u=portfolioOwner($db,$user);$o=clientOrder($db,$u,numberId($f['order_id']??0));
        $package=[];foreach(['title','scope','currency','price','advance','monthly','service_scope','payment_days'] as $name)$package[$name]=$f[$name]??'';
        // The order ID is part of the idempotency fingerprint, including on retries.
        $package['source_order']=(int)$o['id'];
        $n=freelanceCommand($db,$u,substr(hash('sha256','estimate.package:'.$key),0,32),'freelance.package',$package);
        return freelanceCommand($db,$u,substr(hash('sha256','estimate.offer:'.$key),0,32),'freelance.offer',['order_id'=>(int)$o['id'],'package_number'=>$n,'due_on'=>$f['due_on']??'','first_service_on'=>$f['first_service_on']??'']);
    });
}
function clientExperienceAction(string $kind,int $id,string $label,?string $due,string $version): array {
    return ['key'=>$kind.':'.$id,'kind'=>$kind,'id'=>$id,'label'=>$label,'due'=>$due,'version'=>$version];
}
// All input rows are already scoped to a single order. Only published client actions.
function clientExperienceActions(array $offers,array $changes,array $bills): array {
    $out=[];
    foreach($offers as $f){
        if($f['status']==='offered')$out[]=clientExperienceAction('offer',(int)$f['id'],'Согласовать предложение v'.$f['revision'],null,(string)$f['version']);
        if($f['status']!=='accepted')continue;
        foreach($f['stages'] as $s){$d=$s['deliveries'][0]??null;if($d&&$d['status']==='submitted')$out[]=clientExperienceAction('delivery',(int)$d['id'],'Принять результат: '.$s['title'],$s['due_on'],(string)$d['revision']);}
    }
    foreach($changes as $c)if($c['status']==='pending')$out[]=clientExperienceAction('change',(int)$c['number'],'Согласовать допработу: '.$c['title'],null,hash('sha256',json_encode($c,JSON_THROW_ON_ERROR)));
    foreach($bills as $b)if($b['state']==='issued'&&!$b['credited']&&$b['outstanding']>0)$out[]=clientExperienceAction('invoice',(int)$b['id'],'Оплатить счёт '.$b['number'].' — '.money($b['outstanding']).' '.$b['currency'],$b['due_on'],hash('sha256',json_encode([$b['outstanding'],$b['received'],$b['refunded'],$b['due_on'],$b['currency']],JSON_THROW_ON_ERROR)));
    usort($out,fn($a,$b)=>[ $a['due']??'9999-12-31',$a['key']]<=>[$b['due']??'9999-12-31',$b['key']]);return $out;
}
function clientExperienceData(PDO $db,array $order): array {
    $offers=clientOrderDetails($db,$order,true);$changes=pmGuestRows($db,$order);$bills=freelanceBills($db,$order,true);
    $events=[];$add=function(string $date,string $text)use(&$events){$events[]=['date'=>$date,'text'=>$text];};
    $add(gmdate('Y-m-d H:i',(int)$order['created_at']),'Получен бриф');
    $totals=[]; $accepted=[];$delivered=[];
    foreach($offers as $f){
        if($f['offered_at'])$add(gmdate('Y-m-d H:i',(int)$f['offered_at']),'Предложение v'.$f['revision'].' отправлено');
        if($f['decided_at'])$add(gmdate('Y-m-d H:i',(int)$f['decided_at']),'Предложение v'.$f['revision'].': '.OFFER_STATES[$f['status']]);
        if($f['status']==='accepted')$accepted[$f['currency']]=($accepted[$f['currency']]??0)+(int)$f['total'];
        foreach($f['stages'] as $s)foreach($s['deliveries'] as $d){if($d['status']==='accepted')$delivered[$f['currency']]=($delivered[$f['currency']]??0)+(int)$s['amount_minor'];$add(gmdate('Y-m-d H:i',(int)$d['submitted_at']),'Сдача: '.$s['title'].' v'.$d['revision']);if($d['decided_at'])$add(gmdate('Y-m-d H:i',(int)$d['decided_at']),$s['title'].': '.DELIVERY_STATES[$d['status']]);}
    }
    foreach(query($db,'SELECT number,title,created_at,decided_at,applied_at,status FROM pm_changes WHERE order_id=? AND project_id=?',[$order['id'],$order['project_id']])->fetchAll() as $c){
        $add(gmdate('Y-m-d H:i',(int)$c['created_at']),'Допработа #'.$c['number'].' предложена: '.$c['title']);
        if($c['decided_at'])$add(gmdate('Y-m-d H:i',(int)$c['decided_at']),'Допработа #'.$c['number'].': '.($c['status']==='applied'?'Принято клиентом':PM_STATES[$c['status']]));
        if($c['applied_at'])$add(gmdate('Y-m-d H:i',(int)$c['applied_at']),'Допработа #'.$c['number'].' применена');
    }
    foreach($changes as $c)if(in_array($c['status'],['accepted','applied'],true))$accepted[$c['currency']]=($accepted[$c['currency']]??0)+(int)$c['amount_minor'];
    foreach($bills as $b){
        $cur=$b['currency'];$totals[$cur]??=['received'=>0,'refunded'=>0,'outstanding'=>0];foreach(array_keys($totals[$cur]) as $k)$totals[$cur][$k]+=(int)$b[$k];
        $i=entity($db,'SELECT issued_on FROM invoices WHERE id=? AND project_id=?',[$b['id'],$order['project_id']]);
        if($i['issued_on'])$add($i['issued_on'],'Счёт '.$b['number'].' ('.match($b['slot']){'advance'=>'Аванс','balance'=>'Остаток','change'=>'Допработа',default=>'Обслуживание с '.$b['slot']} .') — '.money((int)$b['total_minor']).' '.$cur);
        foreach(invoiceMovements($db,(int)$b['id']) as $m)if($m['status']==='posted')$add($m['booked_on'],($m['kind']==='receipt'?'Оплата':'Возврат').' · '.$b['number'].' · '.money((int)$m['amount_minor']).' '.$cur);
    }
    $services=[];foreach(query($db,"SELECT a.offer_id FROM freelance_agreements a JOIN client_offers f ON f.id=a.offer_id WHERE a.order_id=? AND a.project_id=? AND f.status='accepted'",[$order['id'],$order['project_id']])->fetchAll() as $r){$a=freelanceAgreement($db,(int)$order['id'],(int)$r['offer_id']);$next=freelanceNext($db,$a);if($a['stopped_at'])$add(gmdate('Y-m-d H:i',(int)$a['stopped_at']),'Обслуживание остановлено: '.$a['title']);if($next)$services[]=['date'=>$next,'title'=>$a['title'],'amount'=>(int)$a['monthly_minor'],'currency'=>$a['currency']];}
    usort($events,fn($a,$b)=>[$b['date'],$b['text']]<=>[$a['date'],$a['text']]);usort($services,fn($a,$b)=>$a['date']<=>$b['date']);
    return ['actions'=>clientExperienceActions($offers,$changes,$bills),'events'=>$events,'accepted'=>$accepted,'delivered'=>$delivered,'totals'=>$totals,'services'=>$services];
}
function clientReminderDigest(array $order,int $guest,array $action): string {
    return hash('sha256',json_encode([(int)$order['id'],$guest,$action],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
}
function clientReminderText(array $action): string {
    return $action['label'].($action['due']?' · '.($action['kind']==='delivery'?'срок этапа':'срок оплаты').' '.$action['due']:' · срок решения не установлен').'. Откройте кабинет клиента для проверки актуального состояния.';
}
function clientReminderRecipients(PDO $db,array $order): array {
    return query($db,'SELECT c.guest_id,c.enabled,g.email,g.access_until FROM client_reminder_consent c JOIN client_order_guests l ON l.guest_id=c.guest_id AND l.order_id=c.order_id AND l.project_id=c.project_id JOIN guest_invites g ON g.id=l.guest_id AND g.project_id=l.project_id WHERE c.order_id=? AND c.project_id=? AND g.email=? AND g.accepted_at IS NOT NULL AND g.revoked_at IS NULL AND g.access_until>? AND c.enabled=1 ORDER BY c.guest_id',[$order['id'],$order['project_id'],$order['contact_email'],time()])->fetchAll();
}
function clientReminderLog(PDO $db,array $order,?int $guest=null): array {
    return query($db,'SELECT id,guest_id,action_key,body,created_at,read_at FROM client_reminder_deliveries WHERE order_id=? AND project_id=?'.($guest===null?'':' AND guest_id=?').' ORDER BY id DESC LIMIT 100',[$order['id'],$order['project_id'],...($guest===null?[]:[$guest])])->fetchAll();
}
function clientReminderSend(PDO $db,array $user,int $id,int $guest,string $actionKey,string $digest): void {
    atomic($db,function()use($db,$user,$id,$guest,$actionKey,$digest){
        $u=portfolioOwner($db,$user);$o=clientOrder($db,$u,$id);
        if(!in_array($guest,array_map('intval',array_column(clientReminderRecipients($db,$o),'guest_id')),true)||!activeGuest($db,$guest))throw new Problem('Нет действующего согласия клиента.',409);
        $action=null;foreach(clientExperienceActions(clientOrderDetails($db,$o,true),pmGuestRows($db,$o),freelanceBills($db,$o,true)) as $a)if($a['key']===$actionKey){$action=$a;break;}
        if(!$action||!hash_equals(clientReminderDigest($o,$guest,$action),$digest))throw new Problem('Состояние изменилось. Обновите предпросмотр.',409);
        $q=query($db,'INSERT INTO client_reminder_deliveries(project_id,order_id,guest_id,actor_id,action_key,fingerprint,body,created_at) VALUES(?,?,?,?,?,?,?,?) ON CONFLICT(guest_id,fingerprint) DO NOTHING',[$o['project_id'],$id,$guest,$u['id'],$actionKey,$digest,clientReminderText($action),time()]);
        if($q->rowCount())auditEvent($db,$u,(int)$o['project_id'],'client.reminder.send',$id);
    });
}
function clientReminderGuest(PDO $db,int $guest,string $handle,string $act,array $f): void {
    atomic($db,function()use($db,$guest,$handle,$act,$f){
        if(!activeGuest($db,$guest)||!query($db,'SELECT 1 FROM oidc_sessions WHERE handle=? AND guest_id=? AND revoked_at IS NULL AND expires_at>?',[$handle,$guest,time()])->fetchColumn())throw new Problem('Сессия отозвана.',403);
        $o=guestClientOrder($db,$guest);if(!$o)throw new Problem('Нет доступа к заказу.',403);
        if($act==='guest.reminder.consent'){
            $enabled=(int)choice($f['enabled']??'',['0'=>0,'1'=>1]);
            query($db,'INSERT INTO client_reminder_consent(project_id,order_id,guest_id,enabled,changed_at) VALUES(?,?,?,?,?) ON CONFLICT(guest_id) DO UPDATE SET enabled=excluded.enabled,changed_at=excluded.changed_at',[$o['project_id'],$o['id'],$guest,$enabled,time()]);
        }elseif($act==='guest.reminder.read'){
            $id=numberId($f['id']??0);entity($db,'SELECT id FROM client_reminder_deliveries WHERE id=? AND guest_id=? AND order_id=? AND project_id=?',[$id,$guest,$o['id'],$o['project_id']]);
            query($db,'UPDATE client_reminder_deliveries SET read_at=? WHERE id=? AND guest_id=? AND read_at IS NULL',[time(),$id,$guest]);
        }else throw new Problem('Недоступная операция.',403);
    });
}
