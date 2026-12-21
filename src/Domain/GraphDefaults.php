<?php
declare(strict_types=1);
namespace Customs\Domain;

use Brick\Math\BigDecimal;

final class GraphDefaults
{
    /** DTS questionnaire 7a, 8a, 8b, 9a, 9b: the broker answers "No" unless told otherwise; 7b and 7c follow a "Yes" in 7a. */
    public const DTS_DEFAULT_NO = ['dtsRelatedParties','dtsBuyerRestrictions','dtsSaleConditions','dtsRoyalties','dtsResaleProceeds'];

    /**
     * Header and graph 4. Graph 7 (DT-07, RULE-07-01): no declaration feature unless the user ticks it; the code goes
     * away with the tick. Graph 4 (DT-04, RULE-04-01, CALC-04-01): documents of graph 44 marked with list sheets give
     * «number of lists / sum of sheets»; an ordinary packing list is never marked automatically.
     */
    private static function header(array &$draft): void
    {
        self::fill($draft,'declaration',null,'referenceApplicable',false);
        if(($draft['declaration']['referenceApplicable']??null)!==true&&($draft['declaration']['referenceNumber']??null)!==null)self::set($draft,'declaration',null,'referenceNumber',null,'rule');
        $lists=array_values(array_filter($draft['documents'],fn(array $row):bool=>is_int($row['listSheets']??null)&&$row['listSheets']>0));
        $count=count($lists);
        self::set($draft,'declaration',null,'specificationsApplicable',$count>0,'rule');
        self::set($draft,'declaration',null,'specificationDocuments',$count>0?$count:null,'rule');
        self::set($draft,'declaration',null,'specificationSheets',$count>0?array_sum(array_column($lists,'listSheets')):null,'rule');
    }

    /**
     * Graphs 18/21 are edited as vehicle records (DT-18 §8): an old saved free text becomes the registration and the
     * country of its transport row, and the graph shows the text composed from them. A text that does not parse stays.
     */
    private static function vehicleTexts(array &$draft): void
    {
        foreach (['18' => 'arrival', '21' => 'border'] as $key => $stage) {
            $graphId = (string) $key; // PHP turns numeric keys into integers
            $address = CompactGraphs::address($graphId, null); $saved = $draft['graphTexts'][$address] ?? null;
            if (!is_array($saved) || !is_string($saved['value'] ?? null) || ($saved['error'] ?? null) !== null) continue;
            if ($graphId === '21' && CompactGraphs::transitShort($draft)) continue;
            foreach ($draft['transports'] as $index => $row) {
                if (($row['stage'] ?? null) !== $stage) continue;
                try { $parsed = CompactGraphs::parseVehicles($saved['value']); } catch (\Throwable) { break; }
                if ($parsed['vehicles'] === '') break;
                $draft['transports'][$index]['registration'] = $parsed['vehicles'];
                if ($parsed['country'] !== null) $draft['transports'][$index]['country'] = $parsed['country'];
                $composed = CompactGraphs::vehicleText($draft['transports'][$index], $graphId);
                if ($composed !== $saved['value']) $draft['graphTexts'][$address]['value'] = $composed;
                break;
            }
        }
    }

    public static function apply(array $draft): array
    {
        // Graphs 17/17a: Kazakhstan unless the user chose otherwise; another country of the documents is only a warning.
        if(!in_array($draft['fieldStates']['declaration/_/destinationCountry']['status']??null,['manual','selected'],true))self::set($draft,'declaration',null,'destinationCountry','KZ','profile');
        self::set($draft,'declaration',null,'goodsCount',count($draft['goods']),'rule');
        // Graph 16 is computed from graph 34 (RULE-16-01); only a single known country is stored as a code.
        self::set($draft,'declaration',null,'originCountry',CompactGraphs::originSummary($draft['goods'])['code']??null,'rule');
        self::header($draft);
        // Graph 24: the broker files 021 unless the user chose otherwise; the former default 010 of older drafts gives way.
        if(($draft['declaration']['transactionCode']??null)==='010'&&($draft['fieldStates']['declaration/_/transactionCode']['status']??'profile')==='profile')$draft['declaration']['transactionCode']=null;
        self::fill($draft,'declaration',null,'transactionCode','021');
        self::fill($draft,'declaration',null,'transactionFeature','00');
        // Graph 54 place of signing is a default the user may change; the payment confirmation of graph B is the fact «paid».
        self::fill($draft,'declaration',null,'signatoryPlace',self::SIGNATORY_PLACE);
        self::transport($draft);
        self::flightNumbers($draft);
        self::vehicleTexts($draft);
        self::arrivalFromBorder($draft);
        // Graph 19: container rows from the recognised numbers and sizes, then the containers of each goods item.
        Graph31::seedContainers($draft);
        self::containers($draft);
        // Graph 30: a confirmed placement in temporary storage (09026) is goods location kind 11; the office and the
        // certificate come from that document, never from the entry office of graph 29.
        $kinds=array_map(fn(array $row):string=>(string)($row['kind']??''),$draft['documents']);
        self::fill($draft,'declaration',null,'locationCode',in_array(self::STORAGE_DOCUMENT,$kinds,true)?'11':null,'rule',self::STORAGE_RULE);
        // Kind 52 (goods kept in a vehicle): the vehicle kind and numbers are proposed from graph 18 (DT-30 §8).
        if((string)($draft['declaration']['locationCode']??'')===CompactGraphs::LOCATION_VEHICLE) {
            $arrival=[];foreach($draft['transports'] as $row)if(($row['stage']??null)==='arrival')$arrival=$row;
            $numbers=is_string($arrival['registration']??null)?implode(';',array_values(array_filter(array_map('trim',preg_split('/[\/;]/',$arrival['registration'])?:[]),fn(string $n):bool=>$n!==''))):'';
            self::fill($draft,'declaration',null,'locationTransportMode',$arrival['mode']??null,'rule',self::VEHICLE_LOCATION_RULE);
            self::fill($draft,'declaration',null,'locationVehicles',$numbers===''?null:$numbers,'rule',self::VEHICLE_LOCATION_RULE);
        }
        foreach (self::DTS_DEFAULT_NO as $key) self::fill($draft,'declaration',null,$key,false);
        if (($draft['declaration']['dtsRelatedParties'] ?? null) !== true) foreach (['dtsRelationInfluence','dtsCloseToTestValue'] as $key) $draft['declaration'][$key] = null;
        self::dtsParties($draft);
        $total=BigDecimal::zero();$complete=$draft['goods']!==[];
        foreach($draft['goods'] as $i=>$goods) {
            self::set($draft,'goods',$goods['id'],'ordinal',$i+1,'rule');
            self::fill($draft,'goods',$goods['id'],'previousProcedure','00');
            self::fill($draft,'goods',$goods['id'],'movementFeature','000');
            self::fill($draft,'goods',$goods['id'],'intellectualPropertyCode','N');
            // Calculation page: no statistical additions or deductions, no excise unless the broker says otherwise.
            self::fill($draft,'goods',$goods['id'],'statisticalAddition','0');
            self::fill($draft,'goods',$goods['id'],'statisticalDeduction','0');
            self::fill($draft,'goods',$goods['id'],'exciseApplicable',false);
            $preferenceKeys=['preferenceFee','preferenceDuty','preferenceExcise','preferenceVat'];
            $preferenceMeta=$draft['fieldStates']['goods/'.$goods['id'].'/hasPreference']??[];
            $hasPreferenceEvidence=($preferenceMeta['evidenceIds']??[])!==[]||in_array($preferenceMeta['status']??'', ['manual','selected','auto'], true);
            $medical=str_starts_with((string)($goods['commodityCode']??''),'30')||preg_match('/медицин|лекарствен|фармацев|протез|\\bmedical\\b|\\bmedicin|\\bpharmaceu/ui',(string)($goods['description']??''));
            $preferencesEmpty=($goods['hasPreference']??null)===null&&array_reduce($preferenceKeys,fn(bool $empty,string $key):bool=>$empty&&($goods[$key]??null)===null,true);
            if($medical&&($preferenceMeta['status']??null)==='profile'&&($goods['hasPreference']??null)===false) {
                $goodsIndex=array_search($goods['id'],array_column($draft['goods'],'id'),true);
                if($goodsIndex!==false) {
                    $draft['goods'][$goodsIndex]['hasPreference']=null;$draft['fieldStates']['goods/'.$goods['id'].'/hasPreference']=DeclarationDate::meta('unknown');
                    foreach($preferenceKeys as $key)if(in_array($draft['goods'][$goodsIndex][$key]??null,['ОО','Z','ZZ'],true)){$draft['goods'][$goodsIndex][$key]=null;$draft['fieldStates']['goods/'.$goods['id'].'/'.$key]=DeclarationDate::meta('unknown');}
                    $draft['fieldStates']['goods/'.$goods['id'].'/preferenceBasis']=DeclarationDate::meta('unknown');
                }
            }
            // Graph 36 «ООООZОО»: the excise element is one letter; an earlier default wrote «ОО» there.
            $exciseMeta=$draft['fieldStates']['goods/'.$goods['id'].'/preferenceExcise']??[];
            if(($goods['preferenceExcise']??null)==='ОО'&&($exciseMeta['status']??null)==='profile'){$goodsIndex=array_search($goods['id'],array_column($draft['goods'],'id'),true);if($goodsIndex!==false)$draft['goods'][$goodsIndex]['preferenceExcise']='Z';}
            if($preferencesEmpty&&!$hasPreferenceEvidence&&!$medical) {
                $goodsIndex=array_search($goods['id'],array_column($draft['goods'],'id'),true);
                if($goodsIndex!==false) {
                    $draft['goods'][$goodsIndex]['hasPreference']=false;
                    $draft['fieldStates']['goods/'.$goods['id'].'/hasPreference']=DeclarationDate::meta('profile');
                    foreach($preferenceKeys as $key) {$draft['goods'][$goodsIndex][$key]=self::PLAIN_PREFERENCE[$key];$draft['fieldStates']['goods/'.$goods['id'].'/'.$key]=DeclarationDate::meta('profile');}
                    $draft['fieldStates']['goods/'.$goods['id'].'/preferenceBasis']=DeclarationDate::meta('profile');
                }
            }
            if(($goods['invoiceValue']??null)===null)$complete=false;
            else try{$total=$total->plus($goods['invoiceValue']);}catch(\Throwable){$complete=false;}
        }
        // Graph 22.2 = ROUND(sum of graph 42, 2) (DT-22 CALC); the invoice total is only compared (VAL-22-03).
        self::set($draft,'declaration',null,'invoiceTotal',$complete?(string)$total->toScale(2,\Brick\Math\RoundingMode::HalfUp):null,'rule');
        // Graph 6 is one number; a single goods item carries all places of the shipment in graph 31.
        $packageCount=$draft['declaration']['packageCount']??null;
        if(count($draft['goods'])===1)self::fill($draft,'goods',$draft['goods'][0]['id'],'packageQuantity',is_int($packageCount)?$packageCount:null,'linked',self::PACKAGE_RULE);
        // Graph 35 of a single goods item is the waybill gross total.
        if(count($draft['goods'])===1)self::fill($draft,'goods',$draft['goods'][0]['id'],'grossMass',$draft['declaration']['grossMassTotal']??null,'linked',self::GROSS_RULE);
        // Graph 38 of a single goods item is the net total of the packing list or invoice, when the AI gave only the total.
        if(count($draft['goods'])===1)self::fill($draft,'goods',$draft['goods'][0]['id'],'netMass',$draft['declaration']['netMassTotal']??null,'linked',self::NET_RULE);
        // Graph 31 blocks 2 and 3: package rows from the names in the documents and the container load of each item.
        Graph31::seedPackages($draft);
        Graph31::seedKinds($draft);
        Graph31::loads($draft);
        // Graphs 19, 39, 48 and B read the answers of the «Опросник» tab.
        return Facts::apply($draft);
    }
    /** Graph 36 for standard import of non-excise goods without preferences: «ООООZОО» (Cyrillic О, Latin Z). */
    public const PLAIN_PREFERENCE = ['preferenceFee'=>'ОО','preferenceDuty'=>'ОО','preferenceExcise'=>'Z','preferenceVat'=>'ОО'];
    /** Road documents (CMR, other road waybill, TIR carnet) and the air waybill fix the transport mode of graphs 25/26. */
    public const ROAD_DOCUMENTS = ['02015','02016','02024'];
    public const AIR_DOCUMENTS = ['02017'];
    private const TRANSPORT_RULE = 'transport_document';
    public const SIGNATORY_PLACE = 'Казахстан, г. Алматы';
    private const PACKAGE_RULE = 'package_count';
    private const GROSS_RULE = 'gross_total';
    private const NET_RULE = 'net_total';
    private const BORDER_MODE_RULE = 'border_mode';
    private const STORAGE_RULE = 'temporary_storage';
    private const VEHICLE_LOCATION_RULE = 'vehicle_location';
    private const CONTAINER_RULE = 'single_container';
    /** Confirmation of placement in temporary storage. */
    public const STORAGE_DOCUMENT = '09026';

    /** Graphs 25/26 from the transport documents; graph 19 "no container" for road transport. */
    /**
     * Graphs 18/21 for air transport (mode 40): only the flight number, without the carrier code
     * («LH 8028» → «8028», «G18217» → «8217»). A number the user typed stays as it is.
     */
    private static function flightNumbers(array &$draft): void
    {
        foreach ($draft['transports'] as &$row) {
            if ((string) ($row['mode'] ?? '') !== '40' || !is_string($row['registration'] ?? null)) continue;
            if (in_array($draft['fieldStates'][Draft::address('transport', $row['id'], 'registration')]['status'] ?? null, ['manual', 'selected'], true)) continue;
            $row['registration'] = self::flightNumber($row['registration']);
        }
        unset($row);
    }

    /** A flight designator «carrier code + number»: the carrier code is two signs, a letter with a letter or a digit. */
    public static function flightNumber(string $registration): string
    {
        $flights = array_map(static function (string $flight): string {
            $flight = strtoupper(trim($flight));
            return preg_match('/^(?:[A-Z]{2}|[A-Z][0-9]|[0-9][A-Z])\s*-?\s*([0-9]{1,4}[A-Z]?)$/D', $flight, $m) ? $m[1] : $flight;
        }, preg_split('/\s*;\s*/u', trim($registration)) ?: []);
        return implode(';', array_values(array_filter($flights, static fn(string $flight): bool => $flight !== '')));
    }

    private static function transport(array &$draft): void
    {
        $kinds = array_values(array_filter(array_map(fn(array $row): string => (string) ($row['kind'] ?? ''), $draft['documents']), fn(string $kind): bool => str_starts_with($kind, '02')));
        $mode = null; $status = 'rule';
        if (array_intersect($kinds, self::ROAD_DOCUMENTS) !== []) $mode = '31';
        elseif (array_intersect($kinds, self::AIR_DOCUMENTS) !== []) $mode = '40';
        elseif ($kinds === []) { $mode = '31'; $status = 'profile'; }
        $border = null;
        // A document value that is not a transport mode code ("AIR") gives way to the code of the transport document.
        $codes = array_column(Registry::resource('catalogs')['lists']['transportModes'], 'code');
        if ($mode !== null) foreach ($draft['transports'] as &$row) {
            $meta = $draft['fieldStates'][Draft::address('transport', $row['id'], 'mode')] ?? [];
            if (!Conditions::missing($row['mode'] ?? null) && !in_array($row['mode'], $codes, true) && !in_array($meta['status'] ?? null, ['manual','selected'], true)) $row['mode'] = null;
        }
        unset($row);
        // Road transport: 30 without a trailer, 31 with one trailer or semi-trailer, 32 with more (graph 26 by graph 18, graph 25 by graph 21).
        $vehicles = [];
        foreach ($draft['transports'] as $row) $vehicles[$row['stage'] ?? ''] = CompactGraphs::vehicles(is_string($row['registration'] ?? null) ? $row['registration'] : null);
        foreach ($draft['transports'] as $row) {
            $own = $vehicles[$row['stage'] ?? ''] ?? [];
            if (($row['stage'] ?? null) === 'border' && $own === []) $own = $vehicles['arrival'] ?? [];
            self::fill($draft, 'transport', $row['id'], 'mode', $mode === '31' ? self::roadMode($own) : $mode, $status, self::TRANSPORT_RULE);
            if (($row['stage'] ?? null) === 'border') $border = $row['id'];
        }
        $borderMode = null;
        foreach ($draft['transports'] as $row) if ($row['id'] === $border) $borderMode = $row['mode'] ?? null;
        // Graph 26 repeats graph 25 while the user has not edited it and no transport document gave another kind of transport.
        $sameKind = $kinds === [] || ($mode !== null && self::modeKind($mode) === self::modeKind((string) $borderMode));
        // A link made earlier gives way to the transport documents once they name another kind of transport.
        if (!$sameKind || Conditions::missing($borderMode)) foreach ($draft['transports'] as &$row) {
            $address = Draft::address('transport', $row['id'], 'mode');
            if (($row['stage'] ?? null) !== 'arrival' || ($draft['fieldStates'][$address]['rule'] ?? null) !== self::BORDER_MODE_RULE) continue;
            $row['mode'] = $mode;
            $draft['fieldStates'][$address] = [...DeclarationDate::meta($mode === null ? 'unknown' : $status), ...($mode === null ? [] : ['rule' => self::TRANSPORT_RULE])];
        }
        unset($row);
        if (!Conditions::missing($borderMode) && $sameKind) foreach ($draft['transports'] as &$row) {
            if (($row['stage'] ?? null) !== 'arrival') continue;
            $address = Draft::address('transport', $row['id'], 'mode');
            if (in_array($draft['fieldStates'][$address]['status'] ?? null, ['manual','selected','auto'], true)) continue;
            // A road composition of graph 18 sets graph 26 itself.
            if (self::modeKind((string) $borderMode) === 'road' && ($vehicles['arrival'] ?? []) !== [] && ($draft['fieldStates'][$address]['rule'] ?? null) === self::TRANSPORT_RULE) continue;
            $row['mode'] = $borderMode;
            $draft['fieldStates'][$address] = [...DeclarationDate::meta('linked'), 'rule' => self::BORDER_MODE_RULE];
        }
        unset($row);
    }

    /**
     * Graph 19 is 1 when the shipment has containers, otherwise 0: a trailer or a body is not a container.
     * One container goes to every goods item; with several the packing list links them, an unlinked item waits for a choice.
     */
    private static function containers(array &$draft): void
    {
        $list = array_values((array) ($draft['declaration']['containerNumbers'] ?? []));
        self::set($draft, 'declaration', null, 'container', $list !== [], 'rule');
        foreach ($draft['goods'] as $goods) {
            $address = Draft::address('goods', $goods['id'], 'containerNumbers');
            $meta = $draft['fieldStates'][$address] ?? [];
            $own = (array) ($goods['containerNumbers'] ?? []);
            $linked = ($meta['rule'] ?? null) === self::CONTAINER_RULE && ($meta['status'] ?? null) === 'linked';
            if (count($list) === 1 && ($own === [] || $linked)) {
                self::set($draft, 'goods', $goods['id'], 'containerNumbers', $list, 'linked');
                $draft['fieldStates'][$address]['rule'] = self::CONTAINER_RULE;
                continue;
            }
            // A container linked while it was the only one stays while it is in the list.
            $kept = array_values(array_intersect($own, $list));
            if ($linked && $kept !== $own) { self::set($draft, 'goods', $goods['id'], 'containerNumbers', $kept, $kept === [] ? 'unknown' : 'linked'); if ($kept !== []) $draft['fieldStates'][$address]['rule'] = self::CONTAINER_RULE; $own = $kept; $meta = $draft['fieldStates'][$address]; }
            if (count($list) > 1 && $own === []) $draft['fieldStates'][$address] = [...($meta ?: DeclarationDate::meta('unknown')), 'needsReview' => true];
        }
    }

    private const BORDER_VEHICLE_RULE = 'border_vehicle';

    /**
     * Graph 18 from graph 21 when the documents name only the border vehicle (an air waybill gives the flight once):
     * the same kind of transport, an empty arrival vehicle the user has not set. The copy is marked for review and
     * follows the border vehicle until the user edits it. Graph 21 repeats graph 18 by itself (CompactGraphs::MIRRORS).
     */
    private static function arrivalFromBorder(array &$draft): void
    {
        $rows = [];
        foreach ($draft['transports'] as $index => $row) $rows[$row['stage'] ?? ''] = $index;
        if (!isset($rows['arrival'], $rows['border'])) return;
        $arrival = $draft['transports'][$rows['arrival']]; $border = $draft['transports'][$rows['border']];
        if (self::modeKind((string) ($arrival['mode'] ?? '')) !== self::modeKind((string) ($border['mode'] ?? ''))) return;
        foreach (['registration', 'country'] as $key) {
            $address = Draft::address('transport', $arrival['id'], $key);
            $meta = $draft['fieldStates'][$address] ?? [];
            $owned = ($meta['rule'] ?? null) === self::BORDER_VEHICLE_RULE && ($meta['status'] ?? null) === 'linked';
            if (!$owned && (!Conditions::missing($arrival[$key] ?? null) || in_array($meta['status'] ?? null, ['manual', 'selected'], true))) continue;
            if ($key === 'country' && Conditions::missing($draft['transports'][$rows['arrival']]['registration'] ?? null)) continue;
            $value = $border[$key] ?? null;
            if (Conditions::missing($value)) { if ($owned) { $draft['transports'][$rows['arrival']][$key] = null; $draft['fieldStates'][$address] = DeclarationDate::meta('unknown'); } continue; }
            $draft['transports'][$rows['arrival']][$key] = $value;
            $draft['fieldStates'][$address] = [...DeclarationDate::meta('linked'), 'rule' => self::BORDER_VEHICLE_RULE, 'needsReview' => true, 'evidenceIds' => $draft['fieldStates'][Draft::address('transport', $border['id'], $key)]['evidenceIds'] ?? []];
        }
    }

    /** Road transport code by vehicle composition; 31 when the vehicles are not known yet. */
    public static function roadMode(array $vehicles): string
    {
        if ($vehicles === []) return '31';
        $trailers = max(array_map(fn(array $parts): int => count($parts) - 1, $vehicles));
        return $trailers === 0 ? '30' : ($trailers === 1 ? '31' : '32');
    }

    /** Road modes 30, 31 and 32 are one kind of transport; the other codes are each their own kind. */
    private static function modeKind(string $mode): string
    {
        return in_array($mode, ['30','31','32'], true) ? 'road' : $mode;
    }

    /**
     * A default fills an empty field the user has not set (status "profile", or "rule" with the given rule name).
     * Values owned by the same rule follow their inputs; any other value is left alone.
     */
    private static function fill(array &$draft, string $scope, ?string $id, string $key, mixed $value, string $status = 'profile', ?string $rule = null): void
    {
        $address = Draft::address($scope, $id, $key);
        $meta = $draft['fieldStates'][$address] ?? [];
        $current = $scope === 'declaration' ? ($draft['declaration'][$key] ?? null) : null;
        $collection = ['goods' => 'goods', 'transport' => 'transports'][$scope] ?? null;
        if ($collection !== null) foreach ($draft[$collection] as $row) if ($row['id'] === $id) $current = $row[$key] ?? null;
        $owned = $rule !== null && ($meta['rule'] ?? null) === $rule && in_array($meta['status'] ?? null, ['profile','rule','linked'], true);
        if (!$owned && (!Conditions::missing($current) || in_array($meta['status'] ?? null, ['manual','selected'], true))) return;
        if ($value === null) {
            if (!$owned) return;
            $status = 'unknown';
        }
        if ($scope === 'declaration') $draft['declaration'][$key] = $value;
        else foreach ($draft[$collection] as &$row) if ($row['id'] === $id) $row[$key] = $value;
        unset($row);
        $draft['fieldStates'][$address] = [...DeclarationDate::meta($status), ...($rule !== null && $value !== null ? ['rule' => $rule] : [])];
    }

    /** DTS seller and buyer are always the consignor (graph 2) and the consignee (graph 8); the calculation page has no editor for them. */
    public const DTS_PARTY_LINKS = ['seller' => 'consignor', 'buyer' => 'consignee'];
    private static function dtsParties(array &$draft): void
    {
        $roles = array_column($draft['parties'] ?? [], 'role');
        foreach ($draft['parties'] ?? [] as $index => $party) {
            $target = self::DTS_PARTY_LINKS[$party['role'] ?? ''] ?? null;
            if ($target === null || !in_array($target, $roles, true)) continue;
            $draft['parties'][$index]['sameAsRole'] = $target;
            $draft['fieldStates'][Draft::address('party', $party['id'], 'sameAsRole')] = DeclarationDate::meta('rule');
        }
    }

    private static function set(array &$draft,string $scope,?string $id,string $key,mixed $value,string $status):void
    {
        if($scope==='declaration')$draft['declaration'][$key]=$value;
        else foreach($draft['goods'] as &$row)if($row['id']===$id)$row[$key]=$value;
        unset($row);
        $draft['fieldStates'][Draft::address($scope,$id,$key)]=DeclarationDate::meta($status);
    }
}
