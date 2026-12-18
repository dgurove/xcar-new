<?php

namespace App\Billing;

use App\Park\Vehicle;
use App\Park\VehicleState;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Сутки хранения готовой таблицей (`park_storage_days`, 30.11.2026, владелец: «подумай, как по уму переделать эти все счета»):
 * строка на ТС и сутки — плательщик, ставка, сумма, площадка и чем выставлены (`charge_id` — строка счёта; `outside` — выставлено
 * вне системы, до внедрения). Прежде документ месяца каждый раз считал хранение всех ТС по дням и знал выставленное одной датой
 * «выставлено по» — месяцы путались (Kia Ceed СОГАЗа не попадала в июль) и экран падал по 30 с.
 *
 * Пишет только строитель (`rebuild` — по правке ТС, её площадок, машины, прайса, вендора; `extend` — новые сутки стоящих) и
 * выставление (`Charge` сам отмечает свои сутки, аннулирование снимает). `storage_billed_until` — производная: последний день без
 * невыставленных суток до него (`sync`), её читают старые места.
 */
final class StorageDays
{
    public const TABLE = 'park_storage_days';

    /** Версия суток и строк: любая их правка её меняет — кэш сверки отправленных (`Closing::drift`) живёт до неё. */
    public static function version(): int
    {
        return (int) Cache::get('park.storage-days.version', 0);
    }

    /** Сутки ТС, взятые пачкой (`batch`): номер ТС → невыставленные сутки по порядку. Только на время `batch`. */
    private static ?array $batched = null;

    /**
     * Сутки многих ТС одним запросом, пока идёт `$work` (18.12.2026, прод: «Долги» парковки — 1353 запроса и 7,6 с, по
     * запросу на каждую машину в `segments`). Любая запись суток запас сбрасывает, после `$work` его нет: у обработчика
     * очереди «запрос» живёт сутками, держать сутки дольше подсчёта нельзя.
     *
     * @template T
     *
     * @param  iterable<Vehicle>  $vehicles
     * @param  \Closure(): T  $work
     * @return T
     */
    public static function batch(iterable $vehicles, \Closure $work): mixed
    {
        self::extend();
        $ids = collect($vehicles)->pluck('id')->unique()->values();
        $rows = $ids->isEmpty() ? collect() : DB::table(self::TABLE)->whereIn('vehicle_id', $ids)->whereNull('charge_id')
            ->where('outside', false)->orderBy('day')->get(['vehicle_id', 'day', 'payer', 'rate', 'amount'])->groupBy('vehicle_id');
        $outer = self::$batched;
        self::$batched = ($outer ?? []) + $ids->mapWithKeys(fn ($id) => [$id => $rows->get($id, collect())])->all();
        try {
            return $work();
        } finally {
            self::$batched = $outer;
        }
    }

    private static function unbatch(): void
    {
        self::$batched = null;
    }

    public static function touch(): void
    {
        Cache::forever('park.storage-days.version', self::version() + 1);
    }

    /**
     * Месяцы, где есть что выставлять: сутки помесячных ТС, месяц выдачи ТС «по выбытию» с невыставленными сутками,
     * свободная эвакуация. Окно «Счетов и актов» остальные месяцы не считает — там только отправленное.
     *
     * @return list<string> «Y-m»
     */
    public static function openMonths(): array
    {
        self::extend();
        $monthly = self::open()->join('park_vehicles as v', 'v.id', '=', 'd.vehicle_id')->leftJoin('vendors as ve', 've.id', '=', 'v.vendor_id')
            ->whereRaw("coalesce(v.billing_cadence, ve.billing_cadence, 'monthly') = 'monthly'")->selectRaw("distinct to_char(d.day, 'YYYY-MM') as m")->pluck('m');
        $released = DB::table('park_vehicles as v')->leftJoin('vendors as ve', 've.id', '=', 'v.vendor_id')->whereNotNull('v.released_at')
            ->whereRaw("coalesce(v.billing_cadence, ve.billing_cadence, 'monthly') = 'release'")
            ->whereExists(fn ($q) => $q->from(self::TABLE.' as d')->whereColumn('d.vehicle_id', 'v.id')->whereNull('d.charge_id')->where('d.outside', false)->where('d.amount', '>', 0))
            ->selectRaw("distinct to_char(v.released_at, 'YYYY-MM') as m")->pluck('m');
        $tows = DB::table('billing_charges')->whereNull('invoice_id')->whereNull('voided_at')->where('kind', ChargeKind::Tow->value)->whereNotNull('vehicle_id')
            ->selectRaw("distinct to_char(coalesce(period_from, created_at::date), 'YYYY-MM') as m")->pluck('m');
        // Начисления вне счёта ложатся в документ хранения своей ТС — их месяц тоже живой.
        $extra = DB::table('billing_charges')->whereNull('invoice_id')->whereNull('voided_at')->where('kind', '!=', ChargeKind::Tow->value)->whereNotNull('vehicle_id')
            ->selectRaw("distinct to_char(coalesce(period_from, created_at::date), 'YYYY-MM') as m")->pluck('m');

        return $monthly->concat($released)->concat($tows)->concat($extra)->unique()->values()->all();
    }

    /**
     * Сутки ТС заново: ставки и плательщики — нынешние, отметки выставленного — прежние; лишние сутки уходят. `$outside` —
     * «выставлено по» записали руками или разбором (`Vehicle::booted`, правка поля): сутки до него — выставлены вне системы.
     * Иначе дата не трогает сутки — она производная (`sync`), и нулевые сутки (нет прайса) её двигают: прайс завели — их суммы
     * должны стать невыставленными, а не «вне системы».
     */
    public static function rebuild(Vehicle $vehicle, bool $outside = false, bool $sync = true): void
    {
        self::unbatch();
        // Лента площадок — свежая: событие перестановки могло лечь после того, как модель её прочла.
        $vehicle->loadMissing('vendor')->load(['events' => fn ($e) => $e->whereIn('type', ['accepted', 'moved', 'departed'])]);
        $active = $vehicle->accepted_at && in_array($vehicle->state, [VehicleState::Stored, VehicleState::Released], true);
        $rows = $active ? Accrual::daily($vehicle) : [];
        DB::transaction(function () use ($vehicle, $rows, $outside, $sync) {
            $q = DB::table(self::TABLE)->where('vehicle_id', $vehicle->id);
            if (! $rows) {
                $q->delete();
            } else {
                $days = array_column($rows, 'day');
                foreach (array_chunk($rows, 500) as $chunk) {
                    DB::table(self::TABLE)->upsert(array_map(fn ($r) => ['vehicle_id' => $vehicle->id] + $r, $chunk), ['vehicle_id', 'day'], ['payer', 'rate', 'amount', 'yard_id']);
                }
                $q->whereNotIn('day', $days)->delete();
            }
            if ($outside) {
                self::markOutside($vehicle);
            }
            if ($sync) {
                self::sync($vehicle);
            }
        });
        self::touch();
    }

    /**
     * Первое заполнение (миграция `park_storage_days`) и сторож: сутки всех ТС, к ним — живые строки хранения прежних счетов,
     * остальное до «выставлено по» — выставлено вне системы. Сравнить можно: «выставлено по» после — не раньше, чем до.
     *
     * @return array{vehicles: int, days: int, charges: int}
     */
    public static function backfill(?\Closure $tick = null): array
    {
        $n = 0;
        Vehicle::withoutGlobalScopes()->whereNotNull('accepted_at')->orderBy('id')->chunkById(100, function ($vehicles) use (&$n, $tick) {
            foreach ($vehicles as $v) {
                self::rebuild($v, sync: false);
                $n++;
            }
            $tick && $tick($n);
        });
        $charges = 0;
        Charge::where('kind', ChargeKind::Storage->value)->whereNotNull('vehicle_id')->whereNull('voided_at')->whereNotNull('invoice_id')
            ->whereNotNull('period_from')->whereNotNull('period_to')->whereHas('invoice', fn ($q) => $q->where('state', '!=', InvoiceState::Void->value))
            ->orderBy('period_from')->orderBy('id')->each(function (Charge $c) use (&$charges) {
                DB::table(self::TABLE)->where('vehicle_id', $c->vehicle_id)->whereNull('charge_id')
                    ->whereBetween('day', [$c->period_from->toDateString(), $c->period_to->toDateString()])->update(['charge_id' => $c->id]);
                $charges++;
            });
        Vehicle::withoutGlobalScopes()->whereNotNull('accepted_at')->orderBy('id')->chunkById(200, function ($vehicles) {
            foreach ($vehicles as $v) {
                self::markOutside($v);
                self::sync($v);
            }
        });

        return ['vehicles' => $n, 'days' => DB::table(self::TABLE)->count(), 'charges' => $charges];
    }

    /** Стоящим ТС — сутки по сегодня (ночью `storage:days`; и перед чтением, если ночь пропустили). Раз на запрос. */
    public static function extend(): void
    {
        // Раз на запрос и день: у обработчика очереди «запрос» живёт сутками.
        $today = now()->toDateString();
        if (request()->attributes->get('storage-days-extended') === $today) {
            return;
        }
        request()->attributes->set('storage-days-extended', $today);
        $stale = Vehicle::withoutGlobalScopes()->where('state', VehicleState::Stored)->whereNotNull('accepted_at')
            ->whereRaw('coalesce((select max(day) from '.self::TABLE.' d where d.vehicle_id = park_vehicles.id), (park_vehicles.accepted_at::date - 1)) < ?', [$today])
            ->with(['vendor', 'events' => fn ($e) => $e->whereIn('type', ['accepted', 'moved', 'departed'])])->get();
        foreach ($stale as $v) {
            $last = DB::table(self::TABLE)->where('vehicle_id', $v->id)->max('day');
            $rows = $last ? Accrual::daily($v, Carbon::parse($last)->addDay()) : Accrual::daily($v);
            if ($rows) {
                self::unbatch();
                DB::table(self::TABLE)->upsert(array_map(fn ($r) => ['vehicle_id' => $v->id] + $r, $rows), ['vehicle_id', 'day'], ['payer', 'rate', 'amount', 'yard_id']);
                self::sync($v);
                self::touch();
            }
        }
    }

    /**
     * Не выставленные сутки с суммой. `$freed` — строки счёта, которые считаем снятыми (сверка и исправление отправленного).
     *
     * @param  list<int>  $freed
     */
    public static function open(array $freed = [])
    {
        return DB::table(self::TABLE.' as d')->where('d.amount', '>', 0)->where('d.outside', false)
            ->where(fn ($q) => $q->whereNull('d.charge_id')->when($freed, fn ($x) => $x->orWhereIn('d.charge_id', $freed)));
    }

    /**
     * Невыставленное ТС отрезками (вид `Accrual::storage`): подряд идущие сутки одного плательщика с одной ставкой. Сутки без
     * суммы (никто не платит, нет прайса) — тоже, как прежде: их отсеивают те, кому нужны деньги.
     *
     * @return Collection<int, array{payer: string, from: Carbon, to: Carbon, days: int, rate: float, amount: float}>
     */
    public static function segments(Vehicle $vehicle, ?CarbonInterface $until = null): Collection
    {
        self::extend();
        $end = Carbon::instance($until ?? $vehicle->released_at ?? now())->toDateString();
        $batched = self::$batched[$vehicle->id] ?? null;
        $days = $batched !== null
            ? $batched->filter(fn ($d) => substr((string) $d->day, 0, 10) <= $end)->values()
            : DB::table(self::TABLE)->where('vehicle_id', $vehicle->id)->whereNull('charge_id')->where('outside', false)
                ->where('day', '<=', $end)->orderBy('day')->get(['day', 'payer', 'rate', 'amount']);

        return self::runs($days)->map(fn (array $r) => ['payer' => $r['payer'], 'from' => $r['from'], 'to' => $r['to'], 'days' => $r['days'],
            'rate' => $r['rate'], 'amount' => round($r['amount'], 2)]);
    }

    /**
     * Строки счёта из суток одного плательщика: подряд идущие сутки с одной ставкой — строка. Не тот плательщик — отказ (как
     * прежде: «сначала счёт ему»). Одна дверь для живого документа и записи — живой показывает ровно то, что запишет отправка.
     *
     * @param  iterable<object{day: string, payer: string, rate: mixed, amount: mixed}>  $days
     * @return Collection<int, Charge>
     */
    public static function lines(iterable $days, Vehicle $vehicle, Party $party): Collection
    {
        $lines = collect();
        foreach (self::runs(collect($days)) as $r) {
            if ($r['amount'] <= 0) {
                continue;
            }
            $payer = Ledger::payerParty($vehicle, $r['payer'], false);
            if ($payer?->id !== $party->id) {
                throw ValidationException::withMessages(['storage_until' => 'Хранение '.$r['from']->format('d.m').' – '.$r['to']->format('d.m').' платит '.($payer?->name ?? Accrual::payerLabel($r['payer'])).', сначала счёт ему']);
            }
            $lines->push((new Charge([
                'party_id' => $party->id, 'vehicle_id' => $vehicle->id, 'kind' => ChargeKind::Storage,
                'title' => 'Хранение '.$r['from']->format('d.m.Y').' – '.$r['to']->format('d.m.Y'), 'qty' => $r['days'], 'unit' => 'day', 'price' => $r['rate'],
                'amount' => round($r['amount'], 2), 'period_from' => $r['from'], 'period_to' => $r['to'],
            ]))->setRelation('vehicle', $vehicle));
        }

        return $lines;
    }

    /** Строка счёта записана — её сутки выставлены ею; погашена или снята со счёта — снова свободны. */
    public static function follow(Charge $charge): void
    {
        self::unbatch();
        if ($charge->kind !== ChargeKind::Storage || ! $charge->vehicle_id) {
            return;
        }
        $live = $charge->invoice_id && ! $charge->voided_at && $charge->period_from && $charge->period_to;
        DB::table(self::TABLE)->where('charge_id', $charge->id)->when($live, fn ($q) => $q->where(fn ($w) => $w->where('day', '<', $charge->period_from->toDateString())
            ->orWhere('day', '>', $charge->period_to->toDateString())))->update(['charge_id' => null]);
        if ($live) {
            DB::table(self::TABLE)->where('vehicle_id', $charge->vehicle_id)->whereNull('charge_id')->where('outside', false)
                ->whereBetween('day', [$charge->period_from->toDateString(), $charge->period_to->toDateString()])->update(['charge_id' => $charge->id]);
        }
        if ($vehicle = Vehicle::withoutGlobalScopes()->find($charge->vehicle_id)) {
            self::sync($vehicle);
        }
    }

    /** Строки погашены пачкой (`VoidInvoice`, мимо событий модели) — их сутки свободны. @param  list<int>  $chargeIds */
    public static function release(array $chargeIds): void
    {
        self::unbatch();
        if (! $chargeIds) {
            return;
        }
        $vehicles = DB::table(self::TABLE)->whereIn('charge_id', $chargeIds)->distinct()->pluck('vehicle_id');
        DB::table(self::TABLE)->whereIn('charge_id', $chargeIds)->update(['charge_id' => null]);
        foreach (Vehicle::withoutGlobalScopes()->whereIn('id', $vehicles)->get() as $v) {
            self::sync($v);
        }
    }

    /**
     * «Выставлено по» — производная: день перед первыми невыставленными сутками с суммой; всё выставлено — последние сутки.
     * Пишется мимо событий модели (запись ТС пересобрала бы сутки).
     */
    public static function sync(Vehicle $vehicle): void
    {
        $q = fn () => DB::table(self::TABLE)->where('vehicle_id', $vehicle->id);
        $open = $q()->whereNull('charge_id')->where('outside', false)->where('amount', '>', 0)->min('day');
        $first = $q()->min('day');
        // Всё с суммой выставлено — по последние выставленные сутки (нулевые после них — не повод двигать дату); выставленного
        // нет вовсе (одни нулевые сутки, прайса нет) — дата как была.
        $billed = $open === null ? $q()->where(fn ($w) => $w->whereNotNull('charge_id')->orWhere('outside', true))->max('day') : null;
        $until = match (true) {
            $first === null => $vehicle->storage_billed_until?->toDateString(),
            $open === null => $billed ?? $vehicle->storage_billed_until?->toDateString(),
            $open <= $first => null,
            default => Carbon::parse($open)->subDay()->toDateString(),
        };
        if ($until !== $vehicle->storage_billed_until?->toDateString()) {
            Vehicle::withoutGlobalScopes()->whereKey($vehicle->id)->update(['storage_billed_until' => $until]);
            $vehicle->setRawAttributes(['storage_billed_until' => $until] + $vehicle->getAttributes(), true);
        }
    }

    /**
     * Выставлено вне системы: «выставлено по» поставили руками или разбором (`StoreByLetters`, `SpbFact`, до 30.11.2026 — все
     * прежние) дальше, чем знают сутки, — невыставленные сутки до него помечаются `outside`.
     */
    private static function markOutside(Vehicle $vehicle): void
    {
        self::unbatch();
        // Из базы, а не из модели: модель в памяти могла остаться с прежней датой (счёт аннулировали другим экземпляром).
        $billed = Vehicle::withoutGlobalScopes()->whereKey($vehicle->id)->value('storage_billed_until');
        $billed = $billed ? Carbon::parse($billed)->toDateString() : null;
        $known = DB::table(self::TABLE)->where('vehicle_id', $vehicle->id)->whereNull('charge_id')->where('outside', false)->where('amount', '>', 0)->min('day');
        if ($billed && $known && $known <= $billed) {
            DB::table(self::TABLE)->where('vehicle_id', $vehicle->id)->whereNull('charge_id')->where('outside', false)->where('day', '<=', $billed)->update(['outside' => true]);
        }
    }

    /**
     * Подряд идущие сутки (по дате) одного плательщика с одной ставкой.
     *
     * @return Collection<int, array{payer: string, from: Carbon, to: Carbon, days: int, rate: float, amount: float}>
     */
    private static function runs(Collection $days): Collection
    {
        $runs = [];
        $prev = null;
        // Сутки подряд — по номеру дня, а не Carbon на каждые сутки: «Долги» парковки склеивают 50 тыс. суток (18.12.2026, 1,6 с).
        foreach ($days->sortBy('day') as $d) {
            $day = is_string($d->day) ? substr($d->day, 0, 10) : Carbon::parse($d->day)->toDateString();
            $num = intdiv((int) strtotime($day.' 00:00:00 UTC'), 86400);
            $rate = round((float) $d->rate, 4);
            $n = count($runs) - 1;
            if ($n >= 0 && $runs[$n]['payer'] === $d->payer && abs($runs[$n]['rate'] - $rate) < 0.00005 && $prev === $num - 1) {
                $runs[$n]['to'] = $day;
                $runs[$n]['days']++;
                $runs[$n]['amount'] += (float) $d->amount;
            } else {
                $runs[] = ['payer' => $d->payer, 'from' => $day, 'to' => $day, 'days' => 1, 'rate' => $rate, 'amount' => (float) $d->amount];
            }
            $prev = $num;
        }

        return collect($runs)->map(fn ($r) => ['from' => Carbon::parse($r['from']), 'to' => Carbon::parse($r['to'])] + $r);
    }
}
