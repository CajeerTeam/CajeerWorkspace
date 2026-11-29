<?php
declare(strict_types=1);namespace Workspace;
require dirname(__DIR__).'/app/bootstrap.php';require ROOT.'/app/Web.php';
$n=0;function todayCheck(bool $ok,string $why):void{if(!$ok)throw new \RuntimeException($why);++$GLOBALS['n'];}
$owner=['id'=>1,'role'=>'owner','name'=>'Owner','organization_id'=>1];$developer=['id'=>2,'role'=>'developer','name'=>'Developer','organization_id'=>1];
todayCheck(todayMode($owner,null)==='company','owner default');todayCheck(todayMode($developer,null)==='developer','developer default');todayCheck(todayMode(['role'=>'manager'],null)==='team','manager default');todayCheck(todayMode($owner,'freelancer')==='freelancer','owner mode');
try{todayMode($developer,'company');throw new \RuntimeException('unauthorized mode');}catch(Problem){todayCheck(true,'mode restriction');}
try{todayMode($owner,['company']);throw new \RuntimeException('invalid mode');}catch(Problem){todayCheck(true,'invalid mode');}
$nav=workspaceNavigation($owner);$groups=workspaceNavGroups($nav);todayCheck(count($groups)===6,'six groups');$flattened=[];foreach($groups as $g)$flattened+=$g['links'];todayCheck(count($flattened)===count($nav)&&!array_diff_key($nav,$flattened),'no orphan sections');
todayCheck(!isset(workspaceSectionSearch(workspaceNavigation($developer),'счета')['invoices']),'no finance navigation leak');todayCheck(isset(workspaceSectionSearch($nav,'СЧЕТА')['invoices']),'case-insensitive section search');todayCheck(workspaceSectionSearch($nav,'[.*')===[],'literal search');todayCheck(workspaceNavigation($owner,true)===['security'=>'Безопасность'],'emergency restriction');
$project=['id'=>2,'kind'=>'client'];$sections=workspaceProjectSections($developer,$project,'developer');todayCheck(isset($sections['Работа']['lead'])&&!isset($sections['Финансы']),'project role navigation');todayCheck(array_keys(workspaceProjectSections($developer,$project,'viewer')['Работа'])===['history'],'viewer has no protected links');
$c=todayCard('blocked',['id'=>1,'title'=>'<script>','project_title'=>'Project'],'Wait <script>',null,'Nobody',url('task',['id'=>1]));
$_SESSION=['csrf'=>'test'];$data=['todayMode'=>'developer','todayModes'=>todayModes($developer),'todayDate'=>'2026-11-28','todayGroups'=>['blocked'=>[$c]],'todayMore'=>['blocked'=>false],'todayOrder'=>['blocked'],'todayFocus'=>$c,'todayRestricted'=>false,'recent'=>[]];ob_start();pageView('overview','Сегодня',$developer,$data);$html=ob_get_clean();todayCheck(str_contains($html,'&lt;script&gt;')&&!str_contains($html,'<script>'),'escaped card');todayCheck(str_contains($html,'Не установлен')&&str_contains($html,'Следующий участник'),'honest missing deadline');todayCheck(str_contains($html,'p=task&amp;id=1')&&str_contains($html,'aria-current="page"'),'source link and current page');
if(getenv('WORKSPACE_TODAY_RENDER')==='1')file_put_contents(sys_get_temp_dir().'/cw-today-render.html',$html);
echo "OK · $n today unit checks\n";
