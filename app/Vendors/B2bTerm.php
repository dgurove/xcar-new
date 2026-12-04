<?php

namespace App\Vendors;

use App\Offers\Pricing;
use App\Support\FastAttributes;
use App\Support\Plural;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Условие B2B (01.12.2026, владелец: «диапазоны и условия выставляем МЫ для страховых… могут к оценке прибавить 15 %, а не 5 %,
 * и тогда это buy now — гарантируют, что переоценок больше не будет; чем меньше надбавка, тем для них лучше условия»).
 * У вендора несколько: наценка ступенями (`floor_rules`, как `Pricing::RULES`) и что за неё — цена окончательная (без
 * переоценок), без торгов, срок обязывающего, оплата и вывоз в днях, свой текст. Настраивают админы в «Настройках → B2B»,
 * страховая на b2b.xcar.ru выбирает одно у каждой цены (видит только `active`). «По умолчанию» — своя отметка `is_default`
 * (`pick`; до 04.12.2026 — первое по порядку, порядок теперь только для показа): по нему закупочная из писем, СМС и бота
 * (`Pricing::rulesFor`), его b2b выбирает заранее. Предложение хранит снимок (`offers.b2b_term`, `snapshot`).
 */
#[Fillable(['vendor_id', 'name', 'position', 'active', 'is_default', 'floor_rules', 'final_price', 'no_auction', 'binding_days', 'pay_days', 'pickup_days', 'note', 'extras'])]
class B2bTerm extends Model
{
    use FastAttributes;

    protected $table = 'b2b_terms';

    protected function casts(): array
    {
        return [
            'active' => 'bool',
            'is_default' => 'bool',
            'floor_rules' => 'array',
            'final_price' => 'bool',
            'no_auction' => 'bool',
            'binding_days' => 'int',
            'pay_days' => 'int',
            'pickup_days' => 'int',
            'extras' => 'array',
        ];
    }

    protected static function booted(): void
    {
        // Ступени вендора — в `Pricing::vendors` раз на запрос: правка условия до конца запроса видна по-старому, дальше — новая.
        static::saved(fn () => Pricing::forget());
        static::deleted(fn () => Pricing::forget());
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function scopeOrdered(Builder $q): Builder
    {
        return $q->orderBy('position')->orderBy('id');
    }

    /** Условия вендора по порядку; `shown` — только показанные страховой. @return Collection<int, self> */
    public static function of(Vendor|int|null $vendor, bool $shown = false): Collection
    {
        $id = $vendor instanceof Vendor ? $vendor->id : $vendor;

        return $id ? self::where('vendor_id', $id)->when($shown, fn ($q) => $q->where('active', true))->ordered()->get() : new Collection;
    }

    /** Условие по умолчанию вендора (`pick`). */
    public static function defaultFor(Vendor|int|null $vendor): ?self
    {
        return self::pick(self::of($vendor));
    }

    /** Умолчание среди условий: показанное с отметкой «По умолчанию», иначе первое показанное, иначе первое. */
    public static function pick(\Illuminate\Support\Collection $terms): ?self
    {
        return $terms->first(fn (self $t) => $t->is_default && $t->active) ?? $terms->firstWhere('active', true) ?? $terms->first();
    }

    /** Ступени в порядке (`Pricing::clean`); битые — без наценки. */
    public function rules(): array
    {
        return Pricing::clean($this->floor_rules) ?? Pricing::FLAT;
    }

    /**
     * Что даёт условие — короткими тегами в строке (страховой и в CRM): наценка при этой оценочной («+10 %»; без оценочной —
     * только одна ступень), затем гарантии и сроки. Своё текстом — не тег, его показывают отдельно.
     *
     * @return list<string>
     */
    public function tags(?int $value = null): array
    {
        $rules = $this->rules();

        return array_values(array_filter([
            $value ? Pricing::markup($value, $rules) : (count($rules) === 1 ? Pricing::markup(1, $rules) : null),
            ...$this->promiseTags(),
        ]));
    }

    /** Гарантии, сроки и свои условия варианта словами (без наценки): теги у страховой и в CRM. @return list<string> */
    public function promiseTags(): array
    {
        return self::promises($this->only(['final_price', 'no_auction', 'binding_days', 'pay_days', 'pickup_days']) + ['extras' => $this->extraLabels()]);
    }

    /** Свои условия варианта подписями по порядку: «документы курьером», «хранение за счёт страховой 30 дней». @return list<string> */
    public function extraLabels(): array
    {
        return array_map(fn (array $c) => self::label($c['name'], $c['value']), self::own($this->extras));
    }

    /**
     * Свои условия варианта (04.12.2026: у каждого варианта свой перечень) — `[{name, value}]` по порядку; мусор — мимо.
     *
     * @return list<array{name: string, value: ?string}>
     */
    public static function own(mixed $extras): array
    {
        return array_values(array_filter(array_map(fn ($c) => is_array($c) && filled($c['name'] ?? null)
            ? ['name' => (string) $c['name'], 'value' => filled($c['value'] ?? null) ? (string) $c['value'] : null] : null, (array) $extras)));
    }

    /** Тегом строчной, как встроенные («без переоценок»); сокращение («ПТС у нас») — как вписали; значение — следом. */
    public static function label(string $name, ?string $value): string
    {
        $second = mb_substr($name, 1, 1);
        $name = mb_strlen($name) > 1 && mb_strtoupper($second) === $second && mb_strtolower($second) !== $second
            ? $name : mb_strtolower(mb_substr($name, 0, 1)).mb_substr($name, 1);

        return $value ? $name.' '.$value : $name;
    }

    /**
     * Гарантии и сроки словами — из условия или его снимка у предложения.
     *
     * @return list<string>
     */
    public static function promises(array $t): array
    {
        $days = fn (?int $n, string $what, bool $work = false) => $n ? $what.' '.$n.' '.($work ? 'раб. ' : '').self::dayWord($n) : null;

        return array_values(array_filter([
            ! empty($t['final_price']) ? 'без переоценок' : null,
            ! empty($t['no_auction']) ? 'без торгов' : null,
            $days($t['binding_days'] ?? null, 'обязывающее'),
            $days($t['pay_days'] ?? null, 'оплата', true),
            $days($t['pickup_days'] ?? null, 'вывоз'),
            // Свои условия — подписями (у снимка предложения — как были в ту минуту).
            ...array_map('strval', (array) ($t['extras'] ?? [])),
        ]));
    }

    /**
     * Страховая обещала цену окончательной (условие «без переоценок» в снимке предложения) — название условия; иначе null.
     * Переоценку по такой машине не запрещаем, но предупреждаем красной строкой (`x-offer.reprice`, `x-route.reprice-step`).
     */
    public static function finalName(\App\Offers\Offer $offer): ?string
    {
        $t = $offer->b2b_term;

        return is_array($t) && ! empty($t['final_price']) ? (string) ($t['name'] ?? '') : null;
    }

    /** Наценка словами по ступеням: «до 500 000 +50 000 ₽, до 2 000 000 +10%, дальше +200 000 ₽». */
    public function rulesLabel(): string
    {
        return Pricing::rulesLabel($this->rules());
    }

    /** Закупочная от оценочной по этому условию. */
    public function floorFrom(int $value): int
    {
        return Pricing::floorFrom($value, $this->rules());
    }

    /** Снимок у предложения: что выбрала страховая, каким оно было в ту минуту. */
    public function snapshot(): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'floor_rules' => $this->rules(),
            ...$this->only(['final_price', 'no_auction', 'binding_days', 'pay_days', 'pickup_days', 'note']), 'extras' => $this->extraLabels()];
    }

    /** Для браузера страховой: ключ, ступени, название, теги без наценки. */
    public function forScreen(): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'rules' => $this->rules()];
    }

    private static function dayWord(int $n): string
    {
        return Plural::of($n, ['день', 'дня', 'дней']);
    }
}
