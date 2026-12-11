<?php

namespace App\Workflow\Actions;

use App\Mail\LetterPrompt;
use App\Offers\Actions\SettleExtraAsk;
use App\Offers\Deal;
use App\Offers\ExtraAsk;
use App\Offers\Offer;
use App\Offers\OfferEventType;
use App\Users\User;
use App\Workflow\Actor;
use App\Workflow\Asks;
use App\Workflow\Outcome;
use App\Workflow\Requirement;
use Illuminate\Validation\ValidationException;

/**
 * Ответ менеджера, нажатый сотрудником («За менеджера», 28.10.2026, владелец: «он мне уже устно подтвердил») — одна дверь для CRM
 * (`RouteController::exit`, `ExtraAskController::decide`) и согласования модератора админом (`Offers\TakeApprovals`, 07.12.2026):
 * исход менеджера с шага, «Уже согласился» (наш исход «Спросить менеджера» и сразу его «Беру в работу») и «Берёт» доп. просьбы.
 * Кто вправе — решает вызывающий (`User::takesForManager`); здесь — только можно ли так ответить. Транзакция — у вызывающего.
 */
final class TakeForManager
{
    public function __construct(private TakeExit $take, private SettleExtraAsk $settle) {}

    /** Ответить этим исходом за менеджера можно: исход его, покупатель есть, для счёта — данные покупателя. */
    public static function check(Offer $offer, Outcome $exit): Deal
    {
        $exit->loadMissing('from');
        $deal = $offer->deal()->first();
        if ($exit->actor !== Actor::Manager || ! $deal?->buyer_id) {
            throw ValidationException::withMessages(['exit' => 'Это не ответ менеджера']);
        }
        // Данные покупателя для счёта (03.11.2026) — «за менеджера» без них письмо поставщику ушло бы пустым.
        if ($exit->from?->asks === Asks::Buyer && ! $deal->contractSigned() && ! $deal->contract?->buyer?->party?->readyAsBuyer()) {
            throw ValidationException::withMessages(['exit' => 'Сначала нужны данные покупателя со сканом паспорта, блок «Покупатель для счёта»']);
        }

        return $deal;
    }

    /** «Беру в работу» после нашего исхода «Спросить менеджера» — тот, что у этой сделки (у гаражной — «Забираю в гараж»). */
    public static function agreeAfter(Outcome $ask, ?Deal $deal): Outcome
    {
        $agree = $ask->to?->asksConsent() ? $ask->to->exitsFor(Actor::Manager, $deal)->first(fn (Outcome $x) => $x->takes()) : null;
        if (! $agree) {
            throw ValidationException::withMessages(['exit' => 'Не нашли «Беру в работу» у этой сделки']);
        }

        return $agree;
    }

    /** Исход менеджера: его просьба закрыта этим ответом (кнопки Telegram скажут «Уже отвечено»), в «Истории» — «за менеджера». */
    public function exit(Offer $offer, Outcome $exit, User $by): Offer
    {
        $deal = self::check($offer, $exit);
        Requirement::closeOpen($deal, $exit->stage_id, ['exit' => $exit->label, 'closed_by' => 'staff', 'by' => $by->id]);

        return ($this->take)($offer, $exit, Actor::Manager, $by, ['for' => 'manager']);
    }

    /**
     * «Уже согласился» у «Спросить менеджера»: наш исход (поля шага — `$payload`) и сразу за менеджера «Беру в работу».
     * `$skipped` — «Сразу спросить менеджера» без доп. запроса ПТС и осмотра (`Deal::needsPrecheck`) — строкой «Истории».
     */
    public function consent(Offer $offer, Outcome $ask, User $by, array $payload = [], bool $skipped = false): Offer
    {
        $offer = ($this->take)($offer, $ask, Actor::Staff, $by, $payload);
        if ($skipped) {
            $offer->log(OfferEventType::Note, $by, ['text' => 'Сразу спросили менеджера, без доп. запроса ПТС и осмотра']);
        }

        return $this->exit($offer, self::agreeAfter($ask, $offer->deal()->first()), $by);
    }

    /** «Берёт» доп. просьбы за менеджера (`SettleExtraAsk::decide`). */
    public function extra(Deal $deal, User $by): void
    {
        $this->settle->decide($deal, ExtraAsk::TAKE, $by);
    }

    /**
     * После «Беру в работу» сделка встала на письмо поставщику (Т-Страхование: «готовность к покупке» после согласия) — тот же
     * вопрос с черновиком, что после «Принять» (19.11.2026, Андрей по AUT-26-369145: «даже не предложило написать письмо»).
     */
    public static function prompt(Offer $offer, User $to): void
    {
        $fresh = $offer->fresh();
        $now = $fresh->stage();
        if ($now?->isLetterStep() && $fresh->position()?->letterStatus() === 'unsent' && ($url = $fresh->vendorLetterUrl($now))) {
            LetterPrompt::ask($to, $offer, $url.'&then=close');
        }
    }
}
