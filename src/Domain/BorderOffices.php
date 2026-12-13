<?php
declare(strict_types=1);
namespace Customs\Domain;

/**
 * Graph 29: the customs office of the border crossing point named in the documents. The explicit table
 * (border-points.v1.json) comes first, then the names of the customs offices catalog. Several offices
 * mean the user chooses.
 */
final class BorderOffices
{
    /** Words that name the kind of the point, not the point itself. */
    private const NOISE = ['АЭРОПОРТ','AIRPORT','INTERNATIONAL','МЕЖДУНАРОДНЫЙ','ПУНКТ','ПРОПУСКА','ТАМОЖЕННЫЙ','ПОСТ','СТАНЦИЯ','STATION','ПОРТ','PORT','ГРАНИЦА','BORDER','CROSSING'];

    /** @return list<string> office codes of the catalog that match the point name */
    public static function resolve(string $point): array
    {
        $name = self::normalize($point);
        if ($name === '') return [];
        $table = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/resources/registry/border-points.v1.json'), true, 512, JSON_THROW_ON_ERROR);
        foreach ($table['points'] as $row) foreach ($row['names'] as $alias) {
            $alias = self::normalize($alias);
            if ($name === $alias || preg_match('/(^| )' . preg_quote($alias, '/') . '( |$)/u', $name)) return [$row['code']];
        }
        $words = array_values(array_filter(explode(' ', $name), fn(string $word): bool => mb_strlen($word) >= 4 && !in_array($word, self::NOISE, true)));
        if ($words === []) return [];
        $codes = [];
        foreach (Registry::resource('catalogs')['lists']['customsOffices'] as $office) {
            $label = self::normalize($office['label']);
            if (array_filter($words, fn(string $word): bool => !str_contains($label, $word)) === []) $codes[] = $office['code'];
        }
        return $codes;
    }

    private static function normalize(string $text): string
    {
        $text = mb_strtoupper(str_replace(['Ё'], ['Е'], $text));
        return trim(preg_replace('/\s+/u', ' ', preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text) ?? '') ?? '');
    }
}
