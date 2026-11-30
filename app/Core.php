<?php
declare(strict_types=1);

namespace Workspace;

use PDO;
use RuntimeException;
use Throwable;

const ROOT = __DIR__ . '/..';
const VERSION = '2.5.0';
const SCHEMA_VERSION = 63;
const ROLES = ['owner'=>'Владелец', 'manager'=>'Менеджер команды', 'developer'=>'Разработчик', 'accountant'=>'Бухгалтер', 'legal'=>'Юрист', 'viewer'=>'Наблюдатель'];
const PROJECT_KINDS = ['internal'=>'Внутренний', 'client'=>'Клиентский', 'oss'=>'Open source'];
const STATES = ['todo'=>'К работе', 'doing'=>'В работе', 'done'=>'Готово'];
const DOC_KINDS = ['contract'=>'Договор', 'nda'=>'NDA', 'acceptance'=>'Акт', 'amendment'=>'Доп. соглашение', 'other'=>'Другой документ'];
const CURRENCIES = ['RUB','EUR','USD','PLN','GBP'];
const DIRECTIONS = ['income'=>'Поступление', 'expense'=>'Расход'];

final class Problem extends RuntimeException {
    public function __construct(string $message, public readonly int $status = 422) { parent::__construct($message); }
}

/** Nonempty ASCII decimal digits, independent of locale and ext-ctype. */
function asciiDigits(string $value): bool { return preg_match('/\A[0-9]+\z/',$value) === 1; }

function can(array $user, string $permission): bool {
    $allowed = match ($permission) {
        'manage' => ['owner', 'manager'],
        'work' => ['owner', 'manager', 'developer'],
        'finance' => ['owner', 'accountant'],
        'legal' => ['owner', 'legal'],
        'connections' => ['owner', 'manager', 'developer'],
        'people' => ['owner', 'manager'],
        default => [],
    };
    return in_array($user['role'], $allowed, true);
}

function permit(array $user, string $permission): void {
    if (!can($user, $permission)) throw new Problem('Для этого действия нужна другая роль.', 403);
}

function dataDir(): string {
    $dir = getenv('WORKSPACE_DATA') ?: ROOT . '/var';
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) throw new RuntimeException('Не удалось открыть каталог данных.');
    $dir = realpath($dir);
    $public = realpath(ROOT . '/public');
    if ($dir === false || $dir === $public || str_starts_with($dir, $public . DIRECTORY_SEPARATOR)) {
        throw new RuntimeException('Каталог данных должен находиться вне public.');
    }
    return $dir;
}

function database(bool $install = false, bool $upgrade = false, ?string $backupPath = null, ?callable $onBackup = null, bool $recovery = false): PDO {
    $guard=(getenv('WORKSPACE_DATA')?:ROOT.'/var').'/recovery.lock';
    if ((file_exists($guard)||is_link($guard)) && !($recovery && PHP_SAPI==='cli' && getenv('WORKSPACE_RECOVERY_OFFLINE')==='1')) throw new Problem('Восстановленная площадка в карантине. Проверьте восстановление и внешние очереди.',503);
    $db = openDatabase($install);
    if (isPostgres($db)) {
        if ($install || $upgrade) migratePostgres($db,$install);
        if (schemaVersion($db)!==SCHEMA_VERSION) throw new Problem('Версия схемы PostgreSQL несовместима.',503);
        validateLedger($db,SCHEMA_VERSION,migrationFiles($db));
        return $db;
    }
    if ($install || $upgrade) {
        // init is not an implicit upgrade for an existing installation.
        if ($upgrade || schemaVersion($db) === 0) migrateDatabase($db,$install,$backupPath,$onBackup);
        if ($install && schemaVersion($db) === SCHEMA_VERSION) $db->exec('PRAGMA journal_mode=WAL');
    }
    $version = schemaVersion($db);
    if ($version > 0 && $version < SCHEMA_VERSION) throw new Problem('Требуется обновление схемы: выполните php bin/workspace upgrade.',503);
    if ($version !== SCHEMA_VERSION) throw new Problem('Версия схемы данных несовместима с этим выпуском.',503);
    validateLedger($db,$version,migrationFiles());
    return $db;
}

/** PDO before PHP 8.4 does not report SQLite transactions opened by BEGIN IMMEDIATE. */
function atomicTransactions(): \WeakMap {
    static $active=null;
    return $active??=new \WeakMap();
}
function transactionActive(PDO $db): bool {
    return isset(atomicTransactions()[$db]) || $db->inTransaction();
}

function atomic(PDO $db, callable $work): mixed {
    $active=atomicTransactions();
    if(isset($active[$db])) {
        $db->exec('SAVEPOINT workspace_nested');
        try { $result=$work(); $db->exec('RELEASE SAVEPOINT workspace_nested'); return $result; }
        catch(Throwable $e) { $db->exec('ROLLBACK TO SAVEPOINT workspace_nested'); $db->exec('RELEASE SAVEPOINT workspace_nested'); throw $e; }
    }
    if (isPostgres($db)) { $db->beginTransaction(); } else $db->exec('BEGIN IMMEDIATE');
    $active[$db]=true;
    try {
        if (isPostgres($db)) $db->query('SELECT pg_advisory_xact_lock(724009201)');
        $result = $work();
        if (isPostgres($db)) $db->commit(); else $db->exec('COMMIT');
        return $result;
    } catch (Throwable $e) {
        if (isPostgres($db)) { if ($db->inTransaction()) $db->rollBack(); } else $db->exec('ROLLBACK');
        throw $e;
    } finally { unset($active[$db]); }
}

function isPostgres(PDO $db): bool { return $db->getAttribute(PDO::ATTR_DRIVER_NAME)==='pgsql'; }
function insertId(PDO $db,string $sql,array $args): int {
    if (isPostgres($db)) return (int)query($db,$sql.' RETURNING id',$args)->fetchColumn();
    query($db,$sql,$args); return (int)$db->lastInsertId();
}
function query(PDO $db, string $sql, array $params = []): \PDOStatement {
    $statement = $db->prepare($sql);
    $statement->execute($params);
    return $statement;
}

function entity(PDO $db, string $sql, array $params): array {
    $row = query($db, $sql, $params)->fetch();
    if (!$row) throw new Problem('Запись не найдена.', 404);
    return $row;
}

function word(mixed $s, int $limit, string $field, bool $required = true): string {
    if (!is_string($s)) throw new Problem('Некорректное поле «' . $field . '».');
    $s = trim($s);
    $length = preg_match_all('/./us', $s);
    if ($length === false || $length > $limit || ($required && $s === '') || preg_match('/[[:cntrl:]]/u', $s)) {
        throw new Problem('Проверьте поле «' . $field . '». Максимум символов — ' . $limit . '.');
    }
    return $s;
}

function choice(mixed $value, array $options): string {
    if (!is_string($value) || !array_key_exists($value, $options)) throw new Problem('Выберите значение из списка.');
    return $value;
}

function numberId(mixed $value): int {
    $id = filter_var($value, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
    if ($id === false) throw new Problem('Некорректный идентификатор.');
    return $id;
}

function calendarDate(mixed $value, bool $optional = false): ?string {
    if ($value === '' && $optional) return null;
    if (!is_string($value) || !preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $value, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
        throw new Problem('Укажите корректную календарную дату.');
    }
    return $value;
}

function actionProject(PDO $db,string $name,int $id): array {
    [$project,$right]=match($name) {
        'invoice.create','invoice.line','invoice.remove','invoice.terms','invoice.issue','invoice.void','invoice.credit'=>[(int)entity($db,'SELECT project_id FROM invoices WHERE id=?',[$id])['project_id'],'payment.create'],
        'invoice.payment'=>[(int)entity($db,'SELECT project_id FROM payment_requests WHERE id=?',[$id])['project_id'],'payment.create'],
        'oss.policy','oss.line','oss.fix','oss.line.publish','oss.settings','oss.milestone','oss.revoke','oss.link','oss.triage','oss.comment','oss.release','project.create','rate.save'=>[$id,'manage'],
        'pm.baseline','pm.dependency','pm.propose','pm.apply','pm.cancel','pm.invoice','ops.service','ops.followup'=>[$id,'manage'],
        'ops.intake','ops.associate','ops.link','ops.close'=>[$id,'connections'],
        'availability.save'=>[$id,'work'],
        'sprint.save','sprint.state','sprint.task'=>[(int)entity($db,'SELECT project_id FROM sprints WHERE id=?',[$id])['project_id'],'manage'],
        'time.save','time.submit','time.approve','time.reject'=>[(int)entity($db,'SELECT project_id FROM timesheets WHERE id=?',[$id])['project_id'],in_array($name,['time.approve','time.reject'],true)?'manage':'work'],
        'connection.attach','connection.detach'=>[$id,'operations'],
        'task.create','task.edit','task.state','task.handoff','task.dependency.add','task.dependency.remove'=>[(int)entity($db,'SELECT project_id FROM tasks WHERE id=?',[$id])['project_id'],in_array($name,['task.state','task.handoff'],true)?'work':'manage'],
        'milestone.create','milestone.edit','milestone.state'=>[(int)entity($db,'SELECT project_id FROM milestones WHERE id=?',[$id])['project_id'],'manage'],
        'cash.post','cash.reverse'=>[(int)entity($db,'SELECT project_id FROM cash_entries WHERE id=?',[$id])['project_id'],'payment.create'],
        'payment.submit','payment.reverse','payment.cancel','payment.approve','payment.reject'=>[(int)entity($db,'SELECT project_id FROM payment_requests WHERE id=?',[$id])['project_id'],in_array($name,['payment.approve','payment.reject'],true)?'payment.approve':'payment.create'],
        'contract.create','contract.revise','contract.attach','contract.detach','contract.activate','contract.obligation','contract.decide','contract.authority','contract.revoke','contract.control'=>[(int)entity($db,'SELECT project_id FROM contracts WHERE id=?',[$id])['project_id'],'legal.write'],
        'sign.create'=>[(int)entity($db,'SELECT project_id FROM signing_packages WHERE id=?',[$id])['project_id'],'legal.write'],
        'prep.template'=>[(int)entity($db,'SELECT project_id FROM preparation_templates WHERE id=?',[$id])['project_id'],'legal.write'],
        'prep.create','prep.revise','prep.assign','prep.submit','prep.legal','prep.approve','prep.return','prep.cancel'=>[(int)entity($db,'SELECT project_id FROM preparations WHERE id=?',[$id])['project_id'],'legal.write'],
        'document.version'=>[(int)entity($db,'SELECT project_id FROM documents WHERE id=?',[$id])['project_id'],'legal.write'],
        'catalog.save','catalog.attach'=>[(int)entity($db,'SELECT project_id FROM catalog_services WHERE id=?',[$id])['project_id'],'manage'],
        'catalog.review'=>[(int)entity($db,'SELECT project_id FROM lead_review_events WHERE id=?',[$id])['project_id'],'manage'],
        'catalog.shift'=>[(int)entity($db,'SELECT project_id FROM catalog_shifts WHERE id=?',[$id])['project_id'],'connections'],
        'lead.review'=>[(int)entity($db,'SELECT project_id FROM lead_review_events WHERE id=?',[$id])['project_id'],'work'],
        'lead.decision'=>[(int)entity($db,'SELECT project_id FROM lead_decisions WHERE id=?',[$id])['project_id'],'manage'],
        'lead.wait'=>[(int)entity($db,'SELECT project_id FROM lead_waits WHERE id=?',[$id])['project_id'],'manage'],
        default=>throw new Problem('Неизвестная операция.',409)
    };
    return [$project,$right];
}
function action(PDO $db, array $user, string $key, string $name, array $data, callable $write): int {
    if (!preg_match('/\A[a-f0-9]{32}\z/', $key)) throw new Problem('Обновите форму и повторите операцию.');
    $digest = hash('sha256', json_encode([$name,$user['organization_id']??1,$data], JSON_THROW_ON_ERROR));
    return atomic($db, static function () use ($db,$user,$key,$name,$digest,$write) {
        $fresh=organizationUser($db,$user);
        if ($fresh['role']!==$user['role']) throw new Problem('Полномочия изменились. Обновите страницу.',403);
        $old = query($db, 'SELECT fingerprint, object_id FROM action_log WHERE actor_id=? AND request_key=?', [$user['id'],$key])->fetch();
        if ($old) {
            if (!hash_equals($old['fingerprint'], $digest)) throw new Problem('Содержимое повторного запроса изменилось. Обновите форму.', 409);
            $id=(int)$old['object_id'];
            [$project,$right]=actionProject($db,$name,$id);
            requireProjectRight($db,$fresh,$project,$right);
            return $id;
        }
        $id = $write();
        [$project,$right]=actionProject($db,$name,$id);
        requireProjectRight($db,$fresh,$project,$right);
        query($db, 'INSERT INTO action_log(actor_id,request_key,fingerprint,action,object_id) VALUES(?,?,?,?,?)', [$user['id'],$key,$digest,$name,$id]);
        auditEvent($db,$fresh,$project,$name,$id);
        return $id;
    });
}

function moneyMinor(mixed $value): int {
    if (!is_string($value) || !preg_match('/\A(\d{1,9})(?:[.,](\d{1,2}))?\z/', trim($value), $m)) throw new Problem('Укажите положительную сумму, максимум два знака после запятой.');
    $amount = (int)$m[1] * 100 + (int)str_pad($m[2] ?? '', 2, '0');
    if ($amount < 1) throw new Problem('Сумма должна быть больше нуля.');
    return $amount;
}

function money(int $minor, bool $group = true): string {
    $whole = (string)abs(intdiv($minor, 100));
    if ($group) $whole = preg_replace('/\B(?=(\d{3})+(?!\d))/', ' ', $whole);
    return ($minor < 0 ? '-' : '') . $whole . ',' . str_pad((string)abs($minor % 100), 2, '0', STR_PAD_LEFT);
}

function normalizedEmail(mixed $raw): string {
    $email = strtolower(word($raw, 254, 'Email'));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw new Problem('Проверьте адрес электронной почты.');
    return $email;
}

function passwordHash(string $password): string {
    if (strlen($password) < 12 || strlen($password) > 72 || str_contains($password, "\0")) throw new Problem('Пароль должен занимать от 12 до 72 байт.');
    return password_hash($password, PASSWORD_DEFAULT);
}

function addUser(PDO $db, string $email, string $name, string $role, string $password, bool $first = false): void {
    $args = [normalizedEmail($email),word($name,90,'Имя'),choice($role,ROLES),passwordHash($password)];
    atomic($db, static function () use ($db,$args,$first) {
        if ($first && (int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn()) throw new Problem('Пространство уже установлено. Для нового пользователя используйте user:add.');
        if (query($db, 'SELECT 1 FROM users WHERE LOWER(email)=?', [$args[0]])->fetchColumn()) throw new Problem('Этот адрес уже зарегистрирован.');
        
        $id=insertId($db,'INSERT INTO users(email,name,role,password_hash) VALUES(?,?,?,?)',$args);
        query($db,'INSERT INTO organization_members VALUES(1,?,?)',[$id,$args[2]]);
    });
}

// Caller holds the transaction. The conditional UPSERT enforces the limit in
// the database, including on native PostgreSQL, without a read/modify/write race.
function reserveLoginAttempt(PDO $db,string $key,int $now,int $limit,string $message): int {
    if ($limit<1) throw new Problem($message,429);
    $changed=query($db,'INSERT INTO login_attempts(bucket,started,attempts) VALUES(?,?,1)
        ON CONFLICT(bucket) DO UPDATE SET attempts=login_attempts.attempts+1
        WHERE login_attempts.attempts<?',[$key,$now,$limit])->rowCount();
    if ($changed!==1) throw new Problem($message,429);
    return (int)query($db,'SELECT started FROM login_attempts WHERE bucket=?',[$key])->fetchColumn();
}

function authenticate(PDO $db, string $email, string $password, string $peer): ?array {
    $email = strtolower(trim($email));
    $keys = [hash('sha256','email:'.$email)=>10, hash('sha256','ip:'.$peer)=>80];
    $windows=atomic($db, static function () use ($db,$keys) {
        $now=time(); $windows=[];
        query($db,'DELETE FROM login_attempts WHERE started<=?', [$now-600]);
        foreach ($keys as $key=>$limit) $windows[$key]=reserveLoginAttempt($db,$key,$now,$limit,'Слишком много попыток входа. Повторите через 10 минут.');
        return $windows;
    });
    $user = query($db,'SELECT * FROM users WHERE LOWER(email)=? AND enabled=1',[$email])->fetch();
    // Valid fixed hash gives an unknown email the same password verification path.
    $dummy = '$2y$12$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.';
    if (strlen($password) > 72 || str_contains($password, "\0") || !password_verify($password, $user['password_hash'] ?? $dummy) || !$user) return null;
    atomic($db, static function () use ($db,$windows) {
        // A slow password check must not refund an attempt in a newer window.
        foreach ($windows as $key=>$started) query($db,'UPDATE login_attempts SET attempts=CASE WHEN attempts>0 THEN attempts-1 ELSE 0 END WHERE bucket=? AND started=?',[$key,$started]);
    });
    return $user;
}
