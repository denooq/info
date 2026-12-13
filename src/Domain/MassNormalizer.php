<?php
declare(strict_types=1);

namespace Customs\Domain;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/** Перевод масс в килограммы и точность графы: 3 знака, 6 — если масса меньше 1 г. */
final class MassNormalizer
{
    private const FACTORS = [
        'kg' => ['kg','kgs','кг','килограмм','килограммы','килограммов','千克','公斤'],
        't' => ['t','ton','tons','tonne','tonnes','mt','т','тонна','тонны','тонн','吨'],
        'g' => ['g','gr','gram','grams','г','гр','грамм','граммов','克'],
        'lb' => ['lb','lbs','pound','pounds','фунт','фунтов'],
    ];

    private const MULTIPLIERS = ['kg' => '1', 't' => '1000', 'g' => '0.001', 'lb' => '0.45359237'];

    private const CONTEXT = [
        'kg' => '/(?<!\p{L})(?:kgs?|кг|килограмм\p{L}*)(?!\p{L})|千克|公斤/ui',
        't' => '/(?<!\p{L})(?:t|tons?|tonnes?|mt|т|тонн[аы]?)(?!\p{L})|吨/ui',
        'g' => '/(?<!\p{L})(?:g|gr|grams?|г|гр|грамм\p{L}*)(?!\p{L})|克/ui',
        'lb' => '/(?<!\p{L})(?:lbs?|pounds?|фунт\p{L}*)(?!\p{L})/ui',
    ];

    /** Код единицы (kg, t, g, lb) или null, если единица не масса. */
    public static function unit(?string $unit): ?string
    {
        $unit = mb_strtolower(trim((string) $unit));
        foreach (self::FACTORS as $code => $names) if (in_array($unit, $names, true)) return $code;
        return null;
    }

    /** Подтверждает ли текст источника указанную единицу. */
    public static function confirmed(string $code, string $context): bool
    {
        return (bool) preg_match(self::CONTEXT[$code], $context);
    }

    public static function toKg(BigDecimal $value, string $code): BigDecimal
    {
        return self::rounded($value->multipliedBy(self::MULTIPLIERS[$code]));
    }

    /** Масса в кг, округлённая до точности графы. */
    public static function rounded(BigDecimal $kg): BigDecimal
    {
        return $kg->toScale(self::scale($kg), RoundingMode::HalfUp);
    }

    /** Строка для графы: 1500.000, 0.000400. */
    public static function format(mixed $kg): string
    {
        if ($kg === null || $kg === '') return '';
        try { $value = BigDecimal::of((string) $kg); }
        catch (\Throwable) { return (string) $kg; }
        return (string) $value->toScale(self::scale($value), RoundingMode::HalfUp);
    }

    private static function scale(BigDecimal $kg): int
    {
        return $kg->abs()->isLessThan('0.001') && !$kg->isZero() ? 6 : 3;
    }
}
