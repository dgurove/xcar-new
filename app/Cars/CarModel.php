<?php

namespace App\Cars;

use App\Search\Term;
use App\Support\FastAttributes;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['brand_id', 'slug', 'name', 'name_ru', 'class', 'year_from', 'year_to'])]
class CarModel extends Model
{
    use FastAttributes;

    /** Модель завели, переименовали или удалили — словарь `Names` перечитает справочник. */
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
     * Модель по имени или русскому имени: кусок (поиск) или начало (`prefix`, подсказка поля «Модель»). Слово поиска ищется и
     * другими написаниями, что знает словарь (`Names::spellings`: «монджаро» — Monjaro, «tigian» — Tiguan, «Х6» — X6);
     * подсказка поля — только как набрано.
     */
    public function scopeSearch(Builder $q, string $word, bool $prefix = false): Builder
    {
        $word = mb_strtolower(trim($word));
        if ($word === '') {
            return $q;
        }
        $likes = array_map(fn ($w) => Term::like($w, $prefix), [$word, ...($prefix ? [] : Names::spellings($word)['models'])]);

        return $q->where(function ($m) use ($likes) {
            foreach ($likes as $like) {
                $m->orWhereRaw('lower(car_models.name) like ?', [$like])->orWhereRaw('lower(car_models.name_ru) like ?', [$like]);
            }
        });
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    /**
     * Модель марки по любому написанию — справочник, потом словарь (`Names::knownModel`): «Ср-В» у Honda — это CR-V,
     * «Акркана» у Renault — Arkana. Нет — null: искать модель везде так, а заводить — только `resolve`.
     */
    public static function known(Brand $brand, string $name, bool $typos = true): ?self
    {
        $name = trim($name);
        $find = fn (string $n) => $brand->models()->where('slug', Brand::slugFor($n))->orWhere(fn ($q) => $q->where('brand_id', $brand->id)->whereRaw('lower(name) = ?', [mb_strtolower($n)]))->first();
        if ($model = $find($name)) {
            return $model;
        }
        $known = Names::knownModel($brand, $name, typos: $typos);

        return $known ? $find($known) : null;
    }

    /**
     * Найти модель марки (`known`), иначе завести — под именем из словаря, если он её знает. `$typos` false — вписано человеком
     * («Добавить «…»», 11.12.2026): опечатки OCR не допускаются, «Tayron X» заводится сам, а не становится «Tayron».
     */
    public static function resolve(Brand $brand, string $name, bool $typos = true): self
    {
        if ($model = self::known($brand, $name, $typos)) {
            return $model;
        }
        $name = trim($name);
        $known = Names::knownModel($brand, $name, typos: $typos);

        return $brand->models()->create(['slug' => Brand::slugFor($known ?? $name), 'name' => $known ?? $name]);
    }
}
