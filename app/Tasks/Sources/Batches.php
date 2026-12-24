<?php

namespace App\Tasks\Sources;

use App\Billing\Bank\Transaction;
use App\Offers\Bid;
use App\Offers\Estimate;
use App\Offers\InterestState;
use App\Offers\Offer;
use App\Purchases\Purchase;
use App\Purchases\PurchaseState;
use App\Tasks\Draft;
use App\Tasks\Kind;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Пачки (13.12.2026; с 16.12.2026 — владелец: «как одна задача „Заполнить N закупочных цен“», «из задач перекидывает во вкладку
 * предложений — неудобно и непонятно»): одно дело над многими машинами — одна задача с числом (`Kind::BATCHES`), её машины
 * раскрываются на экране задач (`members`), машина — окном. Состав пачки описан здесь один раз: из него и число задачи, и строки,
 * и для вкладок это та же раскладка `offer_tab_index`, что рисует вкладку, — число задачи равно числу во вкладке. Срок — по самой
 * давней машине внутри (норма вида от её входа во вкладку): есть просроченная — красное.
 */
final class Batches
{
    /** Пачка — вся вкладка колеса «Предложений». */
    private const TABS = [
        'batch_unpriced' => 'unpriced',
        'batch_priced' => 'priced',
        'batch_refused' => 'refused',
        'batch_done' => 'done',
        'batch_auction' => 'auction',
        'reward' => 'reward',
    ];

    /** Подпись задачи «N …» по числу. */
    private const WORDS = [
        'batch_unpriced' => ['Оценить %d предложение', 'Оценить %d предложения', 'Оценить %d предложений'],
        'batch_priced' => ['Опубликовать %d предложение', 'Опубликовать %d предложения', 'Опубликовать %d предложений'],
        'batch_estimates' => ['Проверить оценки: %d предложение', 'Проверить оценки: %d предложения', 'Проверить оценки: %d предложений'],
        'batch_bids' => ['Выбрать подтверждения: %d машина', 'Выбрать подтверждения: %d машины', 'Выбрать подтверждения: %d машин'],
        'reward' => ['Назначить вознаграждение: %d сделка', 'Назначить вознаграждение: %d сделки', 'Назначить вознаграждение: %d сделок'],
        'batch_statement' => ['Разнести поступления: %d', 'Разнести поступления: %d', 'Разнести поступления: %d'],
    ];

    /** @return list<Draft> */
    public static function drafts(): array
    {
        $out = [];
        foreach (Kind::BATCHES as $kind) {
            $row = DB::query()->fromSub(self::query($kind), 'm')->selectRaw('count(*) as n, min(m.since) as since')->first();
            $n = (int) ($row->n ?? 0);
            if ($n === 0) {
                continue;
            }
            // «Выбрать подтверждения» — срок шага «Выбор подтверждения» самой ранней машины (1 д), а не норма вида.
            $due = $kind === Kind::BatchBids ? DB::table('offer_positions')->where('track', 'sale')
                ->whereIn('offer_id', DB::query()->fromSub(self::query($kind), 'm')->select('m.offer_id'))->min('deadline_at') : null;
            $out[] = new Draft(key: 'batch:'.$kind->value, kind: $kind, title: self::title($kind, $n), since: $row->since ? Carbon::parse($row->since) : null,
                stepDue: $due ? Carbon::parse($due) : null, count: $n);
        }

        // Закупка с закрытым приёмом — выбрать цены: своя задача на закупку, строка открывает её страницу.
        foreach (Purchase::where('state', PurchaseState::Open)->where('offers_close_at', '<', now())->get() as $purchase) {
            $out[] = new Draft(key: 'batch:purchase:'.$purchase->id, kind: Kind::BatchPurchase, title: 'Закупка №'.$purchase->number.': выбрать цены',
                since: $purchase->offers_close_at, action: ['label' => 'Открыть', 'href' => '/purchases/'.$purchase->number]);
        }

        return $out;
    }

    /**
     * Состав пачки по порядку — самые давние первыми: машины (`offer_id`, `since`), у «Разнести поступления» — строки выписки (`id`,
     * `since`). only — только эти машины (строки задач по живому обновлению, `X-Live-Rows`). @param ?list<int> $only
     */
    public static function members(Kind $kind, ?array $only = null, ?int $limit = null): Collection
    {
        $q = DB::query()->fromSub(self::query($kind), 'm')->orderBy('m.since')->orderBy($kind === Kind::BatchStatement ? 'm.id' : 'm.offer_id');
        if ($only !== null) {
            $kind === Kind::BatchStatement ? $q->whereRaw('false') : $q->whereIn('m.offer_id', $only ?: [0]);
        }

        return $q->when($limit, fn ($w) => $w->limit($limit))->get();
    }

    /**
     * Сколько в пачке и её первые машины — одним запросом (заголовок стопки: число и фото под названием).
     * @return array{0: int, 1: list<int>} число, машины (у выписки — пусто)
     */
    public static function head(Kind $kind, int $take = 4): array
    {
        $rows = DB::query()->fromSub(self::query($kind), 'm')->selectRaw('m.*, count(*) over () as total')
            ->orderBy('m.since')->orderBy($kind === Kind::BatchStatement ? 'm.id' : 'm.offer_id')->limit($take)->get();

        return [(int) ($rows->first()->total ?? 0), $kind === Kind::BatchStatement ? [] : $rows->pluck('offer_id')->map(fn ($id) => (int) $id)->all()];
    }

    /** Сколько в пачке — то же число, что у задачи. */
    public static function count(Kind $kind): int
    {
        return (int) DB::query()->fromSub(self::query($kind), 'm')->count();
    }

    /** Строка состава на каждую машину (или строку выписки) со временем, с какого она в пачке. */
    private static function query(Kind $kind): Builder
    {
        if ($tab = self::TABS[$kind->value] ?? null) {
            // Ждут новую цену продажи — своя срочная задача (`Sources\NewPrice`), не в пачке «Решить по отказам».
            return self::tab($tab)->when($tab === 'refused', fn ($q) => $q->whereNull('o.new_price_at'))
                ->selectRaw('i.offer_id, coalesce(o.tab_at, o.updated_at) as since');
        }

        return match ($kind) {
            // Ответы менеджеров, что ждут решения (`Estimate::needsDecision`, лаймовый бейдж «На оценке» и «Оцененных»).
            Kind::BatchEstimates => Estimate::query()->needsDecision()
                ->whereIn('offer_estimates.offer_id', DB::table('offer_tab_index')->where('kind', 'offer')->whereIn('tab', ['estimating', 'priced'])->select('offer_id'))
                ->groupBy('offer_estimates.offer_id')->selectRaw('offer_estimates.offer_id, min(offer_estimates.updated_at) as since')->toBase(),
            // «Есть подтверждения», приём закрыт — выбрать (шаг «Выбор подтверждения»). Черновики после приёма без подтверждений стоят
            // на том же шаге — это «Без подтверждений», не здесь.
            // Согласился на нашу цену — своя срочная задача (`Sources\AgreedBids`).
            Kind::BatchBids => self::tab('bids')->where('o.bids_close_at', '<=', now())
                ->whereNotIn('o.id', Offer::query()->whereRaw(Bid::AGREED_SQL)->select('offers.id')->toBase())->selectRaw('i.offer_id, o.bids_close_at as since'),
            // Новый интерес менеджера к машине, что сейчас в галерее (окно не кончилось; прошлые отклики не копим).
            Kind::BatchGallery => DB::table('interests as x')->join('offers as o', 'o.id', '=', 'x.offer_id')->where('x.state', InterestState::New->value)
                ->where('o.gallery_until', '>', now())->whereNotIn('o.state', ['archived', 'cancelled', 'sold', 'delivered', 'garage'])
                ->groupBy('x.offer_id')->selectRaw('x.offer_id, min(x.created_at) as since'),
            Kind::BatchStatement => Transaction::where('state', Transaction::UNMATCHED)->selectRaw('id, created_at as since')->toBase(),
            default => throw new \LogicException('Не пачка: '.$kind->value),
        };
    }

    /** Машины вкладки колеса (вид админа, как её число). */
    private static function tab(string $tab): Builder
    {
        return DB::table('offer_tab_index as i')->join('offers as o', 'o.id', '=', 'i.offer_id')->where('i.kind', 'offer')->where('i.tab', $tab);
    }

    private static function title(Kind $kind, int $n): string
    {
        $forms = self::WORDS[$kind->value] ?? null;

        return $forms ? sprintf(\App\Support\Plural::of($n, $forms), $n) : $kind->label().': '.$n;
    }
}
