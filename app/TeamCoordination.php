<?php
declare(strict_types=1);
namespace Workspace;
use PDO;

// Internal review cycles are immutable; replacements keep the original waiting time.
function coordinationPending(PDO $db,int $project,?int $repository=null,?int $limit=null): array {
    $sql="SELECT r.*,t.title,t.assignee_id,t.due_on,t.state AS task_state,COALESCE((SELECT a.created_at FROM lead_review_events a WHERE a.project_id=r.project_id AND a.task_id=r.task_id AND a.id<=r.id AND a.operation='assign' ORDER BY a.id DESC LIMIT 1),r.created_at) AS waiting_since FROM lead_review_events r JOIN tasks t ON t.id=r.task_id AND t.project_id=r.project_id WHERE r.project_id=? AND r.state='pending' AND NOT EXISTS(SELECT 1 FROM lead_review_events n WHERE n.previous_id=r.id)";
    $args=[$project];if($repository!==null){$sql.=' AND r.repository_binding=?';$args[]=$repository;}
    $sql.=' ORDER BY waiting_since,r.id';if($limit!==null)$sql.=' LIMIT '.max(1,$limit);
    return query($db,$sql,$args)->fetchAll();
}
function coordinationAvailability(?int $allocated,int $actual): array {
    return ['allocated'=>$allocated,'actual'=>$actual,'remaining'=>$allocated===null?null:max(0,$allocated-$actual),'status'=>$allocated===null?'unknown':($allocated===0?'absent':($actual>=$allocated?'exhausted':'remaining'))];
}
function coordinationAvailabilityLabel(?array $a): string {
    if($a===null)return 'Нет доступа к загрузке';
    return match($a['status']){'unknown'=>'Лимит недели не задан','absent'=>'0 мин. — нет выделенного времени','exhausted'=>'Лимит исчерпан ('.$a['actual'].' / '.$a['allocated'].' мин.)',default=>'Остаток '. $a['remaining'].' из '.$a['allocated'].' мин. (введено '.$a['actual'].')'};
}
// Same visibility as Workload: managers can see project members, workers only themselves.
function coordinationTeam(PDO $db,array $u,int $project,string $week): array {
    $role=projectRole($db,$u,$project);if(!roleAllows($role,'work'))return [];
    $manage=roleAllows($role,'manage');$people=planningPeople($db,$u,$project);$out=[];
    $args=[$project,$week];$scope=$manage?'':' AND user_id=?';if(!$manage)$args[]=$u['id'];
    $allocated=array_column(query($db,'SELECT user_id,minutes FROM project_availability WHERE project_id=? AND week_on=?'.$scope,$args)->fetchAll(),'minutes','user_id');
    $actual=array_column(query($db,'SELECT user_id,COALESCE((SELECT SUM(e.minutes) FROM time_entries e WHERE e.project_id=s.project_id AND e.sheet_id=s.id),0) AS actual FROM timesheets s WHERE project_id=? AND week_on=?'.$scope,$args)->fetchAll(),'actual','user_id');
    $pending=array_column(query($db,"SELECT reviewer_id,COUNT(*) AS n FROM lead_review_events r WHERE project_id=? AND state='pending' AND NOT EXISTS(SELECT 1 FROM lead_review_events n WHERE n.previous_id=r.id)".($manage?'':' AND reviewer_id=?')." GROUP BY reviewer_id",$manage?[$project]:[$project,$u['id']])->fetchAll(),'n','reviewer_id');
    foreach($people as $id=>$name){if(!$manage&&(int)$id!==(int)$u['id'])continue;if(!roleAllows(projectRole($db,['id'=>$id,'organization_id'=>$u['organization_id']],$project),'work'))continue;
        $out[$id]=['name'=>$name,'reviews'=>(int)($pending[$id]??0)]+coordinationAvailability(isset($allocated[$id])?(int)$allocated[$id]:null,(int)($actual[$id]??0));}
    return $out;
}
function coordinationBackups(PDO $db,array $u,int $project,array $r,array $team,array $services): array {
    $out=[];foreach($services as $s){if((int)$s['repository_binding']!==(int)$r['repository_binding'])continue;$id=(int)$s['backup_id'];
        if($id===(int)$r['reviewer_id']||$id===(int)$r['assignee_id']||!catalogPerson($db,$u,$project,$id,'review'))continue;
        $out[]=['ref'=>$s['id'].':'.$s['version'],'service'=>$s['name'],'id'=>$id,'availability'=>$team[$id]??null];}
    return $out;
}
// Called inside catalogShift's transaction. No review reassignment is implicit in a duty change.
function coordinationCaptureShift(PDO $db,array $u,int $project,array $service,int $shift,int $now): void {
    query($db,'INSERT INTO catalog_shift_snapshots(shift_id,project_id,service_owner_id,backup_id) VALUES(?,?,?,?)',[$shift,$project,$service['owner_id'],$service['backup_id']]);
    foreach(coordinationPending($db,$project,(int)$service['repository_binding']) as $r){
        $pin=leadPin(leadLink($db,$project,(int)$r['task_id']),$now);
        $status=catalogReviewStatus($pin,$r,(int)$r['assignee_id']!==(int)$r['reviewer_id']&&catalogPerson($db,$u,$project,(int)$r['reviewer_id'],'review'));
        query($db,'INSERT INTO catalog_shift_reviews(shift_id,project_id,review_id,task_id,task_title,assignee_id,due_on,waiting_since,status) VALUES(?,?,?,?,?,?,?,?,?)',[$shift,$project,$r['id'],$r['task_id'],$r['title'],$r['assignee_id'],$r['due_on'],$r['waiting_since'],$status]);
    }
}
function coordinationShiftDetails(PDO $db,array $u,int $project,int $service,int $shift,int $after=0): array {
    leadAccess($db,$u,$project);catalogAccess($db,$u,$project);
    $event=entity($db,'SELECT * FROM catalog_shifts WHERE project_id=? AND service_id=? AND id=?',[$project,$service,$shift]);
    $snapshot=query($db,'SELECT * FROM catalog_shift_snapshots WHERE shift_id=? AND project_id=?',[$shift,$project])->fetch()?:null;
    if(!$snapshot)return ['event'=>$event,'snapshot'=>null,'reviews'=>[],'next'=>null,'total'=>0,'nearest'=>null];
    $summary=query($db,'SELECT COUNT(*) AS n,MIN(due_on) AS nearest FROM catalog_shift_reviews WHERE shift_id=? AND project_id=?',[$shift,$project])->fetch();
    $rows=query($db,'SELECT s.*,r.reviewer_id,r.pr_number,r.head_sha,r.repository_binding FROM catalog_shift_reviews s JOIN lead_review_events r ON r.id=s.review_id AND r.project_id=s.project_id AND r.task_id=s.task_id WHERE s.shift_id=? AND s.project_id=? AND s.review_id>? ORDER BY s.review_id LIMIT 101',[$shift,$project,$after])->fetchAll();
    $more=count($rows)>100;$rows=array_slice($rows,0,100);$next=$more?(int)$rows[count($rows)-1]['review_id']:null;
    return ['event'=>$event,'snapshot'=>$snapshot,'reviews'=>$rows,'next'=>$next,'total'=>(int)$summary['n'],'nearest'=>$summary['nearest']];
}

// Personal read-only rollup. No organization role is reused across organization boundaries.
function personalWorkload(PDO $db,array $user,string $week): array {
    $week=weekStart($week);$u=organizationUser($db,$user);if(!mfaFresh())throw new Problem('Подтвердите второй фактор.',403);
    if(isset($_SESSION['uid']))requireIdentitySession($db,$u);
    $uid=(int)$u['id'];$end=weekEnd($week);$groups=[];$totals=['allocated'=>0,'actual'=>0,'approved'=>0,'tasks'=>0,'reviews'=>0,'unknown'=>0];
    foreach(organizationsFor($db,$uid) as $org){
        $oid=(int)$org['id'];
        try{$member=organizationUser($db,$user,$oid);if(isset($_SESSION['uid']))requireIdentitySession($db,$member);}catch(Problem $e){if($e->status===403)continue;throw $e;}
        $projects=rightProjects($db,$member,'work');$rows=[];
        foreach($projects as $p=>$title){$p=(int)$p;requireProjectRight($db,$member,$p,'work');
            $a=query($db,'SELECT minutes FROM project_availability WHERE project_id=? AND user_id=? AND week_on=?',[$p,$uid,$week])->fetchColumn();
            $sheet=query($db,'SELECT s.status,s.total_minutes,COALESCE((SELECT SUM(e.minutes) FROM time_entries e WHERE e.project_id=s.project_id AND e.sheet_id=s.id),0) AS actual FROM timesheets s WHERE s.project_id=? AND s.user_id=? AND s.week_on=?',[$p,$uid,$week])->fetch()?:null;
            $tasks=query($db,"SELECT COUNT(*) AS n,MIN(due_on) AS nearest FROM tasks WHERE project_id=? AND assignee_id=? AND state<>'done'",[$p,$uid])->fetch();
            // Sum each open task once, taking the active sprint first, then the earliest planned sprint overlapping the selected week. Estimates are whole-sprint, not weekly hours.
            $estimates=query($db,"SELECT st.task_id,st.estimate_minutes FROM sprint_tasks st JOIN sprints s ON s.id=st.sprint_id AND s.project_id=st.project_id JOIN tasks t ON t.id=st.task_id AND t.project_id=st.project_id WHERE st.project_id=? AND t.assignee_id=? AND t.state<>'done' AND s.state IN ('active','planned') AND s.starts_on<=? AND s.ends_on>=? ORDER BY CASE WHEN s.state='active' THEN 0 ELSE 1 END,s.starts_on,s.id,st.task_id",[$p,$uid,$end,$week])->fetchAll();
            $unique=[];foreach($estimates as $e)if(!isset($unique[$e['task_id']]))$unique[$e['task_id']]=(int)$e['estimate_minutes'];
            $reviews=0;$reviewDue=null;if(roleAllows(projectRole($db,$member,$p),'connections')){$r=query($db,"SELECT COUNT(*) AS n,MIN(t.due_on) AS nearest FROM lead_review_events r JOIN tasks t ON t.id=r.task_id AND t.project_id=r.project_id WHERE r.project_id=? AND r.reviewer_id=? AND r.state='pending' AND NOT EXISTS(SELECT 1 FROM lead_review_events n WHERE n.previous_id=r.id)",[$p,$uid])->fetch();$reviews=(int)$r['n'];$reviewDue=$r['nearest'];}
            $availability=coordinationAvailability($a===false?null:(int)$a,(int)($sheet['actual']??0));$approved=($sheet['status']??null)==='approved'?(int)$sheet['total_minutes']:0;
            $row=['id'=>$p,'title'=>$title,'availability'=>$availability,'approved'=>$approved,'sheet_status'=>$sheet['status']??null,'tasks'=>(int)$tasks['n'],'task_due'=>$tasks['nearest'],'reviews'=>$reviews,'review_due'=>$reviewDue,'sprint_estimate'=>array_sum($unique)];$rows[]=$row;
            $totals['allocated']+=$availability['allocated']??0;$totals['unknown']+=(int)($availability['allocated']===null);$totals['actual']+=$availability['actual'];$totals['approved']+=$approved;$totals['tasks']+=$row['tasks'];$totals['reviews']+=$reviews;
        }
        if($rows)$groups[]=['id'=>$oid,'name'=>$member['organization_name'],'projects'=>$rows];
    }
    return compact('week','end','groups','totals');
}
