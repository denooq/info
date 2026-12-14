<?php
declare(strict_types=1);
namespace Customs\Domain;

use Brick\Math\BigDecimal;
use Customs\Http\ApiError;

final class Entities
{
    public function __construct(private readonly Registry $registry) {}

    public function change(array $state, array $request): array
    {
        $scope = $request['scope'] ?? '';
        if (!in_array($scope, ['goods','document','cost','rate','payment','container','package'], true)) throw new ApiError('ENTITY_SCOPE','Этот раздел нельзя изменять как список.');
        $model = new Draft($this->registry); $d =& $state['draft'];
        $collection = $model->collection($scope);
        $action = $request['action'] ?? 'add';
        if ($scope === 'document' && in_array($action,['required','record'],true)) {
            $kind=$request['kind']??null;
            if(!is_string($kind))throw new ApiError('REQUIRED_DOCUMENT_KIND','Выберите официальный вид документа.',422);
            $catalog=new Classifiers();$official=$catalog->requireDocument($kind,$catalog->version());
            if($action==='required'&&!in_array($kind,array_column($this->registry->data()['requiredDocuments'],'kind'),true))throw new ApiError('REQUIRED_DOCUMENT_KIND','Этот вид документа не входит в обязательные формы.',422);
            if(!is_string($request['fieldId']??null))throw new ApiError('REQUIRED_DOCUMENT_FIELD','Укажите поле документа.',422);
            $field=$this->registry->field($request['fieldId']);
            if($field['scope']!=='document' || in_array($field['key'],['kind','dateRequired'],true) || !array_key_exists('value',$request))throw new ApiError('REQUIRED_DOCUMENT_FIELD','Заполните реквизит выбранного документа.',422);
            $id=null;
            if($action==='record'&&isset($request['recordId'])) {
                foreach($d['documents'] as $document)if($document['id']===$request['recordId']&&$document['kind']===$kind){$id=$document['id'];break;}
                if($id===null)throw new ApiError('DOCUMENT_RECORD_UNKNOWN','Запись документа не найдена или относится к другому виду.',422);
            } elseif($action==='record'&&isset($request['fileId'])) {
                $fileId=$request['fileId'];$file=$state['documents'][$fileId]??null;
                if(!is_string($fileId)||!is_array($file)||($file['documentKind']??null)!==$kind)throw new ApiError('DOCUMENT_FILE_KIND','Выберите прикреплённый файл выбранного вида документа.',422);
                foreach($d['documents'] as $document)if(in_array($fileId,$document['documentIds']??[],true)){$id=$document['id'];break;}
                if($id===null) {
                    if(count($d['documents'])>=200)throw new ApiError('ENTITY_LIMIT','Достигнут лимит строк раздела.');
                    $id='document-'.bin2hex(random_bytes(8));$dateRequired=true;
                    foreach(Registry::resource('catalogs')['lists']['documentKinds'] as $entry)if($entry['code']===$kind)$dateRequired=$entry['dateRequired'];
                    $d['documents'][]=['id'=>$id,...$model->row('document'),'kind'=>$kind,'name'=>$official['name'],'dateRequired'=>$dateRequired,'documentIds'=>[$fileId],'goodsIds'=>count($d['goods'])===1?[$d['goods'][0]['id']]:[],'classifierVersion'=>$catalog->version()];
                    foreach(['kind','dateRequired'] as $key)$d['fieldStates'][Draft::address('document',$id,$key)]=DeclarationDate::meta('profile');
                }
            } else {
                foreach($d['documents'] as $document)if($document['kind']===$kind){$id=$document['id'];break;}
            }
            if($id===null) {
                if(count($d['documents'])>=200)throw new ApiError('ENTITY_LIMIT','Достигнут лимит строк раздела.');
                $id='document-'.bin2hex(random_bytes(8));$dateRequired=true;
                foreach(Registry::resource('catalogs')['lists']['documentKinds'] as $entry)if($entry['code']===$kind)$dateRequired=$entry['dateRequired'];
                $fileIds=array_keys(array_filter($state['documents'],fn($file)=>($file['documentKind']??null)===$kind));
                $d['documents'][]=['id'=>$id,...$model->row('document'),'kind'=>$kind,'name'=>$official['name'],'dateRequired'=>$dateRequired,'documentIds'=>$fileIds,'goodsIds'=>count($d['goods'])===1?[$d['goods'][0]['id']]:[],'classifierVersion'=>$catalog->version(),'_displayKey'=>'proposed-'.$kind];
                foreach(['kind','dateRequired'] as $key)$d['fieldStates'][Draft::address('document',$id,$key)]=DeclarationDate::meta('profile');
            }
            if($action==='record')return (new GraphCodecs())->documentField($state,$id,$field['id'],$request['value']);
            return $model->edit($state,$field['id'],$id,$request['value']);
        } elseif ($action === 'add') {
            if (count($d[$collection]) >= 200) throw new ApiError('ENTITY_LIMIT','Достигнут лимит строк раздела.');
            $id = $scope.'-'.bin2hex(random_bytes(8));
            $row = ['id'=>$id,...$model->row($scope)];
            if($scope==='document'&&isset($request['kind'])) {
                $catalog=new Classifiers();$official=$catalog->requireDocument($request['kind'],$request['version']??$catalog->version());
                $row['kind']=$official['code'];$row['name']=$official['name'];$row['dateRequired']=true;$row['classifierVersion']=$catalog->version();
                foreach(Registry::resource('catalogs')['lists']['documentKinds'] as $kind)if($kind['code']===$row['kind'])$row['dateRequired']=$kind['dateRequired'];
                $row['goodsIds']=count($d['goods'])===1?[$d['goods'][0]['id']]:[];
            }
            if($scope==='rate'){$row['date']=$d['declaration']['signatureDate']??$d['declaration']['calculationDate'];$d['fieldStates']['rate/'.$id.'/date']=DeclarationDate::meta('linked');}
            if ($scope === 'container') {
                // Graph 19: a new container starts with the codes «сведения отсутствуют» until the user chooses them.
                foreach (['lengthCode','sizeCode','typeCode'] as $key) { $row[$key]=Graph31::UNKNOWN_CODE; $d['fieldStates'][Draft::address('container',$id,$key)]=DeclarationDate::meta('profile'); }
            }
            if ($scope === 'package') {
                $goodsId=$request['goodsId']??null; $kind=$request['kind']??null;
                if (!in_array($goodsId,array_column($d['goods'],'id'),true) || !in_array($kind,Graph31::PACKAGE_KINDS,true)) throw new ApiError('PACKAGE_TARGET','Укажите товар и вид упаковки.',422);
                $row['goodsId']=$goodsId; $row['kind']=$kind;
            }
            if ($scope === 'goods') {
                $line = 'manual-'.bin2hex(random_bytes(8));
                $d['sourceLines'][$line] = ['id'=>$line,'origin'=>'manual','quote'=>'Строка, добавленная вручную'];
                $row['sourceLineIds'] = [$line];
            }
            $d[$collection][] = $row;
        } elseif ($action === 'remove') {
            $id = $request['id'] ?? '';
            if (!in_array($id,array_column($d[$collection],'id'),true)) throw new ApiError('ENTITY_UNKNOWN','Строка не найдена.');
            $d[$collection] = array_values(array_filter($d[$collection],fn($r)=>$r['id']!==$id));
            foreach (['goods'=>'goodsIds'] as $type=>$key) if ($type===$scope) {
                foreach (['goods','documents','costs'] as $list) foreach ($d[$list] as &$r) if (isset($r[$key])) $r[$key]=array_values(array_diff($r[$key],[$id]));
                unset($r);
            }
            if ($scope === 'goods') $d['packages']=array_values(array_filter($d['packages']??[],fn($r)=>($r['goodsId']??null)!==$id));
            if ($scope === 'container') Graph31::removeContainer($d);
            foreach ($state['candidates'] as $key=>$c) if ($c['entityId']===$id) unset($state['candidates'][$key]);
            foreach ($d['fieldStates'] as $key=>$v) if (str_starts_with($key,$scope.'/'.$id.'/')) unset($d['fieldStates'][$key]);
            foreach ($d['entityAliases'] as $key=>$v) if ($v===$id) unset($d['entityAliases'][$key]);
        } elseif ($scope === 'cost' && $action === 'allocations') {
            $row =& $model->entity($d,'cost',$request['id']??null);
            if (!is_array($request['allocations']??null)||count($request['allocations'])>200) throw new ApiError('ALLOCATION','Нужны доли расходов.');
            $row['allocations']=[];
            foreach ($request['allocations'] as $id=>$amount) {
                if (!in_array($id,array_column($d['goods'],'id'),true)||!is_string($amount)) throw new ApiError('ALLOCATION','Неверная ссылка или сумма доли.');
                $row['allocations'][$id]=(new Normalizer())->value(['type'=>'decimal'], $amount,null,'');
            }
        } elseif ($scope === 'goods' && $action === 'split') {
            $row =& $model->entity($d,'goods',$request['id']??null);
            $lines=$request['sourceLineIds']??[];
            if (!is_array($lines)||$lines===[]||array_diff($lines,$row['sourceLineIds'])||count($lines)>=count($row['sourceLineIds'])) throw new ApiError('GROUP_SPLIT','Выберите часть исходных строк для отделения.');
            $new=['id'=>'goods-'.bin2hex(random_bytes(8)),...$model->row('goods')];
            foreach (['commodityCode','originCountry','description'] as $key) $new[$key]=$row[$key];
            $new['sourceLineIds']=$lines;
            $row['sourceLineIds']=array_values(array_diff($row['sourceLineIds'],$lines));
            // No speculative allocation of totals: both groups require explicit input and confirmation.
            foreach (['grossMass','netMass','invoiceValue','packageQuantity','groupConfirmed','additionalQuantity','dutyQuantity','tariffConfirmed'] as $key) $row[$key]=null;
            $d['goods'][]=$new;
        } elseif ($scope === 'goods' && $action === 'merge') {
            $ids=$request['ids']??[];
            if (!is_array($ids)||count(array_unique($ids))<2||array_diff($ids,array_column($d['goods'],'id'))) throw new ApiError('GROUP_SELECTION','Выберите минимум два существующих товара.');
            if (($request['confirmed']??false)!==true||!in_array($request['mode']??'', ['sum','same-item'],true)) throw new ApiError('GROUP_CONFIRM','Укажите, это отдельные строки для суммирования или повторные сведения об одном товаре.');
            $selected=array_values(array_filter($d['goods'],fn($g)=>in_array($g['id'],$ids,true)));
            $merged=$selected[0];
            foreach (['commodityCode','originCountry','previousProcedure','movementFeature','preferenceDuty','preferenceVat','vatRate','prohibitionCodes',...array_diff(TariffEngine::OPERANDS,['dutyQuantity'])] as $key) {
                $values=[];
                foreach ($selected as $g) if (!Conditions::missing($g[$key]??null)) $values[json_encode($g[$key])]=true;
                if (count($values)>1) throw new ApiError('GROUP_INCOMPATIBLE','Не совпадают классификация, происхождение или меры: '.$this->registry->field('goods.'.$key)['label']);
            }
            foreach ($this->registry->fields() as $f) if ($f['scope']==='goods') {
                $key=$f['key']; $values=array_column($selected,$key);
                if (in_array($key,['sourceLineIds'],true)) $merged[$key]=array_values(array_unique(array_merge(...$values)));
                elseif (in_array($key,['grossMass','netMass','invoiceValue','additionalQuantity','dutyQuantity'],true)) {
                    if ($request['mode']==='sum') $merged[$key]=in_array(null,$values,true)?null:(string)array_reduce($values,fn($s,$v)=>$s->plus($v),BigDecimal::zero());
                    elseif (count(array_unique(array_filter($values,fn($v)=>$v!==null)))>1) $merged[$key]=null;
                    else $merged[$key]=array_values(array_filter($values,fn($v)=>$v!==null))[0]??null;
                } elseif (($merged[$key]??null)===null) foreach ($values as $v) if ($v!==null) { $merged[$key]=$v; break; }
            }
            $merged['groupConfirmed']=null; $merged['packageQuantity']=null; $merged['tariffConfirmed']=false;
            $d['goods']=array_values(array_filter($d['goods'],fn($g)=>!in_array($g['id'],$ids,true)));
            $d['goods'][]=$merged;
            foreach (['documents','costs'] as $list) foreach ($d[$list] as &$r) if (array_intersect($r['goodsIds'],$ids)) $r['goodsIds']=array_values(array_unique([...array_diff($r['goodsIds'],$ids),$merged['id']]));
            unset($r);
            // Move candidates to the surviving group and require a new explicit choice.
            foreach ($state['candidates'] as &$c) if (in_array($c['entityId'],$ids,true)) {
                $c['entityId']=$merged['id']; $f=$this->registry->field($c['fieldId']);
                $c['address']=Draft::address('goods',$merged['id'],$f['key']);
            }
            unset($c);
            foreach ($d['fieldStates'] as $key=>$meta) foreach ($ids as $id) if (str_starts_with($key,'goods/'.$id.'/')) unset($d['fieldStates'][$key]);
            foreach ($this->registry->fields() as $f) if ($f['scope']==='goods') $d['fieldStates'][Draft::address('goods',$merged['id'],$f['key'])]=['status'=>'manual','candidateId'=>null,'evidenceIds'=>[],'conflict'=>false,'needsReview'=>false];
            // Graph 31 block 2: the merged item takes its package rows again from its package names, and its kinds from them.
            unset($d['fieldStates'][Draft::address('goods',$merged['id'],'packageKinds')], $d['goods'][array_key_last($d['goods'])]['_packagesSeeded']);
            foreach ($d['entityAliases'] as $key=>$id) if (in_array($id,$ids,true)) $d['entityAliases'][$key]=$merged['id'];
        } else throw new ApiError('ENTITY_ACTION','Неизвестное действие со строкой.');
        $state['draft']=DeclarationDate::defaults($state['draft'],time());
        return $state;
    }
}
