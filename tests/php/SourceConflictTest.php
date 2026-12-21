<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/support/fixtures.php';

use Customs\Domain\Registry;
use Customs\Domain\ReviewValidator;
use Customs\Domain\Validator;
use Customs\FieldMapping\DraftFiller;

// VAL-xx-02 (DT-Common §3): disagreeing documents fill the field by priority, the graph is yellow, the calculation stays open.
function conflictWarnings(array $state): array
{
    $result = [];
    foreach ((new ReviewValidator())->validate($state)['errors'] as $error)
        if (in_array($error['code'], ['SOURCE_CONFLICT', 'DISPATCH_FIRST_COUNTRY', 'DISPATCH_HINT'], true)) $result[] = $error['rule'].'|'.$error['address'].'|'.$error['severity'];
    return $result;
}

test('VAL-xx-02: a filled field with disagreeing documents is a warning of its graph and does not block the calculation', function (): void {
    $s = completeDraftState();
    $s['draft']['fieldStates']['declaration/_/deliveryCode']['conflict'] = true;
    $s['draft']['fieldStates']['goods/goods-1/netMass']['conflict'] = true;
    same(['VAL-20-02|graph/20/_|warning', 'VAL-35-02|graph/38/goods-1|warning'], conflictWarnings($s));
    $message = array_values(array_filter((new ReviewValidator())->validate($s)['errors'], fn(array $e): bool => $e['rule'] === 'VAL-35-02'))[0]['message'];
    same(true, str_starts_with($message, 'Сверьте источники для «') && str_ends_with($message, '(товар № 1).'));
    (new Validator(new Registry()))->requireValid($s);
    // An empty field with disagreeing documents still blocks: the user picks a source.
    $s['draft']['goods'][0]['netMass'] = null;
    try { (new Validator(new Registry()))->requireValid($s); truth(false); } catch (Customs\Http\ApiError $e) { same('DECLARATION_INVALID', $e->errorCode); }
});

test('VAL-15-06, VAL-15-07: transport documents disagree on the first country; a country only from the invoice is a hint', function (): void {
    $s = completeDraftState();
    $s['documents']['cmr-1'] = ['id' => 'cmr-1', 'documentKind' => '02015']; $s['documents']['cmr-2'] = ['id' => 'cmr-2', 'documentKind' => '02015'];
    $s['documents']['inv-1'] = ['id' => 'inv-1', 'documentKind' => '04021'];
    foreach (['e1' => 'cmr-1', 'e2' => 'cmr-2', 'e3' => 'inv-1'] as $evidence => $document) $s['evidence'][$evidence] = ['documentId' => $document, 'documentName' => $document, 'page' => 1, 'quote' => 'CN'];
    $address = 'declaration/_/dispatchCountry';
    $s['draft']['declaration']['dispatchCountry'] = 'CN';
    $s['draft']['fieldStates'][$address] = ['status' => 'auto', 'candidateId' => 'c1', 'evidenceIds' => ['e3'], 'conflict' => false, 'needsReview' => false];
    same(['VAL-15-07|graph/15/_|warning'], conflictWarnings($s));
    $s['candidates']['c1'] = ['id' => 'c1', 'address' => $address, 'value' => 'CN', 'valid' => true, 'evidenceIds' => ['e1']];
    $s['candidates']['c2'] = ['id' => 'c2', 'address' => $address, 'value' => 'DE', 'valid' => true, 'evidenceIds' => ['e2']];
    same(['VAL-15-06|graph/15/_|warning'], conflictWarnings($s));
    // The country of the transport document, or one chosen by the user, needs no hint.
    unset($s['candidates']['c2']); $s['draft']['fieldStates'][$address]['evidenceIds'] = ['e1'];
    same([], conflictWarnings($s));
});

test('graph 20: the place is read from any quote of the delivery code when the selected one is a contract caveat', function (): void {
    $fields = [['field' => 'declaration.deliveryCode', 'selected' => ['quote' => 'Покупатель купит товары на условиях EXW, если иное не указано в Инвойсе'],
        'candidates' => [['quote' => 'Покупатель купит товары на условиях EXW, если иное не указано в Инвойсе'], ['quote' => 'EXW PRICE Dongying']]]];
    same('Dongying', DraftFiller::placeFromFields($fields));
    same(null, DraftFiller::placeFromFields([['field' => 'declaration.deliveryCode', 'selected' => ['quote' => 'EXW, если иное не указано в Инвойсе'], 'candidates' => []]]));
});
