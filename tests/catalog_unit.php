<?php
declare(strict_types=1);namespace Workspace;
require_once dirname(__DIR__).'/app/bootstrap.php';
function catCheck(bool $ok,string $why): void {if(!$ok)throw new \RuntimeException($why);}
$pin=['repository_binding'=>1,'generation'=>1,'link_version'=>1,'pr_number'=>3,'head_sha'=>str_repeat('a',40)];
catCheck(catalogReviewStatus($pin,$pin,true)==='pending','current pin');
catCheck(catalogReviewStatus($pin,$pin,false)==='reviewer_unavailable','revoked reviewer');
catCheck(catalogReviewStatus(null,$pin,true)==='stale','unknown pin');
catCheck(catalogReviewStatus(array_replace($pin,['head_sha'=>str_repeat('b',40)]),$pin,true)==='stale','changed SHA');
catCheck(catalogReviewStatus(array_replace($pin,['generation'=>2]),$pin,true)==='stale','changed generation');
catCheck(leadDuration(0,3660)==='1 ч 1 мин','age');
catCheck(leadDuration(60,0)==='0 ч 0 мин','future age');
echo "OK · 7 catalog unit checks\n";
