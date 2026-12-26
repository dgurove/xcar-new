<?php

namespace App\Workflow\Actions;

use App\Billing\FeeGate;
use App\Mail\Direction;
use App\Mail\Message;
use App\Offers\Actions\AgreeDeal;
use App\Offers\Actions\AskBuyer;
use App\Offers\Actions\AskSigningTime;
use App\Offers\Actions\ChangeOfferState;
use App\Offers\Actions\DeclineBySupplier;
use App\Offers\Actions\SyncParkRelease;
use App\Offers\Actions\TakeSupplierInvoice;
use App\Offers\Binding;
use App\Offers\Handover;
use App\Offers\Listeners\MarkSupplierLetter;
use App\Offers\ManagerView;
use App\Offers\Offer;
use App\Offers\OfferEventType;
use App\Offers\OfferState;
use App\Offers\SaleTerm;
use App\Offers\Signing;
use App\Offers\SupplierInvoice;
use App\Users\User;
use App\Workflow\Events\StageEntered;
use App\Workflow\ExitWhat;
use App\Workflow\Outcome;
use App\Workflow\Position;
use App\Workflow\Presets\Route;
use App\Workflow\Requirement;
use App\Workflow\Stage;
use App\Workflow\Track;
use App\Workflow\WaitsFor;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Поставить оффер на этап: позиция и срок, состояние или место машины, просьба к менеджеру, лента, событие.
 * Этап оплаты, а счёта у сделки нет — ход наш (`waits_for = us`): без часов и без просьбы менеджеру, её заведёт
 * выставленный счёт (`PassTurnOnInvoice`). Иначе обе стороны ждали друг друга. У ПРАЙМ без покупателя — ход менеджера
 * (`waits_for = manager`, «Укажите покупателя»): счёт встанет сам, когда он его укажет. Первый вход сделки за пределы
 * согласования (`Stage::isAgreement`) ставит её счета (`AgreeDeal`).
 */
final class EnterStage
{
    public function __construct(private ChangeOfferState $changeState, private AgreeDeal $agree) {}

    /** @param  bool  $back  откат («Отменить шаг», «Вернуть на этот шаг»): журнал пути сматывается до прежнего входа сюда */
    public function __invoke(Offer $offer, Stage $to, ?User $by = null, array $payload = [], ?Outcome $exit = null, bool $back = false): Offer
    {
        // Письмо, которое сдвинуло шаг, — в журнал и событие, не в поля этапа.
        $letter = isset($payload['letter']) ? (int) $payload['letter'] : null;
        // Платёжка нашей оплаты, вписанная выходом из этапа оплаты, — подписями в событие, полями нового этапа она не становится.
        $out = array_filter((array) ($payload['out'] ?? []), fn ($v) => filled($v));
        // Как назвать шаг в «Истории», если не именем выхода: «Отдал наличными» тем же выходом «Платёжное поручение приложено».
        $said = isset($payload['label']) ? (string) $payload['label'] : null;
        // Исход менеджера нажал сотрудник (`RouteController::forManager`) — «за менеджера» в «Истории».
        $for = isset($payload['for']) ? (string) $payload['for'] : null;
        // Без уведомлений («Уже продана…» закрывает давно проданную, `MarkSoldDeal`): `StageEntered::$quiet`.
        $quiet = ! empty($payload['quiet']);
        // Переприём на том же этапе (`Give::handOver`, 25.11.2026): слушатели входа ведут себя как при обычном входе (`StageEntered::$handover`).
        $handover = ! empty($payload['handover']);
        // Что решили — готовыми строками у входа без выхода (`AskNewPrice`: кто отказался, 20.12.2026), иначе — по выходу (`ExitWhat`).
        $givenWhat = isset($payload['what']) ? array_values(array_filter((array) $payload['what'], fn ($v) => filled($v))) : null;
        // Вход, который «Отменить шаг» не отменяет (21.12.2026): действие оставило след помимо этапа — скрыло машину, отменило или
        // завело сделку, сняло счёт (`StepBack::undoable`). Отказ менеджера выходом — так же.
        $final = ($payload['undo'] ?? true) === false || ($exit?->isRetreat() && ! $back);
        unset($payload['letter'], $payload['out'], $payload['label'], $payload['for'], $payload['quiet'], $payload['handover'], $payload['what'], $payload['undo']);
        // Закрыть сделку с неоплаченным подбором нельзя ничем (25.12.2026, `Billing\FeeGate`): вместо закрытия — «Оплата подбора».
        // Каким бы выходом сюда ни пришли, событие и «История» — уже с настоящим шагом. Закроется сама, когда подбор оплатят.
        if ($to->offer_state === OfferState::Delivered && FeeGate::holds($offer->deal()->first())) {
            $to = FeeGate::stage($to->workflow_id)
                ?? throw ValidationException::withMessages(['exit' => 'Подбор не оплачен, а шага «'.FeeGate::PAY_STAGE.'» в маршруте нет', 'deal' => 'Подбор не оплачен, а шага «'.FeeGate::PAY_STAGE.'» в маршруте нет']);
            $quiet = false;
        }
        $to->loadMissing(['workflow', 'block', 'exits.to']);
        $track = $to->workflow->track;
        $now = Carbon::now();

        $position = Position::where('offer_id', $offer->id)->where('track', $track)->with('stage')->first();
        $from = $position?->stage;
        // Сделку запоминаем до смены состояния: конечный этап её закрывает, а написать менеджеру надо именно тогда.
        $deal = $offer->deal()->with('buyer')->first();

        if ($from) {
            $open = Requirement::where('offer_id', $offer->id)->ofRoute()->where('stage_id', $from->id)->whereNull('done_at');
            // Кнопки этих просьб в чате сделки гаснут, под вопросом — ответ площадки «Шаг закрыли в CRM» (`Chats\StepAsk`).
            Requirement::closeAll($open, ['closed_by' => 'stage'] + ($by?->canEditDeals() ? ['by' => $by->id] : []), $now);
        }

        // Менеджер отказался от сделки (выход в приём, «Отказываюсь», 19.11.2026): срок приёма и показ решает отказ
        // (`ChangeOfferState` `refused`), а не срок этапа.
        // Отказ от сделки админом (`RefuseDeal`, 03.12.2026): сделку только что отменил `ChangeOfferState`, маршрут догоняет его без
        // выхода — отказ записан у машины этой минутой (`refused_at` без авто-снятия), приём остаётся закрытым. Позже машину во
        // вкладке «Отказ от сделки» двигают по маршруту как обычно — приём открывается.
        $refused = $track === Track::Sale && $to->offer_state === OfferState::Open && ! $back
            && (($deal?->isActive() && $exit?->isRetreat())
                || ($offer->refused_at && ! $offer->lapse_since && $offer->refused_at->gte($now->copy()->subMinute())));
        if ($track === Track::Sale && $to->offer_state === OfferState::Open && ! $refused
            && (! $offer->bids_close_at || $offer->bids_close_at->isPast())) {
            // Как у публикации кнопкой: через N дней в 17:00 (`Slots::closeFor`), N — срок поставщика (`SaleTerm`, Альфа — неделя),
            // иначе срок этапа «Приём» в днях; на нашей стоянке у Альфы — без срока.
            $offer->bids_close_at = SaleTerm::closeAt($offer, $now, $offer->vendor?->sale_days ?? ($to->limit_minutes ? max(1, intdiv($to->limit_minutes, 1440)) : null));
            $offer->save();
        }

        // Согласование позади (поставщик сказал «да», менеджер — «Покупаю») — только теперь у сделки встают счета
        // (09.10.2026): до входа сюда, чтобы этап оплаты сразу видел счёт и отдал ход менеджеру.
        // Совкомбанк (10.10.2026): машину забирают без оплаты — этап получения счетов не ставит, они встают после «Забрал».
        if ($track === Track::Sale && $deal?->isActive() && ! $deal->agreed() && ! $to->isAgreement()
            && ! ($deal->isCommission() && $to->isPickupStep())
            && in_array($to->offer_state, [null, OfferState::Sold], true)) {
            ($this->agree)($deal->setRelation('offer', $offer), $by);
        }
        // «Беру в работу» — сразу дело «Укажите покупателя» (10.11.2026, `AskBuyer`), а не когда страховая попросит реквизиты.
        if ($track === Track::Sale && $deal?->isActive() && $exit?->takes() && ! $back) {
            app(AskBuyer::class)->ask($deal);
        }
        // Поставщик начал готовить договор — сразу спросить менеджера, когда покупатель сможет подписать: день и время, кнопками
        // в чате (11.11.2026, `AskSigningTime`).
        // Подписание не в Москве — без записи (25.11.2026, `Deal::signsByAppointment`): время не спрашиваем.
        if ($track === Track::Sale && $deal?->isActive() && ! $back && $deal->signsByAppointment() && Signing::asksTime($to->loadMissing('exits.to.exits'))) {
            app(AskSigningTime::class)($deal);
        }

        // Заплатили поставщику — выход из этапа нашей оплаты («Поставщику оплачено», «Переведено поставщику»): срок
        // обязывающего предложения сделке больше не грозит (`Deal::supplierPaid`, 19.10.2026). Откат отметку не снимает.
        if ($track === Track::Sale && $deal?->isActive() && ! $deal->supplier_paid_at && $exit && ! $back
            && ($from?->paysOut() || in_array(mb_strtolower(trim($exit->label)), ['поставщику оплачено', 'переведено поставщику', mb_strtolower(Route::SUPPLIER_PAID)], true))) {
            $deal->forceFill(['supplier_paid_at' => $now])->save();
        }

        // Платят поставщику сами (Альфа, «Страховой напрямую») — счёт не наш, ждать его нечего: ход менеджера.
        $noInvoice = $track === Track::Sale && $deal?->isActive() && $to->isPayStep() && ! $deal->paysSupplierOn($to)
            // Шаг подбора смотрит на сам подбор: оплаченный счёт за ТС ссылку на подбор не заменяет (25.12.2026).
            && (! $deal->hasManagerInvoice() || (FeeGate::isStep($to) && FeeGate::gap($deal) !== null));
        // ПРАЙМ: счёт встанет сам, как только менеджер укажет, кому он (05.10.2026) — ход его, а не наш «Выставите счёт».
        // Гаражная Совкомбанка без цены продажи — тоже его ход: цену он называет, когда продаёт (`Deal::managerGap`).
        $needsBuyer = $noInvoice && $deal->managerGap();
        $ours = $noInvoice && ! $needsBuyer;
        // Этап с письмом поставщику (11.10.2026): пока письмо не ушло, ход наш и срока нет — сутки на ответ считаются от
        // письма (`MarkSupplierLetter`). Шаг, сдвинутый нашим письмом (заявка поставщику), и откат — не трогаем. Письмо
        // поставщика («Договор готов» по «Показать менеджеру», 11.11.2026) — наше письмо этапа ещё впереди: ход наш.
        $ownLetter = $letter && Message::whereKey($letter)->where('direction', Direction::Out->value)->exists();
        $awaitsLetter = $track === Track::Sale && $deal?->isActive() && $to->isLetterStep() && ! $ownLetter && ! $back;
        // Шаг «Забрать автомобиль» (и связь перед ним — `Stage::handsStep`), а везёт логистика (17.10.2026): ход наш, без часов и просьбы «Заберите» —
        // шаг пройдёт сам по «Привёз» к нему (`SyncHandover`); сняли вывоз — ход снова его (`SyncHandover::turn`).
        $carried = $track === Track::Sale && $deal?->isActive() && $to->handsStep() && $deal->setRelation('offer', $offer->unsetRelation('pickupTask'))->carried();
        // Шаг просит подписанный договор, а наш договор менеджеру ещё не отправлен (27.11.2026): ход наш, без часов и без просьбы —
        // её заведёт «Отправить менеджеру» (`Offers\PassTurnOnContract`).
        $noContract = $track === Track::Sale && ! $back && $deal !== null && $deal->awaitsOurContract($to);
        // Телефон владельца вписан полями шага («Поставщик согласовал» Т-Страхования) — менеджер получит его текстом шага в чате:
        // контакт показан (`ManagerView`), как показом из письма.
        $cf = $track === Track::Sale && ! $back && $deal?->isActive() ? Handover::contactFields($to) : null;
        if ($cf && filled($payload[$cf['phone']] ?? null) && ! ManagerView::sees($deal, ManagerView::CONTACT)) {
            $deal->forceFill(['manager_sees' => [ManagerView::CONTACT => $now->toDateTimeString()] + ($deal->manager_sees ?? [])])->save();
        }
        // Связаться с владельцем или забрать, а контакт менеджеру не показан (04.12.2026): ход наш, без часов и просьбы — их заведёт
        // показ контакта (`Offers\PassTurnOnContact`).
        $noContact = $track === Track::Sale && ! $carried && $deal !== null && $deal->awaitsContact($to);
        // Оплата поставщику менеджером по его счёту, а счёт ему не показан (10.12.2026: шаг реквизитов проходит сам по письму Альфы
        // со счётом — `OnInsurerReply::invoiceArrived`): ход наш, без часов и просьбы «Оплатите» — их заведёт показ счёта
        // (`Disclose::payTurn`). Как договор, ещё не отправленный.
        // Только выходом «счёт пришёл» (`TakeSupplierInvoice::EXITS`): ИНСАЙТ платят по договору — счёта у них не бывает.
        $noBill = $track === Track::Sale && ! $back && $deal?->isActive() && $deal->buyer_id && $exit
            && in_array(mb_strtolower(trim($exit->label)), TakeSupplierInvoice::EXITS, true) && $deal->paysSupplierOn($to)
            && SupplierInvoice::shown($offer)->isEmpty();
        // «Под себя» (`Deal::ownSale`) — менеджера нет: покупателя и цену называем мы.
        $waits = $ours || $awaitsLetter || $carried || $noContract || $noContact || $noBill || ($needsBuyer && $deal->staffLed()) ? WaitsFor::Us : ($needsBuyer ? WaitsFor::Manager : null);
        $deadline = match (true) {
            $awaitsLetter => Stage::letterDeadline($now),
            // Ход менеджера «Укажите покупателя / паспорт» — часы оплаты сразу (27.10.2026, владелец: «на оплату вне
            // зависимости, указал он покупателя или нет»). Гаражная без цены продаёт сама — часов нет.
            $needsBuyer && $deal->invoiceGap() !== 'price' => $to->deadlineFor($offer, $now),
            // Показать счёт — наше дело со сроком шага: разобрали письмо «Прочитано», а счёт не показали — шаг краснеет.
            $noBill => $to->deadlineFor($offer, $now),
            $noInvoice || $carried || $noContract || $noContact => null,
            default => $to->deadlineFor($offer, $now),
        };
        // Позиция до входа — её письмо шага может засчитаться и после входа (`MarkSupplierLetter::already`).
        $before = $position;
        $position = Position::updateOrCreate(['offer_id' => $offer->id, 'track' => $track->value], [
            'stage_id' => $to->id,
            'waits_for' => $waits,
            'entered_at' => $now,
            'block_entered_at' => $from && $from->block_id === $to->block_id && $position?->block_entered_at ? $position->block_entered_at : $now,
            // Пока поставщику не заплачено — не позже срока обязывающего предложения (`Binding::stageDeadline`).
            'deadline_at' => $track === Track::Sale ? Binding::stageDeadline($offer, $deal, $waits ?? $to->waits_for, $deadline, $to) : $deadline,
            'reminded_at' => null,
            'overdue_at' => null,
            'payload' => $payload ?: null,
        ]);
        $offer->unsetRelation('positions');
        // Письмо этого шага уже ушло — при прежнем входе на этап, на двойнике другой ветки или раньше шага
        // (`MarkSupplierLetter::already`, 19.11.2026) — засчитывается: ход поставщику, срок от того письма.
        // Поставщик уже ответил на него — сразу «поставщик ответил», ход наш (`MarkSupplierLetter::credit`, 25.11.2026).
        // Откат («Отменить шаг») на шаг с письмом — тоже (25.11.2026): шаг возвращается, каким был, а не «ничей» (новое письмо и ответ
        // поставщика тогда не засчитывались вовсе).
        $letterStep = $track === Track::Sale && $deal?->isActive() && $to->isLetterStep() && ! $ownLetter;
        // «Сообщили не письмом» (`SkipLetter`) — тоже факт машины: переприём, «Отдать» и откат его не стирают; из двух — что позже.
        if ($awaitsLetter || ($back && $letterStep)) {
            $sent = MarkSupplierLetter::already($offer, $to, $before, undo: $back);
            $handAt = MarkSupplierLetter::byHand($offer, $to, undo: $back);
            $position->setRelation('stage', $to);
            if ($handAt && (! $sent || $handAt->gt($sent->sent_at ?? $sent->date_at ?? $handAt))) {
                MarkSupplierLetter::creditByHand($position, $offer, $handAt);
            } elseif ($sent) {
                MarkSupplierLetter::credit($position, $offer, $sent, $before);
            } elseif (! $back) {
                // Письма о покупке не было, а переписка с поставщиком шла до шага — письмо не нужно, спросить менеджера (07.12.2026).
                MarkSupplierLetter::skipTalked($position, $offer, $to, $by);
            }
        }

        // Оплата за ТС подтверждена (поставщик получил, «платим мы» — оплатили сами): у Альфы только теперь можно забирать
        // (`Deal::mayPickUp`, 10.10.2026). Откат шага отметку не снимает — деньги уже ушли.
        // «Оплата получена» шага подбора — не она: за ТС платят на своём шаге, подбор даты «Продано» и «Оплачено» не ставит.
        if ($track === Track::Sale && $deal?->isActive() && ! $deal->prepaid_at && $exit && ! (FeeGate::isStep($from) && FeeGate::carPaidElsewhere($from->workflow_id))
            && in_array(mb_strtolower(trim($exit->label)), ['оплата получена', 'поставщику оплачено', mb_strtolower(Route::SUPPLIER_PAID)], true)) {
            $deal->forceFill(['prepaid_at' => $now])->save();
        }

        if ($track === Track::Sale && $to->offer_state && $offer->state !== $to->offer_state && $offer->state->allows($to->offer_state)) {
            $offer = ($this->changeState)($offer, $to->offer_state, $by, followRoute: false, refused: $refused);
            // Этап «Отказ поставщика» (единственный, что снимает предложение): сделка закрыта по причине, как кнопкой
            // «Поставщик отказал…» (`DeclineBySupplier`, 28.10.2026).
            if ($to->offer_state === OfferState::Cancelled && $deal) {
                DeclineBySupplier::mark($deal->fresh(), $exit?->label);
            }
        }

        if (! $quiet && ! $noInvoice && ! $carried && ! $noContract && ! $noContact && ! $noBill && $deal && $deal->isActive() && $deal->buyer_id && $to->awaitsManager($deal)) {
            Requirement::askFor($deal, $to, $position);
        }

        // Что решили выходом (24.11.2026, `Workflow\ExitWhat`): время подписания, слоты поставщика, поля сотрудника, платёжка —
        // строками в событие, журнал пути и «История» показывают их у шага. Платёжка остаётся и в `fields` (прежние записи).
        $what = $back ? [] : ($givenWhat ?? ExitWhat::of($deal?->fresh(), $exit, $payload, $out));
        $offer->log(OfferEventType::StageEntered, $by, [
            'track' => $track->value, 'from' => $from?->name, 'to' => $to->name, 'block' => $to->block?->name, 'exit' => $exit?->label,
            'from_id' => $from?->id, 'to_id' => $to->id, ...($back ? ['back' => true] : []), ...($letter ? ['letter' => $letter] : []),
            ...($out ? ['fields' => $out] : []), ...($said ? ['label' => $said] : []), ...($for ? ['for' => $for] : []),
            ...($what ? ['what' => $what] : []), ...($final ? ['undo' => false] : []),
        ]);
        StageEntered::dispatch($offer, $track, $from, $to, $exit, $by, $deal, $letter, $quiet, $handover, $back);
        // Машина сделки на нашей парковке: стало можно забирать — выдача, пропуск, получатель (18.10.2026, одна дверь).
        if ($track === Track::Sale && $deal) {
            DB::afterCommit(function () use ($deal, $by) {
                if ($fresh = $deal->fresh()) {
                    app(SyncParkRelease::class)($fresh, $by);
                }
            });
        }

        return $offer;
    }
}
