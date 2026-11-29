<?php
declare(strict_types=1);
namespace Workspace;
require dirname(__DIR__).'/app/bootstrap.php';
$n=0;
function noticeCheck(bool $ok,string $label):void{if(!$ok)throw new \RuntimeException($label);$GLOBALS['n']++;}
function nt(string $s):int{return (new \DateTimeImmutable($s,new \DateTimeZone('UTC')))->getTimestamp();}
$rule=['source_key'=>'spigot','work_type'=>'development','keywords'=>'PHP, ПЛАГИН'];
$text='Нужен плагин для PHP';
noticeCheck(marketRuleMatches($rule,'spigot',$text,marketWorkTypes($text)),'Russian and English case folding');
noticeCheck(!marketRuleMatches($rule,'black',$text,marketWorkTypes($text)),'source isolation');
noticeCheck(!marketRuleMatches($rule,'spigot','Плагин на Java',marketWorkTypes('Плагин на Java')),'AND terms');
noticeCheck(marketRuleMatches(['source_key'=>'','work_type'=>'','keywords'=>'100%'],'black','100% работы',[]),'literal wildcard');
noticeCheck(!marketRuleMatches(['source_key'=>'','work_type'=>'design','keywords'=>''],'black',$text,marketWorkTypes($text)),'type filter');
noticeCheck(in_array('design',marketWorkTypes('дизайн и разработка'),true)&&in_array('development',marketWorkTypes('дизайн и разработка'),true),'multiple work types');
noticeCheck(marketWorkTypes('Предложение')===['other'],'unclassified');
$s=['timezone'=>'UTC','quiet_start'=>'22:00','quiet_end'=>'07:00'];
noticeCheck(marketQuiet($s,nt('2026-11-29 22:00'))&&marketQuiet($s,nt('2026-11-30 06:59'))&&!marketQuiet($s,nt('2026-11-30 07:00')),'overnight quiet hours');
noticeCheck(marketNextAllowed($s,nt('2026-11-29 23:12:34'))===nt('2026-11-30 07:00'),'next allowed');
$s=['timezone'=>'Europe/Amsterdam','quiet_start'=>'01:00','quiet_end'=>'03:00'];
noticeCheck(marketNextAllowed($s,nt('2026-10-25 00:30'))===nt('2026-10-25 02:00'),'DST fallback');
noticeCheck(marketNextAllowed($s,nt('2026-03-29 00:30'))===nt('2026-03-29 01:00'),'DST spring forward');
noticeCheck(marketEventUrl(['source_key'=>'spigot','post_id'=>123,'url'=>'https://spigotmc.ru/threads/x.17/'])==='https://spigotmc.ru/posts/123/','message permalink');
noticeCheck(marketEventUrl(['source_key'=>'spigot','post_id'=>null,'url'=>'https://spigotmc.ru/threads/x.17/'])==='https://spigotmc.ru/threads/x.17/','RSS fallback');
try{marketTerms('1 2 3 4 5 6 7 8 9 10 11');throw new \RuntimeException('term limit');}catch(Problem $p){noticeCheck($p->status===422,'term limit');}
echo "OK · $n market notification unit checks\n";
