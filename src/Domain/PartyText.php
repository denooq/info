<?php
declare(strict_types=1);
namespace Customs\Domain;

/**
 * Sub-fields of a party graph that the system reads out of the single graph text (DT-02 §8: the user edits one text,
 * the system splits it for print and XML).
 */
final class PartyText
{
    /** Roles that are Kazakhstan persons on import (graphs 8, 9, 14 of procedure 40). */
    private const KZ_ROLES = ['party-consignee', 'party-financial', 'party-declarant'];

    /**
     * A recognized party value as the declaration writes it: a tax number without its label («БИН 1503…» → «1503…»);
     * for the Kazakhstan persons of graphs 8, 9, 14 the short legal form of the registration name (Decision 257, p. 15
     * subp. 8: «краткое наименование»): «Товарищество с ограниченной ответственностью «X»», «X LLP», «TOO X» → «ТОО «X»».
     */
    public static function normalize(string $fieldId, ?string $entityId, mixed $value): mixed
    {
        if (!is_string($value) || trim($value) === '') return $value;
        if ($fieldId === 'party.taxId') return trim(preg_replace('/^\s*(?:БИН|ИИН|ИНН|ЖСН|BIN|IIN|INN|TIN)\s*[:№#]?\s*/iu', '', $value) ?? $value);
        if ($fieldId === 'party.name' && in_array($entityId, self::KZ_ROLES, true)) return self::shortName($value);
        return $value;
    }

    /** «Товарищество с ограниченной ответственностью "GeoFix"», «GEOFIX LLP», «TOO GeoFix» → «ТОО «GeoFix»». */
    public static function shortName(string $name): string
    {
        $forms = [
            'ТОО' => ['товарищество\s+с\s+ограниченной\s+ответственностью', 'limited\s+liability\s+partnership', 'ТОО', 'TOO', 'LLP'],
            'АО' => ['акционерное\s+общество', 'joint[\s-]+stock\s+company', 'АО', 'JSC'],
            'ИП' => ['индивидуальный\s+предприниматель', 'ИП'],
        ];
        $text = trim(preg_replace('/\s+/u', ' ', $name) ?? $name);
        foreach ($forms as $short => $patterns) {
            $form = '(?:' . implode('|', $patterns) . ')';
            $rest = null;
            if (preg_match('/^' . $form . '(?=[\s"«“„\'])\s*(.+)$/iu', $text, $m) === 1) $rest = $m[1];
            elseif (preg_match('/^(.+?)[\s,]+' . $form . '\.?$/iu', $text, $m) === 1) $rest = $m[1];
            if ($rest === null) continue;
            $core = self::trimQuotes($rest);
            return $core === '' ? $text : $short . ' «' . $core . '»';
        }
        return $text;
    }

    /** Name without the surrounding quotes and commas (multibyte-safe: «», “”, „, ", '). */
    private static function trimQuotes(string $text): string
    {
        return trim(preg_replace('/^[\s,"\'«»“”„]+|[\s,"\'«»“”„]+$/u', '', $text) ?? $text);
    }

    /**
     * Graph 2, g2_2: the identification number of a foreign AEO (Decision 257, p. 15 subp. 2), written in the text as
     * its own line «№ …», «УЭО …» or «AEO …». Returns the text without that line and the number (null when absent).
     *
     * @return array{0:string,1:?string}
     */
    public static function foreignAeo(string $text): array
    {
        $lines = preg_split('/\R/u', $text) ?: [];
        $number = null; $kept = [];
        foreach ($lines as $line) {
            if ($number === null && preg_match('/^\s*(?:№|N[o°]\.?|(?:иностранн\S*\s+)?УЭО|AEO)\s*[:#№]?\s*([\p{Lu}0-9][\p{Lu}0-9\-\/.]{2,})\s*$/iu', $line, $m) === 1) {
                $number = mb_strtoupper($m[1]);
                continue;
            }
            $kept[] = $line;
        }
        return [trim(implode("\n", $kept)), $number];
    }
}
