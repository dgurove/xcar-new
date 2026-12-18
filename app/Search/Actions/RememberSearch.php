<?php

namespace App\Search\Actions;

use App\Search\Recent;
use App\Support\Icon;
use App\Support\Surface;
use App\Users\Impersonation;
use App\Users\User;
use Illuminate\Support\Carbon;

/**
 * Запомнить в истории поиска (18.12.2026): запрос — когда по нему открыли строку или нажали «Найти», строку выдачи — когда её
 * открыли. Повтор поднимает запись наверх (`used_at`), у человека на хосте держится по `KEEP` каждого вида. Под «Войти как»
 * не пишется: история того, за кого вошли, — его.
 */
final class RememberSearch
{
    public const KEEP = 20;

    public static function query(User $user, string $q, ?Carbon $at = null): void
    {
        $q = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $q)), 0, 100);
        if (mb_strlen($q) < 2) {
            return;
        }
        self::put($user, Recent::QUERY, mb_strtolower($q), ['title' => $q], $at);
    }

    /** @param array<string, mixed> $hit название, вторая строка, адрес, кадр и значок строки — как их видел человек */
    public static function hit(User $user, array $hit, ?Carbon $at = null): void
    {
        $href = self::link($hit['href'] ?? null);
        $title = mb_substr(trim(self::text($hit['title'] ?? null)), 0, 255);
        if (! $href || $title === '') {
            return;
        }
        $sub = mb_substr(trim(self::text($hit['sub'] ?? null)), 0, 255);
        $icon = self::text($hit['icon'] ?? null);
        self::put($user, Recent::HIT, $href, [
            'title' => $title,
            'sub' => $sub !== '' ? $sub : null,
            'href' => $href,
            'photo' => self::link($hit['photo'] ?? null, 1000),
            // Значок — только смысл из словаря (`Icon`) или «avatar» (человек кружком): чужое имя на проде нарисовало бы пустое место.
            'icon' => $icon === 'avatar' || Icon::tryFrom($icon) ? $icon : null,
        ], $at);
    }

    private static function put(User $user, string $kind, string $key, array $values, ?Carbon $at): void
    {
        if (Impersonation::active()) {
            return;
        }
        $surface = Surface::current()->value;
        $row = ['user_id' => $user->id, 'surface' => $surface, 'kind' => $kind, 'key' => $key, 'used_at' => $at ?? now()] + $values;
        Recent::query()->upsert([$row], ['user_id', 'surface', 'kind', 'key'], [...array_keys($values), 'used_at']);
        $old = Recent::query()->mine($user)->where('kind', $kind)->latest('used_at')->offset(self::KEEP)->limit(100)->pluck('id');
        if ($old->isNotEmpty()) {
            Recent::query()->whereIn('id', $old)->delete();
        }
    }

    /**
     * Адрес — свой: путь от корня или полный адрес одного из наших хостов (ТС парковки из CRM — `external`). Чужой адрес в
     * историю не идёт: ссылка из истории вела бы куда угодно.
     */
    private static function link(mixed $url, int $max = 500): ?string
    {
        $url = trim(self::text($url));
        if ($url === '' || mb_strlen($url) > $max) {
            return null;
        }
        // Путь от корня, но не `//host` и не `/\host`: браузер читает обратную косую как прямую и ушёл бы на чужой сайт.
        if (preg_match('#^/(?![/\\\\])#', $url)) {
            return $url;
        }
        $host = parse_url($url, PHP_URL_HOST);
        $hosts = array_map(fn (Surface $s) => $s->host(), Surface::cases());

        return in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true) && in_array($host, $hosts, true) ? $url : null;
    }

    /** Значение из запроса строкой: массив или объект вместо строки — пусто, а не ошибка. */
    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
