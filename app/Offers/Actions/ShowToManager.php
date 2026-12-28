<?php

namespace App\Offers\Actions;

use App\Billing\Acquiring\Actions\CancelPayLink;
use App\Billing\Acquiring\PayLink;
use App\Billing\Documents\InvoicePdf;
use App\Billing\Events\InvoiceRecalled;
use App\Billing\Events\InvoiceShown;
use App\Billing\Invoice;
use App\Billing\InvoiceState;
use App\Billing\Numbering;
use App\Billing\PayOffer;
use App\Chats\Actions\OpenChat;
use App\Chats\Actions\PlatformMessage;
use App\Chats\StepAsk;
use App\Live\RefreshDeal;
use App\Notifications\ContractReadyNotice;
use App\Notifications\DealEventNotice;
use App\Notifications\DocRecalledNotice;
use App\Notifications\Notify;
use App\Offers\ContractEdit;
use App\Offers\ContractNumber;
use App\Offers\Deal;
use App\Offers\DealContract;
use App\Offers\OfferEventType;
use App\Offers\PassTurnOnContract;
use App\Offers\PriceTalk;
use App\Support\Money;
use App\Users\User;
use App\Workflow\Requirement;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * «Отправить менеджеру» у счёта и договора сделки в CRM (16.11.2026, владелец: «чтобы сотрудники могли проверить всё ли верно,
 * перед тем как отправляется»; «даже если срок оплаты наступил, договор и счёт ему не отправляются, пока сотрудники не нажмут»).
 * До того менеджер видит «Счёт готовится» / «Договор готовится» (`Invoice::shownToManager`, `DealContract::shownToManager`).
 * Счёт: уведомление, ссылка подбору, на шаге оплаты — ход менеджера (слушатели `InvoiceShown`). Договор — `ContractReadyNotice`.
 */
final class ShowToManager
{
    /** Вознаграждение не назначено — счёт и договор не уходят (07.12.2026, `Deal::rewardBlocks`). */
    public const REWARD_FIRST = 'Сначала назначить вознаграждение: сколько и в сумме или сверху';

    /** Поставщик ещё не согласовал — ни счёта, ни ссылки, ни договора (11.12.2026, `Deal::awaitsSupplier`). */
    public const SUPPLIER_FIRST = 'Поставщик ещё не согласовал, отправим после согласия';

    /** Новая цена согласована, деньги не поделены — отправлять на прежнюю сумму нечего (28.12.2026, `PriceTalk::settling`). */
    private static function priced(Deal $deal, bool $shown): void
    {
        if (! $shown && PriceTalk::settling($deal)) {
            throw ValidationException::withMessages(['show' => PriceTalk::MONEY_FIRST]);
        }
    }

    public function invoice(Deal $deal, Invoice $invoice, User $by): Invoice
    {
        $fresh = $deal->fresh();
        if ($fresh->awaitsSupplier() && ! $invoice->shown_at) {
            throw ValidationException::withMessages(['show' => self::SUPPLIER_FIRST]);
        }
        if ($fresh->rewardBlocks() && ! $invoice->shown_at) {
            throw ValidationException::withMessages(['show' => self::REWARD_FIRST]);
        }
        self::priced($fresh, (bool) $invoice->shown_at);
        $shown = DB::transaction(function () use ($deal, $invoice, $by) {
            $invoice = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            if ($invoice->deal_id !== $deal->id || $invoice->direction !== 'issued' || $invoice->state === InvoiceState::Void) {
                throw ValidationException::withMessages(['show' => 'Этот счёт уже не действует']);
            }
            if ($invoice->shown_at) {
                return null;
            }
            // Номер и дата счёта — днём отправки (`Numbering::assign`, 16.11.2026): до неё счёт без номера.
            Numbering::assign($invoice);
            $invoice->update(['shown_at' => now(), 'shown_by' => $by->id]);
            $deal->offer->log(OfferEventType::Note, $by, ['text' => $deal->buyer_id ? PayOffer::sent($invoice) : PayOffer::invoiceName($invoice).' передан покупателю']);

            return $invoice;
        });
        if ($shown) {
            // Вопрос шага, что откроет `InvoiceShown` (`PassTurnOnInvoice` → `StepAsk`), придержан: сообщение со счётом несёт его само
            // (`StepAsk::claim`), второго «Привет, нужно оплатить…» нет (11.12.2026).
            StepAsk::hold($deal->id, function () use ($deal, $shown, $by) {
                InvoiceShown::dispatch($shown->fresh(), $by);
                $this->toChat($deal, $shown->fresh());
            });
            Disclose::publish($deal);
        }

        return $shown ?? $invoice->fresh();
    }

    /**
     * Отправленный счёт — сообщением в чат с менеджером. Комиссия — ссылкой (18.11.2026, владелец: «„Выставить“ — тогда она
     * отправляется в чат менеджеру, отображается в сделке и копируется в буфер обмена»); счёт-документ — с PDF вложением и
     * ссылкой, если она есть (25.11.2026, 7806/046/03674/26: ссылка на подбор ушла в чат, а счёт за ТС — нет; владелец: «должно
     * и то и то отправляться»). Уведомление «Счёт» тогда не шлём — его заменяет сообщение чата (`Notify::invoiceIssued`).
     */
    private function toChat(Deal $deal, Invoice $invoice): void
    {
        if (! $deal->buyer || ! self::chats($invoice)) {
            return;
        }
        // Счёт-договор уходит файлом: ссылка на подбор стоит в сделке рядом.
        $link = $invoice->isFeeContract() ? null : $invoice->openLink();
        $turn = $deal->offer?->chatOpenFor($deal->buyer) ? StepAsk::claim($deal) : null;
        $text = self::chatText($invoice, $link, $turn);
        rescue(function () use ($deal, $invoice, $text, $turn) {
            // Вопрос шага оплаты страховой несёт и её счёт (`StepAsk::bill`), как отдельным сообщением.
            $files = collect($turn ? StepAsk::bill($turn)->all() : [])->concat($invoice->isDocument()
                ? [['name' => InvoicePdf::fileName($invoice), 'body' => app(InvoicePdf::class)->render($invoice)]]
                : [])->all();
            app(PlatformMessage::class)(app(OpenChat::class)($deal->offer, $deal->buyer, greet: false), $text, $turn, media: $files);
        }, report: true);
    }

    /** Менеджер счёт уже видит, а документ сменился (к ссылке выставили счёт-договор, `IssueFeeContract`) — PDF сообщением в чат. */
    public function resend(Invoice $invoice): void
    {
        $this->toChat($invoice->deal, $invoice);
    }

    /**
     * Текст сообщения со счётом одним куском, без повторов (11.12.2026, владелец: «зачем по два раза одно и то же»): с вопросом шага —
     * «Привет, нужно оплатить подбор 80 000 ₽» / «… счёт за ТС на 400 000 ₽», без — «Ссылка на оплату подбора 80 000 ₽ по СБП или
     * банковской картой:»; ссылка — строкой ниже.
     */
    public static function chatText(Invoice $invoice, ?PayLink $link, ?Requirement $turn): string
    {
        $how = 'по СБП или банковской картой:';
        $bare = ! $invoice->isDocument() || PayOffer::linked($invoice);
        // Платить нечего (менеджер заявил оплату на всё) — суммы нет, «на 0 ₽» не пишем.
        $sum = PayOffer::amount($invoice);
        $amount = $sum > 0 ? ' '.Money::rub($sum) : '';
        $linkLine = $link ? "\nСсылка на оплату ".$how."\n".$link->url() : '';
        // Без вопроса шага: ссылка — «Ссылка на оплату подбора 80 000 ₽ по СБП или банковской картой:», счёт — «Счёт за ТС № … на …».
        $plain = $bare && $link
            ? 'Ссылка на оплату '.PayOffer::what($invoice).$amount.' '.$how."\n".$link->url()
            : ($sum > 0 ? PayOffer::line($invoice) : PayOffer::invoiceName($invoice)).$linkLine;
        if (! $turn) {
            return $plain;
        }
        // С вопросом шага — сумма в нём же: «Привет, нужно оплатить подбор 80 000 ₽» / «… счёт за ТС № … на 400 000 ₽».
        $ask = StepAsk::text($turn);

        return match (true) {
            $bare && str_ends_with($ask, 'подбор') => $ask.$amount.$linkLine,
            ! $bare && str_ends_with($ask, 'счёт') => (string) preg_replace('/ счёт счёт/u', ' счёт', $ask.' '.mb_lcfirst(PayOffer::invoiceName($invoice))).($amount ? ' на'.$amount : '').$linkLine,
            default => $ask."\n".$plain,
        };
    }

    /**
     * Уходит ли отправленный счёт сообщением в чат (тогда уведомление «Счёт» не нужно): у сделки есть менеджер, деньги уже пришли
     * (зачёт по VIN) — «оплатить» не пишем.
     */
    public static function chats(Invoice $invoice): bool
    {
        $deal = $invoice->deal;
        if (! $deal?->buyer) {
            return false;
        }
        if (! $invoice->isDocument() || $invoice->isFeeContract()) {
            return true;
        }

        return $deal->credited() <= 0;
    }

    /** Отозвать можно отправленный и ещё не оплаченный: ни денег, ни заявленной менеджером оплаты. */
    public static function canRecallInvoice(Invoice $invoice): bool
    {
        return $invoice->deal_id && $invoice->direction === 'issued' && $invoice->shown_at !== null && $invoice->state === InvoiceState::Issued
            && $invoice->paidMoney() <= 0 && ! $invoice->claims()->exists();
    }

    /**
     * «Отозвать» отправленный счёт (19.11.2026, владелец: «ОЧЕНЬ не хватает возможности отозвать счёт и договор, чтобы поправить и
     * заново отправить»): менеджер его больше не видит («Счёт готовится»), открытая ссылка на оплату гаснет, на шаге оплаты ход
     * снова наш (`InvoiceRecalled` → `PassTurnOnInvoice`). Номер и дата остаются: отправят снова — тот же счёт.
     */
    public function recallInvoice(Deal $deal, Invoice $invoice, User $by): Invoice
    {
        $done = DB::transaction(function () use ($deal, $invoice, $by) {
            $invoice = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            if ($invoice->deal_id !== $deal->id || ! $invoice->shown_at) {
                return null;
            }
            if (! self::canRecallInvoice($invoice)) {
                throw ValidationException::withMessages(['show' => 'По счёту уже платили: отозвать нельзя']);
            }
            $invoice->update(['shown_at' => null, 'shown_by' => null]);
            foreach ($invoice->payLinks()->get() as $link) {
                app(CancelPayLink::class)($link, $by);
            }
            $deal->offer->log(OfferEventType::Note, $by, ['text' => 'Счёт '.$invoice->label().' отозван у менеджера']);

            return $invoice;
        });
        if ($done) {
            InvoiceRecalled::dispatch($done->fresh(), $by);
            $what = 'Счёт'.($done->number ? ' № '.$done->docNo() : '');
            $deal->buyer?->notify(new DocRecalledNotice($deal, $what));
            Notify::toDeals(DealEventNotice::recalled($deal->loadMissing('offer'), $what, $by), $by);
        }

        return $done ?? $invoice->fresh();
    }

    /** Отозвать можно отправленный и не подписанный: подписанный приложен — договор уже на бумаге. */
    public static function canRecallContract(Deal $deal): bool
    {
        return DealContract::for($deal)->shown_at !== null && ! $deal->contract_signed_at && $deal->getMedia('signed_contract')->isEmpty();
    }

    /** «Отозвать» отправленный договор: менеджер видит «Договор готовится»; номер остаётся, заполненный файл убирается. */
    public function recallContract(Deal $deal, User $by): DealContract
    {
        $done = DB::transaction(function () use ($deal, $by) {
            $c = DealContract::whereKey(DealContract::for($deal)->id)->lockForUpdate()->firstOrFail();
            if (! $c->shown_at) {
                return null;
            }
            if (! self::canRecallContract($deal)) {
                throw ValidationException::withMessages(['show' => 'Подписанный договор уже приложен: отозвать нельзя']);
            }
            $c->update(['shown_at' => null, 'shown_by' => null]);
            // Заполненный файл уходит вместе с отзывом (26.11.2026, владелец: Лиза приложила паспорт вместо договора, отозвала —
            // а паспорт остался «заполненным договором»): после отзыва договор снова из данных сделки, «Заполнить…» — заново.
            $dropped = ContractEdit::has($deal);
            $dropped && EditContract::drop($deal, $c);
            $deal->offer->log(OfferEventType::Note, $by, ['text' => 'Договор'.($c->code ? ' № '.$c->code : '').' отозван у менеджера'.($dropped ? ', заполненный файл убран' : '')]);

            return $c;
        });
        if ($done) {
            $what = 'Договор'.($done->code ? ' № '.$done->code : '');
            $deal->buyer?->notify(new DocRecalledNotice($deal, $what));
            Notify::toDeals(DealEventNotice::recalled($deal->loadMissing('offer'), $what, $by), $by);
            PassTurnOnContract::recalled($deal);
            RefreshDeal::of($deal);
        }

        return $done ?? DealContract::for($deal)->fresh();
    }

    public function contract(Deal $deal, User $by): DealContract
    {
        $contract = DealContract::for($deal);
        if ($deal->fresh()->awaitsSupplier() && ! $contract->shown_at) {
            throw ValidationException::withMessages(['show' => self::SUPPLIER_FIRST]);
        }
        if ($deal->fresh()->rewardBlocks() && ! $contract->shown_at) {
            throw ValidationException::withMessages(['show' => self::REWARD_FIRST]);
        }
        self::priced($deal->fresh(), $contract->shown_at !== null);
        if (! $contract->sendable()) {
            throw ValidationException::withMessages(['show' => 'Договор ещё не готов: '.implode(', ', $contract->missing())]);
        }
        $fresh = DB::transaction(function () use ($contract, $deal, $by) {
            $c = DealContract::whereKey($contract->id)->lockForUpdate()->firstOrFail();
            if ($c->shown_at) {
                return null;
            }
            // Номер — днём отправки (`ContractNumber`): в той же транзакции, сорвалась отправка — номер не выдан.
            $code = ContractNumber::assign($c);
            $c->update(['shown_at' => now(), 'shown_by' => $by->id]);
            $deal->offer->log(OfferEventType::Note, $by, ['text' => 'Договор'.($code ? ' № '.$code : '').' отправлен менеджеру']);

            return $c;
        });
        if ($fresh) {
            $deal->buyer?->notify(new ContractReadyNotice($deal));
            Disclose::publish($deal);
            // Шаг «Подписанный договор» ждал нас — теперь ход менеджера: просьба и сообщение в чат.
            PassTurnOnContract::shown($deal);
        }

        return $fresh ?? $contract->fresh();
    }
}
