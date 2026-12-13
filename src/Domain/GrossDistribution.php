<?php
declare(strict_types=1);

namespace Customs\Domain;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Customs\Http\ApiError;

/**
 * Graph 35 without per-item gross: the waybill gross total split in proportion to graph 38.
 * The proposal is shown as a warning; values are written only when the user confirms it.
 */
final class GrossDistribution
{
    /** @return ?array{total: string, values: array<string, string>} */
    public static function proposal(array $draft): ?array
    {
        $goods = $draft['goods'] ?? [];
        $total = $draft['declaration']['grossMassTotal'] ?? null;
        if (count($goods) < 2 || Conditions::missing($total)) return null;
        try { $total = BigDecimal::of((string) $total); } catch (\Throwable) { return null; }
        if (!$total->isPositive()) return null;
        $net = [];
        foreach ($goods as $row) {
            if (!Conditions::missing($row['grossMass'] ?? null)) return null;
            try { $net[$row['id']] = BigDecimal::of((string) ($row['netMass'] ?? '')); } catch (\Throwable) { return null; }
            if ($net[$row['id']]->isNegative()) return null;
        }
        $sum = array_reduce($net, static fn(BigDecimal $carry, BigDecimal $value): BigDecimal => $carry->plus($value), BigDecimal::zero());
        if (!$sum->isPositive()) return null;
        $total = MassNormalizer::rounded($total);
        $values = [];
        $assigned = BigDecimal::zero();
        $ids = array_keys($net);
        $last = end($ids);
        foreach ($net as $id => $value) {
            // The rounding remainder goes to the last item so the sum equals the waybill total exactly.
            $share = $id === $last ? $total->minus($assigned) : $total->multipliedBy($value)->dividedBy($sum, $total->getScale(), RoundingMode::HalfUp);
            $assigned = $assigned->plus($share);
            $values[$id] = (string) $share;
        }
        return ['total' => (string) $total, 'values' => $values];
    }

    public static function apply(array $state): array
    {
        $proposal = self::proposal($state['draft']);
        if ($proposal === null) throw new ApiError('GROSS_DISTRIBUTION_UNAVAILABLE', 'Распределение брутто недоступно: нужны общий вес брутто, вес нетто каждого товара и пустая графа 35.', 422);
        foreach ($state['draft']['goods'] as $index => $row) {
            $state['draft']['goods'][$index]['grossMass'] = $proposal['values'][$row['id']];
            $state['draft']['fieldStates']['goods/' . $row['id'] . '/grossMass'] = DeclarationDate::meta('selected');
        }
        return $state;
    }
}
