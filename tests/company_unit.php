<?php
declare(strict_types=1);
namespace Workspace;
require dirname(__DIR__).'/app/bootstrap.php';
$n=0;function checkCompany(bool $ok,string $label):void{global $n;if(!$ok)throw new \RuntimeException($label);$n++;}
function rejectCompany(callable $f):void{try{$f();}catch(Problem){checkCompany(true,'rejected');return;}throw new \RuntimeException('Expected rejection');}
$f=['projects'=>['3','1','3'],'team'=>'','start'=>'2026-11-02','end'=>'2026-11-30'];$s=companyScenarioInput($f);
checkCompany($s['projects']===[1,3],'normalized projects');checkCompany($s['team']===null,'all teams');checkCompany($s['start']==='2026-11-02','week start');
rejectCompany(fn()=>companyScenarioInput(array_replace($f,['projects'=>[]])));rejectCompany(fn()=>companyScenarioInput(array_replace($f,['projects'=>['0']])));rejectCompany(fn()=>companyScenarioInput(array_replace($f,['start'=>'2026-11-03'])));rejectCompany(fn()=>companyScenarioInput(array_replace($f,['end'=>'2027-03-01'])));rejectCompany(fn()=>companyScenarioInput(array_replace($f,['end'=>'2026-10-26'])));
checkCompany(companyHash(['text'=>'тест /'])===hash('sha256','{"text":"тест /"}'),'canonical UTF8');checkCompany(companyHash(['a'=>1])!==companyHash(['a'=>2]),'stale');checkCompany(sensitiveAction('company.review')&&sensitiveAction('company.approve'),'MFA policy');
echo "OK · $n company unit checks\n";
