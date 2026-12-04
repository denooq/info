# Tasks

## 1. Реестр и правила

- [x] 1.1 Удалить из `resources/registry/fields.v1.json` поля ДТС-1 (`relatedParties`, `relationshipAffectedPrice`, `relationshipEvidence`, `useRestrictions`, `restrictionsCompatible`, `valueConditions`, `conditionsQuantifiable`, `royaltyContract`, `royaltyFees`, `subsequentProceeds`, `methodOneConfirmed`, `valuationPlace`, `valuationDocumentIds`), все `declaration.*Applicable` с `costKind`, а также `goods.rateBasis`, `goods.ratesDate`, `goods.paymentFeature`, `goods.statisticalBasisConfirmed`, `goods.ntinCode`. Убрать ссылки на них из `matrixCoverage`/`dtsMatrixCoverage`. Проверка: `tests/registry.test.mjs` и PHP-тест реестра проходят.
- [x] 1.2 Удалить правила метода 1 (`applicability.conditions`) из `rules.v1.json` и их обработку в `Validator`. Проверка: `ValidationTest`.

## 2. Бэкенд

- [x] 2.1 `Validator`: убрать `COST_APPLICABILITY`, `COST_REQUIRED` и проверку ссылок `valuationDocumentIds`. Проверка: тест «строка фрахта без вопроса применимости рассчитывается».
- [x] 2.2 Убрать удалённые поля из `TariffDefaults`, `StatutoryRules`, `DeclarationDate`, `CandidateMerger`, `Entities`, `GraphCodecs`. Проверка: `TariffTest`, `StatutoryRulesTest`, `GraphValidationTest`.
- [x] 2.3 `XmlProfiles`/`PdfDeclaration`: убрать удалённые поля, дату ставок брать из `calculationDate`. Проверка: `XmlTest`, `SnapshotTest`, `ReferenceExportTest`.
- [x] 2.4 `SessionMigration`: вычищать удалённые ключи из черновика и `fieldStates`. Проверка: тест «сессия с `methodOneConfirmed=false` и `valuationPlace` открывается и рассчитывается».

## 3. Фронтенд

- [x] 3.1 `FieldRow`/`GraphTextEditor`: кнопка варианта показывает полный текст, подсказка — только имена файлов. Удалить `sourceLabels.ts` и `tests/source-labels.test.mjs`. Проверка: `compact-review.browser.mjs` (текст кнопок и подсказка с именем файла).
- [x] 3.2 Убрать с `CalculationPage`/`FieldRow` обращения к удалённым полям (`valuationDocumentIds`). Проверка: `npx tsc --noEmit`, на странице расчёта нет блока вопросов ДТС-1.

## 4. Тесты, фикстуры, документация

- [x] 4.1 Обновить фикстуры (`tests/support/*.php`, `tests/fixtures/*.json`) и тесты, где заданы удалённые поля. Проверка: `.local-tools/php/php.exe tests/php/run.php --isolated` и `npm test` проходят.
- [x] 4.2 Обновить `docs/field-registry.md` и `docs/review-and-calculation.md`: какие поля запрашивает расчёт.
- [x] 4.3 Пересобрать `public/assets-app`, прогнать браузерные тесты `compact-review`, `tariff`, `validation`. Проверка: проходят (кроме заранее сломанного `exchange-rates`).

## Workflow follow-up

- Довести до `main` через PR по `gh-workflow` и слить по команде пользователя (дана).
- При архивации `review-form-autofill-polish` удалить из его спецификации требование «Плашка варианта подписана документом»: его заменяет требование этого изменения.
