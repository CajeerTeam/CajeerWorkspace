<?php
declare(strict_types=1);
namespace Workspace;
use PDO;

const WORK_MODES = ['developer'=>'Full-Stack Developer','team'=>'Developer Team','company'=>'Developer Company','freelancer'=>'Freelancer'];

function workModeList(mixed $input): array {
    if (!is_array($input) || !array_is_list($input) || !$input || count($input)>count(WORK_MODES)) {
        throw new Problem('Выберите от одного до четырёх рабочих профилей.');
    }
    $selected=[];
    foreach ($input as $value) $selected[choice($value,WORK_MODES)]=true;
    return array_keys(array_intersect_key(WORK_MODES,$selected));
}

function storedWorkModes(PDO $db,array $member): array {
    $value=query($db,'SELECT modes FROM workspace_profiles WHERE organization_id=? AND user_id=?',[$member['organization_id'],$member['id']])->fetchColumn();
    return $value===false ? [todayMode($member,null)] : workModeList(explode(',',$value));
}

function saveWorkModes(PDO $db,array $user,mixed $input,string $previous): void {
    $modes=workModeList($input);
    atomic($db,function() use($db,$user,$modes,$previous) {
        $u=organizationUser($db,$user);
        $current=storedWorkModes($db,$u);
        if ($current===$modes) return;
        if ($previous!==implode(',',$current)) throw new Problem('Профили изменились в другой вкладке. Обновите страницу.',409);
        query($db,'INSERT INTO workspace_profiles(organization_id,user_id,modes) VALUES(?,?,?) ON CONFLICT(organization_id,user_id) DO UPDATE SET modes=excluded.modes',[$u['organization_id'],$u['id'],implode(',',$modes)]);
    });
}

// Each queue uses the same project rights as its destination.
function profileQueues(PDO $db,array $u,array $modes,string $date): array {
    $queues=[];
    if (in_array('developer',$modes,true)) {
        [$work,$wa]=projectRightScope($db,$u,'work');
        [$connections,$ca]=projectRightScope($db,$u,'connections');
        $rows=query($db,"SELECT t.id,t.title,t.due_on,p.title project_title,g.number FROM tasks t JOIN projects p ON p.id=t.project_id JOIN github_task_links g ON g.task_id=t.id JOIN github_repositories r ON r.id=g.repository_binding AND r.project_id=p.id AND r.active=1 WHERE ($work) AND ($connections) AND t.assignee_id=? AND t.state<>'done' AND g.kind='pull' ORDER BY t.due_on IS NULL,t.due_on,t.id LIMIT 13",[...$wa,...$ca,$u['id']])->fetchAll();
        $queues['my_prs']=array_map(static fn($r)=>todayCard('my_prs',$r,'Pull request #'.$r['number'],$r['due_on'],'Вы',url('task',['id'=>$r['id']])), $rows);
    }
    if (in_array('team',$modes,true)) {
        [$manage,$args]=projectRightScope($db,$u,'manage');
        $rows=query($db,"SELECT t.id,t.title,t.due_on,p.title project_title FROM tasks t JOIN projects p ON p.id=t.project_id WHERE ($manage) AND t.assignee_id IS NULL AND t.state<>'done' ORDER BY t.due_on IS NULL,t.due_on,t.priority,t.id LIMIT 13",$args)->fetchAll();
        $queues['unassigned']=array_map(static fn($r)=>todayCard('unassigned',$r,'Нужен исполнитель',$r['due_on'],'Менеджер проекта',url('task',['id'=>$r['id']])), $rows);
    }
    if (in_array('company',$modes,true)) {
        [$scope,$args]=projectScope($db,$u);
        $rows=query($db,"SELECT p.id,p.title,p.title project_title,COUNT(t.id) late,MIN(t.due_on) due_on FROM projects p JOIN tasks t ON t.project_id=p.id WHERE ($scope) AND t.state<>'done' AND t.due_on<? GROUP BY p.id,p.title ORDER BY COUNT(t.id) DESC,MIN(t.due_on),p.id LIMIT 13",[...$args,$date])->fetchAll();
        $queues['project_risks']=array_map(static fn($r)=>todayCard('project_risks',$r,'Просрочено задач: '.$r['late'],$r['due_on'],'Команда проекта',url('project',['id'=>$r['id']]),'Первый пропущенный срок'),$rows);
    }
    return $queues;
}
