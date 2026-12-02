## Правила оформления

Стандарты кода смотри в @docs/CODE-STANDERS.md

## Работа с git и GitHub

Все коммиты, пуши, pull request и проверка состояния репозитория `denooq/info` выполняются по скиллу `gh-workflow` (`.claude/skills/gh-workflow/SKILL.md`, копия в `.agents/skills/gh-workflow/SKILL.md`):

- перед коммитом обязательны PHP-тесты, `npm test`, `npx tsc --noEmit` и аудит секретов;
- работа идёт в отдельной ветке и попадает в `main` через PR, созданный `gh pr create`;
- после пуша состояние проверяется через `gh pr checks` / `gh run list`;
- PR сливается только по явной команде пользователя.
