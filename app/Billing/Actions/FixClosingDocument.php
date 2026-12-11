<?php

namespace App\Billing\Actions;

use App\Billing\ChargeKind;
use App\Billing\Closing;
use App\Billing\ClosingText;
use App\Billing\DocNumbers;
use App\Billing\Documents\StorageActPdf;
use App\Billing\Invoice;
use App\Billing\Seller;
use App\Billing\StorageDays;
use App\Park\Vehicle;
use App\Users\User;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Зафиксировать живой документ месяца — он ушёл (письмом, `MailController::send`, или «Отправили сами»): счёт с номером,
 * строки, `storage_billed_until`, файлы акта, `sent_at` (событие — `InvoiceIssued` из `IssueInvoice`). `$replaces` —
 * исправленный: прежний аннулируется, новый — с его номером и следующей редакцией, из тех же ТС; у ТС, чьё хранение
 * выставлено и позже (октябрь после исправленного сентября), «выставлено по» возвращается к концу более позднего счёта.
 * Документа уже нет — ошибка «уже отправлен». `$sent: false` — исправлен сам (`ReviseAfterDates`), страховой ещё не ушёл.
 */
final class FixClosingDocument
{
    /** @var list<string> ТС, не вошедшие в документ, с причиной (чужой отрезок раньше своего) */
    public array $skipped = [];

    public function __construct(private IssueInvoice $issue, private VoidInvoice $void, private StorageActPdf $act) {}

    /**
     * `$code` и `$at` — «Отправили сами» за прошлые месяцы (05.11.2026, владелец: «сверю со старыми актами и прожму, что
     * отправлено»): документ ушёл раньше по-старому — со своим номером из архива и в свой день; срок оплаты — от этого дня.
     */
    public function __invoke(CarbonInterface $month, string $group, User $by, ?Invoice $replaces = null, ?string $code = null, ?CarbonInterface $at = null, bool $sent = true): Invoice
    {
        $this->skipped = [];
        // Исправленный по датам ТС, ещё не ушедший страховой (`ReviseAfterDates`, `sent_at` пуст), и с тех пор не менялся — уходит
        // он сам, новой редакции не нужно.
        if ($sent && $replaces && ! $replaces->sent_at && ! Closing::drift($replaces)) {
            $replaces->update(['sent_at' => $at ? Carbon::instance($at)->startOfDay() : now(), 'sent_by' => $by->id]);

            return $replaces;
        }
        try {
            return $this->fix($month, $group, $by, $replaces, $code, $at, $sent);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['code' => 'Номер '.$code.' уже есть']);
        }
    }

    private function fix(CarbonInterface $month, string $group, User $by, ?Invoice $replaces, ?string $code, ?CarbonInterface $at, bool $sent): Invoice
    {
        return DB::transaction(function () use ($month, $group, $by, $replaces, $code, $at, $sent) {
            $only = null;
            if ($replaces) {
                $only = $replaces->registryVehicles()->pluck('id')->all();
                ($this->void)($replaces, $by, 'Исправлен', revising: true);
                $replaces->refresh();
            }
            // Исправленный — прежние ТС и новые невыставленные этого месяца (`Closing::rowsOf`).
            $rows = Closing::rowsOf($month, $group);
            $only = $only === null ? null : array_values(array_unique([...$only, ...$rows->pluck('vehicle.id')->all()]));
            if ($rows->isEmpty()) {
                throw ValidationException::withMessages(['closing' => 'Документ уже отправлен']);
            }
            $first = $rows->first();
            $v = $first['vehicle'];
            $party = Closing::payer($first);
            // Номер — из единой базы (`DocNumbers`, 10.12.2026): документ месяца — номером и датой 1-го числа следующего месяца на месте
            // страховой, закреплённым полночью, сверкой или сейчас (`ClosingText::reserve`; владелец: «отчет-акт за ноябрь и счет
            // за ноябрь оба 1 декабря»); срок оплаты — от дня отправки. Исправленный — прежним номером и днём. Свой номер из архива
            // («Отправили сами» за прошлое) — в базу (занят — ошибка у поля) и со своим днём. Счёт покупателю — следующий за сегодня.
            $own = $code !== null && trim($code) !== '' ? trim($code) : null;
            $monthly = $first['tow'] || $first['payer'] !== 'buyer';
            $texts = ClosingText::for($month, $group);
            // Шторка «Отправили сами» / «Подписали в ЭДО» подставляет номер документа — он не свой.
            if ($own !== null && $monthly && ! $replaces && $own === ClosingText::preview($month, $group)) {
                $own = null;
            }
            if ($own !== null && ! $replaces) {
                DocNumbers::claim($own, $monthly ? 'month' : 'invoice', ['seller' => Seller::ofVendor($v->vendor)->value, 'closing' => $month->format('Y-m').'|'.$group]);
            } elseif ($monthly && ! $replaces) {
                $texts = ClosingText::reserve($month, $group, Seller::ofVendor($v->vendor), $party?->name);
            }
            $code = $replaces?->code ?? $own ?? ($monthly ? $texts?->code : null);
            // Дата: новая редакция — 1-е следующего месяца (`Closing::draft`, 11.12.2026), документ месяца — день номера.
            $dated = ! $monthly ? null : ($replaces ? ClosingText::day($month) : ($own ? null : DocNumbers::dayOf($code)));
            $revision = $replaces ? $replaces->revision + 1 : 0;
            $day = $at ? Carbon::instance($at)->startOfDay() : now();
            $due = $day->copy()->addWeekdays($v->vendor?->payment_days ?? 5);
            $issue = $this->issue;
            $invoice = match (true) {
                $first['tow'] => $issue($party, $by, 'issued', ChargeKind::Tow, $due, month: $month, code: $code, revision: $revision,
                    registry: $rows->map(fn ($i) => ['vehicle' => $i['vehicle']->fresh(), 'until' => null, 'charges' => $i['charges']])->values()->all()),
                $first['payer'] === 'buyer' => $issue($party, $by, 'issued', ChargeKind::Storage, $day, $first['to'], $first['charges'], vehicle: $v->fresh(), code: $code, revision: $revision),
                default => $issue($party, $by, 'issued', ChargeKind::Storage, $due, month: $month, code: $code, revision: $revision,
                    registry: $rows->map(fn ($i) => ['vehicle' => $i['vehicle']->fresh(), 'until' => $i['to'], 'since' => $i['from'], 'charges' => $i['charges']])->values()->all()),
            };
            $this->skipped = $issue->skipped;
            if ($only) {
                $this->restoreLater($only);
            }
            // Свой текст черновика (основание, строка — `ClosingText`), у новой редакции без своего — прежнего
            // счёта: в записанный счёт, черновику он больше не нужен.
            $fields = $texts ? $texts->only(ClosingText::FIELDS) : ($replaces ? $replaces->only(ClosingText::FIELDS) : []);
            // Прошлый документ (свой день отправки) с давно прошедшим сроком — просрочка отмечена сразу и молча: иначе часы
            // (`TickInvoices`) прислали бы «просрочен» на каждый отмеченный за всю историю. День отправки — до файла акта: акт
            // берёт дату счёта (17.11.2026: файл прикладывался раньше, и в акте оставалась сегодняшняя дата).
            // Не ушёл (`$sent` — нет: исправлен сам по датам ТС) — без отметки отправки, «Отправить исправленный» поставит её.
            $invoice->update(array_filter($fields, fn ($v) => $v !== null) + ($sent ? ['sent_at' => $at ? $day : now(), 'sent_by' => $by->id] : [])
                + ($dated ? ['issued_at' => $dated->toDateString()] : ($at ? ['issued_at' => $day->toDateString()] : []))
                + ($at && $due->lt(now()->startOfDay()) ? ['overdue_at' => now()] : []));
            $texts?->delete();
            $this->act->attach($invoice->refresh());

            return $invoice;
        });
    }

    /** «Выставлено по» ТС исправленного — по их суткам (`StorageDays::sync`): аннулирование прежнего его откатило. */
    private function restoreLater(array $ids): void
    {
        foreach (Vehicle::withoutGlobalScopes()->whereIn('id', $ids)->get() as $vehicle) {
            StorageDays::sync($vehicle);
        }
    }
}
