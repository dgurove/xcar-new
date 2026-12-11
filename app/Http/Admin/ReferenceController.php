<?php

namespace App\Http\Admin;

use App\Cars\Body;
use App\Cars\Brand;
use App\Cars\CarModel;
use App\Cars\CarText;
use App\Cars\Drive;
use App\Cars\Fuel;
use App\Cars\Settlement;
use App\Cars\Transmission;
use App\Cars\Vin\VinAutofill;
use App\Support\Liters;
use App\Support\Surface;
use App\Vendors\Vendor;
use Illuminate\Http\Request;

/** Подсказки комбобоксов и создание записей справочника на лету. */
class ReferenceController
{
    /** Разбор VIN: что удалось вывести — значения полей и слова для сообщения. */
    public function vin(Request $request, VinAutofill $autofill)
    {
        $guess = $autofill->suggest((string) $request->query('vin', ''));
        $values = $guess['values'];
        if (isset($values['brand_id'])) {
            $values['brand'] = Brand::find($values['brand_id'])?->name;
        }
        if (isset($values['model_id'])) {
            $values['model'] = CarModel::find($values['model_id'])?->name;
        }
        if (isset($values['transmission'])) {
            $values['transmission_label'] = Transmission::from($values['transmission'])->label();
        }
        if (isset($values['drive'])) {
            $values['drive_label'] = Drive::from($values['drive'])->label();
        }
        if (isset($values['fuel'])) {
            $values['fuel_label'] = Fuel::from($values['fuel'])->label();
        }
        if (isset($values['body'])) {
            $values['body_label'] = Body::from($values['body'])->label();
        }

        return response()->json(['valid' => $guess['result']->valid, 'values' => $values, 'filled' => $guess['filled'], 'skipped' => $guess['skipped']]);
    }

    /**
     * Текст про машину кучей («+ Новый», вставка из WhatsApp) — значения полей формы (`CarText`); объём — литрами,
     * как в поле, у списков — подписи для сообщения. Текст едет телом POST: в нём телефоны и имена.
     */
    public function carText(Request $request)
    {
        $values = CarText::parse($request->validate(['text' => ['required', 'string', 'max:5000']])['text']);
        if (isset($values['engine_volume'])) {
            $values['engine_volume'] = Liters::format($values['engine_volume']);
        }

        return response()->json(['values' => $values]);
    }

    public function brands(Request $request)
    {
        $brands = Brand::query()->search((string) $request->query('q', ''), prefix: true)
            ->orderByDesc('is_popular')->orderBy('name')->limit(20)->get();

        return response()->json($brands->map(fn ($b) => ['id' => $b->id, 'label' => $b->name, 'hint' => $b->name_ru]));
    }

    /**
     * Поле «Город» (предложение, парковка, закупка): поиском по началу имени среди 155 тысяч мест ОКТМО — сначала
     * города, потом посёлки, сёла, деревни. Число в запросе — номер региона («никольское 47», «Москва, 77»
     * или просто «77» — тогда первыми крупные места региона). Подпись — «Серпухов, 50»,
     * ниже район и регион: одноимённых мест бывают сотни.
     */
    public function settlements(Request $request)
    {
        $places = Settlement::query()->with('region:id,short')->search((string) $request->query('q', ''))
            ->orderBy('rank')->orderBy('name')->limit(20)->get(['id', 'name', 'type', 'region_code', 'region_id', 'district']);

        return response()->json($places->map(fn (Settlement $s) => [
            'id' => $s->id,
            'label' => $s->title(),
            'hint' => $s->type === 'рег' ? 'регион' : implode(', ', array_filter([$s->districtShort(), $s->region?->short])),
            // Регион — «Куда везти» логистики сам ставит «Внутри региона | Между регионами» по выбранному городу.
            'region' => $s->region_id,
        ]));
    }

    /**
     * Место, которого нет в справочнике (владелец 06.10.2026: «для крайне редких случаев»), — свободным текстом: строкой
     * справочника с типом `своб`, чтобы поле осталось ссылкой и находилось в следующий раз. Номер в конце — регион.
     */
    public function createSettlement(Request $request)
    {
        $place = Settlement::free($request->validate(['name' => ['required', 'string', 'max:120']])['name']);

        return response()->json(['id' => $place['id'], 'label' => $place['title']]);
    }

    public function models(Request $request)
    {
        $models = CarModel::query()->where('brand_id', $request->query('brand'))->search((string) $request->query('q', ''), prefix: true)
            ->orderBy('name')->limit(30)->get();

        return response()->json($models->map(fn ($m) => ['id' => $m->id, 'label' => $m->name, 'hint' => $m->name_ru]));
    }

    public function createBrand(Request $request)
    {
        $brand = Brand::resolve($request->validate(['name' => ['required', 'string', 'max:120']])['name']);
        if (! $brand) {
            throw \Illuminate\Validation\ValidationException::withMessages(['name' => 'Это код модели, а не марка']);
        }

        return response()->json(['id' => $brand->id, 'label' => $brand->name]);
    }

    /** Поле «Вендор» предложения: вендоры CRM (не парковые двойники), действующие, по началу и куску имени. */
    public function vendors(Request $request)
    {
        // Вендоры своей стороны (24.09.2026): на парковке — парковки (`onPark`, город управляющего), в CRM — продажи.
        $side = Surface::current() === Surface::Park ? Vendor::onPark() : Vendor::query()->whereNull('crm_vendor_id');
        $vendors = $side->where('is_active', true)->search((string) $request->query('q', ''))
            ->orderBy('name')->limit(20)->get(['id', 'name']);

        return response()->json($vendors->map(fn ($v) => ['id' => $v->id, 'label' => $v->name]));
    }

    /**
     * «Добавить «ТИТ»» в поле вендора (16.10.2026: письмо новой страховой, а завести её можно было только в настройках).
     * Тот же вендор под другим регистром — тот же (`Vendor::findOrCreateByName`).
     */
    public function createVendor(Request $request)
    {
        $vendor = Vendor::findOrCreateByName($request->validate(['name' => ['required', 'string', 'max:80']])['name']);

        return response()->json(['id' => $vendor->id, 'label' => $vendor->name]);
    }

    public function createModel(Request $request)
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:160'], 'brand' => ['required', 'exists:brands,id']]);
        // Вписано человеком — без допуска опечаток (`typos: false`): «Tayron X» не превращается в «Tayron».
        $model = CarModel::resolve(Brand::findOrFail($data['brand']), $data['name'], typos: false);

        return response()->json(['id' => $model->id, 'label' => $model->name]);
    }
}
