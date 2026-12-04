# Proposal

## Why

На странице расчёта 54 поля, и почти половина из них не влияет на сумму платежей:
- 29 вопросов ДТС-1: метод 1, взаимосвязь, ограничения, роялти, место ввоза, документы-основания, 17 вопросов «…применимость» у расходов;
- служебные поля товара.

Формула их не читает, а проверка расчёта требует ответа на каждое. Пользователь щёлкает около 30 выпадающих списков, прежде чем получит расчёт. Пользователь решил удалить эти поля, а не прятать их: вернуть их можно, когда понадобятся ДТС и XML.

Кроме того, кнопки вариантов на форме проверки подписаны видом документа (часто это длинное справочное название), а нужен сам текст из документа.

## What Changes

- **BREAKING. Удаление полей, не влияющих на расчёт.** Поля удаляются из реестра, черновика, проверок, правил метода 1, PDF/XML-профилей, фикстур и тестов:
  - вопросы ДТС-1: `relatedParties`, `relationshipAffectedPrice`, `relationshipEvidence`, `useRestrictions`, `restrictionsCompatible`, `valueConditions`, `conditionsQuantifiable`, `royaltyContract`, `royaltyFees`, `subsequentProceeds`, `methodOneConfirmed`, `valuationPlace`, `valuationDocumentIds`;
  - 17 вопросов `<вид расхода>Applicable`. Строка расхода сама означает, что компонент применим;
  - поля товара `rateBasis`, `ratesDate`, `paymentFeature`, `statisticalBasisConfirmed`, `ntinCode`.
- **Что остаётся:**
  - ставки и формулы пошлины, НДС и акциза (`exciseApplicable`);
  - добавления и вычеты статистической стоимости;
  - тарифная проверка (`tariffFromCatalogue`, `tariffConfirmed`);
  - строки расходов, курсы и фактическая уплата;
  - `specificationsApplicable` и `referenceApplicable`: это графы 4 и 7 формы проверки.
- **Старые сессии** очищаются от удалённых ключей при загрузке.
- **Кнопки вариантов.**
  - На кнопке полный текст варианта из документа.
  - При наведении — только имена файлов, из которых этот текст распознан.
  - В поле по-прежнему стоит наиболее подходящий вариант; при одном значении кнопок нет.
  - Справочные названия видов документов на кнопках не показываются.

## Capabilities

### New Capabilities
- `declaration-calculation`: какие данные запрашиваются и проверяются для расчёта платежей.

### Modified Capabilities
- `declaration-review`: подпись и подсказка кнопок вариантов. Требование вводится незаархивированным изменением `review-form-autofill-polish`.

## Impact

- Реестр: `resources/registry/fields.v1.json` (поля, `matrixCoverage`, `dtsMatrixCoverage`), `rules.v1.json` (правила метода 1).
- Бэкенд:
  - домен: `Validator`, `TariffDefaults`, `StatutoryRules`, `DeclarationDate`, `Entities`, `GraphCodecs`, `CandidateMerger`, `SessionMigration`;
  - экспорт: `Export/XmlProfiles`, `Export/PdfDeclaration`.
- Фронтенд: `CalculationPage`, `FieldRow`, `GraphTextEditor`, удаляется `sourceLabels.ts`.
- Тесты и фикстуры, где заданы удалённые поля.
- Экспорт выключен, поэтому изменение XML-профиля на работу пользователя не влияет.
