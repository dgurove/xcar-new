<?php

namespace App\Offers\Actions;

use App\Mail\LetterPrompt;
use App\Mail\Message;
use App\Offers\Deal;
use App\Offers\Offer;
use App\Offers\OfferEventType;
use App\Offers\Parallels;
use App\Offers\ReplyReview;
use App\Offers\SupplierInvoice;
use App\Offers\SupplierLetters;
use App\Users\User;
use App\Workflow\Actions\EnterStage;
use App\Workflow\Actor;
use App\Workflow\Outcome;
use App\Workflow\Position;
use App\Workflow\Requirement;
use App\Workflow\Stage;
use App\Workflow\Track;
use App\Workflow\WaitsFor;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Поменялся покупатель, а поставщик выставляет счёт на него (13.12.2026, владелец по Prado 8392/046/02875/26: Альфа выставила счёт
 * на Нефёдова, менеджер попросил на ООО «СТРОЙБИЗНЕС»; Андрей писал «перевыставить» руками, шаг откатывали руками, «это всё
 * неудобно»; «шаг не откатывать, а следующий шаг опциональный — новые реквизиты отправлены, потом новый счёт получен»). Одна дверь
 * для любой смены покупателя по договору (`SaveDealContract`: CRM, сайт менеджера, файл из чата) и для «Взять в работу»
 * параллельную (`TakeParallel`). Только где покупатель платит поставщику сам (`Deal::paysSupplierSelf`). По шагу:
 *
 * - «Нет реквизитов», «Письмо с реквизитами» до письма — ничего: уйдут новые реквизиты;
 * - «Письмо с реквизитами», письмо ушло — шаг на месте, письмо снова ждёт (`reissue_at`: шаблон «перевыставить счёт»);
 * - «Оплата счёта» — вперёд на «Новые реквизиты» выходом «Поменялся покупатель» (`forward`), прежний счёт гаснет;
 * - «Новые реквизиты» — письмо снова ждёт: реквизиты опять другие;
 * - дальше оплаты (поставщику заплатили) — смена покупателя отказом (`refusal`).
 *
 * Письмо ждёт — сотруднику CRM сразу вопрос «Отправить поставщику новые реквизиты?» (`LetterPrompt::ask`): «Написать письмо»,
 * «Новые реквизиты уже отправлены» (засчитать наше письмо после прежнего счёта), «Отмена» — письмо ждёт на шаге. Менеджеру в чат —
 * одно сообщение ответом на вопрос об оплате. Новый счёт проходит шаг сам, как первый (`OnInsurerReply::invoiceArrived`), но только
 * после нашего письма шага (`invoiceEarly`): счёт до него — на прежнего.
 */
final class BuyerChangedForSupplier
{
    /** Выход «Оплаты счёта» на «Новые реквизиты» (ветка `Outcome::REISSUE`: кнопкой не рисуется). */
    public const EXIT = 'Поменялся покупатель';

    /** Выход «Новых реквизитов» обратно на оплату (`TakeSupplierInvoice::EXITS`). */
    public const NEW_INVOICE = 'Новый счёт получен';

    public function __construct(private EnterStage $enter) {}

    /** Сменили покупателя по договору (`SaveDealContract`, после сохранения): `$was` — имя прежнего. */
    public function __invoke(Deal $deal, User $by, string $was): void
    {
        $deal = $deal->fresh(['offer', 'buyer', 'contract.buyer.party']);
        $offer = $deal?->offer?->unsetRelation('positions');
        if (! $deal || ! $offer || ! $deal->isActive() || ! $deal->paysSupplierSelf()) {
            return;
        }
        // Показанный менеджеру счёт — на прежнего: менеджеру скрыт, в CRM серым «на прежнего покупателя» (01.12.2026).
        if ($days = SupplierInvoice::retire($offer, $was)) {
            $offer->log(OfferEventType::Note, $by, ['text' => 'Покупатель сменился, счёт поставщика от '.implode(', ', $days).' на прежнего ('.$was.'): нужен новый по новым реквизитам']);
        }
        $position = $offer->position(Track::Sale);
        $stage = $position?->stage;
        if (! $stage) {
            return;
        }
        if ($exit = self::exitFrom($stage)) {
            $this->forward($deal, $exit, $by, self::say($deal, $by));
        } elseif ($stage->isReissueStep() || ($stage->isRequisitesStep() && in_array($position->letterStatus(), ['sent', 'replied'], true))) {
            self::again($deal, $position, $by);
        } else {
            return;
        }
        self::prompt($offer, $by);
    }

    /**
     * Вперёд на «Новые реквизиты»: вопрос об оплате в чате закрыт одним ответом (`$say`), письмо шага ждёт, счёт берётся только после
     * нашего письма. Наше письмо поставщику после прежнего счёта засчитывается кнопкой «Новые реквизиты уже отправлены» (`letters_from`).
     */
    public function forward(Deal $deal, Outcome $exit, User $by, ?string $say): void
    {
        DB::transaction(function () use ($deal, $exit, $by, $say) {
            $offer = Offer::whereKey($deal->offer_id)->lockForUpdate()->firstOrFail();
            $position = Position::where('offer_id', $offer->id)->where('track', Track::Sale->value)->first();
            if ((int) $position?->stage_id !== (int) $exit->stage_id) {
                return;
            }
            $deal->forceFill(['reissue_at' => now()])->save();
            $open = Requirement::where('offer_id', $offer->id)->ofRoute()->where('stage_id', $exit->stage_id)->whereNull('done_at');
            Requirement::closeAll($open, $say !== null ? ['closed_by' => 'system', 'exit' => $say, 'by' => $by->id, 'reissue' => true] : ['closed_by' => 'stage', 'quiet' => true]);
            // Нерассмотренный счёт на прежнего (не показали) — разобран: показывать его некому.
            $stale = ReplyReview::pending()->where('deal_id', $deal->id)->with('message.attachments')->get()
                ->filter(fn (ReplyReview $r) => $r->message && SupplierLetters::isInvoice($r->message));
            $stale->isNotEmpty() && ReplyReview::finish($stale, $by);
            ($this->enter)($offer, $exit->to, $by, ['letters_from' => self::lettersFrom($offer, $position)->toIso8601String(), 'undo' => false], $exit);
        });
    }

    /** Письмо шага снова ждёт: реквизиты другие, а ушли прежние. */
    public static function again(Deal $deal, Position $position, User $by): void
    {
        $deal->forceFill(['reissue_at' => now()])->save();
        $payload = array_diff_key($position->payload ?? [], array_flip(['letter_id', 'letter_at', 'reply_at', 'letter_by_hand', 'letter_failed', 'letter_bounced']));
        $position->update([
            'waits_for' => WaitsFor::Us,
            'deadline_at' => Stage::letterDeadline(now()),
            'reminded_at' => null,
            'overdue_at' => null,
            // Прежнее письмо с реквизитами — не про нового: засчитывается только письмо после смены.
            'payload' => [...$payload, 'letters_from' => now()->toIso8601String()],
        ]);
        $deal->offer->log(OfferEventType::Note, $by, ['text' => 'Покупатель сменился: «'.$position->stage->name.'» снова ждёт письмо с новыми реквизитами']);
    }

    /** Сотруднику CRM — вопрос «Отправить поставщику новые реквизиты?» окном (`letter-ask`). */
    private static function prompt(Offer $offer, User $by): void
    {
        // Реквизитов нового ещё нет — письмо не написать: шаг просит их у менеджера (`OnInsurerReply::entered`), CRM — шторкой данных.
        if (! $by->canEditDeals() || $offer->deal()->first()?->requisitesGap() !== null) {
            return;
        }
        $offer = $offer->fresh();
        $offer->unsetRelation('positions');
        if (($url = $offer->vendorLetterUrl()) && in_array($offer->position(Track::Sale)?->letterStatus(), ['unsent', 'failed', 'bounced'], true)) {
            LetterPrompt::ask($by, $offer, $url);
        }
    }

    /** Ответ на вопрос об оплате в чате: реквизиты нового покупателя, если готовы, и что дальше. Менеджер сам — реквизиты уже сказал. */
    private static function say(Deal $deal, User $by): string
    {
        $party = $deal->contract?->buyer?->party;
        $lines = $by->id !== $deal->buyer_id && $party && $deal->buyerGap() === null ? $party->requisitesText() : null;

        return $lines ? "Покупатель сменился:\n".$lines."\nПоставщик перевыставит счёт, пришлём сюда" : 'Поставщик перевыставит счёт на нового покупателя, пришлём сюда';
    }

    /** С какого времени письма поставщику — про новый счёт: после прежнего счёта (последнего письма со счётом), иначе со входа в оплату. */
    private static function lettersFrom(Offer $offer, Position $position): Carbon
    {
        $from = $position->entered_at ?? now();
        $invoice = SupplierLetters::replies($offer, $from->copy()->subDays(60), handled: false)->first(fn (Message $m) => SupplierLetters::isInvoice($m));

        return $invoice && $invoice->date_at->gt($from) ? $invoice->date_at->copy() : $from->copy();
    }

    /** Выход «Поменялся покупатель» этого шага (только «Оплата счёта» маршрута с «Новыми реквизитами»). */
    public static function exitFrom(Stage $stage): ?Outcome
    {
        return $stage->loadedExits()->first(fn (Outcome $e) => $e->branch === Outcome::REISSUE && $e->actor === Actor::Staff);
    }

    /**
     * Сменить покупателя нельзя: поставщику уже заплатили по счёту на прежнего — шаг дальше «Оплаты счёта» (кроме «Новых реквизитов»).
     * Только маршруты с «Новыми реквизитами»; null — можно.
     */
    public static function refusal(Deal $deal, ?string $was): ?string
    {
        if (! $deal->isActive() || ! $deal->paysSupplierSelf()) {
            return null;
        }
        $stage = $deal->offer?->position(Track::Sale)?->stage;
        if (! $stage || $stage->isReissueStep()) {
            return null;
        }
        $pay = Stage::where('workflow_id', $stage->workflow_id)->with(['block', 'exits'])->get()->first(fn (Stage $s) => self::exitFrom($s) !== null);

        return $pay && Parallels::rank($stage) > Parallels::rank($pay)
            ? 'Поставщику уже заплатили по счёту'.($was ? ' на '.$was : '').', покупателя не сменить'
            : null;
    }

    /**
     * Счёт пришёл раньше нашего письма с новыми реквизитами — он на прежнего покупателя: шаг не проходит (`OnInsurerReply::invoiceExit`).
     * Только когда реквизиты меняли (`letters_from` в позиции); письмо ещё не ушло — любой счёт ранний.
     */
    public static function invoiceEarly(?Position $position, Message $message): bool
    {
        if (! $position || ! isset($position->payload['letters_from'])) {
            return false;
        }
        $letterAt = $position->letterAt();

        return ! $letterAt || ! $message->date_at || $message->date_at->lte($letterAt);
    }
}
