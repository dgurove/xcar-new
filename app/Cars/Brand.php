<?php

namespace App\Cars;

use App\Offers\Offer;
use App\Search\Term;
use App\Support\FastAttributes;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

#[Fillable(['slug', 'name', 'name_ru', 'country', 'is_popular'])]
class Brand extends Model
{
    use FastAttributes;

    /** Марку завели, переименовали или удалили — словарь `Names` перечитает справочник. */
    protected static function booted(): void
    {
        // И память процесса машин (`RefCache`, 20.12.2026): у машин сразу новое название.
        foreach (['saved', 'deleted'] as $event) {
            static::$event(function (self $m) {
                Names::forget();
                RefCache::forget(self::class, $m->getKey());
            });
        }
    }

    /**
     * Марка по имени или русскому имени: кусок слова (поиск) или начало (`prefix`, подсказка поля «Марка»). Слово поиска
     * ищется и другими написаниями, что знает словарь (`Names::spellings`: «хендай» — Hyundai, «naval» — Haval); подсказка
     * поля — только как набрано.
     */
    public function scopeSearch(Builder $q, string $word, bool $prefix = false): Builder
    {
        $word = mb_strtolower(trim($word));
        if ($word === '') {
            return $q;
        }
        $likes = array_map(fn ($w) => Term::like($w, $prefix), [$word, ...($prefix ? [] : Names::spellings($word)['brands'])]);

        return $q->where(function ($b) use ($likes) {
            foreach ($likes as $like) {
                $b->orWhereRaw('lower(brands.name) like ?', [$like])->orWhereRaw('lower(brands.name_ru) like ?', [$like]);
            }
        });
    }

    public function offers(): HasMany
    {
        return $this->hasMany(Offer::class);
    }

    public function models(): HasMany
    {
        return $this->hasMany(CarModel::class)->orderBy('name');
    }

    public static function slugFor(string $name): string
    {
        return Str::slug($name) ?: mb_strtolower($name);
    }

    /**
     * Найти по любому написанию; нет — null (разбор письма новых марок не заводит). Сначала словарь `Names`: он знает,
     * что «Lada» — это запись справочника vaz «Lada (ВАЗ)», и не даёт завести её второй раз.
     */
    public static function known(string $name): ?self
    {
        $name = trim($name);
        $found = Names::brand($name)
            ?? self::query()->where('slug', self::slugFor($name))->orWhereRaw('lower(name) = ?', [mb_strtolower($name)])->orWhereRaw('lower(name_ru) = ?', [mb_strtolower($name)])->first();
        // «ВАЗ (Lada)» Мигторга — та же запись, что наша «Lada (ВАЗ)»: каждое из двух написаний по отдельности.
        if (! $found && preg_match('/^(.+?)\s*\((.+)\)$/u', $name, $m)) {
            $found = self::known($m[1]) ?? self::known($m[2]);
        }

        return $found;
    }

    /** Найти по любому написанию, иначе завести. */
    /**
     * Марка по имени, неизвестная — заводится. Код модели маркой не заводится (18.11.2026: «2834Ne», «2824Ln», «278858» —
     * кузова «АвтоМаша» на шасси ГАЗ, у Мигторга и в ЭПТС «марки нет»): имя начинается с буквы и в нём есть две буквы подряд.
     */
    public static function resolve(string $name): ?self
    {
        $name = trim($name);

        return self::known($name) ?? (self::plausible($name) ? self::create(['slug' => self::slugFor($name), 'name' => $name]) : null);
    }

    public static function plausible(string $name): bool
    {
        return preg_match('/^\p{L}/u', $name) === 1 && preg_match('/\p{L}{2}/u', $name) === 1;
    }
}
