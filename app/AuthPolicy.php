<?php
declare(strict_types=1);
namespace Workspace;
use PDO;

const ORG_AUTH_POLICIES=['inherit'=>'Наследовать политику установки','required'=>'Обязательный SkiF4er ID'];
const INSTALL_AUTH_POLICIES=['local'=>'Локальный вход','mixed'=>'Локальный + SkiF4er ID','required'=>'Обязательный SkiF4er ID'];

function organizationAuthPolicy(PDO $db,int $org): string {
    return query($db,'SELECT mode FROM organization_auth_policies WHERE organization_id=?',[$org])->fetchColumn() ?: 'inherit';
}
function authMethodAllowed(string $installation,string $organization,string $kind,bool $emergencyOwner=false): bool {
    // Local-only installation and mandatory organization SSO are incompatible: fail closed.
    if ($kind==='oidc') return in_array($installation,['mixed','required'],true);
    if ($organization!=='inherit') return false;
    if ($kind==='local') return in_array($installation,['local','mixed'],true);
    return $kind==='emergency' && $installation==='required' && $emergencyOwner;
}
function organizationAuthAllowed(PDO $db,int $org,string $kind,int $uid=0): bool {
    return authMethodAllowed(installationAuthPolicy(),organizationAuthPolicy($db,$org),$kind,
        $kind==='emergency' && emergencyAllowed($db,$uid) && (bool)query($db,"SELECT 1 FROM organization_members WHERE organization_id=? AND user_id=? AND role='owner'",[$org,$uid])->fetchColumn());
}
function requireOrganizationAuth(PDO $db,int $org,string $kind,int $uid=0): void {
    if (!organizationAuthAllowed($db,$org,$kind,$uid)) throw new Problem('Политика организации требует другой способ входа. Войдите через SkiF4er ID, если он разрешён установкой.',403);
}
function firstAuthOrganization(PDO $db,array $orgs,string $kind,int $uid): ?int {
    foreach ($orgs as $org) if (organizationAuthAllowed($db,(int)$org['id'],$kind,$uid)) return (int)$org['id'];
    return null;
}
function setOrganizationAuthPolicy(PDO $db,array $user,string $mode,?string $previewDigest=null): void {
    choice($mode,ORG_AUTH_POLICIES);
    if (!mfaFresh()) throw new Problem('Подтвердите второй фактор.',403);
    atomic($db,function() use($db,$user,$mode,$previewDigest) {
        $u=orgOwner($db,$user); $org=(int)$u['organization_id'];
        $previous=organizationAuthPolicy($db,$org);
        if ($previewDigest!==null && !hash_equals($previewDigest,organizationPolicyPreview($db,$u,$mode)['digest'])) throw new Problem('Состав участников или политика изменились. Повторите предпросмотр.',409);
        if ($previous===$mode) return;
        if (($user['auth_kind']??null)!=='oidc' || ($_SESSION['auth_kind']??null)!=='oidc' || (int)($_SESSION['uid']??0)!==(int)$u['id'] || (int)($_SESSION['v']??0)!==(int)$u['session_version']) throw new Problem('Изменять политику входа может владелец после входа через SkiF4er ID и подтверждения MFA.',403);
        if (!oidcEnabled()) throw new Problem('SkiF4er ID запрещён политикой установки.',409);
        if ($mode==='required') {
            // Ensure the current owner has a durable operator-approved identity before tightening.
            entity($db,'SELECT user_id FROM oidc_identities WHERE user_id=? AND issuer=?',[$u['id'],ID_ISSUER]);
            query($db,"INSERT INTO organization_auth_policies(organization_id,mode) VALUES(?,'required') ON CONFLICT DO NOTHING",[$org]);
        } else query($db,'DELETE FROM organization_auth_policies WHERE organization_id=?',[$org]);
        query($db,'DELETE FROM ai_delegations WHERE organization_id=?',[$org]);
        auditEvent($db,$u,null,'org.auth-policy',$org,$previous.' -> '.$mode);
    });
}

// Administrative diagnostic; no credentials or subject values leave the process.
function authPolicyReport(PDO $db): array {
    $mode=installationAuthPolicy(); $rows=[]; $ok=true;
    foreach (query($db,"SELECT o.id,o.name,COALESCE(p.mode,'inherit') mode FROM organizations o LEFT JOIN organization_auth_policies p ON p.organization_id=o.id ORDER BY o.id")->fetchAll() as $r) {
        $id=(int)$r['id']; $effective=$r['mode']==='required'?'required':$mode;
        $owners=(int)query($db,"SELECT COUNT(*) FROM organization_members m JOIN users u ON u.id=m.user_id JOIN oidc_identities i ON i.user_id=u.id AND i.issuer=? WHERE m.organization_id=? AND m.role='owner' AND u.enabled=1",[ID_ISSUER,$id])->fetchColumn();
        $status=$mode==='local'&&$effective==='required'?'blocked_by_installation':($effective==='required'&&!$owners?'no_bound_owner':'configured');
        if ($status!=='configured') $ok=false;
        $rows[]=['id'=>$id,'name'=>$r['name'],'policy'=>$r['mode'],'effective'=>$effective,'status'=>$status,'bound_owners'=>$owners];
    }
    return ['installation'=>$mode,'ok'=>$ok,'organizations'=>$rows];
}

// Only organization-scoped membership and aggregate eligibility are exposed; no session handles.
function organizationPolicyPreview(PDO $db,array $user,string $mode): array {
    choice($mode,ORG_AUTH_POLICIES); $u=orgOwner($db,$user); requireIdentitySession($db,$u);
    if (($u['auth_kind']??null)!=='oidc' || ($_SESSION['auth_kind']??null)!=='oidc' || !oidcEnabled()) throw new Problem('Требуется вход владельца через SkiF4er ID.',403);
    $org=(int)$u['organization_id']; $before=organizationAuthPolicy($db,$org); $installation=installationAuthPolicy();
    $members=query($db,"SELECT u.id,u.name,u.enabled,m.role,CASE WHEN EXISTS (SELECT 1 FROM oidc_identities i WHERE i.user_id=u.id AND i.issuer=?) THEN 1 ELSE 0 END AS linked FROM organization_members m JOIN users u ON u.id=m.user_id WHERE m.organization_id=? ORDER BY u.id",[ID_ISSUER,$org])->fetchAll();
    $affected=[];$boundOwners=0;$fingerprint=[];$blockedMembers=0;
    foreach($members as $m){
        $id=(int)$m['id'];$enabled=(bool)$m['enabled'];$linked=(bool)$m['linked'];$emergency=$m['role']==='owner'&&emergencyAllowed($db,$id);
        $old=[];$new=[];foreach(['local','oidc','emergency'] as $kind){if(authMethodAllowed($installation,$before,$kind,$emergency))$old[]=$kind;if(authMethodAllowed($installation,$mode,$kind,$emergency))$new[]=$kind;}
        $lost=array_values(array_diff($old,$new));$gained=array_values(array_diff($new,$old));
        $fingerprint[]=[$id,$enabled,$linked,$m['role'],$old,$new];
        if(!$enabled)continue;
        if($m['role']==='owner'&&$linked&&in_array('oidc',$new,true))$boundOwners++;
        if($lost||$gained||(!$linked&&!in_array('local',$new,true)&&!in_array('emergency',$new,true)))$affected[]=['name'=>$m['name'],'role'=>$m['role'],'linked'=>$linked,'lost'=>$lost,'gained'=>$gained,'no_method'=>!($linked&&in_array('oidc',$new,true))&&!in_array('local',$new,true)&&!in_array('emergency',$new,true)];
        if($lost)$blockedMembers++;
    }
    $delegations=(int)query($db,'SELECT COUNT(*) FROM ai_delegations WHERE organization_id=?',[$org])->fetchColumn();
    $digest=hash('sha256',json_encode([$org,(int)$u['id'],$before,$mode,$installation,$fingerprint],JSON_THROW_ON_ERROR));
    return compact('org','before','mode','installation','affected','boundOwners','blockedMembers','delegations','digest');
}
function prepareOrganizationPolicy(PDO $db,array $user,string $mode): array {
    $p=organizationPolicyPreview($db,$user,$mode);$p['token']=bin2hex(random_bytes(32));
    $_SESSION['org_policy_preview']=['token'=>$p['token'],'digest'=>$p['digest'],'org'=>$p['org'],'mode'=>$mode,'uid'=>(int)$user['id'],'expires'=>time()+300];return $p;
}
function applyOrganizationPolicyPreview(PDO $db,array $user,string $mode,string $token): void {
    $saved=$_SESSION['org_policy_preview']??null;unset($_SESSION['org_policy_preview']);
    if(!is_array($saved)||$saved['expires']<time()||$saved['org']!==(int)$user['organization_id']||$saved['uid']!==(int)$user['id']||$saved['mode']!==$mode||!hash_equals($saved['token'],$token))throw new Problem('Предпросмотр истёк. Проверьте последствия заново.',409);
    // setOrganizationAuthPolicy owns the transaction; recompute the membership fingerprint within it.
    setOrganizationAuthPolicy($db,$user,$mode,$saved['digest']);
}
