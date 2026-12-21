<?php
declare(strict_types=1);

namespace Customs\Http;

use Customs\Config;
use Customs\Storage\SessionStore;

final class Application
{
    private SessionStore $store;
    private ?AuthController $auth = null;

    public function __construct(private readonly Config $config, ?SessionStore $store = null, private readonly ?\Customs\Rates\NationalBankClient $bank = null, private readonly ?\Customs\Auth\EdsVerifier $edsVerifier = null)
    {
        $this->store = $store ?? new SessionStore($config);
    }

    public function handle(string $method, string $path): array|Download|PdfResponse|FileResponse
    {
        if (str_starts_with($path, '/api/auth/')) return $this->auth()->handle($method, $path);
        // Everything below needs a login; /api/health and the page itself are served before Application.
        $login = $this->auth()->requireLogin($method, $path);
        return $this->handleWork($method, $path, $login);
    }

    private function auth(): AuthController
    {
        return $this->auth ??= new AuthController($this->config, $this->store, $this->edsVerifier);
    }

    private function handleWork(string $method, string $path, array $login): array|Download|PdfResponse|FileResponse
    {
        if ($method === 'GET' && $path === '/api/registry') {
            return ['fields' => (new \Customs\Domain\Registry())->data(), 'catalogs' => \Customs\Domain\Registry::resource('catalogs'), 'rules' => $this->resource('rules'), 'graphs'=>(new \Customs\Domain\GraphRegistry())->data(), 'editors'=>(new \Customs\Domain\GraphEditors())->data()];
        }
        if($method==='GET' && $path==='/api/classifiers/documents') {
            $query=$_GET['q']??'';$offset=filter_var($_GET['offset']??0,FILTER_VALIDATE_INT);$limit=filter_var($_GET['limit']??40,FILTER_VALIDATE_INT);
            if(!is_string($query)||mb_strlen($query)>500||$offset===false||$limit===false)throw new ApiError('CLASSIFIER_QUERY','Укажите строку поиска, offset и limit.',422);
            return (new \Customs\Domain\Classifiers())->documents($query,$offset,$limit,\Customs\Domain\DeclarationDate::today($this->store->now()));
        }
        if($method==='GET' && $path==='/api/classifiers/tnved') {
            $query=$_GET['q']??null;$offset=filter_var($_GET['offset']??0,FILTER_VALIDATE_INT);$limit=filter_var($_GET['limit']??20,FILTER_VALIDATE_INT);
            if(!is_string($query)||mb_strlen(trim($query))<2||mb_strlen($query)>120||$offset===false||$offset<0||$limit===false||$limit<1||$limit>50)
                throw new ApiError('CLASSIFIER_QUERY','Введите минимум два символа кода или наименования; limit должен быть от 1 до 50.',422);
            return (new \Customs\Domain\TnvedCatalogue())->searchCatalog($query,$offset,$limit);
        }
        if ($method === 'POST' && $path === '/api/session') {
            $this->auth()->requireLoginCsrf($login);
            $session = $this->store->create($login['id'], $login['expiresAt']);
            $this->sessionCookie($session['token'], $session['state']['expiresAt']);
            return $this->store->publicView($session['state']);
        }
        $state = $this->store->fromTokenOwnedBy($_COOKIE['customs_session'] ?? null, $login['id']);
        if ($method !== 'GET') $this->csrf($state);
        if(in_array($path,['/api/confirm','/api/create','/api/generate'],true)||str_starts_with($path,'/api/download/'))throw new ApiError('EXPORT_DISABLED','Формирование PDF и XML отключено в профиле подготовки 54 граф.',409);
        if ($method === 'GET' && $path === '/api/session') {
            if ($state['_migrationPending'] ?? false) $state = $this->store->mutate($state['id'],$state['dataRevision'],fn($s)=>$s,false);
            $defaults=\Customs\Domain\DeclarationDate::defaults($state['draft'],$this->store->now());
            if($defaults!==$state['draft'])$state=$this->store->mutate($state['id'],$state['dataRevision'],function($s)use($defaults){$s['draft']=$defaults;return $s;});
            return $this->view($state);
        }
        if ($method === 'GET' && $path === '/api/print/declaration') return $this->printDeclaration($state);
        if ($method === 'GET' && $path === '/api/export/xml') return $this->exportXml($state, (string) ($_GET['file'] ?? 'dt'), $login);
        if ($method === 'GET' && $path === '/api/session/ocr.json') {
            // Live view of the OCR caches, so the result is inspectable while recognition is still running.
            return (new \Customs\FieldMapping\OcrAssembler($this->config))->assemble($state, $this->store->directory($state['id']));
        }
        if ($method === 'GET' && $path === '/api/session/mapping.json') {
            $mapping = \Customs\FieldMapping\FieldMappingRun::read($this->store->directory($state['id']));
            return $mapping ?? ['version' => \Customs\FieldMapping\MappingAssembler::VERSION, 'status' => 'pending', 'error' => null, 'fields' => [], 'goods' => [], 'documentRecords' => []];
        }
        if ($method === 'POST' && $path === '/api/rates/manual') {
            $body=$this->body();if(!is_int($body['revision']??null)||!is_string($body['currency']??null)||!is_string($body['value']??null))throw new ApiError('RATES_REQUEST','Укажите текущую версию данных, валюту и курс.',422);
            $service=new \Customs\Rates\ExchangeRates($this->store,$this->bank??new \Customs\Rates\NationalBankClient());
            return $this->view($this->store->mutate($state['id'],$body['revision'],fn($current)=>$service->manual($current,$body['currency'],$body['value'],is_string($body['reason']??null)?$body['reason']:''),true,true));
        }
        if ($method === 'POST' && $path === '/api/rates') {
            $body=$this->body();
            if(!is_int($body['revision']??null) || (isset($body['force'])&&!is_bool($body['force'])))throw new ApiError('RATES_REQUEST','Нужна текущая версия данных.',422);
            $service=new \Customs\Rates\ExchangeRates($this->store,$this->bank??new \Customs\Rates\NationalBankClient());
            return $this->view($service->refresh($state['id'],$body['revision'],$body['force']??false));
        }
        if($method==='GET' && preg_match('#^/api/download/(pdf|xml)$#D',$path,$match)) {
            $download = Download::fromState($this->store,$state,$match[1]);
            $state = $this->store->mutate($state['id'],null,fn($s)=>$s,false,true);
            $this->sessionCookie($_COOKIE['customs_session'],$state['expiresAt']);
            return $download;
        }
        if ($method === 'POST' && $path === '/api/recognize') {
            $body = $this->body();
            $pipeline = new \Customs\AI\Pipeline($this->config, $this->store, new \Customs\AI\MistralClient($this->config));
            $pipeline->start($state['id'], (bool) ($body['retry'] ?? false), (bool) ($body['mappingOnly'] ?? false));
            return $this->view($this->store->mutate($state['id'],null,fn($s)=>$s,false,true));
        }
        if ($method === 'POST' && $path === '/api/intake/next') {
            (new \Customs\AI\Pipeline($this->config, $this->store, new \Customs\AI\MistralClient($this->config)))->next($state['id']);
            return $this->view($this->store->mutate($state['id'],null,fn($s)=>$s,false,true));
        }
        if ($method === 'DELETE' && preg_match('#^/api/intake/blocks/(blk-[a-f0-9]{24})$#D', $path, $matches)) {
            $body = $this->body();
            if (!is_int($body['revision'] ?? null)) throw new ApiError('REVISION_REQUIRED', 'Нужна текущая версия данных.');
            return $this->view((new \Customs\Documents\Uploads($this->config, $this->store))->removeBlock($state['id'], $matches[1], $body['revision'], true));
        }
        if ($method === 'PATCH' && $path === '/api/draft') {
            $body = $this->body();
            if (!is_int($body['revision'] ?? null) || !is_array($body['changes'] ?? null) || count($body['changes']) > 1000) throw new ApiError('DRAFT_REQUEST', 'Нужны версия данных и изменения полей.');
            $updated = $this->store->mutate($state['id'], $body['revision'], function (array $current) use ($body): array {
                $draft = new \Customs\Domain\Draft(new \Customs\Domain\Registry());
                foreach ($body['changes'] as $change) {
                    if (isset($change['graphId'])) {
                        if (!is_string($change['graphId']) || (isset($change['entityId']) && !is_string($change['entityId']))) throw new ApiError('GRAPH_REQUEST','Укажите графу и текущий товар.',422);
                        if (($change['mirror'] ?? false) === true) { $current = (new \Customs\Domain\GraphEdits())->mirror($current,$change['graphId']); continue; }
                        $current = (new \Customs\Domain\GraphEdits())->edit($current,$change['graphId'],$change['entityId'] ?? null,$change['value'] ?? '',$change['candidateId'] ?? null);
                        continue;
                    }
                    if (!is_string($change['fieldId'] ?? null)) throw new ApiError('FIELD_UNKNOWN', 'Не указано поле изменения.');
                    $current = $draft->edit($current, $change['fieldId'], $change['entityId'] ?? null, $change['value'] ?? null, $change['candidateId'] ?? null);
                }
                $goodsIds = [];
                foreach ($body['changes'] as $change) if ((in_array($change['fieldId'] ?? null, ['goods.description', 'goods.commodityCode'], true) || ($change['graphId'] ?? null) === '31') && isset($change['entityId'])) $goodsIds[] = $change['entityId'];
                if ($goodsIds !== []) $current = (new \Customs\Domain\TnvedSuggestions())->apply($current, array_values(array_unique($goodsIds)));
                return (new \Customs\Domain\TariffDefaults())->apply($current);
            },true,true);
            return $this->view($updated);
        }
        if ($method === 'PATCH' && $path === '/api/facts') {
            // An answer on the «Опросник» tab; an answer that excludes filled graphs needs `exclude` confirmed in a Modal.
            $body = $this->body();
            if (!is_int($body['revision'] ?? null) || !is_string($body['key'] ?? null) || !is_string($body['value'] ?? null)) throw new ApiError('FACT_REQUEST', 'Нужны версия данных, вопрос и ответ.');
            return $this->view($this->store->mutate($state['id'], $body['revision'], function (array $current) use ($body): array {
                if (in_array($current['phase'], ['uploading','recognizing','documents'], true)) throw new ApiError('EXTRACTION_PENDING', 'Сначала завершите распознавание документов.', 409);
                $current = \Customs\Domain\Facts::set($current, $body['key'], $body['value'], ($body['exclude'] ?? false) === true);
                // The rate type of the DT changes the duty parameters of every goods item in the RK WTO list.
                return $body['key'] === 'wto' ? (new \Customs\Domain\TariffDefaults())->apply($current) : $current;
            }, true, true));
        }
        if ($method === 'POST' && $path === '/api/goods/tnved-advice') {
            // «Подобрать по наименованию» in the graph 33 pencil (DT-TNVED: a new pick only on an explicit command; a manual choice stays).
            $body=$this->body();
            if (!is_int($body['revision']??null) || !is_string($body['goodsId']??null)) throw new ApiError('TNVED_REQUEST','Нужны версия данных и товар.');
            $advisor = new \Customs\AI\TnvedAdvisor(\Customs\FieldMapping\MistralMappingProvider::forModel($this->config, new \Customs\AI\MistralClient($this->config), (string) $this->config->get('tnved_model')));
            $requests = $advisor->requests($state, [$body['goodsId']], true);
            if ($requests === []) throw new ApiError('TNVED_NO_CANDIDATES','По описанию товара в справочнике ТН ВЭД ничего не найдено. Уточните описание или найдите код в справочнике.',422);
            $result = $advisor->advise($requests);
            if ($result['advice'] === [] && $result['error'] !== null) throw new ApiError($result['error']['code'], $result['error']['message'], 502);
            return $this->view($this->store->mutate($state['id'],$body['revision'],fn(array $s):array=>(new \Customs\Domain\TariffDefaults())->apply(\Customs\AI\TnvedAdvisor::apply($s,$result)),true,true));
        }
        if ($method === 'POST' && $path === '/api/goods/distribute-gross') {
            $body=$this->body();
            if (!is_int($body['revision']??null)) throw new ApiError('REVISION_REQUIRED','Нужна версия данных.');
            return $this->view($this->store->mutate($state['id'],$body['revision'],fn(array $s):array=>\Customs\Domain\GrossDistribution::apply($s),true,true));
        }
        if ($method === 'POST' && $path === '/api/entities') {
            $body=$this->body();
            if (!is_int($body['revision']??null)) throw new ApiError('REVISION_REQUIRED','Нужна версия данных.');
            return $this->view($this->store->mutate($state['id'],$body['revision'],function(array $s)use($body):array {
                $s=(new \Customs\Domain\Entities(new \Customs\Domain\Registry()))->change($s,$body);
                if (($body['scope']??null)==='goods') $s = (new \Customs\Domain\TnvedSuggestions())->apply($s);
                return (new \Customs\Domain\TariffDefaults())->apply($s);
            },true,true));
        }
        if ($method === 'POST' && $path === '/api/validate') return (new \Customs\Domain\ReviewValidator())->validate($state);
        if($method==='POST'&&$path==='/api/review/complete') {
            $body=$this->body();if(!is_int($body['revision']??null))throw new ApiError('REVISION_REQUIRED','Нужна текущая версия данных.');
            return $this->view($this->store->mutate($state['id'],$body['revision'],function($s){if(in_array($s['phase'],['uploading','recognizing','documents'],true))throw new ApiError('EXTRACTION_PENDING','Завершите обработку документов.',409);(new \Customs\Domain\ReviewValidator())->requireValid($s);foreach($s['draft']['goods'] as &$goods)$goods['groupConfirmed']=true;unset($goods);
                // All inputs are on the review page, so leaving it calculates immediately.
                $s['calculation']=(new \Customs\Domain\Calculator())->calculate($s);$s['confirmed']=$s['artifactSet']=null;$s['phase']='calculated';return $s;},false,true));
        }
        if ($method === 'POST' && $path === '/api/calculate') {
            $body=$this->body();
            if (array_intersect(['rules','statutoryRules','calculationRules'], array_keys($body)) !== []) throw new ApiError('FIELD_READ_ONLY','Нормативные правила определяются сервером.',422);
            if(!is_int($body['revision']??null))throw new ApiError('REVISION_REQUIRED','Нужна версия данных.');
            $updated=$this->store->mutate($state['id'],$body['revision'],function(array $s):array {
                if(in_array($s['phase'],['uploading','recognizing','documents'],true))throw new ApiError('EXTRACTION_PENDING','Сначала завершите распознавание и проверку.',409);
                (new \Customs\Domain\ReviewValidator())->requireValid($s);
                $s['calculation']=(new \Customs\Domain\Calculator())->calculate($s);
                $s['confirmed']=$s['artifactSet']=null; $s['phase']='calculated';return $s;
            },false,true);
            return $this->view($updated);
        }
        if ($method === 'POST' && $path === '/api/confirm') {
            $body=$this->body();
            if(!is_int($body['revision']??null)||!is_string($body['calculationHash']??null))throw new ApiError('CONFIRM_REQUEST','Нужны текущие версии данных и расчёта.');
            $updated=$this->store->mutate($state['id'],$body['revision'],function(array $s)use($body):array{
                $s=(new \Customs\Export\Snapshot())->confirm($s,$body['calculationHash']);
                (new \Customs\Export\XmlProfiles())->requireSupported($s['confirmed']);return $s;
            },false,true);
            (new \Customs\Jobs\Queue($this->config,$this->store))->enqueue($state['id'],'generate',null,true);
            return $this->view($this->store->read($state['id']));
        }
        if ($method === 'PATCH' && $path === '/api/calculation') {
            $body=$this->body();
            if(!is_int($body['revision']??null)||!is_string($body['entityId']??null)||!is_string($body['key']??null))throw new ApiError('CALC_REQUEST','Нужны версия, товар и поле расчёта.');
            return $this->view($this->store->mutate($state['id'],$body['revision'],function(array $s)use($body):array {
                if($s['calculation']===null||$s['calculation']['dataRevision']!==$s['dataRevision'])throw new ApiError('CALC_STALE','Выполните актуальный расчёт.',409);
                $s['calculation']=(new \Customs\Domain\Calculator())->propose($s['calculation'],$body['entityId'],$body['key'],$body['value']??null);
                $s['confirmed']=$s['artifactSet']=null;$s['phase']='calculated';return $s;
            },false,true));
        }
        if ($method === 'POST' && $path === '/api/documents') {
            $revision = filter_var($_POST['revision'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if ($revision === false || !isset($_FILES['file'])) throw new ApiError('UPLOAD_FAILED', 'Нужны файл и текущая версия данных.');
            // Without a kind the file is split and classified automatically; the documents step attaches a file with a chosen kind.
            $kind = is_string($_POST['kind'] ?? null) && $_POST['kind'] !== '' ? $_POST['kind'] : null;
            $updated = (new \Customs\Documents\Uploads($this->config, $this->store))->receive($state['id'], $_FILES['file'], $revision, true, $kind);
            return $this->view($updated);
        }
        if ($method === 'GET' && preg_match('#^/api/documents/([a-f0-9]{32})/file$#D', $path, $matches)) {
            // The source window opens the document a value was found in (design system, SourceButton).
            $document = $state['documents'][$matches[1]] ?? null;
            if (!is_array($document)) throw new ApiError('DOCUMENT_NOT_FOUND', 'Документ не найден.', 404);
            $file = $this->store->documentPath($state['id'], $document['id'], (string)$document['extension']);
            if (!is_file($file)) throw new ApiError('DOCUMENT_GONE', 'Файл документа больше не хранится.', 410);
            return new FileResponse($file, (string)$document['mime'], (string)$document['name']);
        }
        if ($method === 'DELETE' && preg_match('#^/api/documents/([a-f0-9]{32})$#D', $path, $matches)) {
            $body = $this->body();
            if (!is_int($body['revision'] ?? null)) throw new ApiError('REVISION_REQUIRED', 'Нужна текущая версия данных.');
            $updated = (new \Customs\Documents\Uploads($this->config, $this->store))->remove($state['id'], $matches[1], $body['revision'], true);
            return $this->view($updated);
        }
        throw new ApiError('NOT_FOUND', 'Операция API не найдена.', 404);
    }

    private function sessionCookie(string $token, int $expiresAt): void
    {
        if (PHP_SAPI === 'cli') return;
        setcookie('customs_session', $token, ['expires'=>$expiresAt,'path'=>'/','secure'=>(bool)$this->config->get('secure_cookie'),'httponly'=>true,'samesite'=>'Strict']);
    }

    private function view(array $state): array
    {
        $this->sessionCookie($_COOKIE['customs_session'], $state['expiresAt']);
        return $this->store->publicView($state);
    }

    private function body(): array
    {
        $raw = file_get_contents('php://input', false, null, 0, 2_097_153);
        if (strlen($raw) > 2_097_152) throw new ApiError('REQUEST_LIMIT', 'Слишком большой запрос.', 413);
        try { $body = json_decode($raw, true, 64, JSON_THROW_ON_ERROR); }
        catch (\JsonException) { throw new ApiError('JSON_INVALID', 'Неверный JSON запроса.'); }
        if (!is_array($body)) throw new ApiError('JSON_INVALID', 'Ожидается объект JSON.');
        return $body;
    }

    /** Printed declaration (project) from the current review texts and the current calculation; not an export. */
    /**
     * XML of the DT (Keden) or of the DTS for the current calculation. Graph 54 is not shown in the MVP: the person who
     * fills the DT is taken from the EDS login (name, IIN) when graph 54 is empty; nothing of it is stored in the draft.
     */
    private function exportXml(array $state, string $file, array $login): PdfResponse
    {
        if (!in_array($file, ['dt', 'dts'], true)) throw new ApiError('XML_FILE', 'Выберите XML декларации или ДТС.', 422);
        $calculation = $state['calculation'] ?? null;
        if (!is_array($calculation) || $calculation['dataRevision'] !== $state['dataRevision'] || !($calculation['consistent'] ?? false)) throw new ApiError('CALC_STALE', 'Пересчитайте текущие данные.', 409);
        $state['draft'] = \Customs\Domain\GraphDefaults::apply($state['draft']);
        $state['draft'] = \Customs\Domain\Graph54::fromLogin($state['draft'], $login);
        $state['calculation'] = (new \Customs\Domain\Calculator())->calculate($state);
        $state['confirmed'] = $state['artifactSet'] = null;
        $snapshot = (new \Customs\Export\Snapshot())->confirm($state, $state['calculation']['hash'])['confirmed'];
        $files = (new \Customs\Export\XmlProfiles())->serialize($snapshot);
        $name = $file === 'dt' ? 'declaration.xml' : 'customs-value-declaration.xml';
        return new PdfResponse($files[$name], $name, 'application/xml', false);
    }

    private function printDeclaration(array $state): PdfResponse
    {
        $calculation=$state['calculation']??null;
        if(!is_array($calculation)||$calculation['dataRevision']!==$state['dataRevision']||!($calculation['consistent']??false))throw new ApiError('CALC_STALE','Пересчитайте текущие данные.',409);
        $lock=fopen($this->config->get('runtime_dir').'/heavy.lock','c+b');$deadline=microtime(true)+15;
        while($lock!==false&&!flock($lock,LOCK_EX|LOCK_NB)){
            if(microtime(true)>$deadline){fclose($lock);$lock=false;break;}
            usleep(200_000);
        }
        if($lock===false)throw new ApiError('PROCESSING_BUSY','Сервер занят обработкой документов. Повторите через несколько секунд.',503);
        $scratch=$this->store->directory($state['id']).'/scratch/print-'.bin2hex(random_bytes(6));
        try { $bytes=(new \Customs\Export\DeclarationPrint())->render($state,$scratch); }
        finally {
            flock($lock,LOCK_UN);fclose($lock);
            if(is_dir($scratch))foreach(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($scratch,\FilesystemIterator::SKIP_DOTS),\RecursiveIteratorIterator::CHILD_FIRST) as $file){if($file->isDir()&&!$file->isLink())@rmdir($file->getPathname());else @unlink($file->getPathname());}
            @rmdir($scratch);
        }
        return new PdfResponse($bytes,'declaration-project.pdf');
    }

    private function csrf(array $state): void
    {
        $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        if (!is_string($token) || !hash_equals($state['csrfToken'], $token)) throw new ApiError('CSRF_INVALID', 'Обновите страницу перед изменением данных.', 403);
        $origin = $_SERVER['HTTP_ORIGIN'] ?? null;
        if ($origin !== null) {
            $originHost = parse_url($origin, PHP_URL_HOST);
            $requestHost = parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST);
            if (!is_string($originHost) || !is_string($requestHost) || strcasecmp($originHost, $requestHost) !== 0) {
                throw new ApiError('ORIGIN_INVALID', 'Источник запроса не разрешён.', 403);
            }
        }
    }

    private function resource(string $name): array
    {
        return json_decode(file_get_contents(dirname(__DIR__, 2) . '/resources/registry/' . $name . '.v1.json'), true, 512, JSON_THROW_ON_ERROR);
    }
}
