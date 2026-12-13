<?php
declare(strict_types=1);
namespace Customs\Domain;

use Brick\Math\BigDecimal;

final class GraphDefaults
{
    /** DTS questionnaire 7a, 8a, 8b, 9a, 9b: the broker answers "No" unless told otherwise; 7b and 7c follow a "Yes" in 7a. */
    public const DTS_DEFAULT_NO = ['dtsRelatedParties','dtsBuyerRestrictions','dtsSaleConditions','dtsRoyalties','dtsResaleProceeds'];

    public static function apply(array $draft): array
    {
        self::set($draft,'declaration',null,'destinationCountry','KZ','profile');
        self::set($draft,'declaration',null,'goodsCount',count($draft['goods']),'rule');
        $origins=CompactGraphs::originCountries($draft['goods']);
        self::set($draft,'declaration',null,'originCountry',count($origins)===1?$origins[0]:null,'rule');
        self::fill($draft,'declaration',null,'transactionCode','010');
        self::fill($draft,'declaration',null,'transactionFeature','00');
        self::transport($draft);
        foreach (self::DTS_DEFAULT_NO as $key) self::fill($draft,'declaration',null,$key,false);
        if (($draft['declaration']['dtsRelatedParties'] ?? null) !== true) foreach (['dtsRelationInfluence','dtsCloseToTestValue'] as $key) $draft['declaration'][$key] = null;
        self::dtsParties($draft);
        $sourceCount=$draft['declaration']['sourcePackageCount']??null;$sourceMeta=$draft['fieldStates']['declaration/_/sourcePackageCount']??[];
        $sourceId='package-recognized-count';$autoIndex=null;
        foreach($draft['packages'] as $i=>$package)if($package['id']===$sourceId&&($package['_fromCount']??false))$autoIndex=$i;
        if(is_int($sourceCount)&&$sourceCount>0&&!($sourceMeta['conflict']??false)&&!($sourceMeta['needsReview']??false)&&($draft['packages']===[]||$autoIndex!==null)) {
            $package=['id'=>$sourceId,'label'=>'Места поставки','quantity'=>$sourceCount,'kind'=>null,'_fromCount'=>true,'evidenceIds'=>$sourceMeta['evidenceIds']??[]];
            if($autoIndex===null)$draft['packages'][]=$package;else $draft['packages'][$autoIndex]=$package;
            $draft['declaration']['shipmentPackageIds']=array_values(array_unique([...($draft['declaration']['shipmentPackageIds']??[]),$sourceId]));
            if(count($draft['goods'])===1&&($draft['goods'][0]['packageIds']??[])===[])$draft['goods'][0]['packageIds']=[$sourceId];
        } elseif($autoIndex!==null) $draft['packages'][$autoIndex]['quantity']=null;
        $total=BigDecimal::zero();$complete=$draft['goods']!==[];
        foreach($draft['goods'] as $i=>$goods) {
            self::set($draft,'goods',$goods['id'],'ordinal',$i+1,'rule');
            self::fill($draft,'goods',$goods['id'],'previousProcedure','00');
            self::fill($draft,'goods',$goods['id'],'movementFeature','000');
            self::fill($draft,'goods',$goods['id'],'intellectualPropertyCode','N');
            self::fill($draft,'goods',$goods['id'],'hasQuota',false);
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
                    foreach($preferenceKeys as $key)if(in_array($draft['goods'][$goodsIndex][$key]??null,['ОО','Z'],true)){$draft['goods'][$goodsIndex][$key]=null;$draft['fieldStates']['goods/'.$goods['id'].'/'.$key]=DeclarationDate::meta('unknown');}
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
            $linkedQuantity=($draft['fieldStates']['goods/'.$goods['id'].'/packageQuantity']['status']??'')==='linked';
            if(count($draft['goods'])===1&&is_int($sourceCount)&&$sourceCount>0&&(($draft['goods'][0]['packageQuantity']??null)===null||$linkedQuantity)&&($draft['goods'][0]['packageIds']??[])===[$sourceId])self::set($draft,'goods',$goods['id'],'packageQuantity',$sourceCount,'linked');
            if(($goods['invoiceValue']??null)===null)$complete=false;
            else try{$total=$total->plus($goods['invoiceValue']);}catch(\Throwable){$complete=false;}
        }
        self::set($draft,'declaration',null,'invoiceTotal',$complete?(string)$total:null,'rule');
        $byId=array_column($draft['packages'],null,'id');$count=0;$complete=($draft['declaration']['shipmentPackageIds']??[])!==[];
        foreach(array_unique($draft['declaration']['shipmentPackageIds']??[]) as $id) {
            if(!isset($byId[$id])||!is_int($byId[$id]['quantity'])||$byId[$id]['quantity']<1){$complete=false;continue;}
            $count+=$byId[$id]['quantity'];
        }
        self::set($draft,'declaration',null,'packageCount',$complete?$count:null,'rule');
        return $draft;
    }
    /** Graph 36 for standard import of non-excise goods without preferences: «ООООZОО» (Cyrillic О, Latin Z). */
    public const PLAIN_PREFERENCE = ['preferenceFee'=>'ОО','preferenceDuty'=>'ОО','preferenceExcise'=>'Z','preferenceVat'=>'ОО'];
    /** Road documents (CMR, other road waybill, TIR carnet) and the air waybill fix the transport mode of graphs 25/26. */
    public const ROAD_DOCUMENTS = ['02015','02016','02024'];
    public const AIR_DOCUMENTS = ['02017'];
    private const TRANSPORT_RULE = 'transport_document';

    /** Graphs 25/26 from the transport documents; graph 19 "no container" for road transport. */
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
        foreach ($draft['transports'] as $row) {
            self::fill($draft, 'transport', $row['id'], 'mode', $mode, $status, self::TRANSPORT_RULE);
            if (($row['stage'] ?? null) === 'border') $border = $row['id'];
        }
        $borderMode = null;
        foreach ($draft['transports'] as $row) if ($row['id'] === $border) $borderMode = $row['mode'] ?? null;
        self::fill($draft, 'declaration', null, 'container', $borderMode === '31' ? false : null, 'rule', self::TRANSPORT_RULE);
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
        $owned = $rule !== null && ($meta['rule'] ?? null) === $rule && in_array($meta['status'] ?? null, ['profile','rule'], true);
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
