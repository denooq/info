<?php
declare(strict_types=1);

namespace Customs\AI;

use Brick\Math\BigDecimal;
use Customs\Domain\GraphMappingContract;
use Customs\Domain\Normalizer;
use Customs\Domain\Registry;
use Customs\Http\ApiError;

/** Validates evidence, canonical formatting, and explicit units independently of AI field selection. */
final class GraphMappingVerifier
{
    private Registry $registry;
    private Normalizer $normalizer;

    public function __construct(private readonly GraphMappingContract $contract)
    {
        $this->registry = new Registry();
        $this->normalizer = new Normalizer();
    }

    public function verify(array $mapping, array $sources): void
    {
        $index = new SourceIndex($sources);
        foreach ($mapping['items'] ?? [] as $itemIndex => $item) {
            if (is_string($item['description'] ?? null) && trim($item['description']) !== '') {
                $this->verifyLiteral($item['description'], $item['evidence'] ?? [], $index, ['items', $itemIndex, 'evidence']);
            }
        }

        foreach ($mapping['results'] ?? [] as $resultIndex => $result) {
            foreach ($result['values'] ?? [] as $valueIndex => $value) {
                $this->verifyValue($value, $this->registry->field($value['fieldId']), $index, ['results', $resultIndex, 'values', $valueIndex]);
            }
            if (is_array($result['positionValue'] ?? null)) {
                $path = ['results', $resultIndex, 'positionValue'];
                $this->verifyLiteral($result['positionValue']['rawValue'], $result['positionValue']['evidence'], $index, [...$path, 'evidence']);
                if ($result['positionValue']['valueType'] === 'date') {
                    $this->verifyCanonicalDate($result['positionValue']['rawValue'], $result['positionValue']['normalizedValue'], $path);
                }
            }
        }

        foreach ($mapping['documentRecords'] ?? [] as $recordIndex => $record) foreach ($record['values'] ?? [] as $valueIndex => $value) {
            $this->verifyValue($value, $this->registry->field($value['fieldId']), $index, ['documentRecords', $recordIndex, 'values', $valueIndex]);
        }
        foreach ($mapping['dtsFacts'] ?? [] as $factIndex => $fact) {
            $value = $fact['value'];
            $this->verifyValue($value, $this->registry->field($value['fieldId']), $index, ['dtsFacts', $factIndex, 'value']);
        }
    }

    private function verifyValue(array $value, array $field, SourceIndex $index, array $path): void
    {
        $contexts = $this->verifyLiteral($value['rawValue'], $value['evidence'], $index, [...$path, 'evidence']);
        $context = implode("\n", $contexts);

        if ($field['id'] === 'document.number' && EvidenceTypeGuard::isMeasuredNumber($value['rawValue'], $context)) {
            throw new ApiError('GRAPH_VALUE_SEMANTIC', 'Цитируемое значение похоже на массу или денежную сумму, а не на номер документа.', 502, ['dataPath' => $path]);
        }

        if (in_array($field['unit'] ?? null, ['invoiceCurrency', 'currency'], true)) {
            $currency = strtoupper(trim((string)($value['currency'] ?? '')));
            if (!preg_match('/^[A-Z]{3}$/D', $currency)
                || !preg_match('/(?<![A-Z])' . preg_quote($currency, '/') . '(?![A-Z])/i', $context)) {
                throw new ApiError('GRAPH_VALUE_CURRENCY', 'Валюта суммы не подтверждена исходным контекстом.', 502, ['dataPath' => $path]);
            }
        }

        if (!in_array($field['type'], ['string', 'identifier'], true)) {
            try {
                $canonical = $this->normalizer->value($field, $value['rawValue'], $value['unit'], $context);
            } catch (ApiError $error) {
                throw new ApiError('GRAPH_VALUE_CANONICAL', 'Исходное значение не прошло проверку формата или единицы: ' . $error->getMessage(), 502, ['dataPath' => $path]);
            }
            if (!$this->sameCanonicalValue($canonical, $value['normalizedValue'])) {
                throw new ApiError('GRAPH_VALUE_CANONICAL', 'Нормализованное значение не соответствует проверяемому преобразованию исходной цитаты.', 502, ['dataPath' => $path]);
            }
        }
    }

    /** @return list<string> verified source contexts */
    private function verifyLiteral(string $rawValue, array $evidence, SourceIndex $index, array $path): array
    {
        $literal = mb_strtolower(SourceIndex::text($rawValue));
        $contexts = [];
        $found = false;
        foreach ($evidence as $citation) {
            try { $verified = $index->verify($citation); }
            catch (ApiError $error) { throw new ApiError('EVIDENCE_INVALID', $error->getMessage(), 502, ['dataPath' => $path]); }
            $quote = mb_strtolower(SourceIndex::text($verified['quote']));
            if ($literal !== '' && str_contains($quote, $literal)) $found = true;
            $contexts[] = $verified['context'];
        }
        if (!$found) throw new ApiError('EVIDENCE_INVALID', 'Исходное значение отсутствует в дословных цитатах указанного источника.', 502, ['dataPath' => $path]);
        return $contexts;
    }

    private function verifyCanonicalDate(string $rawValue, string $normalizedValue, array $path): void
    {
        try { $expected = $this->normalizer->date($rawValue); }
        catch (ApiError $error) { throw new ApiError('GRAPH_VALUE_CANONICAL', 'Дата из цитаты не распознана однозначно.', 502, ['dataPath' => $path]); }
        if ($expected !== $normalizedValue) throw new ApiError('GRAPH_VALUE_CANONICAL', 'Каноническая дата не соответствует исходной цитате.', 502, ['dataPath' => $path]);
    }

    private function sameCanonicalValue(mixed $expected, mixed $actual): bool
    {
        if (is_int($expected) || is_float($expected) || (is_string($expected) && is_numeric($expected))) {
            if (!(is_int($actual) || is_float($actual) || (is_string($actual) && is_numeric($actual)))) return false;
            try { return BigDecimal::of((string)$expected)->isEqualTo((string)$actual); }
            catch (\Throwable) { return false; }
        }
        return $expected === $actual;
    }
}
