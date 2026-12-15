# Design

## Context

- **Как устроено сейчас.**
  - Фронт-контроллер `public/index.php` передаёт `/api/*` в `Application::handle`. Страница — SPA из `public/assets-app/index.html`, навигация по hash (`#dt40`).
  - Рабочие данные лежат во временной сессии `SessionStore`: файлы в `runtime/`, блокировка flock, cookie `customs_session` (HttpOnly, SameSite=Strict, Secure по `secure_cookie`), CSRF в `state.csrfToken` и заголовке `X-CSRF-Token`, срок бездействия `session_ttl` 2 часа.
  - Очистку делает `bin/cleanup.php` по cron Plesk.
- **Хостинг PS.kz XS:** CloudLinux с CageFS, alt-php 8.3 NTS, glibc 2.35, `proc_open` разрешён, FFI-модуль есть, но выключен.
- **Что проверено на сервере.** C-библиотека SDK `libkalkancryptwr-64.so.2.0.12` загружается через FFI в отдельном процессе `/opt/alt/php83/usr/bin/php -n -d extension=ffi -d ffi.enable=1`. Для этого нужны `LD_LIBRARY_PATH` и свой `libpcsclite.so.1` из AlmaLinux 9.
- **Что работает:** `VerifyData` (CMS, цепочка по загруженным через `X509LoadCertificateFromFile` корням, срок), `KC_GetCertFromCMS`, `X509CertificateGetInfo`.
- **Что не работает:** OCSP и подписание. Им нужны корни НУЦ в системном хранилище: библиотека жёстко читает `/etc/ssl/certs/ca-certificates.crt` и `/etc/pki/ca-trust/extracted/openssl/ca-bundle.trust.crt`. Проверку отзыва пользователь решил не делать (см. proposal).

## Goals / Non-Goals

**Goals:**

- Один механизм проверки доступа для всего API. Бизнес-логика деклараций не меняется.
- Проверка ЭЦП только средствами KalkanCrypt, без своей криптографии.
- Хранилища без базы данных, которые можно заменить на БД через интерфейсы.

**Non-Goals:**

- Проверка отзыва (OCSP/CRL).
- Несколько администраторов, роли сверх `user`/`admin`, управление пользователями через интерфейс.
- Серверная переадресация HTML-страниц. Страница входа — состояние SPA, сервер закрывает API.

## Decisions

### 1. Отдельная сессия входа, а не поле во временной сессии

Новая cookie `customs_auth` и хранилище `runtime/auth/sessions/<sha256(token)>.json`, файлы пишутся атомарно под flock, как в `SessionStore`.

Временные сессии (`customs_session`) пересоздаются кнопкой «Начать новую сессию», поэтому вход в них хранить нельзя. В состоянии временной сессии появляется `ownerId` — хеш id сессии входа. `fromToken` сверяет `ownerId` с текущим входом, а `expiresAt` ограничен сроком входа.

Анонимная сессия входа (`authenticated: false`) создаётся при первом `GET /api/auth/me`. Она нужна, чтобы привязать challenge и CSRF до входа. При успешном входе создаётся новая запись с новым токеном, старая удаляется: это и есть замена идентификатора сессии.

*Альтернатива:* PHP-сессии (`session_start`). Отклонена: другой формат и путь хранения, второй механизм очистки, конфликт с текущим CSRF.

### 2. Срок до 23:59:59 по Казахстану

`expiresAt` = конец дня входа в `Asia/Qyzylorda` — этот часовой пояс уже используют `bootstrap.php` и `DeclarationDate`. Продления нет.

Во временной сессии продление `session_ttl` ограничено: `min(now + session_ttl, auth.expiresAt)`. Создание временной сессии берёт тот же минимум.

### 3. Проверка доступа — в `Application::handle`

Первым шагом `handle` пропускает только `/api/auth/*` (их обрабатывает `AuthController`). Для остальных путей `AuthGate` читает `customs_auth` и бросает `ApiError` 401 (`AUTH_REQUIRED`/`AUTH_EXPIRED`). `/api/health` и статика обслуживаются в `public/index.php` раньше `Application`, поэтому они открыты.

Для изменяющих запросов CSRF сверяется дважды: с токеном сессии входа и, как сейчас, с токеном временной сессии.

Ограничение по ролям (403) делается в той же точке через карту «путь → разрешённые роли». Сейчас все рабочие маршруты доступны обеим ролям.

### 4. Проверка ЭЦП в отдельном процессе

`KalkanEdsVerifier` запускает `bin/eds-verify.php` через `proc_open` с массивом аргументов (без shell). JSON `{cms, data}` подаётся в stdin, ответ JSON читается из stdout, тайм-аут 15 с. В окружении процесса `LD_LIBRARY_PATH` указывает на каталог библиотек.

Скрипт:

1. загружает `libpcsclite.so.1` и `libkalkancryptwr-64.so` через FFI;
2. вызывает `KC_Init`;
3. загружает корни НУЦ из `resources/eds/ca/<environment>/`;
4. вызывает `VerifyData` с флагами `KC_SIGN_CMS|KC_IN_BASE64|KC_IN2_BASE64|KC_DETACHED_DATA`;
5. получает сертификат через `KC_GetCertFromCMS` (`KC_OUT_PEM`) и читает поля через `X509CertificateGetInfo`;
6. отвечает `{ok, code, subject:{iin,bin,cn,givenName,org}, eku}`.

Аварийное завершение или тайм-аут дают `EDS_UNAVAILABLE`.

Почему отдельный процесс: в web-PHP FFI выключен (`ffi.enable=false`) и включается только ключом CLI. Падение нативной библиотеки не должно ронять PHP-FPM. Состояние библиотеки (загруженные корни, ключи) не живёт между запросами.

Правила FFI, найденные на стенде:

- указатель на буфер берётся как `FFI::addr($buf[0])`, а не `cast` массива: `cast` берёт байты данных как адрес, это приводит к SIGSEGV;
- буферы `inoutSign` и выходные буферы выделяются с запасом (≥ 64 КБ);
- все буферы `char`/`unsigned char` с завершающим нулём.

*Альтернативы:*
- модуль `kalkancrypt.so` — не грузится из-за glibc 2.38;
- VPS или сервис KalkanCryptGo — лишняя инфраструктура, образ в статусе beta;
- своя проверка ГОСТ на PHP — запрещена требованиями.

### 5. Тестовая реализация верификатора

Интерфейс `EdsVerifier`, реализация `KalkanEdsVerifier` и `FakeEdsVerifier`. `FakeEdsVerifier` лежит в `tests/php/support/` и передаётся только в конструктор `AuthService` в тестах. В `Config` нет параметра, который его включает, поэтому включить его в продуктиве конфигурацией нельзя.

### 6. Разрешённые пользователи

Интерфейс `AllowedUsers::isAllowed(string $bin, string $iin): bool`, реализация `FileAllowedUsers`. Путь задаётся в `auth.allowed_users_file`, по умолчанию `config/allowed_users.txt`. Файл в `.gitignore`, URL `/config/*` уже закрыт. Строки проверяются регуляркой `/^\d{12};\d{12}$/` после `trim`.

### 7. Challenge

`runtime/auth/challenges/<id>.json`: `{authSessionId, data(base64), action:'LOGIN', domain, issuedAt, expiresAt}`. При выдаче нового challenge для той же сессии входа старые удаляются.

Одноразовость — атомарный `rename(<id>.json → <id>.used)`: проигравший параллельный запрос получает «уже использован». Затем проверяются сессия, срок и действие. Файл `.used` удаляется после проверки, остатки убирает cleanup.

### 8. Ограничение попыток

`runtime/auth/throttle/<sha256(key)>.json` со списком времён неудач и `lockedUntil`. Ключи — `ip:<REMOTE_ADDR>` и `login:<нижний регистр логина>`; для ЭЦП ключ логина — `eds:<БИН;ИИН>`, если подпись проверена. Блокировка проверяется до проверки учётных данных. `REMOTE_ADDR` берётся как есть: заголовкам прокси не доверяем.

### 9. Администратор и пример конфигурации

`auth.admin = ['login' => ..., 'password_hash' => ...]`. В `local.example.php` — `admin` и хеш пароля `admin` (подпись в комментарии). `AuthService` знает этот хеш константой и при совпадении пропускает вход только с `REMOTE_ADDR` 127.0.0.1 или ::1. Сравнение логина — `hash_equals`. При неверном логине пароль всё равно проверяется через `password_verify` фиктивным хешем, чтобы время ответа было одинаковым.

### 10. Frontend

- `main.tsx` при старте вызывает `GET /api/auth/me`. Без входа рендерится `LoginPage`, со входом — текущее приложение.
- `api.ts`: ответ 401 с кодом `AUTH_*` переводит приложение на страницу входа. Несохранённый ввод не спасаем: сессия всё равно завершена.
- `LoginPage.tsx`: формы ЭЦП и администратора, переключатель, область ошибки.
- `ncalayer-js-client`: `connect()`, затем `basicsSignCMS(basicsStorageAll, data, basicsCMSParamsDetached, basicsSignerAuthOrg)`. Ошибки подключения и отмены переводятся в сообщения из спецификации. Хранилище — любое (файл PKCS12 и токены): пользователи с ключом на токене тоже входят. HTTP API KAZTOKEN выключен (`allowKmdHttpApi = false`), страница общается только с NCALayer.
- `AppShell`: блок пользователя из `/api/auth/me` и кнопка «Выйти».

### 11. Конфигурация

```php
'auth' => [
  'admin' => ['login' => 'admin', 'password_hash' => '$2y$...'],
  'allowed_users_file' => __DIR__ . '/allowed_users.txt',
  'eds' => [
    'enabled' => true,
    'environment' => 'production',            // production | test: which NUC roots are trusted
    'php_binary' => '/opt/alt/php83/usr/bin/php',
    'php_extension_dir' => '/opt/alt/php83/usr/lib64/php/modules',
    'library_dir' => '/var/www/vhosts/<...>/private/kalkan',
    'timeout' => 15,
  ],
  'throttle' => ['max_failures' => 5, 'window' => 900, 'lock' => 900],
],
```

`Config` проверяет типы. Если `eds.enabled=false`, библиотеки нет или `php_binary` не исполняемый, кнопка ЭЦП отвечает `EDS_UNAVAILABLE`.

## Risks / Trade-offs

- **Нет проверки отзыва.** Отозванный, но не истёкший сертификат юрлица пустит, если пара есть в файле. → Принято пользователем. Смягчение: администратор убирает пару из `allowed_users.txt`. Включить OCSP можно позже, если поддержка PS.kz добавит корни НУЦ в системное хранилище.
- **Нестандартная загрузка через FFI.** → Отдельный процесс, тайм-аут, интеграционный тест в Docker AlmaLinux 9 на тестовых подписях SDK. Версия библиотеки и путь заданы в конфигурации.
- **Хостинг может запретить `proc_open` или FFI.** → `bin/check-platform.php` проверяет обе возможности. При отказе вход по ЭЦП возвращает `EDS_UNAVAILABLE`, вход администратора работает.
- **Время ответа.** Запуск PHP-процесса и загрузка библиотеки занимают около 1 с на вход. → Для формы входа это допустимо.
- **Существующие пользователи теряют анонимные сессии при выкладке.** → Это временные данные со сроком 2 часа, выкладывать вне рабочего времени.
- **Браузерные тесты требуют входа.** → Помощник `tests/support` входит тестовым администратором (loopback), базовый список падений не меняется.
- **Брутфорс с разных IP по одному логину** блокирует администратора на 15 минут. → Допустимо для одного администратора.

## Migration Plan

1. Выложить код. Без `auth.admin` и `allowed_users.txt` вход закрыт полностью — это безопасное состояние по умолчанию.
2. В `private/customs-config.php` добавить `auth.admin` (хеш делается командой `php -r "echo password_hash('...', PASSWORD_DEFAULT);"`) и `auth.eds`.
3. Загрузить в `private/kalkan/` `libkalkancryptwr-64.so.2.0.12` и `libpcsclite.so.1`. Тестовую папку `private/kalkan/kalkan/` с ключами `.p12` удалить.
4. Создать `allowed_users.txt` с парами клиентов.
5. Проверить через задание Plesk `bin/check-platform.php` (FFI, `proc_open`, библиотека), затем войти администратором и по ЭЦП.

Откат: вернуть предыдущий релиз. Сессии входа просто перестанут читаться, данные `runtime/auth/` удалит cleanup или их можно удалить вручную.

## Open Questions

- Текст подсказки под кнопкой ЭЦП и логотип берутся из текущего дизайна. Точная формулировка уточняется при вёрстке и не меняет спецификацию.
