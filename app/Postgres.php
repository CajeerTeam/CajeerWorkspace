<?php
declare(strict_types=1);
namespace Workspace;
use PDO;

function postgresSelected(): bool { return getenv('WORKSPACE_DB')==='pgsql'; }
function postgresConnect(): PDO {
    updateWriterLease();
    if (!extension_loaded('pdo_pgsql')) throw new Problem('Не установлено расширение pdo_pgsql.',503);
    $values=['host'=>getenv('PGHOST')?:'localhost','port'=>getenv('PGPORT')?:'5432','dbname'=>getenv('PGDATABASE')?:'', 'sslmode'=>getenv('PGSSLMODE')?:'verify-full'];
    foreach ($values as $v) if ($v==='' || preg_match('/[;\s\x00-\x1f\'"\\\\]/',$v)) throw new Problem('Проверьте PGHOST, PGPORT, PGDATABASE, PGSSLMODE.',503);
    if (!asciiDigits($values['port']) || (int)$values['port']<1 || (int)$values['port']>65535) throw new Problem('Некорректный PGPORT.',503);
    if (!in_array($values['sslmode'],['disable','require','verify-ca','verify-full'],true)) throw new Problem('Некорректный PGSSLMODE.',503);
    $dsn='pgsql:'.implode(';',array_map(fn($k,$v)=>$k.'='.$v,array_keys($values),$values));
    $db=new PDO($dsn,getenv('PGUSER')?:null,getenv('PGPASSWORD')?:null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
    $db->exec("SET search_path TO public; SET TIME ZONE 'UTC'; SET lock_timeout TO '10s'");
    if ((int)$db->query('SHOW server_version_num')->fetchColumn()<140000) throw new Problem('Требуется PostgreSQL 14+.',503);
    return $db;
}
function postgresEmpty(PDO $db): void {
    if ($db->query("SELECT 1 FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace WHERE n.nspname='public' AND c.relkind IN ('r','p','v','m','S','f') LIMIT 1")->fetchColumn()) throw new Problem('Целевая схема public должна быть пустой.',409);
}
function installPostgres(PDO $db): void {
    postgresEmpty($db);
    $files=migrationFiles($db);
    foreach ($files as $v=>$file) {
        $db->exec($file['sql']);
        if ($v===3) for ($i=1;$i<3;$i++) recordMigration($db,$i,$files,'applied');
        if ($v>=3) recordMigration($db,$v,$files,'applied');
    }
    validateLedger($db,SCHEMA_VERSION,$files);
}
function migratePostgres(PDO $db,bool $install): void {
    atomic($db,function() use($db,$install) {
        $v=schemaVersion($db);
        if ($v===SCHEMA_VERSION) { validateLedger($db,$v,migrationFiles($db)); return; }
        if ($v===0 && $install) { installPostgres($db); return; }
        if ($install || $v<4 || $v>=SCHEMA_VERSION) throw new Problem('Неподдерживаемая исходная схема PostgreSQL.',503);
        $files=migrationFiles($db); validateLedger($db,$v,$files);
        // Operator must take a verified pg_dump before calling upgrade. Transactional DDL rolls back on error.
        for ($i=$v+1;$i<=SCHEMA_VERSION;$i++) { $db->exec($files[$i]['sql']); recordMigration($db,$i,$files,'applied'); }
        validateLedger($db,SCHEMA_VERSION,$files);
    });
}
// Explicit table inventory, including identities, invitations and all binary versions.
const TRANSFER_TABLES = [
    'users'=>'id','auth_scenario_evidence'=>'scenario,session_hash','staff_sessions'=>'handle','identity_history'=>'event_key','login_attempts'=>'bucket','organizations'=>'id','organization_auth_policies'=>'organization_id','organization_members'=>'organization_id,user_id','projects'=>'id','ai_org_policies'=>'organization_id','ai_daily_usage'=>'organization_id,day_on','ai_history'=>'handle','ai_calls'=>'handle','ai_delegation_policy'=>'organization_id','ai_delegations'=>'token_hash',
    'tasks'=>'id','cash_entries'=>'id','documents'=>'id','document_versions'=>'document_id,revision','project_connections'=>'project_id,connection_key',
    'connection_results'=>'connection_key','action_log'=>'id','connection_checks'=>'id','teams'=>'id','team_members'=>'team_id,user_id',
    'project_members'=>'project_id,user_id','invitations'=>'id','organization_connections'=>'connection_key',
    'project_access'=>'project_id,user_id','payment_policies'=>'project_id','payment_requests'=>'id','audit_events'=>'id',
    'oidc_identities'=>'user_id','emergency_accounts'=>'user_id','mfa_credentials'=>'user_id','guest_invites'=>'id','oidc_sessions'=>'handle','oidc_logout_events'=>'event_hash',
    'milestones'=>'id','task_milestones'=>'task_id','task_dependencies'=>'task_id,prerequisite_id',
    'sprints'=>'id','sprint_tasks'=>'sprint_id,task_id','project_availability'=>'project_id,user_id,week_on','capacity_weeks'=>'organization_id,user_id,week_on','capacity_teams'=>'project_id,user_id,week_on','project_rates'=>'project_id','timesheets'=>'id','time_entries'=>'id',
    'counterparties'=>'id','counterparty_contacts'=>'id','client_orders'=>'id','freelance_packages'=>'organization_id,number','client_offers'=>'id','freelance_agreements'=>'offer_id','client_stages'=>'id','client_stage_tasks'=>'stage_id,task_id','client_order_guests'=>'guest_id','client_deliveries'=>'id','client_stage_hours'=>'delivery_id,entry_id',
    'oss_projects'=>'project_id','oss_milestones'=>'project_id,milestone_id','oss_contributors'=>'id','oss_task_links'=>'task_id','oss_contributions'=>'id','oss_comments'=>'id','oss_releases'=>'id','oss_release_items'=>'release_id,contribution_id','oss_requests'=>'contributor_id,request_key','oss_lines'=>'id','oss_line_releases'=>'id','oss_line_fixes'=>'line_id,contribution_id',
    'github_repositories'=>'id','github_task_links'=>'task_id','github_deliveries'=>'delivery_id','github_jobs'=>'id','project_releases'=>'id','project_release_tasks'=>'release_id,task_id',
    'infra_hosts'=>'id','infra_environments'=>'id','infra_sites'=>'id','infra_observations'=>'host_id,source','infra_operation_owners'=>'host_id,operation','deployments'=>'id','delivery_task_scope'=>'release_id,task_id','delivery_reviews'=>'id','lead_review_events'=>'id','lead_decisions'=>'id','lead_waits'=>'id',
    'legal_entities'=>'id','invoices'=>'id','freelance_bills'=>'offer_id,slot','invoice_lines'=>'id','invoice_movements'=>'id','pm_scope_versions'=>'project_id,version','pm_milestone_dependencies'=>'project_id,milestone_id,prerequisite_id','pm_changes'=>'project_id,number',
    'accounting_accounts'=>'id','accounting_periods'=>'id','accounting_openings'=>'id','accounting_entries'=>'id','finance_book_projects'=>'project_id','finance_book_allocations'=>'entry_id','finance_book_periods'=>'id','supplier_bills'=>'id','supplier_payments'=>'request_id',
    'bank_accounts'=>'id','bank_rates'=>'id','bank_statements'=>'id','bank_rows'=>'id','bank_allocations'=>'id','bank_reconciliations'=>'id','bank_match_history'=>'id','bank_formats'=>'id','bank_import_sources'=>'statement_id','bank_discrepancy_reviews'=>'id',
    'economics_settings'=>'project_id','economics_budgets'=>'id','portfolio_budget_versions'=>'budget_id,version','portfolio_decisions'=>'project_id,version','economics_labor_rates'=>'id','economics_cash_classes'=>'cash_id','economics_plans'=>'id','economics_plan_cash'=>'plan_id,cash_id',
    'uk_vat_profiles'=>'entity_id','uk_vat_documents'=>'invoice_id','uk_document_rules'=>'invoice_id','uk_exchange_batches'=>'id','uk_exchange_receipts'=>'batch_id',
    'contracts'=>'id','contract_revisions'=>'id','contract_attachments'=>'id','contract_obligations'=>'id','contract_authorities'=>'id','contract_activation_evidence'=>'revision_id','contract_controls'=>'task_id',
    'preparation_templates'=>'id','preparations'=>'id','preparation_revisions'=>'id','preparation_events'=>'id','signing_packages'=>'id','signing_archive'=>'package_id','signing_callbacks'=>'id','signing_receipts'=>'id','retention_policies'=>'id','retention_documents'=>'document_id','retention_holds'=>'id','retention_links'=>'id','retention_deliveries'=>'id','engine_sites'=>'id','engine_publications'=>'id','book_sources'=>'id','book_editions'=>'id','book_reviews'=>'id','book_release_links'=>'id','forum_sources'=>'id','forum_topics'=>'id','forum_operations'=>'id','lite_sites'=>'id','lite_jobs'=>'id','editorial_releases'=>'id','editorial_events'=>'id','logs_bindings'=>'project_id','logs_outbox'=>'id','bots_bindings'=>'project_id','bots_messages'=>'id','bots_events'=>'id','incident_policies'=>'project_id','incidents'=>'id','incident_signals'=>'id','incident_events'=>'id','ops_services'=>'id','ops_service_incidents'=>'service_id,incident_id','ops_support'=>'id','bots_support_links'=>'message_id','bots_feedback'=>'support_id','ops_followups'=>'incident_id,task_id','reminder_subscriptions'=>'id','reminder_reads'=>'id','integration_rates'=>'provider','integration_jobs'=>'id','integration_failures'=>'id','integration_journal'=>'id','workspace_saved_queries'=>'id','workspace_handoffs'=>'id','workspace_pr_refs'=>'project_id,repository_binding,pr_number','catalog_services'=>'id','catalog_sites'=>'service_id,site_id','catalog_shifts'=>'id','catalog_shift_snapshots'=>'shift_id','catalog_shift_reviews'=>'shift_id,review_id','client_reminder_consent'=>'guest_id','client_reminder_deliveries'=>'id','portfolio_scenarios'=>'id','accountant_grants'=>'id','accountant_reviews'=>'id',
    'workspace_profiles'=>'organization_id,user_id','market_subscriptions'=>'organization_id,user_id,source_key',
    'market_topics'=>'id','market_follows'=>'organization_id,user_id,topic_id','market_polls'=>'source_key,remote_id',
    'market_post_state'=>'topic_id,post_id','market_events'=>'id','market_task_links'=>'project_id,topic_id',
    'market_opportunities'=>'id','market_opportunity_terms'=>'opportunity_id,revision','market_opportunity_agreements'=>'opportunity_id','market_opportunity_conversions'=>'opportunity_id','market_opportunity_history'=>'id',
    'oss_line_policies'=>'line_id','oss_release_evidence'=>'release_id',
    'business_order_contracts'=>'order_id,revision_id','business_order_changes'=>'project_id,change_number','business_order_acts'=>'preparation_revision_id',
    'delivery_integration_receipts'=>'project_id,release_id,release_hash,provider,target_id','delivery_integration_checks'=>'project_id,release_id,release_hash',
    'market_excerpt_permissions'=>'organization_id,user_id,topic_id','market_excerpts'=>'organization_id,user_id,topic_id,post_id,observed_at,digest',
    'market_event_posts'=>'event_id','market_queries'=>'id','market_digest_settings'=>'organization_id,user_id','market_notifications'=>'organization_id,user_id,event_id',
];
// Reject unexpected tables rather than silently dropping their rows during import.
function validateTransferInventory(PDO $db): void {
    $expected=array_keys(TRANSFER_TABLES+['schema_migrations'=>'version']);
    $sql=isPostgres($db)?"SELECT tablename FROM pg_catalog.pg_tables WHERE schemaname='public'":"SELECT name FROM main.sqlite_master WHERE type='table' AND substr(name,1,7)<>'sqlite_'";
    $actual=$db->query($sql)->fetchAll(PDO::FETCH_COLUMN);
    sort($expected,SORT_STRING); sort($actual,SORT_STRING);
    if ($actual!==$expected) throw new Problem('Неизвестный состав таблиц переноса.',503);
}
function transferTableDigest(PDO $db,string $table,string $order): array {
    $hash=hash_init('sha256'); $count=0;
    foreach (transferRows($db,$table,$order) as $row) { rowDigest($hash,$row); ++$count; }
    return ['rows'=>$count,'sha256'=>hash_final($hash)];
}
// Only the fixed transfer inventory (and the recovery migration ledger) may be read.
// PostgreSQL's catalog marks collatable types via attcollation; column names alone
// cannot distinguish e.g. github_deliveries.delivery_id from client_stage_hours.delivery_id.
function transferOrder(PDO $db,string $table,string $order): string {
    $inventory=TRANSFER_TABLES+['schema_migrations'=>'version'];
    if (!isset($inventory[$table]) || $inventory[$table]!==$order) throw new Problem('Неизвестный ключ переноса: '.$table,503);
    $keys=explode(',',$order);
    $pg=isPostgres($db); $collatable=[];
    if ($pg) {
        $columns=query($db,"SELECT a.attname, CASE WHEN a.attcollation<>0 THEN 1 ELSE 0 END AS collatable
            FROM pg_catalog.pg_attribute a
            JOIN pg_catalog.pg_class c ON c.oid=a.attrelid
            JOIN pg_catalog.pg_namespace n ON n.oid=c.relnamespace
            WHERE n.nspname='public' AND c.relname=? AND c.relkind IN ('r','p')
            AND a.attnum>0 AND NOT a.attisdropped",[$table]);
        foreach ($columns as $column) $collatable[$column['attname']]=(int)$column['collatable']===1;
    }
    $parts=[];
    foreach ($keys as $key) {
        if ($pg && !array_key_exists($key,$collatable)) throw new Problem('Отсутствует колонка ключа переноса: '.$table.'.'.$key,503);
        // BINARY and C use byte order; numeric keys retain native numeric ordering.
        // Do not cast keys to text (10 must sort after 2 for integer identifiers).
        $parts[]='"'.$key.'"'.($pg?($collatable[$key]?' COLLATE pg_catalog."C"':''):' COLLATE BINARY');
    }
    return implode(',',$parts);
}
function transferRows(PDO $db,string $table,string $order): iterable {
    $order=transferOrder($db,$table,$order);
    $columns=$table==='document_versions' && isPostgres($db)?"document_id,revision,sha256,encode(bytes,'hex') AS bytes,actor_id,created_at,object_key,original_size,storage_state":"*";
    $relation=(isPostgres($db)?'public.':'main.').'"'.$table.'"';
    $stmt=$db->query("SELECT $columns FROM $relation ORDER BY $order");
    while ($row=$stmt->fetch(PDO::FETCH_ASSOC)) {
        if ($table==='document_versions') {
            if (isPostgres($db)) $row['bytes']=hex2bin($row['bytes']);
            if (is_resource($row['bytes'])) $row['bytes']=stream_get_contents($row['bytes']);
            if($row['storage_state']==='inline'){if(!is_string($row['bytes'])||!hash_equals($row['sha256'],hash('sha256',$row['bytes'])))throw new Problem('Нарушена контрольная сумма PDF.',503);}else{if($row['bytes']!==RETENTION_MARKER)throw new Problem('Нарушен указатель PDF.',503);if($row['storage_state']==='object')retentionObjectRead($row['object_key'],(int)$row['original_size'],$row['sha256']);}
        }
        if ($table==='signing_archive') {
            $pdf=retentionSignedBytes($row);
            if($pdf===false||strlen($pdf)!==(int)$row['pdf_size']||!hash_equals($row['pdf_sha256'],hash('sha256',$pdf))||!hash_equals($row['status_sha256'],hash('sha256',$row['status_json'])))throw new Problem('Нарушена целостность архива подписания.',503);
        }
        if (in_array($table,['signing_callbacks','signing_receipts'],true)&&!hash_equals($row['payload_sha256'],hash('sha256',$row['payload'])))throw new Problem('Нарушена целостность квитанции подписания.',503);
        if ($table==='uk_exchange_batches') ukExchangeVerified($row);
        yield $row;
    }
}
function rowDigest($hash,array $row): void {
    ksort($row);
    foreach ($row as $key=>$value) {
        $value=$value===null?null:(string)$value;
        hash_update($hash,strlen($key).':'.$key.($value===null?'N':'V'.strlen($value).':'.$value));
    }
    hash_update($hash,"\n");
}
function transferSqlite(PDO $source,PDO $target): array {
    if (isPostgres($source) || !isPostgres($target) || schemaVersion($source)!==SCHEMA_VERSION) throw new Problem('Сначала обновите SQLite до актуальной схемы Workspace.');
    validateLedger($source,SCHEMA_VERSION,migrationFiles($source)); checkedDatabase($source); validateTransferInventory($source); recoveryScopeCheck($source);
    return atomic($target,function() use($source,$target) {
        installPostgres($target); validateTransferInventory($target);
        // Fresh install seeds the first organization only. The source owns the exact records.
        $target->exec('DELETE FROM organizations');
        $report=[];
        foreach (TRANSFER_TABLES as $table=>$order) {
            $hash=hash_init('sha256'); $count=0;
            foreach (transferRows($source,$table,$order) as $row) {
                rowDigest($hash,$row); $count++;
                $columns=array_keys($row); $placeholders=array_fill(0,count($row),'?');
                if ($table==='document_versions') { $placeholders[array_search('bytes',$columns,true)]="decode(?,'hex')"; $row['bytes']=bin2hex($row['bytes']); }
                query($target,"INSERT INTO $table(".implode(',',$columns).') VALUES('.implode(',',$placeholders).')',array_values($row));
            }
            $report[$table]=['rows'=>$count,'sha256'=>hash_final($hash)];
        }
        // Validate the completed graph, including deferred foreign keys, before publishing.
        $target->exec('SET CONSTRAINTS ALL IMMEDIATE');
        recoveryScopeCheck($target);
        foreach (TRANSFER_TABLES as $table=>$order) {
            $actual=transferTableDigest($target,$table,$order); $expected=$report[$table];
            if ($actual['rows']!==$expected['rows'] || !hash_equals($expected['sha256'],$actual['sha256'])) throw new Problem('Данные не совпали: '.$table,503);
            if ($order==='id') {
                // SQLite INTEGER PRIMARY KEY has no AUTOINCREMENT in the current schema.
                // Reset to the greatest surviving positive ID, or to the unused start.
                $sequence=query($target,"SELECT pg_get_serial_sequence(?, 'id')",['public.'.$table])->fetchColumn();
                if (!is_string($sequence)||$sequence==='') throw new Problem('Нет последовательности ID: '.$table,503);
                $max=(int)$target->query('SELECT COALESCE(MAX(id),0) FROM public."'.$table.'"')->fetchColumn();
                if ($max===PHP_INT_MAX) throw new Problem('Исчерпана последовательность ID: '.$table,503);
                query($target,'SELECT setval(CAST(? AS regclass),CAST(? AS bigint),CAST(? AS boolean))',[$sequence,max(1,$max),$max>0?'true':'false'])->fetchColumn();
            }
        }
        return $report;
    });
}
function migrateToPostgres(string $backupPath): array {
    if (postgresSelected()) throw new Problem('Для переноса установите WORKSPACE_DB=sqlite, настройте PG-переменные назначения.');
    $source=database(); $target=postgresConnect();
    return atomic($source,function() use($source,$target,$backupPath) {
        $reader=openDatabase(); $backup=snapshotDatabase($reader,$backupPath); $reader=null;
        $snapshot=new PDO('sqlite:'.$backup['path'],null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        $snapshot->exec('PRAGMA query_only=ON');
        $report=transferSqlite($snapshot,$target);
        return ['backup'=>$backup,'tables'=>$report];
    });
}
