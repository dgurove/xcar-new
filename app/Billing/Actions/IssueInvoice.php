<?php

namespace App\Billing\Actions;

use App\Billing\Charge;
use App\Billing\ChargeKind;
use App\Billing\Closing;
use App\Billing\DocNumbers;
use App\Billing\Events\InvoiceIssued;
use App\Billing\Invoice;
use App\Billing\InvoiceState;
use App\Billing\Numbering;
use App\Billing\Party;
use App\Billing\Seller;
use App\Billing\StorageDays;
use App\Park\EventType;
use App\Park\Vehicle;
use App\Support\Nav;
use App\Users\User;
use App\Vendors\Vendor;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Выставить счёт одному контрагенту: хранение по указанный день считается
 * заново под замком (`StorageDays`), сутки этого плательщика становятся
 * строками и двигают `storage_billed_until` — пропусков не бывает, чужой
 * отрезок раньше своего отбивается; невыставленные начисления привязываются,
 * свободные строки добавляются; номер — сквозной в году у продавца; PDF — снимок в той
 * же транзакции, без файла счёта нет. `owed` — наше обязательство (номера и НДС нет, есть чужой номер).
 * Продавец — по счёту (`Seller::for`: ТС парковки — продавец парковки её вендора, остальное — ПРАЙМ); НДС — его ставкой внутри
 * итога, а у контрагента с «НДС сверху» (`vat_on_top`) — прибавлен к строкам.
 *
 * Реестр за месяц (`$registry`: ТС, по какой день, её начисления) — один счёт плательщику без своей ТС, строки
 * хранения каждой машины со своим `vehicle_id`. Машина, которую выставить нельзя (уже выставлена, чужой отрезок),
 * пропускается своей точкой сохранения — остальные идут; пропущенные — в `$skipped`.
 */
final class IssueInvoice
{
    /** @var list<string> ТС реестра, которые не вошли, с причиной */
    public array $skipped = [];

    /**
     * @param  ?CarbonInterface  $dueAt  null — срок ещё не начался (подбор до шага оплаты, `SyncDealInvoices::dueFor`)
     * @param  ?CarbonInterface  $storageUntil  хранение по этот день включительно (null — без хранения)
     * @param  list<int>  $chargeIds  невыставленные начисления
     * @param  list<array{title: string, qty: float, unit: string, price: float, kind?: string}>  $lines  свободные строки
     * @param  list<array{vehicle: Vehicle, until: ?CarbonInterface, charges: list<int>}>  $registry  ТС реестра за `$month` (`until` пуст — без хранения, реестр эвакуации)
     */
    public function __invoke(Party $party, User $by, string $direction, ChargeKind $kind, ?CarbonInterface $dueAt, ?CarbonInterface $storageUntil = null, array $chargeIds = [], array $lines = [],
        ?Vehicle $vehicle = null, ?int $dealId = null, ?int $offerId = null, ?string $externalNo = null, ?string $notes = null, array $registry = [], ?CarbonInterface $month = null, ?Seller $seller = null,
        ?string $code = null, int $revision = 0, ?int $vatRate = null): Invoice
    {
        Nav::forgetStaffCounts();
        $this->skipped = [];
        $invoice = DB::transaction(function () use ($party, $by, $direction, $kind, $dueAt, $storageUntil, $chargeIds, $lines, $vehicle, $dealId, $offerId, $externalNo, $notes, $registry, $month, $seller, $code, $revision, $vatRate) {
            $year = (int) now()->format('Y');
            $issued = $direction === 'issued';
            // Реестр — только парковка: продавец — вендора-плательщика (без ТС `Seller::for` отдал бы ПРАЙМ сделок).
            $park = $vehicle !== null || $registry !== [];
            // Продавец реестра — по вендору его машин: контрагент бывает общим у двух вендоров (одно юрлицо в двух городах).
            // Сделка с другим продавцом за ТС (Р.О.С. у Альфы с НДС) — передан явно.
            $seller ??= $registry ? Seller::ofVendor($registry[array_key_first($registry)]['vehicle']->vendor ?? Vendor::firstWhere('party_id', $party->id)) : Seller::for($vehicle);
            // Ставка — продавца; счёт за ТС сделки — ставкой договора (14.11.2026, `DealContract::vatRate`: блок «НДС» в «Деньгах»).
            $vatRate = $issued ? (($vatRate ?? $seller->vatRate()) ?: null) : null;
            $vatOnTop = $vatRate && $party->vat_on_top;
            // Счёт сделки менеджера — без номера до «Отправить менеджеру» (`Numbering::assign`, 16.11.2026).
            // Комиссия ПРАЙМ — без номера вовсе, пока счёт не запросили (`Invoice::feeByLink`, 18.11.2026).
            $numbered = $issued && ! Numbering::deferred($issued, $park, $dealId) && ! Invoice::feeByLink($kind, $seller);
            // Номер документа — из единой базы (`DocNumbers`, 10.12.2026): переданный (документ месяца, исправленный — тот же номер и
            // следующая редакция) или следующий за сегодня; счёт за ТС сделки — общий с договором, днём номера (`DealNumber`).
            $day = now()->startOfDay();
            if ($numbered && $code === null) {
                [$code, $day] = Numbering::codeFor($seller, $park, $kind, $dealId);
            }
            $invoice = Invoice::create([
                'seller' => $seller, 'park' => $park, 'direction' => $direction, 'year' => $numbered ? $year : null, 'number' => $numbered ? Numbering::next($seller, $year) : null,
                'code' => $numbered ? $code : null, 'revision' => $revision,
                'external_no' => $externalNo, 'kind' => $kind, 'month' => $registry && $month ? Carbon::instance($month)->startOfMonth()->toDateString() : null, 'party_id' => $party->id, 'vehicle_id' => $vehicle?->id, 'deal_id' => $dealId, 'offer_id' => $offerId,
                'issued_at' => $day->toDateString(), 'due_at' => $dueAt ? Carbon::instance($dueAt)->toDateString() : null, 'vat' => (bool) $vatRate, 'vat_rate' => $vatRate, 'vat_on_top' => $vatOnTop, 'state' => InvoiceState::Issued, 'notes' => $notes, 'created_by' => $by->id,
            ]);
            if ($invoice->code) {
                DocNumbers::link($invoice->code, ['invoice_id' => $invoice->id, 'deal_id' => $dealId]);
            }
            $total = 0.0;
            if ($vehicle && $storageUntil) {
                $total += $this->storage($invoice, $party, $vehicle, $storageUntil, $by);
            }
            // Реестр: машины по порядку id (замки берутся в одном порядке), каждая — своей точкой сохранения.
            $amounts = [];
            foreach (collect($registry)->sortBy(fn ($r) => $r['vehicle']->id) as $r) {
                $v = $r['vehicle'];
                try {
                    $amounts[$v->id] = DB::transaction(function () use ($invoice, $party, $v, $r, $by) {
                        // Реестр эвакуации — без хранения: `until` пуст, в счёт идут только начисления.
                        $sum = $r['until'] ? $this->storage($invoice, $party, $v, $r['until'], $by, $r['since'] ?? null) : 0.0;
                        $charges = Charge::whereIn('id', $r['charges'] ?? [])->where('vehicle_id', $v->id)->whereNull('invoice_id')->whereNull('voided_at')->where('party_id', $party->id)->lockForUpdate()->get();
                        $charges->each->update(['invoice_id' => $invoice->id]);

                        return $sum + (float) $charges->sum('amount');
                    });
                    $total += $amounts[$v->id];
                } catch (ValidationException $e) {
                    $this->skipped[] = $v->titleWithYear().($v->ref ? ' '.$v->ref : '').': '.implode(', ', $e->validator->errors()->all());
                }
            }
            if ($chargeIds) {
                $charges = Charge::whereIn('id', $chargeIds)->whereNull('invoice_id')->whereNull('voided_at')->where('party_id', $party->id)->lockForUpdate()->get();
                $charges->each->update(['invoice_id' => $invoice->id]);
                $total += $charges->sum('amount');
            }
            foreach ($lines as $line) {
                if (($line['title'] ?? '') === '' || ! isset($line['price'])) {
                    continue;
                }
                $charge = Charge::create([
                    'party_id' => $party->id, 'vehicle_id' => $vehicle?->id, 'deal_id' => $dealId, 'invoice_id' => $invoice->id,
                    'kind' => ChargeKind::tryFrom($line['kind'] ?? '') ?? $kind, 'title' => $line['title'], 'qty' => $line['qty'] ?? 1, 'unit' => $line['unit'] ?? 'pc',
                    'price' => $line['price'], 'amount' => round(($line['qty'] ?? 1) * $line['price'], 2), 'created_by' => $by->id,
                ]);
                $total += $charge->amount;
            }
            if ($total <= 0) {
                throw ValidationException::withMessages(['total' => 'В счёте нет ни одной строки']);
            }
            if ($vatOnTop) {
                $total += round($total * $vatRate / 100, 2);
            }
            $invoice->update(['total' => round($total, 2)]);
            $vehicle?->log($direction === 'issued' ? EventType::Invoiced : EventType::Owed, $by, ['label' => $invoice->label(), 'amount' => $invoice->total, 'party' => $party->name]);
            foreach ($amounts as $id => $amount) {
                Vehicle::find($id)?->log(EventType::Invoiced, $by, ['label' => 'реестр '.$invoice->label(), 'amount' => round($amount, 2), 'party' => $party->name]);
            }

            return $invoice;
        });
        // Число «выставить» у закрытия месяца считается дорого — сбрасываем только счетами парковки, не сделками CRM.
        if ($invoice->park) {
            Closing::forgetPending();
        }
        InvoiceIssued::dispatch($invoice, $by);

        return $invoice;
    }

    /**
     * Хранение одной ТС — строками счёта из её невыставленных суток (`StorageDays`): по `$storageUntil`, у документа месяца — с
     * `$since` (сутки этого месяца). Сутки отмечает сама строка (`Charge::booted`). Нечего выставлять — отказ; чужой плательщик
     * среди суток — отказ. Возвращает сумму строк.
     */
    private function storage(Invoice $invoice, Party $party, Vehicle $vehicle, CarbonInterface $storageUntil, User $by, ?CarbonInterface $since = null): float
    {
        $vehicle = Vehicle::whereKey($vehicle->id)->lockForUpdate()->firstOrFail();
        StorageDays::extend();
        $until = Carbon::instance($storageUntil)->startOfDay();
        $days = StorageDays::open()->where('d.vehicle_id', $vehicle->id)->where('d.day', '<=', $until->toDateString())
            ->when($since, fn ($q) => $q->where('d.day', '>=', Carbon::instance($since)->toDateString()))->orderBy('d.day')->get(['d.day', 'd.payer', 'd.rate', 'd.amount']);
        if ($days->isEmpty()) {
            throw ValidationException::withMessages(['storage_until' => 'Хранение по '.$until->format('d.m.Y').' уже выставлено']);
        }
        $total = 0.0;
        foreach (StorageDays::lines($days, $vehicle, $party) as $charge) {
            $charge->forceFill(['invoice_id' => $invoice->id, 'created_by' => $by->id])->save();
            $total += $charge->amount;
        }

        return $total;
    }
}
