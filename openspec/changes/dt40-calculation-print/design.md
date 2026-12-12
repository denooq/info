# Design

## Context

- `CalculationPage.tsx` — текстовые блоки (нормативные ставки, `RateLine`, товары, расходы, итоги), автопересчёт устаревшего расчёта, кнопки «Изменить данные» / «Далее: декларация».
- `DeclarationPage.tsx` — ссылка `/api/print/declaration?v=…` на скачивание, предпросмотр в iframe; доступна при актуальном и согласованном расчёте.
- `Calculator` отдаёт `totals` (в т.ч. `accruedTotal`, `fee`, `duty`, `vat`), `actualPaid` (уплачено по коду) и `graphB`.
- `DeclarationPrint::model()` строит `graphB` из `goods[*].payments` (начисления), `total` — их сумма.
- `draft.payments`: `code`, `amount`, `documentNumber`, `date`, `source`; `declaration.paymentFactsAvailable`.

## Goals / Non-Goals

**Goals:** одна вкладка с плашкой и PDF сверху; сверка уплаты; один источник графы B.

**Non-Goals:** изменение XML (уже из платёжек); изменение формул расчёта; БИН плательщика в графе B (нет поля).

## Decisions

### 1. Вкладка из `CalculationPage`
Удаляются кнопки навигации; добавляются плашка «Всего начислено к уплате» (`totals.accruedTotal`, иначе сумма `fee+duty+vat`) с `<a class="primary" download>Скачать PDF</a>` той же ссылки, что в `DeclarationPage`, и нижний блок печатной формы (миниатюра — стилизованный прямоугольник, «Предпросмотр» открывает ссылку в новой вкладке). Ссылка доступна при актуальном расчёте; при неактуальном — автопересчёт как сейчас.

### 2. Сверка уплаты — на клиенте
Строки по кодам `1010/2010/5060`: начислено — `totals.fee/duty/vat`, уплачено — `actualPaid[code] ?? 0`. Недоплата = начислено − уплачено > 0. При `paymentFactsAvailable !== true` — текст «Уплата не заявлена».

### 3. Графа B из платёжек
`DeclarationPrint`: `graphB` = строки `draft.payments` при `paymentFactsAvailable === true` — `code`, `amount` (2 знака), `'398'`, `date` (ДД.ММ.ГГГГ), `documentNumber`; `graphB()` печатает колонки «Вид | Сумма | Валюта | Дата | Документ». `total` — по-прежнему сумма начислений (строка «Общая сумма, подлежащая уплате»).

## Risks / Trade-offs

- Тесты `declaration.browser.mjs` и печати ожидают отдельную страницу «Декларация» и графу B из начислений → обновить.
