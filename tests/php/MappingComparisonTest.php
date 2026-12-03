<?php
declare(strict_types=1);

use Customs\FieldMapping\MappingComparison;

function comparisonExpected(): array
{
    return json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/reference/source-documents/example3-sd20260995/expected.json'), true, 512, JSON_THROW_ON_ERROR);
}

function comparisonRow(array $comparison, string $key): array
{
    foreach ($comparison['rows'] as $row) if ($row['key'] === $key) return $row;
    throw new RuntimeException('No comparison row ' . $key);
}

test('reference corpus SD20260995 has ten files and a well-formed expected.json', function (): void {
    $directory = dirname(__DIR__, 2) . '/reference/source-documents/example3-sd20260995';
    $files = array_values(array_filter(scandir($directory), static fn(string $name): bool => preg_match('/^\d{5}-/', $name) === 1));
    same(10, count($files));
    $expected = comparisonExpected();
    $codes = array_map(static fn(string $name): string => substr($name, 0, 5), $files);
    sort($codes);
    $recordCodes = array_column($expected['documentRecords'], 'code');
    sort($recordCodes);
    same($codes, $recordCodes);
    foreach ($expected['fields'] as $field) truth(in_array($field['match'], ['equals', 'contains', 'number'], true), 'Unknown match mode');
});

test('comparison reports match, mismatch and missing per expectation', function (): void {
    $mapping = [
        'goods' => [['line' => 1, 'description' => 'Travel reducer / Бортовой редуктор']],
        'fields' => [
            ['graphId' => '2', 'field' => 'party.name', 'line' => null, 'status' => 'found', 'selected' => ['value' => 'Shandong  Xilong Machinery Equipment Co. LTD', 'documentCode' => '02016']],
            ['graphId' => '8', 'field' => 'party.street', 'line' => null, 'status' => 'found', 'selected' => ['value' => 'Tole bi street, building 49', 'documentCode' => '04021']],
            ['graphId' => '22', 'field' => 'declaration.invoiceTotal', 'line' => null, 'status' => 'found', 'selected' => ['value' => '44120.00', 'documentCode' => '04023']],
            ['graphId' => '35', 'field' => 'goods.grossMass', 'line' => 1, 'status' => 'found', 'selected' => ['value' => '108 KGS', 'normalized' => '108.000', 'documentCode' => '02016']],
            ['graphId' => '38', 'field' => 'goods.netMass', 'line' => 1, 'status' => 'not_found', 'selected' => null],
        ],
        'documentRecords' => [
            ['code' => '02016', 'number' => ['value' => 'SD20260995', 'status' => 'found'], 'date' => ['value' => '2026-10-28', 'status' => 'found']],
            ['code' => '04131', 'number' => ['value' => 'н/д', 'status' => 'default'], 'date' => ['value' => '2026-12-03', 'status' => 'default']],
        ],
    ];
    $comparison = (new MappingComparison())->compare($mapping, comparisonExpected());
    same('match', comparisonRow($comparison, 'goods line 1')['result']);
    same('match', comparisonRow($comparison, 'graph 2 party.name')['result']);
    $street = comparisonRow($comparison, 'graph 8 party.street');
    same('mismatch', $street['result']);
    same('status found != conflict', $street['note']);
    same('mismatch', comparisonRow($comparison, 'graph 22 declaration.invoiceTotal')['result']);
    same('mismatch', comparisonRow($comparison, 'graph 22 declaration.invoiceTotal not from 04023')['result']);
    same('match', comparisonRow($comparison, 'graph 35 goods.grossMass line 1')['result']);
    same('missing', comparisonRow($comparison, 'graph 38 goods.netMass line 1')['result']);
    same('missing', comparisonRow($comparison, 'graph 33 goods.commodityCode line 1')['result']);
    same('match', comparisonRow($comparison, 'graph 44 02016 number')['result']);
    same('match', comparisonRow($comparison, 'graph 44 04131 number')['result']);
    same('mismatch', comparisonRow($comparison, 'graph 44 04131 date')['result']);
    same('missing', comparisonRow($comparison, 'graph 44 11004 number')['result']);
    truth(str_contains((new MappingComparison())->format($comparison), 'match='), 'Summary line expected');
});
