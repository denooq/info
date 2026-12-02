---
name: gh-workflow
description: Коммиты, ветки, pull request и контроль состояния репозитория denooq/info через git и авторизованный gh CLI. Используй для любого коммита, пуша, создания или проверки PR, просмотра CI и сверки локальной копии с GitHub. Также когда пользователь говорит "закоммить", "запушь", "создай PR", "проверь репозиторий", "что с CI".
---

# Работа с git и gh в проекте info

Репозиторий: `denooq/info` (GitHub, ветка по умолчанию `main`). На машине установлен и авторизован `gh` (HTTPS, scopes `repo`, `workflow`).

## 1. Проверка доступа и состояния (контроль)

Выполняй перед первой операцией с удалённым репозиторием в сессии и после пуша:

```bash
gh auth status                       # аккаунт и scopes
git remote -v                        # origin -> https://github.com/denooq/info.git
gh repo view denooq/info --json nameWithOwner,viewerPermission,defaultBranchRef
git fetch origin && git status -sb   # расхождение ahead/behind с origin
gh pr list -R denooq/info            # открытые PR
gh run list -R denooq/info --limit 5 # последние запуски CI
```

Если `gh auth status` не проходит — остановись и попроси пользователя выполнить `gh auth login`. Токены не выводи и не запрашивай.

## 2. Проверки перед коммитом

Все обязательны; коммит с падающими проверками не делается. Если проверку нельзя запустить — явно сообщи об этом пользователю.

```bash
# PHP-тесты: системного php может не быть, используй локальный бинарник
.local-tools/php/php.exe tests/php/run.php --isolated   # или: composer test
npm test                                                # node --test
npx tsc --noEmit                                        # типы фронтенда
```

Аудит секретов (локальный скрипт, не в git; запускай, если файл есть):

```bash
py -3 .local-tools/audit-commit.py   # на Windows; иначе python3. secret_findings должен быть пустым
```

Никогда не добавляй в коммит: `.env*`, `config/local.php`, `sesssion.json`, `runtime/`, ключи API (`mstrl_…`, `sk-…`), приватные ключи.

## 3. Ветка и коммит

1. Не коммить напрямую в `main`. Создай ветку: `git switch -c <type>/<короткое-имя>` (например `fix/mapper-partial-candidates`).
2. Добавляй файлы явно по путям (`git add path/a path/b`), не `git add -A`. Перед этим посмотри `git status` и `git diff`.
3. Разделяй несвязанные изменения на отдельные коммиты (например, правила/инфраструктура отдельно от продуктового кода).
4. Сообщение коммита — Conventional Commits на английском, как в истории проекта:
   - `fix: …`, `feat: …`, `docs: …`, `test: …`, `refactor: …`, `chore: …`
   - заголовок ≤ 72 символов, в повелительном наклонении;
   - тело (по желанию) объясняет «почему», а не перечисляет файлы.
5. Коммиты агента заканчиваются трейлером соавтора, который задаёт среда выполнения (например `Co-Authored-By: …`).
6. Не используй `--no-verify`, `--amend` уже запушенных коммитов, `push --force` в `main`.

Многострочное сообщение передавай через heredoc:

```bash
git commit -F - <<'EOF'
fix: keep verified values when sibling candidates are malformed

Explain why here.

Co-Authored-By: ...
EOF
```

## 4. Пуш и pull request

```bash
git push -u origin HEAD
gh pr create -R denooq/info --base main --fill   # или --title/--body-file
gh pr view --web=false                            # убедиться, что PR создан
```

Описание PR: что изменено, зачем, какие проверки запущены и с каким результатом, что не проверено. В конце — строка атрибуции, которую задаёт среда выполнения.

## 5. Контроль после пуша

```bash
gh pr checks            # статус проверок PR
gh run list --branch <ветка> --limit 5
gh run view <id> --log-failed   # при падении CI
```

- Если workflow в `.github/workflows` нет, `gh pr checks` вернёт пустой результат — сообщи, что CI не настроен и опора только на локальные проверки из шага 2.
- Падение CI: прочитай лог, исправь причину новым коммитом в ту же ветку, запушь, проверь снова.
- Сверь, что удалённая ветка указывает на локальный HEAD: `git rev-parse HEAD` и `git ls-remote origin <ветка>`.

## 6. Слияние

PR сливает только пользователь или агент по прямой команде пользователя в текущем разговоре:

```bash
gh pr merge <номер> --squash --delete-branch   # только по явной просьбе
git switch main && git pull --ff-only
```

## 7. Отчёт пользователю

После операции кратко сообщи: ветку, хеши коммитов, ссылку на PR, результаты проверок (с числами), состояние CI и что осталось непроверенным.
