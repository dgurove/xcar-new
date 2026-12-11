<?php

namespace App\Billing;

use App\Offers\Actions\MoneyIn;
use App\Offers\Deal;
use App\Offers\DealDates;
use App\Support\Ago;
use App\Support\Money;
use App\Workflow\Position;
use App\Workflow\WaitsFor;
use Carbon\CarbonInterface;

/**
 * Что сделка должна нам — «Сделки» CRM (27.10.2026, владелец: «нам надо понимать, кто сколько должен и какой срок оплаты»;
 * в тот же день: «я всё ещё не понимаю, кто сколько должен заплатить и когда» — на «Оплате» стояли 55 сделок, а счёт был у
 * двух). Долг — открытые наши счета (`DealMoney::payable`: без выплат менеджеру и счёта вендору за вознаграждение) или, пока
 * счёта нет, ожидаемый платёж: сделка на шаге оплаты, ход за менеджером или за нами, сумма — цена сделки, срок — 14 дней
 * от «Забрал» (`Deal::payDue`). Гаражная Совкомбанка до продажи не должна ничего (владелец: «счёт не выставляется, пока он не
 * нашёл покупателя» — тогда счёт ПРАЙМ покупателю): её здесь нет, после «Продаю» срок — 14 дней от продажи. Из уже
 * загруженных `invoices.claims` / `invoices.party` — без запросов на строку. SQL-зеркало — `OWES_SQL` (число вкладки «Оплата»).
 */
final class DealDebt
{
    /** Открытый счёт сделки нам: выставлен, не оплачен целиком, не выплата и не вознаграждение от вендора. */
    public const OPEN_SQL = "billing_invoices.deal_id = deals.id and billing_invoices.direction = 'issued' and billing_invoices.state = 'issued'
        and billing_invoices.total > billing_invoices.paid";

    /** Сделка должна нам: открытый счёт или ожидаемый платёж (то же правило, что `of`). */
    public const OWES_SQL = '(exists (select 1 from billing_invoices where '.self::OPEN_SQL.')
        or ('.Deal::ACTIVE_SQL." and coalesce(deals.amount, deals.cost) > 0
            and not (deals.garage_payer = 'manager' and deals.amount is null and (deals.buyer_later or exists (select 1 from offers o join vendors v on v.id = o.vendor_id
                where o.id = deals.offer_id and v.deal_format = 'commission')))
            and not exists (select 1 from billing_invoices i where i.deal_id = deals.id and i.direction = 'issued' and i.state <> 'void')
            and exists (select 1 from offer_positions p where p.offer_id = deals.offer_id and p.track = 'sale' and p.waits_for in ('us', 'manager')
                and exists (select 1 from workflow_exits x where x.stage_id = p.stage_id and x.actor = 'manager' and (lower(x.label) like 'платёжное поручение%' or lower(x.label) like 'оплатил, документ%')))))";

    /** Срок «скоро» — как жёлтый светофор счёта (`Invoice::light`). */
    public const SOON_DAYS = 3;

    private function __construct(
        public readonly float $owed,
        public readonly float $overdue,
        public readonly ?CarbonInterface $due,   // ближний срок (счёта или ожидаемого платежа)
        public readonly bool $claimed,           // сообщил об оплате, ждёт нашей проверки
        public readonly ?string $later,          // срока ещё нет: «после договора»
        public readonly string $status = '',     // что с оплатой: «счёта нет: не указал покупателя», «счёт от 24 окт»
        public readonly bool $ours = false,      // мешаем мы: счёт выставить, долю вписать
        public readonly string $what = '',       // за что: «за ТС», «за ТС и подбор», «подбор», «поставщику» (24.11.2026)
    ) {}

    /**
     * За что долг словом (24.11.2026, владелец про «Менеджер должен нам»: «непонятно сколько и за что»): по видам открытых счетов —
     * счёт за ТС ПРАЙМ / Р.О.С. с подбором внутри (`InvoiceSplit::splits`) — «за ТС и подбор», подбор — «подбор», ручная ссылка — «по
     * ссылке», прочее — словом вида.
     *
     * @param  iterable<Invoice>  $open
     */
    private static function whatOf(iterable $open, Deal $deal): string
    {
        return collect($open)->map(fn (Invoice $i) => match ($i->kind) {
            ChargeKind::Sale => InvoiceSplit::withFee($i, $deal) ? 'за ТС и подбор' : 'за ТС',
            ChargeKind::Selection => 'подбор',
            ChargeKind::Service => 'по ссылке',
            default => mb_strtolower($i->kind->label()),
        })->unique()->implode(' и ');
    }

    /** «За что» и что с оплатой одной фразой: «за ТС, счёт от 20.11». */
    public function label(): string
    {
        return implode(', ', array_filter([$this->what, $this->status]));
    }

    /** Нам ничего не должны и не будут — null; всё оплачено — `owed` 0. */
    public static function of(Deal $deal): ?self
    {
        $invoices = $deal->relationLoaded('invoices') ? $deal->invoices : $deal->invoices()->with('claims', 'party')->get();
        $open = DealMoney::payable($invoices)->filter(fn (Invoice $i) => $i->remaining() > 0)->values();
        if ($open->isNotEmpty()) {
            return self::fromOpen($open, $deal);
        }
        if ($invoices->contains(fn (Invoice $i) => ! $i->isOwed())) {
            return new self(0, 0, null, false, null, 'оплачено');
        }

        return self::expected($deal);
    }

    /**
     * Кто сколько должен — по плательщику счетов (04.12.2026, владелец про «Ждём оплату» в ходе сделки: «это не Роман должен, а
     * покупатель его»): [плательщик, долг] по открытым счетам, первым — тот, чей срок раньше.
     *
     * @return \Illuminate\Support\Collection<int, array{0: ?Party, 1: self}>
     */
    public static function byPayer(Deal $deal): \Illuminate\Support\Collection
    {
        $open = DealMoney::payable($deal->invoices()->with('claims', 'party')->get())->filter(fn (Invoice $i) => $i->remaining() > 0)->values();

        return $open->groupBy('party_id')->map(fn ($group) => [$group->first()->party, self::fromOpen($group->values(), $deal)])->values();
    }

    /**
     * Долг за подбор ссылкой — вкладка «Нет оплаты подбора» (11.12.2026, `FeeState`): только счета подбора, счёт за ТС не в счёт;
     * ссылка не отправлена — так и словом. Счёта подбора нет — сумма по деньгам сделки (`Deal::selectionDue`) и почему ссылки нет.
     */
    public static function fee(Deal $deal): ?self
    {
        $invoices = $deal->relationLoaded('invoices') ? $deal->invoices : $deal->invoices()->with('claims', 'party')->get();
        $open = $invoices->filter(fn (Invoice $i) => $i->direction === 'issued' && $i->kind === ChargeKind::Selection
            && $i->state === InvoiceState::Issued && $i->remaining() > 0)->values();
        if ($open->isNotEmpty()) {
            $debt = self::fromOpen($open, $deal);
            $hidden = ! $debt->claimed && $open->every(fn (Invoice $i) => ! $i->isShownToManager());

            // Срока у неотправленной ссылки нет — и слова «без срока» тоже: что с ней, говорит группа.
            return $hidden ? new self($debt->owed, 0, null, false, '', 'ссылка не отправлена', true, 'подбор') : $debt;
        }
        [$state] = FeeState::of($deal);
        if (! in_array($state, FeeState::OWED, true)) {
            return null;
        }
        $status = match (true) {
            $deal->isGarageManager() && $deal->share === null => 'доля не вписана',
            $state === FeeState::UNKNOWN => 'вознаграждение не назначено',
            default => 'ссылки ещё нет',
        };

        return new self((float) max(0, $deal->selectionDue()), 0, null, false, '', $status, true, 'подбор');
    }

    private static function fromOpen($open, Deal $deal): self
    {
        $first = $open->first()->setRelation('deal', $deal);
        $owed = round($open->sum(fn (Invoice $i) => $i->remaining()), 2);
        $claimed = $open->contains(fn (Invoice $i) => $i->claimed() > 0);
        $paid = round($open->sum(fn (Invoice $i) => $i->paidMoney()), 2);
        $byBuyer = $deal->isPrime() && $deal->buyer && $first->party_id !== $deal->buyer->party_id;
        $status = match (true) {
            $claimed => 'сообщил об оплате, нужно проверить',
            $paid > 0 => 'оплачено '.Money::nums($paid).' из '.Money::nums($owed + $paid),
            $byBuyer && $first->party => 'платит покупатель '.$first->party->name,
            default => 'счёт от '.Ago::day($first->issued_at),
        };

        return new self($owed, round($open->filter->isOverdue()->sum(fn (Invoice $i) => $i->remaining()), 2), $first->due_at,
            $claimed, $first->due_at ? null : $first->laterLabel(), $status, $claimed, self::whatOf($open, $deal));
    }

    /** Счёта нет, а платёж ждём: шаг оплаты, ход менеджера («Укажите покупателя») или наш («Выставить счёт»). */
    private static function expected(Deal $deal): ?self
    {
        $position = $deal->isActive() ? $deal->offer?->position() : null;
        $amount = (float) $deal->base();
        if (! $position || ($deal->namesBuyer() && $deal->amount === null) || $amount <= 0 || ! in_array($position->waits_for, [WaitsFor::Us, WaitsFor::Manager], true) || ! $position->stage->isPayStep()) {
            return null;
        }
        // Деньги без счёта уже пришли, но не все (17.11.2026, `MoneyIn`): долг — остаток, словами «пришло N из M». Пришло всё —
        // шаг оплаты прошёл сам, сюда сделка не попадает.
        $got = DealDates::throughUs($deal) ? MoneyIn::received($deal) : 0;
        $due = $deal->payDue();
        // Счёта нет: ПРАЙМ / Р.О.С. — платёж нам за ТС (с подбором, если цена выше закупочной), гаражная — за ТС, иначе — платёж
        // поставщику на шаге оплаты.
        $what = match (true) {
            $deal->isPrime() && ! $deal->isGarage() => $deal->cost !== null && (int) $deal->salePrice() > (int) $deal->cost ? 'за ТС и подбор' : 'за ТС',
            $deal->isGarage() => 'за ТС',
            default => 'поставщику',
        };
        if ($got > 0 && $got < $amount) {
            $rest = round($amount - $got, 2);
            $late = $due && $due->copy()->startOfDay()->lt(today());

            return new self($rest, $late ? $rest : 0, $due, false, null, 'пришло '.Money::nums($got).' из '.Money::nums($amount), false, $what);
        }
        $gap = $deal->invoiceGap();
        $late = $due && $due->copy()->startOfDay()->lt(today());
        [$status, $ours] = match ($gap) {
            'buyer' => ['счёта нет: не указал покупателя', false],
            'passport' => ['счёта нет: не хватает данных покупателя', false],
            'unread' => ['счёта нет: данные паспорта не распознались', true],
            // Подбор — ссылкой, не счётом (18.11.2026): что ушло бы менеджеру — по самому делу `Position::gapAction`.
            'send' => [\App\Billing\PayOffer::unsent($deal)->contains(fn ($i) => ! $i->isDocument()) ? 'ссылка не выставлена' : 'счёт не отправлен менеджеру', true],
            default => ['счёта нет: '.mb_lcfirst(Position::gapAction(in_array($gap, ['share', 'commission', 'ros_requisites'], true) ? $gap : 'invoice', $deal)['button']), true],
        };

        return new self($amount, $late ? $amount : 0, $due, false, null, $status, $ours, $what);
    }

    public function paid(): bool
    {
        return $this->owed <= 0;
    }

    public function late(): bool
    {
        return $this->overdue > 0;
    }

    public function lateDays(): int
    {
        return $this->due ? (int) $this->due->copy()->startOfDay()->diffInDays(today()) : 0;
    }

    /** Срок словом: «просрочено 5 д», «срок сегодня», «до 8 окт», «после договора», «без срока». */
    public function dueWord(): string
    {
        return match (true) {
            $this->late() => "просрочено {$this->lateDays()}\u{00A0}д",
            (bool) $this->due?->isToday() => 'срок сегодня',
            $this->due !== null => 'до '.Ago::day($this->due),
            default => $this->later ?? 'без срока',
        };
    }

    /** Красным — просрочено, оранжевым — срок в три дня. */
    public function dueTone(): string
    {
        return match (true) {
            $this->late() => 'text-danger',
            (bool) $this->due?->lte(now()->addDays(self::SOON_DAYS)) => 'text-urgent',
            default => 'text-ink-muted',
        };
    }

    /** Одним словом для столбца «Оплата»: срок, «сообщил об оплате» или «оплачено». */
    public function word(): string
    {
        return match (true) {
            $this->paid() => 'оплачено',
            $this->claimed => 'сообщил об оплате',
            default => $this->dueWord(),
        };
    }

    public function tone(): string
    {
        return match (true) {
            $this->paid() => 'text-accent-text',
            $this->claimed => 'text-ink-muted',
            default => $this->dueTone(),
        };
    }

    public function amount(): string
    {
        return Money::rub($this->owed);
    }
}
