<?php
declare(strict_types=1);
namespace Workspace;
require dirname(__DIR__).'/app/bootstrap.php';
$n=0;function oc(bool $ok,string $label):void{global $n;if(!$ok)throw new \RuntimeException($label);$n++;}
function od(callable $fn):void{try{$fn();}catch(Problem $e){oc($e->status===422,'validation');return;}throw new \RuntimeException('Expected validation failure');}
$f=['brief'=>"Request\r\nDetails",'scope'=>'Build and acceptance','currency'=>'EUR','price'=>'100,50','advance'=>'30','due_on'=>gmdate('Y-m-d'),'payment_days'=>'14'];
$v=opportunityTerms($f);oc($v===["Request\nDetails",'Build and acceptance','EUR',10050,3000,gmdate('Y-m-d'),14],'normalized terms');
oc(opportunityTerms(array_replace($f,['advance'=>'0,00']))[4]===0,'zero advance');
od(fn()=>opportunityTerms(array_replace($f,['advance'=>'101'])));od(fn()=>opportunityTerms(array_replace($f,['scope'=>str_repeat('я',2001)])));od(fn()=>opportunityTerms(array_replace($f,['due_on'=>'2000-01-01'])));od(fn()=>opportunityTerms(array_replace($f,['price'=>'0'])));od(fn()=>opportunityTerms(array_replace($f,['payment_days'=>'91'])));od(fn()=>opportunityTerms(array_replace($f,['currency'=>'XYZ'])));
oc(opportunityScope(['id'=>3,'organization_id'=>4,'role'=>'owner'])===['o.organization_id=?',[4]],'owner scope');oc(opportunityScope(['id'=>3,'organization_id'=>4,'role'=>'developer'])===['o.organization_id=? AND (o.created_by=? OR o.responsible_id=?)',[4,3,3]],'member scope');
echo "OK · $n opportunity unit checks\n";
