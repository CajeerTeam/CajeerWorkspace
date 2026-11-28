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
    return ['host'=>$c['host'],'ttl_hours'=>$c['ttl_hours']];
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
    if($expires<=$now&&$out['state']!=='inactive')$out['state']='expired';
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
    $out=['sha'=>$sha,'observed_at'=>$observed,'container'=>['state'=>'unavailable'],'preview'=>['state'=>'disabled']];
    try{$config=dxPreviewConfig((int)$repo['repository_id']);}catch(Problem){$config=null;$out['preview']=['state'=>'configuration_error'];}
    if($config)$out['preview']=['state'=>'unavailable'];
    if($snapshot['state']!=='open'||$snapshot['merged']){$out['preview']=['state'=>'closed'];return $out;}
    try{
        $read=fn(string $suffix)=>$app->releaseRead($baseAccess,$suffix);
        $pr=$read('/pulls/'.$number);
        if(ghId($pr['number']??null)!==$number||ghId($pr['base']['repo']['id']??null)!==(int)$repo['repository_id']||($pr['head']['sha']??null)!==$sha||($pr['state']??null)!=='open'||($pr['merged']??null)!==false)throw new GitHubFailure(409);
        // A fork can contain untrusted code and may not be readable using the base-repository token.
        if((string)($pr['head']['repo']['id']??'')!==(string)$repo['repository_id'])$out['container']=['state'=>'fork'];
        else {
            try{
                $access=$app->access((int)$repo['installation_id'],(int)$repo['repository_id'],true);
                $out['container']=dxDevcontainer(fn(string $suffix)=>$app->releaseRead($access,$suffix),$sha);
            }catch(\Throwable){$out['container']=['state'=>'unavailable'];}
        }
        if($config){
            try{
                $previewAccess=$app->access((int)$repo['installation_id'],(int)$repo['repository_id'],false,true);
                $out['preview']=dxPreviewRead(fn(string $suffix)=>$app->releaseRead($previewAccess,$suffix),$number,$sha,$config,time());
            }catch(\Throwable){$out['preview']=['state'=>'unavailable'];}
        }
        $current=$read('/pulls/'.$number);
        if(($current['head']['sha']??null)!==$sha||($current['state']??null)!=='open'||($current['merged']??null)!==false)throw new GitHubFailure(409);
        $out['observed_at']=time();
    }catch(\Throwable){$out['container']=['state'=>'unavailable'];if($config)$out['preview']=['state'=>'unavailable'];}
    return $out;
}
/** Fail closed at read time: config, freshness, PR state and exact SHA are checked again. */
function dxTask(array $github,int $task,int $now): ?array {
    $repo=$github['repository'];if(!(int)$repo['active'])return null;
    $name=ghName($repo['full_name']);$clone='https://github.com/'.$name.'.git';
    $out=['clone'=>$clone,'ide'=>'vscode://vscode.git/clone?url='.rawurlencode($clone),'command'=>null,'container'=>['state'=>'unverified'],'preview'=>['state'=>'disabled']];
    $link=$github['link'];$remote=$link['data']??null;
    try{$config=dxPreviewConfig((int)$repo['repository_id']);}catch(Problem){$config=null;$out['preview']=['state'=>'configuration_error'];}
    if($config)$out['preview']=['state'=>'unverified'];
    if(($link['kind']??null)!=='pull'||!is_array($remote)||!dxSha($remote['head_sha']??null))return $out;
    $sha=$remote['head_sha'];$out['sha']=$sha;$dx=$remote['developer_experience']??null;
    if(($remote['state']??null)!=='open'||!empty($remote['merged'])){$out['preview']=['state'=>'closed'];return $out;}
    if(!is_array($dx)||($dx['sha']??null)!==$sha||!is_int($dx['observed_at']??null)||$dx['observed_at']>$now||$now-$dx['observed_at']>900||$now-(int)$link['synced_at']>900||$link['last_error']!==''||$repo['last_error']!==''||!empty($github['pending'])){
        if($config)$out['preview']=['state'=>'stale_observation'];return $out;
    }
    $out['container']=$dx['container'];$out['observed_at']=$dx['observed_at'];
    if($out['container']['state']==='found'){
        $folder='workspace-task-'.$task;$number=ghId($link['number']);$path=$out['container']['path'];
        if(!in_array($path,['.devcontainer/devcontainer.json','.devcontainer.json'],true))throw new \LogicException('Invalid devcontainer path');
        $out['command']="git clone --no-checkout -- '$clone' '$folder' &&\n  git -C '$folder' fetch origin 'refs/pull/$number/head' &&\n  git -C '$folder' checkout --detach '$sha' &&\n  devcontainer up --workspace-folder '$folder' --config \"\$PWD/$folder/$path\" &&\n  code '$folder'";
    }
    if($config){
        $p=$dx['preview']??['state'=>'unverified'];unset($p['url']);
        if(isset($p['created_at']))$p['expires_at']=(int)$p['created_at']+$config['ttl_hours']*3600;
        if(isset($p['expires_at'])&&$p['expires_at']<=$now&&$p['state']!=='inactive')$p['state']='expired';
        elseif(isset($p['sha'])&&$p['sha']!==$sha)$p['state']='stale';
        if($p['state']==='success'){
            $u=dxPreviewUrl($dx['preview']['url']??null,$config['host']);
            if($u!==null&&isset($p['expires_at'])&&$p['expires_at']>$now&&($p['sha']??null)===$sha)$p['url']=$u;else $p['state']='invalid';
        }
        $out['preview']=$p;
    }
    return $out;
}
