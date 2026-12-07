<?php
declare(strict_types=1);

namespace Customs\Documents;

use Customs\Config;
use Customs\Http\ApiError;
use Customs\Storage\SessionStore;

final class Uploads
{
    public function __construct(private readonly Config $config, private readonly SessionStore $store) {}

    public function receive(string $sessionId, array $upload, int $revision, bool $userActivity = false, ?string $kind = null): array
    {
        if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $limit = in_array($upload['error'] ?? null, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);
            throw new ApiError($limit ? 'FILE_LIMIT' : 'UPLOAD_FAILED', $limit ? 'Превышен лимит загрузки PHP/приложения.' : 'Не удалось загрузить файл целиком.');
        }
        if (!is_string($upload['tmp_name'] ?? null) || !is_uploaded_file($upload['tmp_name']) || !is_string($upload['name'] ?? null)) throw new ApiError('UPLOAD_FAILED', 'Неверная загрузка файла.');
        return $this->addFromPath($sessionId, $upload['tmp_name'], $upload['name'], $revision, $userActivity, $kind);
    }

    /**
     * Local tests and HTTP receive() supply a local path; never expose this method with a client path.
     * Without a kind the file waits for automatic splitting and classification; with a kind (code of the document
     * classifier, chosen on the documents step) it becomes one document of that kind.
     */
    public function addFromPath(string $sessionId, string $sourcePath, string $name, int $revision, bool $userActivity = false, ?string $kind = null): array
    {
        $name = preg_replace('/[\x00-\x1F\x7F]/u', '', basename(str_replace('\\', '/', $name))) ?: 'document';
        if (mb_strlen($name) > 240) throw new ApiError('FILE_NAME', 'Слишком длинное имя файла.');
        $this->store->read($sessionId);
        $lock = fopen($this->config->get('runtime_dir') . '/heavy.lock', 'c+b');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            if (is_resource($lock)) fclose($lock);
            throw new ApiError('PROCESSING_BUSY', 'Обработка занята. Повторите загрузку через несколько секунд.', 503);
        }
        $destination = null;
        $committed = false;
        try {
            $info = (new Inspector($this->config))->inspect($sourcePath, $name);
            $id = bin2hex(random_bytes(16));
            $destination = $this->store->documentPath($sessionId, $id, $info['extension']);
            $state = $this->store->mutate($sessionId, $revision, function (array $state) use ($id, $sourcePath, $name, $info, $destination, $kind): array {
                UploadGroups::requireMutable($state);
                $identity=['groupId'=>null,'documentKind'=>null,'classifierVersion'=>null];
                if($kind!==null){$catalog=new \Customs\Domain\Classifiers();$official=$catalog->requireDocument($kind,$catalog->version());$identity=['groupId'=>null,'documentKind'=>$official['code'],'classifierVersion'=>$catalog->version()];}
                if (count($state['documents']) >= $this->config->get('max_files')) throw new ApiError('FILE_COUNT_LIMIT', 'Превышен лимит количества файлов.');
                $total = array_sum(array_column($state['documents'], 'size'));
                $pages = array_sum(array_column($state['documents'], 'pages'));
                if ($total + $info['size'] > $this->config->get('max_session_bytes')) throw new ApiError('SESSION_SIZE_LIMIT', 'Превышен общий размер документов сессии.');
                if ($pages + $info['pages'] > $this->config->get('max_pages')) throw new ApiError('PAGE_LIMIT', 'Превышен общий лимит страниц сессии.');
                $used = $this->runtimeSize();
                $free = disk_free_space($this->config->get('runtime_dir'));
                if ($used + $info['size'] > $this->config->get('max_runtime_bytes') || ($free !== false && $free < $info['size'] + 10_485_760)) throw new ApiError('STORAGE_LIMIT', 'Недостаточно места во временном хранилище.', 503);
                if (!copy($sourcePath, $destination)) throw new ApiError('STORAGE_ERROR', 'Не удалось сохранить загруженный файл.', 503);
                @chmod($destination, 0600);
                $state['documents'][$id] = ['id' => $id, 'name' => $name, 'mime' => $info['mime'], 'size' => $info['size'], 'pages' => $info['pages'], 'hash' => $info['hash'], 'storageName' => basename($destination), 'extension' => $info['extension'], 'status' => 'pending', 'error' => null,...$identity];
                // On the documents step a new file waits for "Далее"; before the first run it is part of the upload.
                $processed = in_array($state['phase'], ['documents','reviewing','calculation','calculated'], true);
                $state['phase'] = $processed ? 'documents' : 'uploading';
                if ($kind !== null) $state = Intake::withUserBlock($state, $id, $identity['documentKind']);
                return Intake::markPending($state);
            },true,$userActivity);
            $committed = true;
            return $state;
        } finally {
            if (!$committed && $destination !== null && is_file($destination)) @unlink($destination);
            flock($lock, LOCK_UN); fclose($lock);
        }
    }

    public function remove(string $sessionId, string $documentId, int $revision, bool $userActivity = false): array
    {
        $directory=$this->store->directory($sessionId);
        $this->store->mutate($sessionId, $revision, function (array $state) use ($documentId,$directory): array {
            UploadGroups::requireMutable($state);
            if (!isset($state['documents'][$documentId])) throw new ApiError('DOCUMENT_NOT_FOUND', 'Документ не найден.', 404);
            return $this->withoutDocuments($state,[$documentId],$directory);
        },true,$userActivity);
        $this->store->cleanupDeletedFiles($sessionId);
        return $this->store->read($sessionId);
    }

    /** Deletes one listed document (block); the file goes too once none of its documents is listed. */
    public function removeBlock(string $sessionId, string $blockId, int $revision, bool $userActivity = false): array
    {
        $directory=$this->store->directory($sessionId);
        $this->store->mutate($sessionId,$revision,function(array $state)use($blockId,$directory):array {
            UploadGroups::requireMutable($state);
            [$state,$fileId]=Intake::removeBlock($state,$blockId);
            if($fileId!==null&&isset($state['documents'][$fileId]))$state=$this->withoutDocuments($state,[$fileId],$directory);
            if($state['phase']!=='uploading')$state['phase']='documents';
            return $state;
        },true,$userActivity);
        $this->store->cleanupDeletedFiles($sessionId);
        return $this->store->read($sessionId);
    }

    private function withoutDocuments(array $state,array $ids,string $directory):array
    {
        if($ids===[])return $state;
        $pending=$state['pendingFileCleanup']??[];
        foreach($ids as $id) {
            $name=$state['documents'][$id]['storageName']??'';
            if(is_string($name)&&preg_match('/^[a-f0-9]{32}\.(pdf|jpg|png|xlsx)$/D',$name))$pending[]='documents/'.$name;
            if(preg_match('/^[a-f0-9]{32}$/D',$id))foreach(glob($directory.'/ocr/'.$id.'-*') as $path)$pending[]='ocr/'.basename($path);
            unset($state['documents'][$id]);
        }
        foreach(glob($directory.'/ocr/mapping-*') as $path)$pending[]='ocr/'.basename($path);
        $state['pendingFileCleanup']=array_values(array_unique($pending));
        $removed=[];
        foreach($state['evidence'] as $key=>$evidence)if(in_array($evidence['documentId']??null,$ids,true)){$removed[]=$key;unset($state['evidence'][$key]);}
        $model=new \Customs\Domain\Draft(new \Customs\Domain\Registry());
        foreach($state['candidates'] as $key=>&$candidate) {
            $affected=array_intersect($candidate['documentIds']??[],$ids)!==[]||array_intersect($candidate['evidenceIds']??[],$removed)!==[];
            if(!$affected)continue;
            $candidate['documentIds']=array_values(array_diff($candidate['documentIds']??[],$ids));
            $candidate['evidenceIds']=array_values(array_diff($candidate['evidenceIds']??[],$removed));
            $candidate['rawValues']=array_values(array_filter($candidate['rawValues']??[],fn($r)=>!in_array($r['evidenceId']??null,$removed,true)));
            if($candidate['evidenceIds']===[]||(($candidate['origin']??'')==='tnved'&&$candidate['documentIds']===[])){unset($state['candidates'][$key]);continue;}
            [$scope,$entityId]=explode('/',$candidate['address'],3);$row=&$model->entity($state['draft'],$scope,$entityId==='_'?null:$entityId);$ranks=[];
            foreach($candidate['evidenceIds'] as $evidenceId){$kind=$state['evidence'][$evidenceId]['documentKind']??null;if($kind!==null){$rank=\Customs\Domain\GraphSources::rank($candidate['fieldId'],$row,$kind);if($rank!==null)$ranks[]=$rank;}}
            if($ranks!==[])$candidate['rank']=min($ranks);unset($row);
        }
        unset($candidate);
        foreach($state['draft']['fieldStates'] as $address=>&$field) {
            $affected=array_intersect($field['evidenceIds']??[],$removed)!==[]||(($field['candidateId']??null)!==null&&!isset($state['candidates'][$field['candidateId']]));
            $field['evidenceIds']=array_values(array_diff($field['evidenceIds']??[],$removed));
            $field['reviewedCandidateIds']=array_values(array_filter($field['reviewedCandidateIds']??[],fn($id)=>isset($state['candidates'][$id])));
            if(!$affected)continue;
            if(in_array($field['status']??'',['manual','selected'],true)) {
                if(!isset($state['candidates'][$field['candidateId']??''])){$field['status']='manual';$field['candidateId']=null;}
            } elseif($field['evidenceIds']===[]) {
                [$scope,$entityId,$key]=explode('/',$address,3);$row=&$model->entity($state['draft'],$scope,$entityId==='_'?null:$entityId);$row[$key]=null;unset($row);
                $field=array_replace($field,['status'=>'unknown','candidateId'=>null,'conflict'=>false,'needsReview'=>true]);
            }
        }
        unset($field);
        foreach($state['draft']['documents'] as &$record)$record['documentIds']=array_values(array_diff($record['documentIds']??[],$ids));unset($record);
        foreach($state['draft']['packages'] as &$package)if(isset($package['evidenceIds']))$package['evidenceIds']=array_values(array_diff($package['evidenceIds'],$removed));unset($package);
        foreach($state['draft']['sourceLines'] as $key=>$line)if(in_array($line['evidenceId']??null,$removed,true))unset($state['draft']['sourceLines'][$key]);
        foreach($state['draft']['goods'] as &$goods) {
            $goods['sourceLineIds']=array_values(array_intersect($goods['sourceLineIds']??[],array_keys($state['draft']['sourceLines'])));
            if(($state['draft']['declaration']['sourcePackageCount']??null)===null&&($state['draft']['fieldStates']['goods/'.$goods['id'].'/packageQuantity']['status']??'')==='linked')$goods['packageQuantity']=null;
        }
        unset($goods);
        foreach($state['draft']['entityAliases'] as $key=>$alias)foreach($ids as $id)if(str_contains($key,':'.$id.':')){unset($state['draft']['entityAliases'][$key]);break;}
        foreach($state['tnvedQueries']??[] as $goodsId=>$queries)foreach($queries as $key=>$query)if(array_intersect($query['evidenceIds']??[],$removed)!==[])unset($state['tnvedQueries'][$goodsId][$key]);
        foreach($state['jobs'] as $key=>$job)if($job['kind']==='mapping'||in_array($job['documentId']??null,$ids,true))unset($state['jobs'][$key]);
        // Graph 44 records of the file's documents go with it; the remaining set is mapped again on "Далее".
        $records=array_map(Intake::recordId(...),Intake::blockIdsOf($state,$ids));
        $state['draft']['documents']=array_values(array_filter($state['draft']['documents'],fn($row)=>!in_array($row['id'],$records,true)));
        foreach(array_keys($state['draft']['fieldStates']) as $address)foreach($records as $record)if(str_starts_with($address,'document/'.$record.'/'))unset($state['draft']['fieldStates'][$address]);
        $state=Intake::markPending(Intake::forgetFiles($state,$ids));
        unset($state['mappingProgress']);$state['mappingIssues']=[];$state['error']=null;
        // After the first run deletions happen on the documents step, which "Далее" leaves (also with no files left).
        $processed=in_array($state['phase'],['documents','reviewing','calculation','calculated'],true);
        $state['phase']=$processed?'documents':'uploading';
        $state=(new \Customs\AI\CandidateMerger(new \Customs\Domain\Registry()))->reconcile($state);
        return (new \Customs\Domain\TariffDefaults())->apply($state);
    }

    private function runtimeSize(): int
    {
        $size = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->config->get('runtime_dir'), \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && !$file->isLink()) $size += $file->getSize();
        }
        return $size;
    }
}
