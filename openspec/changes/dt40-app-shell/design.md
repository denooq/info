# Design

## Context

- `main.tsx` хранит `page` (`upload|documents|review|calculation|declaration`), по умолчанию выводит его из `session.phase` (`defaultPage`). Шапка — `<nav>` с пятью подписями.
- Длинные операции: `upload()` (POST `/api/documents` по файлу), `recognize()` (`/api/recognize`, затем опрос `/api/session` каждые 2,5 с, пока `recognitionProgress(session).active`), `next()` (`/api/intake/next`, сопоставление), `enterCalculation()` (`/api/review/complete`). Флаг `busy` уже блокирует кнопки.
- Сводка проверки: `mergeValidation(reviewValidation, calculationValidation)` в `ReviewPage.tsx`; ошибки имеют `graphId` или адрес `scope/entity/key`.
- Согласованный макет — design-decisions (вкладки, цвета, прелоадер).

## Goals / Non-Goals

**Goals:** каркас (меню, экран декларации, вкладки, прелоадер) без изменения backend и логики распознавания.

**Non-Goals:** новое содержимое вкладок (другие изменения), личный кабинет, другие виды деклараций.

## Decisions

### 1. Вкладки — модуль `frontend/tabs.ts` без JSX
`type Tab='documents'|'parties'|'transport'|'goods'|'costs'|'result'`. `tabOfError(error)` относит ошибку к вкладке по `graphId` (таблица графа→вкладка из согласованной раскладки: 2,8,9,14 — parties; 6,15–21,25,26,29,30 — transport; 31–47 и адреса `goods/*` — goods; 11,12,20,22,23,24,54, `cost/*`, `payment/*`, `rates`, ДТС — costs; 44 и `document/*` — documents). `tabStates(session, validation)` возвращает для каждой вкладки `ok|wait|locked`. Модуль тестируется напрямую из `.test.mjs`, как `rates.ts`.

### 2. «Распознано» = фаза
Вкладки кроме «Документы» доступны при `phase ∈ {reviewing, calculation, calculated}`. Цвет вкладки — по блокирующим ошибкам её граф (`severity !== 'warning'`); предупреждения и расхождения документов показываются у поля, но вкладку не красят. Вход в «Расчёт и печать» — по `validation.valid`, как сейчас кнопка «К расчёту». Так «все вкладки зелёные» и «можно считать» означают одно и то же.

### 3. Переход на «Расчёт и печать» запускает расчёт
Клик по вкладке вызывает существующий `enterCalculation()` (`/api/review/complete` считает и ставит фазу `calculated`). При отказе остаёмся на текущей вкладке и показываем ошибку.

### 4. Прелоадер — состояние в `main.tsx`
`overlay: {label, details, startedAt} | null`. Ставится в `upload`, `recognize`, `next`, `enterCalculation`, снимается в `finally` и при окончании распознавания (`recognitionProgress().active === false`). Таймер — `requestAnimationFrame`/интервал 50 мс, вывод `toLocaleString('ru-RU') + ' мс'`. Разметка — `role="status"`, `aria-live="polite"`, `inert` на основном контейнере.

### 5. Существующие страницы внутри вкладок (переходный шаг)
До следующих изменений: «Документы» — `UploadPage` + `DocumentsPage`, «Участники/Перевозка/Товары/Стоимость и платежи» — `ReviewPage` целиком, «Расчёт и печать» — `CalculationPage` + `DeclarationPage`. Это сохраняет работоспособность между изменениями.

### 6. Меню и экран декларации
Состояние `view: 'declarations'|'dt40'` и `menuCollapsed`. Новая сессия по-прежнему создаётся автоматически; экран «Декларация» показывается при первом входе, если фаза `uploading` и документов нет, иначе сразу вкладки.

## Risks / Trade-offs

- Браузерные тесты завязаны на заголовки страниц и кнопки «К документам»/«К расчёту» → обновить навигацию в тестах на клики по вкладкам; сравнивать число падений с `main`.
- `inert` не поддерживается старыми браузерами → дополнительно `pointer-events:none` и `aria-hidden` на подложке.
