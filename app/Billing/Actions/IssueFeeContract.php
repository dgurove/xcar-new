<?php

namespace App\Billing\Actions;

use App\Billing\Acquiring\AcquiringPayment;
use App\Billing\Acquiring\Actions\CancelPayLink;
use App\Billing\Acquiring\Actions\EnsurePayLink;
use App\Billing\Acquiring\SbpLink;
use App\Billing\Charge;
use App\Billing\Invoice;
use App\Billing\InvoiceState;
use App\Billing\Numbering;
use App\Billing\Party;
use App\Billing\PartyKind;
use App\Billing\PayOffer;
use App\Billing\Requisites\Checksum;
use App\Billing\Requisites\Egrul;
use App\Live\RefreshDeal;
use App\Notifications\DealEventNotice;
use App\Notifications\Notify;
use App\Offers\Actions\ShowToManager;
use App\Offers\Deal;
use App\Offers\OfferEventType;
use App\Support\Money;
use App\Support\People;
use App\Users\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Подбор отдельным счётом: «Счёт-договор» (27.12.2026, владелец: «ещё один способ оплаты — отдельным счётом»; «можно договор и счёт
 * объединить»). Договор — условиями самого счёта (оплата и есть согласие, ГК ст. 434 п. 3 и 438 п. 3), акт — после оплаты
 * (`Documents\FeeActPdf`). Только ИП и организации: они платят со своего расчётного счёта, чек не нужен (54-ФЗ, ст. 2 п. 9); у
 * физлица и самозанятого остаются ссылка и наличные.
 *
 * Счёт подбора ПРАЙМ тот же: признак — `requested_at`, заказчик — `party_id`. Ссылка гаснет (не заплатили бы дважды). Менеджер счёт
 * уже видит — номер сразу и PDF ему в чат, иначе — при «Отправить менеджеру». Сумма сменилась — `SyncDealInvoices::slot` ставит
 * новый такой же. Выставляют сотрудники и сам менеджер, когда ссылка уже у него.
 */
final class IssueFeeContract
{
    /** По ссылке ещё могут заплатить: счёт-договор рядом дал бы оплатить дважды. */
    public const PAYING = 'По ссылке ещё могут заплатить, счёт можно выставить примерно через час';

    /** Чтение карточки файлом идёт в самом запросе: предел запроса 30 с (`octane.max_execution_time`), реестру и чтению — вместе меньше. */
    private const REGISTRY_SECONDS = 7;

    public function __construct(private CancelPayLink $cancel, private EnsurePayLink $ensure, private ShowToManager $show, private VoidInvoice $void, private IssueInvoice $issue) {}

    /**
     * Способы оплаты подбора этому человеку — переключателем над оплатой (`x-deal.fee-ways`): по ссылке, счётом-договором, наличными.
     *
     * @return array<string, string>
     */
    public static function ways(Invoice $invoice, User $user, bool $cash = true): array
    {
        // По счёту-договору уже платят (или менеджеру его не сменить) — выбирать нечего.
        if ($invoice->isFeeContract() && ! (self::reversible($invoice) && self::allows($invoice, $user))) {
            return ['bill' => 'По счёту'];
        }
        $bill = self::allows($invoice, $user) && ($invoice->isFeeContract() || in_array(self::blocked($invoice), [null, self::PAYING], true));

        return array_filter(['link' => 'По ссылке', 'bill' => $bill ? 'По счёту' : null, 'cash' => $cash ? 'Наличными' : null]);
    }

    /** Показывать ли «Выставить счёт…» этому человеку. */
    public static function offered(?Invoice $invoice, ?User $user): bool
    {
        return $invoice && $user && self::allows($invoice, $user) && self::blocked($invoice) === null;
    }

    /** Кому можно: сотруднику со сделками и менеджеру этой сделки, когда подбор ему уже выставлен. */
    public static function allows(Invoice $invoice, User $user): bool
    {
        return $invoice->deal && ($user->canEditDeals() || ($invoice->deal->buyer_id === $user->id && $invoice->isShownToManager()));
    }

    /** Почему счёт-договор сейчас не выставить; null — можно. */
    public static function blocked(Invoice $invoice): ?string
    {
        $deal = $invoice->deal;

        return match (true) {
            ! $deal?->buyer_id || ! Invoice::feeByLink($invoice->kind, $invoice->seller) || $invoice->direction !== 'issued' || $invoice->state !== InvoiceState::Issued => 'Счёт на эту оплату уже не выставить',
            $invoice->isFeeContract() => 'Счёт-договор уже выставлен',
            $invoice->paid > 0 => 'Часть подбора уже оплачена',
            $invoice->claims()->exists() => 'Об оплате уже сообщили, сначала её нужно проверить',
            self::paying($invoice) => self::PAYING,
            $deal->awaitsSupplier() && ! $invoice->shown_at => ShowToManager::SUPPLIER_FIRST,
            $deal->rewardBlocks() && ! $invoice->shown_at => ShowToManager::REWARD_FIRST,
            default => null,
        };
    }

    /** Сменить способ можно, пока по счёту-договору не платили. */
    public static function reversible(Invoice $invoice): bool
    {
        return $invoice->isFeeContract() && $invoice->state === InvoiceState::Issued && $invoice->paid <= 0 && ! $invoice->claims()->exists();
    }

    /**
     * По ссылке ещё могут заплатить: банк попытку не закрыл (ЮKassa держит страницу около часа, шлюз Сбера — полчаса; статус сводит
     * `acquiring:sync`). У QR-наклейки страницы банка нет, её попытка ждёт выписку дни — считаем только свежую. Всё же заплатили позже —
     * деньги лягут на подбор, а счёт-договор погаснет (`SettleAcquiring`).
     */
    private static function paying(Invoice $invoice): bool
    {
        return AcquiringPayment::whereIn('link_id', $invoice->payLinks()->select('id'))->whereIn('status', ['pending', 'waiting_for_capture'])
            ->where(fn ($q) => $q->where('provider', '!=', app(SbpLink::class)->name())->orWhere('created_at', '>=', now()->subMinutes(AcquiringPayment::FRESH_MINUTES)))->exists();
    }

    /**
     * Кому выставить: ИП и организации этого менеджера — покупатель по договору первым, сам менеджер, его покупатели и заказчики его
     * прежних счетов-договоров. Один ИНН — одной строкой (заведён дважды — та, где данных больше). `$extra` — только что заведённый.
     *
     * @return Collection<int, Party>
     */
    public static function parties(Deal $deal, ?int $extra = null): Collection
    {
        $manager = $deal->buyer;
        if (! $manager) {
            return collect();
        }
        $used = Party::whereIn('id', Invoice::whereNotNull('requested_at')->where('direction', 'issued')->whereHas('deal', fn ($q) => $q->where('buyer_id', $manager->id))->select('party_id'))->orderBy('name')->get();

        return collect([$extra ? Party::find($extra) : null, $deal->contract?->buyer?->party, $deal->payer, $manager->party])
            ->concat(People::buyersOf($manager)->map->party)->concat($used)->filter()
            ->filter(fn (Party $p) => in_array($p->kind, [PartyKind::Company, PartyKind::Entrepreneur], true) && ! $p->isOurs())
            ->groupBy(fn (Party $p) => $p->inn ?: 'id'.$p->id)
            ->map(fn (Collection $same) => $same->sortBy(fn (Party $p) => count($p->invoiceGaps()))->first())->values();
    }

    /**
     * Заказчик из формы: `party:{id}` из списка (недостающее дописывают там же) или `new` — по ИНН: 12 цифр — ИП, 10 — организация,
     * название и ОГРН — из ЕГРЮЛ, остальное — из карточки файлом. Данных не хватило — сторона остаётся, форма спросит недостающее.
     */
    public function party(Deal $deal, User $by, array $data, ?int $extra = null): Party
    {
        $parties = self::parties($deal, $extra);
        if ($data['payer'] !== 'new') {
            $party = $parties->firstWhere('id', (int) substr($data['payer'], 6)) ?? throw ValidationException::withMessages(['payer' => 'Такого плательщика у сделки нет']);
            $fill = array_intersect_key(array_filter($data['gap'] ?? [], 'filled'), $party->invoiceGaps());
            self::check($party, $fill);
            $fill && $party->fill($fill)->save();

            return $party;
        }
        $inn = (string) $data['inn'];
        if (! Checksum::inn($inn)) {
            throw ValidationException::withMessages(['inn' => 'В ИНН ошибка']);
        }
        if ($ours = Party::ours($inn)) {
            throw ValidationException::withMessages(['inn' => Party::oursMessage($ours)]);
        }
        // Менеджер чужих контрагентов по ИНН не видит: свои — из списка, иначе новая сторона. Тот же ИНН у физлица или самозанятого —
        // не ИП: счёт на него не выставить, заводится ИП.
        $party = $parties->firstWhere('inn', $inn)
            ?? ($by->canEditDeals() ? Party::where('is_self', false)->where('inn', $inn)->whereIn('kind', [PartyKind::Company, PartyKind::Entrepreneur])->orderBy('id')->first() : null)
            ?? new Party(['kind' => strlen($inn) === 12 ? PartyKind::Entrepreneur : PartyKind::Company, 'inn' => $inn, 'name' => '']);
        $reg = Egrul::find($inn, self::REGISTRY_SECONDS);
        foreach (['name' => $reg['name'] ?? null, 'ogrn' => $reg['ogrn'] ?? null, 'kpp' => $reg['kpp'] ?? null, 'director' => $reg['director'] ?? null, 'legal_address' => $data['legal_address'] ?? null] as $key => $value) {
            if (filled($value) && blank($party->{$key}) && ! ($party->kind === PartyKind::Entrepreneur && in_array($key, ['kpp', 'director'], true))) {
                $party->{$key} = $value;
            }
        }
        $party->save();
        if (! empty($data['card'])) {
            // В карточке другой ИНН — плательщик не подменяется (`Party::fillFromCard` пишет поверх): ошибка у поля, только что заведённый
            // убирается, чтобы повтор не завёл второго.
            if (! app(StorePartyCard::class)->readNow($party, $data['card'], $by)) {
                $party->wasRecentlyCreated && $party->delete();
                throw ValidationException::withMessages(['card' => 'В карточке другой ИНН']);
            }
            $party->refresh();
        }

        return $party;
    }

    /** Дописанные ИНН и ОГРН — с контрольной суммой и длиной своего вида: ИП — 12 и 15 цифр, организация — 10 и 13. */
    private static function check(Party $party, array $fill): void
    {
        $ip = $party->kind === PartyKind::Entrepreneur;
        $inn = $fill['inn'] ?? null;
        $ogrn = $fill['ogrn'] ?? null;
        $errors = array_filter([
            'gap.inn' => $inn === null ? null : match (true) {
                strlen($inn) !== ($ip ? 12 : 10) => $ip ? 'В ИНН ИП 12 цифр' : 'В ИНН организации 10 цифр',
                ! Checksum::inn($inn) => 'В ИНН ошибка',
                ($ours = Party::ours($inn)) !== null => Party::oursMessage($ours),
                default => null,
            },
            'gap.ogrn' => $ogrn === null ? null : match (true) {
                strlen($ogrn) !== ($ip ? 15 : 13) => $ip ? 'В ОГРНИП 15 цифр' : 'В ОГРН 13 цифр',
                ! Checksum::ogrn($ogrn) => $ip ? 'В ОГРНИП ошибка' : 'В ОГРН ошибка',
                default => null,
            },
        ]);
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    public function __invoke(Invoice $invoice, User $by, Party $party): Invoice
    {
        $done = DB::transaction(function () use ($invoice, $by, $party) {
            $invoice = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            if ($why = self::blocked($invoice)) {
                throw ValidationException::withMessages(['payer' => $why]);
            }
            if (! in_array($party->kind, [PartyKind::Company, PartyKind::Entrepreneur], true) || $party->isOurs()) {
                throw ValidationException::withMessages(['payer' => 'Счёт-договор только для ИП и организаций']);
            }
            if ($party->invoiceGaps()) {
                throw ValidationException::withMessages(['payer' => 'Осталось заполнить данные плательщика']);
            }
            // Номер прежнего счёта на подбор (до 18.11.2026) — его дня и на другого плательщика: у счёта-договора свой, днём отправки.
            $invoice->forceFill(['requested_at' => now(), 'requested_by' => $by->id, 'party_id' => $party->id, 'number' => null, 'code' => null])->save();
            Charge::where('invoice_id', $invoice->id)->update(['party_id' => $party->id]);
            foreach ($invoice->payLinks()->get() as $link) {
                ($this->cancel)($link, $by);
            }
            if ($invoice->isShownToManager()) {
                Numbering::assign($invoice);
            }
            $invoice = $invoice->fresh(['deal.offer', 'deal.buyer', 'party']);
            $invoice->deal->offer->log(OfferEventType::Note, $by, ['text' => PayOffer::invoiceName($invoice).' на '.Money::rub($invoice->total).', '.$party->shortTitle()]);

            return $invoice;
        });
        if ($done->isShownToManager()) {
            $this->show->resend($done);
        }
        if ($by->id === $done->deal->buyer_id) {
            Notify::toDeals(DealEventNotice::feeContract($done->deal, $done, $by), $by);
        }
        self::refresh($done);

        return $done;
    }

    /**
     * Выбрали другой способ, по ссылке или наличными: счёт-договор перестаёт действовать сам (27.12.2026, владелец: отдельная кнопка
     * «Вернуть ссылку» — «костыль», способ выбирают переключателем). Номера ещё нет — тот же счёт снова без документа; номер был
     * (документ у людей на руках) — счёт-договор аннулирован, вместо него новый подбор на ту же сумму. Новый встаёт раньше, чем гаснет
     * прежний, и берёт его сроки и «показан»: ход, часы шага и просрочка не начинаются заново. `$tell` — ссылку менеджеру в чат.
     */
    public function toLink(Invoice $invoice, User $by, bool $tell = false): Invoice
    {
        $fresh = DB::transaction(function () use ($invoice, $by) {
            $invoice = Invoice::withoutGlobalScope('demo')->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            if (! $invoice->isFeeContract()) {
                return $invoice;
            }
            if (! self::reversible($invoice)) {
                throw ValidationException::withMessages(['payer' => 'По счёту-договору уже платили']);
            }
            $deal = $invoice->deal;
            $party = Party::forUser($deal->buyer);
            $name = PayOffer::invoiceName($invoice);
            if ($invoice->number) {
                $lines = $invoice->charges()->whereNull('voided_at')->get()->map(fn (Charge $c) => ['title' => $c->title, 'qty' => $c->qty, 'unit' => $c->unit, 'price' => $c->price, 'kind' => $c->kind->value])->all();
                $next = ($this->issue)($party, $by, 'issued', $invoice->kind, $invoice->due_at, lines: $lines, dealId: $deal->id, offerId: $invoice->offer_id, seller: $invoice->seller, vatRate: $invoice->vat_rate);
                $next->forceFill($invoice->only(['shown_at', 'shown_by', 'overdue_at', 'reminded_at', 'nudged_at', 'nudge_at']))->save();
                ($this->void)($invoice, $by, 'Выбрали другой способ оплаты');
                $invoice = $next;
            } else {
                $invoice->forceFill(['requested_at' => null, 'requested_by' => null, 'party_id' => $party->id])->save();
                Charge::where('invoice_id', $invoice->id)->update(['party_id' => $party->id]);
            }
            ($this->ensure)($invoice);
            $deal->offer->log(OfferEventType::Note, $by, ['text' => $name.' отменён, выбрали другой способ оплаты']);

            return $invoice->fresh(['deal.offer', 'deal.buyer', 'party']);
        });
        if ($tell && $fresh->shown_at) {
            $this->show->resend($fresh);
        }
        self::refresh($fresh);

        return $fresh;
    }

    /** Наличными по счёту-договору не платят: он гаснет, деньги ложатся на подбор без документа (`RecordPayment`, `ClaimPayment`). */
    public static function forCash(Invoice $invoice, User $by): Invoice
    {
        if ($invoice->isFeeContract() && ! self::reversible($invoice)) {
            throw ValidationException::withMessages(['amount' => 'По счёту-договору уже платили, остаток тоже по нему']);
        }

        return $invoice->isFeeContract() ? app(self::class)->toLink($invoice, $by) : $invoice;
    }

    private static function refresh(Invoice $invoice): void
    {
        $invoice->refreshLists();
        $invoice->deal && RefreshDeal::of($invoice->deal);
    }
}
