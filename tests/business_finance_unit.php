<?php
declare(strict_types=1);namespace Workspace;
require dirname(__DIR__).'/app/bootstrap.php';
$n=0;foreach([[420,'2026-10-26','2026-11-01','2026-11-30',60],[421,'2026-10-26','2026-10-01','2026-10-31',361],[421,'2026-10-26','2026-11-01','2026-11-30',60],[0,'2026-11-02','2026-11-01','2026-11-30',0],[10,'2026-11-02','2026-11-01','2026-11-30',10],[420,'2026-10-19','2026-11-01','2026-11-30',0]] as [$m,$w,$s,$e,$expected]){if(businessMonthMinutes($m,$w,$s,$e)!==$expected)throw new \RuntimeException('Month allocation');++$n;}
$a=['margin'=>-10,'plan'=>60];businessAccumulate($a,['margin'=>20,'plan'=>30,'actual'=>10]);if($a!==['margin'=>10,'plan'=>90,'actual'=>10])throw new \RuntimeException('Aggregate');++$n;
echo "OK · $n business finance checks\n";
