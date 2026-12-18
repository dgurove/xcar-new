<?php

namespace App\Billing;

use App\Park\City;
use App\Park\Vehicle;
use App\Park\VehicleState;
use App\Support\Ago;
use App\Vendors\Vendor;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Счета и акты за месяц (05.11.2026, владелец: «не должно быть понятия „Выставить“ — они должны быть актуальными всегда,
 * просто зафиксировать, если мы их отправили»): документ плательщика за месяц живой — `draft()` считает его заново из
 * данных (ставки, даты приёма и выдачи), ничего не записывая; отправка письмом или «Отправили сами» фиксирует его —
 * `Actions\FixClosingDocument`: номер, строки, `storage_billed_until`, файлы, `sent_at`. Исправили данные после отправки — `drift()` видит
 * разницу, `FixClosingDocument` с `replaces` отправляет исправленный с тем же номером и следующей редакцией, прежний аннулирован.
 *
 * Что входит — строго свой месяц: помесячные ТС — в месяце первого невыставленного дня, по конец месяца (или по день
 * выдачи); «по выбытию» — выбывшие в этом месяце, за весь срок; покупатель — свой отрезок своим документом; эвакуация —
 * своим документом плательщику в месяц своей даты (`tows`).
 *
 * @phpstan-type Item array{key: string, vehicle: Vehicle, payer: string, party: ?Party, ready: bool, cadence: Cadence, from: Carbon, to: Carbon, days: int, amount: float, charges: list<int>, reason: string, tow: bool}
 */
final class Closing
{
    private const CACHE = 'park.closing.v5:';

    /**
     * Строки месяца — невыставленные сутки хранения (`StorageDays`, 30.11.2026) одним запросом, на ТС и плательщика: помесячные
     * ТС — сутки этого месяца (у каждой, что в нём стояла, отправлен прошлый месяц или нет), «по выбытию» — выбывшие в месяце,
     * все их невыставленные сутки. `$without` — как если бы этого счёта не было (сверка и исправление: его сутки и начисления
     * свободны; в базе ничего не меняется); `$only` — только эти ТС. ТС, убранные из документа месяца (`ClosingHolds`), сюда не
     * входят; `$held` — наоборот, только они (плашка «Убрана из документа»).
     *
     * @param  ?list<int>  $only
     * @return Collection<int, Item>
     */
    public static function items(CarbonInterface $month, ?Invoice $without = null, ?array $only = null, bool $held = false): Collection
    {
        StorageDays::extend();
        // Текущий месяц — по сегодня: будущие дни не считаются.
        $end = min(Carbon::instance($month)->endOfMonth()->startOfDay(), now()->startOfDay());
        $begin = Carbon::instance($month)->startOfMonth()->startOfDay();
        $freed = $without ? $without->charges()->where('kind', ChargeKind::Storage->value)->pluck('id')->all() : [];
        // Сутки месяца (по индексу дня) и все сутки выбывших в месяце («по выбытию» — за весь срок) — двумя выборками: условие
        // «или» через ТС индекс дня не брало.
        $cols = ['d.vehicle_id', 'd.day', 'd.payer', 'd.rate', 'd.amount'];
        $scope = fn ($q) => $q->when($only !== null, fn ($x) => $x->whereIn('d.vehicle_id', $only ?: [0]));
        $out = Vehicle::withoutGlobalScopes()->whereBetween('released_at', [$begin->toDateTimeString(), $end->copy()->endOfDay()->toDateTimeString()])->pluck('id')->all();
        $days = StorageDays::open($freed)->whereBetween('d.day', [$begin->toDateString(), $end->toDateString()])->tap($scope)->get($cols)
            ->concat($out ? StorageDays::open($freed)->whereIn('d.vehicle_id', $out)->where('d.day', '<', $begin->toDateString())->tap($scope)->get($cols) : [])
            ->sortBy(fn ($d) => $d->vehicle_id.'|'.$d->day)->groupBy('vehicle_id');
        $vehicles = $days->isEmpty() ? new \Illuminate\Database\Eloquent\Collection : self::vehicles($days->keys()->all());
        // Начисления вне счёта — одной выборкой на всех: запрос на ТС давал 411 запросов на экран (аудит 20.10.2026).
        // Эвакуация — своим документом (архив «СТОЯНКА», 05.11.2026: у СОГАЗа свой договор, у Альфы свой счёт) — `tows()`.
        // Начисления позже месяца (октябрьские при сентябрьском документе) ждут своего месяца.
        $pendingBy = self::free($without)->whereIn('vehicle_id', $vehicles->modelKeys())->where('kind', '!=', ChargeKind::Tow->value)
            ->whereRaw('coalesce(period_from, created_at::date) <= ?', [$end->toDateString()])->get()->groupBy('vehicle_id');
        $items = collect();
        $holds = array_flip(ClosingHolds::ids($month));
        foreach ($vehicles as $v) {
            if (isset($holds[$v->id]) !== $held) {
                continue;
            }
            $cadence = $v->cadence();
            $released = $v->released_at?->copy()->startOfDay();
            $outIn = $released && $released->between($begin, $end);
            $mine = $days->get($v->id);
            if ($cadence === Cadence::Release) {
                // «По выбытию» — только выбывшие в этом месяце, за весь невыставленный срок.
                if (! $outIn) {
                    continue;
                }
                $mine = $mine->filter(fn ($d) => $d->day <= $released->toDateString());
                $reason = 'выбыла '.Ago::day($released);
            } else {
                // Помесячно — сутки своего месяца (05.11.2026: выданное в сентябре не переезжает в октябрь; 30.11.2026: и октябрь
                // не ждёт неотправленного сентября — «в акте за июль нет выданной 29.07», «за октябрь только принятые в октябре»).
                $mine = $mine->filter(fn ($d) => $d->day >= $begin->toDateString() && $d->day <= $end->toDateString());
                $reason = $outIn ? 'выбыла '.Ago::day($released) : 'за '.Carbon::instance($month)->translatedFormat('F');
            }
            // Подряд одного плательщика — одна строка документа (покупатель, дальше снова вендор — три строки).
            $groups = [];
            foreach ($mine as $d) {
                $n = count($groups) - 1;
                if ($n >= 0 && $groups[$n]['payer'] === $d->payer) {
                    $groups[$n]['rows'][] = $d;
                } else {
                    $groups[] = ['payer' => $d->payer, 'rows' => [$d]];
                }
            }
            $pending = $pendingBy->get($v->id, collect());
            foreach ($groups as $n => $g) {
                $rows = collect($g['rows']);
                $party = Ledger::payerParty($v, $g['payer'], false);
                // Начисления вне счёта того же контрагента — в его первый документ.
                $charges = $party?->id ? $pending->where('party_id', $party->id) : collect();
                $pending = $pending->diff($charges);
                $from = Carbon::parse($rows->first()->day);
                $to = Carbon::parse($rows->last()->day);
                $items->push(['key' => $v->id.':'.$n, 'vehicle' => $v, 'payer' => $g['payer'], 'party' => $party, 'ready' => self::ready($party), 'cadence' => $cadence,
                    'from' => $from, 'to' => $to, 'days' => $rows->count(), 'rows' => $rows,
                    'amount' => round((float) $rows->sum('amount') + $charges->sum('amount'), 2), 'charges' => $charges->pluck('id')->values()->all(),
                    'reason' => $reason, 'tow' => false]);
            }
        }

        return $held ? $items : $items->concat(self::tows($end, $without, $only));
    }

    /** ТС, уже взятые со связями за время `batch`: номер → ТС (или null — не та стадия). */
    private static ?array $loaded = null;

    /**
     * Окно «Счетов и актов» считает все живые месяцы подряд (`ClosingDoc::window`), и каждый месяц брал свои ТС со всеми связями
     * заново (18.12.2026, прод: «Закрытие» — 1148 запросов и 12 с). На время `$work` ТС берутся один раз; после — забываются.
     *
     * @template T
     *
     * @param  \Closure(): T  $work
     * @return T
     */
    public static function batch(\Closure $work): mixed
    {
        $outer = self::$loaded;
        self::$loaded ??= [];
        // Сразу все ТС с невыставленными сутками — одной выборкой со связями, а не догрузкой по месяцу.
        self::vehicles(StorageDays::open()->distinct()->pluck('d.vehicle_id')->map(fn ($id) => (int) $id)->all());
        try {
            return $work();
        } finally {
            self::$loaded = $outer;
        }
    }

    /** @param  list<int>  $ids @return \Illuminate\Database\Eloquent\Collection<int, Vehicle> */
    private static function vehicles(array $ids)
    {
        $load = fn (array $ids) => Vehicle::whereIn('state', [VehicleState::Stored, VehicleState::Released])->whereIn('id', $ids)
            ->with(['vendor.party', 'vendor.contacts', 'yard', 'ownerParty', 'buyerParty', 'offer.deal.buyer'])->orderBy('accepted_at')->orderBy('id')->get();
        if (self::$loaded === null) {
            return $load($ids);
        }
        $missing = array_values(array_diff($ids, array_keys(self::$loaded)));
        if ($missing) {
            $found = $load($missing)->keyBy('id');
            foreach ($missing as $id) {
                self::$loaded[$id] = $found->get($id);
            }
        }

        return (new \Illuminate\Database\Eloquent\Collection(array_values(array_filter(array_map(fn ($id) => self::$loaded[$id], $ids)))))
            ->sortBy(fn (Vehicle $v) => [$v->accepted_at?->getTimestamp() ?? PHP_INT_MAX, $v->id])->values();
    }

    /** Первый месяц с невыставленными сутками — с него начинаются живые месяцы «Счетов и актов». */
    public static function earliestOpen(): ?Carbon
    {
        StorageDays::extend();
        $day = StorageDays::open()->min('d.day');

        return $day ? Carbon::parse($day)->startOfMonth() : null;
    }

    /** Начисления, свободные от счёта; у `$without` — и те, что он освободит при аннулировании (начисленные до него). */
    private static function free(?Invoice $without)
    {
        return Charge::whereNull('voided_at')->where(fn ($q) => $q->whereNull('invoice_id')
            ->when($without, fn ($x) => $x->orWhere(fn ($w) => $w->where('invoice_id', $without->id)->where('kind', '!=', ChargeKind::Storage->value)->where('created_at', '<', $without->created_at))));
    }

    /**
     * Эвакуация этого месяца — строкой на ТС и плательщика: в документ эвакуации, а не хранения, в месяц, когда она
     * была (не «всё до конца месяца»: неотправленная сентябрьская в октябрь не переезжает), как бы ни считалось хранение.
     *
     * @param  ?list<int>  $only
     * @return Collection<int, Item>
     */
    private static function tows(CarbonInterface $end, ?Invoice $without = null, ?array $only = null): Collection
    {
        $charges = self::free($without)->whereNotNull('vehicle_id')->where('kind', ChargeKind::Tow->value)
            ->whereRaw('coalesce(period_from, created_at::date) between ? and ?', [Carbon::instance($end)->startOfMonth()->toDateString(), $end->toDateString()])
            ->when($only !== null, fn ($q) => $q->whereIn('vehicle_id', $only))
            ->whereHas('vehicle', fn ($v) => $v->whereNotNull('accepted_at'))
            ->with(['vehicle.vendor.party', 'vehicle.ownerParty', 'vehicle.buyerParty', 'party'])->orderBy('id')->get();

        return $charges->groupBy(fn ($c) => $c->vehicle_id.':'.$c->party_id)->map(function ($rows, $key) {
            $v = $rows->first()->vehicle;
            $party = $rows->first()->party;
            $payer = match (true) {
                $party && $party->id === $v->vendor?->party_id => 'vendor',
                $party && $party->id === $v->owner_party_id => 'owner',
                default => 'buyer',
            };
            $day = fn ($c) => Carbon::parse($c->period_from ?? $c->created_at)->startOfDay();

            return ['key' => 'tow:'.$key, 'vehicle' => $v, 'payer' => $payer, 'party' => $party, 'ready' => self::ready($party), 'cadence' => $v->cadence(),
                'from' => $rows->map($day)->min(), 'to' => $rows->map($day)->max(), 'days' => 0, 'amount' => round((float) $rows->sum('amount'), 2),
                'charges' => $rows->pluck('id')->values()->all(), 'reason' => 'эвакуация', 'tow' => true];
        })->values();
    }

    /**
     * Живой документ группы — счёт, не записанный в базу: строки хранения той же дверью, что запишет отправка
     * (`StorageDays::lines`), начисления, итог, номер, который он получит сейчас. Нечего — null.
     */
    public static function draft(CarbonInterface $month, string $group, ?Invoice $replaces = null): ?Invoice
    {
        $rows = self::rowsOf($month, $group, $replaces);
        if ($rows->isEmpty()) {
            return null;
        }
        $first = $rows->first();
        $v = $first['vehicle'];
        $party = self::payer($first, false);
        if (! $party) {
            return null; // некому: покупатель без контрагента — документ не из чего собрать
        }
        $registry = $first['tow'] || $first['payer'] !== 'buyer';
        $seller = $registry ? Seller::ofVendor($v->vendor) : Seller::for($v);
        $vatRate = $seller->vatRate() ?: null;
        $charges = collect();
        $skipped = [];
        foreach ($rows as $i) {
            if (! $i['tow']) {
                try {
                    $charges = $charges->concat(StorageDays::lines($i['rows'], $i['vehicle'], $party));
                } catch (ValidationException $e) {
                    $skipped[] = $i['vehicle']->titleWithYear().': '.self::message($e);

                    continue;
                }
            }
            if ($i['charges']) {
                $charges = $charges->concat(Charge::whereIn('id', $i['charges'])->get()->each->setRelation('vehicle', $i['vehicle']));
            }
        }
        $total = round((float) $charges->sum('amount'), 2);
        $onTop = $vatRate && $party->vat_on_top;
        // Свой текст документа (основание, строка): черновика — `ClosingText`, иначе исправляемого счёта.
        $texts = ClosingText::for($month, $group);
        // Номер — какой документ получит (`DocNumbers`, 10.12.2026): документ месяца — закреплённый или его место на 1-е число,
        // исправленный — прежний; дата — день номера (1-е число), исправленный — 1-е следующего месяца (11.12.2026, владелец: июнь
        // СОГАЗа ред. 2 стоял «от 30.11.2026» — днём, когда завели редакцию); счёт покупателю — следующий за сегодня.
        $code = $replaces?->code ?? ($registry ? ClosingText::preview($month, $group) : DocNumbers::peek(now()->startOfDay()));
        $invoice = new Invoice([
            'seller' => $seller, 'park' => true, 'direction' => 'issued', 'year' => (int) now()->format('Y'),
            'number' => $replaces?->number ?? Numbering::peek($seller, (int) now()->format('Y')),
            'code' => $code, 'revision' => $replaces ? $replaces->revision + 1 : 0,
            'kind' => $first['tow'] ? ChargeKind::Tow : ChargeKind::Storage, 'month' => $registry ? Carbon::instance($month)->startOfMonth()->toDateString() : null,
            'party_id' => $party->id, 'vehicle_id' => $registry ? null : $v->id,
            'issued_at' => ($registry ? ($replaces ? ClosingText::day($month) : (DocNumbers::dayOf($code) ?? ClosingText::day($month))) : now())->toDateString(),
            'due_at' => ($registry ? now()->addWeekdays($v->vendor?->payment_days ?? 5) : now())->toDateString(),
            'vat' => (bool) $vatRate, 'vat_rate' => $vatRate, 'vat_on_top' => $onTop, 'total' => $onTop ? round($total * (1 + $vatRate / 100), 2) : $total, 'paid' => 0,
        ]);
        $invoice->forceFill($texts ? $texts->only(ClosingText::FIELDS) : ($replaces ? $replaces->only(ClosingText::FIELDS) : []));
        $invoice->setRelation('party', $party)->setRelation('charges', $charges->values())->setRelation('vehicle', $registry ? null : $v)
            ->setRelation('payments', collect())->setRelation('deal', null)->setRelation('media', collect())
            // Не вошедшие ТС с причиной — отношением, а не свойством: модель черновика не записывается.
            ->setRelation('skipped', collect($skipped));

        return $invoice;
    }

    /**
     * Отправленный реестр хранения разошёлся с сутками (дата приёма или выдачи, ставка, тип ТС, ТС задним числом в этом месяце):
     * сколько было и сколько будет у исправленного. Без изменений — null. Считается запросом по суткам (`items` без этого
     * счёта); на запрос — раз (экран зовёт сверку из списка, шапки и таблицы).
     *
     * @return ?array{was: float, now: float}
     */
    public static function drift(Invoice $invoice): ?array
    {
        if (! $invoice->isRegistry() || $invoice->kind !== ChargeKind::Storage || $invoice->state === InvoiceState::Void || ! ($group = self::groupOfInvoice($invoice))) {
            return null;
        }
        // Кэш — до любой правки суток и строк (`StorageDays::version`), контрагентов и вендоров (группа и плательщик), самого счёта.
        $key = self::CACHE.'drift:'.$invoice->id.':'.$invoice->updated_at?->getTimestamp().':'.StorageDays::version().':'
            .md5(Party::max('updated_at').'|'.Vendor::max('updated_at').'|'.today()->toDateString().'|'.City::viewing());
        $drift = Cache::remember($key, 86400, function () use ($invoice, $group) {
            $ids = $invoice->registryVehicles()->pluck('id')->sort()->values()->all();
            $draft = self::draft($invoice->month, $group, $invoice);
            $now = $draft ? (float) $draft->total : 0.0;
            $same = $draft && $draft->charges->pluck('vehicle_id')->filter()->unique()->sort()->values()->all() === $ids;

            // «Без изменений» — false, а не null: null кэш не хранит.
            return abs($now - (float) $invoice->total) < 0.01 && $same ? false : ['was' => (float) $invoice->total, 'now' => $now];
        });

        return $drift ?: null;
    }

    /** Группа зафиксированного реестра — та же, что у живого документа (`groupOf`): по ней его исправляют. */
    public static function groupOfInvoice(Invoice $invoice): ?string
    {
        if (! $invoice->isRegistry()) {
            return null;
        }
        $key = 'p'.$invoice->party_id.':'.$invoice->seller->value;

        return $invoice->kind === ChargeKind::Tow ? 'tow:'.$key : $key;
    }

    /**
     * Убранные из документа месяца ТС этой группы — тем же расчётом, что вошли бы (плашка «Убрана из документа»).
     *
     * @return Collection<int, Item>
     */
    public static function heldOf(CarbonInterface $month, string $group, ?Invoice $replaces = null): Collection
    {
        return self::items($month, $replaces, held: true)->filter(fn ($i) => self::groupOf($i) === $group)->values();
    }

    /**
     * Строки группы; у исправления — только ТС исправляемого счёта.
     *
     * @param  ?list<int>  $only
     * @return Collection<int, Item>
     */
    public static function rowsOf(CarbonInterface $month, string $group, ?Invoice $replaces = null, ?array $only = null): Collection
    {
        // Исправленный — все невыставленные ТС месяца этой группы, а не только прежние (30.11.2026, владелец: Kia Ceed СОГАЗа
        // завели задним числом — «где он в акте за июль?», «не надо отдельно»).
        return self::items($month, $replaces, $only)->filter(fn ($i) => self::groupOf($i) === $group)->values();
    }

    /**
     * Сколько счетов ждёт закрытия прошлого месяца: реестр на плательщика и счёт на ТС покупателя — число у «Закрытия
     * месяца» и на вкладке «Оплаты». Считать дорого (начисления всех ТС) — в кэше, сбрасывают выставление и аннулирование.
     */
    public static function pendingCount(): int
    {
        return self::pending()['count'];
    }

    /**
     * Что ждёт закрытия прошлого месяца — строкой сверху «Оплат» (Питер, 09.10.2026: без неё управляющий про
     * сентябрь не узнал бы): месяц, сколько ТС и на какую сумму, сколько счетов можно выставить (`count`) и скольким
     * вендорам сначала нужны реквизиты (`blocked`). Вендор без реквизитов — дело управляющего, он в числе; покупатель
     * без контрагента — нет: такое число висело бы вечно.
     *
     * @return array{month: string, count: int, cars: int, amount: float, blocked: int}
     */
    public static function pending(): array
    {
        $month = now()->subMonthNoOverflow()->startOfMonth();
        $city = City::viewing();

        // «v2» — с 09.10.2026 в кэше сводка массивом, а не число: прежнее значение под старым ключом не читается.
        return Cache::remember(self::CACHE.$month->format('Y-m').($city ? ":{$city}" : ''), 600, function () use ($month) {
            $items = self::items($month);
            $groups = $items->groupBy(fn ($i) => self::groupOf($i));
            $blocked = $groups->filter(fn ($g) => ! $g->first()['ready'] && $g->first()['payer'] === 'vendor')->count();

            return ['month' => $month->toDateString(), 'count' => $groups->filter(fn ($g) => $g->first()['ready'])->count() + $blocked,
                'cars' => $items->pluck('vehicle.id')->unique()->count(), 'amount' => round((float) $items->sum('amount'), 2), 'blocked' => $blocked];
        });
    }

    /** Сбросить число «выставить» — после счёта или аннулирования парковки (CRM его не трогает). */
    public static function forgetPending(): void
    {
        $month = now()->subMonthNoOverflow()->format('Y-m');
        Cache::forget(self::CACHE.$month);
        foreach (array_keys(City::options()) as $city) {
            Cache::forget(self::CACHE."{$month}:{$city}");
        }
    }

    /**
     * Будущий счёт строки — одна группа на экране и при выставлении: реестр на плательщика (у вендора без записанного
     * контрагента — сам вендор, черновик заведётся один раз), покупателю — своя на каждую ТС.
     */
    public static function groupOf(array $item): string
    {
        if ($item['tow'] ?? false) {
            // Эвакуация — один счёт плательщику за месяц, у любого плательщика.
            return 'tow:'.($item['party']?->id ? 'p'.$item['party']->id.':'.Seller::ofVendor($item['vehicle']->vendor)->value : 'none:'.$item['key']);
        }
        if ($item['payer'] === 'buyer') {
            return 'buyer:'.$item['key'];
        }

        // Один счёт — один продавец: контрагент, общий у вендоров с разными продавцами (Альфа Москва — ИП, Альфа СПб —
        // ПРАЙМ), даёт по реестру на каждого.
        $seller = ':'.Seller::ofVendor($item['vehicle']->vendor)->value;

        return ($id = self::payer($item, false)?->id) ? 'p'.$id.$seller : ($item['payer'] === 'vendor' ? 'v'.$item['vehicle']->vendor_id : 'none:'.$item['key']);
    }

    /**
     * Плательщику можно выставить: есть чем назвать (ИНН, у человека — паспорт или карта). Его банк в счёте не печатается —
     * платит он нам (05.11.2026: у Альфы банка нет ни в одном прежнем счёте, а с ним закрытие стояло бы у 170 ТС).
     */
    private static function ready(?Party $party): bool
    {
        return (bool) $party?->filled();
    }

    /** Плательщик строки; черновик вендора (без id) записывается, когда выставляем. */
    public static function payer(array $item, bool $create = true): ?Party
    {
        $party = $item['party'] ?? Ledger::payerParty($item['vehicle'], $item['payer'], $create);
        if ($party && ! $party->exists && $create) {
            $party = Ledger::payerParty($item['vehicle'], $item['payer']);
        }
        if (! $party && $create) {
            throw new \RuntimeException('некому выставить, '.mb_strtolower(Accrual::payerLabel($item['payer'])));
        }

        return $party;
    }

    private static function message(Throwable $e): string
    {
        return $e instanceof ValidationException ? implode(', ', $e->validator->errors()->all()) : $e->getMessage();
    }
}
