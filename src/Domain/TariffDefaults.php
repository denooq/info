<?php
declare(strict_types=1);
namespace Customs\Domain;

final class TariffDefaults
{
    public const VERSION = 'tariff-units-v2';
    /** Nomenclature unit code of pieces ("шт"). */
    public const PIECES = '796';
    public const UNIT_FIELDS = ['additionalUnitRequired','additionalUnit'];

    public function apply(array $state): array
    {
        $catalogue = new TariffCatalogue();
        foreach ($state['draft']['goods'] as &$goods) {
            $prefix = 'goods/' . $goods['id'] . '/';
            $previous = $goods['_tariff'] ?? null;
            $previousQuantityContext=[$goods['dutyQuantityBasis']??null,$goods['dutyUnitCode']??null,$previous['units']['qualifier']??null];
            $entry = $catalogue->get((string) ($goods['commodityCode'] ?? ''));
            if ($entry === null) {
                    foreach ([...TariffEngine::OPERANDS, ...self::UNIT_FIELDS, 'tariffFromCatalogue','tariffConfirmed'] as $key) {
                        if ($key !== 'dutyQuantity') $this->set($state, $goods, $key, null, []);
                    }
                    unset($goods['_tariff']);
                continue;
            }
            $evidenceId = 'tariff-' . $entry['code'] . '-' . substr($entry['version'], 0, 12);
            $state['evidence'][$evidenceId] = ['kind'=>'tnved', 'documentId'=>'tariff-catalogue', 'documentName'=>'ЕТТ ЕАЭС · '.$entry['code'], 'page'=>$entry['sourcePage'], 'url'=>$entry['sourceUrl'], 'quote'=>$entry['duty']['raw_text'].'; дополнительные единицы: '.$entry['units']['additional_raw'], 'sourceVersion'=>$entry['version']];
            $evidence = [$evidenceId];
            $changedCode = $previous !== null && $previous['code'] !== $entry['code'];
            $this->set($state, $goods, 'tariffFromCatalogue', true, $evidence);
            $imported = true;
            $params = TariffEngine::parameters($entry['duty']['base_rule']);
            // The declarant chose the RK WTO rates for the DT (graph 33 question «ВТО», CROSS-13): a goods item in the list
            // takes its reduced rate; a rate the calculation does not support leaves the duty empty, never the ETT rate.
            $wto = Facts::rateType($state['draft']) === 'WTO' ? $catalogue->wto($entry['code'], $state['draft']['declaration']['calculationDate'] ?? null) : null;
            if ($wto !== null) {
                $wtoEvidence = 'tariff-wto-' . $entry['code'] . '-' . substr($wto['version'], 0, 12);
                $state['evidence'][$wtoEvidence] = ['kind'=>'tnved', 'documentId'=>'tariff-wto', 'documentName'=>'Перечень ставок ВТО РК · '.$entry['code'], 'page'=>null, 'url'=>$wto['sourceUrl'], 'quote'=>$wto['basis'].'; редакция '.$wto['edition'].'; ставка: '.$wto['raw'].($wto['note'] !== null ? '; '.$wto['note'] : '')];
                $evidence = [$wtoEvidence, ...$evidence];
                $params = $wto['rule'] === null ? array_fill_keys(array_diff(TariffEngine::OPERANDS, ['dutyQuantity']), null) : TariffEngine::parameters($wto['rule']);
            }
            if ($imported) {
                foreach ($params as $key=>$value) {
                    $this->set($state, $goods, $key, $value, $evidence);
                }
            }
            // Graph 36 (RULE-36-01): no duty in the RK (ad valorem 0 %) is «ZZ» in the duty element (XML «Z»); a default «ОО» follows the rate.
            $dutyMeta = $state['draft']['fieldStates'][$prefix.'preferenceDuty']['status'] ?? null;
            if (in_array($dutyMeta, ['profile', 'reference', null], true)) {
                $zero = ($goods['dutyFormula'] ?? null) === 'advalorem' && is_numeric($goods['dutyRate'] ?? null) && (float)$goods['dutyRate'] === 0.0;
                if ($zero && in_array($goods['preferenceDuty'] ?? null, ['ОО', null], true) && ($goods['hasPreference'] ?? null) !== true) $this->set($state, $goods, 'preferenceDuty', 'ZZ', $evidence, 'profile');
                elseif (!$zero && ($goods['preferenceDuty'] ?? null) === 'ZZ') $this->set($state, $goods, 'preferenceDuty', 'ОО', $evidence, 'profile');
            }
            $units = $entry['units']['additional_unit_codes'];
            // Graph 41 is one unit: the first one the code allows, or another allowed one the user chose in the arrow window.
            foreach ([['additionalUnitRequired','additionalUnit','additionalQuantity']] as [$flag,$unit,$quantity]) {
                $unitStatus = $state['draft']['fieldStates'][$prefix.$unit]['status'] ?? null;
                $chosen = in_array($unitStatus, ['selected','manual'], true) && in_array($goods[$unit] ?? null, $units, true);
                $newUnit = $chosen ? $goods[$unit] : ($units[0] ?? null);
                // The invoice line quantity found by the AI is a piece count: it stays when the unit first becomes "шт" (796),
                // also when the AI wrote the document's own unit ("pcs") before the catalogue unit replaced it.
                $quantityMeta = $state['draft']['fieldStates'][$prefix.$quantity] ?? [];
                $fromDocument = ($quantityMeta['status'] ?? null) === 'auto' && ($quantityMeta['evidenceIds'] ?? []) !== [];
                $unitFromDocument = ($goods[$unit] ?? null) === null || $unitStatus === 'auto';
                $pieces = $newUnit === self::PIECES && $unitFromDocument && $fromDocument;
                $unused = $newUnit === null && $fromDocument;
                if (($goods[$quantity] ?? null) !== null && ((($goods[$unit] ?? null) !== $newUnit && !$pieces) || $unused)) $this->set($state, $goods, $quantity, null, $evidence);
                $this->set($state, $goods, $flag, $newUnit !== null, $evidence);
                if (!$chosen) $this->set($state, $goods, $unit, $newUnit, $evidence);
            }
            $goods['_tariff'] = [...$entry, 'wto' => $wto === null ? null : ['raw' => $wto['raw'], 'supported' => $wto['rule'] !== null, 'edition' => $wto['edition'], 'version' => $wto['version']]];
            $linked = self::linkedQuantity($goods);
            $quantityStatus = $state['draft']['fieldStates'][$prefix.'dutyQuantity']['status'] ?? '';
            $quantityEvidence = $evidence;
            foreach (($goods['dutyQuantityBasis'] ?? '') === 'net_mass' ? ['netMass'] : ['additionalQuantity'] as $key) $quantityEvidence = [...$quantityEvidence, ...($state['draft']['fieldStates'][$prefix.$key]['evidenceIds'] ?? [])];
            if ($linked !== null || (($goods['dutyFormula'] ?? '') !== 'advalorem' && ($goods['dutyQuantityBasis'] ?? '') === 'net_mass')) $this->set($state, $goods, 'dutyQuantity', $linked, array_values(array_unique($quantityEvidence)), 'linked');
            elseif ($quantityStatus === 'linked') $this->set($state, $goods, 'dutyQuantity', null, $evidence);
            elseif ($changedCode && ($quantityStatus !== 'manual' || $previousQuantityContext!==[$goods['dutyQuantityBasis']??null,$goods['dutyUnitCode']??null,$entry['units']['qualifier']??null])) $this->set($state, $goods, 'dutyQuantity', null, $evidence);
            $hash = self::contextHash($state['draft'], $goods);
            $this->confirmation($state, $goods, $evidence, $changedCode);
            $goods['_tariff']['contextHash'] = $hash;
            unset($goods['_tariff']['coverage']['source_texts']);
        }
        unset($goods);
        return $state;
    }

    /**
     * Standard import is confirmed by default ("Да", status profile); a "Нет" the user chose stays.
     * An excisable goods item is not standard import, so the confirmation turns to "Нет".
     * A new TN VED code drops the user's choice: the rate check is made again for the new code (DT-TNVED, UI-11).
     */
    private function confirmation(array &$state, array &$goods, array $evidence, bool $changedCode = false): void
    {
        $meta = $state['draft']['fieldStates']['goods/'.$goods['id'].'/tariffConfirmed'] ?? [];
        $userChoice = !$changedCode && in_array($meta['status'] ?? null, ['manual','selected'], true) && is_bool($goods['tariffConfirmed'] ?? null);
        if ($changedCode && ($goods['tariffConfirmed'] ?? null) === true) $goods['tariffConfirmed'] = null;
        if (($goods['exciseApplicable'] ?? null) === true) {
            if (($goods['tariffConfirmed'] ?? null) !== false) $this->set($state, $goods, 'tariffConfirmed', false, $evidence);
            return;
        }
        if ($userChoice || ($goods['tariffConfirmed'] ?? null) === true) return;
        $this->set($state, $goods, 'tariffConfirmed', true, $evidence, 'profile');
    }

    public static function linkedQuantity(array $goods): ?string
    {
        if (($goods['dutyFormula'] ?? 'advalorem') === 'advalorem') return null;
        if (($goods['dutyQuantityBasis'] ?? '') === 'goods_quantity' && ($goods['_tariff']['units']['qualifier'] ?? null) !== null) return null;
        return TariffEngine::linkedQuantity($goods);
    }

    public static function contextHash(array $draft, array $goods): string
    {
        $keys = [...TariffEngine::OPERANDS, 'commodityCode','originCountry','preferenceFee','preferenceDuty','preferenceExcise','preferenceVat','exciseApplicable','hasPreference','preferenceBasis'];
        return hash('sha256', json_encode([StatutoryRules::resource(), $goods['_tariff']['version'] ?? null, array_intersect_key($goods, array_flip($keys)), array_intersect_key($draft['declaration'], array_flip(['calculationDate','destinationCountry','tradeCountry','dispatchCountry']))], JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
    }

    private function set(array &$state, array &$goods, string $key, mixed $value, array $evidence, string $status = 'reference'): void
    {
        $goods[$key] = $value;
        $state['draft']['fieldStates']['goods/'.$goods['id'].'/'.$key] = ['status'=>$status,'candidateId'=>null,'evidenceIds'=>$evidence,'conflict'=>false,'needsReview'=>false];
    }
}
