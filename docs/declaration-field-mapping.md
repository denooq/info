# Сопоставление полей декларации и mapping.json

Второй шаг пайплайна: AI находит значения полей декларации во всех распознанных документах, backend проверяет каждую цитату, выбирает значение по приоритету документов и публикует результат как `mapping.json`.

## Поток

```
ocr.json --> один запрос к модели (тексты всех документов + список полей)
         --> разбор ответа (битые записи отбрасываются по одной, отметка malformed)
         --> проверка цитат по тексту OCR
         --> привязка полей товаров к строкам инвойса
         --> выбор по приоритету графы
         --> mapping.json --> черновик декларации (вторая страница)
```

- **Целевые поля.** Все поля граф с режимом `extract` или `mixed`, которые извлекаются из документов. Сюда же входят расчётные поля граф, у которых в приоритете указаны документы (например, сумма графы 22). Графы `not_applicable` и `calculated` модели не передаются и получают одноимённый статус. Графа 44 строится отдельно, по одной записи на файл.
- **Модель.** Ключи `mapping_provider` и `field_mapping_model` (по умолчанию `mistral`, `mistral-large-latest`). Режим JSON без JSON Schema, промпт `resources/prompts/field-mapping.v1.txt`. Приоритеты в запрос не передаются, модель возвращает все найденные варианты.
- **Размер.** Если запрос больше `field_mapping_context_bytes`, он делится на группы `declaration`, `parties` и `goods`, и в каждую группу уходят все документы целиком. Если не помещается и так, сопоставление получает `failed` с ошибкой `CONTEXT_TOO_LARGE` и измеренными размерами.

## Проверка цитаты

Вариант принимается, только если:
1. файл (или однозначный код вида) есть среди распознанных документов, иначе `unknown_document`;
2. цитата найдена в тексте указанной страницы, а если её там нет, то в любой странице того же файла (`pageCorrected: true`); иначе `quote_not_found`;
3. значение входит в цитату, иначе `value_not_in_quote`. Числа сравниваются как числа (`33 920,00` = `33920.00`), значения boolean в цитате не ищутся.

Сравнение не учитывает регистр, переносы и количество пробелов, варианты кавычек и тире, разметку таблиц (`|`), заголовков (`#`), а также знаки препинания на концах цитаты.

## Выбор по приоритету

Приоритет графы берётся из `graphs.sources.v2.json`, роли и коды документов из `source-roles.v2.json`. Ранг варианта равен позиции роли его документа в приоритете; если документ в приоритет не входит, ранга нет.

1. Выбирается проверенный вариант с наименьшим рангом, при равенстве с более длинной цитатой, затем первый по порядку.
2. Вариант вне приоритета выбирается, только если вариантов из приоритета нет: причина `outside priority (код)`.
3. Если другой проверенный вариант из документа приоритета даёт иное значение, статус поля `conflict`, а выбор остаётся по рангу. Одним и тем же фактом считаются равные числа и названия, одно из которых содержит другое (`Xilong Machinery Equipment Co.LTD` и `Shandong Xilong Machinery Equipment Co. LTD`).

## Товары

Товары задаются проверенными строками инвойса (код `04021`). Строки «итого», строки из других документов и повторы отклоняются. Поля граф товаров (31–47) создаются отдельно на каждую строку. Вариант со строкой, которой нет в инвойсе, отклоняется как `unknown_line`. Если инвойса нет, поля товаров получают `not_found` с причиной `no_invoice`.

## Графа 44

Одна запись на каждый загруженный файл: код вида с первой страницы и наименование из классификатора. Номер принимается, если цитата номера найдена в этом файле, иначе ставится `н/д` со статусом `default`. Дата принимается, если она корректна (`YYYY-MM-DD`) и её цитата найдена, иначе ставится текущая дата со статусом `default`.

## Статусы поля

| Статус | Значение |
|---|---|
| `found` | выбран проверенный вариант |
| `conflict` | выбран вариант наивысшего приоритета, но документы приоритета расходятся |
| `not_found` | проверенных вариантов нет: `no_candidates`, `all_rejected`, `no_invoice`, `no_goods_lines` |
| `not_applicable` | графа не заполняется в профиле |
| `calculated` | графа заполняется backend (расчёт, справочник, константа) |
| `default` | только графа 44: номер `н/д` или текущая дата |

Если запрос к модели не удался или ответ нельзя разобрать, весь `mapping.json` имеет `status: failed` и безопасную ошибку (`code`, `message`, разрешённые `details`: провайдер, модель, размеры, статус провайдера), а `fields` пуст. Поля при этом не отмечаются как `not_found`.

## Эндпоинт

`GET /api/session/mapping.json`: только с cookie своей сессии. До первого сопоставления отдаётся `status: pending`. В `GET /api/session` попадает только сводка `fieldMapping` (статус, счётчики, провайдер, модель, расход, ошибка), без цитат и текста документов.

## Пример (фрагмент реального результата по комплекту SD20260995)

```json
{
    "version": "field-mapping-v1",
    "status": "completed",
    "error": null,
    "promptVersion": "field-mapping-v1",
    "provider": "mistral",
    "model": "mistral-large-latest",
    "usage": {
        "prompt_tokens": 20496,
        "completion_tokens": 19735
    },
    "requests": [
        {
            "group": "all",
            "bytes": 94599
        }
    ],
    "summary": {
        "calculated": 13,
        "conflict": 6,
        "found": 48,
        "graph44_default": 2,
        "graph44_found": 18,
        "not_applicable": 14,
        "not_found": 44
    },
    "goods": [
        {
            "line": 1,
            "description": "Travel reducer / Бортовой редуктор наземной буровой машины на гусеничном ходу",
            "documentCode": "04021",
            "fileName": "04021-ИНВОЙС.pdf",
            "page": 1,
            "quote": "| 1 | 3222329874 | Travel reducer / Бортовой редуктор наземной буровой машины на гусеничном ходу | 8483405900 | 1 | 10 | ¥ 33 920,00 | ¥ 33 920,00 |",
            "status": "found",
            "reason": null
        }
    ],
    "fields": [
        {
            "graphId": "2",
            "graphTitle": "Отправитель/Экспортер",
            "field": "party.name",
            "label": "Наименование",
            "line": null,
            "entityId": "party-consignor",
            "address": "party/party-consignor/name",
            "priority": [
                {
                    "rank": 1,
                    "label": "товаротранспортный документ",
                    "role": "transport",
                    "codes": [
                        "02011",
                        "02012",
                        "02013",
                        "02014",
                        "02015",
                        "02016",
                        "02017",
                        "02018",
                        "02019",
                        "02020",
                        "02021",
                        "02022",
                        "02024",
                        "02025",
                        "02099"
                    ],
                    "present": true
                },
                {
                    "rank": 2,
                    "label": "инвойс",
                    "role": "invoice",
                    "codes": [
                        "04021"
                    ],
                    "present": true
                },
                {
                    "rank": 3,
                    "label": "контракт",
                    "role": "contract",
                    "codes": [
                        "03011",
                        "03012"
                    ],
                    "present": true
                }
            ],
            "candidates": [
                {
                    "value": "Shandong Xilong Machinery Equipment Co. LTD",
                    "normalized": null,
                    "documentCode": "02016",
                    "fileName": "02016-СМР.pdf",
                    "page": 1,
                    "quote": "Наименование 名称 Shandong Xilong Machinery\nEquipment Co. LTD",
                    "verified": true,
                    "rejectReason": null,
                    "pageCorrected": false,
                    "rank": 1
                },
                {
                    "value": "Xilong Machinery Equipment Co.LTD",
                    "normalized": null,
                    "documentCode": "04021",
                    "fileName": "04021-ИНВОЙС.pdf",
                    "page": 1,
                    "quote": "From:Xilong Machinery Equipment Co.LTD",
                    "verified": true,
                    "rejectReason": null,
                    "pageCorrected": false,
                    "rank": 2
                }
            ],
            "selected": {
                "candidate": 0,
                "value": "Shandong Xilong Machinery Equipment Co. LTD",
                "normalized": null,
                "documentCode": "02016",
                "fileName": "02016-СМР.pdf",
                "page": 1,
                "quote": "Наименование 名称 Shandong Xilong Machinery\nEquipment Co. LTD",
                "rank": 1,
                "reason": "priority 1 (transport)"
            },
            "status": "found",
            "reason": null
        }
    ],
    "documentRecords": [
        {
            "documentId": "doc-04131",
            "fileName": "04131-УПАКОВОЧНЫЙ.pdf",
            "code": "04131",
            "name": "Отгрузочный (упаковочный) лист",
            "number": {
                "value": "н/д",
                "status": "default",
                "quote": null,
                "page": null,
                "reason": "not_found"
            },
            "date": {
                "value": "2026-10-22",
                "status": "found",
                "quote": "Date: 2026.10.22",
                "page": 1,
                "reason": null
            }
        }
    ],
    "unmatched": [],
    "malformed": []
}
```

Проверить результат против эталона: `php bin/compare-mapping.php mapping.json reference/source-documents/example3-sd20260995/expected.json`.
