<?php
declare(strict_types=1);

date_default_timezone_set('UTC');
umask(0077);
require_once __DIR__ . '/Core.php';
require_once __DIR__ . '/EditorialCapabilities.php';
require_once __DIR__ . '/UpdateMaintenance.php';
require_once __DIR__ . '/Organizations.php';
require_once __DIR__ . '/Permissions.php';
require_once __DIR__ . '/Payments.php';
require_once __DIR__ . '/Invoices.php';
require_once __DIR__ . '/TaxUk.php';
require_once __DIR__ . '/Jurisdiction.php';
require_once __DIR__ . '/Accounting.php';
require_once __DIR__ . '/Banking.php';
require_once __DIR__ . '/Economics.php';
require_once __DIR__ . '/Migrations.php';
require_once __DIR__ . '/Postgres.php';
require_once __DIR__ . '/Planning.php';
require_once __DIR__ . '/Workload.php';
require_once __DIR__ . '/Workspace.php';
require_once __DIR__ . '/Integrations.php';
require_once __DIR__ . '/Oidc.php';
require_once __DIR__ . '/Auth.php';
require_once __DIR__ . '/AuthPolicy.php';
require_once __DIR__ . '/Identity.php';
require_once __DIR__ . '/AuthAcceptance.php';
require_once __DIR__ . '/Clients.php';
require_once __DIR__ . '/Oss.php';
require_once __DIR__ . '/GitHub.php';
require_once __DIR__ . '/Releases.php';
require_once __DIR__ . '/Infrastructure.php';
require_once __DIR__ . '/Deployments.php';
require_once __DIR__ . '/Contracts.php';
require_once __DIR__ . '/Preparation.php';
require_once __DIR__ . '/Signing.php';
require_once __DIR__ . '/Retention.php';
require_once __DIR__ . '/Engine.php';
require_once __DIR__ . '/Book.php';
require_once __DIR__ . '/Forum.php';
require_once __DIR__ . '/Lite.php';
require_once __DIR__ . '/Editorial.php';

require_once __DIR__ . '/Logs.php';
require_once __DIR__ . '/Bots.php';
require_once __DIR__ . '/Incidents.php';
require_once __DIR__ . '/Discovery.php';
require_once __DIR__ . '/Reliability.php';
require_once __DIR__ . '/Pilot.php';
require_once __DIR__ . '/FullCycle.php';
require_once __DIR__ . '/Recovery.php';
require_once __DIR__ . '/WorkspaceUpdates.php';
require_once __DIR__ . '/Assistant.php';
require_once __DIR__ . '/AssistantPolicy.php';
require_once __DIR__ . '/AssistantDraft.php';
require_once __DIR__ . '/AssistantOps.php';
require_once __DIR__ . '/AssistantMcp.php';
require_once __DIR__ . '/Delivery.php';

require_once __DIR__ . '/TeamLead.php';

require_once __DIR__ . '/OssMaintenance.php';

require_once __DIR__ . '/ServiceOps.php';

require_once __DIR__ . '/Portfolio.php';
require_once __DIR__ . '/ProjectManagement.php';

require_once __DIR__ . '/Capacity.php';

require_once __DIR__ . '/Freelance.php';

require_once __DIR__ . '/FinancialBooks.php';

require_once __DIR__ . '/BankClosing.php';

require_once __DIR__ . '/ContractControls.php';

require_once __DIR__ . '/ReleaseTrace.php';

require_once __DIR__ . '/BotsSupport.php';

require_once __DIR__ . '/WorkProfiles.php';
require_once __DIR__ . '/Market.php';
require_once __DIR__ . '/MarketNotifications.php';
require_once __DIR__ . '/Opportunities.php';
require_once __DIR__ . '/Today.php';

require_once __DIR__ . '/Connected.php';

require_once __DIR__ . '/DeveloperExperience.php';

require_once __DIR__ . '/ServiceCatalog.php';

require_once __DIR__ . '/ClientExperience.php';

require_once __DIR__ . '/Company.php';

require_once __DIR__ . '/ContextAssistant.php';
require_once __DIR__ . '/MarketAssistant.php';

require_once __DIR__ . '/Ecosystem.php';

require_once __DIR__ . '/AccessLifecycle.php';

require_once __DIR__ . '/TeamCoordination.php';

require_once __DIR__ . '/BusinessFinance.php';

require_once __DIR__ . '/OssCoordination.php';

require_once __DIR__ . '/DeliveryIntegrations.php';
