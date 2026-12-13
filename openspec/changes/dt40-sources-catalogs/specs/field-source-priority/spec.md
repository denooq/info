# Spec Delta

## Purpose

Определяет, из какого документа берётся значение каждой графы ДТ40, когда одно и то же сведение найдено в нескольких загруженных документах.

## ADDED Requirements

### Requirement: Priority by document codes
Приоритет источников графы SHALL задаваться упорядоченным списком кодов видов документов (классификатор Решения № 378) по описанию `reference/source-documents/ДТ40/описание полей.txt`. Коды одного уровня, перечисленные в описании подряд, ранжируются в порядке перечисления.

#### Scenario: CMR outranks AWB in graph 35
- **WHEN** вес брутто найден в CMR (02015) и в авианакладной (02017)
- **THEN** выбирается значение из 02015

#### Scenario: Transport document outranks packing list in graph 35
- **WHEN** вес брутто найден в накладной 02017 и в упаковочном листе 04131
- **THEN** выбирается значение накладной

### Requirement: Documented priorities per graph
Система SHALL применять порядок источников из описания пользователя для граф 6, 11, 15/15а, 17/17а, 18, 19, 20, 21, 22, 25, 26, 29, 30, 31, 33, 34, 35, 36, 38, 39, 41, 42, 43 и 54.

#### Scenario: Contract first for delivery terms
- **WHEN** условия поставки найдены в инвойсе (04021) и в контракте (03011)
- **THEN** графа 20 берёт значение контракта

#### Scenario: Supplement outranks contract
- **WHEN** условия поставки найдены в спецификации 03012 и в контракте 03011
- **THEN** графа 20 берёт значение 03012

#### Scenario: Transit declaration first for arrival vehicle
- **WHEN** транспорт прибытия найден в транзитной декларации 09013 и в CMR
- **THEN** графа 18 берёт значение 09013

#### Scenario: Contract currency for graph 22
- **WHEN** валюта найдена в контракте и в инвойсе
- **THEN** графа 22 берёт валюту контракта

#### Scenario: Temporary storage confirmation first for goods location
- **WHEN** сведения о месте товара есть в 09026 и в CMR
- **THEN** графа 30 берёт значение 09026

### Requirement: Undescribed graphs keep current priority
Графы, которых нет в описании (1, 2, 5, 8, 9, 12, 14, 23, 24, 37, 44–47, B), SHALL сохранять текущий порядок источников.

#### Scenario: Graph 8 unchanged
- **WHEN** получатель найден в инвойсе и в CMR
- **THEN** графа 8 выбирает значение так же, как до изменения

#### Scenario: Transport documents stay equal for parties
- **WHEN** отправитель (графа 2) найден в CMR 02015 и в авианакладной 02017, инвойса нет
- **THEN** оба документа имеют один ранг, и выбор происходит по тем же правилам, что до изменения

### Requirement: Documents outside priority are a fallback
Значение из документа, код которого не входит в приоритет графы, SHALL выбираться только тогда, когда ни один документ из приоритета значения не дал.

#### Scenario: Only an outside document has the value
- **WHEN** графа 6 найдена только в документе 09999
- **THEN** значение подставляется с причиной «вне приоритета»

#### Scenario: Priority document present
- **WHEN** графа 6 найдена в 09999 и в CMR
- **THEN** выбирается значение CMR

### Requirement: Priority is visible in the source window
Окно источников графы SHALL показывать документы, отсортированные по рангу приоритета этой графы, с названием вида документа.

#### Scenario: Ordered list
- **WHEN** пользователь открывает источники графы 35 при загруженных CMR, упаковочном листе и инвойсе
- **THEN** строки идут в порядке CMR, упаковочный лист, инвойс
