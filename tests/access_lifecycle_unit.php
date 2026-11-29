<?php
declare(strict_types=1);
namespace Workspace;
require dirname(__DIR__).'/app/bootstrap.php';
$n=0;function checkLife(bool $ok):void{global $n;if(!$ok)throw new \RuntimeException('Lifecycle assertion '.($n+1));++$n;}
$now=1700000000;$g=['revoked_at'=>null,'accepted_at'=>null,'access_until'=>null,'expires_at'=>$now+1];
checkLife(lifecycleState($g,$now)==='invited');checkLife(lifecycleState($g,$now+1)==='expired');
$g['accepted_at']=$now;$g['access_until']=$now+10;checkLife(lifecycleState($g,$now+2)==='active');checkLife(lifecycleState($g,$now+10)==='expired');$g['revoked_at']=$now+2;checkLife(lifecycleState($g,$now+3)==='revoked');
$r=['observed_at'=>gmdate('c',$now),'checked_at'=>gmdate('c',$now),'pending'=>false,'enabled'=>true,'paused'=>false,'installed_version'=>'1.9.7','target_version'=>'1.9.8','role'=>'follower','decision'=>'not_approved'];
checkLife(updateFleetRow($r,$now)==='waiting_for_pilot');checkLife(updateFleetRow(array_replace($r,['decision'=>'approved']),$now)==='approved_observed');checkLife(updateFleetRow($r,$now+1801)==='stale');checkLife(updateFleetRow(array_replace($r,['pending'=>true]),$now)==='recovery_required');checkLife(updateFleetRow(array_replace($r,['paused'=>true]),$now)==='paused');checkLife(updateFleetRow(array_replace($r,['target_version'=>null]),$now)==='unknown');checkLife(updateFleetRow(array_replace($r,['installed_version'=>'1.9.8']),$now)==='installed');checkLife(updateFleetRow(array_replace($r,['checked_at'=>gmdate('c',$now-86401)]),$now)==='stale');
echo "OK · $n access lifecycle and fleet display checks\n";
