<?php
declare(strict_types=1);namespace Workspace;
require dirname(__DIR__).'/app/bootstrap.php';
$tests=[[null,0,'unknown',null],[0,0,'absent',0],[120,30,'remaining',90],[120,120,'exhausted',0],[120,150,'exhausted',0],[null,90,'unknown',null]];
foreach($tests as [$limit,$actual,$status,$remaining]){ $a=coordinationAvailability($limit,$actual);if($a['status']!==$status||$a['remaining']!==$remaining||$a['actual']!==$actual||$a['allocated']!==$limit)throw new \RuntimeException('Availability calculation');if(coordinationAvailabilityLabel($a)==='')throw new \RuntimeException('Empty label');}
if(coordinationAvailabilityLabel(null)!=='Нет доступа к загрузке')throw new \RuntimeException('Missing permission label');
echo "OK · 7 team coordination checks\n";
