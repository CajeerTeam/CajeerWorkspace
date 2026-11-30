<?php
declare(strict_types=1);
namespace Workspace;
use PDO;

// A presentation mode is not a role or an authorization grant.
function todayModes(array $u): array {
    return WORK_MODES;
}
function todayMode(array $u,mixed $requested): string {
    $m=todayModes($u);
    if($requested!==null)return choice($requested,$m);
    return match($u['role']){'owner'=>'company','manager'=>'team',default=>'developer'};
}
function todayCard(string $kind,array $r,string $reason,?string $due,string $next,string $href,string $dueLabel='Срок'): array {
    return ['kind'=>$kind,'id'=>(int)$r['id'],'title'=>$r['title'],'project'=>$r['project_title'],'reason'=>$reason,'due'=>$due?:null,'next'=>$next,'href'=>$href,'dueLabel'=>$dueLabel];
}
function todayPage(PDO $db,array $user,mixed $requested,bool $fresh,?string $date=null): array {
    $u=organizationUser($db,$user);
    $saved=storedWorkModes($db,$u);
    $selected=$requested===null?$saved:[todayMode($u,$requested)];
    $mode=count($selected)===1?$selected[0]:'combined';
    $date??=gmdate('Y-m-d');
    [$scope,$args]=projectScope($db,$u);[$manage,$ma]=projectRightScope($db,$u,'manage');
    [$work,$wa]=projectRightScope($db,$u,'work');[$conn,$ca]=projectRightScope($db,$u,'connections');
    $owner=$u['role']==='owner';
    $personal=$selected===['developer']; $client=$selected===['freelancer'];
    $company=in_array('company',$selected,true); $freelancer=in_array('freelancer',$selected,true);
    $manageScope=$manage;
    if ($freelancer && !$company && !in_array('team',$selected,true)) $manageScope="($manage) AND p.kind='client'";
    $groups=[];$more=[];
    $add=static function(string $key,array $rows,callable $map)use(&$groups,&$more):void{
        $more[$key]=count($rows)>12;$groups[$key]=array_map($map,array_slice($rows,0,12));
    };
    // Use the same project visibility as the task page, and work/manage grants for the queue.
    $taskWhere=$personal?"($work) AND t.assignee_id=?":"(($manageScope) OR (($work) AND t.assignee_id=?))";
    $taskArgs=$personal?[...$wa,$u['id']]:[...$ma,...$wa,$u['id']];
    if($client){$taskWhere.=" AND p.kind='client'";}
    $rows=query($db,"SELECT t.id,t.title,p.title project_title,t.project_id,t.due_on,t.state,t.assignee_id,a.name assignee
      FROM tasks t JOIN projects p ON p.id=t.project_id LEFT JOIN users a ON a.id=t.assignee_id AND a.enabled=1
      WHERE ($taskWhere) AND t.state<>'done' ORDER BY CASE WHEN t.assignee_id=? THEN 0 ELSE 1 END,t.due_on IS NULL,t.due_on,t.priority,t.id LIMIT 13",[...$taskArgs,$u['id']])->fetchAll();
    $add('tasks',$rows,static fn($r)=>todayCard('tasks',$r,STATES[$r['state']],$r['due_on'],$r['assignee']??'Не назначен — менеджер проекта',url('task',['id'=>$r['id']])));
    $rows=query($db,"SELECT t.id,t.title,p.title project_title,t.project_id,b.id blocker_id,b.title blocker_title,b.due_on,a.name assignee
      FROM task_dependencies d JOIN tasks t ON t.id=d.task_id AND t.project_id=d.project_id JOIN projects p ON p.id=t.project_id
      JOIN tasks b ON b.id=d.prerequisite_id AND b.project_id=d.project_id LEFT JOIN users a ON a.id=b.assignee_id AND a.enabled=1
      WHERE ($taskWhere) AND t.state<>'done' AND b.state<>'done' ORDER BY b.due_on IS NULL,b.due_on,t.id,b.id LIMIT 13",$taskArgs)->fetchAll();
    $add('blocked',$rows,static function($r)use($db,$u,$date){
        $reason=($r['due_on']&&$r['due_on']<$date?'Просроченная блокировка: ':'Ожидает завершения: ').$r['blocker_title'];
        $role=projectRole($db,$u,(int)$r['project_id']);
        if(roleAllows($role,'work')&&roleAllows($role,'connections')){
            $detail=query($db,'SELECT reason FROM lead_waits WHERE project_id=? AND task_id=? AND prerequisite_id=? AND ended_at IS NULL',[$r['project_id'],$r['id'],$r['blocker_id']])->fetchColumn();
            if(is_string($detail)&&$detail!=='')$reason.=' · '.$detail;
        }
        $card=todayCard('blocked',$r,$reason,$r['due_on'],$r['assignee']??'Не назначен — менеджер проекта',url('task',['id'=>$r['id']]),'Срок блокирующей задачи');
        $card['actionHref']=url('task',['id'=>$r['blocker_id']]);return $card;
    });
    $reviewWhere=$personal?'r.reviewer_id=?':"(r.reviewer_id=? OR ($manageScope))";
    $reviewArgs=$personal?[$u['id']]:[$u['id'],...$ma];
    $rows=query($db,"SELECT r.*,t.title,t.due_on,t.assignee_id,p.title project_title,a.name reviewer
      FROM lead_review_events r JOIN tasks t ON t.id=r.task_id AND t.project_id=r.project_id JOIN projects p ON p.id=r.project_id
      LEFT JOIN users a ON a.id=r.reviewer_id AND a.enabled=1
      WHERE ($work) AND ($conn) AND ($reviewWhere) AND r.state='pending' AND t.state<>'done'
      AND NOT EXISTS(SELECT 1 FROM lead_review_events n WHERE n.project_id=r.project_id AND n.task_id=r.task_id AND n.id>r.id)
      ".($client?" AND p.kind='client'":'')." ORDER BY t.due_on IS NULL,t.due_on,r.created_at,r.id LIMIT 13",[...$wa,...$ca,...$reviewArgs])->fetchAll();
    $add('review',$rows,static function($r)use($db,$u){
        $valid=leadSame(leadPin(leadLink($db,(int)$r['project_id'],(int)$r['task_id']),time()),$r);
        try{leadReviewer($db,$u,(int)$r['project_id'],(int)$r['reviewer_id']);}catch(Problem){$valid=false;}
        if((int)$r['assignee_id']===(int)$r['reviewer_id'])$valid=false;
        return todayCard('review',$r,$valid?'Ожидает независимого review PR #'.$r['pr_number'].($r['note']!==''?' · '.$r['note']:''):'Review требует повторной синхронизации PR или назначения ревьюера',$r['due_on'],$valid?($r['reviewer']??'Ревьюер'):'Менеджер проекта',url('lead',['project'=>$r['project_id'],'mode'=>'pending']+((int)$r['task_id']>1?['after'=>(int)$r['task_id']-1]:[])),'Срок задачи (не SLA review)');
    });
    if($owner&&($company||$freelancer)&&$fresh){
        $rows=query($db,"SELECT o.id,o.title,p.title project_title,o.contact_name,MIN(s.due_on) due_on
          FROM client_orders o JOIN projects p ON p.id=o.project_id AND p.organization_id=o.organization_id
          JOIN client_offers f ON f.order_id=o.id AND f.status='offered' LEFT JOIN client_stages s ON s.offer_id=f.id AND s.project_id=p.id
          WHERE ($scope) GROUP BY o.id,o.title,p.title,o.contact_name ORDER BY MIN(s.due_on) IS NULL,MIN(s.due_on),o.id LIMIT 13",$args)->fetchAll();
        $add('offers',$rows,static fn($r)=>todayCard('offers',$r,'Предложение отправлено, ожидается решение клиента',$r['due_on'],$r['contact_name']?:'Клиент',url('clients',['id'=>$r['id']]),'Ближайший срок этапа (не срок ответа)'));
        $rows=query($db,"SELECT d.id,s.title,p.title project_title,s.due_on,o.id order_id,o.contact_name
          FROM client_deliveries d JOIN client_stages s ON s.id=d.stage_id AND s.project_id=d.project_id JOIN client_offers f ON f.id=s.offer_id AND f.order_id=s.order_id AND f.status='accepted' JOIN client_orders o ON o.id=s.order_id AND o.project_id=s.project_id JOIN projects p ON p.id=o.project_id AND p.organization_id=o.organization_id
          WHERE ($scope) AND d.status='submitted' ORDER BY s.due_on,d.id LIMIT 13",$args)->fetchAll();
        $add('acceptance',$rows,static fn($r)=>todayCard('acceptance',$r,'Результат передан, ожидается приёмка',$r['due_on'],$r['contact_name']?:'Клиент',url('clients',['id'=>$r['order_id']]),'Срок этапа'));
        // Reuse the same signed movement calculation as discovery reminders. No amount is inferred from invoice state alone.
        $s=discoverySources()['invoices'];[$finance,$fa]=projectRightScope($db,$u,'finance');
        $rows=query($db,"SELECT ".discoverySelect($s).",x.due_on,c.name payer FROM $s[3] JOIN counterparties c ON c.id=x.counterparty_id AND c.organization_id=x.organization_id WHERE ($finance) AND x.organization_id=p.organization_id AND ($s[10])".($client?" AND p.kind='client'":'')." ORDER BY x.due_on,x.id LIMIT 13",$fa)->fetchAll();
        $add('invoices',$rows,static fn($r)=>todayCard('invoices',$r,'Выставленный счёт не оплачен полностью',$r['due_on'],$r['payer'],discoveryHref($r,'invoices')));
        if($company){
            [$approve,$aa]=projectRightScope($db,$u,'payment.approve');
            $rows=query($db,"SELECT r.id,'Заявка #' || CAST(r.id AS TEXT) title,p.title project_title,p.id project_id,r.created_by FROM payment_requests r JOIN projects p ON p.id=r.project_id WHERE ($approve) AND r.status='pending' ORDER BY r.created_at,r.id LIMIT 13",$aa)->fetchAll();
            $add('payments',$rows,static fn($r)=>todayCard('payments',$r,'Ожидает независимого согласования',null,(int)$r['created_by']===(int)$u['id']?'Другой уполномоченный согласующий':'Вы или другой уполномоченный согласующий',url('payments',['project'=>$r['project_id'],'before'=>(int)$r['id']+1])));
        }
    }
    foreach (profileQueues($db,$u,$selected,$date) as $kind=>$cards) {
        $more[$kind]=count($cards)>12; $groups[$kind]=array_slice($cards,0,12);
    }
    $order=$company?['payments','acceptance','offers','invoices','review','blocked','tasks']:
        ($freelancer?['invoices','acceptance','offers','blocked','tasks','review']:['review','blocked','tasks']);
    $order=array_merge($order,array_values(array_intersect(['my_prs','unassigned','project_risks'],array_keys($groups))));
    $priority=[];foreach($order as $i=>$k)foreach($groups[$k]??[] as $card){if($k==='tasks')continue;$card['rank']=$i;$priority[]=$card;}
    usort($priority,static fn($a,$b)=>[($a['due']!==null&&$a['due']<$date)?0:1,$a['rank'],$a['due']??'9999-12-31',$a['id']]<=>[($b['due']!==null&&$b['due']<$date)?0:1,$b['rank'],$b['due']??'9999-12-31',$b['id']]);
    $focus=$priority[0]??($groups['tasks'][0]??null);
    $recent=query($db,"SELECT p.id,p.title,p.kind FROM projects p WHERE ($scope)".($client?" AND p.kind='client'":'')." ORDER BY p.id DESC LIMIT 4",$args)->fetchAll();
    return ['todayMode'=>$mode,'todayModes'=>todayModes($u),'selectedModes'=>$selected,'savedModes'=>$saved,'todayDate'=>$date,'todayGroups'=>$groups,'todayMore'=>$more,'todayOrder'=>$order,'todayFocus'=>$focus,'todayRestricted'=>$owner&&!$fresh&&($company||$freelancer),'recent'=>$recent];
}

function workspaceNavigation(?array $user,bool $emergency=false): array {
$nav = ['overview'=>'Сегодня','projects'=>'Проекты'];
if ($user && !empty($user['organization_id'])) {
    $nav['market']='Заказы с форумов'; if(in_array($user['role'],['owner','manager'],true))$nav['oss_triage']='Общая очередь OSS'; if(in_array($user['role'],['owner','manager','developer'],true))$nav['opportunities']='Возможности и брифы'; $nav['search']='Поиск'; if(aiEnabled())$nav['assistant']='AI-ассистент'; $nav['notifications']='Напоминания'; if($user['role']==='owner') {$nav['digest']='Сводка владельцу';$nav['portfolio']='Портфель';$nav['business_finance']='Экономика юрлиц';$nav['company']='Сценарии портфеля';$nav['closeout']='Пакет закрытия';$nav['accountant_grants']='Внешние проверки';$nav['capacity']='Ёмкость команд';$nav['reliability']='Надёжность интеграций';}
    if ($user['role']==='owner') $nav['clients']='Клиенты и заказы';
    if (($user['nav_rights']['finance']??can($user,'finance'))) { $nav['finance']='Финансы'; $nav['payments']='Платежи'; $nav['invoices']='Счета'; $nav['economics']='Экономика'; $nav['approved_acts']='Принятые акты'; }
    if(($user['nav_rights']['finance']??can($user,'finance'))||($user['nav_rights']['legal']??can($user,'legal')))$nav['business_trace']='Связи заказов и документов';
    if (in_array($user['role'],['owner','accountant'],true)) { $nav['accounting']='Бухгалтерия'; $nav['books']='Финансовые книги'; $nav['bank']='Банк'; $nav['tax']='UK VAT'; }
    if (($user['nav_rights']['legal']??can($user,'legal'))) { $nav['documents']='Документы'; $nav['contracts']='Договоры'; $nav['preparation']='Согласование'; $nav['signing']='Подписание'; $nav['retention']='Хранение'; }
    if (($user['nav_rights']['connections']??can($user,'connections'))) { $nav['catalog']='Сервисы и review'; $nav['connections']='Подключения'; $nav['logs']='Журналы Logs'; $nav['bots']='Доставка Bots'; $nav['incidents']='Инциденты'; $nav['engine']='Сайты Engine'; $nav['book']='Книги'; $nav['forum']='Форум'; $nav['lite']='Сайты Lite'; if(in_array($user['role'],['owner','manager'],true)) $nav['editorial']='Редакторские выпуски'; }
    if ($user['nav_rights']['audit']??false) $nav['audit']='Аудит';
    if (can($user,'people')) $nav['team']='Команда';
}
if ($user && updateAdmin($user)) $nav['workspace_updates']='Обновления Workspace';
if ($user && !empty($user['organization_id'])) $nav['personal_workload']='Моя загрузка';
if ($user) { $nav['accountant_review']='Мои внешние проверки'; $nav['invite']='Приглашение'; $nav['security']='Безопасность'; }
if ($user && $emergency) $nav=['security'=>'Безопасность'];
    return $nav;
}

function workspaceNavGroups(array $nav): array {
    $definitions=[
        'Сегодня'=>['overview'], 'Проекты'=>['projects'], 'Поиск'=>['search'],
        'Работа'=>['personal_workload','assistant','market','opportunities','notifications','digest','portfolio','company','capacity','clients','team','catalog','oss_triage'],
        'Бизнес'=>['business_finance','business_trace','finance','payments','invoices','economics','approved_acts','closeout','accountant_grants','accountant_review','accounting','books','bank','tax','documents','contracts','preparation','signing','retention'],
        'Управление'=>['connections','logs','bots','incidents','engine','book','forum','lite','editorial','reliability','audit','workspace_updates','invite','security'],
    ];
    $groups=[];foreach($definitions as $label=>$keys){$links=array_intersect_key($nav,array_flip($keys));if($links)$groups[]=['label'=>$label,'links'=>$links];}
    return $groups;
}
function workspaceSectionSearch(array $nav,string $term): array {
    $matches=[];
    foreach(workspaceNavGroups($nav) as $group)foreach($group['links'] as $page=>$label){
        if($page==='search')continue;
        if($term===''||preg_match('/'.preg_quote($term,'/').'/iu',$label.' '.$group['label'].' '.$page)===1)$matches[$page]=$label;
    }
    return $matches;
}

// Project-only destinations use the actual project role, not the organization role.
function workspaceProjectSections(array $user,array $project,string $role): array {
    $id=(int)$project['id'];$groups=[];
    $add=static function(string $group,string $page,string $label)use(&$groups,$id):void{$groups[$group][$page]=['label'=>$label,'href'=>url($page,['project'=>$id])];};
    $add('Работа','history','История проекта');
    if(roleAllows($role,'manage'))$add('Работа','project_management','Управление объёмом, календарём и изменениями');
    if(roleAllows($role,'work')||roleAllows($role,'finance'))$add('Работа','workload','Спринты, загрузка и таймшиты');
    if(roleAllows($role,'work')&&roleAllows($role,'connections'))$add('Работа','lead','Рабочее место тимлида / Review');
    if(aiProjectLinkEnabled($id))$add('Работа','assistant','AI-ассистент проекта');
    if($project['kind']==='oss'&&roleAllows($role,'manage')){$add('Работа','oss','Open-source: triage, публичные вехи и выпуски');$add('Работа','oss_maintenance','Сопровождение OSS');$add('Работа','oss_triage','Общая очередь OSS');}
    if($user['role']==='owner')$add('Финансы','closeout','Пакет приёмки и закрытия');
    if(roleAllows($role,'finance'))foreach(['finance','economics','approved_acts','payments','invoices'] as $page)$add('Финансы',$page,PAGE_TITLES[$page]);
    if(roleAllows($role,'legal'))foreach(['documents','contracts','preparation','signing'] as $page)$add('Документы',$page,PAGE_TITLES[$page]);
    if(roleAllows($role,'connections'))foreach(['catalog','logs','incidents','service_ops','github','releases','infrastructure','deployments','engine','book','forum','lite','bots'] as $page)$add('Разработка и эксплуатация',$page,PAGE_TITLES[$page]);
    if(roleAllows($role,'connections')&&roleAllows($role,'manage'))$add('Разработка и эксплуатация','editorial',PAGE_TITLES['editorial']);
    if(roleAllows($role,'audit'))$add('Управление','audit',PAGE_TITLES['audit']);
    if($user['role']==='owner'&&$project['kind']==='client')$groups['Работа']['clients']=['label'=>'Клиенты и заказы','href'=>url('clients')];
    return $groups;
}
