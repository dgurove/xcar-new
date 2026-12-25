<?php

namespace App\Search;

use App\Offers\Deal;
use App\Support\FastAttributes;
use App\Support\Surface;
use App\Users\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * Запись истории поиска (18.12.2026, `search_recents`): недавний запрос или строка выдачи, открытая из поиска, — у человека
 * на своём хосте, общая для телефона и ПК. Пишут `Actions\RememberSearch`, стирают `Actions\ForgetSearch`; показ — пустой экран
 * раздела «Поиск» (`search/recents`): открытые лентой, запросы строками.
 *
 * @property int $id
 * @property int $user_id
 * @property string $surface
 * @property string $kind
 * @property string $key
 * @property string $title
 * @property string|null $sub
 * @property string|null $href
 * @property string|null $photo
 * @property string|null $icon
 * @property \Illuminate\Support\Carbon $used_at
 */
final class Recent extends Model
{
    use FastAttributes;

    public const QUERY = 'query';

    public const HIT = 'hit';

    /** Строк ленты и запросов на экране. */
    public const SHOWN = 10;

    protected $table = 'search_recents';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['used_at' => 'datetime'];

    public function scopeMine(Builder $q, User $user, ?Surface $surface = null): Builder
    {
        return $q->where('user_id', $user->id)->where('surface', ($surface ?? Surface::current())->value);
    }

    /** @return Collection<int, self> */
    public static function of(User $user, string $kind, int $limit = self::SHOWN): Collection
    {
        $rows = self::query()->mine($user)->where('kind', $kind)->latest('used_at')->limit($limit)->get();

        return $kind === self::HIT && Surface::current() === Surface::Site ? self::toDeals($rows, $user) : $rows;
    }

    /**
     * Машина из истории с тех пор стала его сделкой — плитка ведёт сразу в сделку, как и страница предложения
     * (`Deal::forManager`): без переадресации, и силуэт на нажатие — сделки, а не предложения.
     *
     * @param  Collection<int, self>  $rows
     * @return Collection<int, self>
     */
    private static function toDeals(Collection $rows, User $user): Collection
    {
        $numbers = $rows->mapWithKeys(fn (self $r) => preg_match('#^/offers/(\d+)(?:[?\#]|$)#', (string) $r->href, $m) ? [$r->id => $m[1]] : []);
        if ($numbers->isEmpty()) {
            return $rows;
        }
        // По возрастанию: у машины с двумя сделками остаётся последняя.
        $deals = Deal::query()->where('buyer_id', $user->id)->notCancelled()->whereHas('offer', fn ($o) => $o->whereIn('number', $numbers->values()))
            ->with('offer:id,number')->oldest('id')->get()->keyBy(fn (Deal $d) => (string) $d->offer->number);
        foreach ($rows as $r) {
            if ($deal = $deals->get((string) $numbers->get($r->id))) {
                $r->href = $deal->href();
            }
        }

        return $rows;
    }

    /** Человек — кружком с инициалами (`icon` = `avatar`), а не значком. */
    public function isPerson(): bool
    {
        return $this->icon === 'avatar';
    }
}
