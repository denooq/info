<?php
declare(strict_types=1);

namespace Customs\AI;

use Customs\Domain\Draft;
use Customs\Domain\TnvedCatalogue;
use Customs\Domain\TnvedSuggestions;
use Customs\FieldMapping\MappingProvider;
use Customs\Http\ApiError;

/**
 * Graph 33 (DT-TNVED «Выбор»): the codes of the documents are often foreign (HS, CN, HTS), so the code is picked by
 * the goods name. A fast model chooses one code from the positions of the catalogue that the local search found for
 * the name and next to the document code; a code outside that list is dropped, so the model cannot invent codes.
 * The code is filled in at once unless the user chose a code.
 */
final class TnvedAdvisor
{
    public const VERSION = 'tnved-code-v1';
    public const PROMPT = __DIR__ . '/../../resources/prompts/tnved-code.v1.txt';
    private const POOL = 30;
    private const CHUNK = 25;
    public const RETRY_PAUSE_MS = 2000;
    private const PROPERTIES = ['description', 'material', 'composition', 'purpose', 'characteristics', 'model', 'article', 'brand', 'tradeMark', 'manufacturer', 'grade', 'standard'];

    /** @var list<string> names of all goods of the declaration, sent along with every request */
    private array $setGoods = [];

    public function __construct(private readonly ?MappingProvider $provider = null, private readonly TnvedCatalogue $catalogue = new TnvedCatalogue()) {}

    /**
     * Goods items to ask about: those with a description and catalogue positions to choose from.
     * @return list<array{goodsId: string, key: string, properties: array<string,string>, documentCodes: list<string>, candidates: array<string,string>}>
     */
    public function requests(array $state, ?array $goodsIds = null, bool $force = false): array
    {
        $requests = [];
        $parts = $this->parts($state);
        // All goods names of the set: a part is classified with the machine it belongs to (a board of a cash register).
        $this->setGoods = array_values(array_unique(array_filter(array_map(static fn(array $goods): string => mb_substr(trim((string) ($goods['description'] ?? '')), 0, 120), $state['draft']['goods']), static fn(string $name): bool => $name !== '')));
        $this->setGoods = array_slice($this->setGoods, 0, 40);
        foreach ($state['draft']['goods'] as $goods) {
            if ($goodsIds !== null && !in_array($goods['id'], $goodsIds, true)) continue;
            $description = trim((string) ($goods['description'] ?? ''));
            if ($description === '') continue;
            $basis = TnvedSuggestions::basis($state, $goods, $this->catalogue);
            $queryRu = $basis['query']['queryRu'] ?? null;
            $properties = [];
            foreach (self::PROPERTIES as $key) { $value = $goods[$key] ?? null; if (is_scalar($value) && trim((string) $value) !== '') $properties[$key] = mb_substr(trim((string) $value), 0, 400); }
            if (is_string($queryRu) && $queryRu !== '') $properties['queryRu'] = $queryRu;
            $address = Draft::address('goods', $goods['id'], 'commodityCode');
            $documentCodes = [];
            foreach ($state['candidates'] ?? [] as $candidate) if (($candidate['address'] ?? null) === $address && ($candidate['origin'] ?? '') !== 'tnved') {
                $digits = preg_replace('/\D/', '', (string) ($candidate['value'] ?? ''));
                if (strlen($digits) >= 4 && strlen($digits) <= 10) $documentCodes[] = $digits;
            }
            $current = preg_replace('/\D/', '', (string) ($goods['commodityCode'] ?? ''));
            // A document code that is already a current ten-digit code of the catalogue is kept; only «Подобрать» asks again.
            if (!$force && strlen($current) === 10 && $this->catalogue->entry($current) !== null) continue;
            if (strlen($current) >= 4 && strlen($current) <= 10) $documentCodes[] = $current;
            $documentCodes = array_values(array_unique($documentCodes));
            $candidates = [];
            $add = function (?array $entry) use (&$candidates): void { if ($entry !== null && count($candidates) < self::POOL + 10) $candidates[$entry['code']] ??= $entry['fullName']; };
            foreach ($documentCodes as $code) {
                $add($this->catalogue->entry(str_pad($code, 10, '0')));
                // Positions next to the document code: its subheading, or its heading when the subheading is thin.
                $near = $this->catalogue->searchCatalog(substr($code, 0, 6), 0, 12)['items'];
                if (count($near) < 4) $near = [...$near, ...$this->catalogue->searchCatalog(substr($code, 0, 4), 0, 12)['items']];
                foreach ($near as $entry) $add($entry);
            }
            foreach ($this->catalogue->search($description, is_string($queryRu) && !preg_match('/[а-я]/ui', $description) ? $queryRu : null, self::POOL)['matches'] as $entry) $add($entry);
            foreach ($parts as $entry) $candidates[$entry['code']] ??= $entry['fullName'];
            if ($candidates === []) continue;
            $requests[] = ['goodsId' => $goods['id'], 'key' => $basis['basis'], 'properties' => $properties, 'documentCodes' => $documentCodes, 'candidates' => $candidates];
        }
        return $requests;
    }

    /**
     * Parts and accessories for the machines of the declaration: a set often has the machine and its spare parts
     * (a cash register and its keyboard board), and the parts heading is not found by the part's own name.
     * @return list<array{code: string, fullName: string}>
     */
    private function parts(array $state): array
    {
        $headings = [];
        foreach ($state['draft']['goods'] as $goods) {
            $code = preg_replace('/\D/', '', (string) ($goods['commodityCode'] ?? ''));
            if (strlen($code) >= 4) $headings[substr($code, 0, 4)] = true;
            $description = trim((string) ($goods['description'] ?? ''));
            if ($description !== '') foreach ($this->catalogue->search($description, null, 3)['matches'] as $entry) $headings[substr($entry['code'], 0, 4)] = true;
        }
        $parts = [];
        foreach (array_keys($headings) as $heading) foreach ($this->catalogue->partsOf((string) $heading, 6) as $entry) $parts[$entry['code']] = $entry;
        return array_slice(array_values($parts), 0, 15);
    }

    public function system(): string
    {
        return (string) file_get_contents(self::PROMPT);
    }

    /** The request for one chunk of goods; goods get aliases G1, G2… so that no internal ids go to the model. */
    public function user(array $requests): string
    {
        $goods = [];
        foreach (array_values($requests) as $index => $request) $goods[] = [
            'id' => 'G' . ($index + 1), 'properties' => $request['properties'], 'documentCodes' => $request['documentCodes'],
            'candidates' => array_map(static fn(int|string $code, string $name): array => ['code' => (string) $code, 'name' => $name], array_keys($request['candidates']), $request['candidates']),
        ];
        return json_encode(['setGoods' => $this->setGoods, 'goods' => $goods], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * Asks the model chunk by chunk. A failure leaves the goods without AI variants (the error is reported, the
     * recognition goes on); only the codes of each item's own candidates are kept.
     * @return array{version: string, advice: array<string, array{key: string, variants: list<array{code: string, reason: string}>}>, usage: list<array>, model: ?string, error: ?array}
     */
    public function advise(array $requests): array
    {
        $result = ['version' => self::VERSION, 'advice' => [], 'usage' => [], 'model' => null, 'error' => null];
        if ($requests === [] || $this->provider === null) return $result;
        // Identical goods items (same properties, document codes and candidates) are asked once.
        $unique = []; $copies = [];
        foreach ($requests as $request) {
            $same = hash('sha256', json_encode([$request['properties'], $request['documentCodes'], array_keys($request['candidates'])], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            if (isset($unique[$same])) { $copies[$same][] = $request; continue; }
            $unique[$same] = $request;
        }
        foreach (array_chunk(array_values($unique), self::CHUNK) as $chunk) {
            try {
                try {
                    $reply = $this->provider->complete($this->system(), $this->user($chunk));
                } catch (ApiError $error) {
                    // A busy service (rate limit, temporary error) is asked once more after a short pause.
                    if (!in_array($error->errorCode, ['MISTRAL_RATE_LIMIT', 'MISTRAL_TEMPORARY'], true)) throw $error;
                    usleep(self::RETRY_PAUSE_MS * 1000);
                    $reply = $this->provider->complete($this->system(), $this->user($chunk));
                }
            } catch (ApiError $error) {
                $result['error'] = ['code' => $error->errorCode, 'message' => 'Варианты кода ТН ВЭД не подобраны: сервис ИИ не ответил. Найдите код в справочнике или повторите подбор.'];
                continue;
            }
            $result['usage'][] = $reply['usage'];
            $result['model'] = $reply['model'];
            foreach ($this->parse($reply['json'], $chunk) as $goodsId => $advice) $result['advice'][$goodsId] = $advice;
        }
        foreach ($unique as $same => $request) {
            $advice = $result['advice'][$request['goodsId']] ?? null;
            if ($advice !== null) foreach ($copies[$same] ?? [] as $copy) $result['advice'][$copy['goodsId']] = ['key' => $copy['key'], 'variants' => $advice['variants']];
        }
        return $result;
    }

    /** @return array<string, array{key: string, variants: list<array{code: string, reason: string}>}> */
    public function parse(array $json, array $requests): array
    {
        $byAlias = [];
        foreach (array_values($requests) as $index => $request) $byAlias['G' . ($index + 1)] = $request;
        $advice = [];
        foreach (is_array($json['goods'] ?? null) ? $json['goods'] : [] as $item) {
            $request = is_array($item) && is_string($item['id'] ?? null) ? ($byAlias[$item['id']] ?? null) : null;
            if ($request === null) continue;
            $code = is_string($item['code'] ?? null) ? preg_replace('/\D/', '', $item['code']) : '';
            $valid = isset($request['candidates'][$code]) && $this->catalogue->entry($code) !== null;
            $advice[$request['goodsId']] = ['key' => $request['key'], 'variants' => $valid ? [['code' => $code, 'reason' => 'Подобран по наименованию товара']] : []];
        }
        return $advice;
    }

    /**
     * Writes the variants into the draft. The best code is filled in unless the user chose a code or the goods item
     * changed since the request (another description); the variants are kept for the pencil of graph 33.
     */
    public static function apply(array $state, ?array $result): array
    {
        if ($result === null) return $state;
        $catalogue = new TnvedCatalogue();
        $state['tnvedAdvice'] = ['version' => $result['version'] ?? self::VERSION, 'model' => $result['model'] ?? null, 'usage' => $result['usage'] ?? [], 'error' => $result['error'] ?? null];
        foreach ($state['draft']['goods'] as &$goods) {
            $advice = $result['advice'][$goods['id']] ?? null;
            if ($advice === null) continue;
            $basis = TnvedSuggestions::basis($state, $goods, $catalogue)['basis'];
            if ($basis !== $advice['key']) continue;
            $address = Draft::address('goods', $goods['id'], 'commodityCode');
            $meta = $state['draft']['fieldStates'][$address] ?? [];
            $evidenceIds = [];
            foreach ($advice['variants'] as $variant) {
                $entry = $catalogue->entry($variant['code']);
                $evidenceId = 'tnved-' . hash('sha256', $catalogue->version() . $entry['code']);
                $state['evidence'][$evidenceId] = ['id' => $evidenceId, 'documentId' => 'tnved-catalogue', 'documentName' => 'Справочник ТН ВЭД · ' . $entry['code'], 'kind' => 'tnved', 'catalogueVersion' => $catalogue->metadata()['source_sha256'], 'page' => $entry['page'], 'quote' => $entry['fullName'], 'url' => $entry['sourceUrl']];
                $evidenceIds[$variant['code']] = $evidenceId;
            }
            $manual = in_array($meta['status'] ?? null, ['manual', 'selected'], true);
            $ai = ['basis' => $basis, 'status' => $advice['variants'] === [] ? 'ai_none' : 'ai', 'ai' => $advice['variants'],
                'message' => $advice['variants'] === [] ? 'Код по наименованию товара не подобран. Найдите код в справочнике.' : 'Код подобран по наименованию товара.'];
            if ($manual) { $state['draft']['fieldStates'][$address] = [...$meta, 'tnved' => [...$ai, 'status' => 'manual', 'message' => 'Код задан пользователем.']]; continue; }
            if ($advice['variants'] === []) { $state['draft']['fieldStates'][$address] = [...$meta, 'tnved' => $ai]; continue; }
            $best = $advice['variants'][0]['code'];
            $goods['commodityCode'] = $best;
            $state['draft']['fieldStates'][$address] = [...$meta, 'status' => 'reference', 'candidateId' => null, 'evidenceIds' => [$evidenceIds[$best]], 'reviewedCandidateIds' => [], 'needsReview' => false, 'conflict' => false, 'tnved' => $ai];
        }
        unset($goods);
        return $state;
    }
}
