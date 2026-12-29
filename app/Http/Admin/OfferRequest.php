<?php

namespace App\Http\Admin;

use App\Cars\CarFields;
use App\Cars\DamageCause;
use App\Cars\DamageZone;
use App\Cars\OwnerContacts;
use App\Cars\Papers;
use App\Mail\Extraction\Code;
use App\Offers\AudienceRules;
use App\Offers\Flag;
use App\Offers\Offer;
use App\Offers\SaleCity;
use App\Offers\OfferState;
use App\Offers\Pricing;
use App\Offers\Tag;
use App\Support\Money;
use App\Vendors\Kind;
use App\Vendors\Vendor;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

class OfferRequest extends FormRequest
{
    /**
     * Что правит модератор: ТС, вендор и номер убытка, закупочная и «С НДС» (цены от страховой бывают и так, и так),
     * описание. Цена продажи, заявленная, минимальная,
     * галки, метки, приём и круг показа — админу; лишнее из запроса отбрасывается, а не сохраняется.
     */
    public const MODERATOR = [
        'brand_id', 'model_id', 'year', 'mileage', 'vin', 'show_vin', 'show_address', 'body', 'transmission', 'drive', 'fuel',
        'engine_volume', 'engine_power', 'color', 'settlement_id', 'sale_settlement_id', 'inspection_address', 'description', 'floor_price', 'value', 'vendor_id', 'claim_ref',
        'prices_include_vat', 'supplier_vat', 'supplier_vat_source', 'supplier_vat_message_id', 'supplier_vat_at', 'vehicle_category', 'plate', 'pts', 'sts', 'policy_no', 'body_no', 'chassis_no', 'binding_until', 'floor_rules',
    ];

    /** Сверх того модератору с галкой «Цена продажи…» (`Offers\Selling`, 29.12.2026): цены продажи и поля «Показа». */
    private const SELLER = ['asking_price', 'publish_price', 'min_bid_price', 'min_bid_share', 'bids_close_at', 'audience_rules',
        'chat_enabled', 'share_locked', 'recommended', 'garage_allowed', 'exclusive_off'];

    protected function prepareForValidation(): void
    {
        // Поля машины — одной чисткой с парковкой (`CarFields::clean`): VIN, цвет, коды, пробег, объём литрами.
        CarFields::clean($this, Offer::class, $this->route('offer')?->engine_volume);
        // Целые рубли (Money::rubles): клавиатура с запятой даёт набрать «1 200 000,5» — копейки отбрасываются, а не
        // приклеиваются к рублям.
        $this->merge(collect($this->only(['floor_price', 'value', 'publish_price', 'asking_price', 'min_bid_price']))
            ->map(fn ($v) => Money::rubles($v))
            ->all());
    }

    public function rules(): array
    {
        // Черновик без вендора, номера убытка (ДЛ), марки и модели не сохраняется (владелец 02.10.2026): по номеру письма
        // страховой находят предложение, от вендора — маршрут, круг показа и НДС. Номер — у страховой и лизинговой, у
        // своего транспорта и физлица его нет. Карточка строки шлёт только тронутые поля — там прежнее «можно пусто».
        $full = ! $this->has('_fields') && $this->route('offer')?->state === OfferState::Draft;
        $vendor = $this->filled('vendor_id') ? Vendor::badges()->get((int) $this->input('vendor_id')) : null;
        $need = fn (bool $when = true) => $full && $when ? 'required' : 'nullable';

        // Поля машины — одними правилами с парковкой (`CarFields::rules`), обязательность черновика — здесь.
        return [...CarFields::rules(Offer::class), ...[
            'brand_id' => [$need(), 'exists:brands,id'],
            'model_id' => [$need(), 'exists:car_models,id'],
            'show_vin' => ['boolean'],
            'show_address' => ['boolean'],
            'damage_cause' => ['nullable', Rule::enum(DamageCause::class)],
            'damage_zones' => ['nullable', 'array'],
            'damage_zones.*' => [Rule::enum(DamageZone::class)],
            'is_runnable' => ['nullable', 'boolean'],
            'has_keys' => ['nullable', 'boolean'],
            'papers' => ['nullable', Rule::enum(Papers::class)],
            'incident_date' => ['nullable', 'date'],
            'description' => ['nullable', 'string', 'max:5000'],
            'settlement_id' => ['nullable', 'exists:settlements,id'],
            'sale_city_same' => ['nullable', 'boolean'],
            'sale_settlement_id' => ['nullable', 'exists:settlements,id'],
            'inspection_address' => ['nullable', 'string', 'max:255'],
            // Владелец и его телефоны — карточка «Получение» (19.10.2026: без правил форма молча их отбрасывала).
            'insured_name' => ['nullable', 'string', 'max:120'],
            // Номер сотрудника поставщика — ошибкой поля, молча не теряется (`SupplierPhones::rule`, 03.12.2026).
            'insured_phone' => ['nullable', 'string', 'max:40', \App\Offers\SupplierPhones::rule()],
            'insured_phone2' => ['nullable', 'string', 'max:40', \App\Offers\SupplierPhones::rule()],
            // Контакты владельца списком (`x-route.contacts`, 17.11.2026): пишутся через `OwnerContacts::fields`.
            'contacts' => ['nullable', 'array', 'max:10'],
            'contacts.*.name' => ['nullable', 'string', 'max:80'],
            'contacts.*.phone' => ['nullable', 'string', 'max:40', \App\Offers\SupplierPhones::rule()],
            'floor_price' => ['nullable', 'integer', 'max:100000000'],
            'value' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            // Диапазоны наценки предложения (07.11.2026) — JSON из `x-offer.floor-rules`, приводит `Pricing::clean`.
            'floor_rules' => ['nullable', 'string', 'max:2000', fn ($a, $v, $fail) => filled($v) && Pricing::clean($v) === null ? $fail('Диапазоны не сходятся. Границы должны расти, последний диапазон «дальше»') : null],
            'publish_price' => ['nullable', 'integer', 'max:100000000', ...($this->filled('asking_price') ? ['lte:asking_price'] : [])],
            'asking_price' => ['nullable', 'integer', 'max:100000000'],
            'min_bid_price' => ['nullable', 'integer', 'max:100000000'],
            'min_bid_share' => ['nullable', 'numeric', 'between:0,1'],
            'prices_include_vat' => ['nullable', 'boolean'],
            'supplier_vat' => ['nullable', 'integer', \Illuminate\Validation\Rule::in(\App\Billing\Vat::RATES)],
            'tags' => ['nullable', 'array'],
            'tags.*' => ['string', 'max:40'],
            'tag_colors' => ['nullable', 'json'],
            'bids_close_at' => ['nullable', 'date'],
            'chat_enabled' => ['boolean'],
            'share_locked' => ['boolean'],
            'recommended' => ['boolean'],
            'garage_allowed' => ['boolean'],
            'audience_rules' => ['nullable', 'json'],
            'vendor_id' => [$need(), 'exists:vendors,id'],
            'answer_by' => ['nullable', 'date'],
            'flags' => ['nullable', 'array'],
            'flags.*' => ['string', Rule::enum(Flag::class)],
            'holder' => ['nullable', 'string', 'max:80'],
            'contact_name' => ['nullable', 'string', 'max:80'],
            'contact_email' => ['nullable', 'email', 'max:120'],
            // «б/н» — только у вендора, у которого так бывает (`claim_ref_optional`, ТИТ 17.10.2026).
            'claim_ref' => [$need(in_array($vendor?->kind, [Kind::Insurer, Kind::Leasing], true)), 'string', 'max:60', function ($attr, $value, $fail) {
                $owner = Vendor::find($this->input('vendor_id', $this->route('offer')?->vendor_id));
                if (Code::isNone($value) && ! $owner?->claim_ref_optional) {
                    $fail('У '.($owner?->name ?? 'вендора').' номер обязателен');
                }
            }],
            'insurer_deadline_at' => ['nullable', 'date'],
            'binding_until' => ['nullable', 'date'],
        ]];
    }

    public function attributes(): array
    {
        return ['brand_id' => 'марка', 'model_id' => 'модель', 'plate' => 'госномер', 'pts' => 'ПТС', 'sts' => 'СТС', 'body_no' => 'номер кузова', 'chassis_no' => 'номер шасси', 'vendor_id' => 'вендор', 'claim_ref' => 'номер', 'asking_price' => 'цена продажи', 'floor_price' => 'закупочная цена', 'value' => 'оценочная стоимость', 'publish_price' => 'заявленная цена', 'insured_name' => 'владелец', 'insured_phone' => 'телефон', 'insured_phone2' => 'ещё телефон', 'binding_until' => 'срок обязывающего предложения'];
    }

    /**
     * Данные для UpdateOffer. Редактор черновика присылает всю форму: не пришла галка — снята, не пришёл список — пуст.
     * Страница опубликованного, сделки и гаража — только тронутое, как окно (22.12.2026: спрятанные «Цены» уходили со всей
     * формой, и сохранение пробега могло вернуть цену, которую тем временем поменяли).
     * Карточка строки присылает только тронутые поля и их имена в `_fields[]` (save_bar_controller): остальное не трогаем,
     * иначе каждое сохранение перетирало бы чужие правки и сбрасывало галки, которых в запросе нет.
     */
    public function payload(): array
    {
        $only = $this->has('_fields') ? array_values((array) $this->input('_fields')) : null;
        $sent = fn (string $key) => $only === null || in_array($key, $only, true);
        $data = $this->validated();
        if ($only !== null) {
            $data = Arr::only($data, $only);
        }
        // «Конец приёма» шторки «Показ» пустой, а у машины срок уже прошёл: прошедший срок в поле не подставляется (21.12.2026),
        // пустое тут — «не трогали», а не «снять срок». Иначе сохранение «Кому показывать» у машины с закрытым приёмом стирало срок,
        // и приём открывался заново без срока.
        if (array_key_exists('bids_close_at', $data) && blank($data['bids_close_at'])
            && ($offer = $this->route('offer')) instanceof \App\Offers\Offer && $offer->bids_close_at && ! $offer->bids_close_at->isFuture()) {
            unset($data['bids_close_at']);
        }
        // Контакты владельца списком — сам список и первый контакт в прежние поля (их читают логистика и уведомления).
        if (array_key_exists('contacts', $data)) {
            $data = array_merge(Arr::except($data, ['contacts', 'insured_name', 'insured_phone', 'insured_phone2']), OwnerContacts::fields((array) $data['contacts']));
        }
        // Галки и «кому» блока «Показ» — только когда он был в форме (`_show`): в сделке и в гараже редактор его не
        // рисует (06.10.2026), и сохранение полей ТС не должно их сбрасывать.
        $show = $only !== null || $this->has('_show');
        $showOnly = ['chat_enabled', 'share_locked', 'recommended', 'garage_allowed'];
        // НДС поставщика ставкой (20.11.2026) вместо галки «С НДС»: пустое — «не указан»; вписал человек — главнее писем.
        if ($sent('supplier_vat') && $this->has('supplier_vat')) {
            $data['supplier_vat'] = $this->filled('supplier_vat') ? $this->integer('supplier_vat') : null;
            $data['supplier_vat_source'] = $data['supplier_vat'] === null ? null : 'human';
            $data['supplier_vat_message_id'] = null;
            $data['supplier_vat_at'] = now();
        }
        foreach (['show_vin', 'show_address', 'chat_enabled', 'share_locked', 'recommended', 'garage_allowed'] as $flag) {
            if ($sent($flag) && ($show || ! in_array($flag, $showOnly, true))) {
                $data[$flag] = $this->boolean($flag);
            }
        }
        if (array_key_exists('floor_rules', $data)) {
            // Не тронули — как было (свои поставщика остаются своими, даже если совпадают с вендором); поправили — свои.
            $rules = Pricing::clean($this->input('floor_rules'));
            if ($rules === null || (($offer = $this->route('offer')) && $rules === Pricing::rulesFor($offer))) {
                unset($data['floor_rules']);
            } else {
                $data['floor_rules'] = $rules;
            }
        }
        // Снять эксклюзив за оценку переключателем шторки «Показ» (`UpdateOffer`): тому, кто продаёт.
        $sells = ($offer = $this->route('offer')) instanceof \App\Offers\Offer && \App\Offers\Selling::opens($this->user(), $offer);
        if ($this->boolean('exclusive_off') && $show && $sells) {
            $data['exclusive_off'] = true;
        }
        if ($sent('audience_rules') && $show) {
            // Волны показа приходят JSON-строкой из шторки «Кому»; пустые или как у вендора — «как у вендора» (null).
            $vendor = $this->filled('vendor_id') ? Vendor::find($this->integer('vendor_id')) : $this->route('offer')?->vendor;
            $data['audience_rules'] = AudienceRules::own($this->input('audience_rules'), $vendor);
        }
        // Город продажи — галка «Продаём там же» и город (`x-offer.sale-city`): тронули любое — решает `SaleCity::from` (город факта — тоже «совпадает»).
        unset($data['sale_city_same']);
        if (($sent('sale_city_same') || $sent('sale_settlement_id')) && $this->has('sale_city_same')) {
            // Город факта — вписанный этой же правкой, иначе нынешний: он же «совпадает».
            $fact = $this->has('settlement_id') ? ($this->integer('settlement_id') ?: null) : $this->route('offer')?->settlement_id;
            $data['sale_settlement_id'] = SaleCity::from($this->all(), $fact);
        }
        // Повреждений, «на ходу» и ключей в формах больше нет (блок «Состояние» убран, 30.09.2026): чего нет в запросе — не трогаем.
        if ($sent('damage_zones') && $this->has('damage_zones')) {
            $data['damage_zones'] = $this->validated('damage_zones') ?? [];
        }
        if ($sent('tags')) {
            $data['tags'] = array_values(array_filter($this->validated('tags') ?? []));
        }
        if ($sent('tag_colors')) {
            // Цвет своей метки: только известные цвета и только строки-названия.
            $colors = json_decode((string) $this->input('tag_colors'), true);
            $data['tag_colors'] = collect(is_array($colors) ? $colors : [])
                ->filter(fn ($c, $n) => is_string($n) && mb_strlen($n) <= 40 && array_key_exists($c, Tag::COLORS))->all() ?: null;
        }
        // Признаки ставит разбор писем, в редакторе их нет: отсутствие в форме — не «снять все».
        if ($this->has('flags')) {
            $data['flags'] = array_values(array_filter($data['flags']));
        }
        foreach (['is_runnable', 'has_keys'] as $tri) {
            if ($sent($tri) && $this->has($tri)) {
                $data[$tri] = $this->filled($tri) ? $this->boolean($tri) : null;
            }
        }

        if ($this->user()->canManageCrm()) {
            return $data;
        }
        // Вендор у опубликованного ведёт маршрут и волны показа — модератор меняет его только в черновике.
        $draft = $this->route('offer')?->state === OfferState::Draft;

        return Arr::only($data, [...($draft ? self::MODERATOR : array_diff(self::MODERATOR, ['vendor_id'])), ...($sells ? self::SELLER : [])]);
    }
}
