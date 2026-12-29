<?php

namespace App\Offers;

use App\Support\FastAttributes;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use App\Vendors\Vendor;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/** Метка на оффере: название и цвет. Сами метки лежат в offers.tags списком названий. */
#[Fillable(['name', 'color', 'sort'])]
class Tag extends Model
{
    use FastAttributes;

    public const COLORS = ['lime' => 'Лайм', 'orange' => 'Оранжевый', 'red' => 'Красный', 'blue' => 'Синий', 'grey' => 'Серый'];

    /** Цвета меток — токены `--tag-<цвет>-bg|text` в base/tokens.css (в тёмной теме меняются сами). */
    public const PALETTE = ['lime', 'orange', 'red', 'blue', 'grey', 'amber'];

    /** «С НДС» и «Без НДС» — не метки (26.12.2026, владелец): НДС пишется словом у цены (`Offer::vatWord`). Одна проверка на все двери. */
    public static function isVat(mixed $name): bool
    {
        return in_array(preg_replace('/\s+/u', ' ', mb_strtolower(trim((string) $name))), ['с ндс', 'без ндс'], true);
    }

    /** Не заводится меткой и с ТС снимается: НДС и «Уценка» — её ставит цена продажи (`Offers\Markdown`, 28.12.2026; ручная с 20.10 стояла рядом с ней второй). */
    public static function isBuiltIn(mixed $name): bool
    {
        return self::isVat($name) || mb_strtolower(trim((string) $name)) === 'уценка';
    }

    /** Вендоры, чьим предложениям метка ставится сама (11.10.2026, `VendorTags`). */
    public function vendors(): BelongsToMany
    {
        return $this->belongsToMany(Vendor::class, 'tag_vendor');
    }

    /** CSS-переменные цвета для style="" у .tag и .choice-tag. */
    public static function style(?string $color): string
    {
        $c = in_array($color, self::PALETTE, true) ? $color : 'grey';

        return "--tag-bg:var(--tag-{$c}-bg);--tag-text:var(--tag-{$c}-text)";
    }

    /** Цвет метки у предложения: справочник, иначе свой цвет разовой метки, иначе серый. */
    public static function colorOf(string $name, ?array $own = null): string
    {
        $colors = once(fn () => self::query()->pluck('color', 'name')->all());

        return $colors[$name] ?? $own[$name] ?? 'grey';
    }
}
