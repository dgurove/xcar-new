<?php

namespace App\Live;

use App\Live\Jobs\PublishRefresh;
use App\Live\Jobs\PublishRows;
use App\Support\Nav;
use App\Support\Surface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Публикация в хаб. Всегда private=on: кому доставить, решает список тем в
 * токене подписчика. Живое обновление — удобство, а не обязательство:
 * хаб недоступен — пишем в лог и живём дальше.
 */
final class Publisher
{
    /** Окно `refreshSoon`, секунды. */
    public const SOON = 2;

    /**
     * Тихая правка (`calm`): поменялось то, от чего не зависят ни вкладки, ни счётчики, — глаз, порядок, поворот кадра. Экраны
     * перечитываются как обычно, а раскладка вкладок и числа навигации не сбрасываются. 17.12.2026, сотрудники: глаз в
     * просмотре «лагает безумно, нажал — закрылась»; каждое нажатие сбрасывало раскладку, и запрос после ответа пересобирал
     * её под общим замком (`TabIndex::flush`) — на проде 1,4 с в середине, до 10 с, нажатия вставали в очередь.
     */
    private static bool $calm = false;

    /** Публикации внутри — тихие (`$calm`), и хвосты `refreshSoon` / `rowsSoon` тоже. */
    public static function calm(callable $work): mixed
    {
        if (self::$calm) {
            return $work();
        }
        self::$calm = true;
        try {
            return $work();
        } finally {
            self::$calm = false;
        }
    }

    public function __invoke(array|string $topics, string $type, array $data = []): void
    {
        // Только после коммита (18.10.2026): событие изнутри транзакции («Принять», публикация, шаг сделки) уходило раньше,
        // чем запись становилась видна, — другие вкладки перечитывали строку в старом виде, и она оставалась во вкладке,
        // откуда ушла. Вне транзакции — сразу.
        $calm = self::$calm;
        DB::afterCommit(fn () => $this->send($topics, $type, $data, $calm));
    }

    private function send(array|string $topics, string $type, array $data, bool $calm = false): void
    {
        // Событие для сотрудников — счётчики Nav::staffCounts пересчитываются (и без хаба тоже).
        // Раскладку вкладок и числа колеса сбрасывает только событие про предложения, сделки, гараж и закупки (17.11.2026):
        // чат, почта, оплата и парковка шлют события постоянно, и на каждое все открытые «Предложения» пересчитывали
        // раскладку заново. Им — только счётчики навигации. Событие без адресов (`badges` само по себе) — тоже.
        if (! $calm && in_array($type, ['badges', 'refresh', 'rows'], true) && array_intersect([Topics::STAFF, Topics::PARK], (array) $topics)) {
            self::touchesTabs($type, $data) ? Nav::forgetStaffCounts() : Nav::forgetStaffBadges();
        }
        // Личные числа сайта (`Nav::touch`, `forgetSiteCounts`, 18.11.2026): событие человеку — его числа заново, событие
        // каталога (плитка, перечитать список) — «Предложения» и «Галерея» у всех. Событие и так шлёт всё, что эти числа
        // меняет, — тем же людям; кэш на срок полминуты пересчитывал их у каждого без повода.
        $catalog = false;
        foreach ((array) $topics as $topic) {
            if ($type === 'card') {
                // Плитка — про каталог, и шлют её всем, кто видит машину: одной меткой каталога, а не каждому свой сброс.
                $catalog = true;
            } elseif (preg_match('#^user/(\d+)$#', (string) $topic, $m)) {
                Nav::touch((int) $m[1]);
            } elseif ($topic === Topics::CATALOG) {
                $catalog = true;
            }
        }
        if ($catalog) {
            Nav::forgetSiteCounts();
        }
        // Сам запрос к хабу — после ответа (12.12.2026, владелец: «кнопки шустрые»): на кнопку CRM их 6–10, каждый ждал ответа
        // хаба. Сброс чисел выше — сразу: следующая страница автора должна их видеть. Порядок событий тот же (`defer` по очереди),
        // `always` — и когда запрос дальше упал: запись уже в базе. В консоли и очереди — сразу.
        if (app()->runningInConsole()) {
            $this->post($topics, $type, $data);
        } else {
            \Illuminate\Support\defer(fn () => $this->post($topics, $type, $data))->always();
        }
    }

    /**
     * Всем открытым окнам (выкладка: «обновляемся», `release:announce`): общие темы и личные темы тех, кто был на сайте
     * за сутки, — покупатель, поставщик и логист слушают только свою. Мимо счётчиков и кэша — только хаб.
     */
    public function everyone(string $type, array $data = []): void
    {
        $users = DB::table(config('session.table', 'sessions'))->whereNotNull('user_id')
            ->where('last_activity', '>', now()->subDay()->timestamp)->distinct()->pluck('user_id');
        $topics = [Topics::CATALOG, Topics::STAFF, Topics::PARK, ...$users->map(fn ($id) => Topics::user((int) $id))];
        foreach (array_chunk($topics, 300) as $chunk) {
            $this->post($chunk, $type, $data);
        }
    }

    private function post(array|string $topics, string $type, array $data): void
    {
        $hub = (string) config('xcar.mercure.hub');
        if ($hub === '' || ! config('xcar.mercure.publisher_key')) {
            return;
        }
        $body = implode('&', array_map(fn ($t) => 'topic='.rawurlencode($t), (array) $topics))
            .'&'.http_build_query(['type' => $type, 'data' => json_encode($data, JSON_UNESCAPED_UNICODE), 'private' => 'on']);
        try {
            Http::withToken(Jwt::publisher())->withBody($body, 'application/x-www-form-urlencoded')->timeout(3)->post($hub)->throw();
        } catch (Throwable $e) {
            Log::warning('Хаб не принял событие', ['type' => $type, 'topics' => $topics, 'error' => $e->getMessage()]);
        }
    }

    /** Адреса события задевают вкладки колеса «Предложений»: предложения, сделки, гараж, закупки, галерея, оплаты. */
    private static function touchesTabs(string $type, array $data): bool
    {
        $paths = $type === 'rows' ? array_keys($data['paths'] ?? []) : ($data['paths'] ?? []);
        foreach ($paths as $path) {
            // «Оплаты» — тоже: счёт и оплата двигают сделку между вкладками («Оплата» → «Выплата»), а событие счёта несёт
            // только `/work/money` (`Invoice::refreshLists`, `PublishLiveUpdates::invoiceChanged`).
            if (preg_match('#^/(offers|purchases|gallery|work/(deals|garage|money)|deals|garage)(/|$)#', (string) $path)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Событие без строки в ленте (письмо в ящик, файлы из письма, импорт) — тихая карточка уведомления. Живёт там,
     * чью тему слушают: `park` — на парковке, `staff` — в CRM.
     */
    public function toast(array|string $topics, string $message, ?string $href = null, string $icon = 'mail'): void
    {
        $surface = in_array(Topics::PARK, (array) $topics, true) ? Surface::Park : (in_array(Topics::STAFF, (array) $topics, true) ? Surface::Crm : null);
        $this->notice($topics, Banner::plain($message, $href, $icon, $surface));
    }

    /** Карточка уведомления (`Banner`): клиент ставит её в угол, важную — со звуком и до нажатия. */
    public function notice(array|string $topics, array $banner): void
    {
        $this($topics, 'notice', $banner);
    }

    /** Строки ленты об этих объектах погасли — их карточки закрываются во всех вкладках и на всех устройствах. */
    public function noticesRead(array|string $topics, array $subjects): void
    {
        $this($topics, 'notices-read', ['subjects' => array_values($subjects)]);
    }

    /**
     * Перечитать открытые страницы. Запрос Turbo, из которого это пришло (`X-Turbo-Request-Id`), едет с событием: у автора
     * правки Turbo его узнаёт и страницу второй раз не перечитывает — ответ на его форму уже свежий.
     * `here` — пути только этого хоста (04.11.2026): тему `staff` слушают и админы на сайте, а `/offers` там — каталог;
     * помеченное клиент на другом хосте пропускает (`live.js` `here`). Без метки — как прежде: у `staff` бывают и пути
     * сайта (гараж `/garage`, его видит админ).
     */
    public function refresh(array|string $topics, array $paths, ?string $request = null, ?Surface $here = null): void
    {
        $request ??= request()->header('X-Turbo-Request-Id');
        $this($topics, 'refresh', ['paths' => $paths] + (is_string($request) && $request !== '' ? ['request' => $request] : [])
            + ($here ? ['surface' => $here->value] : []));
    }

    /** Хост списков темы: строки (`rows`) — всегда списки CRM или парковки; у смешанных тем метки нет. */
    public static function hostOf(array|string $topics): ?Surface
    {
        return match (array_values(array_unique((array) $topics))) {
            [Topics::STAFF] => Surface::Crm,
            [Topics::PARK] => Surface::Park,
            default => null,
        };
    }

    /**
     * То же для того, что правят пачкой (машина: «✨», импорт, команда по сотне ТС): первое — сразу, всё, что пришло за
     * окно `SOON`, — одним перечитыванием в конце (`PublishRefresh`), а не морф открытой CRM на каждую машину.
     */
    /**
     * То же событие уже ставили в этом веб-запросе (20.12.2026: «Сохранить» в окне денег — счёт выставлен, аннулирован, сохранён по
     * нескольку раз, и каждое ставило то же перечитывание, ~40 запросов к кэшу и лишний хвост `PublishRefresh` у всех): первое
     * и так уходит после коммита со всеми правками. В консоли и очереди — как было: там один «запрос» на весь процесс.
     */
    private static function again(string $key): bool
    {
        if (app()->runningInConsole()) {
            return false;
        }
        $seen = request()->attributes;
        if ($seen->has("live-soon:{$key}")) {
            return true;
        }
        $seen->set("live-soon:{$key}", true);

        return false;
    }

    public function refreshSoon(array|string $topics, array $paths): void
    {
        // Тихий хвост — свой: в общем он сбросил бы раскладку за чужую правку или не сбросил за свою.
        $key = md5(implode(',', (array) $topics).'|'.implode(',', $paths).(self::$calm ? '|calm' : ''));
        if (self::again($key)) {
            return;
        }
        if (Cache::add("live:soon:{$key}", 1, self::SOON)) {
            $this->refresh($topics, $paths);
        } elseif (Cache::add("live:tail:{$key}", 1, 60)) {
            // Хвост несёт запрос автора: у него Turbo второй раз страницу не перечитывает (16.10.2026 — лишний морф под
            // открытой карточкой ловил гонку с переходом к следующей строке).
            $request = request()->header('X-Turbo-Request-Id');
            PublishRefresh::dispatch((array) $topics, $paths, $key, is_string($request) ? $request : null, self::$calm)->delay(self::SOON);
        }
    }

    /**
     * Перечитать в открытых списках только эти строки (`Rows`, ключ — `data-detail-key`): `['/offers' => [номер], '/work/deals'
     * => [id сделки]]`. Строка ушла из списка — уходит с экрана, пришла новая — клиент перечитывает страницу целиком.
     * Пустые списки ключей отбрасываются; запрос автора — как у `refresh`.
     *
     * @param  array<string, list<int|string>>  $rows
     */
    public function rows(array|string $topics, array $rows, ?string $request = null): void
    {
        $rows = array_filter(array_map(fn ($keys) => array_values(array_unique(array_map('strval', $keys))), $rows));
        if (! $rows) {
            return;
        }
        $request ??= request()->header('X-Turbo-Request-Id');
        $this($topics, 'rows', ['paths' => $rows] + (is_string($request) && $request !== '' ? ['request' => $request] : [])
            + (($host = self::hostOf($topics)) ? ['surface' => $host->value] : []));
    }

    /**
     * `rows` для того, что правят пачкой, — как `refreshSoon`: первое сразу, ключи, пришедшие за окно `SOON`, копятся и
     * уходят одним событием в конце (`PublishRows`).
     *
     * @param  array<string, list<int|string>>  $rows
     */
    public function rowsSoon(array|string $topics, array $rows): void
    {
        $rows = array_filter($rows);
        if (! $rows) {
            return;
        }
        $key = md5('rows|'.implode(',', (array) $topics).'|'.implode(',', array_keys($rows)).(self::$calm ? '|calm' : ''));
        if (self::again($key.md5(serialize($rows)))) {
            return;
        }
        if (Cache::add("live:soon:{$key}", 1, self::SOON)) {
            $this->rows($topics, $rows);

            return;
        }
        Cache::lock("live:rows:lock:{$key}", 5)->block(2, function () use ($key, $rows) {
            $kept = Cache::get("live:rows:{$key}", []);
            foreach ($rows as $path => $keys) {
                $kept[$path] = array_values(array_unique([...($kept[$path] ?? []), ...array_map('strval', $keys)]));
            }
            Cache::put("live:rows:{$key}", $kept, 60);
        });
        // Хвост — без запроса автора (18.10.2026): в нём копятся строки разных людей, и автор, узнав свой запрос, пропускал
        // всё событие вместе с чужими строками. Свою строку автор перечитывает сам после формы (`live.js` refreshOwn).
        if (Cache::add("live:tail:{$key}", 1, 60)) {
            PublishRows::dispatch((array) $topics, $key, calm: self::$calm)->delay(self::SOON);
        }
    }

    /**
     * Карточка в ленте: по умолчанию всем в каталоге; покупателям — в их личные темы, каталог они не слушают. `only` —
     * только перерисовать, если она на экране (правка машины): новой плиткой она не въезжает.
     */
    public function card(int $number, array|string $topics = Topics::CATALOG, bool $only = false): void
    {
        $this($topics, 'card', ['number' => $number] + ($only ? ['only' => true] : []));
    }

    public function badges(array|string $topics): void
    {
        $this($topics, 'badges');
    }
}
