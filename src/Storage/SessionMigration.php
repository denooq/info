<?php
declare(strict_types=1);
namespace Customs\Storage;

use Customs\Domain\GraphDefaults;
use Customs\Http\ApiError;

final class SessionMigration
{
    /** Fields removed from the calculation profile (calculation-inputs-only); stripped from older drafts. */
    public const REMOVED_DECLARATION_FIELDS = ['buyerConsumablesApplicable','buyerEngineeringApplicable','buyerMaterialsApplicable','buyerToolsApplicable','conditionsQuantifiable','containersCostApplicable','freightApplicable','importTaxesApplicable','indirectPaymentsApplicable','inlandTransportApplicable','insuranceApplicable','loadingApplicable','methodOneConfirmed','packingCostApplicable','postImportWorkApplicable','relatedParties','relationshipAffectedPrice','relationshipEvidence','resaleProceedsApplicable','restrictionsCompatible','royaltiesApplicable','royaltyContract','royaltyFees','sellingCommissionApplicable','subsequentProceeds','useRestrictions','valuationDocumentIds','valuationPlace','valueConditions'];
    public const REMOVED_GOODS_FIELDS = ['partialPlaceCount','ntinCode','paymentFeature','rateBasis','ratesDate','statisticalBasisConfirmed','secondaryAdditionalUnitRequired','secondaryAdditionalUnit','secondaryAdditionalQuantity','quotaQuantity','quotaUnit'];

    public static function upgrade(array $state, bool $new = false): array
    {
        $version=$state['schemaVersion']??1;
        if(!in_array($version,[1,2],true))throw new ApiError('SESSION_VERSION','Версия сессии не поддерживается этой сборкой. Данные сохранены; используйте совместимую версию приложения.',409);
        if($version===1) {
            $state['schemaVersion']=2;$state['registryVersion']='2.0.0';$state['profile']='im40-kz-graphs';$state['uploadGroups']??=[];
            if(in_array($state['phase'],['ready','generating','confirmed','calculated'],true))$state['phase']='reviewing';
            $state['confirmed']=$state['artifactSet']=$state['calculation']=null;
            foreach($state['jobs'] as &$job)if($job['kind']==='generate')$job['status']='cancelled';unset($job);
            foreach($state['documents'] as &$doc){$doc['groupId']??=null;$doc['documentKind']??=null;$doc['classifierVersion']??=null;}unset($doc);
        }
        $state['draft']=self::withoutPackageGroups($state['draft']);
        $state['draft']=self::withPackageKinds($state['draft']);
        $state['draft']=self::withVehicleTexts($state['draft']);
        $state['draft']=self::withoutPopupTexts($state['draft']);
        $state['draft']=self::withoutRemovedFields($state['draft']);
        // Graph 19 flag, «Да/Нет» of graph 39, the payment and deferral switches become answers of the «Опросник» tab.
        if(!array_key_exists('facts',$state['draft']))$state['draft']=\Customs\Domain\Facts::migrate($state['draft']);
        if(!isset($state['intake']))$state=self::withIntake($state);
        $state['confirmed']=$state['artifactSet']=null;
        if(in_array($state['phase'],['ready','generating','confirmed'],true))$state['phase']='reviewing';
        foreach($state['jobs'] as &$job)if($job['kind']==='generate')$job['status']='cancelled';unset($job);
        $resourceHash = hash('sha256', json_encode(\Customs\Domain\StatutoryRules::resource(), JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
        $first = ($state['draft']['compactVersion'] ?? null) !== \Customs\Domain\GraphEditors::VERSION;
        $hasOldMapping=isset($state['graphMappingFingerprint'])||isset($state['graphMapping'])||!empty($state['graphMappingParts']);
        $oldRulesHash = $state['draft']['statutoryRules']['hash'] ?? null;
        $changedVersion = ($state['draft']['ruleResourceHash'] ?? null) !== $resourceHash;
        $legacy = [];
        if ($first && !$new) {
            foreach ((new \Customs\Domain\Registry())->fields() as $field) {
                if (!\Customs\Domain\StatutoryRules::owns($field['id'])) continue;
                $rows = $field['scope'] === 'declaration' ? [$state['draft']['declaration']] : $state['draft']['goods'];
                foreach ($rows as $row) {
                    $address = \Customs\Domain\Draft::address($field['scope'],$row['id'] ?? null,$field['key']);
                    if (($row[$field['key']] ?? null) !== null) $legacy[$address] = ['value'=>$row[$field['key']],'meta'=>$state['draft']['fieldStates'][$address] ?? []];
                }
            }
            $state['draft']['legacyStatutory'] = $legacy;
        }
        $state['draft']['compactVersion'] = \Customs\Domain\GraphEditors::VERSION;
        if(!$new&&$first&&$hasOldMapping)$state['mappingNeedsExplicitRetry']=true;
        $state['draft']['ruleResourceHash'] = $resourceHash;
        $state = (new \Customs\Domain\StatutoryRules())->apply($state);
        if (!$new && ($first || $changedVersion || $oldRulesHash !== $state['draft']['statutoryRules']['hash'])) {
            $state['dataRevision']++;
            $state['calculation'] = $state['confirmed'] = $state['artifactSet'] = null;
            if ($state['phase'] === 'calculated') $state['phase'] = 'calculation';
            $changes = [];
            foreach ($legacy as $address=>$old) {
                [$scope,$id,$key] = explode('/',$address,3);
                $row = $scope === 'declaration' ? $state['draft']['declaration'] : (array_column($state['draft']['goods'],null,'id')[$id] ?? []);
                if (($row[$key] ?? null) !== $old['value']) $changes[] = ['address'=>$address,'previous'=>$old['value'],'current'=>$row[$key] ?? null];
            }
            $state['migrationNotices'] = [['id'=>'compact-'.\Customs\Domain\GraphEditors::VERSION.'-'.$resourceHash,'message'=>'Форма обновлена. Нормативные ставки определяет сервер; прежний расчёт требует пересчёта. Документы и введённые сведения сохранены.','changes'=>$changes,'sources'=>$state['draft']['statutoryRules']['sources']]];
            $state['_migrationPending'] = true;
        }
        return self::withOwnGraph9($state, $new);
    }

    /**
     * Graph 9 no longer repeats graph 8 (DT-09: the party of the deal, «см. графу 14 ДТ» when it equals graph 14).
     * A session saved while graph 9 repeated graph 8 keeps that text as the own text of graph 9, once.
     */
    public static function withOwnGraph9(array $state, bool $new = false): array
    {
        if (($state['draft']['graph9Own'] ?? false) === true) return $state;
        $state['draft']['graph9Own'] = true;
        if ($new) return $state;
        $address = \Customs\Domain\CompactGraphs::address('9', null);
        if (isset($state['draft']['graphTexts'][$address])) return $state;
        $items = [];
        foreach ((new \Customs\Domain\CompactGraphs())->project($state) as $item) if ($item['entityId'] === null) $items[$item['graphId']] = $item;
        $empty = fn(?string $text) => trim((string)$text) === '' || $text === \Customs\Domain\GraphProjection::UNAVAILABLE;
        if (!isset($items['9'], $items['8']) || !$empty($items['9']['value']) || $empty($items['8']['value'])) return $state;
        $state['draft']['graphTexts'][$address] = ['value'=>trim((string)$items['8']['value']),'status'=>'selected','evidenceIds'=>$items['8']['evidenceIds'],'reviewedCandidateIds'=>[],'editorVersion'=>\Customs\Domain\GraphEditors::VERSION,'error'=>null];
        return $state;
    }

    /**
     * Sessions from before document-intake-auto-classify: a file with a chosen kind becomes one user block over the
     * whole file and its graph 44 record is renamed to the block id; a file without a kind waits for classification.
     */
    public static function withIntake(array $state): array
    {
        $state['intake']=\Customs\Documents\Intake::empty();
        foreach($state['documents']??[] as $fileId=>$file){
            if(($file['documentKind']??null)===null)continue;
            $state=\Customs\Documents\Intake::withUserBlock($state,(string)$fileId,$file['documentKind']);
            $blockId=\Customs\Documents\Intake::blockId((string)$fileId,1,max(1,(int)$file['pages']));
            $old=\Customs\FieldMapping\DraftFiller::PREFIX.'doc-'.$fileId;$new=\Customs\Documents\Intake::recordId($blockId);
            foreach($state['draft']['documents']??[] as $index=>$record)if(($record['id']??null)===$old)$state['draft']['documents'][$index]['id']=$new;
            foreach($state['draft']['fieldStates']??[] as $address=>$meta)if(str_starts_with($address,'document/'.$old.'/')){unset($state['draft']['fieldStates'][$address]);$state['draft']['fieldStates']['document/'.$new.'/'.substr($address,strlen('document/'.$old.'/'))]=$meta;}
        }
        return $state;
    }

    /**
     * Graphs 18/21 typed before dt40-field-editors ("944AKU11/994AQQ11; KZ; 31"): the vehicles and the country move to
     * the transport row and the text takes the one-field form "2:944AKU11/994AQQ11, KZ". Idempotent.
     */
    public static function withVehicleTexts(array $draft): array
    {
        foreach (['18'=>'arrival','21'=>'border'] as $graphId=>$stage) {
            $address=\Customs\Domain\CompactGraphs::address((string)$graphId,null);
            $saved=$draft['graphTexts'][$address]??null;
            if(!is_array($saved)||!is_string($saved['value']??null)||preg_match('/^\d+:/u',trim($saved['value']))||trim($saved['value'])==='')continue;
            $parts=array_map('trim',explode(';',$saved['value']));
            foreach($draft['transports'] as &$row){
                if(($row['stage']??null)!==$stage)continue;
                // Old parts were "vehicles; country; transport type": a 2-letter country and a 2-3 digit type code are not vehicles.
                $vehicles=implode(';',array_filter($parts,fn($part)=>$part!==''&&!preg_match('/^(?:[A-Z]{2}|\d{2,3})$/',$part)));
                if($vehicles!==''){$row['registration']=$vehicles;$draft['fieldStates']['transport/'.$row['id'].'/registration']=\Customs\Domain\DeclarationDate::meta('manual');}
                foreach(array_slice($parts,1) as $part)if(preg_match('/^[A-Z]{2}$/',$part)){$row['country']=$part;$draft['fieldStates']['transport/'.$row['id'].'/country']=\Customs\Domain\DeclarationDate::meta('manual');break;}
                $draft['graphTexts'][$address]['value']=\Customs\Domain\CompactGraphs::vehicleText($row,(string)$graphId);
            }
            unset($row);
        }
        return $draft;
    }

    /**
     * Graph 19 follows the container rows and graph 31 its three blocks; graphs 24 and 37 became windows of their code fields
     * (their old texts were split into those fields when saved, an old graph 31 text into the description). Graphs 20 and 36 are composed from their window fields; the old texts ("CPT; ALMATY", "Нет; ОО; ОО; ОО; ОО") were
     * already split into those fields when saved. Graph 30 had no split: its old text stays until a window field changes.
     */
    public static function withoutPopupTexts(array $draft): array
    {
        foreach (array_keys($draft['graphTexts'] ?? []) as $address)
            if (preg_match('#^graph/(19|20|24|31|36|37)/#', (string) $address) && ($draft['graphTexts'][$address]['error'] ?? null) === null) unset($draft['graphTexts'][$address]);
        return $draft;
    }

    /**
     * Graph 6 became one number and the places of a goods item live in graph 31: the package groups of older
     * sessions become declaration.packageCount (the sum of the shipment groups) and goods.packageQuantity.
     * A group shared by several goods is counted once, at the first of them; the others get 0, as on the print form.
     */
    public static function withoutPackageGroups(array $draft): array
    {
        // Package rows of graph 31 belong to a goods item; only rows without one are the old groups of places.
        $draft['containers'] ??= [];
        $rows = array_values(array_filter($draft['packages'] ?? [], fn($row): bool => is_array($row) && isset($row['goodsId'])));
        $old = array_values(array_filter($draft['packages'] ?? [], fn($row): bool => !is_array($row) || !isset($row['goodsId'])));
        if ($old === [] && !array_key_exists('shipmentPackageIds', $draft['declaration'] ?? [])) { $draft['packages'] = $rows; return $draft; }
        $groups = array_column($old, null, 'id');
        $shipment = array_values(array_unique($draft['declaration']['shipmentPackageIds'] ?? []));
        $source = $draft['declaration']['sourcePackageCount'] ?? null;
        $sourceMeta = $draft['fieldStates']['declaration/_/sourcePackageCount'] ?? null;
        $count = null; $fromCount = false;
        foreach ($shipment as $id) {
            $quantity = $groups[$id]['quantity'] ?? null;
            if (!is_int($quantity)) continue;
            $count = ($count ?? 0) + $quantity;
            $fromCount = $fromCount || ($groups[$id]['_fromCount'] ?? false);
        }
        if ($count === null && is_int($source)) { $count = $source; $fromCount = true; }
        $meta = $draft['fieldStates']['declaration/_/packageCount'] ?? [];
        if ($count !== null && (($draft['declaration']['packageCount'] ?? null) === null || !in_array($meta['status'] ?? null, ['manual','selected'], true))) {
            $draft['declaration']['packageCount'] = $count;
            $draft['fieldStates']['declaration/_/packageCount'] = $fromCount && is_array($sourceMeta) ? $sourceMeta : \Customs\Domain\DeclarationDate::meta('manual');
        }
        $assigned = [];
        foreach ($shipment as $id) {
            $quantity = $groups[$id]['quantity'] ?? null;
            if (!is_int($quantity)) continue;
            $first = true;
            foreach ($draft['goods'] ?? [] as $goods) {
                if (!in_array($id, $goods['packageIds'] ?? [], true)) continue;
                $assigned[$goods['id']] = ($assigned[$goods['id']] ?? 0) + ($first ? $quantity : 0);
                $first = false;
            }
        }
        foreach ($draft['goods'] ?? [] as $index => $goods) {
            $address = 'goods/' . $goods['id'] . '/packageQuantity';
            $status = $draft['fieldStates'][$address]['status'] ?? null;
            if (isset($assigned[$goods['id']]) && (($goods['packageQuantity'] ?? null) === null || $status === 'linked')) {
                $draft['goods'][$index]['packageQuantity'] = $assigned[$goods['id']];
                $draft['fieldStates'][$address] = count($draft['goods']) === 1 && $fromCount ? [...\Customs\Domain\DeclarationDate::meta('linked'), 'rule' => 'package_count'] : \Customs\Domain\DeclarationDate::meta('manual');
            }
            unset($draft['goods'][$index]['packageIds'], $draft['fieldStates']['goods/' . $goods['id'] . '/packageIds']);
        }
        $draft['packages'] = $rows;
        unset($draft['declaration']['shipmentPackageIds'], $draft['declaration']['sourcePackageCount'], $draft['fieldStates']['declaration/_/shipmentPackageIds'], $draft['fieldStates']['declaration/_/sourcePackageCount']);
        foreach (array_keys($draft['fieldStates'] ?? []) as $address) if (str_starts_with($address, 'package/') && isset($groups[explode('/', $address)[1]])) unset($draft['fieldStates'][$address]);
        return $draft;
    }

    /** Graph 31 block 2 keeps the chosen packaging kinds: the kinds of the package rows, otherwise «Без упаковки». */
    public static function withPackageKinds(array $draft): array
    {
        if (($draft['goods'] ?? []) === []) return $draft;
        $draft['fieldStates'] ??= [];
        \Customs\Domain\Graph31::seedPackages($draft);
        \Customs\Domain\Graph31::seedKinds($draft);
        return $draft;
    }

    public static function withoutRemovedFields(array $draft): array
    {
        foreach (self::REMOVED_DECLARATION_FIELDS as $key) { unset($draft['declaration'][$key], $draft['fieldStates']['declaration/_/'.$key]); }
        foreach ($draft['goods'] ?? [] as $index => $goods) foreach (self::REMOVED_GOODS_FIELDS as $key) {
            unset($draft['goods'][$index][$key], $draft['fieldStates']['goods/'.($goods['id'] ?? '').'/'.$key]);
        }
        // Rates need no confirmation any more (DT-22-23): the NBK quote is used as is.
        foreach ($draft['rates'] ?? [] as $index => $rate) unset($draft['rates'][$index]['confirmed'], $draft['fieldStates']['rate/'.($rate['id'] ?? '').'/confirmed']);
        return $draft;
    }
}
