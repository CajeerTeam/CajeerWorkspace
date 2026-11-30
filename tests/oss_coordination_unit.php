<?php
declare(strict_types=1);
namespace Workspace;
require dirname(__DIR__).'/app/bootstrap.php';
$n=0;
function xc(bool $ok,string $label): void {global $n;if(!$ok)throw new \RuntimeException($label);$n++;}
function xr(callable $fn): void {try{$fn();}catch(Problem){xc(true,'rejected');return;}throw new \RuntimeException('Expected rejection');}
xc(ossCompatibility("PHP 8.5 = ci-85\nPHP 8.3 = ci-83")===['PHP 8.3'=>'ci-83','PHP 8.5'=>'ci-85'],'ordered matrix');
foreach(['','bad','PHP=check\nPHP=other',"PHP=check\nPython=check"] as $bad)xr(fn()=>ossCompatibility(str_replace('\\n',"\n",$bad)));
foreach(['../README.md','https://example.test/a.md','docs/../README.md','docs/a%2fb.md','docs/x.php'] as $bad)xr(fn()=>ossDocumentationPath($bad));
xc(ossDocumentationPath('docs/README.md')==='docs/README.md','path');
$sha=str_repeat('a',40);$tag='v2.0';$body="Release notes\n";$doc="## Documentation\n";$blob=sha1('blob '.strlen($doc)."\0".$doc);
$policy=['compatibility'=>'{"PHP 8.4":"ci-84"}','documentation_path'=>'docs/README.md','version'=>2,'duty_id'=>1,'backup_id'=>2];
$checkPath='/commits/'.$sha.'/check-runs?filter=latest&per_page=100&page=1';$docPath='/contents/docs/README.md?ref='.$sha;$releasePath='/releases/tags/'.$tag;$tagPath='/git/ref/tags/'.$tag;$assetPath='/releases/4/assets?per_page=100&page=1';
$rows=[$checkPath=>['total_count'=>1,'check_runs'=>[['id'=>1,'head_sha'=>$sha,'name'=>'ci-84','status'=>'completed','conclusion'=>'success','app'=>['id'=>2]]]],'/commits/'.$sha.'/status?per_page=1'=>['sha'=>$sha,'total_count'=>0],$docPath=>['type'=>'file','path'=>'docs/README.md','encoding'=>'base64','content'=>base64_encode($doc),'size'=>strlen($doc),'sha'=>$blob],$releasePath=>['id'=>4,'tag_name'=>$tag,'draft'=>false,'published_at'=>'2026-01-01T00:00:00Z','body'=>$body],$assetPath=>[['id'=>5,'name'=>'release.zip','state'=>'uploaded','size'=>100,'digest'=>'sha256:'.str_repeat('b',64)]],'/releases/assets/5'=>['id'=>5,'name'=>'release.zip','state'=>'uploaded','size'=>100,'digest'=>'sha256:'.str_repeat('b',64)],$tagPath=>['ref'=>'refs/tags/'.$tag,'object'=>['sha'=>$sha,'type'=>'commit']]];
$run=fn($r)=>ossReleaseEvidence(fn($p)=>$r[$p]??throw new \RuntimeException('Unexpected '.$p),$policy,$tag,$sha,$body,4);
$proof=$run($rows);xc($proof['documentation']['sha256']===hash('sha256',$doc)&&$proof['assets'][0]['id']===5&&$proof['ci']['checks'][0]['name']==='ci-84','full proof');
foreach([[$docPath,'sha',str_repeat('c',40)],[$docPath,'path','wrong.md'],[$docPath,'type','dir'],[$docPath,'content',base64_encode('wrong')],[$releasePath,'body','Other'],[$releasePath,'draft',true],[$releasePath,'id',9],[$tagPath,'object',['type'=>'commit','sha'=>str_repeat('c',40)]]] as [$p,$key,$val]){$bad=$rows;$bad[$p][$key]=$val;xr(fn()=>$run($bad));}
$bad=$rows;$bad[$checkPath]['check_runs'][0]['conclusion']='failure';xr(fn()=>$run($bad));
$bad=$rows;$bad[$checkPath]['check_runs'][0]['head_sha']=str_repeat('c',40);xr(fn()=>$run($bad));
$bad=$rows;$bad[$checkPath]['check_runs'][0]['name']='other';xr(fn()=>$run($bad));
$bad=$rows;$bad[$assetPath]=[];xr(fn()=>$run($bad));
$bad=$rows;$bad[$assetPath][0]['digest']=null;xr(fn()=>$run($bad));
$json=json_encode($proof,JSON_THROW_ON_ERROR);xc(ossEvidenceData(['evidence'=>$json,'evidence_hash'=>hash('sha256',$json)])===$proof,'stored proof');xr(fn()=>ossEvidenceData(['evidence'=>$json,'evidence_hash'=>str_repeat('0',64)]));
xc(ossSourceEvidence(fn($path)=>['id'=>100,'number'=>7,'repository_url'=>'https://api.github.com/repos/example/repo'],['repository_id'=>40,'full_name'=>'example/repo'],[['contribution_id'=>1,'upstream_url'=>'https://github.com/example/repo/issues/7','pr_number'=>8]])[0]['source_id']===100,'verified issue');
xr(fn()=>ossSourceEvidence(fn($path)=>['id'=>100,'number'=>7,'repository_url'=>'https://api.github.com/repos/other/repo'],['repository_id'=>40,'full_name'=>'example/repo'],[['contribution_id'=>1,'upstream_url'=>'https://github.com/example/repo/issues/7','pr_number'=>8]]));
xc(sensitiveAction('oss.policy'),'MFA policy');echo "OK · $n OSS coordination checks\n";
