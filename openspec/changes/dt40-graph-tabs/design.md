# Design

## Context

- `ReviewPage.tsx` рисует все графы из `registry.graphs` через `graph(g)` → `GraphCard` (fieldset с legend «Графа N» и заголовком) + редактор: `controls(item)` (поля `FieldRow` по `item.inputs`), `GraphTextEditor` (textarea для `text/code-text/signature`), `GraphRateEditor` (23), особые случаи для 6, 15/17, 22, 31, 33, 41, 47, B.
- Товарные графы фильтруются по `activeGoods` (выпадающий список товара). `CalculationInputs.tsx` — блок параметров расчёта (поля товара, расходы `cost`, `paymentFactsAvailable`, уплаты `payment`), `DtsQuestionnaire` — опросник.
- Источники: `FieldRow` — `candidates` по адресу + `fieldStates[address].evidenceIds`; `GraphTextEditor` — `item.choices` и `item.evidenceIds`; документ и страница — `session.evidence[id]` (`documentName`, `page`, `quote`). Выбор варианта: `onChange({fieldId, entityId, candidateId})` или `{fieldId:'graph.text', graphId, entityId, value, candidateId}`.
- `SourcePopover` открывается на hover/focus.
- Ошибки с адресами и `graphId`; `focusReviewIssue` прокручивает к полю.

## Goals / Non-Goals

**Goals:** согласованный вид и раскладка без изменения backend, данных и пайплайна; сохранить `id="graph-N"`, `data-address` и `domId`, на которые опираются фокус ошибок и тесты.

**Non-Goals:** разбивка граф 2/8/14 на отдельные поля (наименование, БИН, адрес); изменение приоритета документов; удаление старых backend-полей.

## Decisions

### 1. Раскладка — таблица в `frontend/tabs.ts`
`TAB_GRAPHS` (из `dt40-app-shell`) задаёт блоки вкладки: `{tab, blocks:[{title, graphs:[…]}]}`. `ReviewPage` получает проп `tab` и рисует только блоки этой вкладки, переиспользуя `graph(g, goods?)`. Особые блоки — компоненты: `GoodsBlocks`, `CostsTable`, `PaymentsBlock`, `DtsQuestionnaire`.

### 2. Строка графы — новый `GraphCard`
`<section id="graph-N" class="graph-row">` с `<div class="graph-label">` («Графа N» + заголовок `id="graph-title-N"`) и `<div class="graph-value">`. CSS grid `260px 1fr`. Legend и рамки карточек убираются. Для товарных граф `id` получает суффикс товара начиная со второго товара (`graph-31` у первого, `graph-31-goods-2` у второго), чтобы `#graph-N` в тестах и фокусе указывал на первый товар.

### 3. Textarea с автовысотой
Правило выбора элемента, одно для всех вкладок:
- дата → `input type=date`;
- поле со справочником (`registry.catalogs.fieldCatalogs`) или с фиксированным списком значений (enum, да/нет) → выпадающий список (`select` или `SearchSelect`, см. §5);
- всё остальное (`text`, `string`, `decimal`, `integer`, код без справочника) → `<textarea rows=1>` с автовысотой (`scrollHeight`) и `resize:none`.

`GraphTextEditor` уже textarea — добавить автовысоту. В textarea полей `FieldRow` `Enter` без Shift завершает ввод (blur), чтобы однострочные значения вели себя как прежде.

### 4. `SourceButton` вместо кнопок-вариантов
Общий компонент: синяя круглая кнопка (SVG-стрелка) абсолютно внутри поля; клик открывает панель под строкой графы (позиция — относительно `.graph-row`, ширина строки). Строки панели: варианты (`choices` / валидные `candidates`) с `documentName · стр. N` и значением; текущий — «В поле», остальные — «Изменить» → тот же `onChange` с `candidateId`. Закрытие: крестик, `mousedown` вне панели, Esc. Показ кнопки — когда у поля есть evidence или ≥1 вариант. Оранжевая рамка — при статусе `conflict` или `needsReview`. `SourcePopover` остаётся для «Ставка и единицы ТН ВЭД», но открывается только по клику.

### 5. Комбобокс с поиском
`SearchSelect` для полей с каталогом (`registry.catalogs.fieldCatalogs`) вместо `input+datalist`: поле ввода с фильтром по коду и названию, список, клавиши ↑↓/Enter/Esc. Для графы 29 (текстовая графа) — те же подсказки из `customsOffices`, выбор пишет текст «код · название» через `graph.text`.

### 6. Графы 9 и 14
Выбор «Совпадает с получателем (графа 8)» / «Другое лицо» опирается на существующее повторение граф (`CompactGraphs::MIRRORS`): пока у графы нет своего текста, она повторяет графу 8. «Совпадает» = графа без своего текста (если текст был, запрос `{graphId, mirror:true}` удаляет его через `GraphEdits::mirror`); «Другое лицо» = показ текстового редактора, сохранённый текст отвязывает графу. Поле `sameAsRole` напрямую не меняется: бэкенд требует правки полей графы через её текст (`GRAPH_EDIT_REQUIRED`).

### 7. Товары блоками
`GoodsBlocks` перебирает `session.draft.goods`, для каждого рисует шапку и графы `31…43` через `graph(g, goods)`; `controls()` и `GraphTextEditor` получают товар явно вместо `activeGoods`. Добавление — `entity({scope:'goods',action:'add'})`, удаление — `confirm()` + `entity({scope:'goods',action:'remove',id})`. Поля товара из `CalculationInputs` (подтверждение ставки, акциз, статистика) — в конце блока товара. Привязка мест (`goods.packageIds`) — в блоке товара; в «Перевозке» графа 6 — количество мест и группы.

### 8. «Стоимость и платежи»
Таблица расходов — строки `cost` с полями вид, начисление/вычет, сумма, валюта, уже в цене, распределение (`FieldRow` в ячейках, компактный режим без подписи); при `allocationBasis=manual` — `AllocationEditor` под строкой. Уплата — `paymentFactsAvailable` и таблица `payment` (вид, сумма, номер, дата). Общая сумма по счёту — `declaration.invoiceTotal`, только чтение.

### 9. Ошибки и переходы
`focusReviewIssue` перед прокруткой переключает вкладку по `tabOfError` (событие `customs-open-tab`). Внизу вкладки — «← предыдущая» / «Далее: следующая →».

## Risks / Trade-offs

- Замена `input` на `textarea` ломает селекторы `#graph-42 input` в браузерных тестах → тесты переписываются; часть уже падает на `main`.
- Перенос `activeGoods` на явный товар затрагивает фильтр `controls()` → покрыть браузерным тестом с двумя товарами.
- Подтверждение удаления через `confirm()` — нативный диалог; в тестах — `page.on('dialog')`.
