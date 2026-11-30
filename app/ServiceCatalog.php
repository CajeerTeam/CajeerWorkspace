<?php
declare(strict_types=1);
namespace Workspace;
use PDO;

function catalogAccess(PDO $db,array $user,int $project,bool $manage=false): array {
    $u=organizationUser($db,$user);requireProjectRight($db,$u,$project,'connections');
    if($manage)requireProjectRight($db,$u,$project,'manage');
    if(isset($_SESSION['uid']))requireIdentitySession($db,$u);
    if(!mfaFresh())throw new Problem('Подтвердите второй фактор.',403);
    return $u;
}
function catalogPerson(PDO $db,array $u,int $p,int $id,string $role): bool {
    try { $person=organizationUser($db,['id'=>$id],(int)$u['organization_id']);
        if($role==='duty')incidentOperator($db,$person,$p);else leadReviewer($db,$u,$p,$id);
        return true;
    } catch(Problem) { return false; }
}
function catalogRequirePerson(PDO $db,array $u,int $p,int $id,string $role): void {
    if(!catalogPerson($db,$u,$p,$id,$role))throw new Problem('Участник не имеет необходимых полномочий в проекте.',403);
}
function catalogRow(PDO $db,int $p,int $id): array {
    return entity($db,'SELECT * FROM catalog_services WHERE project_id=? AND id=?',[$p,$id]);
}
function catalogSave(PDO $db,array $user,int $p,string $key,array $f): int {
    $u=catalogAccess($db,$user,$p,true);$id=optionalId($f['id']??'');$version=optionalId($f['version']??'');
    $name=word($f['name']??'',120,'Сервис');$runbook=criteriaText($f['runbook']??'');
    $owner=numberId($f['owner_id']??null);$backup=numberId($f['backup_id']??null);$duty=$id===null?numberId($f['oncall_id']??null):null;
    if($owner===$backup)throw new Problem('Владелец и резервный ревьюер должны различаться.');
    return action($db,$u,$key,'catalog.save',[$p,$id,$version,$name,$runbook,$owner,$backup,$duty],function()use($db,$u,$p,$id,$version,$name,$runbook,$owner,$backup,$duty){
        catalogAccess($db,$u,$p,true);catalogRequirePerson($db,$u,$p,$owner,'review');catalogRequirePerson($db,$u,$p,$backup,'review');
        $repo=entity($db,'SELECT id FROM github_repositories WHERE project_id=? AND active=1',[$p]);
        if(query($db,'SELECT 1 FROM catalog_services WHERE project_id=? AND name=? AND id<>?',[$p,$name,$id??0])->fetchColumn())throw new Problem('Сервис с таким именем уже существует.',409);
        if($id===null){if($version!==null)throw new Problem('Обновите форму.',409);catalogRequirePerson($db,$u,$p,$duty,'duty');
            return insertId($db,'INSERT INTO catalog_services(project_id,name,owner_id,backup_id,oncall_id,repository_binding,runbook,created_at) VALUES(?,?,?,?,?,?,?,?)',[$p,$name,$owner,$backup,$duty,$repo['id'],$runbook,time()]);}
        $old=catalogRow($db,$p,$id);if((int)$old['version']!==$version)throw new Problem('Сервис изменился.',409);
        query($db,'UPDATE catalog_services SET name=?,owner_id=?,backup_id=?,repository_binding=?,runbook=?,version=version+1 WHERE project_id=? AND id=?',[$name,$owner,$backup,$repo['id'],$runbook,$p,$id]);return $id;
    });
}
function catalogAttach(PDO $db,array $user,int $p,string $key,int $id,int $version,int $site): int {
    $u=catalogAccess($db,$user,$p,true);
    return action($db,$u,$key,'catalog.attach',[$p,$id,$version,$site],function()use($db,$u,$p,$id,$version,$site){
        catalogAccess($db,$u,$p,true);$s=catalogRow($db,$p,$id);if((int)$s['version']!==$version)throw new Problem('Сервис изменился.',409);
        entity($db,'SELECT id FROM infra_sites WHERE project_id=? AND id=?',[$p,$site]);
        if(query($db,'SELECT 1 FROM catalog_sites WHERE site_id=?',[$site])->fetchColumn())throw new Problem('Площадка уже закреплена за сервисом.',409);
        query($db,'INSERT INTO catalog_sites(project_id,service_id,site_id,linked_at) VALUES(?,?,?,?)',[$p,$id,$site,time()]);
        query($db,'UPDATE catalog_services SET version=version+1 WHERE id=?',[$id]);return $id;
    });
}
function catalogShift(PDO $db,array $user,int $p,string $key,int $id,int $version,int $to,string $note): int {
    $u=catalogAccess($db,$user,$p);$note=word($note,2000,'Контекст смены');
    return action($db,$u,$key,'catalog.shift',[$p,$id,$version,$to,$note],function()use($db,$u,$p,$id,$version,$to,$note){
        catalogAccess($db,$u,$p);$s=catalogRow($db,$p,$id);$from=(int)$s['oncall_id'];
        if(!roleAllows(projectRole($db,$u,$p),'manage')&&((int)$u['id']!==$from||!catalogPerson($db,$u,$p,$from,'duty')))throw new Problem('Передать смену может менеджер или действующий дежурный.',403);
        if((int)$s['version']!==$version||$from===$to)throw new Problem('Смена уже изменена или выбран текущий дежурный.',409);
        catalogRequirePerson($db,$u,$p,$to,'duty');
        $at=time();$event=insertId($db,'INSERT INTO catalog_shifts(project_id,service_id,actor_id,from_id,to_id,service_version,note,created_at) VALUES(?,?,?,?,?,?,?,?)',[$p,$id,$u['id'],$from,$to,$version+1,$note,$at]);
        coordinationCaptureShift($db,$u,$p,$s,$event,$at);
        query($db,'UPDATE catalog_services SET oncall_id=?,version=version+1 WHERE id=?',[$to,$id]);
        // Transfer only active incidents explicitly linked to this service and assigned to the outgoing person.
        $ids=query($db,"SELECT i.id FROM catalog_sites c JOIN ops_services o ON o.site_id=c.site_id AND o.project_id=c.project_id JOIN ops_service_incidents l ON l.service_id=o.id AND l.project_id=o.project_id JOIN incidents i ON i.id=l.incident_id AND i.project_id=l.project_id WHERE c.project_id=? AND c.service_id=? AND i.state<>'resolved' AND i.responsible_id=? ORDER BY i.id",[$p,$id,$from])->fetchAll(PDO::FETCH_COLUMN);
        foreach($ids as $incident){query($db,'UPDATE incidents SET responsible_id=?,version=version+1 WHERE project_id=? AND id=?',[$to,$p,$incident]);incidentEvent($db,$u,$p,(int)$incident,'assigned',['from'=>$from,'to'=>$to,'catalog_shift'=>$event]);}
        return $event;
    });
}
function catalogReplaceReview(PDO $db,array $user,int $p,string $key,int $service,int $version,int $task,int $previous,string $sha,string $hash,string $note): int {
    $u=catalogAccess($db,$user,$p,true);
    // Bind the request to the selected service version as well as the exact PR pin.
    return action($db,$u,$key,'catalog.review',[$p,$service,$version,$task,$previous,$sha,$hash,$note],function()use($db,$u,$p,$key,$service,$version,$task,$previous,$sha,$hash,$note){
        catalogAccess($db,$u,$p,true);$s=catalogRow($db,$p,$service);$link=leadLink($db,$p,$task);
        if((int)$s['version']!==$version)throw new Problem('Сервис изменился. Обновите страницу.',409);
        if(!$link||!(int)$link['active']||(int)$link['repository_binding']!==(int)$s['repository_binding'])throw new Problem('Review не относится к репозиторию сервиса.',409);
        return leadReview($db,$u,$p,substr(hash('sha256','catalog-review:'.$key),0,32),['task_id'=>$task,'previous_id'=>$previous,'operation'=>'replace','reviewer_id'=>$s['backup_id'],'note'=>$note,'head_sha'=>$sha,'pin_hash'=>$hash]);
    });
}
function catalogReviewStatus(?array $pin,array $event,bool $eligible): string {
    if(!$pin||!leadSame($pin,$event))return 'stale';
    return $eligible?'pending':'reviewer_unavailable';
}
function catalogQuality(PDO $db,int $p,int $service,int $now): array {
    // Only completed, actually started managed production deployments, after site attachment.
    $rows=query($db,"SELECT d.state,COUNT(*) AS n FROM catalog_sites c JOIN infra_sites s ON s.id=c.site_id AND s.project_id=c.project_id JOIN infra_environments e ON e.id=s.environment_id AND e.project_id=s.project_id JOIN deployments d ON d.site_id=s.id AND d.project_id=s.project_id WHERE c.project_id=? AND c.service_id=? AND e.kind='prod' AND d.started_at IS NOT NULL AND d.started_at>=c.linked_at AND d.finished_at>=? AND d.finished_at<=? AND d.state IN ('succeeded','failed','rolled_back','recovery_required') GROUP BY d.state",[$p,$service,$now-30*86400,$now])->fetchAll();
    $counts=array_fill_keys(['succeeded','failed','rolled_back','recovery_required'],0);foreach($rows as $r)$counts[$r['state']]=(int)$r['n'];
    $inc=query($db,"SELECT COUNT(*) AS linked,COUNT(i.resolved_at) AS resolved FROM catalog_sites c JOIN infra_sites s ON s.id=c.site_id AND s.project_id=c.project_id JOIN infra_environments e ON e.id=s.environment_id AND e.project_id=s.project_id JOIN deployments d ON d.site_id=s.id AND d.project_id=s.project_id JOIN ops_service_incidents l ON l.deployment_id=d.id AND l.project_id=d.project_id JOIN incidents i ON i.id=l.incident_id AND i.project_id=l.project_id WHERE c.project_id=? AND c.service_id=? AND e.kind='prod' AND d.started_at IS NOT NULL AND d.started_at>=c.linked_at AND d.finished_at>=? AND d.finished_at<=? AND d.state IN ('succeeded','failed','rolled_back','recovery_required')",[$p,$service,$now-30*86400,$now])->fetch();
    $total=array_sum($counts);return $counts+['total'=>$total,'success_bp'=>$total?intdiv($counts['succeeded']*10000,$total):null,'linked'=>(int)$inc['linked'],'resolved'=>(int)$inc['resolved']];
}
function catalogPage(PDO $db,array $user,?int $project,?int $selected,int $now,?int $selectedShift=null,int $reviewAfter=0): array {
    $u=organizationUser($db,$user);if(!mfaFresh())throw new Problem('Подтвердите второй фактор.',403);
    if(isset($_SESSION['uid']))requireIdentitySession($db,$u);
    $projects=rightProjects($db,$u,'connections');if($project!==null&&!isset($projects[$project]))throw new Problem('Нет доступа к проекту.',403);
    $services=$queue=$waits=$teams=[];$week=capacityCurrentWeek();$more=false;$serviceMore=false;$waitMore=false;
    foreach($projects as $p=>$title){$p=(int)$p;if($project!==null&&$p!==$project)continue;
        $role=projectRole($db,$u,$p);$projectPeople=planningPeople($db,$u,$p);$list=query($db,'SELECT s.*,r.full_name,r.active AS repo_active FROM catalog_services s JOIN github_repositories r ON r.id=s.repository_binding AND r.project_id=s.project_id WHERE s.project_id=? ORDER BY s.id LIMIT 101',[$p])->fetchAll();
        if(count($list)>100)$serviceMore=true;foreach(array_slice($list,0,100) as $s){if(count($services)>=100){$serviceMore=true;break;} $s['project_title']=$title;$s['people']=$projectPeople;foreach(['owner_id','backup_id','oncall_id'] as $field)$s[$field.'_valid']=catalogPerson($db,$u,$p,(int)$s[$field],$field==='oncall_id'?'duty':'review');$s['sites']=query($db,'SELECT c.*,s.site_name,e.kind,e.name FROM catalog_sites c JOIN infra_sites s ON s.id=c.site_id AND s.project_id=c.project_id JOIN infra_environments e ON e.id=s.environment_id AND e.project_id=s.project_id WHERE c.project_id=? AND c.service_id=? ORDER BY e.kind,s.id',[$p,$s['id']])->fetchAll();$s['quality']=catalogQuality($db,$p,(int)$s['id'],$now);if($selected!==null&&(int)$s['id']===$selected){$s['ecosystem']=ecosystemService($db,$u,$p,(int)$s['id'],$now);$s['ecosystem_deployments']=ecosystemDeployments($db,$u,$p,(int)$s['id']);}$services[]=$s;}
        if(!roleAllows($role,'work'))continue;
        $team=coordinationTeam($db,$u,$p,$week);$teams[$p]=['title'=>$title,'people'=>$team];
        $backupServices=query($db,'SELECT id,version,name,repository_binding,backup_id FROM catalog_services WHERE project_id=? ORDER BY id',[$p])->fetchAll();
        $rows=coordinationPending($db,$p,null,101);
        if(count($rows)>100)$more=true;foreach(array_slice($rows,0,100) as $r){$pin=leadPin(leadLink($db,$p,(int)$r['task_id']),$now);$r['status']=catalogReviewStatus($pin,$r,(int)$r['assignee_id']!==(int)$r['reviewer_id']&&catalogPerson($db,$u,$p,(int)$r['reviewer_id'],'review'));$r['pin_hash']=leadPinHash($pin);$r['project_title']=$title;$r['people']=$projectPeople;$r['manage']=roleAllows($role,'manage');$r['availability']=$team[$r['reviewer_id']]??null;$r['backups']=coordinationBackups($db,$u,$p,$r,$team,$backupServices);$queue[]=$r;}
        $rows=query($db,"SELECT d.task_id,d.prerequisite_id,w.id,w.started_at,w.observed_only,w.reason,t.title,p.title AS prerequisite_title,p.due_on,p.assignee_id FROM task_dependencies d JOIN tasks t ON t.id=d.task_id AND t.project_id=d.project_id JOIN tasks p ON p.id=d.prerequisite_id AND p.project_id=d.project_id LEFT JOIN lead_waits w ON w.project_id=d.project_id AND w.task_id=d.task_id AND w.prerequisite_id=d.prerequisite_id AND w.ended_at IS NULL WHERE d.project_id=? AND p.state<>'done' ORDER BY CASE WHEN w.started_at IS NULL THEN 1 ELSE 0 END,w.started_at,d.task_id,d.prerequisite_id LIMIT 101",[$p])->fetchAll();if(count($rows)>100)$waitMore=true;foreach(array_slice($rows,0,100) as $w){$w['project_title']=$title;$w['project_id']=$p;$waits[]=$w;}
    }
    usort($queue,fn($a,$b)=>[(int)$a['waiting_since'],(int)$a['id']]<=>[(int)$b['waiting_since'],(int)$b['id']]);usort($waits,fn($a,$b)=>[(int)($a['started_at']??PHP_INT_MAX),(int)$a['task_id'],(int)$a['prerequisite_id']]<=>[(int)($b['started_at']??PHP_INT_MAX),(int)$b['task_id'],(int)$b['prerequisite_id']]);$more=$more||count($queue)>100;$waitMore=$waitMore||count($waits)>100;
    $queue=array_slice($queue,0,100);$waits=array_slice($waits,0,100);
    $detail=null;$shiftDetails=null;$people=$dutyPeople=$available=$shifts=$open=[];$manage=$canShift=false;
    if($project!==null){$manage=roleAllows(projectRole($db,$u,$project),'manage');foreach(planningPeople($db,$u,$project) as $id=>$name){if(catalogPerson($db,$u,$project,(int)$id,'review'))$people[$id]=$name;if(catalogPerson($db,$u,$project,(int)$id,'duty'))$dutyPeople[$id]=$name;}}
    if($selected!==null){if($project===null)throw new Problem('Выберите проект.');$detail=catalogRow($db,$project,$selected);$canShift=$manage||((int)$detail['oncall_id']===(int)$u['id']&&isset($dutyPeople[$u['id']]));
        $available=query($db,'SELECT s.id,s.site_name,e.kind FROM infra_sites s JOIN infra_environments e ON e.id=s.environment_id AND e.project_id=s.project_id WHERE s.project_id=? AND NOT EXISTS(SELECT 1 FROM catalog_sites c WHERE c.site_id=s.id) ORDER BY s.id',[$project])->fetchAll();
        $shifts=query($db,'SELECT * FROM catalog_shifts WHERE project_id=? AND service_id=? ORDER BY id DESC LIMIT 100',[$project,$selected])->fetchAll();
        if(roleAllows(projectRole($db,$u,$project),'work')&&($selectedShift!==null||$shifts))$shiftDetails=coordinationShiftDetails($db,$u,$project,$selected,$selectedShift??(int)$shifts[0]['id'],$reviewAfter);
        $open=query($db,"SELECT DISTINCT i.id,i.condition_code,i.state,i.detected_at,i.response_due,i.responsible_id FROM catalog_sites c JOIN ops_services o ON o.site_id=c.site_id AND o.project_id=c.project_id JOIN ops_service_incidents l ON l.service_id=o.id AND l.project_id=o.project_id JOIN incidents i ON i.id=l.incident_id AND i.project_id=l.project_id WHERE c.project_id=? AND c.service_id=? AND i.state<>'resolved' ORDER BY i.id LIMIT 101",[$project,$selected])->fetchAll();
    }
    return compact('projects','project','services','queue','waits','more','serviceMore','waitMore','detail','people','dutyPeople','available','shifts','open','manage','canShift','now','teams','week','shiftDetails');
}
