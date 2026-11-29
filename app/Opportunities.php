<?php
declare(strict_types=1);
namespace Workspace;
use PDO;

const OPPORTUNITY_DECISIONS=['pending'=>'На оценке','respond'=>'Откликнуться','skip'=>'Пропустить'];
function opportunityUser(PDO $db,array $user): array {
    $u=organizationUser($db,$user);
    if(!in_array($u['role'],['owner','manager','developer'],true)||!mfaFresh())throw new Problem('Нужны рабочая роль и свежий второй фактор.',403);
    if(staffHandle()!==null&&!staffSessionValid($db,$u))throw new Problem('Сессия отозвана.',403);
    return $u;
}
function opportunityScope(array $u,string $alias='o'): array {
    return [$alias.'.organization_id=?'.($u['role']==='owner'?'':" AND ($alias.created_by=? OR $alias.responsible_id=?)"),$u['role']==='owner'?[$u['organization_id']]:[$u['organization_id'],$u['id'],$u['id']]];
}
function opportunityCard(PDO $db,array $u,int $id): array {
    [$where,$args]=opportunityScope($u);
    return entity($db,"SELECT o.* FROM market_opportunities o WHERE o.id=? AND $where",[$id,...$args]);
}
function opportunityMembers(PDO $db,array $u): array {
    return query($db,"SELECT u.id,u.name FROM users u JOIN organization_members m ON m.user_id=u.id WHERE m.organization_id=? AND u.enabled=1 AND m.role IN ('owner','manager','developer') ORDER BY u.name,u.id",[$u['organization_id']])->fetchAll();
}
function opportunityResponsible(PDO $db,array $u,mixed $id): int {
    $id=numberId($id);
    if(!in_array($id,array_map('intval',array_column(opportunityMembers($db,$u),'id')),true))throw new Problem('Выберите действующего участника организации.',422);
    return $id;
}
function opportunityTerms(array $f): array {
    $brief=criteriaText($f['brief']??'');$scope=criteriaText($f['scope']??'');
    if(preg_match_all('/./us',$scope)>2000)throw new Problem('Объём работ: до 2000 символов.');
    $price=moneyMinor($f['price']??'');$advance=freelanceOptionalMoney($f['advance']??'0');
    if($advance>$price)throw new Problem('Аванс превышает стоимость.');
    $due=calendarDate($f['due_on']??'');if($due<gmdate('Y-m-d'))throw new Problem('Срок сдачи уже прошёл.');
    return [$brief,$scope,choice($f['currency']??'',array_flip(CURRENCIES)),$price,$advance,$due,workloadInt($f['payment_days']??'',1,90)];
}
function opportunityHistory(PDO $db,array $u,int $id,string $act,string $detail,int $now): void {
    query($db,'INSERT INTO market_opportunity_history(opportunity_id,actor_id,action,detail,created_at) VALUES(?,?,?,?,?)',[$id,$u['id'],$act,$detail,$now]);
    auditEvent($db,$u,null,$act,$id);
}
function opportunityLatest(PDO $db,int $id): ?array {
    return query($db,'SELECT * FROM market_opportunity_terms WHERE opportunity_id=? ORDER BY revision DESC LIMIT 1',[$id])->fetch()?:null;
}
function opportunityRecordRequest(PDO $db,array $u,string $key,string $digest,string $act,int $id): int {
    query($db,'INSERT INTO action_log(actor_id,request_key,fingerprint,action,object_id) VALUES(?,?,?,?,?)',[$u['id'],$key,$digest,$act,$id]);return $id;
}
function opportunityCommand(PDO $db,array $user,string $key,string $act,array $f): int {
    if(!preg_match('/\A[a-f0-9]{32}\z/',$key))throw new Problem('Обновите форму.');
    unset($f['csrf'],$f['request_key']);ksort($f);
    return atomic($db,function()use($db,$user,$key,$act,$f){
        $u=opportunityUser($db,$user);$org=(int)$u['organization_id'];$now=time();
        if(in_array($act,['opportunity.agree','opportunity.reopen','opportunity.convert'],true))portfolioOwner($db,$u);
        $digest=hash('sha256',json_encode([$org,$act,$f],JSON_THROW_ON_ERROR));
        $old=query($db,'SELECT fingerprint,object_id FROM action_log WHERE actor_id=? AND request_key=?',[$u['id'],$key])->fetch();
        if($old){if(!hash_equals($old['fingerprint'],$digest))throw new Problem('Повторный запрос изменён.',409);opportunityCard($db,$u,(int)$old['object_id']);return (int)$old['object_id'];}
        if($act==='opportunity.create'){
            $topic=marketTopicFor($db,$u,numberId($f['topic']??0));
            $existing=query($db,'SELECT id FROM market_opportunities WHERE organization_id=? AND topic_id=?',[$org,$topic['id']])->fetchColumn();
            if($existing!==false){$id=(int)$existing;opportunityCard($db,$u,$id);return opportunityRecordRequest($db,$u,$key,$digest,$act,$id);}
            $due=calendarDate($f['reply_due_on']??'');$responsible=opportunityResponsible($db,$u,$f['responsible_id']??$u['id']);
            if($u['role']!=='owner'&&$responsible!==(int)$u['id'])throw new Problem('Назначение другого участника доступно владельцу.',403);
            preg_match('/^.{1,180}/us',$topic['display_title'],$title);
            $id=insertId($db,'INSERT INTO market_opportunities(organization_id,topic_id,title,source_url,created_by,responsible_id,reply_due_on,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?)',[$org,$topic['id'],$title[0],$topic['url'],$u['id'],$responsible,$due,$now,$now]);
            $detail='Создана карточка из темы #'.$topic['id'].'; ответственный #'.$responsible.'; срок '.$due;
        }else{
            $id=numberId($f['id']??0);$o=opportunityCard($db,$u,$id);
            $converted=query($db,'SELECT order_id FROM market_opportunity_conversions WHERE opportunity_id=?',[$id])->fetchColumn();
            if($act==='opportunity.convert'){
                portfolioOwner($db,$u);
                if($converted!==false)return opportunityRecordRequest($db,$u,$key,$digest,$act,$id);
            }
            if($converted!==false)throw new Problem('Возможность уже преобразована в заказ.',409);
            clientVersion($o,numberId($f['version']??0));
            $agreed=query($db,'SELECT * FROM market_opportunity_agreements WHERE opportunity_id=?',[$id])->fetch();
            $latest=opportunityLatest($db,$id);
            if($act==='opportunity.assign'){
                $responsible=opportunityResponsible($db,$u,$f['responsible_id']??0);$due=calendarDate($f['reply_due_on']??'');
                if($u['role']!=='owner'&&$responsible!==(int)$o['responsible_id'])throw new Problem('Переназначение доступно владельцу.',403);
                query($db,'UPDATE market_opportunities SET responsible_id=?,reply_due_on=? WHERE id=?',[$responsible,$due,$id]);$detail='Ответственный #'.$responsible.'; срок '.$due;
            }elseif($act==='opportunity.decide'){
                if($agreed)throw new Problem('Сначала отзовите согласование брифа.',409);
                $decision=choice($f['decision']??'',OPPORTUNITY_DECISIONS);$note=word($f['note']??'',800,'Причина решения');
                query($db,'UPDATE market_opportunities SET decision=? WHERE id=?',[$decision,$id]);$detail=OPPORTUNITY_DECISIONS[$decision].': '.$note;
            }elseif($act==='opportunity.terms'){
                if($o['decision']!=='respond'||$agreed)throw new Problem('Выберите отклик и отзовите прежнее согласование перед новой редакцией.',409);
                $revision=1+(int)($latest['revision']??0);$terms=opportunityTerms($f);
                query($db,'INSERT INTO market_opportunity_terms(opportunity_id,revision,author_id,created_at,brief,scope,currency,price_minor,advance_minor,due_on,payment_days) VALUES(?,?,?,?,?,?,?,?,?,?,?)',[$id,$revision,$u['id'],$now,...$terms]);$detail='Редакция условий v'.$revision;
            }elseif($act==='opportunity.agree'){
                portfolioOwner($db,$u);
                if($o['decision']!=='respond'||$agreed||!$latest||(int)$latest['revision']!==numberId($f['revision']??0))throw new Problem('Выберите актуальную несогласованную редакцию.',409);
                $project=allowedProject($db,$u,numberId($f['project_id']??0));if($project['kind']!=='client')throw new Problem('Выберите клиентский проект.');
                $contact=entity($db,'SELECT id FROM counterparty_contacts WHERE organization_id=? AND id=?',[$org,numberId($f['contact_id']??0)]);
                $evidence=criteriaText($f['evidence']??'');if(preg_match_all('/./us',$evidence)>2000)throw new Problem('Подтверждение: до 2000 символов.');
                if(($f['confirmed']??'')!=='yes')throw new Problem('Подтвердите согласование с клиентом.');
                query($db,'INSERT INTO market_opportunity_agreements(opportunity_id,organization_id,revision,project_id,contact_id,agreed_by,agreed_at,evidence) VALUES(?,?,?,?,?,?,?,?)',[$id,$org,$latest['revision'],$project['id'],$contact['id'],$u['id'],$now,$evidence]);
                $detail='Согласована v'.$latest['revision'].'; проект #'.$project['id'].'; контакт #'.$contact['id'].': '.$evidence;
            }elseif($act==='opportunity.reopen'){
                portfolioOwner($db,$u);if(!$agreed)throw new Problem('Нет согласования.',409);
                $detail='Отозвана v'.$agreed['revision'].': '.word($f['note']??'',800,'Причина');
                query($db,'DELETE FROM market_opportunity_agreements WHERE opportunity_id=?',[$id]);
            }elseif($act==='opportunity.convert'){
                if(!$agreed||!$latest||(int)$agreed['revision']!==(int)$latest['revision']||$o['decision']!=='respond')throw new Problem('Сначала согласуйте текущий бриф.',409);
                if($latest['due_on']<gmdate('Y-m-d'))throw new Problem('Срок сдачи прошёл; согласуйте новую редакцию.',409);
                $base=hash('sha256','opportunity:'.$org.':'.$id.':'.$agreed['revision']);
                $order=clientCommand($db,$u,substr(hash('sha256',$base.':order'),0,32),'client.request',['project_id'=>$agreed['project_id'],'contact_id'=>$agreed['contact_id'],'title'=>$o['title'],'request_text'=>$latest['brief']]);
                clientEstimate($db,$u,substr(hash('sha256',$base.':estimate'),0,32),['order_id'=>$order,'title'=>$o['title'],'scope'=>$latest['scope'],'currency'=>$latest['currency'],'price'=>money((int)$latest['price_minor'],false),'advance'=>money((int)$latest['advance_minor'],false),'monthly'=>'0','service_scope'=>'','payment_days'=>(string)$latest['payment_days'],'due_on'=>$latest['due_on'],'first_service_on'=>'']);
                $offer=entity($db,'SELECT id FROM client_offers WHERE order_id=? AND revision=1',[$order]);
                query($db,'INSERT INTO market_opportunity_conversions(opportunity_id,organization_id,order_id,offer_id,converted_by,converted_at) VALUES(?,?,?,?,?,?)',[$id,$org,$order,$offer['id'],$u['id'],$now]);
                $detail='Из v'.$latest['revision'].' создан заказ #'.$order.' и предложение #'.$offer['id'];
            }else throw new Problem('Неизвестная операция.');
            query($db,'UPDATE market_opportunities SET version=version+1,updated_at=? WHERE id=?',[$now,$id]);
        }
        opportunityHistory($db,$u,$id,$act,$detail,$now);
        return opportunityRecordRequest($db,$u,$key,$digest,$act,$id);
    });
}
function opportunityPage(PDO $db,array $user,?int $id,?int $before,string $filter): array {
    $u=opportunityUser($db,$user);[$scope,$args]=opportunityScope($u);
    $members=array_column(opportunityMembers($db,$u),'name','id');$owner=$u['role']==='owner';
    if($id===null){
        $filter=choice($filter,[''=>'Все']+OPPORTUNITY_DECISIONS+['converted'=>'Заказ создан','overdue'=>'Просрочен ответ']);
        if($filter==='converted')$scope.=' AND c.order_id IS NOT NULL';
        elseif($filter==='overdue'){$scope.=" AND c.order_id IS NULL AND o.decision='pending' AND o.reply_due_on<?";$args[]=gmdate('Y-m-d');}
        elseif($filter!==''){$scope.=' AND c.order_id IS NULL AND o.decision=?';$args[]=$filter;}
        if($before!==null){$scope.=' AND o.id<?';$args[]=$before;}
        $rows=query($db,"SELECT o.*,c.order_id,a.revision agreed_revision FROM market_opportunities o LEFT JOIN market_opportunity_conversions c ON c.opportunity_id=o.id LEFT JOIN market_opportunity_agreements a ON a.opportunity_id=o.id WHERE $scope ORDER BY o.id DESC LIMIT 51",$args)->fetchAll();
        return ['cards'=>array_slice($rows,0,50),'next'=>count($rows)>50?(int)$rows[49]['id']:null,'filter'=>$filter,'members'=>$members];
    }
    $card=opportunityCard($db,$u,$id);$terms=query($db,'SELECT * FROM market_opportunity_terms WHERE opportunity_id=? ORDER BY revision DESC',[$id])->fetchAll();
    $agreement=query($db,'SELECT * FROM market_opportunity_agreements WHERE opportunity_id=?',[$id])->fetch()?:null;
    $conversion=query($db,'SELECT * FROM market_opportunity_conversions WHERE opportunity_id=?',[$id])->fetch()?:null;
    $history=query($db,'SELECT h.*,u.name FROM market_opportunity_history h JOIN users u ON u.id=h.actor_id WHERE h.opportunity_id=? ORDER BY h.id DESC LIMIT 100',[$id])->fetchAll();
    $projects=$owner?array_column(query($db,"SELECT id,title FROM projects WHERE organization_id=? AND kind='client' ORDER BY title,id",[$u['organization_id']])->fetchAll(),'title','id'):[];
    $contacts=[];if($owner)foreach(query($db,'SELECT c.id,c.name,p.name party FROM counterparty_contacts c JOIN counterparties p ON p.id=c.counterparty_id WHERE c.organization_id=? ORDER BY p.name,c.name,c.id',[$u['organization_id']]) as $c)$contacts[$c['id']]=$c['party'].' — '.$c['name'];
    return compact('card','terms','agreement','conversion','history','members','owner','projects','contacts');
}
