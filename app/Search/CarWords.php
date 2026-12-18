<?php

namespace App\Search;

use App\Cars\Car;
use App\Cars\Settlement;
use App\Offers\Offer;
use Illuminate\Database\Eloquent\Builder;

/**
 * Слова запроса про машину — одно правило на все списки и шапку: каждое слово должно найтись хоть в чём-то (марка и
 * модель по имени и русскому имени — «рио», «крета», год, кусок VIN, и что добавит сам список), слова между собой — И. Раньше «марка ilike» было
 * написано около двенадцати раз тремя способами, и «Kia Rio» не находилось нигде: фраза сравнивалась целиком.
 */
final class CarWords
{
    /**
     * Слова ищутся в машине дорожки (`Cars\Car`: марка, модель, год, VIN) — у предложения, ТС парковки и лота закупки одна
     * и та же запись.
     *
     * @param  Builder  $q  запрос дорожки со связью `car`
     * @param  null|callable(Builder, string, string): void  $more  ещё места для слова (`$q`, слово, `like` слова)
     * @param  null|callable(Builder): void  $vinOpen  где кусок VIN искать можно; null — везде (CRM, парковка)
     */
    public static function apply(Builder $q, Term $t, ?callable $more = null, bool $vin = true, ?callable $vinOpen = null): Builder
    {
        foreach ($t->words as $word) {
            $like = Term::like($word);
            $q->where(function ($one) use ($word, $like, $more, $vin, $vinOpen) {
                $one->whereHas('car', fn ($c) => $c->where(fn ($w) => $w->whereHas('brand', fn ($b) => $b->search($word))
                    ->orWhereHas('model', fn ($m) => $m->search($word))
                    ->orWhereRaw('cast(cars.year as text) = ?', [$word])))
                    // Кусок VIN любой длины: последние четыре знака, начало без цифр. Где VIN скрыт — нет: подбором куска по
                    // знаку его восстановили бы целиком (13.10.2026).
                    ->when($vin, fn ($v) => $v->orWhere(fn ($x) => $x->whereHas('car', fn ($c) => $c->whereRaw('lower(cars.vin) like ?', [$like]))->when($vinOpen, $vinOpen)));
                if ($more) {
                    $more($one, $word, $like);
                }
            });
        }

        return $q;
    }

    /**
     * Слово само по себе находится хоть у одной машины — маркой или моделью (и их написаниями, `Names::spellings`), годом,
     * куском VIN или номера убытка, — или это город предложений. Поиск в шапке так отбрасывает слова, которых нет нигде,
     * когда по всем словам пусто (`Term::relaxed`): «быстрое», «одобрение», «серии» у машины, записанной «530D».
     */
    public static function found(string $word): bool
    {
        return self::kind($word) !== null;
    }

    /**
     * Есть ли вообще машина, у которой находится каждое слово запроса (город — у предложения, его здесь не спрашивают): без
     * списков и прав, по одной таблице машин. Проход поиска в шапке без такой машины пуст — его не делают: второй проход
     * стоит столько же, сколько первый.
     */
    public static function any(Term $t): bool
    {
        $q = Car::query();
        foreach ($t->words as $word) {
            if (self::kind($word) !== 'city') {
                $q->where(fn ($c) => self::onCar($c, $word));
            }
        }

        return $q->exists();
    }

    /** @var array<string, ?string> слово → `car`, `city` или null (нет нигде) — в памяти процесса минуту */
    private static array $kinds = [];

    private static int $kindsAt = 0;

    private static function kind(string $word): ?string
    {
        // Пока набирают, одни и те же слова спрашиваются на каждую букву.
        if (time() - self::$kindsAt >= 60 || count(self::$kinds) > 500) {
            [self::$kinds, self::$kindsAt] = [[], time()];
        }
        if (array_key_exists($word, self::$kinds)) {
            return self::$kinds[$word];
        }

        return self::$kinds[$word] = match (true) {
            Car::query()->where(fn ($c) => self::onCar($c, $word))->exists() => 'car',
            // Город — именем целиком и только тот, где есть предложения: среди 155 тыс. мест справочника есть и «Привет».
            Settlement::query()->whereRaw("replace(lower(settlements.name), 'ё', 'е') = ?", [str_replace('ё', 'е', $word)])
                ->whereIn('settlements.id', Offer::query()->select('settlement_id'))->exists() => 'city',
            default => null,
        };
    }

    /** Слово у самой машины: марка, модель, год, кусок VIN или номера убытка. */
    private static function onCar(Builder $c, string $word): void
    {
        $like = Term::like($word);
        $c->whereHas('brand', fn ($b) => $b->search($word))
            ->orWhereHas('model', fn ($m) => $m->search($word))
            ->orWhereRaw('cast(cars.year as text) = ?', [$word])
            ->orWhereRaw('lower(cars.vin) like ?', [$like])
            ->orWhereRaw('lower(cars.claim_ref) like ?', [$like]);
    }
}
