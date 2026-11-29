<?php
declare(strict_types=1);namespace Workspace;
// The production release-trace fixture exercises the complete GitHub → deploy → Logs → incident chain.
// This flag extends it with actual service-card queries, readiness, queue and permission assertions.
const ECOSYSTEM_REGRESSION = true;
require __DIR__.'/release_trace_db.php';
