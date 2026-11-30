<?php
declare(strict_types=1);
namespace Workspace;
require_once dirname(__DIR__).'/app/bootstrap.php';
$n=0;function diCheck(bool $ok,string $why): void {if(!$ok)throw new \RuntimeException($why);++$GLOBALS['n'];}
$now=time();$proof=['receipt'=>'a'];$identity=['release'=>'r','target'=>7];
foreach(array_keys(ECOSYSTEM_OPERATIONS) as $p){
    $row=deliveryIntegrationRow($p,7,'confirmed',$now,$identity,$proof);
    diCheck($row['state']==='confirmed'&&$row['at']===$now&&strlen($row['proof'])===64,$p.' proof');
    diCheck(deliveryIntegrationKey($row)===$p.':7',$p.' key');
    diCheck(!str_contains(json_encode($row),'receipt":"a'),$p.' no raw receipt');
    $failed=deliveryIntegrationRow($p,7,'uncertain',$now,$identity,$proof);
    diCheck($failed['at']===null&&$failed['proof']===null,$p.' uncertain is not confirmation');
    diCheck(deliveryIntegrationFingerprint($row)!==deliveryIntegrationFingerprint($failed),$p.' stale action rejected');
}
$a=deliveryIntegrationRow('forum',1,'rejected',null,['key'=>'old'],[],'forum_retry');
$b=deliveryIntegrationRow('forum',1,'rejected',null,['key'=>'new'],[],'forum_retry');
diCheck(deliveryIntegrationFingerprint($a)!==deliveryIntegrationFingerprint($b),'rotated forum key changes action fingerprint');
diCheck(deliveryIntegrationRow('github',1,'confirmed',$now+100,[],[])['state']==='unverified','future receipt');
diCheck(deliveryIntegrationRow('github',1,'confirmed',null,[],[])['state']==='unverified','missing timestamp');
diCheck(deliveryIntegrationHash([1,2,'a'])!==deliveryIntegrationHash([2,1,'a']),'different delivery scope');
echo "OK · $n delivery integration unit checks\n";
