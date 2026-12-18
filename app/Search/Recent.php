<?php

namespace App\Search;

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
        return self::query()->mine($user)->where('kind', $kind)->latest('used_at')->limit($limit)->get();
    }

    /** Человек — кружком с инициалами (`icon` = `avatar`), а не значком. */
    public function isPerson(): bool
    {
        return $this->icon === 'avatar';
    }
}
