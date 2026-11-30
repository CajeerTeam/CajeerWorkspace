# Установка и эксплуатация

[Документация](README.md) · [Возможности](workspace-product.md) · [Обновление до 2.5.0](workspace-upgrade-2.5.0.md)

## 1. Требования

64-bit PHP 8.3–8.x с CLI, PDO, session, OpenSSL, cURL с HTTPS, `pdo_sqlite` (SQLite 3.27+) либо `pdo_pgsql` (PostgreSQL 14+). CLI и FPM должны использовать одинаковые параметры. Для выпуска и восстановления: Linux/POSIX, Python 3.9+, OpenSSL CLI, для PostgreSQL — `pg_dump` и `pg_restore`. Целевые версии CI не являются свидетельством успешной приёмки.

## 2. Локальный запуск (новая SQLite-установка)

Из корня отдельной тестовой копии:

```bash
php bin/workspace doctor
php bin/workspace init owner@example.org "Владелец"
php -S 127.0.0.1:8080 -t public
```

`doctor` должен завершиться с кодом 0. Замените адрес своим; пароль вводится интерактивно или через stdin при автоматизации (12–72 байта). Откройте <http://127.0.0.1:8080/>. Данные по умолчанию в `var/`. Повторный `init` не создаёт второго владельца. Не используйте `init` вместо обновления существующей БД.

## 3. PostgreSQL

Создайте отдельную пустую БД и роль; для удалённого сервера настройте проверку сертификата и доверенный CA.

```bash
export WORKSPACE_DB=pgsql
export PGHOST=db.example.internal PGPORT=5432 PGDATABASE=workspace PGUSER=workspace
export PGSSLMODE=verify-full
# PGPASSWORD и PGSSLROOTCERT настройте защищённым способом.
php bin/workspace doctor
php bin/workspace init owner@example.org "Владелец"
```

`WORKSPACE_DATA` нужен также при PostgreSQL. Для переноса SQLite используйте [отдельный регламент](ORGANIZATIONS.md), а не инициализацию поверх действующей базы.

## 4. Первый проект

1. Создайте проект в разделе «Проекты»; укажите тип и заказчика при необходимости.
2. Пригласите участника, выдайте доступ к проекту, создайте задачу и назначьте исполнителя.
3. Проверьте очередь «Сегодня», статусы и условия приёмки.
4. Настройте нужные роли для финансов и документов; проверьте отдельные валюты и версии PDF на тестовых данных.
5. Подключите выбранные внешние сервисы и убедитесь в наблюдаемой готовности.

CLI добавляет сотрудников первой организации; для остальных используйте приглашения:

```bash
php bin/workspace user:add dev@example.org "Разработчик" developer
php bin/workspace user:add finance@example.org "Бухгалтер" accountant
php bin/workspace user:add legal@example.org "Юрист" legal
```

## 5. Сервер / aaPanel

Для опубликованной установки используйте только полный проверенный пакет и [production-регламент](PRODUCTION.md). Настройте PHP-FPM и HTTPS; document root — исключительно `public/` (или `current/public` в управляемом наборе релизов). Не открывайте `app/`, `config/`, `var/`, БД, объекты и ключи через HTTP. Код runtime должен быть доступен только на чтение; секреты и состояние вынесены за пределы кода. Настройте HSTS после проверки TLS, отключите `display_errors` и ограничьте внутренний HTTP-порт доверенным прокси.

| Параметр | Назначение |
| --- | --- |
| `WORKSPACE_DATA` | Защищённый каталог состояния, сессий и блокировок |
| `WORKSPACE_DB` | `sqlite` или `pgsql` |
| `WORKSPACE_OBJECT_DIR` | Приватный абсолютный каталог объектов для соответствующих документов ([Retention](RETENTION.md)) |
| `WORKSPACE_CONFIG` | Абсолютный путь к конфигурации подключений |
| `WORKSPACE_HTTPS=1` | Secure cookie при TLS на доверенном прокси |
| `PGHOST`, `PGPORT`, `PGDATABASE`, `PGUSER` | Подключение PostgreSQL; секрет отдельно |

Для базовой загрузки PDF настройте `upload_max_filesize` не менее 2M, `post_max_size` не менее 4M и соответствующий лимит прокси. Установите отдельные права файлов и выделенного пользователя оператора. Не переносите старые сессии из резервных копий.

## 6. Подключения и фоновые процессы

Для теста можно скопировать `config/connections.example.json` в приватный локальный конфиг и настроить собственные цели. Секреты не коммитить. Подробности: [подключения](INTEGRATIONS.md), [монитор заказов](WORK_PROFILES.md), [надёжность и worker](RELIABILITY.md), [авторизация](AUTHENTICATION.md), [AI](AI_ASSISTANT.md), [обновления](WORKSPACE_UPDATES.md).

```bash
php bin/workspace version
php bin/workspace migrations
php bin/workspace profile --check
php bin/workspace auth:check
php bin/workspace github:check
```

Диагностика внешних подключений предполагает их настройку; отсутствие провайдера не является успехом живой проверки. Планировщики запускает оператор по соответствующим регламентам, с раздельными правами и контролем журналов.

## 7. Перед открытием доступа

- Проверить `/health.php` через FPM: 200 `ready`, а не 503 `unavailable`.
- Проверить схему 63, вход, MFA, права двух организаций и доступ к известному документу.
- Проверить резервирование и восстановление БД **и объектов**, состояние очередей и неизвестные внешние операции.
- Пройти [Production](PRODUCTION.md), [Recovery](RECOVERY.md) и [Pilot](PILOT.md). Не считать локальный health полной приёмкой.

## Рабочие команды 2.5.0

| Команда (из корня репозитория) | Назначение |
| --- | --- |
| `php bin/workspace version` / `php bin/workspace help` | Версия и полный индекс актуальных CLI-команд |
| `php bin/workspace market:status` / `market:digest` | Диагностика очереди мониторинга / доставка личных дайджестов |
| `php bin/workspace doctor` | Требования PHP CLI, код 0 при успехе |
| `php bin/workspace migrations` | Состояние и контрольные суммы миграций |
| `php bin/workspace sync [подключение]` | Опрос готовности; для Forum также отдельный опрос редакции |
| `php bin/workspace profile --check` | Строгая проверка профиля, в том числе ошибок API версии |
| `php bin/workspace protocol forum [BEFORE_ID]` | История readiness и отдельного запроса версии |
| `php bin/workspace auth:check` / `php bin/workspace github:check` | Диагностика настроенных провайдеров |
| `php bin/workspace auth:acceptance` | Свежие наблюдения реального входа, выхода и отзыва; не заменяет ручную приёмку |
| `php bin/workspace auth:history EMAIL` / `auth:recover EMAIL SUBJECT TICKET` | История авторизации и атомарное операторское восстановление |
| `php bin/workspace auth:policy` | Политики установки и организаций, конфликты и наличие привязанных владельцев |
| `php tests/integration_profiles.php` / `php tests/run.php` | Контроль адаптеров и основной прикладной тест |
| `python3 tests/release.py` | Проверка воспроизводимой сборки и состава |
| `python3 tools/release.py build` | Полный неподписанный дистрибутив |
| `php bin/workspace updates:check` | Проверка стабильного канала GitHub и совместимости |
| `php bin/workspace updates:download` | Проверенная загрузка полного пакета в приватный каталог |
| `php bin/workspace updates:plan /path/to/previous.zip` | Сверка исходного пакета, дерева и предварительный план без установки |
| `python3 tools/github_release.py --help` | Публикация принятого полного пакета в GitHub Releases |
| `python3 tools/production.py --help` | Допуск, подпись, переход 2.4.1 → 2.5.0; см. PRODUCTION.md |
| `python3 tools/recovery.py --help` | Офлайн-копирование и восстановление; см. RECOVERY.md |

Команды с изменением состояния выполняйте только в разрешённом контексте. Восстановление учётных записей — по [регламенту авторизации](AUTHENTICATION.md).
