<?php
declare(strict_types=1);
namespace Workspace;
// Reuse the real native adapters/transport fixtures in the release-trace test.
const DELIVERY_INTEGRATIONS_REGRESSION=true;
require __DIR__.'/release_trace_db.php';
