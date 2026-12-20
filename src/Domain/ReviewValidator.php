<?php
declare(strict_types=1);
namespace Customs\Domain;

use Brick\Math\BigDecimal;
use Customs\Http\ApiError;

final class ReviewValidator
{
    /** Graphs whose data feed the payment calculation (Calculator/TariffEngine); only their errors block the step. */
    public const CALCULATION_GRAPHS=['6','22','23','31','33','34','35','36','38','41','42'];
    /** Pseudo graph of the DTS questionnaire: its answers define the valuation method, so they block calculation. */
    public const DTS_GRAPH='DTS';
    /** Pseudo graph of the «Вопросы» tab: a question without an answer closes «Расчёт и печать». */
    public const FACTS_GRAPH='FACTS';
    private array $errors=[];

    public function validate(array $state): array
    {
        $this->errors=[]; $state['draft']=GraphDefaults::apply($state['draft']); $draft=$state['draft'];
        $registry=new Registry(); $graphs=new GraphRegistry(); $manifest=new GraphEditors();
        foreach((new CompactGraphs())->project($state) as $item) {
            $editor=$manifest->editor($item['graphId']);
            if($editor['readOnlyWhen'])continue;
            $graph=$graphs->graph($item['graphId']);
            if($item['error']!==null)$this->error($item['address'],$graph['id'],'GRAPH_FORMAT',$item['error']);
            if($item['status']==='conflict')$this->error($item['address'],$graph['id'],'CONFLICT','Выберите источник или подтвердите полный текст графы.');
            if(in_array($editor['editorKind'],['text','signature'],true) && $editor['requiredWhen'] && ($item['mirrorOf']??null)===null && (trim((string)$item['value'])===''||$item['value']===GraphProjection::UNAVAILABLE))$this->error($item['address'],$graph['id'],'REQUIRED','Заполните обязательную графу.');
            foreach($item['inputs'] as $input) {
                $f=$registry->field($input['fieldId']);$rows=$graphs->rows($draft,$graph,$f);
                if($graph['id']==='15')$rows=$graphs->rows($draft,$graphs->graph('15a'),$f);
                foreach($rows as $row)if(($f['scope']==='declaration'?null:$row['id'])===$input['entityId']) {
                    if($f['scope']==='goods'&&$item['entityId']!==null&&$row['id']!==$item['entityId'])continue;
                    $this->field($state,$f,$row,$input['address'],$graph['id'],$input['address'],$f['id']==='declaration.originCountry');
                }
            }
            if(in_array($editor['editorKind'],['code-text','popup-fields','blocks'],true))foreach($editor['typedBindings'] as $fieldId) {
                $f=$registry->field($fieldId);
                foreach($graphs->rows($draft,$graph,$f) as $row) {
                    if($f['scope']==='goods'&&$row['id']!==$item['entityId'])continue;
                    // Package rows of graph 31 are checked with their own goods item.
                    if($f['scope']==='package'&&($row['goodsId']??null)!==$item['entityId'])continue;
                    if($f['scope']==='declaration'&&$editor['editorKind']==='blocks')continue;
                    $address=Draft::address($f['scope'],$f['scope']==='declaration'?null:$row['id'],$f['key']);
                    $this->field($state,$f,$row,$address,$graph['id'],$item['address']);
                }
            }
        }
        if($draft['goods']===[])$this->error('goods','31','GOODS_REQUIRED','Добавьте хотя бы один товар.');
        // Graph 31: the container of a goods item is one of the shipment containers; with several, each item needs its own.
        $containers=(array)($draft['declaration']['containerNumbers']??[]);
        foreach($draft['goods'] as $g){
            $own=(array)($g['containerNumbers']??[]);$address=Draft::address('goods',$g['id'],'containerNumbers');
            if(array_diff($own,$containers)!==[])$this->error($address,'31','CONTAINER_UNKNOWN','Контейнера '.implode(', ',array_diff($own,$containers)).' нет в списке контейнеров поставки.');
            elseif(count($containers)>1&&$own===[])$this->warning($address,'31','CONTAINER_UNLINKED','Выберите контейнер товара.');
        }
        // Graph 31 block 2: a kind of packaging is chosen and each ticked kind has its rows.
        $kindTitles=['package'=>'Упаковка','pallet'=>'Поддон','tara'=>'Тара'];
        foreach($draft['goods'] as $g){
            $address=Draft::address('goods',$g['id'],'packageKinds');
            if(($g['noPackage']??false)!==true&&(array)($g['packageKinds']??[])===[])$this->error($address,'31','PACKAGE_KIND_REQUIRED','Выберите вид упаковки.');
            foreach((array)($g['packageKinds']??[]) as $kind)if(Graph31::packages($draft,$g['id'],$kind)===[])$this->error($address,'31','PACKAGE_KIND_EMPTY','«'.($kindTitles[$kind]??$kind).'»: добавьте упаковку: нажмите «+» или снимите отметку.');
        }
        if(($draft['declaration']['packageCount']??null)===null)$this->error('declaration/_/packageCount','6','PACKAGE_REQUIRED','Укажите общее количество грузовых мест (0 — для груза навалом, насыпью или наливом).',true,'VAL-06-04');
        $used=[];
        foreach($draft['goods'] as $g) {
            $a=CompactGraphs::address('31',$g['id']);
            foreach($g['sourceLineIds']??[] as $line) {
                if(!isset($draft['sourceLines'][$line])||isset($used[$line]))$this->error($a,'31','SOURCE_LINE','Проверьте состав товара: исходная строка отсутствует или повторяется; объедините повторы или разделите товар.');
                $used[$line]=true;
            }
            try{if($g['grossMass']!==null&&$g['netMass']!==null&&BigDecimal::of($g['netMass'])->isGreaterThan($g['grossMass']))$this->error('goods/'.$g['id'].'/grossMass','35','GROSS_LESS_THAN_NET','Вес брутто ('.$g['grossMass'].' кг) меньше веса нетто ('.$g['netMass'].' кг) в графе 38.');}catch(\Throwable){}
            $this->documents($state,$g['id']);
        }
        if(($draft['declaration']['dtsRelatedParties']??null)===true)foreach(['dtsRelationInfluence'=>'7б','dtsCloseToTestValue'=>'7в'] as $key=>$question)
            if(!is_bool($draft['declaration'][$key]??null))$this->error('declaration/_/'.$key,self::DTS_GRAPH,'REQUIRED','Ответьте на вопрос '.$question.' опросника ДТС.');
        $this->facts($draft);
        $this->header($draft);
        $this->parties($state);
        $this->vehicles($draft);
        $currency=$draft['declaration']['invoiceCurrency']??null;
        if($currency!==null&&$currency!=='KZT') {
            $rates=array_values(array_filter($draft['rates'],fn($r)=>$r['currency']===$currency));
            if(count($rates)!==1)$this->error('graph/23/_','23','RATE_REQUIRED','Нужен один курс '.$currency.' на дату составления. Получите курсы НБК или заполните ручной резерв.');
            foreach($rates as $rate) {
                if(($rate['date']??null)!==$draft['declaration']['signatureDate'])$this->error('graph/23/_','23','RATE_DATE','Курс должен соответствовать дате составления.');
                if(($rate['value']??null)===null||($rate['nominal']??null)===null)$this->error('graph/23/_','23','RATE_REQUIRED','Нет курса '.$currency.' на дату составления. Получите курс НБРК или, при сбое источника, введите курс вручную с обоснованием.');
            }
        }
        $this->reconcile($state);
        $blocking=count(array_filter($this->errors,fn($e)=>$e['severity']==='blocking'));
        return ['valid'=>$blocking===0,'errors'=>$this->errors,'count'=>count($this->errors),'blocking'=>$blocking,'warnings'=>count($this->errors)-$blocking,'registryVersion'=>GraphEditors::VERSION,'stage'=>'review'];
    }

    private function field(array $state,array $field,array $row,string $address,string $graphId,string $target,bool $force=false):void
    {
        if(in_array('calculated',$field['acquisition'],true)||isset($field['fixedValue']))return;
        $required=$force||Conditions::evaluate($field['requiredWhen'],$row);
        if(!$required&&is_array($field['requiredWhen']))return;
        if(isset($state['draft']['invalidInputs'][$address])){$this->error($target,$graphId,'VALUE',$state['draft']['invalidInputs'][$address]['message']);return;}
        $meta=$state['draft']['fieldStates'][$address]??[];$value=$row[$field['key']]??null;
        if(Conditions::missing($value)||$value===GraphProjection::UNAVAILABLE){
            if(($meta['conflict']??false)||($meta['needsReview']??false))$this->error($target,$graphId,'CONFLICT','Выберите источник или подтвердите значение в этой графе.');
            // VAL-30-01: the requisite that the kind of goods location needs (certificate, address or vehicles).
            if($required&&$field['id']==='declaration.dispatchCountry'){$this->error($target,$graphId,'REQUIRED','Укажите страну отправления по документам перевозки.',false,'VAL-15-03');return;}
            if($required&&$graphId==='30'&&is_array($field['requiredWhen'])){$this->error($target,$graphId,'REQUIRED','Заполните сведения о месте, доступном для контроля: '.mb_strtolower($field['label']).'.',false,'VAL-30-01');return;}
            if($required)$this->error($target,$graphId,'REQUIRED','Заполните обязательное значение графы.');return;}
        foreach((new Normalizer())->issues($field,$value) as $message) {
            $catalog=Registry::resource('catalogs')['fieldCatalogs'][$field['id']]??null;
            if(str_contains($message,'справочник')&&!in_array($catalog,Registry::COMPLETE_CATALOGS,true)&&$field['id']!=='goods.commodityCode'&&(in_array($meta['status']??'',['manual','selected'],true)||($meta['status']??'')==='nbk'))continue;
            // VAL-15-04: the code of graph 15 is not in the countries dictionary.
            if($field['id']==='declaration.dispatchCountry'&&str_contains($message,'справочник')){$this->error($target,$graphId,'VALUE','Выберите действующий код страны отправления.',false,'VAL-15-04');continue;}
            $this->error($target,$graphId,'VALUE',$message);
        }
    }

    private function documents(array $state,string $goodsId):void
    {
        $a=CompactGraphs::address('44',$goodsId);$draft=$state['draft'];$catalog=new Classifiers();
        $records=array_values(array_filter($draft['documents'],fn($r)=>($r['goodsIds']??[])===[]||in_array($goodsId,$r['goodsIds'],true)));
        foreach((new Registry())->data()['requiredDocuments'] as $required)if(!in_array($required['kind'],array_column($records,'kind'),true))$this->error($a,'44','DOCUMENT_REQUIRED','Укажите реквизиты '.$required['name'].' ('.$required['kind'].') в едином списке графы 44; файл повторно загружать не нужно.',false,'VAL-44-03');
        foreach($records as $record) {
            foreach(['kind','number','date','presentationCode','validFrom','validUntil'] as $key){$meta=$draft['fieldStates']['document/'.$record['id'].'/'.$key]??[];if(($meta['conflict']??false)||($meta['needsReview']??false))$this->error($a,'44','CONFLICT','Разрешите противоречие реквизитов документа '.$record['kind'].' в графе 44.');}
            $kind=$catalog->document($record['kind']??'',$draft['declaration']['signatureDate']);
            if(!$kind||!$kind['selectable'])$this->error($a,'44','DOCUMENT_KIND',$kind['unavailableReason']??'Нужен действующий официальный код вида документа.');
            // Record details are reported on the record row: "04021: не указана дата".
            $prefix='document/'.$record['id'].'/';$code=(string)($record['kind']??'');
            if(Conditions::missing($record['number']??null))$this->error($prefix.'number','44','DOCUMENT_NUMBER',$code.': не указан номер',false,'VAL-44-04');
            if(($record['dateRequired']??true)&&Conditions::missing($record['date']??null))$this->error($prefix.'date','44','DOCUMENT_DATE',$code.': не указана дата',false,'VAL-44-05');
            // Presentation 2 (registration) and 3 (commitment) need the registration or the basis and the term (g44_4) — stage 2 of the prod card.
            if(in_array($record['presentationCode']??null,['2','3'],true))$this->error($prefix.'presentationCode','44','DOCUMENT_PRESENTATION_BASIS',$code.': укажите регистрацию или обязательство и срок',false,'VAL-44-01');
            if(!in_array($record['presentationCode']??null,['0','1','2','3'],true))$this->error($prefix.'presentationCode','44','DOCUMENT_PRESENTATION',$code.': не указан код представления');
            foreach(['date','validFrom','validUntil'] as $key)if(!Conditions::missing($record[$key]??null))try{(new Normalizer())->date($record[$key]);}catch(ApiError){$this->error($prefix.$key,'44','DOCUMENT_DATE',$code.': проверьте календарную дату документа');}
            if(($record['validFrom']??null)!==null&&($record['validUntil']??null)!==null&&$record['validUntil']<$record['validFrom'])$this->error($a,'44','DOCUMENT_DATE','Окончание действия документа раньше начала.',false,'VAL-44-06');
            if(array_diff($record['goodsIds']??[],array_column($draft['goods'],'id'))||array_diff($record['documentIds']??[],array_keys($state['documents']??[])))$this->error($a,'44','LINK_INVALID','Документ связан с отсутствующим товаром или файлом.');
        }
    }

    /** The step to calculation: only errors of calculation graphs block it. */
    public function requireValid(array $state):void {$r=$this->validate($state);if(!$r['valid'])throw new ApiError('DECLARATION_INVALID','Заполните графы, участвующие в расчёте.',422,$r);}
    /** Export keeps the full check: warnings block it too. */
    public function requireComplete(array $state):void {$r=$this->validate($state);if($r['count']>0)throw new ApiError('DECLARATION_INVALID','Заполните все применимые обязательные исходные графы.',422,$r);}
    /** Cross-checks between graphs and documents: warnings that name both values and never block the calculation. */
    /** Origin certificates: СТ-1, form A, СТ-2, EAV, СТ-3, EAS, EAE, EAM. */
    private const ORIGIN_CERTIFICATES=['06011','06013','06017','06018','06019','06020','06021','06022'];

    private function reconcile(array $state):void
    {
        $draft=$state['draft'];
        // Graph 16 is computed from graph 34 (RULE-16-01). VAL-16-03: no goods item has an origin yet.
        if($draft['goods']!==[]&&CompactGraphs::originCountries($draft['goods'])===[])
            $this->error('graph/16/_','16','ORIGIN_REQUIRED','Страна происхождения не определена: укажите страну происхождения товаров в графе 34.');
        $destination=$draft['declaration']['destinationCountry']??null;
        foreach(self::otherSources($state,'declaration/_/destinationCountry',fn($v)=>strtoupper(trim((string)$v))===strtoupper((string)$destination)) as $source)
            $this->warning('declaration/_/destinationCountry','17','DESTINATION_NOT_KZ','В документе '.$source['document'].' страна назначения «'.$source['value'].'», в графе 17 — '.($destination??'не указана').'. Проверьте страну назначения.','VAL-17-03');
        $count=$draft['declaration']['packageCount']??null;
        if(is_int($count)) {
            $places=array_map(fn($g)=>$g['packageQuantity']??null,$draft['goods']);
            if($places!==[]&&array_filter($places,fn($p)=>!is_int($p))===[]&&array_sum($places)!==$count)
                $this->warning('declaration/_/packageCount','6','PACKAGE_MISMATCH','Графа 6 ('.$count.') не совпадает с суммой мест товаров в графе 31 ('.implode(' + ',$places).' = '.array_sum($places).').','VAL-06-01');
            foreach(self::otherSources($state,'declaration/_/packageCount',fn($v)=>(string)$v===(string)$count) as $source)
                $this->warning('declaration/_/packageCount','6','PACKAGE_MISMATCH','В документе '.$source['document'].' указано мест: '.$source['value'].', в графе 6 — '.$count.'.','VAL-06-03');
        }
        $this->massTotals($state);
        $this->invoice($state);
        // Graph 36: an origin certificate may allow a tariff preference instead of the default «ООООZОО».
        $kinds=array_map(fn($row)=>(string)($row['kind']??''),$state['draft']['documents']??[]);
        $certificates=array_values(array_intersect(self::ORIGIN_CERTIFICATES,$kinds));
        if($certificates!==[])$this->warning('graph/36/_','36','PREFERENCE_CHECK','Загружен сертификат происхождения ('.implode(', ',array_unique($certificates)).'): проверьте возможность тарифной преференции в графе 36.');
    }

    /**
     * Facts of the «Вопросы» tab (prod DT-Facts, section 7): a question without an answer and the answer «Неизвестно» both
     * close «Расчёт и печать»; «Неизвестно» puts the dependent graph to REVIEW until the answer changes.
     */
    private function facts(array $draft):void
    {
        foreach(Facts::unanswered($draft) as $key) {
            [$fact,$goodsId]=array_pad(explode(':',$key,2),2,null);$index=$goodsId===null?false:array_search($goodsId,array_column($draft['goods'],'id'),true);
            // A goods question (quota) is answered in graph 39 on «Товары»; the declaration questions on «Вопросы».
            if($goodsId!==null){$this->error('goods/'.$goodsId.'/hasQuota','39','FACT_REQUIRED','Ответьте на вопрос «'.Facts::DEFINITIONS[$fact]['question'].'» в графе 39.',true);continue;}
            $this->error('fact/'.$key,self::FACTS_GRAPH,'FACT_REQUIRED','Ответьте на вопрос «'.Facts::DEFINITIONS[$fact]['question'].'» на вкладке «Вопросы».');
        }
        $unknown=fn(string $what):string=>$what.': ответ «Неизвестно». Уточните ответ на вкладке «Вопросы».';
        if(Facts::value($draft,'container')==='unknown')$this->error('graph/19/_','19','FACT_UNKNOWN',$unknown('Пересечение границы в контейнере'),true);
        // VAL-19-01: the answer is not «в контейнере» but containers are still listed.
        if(Facts::value($draft,'container')!==null&&Facts::value($draft,'container')!=='yes'&&(($draft['containers']??[])!==[]||(array)($draft['declaration']['containerNumbers']??[])!==[]))$this->error('graph/19/_','19','CONTAINER_EXCLUDED','Проверьте способ перевозки и привязки контейнеров',false,'VAL-19-01');
        if(Facts::value($draft,'container')==='yes'&&(array)($draft['declaration']['containerNumbers']??[])===[])$this->error('graph/19/_','19','CONTAINER_REQUIRED','Товар перевозился в контейнере: добавьте номера контейнеров в графе 19.',true);
        if(Facts::value($draft,'delay')==='unknown')$this->error('graph/48/_','48','FACT_UNKNOWN',$unknown('Отсрочка или рассрочка платежей'),true);
        if(in_array(Facts::value($draft,'delay'),['deferral','installment'],true))$this->error('graph/48/_','48','DEFERMENT_UNSUPPORTED','Отсрочка и рассрочка платежей (графа 48) пока не оформляются в этой версии.',true);
        if(Facts::value($draft,'paid')==='unknown')$this->error('graph/B/_','B','FACT_UNKNOWN',$unknown('Подтверждение уплаты'),true);
        foreach($draft['goods'] as $g)if(Facts::value($draft,'quota',$g['id'])==='unknown')$this->error('goods/'.$g['id'].'/hasQuota','39','FACT_UNKNOWN','Квота на товар: ответ «Неизвестно». Уточните ответ в графе 39.',true);
    }

    /**
     * Header and graph 4 (prod DT-01, DT-07, DT-04): only the IM 40 electronic declaration is supported (VAL-01-01);
     * the feature of graph 7 must be a Kazakhstan feature for procedure 40 (VAL-07-01); a list needs at least one sheet (VAL-04-01).
     */
    /**
     * Graphs 18 and 21: the count before the colon must equal the vehicles of the text (VAL-18-01); after a confirmed
     * transit graph 21 holds only the number of vehicles (VAL-21-01).
     */
    private function vehicles(array $draft):void
    {
        $text=fn(string $id):?string=>is_string($draft['graphTexts'][CompactGraphs::address($id,null)]['value']??null)?$draft['graphTexts'][CompactGraphs::address($id,null)]['value']:null;
        $arrival=$text('18');
        if($arrival!==null&&preg_match('/^\s*(\d+)\s*:\s*([^,]+)/u',$arrival,$m)&&(int)$m[1]!==count(array_merge(...(CompactGraphs::vehicles($m[2])?:[[]]))))
            $this->error(CompactGraphs::address('18',null),'18','VEHICLE_COUNT','Проверьте число машин, прицепов или вагонов.',false,'VAL-18-01');
        $border=$text('21');
        if(CompactGraphs::transitShort($draft)&&$border!==null&&!preg_match('/^\s*\d+\s*$/',$border))
            $this->error(CompactGraphs::address('21',null),'21','TRANSIT_SHORT','Оставьте только количество транспортных средств на границе.',false,'VAL-21-01');
    }

    /** Party graphs: the same sub-field differs between documents (VAL-02-02, 08-02, 09-02, 14-02) — a warning shown only as the yellow graph. */
    private function parties(array $state):void
    {
        $titles=['2'=>'Отправитель / Экспортёр','8'=>'Получатель','9'=>'Лицо, ответственное за финансовое урегулирование','14'=>'Декларант'];
        $compact=new CompactGraphs();$graphs=new GraphRegistry();
        foreach($titles as $id=>$title)if($compact->sourceConflict($state,$graphs->graph((string)$id)))$this->error(CompactGraphs::address((string)$id,null),(string)$id,'SOURCE_CONFLICT','Сверьте источники для «'.$title.'»',false,'VAL-'.str_pad((string)$id,2,'0',STR_PAD_LEFT).'-02');
    }

    private function header(array $draft):void
    {
        $d=$draft['declaration'];
        if(($d['kind']??null)!=='ИМ'||($d['procedure']??null)!=='40')$this->error('declaration/_/procedure','1','PROCEDURE_UNSUPPORTED','Проверьте форму, направление и статус товаров: поддерживается декларация ИМ 40.',true,'VAL-01-01');
        if(($d['referenceApplicable']??null)===true) {
            $codes=array_column(Registry::resource('catalogs')['lists']['features']??[],'code');
            if(Conditions::missing($d['referenceNumber']??null))$this->error('declaration/_/referenceNumber','7','FEATURE_REQUIRED','Выберите особенность декларирования или снимите отметку в графе 7.',true,'VAL-07-01');
            elseif(!in_array($d['referenceNumber'],$codes,true))$this->error('declaration/_/referenceNumber','7','FEATURE_INVALID','Выберите особенность декларирования для РК.',true,'VAL-07-01');
        }
        foreach($draft['documents'] as $record){$sheets=$record['listSheets']??null;if($sheets!==null&&(!is_int($sheets)||$sheets<1))$this->error('document/'.$record['id'].'/listSheets','4','LIST_SHEETS','Проверьте число листов приложенных перечней.',true,'VAL-04-01');}
    }

    /** Sum of graph 35 against the waybill gross, sum of graph 38 against the packing list net. */
    private function massTotals(array $state):void
    {
        $draft=$state['draft'];
        $proposal=GrossDistribution::proposal($draft);
        if($proposal!==null)$this->warning('declaration/_/grossMassTotal','35','GROSS_DISTRIBUTION','Вес брутто по товарам не указан. Общий вес брутто '.$proposal['total'].' кг можно распределить пропорционально весу нетто: '.implode(' / ',$proposal['values']).' кг.');
        foreach(['grossMass'=>['grossMassTotal','35','GROSS_TOTAL_MISMATCH','брутто','транспортной накладной'],'netMass'=>['netMassTotal','38','NET_TOTAL_MISMATCH','нетто','упаковочного листа']] as $key=>[$totalKey,$graphId,$code,$name,$source]) {
            $total=$draft['declaration'][$totalKey]??null;
            $sum=self::sum(array_map(fn($g)=>$g[$key]??null,$draft['goods']));
            if($total===null||$sum===null)continue;
            try{$differs=!BigDecimal::of((string)$total)->isEqualTo($sum);}catch(\Throwable){continue;}
            if($differs)$this->warning('declaration/_/'.$totalKey,$graphId,$code,'Сумма веса '.$name.' товаров в графе '.$graphId.' ('.MassNormalizer::format($sum).' кг) не совпадает с весом '.$name.' '.$source.' ('.MassNormalizer::format($total).' кг).');
        }
    }

    /** Graph 22: the contract price currency, and the sum of graph 42 against the invoice total (goods only, no separately invoiced transport). */
    private function invoice(array $state):void
    {
        $declaration=$state['draft']['declaration'];
        $currency=$declaration['invoiceCurrency']??null;
        if($currency!==null)foreach(self::otherSources($state,'declaration/_/invoiceCurrency',fn($v)=>strtoupper(trim((string)$v))===strtoupper((string)$currency)) as $source)
            $this->warning('declaration/_/invoiceCurrency','22','CURRENCY_MISMATCH','В документе '.$source['document'].' валюта '.$source['value'].', в графе 22 — '.$currency.' (валюта цены договора). Проверьте валюту контракта и инвойса.');
        $total=$declaration['invoiceTotal']??null;
        if($total===null)return;
        foreach($state['sourceValues']['declaration/_/invoiceTotal']??[] as $source) {
            try{$differs=!BigDecimal::of((string)$source['value'])->isEqualTo((string)$total);}catch(\Throwable){continue;}
            if($differs)$this->warning('declaration/_/invoiceTotal','22','INVOICE_TOTAL_MISMATCH','Сумма граф 42 ('.$total.') не совпадает с итогом в документе '.$source['document'].' ('.$source['value'].').');
        }
    }

    /** Sum of decimal values; null when one of them is missing or not a number. */
    public static function sum(array $values):?BigDecimal
    {
        if($values===[])return null;
        $sum=BigDecimal::zero();
        foreach($values as $value){if($value===null||$value==='')return null;try{$sum=$sum->plus((string)$value);}catch(\Throwable){return null;}}
        return $sum;
    }

    /** @return list<array{document:string,value:string}> verified values of other documents for the address that differ from the current one */
    public static function otherSources(array $state,string $address,callable $same):array
    {
        $result=[];
        foreach($state['candidates']??[] as $candidate) {
            if(($candidate['address']??null)!==$address||($candidate['valid']??false)!==true||$same($candidate['value']))continue;
            $names=[];foreach($candidate['evidenceIds']??[] as $id){$name=$state['evidence'][$id]['documentName']??null;if(is_string($name)&&!in_array($name,$names,true))$names[]=$name;}
            $result[]=['document'=>$names===[]?'без имени':implode(', ',$names),'value'=>is_scalar($candidate['value'])?(string)$candidate['value']:json_encode($candidate['value'],JSON_UNESCAPED_UNICODE)];
        }
        return $result;
    }

    private function warning(string $address,string $graphId,string $code,string $message,?string $rule=null):void { $severity='warning';$entry=compact('address','graphId','code','message','severity');if($rule!==null)$entry['rule']=$rule;if(!in_array($entry,$this->errors,true))$this->errors[]=$entry; }
    private function error(string $address,string $graphId,string $code,string $message,bool $blocking=false,?string $rule=null):void { $severity=$blocking||in_array($graphId,[...self::CALCULATION_GRAPHS,self::DTS_GRAPH,self::FACTS_GRAPH],true)?'blocking':'warning';$entry=compact('address','graphId','code','message','severity');if($rule!==null)$entry['rule']=$rule;if(!in_array($entry,$this->errors,true))$this->errors[]=$entry; }
}
