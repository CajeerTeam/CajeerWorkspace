<?php
declare(strict_types=1);namespace Workspace;
require dirname(__DIR__).'/app/bootstrap.php';require ROOT.'/app/Web.php';
$n=0;function cc(bool $ok,string $why):void{if(!$ok)throw new \RuntimeException($why);++$GLOBALS['n'];}
function connectedDenied(callable $f,string $why):void{try{$f();}catch(Problem){cc(true,$why);return;}throw new \RuntimeException($why);}
foreach(['tasks','releases','orders','documents','payments'] as $kind)cc(connectedHref($kind,12,34)==='./?p=object&project=12&kind='.$kind.'&id=34','stable '.$kind);
cc(connectedHref('prs',12,34,56)==='./?p=object&project=12&kind=prs&id=34&repo=56','PR identity');
connectedDenied(fn()=>connectedHref('prs',12,34),'PR requires repository');connectedDenied(fn()=>connectedHref('invalid',12,34),'unknown kind');
foreach(connectedEdges() as [$a,$b,$sql,$label])cc(isset(CONNECTED_TYPES[$a],CONNECTED_TYPES[$b])&&substr_count($sql,'?')===1&&$label!=='','static relation');
$s=discoverySources();cc(isset($s['prs'],$s['payments']),'search sources');cc(discoveryHref(['id'=>34,'project_id'=>12,'parent_id'=>56],'prs')===connectedHref('prs',12,34,56),'search PR address');
echo "OK · $n connected unit checks\n";
