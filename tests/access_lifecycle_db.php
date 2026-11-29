<?php
declare(strict_types=1);
namespace Workspace;
use PDO;
require dirname(__DIR__).'/app/bootstrap.php';
$dir=sys_get_temp_dir().'/cws-access-life-'.bin2hex(random_bytes(8));mkdir($dir,0700);
putenv('WORKSPACE_DATA='.$dir);putenv('WORKSPACE_DB=sqlite');putenv('WORKSPACE_AUTH_POLICY=mixed');putenv('WORKSPACE_MFA_KEY='.str_repeat('ab',32));putenv('WORKSPACE_OIDC_CLIENT_ID=test-workspace');
$n=0;function lc(bool $ok,string $label):void{global $n;if(!$ok)throw new \RuntimeException($label);++$n;}
function refused(callable $f):void{try{$f();}catch(Problem){lc(true,'denied');return;}lc(false,'must deny');}
function ownerSession(PDO $db):array{$u=organizationUser($db,entity($db,'SELECT * FROM users WHERE id=?',[1]),1);$raw=bin2hex(random_bytes(32));atomic($db,fn()=>staffSessionCreate($db,$u,'local',$raw));$_SESSION=['uid'=>1,'v'=>(int)$u['session_version'],'staff_handle'=>$raw,'auth_kind'=>'local','mfa_at'=>time(),'org'=>1];return $u;}
function cleanupLife(string $d):void{foreach(scandir($d) as $f)if($f!=='.'&&$f!=='..'){ $p=$d.'/'.$f;is_dir($p)?cleanupLife($p):unlink($p);}rmdir($d);}
function exercise(PDO $db):void{
    $owner=ownerSession($db);$other=organizationUser($db,entity($db,'SELECT * FROM users WHERE id=?',[2]),1);$raw=bin2hex(random_bytes(32));atomic($db,fn()=>staffSessionCreate($db,$other,'local',$raw));
    $data=lifecyclePage($db,$owner);lc(count($data['members'])===2,'organization members');lc(count($data['guests'])===1&&$data['guests'][0]['email']==='guest@example.test','guest isolated');lc(count($data['invites'])===1,'invites isolated');lc((int)$data['members'][1]['delegations']===1,'own organization delegation visible');lc((int)$data['guests'][0]['sessions']===1,'guest session visible');
    refused(fn()=>lifecyclePage($db,$other));$saved=$_SESSION;unset($_SESSION['mfa_at']);refused(fn()=>lifecyclePage($db,$owner));$_SESSION=$saved;
    $guest=$data['guests'][0];lc($guest['state']==='active','guest accepted');revokeGuest($db,$owner,(int)$guest['project_id'],(int)$guest['id']);lc(lifecyclePage($db,$owner)['guests'][0]['state']==='revoked','guest revoked');lc(!activeGuest($db,(int)$guest['id']),'guest cannot return');lc((int)query($db,'SELECT COUNT(*) FROM oidc_sessions WHERE guest_id=? AND revoked_at IS NULL',[$guest['id']])->fetchColumn()===0,'guest session revoked');
    lifecycleRevokeDelegations($db,$owner,2);lc((int)query($db,'SELECT COUNT(*) FROM ai_delegations WHERE user_id=? AND organization_id=?',[2,1])->fetchColumn()===0,'delegation removed');lc((int)query($db,'SELECT COUNT(*) FROM ai_delegations WHERE user_id=? AND organization_id<>?',[2,1])->fetchColumn()===1,'foreign organization delegation untouched');
    refused(fn()=>lifecycleRevokeDelegations($db,$owner,999999));removeOrganizationMember($db,$owner,2);
    lc(count(lifecyclePage($db,$owner)['members'])===1,'employee removed');lc(query($db,'SELECT revoked_at FROM staff_sessions WHERE handle=?',[hash('sha256',$raw)])->fetchColumn()!==null,'staff session revoked');lc((int)query($db,'SELECT COUNT(*) FROM organization_members WHERE user_id=?',[2])->fetchColumn()===1,'other membership survives');
}
try{$db=database(true);addUser($db,'owner@example.test','Owner','owner','sample-password-only',true);addUser($db,'employee@example.test','Employee','developer','sample-password-only');$owner=ownerSession($db);
    $org2=createOrganization($db,$owner,'Other organization');query($db,'INSERT INTO organization_members VALUES(?,?,?)',[$org2,2,'developer']);
    foreach([1,$org2] as $org){$u=organizationUser($db,$owner,$org);$p=createProject($db,$u,bin2hex(random_bytes(16)),['title'=>'Client','kind'=>'client']);$doc=storeDocument($db,$u,bin2hex(random_bytes(16)),$p,null,0,['title'=>'Agreement','kind'=>'contract'],"%PDF-1.4\nfirst\n%%EOF");$email=$org===1?'guest@example.test':'foreign@example.test';$token=issueGuest($db,$u,$p,$doc,1,$email,1);$g=atomic($db,fn()=>oidcPrincipal($db,['sub'=>'guest-'.$org,'email'=>$email,'email_verified'=>true],hash('sha256',$token)));query($db,'INSERT INTO oidc_sessions(handle,issuer,subject,guest_id,created_at,expires_at) VALUES(?,?,?,?,?,?)',[bin2hex(random_bytes(32)),ID_ISSUER,'guest-'.$org,$g['guest'],time(),time()+3600]);$employee=entity($db,'SELECT * FROM users WHERE id=?',[2]);query($db,'INSERT INTO ai_delegations(token_hash,organization_id,user_id,project_id,session_hash,session_version,auth_kind,generation,policy_version,client_binding,challenge,expires_at,kind) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)',[bin2hex(random_bytes(32)),$org,2,$p,bin2hex(random_bytes(32)),$employee['session_version'],'local',1,1,'test','test',time()+600,'token']);issueInvitation($db,$u,'invite-'.$org.'@example.test','developer',1);}
    if(in_array('--postgres',$argv,true)){migrateToPostgres($dir.'/source.sqlite');exercise(postgresConnect());}else exercise($db);
    echo "OK · $n access lifecycle DB checks\n";
}finally{$db=null;cleanupLife($dir);}
