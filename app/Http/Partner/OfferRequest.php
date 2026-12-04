<?php

namespace App\Http\Partner;

use App\Cars\CarFields;
use App\Cars\Identity;
use App\Cars\Vin\Vin;
use App\Offers\Binding;
use App\Offers\Offer;
use App\Offers\Partner\PartnerOffers;
use App\Offers\Pricing;
use App\Support\Money;
use App\Vendors\B2bTerm;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;

/**
 * Правка черновика поставщиком (b2b.xcar.ru, 07.11.2026) — белый список: ТС, документы ТС, характеристики, город, адрес
 * осмотра, описание, оценочная и выбранное условие B2B, срок обязывающего (у вендора по комиссии). Вендор, номер убытка, цены
 * продажи, глазик VIN, показ и метки отбрасываются. Закупочную с клиента не берём: её считает сервер по ступеням условия — и
 * только когда оценочную вписали (пустое поле оценочную машины не стирает: та же колонка — заявленная стоимость парковки).
 * Ступени сам поставщик больше не правит (01.12.2026, владелец: «условия выставляем МЫ, они выбирают» — `Vendors\B2bTerm`):
 * условие — только показанное его вендору, чужое или скрытое — по умолчанию. VIN другой машины не пишется: «уже в работе» без
 * подробностей. Чужое предложение — 404 ещё до проверки полей.
 */
class OfferRequest extends FormRequest
{
    public const BLOCKS = ['car', 'papers', 'specs'];

    private const OWN = ['settlement_id', 'inspection_address', 'description', 'value', 'b2b_term_id', 'binding_until'];

    public function authorize(): bool
    {
        // Не 403 и не ошибки полей, а 404 — как у любого чужого адреса: по ответу не узнать, есть ли такое предложение.
        abort_unless($this->user()?->isSupplier() && ($offer = $this->route('offer')) instanceof Offer && PartnerOffers::opens($this->user(), $offer), 404);

        return true;
    }

    /** Поля машины — как у модератора: без вендора и номера убытка (их поставщик не меняет), руля и состояния (поля закупки). */
    public static function carFields(): array
    {
        return array_values(array_diff(CarFields::names(Offer::class, ...self::BLOCKS), ['vendor_id', 'claim_ref', 'steering', 'condition']));
    }

    protected function prepareForValidation(): void
    {
        CarFields::clean($this, Offer::class, $this->route('offer')?->engine_volume);
        if ($this->has('value')) {
            $this->merge(['value' => Money::rubles($this->input('value'))]);
        }
    }

    public function rules(): array
    {
        return [
            ...Arr::only(CarFields::rules(Offer::class, self::BLOCKS), self::carFields()),
            'settlement_id' => ['nullable', 'exists:settlements,id'],
            'inspection_address' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'value' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'b2b_term_id' => ['nullable', 'integer'],
            'binding_until' => ['nullable', 'date'],
            '_fields' => ['nullable', 'array'],
        ];
    }

    public function attributes(): array
    {
        return ['brand_id' => 'марка', 'model_id' => 'модель', 'value' => 'максимальная ставка', 'vin' => 'VIN', 'year' => 'год'];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($v) {
            if ($v->errors()->isNotEmpty()) {
                return;
            }
            $offer = $this->route('offer');
            $data = $v->getData();
            // Цену отдают только у ТС с маркой и моделью: без них мы его не опознаем.
            $brand = array_key_exists('brand_id', $data) ? $data['brand_id'] : $offer?->brand_id;
            $model = array_key_exists('model_id', $data) ? $data['model_id'] : $offer?->model_id;
            if (filled($data['value'] ?? null) && (! $brand || ! $model)) {
                $v->errors()->add($brand ? 'model_id' : 'brand_id', 'Укажите марку и модель');
            }
            // VIN другой машины у нас — ни слияния, ни её номера и названия в ошибке.
            $vin = Vin::full((string) ($data['vin'] ?? ''));
            if ($vin && $vin !== $offer?->vin && Identity::carByVin($vin, $offer?->car_id)) {
                $v->errors()->add('vin', 'ТС с этим VIN уже в работе');
            }
        });
    }

    /** Данные для `UpdateOffer`: тронутое из белого списка; закупочная — по ступеням выбранного условия с сервера. */
    public function payload(Offer $offer): array
    {
        $only = $this->has('_fields') ? array_values((array) $this->input('_fields')) : null;
        $data = Arr::only($this->validated(), [...self::carFields(), ...self::OWN]);
        if ($only !== null) {
            $data = Arr::only($data, $only);
        }
        if (! Binding::applies($offer)) {
            unset($data['binding_until']);
        }
        $term = self::term($offer, $data['b2b_term_id'] ?? null);
        unset($data['b2b_term_id']);
        // Оценочную не вписали — она не трогается (и закупочной нет); вписали — закупочная по ступеням условия, у предложения —
        // снимок условия и его ступени (по чему посчитали). Вендор без условий — ступени, как были.
        if (($data['value'] ?? null) > 0) {
            $rules = $term?->rules() ?? Pricing::rulesFor($offer);
            $data['floor_rules'] = $rules;
            $data['floor_price'] = Pricing::floorFrom((int) $data['value'], $rules);
            $data['b2b_term_id'] = $term?->id;
            $data['b2b_term'] = $term?->snapshot();
            // Срок обязывающего — от условия, если в нём он есть (и обязывающее у вендора вообще бывает).
            if ($term?->binding_days && Binding::applies($offer)) {
                $data['binding_until'] = now()->addDays($term->binding_days)->setTime(23, 59);
            }
        } else {
            unset($data['value']);
        }

        return $data;
    }

    /** Условие, которое выбрал поставщик: только показанное его вендору, иначе — по умолчанию; у вендора без условий — нет. */
    public static function term(Offer $offer, mixed $id): ?B2bTerm
    {
        $shown = B2bTerm::of($offer->vendor_id, shown: true);

        return $shown->firstWhere('id', (int) $id) ?? B2bTerm::pick($shown);
    }
}
