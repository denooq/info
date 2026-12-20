<?php
declare(strict_types=1);
namespace Customs\Export;

use Brick\Math\BigDecimal as D;
use Brick\Math\RoundingMode as R;
use Customs\Domain\Registry;
use Customs\Http\ApiError;

final class XmlProfiles
{
    public static function profile(string $kind):array { return json_decode(file_get_contents(dirname(__DIR__,2).'/resources/xml-profiles/'.$kind.'.v1.json'),true,512,JSON_THROW_ON_ERROR); }
    public function requireSupported(array $snapshot):void
    {
        $d=$snapshot['data']['draft'];$unsupported=[];
        // The Keden header takes the clearing office from graph 30 (CustomsOfficeCode is mandatory in Keden).
        if(($d['keden']['officeCode']??null)===null)throw new ApiError('XML_OFFICE_REQUIRED','Для XML укажите таможенный орган места хранения в графе 30.',422,['address'=>'declaration/_/locationOfficeCode']);
        foreach(['specificationsApplicable','referenceApplicable','deferment'] as $key)if($d['declaration'][$key]===true)$unsupported[]='declaration/_/'.$key;
        // DTS graph 7б/7в: the sample XML has the relation indicator only.
        if(($d['declaration']['dtsRelatedParties']??null)===true)$unsupported[]='declaration/_/dtsRelatedParties';
        // Graph 2: the foreign AEO number (g2_2) has no element in the sample XML.
        if(\Customs\Domain\PartyText::foreignAeo((string)($d['graphTexts'][\Customs\Domain\CompactGraphs::address('2',null)]['value']??''))[1]!==null)$unsupported[]=\Customs\Domain\CompactGraphs::address('2',null);
        // Graph 21 after transit holds only the vehicle count; the sample XML has the full vehicle details (Q21).
        if(\Customs\Domain\CompactGraphs::transitShort($d))$unsupported[]=\Customs\Domain\CompactGraphs::address('21',null);
        // Graph 29: several crossing points have one office element in the sample XML.
        if(count(array_filter(preg_split('/\R/u',(string)($d['graphTexts'][\Customs\Domain\CompactGraphs::address('29',null)]['value']??''))?:[],fn($line)=>trim($line)!==''))>1)$unsupported[]=\Customs\Domain\CompactGraphs::address('29',null);
        // Graph 30 kind 52: the vehicles of storage (g30_4) have no element in the sample XML.
        if((string)($d['declaration']['locationCode']??'')===\Customs\Domain\CompactGraphs::LOCATION_VEHICLE)$unsupported[]='declaration/_/locationVehicles';
        foreach($d['goods'] as $g) {
            foreach(['hasQuota','hasPreviousDocument','hasPreference'] as $key)if(($g[$key]??null)===true)$unsupported[]='goods/'.$g['id'].'/'.$key;
            if (($g['dutyFormula']??'advalorem')!=='advalorem') $unsupported[]='goods/'.$g['id'].'/dutyFormula';
        }
        foreach($snapshot['data']['calculation']['items'] as $g)foreach(['deductionValue','indirectValue'] as $key)if(!D::of($g[$key])->isZero())$unsupported[]='goods/'.$g['id'].'/'.$key;
        if($unsupported!==[])throw new ApiError('XML_BRANCH_UNSUPPORTED','Эти данные требуют веток XML, которых нет в предоставленном образце. Расчёт сохранён; формат можно расширить после получения XSD.',422,['addresses'=>$unsupported]);
    }
    public function serialize(array $snapshot):array
    {
        $this->requireSupported($snapshot);
        $files=['declaration.xml'=>$this->declaration($snapshot),'customs-value-declaration.xml'=>$this->valuation($snapshot)];
        (new XmlProfileValidator())->validate($files,$snapshot);
        return $files;
    }
    private function declaration(array $snapshot):string
    {
        $x=new XmlDocument(self::profile('dt'));$d=$snapshot['data']['draft'];$c=$snapshot['data']['calculation'];$v=$d['declaration'];
        $root=$x->root;$gd=$x->add($root,'gdgdc:GoodsDeclaration');
        $x->add($gd,'csdo:EDocCode','R.055');$x->add($gd,'csdo:EDocId',$snapshot['declarationId']);$x->add($gd,'csdo:EDocDateTime',$v['signatureDate'].'T00:00:00+05:00');
        $x->add($gd,'casdo:DeclarationKindCode',$v['kind']);$x->add($gd,'casdo:CustomsProcedureCode',$v['procedure'],['codeListId'=>'2002']);$x->add($gd,'casdo:EDocIndicatorCode',$v['format']);
        $x->add($gd,'csdo:PageQuantity',$c['sheetCount']);$x->add($gd,'casdo:GoodsQuantity',$c['goodsCount']);$x->add($gd,'casdo:CargoQuantity',$c['packageCount']);
        $this->subject($x,$gd,'cacdo:DeclarantDetails',$this->party($d,'declarant'),true);
        $s=$x->add($gd,'cacdo:GDGoodsShipmentDetails');
        foreach(['DepartureCountryDetails'=>'dispatchCountry','DestinationCountryDetails'=>'destinationCountry','TradeCountryDetails'=>'tradeCountry'] as $name=>$key)$this->country($x,$s,$name,$v[$key],$name!=='TradeCountryDetails');
        $delivery=$x->add($s,'cacdo:DeliveryTermsDetails');$x->add($delivery,'casdo:DeliveryTermsCode',$v['deliveryCode'],['codeListId'=>'2014']);$x->add($delivery,'casdo:PlaceName',$v['deliveryPlace']);
        $this->amount($x,$s,'CAValueAmount',$c['totals']['invoiceTotal'],$v['invoiceCurrency']);
        // Graphs 8 and 9 equal to graph 14 are not repeated: the element carries only EqualIndicator = 1 (Решение № 257, DT-08, DT-09).
        $same14=$this->sameAs14($snapshot);
        foreach(['ConsignorDetails'=>['consignor',null],'ConsigneeDetails'=>['consignee','8'],'FinancialSettlementSubjectDetails'=>['financial','9']] as $name=>[$role,$graph]) {
            if($graph!==null&&in_array($graph,$same14,true)){$x->add($x->add($s,'cacdo:'.$name),'casdo:EqualIndicator','1');continue;}
            $this->subject($x,$s,'cacdo:'.$name,$this->party($d,$role),$role==='consignor');
        }
        $this->amount($x,$s,'CustomsValueAmount',$c['totals']['customsValue'],'KZT');
        $origins=array_unique(array_column($d['goods'],'originCountry'));if(count($origins)===1)$this->country($x,$s,'OriginCountryDetails',array_values($origins)[0]);
        $nature=$x->add($s,'cacdo:TransactionNatureDetails');$x->add($nature,'casdo:TransactionNatureCode',$v['transactionCode']);$x->add($nature,'casdo:TransactionFeatureCode',$v['transactionFeature']);
        $consignment=$x->add($s,'cacdo:GDConsignmentDetails');$x->add($consignment,'casdo:ContainerIndicator',$v['container']);
        foreach(['BorderTransportDetails'=>'border','ArrivalDepartureTransportDetails'=>'arrival'] as $name=>$stage)foreach($d['transports'] as $t)if($t['stage']===$stage){
            $transport=$x->add($consignment,'cacdo:'.$name);$x->add($transport,'csdo:UnifiedTransportModeCode',$t['mode'],['codeListId'=>'2004']);$x->add($transport,'casdo:RegistrationNationalityCode',$t['country'],['codeListId'=>'2021']);
            $registrations=array_values(array_filter(array_map('trim',preg_split('/[;\n]+/u',$t['registration']))));
            $x->add($transport,'casdo:TransportMeansQuantity',count($registrations));
            foreach($registrations as $i=>$registration){$tr=$x->add($transport,'cacdo:TransportMeansItemDetails');$x->add($tr,'csdo:ObjectOrdinal',$i+1);$x->add($tr,'csdo:TransportMeansRegId',$registration,['countryCode'=>$t['country'],'countryCodeListId'=>'2021']);$x->optional($tr,'casdo:TransportTypeCode',$t['transportType'],['codeListId'=>'2024']);}
        }
        $office=$x->add($consignment,'cacdo:BorderCustomsOfficeDetails');$x->add($office,'csdo:CustomsOfficeCode',$v['borderOfficeCode']);$x->optional($office,'csdo:CustomsOfficeName',$v['borderOfficeName']);$x->add($office,'csdo:UnifiedCountryCode',$v['borderOfficeCountry'],['codeListId'=>'2021']);
        $location=$x->add($s,'cacdo:GoodsLocationDetails');$x->add($location,'casdo:GoodsLocationCode',$v['locationCode'],['codeListId'=>'2013']);$register=$x->add($location,'cacdo:RegisterDocumentIdDetails');$x->add($register,'csdo:UnifiedCountryCode',$v['locationCountry'],['codeListId'=>'2021']);$x->add($register,'casdo:RegistrationNumberId',$v['locationRegistration']);
        foreach($d['goods'] as $i=>$g){
            $calc=$c['items'][$i];$item=$x->add($s,'cacdo:GDGoodsItemDetails');$x->add($item,'casdo:ConsignmentItemOrdinal',$i+1);$x->add($item,'csdo:CommodityCode',$g['commodityCode']);$x->add($item,'casdo:GoodsDescriptionText',$g['description']);
            foreach(['UnifiedGrossMassMeasure'=>'grossMass','UnifiedNetMassMeasure'=>'netMass'] as $name=>$key){$mass=D::of($g[$key]);$x->add($item,'csdo:'.$name,self::number($mass->toScale($mass->isLessThan('0.001')?6:3,R::HalfUp)),['measurementUnitCode'=>'166','measurementUnitCodeListId'=>'2016']);}
            // Graph 41: the quantity in the additional unit is an element of the goods item (filed DT of Keden).
            if(($g['additionalUnitRequired']??null)===true){$m41=$x->add($item,'cacdo:GoodsMeasureDetails');$x->add($m41,'casdo:GoodsMeasure',self::number(D::of((string)$g['additionalQuantity'])),['measurementUnitCode'=>(string)$g['additionalUnit'],'measurementUnitCodeListId'=>'2016']);}
            $x->add($item,'casdo:PageOrdinal',$calc['sheetOrdinal']);foreach($g['prohibitionCodes'] as $code)$x->add($item,'casdo:ProhibitionCode',$code);$x->add($item,'casdo:IPOCode',$g['intellectualPropertyCode']);
            $group=$x->add($item,'cacdo:GoodsItemGroupDetails');$x->add($group,'casdo:GoodsDescriptionText',$g['description']);$gi=$x->add($group,'cacdo:CommodityGroupItemDetails');
            $description=$x->add($gi,'cacdo:CommodityDescriptionDetails');
            foreach(['casdo:TradeMarkName'=>'tradeMark','csdo:ProductMarkName'=>'brand','csdo:ProductModelName'=>'model','csdo:ProductId'=>'article','csdo:ProductSortName'=>'grade','casdo:StandardName'=>'standard'] as $name=>$key)$x->optional($description,$name,$g[$key]);
            if($g['manufacturer']!==null){$m=$x->add($gi,'cacdo:ManufacturerDetails');$x->add($m,'csdo:SubjectName',$g['manufacturer']);}
            // Graph 31: the quantity of the description in its unit; without a known unit the net mass in kilograms.
            [$quantity,$unit]=self::descriptionMeasure($g);$measure=$x->add($gi,'cacdo:GoodsMeasureDetails');$x->add($measure,'casdo:GoodsMeasure',$quantity,['measurementUnitCode'=>$unit,'measurementUnitCodeListId'=>'2016']);
            // Graph 31 block 2: the package rows of the goods item (0 packaging, 1 tara, 2 pallets); without rows the code of the document name.
            $package=$x->add($item,'cacdo:CargoPackagePalletDetails');$x->add($package,'casdo:PackageAvailabilityCode',($g['noPackage']??false)===true?'0':'1');$x->add($package,'casdo:CargoQuantity',$g['packageQuantity']);
            $rows=\Customs\Domain\Graph31::packages($d,(string)$g['id']);
            if($rows===[]&&($g['noPackage']??false)!==true&&($code=\Customs\Domain\Graph31::packageCode(is_string($g['packageKind']??null)?$g['packageKind']:null))!==null)$rows=[['kind'=>'package','code'=>$code,'quantity'=>$g['packageQuantity']]];
            foreach($rows as $row){if(!is_string($row['code']??null))continue;$p=$x->add($package,'cacdo:PackagePalletDetails');$x->add($p,'casdo:InformationKindCode',['package'=>'0','tara'=>'1','pallet'=>'2'][$row['kind']]??'0');$x->add($p,'csdo:PackageKindCode',$row['code'],['codeListId'=>'2013']);$x->optional($p,'csdo:PackageQuantity',$row['quantity']??null);}
            // Graph 31: the containers of the goods item (local profile element, no official XSD was provided).
            if((array)($g['containerNumbers']??[])!==[]){$containers=$x->add($item,'cacdo:ContainerDetails');foreach($g['containerNumbers'] as $number)$x->add($containers,'casdo:ContainerId',$number);}
            $this->country($x,$item,'OriginCountryDetails',$g['originCountry'],true);
            $preference=$x->add($item,'cacdo:PreferenceDetails');foreach(['CustomsClearanceChargesPrefCode'=>'preferenceFee','CustomsDutyPrefCode'=>'preferenceDuty','ExcisePrefCode'=>'preferenceExcise','VATPrefCode'=>'preferenceVat'] as $name=>$key)$x->add($preference,'casdo:'.$name,$g[$key]==='ZZ'?'Z':$g[$key],['codeListId'=>'2008']);
            $procedure=$x->add($item,'cacdo:CustomsProcedureDetails');$x->add($procedure,'casdo:CustomsProcedureCode','40',['codeListId'=>'2002']);$x->add($procedure,'casdo:PreviousCustomsProcedureModeCode',$g['previousProcedure'],['codeListId'=>'2002']);$x->add($procedure,'casdo:GoodsMoveFeatureCode',$g['movementFeature'],['codeListId'=>'2003']);
            $this->amount($x,$item,'CAValueAmount',$g['invoiceValue'],$v['invoiceCurrency']);$this->amount($x,$item,'CustomsValueAmount',$calc['customsValue'],'KZT');$this->amount($x,$item,'StatisticValueAmount',$calc['statisticalValue'],'USD');$x->add($item,'casdo:ValuationMethodCode','1',['codeListId'=>'2005']);
            foreach(self::itemDocuments($d['documents'],(string)$g['id']) as $doc)$this->document($x,$item,'cacdo:PresentedDocDetails',$doc,true);
            // Graph 47 as filed: zero sums are not written; the fee is «S <МРП multiplier>» without a base; every row has the method «ИУ».
            foreach(self::payments($calc['payments']) as $payment){$p=$x->add($item,'cacdo:CustomsPaymentDetails');$x->add($p,'casdo:CustomsTaxModeCode',$payment['code'],['codeListId'=>'2010']);
                if($payment['code']==='1010'&&($multiplier=(string)($c['statutoryRules']['feeMultiplier']??''))!==''){$rate=$x->add($p,'cacdo:EffectiveCustomsRateDetails');$x->add($rate,'casdo:DutyTaxFeeRateKindCode','S');$x->add($rate,'casdo:DutyTaxFeeRateValue',self::number(D::of($multiplier)));}
                elseif($payment['rate']!==null){$x->add($p,'casdo:TaxBaseMeasure',self::number(D::of((string)$payment['base'])));$x->add($p,'csdo:UnifiedCurrencyN3Code','398',['codeListId'=>'2022']);$rate=$x->add($p,'cacdo:EffectiveCustomsRateDetails');$x->add($rate,'casdo:DutyTaxFeeRateKindCode','%');$x->add($rate,'casdo:DutyTaxFeeRateValue',self::number(D::of((string)$payment['rate'])));}
                $x->add($p,'casdo:DutyTaxFeeRateDate',$d['declaration']['calculationDate']);$x->add($p,'casdo:CustomsTaxPaymentFeatureCode','ИУ',['codeListId'=>'2011']);$this->amount($x,$p,'CAPaymentNAmount',self::number(D::of((string)$payment['amount'])),'398');
            }
        }
        foreach($d['payments'] as $p)if($v['paymentFactsAvailable']===true){$node=$x->add($s,'cacdo:GDFactPaymentDetails');$x->add($node,'casdo:CustomsTaxModeCode',$p['code'],['codeListId'=>'2010']);$x->add($node,'casdo:CAPaymentNAmount',(string)D::of($p['amount'])->toScale(0,R::HalfUp),['currencyCodeListId'=>'2022']);$doc=$x->add($node,'cacdo:GDPaymentDocDetails');$x->optional($doc,'csdo:DocCreationDate',$p['date']);$x->optional($doc,'casdo:PaymentDate',$p['date']);}
        if($v['representativeUsed']===true){$rep=$x->add($gd,'cacdo:SignatoryRepresentativeDetails');$r=$x->add($rep,'cacdo:RegisterDocumentIdDetails');$x->add($r,'casdo:RegistrationNumberId',$v['representativeRegistry']);$contract=$x->add($rep,'cacdo:RepresentativeContractDetails');if(($v['representativeContractNumber']??null)!==null){$x->add($contract,'csdo:DocName','ДОГОВОР');$x->add($contract,'csdo:DocId',$v['representativeContractNumber']);$x->optional($contract,'csdo:DocCreationDate',$v['representativeContractDate']??null);}}
        $this->signatory($x,$gd,$v);
        foreach($d['goods'] as $i=>$g){$ki=$x->add($root,'ccecd:KedenGoodsItemDetails');$x->add($ki,'ccecd:GoodsItemOrder',$i+1);}
        $x->add($root,'ccecd:CustomsOfficeCode',$d['keden']['officeCode']);$x->add($root,'ccecd:RateType',$d['keden']['rateType']);$f=$x->add($root,'ccecd:FillerInformation');foreach(['FillerType'=>'fillerType','FilledBy'=>'filledBy','PersonId'=>'personId'] as $name=>$key)if(($d['keden'][$key]??null)!==null)$x->add($f,'ccecd:'.$name,$d['keden'][$key]);
        return $x->bytes();
    }
    private function valuation(array $snapshot):string
    {
        $x=new XmlDocument(self::profile('dts'));$root=$x->root;$d=$snapshot['data']['draft'];$c=$snapshot['data']['calculation'];$v=$d['declaration'];
        $x->add($root,'csdo:EDocCode','R.038');$x->add($root,'csdo:EDocId',$snapshot['valueDeclarationId']);$x->add($root,'csdo:EDocDateTime',$v['signatureDate'].'T00:00:00+05:00');$x->add($root,'casdo:EDocIndicatorCode',$v['format']);$x->add($root,'casdo:ReferenceDocumentId',$snapshot['declarationId']);$x->add($root,'casdo:CVDFormCode','1');$x->add($root,'casdo:ValuationMethodCode','1',['codeListId'=>'2005']);
        foreach(['SellerDetails'=>'seller','BuyerDetails'=>'buyer','DeclarantDetails'=>'declarant'] as $name=>$role)$this->subject($x,$root,'cacdo:'.$name,$this->party($d,$role));
        $delivery=$x->add($root,'cacdo:DeliveryTermsDetails');$x->add($delivery,'casdo:DeliveryTermsCode',$v['deliveryCode'],['codeListId'=>'2014']);$x->add($delivery,'casdo:PlaceName',$v['deliveryPlace']);
        $method=$x->add($root,'cacdo:CVDMethod1Details');
        // DTS graphs 4, 5, 7-9 as in the filed DTS: the invoices (04021-04023, 04031) and the contracts (03011, 03012) of graph 44, then the answers «0»/«1».
        foreach(['PaymentInvoiceDetails'=>['04021','04022','04023','04031'],'ContractDetails'=>['03011','03012']] as $name=>$kinds)foreach($d['documents'] as $doc)if(in_array($doc['kind'],$kinds,true))$this->document($x,$method,'cacdo:'.$name,$doc,false);
        $yes=fn(string $key):string=>($v[$key]??null)===true?'1':'0';
        $x->add($x->add($method,'cacdo:BuyerSellerRelationDetails'),'casdo:RelationIndicator',$yes('dtsRelatedParties'));
        $restriction=$x->add($method,'cacdo:GoodsUseRestrictionDetails');$x->add($restriction,'casdo:RestrictionIndicator',$yes('dtsBuyerRestrictions'));$x->add($restriction,'casdo:ValueConditionIndicator',$yes('dtsSaleConditions'));
        $royalty=$x->add($method,'cacdo:BuyerSellerRoyaltyFeeDetails');$x->add($royalty,'casdo:RoyaltyContractIndicator',$yes('dtsRoyalties'));$x->add($royalty,'casdo:RoyaltyFeeIndicator',$yes('dtsRoyalties'));$x->add($royalty,'casdo:SubsequentResaleIndicator',$yes('dtsResaleProceeds'));
        $rate=$this->rate($d,$v['invoiceCurrency']);$usd=$this->rate($d,'USD');
        // PageOrdinal: every goods item of the filed DTS has sheet 2 (the additional sheet ДТС-2 kind), whatever its print sheet.
        foreach($d['goods'] as $i=>$g){$calc=$c['items'][$i];$item=$x->add($root,'cacdo:CVDGoodsItemDetails');$x->add($item,'casdo:ConsignmentItemOrdinal',$i+1);$x->add($item,'casdo:PageOrdinal','2');$x->add($item,'csdo:CommodityCode',$g['commodityCode']);$x->add($item,'casdo:ValuationMethodCode','1',['codeListId'=>'2005']);$this->amount($x,$item,'CustomsValueAmount',self::number(D::of($calc['customsValue'])),'KZT');$this->amount($x,$item,'CustomsValueAmount',self::number(D::of($calc['customsValueUsd'])),'USD');$this->amount($x,$item,'ExchangeRate',$usd,'KZT');
            $details=$x->add($item,'cacdo:CVDMethod1CalculationDetails');$basis=$x->add($details,'cacdo:Method1BasisCalculationDetails');$this->amount($x,$basis,'InvoicePriceAmount',self::number(D::of($g['invoiceValue'])),$v['invoiceCurrency']);$this->amount($x,$basis,'NationalInvoicePriceAmount',self::number(D::of($calc['nationalInvoiceValue'])),'KZT');$this->amount($x,$basis,'PriceCurrencyRate',$rate,$v['invoiceCurrency']);$this->amount($x,$basis,'TotalAmount',$calc['basisValue'],'KZT');$add=$x->add($details,'cacdo:Method1AddCostsDetails');
            // DTS graphs 11б (brokerage) and 17 (transport) per goods item, as in the filed DTS; the place of graph 17 has no field and is left out.
            $kinds=self::additions($c,(string)$g['id']);if(isset($kinds['sellingCommission']))$this->amount($x,$add,'BrokerageAmount',self::number(D::of($kinds['sellingCommission'])),'KZT');
            if(isset($kinds['freight']))$this->amount($x,$add,'TransportValueAmount',self::number(D::of($kinds['freight'])),'KZT');$this->amount($x,$add,'TotalAmount',self::number(D::of($calc['additionValue'])),'KZT');
        }
        $this->signatory($x,$root,$v);return $x->bytes();
    }
    /** $customsNumber: the filed DT of Keden marks the declarant and the consignor with CAUniqueCustomsNumberId «БИН» (KZ). */
    private function subject(XmlDocument $x,\DOMElement $parent,string $name,array $p,bool $customsNumber=false):void
    {
        $s=$x->add($parent,$name);$x->add($s,'csdo:SubjectName',$p['name']);$x->optional($s,'csdo:SubjectBriefName',$p['briefName']);if($customsNumber)$x->add($s,'casdo:CAUniqueCustomsNumberId','БИН',['countryCode'=>'KZ','countryCodeListId'=>'2021']);$x->optional($s,'csdo:TaxpayerId',$p['taxId']);
        $address=$x->add($s,'ccdo:SubjectAddressDetails');$x->add($address,'csdo:UnifiedCountryCode',$p['country'],['codeListId'=>'2021']);foreach(['RegionName'=>'region','CityName'=>'city','StreetName'=>'street'] as $name=>$key)$x->optional($address,'csdo:'.$name,$p[$key]);
    }
    /** Graph ids (8, 9) whose text equals graph 14 in the snapshot. */
    private function sameAs14(array $snapshot):array
    {
        $data=$snapshot['data'];
        return (new \Customs\Domain\CompactGraphs())->sameAs14([...$data,'dataRevision'=>$data['dataRevision']??($data['calculation']['dataRevision']??0),'evidence'=>$data['evidence']??[],'candidates'=>$data['candidates']??[]]);
    }
    private function party(array $draft,string $role,array $seen=[]):array { if(isset($seen[$role]))throw new ApiError('PARTY_LINK','Циклическая ссылка участника.');$seen[$role]=true;foreach($draft['parties'] as $p)if($p['role']===$role)return $p['sameAsRole']===null?$p:$this->party($draft,$p['sameAsRole'],$seen);throw new ApiError('PARTY_REQUIRED','Нет участника '.$role); }
    /** Graphs 15a, 17a and 34: the filed DT carries the short country name next to the code (classifier of Решение № 378). */
    private function country(XmlDocument $x,\DOMElement $p,string $name,string $code,bool $withName=false):void { $n=$x->add($p,'cacdo:'.$name);$x->add($n,'casdo:CACountryCode',$code,['codeListId'=>'2021']);if($withName)$x->optional($n,'casdo:ShortCountryName',(new \Customs\Domain\Classifiers())->country($code)['name']??null); }
    private function amount(XmlDocument $x,\DOMElement $p,string $name,string $amount,string $currency):void { $x->add($p,'casdo:'.$name,$amount,['currencyCode'=>$currency,'currencyCodeListId'=>'2022']); }
    private function document(XmlDocument $x,\DOMElement $p,string $name,array $d,bool $present):void { $n=$x->add($p,$name);$x->add($n,'csdo:DocKindCode',$d['kind'],['codeListId'=>'2009']);$x->add($n,'csdo:DocName',$d['name']);$x->add($n,'csdo:DocId',$d['number']);$x->optional($n,'csdo:DocCreationDate',$d['date']);if($present){$x->optional($n,'csdo:DocStartDate',$d['validFrom']);$x->optional($n,'csdo:DocValidityDate',$d['validUntil']);$v=$x->add($n,'cacdo:DocumentPresentingDetails');$x->add($v,'casdo:DocPresentKindCode',$d['presentationCode']);} }
    private function signatory(XmlDocument $x,\DOMElement $p,array $v):void { $n=$x->add($p,'cacdo:SignatoryPersonV2Details');$s=$x->add($n,'cacdo:SigningDetails');$f=$x->add($s,'ccdo:FullNameDetails');$x->add($f,'csdo:FirstName',$v['signatoryFirstName']);$x->optional($f,'csdo:MiddleName',$v['signatoryMiddleName']);$x->add($f,'csdo:LastName',$v['signatoryLastName']);$x->add($s,'csdo:PositionName',$v['signatoryPosition']);$comm=$x->add($s,'ccdo:CommunicationDetails');$x->optional($comm,'csdo:CommunicationChannelId',$v['signatoryContact']);$x->add($s,'casdo:SigningDate',$v['signatureDate']);if($v['authorityRequired']===true){$a=$x->add($n,'cacdo:PowerOfAttorneyDetails');$x->add($a,'csdo:DocName','ДОВЕРЕННОСТЬ');$x->add($a,'csdo:DocId',$v['authorityNumber']);$x->add($a,'csdo:DocCreationDate',$v['authorityDate']);$x->add($a,'csdo:DocValidityDate',$v['authorityValidUntil']);} }
    /** Additions of one goods item by cost kind in KZT (non-zero only). */
    public static function additions(array $calculation,string $goodsId):array
    {
        $sums=[];foreach($calculation['costs']??[] as $cost){$amount=$cost['allocations'][$goodsId]??null;if($amount===null||D::of((string)$amount)->isZero())continue;$sums[$cost['kind']]=(string)D::of($sums[$cost['kind']]??'0')->plus((string)$amount)->toScale(2);}
        return $sums;
    }
    /** A decimal as the filed DT writes it: no trailing zeros («834.21», «12975»). */
    public static function number(D $value):string { $v=$value->strippedOfTrailingZeros();return (string)($v->getScale()<0?$v->toScale(0):$v); }
    /** Graph 44: a document without goods ids covers every goods item. */
    public static function covers(array $document,string $goodsId):bool { $ids=(array)($document['goodsIds']??[]);return $ids===[]||in_array($goodsId,$ids,true); }
    /** Graph 44 of one goods item in the order of the filed DT: by document kind code, the list order within a kind. */
    public static function itemDocuments(array $documents,string $goodsId):array
    {
        $rows=[];foreach(array_values($documents) as $i=>$doc)if(self::covers($doc,$goodsId))$rows[]=[$doc['kind'],$i,$doc];
        usort($rows,fn(array $a,array $b):int=>[$a[0],$a[1]]<=>[$b[0],$b[1]]);
        return array_column($rows,2);
    }
    /** Graph 47 rows written to the XML: zero sums are left out, as in the print and the filed DT. */
    public static function payments(array $payments):array { return array_values(array_filter($payments,fn(array $p):bool=>!D::of((string)$p['amount'])->isZero())); }
    /** Graph 31 quantity of the description [quantity, unit code]; the net mass in kilograms when the unit is not in the classifier. */
    public static function descriptionMeasure(array $g):array
    {
        $quantity=$g['descriptionQuantity']??null;$unit=mb_strtoupper(trim(str_replace('.','',(string)($g['descriptionUnit']??''))));
        $aliases=['PCS'=>'796','PC'=>'796','PIECE'=>'796','PIECES'=>'796','ШТУК'=>'796','KG'=>'166','KGS'=>'166','L'=>'112','LTR'=>'112'];
        $code=$aliases[$unit]??null;
        if($code===null&&$unit!=='')foreach(Registry::resource('catalogs')['lists']['nomenclatureUnits']??[] as $row)if($unit===mb_strtoupper(str_replace('.','',(string)($row['symbol']??'')))||$unit===mb_strtoupper((string)($row['label']??'')))$code=(string)$row['code'];
        if($code!==null&&is_numeric((string)$quantity))return [self::number(D::of((string)$quantity)),$code];
        return [self::number(D::of((string)$g['netMass'])),'166'];
    }
    private function rate(array $d,string $currency):string { if($currency==='KZT')return '1';foreach($d['rates'] as $r)if($r['currency']===$currency)return (string)D::of($r['value'])->dividedBy($r['nominal'],12,R::HalfUp)->strippedOfTrailingZeros();throw new ApiError('RATE_REQUIRED','Нет курса '.$currency); }
}
