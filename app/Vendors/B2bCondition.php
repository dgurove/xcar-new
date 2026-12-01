<?php

namespace App\Vendors;

use App\Support\FastAttributes;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * Своё условие B2B вендора (01.12.2026, владелец: «как удобнее сделать ввод всяких дополнительных приколюх текстовых»): строка
 * матрицы под наценками и встроенными условиями. `check` — галочка («Документы курьером»), `value` — со значением у варианта
 * («Хранение за счёт страховой» → «30 дней»). Отметки — у варианта (`B2bTerm::extras`, ключ — id условия).
 */
#[Fillable(['vendor_id', 'name', 'kind', 'position'])]
class B2bCondition extends Model
{
    use FastAttributes;

    protected $table = 'b2b_conditions';

    protected static function booted(): void
    {
        // Список условий — раз на запрос (`of`): правка в этом же запросе читается заново.
        static::saved(fn () => \Illuminate\Support\Once::flush());
        static::deleted(fn () => \Illuminate\Support\Once::flush());
    }

    public function scopeOrdered(Builder $q): Builder
    {
        return $q->orderBy('position')->orderBy('id');
    }

    /** Условия вендора по порядку, раз на запрос. @return Collection<int, self> */
    public static function of(int $vendorId): Collection
    {
        return once(fn () => self::query()->ordered()->get()->groupBy('vendor_id'))->get($vendorId, new Collection);
    }

    /** Подпись у варианта: «Документы курьером», «Хранение за счёт страховой 30 дней»; не отмечено — null. */
    public function label(mixed $mark): ?string
    {
        if ($mark === null || $mark === false || $mark === '') {
            return null;
        }

        // Тегом строчной, как встроенные («без переоценок»); сокращение («ПТС у нас») — как вписали.
        $name = mb_strtoupper(mb_substr($this->name, 1, 1)) === mb_substr($this->name, 1, 1) && mb_strlen($this->name) > 1
            ? $this->name : mb_strtolower(mb_substr($this->name, 0, 1)).mb_substr($this->name, 1);

        return $this->kind === 'value' && is_string($mark) ? $name.' '.$mark : $name;
    }
}
