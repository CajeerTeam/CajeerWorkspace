<?php
declare(strict_types=1);
namespace Workspace;
use PDO;

// Only these types have stable local addresses. A PR is scoped to the immutable
// remote repository ID, not to the task link that happens to refer to it.
const CONNECTED_TYPES=['tasks'=>'Задача','prs'=>'Pull request','releases'=>'Выпуск','orders'=>'Заказ','documents'=>'Документ','payments'=>'Платёж','invoices'=>'Счёт','deployments'=>'Развёртывание','incidents'=>'Инцидент'];
function connectedHref(string $kind,int $project,int $id,?int $repo=null): string {
    choice($kind,CONNECTED_TYPES);
    return url('object',['project'=>$project,'kind'=>$kind,'id'=>$id]+($kind==='prs'?['repo'=>numberId($repo)]:[]));
}
function connectedRememberPr(PDO $db,int $project,int $binding,int $number): void {
    query($db,'INSERT INTO workspace_pr_refs(project_id,repository_binding,pr_number) VALUES(?,?,?) ON CONFLICT(project_id,repository_binding,pr_number) DO NOTHING',[$project,$binding,$number]);
}
function connectedRepo(PDO $db,int $project): ?array {
    return query($db,'SELECT * FROM github_repositories WHERE project_id=? AND active=1',[$project])->fetch()?:null;
}
function connectedAccess(PDO $db,array $u,int $p,string $kind,bool $fresh): void {
    allowedProject($db,$u,$p);choice($kind,CONNECTED_TYPES);
    $right=match($kind){'prs','releases','deployments','incidents'=>'connections','documents'=>'legal','payments','invoices'=>'finance',default=>null};
    if($right!==null)requireProjectRight($db,$u,$p,$right);
    if($kind==='orders')orgOwner($db,$u);
    if(in_array($kind,['orders','incidents','deployments'],true)&&!$fresh)throw new Problem('Подтвердите второй фактор.',403);
}
function connectedObject(PDO $db,array $user,int $p,string $kind,int $id,?int $repo,bool $fresh): array {
    $u=organizationUser($db,$user);connectedAccess($db,$u,$p,$kind,$fresh);
    $project=allowedProject($db,$u,$p);$extra=[];
    if($kind!=='prs'&&$repo!==null)throw new Problem('Некорректный идентификатор репозитория.');
    if($kind==='prs'){
        $r=connectedRepo($db,$p);
        if(!$r||(int)$r['repository_id']!==$repo)throw new Problem('Связь с репозиторием недоступна.',404);
        $exists=query($db,"SELECT 1 FROM workspace_pr_refs WHERE project_id=? AND repository_binding=? AND pr_number=? UNION ALL SELECT 1 FROM github_task_links WHERE project_id=? AND repository_binding=? AND kind='pull' AND number=? LIMIT 1",[$p,$r['id'],$id,$p,$r['id'],$id])->fetchColumn();
        if(!$exists)throw new Problem('PR не связан с доступными объектами.',404);
        $row=['title'=>$r['full_name'].' #'.$id];$source=url('github',['project'=>$p]);
        $extra['remote']='https://github.com/'.$r['full_name'].'/pull/'.$id;
    }else{
        $s=match($kind){
            'tasks'=>['tasks','title'],'releases'=>['project_releases','tag'],'orders'=>['client_orders','title'],'documents'=>['documents','title'],
            'payments'=>['payment_requests',"'Платёж #' || CAST(id AS TEXT) || ' · ' || memo"],
            'invoices'=>['invoices',"'Счёт #' || CAST(id AS TEXT)"],
            'deployments'=>['deployments',"'Развёртывание #' || CAST(id AS TEXT)"],
            'incidents'=>['incidents','condition_code']};
        $row=entity($db,"SELECT {$s[1]} AS title FROM {$s[0]} WHERE project_id=? AND id=?",[$p,$id]);
        $source=match($kind){'tasks'=>url('task',['id'=>$id]),'orders'=>url('clients',['id'=>$id]),'documents'=>url('document',['id'=>$id]),'payments'=>url('payments',['project'=>$p,'id'=>$id]),'deployments'=>url('release_trace',['project'=>$p,'id'=>(int)entity($db,'SELECT release_id FROM deployments WHERE project_id=? AND id=?',[$p,$id])['release_id'],'job'=>$id]),default=>url($kind,['project'=>$p,'id'=>$id])};
        if($kind==='releases'&&$fresh)$extra['trace']=url('release_trace',['project'=>$p,'id'=>$id]);
    }
    return ['kind'=>$kind,'id'=>$id,'project_id'=>$p,'project_title'=>$project['title'],'title'=>$row['title'],'href'=>connectedHref($kind,$p,$id,$repo),'source'=>$source,'repo'=>$kind==='prs'?$repo:null]+$extra;
}
// Static bidirectional edges from primary records. The project is checked on
// both endpoints by connectedObject; no inferred link from a shared project.
function connectedEdges(): array {
    return [
        ['tasks','tasks','SELECT task_id a,prerequisite_id b FROM task_dependencies WHERE project_id=?','Зависимость'],
        ['tasks','prs',"SELECT l.task_id a,l.number b FROM github_task_links l JOIN github_repositories r ON r.id=l.repository_binding AND r.project_id=l.project_id WHERE l.project_id=? AND r.active=1 AND l.kind='pull'",'Связь GitHub'],
        ['tasks','releases','SELECT task_id a,release_id b FROM project_release_tasks WHERE project_id=?','Задача выпуска'],
        ['prs','releases','SELECT t.pr_number a,t.release_id b FROM project_release_tasks t JOIN project_releases v ON v.id=t.release_id AND v.project_id=t.project_id JOIN github_repositories r ON r.id=v.repository_binding AND r.project_id=v.project_id  WHERE t.project_id=? AND r.active=1','Зафиксированный PR выпуска'],
        ['tasks','prs','SELECT t.task_id a,t.pr_number b FROM project_release_tasks t JOIN project_releases v ON v.id=t.release_id AND v.project_id=t.project_id JOIN github_repositories r ON r.id=v.repository_binding AND r.project_id=v.project_id WHERE t.project_id=? AND r.active=1','Исторический PR задачи'],
        ['tasks','prs',"SELECT d.task_id a,x.pr_number b FROM delivery_task_scope d JOIN project_releases v ON v.id=d.release_id AND v.project_id=d.project_id JOIN github_repositories r ON r.id=v.repository_binding AND r.project_id=v.project_id JOIN workspace_pr_refs x ON x.project_id=d.project_id AND x.repository_binding=r.id WHERE d.project_id=? AND r.active=1 AND (','||REPLACE(REPLACE(REPLACE(d.extra_prs,'[',''),']',''),' ','')||',') LIKE ('%,'||CAST(x.pr_number AS TEXT)||',%')",'Дополнительный PR задачи выпуска'],
        ['prs','releases',"SELECT x.pr_number a,d.release_id b FROM delivery_task_scope d JOIN project_releases v ON v.id=d.release_id AND v.project_id=d.project_id JOIN github_repositories r ON r.id=v.repository_binding AND r.project_id=v.project_id JOIN workspace_pr_refs x ON x.project_id=d.project_id AND x.repository_binding=r.id WHERE d.project_id=? AND r.active=1 AND (','||REPLACE(REPLACE(REPLACE(d.extra_prs,'[',''),']',''),' ','')||',') LIKE ('%,'||CAST(x.pr_number AS TEXT)||',%')",'Дополнительный PR выпуска'],
        ['tasks','orders','SELECT t.task_id a,s.order_id b FROM client_stage_tasks t JOIN client_stages s ON s.id=t.stage_id AND s.project_id=t.project_id WHERE t.project_id=?','Этап заказа'],
        ['tasks','incidents','SELECT task_id a,incident_id b FROM ops_followups WHERE project_id=?','Задача по инциденту'],
        ['invoices','documents','SELECT o.invoice_id a,r.document_id b FROM contract_obligations o JOIN contract_revisions r ON r.id=o.revision_id AND r.project_id=o.project_id WHERE o.project_id=? AND o.invoice_id IS NOT NULL','Договорное обязательство'],
        ['orders','documents','SELECT g.order_id a,i.document_id b FROM client_order_guests g JOIN guest_invites i ON i.id=g.guest_id AND i.project_id=g.project_id WHERE g.project_id=?','Документ приглашения клиента'],
        ['orders','documents','SELECT s.order_id a,d.document_id b FROM client_deliveries d JOIN client_stages s ON s.id=d.stage_id AND s.project_id=d.project_id WHERE d.project_id=? AND d.document_id IS NOT NULL','Документ поставки'],
        ['orders','invoices','SELECT order_id a,invoice_id b FROM pm_changes WHERE project_id=? AND order_id IS NOT NULL AND invoice_id IS NOT NULL','Согласованное изменение'],
        ['orders','invoices','SELECT a.order_id a,b.invoice_id b FROM freelance_bills b JOIN freelance_agreements a ON a.offer_id=b.offer_id AND a.project_id=b.project_id WHERE b.project_id=?','Счёт заказа'],
        ['invoices','payments','SELECT invoice_id a,request_id b FROM invoice_movements WHERE project_id=?','Движение счёта'],
        ['releases','deployments','SELECT release_id a,id b FROM deployments WHERE project_id=?','Задание деплоя'],
        ['tasks','incidents',"SELECT t.task_id a,i.id b FROM incidents i JOIN project_release_tasks t ON t.release_id=i.release_id AND t.project_id=i.project_id WHERE i.project_id=? AND i.source='logs'",'Задача выпуска, указанного в сигнале'],
        ['releases','incidents',"SELECT release_id a,id b FROM incidents WHERE project_id=? AND release_id IS NOT NULL AND source='logs'",'Сигнал с идентификатором выпуска'],
        ['deployments','incidents',"SELECT d.id a,i.id b FROM incidents i JOIN deployments d ON d.id=i.object_id AND d.release_id=i.release_id AND d.project_id=i.project_id WHERE i.project_id=? AND i.source='logs' AND i.condition_code IN ('deploy.failed','deploy.recovery_required')",'Сигнал с ID задания (не проверка квитанции)'],
    ];
}
function connectedRelations(PDO $db,array $u,array $anchor,bool $fresh,string $term='',string $filter=''): array {
    $p=(int)$anchor['project_id'];$kind=$anchor['kind'];$id=(int)$anchor['id'];$repo=connectedRepo($db,$p);$result=[];$more=false;
    foreach(connectedEdges() as [$left,$right,$sql,$label])foreach([[ $left,$right,'a','b'],[$right,$left,'b','a']] as [$from,$to,$a,$b]){
        if($from!==$kind||($filter!==''&&$filter!==$to))continue;
        if($label==='Договорное обязательство'&&!$fresh)continue;
        try{connectedAccess($db,$u,$p,$to,$fresh);}catch(Problem){continue;}
        if($to==='prs'&&!$repo)continue;
        $rows=query($db,"SELECT DISTINCT $b AS target FROM ($sql) e WHERE $a=? ORDER BY $b LIMIT 101",[$p,$id])->fetchAll(PDO::FETCH_COLUMN);
        if(count($rows)>100)$more=true;
        foreach(array_slice($rows,0,100) as $target){try{$r=connectedObject($db,$u,$p,$to,(int)$target,$to==='prs'?(int)$repo['repository_id']:null,$fresh);}catch(Problem){continue;}
            if($term!==''&&!preg_match('/'.preg_quote($term,'/').'/iu',$r['title'].' #'.$r['id']))continue;
            $key=$to.':'.$target;if(!isset($result[$key]))$result[$key]=$r+['relations'=>[]];if(!in_array($label,$result[$key]['relations'],true))$result[$key]['relations'][]=$label;
        }
    }
    return ['rows'=>array_values($result),'more'=>$more];
}
function connectedHistory(PDO $db,array $user,int $p,bool $fresh,?int $before): array {
    $u=organizationUser($db,$user);$project=allowedProject($db,$u,$p);
    // Audit detail may contain restricted data. Only explicitly mapped events,
    // with an independently authorized target, enter the project timeline.
    $events=['task.create'=>'tasks','task.edit'=>'tasks','task.state'=>'tasks','task.dependency.add'=>'tasks','task.dependency.remove'=>'tasks','task.handoff'=>'tasks','github.link'=>'tasks','github.unlink'=>'tasks','release.create'=>'releases','release.verify'=>'releases','release.reverify'=>'releases','release.confirm'=>'releases','release.cancel'=>'releases','release.failed'=>'releases','client.request'=>'orders','client.offer'=>'orders','client.publish'=>'orders','client.deliver'=>'orders','client.task'=>'orders','client.stage'=>'orders','client.stage.remove'=>'orders','client.offer.edit'=>'orders','document.version'=>'documents','invoice.create'=>'invoices','invoice.issue'=>'invoices','invoice.payment'=>'payments','payment.submit'=>'payments','payment.reverse'=>'payments','payment.approve'=>'payments','payment.reject'=>'payments','payment.cancel'=>'payments','payment.access_revoked'=>'payments','deploy.queue'=>'deployments','deploy.cancel'=>'deployments','deploy.start'=>'deployments','deploy.failed'=>'deployments','deploy.succeeded'=>'deployments','deploy.recovery_required'=>'deployments','deploy.recover'=>'deployments'];
    foreach($events as $event=>$kind){try{connectedAccess($db,$u,$p,$kind,$fresh);if(str_starts_with($event,'github.'))connectedAccess($db,$u,$p,'prs',$fresh);}catch(Problem){unset($events[$event]);}}
    $rows=[];$next=null;
    if($events){$marks=implode(',',array_fill(0,count($events),'?'));$raw=query($db,"SELECT a.id,a.event,a.object_id,a.created_at,u.name actor FROM audit_events a JOIN users u ON u.id=a.actor_id WHERE a.organization_id=? AND a.project_id=? AND a.id<? AND a.event IN ($marks) ORDER BY a.id DESC LIMIT 51",[$u['organization_id'],$p,$before??PHP_INT_MAX,...array_keys($events)])->fetchAll();
        if(count($raw)>50)$next=(int)$raw[49]['id'];
        foreach(array_slice($raw,0,50) as $r){try{if($r['event']==='task.handoff')requireProjectRight($db,$u,$p,'work');$object=connectedObject($db,$u,$p,$events[$r['event']],(int)$r['object_id'],null,$fresh);}catch(Problem){continue;}$rows[]=$r+['object'=>$object];}
    }
    return ['project'=>$project,'historyRows'=>$rows,'historyNext'=>$next];
}
function connectedSearchCriteria(PDO $db,array $u,array $f,bool $fresh): array {
    $p=optionalId($f['project']??'');$q=word($f['q']??'',120,'Поиск',false);$kind=word($f['kind']??'',32,'Тип',false);
    $anchor=word($f['anchor']??'',32,'Связь',false);$id=optionalId($f['anchor_id']??'');$repo=optionalId($f['repo']??'');
    if($p!==null)allowedProject($db,$u,$p);
    if($anchor!==''){
        if($p===null||$id===null)throw new Problem('Выберите исходный объект.');
        connectedObject($db,$u,$p,$anchor,$id,$repo,$fresh);choice($kind,[''=>'Все']+CONNECTED_TYPES);
        if($kind!=='')connectedAccess($db,$u,$p,$kind,$fresh);
    }else{
        if($id!==null||$repo!==null)throw new Problem('Некорректная связь.');
        $sources=discoverySources();$labels=[''=>'Все','forum'=>'Forum'];foreach($sources as $k=>$s)if($s[6])$labels[$k]=$s[0];choice($kind,$labels);
        if($kind==='forum'){if($p===null||!$fresh)throw new Problem('Выберите проект и подтвердите второй фактор.',403);requireProjectRight($db,$u,$p,'connections');}
        elseif($kind!==''){$s=$sources[$kind];if($p!==null)discoveryAllowed($db,$u,$p,$s,$fresh);else{if(discoveryScope($db,$u,$s,null,$fresh)===null||($s[1]!==null&&$s[1]!=='owner'&&!hasProjectRight($db,$u,$s[1])))throw new Problem('Источник недоступен.',403);}}
    }
    return ['project'=>$p??'','q'=>$q,'kind'=>$kind,'anchor'=>$anchor,'anchor_id'=>$id??'','repo'=>$repo??''];
}
function connectedSaved(PDO $db,array $user,bool $fresh): array {
    $u=organizationUser($db,$user);$out=[];
    foreach(query($db,'SELECT * FROM workspace_saved_queries WHERE organization_id=? AND user_id=? ORDER BY name,id LIMIT 100',[$u['organization_id'],$u['id']])->fetchAll() as $r){try{$f=connectedSearchCriteria($db,$u,json_decode($r['criteria'],true,16,JSON_THROW_ON_ERROR),$fresh);}catch(Problem|\JsonException){continue;}$out[]=['id'=>$r['id'],'name'=>$r['name'],'href'=>url('search',$f)];}
    return $out;
}
function connectedSave(PDO $db,array $user,array $f,bool $fresh): void {
    atomic($db,function()use($db,$user,$f,$fresh){$u=organizationUser($db,$user);$name=word($f['name']??'',100,'Название выборки');$criteria=connectedSearchCriteria($db,$u,$f,$fresh);
        $existing=query($db,'SELECT id FROM workspace_saved_queries WHERE organization_id=? AND user_id=? AND name=?',[$u['organization_id'],$u['id'],$name])->fetchColumn();
        if($existing===false&&(int)query($db,'SELECT COUNT(*) FROM workspace_saved_queries WHERE organization_id=? AND user_id=?',[$u['organization_id'],$u['id']])->fetchColumn()>=100)throw new Problem('Не более 100 личных выборок.',409);
        query($db,'INSERT INTO workspace_saved_queries(organization_id,user_id,project_id,name,criteria,created_at) VALUES(?,?,?,?,?,?) ON CONFLICT(organization_id,user_id,name) DO UPDATE SET project_id=excluded.project_id,criteria=excluded.criteria',[$u['organization_id'],$u['id'],$criteria['project']?:null,$name,json_encode($criteria,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),time()]);
    });
}
function connectedDelete(PDO $db,array $user,int $id): void {
    atomic($db,function()use($db,$user,$id){$u=organizationUser($db,$user);query($db,'DELETE FROM workspace_saved_queries WHERE organization_id=? AND user_id=? AND id=?',[$u['organization_id'],$u['id'],$id]);});
}
function connectedHandoff(PDO $db,array $user,string $key,int $task,int $version,int $recipient,string $note): int {
    $u=organizationUser($db,$user);$t=planningTask($db,$u,$task);$p=(int)$t['project_id'];requireProjectRight($db,$u,$p,'work');$note=word($note,1000,'Контекст передачи');
    if($recipient===(int)$u['id'])throw new Problem('Выберите другого участника.');
    return action($db,$u,$key,'task.handoff',[$task,$version,$recipient,$note],function()use($db,$u,$task,$version,$recipient,$note,$p){
        $role=projectRole($db,$u,$p);$t=planningTask($db,$u,$task);taskVersion($t,$version);
        if(!roleAllows($role,'work')||(!roleAllows($role,'manage')&&(int)$t['assignee_id']!==(int)$u['id']))throw new Problem('Передать задачу может исполнитель или менеджер.',403);
        if($t['state']==='done'||$t['milestone_state']==='closed'||(int)$t['assignee_id']===$recipient)throw new Problem('Задача завершена, веха закрыта или участник уже назначен.',409);
        checkTaskAssignee($db,$u,$p,$recipient);
        $review=leadLatestReview($db,$p,$task);if($review&&$review['state']!=='cancelled'&&(int)$review['reviewer_id']===$recipient)throw new Problem('Сначала замените независимого ревьюера.',409);
        query($db,'UPDATE tasks SET assignee_id=?,version=version+1 WHERE id=? AND project_id=?',[$recipient,$task,$p]);
        query($db,'INSERT INTO workspace_handoffs(organization_id,project_id,task_id,sender_id,recipient_id,note,task_version,created_at) VALUES(?,?,?,?,?,?,?,?)',[$u['organization_id'],$p,$task,$u['id'],$recipient,$note,$version+1,time()]);return $task;
    });
}
function connectedHandoffs(PDO $db,array $user,?int $p=null,?int $task=null,bool $unread=false,?int $before=null): array {
    $u=organizationUser($db,$user);[$scope,$args]=projectRightScope($db,$u,'work');$where=$scope.' AND h.organization_id=? AND h.id<?';$args=[...$args,$u['organization_id'],$before??PHP_INT_MAX];
    if($p!==null){$where.=' AND h.project_id=?';$args[]=$p;}
    if($task!==null){$where.=' AND h.task_id=?';$args[]=$task;}else{$where.=' AND h.recipient_id=?';$args[]=$u['id'];}
    if($unread)$where.=' AND h.read_at IS NULL';
    return query($db,"SELECT h.*,t.title,p.title project_title,s.name sender,r.name recipient FROM workspace_handoffs h JOIN projects p ON p.id=h.project_id AND p.organization_id=h.organization_id JOIN tasks t ON t.id=h.task_id AND t.project_id=h.project_id JOIN users s ON s.id=h.sender_id JOIN users r ON r.id=h.recipient_id WHERE $where ORDER BY h.id DESC LIMIT 51",$args)->fetchAll();
}
function connectedRead(PDO $db,array $user,int $id): void {
    atomic($db,function()use($db,$user,$id){$u=organizationUser($db,$user);$r=entity($db,'SELECT * FROM workspace_handoffs WHERE id=? AND organization_id=? AND recipient_id=?',[$id,$u['organization_id'],$u['id']]);requireProjectRight($db,$u,(int)$r['project_id'],'work');query($db,'UPDATE workspace_handoffs SET read_at=COALESCE(read_at,?) WHERE id=?',[time(),$id]);});
}
