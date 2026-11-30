# Developer Experience · 1.9.2

## Карточка задачи и локальная разработка

1. Оператор привязывает репозиторий штатной командой `php bin/workspace github:bind PROJECT_ID INSTALLATION_ID REPOSITORY_ID`. В GitHub App нужны прежние права read и **Contents: read**. Для preview дополнительно **Deployments: read**. Токены установки ограничены одним repository ID, не сохраняются в снимках и не передаются в IDE.
2. Менеджер связывает задачу с открытым PR и запускает синхронизацию (MFA); worker получает свежий PR, проверяет его head SHA и конфигурацию `.devcontainer/devcontainer.json` либо `.devcontainer.json` на этом SHA. Проверяется реальный Git blob, размер и контрольная сумма; Workspace не выполняет конфигурацию и не объявляет её синтаксически или эксплуатационно валидной. Автоматическое подтверждение devcontainer для fork не выполняется.
3. Участник с правом `connections` открывает задачу. Ссылка `vscode://vscode.git/clone?url=...` запускает клонирование в установленном VS Code. Эта ссылка сама по себе не переключает ветку; точные команды в карточке клонируют в новую папку задачи, получают PR ref, делают detached checkout подтверждённого SHA, запускают `devcontainer up` и открывают папку в VS Code. При невозможности получить SHA команда останавливается. Использовать Bash, Git, Docker, VS Code с Dev Containers и Dev Container CLI. В VS Code выбрать **Dev Containers: Reopen in Container**. GitHub проверяет личные credentials пользователя. Не запускайте конфигурацию неизвестного автора: lifecycle hooks, Dockerfile, mounts и features могут выполнять код и получать доступ к локальным данным.
4. В этом репозитории есть рабочая конфигурация `.devcontainer/` для PHP 8.4, SQLite и PostgreSQL client PDO. После сборки выполните `php bin/workspace doctor`, `php bin/workspace init owner@example.test 'Owner'`, `php -S 0.0.0.0:8080 -t public` в изолированном devcontainer. Используйте тестовые данные, не пробрасывайте сервер в интернет. Базовый образ закреплён по версии PHP/дистрибутива, но не по digest: для побайтово воспроизводимой сборки собственный проект должен закрепить также образ, зависимости и features. Docker/реальный IDE проверяются на рабочей станции.

## Включение preview

Preview не создаются для всех репозиториев по умолчанию. Оператор задаёт одинаковую переменную окружения для FPM и GitHub worker, например:

```sh
export WORKSPACE_GITHUB_PREVIEWS='{"40":{"host":"preview.example.org","ttl_hours":24}}'
```

Ключ — неизменяемый GitHub repository ID, host — точный разрешённый DNS-хост без схемы, порта или wildcard; TTL от 1 до 168 часов. Используйте отдельный origin, вход на preview должен проверяться самим хостингом (Workspace не выдаёт токен доступа). Не передавайте секреты в URL; HTTPS URL без userinfo, query и fragment. Ссылка скрывается при отключённой привязке, отзыве прав, незавершённой сверке, ошибке, снимке старше 15 минут, несовпадении SHA, закрытом PR или истёкшем TTL. Истечение TTL не является доказательством удаления ресурса.

GitHub App подписывается на `deployment`, `deployment_status` и прежние события. События подписываются прежним HMAC и ставят сверку конкретного PR в очередь. Не доверяем URL из webhook. Worker читает GitHub Deployments REST API, выбирает последний deployment в `workspace-preview-pr-N`, проверяет `transient_environment=true`, `production_environment=false`, точный head SHA и последнее состояние. Не возвращается к старому successful deployment при более новом pending/failed/stale. Периодический `github:sync` каждые 10 минут страхует пропущенные webhook; `github:work` каждую минуту. Данные не запрашиваются из браузера и Workspace никогда не обращается к URL preview.

## Подключение существующего CI

В доверенном CI репозитория (не в контексте кода из fork) установите `GITHUB_REPOSITORY` и `GH_TOKEN` либо `GITHUB_TOKEN` с `deployments: write`, `pull-requests: read`. Получите номер PR и его **head SHA**, а не merge SHA. Утилита `tools/preview_ci.py` выполняет реальные REST-запросы. Пример команд в существующей задаче деплоя:

```sh
DEPLOYMENT=$(python3 tools/preview_ci.py start --pr "$PR_NUMBER" --sha "$HEAD_SHA")
python3 tools/preview_ci.py status --deployment "$DEPLOYMENT" --state in_progress
# Здесь существующий CI развёртывает конкретный SHA в отдельный ресурс,
# маркированный DEPLOYMENT ID; экспортирует фактический PREVIEW_URL после health check.
python3 tools/preview_ci.py status --deployment "$DEPLOYMENT" --state success \
  --host preview.example.org --url "$PREVIEW_URL"
# Если существующий деплой или health check неудачен:
# python3 tools/preview_ci.py status --deployment "$DEPLOYMENT" --state failure
```

Провайдер должен хранить привязку ID deployment → ресурс. Каждый запуск получает новый ID; повтор job не должен удалять другой deployment. `start` не создаёт инфраструктуру — её создаёт уже существующий CI. `status` сверяет PR и SHA перед success и не возобновляет деактивированный deployment. `auto_inactive=false` предотвращает фиктивное признание старого ресурса удалённым. Не передавайте закрытые данные и production-секреты в окружения PR.

Настройте существующий доверенный CI на `pull_request` closed, synchronize и периодический запуск cleanup (например каждые 15 минут), с общей concurrency group для deploy и cleanup без отмены выполняющегося teardown. На рабочем runner должен быть **реальный исполняемый скрипт провайдера**, выполняющий удаление конкретного ресурса по трём аргументам: deployment ID, PR, SHA. Он обязан быть идемпотентным, проверять принадлежность ресурса и возвращать 0 только после подтверждения удаления (или подтверждения, что его уже нет). Утилита вызывает его без shell и без GitHub token в окружении:

```sh
python3 tools/preview_ci.py cleanup --ttl-hours 24 --teardown /trusted/ci/remove-preview
```

Очистка перечисляет deployments, удаляет только управляемые временные ресурсы закрытых PR, устаревших SHA или истёкшего TTL, после успеха записывает `inactive` в GitHub. Ошибки teardown оставляют deployment доступным для повторной очистки и возвращают ненулевой exit code. TTL здесь должен совпадать с настройкой Workspace. Сериализуйте cleanup и deploy на стороне CI: Workspace не может гарантировать удаление на хостинге без этого скрипта и расписания. В случае ошибки очистки оповестите оператора. При большом числе deployments (>10000) утилита завершится ошибкой, чтобы неполный обход не считался успешным.

## Приёмка

- Два участника с чистыми рабочими местами выполняют команды одной задачи; сравнить `git rev-parse HEAD`, результат `devcontainer up` и `doctor`, измерить время. Отдельно проверить отсутствие конфигурации и fork.
- Деплой PR A, health check, опубликованный URL и SHA в карточке; новый commit скрывает старый preview до свежего наблюдения; отказ CI не восстанавливает старый URL.
- Закрыть PR и выполнить cleanup; проверить отсутствие реального ресурса, запись inactive, повтор очистки, ошибку и повтор после восстановления. Повторить с истёкшим TTL и новым SHA.
- Отозвать проектное право и GitHub App binding, убедиться, что карточка и URL больше недоступны. На стороннем preview проверьте независимый ACL. Проверить SQLite и PostgreSQL 14/16 штатными тестами GitHub DB.
- Локальные команды: `php tests/developer_experience_unit.php`, `php tests/github_unit.php`, `python3 -B tests/preview_ci.py`, `php tests/github_db.php` и `php tests/github_db.php --postgres` на подготовленном сервере. Тестовые API fixtures и тестовый teardown не считаются живым подтверждением CI или инфраструктуры.

Справочные спецификации: [GitHub Deployments](https://docs.github.com/en/rest/deployments/deployments), [Deployment statuses](https://docs.github.com/en/rest/deployments/statuses), [VS Code CLI](https://code.visualstudio.com/docs/configure/command-line).


## 2.2.1: рабочее место на одном SHA и повторный запуск

Карточка задачи объединяет подтверждённый PR head, blob devcontainer, check runs и combined commit status, временный deployment, GitHub review с `commit_id` равным head и последнее внутреннее review Workspace с тем же binding/generation/link version/PR/SHA. Исторический внутренний review отмечен отдельно, GitHub review других коммитов подсчитываются отдельно; прежние решения не являются одобрением нового SHA. При отсутствии полной выборки или свежей сверки результат не считается подтверждением готовности. Полученные review — история, а не вычисление branch protection. Worker получает `pull_request_review` и `workflow_run` webhooks после включения соответствующих подписок. Периодическая сверка остаётся обязательной.

TTL отсчитывается от `created_at` deployment по текущей политике, а не от даты последнего посещения. После истечения URL скрывается; новый SHA, закрытие PR и неактуальная сверка также скрывают URL. Cleanup после реального удаления отправляет `inactive` с причиной `ttl_expired`, `pr_closed` или `sha_changed`. Старые или сторонние inactive без известной причины помечаются как неподтверждённая причина.

### Явное включение повторного запуска

Прежняя конфигурация без `workflow_id` остаётся только для чтения. Для конкретного репозитория оператор может добавить числовой ID **выделенного workflow preview**, не произвольное имя/URL, например:

```ini
WORKSPACE_GITHUB_PREVIEWS={"40":{"host":"preview.example.org","ttl_hours":24,"workflow_id":70}}
```

Узнать реальный ID можно в GitHub: `gh api repos/OWNER/REPO/actions/workflows --jq '.workflows[] | [.id,.path]'`. Выбрать выделенный доверенный preview workflow, запускаемый на `pull_request` из того же репозитория. Он не должен выполнять production-публикацию, иметь production-секреты или принимать непроверенный код с привилегиями. В CI используйте точный head SHA и `preview_ci.py start/status`, которые проверяют текущий PR; не подменяйте его merge SHA. Окружение должно защищать доступ самостоятельно.

В GitHub App включить **Actions: read & write**, одобрить изменение разрешений установки, подписать `Workflow run` и `Pull request review`. Для фонового чтения запрашивается токен `actions: read`, только для явного повтора — `actions: write` на один immutable repository ID; остальные выданные права должны оставаться read-only. Веб-процессу для этого действия нужен доступ к RSA-файлу GitHub App вне public (как для проверки release); отдельный сервисный пользователь и закрытые права на файл обязательны. Без write-разрешения повтор будет отклонён GitHub. Обычная синхронизация не использует write token.

После настройки выполнить `php bin/workspace github:sync` и `php bin/workspace github:work 10`. В задаче владелец, менеджер проекта или оператор с подтверждённым MFA может запросить повтор **завершённого** запуска выбранного workflow, если список запусков полон и подтверждены точный SHA, PR, repository, head repository и attempt. Fork, отсутствие однозначной связи PR, устаревшие снимки, незавершённый run, изменённая политика/привязка или отозванные полномочия блокируют запрос. Исполнитель и читатель интеграций видят состояние, но не имеют права запуска. GitHub rerun повторяет существующий workflow, а не создаёт новый произвольный запуск; если run на SHA отсутствует, дождаться штатного CI.

Перед внешним POST приложение сохраняет аудиторскую запись `github.preview.reserve` с repository/run/attempt/SHA; независимо от двойной отправки формы эта попытка не повторяется. Результат аудируется как `github.preview.requested` или `github.preview.unconfirmed`, ставится сверка репозитория. HTTP-успех означает принятие запроса GitHub, не готовность preview. При потере ответа, ошибке после резерва или остановке процесса проверить Actions и аудит; повтор этой попытки из Workspace запрещён даже если GitHub её не принял. Оператор может выполнить явно проверенный ручной rerun на GitHub, после чего дождаться новой сверки с новым attempt. Не удалять аудиторскую запись для обхода защиты.

Обновление 2.2.0 → 2.2.1 не меняет схему 58. Старые снимки совместимы, новые review/Actions появятся после сверки. Дополнительные проверки: `php tests/developer_experience_unit.php`, `php tests/github_db.php` (и `--postgres` на подготовленной среде), `python3 -B tests/preview_ci.py`. Для production подтвердить реальный запуск и очистку на настроенном CI/хостинге, а не только на API-фикстурах.
