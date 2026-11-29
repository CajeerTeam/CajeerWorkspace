<?php
declare(strict_types=1);namespace Workspace;
require_once dirname(__DIR__).'/app/bootstrap.php';
$n=0;function ecoCheck(bool $ok,string $why):void{if(!$ok)throw new \RuntimeException($why);++$GLOBALS['n'];}
$now=1700000000;
foreach([[false,false,null,false,'unbound'],[true,false,$now,false,'blocked'],[true,true,null,false,'unverified'],[true,true,$now+1,false,'unverified'],[true,true,$now-901,false,'stale'],[true,true,$now-900,false,'confirmed'],[true,true,$now,true,'unavailable']] as [$bound,$valid,$at,$fail,$expected])ecoCheck(ecosystemState($bound,$valid,$at,$fail,$now)===$expected,$expected);
$file=tempnam(sys_get_temp_dir(),'eco-');putenv('WORKSPACE_AAPANEL_KEY=example-panel-key');
try{
 $conf=[];foreach(CATALOG as $type=>$def)$conf[$type]=$type==='github'?['repository'=>'example/repo']:['base_url'=>'https://'.$type.'.example.test','installed_version'=>'9.9.9'];file_put_contents($file,json_encode($conf));
 foreach(connections($file) as $type=>$c){
  $reply=match($type){'github'=>['full_name'=>'example/repo','default_branch'=>'main','archived'=>false],'aapanel'=>['version'=>'1.2.3','cpuNum'=>2,'memTotal'=>1024],default=>['status'=>CATALOG[$type][3],'version'=>'1.2.3']};
  $probe=observeConnection($c,fn()=> $reply+['private'=>'NEVER_EXPOSE']);ecoCheck($probe['ok']===1,$type.' readiness');ecoCheck($probe['observed_version']===($type==='github'?null:'1.2.3'),$type.' observed version');
  $r=ecosystemRow($type,'project','#1',true,true,$now-10,false,$now,['pending'=>2,'age'=>100,'oldest'=>$now-100],['health'=>'confirmed','health_at'=>$now,'version'=>$probe['observed_version'],'version_at'=>$now]);ecoCheck($r['state']==='confirmed'&&$r['queue']['age']===100&&$r['confirmed_at']===$now-10,$type.' projection');ecoCheck(!str_contains(json_encode($r),'NEVER_EXPOSE')&&!str_contains(json_encode($r),'9.9.9'),$type.' no config or private data');
  $r=ecosystemRow($type,'project','#1',true,true,$now-10,false,$now,null,['health'=>'unavailable','health_at'=>$now]);ecoCheck($r['state']==='unavailable'&&$r['confirmed_at']===$now-10,$type.' outage preserves evidence');
  $r=ecosystemRow($type,'project','#1',true,false,$now-10,false,$now,['pending'=>1],['version'=>'1.2.3']);ecoCheck($r['state']==='blocked'&&$r['version']===null&&$r['queue']===null&&$r['confirmed_at']===null,$type.' revoked');
 }
}finally{unlink($file);putenv('WORKSPACE_AAPANEL_KEY');}
$b=['namespace'=>str_repeat('a',32)];ecoCheck(logsCorrelation($b,1,'prod','a')===logsCorrelation($b,1,'dev','b'),'release correlation crosses sites');ecoCheck(logsCorrelation($b,1,'prod','a')!==logsCorrelation($b,2,'prod','a'),'release separation');
echo "OK · $n ecosystem unit checks\n";
