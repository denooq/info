<?php
declare(strict_types=1);
namespace Customs\Domain;

use Customs\Http\ApiError;

final class GraphEdits
{
    public function edit(array $state, string $graphId, ?string $entityId, mixed $value, ?string $candidateId = null): array
    {
        $editor = (new GraphEditors())->editor($graphId);
        if ($editor['readOnlyWhen'] || $editor['textBinding'] === null) throw new ApiError('FIELD_READ_ONLY','Эта графа не редактируется как текст.',422);
        $item = (new CompactGraphs())->item($state,$graphId,$entityId);
        $evidence = [];
        if ($candidateId !== null) {
            $choice = array_column($item['choices'],null,'id')[$candidateId] ?? null;
            if ($choice === null) throw new ApiError('CANDIDATE_FIELD','Предложение отсутствует или относится к другой графе.',422);
            $value = $choice['value']; $evidence = $choice['evidenceIds'];
        }
        if (!is_string($value) || mb_strlen($value) > 20000) throw new ApiError('GRAPH_VALUE','Введите текст графы допустимой длины.',422);
        // Graph 21 after a confirmed transit: only the number of vehicles at the border (RULE-21-01, DT-21 §8).
        $short = $graphId === '21' && CompactGraphs::transitShort($state['draft']);
        if ($short && $candidateId === null && !preg_match('/^\d{1,3}$/', trim($value))) throw new ApiError('GRAPH_FORMAT','После транзита укажите только количество транспортных средств на границе.',422);
        $value = trim($value); $address = CompactGraphs::address($graphId,$entityId);
        $state['draft']['graphTexts'][$address] = ['value'=>$value,'status'=>$candidateId === null?'manual':'selected','evidenceIds'=>$evidence,'reviewedCandidateIds'=>array_column($item['choices'],'id'),'editorVersion'=>GraphEditors::VERSION,'error'=>null];
        if(($choice['kind']??null)==='manual')$state['draft']['graphTexts'][$address]['status']='manual';
        // Graph 29: a suggested office of the consignee city sets the office fields too.
        if ($graphId === '29' && isset($choice['officeCode'])) {
            [, , $officeName] = array_map('trim', explode(';', $value, 3)) + [null, null, null];
            foreach (['borderOfficeCode' => $choice['officeCode'], 'borderOfficeCountry' => 'KZ', 'borderOfficeName' => $officeName] as $key => $fieldValue) {
                $state['draft']['declaration'][$key] = $fieldValue;
                $state['draft']['fieldStates']['declaration/_/' . $key] = [...DeclarationDate::meta('selected'), 'candidateId' => $candidateId];
            }
        }
        // Graph 29 (DT-29 §8): offices chosen in the lookup, one point per line «code; KZ; name»; the first point fills the office fields.
        if ($graphId === '29' && !isset($choice['officeCode'])) {
            $first = array_values(array_filter(array_map('trim', preg_split('/\R/u', $value) ?: [])))[0] ?? '';
            [$code, , $officeName] = array_map('trim', explode(';', $first, 3)) + [null, null, null];
            $known = array_column(Registry::resource('catalogs')['lists']['customsOffices'], 'label', 'code');
            if ($first !== '' && isset($known[$code])) {
                foreach (['borderOfficeCode' => $code, 'borderOfficeCountry' => 'KZ', 'borderOfficeName' => $officeName ?? $known[$code]] as $key => $fieldValue) {
                    $state['draft']['declaration'][$key] = $fieldValue;
                    $state['draft']['fieldStates']['declaration/_/' . $key] = [...DeclarationDate::meta($candidateId === null ? 'manual' : 'selected'), 'candidateId' => $candidateId];
                }
            }
        }
        if (isset(GraphCodecs::HINTS[$graphId]) && !$short) {
            try { $state = $graphId==='44'&&isset($choice['recordId']) ? (new GraphCodecs())->documentChoice($state,$choice['recordId'],$choice['recordValues'],$entityId) : (new GraphCodecs())->parse($state,$graphId,$entityId,$value); }
            catch (ApiError $error) { $state['draft']['graphTexts'][$address]['error']=$error->getMessage(); }
            // Graphs 18/21 show the recomputed vehicle count: "944AKU11/994AQQ11, KZ" is saved as "2:944AKU11/994AQQ11, KZ".
            if (in_array($graphId,['18','21'],true) && $state['draft']['graphTexts'][$address]['error']===null) {
                foreach ($state['draft']['transports'] as $row) if (($row['stage'] ?? null) === ($graphId === '18' ? 'arrival' : 'border')) $state['draft']['graphTexts'][$address]['value'] = CompactGraphs::vehicleText($row,$graphId);
            }
        }
        return $state;
    }

    /** Drops the own text of a mirroring graph (9, 14, 21) so that it repeats its source graph again. */
    public function mirror(array $state, string $graphId): array
    {
        if (!isset(CompactGraphs::MIRRORS[$graphId])) throw new ApiError('GRAPH_REQUEST','Эта графа не повторяет другую графу.',422);
        unset($state['draft']['graphTexts'][CompactGraphs::address($graphId,null)]);
        return $state;
    }
}
