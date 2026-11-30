<?php
declare(strict_types=1);
namespace Workspace;

/** Operator opt-in, keyed by immutable GitHub repository ID. No remote URLs are fetched. */
function dxPreviewConfig(int $repository): ?array {
    $raw=getenv('WORKSPACE_GITHUB_PREVIEWS');
    if($raw===false||$raw==='')return null;
    if(strlen($raw)>65536)throw new Problem('Слишком большая конфигурация preview.',503);
    try{$all=json_decode($raw,true,16,JSON_THROW_ON_ERROR);}catch(\JsonException){throw new Problem('Некорректная конфигурация preview.',503);}
    if(!is_array($all))throw new Problem('Некорректная конфигурация preview.',503);
    if(!array_key_exists($repository,$all))return null;
    $c=$all[$repository];
    if(!is_array($c)||!is_int($c['ttl_hours']??null)||$c['ttl_hours']<1||$c['ttl_hours']>168||!is_string($c['host']??null)||!preg_match('/\A(?=.{1,253}\z)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?\z/',$c['host']))throw new Problem('Некорректные host/ttl_hours preview.',503);
    if(array_key_exists('workflow_id',$c)&&(!is_int($c['workflow_id'])||$c['workflow_id']<1))throw new Problem('Некорректный workflow_id preview.',503);
    return ['host'=>$c['host'],'ttl_hours'=>$c['ttl_hours']]+(isset($c['workflow_id'])?['workflow_id'=>$c['workflow_id']]:[]);
}
function dxSha(mixed $sha): bool {return is_string($sha)&&preg_match('/\A[a-f0-9]{40}\z/',$sha)===1;}
function dxDate(mixed $date): int {
    if(!is_string($date)||!preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/',$date))throw new GitHubFailure(502);
    $t=strtotime($date);if($t===false||gmdate('Y-m-d\TH:i:s\Z',$t)!==$date)throw new GitHubFailure(502);return $t;
}
function dxPreviewUrl(mixed $url,string $host): ?string {
    if(!is_string($url)||strlen($url)>2048||preg_match('/[\x00-\x20\x7f\\\\]/',$url)||!filter_var($url,FILTER_VALIDATE_URL))return null;
    $p=parse_url($url);
    if(!$p||($p['scheme']??'')!=='https'||strtolower($p['host']??'')!==$host||isset($p['user'])||isset($p['pass'])||isset($p['query'])||isset($p['fragment'])||isset($p['port']))return null;
    return $url;
}
function dxEnvironment(int $pr): string {return 'workspace-preview-pr-'.$pr;}
/** Read latest deployment in the dedicated PR environment; never fall back to an older success. */
function dxPreviewRead(callable $read,int $pr,string $sha,array $config,int $now): array {
    $env=dxEnvironment($pr);
    $rows=$read('/deployments?environment='.rawurlencode($env).'&per_page=100&page=1');
    if(!array_is_list($rows)||count($rows)>100)throw new GitHubFailure(502);
    if(!$rows)return ['state'=>'missing'];
    $latest=null;$seen=[];
    foreach($rows as $d){
        if(!is_array($d)||($d['environment']??null)!==$env||!dxSha($d['sha']??null))throw new GitHubFailure(502);
        $id=ghId($d['id']??null);$created=dxDate($d['created_at']??null);
        if(isset($seen[$id])||$created>$now+60)throw new GitHubFailure(502);$seen[$id]=true;
        if($latest===null||[$created,$id]>[$latest['created'],$latest['id']])$latest=['id'=>$id,'created'=>$created,'raw'=>$d];
    }
    // GitHub returns newest deployments first. A full page without the newest at its head is not trustworthy.
    if(count($rows)===100&&ghId($rows[0]['id'])!==$latest['id'])throw new GitHubFailure(502);
    $d=$latest['raw'];$expires=$latest['created']+$config['ttl_hours']*3600;
    $out=['id'=>$latest['id'],'sha'=>$d['sha'],'created_at'=>$latest['created'],'expires_at'=>$expires,'state'=>'pending'];
    if(($d['transient_environment']??null)!==true||($d['production_environment']??null)!==false)return array_replace($out,['state'=>'invalid']);
    if($d['sha']!==$sha)return array_replace($out,['state'=>'stale']);
    $statuses=$read('/deployments/'.$latest['id'].'/statuses?per_page=100&page=1');
    if(!array_is_list($statuses)||count($statuses)>100)throw new GitHubFailure(502);
    $last=null;$seen=[];
    foreach($statuses as $s){
        if(!is_array($s))throw new GitHubFailure(502);
        $id=ghId($s['id']??null);$at=dxDate($s['created_at']??null);
        if(isset($seen[$id])||$at<$latest['created']||$at>$now+60)throw new GitHubFailure(502);$seen[$id]=true;
        if($last===null||[$at,$id]>[$last['at'],$last['id']])$last=['at'=>$at,'id'=>$id,'raw'=>$s];
    }
    if($last&&count($statuses)===100&&ghId($statuses[0]['id'])!==$last['id'])throw new GitHubFailure(502);
    if($last){
        $s=$last['raw'];$state=$s['state']??null;
        if(!in_array($state,['queued','pending','in_progress','success','failure','error','inactive'],true)||($s['environment']??$env)!==$env)throw new GitHubFailure(502);
        $out['state']=$state;$out['status_at']=$last['at'];
        if($state==='success'){
            $url=dxPreviewUrl($s['environment_url']??null,$config['host']);
            if($url===null)$out['state']='invalid';else $out['url']=$url;
        }
    }
    if($out['state']==='inactive')$out['retirement_reason']=['Workspace preview retired: ttl_expired'=>'ttl_expired','Workspace preview retired: pr_closed'=>'pr_closed','Workspace preview retired: sha_changed'=>'sha_changed'][$last['raw']['description']??'']??'unknown';
    if($expires<=$now&&!in_array($out['state'],['inactive','invalid'],true)){$out['previous_state']=$out['state'];$out['state']='expired';}
    if($out['state']!=='success')unset($out['url']);
    return $out;
}
/** Confirm a real GitHub blob at the pinned commit, without executing or retaining its contents. */
function dxDevcontainer(callable $read,string $sha): array {
    foreach(['.devcontainer/devcontainer.json','.devcontainer.json'] as $path){
        try{$row=$read('/contents/'.$path.'?ref='.$sha);}catch(GitHubFailure $e){if($e->http===404)continue;throw $e;}
        if(($row['type']??null)!=='file'||($row['path']??null)!==$path||($row['encoding']??null)!=='base64'||!is_string($row['content']??null)||strlen($row['content'])>400000||!is_int($row['size']??null)||$row['size']<1||$row['size']>262144||!dxSha($row['sha']??null))throw new GitHubFailure(502);
        $blob=base64_decode($row['content'],true);
        if($blob===false||strlen($blob)!==$row['size']||!hash_equals($row['sha'],sha1('blob '.strlen($blob)."\0".$blob))||!preg_match('//u',$blob))throw new GitHubFailure(502);
        return ['state'=>'found','path'=>$path,'blob_sha'=>$row['sha']];
    }
    return ['state'=>'missing'];
}
function dxObserve(GitHubApp $app,array $repo,array $link,array $snapshot,array $baseAccess): array {
    $sha=$snapshot['head_sha'];$number=(int)$link['number'];$observed=time();
    $out=['sha'=>$sha,'observed_at'=>$observed,'container'=>['state'=>'unavailable'],'preview'=>['state'=>'disabled'],'reviews'=>['state'=>'unavailable'],'rebuild'=>['state'=>'disabled']];
    try{$config=dxPreviewConfig((int)$repo['repository_id']);}catch(Problem){$config=null;$out['preview']=['state'=>'configuration_error'];}
    if($config)$out['preview']=['state'=>'unavailable'];
    if($snapshot['state']!=='open'||$snapshot['merged']){$out['preview']=['state'=>'closed'];return $out;}
    $read=fn(string $suffix)=>$app->releaseRead($baseAccess,$suffix);
    $pr=$read('/pulls/'.$number);
    if(ghId($pr['number']??null)!==$number||ghId($pr['base']['repo']['id']??null)!==(int)$repo['repository_id']||($pr['head']['sha']??null)!==$sha||($pr['state']??null)!=='open'||($pr['merged']??null)!==false)throw new GitHubFailure(409);
    // A fork can contain untrusted code and may not be readable using the base-repository token.
    try{$out['reviews']=dxReviews($read,$number,$sha);}catch(GitHubFailure $e){if($e->retryAt>time())throw $e;}catch(\Throwable){}
    if((string)($pr['head']['repo']['id']??'')!==(string)$repo['repository_id'])$out['container']=['state'=>'fork'];
    else {
        try{
            $access=$app->access((int)$repo['installation_id'],(int)$repo['repository_id'],true);
            $out['container']=dxDevcontainer(fn(string $suffix)=>$app->releaseRead($access,$suffix),$sha);
        }catch(GitHubFailure $e){if($e->retryAt>time())throw $e;$out['container']=['state'=>'unavailable'];}catch(\Throwable){$out['container']=['state'=>'unavailable'];}
    }
    if($config){
        try{
            $previewAccess=$app->access((int)$repo['installation_id'],(int)$repo['repository_id'],false,true);
            $out['preview']=dxPreviewRead(fn(string $suffix)=>$app->releaseRead($previewAccess,$suffix),$number,$sha,$config,time());
        }catch(GitHubFailure $e){if($e->retryAt>time())throw $e;$out['preview']=['state'=>'unavailable'];}catch(\Throwable){$out['preview']=['state'=>'unavailable'];}
    }
    if(isset($config['workflow_id'])&&($out['container']['state']??null)!=='fork'){
        $out['rebuild']=['state'=>'unavailable'];
        try{$actions=$app->access((int)$repo['installation_id'],(int)$repo['repository_id'],false,false,'read');$out['rebuild']=dxWorkflowRun(fn(string $suffix)=>$app->releaseRead($actions,$suffix),(int)$repo['repository_id'],$number,$sha,$config['workflow_id']);}
        catch(GitHubFailure $e){if($e->retryAt>time())throw $e;}catch(\Throwable){}
    }
    $current=$read('/pulls/'.$number);
    if(($current['head']['sha']??null)!==$sha||($current['state']??null)!=='open'||($current['merged']??null)!==false)throw new GitHubFailure(409);
    $out['observed_at']=time();
    return $out;
}
/** Fail closed at read time: config, freshness, PR state and exact SHA are checked again. */
function dxTask(array $github,int $task,int $now): ?array {
    $repo=$github['repository'];if(!(int)$repo['active'])return null;
    $name=ghName($repo['full_name']);$clone='https://github.com/'.$name.'.git';
    $out=['clone'=>$clone,'ide'=>'vscode://vscode.git/clone?url='.rawurlencode($clone),'command'=>null,'container'=>['state'=>'unverified'],'preview'=>['state'=>'disabled'],'ci'=>['state'=>'unverified'],'reviews'=>['state'=>'unverified'],'rebuild'=>['state'=>'disabled']];
    $link=$github['link'];$remote=$link['data']??null;
    try{$config=dxPreviewConfig((int)$repo['repository_id']);}catch(Problem){$config=null;$out['preview']=['state'=>'configuration_error'];}
    if($config)$out['preview']=['state'=>'unverified'];
    if(($link['kind']??null)!=='pull'||!is_array($remote)||!dxSha($remote['head_sha']??null))return $out;
    $sha=$remote['head_sha'];$out['sha']=$sha;$out['commit_url']='https://github.com/'.$name.'/commit/'.$sha;$dx=$remote['developer_experience']??null;
    if(($remote['state']??null)!=='open'||!empty($remote['merged'])){$out['preview']=['state'=>'closed'];return $out;}
    if(!is_array($dx)||($dx['sha']??null)!==$sha||!is_int($dx['observed_at']??null)||$dx['observed_at']>$now||$now-$dx['observed_at']>900||$link['synced_at']===null||(int)$link['synced_at']>$now||$now-(int)$link['synced_at']>900||$link['last_error']!==''||$repo['last_error']!==''||!empty($github['pending'])){
        if($config)$out['preview']=['state'=>'stale_observation'];$out['ci']=['state'=>'stale'];$out['reviews']=['state'=>'stale'];return $out;
    }
    $out['container']=$dx['container'];$out['observed_at']=$dx['observed_at'];
    $out['ci']=dxCi($remote);$out['reviews']=$dx['reviews']??['state'=>'unverified'];
    if(in_array($out['reviews']['state']??null,['observed','incomplete'],true)&&($out['reviews']['sha']??null)!==$sha)$out['reviews']=['state'=>'stale'];
    if(isset($config['workflow_id'])){ $out['rebuild']=$dx['rebuild']??['state'=>'unverified']; if(in_array($out['rebuild']['state']??null,['ready','running'],true)&&(($out['rebuild']['workflow_id']??null)!==$config['workflow_id']||($out['rebuild']['sha']??null)!==$sha))$out['rebuild']=['state'=>'unverified']; }
    $out['rebuild_allowed']=!empty($github['rebuild']);
    if($out['container']['state']==='found'){
        $folder='workspace-task-'.$task;$number=ghId($link['number']);$path=$out['container']['path'];
        if(!in_array($path,['.devcontainer/devcontainer.json','.devcontainer.json'],true))throw new \LogicException('Invalid devcontainer path');
        $out['command']="git clone --no-checkout -- '$clone' '$folder' &&\n  git -C '$folder' fetch origin 'refs/pull/$number/head' &&\n  git -C '$folder' checkout --detach '$sha' &&\n  devcontainer up --workspace-folder '$folder' --config \"\$PWD/$folder/$path\" &&\n  code '$folder'";
    }
    if($config){
        $p=$dx['preview']??['state'=>'unverified'];unset($p['url']);
        if(isset($p['created_at']))$p['expires_at']=(int)$p['created_at']+$config['ttl_hours']*3600;
        if(isset($p['sha'])&&$p['sha']!==$sha)$p['state']='stale';
        elseif(isset($p['expires_at'])&&$p['expires_at']<=$now&&!in_array($p['state'],['inactive','invalid','expired'],true)){$p['previous_state']=$p['state'];$p['state']='expired';}
        if($p['state']==='success'){
            $u=dxPreviewUrl($dx['preview']['url']??null,$config['host']);
            if($u!==null&&isset($p['expires_at'])&&$p['expires_at']>$now&&($p['sha']??null)===$sha)$p['url']=$u;else $p['state']='invalid';
        }
        $out['preview']=$p;
    }
    return $out;
}

/** CI evidence is for the head SHA only; not a branch-protection or merge authorization decision. */
function dxCi(array $snapshot): array {
    $checks=$snapshot['checks']??[];$status=$snapshot['commit_status']??null;$state='success';
    if(empty($snapshot['complete']))$state='incomplete';
    elseif(in_array($status,['failure','error'],true))$state='failure';
    elseif(!$checks)$state='unverified';
    else {
        $pending=$status==='pending';$failed=false;
        foreach($checks as $check){
            if(($check['status']??null)!=='completed')$pending=true;
            elseif(!in_array($check['conclusion']??null,['success','neutral','skipped'],true))$failed=true;
        }
        $state=$failed?'failure':($pending?'pending':($status==='success'?'success':'unverified'));
    }
    return ['state'=>$state,'checks'=>$checks,'commit_status'=>$status,'sha'=>$snapshot['head_sha']];
}
/** Do not retain review bodies or treat a review of a previous commit as approval of this SHA. */
function dxReviews(callable $read,int $pr,string $sha): array {
    $seen=[];$reviews=[];$old=0;$complete=false;
    for($page=1;$page<=10;$page++){
        $rows=$read('/pulls/'.$pr.'/reviews?per_page=100&page='.$page);
        if(!array_is_list($rows)||count($rows)>100)throw new GitHubFailure(502);
        foreach($rows as $row){
            if(!is_array($row))throw new GitHubFailure(502);
            $id=ghId($row['id']??null);if(isset($seen[$id]))throw new GitHubFailure(502);$seen[$id]=true;
            $state=$row['state']??null;
            if(!in_array($state,['APPROVED','CHANGES_REQUESTED','COMMENTED','DISMISSED','PENDING'],true))throw new GitHubFailure(502);
            if($state==='PENDING')continue;
            if(!dxSha($row['commit_id']??null))throw new GitHubFailure(502);
            if($row['commit_id']!==$sha){$old++;continue;}
            $reviews[]=['id'=>$id,'login'=>ghText($row['user']['login']??'Deleted user',100),'state'=>$state,'submitted_at'=>dxDate($row['submitted_at']??null)];
        }
        if(count($rows)<100){$complete=true;break;}
    }
    usort($reviews,fn($a,$b)=>[$b['submitted_at'],$b['id']]<=>[$a['submitted_at'],$a['id']]);
    return ['state'=>$complete?'observed':'incomplete','sha'=>$sha,'reviews'=>$reviews,'older_count'=>$old];
}
function dxRebuildRole(string $role): bool {return roleAllows($role,'manage')||roleAllows($role,'operations');}
/** Accept only a run of the configured workflow for this repository, PR and exact head. */
function dxRunIdentity(array $row,int $repo,int $pr,string $sha,int $workflow): ?array {
    if(($row['head_sha']??null)!==$sha||(string)($row['workflow_id']??'')!==(string)$workflow||($row['event']??null)!=='pull_request'||(string)($row['repository']['id']??'')!==(string)$repo||(string)($row['head_repository']['id']??'')!==(string)$repo)return null;
    $prs=$row['pull_requests']??null;if(!is_array($prs)||!array_is_list($prs))throw new GitHubFailure(502);
    // Avoid rerunning a run shared by several PRs or without a provable PR association.
    if(count($prs)!==1||(string)($prs[0]['number']??'')!==(string)$pr||(string)($prs[0]['base']['repo']['id']??'')!==(string)$repo)return null;
    $state=$row['status']??null;if(!in_array($state,['completed','queued','in_progress','requested','waiting','pending'],true))throw new GitHubFailure(502);
    return ['state'=>$state==='completed'?'ready':'running','id'=>ghId($row['id']??null),'attempt'=>ghId($row['run_attempt']??null),'workflow_id'=>$workflow,'sha'=>$sha,'created_at'=>dxDate($row['created_at']??null)];
}
function dxWorkflowRun(callable $read,int $repo,int $pr,string $sha,int $workflow): array {
    $batch=$read('/actions/workflows/'.$workflow.'/runs?head_sha='.$sha.'&event=pull_request&per_page=100&page=1');
    $rows=$batch['workflow_runs']??null;$total=$batch['total_count']??null;
    if(!is_array($rows)||!array_is_list($rows)||count($rows)>100||!is_int($total)||$total<0)throw new GitHubFailure(502);
    if($total!==count($rows))return ['state'=>'incomplete'];
    $latest=null;$seen=[];
    foreach($rows as $row){if(!is_array($row))throw new GitHubFailure(502);$r=dxRunIdentity($row,$repo,$pr,$sha,$workflow);if(!$r)continue;if(isset($seen[$r['id']]))throw new GitHubFailure(502);$seen[$r['id']]=true;if($latest===null||[$r['created_at'],$r['id']]>[$latest['created_at'],$latest['id']])$latest=$r;}
    return $latest??['state'=>'missing'];
}
function dxInternalReview(?array $event,array $github,array $dx): array {
    if(!$event)return ['state'=>'missing'];
    $link=$github['link'];$repo=$github['repository'];
    $pin=isset($dx['observed_at'])?['repository_binding'=>(int)$repo['id'],'generation'=>(int)$repo['generation'],'link_version'=>(int)$link['version'],'pr_number'=>(int)$link['number'],'head_sha'=>$dx['sha']]:null;
    return ['state'=>leadSame($pin,$event)?$event['state']:'stale','sha'=>$event['head_sha'],'reviewer_id'=>(int)$event['reviewer_id'],'created_at'=>(int)$event['created_at']];
}
/** Validate role, task/PR binding and fresh evidence before acquiring the external write credential. */
function dxRebuildContext(\PDO $db,array $user,int $project,int $task,string $sha,int $run,int $attempt): array {
    $u=organizationUser($db,$user);requireProjectRight($db,$u,$project,'connections');
    if(!dxRebuildRole(projectRole($db,$u,$project)))throw new Problem('Пересборка доступна владельцу, менеджеру проекта или оператору.',403);
    if(isset($_SESSION['uid']))requireIdentitySession($db,$u);
    entity($db,'SELECT id FROM tasks WHERE project_id=? AND id=?',[$project,$task]);
    $gh=ghTaskData($db,$u,$project,$task);$dx=$gh?dxTask($gh,$task,time()):null;
    $r=$dx['rebuild']??[];
    if(!dxSha($sha)||($dx['sha']??null)!==$sha||($r['state']??null)!=='ready'||($r['id']??null)!==$run||($r['attempt']??null)!==$attempt)throw new Problem('Снимок или запуск изменился. Синхронизируйте PR.',409);
    return [$u,$gh,$r];
}
function dxAssertLivePr(callable $read,int $repo,int $pr,string $sha): void {
    $p=$read('/pulls/'.$pr);
    if((string)($p['number']??'')!==(string)$pr||($p['state']??null)!=='open'||($p['merged']??null)!==false||($p['head']['sha']??null)!==$sha||(string)($p['head']['repo']['id']??'')!==(string)$repo||(string)($p['base']['repo']['id']??'')!==(string)$repo)throw new Problem('PR закрыт, изменился или находится в fork.',409);
}
/** One outbound attempt per observed run attempt, including ambiguous transport failures. No blind retries. */
function dxRebuild(\PDO $db,array $user,int $project,int $task,string $sha,int $run,int $attempt,GitHubApp $app): void {
    if(!mfaFresh())throw new Problem('Подтвердите второй фактор.',403);
    [$u,$gh,$r]=dxRebuildContext($db,$user,$project,$task,$sha,$run,$attempt);
    $repo=$gh['repository'];$pr=(int)$gh['link']['number'];$rid=(int)$repo['repository_id'];$workflow=$r['workflow_id'];
    $access=$app->access((int)$repo['installation_id'],$rid,false,false,'write');
    $read=fn(string $suffix)=>$app->releaseRead($access,$suffix);
    dxAssertLivePr($read,$rid,$pr,$sha);
    $live=dxWorkflowRun($read,$rid,$pr,$sha,$workflow);
    if(($live['state']??null)!=='ready'||$live['id']!==$run||$live['attempt']!==$attempt)throw new Problem('Запуск изменился. Обновите снимок.',409);
    $detail=$rid.':'.$run.':'.$attempt.':'.$sha;
    atomic($db,function()use($db,$user,$project,$task,$sha,$run,$attempt,$detail,$repo,$gh,$workflow){
        [$u,$fresh,$r]=dxRebuildContext($db,$user,$project,$task,$sha,$run,$attempt);
        if((int)$fresh['repository']['generation']!==(int)$repo['generation']||(int)$fresh['repository']['id']!==(int)$repo['id']||(int)$fresh['link']['version']!==(int)$gh['link']['version']||$r['workflow_id']!==$workflow)throw new Problem('Привязка или политика изменились.',409);
        if(query($db,"SELECT 1 FROM audit_events WHERE organization_id=? AND project_id=? AND event='github.preview.reserve' AND detail=? LIMIT 1",[$u['organization_id'],$project,$detail])->fetchColumn())throw new Problem('Попытка уже запрошена; проверьте GitHub, автоматический повтор запрещён.',409);
        auditEvent($db,$u,$project,'github.preview.reserve',$task,$detail);
    });
    $error=null;
    try{
        dxAssertLivePr($read,$rid,$pr,$sha);
        $current=dxRunIdentity($read('/actions/runs/'.$run),$rid,$pr,$sha,$workflow);
        if(($current['state']??null)!=='ready'||$current['id']!==$run||$current['attempt']!==$attempt)throw new Problem('Запуск изменился.',409);
        // Recheck local authorization immediately before sending the only external mutation.
        atomic($db,function()use($db,$user,$project,$task,$sha,$run,$attempt,$repo,$gh,$workflow){[, $fresh,$r]=dxRebuildContext($db,$user,$project,$task,$sha,$run,$attempt);if((int)$fresh['repository']['generation']!==(int)$repo['generation']||(int)$fresh['repository']['id']!==(int)$repo['id']||(int)$fresh['link']['version']!==(int)$gh['link']['version']||$r['workflow_id']!==$workflow)throw new Problem('Привязка или политика изменились.',409);});
        if(!mfaFresh())throw new Problem('Подтверждение второго фактора истекло.',403);
        $app->rerunPreview($access,$run);
    }catch(\Throwable $e){$error=$e;}
    atomic($db,function()use($db,$u,$project,$task,$detail,$repo,$error){
        auditEvent($db,$u,$project,$error?'github.preview.unconfirmed':'github.preview.requested',$task,$detail);
        $fresh=query($db,'SELECT * FROM github_repositories WHERE id=? AND active=1 AND generation=?',[$repo['id'],$repo['generation']])->fetch();
        if($fresh){ghQueueRepository($db,$fresh);if($error instanceof GitHubFailure&&$error->retryAt>time())query($db,"UPDATE github_jobs SET available_at=? WHERE state='pending' AND available_at<? AND repository_binding IN (SELECT id FROM github_repositories WHERE installation_id=?)",[$error->retryAt,$error->retryAt,$fresh['installation_id']]);}
    });
    if($error)throw new Problem('Запуск не подтверждён. Проверьте Actions в GitHub; автоматический повтор отключён.',409);
}
