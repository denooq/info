<?php
declare(strict_types=1);
namespace Customs\Export;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Customs\Domain\Classifiers;
use Customs\Domain\CompactGraphs;
use Customs\Domain\MassNormalizer;
use Customs\Domain\PartyText;
use Customs\Http\ApiError;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

/**
 * Printed form of the goods declaration (ДТ) laid out on the grid of the reference
 * reference/source-documents/example4_results/ДТ.pdf. Graph texts come from the review
 * projection (what the user confirmed), sums from the current calculation.
 */
final class DeclarationPrint
{
    /** Pixel grid of the reference page (920 px = 210 mm). */
    private const MM = 210 / 920;

    /** @return array<string,mixed> print model */
    public function model(array $state): array
    {
        $calculation = $state['calculation'] ?? null;
        if (!is_array($calculation) || ($calculation['dataRevision'] ?? null) !== ($state['dataRevision'] ?? 0) || !($calculation['consistent'] ?? false))
            throw new ApiError('CALC_STALE', 'Пересчитайте текущие данные.', 409);
        $draft = $state['draft']; $items = [];
        foreach ((new CompactGraphs())->project($state) as $item) $items[$item['graphId'].'/'.($item['entityId'] ?? '_')] = $item;
        $text = function (string $graph, ?string $goods = null) use ($items): string {
            $item = $items[$graph.'/'.($goods ?? '_')] ?? null;
            if ($item === null || $item['kind'] === 'inactive') return '';
            $value = $item['value'];
            if ($value === null || $value === '') $value = implode(' ', array_filter(array_map(fn($input) => is_scalar($input['value']) && !is_bool($input['value']) ? (string)$input['value'] : null, $item['inputs']), fn($part) => $part !== null && $part !== ''));
            return trim((string)$value);
        };
        $countries = new Classifiers();
        $country = fn(?string $code): string => $code ? (string)($countries->country($code)['name'] ?? $code) : '';
        $d = $draft['declaration'];
        $graph14 = $text('14');
        $party = fn(string $graph): string => ($items[$graph.'/_']['sameAs14'] ?? false) === true ? CompactGraphs::SEE_14 : $text($graph);
        $rate = '';
        foreach ($draft['rates'] as $row) if (($row['currency'] ?? null) === ($d['invoiceCurrency'] ?? null)) $rate = self::decimal((string)$row['value'], 2);
        $goods = [];
        foreach ($draft['goods'] as $index => $row) {
            $calc = $calculation['items'][$index] ?? null;
            $goods[] = [
                'ordinal' => $index + 1,
                'description' => trim((string) $text('31', $row['id'])),
                'commodityCode' => (string)($row['commodityCode'] ?? ''),
                'intellectualProperty' => (string)($row['intellectualPropertyCode'] ?? ''),
                'prohibitionCodes' => implode(', ', (array)($row['prohibitionCodes'] ?? [])),
                'origin' => (string)($row['originCountry'] ?? ''),
                'additionalInfo' => (string)($row['additionalInfoCode'] ?? ''),
                // Graph 40: «registration number/item» of each previous document (DT-40 §2).
                'previousDocuments' => implode('; ', array_values(array_filter((array)($row['previousDocuments'] ?? []), fn($entry) => is_string($entry) && trim($entry) !== ''))),
                'preferentialOrigin' => (string)($row['preferentialOrigin'] ?? ''),
                'grossMass' => str_replace('.', ',', MassNormalizer::format($row['grossMass'] ?? null)),
                // Graph 38: the net mass, then «/» and the mass without packaging when it is known (DT-35-38 §2).
                'netMass' => str_replace('.', ',', MassNormalizer::format($row['netMass'] ?? null)).(($row['massWithoutPackage'] ?? null) !== null && $row['massWithoutPackage'] !== '' ? '/'.str_replace('.', ',', MassNormalizer::format($row['massWithoutPackage'])) : ''),
                'preference' => implode('', array_map(fn($key) => (string)($row[$key] ?? ''), ['preferenceFee','preferenceDuty','preferenceExcise','preferenceVat'])),
                'procedure' => (string)($d['procedure'] ?? '').(string)($row['previousProcedure'] ?? ''),
                'movementFeature' => (string)($row['movementFeature'] ?? ''),
                // Graph 39: «remainder unit/write-off», empty without a quota (DT-39 §2).
                'quota' => (string) (\Customs\Domain\CompactGraphs::quotaText($row) ?? ''),
                'additionalUnit' => CompactGraphs::unitText($row),
                'additionalQuantity' => self::decimal($row['additionalQuantity'] ?? null, 6),
                'invoiceValue' => self::decimal($row['invoiceValue'] ?? null, 2),
                'mos' => $text('43', $row['id']) ?: '1',
                'customsValue' => self::decimal($calc['customsValue'] ?? null, 2),
                'statisticalValue' => self::decimal($calc['statisticalValue'] ?? null, 2),
                'payments' => self::payments($calc['payments'] ?? [], (string)($calculation['statutoryRules']['feeMultiplier'] ?? '')),
                'documents' => self::documents($draft['documents'], $row['id'], (string)($d['signatureDate'] ?? '')),
            ];
        }
        $byCode = [];
        foreach ($goods as $row) foreach ($row['payments'] as $payment) $byCode[$payment['code']] = BigDecimal::of($byCode[$payment['code']] ?? '0')->plus(self::raw($payment['amount']));
        $total = array_reduce($byCode, fn(BigDecimal $sum, BigDecimal $amount) => $sum->plus($amount), BigDecimal::zero());
        $kind = array_map('trim', explode(';', $text('1')));
        // Graphs 18/21: «число:номера» and the country in its own cell, the mode of 26/25 as the type code (DT-18, DT-21 §2).
        $transport = function (string $graph, string $modeGraph) use ($text): array {
            $value = $text($graph);
            if (!preg_match('/^(.*?)(?:,\s*([A-Z]{2}))?$/u', $value, $m)) return [$value, '', $text($modeGraph)];
            return [trim($m[1]), $m[2] ?? '', $text($modeGraph)];
        };
        $vehicles = fn(array $parts): string => trim($parts[0] . ' ' . $parts[1]);
        // Graph 29: the full code of every office, for Kazakhstan «398» and five digits (DT-29 §2).
        $offices = implode(', ', array_values(array_filter(array_map(function (string $line): string {
            $code = trim(explode(';', $line)[0]);
            return preg_match('/^\d{5}$/', $code) ? '398' . $code : $code;
        }, preg_split('/\R/u', $text('29')) ?: []), fn(string $code): bool => $code !== '')));
        return [
            'kind' => array_pad($kind, 3, ''),
            'sheetCount' => (int)$calculation['sheetCount'],
            'goodsCount' => count($draft['goods']),
            'packageCount' => (string)($calculation['packageCount'] ?? $text('6')),
            // Graph 7: the code of the declaration feature (DT-07); graph 4: «lists/sheets» without spaces (DT-04, CALC-04-01).
            'reference' => ($d['referenceApplicable'] ?? null) === true ? (string)($d['referenceNumber'] ?? '') : '',
            'lists' => ($d['specificationsApplicable'] ?? null) === true ? ($d['specificationDocuments'] ?? '') . '/' . ($d['specificationSheets'] ?? '') : '',
            'consignor' => PartyText::foreignAeo($text('2'))[0], 'consignorAeo' => PartyText::foreignAeo($text('2'))[1] ?? '', 'consignee' => $party('8'), 'financial' => $party('9'), 'declarant' => $graph14,
            'tradeCountry' => $text('11'),
            'signature' => self::signatureText($d),
            'customsValue' => self::decimal($calculation['totals']['customsValue'] ?? null, 2),
            'dispatchCountry' => $country($d['dispatchCountry'] ?? null), 'dispatchCode' => (string)($d['dispatchCountry'] ?? ''),
            'originCountry' => CompactGraphs::originSummary($draft['goods'])['name'] ?? '',
            'destinationCountry' => $country($d['destinationCountry'] ?? 'KZ'), 'destinationCode' => (string)($d['destinationCountry'] ?? 'KZ'),
            'arrival' => $vehicles($transport('18', '26')), 'arrivalParts' => $transport('18', '26'), 'container' => $text('19'),
            'delivery' => str_replace(';', '', $text('20')),
            'border' => $vehicles($transport('21', '25')), 'borderParts' => $transport('21', '25'),
            'currency' => (string)($d['invoiceCurrency'] ?? ''), 'invoiceTotal' => self::decimal($d['invoiceTotal'] ?? $calculation['totals']['invoiceTotal'] ?? null, 2), 'rate' => $rate,
            'transaction' => [(string)($d['transactionCode'] ?? ''), (string)($d['transactionFeature'] ?? '')],
            'borderMode' => $text('25'), 'inlandMode' => $text('26'),
            'borderOffice' => $offices, 'location' => $text('30'),
            // Graph 48 only with a deferral or instalment (DT-B-48 §2), «kind-date; …».
            'deferment' => ($d['deferment'] ?? null) === true ? $text('48') : '', 'warehouse' => $text('49'),
            'goods' => $goods,
            // Graph B lists the confirmed payment documents, as in XML; accrued sums stay in graph 47 and the total line.
            'graphB' => ($d['paymentFactsAvailable'] ?? null) === true ? array_map(fn(array $p) => ['code' => (string)($p['code'] ?? ''), 'amount' => self::decimal($p['amount'] ?? null, 2), 'currency' => '398', 'date' => self::date($p['date'] ?? null), 'document' => (string)($p['documentNumber'] ?? '')], array_values($draft['payments'] ?? [])) : [],
            'total' => self::decimal((string)$total, 2),
        ];
    }

    /** @return list<string> HTML of each page: main sheet, extra ДТ sheets, supplementary sheets. */
    public function pages(array $model): array
    {
        $pages = [$this->mainSheet($model)];
        $extra = array_slice($model['goods'], 1);
        foreach (array_chunk($extra, 3) as $index => $chunk) $pages[] = $this->extraSheet($model, $chunk, $index + 2);
        $pages[] = $this->supplement($model);
        $pages[] = $this->documentsSheet($model);
        $pages[] = $this->paymentsSheet($model);
        $pages[] = $this->descriptionSheet($model);
        return $pages;
    }

    public function render(array $state, string $scratch): string
    {
        $model = $this->model($state);
        if (!is_dir($scratch) && !mkdir($scratch, 0700, true)) throw new ApiError('PDF_STORAGE', 'Не удалось подготовить временную печать.', 503);
        $pdf = new Mpdf(['tempDir' => $scratch, 'format' => 'A4', 'default_font' => 'dejavusans', 'default_font_size' => 7, 'margin_left' => 9, 'margin_right' => 8, 'margin_top' => 8, 'margin_bottom' => 8]);
        $pdf->SetTitle('Декларация на товары — проект'); $pdf->SetAuthor('');
        $pdf->SetWatermarkText('ПРОЕКТ', 0.08); $pdf->showWatermarkText = true;
        $pdf->WriteHTML(self::CSS, \Mpdf\HTMLParserMode::HEADER_CSS);
        foreach ($this->pages($model) as $index => $html) {
            if ($index > 0) $pdf->AddPage();
            $pdf->WriteHTML($html, \Mpdf\HTMLParserMode::HTML_BODY);
        }
        $bytes = $pdf->Output('', Destination::STRING_RETURN);
        unset($pdf); gc_collect_cycles();
        return $bytes;
    }

    private const CSS = '
        .box{position:absolute;border:0.2mm solid #1f4e79;overflow:hidden;padding:0.4mm 0.6mm}
        .lbl{font-size:5pt;color:#1f4e79;line-height:1.1}
        .corner{position:absolute;right:1mm;top:0.3mm;font-size:6pt;color:#000}
        .val{font-size:7pt;line-height:1.2;color:#000}
        .title{position:absolute;left:10mm;top:9mm;font-size:9pt;color:#1f4e79}
        table.grid{border-collapse:collapse;width:100%;margin-bottom:4mm}
        table.grid td,table.grid th{border:0.2mm solid #1f4e79;padding:0.6mm 0.8mm;font-size:6.5pt;vertical-align:top;text-align:left}
        table.grid th{font-weight:normal;color:#1f4e79}
        .caption{text-align:center;color:#1f4e79;font-size:7pt;margin:2mm 0 1mm}
        .reg{text-align:right;font-size:7pt;margin-bottom:3mm}
        .sheet-title{font-size:9pt;color:#1f4e79;margin-bottom:2mm}
        table.docs td{border:none;padding:0 1mm 0 0;font-size:6.5pt}
    ';

    private function mainSheet(array $m): string
    {
        $g = $m['goods'][0] ?? null;
        $b = '<div class="title">ДЕКЛАРАЦИЯ НА ТОВАРЫ</div>';
        $b .= $this->box('2 Отправитель/Экспортер', 107, 68, 497, 172, $m['consignor'], false, $m['consignorAeo'] !== '' ? '№ '.$m['consignorAeo'] : '');
        $b .= $this->box('1 ДЕКЛАРАЦИЯ', 497, 40, 628, 105, $this->cells($m['kind']), true);
        $b .= $this->box('A', 628, 40, 880, 105, '');
        $b .= $this->box('3 Формы', 497, 105, 560, 140, $this->cells(['1', (string)$m['sheetCount']]), true);
        $b .= $this->box('4 Отгр.спец.', 560, 105, 628, 140, $m['lists']);
        $b .= $this->box('5 Всего т-ов', 497, 140, 560, 172, (string)$m['goodsCount']);
        $b .= $this->box('6 Всего мест', 560, 140, 628, 172, $m['packageCount']);
        $b .= $this->box('7 Справочный номер', 628, 140, 880, 172, $m['reference']);
        $b .= $this->box('8 Получатель', 107, 172, 497, 262, $m['consignee']);
        $b .= $this->box('9 Лицо, ответственное за финансовое урегулирование', 497, 172, 880, 225, $m['financial']);
        $b .= $this->box('10 Ст.перв.назн', 497, 225, 563, 262, '');
        $b .= $this->box('11 Торг. страна', 563, 225, 628, 262, $m['tradeCountry']);
        $b .= $this->box('12 Общая таможенная стоимость', 628, 225, 880, 262, $m['customsValue']);
        $b .= $this->box('14 Декларант', 107, 262, 497, 328, $m['declarant']);
        $b .= $this->box('15 Страна отправления', 497, 262, 683, 298, $m['dispatchCountry']);
        $b .= $this->box('15 Код страны отпр.', 683, 262, 780, 298, $m['dispatchCode']);
        $b .= $this->box('17 Код страны назн.', 780, 262, 880, 298, $m['destinationCode']);
        $b .= $this->box('16 Страна происхождения', 497, 298, 683, 328, $m['originCountry']);
        $b .= $this->box('17 Страна назначения', 683, 298, 880, 328, $m['destinationCountry']);
        $b .= $this->box('18 Идентификация и страна регистрации трансп.средства при отправлении/прибытии', 107, 328, 453, 366, $m['arrival']);
        $b .= $this->box('19 Конт', 453, 328, 497, 366, $m['container']);
        $b .= $this->box('20 Условия поставки', 497, 328, 880, 366, $m['delivery']);
        $b .= $this->box('21 Идентификация и страна регистрации активного трансп.средства на границе', 107, 366, 497, 398, $m['border']);
        $b .= $this->box('22 Валюта и общая сумма по счету', 497, 366, 683, 398, trim($m['currency'].' '.$m['invoiceTotal']));
        $b .= $this->box('23 Курс валюты', 683, 366, 780, 398, $m['rate']);
        $b .= $this->box('24 Характер сделки', 780, 366, 880, 398, $this->cells($m['transaction']), true);
        $b .= $this->box('25 Вид транспорта на границе', 107, 398, 235, 428, $m['borderMode']);
        $b .= $this->box('26 Вид транспорта внутри страны', 235, 398, 367, 428, $m['inlandMode']);
        $b .= $this->box('27 Место погрузки/разгрузки', 367, 398, 497, 428, '');
        $b .= $this->box('28 Финансовые и банковские сведения', 497, 398, 880, 466, '');
        $b .= $this->box('29 Орган въезда/выезда', 107, 428, 367, 466, $m['borderOffice']);
        $b .= $this->box('30 Местонахождение товаров', 367, 428, 497, 466, $m['location']);
        $b .= $this->box('31 Грузовые места и описание товаров', 45, 466, 107, 636, '');
        $b .= $this->box('Маркировка и количество - Номера контейнеров - Количество и отличительные особенности', 107, 466, 480, 636, $g ? $g['description'] : '');
        $b .= $this->goodsBoxes($g);
        $b .= $this->box('44 Дополнит. информа. Представ. документ.', 45, 636, 107, 720, '');
        $b .= $this->box('', 107, 636, 530, 720, $g ? $this->documentLines($g['documents']) : '', true);
        $b .= $this->box('45 Таможенная стоимость', 700, 636, 880, 685, $g['customsValue'] ?? '');
        $b .= $this->box('46 Статистическая стоимость', 700, 685, 880, 720, $g['statisticalValue'] ?? '');
        $b .= $this->box('47 Исчисление платежей', 45, 720, 107, 885, '');
        $b .= $this->box('', 107, 720, 527, 885, $g ? $this->paymentTable($g['payments'], true) : '', true);
        $b .= $this->box('48 Отсрочка платежей', 527, 720, 637, 760, $m['deferment']);
        $b .= $this->box('49 Реквизиты склада', 637, 720, 880, 760, $m['warehouse']);
        $b .= $this->box('В ПОДРОБНОСТИ ПОДСЧЕТА', 527, 760, 880, 885, $this->graphB($m), true);
        $b .= $this->box('', 45, 885, 637, 1020, '');
        $b .= $this->box('C', 637, 885, 880, 1020, '');
        $b .= $this->box('51 Предполагаемые органы (и страна) транзита', 45, 940, 107, 1020, '');
        $b .= $this->box('52 Гарантия недействительна для', 45, 1020, 570, 1090, '');
        $b .= $this->box('Код', 570, 1020, 640, 1090, '');
        $b .= $this->box('53 Орган (и страна) назначения', 640, 1020, 880, 1090, '');
        $b .= $this->box('D', 45, 1090, 497, 1185, '');
        $b .= $this->box('54 Место и дата', 497, 1090, 880, 1185, $this->text($m['signature']), true);
        return $b;
    }

    /** Graphs 32-43 of one goods item on the main sheet grid. */
    private function goodsBoxes(?array $g): string
    {
        $v = fn(string $key) => $g[$key] ?? '';
        $b = $this->box('32 Товар', 480, 466, 530, 500, (string)($g['ordinal'] ?? ''));
        $b .= $this->box('33 Код товара', 530, 466, 880, 500, $this->cells([$v('commodityCode'), $v('intellectualProperty'), $v('additionalInfo')]), true);
        $b .= $this->box('34 Код страны происх', 530, 500, 650, 536, $this->cells([$v('origin'), $v('preferentialOrigin')]), true);
        $b .= $this->box('35 Вес брутто (кг)', 650, 500, 763, 536, $v('grossMass'));
        $b .= $this->box('36 Преференция', 763, 500, 880, 536, $v('preference'));
        $b .= $this->box('37 ПРОЦЕДУРА', 530, 536, 650, 570, $this->cells([$v('procedure'), $v('movementFeature')]), true);
        $b .= $this->box('38 Вес нетто (кг)', 650, 536, 763, 570, $v('netMass'));
        $b .= $this->box('39 Квота', 763, 536, 880, 570, $g ? $g['quota'] : '');
        $b .= $this->box('40 Общая декларация/Предшествующий документ', 530, 570, 880, 600, $v('previousDocuments'));
        $b .= $this->box('41 Дополнит.единицы', 530, 600, 650, 636, $v('additionalUnit'));
        $b .= $this->box('42 Цена товара', 650, 600, 763, 636, $v('invoiceValue'));
        $b .= $this->box('43 Код МОС', 763, 600, 880, 636, $g ? $v('mos') : '');
        return $b;
    }

    private function extraSheet(array $m, array $chunk, int $sheet): string
    {
        $h = '<div class="sheet-title">ДОБАВОЧНЫЙ ЛИСТ ДЕКЛАРАЦИИ НА ТОВАРЫ</div>';
        $h .= '<table class="grid"><tr><td width="30%"><span class="lbl">1 ДЕКЛАРАЦИЯ</span><br>'.$this->e(implode(' ', array_filter($m['kind']))).'</td><td width="20%"><span class="lbl">3 Формы</span><br>'.$sheet.' / '.$m['sheetCount'].'</td><td><span class="lbl">2 Отправитель/Экспортер</span><br>'.$this->e(self::cut($m['consignor'], 160)).'</td></tr></table>';
        foreach ($chunk as $g) {
            $h .= '<table class="grid">';
            $h .= '<tr><td rowspan="5" width="45%"><span class="lbl">31 Грузовые места и описание товаров</span><br>'.$this->text(self::cut($g['description'], 600)).'</td>';
            $h .= '<td width="10%"><span class="lbl">32 Товар</span><br>'.$g['ordinal'].'</td><td colspan="2"><span class="lbl">33 Код товара</span><br>'.$this->e(trim($g['commodityCode'].' '.$g['intellectualProperty'].' '.$g['additionalInfo'])).'</td></tr>';
            $h .= '<tr><td><span class="lbl">34 Код страны происх</span><br>'.$this->e(trim($g['origin'].' '.$g['preferentialOrigin'])).'</td><td><span class="lbl">35 Вес брутто (кг)</span><br>'.$g['grossMass'].'</td><td><span class="lbl">36 Преференция</span><br>'.$this->e($g['preference']).'</td></tr>';
            $h .= '<tr><td><span class="lbl">37 ПРОЦЕДУРА</span><br>'.$this->e(trim($g['procedure'].' '.$g['movementFeature'])).'</td><td><span class="lbl">38 Вес нетто (кг)</span><br>'.$g['netMass'].'</td><td><span class="lbl">39 Квота</span><br>'.$this->e($g['quota']).'</td></tr>';
            $h .= '<tr><td colspan="3"><span class="lbl">40 Общая декларация/Предшествующий документ</span><br>'.$this->e($g['previousDocuments']).'</td></tr>';
            $h .= '<tr><td><span class="lbl">41 Дополнит.единицы</span><br>'.$this->e($g['additionalUnit']).'</td><td><span class="lbl">42 Цена товара</span><br>'.$g['invoiceValue'].'</td><td><span class="lbl">43 Код МОС</span><br>'.$this->e($g['mos']).'</td></tr>';
            $h .= '<tr><td colspan="2"><span class="lbl">44 Дополнит. информация / Представ. документы</span>'.$this->documentLines($g['documents']).'</td><td><span class="lbl">45 Таможенная стоимость</span><br>'.$g['customsValue'].'</td><td><span class="lbl">46 Статистическая стоимость</span><br>'.$g['statisticalValue'].'</td></tr>';
            $h .= '<tr><td colspan="4"><span class="lbl">47 Исчисление платежей</span>'.$this->paymentTable($g['payments'], true).'</td></tr>';
            $h .= '</table>';
        }
        return $h;
    }

    private function supplement(array $m): string
    {
        $h = $this->reg();
        $h .= '<table class="grid"><tr><th width="12%">№</th><th style="text-align:center">2 Отправитель/Экспортер</th></tr><tr><td></td><td>'.$this->text($m['consignor']).'</td></tr></table>';
        $h .= '<table class="grid"><tr><th width="12%">№</th><th style="text-align:center">14 Декларант</th></tr><tr><td></td><td>'.$this->text($m['declarant']).'</td></tr></table>';
        $h .= '<div class="caption">Транспортная информация</div><table class="grid"><tr><th width="5%">Нет</th><th>18-21</th><th>Код</th><th>Страна регистрации</th><th>Код типа ТС</th><th>Код марки ТС</th><th>Наименование объекта на котором установлен прибор учета товаров</th></tr>';
        foreach (['18' => $m['arrivalParts'], '21' => $m['borderParts']] as $graph => $parts) {
            if (implode('', $parts) === '') continue;
            $h .= '<tr><td>1</td><td>Графа - '.$graph.'</td><td>'.$this->e($parts[0]).'</td><td>'.$this->e($parts[1]).'</td><td>'.$this->e($parts[2]).'</td><td></td><td></td></tr>';
        }
        $h .= '</table>';
        $h .= '<div class="caption">Графа 33. Код товара</div><table class="grid"><tr><th>№ товара</th><th>Код товара</th><th>Код соблюдения запретов и ограничений</th></tr>';
        foreach ($m['goods'] as $g) $h .= '<tr><td>'.$g['ordinal'].'</td><td>'.$this->e($g['commodityCode']).'</td><td>'.$this->e($g['prohibitionCodes']).'</td></tr>';
        $h .= '</table>';
        $h .= '<table class="grid"><tr><th colspan="8" style="text-align:center">39 Квота</th></tr><tr><th>Номер товара</th><th>Остаток квоты в количественном выражении</th><th>Количество товара в количественном выражении, необходимое для списания квоты</th><th>Код единицы измерения</th><th>Код дополнительной характеристики и параметра, используемых при исчислении таможенных пошлин, налогов</th><th>Остаток квоты в стоимостном выражении</th><th>Количество товара в стоимостном выражении, необходимое для списания квоты</th><th>Код валюты</th></tr>';
        foreach ($m['goods'] as $g) if ($g['quota'] === 'Да') $h .= '<tr><td>'.$g['ordinal'].'</td><td></td><td></td><td></td><td></td><td></td><td></td><td></td></tr>';
        $h .= '</table>';
        $h .= '<table class="grid"><tr><th style="text-align:center">29 Орган въезда/выезда</th></tr><tr><td>'.$this->e($m['borderOffice']).'</td></tr></table>';
        $h .= '<table class="grid"><tr><th style="text-align:center">30 Местонахождение товаров</th></tr><tr><td>'.$this->text(str_replace('; ', "\n", $m['location'])).'</td></tr></table>';
        $h .= '<table class="grid"><tr><th width="12%">№</th><th style="text-align:center">54 Место и Дата</th></tr><tr><td></td><td>'.$this->text($m['signature']).'</td></tr></table>';
        return $h;
    }

    private function documentsSheet(array $m): string
    {
        $h = $this->reg().'<div class="caption">Графа 44 Дополнительная информация</div>';
        $h .= '<table class="grid"><tr><th>№</th><th>№</th><th>Код</th><th>№ Документа</th><th>Дата</th><th>Название</th><th>Номер ЗТК, где будет осуществляться хранение товаров</th><th>Код ТО, зарегистрировавшего документ или в регионе деятельности которого будут храниться товары</th><th>Заявляемый срок совершения таможенной операции или ее окончания</th><th>Код представления</th></tr>';
        foreach ($m['goods'] as $g) foreach ($g['documents'] as $index => $doc)
            $h .= '<tr><td>'.$g['ordinal'].'</td><td>'.($index + 1).'</td><td>'.$this->e($doc['code']).'</td><td>'.$this->e($doc['number']).'</td><td>'.$this->e($doc['date']).'</td><td>'.$this->e($doc['name']).'</td><td></td><td></td><td></td><td>'.$this->e($doc['presentation']).'</td></tr>';
        return $h.'</table>';
    }

    private function paymentsSheet(array $m): string
    {
        $h = $this->reg().'<div class="caption">Платежи</div><table class="grid"><tr><th>№ Товара</th><th>№</th><th>Код платежа</th><th>Основа начисления</th><th>Ставка</th><th>Сумма</th><th>СП</th></tr>';
        foreach ($m['goods'] as $g) foreach ($g['payments'] as $index => $p)
            $h .= '<tr><td>'.$g['ordinal'].'</td><td>'.($index + 1).'</td><td>'.$p['code'].'</td><td>'.$p['base'].'</td><td>'.$this->e($p['rate']).'</td><td>'.$p['amount'].'</td><td>'.$p['method'].'</td></tr>';
        return $h.'</table>';
    }

    private function descriptionSheet(array $m): string
    {
        $h = $this->reg().'<div class="caption">Графа 31 Описание товара</div><table class="grid"><tr><th width="8%">№ Товара</th><th>Комментарии</th></tr>';
        foreach ($m['goods'] as $g) $h .= '<tr><td>'.$g['ordinal'].'</td><td>'.$this->text($g['description']).'</td></tr>';
        return $h.'</table>';
    }

    /** First five documents of graph 44: code, number, date, name with long values cut by an ellipsis. */
    private function documentLines(array $documents): string
    {
        $rows = '';
        // DT-44: one record per line, «03011/1 000-ЕА ОТ 08.04.2025» — code/presentation, number, «ОТ» and the date.
        foreach (array_slice($documents, 0, 5) as $doc) $rows .= '<tr><td>'.$this->e(self::documentLine($doc)).'</td></tr>';
        return '<table class="docs">'.$rows.'</table>';
    }

    public static function documentLine(array $doc): string
    {
        $code = $doc['code'].($doc['presentation'] !== '' ? '/'.$doc['presentation'] : '');
        return trim($code.' '.$doc['number'].($doc['date'] !== '' ? ' ОТ '.$doc['date'] : ''));
    }

    private function paymentTable(array $payments, bool $total): string
    {
        $h = '<table class="docs"><tr><td class="lbl">Вид</td><td class="lbl">Основа начисления</td><td class="lbl">Ставка</td><td class="lbl">Сумма</td><td class="lbl">СП</td></tr>';
        $sum = BigDecimal::zero();
        foreach ($payments as $p) { $h .= '<tr><td>'.$p['code'].'</td><td>'.$p['base'].'</td><td>'.$this->e($p['rate']).'</td><td>'.$p['amount'].'</td><td>'.$p['method'].'</td></tr>'; $sum = $sum->plus(self::raw($p['amount'])); }
        if ($total) $h .= '<tr><td colspan="5">Всего: '.self::decimal((string)$sum, 2).'</td></tr>';
        return $h.'</table>';
    }

    private function graphB(array $m): string
    {
        $h = '<table class="docs"><tr><td class="lbl">Вид</td><td class="lbl">Сумма</td><td class="lbl">Валюта</td><td class="lbl">Дата</td><td class="lbl">Документ</td></tr>';
        foreach ($m['graphB'] as $row) $h .= '<tr><td>'.$this->e($row['code']).'</td><td>'.$row['amount'].'</td><td>'.$row['currency'].'</td><td>'.$this->e($row['date']).'</td><td>'.$this->e($row['document']).'</td></tr>';
        return $h.'<tr><td colspan="5">Общая сумма, подлежащая уплате (взысканию) или возврату: '.$m['total'].' KZT</td></tr></table>';
    }

    private function reg(): string { return '<div class="reg">Рег. номер </div>'; }

    /**
     * Graph 54 by blocks 1 and 2 of subparagraph 49: the representative (registry and contract), the signatory with
     * position and contact, the identity document (54.2а), the power of attorney, then the place and the date (DD.MM.YYYY).
     */
    public static function signatureText(array $d): string
    {
        $date = fn($value) => is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $m) ? $m[3].'.'.$m[2].'.'.$m[1] : (string)($value ?? '');
        $join = fn(array $parts, string $glue = ', ') => implode($glue, array_values(array_filter(array_map(fn($part) => trim((string)$part), $parts), fn($part) => $part !== '')));
        $lines = [];
        if (($d['representativeUsed'] ?? null) === true) $lines[] = $join(['Реестр № '.($d['representativeRegistry'] ?? ''), ($d['representativeContractNumber'] ?? null) ? 'договор № '.$d['representativeContractNumber'].(($d['representativeContractDate'] ?? null) ? ' от '.$date($d['representativeContractDate']) : '') : '']);
        $lines[] = $join([$join([mb_strtoupper((string)($d['signatoryLastName'] ?? '')), $d['signatoryFirstName'] ?? '', $d['signatoryMiddleName'] ?? ''], ' '), $d['signatoryPosition'] ?? '', $d['signatoryContact'] ?? '']);
        $lines[] = trim((string)($d['signatoryIdentityDocument'] ?? ''));
        if (($d['authorityRequired'] ?? null) === true) $lines[] = $join(['Доверенность № '.($d['authorityNumber'] ?? ''), ($d['authorityDate'] ?? null) ? 'от '.$date($d['authorityDate']) : '', ($d['authorityValidUntil'] ?? null) ? 'до '.$date($d['authorityValidUntil']) : ''], ' ');
        $lines[] = $join([$d['signatoryPlace'] ?? '', $date($d['signatureDate'] ?? null)]);
        return implode("\n", array_values(array_filter($lines, fn($line) => $line !== '')));
    }

    private function cells(array $parts): string
    {
        return '<table class="docs"><tr>'.implode('', array_map(fn($part) => '<td>'.$this->e((string)$part).'</td>', $parts)).'</tr></table>';
    }

    /** Absolutely positioned graph box on the reference grid; plain text is cut to the box size. */
    /** $corner: text in the upper right corner of the box after «№» (graph 2: foreign AEO number, DT-02 print format). */
    private function box(string $label, int $x1, int $y1, int $x2, int $y2, string $content, bool $html = false, string $corner = ''): string
    {
        $k = self::MM; $w = ($x2 - $x1) * $k; $h = ($y2 - $y1) * $k;
        if (!$html) {
            $lines = max(1, (int)floor(($h - ($label === '' ? 1 : 3)) / 3.0)); $chars = max(4, (int)floor($w / 1.55));
            $content = $this->text(self::fit($content, $chars, $lines));
        }
        $style = sprintf('left:%.1fmm;top:%.1fmm;width:%.1fmm;height:%.1fmm', $x1 * $k, $y1 * $k, $w - 1.2, $h - 0.8);
        return '<div class="box" style="'.$style.'">'.($corner !== '' ? '<div class="corner">'.$this->e($corner).'</div>' : '').($label !== '' ? '<div class="lbl">'.$this->e($label).'</div>' : '').'<div class="val">'.$content.'</div></div>';
    }

    /** Cuts text to the lines that fit; the last kept line ends with an ellipsis when text was dropped. */
    public static function fit(string $text, int $chars, int $lines): string
    {
        $out = [];
        foreach (explode("\n", $text) as $paragraph) {
            $paragraph = trim($paragraph);
            while ($paragraph !== '' || $out === []) {
                $out[] = mb_substr($paragraph, 0, $chars); $paragraph = mb_substr($paragraph, $chars);
                if ($paragraph === '') break;
            }
        }
        if (count($out) <= $lines) return implode("\n", $out);
        $kept = array_slice($out, 0, $lines); $last = array_pop($kept);
        $kept[] = mb_substr($last, 0, max(1, $chars - 1)).'…';
        return implode("\n", $kept);
    }

    public static function cut(string $text, int $length): string { return mb_strlen($text) > $length ? mb_substr($text, 0, $length).'…' : $text; }

    /** Payment rows for print: zero sums dropped, fee 1010 based on its own sum at "<k> МРП", method "ИУ". */
    private static function payments(array $payments, string $feeMultiplier): array
    {
        $rows = [];
        foreach ($payments as $p) {
            if (BigDecimal::of((string)$p['amount'])->isZero()) continue;
            $fee = $p['code'] === '1010';
            $rows[] = ['code' => (string)$p['code'], 'base' => self::decimal($fee ? (string)$p['amount'] : (string)$p['base'], 2), 'rate' => $fee ? trim($feeMultiplier.' МРП') : ($p['rate'] === null ? '' : self::trimZeros((string)$p['rate']).' %'), 'amount' => self::decimal((string)$p['amount'], 2), 'method' => 'ИУ'];
        }
        return $rows;
    }

    /** Graph 16: the declared origin, else the single origin of all goods, else «РАЗНЫЕ». */
    private static function documents(array $records, string $goodsId, string $date): array
    {
        $catalog = new Classifiers(); $rows = [];
        foreach ($records as $record) {
            if (($record['goodsIds'] ?? []) !== [] && !in_array($goodsId, $record['goodsIds'], true)) continue;
            $code = (string)($record['kind'] ?? '');
            $kind = $code !== '' ? $catalog->document($code, $date !== '' ? $date : null) : null;
            $number = trim((string)($record['number'] ?? ''));
            $rows[] = ['code' => $code, 'number' => $number === '' ? 'н/д' : $number, 'date' => self::date($record['date'] ?? null), 'name' => mb_strtoupper((string)($kind['name'] ?? $record['name'] ?? '')), 'presentation' => (string)($record['presentationCode'] ?? '')];
        }
        return $rows;
    }

    private static function date(?string $value): string
    {
        if ($value === null || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m)) return (string)$value;
        return $m[3].'.'.$m[2].'.'.$m[1];
    }

    /** "25950.00" -> "25950,00": fixed scale, comma, no thousands separator. */
    public static function decimal(mixed $value, int $scale): string
    {
        if ($value === null || $value === '') return '';
        try { return str_replace('.', ',', (string)BigDecimal::of((string)$value)->toScale($scale, RoundingMode::HalfUp)); }
        catch (\Throwable) { return (string)$value; }
    }

    private static function raw(string $printed): string { return str_replace(',', '.', $printed); }

    private static function trimZeros(string $value): string { return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value; }

    private function text(string $value): string { return nl2br($this->e($value)); }

    private function e(string $value): string { return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
}
