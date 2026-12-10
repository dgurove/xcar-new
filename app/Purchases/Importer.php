<?php

namespace App\Purchases;

use App\Cars\Brand;
use App\Cars\CarModel;
use App\Cars\Settlement;
use App\Users\User;
use Illuminate\Support\Facades\DB;

/** Строки файла → машины закупки. Повторный импорт находит своё по ДЛ; правленое руками не перетирается. */
final class Importer
{
    public function __construct(private XlsxReader $reader) {}

    public function preview(Purchase $purchase, string $path): array
    {
        $rows = $this->reader->read($path);
        $known = $purchase->cars()->get()->pluck('dl')->all();
        $stats = ['всего строк' => count($rows), 'новых' => 0, 'уже заведены' => 0, 'не прочитались' => 0, 'со ссылкой на сайт' => 0, 'со ссылкой на облако' => 0];
        foreach ($rows as $row) {
            if ($row['dl'] === null || $row['problems']) {
                $stats['не прочитались']++;

                continue;
            }
            $stats[in_array($row['dl'], $known, true) ? 'уже заведены' : 'новых']++;
            $stats['со ссылкой на сайт'] += $row['site_url'] ? 1 : 0;
            $stats['со ссылкой на облако'] += $row['cloud_url'] ? 1 : 0;
        }

        return ['rows' => $rows, 'stats' => $stats];
    }

    public function import(Purchase $purchase, string $path, User $by): array
    {
        $rows = $this->reader->read($path);
        $known = $purchase->cars()->get()->keyBy('dl');
        $created = $updated = $skipped = 0;
        foreach ($rows as $row) {
            if ($row['dl'] === null || $row['problems']) {
                $skipped++;

                continue;
            }
            DB::transaction(function () use ($purchase, $row, $known, &$created, &$updated) {
                if ($car = $known->get($row['dl'])) {
                    $this->update($car, $row);
                    $updated++;
                } else {
                    $known->put($row['dl'], $this->create($purchase, $row));
                    $created++;
                }
            });
        }
        $purchase->forceFill(['imported_at' => now(), 'imported_by' => $by->id])->save();

        return ['created' => $created, 'updated' => $updated, 'skipped' => $skipped];
    }

    private function create(Purchase $purchase, array $row): Car
    {
        [$brandId, $modelId] = $this->catalog($row['brand'], $row['model']);

        // Закупку лоту — сразу: строка «В закупке № N» в истории машины иначе читала её заново на каждый лот файла.
        $car = $purchase->cars()->make([
            'dl' => $row['dl'], 'ref' => Car::nextRef(), 'brand_id' => $brandId, 'model_id' => $modelId,
            'brand_raw' => $row['brand'], 'model_raw' => $row['model'], 'year' => $row['year'], 'address' => $row['address'],
            'settlement_id' => $this->settlement($row['address'], $row['region'] ?? null), 'vehicle_type' => $row['vehicle_type'], 'kind' => $row['kind'],
            ...array_filter(['vin' => $row['vin'] ?? null, 'mileage' => $row['mileage'] ?? null]),
            'stage' => $row['stage'], ...($this->fssp($row['encumbrance']) ? ['fssp' => true] : []),
            'price_revalued' => $row['price_revalued'], 'price_listing' => $row['price_listing'],
            'site_url' => $row['site_url'], 'cloud_url' => $row['cloud_url'],
            'specs_state' => $row['site_url'] ? ImportState::Pending : ImportState::Skipped,
            'photos_state' => $row['cloud_url'] ? ImportState::Pending : ImportState::Skipped,
        ])->setRelation('purchase', $purchase);
        $car->save();

        return $car;
    }

    private function update(Car $car, array $row): void
    {
        $car->fill(['stage' => $row['stage'], 'price_revalued' => $row['price_revalued'], 'price_listing' => $row['price_listing'], 'kind' => $row['kind'], 'vehicle_type' => $row['vehicle_type'] ?? $car->vehicle_type]);
        // Обременения из файла — признак машины «Ограничения»; файл его ставит, но не снимает.
        if ($this->fssp($row['encumbrance'])) {
            $car->fssp = true;
        }
        if ($row['site_url'] && $row['site_url'] !== $car->site_url) {
            $car->fill(['site_url' => $row['site_url'], 'specs_state' => ImportState::Pending, 'specs_error' => null]);
        }
        if ($row['cloud_url'] && $row['cloud_url'] !== $car->cloud_url) {
            $car->fill(['cloud_url' => $row['cloud_url'], 'photos_state' => ImportState::Pending, 'photos_error' => null]);
        }
        foreach (['year', 'address', 'vin', 'mileage'] as $f) {
            if (($row[$f] ?? null) !== null && ! $car->isLocked($f)) {
                $car->{$f} ??= $row[$f];
            }
        }
        if ($car->townReplaceable() && ($town = $car->townId())) {
            $car->settlement_id = $town;
        }
        if (in_array($car->specs_state, [ImportState::Skipped, ImportState::Gone, ImportState::Failed], true)) {
            foreach (['brand_raw' => $row['brand'], 'model_raw' => $row['model']] as $f => $v) {
                if ($v !== null && ! $car->isLocked($f)) {
                    $car->{$f} = $v;
                }
            }
            [$brandId, $modelId] = $this->catalog($row['brand'], $row['model']);
            if ($brandId && ! $car->isLocked('brand_id')) {
                $car->brand_id = $brandId;
                $car->model_id = $modelId;
            }
        }
        $car->save();
    }

    private function catalog(?string $brand, ?string $model): array
    {
        if (! $brand) {
            return [null, null];
        }
        // Марка и модель — как везде (`Brand::known`, `CarModel::known`): словарь знает «Lada» и «ВАЗ» одной маркой.
        $found = Brand::known($brand);
        if (! $found) {
            return [null, null];
        }
        $carModel = $model ? CarModel::known($found, $model) : null;

        return [$found->id, $carModel?->id];
    }

    /**
     * Место из адреса Carcade («Пермский край, д. Ванюки, …»): регион, тип места, справочник ОКТМО — `Settlement::inAddress`.
     * В декабрьском файле регион — своей колонкой, а в адресе его часто нет («г. Казань, ул. Короленко 58/4»): сначала адрес с
     * регионом, не нашлось — адрес как есть.
     */
    private function settlement(?string $address, ?string $region = null): ?int
    {
        $withRegion = $region && $address ? Settlement::inAddress($region.', '.$address)['id'] ?? null : null;

        return $withRegion ?? Settlement::inAddress($address)['id'] ?? null;
    }

    private function fssp(?string $encumbrance): ?bool
    {
        if (! $encumbrance) {
            return null;
        }
        $v = mb_strtolower($encumbrance);

        return str_contains($v, 'нет') ? false : (str_contains($v, 'фссп') ? true : null);
    }
}
