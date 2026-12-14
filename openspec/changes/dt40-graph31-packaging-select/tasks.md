# Tasks

## 1. Данные и реестр

- [x] 1.1 Добавить поле `goods.packageKinds` (список `package|pallet|tara`, подписи «Упаковка», «Поддон», «Тара», плюс значение «Без упаковки») в `resources/registry/fields.v1.json` и привязки графы 31; в блоке `packaging` `graph-editors.im40.v3.json` заменить `partialPlaceCount` и `noPackage` на `packageKinds`. Проверка: `tests/graph-editors.test.mjs` и `tests/catalogs.test.mjs` проходят, `CompactGraphs` отдаёт inputs `packageQuantity`, `packageKinds` (тест в `GraphProjectionTest`).
- [x] 1.2 `GraphDefaults`: после `seedPackages` ставить `packageKinds` по видам строк товара, без строк — `noPackage = true` (статус `profile`); ручной выбор не трогать. Проверка: `Graph31Test` — «A Cartoon Box» даёт `['package']`, пустой товар — `noPackage = true`.
- [x] 1.3 `Draft`: правка `goods.packageKinds` принимает `['none']` или подмножество видов, ставит `noPackage`, удаляет строки снятых видов (при `none` — все строки товара); неизвестное значение — ошибка поля. Проверка: новые тесты в `GraphEditsTest`/`FieldEditorsTest`.
- [x] 1.4 `SessionMigration`: `packageKinds` по строкам; без строк и без `noPackage` — `noPackage = true`. Проверка: тест миграции в `PackageTest`.

## 2. Текст и проверки

- [x] 2.1 `Graph31`: блок 2 — «<места> БЕЗ УПАКОВКИ» при `noPackage`, частично занятые места не выводятся. Проверка: `Graph31Test` («1 БЕЗ УПАКОВКИ», «34 CT-3» при `partialPlaceCount = 1`), `DeclarationPrintTest` с новым текстом.
- [x] 2.2 `ReviewValidator`: блокирующие `PACKAGE_KIND_REQUIRED` («Выберите вид упаковки») и `PACKAGE_KIND_EMPTY` («Добавьте упаковку: нажмите «+» или снимите отметку») у `goods/<id>/packageKinds`. Проверка: тесты в `PackageTest`; XML при `noPackage` — `PackageAvailabilityCode = 0` (существующий тест XML проходит).

## 3. Интерфейс

- [x] 3.1 `Controls.tsx`: компонент `MultiSelect` — поле с метками выбранного, панель с поиском и галочками, «Без упаковки» отделено чертой и исключает остальные; закрытие по клику вне и Escape. Проверка: `npx tsc --noEmit`, браузерный тест 4.1.
- [x] 3.2 `GraphBlocks.tsx` / `ReviewPage.tsx`: блок «Упаковка» — «Количество мест», «Вид упаковки» (`MultiSelect`), разделы только отмеченных видов с серой шапкой «+ Название … N», строки «код + количество + ×»; без подписи «В документе»; перед снятием вида со строками — подтверждение с перечнем строк. Проверка: браузерный тест 4.1, визуально совпадает с макетом `pack5`.
- [x] 3.3 `style.css`: стили списка с галочками и разделов по макету; `npm run build`. Проверка: сборка проходит, скриншот блока при 1440 px.

## 4. Проверка и выпуск

- [x] 4.1 Браузерный тест в `tests/field-editors.browser.mjs`: по умолчанию «Без упаковки» и «1 БЕЗ УПАКОВКИ»; выбор «Упаковка» + «Поддон» открывает два раздела; «+» добавляет строку; отмеченный вид без строк даёт ошибку; снятие вида со строкой спрашивает и удаляет. Обновить `tests/packages.browser.mjs` под новую форму.
- [x] 4.2 Обновить `docs/compact-graphs.md` (блок «Упаковка», поле `packageKinds`, текст блока 2).
- [x] 4.3 Прогнать PHP-тесты, `npm test`, `npx tsc --noEmit`, браузерные тесты (не хуже базовых 13 падений), аудит секретов; слить в `main` через PR по gh-workflow.

## Workflow follow-up

- Перед архивацией этого изменения заархивировать `dt40-graph31-blocks-and-containers`: оно вводит capability `goods-description-blocks`, которую меняет это изменение.
