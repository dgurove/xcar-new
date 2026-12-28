<?php

namespace App\Offers\Listeners;

use App\Mail\Actions\ReadSettled;
use App\Mail\Direction;
use App\Mail\Message;
use App\Mail\Thread;
use App\Notifications\Notify;
use App\Notifications\SupplierContractReadyNotice;
use App\Notifications\SupplierInvoiceArrivedNotice;
use App\Offers\Actions\Disclose;
use App\Offers\Actions\FillCommissionOwner;
use App\Offers\Actions\SetDealDate;
use App\Offers\DealDates;
use App\Offers\Actions\TakeSupplierInvoice;
use App\Offers\SupplierInvoice;
use App\Offers\SupplierLetters;
use App\Offers\Deal;
use App\Offers\Actions\ShowContactFromLetter;
use App\Offers\Events\InsurerReplied;
use App\Offers\InsurerReplies;
use App\Offers\Jobs\ShareReplyFiles;
use App\Offers\OfferEventType;
use App\Offers\ReplyKind;
use App\Offers\ReplyReview;
use App\Offers\Reprice;
use App\Users\User;
use App\Vendors\DealFormat;
use App\Workflow\Actions\TakeExit;
use App\Workflow\Actor;
use App\Workflow\Outcome;
use App\Workflow\Presets\Route;
use App\Workflow\Track;
use App\Workflow\WaitsFor;
use App\Workflow\Events\StageEntered;
use App\Workflow\Presets\Alfa;
use App\Billing\Robot;
use App\Offers\Actions\AskBuyer;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Notification;

/**
 * Страховая ответила по сделке (05.10.2026, Ford Kuga). С 03.11.2026 письмо для менеджера не делает ничего (владелец: «пришло
 * письмо — менеджеру вообще ничего не показываем и не говорим даже, что пришёл ответ»): ни уведомления, ни шага сделки, ни
 * телефонов. Сделка встаёт в CRM в «Разобрать ответ» (`ReplyReview`), админ показывает выбранное — `Actions\Disclose`, там же
 * галкой шаг, который раньше проходил сам. Здесь — только наше: запись в историю, файлы ответа к машине без «Видно менеджеру»
 * (`ShareReplyFiles`), ход шага письма — наш. Писем поставщику отсюда нет (03.12.2026).
 */
final class OnInsurerReply
{
    public function subscribe(Dispatcher $events): array
    {
        return [InsurerReplied::class => 'replied', StageEntered::class => 'entered'];
    }

    public function replied(InsurerReplied $e): void
    {
        $deal = $e->deal->loadMissing(['offer.vendor', 'buyer']);
        $offer = $deal->offer;
        // Оптом (Каркаде) поставщик отвечает на заявку списком — с закупочными и чужими машинами; ответ отмечают «Ответом по
        // списку» (09.10.2026).
        if ($offer->vendor?->deal_format === DealFormat::Wholesale) {
            return;
        }
        $message = $e->message->loadMissing(['attachments', 'account']);
        $contact = InsurerReplies::hasContact($message);
        $files = InsurerReplies::hasFiles($message);
        // Письма поставщику отсюда не уходят (03.12.2026, владелец про «Нужны документы для проверки и подготовки ДКП.», что с 05.10
        // уходило само в ответ на контакт без файлов: «я такого не просил», ИНСАЙТ: «просил несогласованные действия отключить»).
        $offer->log(OfferEventType::InsurerReplied, null, array_filter(['letter' => $message->id, 'contact' => $contact, 'files' => $files]));
        if ($files) {
            ShareReplyFiles::dispatch($message->id);
            // Договор комиссии пришёл после принятия — собственник для ДКП ПРАЙМ из него (14.11.2026).
            app(FillCommissionOwner::class)($deal);
        }
        // Поставщик ответил на наше письмо — ход наш: отметить исход (11.10.2026, `Position::letterStatus`). Его срок снимается
        // (19.01.2027): иначе шаг краснел «на нас» за срок поставщика. Менеджер видит прежнее «Ждём поставщика»
        // (`Position::waitsForManager`).
        // Одной дверью с ответом на другой ящик (`mark`, 11.12.2026): до того здесь только при «письмо ушло», а там — и при «не ушло».
        self::mark($deal, $message);
        // Поставщик подтвердил оплату — шаг оплаты проходит сам (18.11.2026, владелец): платёжку не просим и не отправляем.
        $e->live && $this->paid($deal, $message);
        // Просит реквизиты для счёта — «Поставщик просит реквизиты» сам (20.11.2026, владелец: «у них всегда одна и та же формулировка»).
        $e->live && $this->requisitesAsked($deal, $message);
        // Альфа прислала счёт («Оплата принимается только от плательщика по счёту!!!» с PDF) — реквизиты у них уже есть: «Письмо с
        // реквизитами» проходит «Счёт от поставщика получен» сам, письмо ждёт «Показать счёт менеджеру» (10.12.2026, владелец).
        $e->live && $this->invoiceArrived($deal->fresh(['offer.vendor']), $message);
        // «ДКП подготовлен» — «Договор готов» сам (01.12.2026, владелец: «зачем показывать это письмо, если менеджер уже выбрал время»).
        $e->live && $this->contractReady($deal->fresh(['offer.vendor']), $message);
        // «В МРЦ с покупателем подписан ДКП» — шаги подписания проходятся сами (19.12.2026, владелец: «странно, что не распозналось»).
        $e->live && $this->contractSigned($deal->fresh(['offer.vendor']), $message);
        // «На 12:00 занято, можем на 13:00» — «Поставщик предложил другое время» сам, менеджера спрашивают (01.12.2026).
        $e->live && $this->signingSlots($deal->fresh(['offer.vendor']), $message);
        // «Ближайшая запись только на завтра» — то же, но день без часов (28.12.2026).
        $e->live && $this->signingDay($deal->fresh(['offer.vendor']), $message);
        // «Записали 03.12 в 14:00» на то время, о котором просили, — «Запись подтверждена» сама, менеджеру — шаг «Подписание» (01.12.2026).
        $e->live && $this->signingBooked($deal->fresh(['offer.vendor']), $message);
        // Поставщик по комиссии дал контакт, у кого забирать, — менеджеру сам, только контакт (30.11.2026, `ShowContactFromLetter`).
        $e->live && app(ShowContactFromLetter::class)($deal->fresh(['offer.vendor']), $message);
    }

    /**
     * «Записали 03.12 в 14:00» (`SigningReply` `booked`, 01.12.2026, владелец по Z691/046/01866/26: «как только нам подтвердили —
     * надо сразу автоматически менеджеру писать, что запись готова; только если система не уверена в разборе — спрашивать у нас»):
     * время названо в самом письме (`exact`), впереди и то же, о котором просили, — «Запись подтверждена» от системы
     * (`ConfirmSigning`), шаг «Подписание» задаёт менеджеру свой вопрос (чат, уведомление, Telegram), разбор письма снимается.
     * Не уверены (время не названо, другое, прошло, исхода нет) — письмо остаётся на разборе сотруднику, как было.
     */
    public function signingBooked(Deal $deal, Message $message): bool
    {
        $reply = $deal->isActive() ? \App\Offers\SigningReply::of($deal) : null;
        if (! $reply || $reply->kind !== 'booked' || $reply->message->id !== $message->id || ! $reply->exact || ! $reply->at || ! $reply->asked
            || ! $reply->at->isFuture() || ! $reply->at->equalTo($reply->asked)) {
            return false;
        }
        $offer = $deal->offer->unsetRelation('positions');
        $exit = $offer->position(Track::Sale)?->stage?->loadedExits()->first(fn (Outcome $x) => \App\Offers\Signing::confirmExit($x));
        if (! $exit) {
            return false;
        }
        try {
            app(ReadSettled::class)->byLetter($message, fn () => app(\App\Offers\Actions\ConfirmSigning::class)($deal, $exit, Robot::user(), $reply->at->format('Y-m-d H:i')));
            ReplyReview::settle($deal, $message);
            $offer->log(OfferEventType::Note, null, ['text' => 'Запись подтверждена по письму поставщика '.($message->date_at ?? now())->format('d.m').': '.\App\Offers\Signing::short($reply->at), 'letter' => $message->id]);

            return true;
        } catch (\Throwable $err) {
            \Illuminate\Support\Facades\Log::warning('Запись по письму не прошла шаг', ['deal' => $deal->id, 'error' => $err->getMessage()]);

            return false;
        }
    }

    /**
     * Ответ на запись «на 12:00 занято, можем на 13:00» или «есть на 13.11 11, 12» (`SigningReply` `slots`, 01.12.2026, владелец:
     * «надо спросить менеджера, смогут ли в 14:00») — «Запись на подписание» проходит «Поставщик предложил другое время» сама,
     * от системы, с этим временем и прежним адресом филиала (`OfferSigningSlots`); менеджера спрашивают на «Времени подписания»
     * (плитки, «Не подходит», своё время). Разбор письма снимается. Время не разобралось — письмо остаётся на разборе.
     */
    public function signingSlots(Deal $deal, Message $message): bool
    {
        if (! $deal->isActive() || ! ($reply = \App\Offers\SigningReply::of($deal)) || $reply->kind !== 'slots' || $reply->message->id !== $message->id) {
            return false;
        }
        $offer = $deal->offer->unsetRelation('positions');
        $exit = $offer->position(Track::Sale)?->stage?->loadedExits()->first(fn (Outcome $x) => \App\Offers\Signing::slotsExit($x));
        if (! $exit) {
            return false;
        }
        try {
            app(ReadSettled::class)->byLetter($message, fn () => app(\App\Offers\Actions\OfferSigningSlots::class)($deal, $exit, Robot::user(),
                array_map(fn ($c) => $c->format('Y-m-d H:i'), $reply->slots), $deal->signing_address, 'по письму поставщика '.($message->date_at ?? now())->format('d.m')));
            ReplyReview::settle($deal, $message);
            Disclose::publish($deal);

            return true;
        } catch (\Throwable $err) {
            \Illuminate\Support\Facades\Log::warning('Другое время по письму не прошло шаг', ['deal' => $deal->id, 'error' => $err->getMessage()]);

            return false;
        }
    }

    /** Назвали только день (`SigningReply` `day`, 28.12.2026) — менеджера спрашивают о дне от него (`OfferSigningDay`), разбор снимается. */
    public function signingDay(Deal $deal, Message $message): bool
    {
        if (! $deal->isActive() || ! ($reply = \App\Offers\SigningReply::of($deal)) || $reply->kind !== 'day' || $reply->message->id !== $message->id) {
            return false;
        }
        $exit = $deal->offer->unsetRelation('positions')->position(Track::Sale)?->stage?->loadedExits()->first(fn (Outcome $x) => \App\Offers\Signing::slotsExit($x));
        if (! $exit) {
            return false;
        }
        try {
            app(ReadSettled::class)->byLetter($message, fn () => app(\App\Offers\Actions\OfferSigningDay::class)($deal, $exit, Robot::user(), $reply->day,
                'по письму поставщика '.($message->date_at ?? now())->format('d.m')));
            ReplyReview::settle($deal, $message);
            Disclose::publish($deal);

            return true;
        } catch (\Throwable $err) {
            \Illuminate\Support\Facades\Log::warning('Ближайший день по письму не прошёл шаг', ['deal' => $deal->id, 'error' => $err->getMessage()]);

            return false;
        }
    }

    /**
     * Письмо «ДКП подготовлен, приглашаем в офис …» (`SigningLetter::ready`, 01.12.2026, владелец: «сотрудникам не очевидно, что
     * нажимать», «почему ждём договор, если он подготовлен») — «Подготовка договора» проходит «Договор готов» сама, от системы, в
     * «Истории» — по письму; разбор письма снимается (адрес офиса уже в сделке — `queue` → `Disclose::keepOffice`). Дальше
     * «Время подписания»: менеджер заранее назвал время — проходит сама (`ApplySigningWish`), и сделка на «Записи на подписание»
     * с письмом этим временем; не назвал — его спросят как обычно.
     */
    public function contractReady(Deal $deal, Message $message): bool
    {
        if (! $deal->isActive() || ! \App\Offers\SigningLetter::ready($message)) {
            return false;
        }
        $offer = $deal->offer->unsetRelation('positions');
        $stage = $offer->position(Track::Sale)?->stage?->loadMissing('exits.to.exits');
        if (! \App\Offers\Signing::asksTime($stage)) {
            return false;
        }
        $exit = $stage->exitsFor(Actor::Staff, $deal)->first(fn (Outcome $x) => \App\Offers\Signing::picks($x->to));
        if (! $exit) {
            return false;
        }
        try {
            app(ReadSettled::class)->byLetter($message, fn () => app(TakeExit::class)($offer, $exit, Actor::Staff, Robot::user(),
                ['label' => $exit->label.', по письму поставщика '.($message->date_at ?? now())->format('d.m')]));
            ReplyReview::settle($deal, $message);
            Disclose::publish($deal);

            return true;
        } catch (\Throwable $err) {
            \Illuminate\Support\Facades\Log::warning('Договор готов по письму не прошёл шаг', ['deal' => $deal->id, 'error' => $err->getMessage()]);

            return false;
        }
    }

    /**
     * Письмо «ДКП подписан» (`SigningLetter::signed`, 19.12.2026, владелец по 7806/046/03674/26 и 0531/046/00572/26: письма «В МРЦ с
     * покупателем подписан ДКП» пришли, а сделки стояли на подписании — «странно, что не распозналось»): стоит на шаге про договор —
     * та же дверь, что у «ТС реализовано» (`MarkContractSigned::byLetter`: отметка «договор подписан» и шаги подписания от системы,
     * «по письму поставщика dd.mm»). Письмо остаётся на разборе: в нём обычно и «просьба выдать ТС» — показать менеджеру решает
     * человек. Не дошла до подписания — пройдёт при входе (`entered`).
     */
    public function contractSigned(Deal $deal, Message $message): bool
    {
        if (! $deal->isActive() || $deal->contractSigned() || ! \App\Offers\SigningLetter::signed($message)) {
            return false;
        }
        if (! $deal->offer->unsetRelation('positions')->position(Track::Sale)?->stage?->aboutContract()) {
            return false;
        }
        \App\Offers\Actions\MarkContractSigned::byLetter($deal, $message);
        Disclose::publish($deal);

        return true;
    }

    /**
     * Письмо «просьба прислать реквизиты для выставления счёта» (`InsurerReplies::asksRequisites`) — шаг «Подтверждение покупки»
     * проходит «Поставщик просит реквизиты» сам, от имени системы, в «Истории» — по письму; письмо из «Разобрать ответ» уходит.
     * Реквизитов нет — у менеджера их просим сразу (`entered` → `AskBuyer::nudge`), есть — дальше «Отправить реквизиты» админом.
     */
    public function requisitesAsked(Deal $deal, Message $message): bool
    {
        if (! $deal->isActive() || ! InsurerReplies::asksRequisites($message)) {
            return false;
        }
        $offer = $deal->offer->unsetRelation('positions');
        $exit = $offer->position(Track::Sale)?->stage?->exitsFor(Actor::Staff, $deal)
            ->first(fn (Outcome $x) => mb_strtolower(trim($x->label)) === mb_strtolower(Alfa::ASKS_REQUISITES));
        if (! $exit) {
            return false;
        }
        try {
            app(ReadSettled::class)->byLetter($message, fn () => app(TakeExit::class)($offer, $exit, Actor::Staff, Robot::user(),
                ['label' => $exit->label.', по письму поставщика '.($message->date_at ?? now())->format('d.m')]));
            ReplyReview::settle($deal, $message);
            Disclose::publish($deal);

            return true;
        } catch (\Throwable $err) {
            \Illuminate\Support\Facades\Log::warning('Просьба реквизитов по письму не прошла шаг', ['deal' => $deal->id, 'error' => $err->getMessage()]);

            return false;
        }
    }

    /**
     * Письмо поставщика со счётом (`ReplyKind::Invoice` с файлом, 10.12.2026, владелец по 7805/046/01591/26: «нам уже счёт прислали,
     * а шаг с реквизитами висит; у Альфы одна и та же формулировка; прислали счёт — значит реквизиты у них есть»): шаг «Письмо с
     * реквизитами», где менеджер платит поставщику сам (`SupplierInvoice::needs`), проходит «Счёт от поставщика получен» от системы
     * («Подтверждение покупки» — «Поставщик сразу выставил счёт»).
     * Письмо остаётся на разборе — «Показать счёт менеджеру»; до показа ход на оплате наш (`EnterStage`), показали — его
     * (`Disclose::payTurn`). Платим мы (Р.О.С., ПРАЙМ) — нет: там «Счёт получен» (`TakeSupplierInvoice`).
     */
    public function invoiceArrived(Deal $deal, Message $message): bool
    {
        $exit = self::invoiceExit($deal, $message);
        if (! $exit) {
            return false;
        }
        $offer = $deal->offer->unsetRelation('positions');
        try {
            app(ReadSettled::class)->byLetter($message, fn () => app(TakeExit::class)($offer, $exit, Actor::Staff, Robot::user(),
                ['label' => $exit->label.', по письму поставщика '.($message->date_at ?? now())->format('d.m'), 'letter' => $message->id]));
            Disclose::publish($deal);

            return true;
        } catch (\Throwable $err) {
            \Illuminate\Support\Facades\Log::warning('Счёт по письму не прошёл шаг', ['deal' => $deal->id, 'error' => $err->getMessage()]);

            return false;
        }
    }

    /** Какой выход шага пройдёт этот счёт (`invoiceArrived`); не пройдёт — null. Без действия — для пересчёта и `--dry`. */
    public static function invoiceExit(Deal $deal, Message $message): ?Outcome
    {
        if (! $deal->isActive() || ! SupplierLetters::isInvoice($message)) {
            return null;
        }
        // Ответ на доп. просьбу у менеджера, он решает — ход сделки стоит до его решения (как `Disclose::stepExit`).
        if (\App\Offers\ExtraAsk::holding($deal)?->phase() === \App\Offers\ExtraAsk::MANAGER) {
            return null;
        }
        $position = $deal->offer->unsetRelation('positions')->position(Track::Sale);
        $stage = $position?->stage;
        // Покупатель сменился (13.12.2026): счёт до нашего письма с новыми реквизитами — на прежнего, шаг не проходит.
        if (\App\Offers\Actions\BuyerChangedForSupplier::invoiceEarly($position, $message)) {
            return null;
        }
        $exit = $stage?->exitsFor(Actor::Staff, $deal)->first(fn (Outcome $x) => in_array(mb_strtolower(trim($x->label)), TakeSupplierInvoice::EXITS, true));

        return $exit && SupplierInvoice::needs($deal, $exit) ? $exit : null;
    }

    /**
     * Письмо «оплата получена» (`InsurerReplies::confirmsPayment`) — сделка на «Оплате счёта» проходит «Поставщик подтвердил оплату»
     * (`Route::SUPPLIER_PAID`), на «Подтверждении оплаты» — «Оплата получена». От имени системы, в «Истории» — по письму.
     */
    private function paid(Deal $deal, Message $message): void
    {
        if (! $deal->isActive() || ! InsurerReplies::confirmsPayment($message)) {
            return;
        }
        $this->paidOut($deal, $message);
        $offer = $deal->offer->fresh()->unsetRelation('positions');
        $stage = $offer->position(Track::Sale)?->stage;
        $exit = $stage?->exitsFor(Actor::Staff, $deal)->first(fn (Outcome $x) => mb_strtolower(trim($x->label)) === mb_strtolower(Route::SUPPLIER_PAID)
            || ($stage->waits_for === WaitsFor::Supplier && mb_strtolower(trim($x->label)) === 'оплата получена'));
        if (! $exit) {
            return;
        }
        try {
            app(ReadSettled::class)->byLetter($message, fn () => app(TakeExit::class)($offer, $exit, Actor::Staff, \App\Billing\Robot::user(),
                ['label' => $exit->label.', по письму поставщика '.($message->date_at ?? now())->format('d.m')]));
            // Шаг прошёл по письму — разбирать его нечего (30.11.2026).
            ReplyReview::settle($deal, $message);
            Disclose::publish($deal);
        } catch (\Throwable $err) {
            \Illuminate\Support\Facades\Log::warning('Оплата по письму поставщика не прошла шаг', ['deal' => $deal->id, 'error' => $err->getMessage()]);
        }
    }

    /**
     * Поставщику платим мы (Р.О.С., ПРАЙМ), а он пишет «Денежные средства на счету» — значит, поставщику оплачено, на каком бы шаге ни
     * стояла сделка (19.12.2026, владелец по Sitrak C7H 7806/046/03674/26: Р.О.С. перевёл Альфе 08.12, Альфа подтвердила 11.12, а сделка
     * до 18.12 ждала подтверждения оплаты покупателя, и письмо её не сдвинуло — «странно, что не распозналось», «логично»). Выписки
     * Р.О.С. у нас нет, так что дата «Оплачено поставщику» — наше последнее письмо ему со словами об оплате («ТС оплачено, прошу
     * подтвердить…»). Нашего письма нет — не трогаем: деньги мог прислать и сам покупатель, схема тогда неверна, решает человек.
     * Стоит на шаге нашего перевода — шаг проходит сразу (`SetDealDate::passPaid`),
     * не дошла — пройдёт при входе (`AdvanceOnPayment::entered`). Оплату покупателя письмо поставщика не подтверждает. Дата от системы,
     * не рукой: выписка ПРАЙМ её потом уточнит (`StampDealMoney`).
     */
    private function paidOut(Deal $deal, Message $message): void
    {
        if ($deal->supplier_paid_at || ! $deal->schemeOf()->paysCar() || DealDates::paidColumn($deal) !== 'supplier_paid_at') {
            return;
        }
        $at = $message->date_at ?? now();
        $ours = Message::where('direction', Direction::Out)->whereIn('thread_id', Thread::where('offer_id', $deal->offer_id)->select('id'))
            ->where('date_at', '>=', $deal->created_at)->where('date_at', '<=', $at)->orderByDesc('date_at')->limit(20)->get()
            ->first(fn (Message $m) => preg_match('/(?<!не\s)(?:оплачен|оплатил|переведен|перечислен)|платёжн|платежн/u', mb_strtolower($m->replyText())) === 1);
        if (! $ours) {
            return;
        }
        try {
            app(SetDealDate::class)($deal, DealDates::PAID, \Illuminate\Support\Carbon::parse($ours->date_at->toDateString()), null,
                'по письму поставщика '.$at->format('d.m'));
        } catch (\Throwable $err) {
            \Illuminate\Support\Facades\Log::warning('Оплату поставщику по его письму не отметили', ['deal' => $deal->id, 'error' => $err->getMessage()]);
        }
    }

    /**
     * Ответ поставщика в любой ветке предложения — offer@, пересылка сотрудника, а не только deal@ (27.10.2026: Альфа отвечает
     * когда как, сделки висели неделями «ждём поставщика»): шаг письма ждёт его — ход наш, «поставщик ответил». Менеджеру —
     * ничего. Наше письмо могло уйти не из приложения (личная почта) — ответ всё равно считается.
     */
    public static function mark(Deal $deal, Message $message): void
    {
        $position = $deal->offer->unsetRelation('positions')->position(Track::Sale);
        // Одна дверь на любой ящик (11.12.2026; до того deal@ — только при «ушло», offer@ — и при «не ушло»): ход наш и при «не ушло» —
        // наше письмо могло уйти из личной почты (27.10.2026), а ответ — позже нашего засчитанного письма, не старше него.
        $letterAt = $position?->letterAt();
        if (! $deal->isActive() || ! $position || ! in_array($position->letterStatus(), ['sent', 'unsent'], true)
            || $message->date_at?->lt($deal->created_at) || ($letterAt && $message->date_at?->lt($letterAt))
            || ($message->exists && ! SupplierLetters::answersStep($position, $message))) {
            return;
        }
        $position->update(['waits_for' => WaitsFor::Us, 'deadline_at' => null, 'reminded_at' => null, 'overdue_at' => null,
            'payload' => [...($position->payload ?? []), 'reply_at' => ($message->date_at ?? now())->toIso8601String()]]);
    }

    /**
     * Любое письмо страховой по идущей сделке менеджера — в «Разобрать ответ» (03.11.2026): на любой ящик, пересылка
     * сотрудника тоже (`InsurerReplies::counts`), после начала сделки. Оптом и без менеджера (аукцион) — нет: показывать некому.
     * Гонку двух разборов одного письма держит уникальный `message_id` (`firstOrCreate` — через `createOrFirst`). Письмо, что
     * завело переоценку, — нет: его разбирают переоценкой.
     * `$loud` — громкие уведомления (счёт, «договор готов»); сторож по старым письмам (`sweep`) заводит разбор молча.
     */
    public static function queue(Deal $deal, Message $message, bool $loud = true): void
    {
        if (! self::wants($deal, $message)) {
            return;
        }
        // «ДКП подготовлен, подписание по адресу …» — адрес офиса в сделку сам (25.11.2026: «что из письма парсится — встаёт само»;
        // раньше — только после галки «Договор готов»). Менеджеру — окном «Что видит менеджер».
        \App\Offers\SigningLetter::ready($message) && Disclose::keepOffice($deal, collect([$message]));
        $review = ReplyReview::firstOrCreate(['message_id' => $message->id], ['deal_id' => $deal->id, 'offer_id' => $deal->offer_id, 'state' => ReplyReview::PENDING]);
        $review->wasRecentlyCreated && Disclose::publish($deal);
        $loud = $loud && $review->wasRecentlyCreated;
        // Счёт страховой — громко тем, кто ведёт сделки (10.11.2026, `SupplierInvoiceArrivedNotice`): менеджер его не видит, а срок оплаты идёт.
        // По словам счёта, без файла тоже (не `SupplierLetters::isInvoice`): PDF мог не разобраться, а узнать о счёте надо; шаг двигает
        // только счёт с файлом.
        if ($loud && ReplyKind::of($message) === ReplyKind::Invoice) {
            Notification::send(Notify::dealStaff(),
                new SupplierInvoiceArrivedNotice($deal->load(['offer.vendor', 'buyer']), $message));
        }
        // Договор готов — тоже громко (11.11.2026, `SupplierContractReadyNotice`): сразу письмо про время подписания.
        if ($loud && ReplyKind::of($message) === ReplyKind::ContractReady) {
            Notification::send(Notify::dealStaff(),
                new SupplierContractReadyNotice($deal->load(['offer.vendor', 'buyer']), $message));
        }
    }

    /** Письмо идёт в разбор: сделка менеджера идёт, письмо поставщика после её начала, по делу. Одна дверь для `queue` и `sweep`. */
    public static function wants(Deal $deal, Message $message): bool
    {
        $deal->loadMissing('offer.vendor');

        return $deal->isActive() && $deal->buyer_id && $deal->offer->vendor?->deal_format !== DealFormat::Wholesale
            && $message->direction === Direction::In && ! $message->date_at?->lt($deal->created_at) && InsurerReplies::counts($message)
            // «Спасибо», «Принято» без файлов — разбирать нечего (23.11.2026, Совкомбанк); с файлами — смотреть файлы.
            && ! (InsurerReplies::isThanks($message) && ! InsurerReplies::hasFiles($message))
            // «Предлагаем принять участие в оценке ТС», «ГОТС поступили на реализацию» (03.12.2026) — продвижение по этапам, не ответ
            // по делу: разбирать нечего, менеджеру не показываем. Шаг «Ждём письмо поставщика» оно проходит само (`mark`).
            && ! InsurerReplies::announces($message)
            // Письмо завело переоценку (04.11.2026) — его разбирают ею: «Спросить» менеджера цифрами, без слов письма.
            && ! Reprice::where('message_id', $message->id)->exists();
    }

    /**
     * Ветку привязали к машине (11.12.2026, владелец по 0790/046/08674/26: Альфа 28.10 попросила реквизиты, 44 дня никто не видел):
     * разбор заводится в момент прихода письма (`queue`), а письмо ветки, которую к машине привязали позже (новая ветка, «Из писем»,
     * руками), мимо него. Зовёт `Thread::updated` при смене машины и `Threads::adoptOrphans`: письма ветки без разбора и без нашего
     * ответа после них — в разбор, громко — только свежие, за сутки. Увели от машины или к другой — письма, ждавшие разбора у прежней
     * сделки, с неё снимаются: задача по чужому письму висела бы, а у новой машины разбор не завёлся бы — он один на письмо (27.12.2026).
     */
    public static function thread(Thread $thread): void
    {
        $gone = ReplyReview::open()->whereHas('message', fn ($q) => $q->where('thread_id', $thread->id))
            ->when($thread->offer_id, fn ($q, $id) => $q->where('offer_id', '!=', $id))->with('deal.offer')->get();
        $gone->each->delete();
        foreach ($gone->pluck('deal')->filter(fn (?Deal $d) => $d?->isActive())->unique('id') as $left) {
            ReplyReview::settleStep($left);
            Disclose::publish($left);
        }
        $deal = $thread->offer_id ? Deal::where('offer_id', $thread->offer_id)->active()->whereNotNull('buyer_id')->first() : null;
        if (! $deal) {
            return;
        }
        foreach (self::unread(Message::where('mail_messages.thread_id', $thread->id), collect([$deal->offer_id => $deal])) as ['deal' => $d, 'message' => $m]) {
            self::queue($d, $m, loud: $m->date_at?->gt(now()->subDay()) ?? false);
        }
    }

    /**
     * Закрытую сделку открыли снова (27.12.2026, Lixiang L7 7806/046/05065/26: закрыли 24.12, 25.12 Альфа написала «документы только до
     * 28.12 14:00», 26.12 сделку вернули из-за неоплаченного подбора — письма никто не увидел): письма, пришедшие, пока она была закрыта,
     * — в разбор.
     */
    public static function reopened(Deal $deal, \DateTimeInterface $closed): void
    {
        if (! $deal->isActive() || ! $deal->buyer_id) {
            return;
        }
        foreach (self::unread(Message::where('mail_messages.date_at', '>=', $closed), collect([$deal->offer_id => $deal])) as ['deal' => $d, 'message' => $m]) {
            self::queue($d, $m, loud: $m->date_at?->gt(now()->subDays(3)) ?? false);
        }
    }

    /**
     * Ручная проверка «где ещё висяки» (`deals:reply-sweep`, без расписания): все письма без разбора по идущим сделкам за 90 дней.
     * Разовым прогоном 11.12.2026 разобраны письма до 03.11, когда разбора ещё не было; дальше их ловят `queue` и `thread`.
     * `$dry` — только список.
     *
     * @return list<array{deal: Deal, message: Message}>
     */
    public static function sweep(bool $dry = false): array
    {
        $deals = Deal::active()->whereNotNull('buyer_id')->with('offer.vendor')->get()->keyBy('offer_id');
        $found = $deals->isEmpty() ? [] : self::unread(Message::query()->where('mail_messages.date_at', '>=', now()->subDays(90)), $deals);
        foreach ($dry ? [] : $found as ['deal' => $deal, 'message' => $m]) {
            self::queue($deal, $m, loud: $m->date_at?->gt(now()->subDay()) ?? false);
        }

        return $found;
    }

    /**
     * Входящие письма по веткам машин этих сделок — без разбора, по делу (`wants`) и без нашего ответа после них: письмом по машине
     * в любой её ветке или из своей почты с копией на наш ящик (`CloseReviews::staffSender`).
     *
     * @param  \Illuminate\Database\Eloquent\Builder<Message>  $query
     * @param  \Illuminate\Support\Collection<int, Deal>  $deals  offer_id → сделка
     * @return list<array{deal: Deal, message: Message}>
     */
    private static function unread($query, \Illuminate\Support\Collection $deals): array
    {
        $letters = $query->select('mail_messages.*')
            ->join('mail_threads', 'mail_threads.id', '=', 'mail_messages.thread_id')
            ->whereIntegerInRaw('mail_threads.offer_id', $deals->keys()->all())
            ->where('mail_messages.direction', Direction::In)->where('mail_messages.is_deleted', false)
            ->whereNotExists(fn ($q) => $q->from('reply_reviews')->whereColumn('reply_reviews.message_id', 'mail_messages.id'))
            ->whereNotExists(fn ($q) => $q->from('mail_messages as ours')->join('mail_threads as ours_t', 'ours_t.id', '=', 'ours.thread_id')
                ->whereColumn('ours_t.offer_id', 'mail_threads.offer_id')
                ->where('ours.direction', Direction::Out)->where('ours.is_deleted', false)->whereColumn('ours.date_at', '>', 'mail_messages.date_at'))
            ->with('thread')->orderBy('mail_messages.date_at')->get();
        $found = [];
        foreach ($letters as $m) {
            $deal = $deals->get($m->thread?->offer_id);
            if (! $deal || ! self::wants($deal, $m)
                || Message::where('thread_id', $m->thread_id)->where('direction', Direction::In)->where('date_at', '>', $m->date_at)->get()
                    ->contains(fn (Message $later) => CloseReviews::staffSender($later) !== null)) {
                continue;
            }
            $found[] = ['deal' => $deal, 'message' => $m];
        }

        return $found;
    }

    /**
     * Шаг, что ждёт поставщика, наступил, а ответ, который его проходит (телефон, просьба реквизитов), уже пришёл и разобран
     * (менеджер нажал «Беру в работу» после письма): раньше шаг проходил сам, теперь письмо снова встаёт в «Разобрать ответ» —
     * с галкой шага (`Disclose::stepExit`). Шаг сдвинул сам «Показать менеджеру» (`$letter`) — нет: он только что разобран.
     */
    public function entered(StageEntered $e): void
    {
        // Шаг получения, а контакт поставщика по комиссии пришёл раньше сделки — менеджеру сам (`ShowContactFromLetter`).
        if ($e->track === Track::Sale && ! $e->back && $e->to->handsStep()) {
            $deal = ($e->deal ?? $e->offer->deal()->first())?->fresh(['offer.vendor']);
            $deal && app(ShowContactFromLetter::class)($deal);
        }
        // Переприём на том же шаге (`Give::handOver`, `StageEntered::$handover`, 25.11.2026) — как вход: новому менеджеру та же просьба.
        if ($e->track !== Track::Sale || $e->to->waits_for !== WaitsFor::Supplier || (! $e->exit && ! $e->handover) || $e->letter) {
            return;
        }
        $deal = $e->deal ?? $e->offer->deal()->first();
        if (! $deal?->isActive() || ! $deal->buyer_id) {
            return;
        }
        $deal->setRelation('offer', $e->offer);
        // «Письмо с реквизитами» (20.11.2026, владелец: «реквизиты должны запрашиваться у менеджера автоматически»): покупатель
        // платит поставщику сам и его реквизитов нет — сразу просим менеджера (чат, уведомление); есть или платим мы (Р.О.С.,
        // ПРАЙМ — наши реквизиты) — дальше «Отправить реквизиты» админом.
        if ($e->to->isRequisitesStep()) {
            if (! $deal->schemeOf()->paysCar() && ! $deal->isGarageUs() && $deal->requisitesGap() !== null) {
                app(AskBuyer::class)->nudge($deal, Robot::user());
            }

            return;
        }
        // «Денежные средства на счету» пришло раньше, чем шаг его ждал (19.12.2026, Р.О.С. перевёл поставщику до подтверждения оплаты
        // покупателя, `paidOut`) — «Оплата получена» сам. Письмо — не раньше дня нашей оплаты: прежнее подтверждение не в счёт.
        if ($deal->supplier_paid_at) {
            $paid = InsurerReplies::for($deal)->first(fn (Message $m) => InsurerReplies::confirmsPayment($m)
                && $m->date_at?->gte($deal->supplier_paid_at->copy()->startOfDay()));
            if ($paid) {
                $this->paid($deal, $paid);
                if ($e->offer->fresh()->position(Track::Sale)?->stage_id !== $e->to->id) {
                    return;
                }
            }
        }
        // «ДКП подписан» пришло раньше, чем сделка дошла до подписания (19.12.2026: Р.О.С. ещё ждал подтверждения оплаты) — шаги подписания сами.
        $signed = InsurerReplies::for($deal)->first(fn (Message $m) => \App\Offers\SigningLetter::signed($m));
        if ($signed && $this->contractSigned($deal, $signed)) {
            return;
        }
        // «ДКП подготовлен» пришло раньше, чем шаг его ждал — «Договор готов» сам (01.12.2026).
        $ready = InsurerReplies::for($deal)->first(fn (Message $m) => \App\Offers\SigningLetter::ready($m));
        if ($ready && $this->contractReady($deal, $ready)) {
            return;
        }
        // Просьба реквизитов пришла раньше, чем шаг её ждал (менеджер взял после письма) — шаг проходит сам.
        $asked = InsurerReplies::for($deal)->first(fn (Message $m) => InsurerReplies::asksRequisites($m));
        if ($asked && $this->requisitesAsked($deal, $asked)) {
            return;
        }
        // «Денежные средства на счету» — не ответ следующему шагу, хоть в нём и телефон: он уже прошёл шаг оплаты (30.11.2026, четыре
        // Альфы снова встали на разбор на «Подготовке договора»).
        $letter = InsurerReplies::for($deal)->first(fn (Message $m) => (InsurerReplies::hasContact($m) || InsurerReplies::asksRequisites($m)) && ! InsurerReplies::confirmsPayment($m) && ! InsurerReplies::announces($m));
        if (! $letter || ! Disclose::stepExit($deal->setRelation('offer', $e->offer), collect([$letter]))) {
            return;
        }
        ReplyReview::updateOrCreate(['message_id' => $letter->id], ['deal_id' => $deal->id, 'offer_id' => $deal->offer_id, 'state' => ReplyReview::PENDING, 'done_by' => null, 'done_at' => null]);
        Disclose::publish($deal);
    }
}
