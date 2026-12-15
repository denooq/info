# Tasks

## 1. Сессия входа, администратор и проверка доступа (backend)

- [x] 1.1 `Config`: секция `auth` (`admin`, `allowed_users_file`, `eds.*`, `throttle.*`) с проверкой типов и значениями по умолчанию; `config/local.example.php` с администратором `admin` / хешем пароля `admin` и комментариями; `config/allowed_users.txt` в `.gitignore`. Проверка: тест `AuthConfigTest` (неверные типы дают `CONFIG_INVALID`, без `auth.admin` администратор не настроен).
- [x] 1.2 `src/Auth/AuthSessionStore`: анонимная и вошедшая сессия входа в `runtime/auth/sessions/` (атомарная запись, flock), `expiresAt` = 23:59:59 дня входа по `Asia/Qyzylorda`, новый токен при входе, удаление. Проверка: `AuthSessionTest` — срок до полуночи с подменённым временем, старый токен после входа не принимается.
- [x] 1.3 `src/Auth/LoginThrottle`: неудачи по ключам `ip:` и `login:`, 5 за 15 минут → блокировка на 15 минут, успех не считается. Проверка: `LoginThrottleTest` (шестая попытка блокируется при верном пароле, через 15 минут проходит).
- [x] 1.4 `src/Auth/AuthService::loginAdmin`: `hash_equals` логина, `password_verify` (фиктивный хеш при неизвестном логине), хеш из примера — только с loopback, одно сообщение «Неверный логин или пароль». Проверка: `AdminLoginTest` по сценариям спеки `user-auth` «Administrator login» и «Example credentials are local only».
- [x] 1.5 `Application`: маршруты `GET /api/auth/me`, `POST /api/auth/login`, `POST /api/auth/logout`; `AuthGate` перед остальными маршрутами (401 `AUTH_REQUIRED`/`AUTH_EXPIRED`, CSRF сессии входа для изменяющих запросов, карта ролей для 403); cookie `customs_auth` (HttpOnly, SameSite=Strict, Secure). Проверка: `AuthGateTest` — `/api/session` без входа даёт 401 и не создаёт сессию, `/api/auth/me` отвечает без входа, изменяющий запрос без CSRF даёт 403.
- [x] 1.6 `SessionStore`: `ownerId` временной сессии, отказ чужой сессии как отсутствующей, `expiresAt` и продление не позже срока входа; выход удаляет все временные сессии владельца. Проверка: `SessionOwnerTest` (чужая сессия → `SESSION_REQUIRED`, сессия в 23:00 истекает в 23:59:59, после logout каталоги удалены); существующий `SessionTest` проходит.
- [x] 1.7 `bin/cleanup.php` и `SessionStore::cleanupExpired`: удалять просроченные сессии входа, challenge, устаревшие счётчики и временные сессии без действующего владельца. Проверка: `CleanupTest` дополнен сценарием «после полуночи».
- [x] 1.8 Документация: новый `docs/auth.md` (вход администратора, срок, API, конфигурация, генерация хеша пароля); `docs/sessions-and-uploads.md` — анонимный `POST /api/session` больше не работает. Проверка: команда генерации хеша из документа выполняется локально.

## 2. Страница входа и выход (frontend)

- [x] 2.1 `api.ts` и `main.tsx`: `GET /api/auth/me` при старте; без входа — `LoginPage`; ответ 401 `AUTH_*` из любого запроса переводит на страницу входа; CSRF сессии входа в заголовке изменяющих запросов. Проверка: `npx tsc --noEmit`; браузерный тест 2.4.
- [x] 2.2 `LoginPage.tsx` и `style.css`: логотип, «Вход в систему», «Войти с помощью ЭЦП», подсказка про ЭЦП юрлица, переключатель «Для администратора», форма логин/пароль с показать/скрыть, область ошибки; без перезагрузки. Проверка: скриншот при 1440 px совпадает с текущим дизайном; браузерный тест 2.4.
- [x] 2.3 `AppShell.tsx`: вместо «Пользователь / Личный кабинет» — ФИО и организация (или логин и «Администратор») и кнопка «Выйти» → `POST /api/auth/logout` → страница входа. Проверка: браузерный тест 2.4.
- [x] 2.4 Браузерный тест `tests/auth.browser.mjs`: без входа видна страница входа; переключатель форм; неверный пароль — сообщение; вход тестовым администратором открывает декларации; «Выйти» возвращает на вход. Помощник входа в `tests/support/` для остальных браузерных тестов; прогон всех браузерных тестов не хуже базовых 13 падений.
- [x] 2.5 `tests/http-smoke.mjs`: входит администратором перед проверками сессий; проверяет 401 без входа. Проверка: `node tests/http-smoke.mjs` при запущенном PHP-сервере.

## 3. Вход по ЭЦП: challenge, проверка, разрешённые пары (backend)

- [x] 3.1 `src/Auth/FileAllowedUsers` (интерфейс `AllowedUsers`): чтение файла при каждом вызове, строки `^\d{12};\d{12}$` после trim, пустые и неверные пропускаются, нет файла — никто не разрешён. Проверка: `AllowedUsersTest` по сценариям спеки `eds-login` «Allowed users file».
- [x] 3.2 `src/Auth/ChallengeStore`: выдача (32 байта, id, LOGIN, домен, 120 с), отмена прежнего, атомарное потребление через `rename`, проверка сессии и срока. Проверка: `ChallengeTest` — просрочен, повтор, чужая сессия, два параллельных потребления дают один успех.
- [x] 3.3 `EdsVerifier` и `FakeEdsVerifier` (`tests/php/support/`); `AuthService::loginEds`: challenge → проверка → юрлицо (EKU `1.2.398.3.3.4.1.2`, есть ИИН и БИН) → пара в файле → сессия входа с ИИН/БИН/ФИО/организацией из сертификата; поля клиента игнорируются; сообщения из спеки; неудачи считаются в `LoginThrottle`. Проверка: `EdsLoginTest` по всем сценариям `eds-login` с поддельным верификатором.
- [x] 3.4 Маршруты `POST /api/auth/eds/challenge` и `POST /api/auth/eds/login`, ответ `EDS_UNAVAILABLE` при выключенной или недоступной проверке. Проверка: `AuthGateTest` дополнен — оба маршрута доступны без входа, требуют CSRF.

## 4. KalkanCrypt через FFI

- [x] 4.1 `resources/eds/ca/production/` (`root_gost_2022.pem`, `nca_gost_2022.pem`) и `resources/eds/ca/test/` (`root_test_gost_2022.pem`, `nca_gost2022_test.pem`) из SDK с SHA-256 в README каталога. Проверка: `openssl x509 -noout -subject` читает каждый файл.
- [x] 4.2 `bin/eds-verify.php`: FFI-загрузка `libpcsclite.so.1` и `libkalkancryptwr-64.so`, `KC_Init`, загрузка корней выбранного окружения, `VerifyData` (detached, Base64), `KC_GetCertFromCMS`, `X509CertificateGetInfo` (ИИН, БИН, CN, G, O, EKU), JSON в stdout, коды ошибок без текста библиотеки наружу; указатели через `FFI::addr($buf[0])`, буферы ≥ 64 КБ. Проверка: задача 4.4.
- [x] 4.3 `src/Auth/KalkanEdsVerifier`: `proc_open` массивом аргументов (`-n -d extension_dir=… -d extension=ffi -d ffi.enable=1`), `LD_LIBRARY_PATH`, stdin JSON, тайм-аут, аварийное завершение → `EDS_UNAVAILABLE`, техническая причина в `error_log`. Проверка: `KalkanVerifierTest` с поддельным бинарником (падение, тайм-аут, мусор в stdout дают `EDS_UNAVAILABLE`).
- [x] 4.4 Интеграционный тест в Docker: `tests/eds/Dockerfile` (AlmaLinux 9, PHP 8.3 remi, php-ffi, libtool-ltdl) и `tests/eds/run.sh`; на тестовых ключах SDK подписать challenge в контейнере, проверить через `bin/eds-verify.php`: верная подпись → ИИН/БИН; чужие данные → отказ; физлицо → EKU без `…4.1.2`; истёкшая подпись из SDK → отказ по сроку. Библиотеки и ключи берутся из локальной распаковки SDK (путь параметром), в git не попадают. Проверка: `tests/eds/run.sh <путь к SDK>` завершается кодом 0.
- [x] 4.5 `bin/check-platform.php`: наличие `proc_open`, FFI в отдельном процессе, загрузка библиотеки из `auth.eds.library_dir` (только `KC_Init`). Проверка: локальный запуск в контейнере 4.4 печатает все пункты OK.

## 5. Вход по ЭЦП в браузере

- [x] 5.1 Зависимость `ncalayer-js-client` в `package.json`; CSP в `public/index.php`: `connect-src 'self' wss://127.0.0.1:13579`. Проверка: `npm install`, `npm run build`; заголовок CSP в ответе локального сервера содержит `wss://127.0.0.1:13579`.
- [x] 5.2 `LoginPage`: «Войти с помощью ЭЦП» → challenge → `NCALayerClient.connect()` → `basicsSignCMS(basicsStorageAll (файл и токены), data, basicsCMSParamsDetached, basicsSignerAuthOrg)` → `POST /api/auth/eds/login`; сообщения для «NCALayer не запущен», «отменено», ответов сервера. Проверка: браузерный тест с подменой `NCALayerClient` (успех, отмена, нет подключения, «нет доступа»).
- [x] 5.3 Документация: `docs/auth.md` — раздел ЭЦП (формат `allowed_users.txt`, окружения корней, отсутствие проверки отзыва); `docs/ps-kz-xs.md` — загрузка библиотек в `private/kalkan/`, параметры `auth.eds`, проверка через задание Plesk. Проверка: шаги документа совпадают с Migration Plan в design.md.

## 6. Проверка и выпуск

- [ ] 6.1 Прогнать PHP-тесты, `npm test`, `npx tsc --noEmit`, браузерные тесты (не хуже базовых 13 падений), интеграционный тест 4.4, аудит секретов; убедиться, что в коммите нет `.p12`, `.so`, `allowed_users.txt`, `local.php`.
- [ ] 6.2 PR в `main` по gh-workflow; слияние по команде пользователя.
- [ ] 6.3 Вместе с пользователем на PS.kz: загрузить библиотеки, настроить `auth` в закрытой конфигурации, создать `allowed_users.txt`, удалить тестовую папку `private/kalkan/kalkan/`, войти администратором и по реальной ЭЦП юрлица.

## Workflow follow-up

- После выкладки и проверки на PS.kz заархивировать изменение (`/opsx:archive`).
