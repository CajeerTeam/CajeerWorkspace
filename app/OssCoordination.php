<?php
declare(strict_types=1);
namespace Workspace;
use PDO;

/** Each compatibility target maps to an exact required GitHub check name. */
function ossCompatibility(mixed $raw): array {
    if(!is_string($raw)||strlen($raw)>8000)throw new Problem('Укажите матрицу совместимости.');
    $targets=[];
    foreach(preg_split('/\r\n|\r|\n/',$raw) as $row){
        if(trim($row)==='')continue;
        $parts=explode('=',$row,2);
        if(count($parts)!==2)throw new Problem('Формат: платформа = CI check.');
        $label=word($parts[0],100,'Платформа');$check=word($parts[1],200,'CI check');
        if(isset($targets[$label])||count($targets)>=30||in_array($check,$targets,true))throw new Problem('Нужны уникальные платформы и имена checks (до 30).');
        $targets[$label]=$check;
    }
    if(!$targets)throw new Problem('Укажите хотя бы одну платформу.');
    ksort($targets,SORT_STRING);return $targets;
}
function ossDocumentationPath(mixed $raw): string {
    $path=word($raw,240,'Путь документации');
    if(!preg_match('~\A(?:[A-Za-z0-9_-][A-Za-z0-9_.-]*/)*[A-Za-z0-9_-][A-Za-z0-9_.-]*\.(?:md|rst|txt)\z~i',$path))throw new Problem('Укажите путь к Markdown, RST или TXT в репозитории.');
    return $path;
}
function ossDutyEligible(PDO $db,array $u,int $pid,int $id): bool {
    try{ $person=organizationUser($db,['id'=>$id],(int)$u['organization_id']);ossLineMaintainer($db,$person,$pid);return true; }
    catch(Problem){return false;}
}
function ossPolicy(PDO $db,int $pid,int $lid): ?array {
    return query($db,'SELECT * FROM oss_line_policies WHERE project_id=? AND line_id=?',[$pid,$lid])->fetch()?:null;
}
function ossPolicySave(PDO $db,array $user,int $pid,string $key,array $f): int {
    $u=ossLineMaintainer($db,$user,$pid);ossLineConfirm($db,$u);
    $lid=numberId($f['line_id']??0);$version=workloadInt($f['version']??null,0,PHP_INT_MAX);
    $duty=numberId($f['duty_id']??0);$backup=numberId($f['backup_id']??0);
    if($duty===$backup)throw new Problem('Дежурный и резервный сопровождающий должны различаться.');
    $compat=json_encode(ossCompatibility($f['compatibility']??null),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    $doc=ossDocumentationPath($f['documentation_path']??null);
    return action($db,$u,$key,'oss.policy',[$pid,$lid,$version,$duty,$backup,$compat,$doc],function()use($db,$u,$pid,$lid,$version,$duty,$backup,$compat,$doc){
        ossLineMaintainer($db,$u,$pid);ossLineConfirm($db,$u);$line=ossLine($db,$pid,$lid);$old=ossPolicy($db,$pid,$lid);
        if(!(int)$line['active']||($old?(int)$old['version']:0)!==$version)throw new Problem('Линия или политика изменились.',409);
        if(!ossDutyEligible($db,$u,$pid,$duty)||!ossDutyEligible($db,$u,$pid,$backup))throw new Problem('Сопровождающий не имеет полномочий в проекте.',403);
        query($db,'INSERT INTO oss_line_policies(project_id,line_id,duty_id,backup_id,compatibility,documentation_path,updated_at) VALUES(?,?,?,?,?,?,?) ON CONFLICT(line_id) DO UPDATE SET duty_id=excluded.duty_id,backup_id=excluded.backup_id,compatibility=excluded.compatibility,documentation_path=excluded.documentation_path,updated_at=excluded.updated_at,version=oss_line_policies.version+1',[$pid,$lid,$duty,$backup,$compat,$doc,time()]);
        auditEvent($db,$u,$pid,'oss.policy.changed',$lid,'duty='.$duty.'; backup='.$backup.'; previous_duty='.($old['duty_id']??0));return $pid;
    });
}
/** Verify upstream identifiers using the same scoped GitHub installation. */
function ossSourceEvidence(callable $read,array $repo,array $fixes): array {
    $name=strtolower(ghName($repo['full_name']));$rid=(int)$repo['repository_id'];$sources=[];
    foreach($fixes as $f){$url=ossUpstream($f['upstream_url'],$name);preg_match('~/(issues|pull)/([1-9][0-9]*)$~',$url,$m);$n=(int)$m[2];$issue=$m[1]==='issues';
        $source=$read(($issue?'/issues/':'/pulls/').$n);
        if(ghId($source['number']??null)!==$n||($issue?(isset($source['pull_request'])||strtolower((string)($source['repository_url']??''))!=='https://api.github.com/repos/'.$name):ghId($source['base']['repo']['id']??null)!==$rid))throw new Problem('Исходный issue/PR не подтверждён в upstream.',409);
        $sources[]=['contribution_id'=>(int)$f['contribution_id'],'source_kind'=>$issue?'issue':'pull','source_number'=>$n,'source_id'=>ghId($source['id']??null),'fix_pr'=>(int)$f['pr_number']];
    }
    return $sources;
}
/** Prove CI, exact changelog, documentation blob and available assets at the resolved tag. */
function ossReleaseEvidence(callable $read,array $policy,string $tag,string $sha,string $notes,int $releaseId): array {
    $matrix=json_decode($policy['compatibility'],true,32,JSON_THROW_ON_ERROR);
    if(!is_array($matrix)||!$matrix)throw new Problem('Матрица совместимости отсутствует.',409);
    $ci=releaseCI($read,$sha,array_values($matrix));
    $path=ossDocumentationPath($policy['documentation_path']);
    $doc=$read('/contents/'.implode('/',array_map('rawurlencode',explode('/',$path))).'?ref='.$sha);
    if(($doc['type']??null)!=='file'||($doc['path']??null)!==$path||($doc['encoding']??null)!=='base64'||!is_string($doc['content']??null)||!is_int($doc['size']??null)||$doc['size']<1||$doc['size']>1000000)throw new Problem('Документация отсутствует или не является читаемым файлом на SHA выпуска.',409);
    $content=base64_decode(preg_replace('/\s+/','',$doc['content']),true);
    $blob=releaseSha($doc['sha']??null);
    if($content===false||strlen($content)!==$doc['size']||trim($content)===''||!preg_match('//u',$content)||hash('sha1','blob '.strlen($content)."\0".$content)!==$blob)throw new Problem('Содержимое документации не подтверждено.',409);
    $release=$read('/releases/tags/'.rawurlencode($tag));
    if(ghId($release['id']??null)!==$releaseId||($release['tag_name']??null)!==$tag||($release['draft']??null)!==false||!is_string($release['published_at']??null)||strtotime($release['published_at'])===false||releaseNotes($release['body']??null)!==releaseNotes($notes))throw new Problem('Changelog GitHub не совпадает с заявленным.',409);
    $assets=[];$complete=false;
    for($page=1;$page<=10;$page++){
        $rows=$read('/releases/'.$releaseId.'/assets?per_page=100&page='.$page);
        if(!array_is_list($rows)||count($rows)>100)throw new Problem('Не удалось получить полный список артефактов.',409);
        foreach($rows as $a){$id=ghId($a['id']??null);if(isset($assets[$id])||($a['state']??null)!=='uploaded'||!is_int($a['size']??null)||$a['size']<=0)throw new Problem('Артефакт не готов или список изменился.',409);
            $digest=$a['digest']??null;if(!is_string($digest)||!preg_match('/\Asha256:[a-f0-9]{64}\z/',$digest))throw new Problem('Артефакт не имеет SHA-256.',409);
            $assets[$id]=['id'=>$id,'name'=>word($a['name']??null,200,'Артефакт'),'size'=>$a['size'],'digest'=>$digest];}
        if(count($rows)<100){$complete=true;break;}
    }
    if(!$assets||!$complete)throw new Problem('Нужен хотя бы один опубликованный артефакт и полный список.',409);
    if(count($assets)>30)throw new Problem('За один выпуск допускается до 30 артефактов.',409);
    foreach($assets as $a){$current=$read('/releases/assets/'.$a['id']);if(ghId($current['id']??null)!==$a['id']||($current['state']??null)!=='uploaded'||($current['name']??null)!==$a['name']||($current['size']??null)!==$a['size']||($current['digest']??null)!==$a['digest'])throw new Problem('Артефакт изменился во время проверки.',409);}
    ksort($assets,SORT_NUMERIC);
    if(releaseResolveTag($read,$tag)['commit_sha']!==$sha)throw new Problem('Тег изменился во время проверки.',409);
    $again=$read('/releases/tags/'.rawurlencode($tag));
    if(ghId($again['id']??null)!==$releaseId||($again['tag_name']??null)!==$tag||($again['draft']??null)!==false||($again['published_at']??null)!==$release['published_at']||releaseNotes($again['body']??null)!==releaseNotes($notes))throw new Problem('Релиз изменился во время проверки.',409);
    return ['sha'=>$sha,'policy_version'=>(int)$policy['version'],'duty_id'=>(int)$policy['duty_id'],'backup_id'=>(int)$policy['backup_id'],'compatibility'=>$matrix,'ci'=>$ci,'documentation'=>['path'=>$path,'blob_sha'=>$blob,'sha256'=>hash('sha256',$content)],'changelog_sha256'=>hash('sha256',releaseNotes($notes)),'assets'=>array_values($assets)];
}
function ossEvidenceData(?array $row): ?array {
    if(!$row)return null;
    if(!hash_equals($row['evidence_hash'],hash('sha256',$row['evidence'])))throw new Problem('Нарушена целостность доказательств выпуска.',503);
    return json_decode($row['evidence'],true,32,JSON_THROW_ON_ERROR);
}
function ossTriagePage(PDO $db,array $user,?int $project,int $page,string $state): array {
    $u=organizationUser($db,$user);ossLineConfirm($db,$u);
    if($project!==null)ossLineMaintainer($db,$u,$project);
    [$scope,$args]=projectRightScope($db,$u,'manage');$where="$scope AND p.kind='oss'";
    if($project!==null){$where.=' AND p.id=?';$args[]=$project;}
    choice($state,['open'=>'','all'=>'','unassigned'=>'','released'=>'']);
    $where.=match($state){'open'=>" AND c.state<>'rejected' AND (f.state IS NULL OR f.state IN ('planned','ready','deferred'))",'unassigned'=>' AND f.line_id IS NULL','released'=>" AND f.state='released'",default=>''};
    $rows=query($db,"SELECT p.id project_id,p.title project_title,c.id contribution_id,c.title,c.state contribution_state,c.upstream_url,c.task_id,c.created_at,f.line_id,f.state line_state,f.pr_number,f.release_id,l.label,l.branch,l.active,r.tag,r.commit_sha,op.duty_id,op.backup_id,du.name duty_name,bu.name backup_name FROM projects p JOIN oss_projects o ON o.project_id=p.id JOIN oss_contributions c ON c.project_id=p.id LEFT JOIN oss_line_fixes f ON f.project_id=p.id AND f.contribution_id=c.id LEFT JOIN oss_lines l ON l.project_id=p.id AND l.id=f.line_id LEFT JOIN oss_line_releases r ON r.project_id=p.id AND r.line_id=f.line_id AND r.id=f.release_id LEFT JOIN oss_line_policies op ON op.project_id=p.id AND op.line_id=f.line_id LEFT JOIN users du ON du.id=op.duty_id LEFT JOIN users bu ON bu.id=op.backup_id WHERE $where ORDER BY c.created_at,c.id,COALESCE(f.line_id,0) LIMIT 51 OFFSET ".ossPageOffset($page),$args)->fetchAll();
    $more=count($rows)>50;$rows=array_slice($rows,0,50);$eligible=[];
    foreach($rows as &$r){foreach(['duty','backup'] as $kind){$id=(int)($r[$kind.'_id']??0);$k=$r['project_id'].':'.$id;$r[$kind.'_eligible']=$id>0&&($eligible[$k]??=ossDutyEligible($db,$u,(int)$r['project_id'],$id));if(!$r[$kind.'_eligible'])$r[$kind.'_name']=null;}}unset($r);
    return compact('rows','project','page','state','more');
}
