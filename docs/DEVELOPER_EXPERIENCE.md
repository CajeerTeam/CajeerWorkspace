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
