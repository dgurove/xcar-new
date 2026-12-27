<?php

namespace App\Tasks\Sources;

use App\Billing\Bank\Transaction;
use App\Offers\Bid;
use App\Offers\SupplierLetterWait;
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
        'batch_refused' => 'refused',
        'reward' => 'reward',
    ];

    /** Подпись задачи «N …» по числу. */
    private const WORDS = [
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
            $out[] = new Draft(key: 'batch:'.$kind->value, kind: $kind, title: self::title($kind, $n), since: $row->since ? Carbon::parse($row->since) : null, count: $n);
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
            // «Есть подтверждения», приём закрыт — выбрать (шаг «Выбор подтверждения»). Черновики после приёма без подтверждений стоят
            // на том же шаге — это «Без подтверждений», не здесь.
            // Согласился на нашу цену — своя срочная задача (`Sources\AgreedBids`). Ждём письма поставщика (Т-Страхование) — отдавать
            // пока нечего, не дело (27.12.2026, `SupplierLetterWait::OFFER_SQL`); письмо пришло — дело с его прихода.
            Kind::BatchBids => DB::table('offer_tab_index as i')->join('offers', 'offers.id', '=', 'i.offer_id')->where('i.kind', 'offer')->where('i.tab', 'bids')
                ->where('offers.bids_close_at', '<=', now())->whereRaw('not '.Bid::AGREED_SQL)->whereRaw('not '.SupplierLetterWait::OFFER_SQL)
                ->selectRaw('i.offer_id, greatest(offers.bids_close_at, '.SupplierLetterWait::FIRST_SQL.') as since'),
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
