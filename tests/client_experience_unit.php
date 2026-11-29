<?php
declare(strict_types=1);
namespace Workspace;
require dirname(__DIR__).'/app/bootstrap.php';
$n=0;function ceCheck(bool $ok,string $label):void{global $n;if(!$ok)throw new \RuntimeException($label);$n++;}
$offer=['id'=>1,'revision'=>1,'version'=>2,'status'=>'offered','stages'=>[]];
$delivery=['id'=>2,'revision'=>1,'status'=>'submitted'];$accepted=['id'=>3,'revision'=>2,'version'=>3,'status'=>'accepted','stages'=>[['title'=>'API','due_on'=>'2027-01-03','deliveries'=>[$delivery]]]];
$change=['number'=>1,'title'=>'Extra','status'=>'pending','amount_minor'=>2500];
$bill=['id'=>4,'number'=>'EUR-1','state'=>'issued','credited'=>false,'outstanding'=>1500,'received'=>2000,'refunded'=>500,'due_on'=>'2027-01-02','currency'=>'EUR'];
$a=clientExperienceActions([$offer,$accepted],[$change],[$bill]);ceCheck(array_column($a,'key')===['invoice:4','delivery:2','change:1','offer:1'],'sort and kinds');
ceCheck(str_contains($a[0]['label'],'15,00 EUR'),'actual outstanding');ceCheck(str_contains(clientReminderText($a[0]),'2027-01-02'),'preview due');ceCheck(str_contains(clientReminderText($a[3]),'не установлен'),'unknown decision due');
$o=['id'=>1];$hash=clientReminderDigest($o,1,$a[0]);ceCheck(strlen($hash)===64,'hash');ceCheck($hash===clientReminderDigest($o,1,$a[0]),'stable');ceCheck($hash!==clientReminderDigest($o,2,$a[0]),'recipient binding');ceCheck($hash!==clientReminderDigest(['id'=>2],1,$a[0]),'order binding');
$b=clientExperienceActions([],[],[array_replace($bill,['outstanding'=>2000,'refunded'=>1000])]);ceCheck($hash!==clientReminderDigest($o,1,$b[0]),'refund invalidates preview');
foreach([['outstanding'=>0],['state'=>'draft'],['state'=>'void'],['credited'=>true]] as $v)ceCheck(clientExperienceActions([],[],[array_replace($bill,$v)])===[],'non-payable');
ceCheck(clientExperienceActions([array_replace($offer,['status'=>'draft'])],[],[])===[],'private draft');ceCheck(clientExperienceActions([],[array_replace($change,['status'=>'applied'])],[])===[],'accepted change');
$accepted['stages'][0]['deliveries']=[array_replace($delivery,['status'=>'returned']),$delivery];ceCheck(clientExperienceActions([$accepted],[],[])===[],'only latest delivery');
echo "OK · $n client experience unit checks\n";
