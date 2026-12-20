<?php
declare(strict_types=1);

namespace Customs\Domain;

use Customs\Http\ApiError;

final class Registry
{
    /** Official complete catalogs: a code outside them is an error even after a manual edit. Sample-based lists stay advisory. */
    public const COMPLETE_CATALOGS = ['countries', 'registrationCountries', 'originCountries', 'documentKinds', 'currencies', 'customsOffices', 'goodsLocations', 'deliveryTerms', 'transportModes', 'units', 'nomenclatureUnits', 'payments'];

    private array $data;
    private array $fields;
    public function __construct()
    {
        $this->data = self::resource('fields');
        $this->data['version']='2.0.0';
        foreach($this->data['fields'] as &$field) if($field['id']==='declaration.destinationCountry')$field['profileValue']='KZ';
        unset($field);
        foreach ($this->data['fields'] as &$field) if (StatutoryRules::owns($field['id'])) $field['acquisition'] = ['reference','calculated'];
        unset($field);
        foreach ($this->data['fields'] as &$field) if ($field['id']==='goods.tariffConfirmed') $field['label']='Подтверждаю стандартный импорт без льгот, акциза, исключений ВТО и защитных пошлин; базовая ставка и сноски проверены';
        unset($field);
        $this->fields = array_column($this->data['fields'], null, 'id');
    }
    public static function resource(string $name): array
    {
        static $cache=[];
        if (!in_array($name, ['fields','rules','catalogs','calculation-profile'], true)) throw new \InvalidArgumentException('Unknown registry resource');
        if(isset($cache[$name]))return $cache[$name];
        $data=json_decode(file_get_contents(dirname(__DIR__, 2) . '/resources/registry/' . $name . '.v1.json'), true, 512, JSON_THROW_ON_ERROR);
        if($name==='catalogs') {
            $official=new Classifiers();$old=array_column($data['lists']['countries'],null,'code');
            $data['lists']['countries']=array_map(fn($r)=>['code'=>$r['code'],'label'=>$r['name'],'aliases'=>$old[$r['code']]['aliases']??[]],$official->data()['countries']);
            $dateRules=array_column($data['lists']['documentKinds'],null,'code');
            $data['lists']['documentKinds']=array_map(fn($r)=>['code'=>$r['code'],'label'=>$r['name'],'dateRequired'=>$dateRules[$r['code']]['dateRequired']??true,'restriction'=>$r['restriction']],$official->data()['documents']);
            $data['classifierVersion']=$official->version();
            foreach ($data['files'] ?? [] as $list => $file) $data['lists'][$list] = self::catalogFile($file, $data['lists'][$list] ?? []);
            // Graph 18/21 registration also allows 00 (unknown) and 99 (several countries); graph 16 allows РАЗНЫЕ, НЕИЗВЕСТНО, ЕВРОСОЮЗ.
            $special = array_values(array_filter(self::catalogFile('graph_18_registration.json', []), static fn(array $row): bool => in_array($row['code'], ['00', '99'], true)));
            $data['lists']['registrationCountries'] = [...$data['lists']['countries'], ...$special];
            $origin = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/resources/registry/catalogs/graph_16_origin.json'), true, 512, JSON_THROW_ON_ERROR);
            $data['lists']['originCountries'] = [...$data['lists']['countries'], ...array_map(static fn(string $value): array => ['code' => $value, 'label' => $value], $origin['specialValues'])];
            // Graph 19/31 containers (decision 378, appendices 30-32): length, width/height, type and load; "00" when unknown.
            if (isset($data['containerFile'])) {
                $containers = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/resources/registry/catalogs/' . $data['containerFile']), true, 512, JSON_THROW_ON_ERROR);
                $unknown = ['code' => (string) $containers['missingSizeCode'], 'label' => 'Сведения отсутствуют'];
                $data['lists']['containerLengths'] = [$unknown, ...array_map(static fn(array $row): array => ['code' => (string) $row['code'], 'label' => $row['lengthMm'] === 'иное' ? 'Иная длина' : 'Длина ' . $row['lengthMm'] . ' мм'], $containers['containerLengths'])];
                $data['lists']['containerSizes'] = [$unknown, ...array_map(static fn(array $row): array => ['code' => (string) $row['code'], 'label' => $row['widthMm'] === 'иное' ? 'Иные ширина и высота' : 'Ширина ' . $row['widthMm'] . ' мм, высота ' . $row['heightMm'] . ' мм'], $containers['containerWidthsHeights'])];
                $data['lists']['containerTypes'] = [['code' => (string) $containers['missingTypeCode'], 'label' => 'Сведения отсутствуют'], ...array_map(static fn(array $row): array => ['code' => (string) $row['code'], 'label' => $row['name']], $containers['containerTypes'])];
                $data['lists']['containerLoads'] = array_map(static fn(array $row): array => ['code' => (string) $row['code'], 'label' => $row['name']], $containers['containerLoad']);
            }
            // Graph 36: one list per payment (appendix 7 of decision 378, EAEU and Kazakhstan sections).
            if (isset($data['preferenceFile'])) {
                $preferences = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/resources/registry/catalogs/' . $data['preferenceFile']), true, 512, JSON_THROW_ON_ERROR);
                foreach (['fee' => 'preferencesFee', 'duty' => 'preferencesDuty', 'excise' => 'preferencesExcise', 'vat' => 'preferencesVat'] as $group => $list)
                    $data['lists'][$list] = array_map(static fn(array $row): array => ['code' => $row['code'], 'label' => $row['name'], 'section' => $row['section']], $preferences[$group]);
            }
        }
        return $cache[$name]=$data;
    }
    /**
     * A catalog list from resources/registry/catalogs (the user's ДТ40 reference): code and name of each entry,
     * other attributes kept; aliases of the inline entry with the same code are carried over.
     * Customs offices are coded by the 5-digit national code used in graphs 29/30 and XML; the 8-digit code stays in the label.
     */
    private static function catalogFile(string $file, array $inline): array
    {
        $rows = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/resources/registry/catalogs/' . $file), true, 512, JSON_THROW_ON_ERROR);
        $aliases = array_column($inline, 'aliases', 'code');
        return array_map(static function (array $row) use ($aliases): array {
            $name = trim(preg_replace('/\s+/u', ' ', (string) $row['name']) ?? (string) $row['name']);
            $entry = ['code' => (string) $row['code'], 'label' => $name];
            if (isset($row['nationalCode'])) $entry = ['code' => (string) $row['nationalCode'], 'label' => $name . ' (' . $row['code'] . ')', 'fullCode' => (string) $row['code']];
            foreach ($row as $key => $value) if (!in_array($key, ['code', 'name', 'nationalCode'], true)) $entry[$key] = $value;
            if (isset($aliases[$entry['code']])) $entry['aliases'] = $aliases[$entry['code']];
            // An 8-digit customs office code of a document resolves to the national code of the catalog.
            if (isset($entry['fullCode'])) $entry['aliases'] = [...($entry['aliases'] ?? []), $entry['fullCode']];
            return $entry;
        }, $rows);
    }

    public function field(string $id): array
    {
        return $this->fields[$id] ?? throw new ApiError('FIELD_UNKNOWN', 'Неизвестное поле декларации.');
    }
    public function fields(): array { return $this->fields; }
    public function data(): array { return $this->data; }
    public function extractable(): array
    {
        $inactive=['3','4','7','10','13','27','28','40','48','49','50','51','52','53'];
        return array_filter($this->fields,fn($f)=>in_array('extract',$f['acquisition'],true)&&!isset($f['fixedValue'])&&!isset($f['profileValue'])&&$f['scope']!=='keden'&&($f['dtGraphs']===[]||array_diff($f['dtGraphs'],$inactive)!==[]));
    }
}
