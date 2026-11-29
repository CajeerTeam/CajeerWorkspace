<?php
declare(strict_types=1);
namespace Workspace;
use PDO;

function lifecycleState(array $r,int $now): string {
    if ($r['revoked_at']!==null) return 'revoked';
    if ($r['accepted_at']!==null) return (int)$r['access_until']>$now?'active':'expired';
    return (int)$r['expires_at']>$now?'invited':'expired';
}
function lifecyclePage(PDO $db,array $user,int $after=0,?int $guestBefore=null): array {
    $u=orgOwner($db,$user); requireIdentitySession($db,$u); $org=$u['organization_id']; $now=time();
    $members=query($db,'SELECT u.id,u.name,u.email,u.enabled,m.role,CASE WHEN EXISTS (SELECT 1 FROM oidc_identities i WHERE i.user_id=u.id AND i.issuer=?) THEN 1 ELSE 0 END AS linked,(SELECT COUNT(*) FROM project_members p WHERE p.organization_id=m.organization_id AND p.user_id=u.id) AS projects,(SELECT COUNT(*) FROM team_members t WHERE t.organization_id=m.organization_id AND t.user_id=u.id) AS teams,(SELECT COUNT(*) FROM ai_delegations a WHERE a.organization_id=m.organization_id AND a.user_id=u.id AND a.session_version=u.session_version AND a.expires_at>?) AS delegations FROM organization_members m JOIN users u ON u.id=m.user_id WHERE m.organization_id=? AND u.id>? ORDER BY u.id LIMIT 101',[ID_ISSUER,$now,$org,$after])->fetchAll();
    $next=count($members)>100?(int)$members[99]['id']:null; $members=array_slice($members,0,100);
    // Do not expose installation-wide session metadata to an organization owner.
    foreach($members as &$m) $m['oidc_required']=!organizationAuthAllowed($db,(int)$org,'local',(int)$m['id']); unset($m);
    $guestFilter=$guestBefore===null?'':' AND g.id<?';
    $guests=query($db,'SELECT g.id,g.project_id,g.email,g.document_id,g.revision,g.expires_at,g.accepted_at,g.access_until,g.revoked_at,p.title AS project_title,(SELECT COUNT(*) FROM oidc_sessions s WHERE s.guest_id=g.id AND s.revoked_at IS NULL AND s.expires_at>?) AS sessions FROM guest_invites g JOIN projects p ON p.id=g.project_id AND p.organization_id=g.organization_id WHERE g.organization_id=?'.$guestFilter.' ORDER BY g.id DESC LIMIT 101',[$now,$org,...($guestBefore===null?[]:[$guestBefore])])->fetchAll();
    $nextGuest=count($guests)>100?(int)$guests[99]['id']:null;$guests=array_slice($guests,0,100);
    foreach($guests as &$g) $g['state']=lifecycleState($g,$now); unset($g);
    $events=query($db,"SELECT a.created_at,a.event,a.object_id,a.project_id,u.name AS actor FROM audit_events a JOIN users u ON u.id=a.actor_id WHERE a.organization_id=? AND a.event IN ('org.remove','org.role','invite.issue','invite.revoke','invite.accept','guest.issue','guest.revoke','access.delegations.revoke') ORDER BY a.id DESC LIMIT 100",[$org])->fetchAll();
    $invites=query($db,'SELECT id,email,role,expires_at,accepted_at,revoked_at FROM invitations WHERE organization_id=? ORDER BY id DESC LIMIT 100',[$org])->fetchAll();
    return compact('members','next','guests','events','invites','nextGuest');
}
function lifecycleRevokeDelegations(PDO $db,array $user,int $uid): void {
    atomic($db,function()use($db,$user,$uid){$u=orgOwner($db,$user);requireIdentitySession($db,$u);$org=$u['organization_id'];entity($db,'SELECT user_id FROM organization_members WHERE organization_id=? AND user_id=?',[$org,$uid]);
        if(query($db,'DELETE FROM ai_delegations WHERE organization_id=? AND user_id=?',[$org,$uid])->rowCount())auditEvent($db,$u,null,'access.delegations.revoke',$uid);
    });
}
