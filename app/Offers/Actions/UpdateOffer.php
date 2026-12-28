<?php

namespace App\Offers\Actions;

use App\Cars\Sources\Pick;
use App\Logistics\Actions\OpenPickup;
use App\Logistics\Transport;
use App\Mail\Actions\LinkThread;
use App\Media\Jobs\StampPhotos;
use App\Offers\AudienceRules;
use App\Offers\Bid;
use App\Offers\BidKind;
use App\Offers\BidState;
use App\Offers\Binding;
use App\Offers\Exclusive;
use App\Offers\Jobs\ImportMigtorgLot;
use App\Offers\LegacyClaim;
use App\Offers\Markdown;
use App\Offers\Offer;
use App\Offers\OfferEventType;
use App\Offers\OfferState;
use App\Offers\Pricing;
use App\Offers\Reprice;
use App\Offers\Valuations;
use App\Support\Changes;
use App\Users\User;
use App\Vendors\Actions\LearnSenders;
use App\Workflow\Actions\StartRoute;
use App\Workflow\Actions\TakeExit;
use App\Workflow\Actor;
use App\Workflow\DeadlineSource;
use App\Workflow\Outcome;
use App\Workflow\Position;
use App\Workflow\Track;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class UpdateOffer
{
    public function __construct(private StartRoute $startRoute, private UpdateDealCost $dealCost) {}

    /**
     * @param  array  $log  к записи «Изменён» в историю — откуда правка (`source: migtorg`, `why: «По СМС …»`)
     * @param  bool  $repricing  зовёт `ApplyReprice`: закупочная пишется, даже если уже есть подтвердившие
     */
    public function __invoke(Offer $offer, array $data, ?User $by, array $log = [], bool $repricing = false): Offer
    {
        // На какой день верна новая оценочная (`Valuations`, 15.11.2026: свежее побеждает, откуда бы ни пришло). Старше
        // нынешней — не встаёт, и закупочная, посчитанная от неё, тоже. Решение админа по переоценке (`repricing`) — встаёт.
        $asOf = isset($log['as_of']) ? Carbon::parse($log['as_of']) : null;
        if (! $repricing && $asOf && array_key_exists('value', $data) && $data['value'] !== null && Valuations::older($offer, $asOf)) {
            unset($data['value'], $data['floor_price']);
        }
        if ($asOf) {
            $log['as_of'] = $asOf->toDateTimeString();
        }
        // Запись из шторки показа контакта (`DisclosureController::ownContact`): показ идёт следом — второй раз не шлём.
        $contactShown = (bool) ($log['contact_shown'] ?? false);
        unset($log['contact_shown']);
        // «Только ему до …» сняли в шторке «Показ» (`exclusive_off`, 20.11.2026): лента волн встаёт как выбрали.
        $waive = (bool) ($data['exclusive_off'] ?? false);
        unset($data['exclusive_off']);
        $was = $offer->value;
        $wasRules = Pricing::autoRules($offer);
        $offer->fill($data);
        // Сменили оценочную или ступени предложения, закупочную не трогали — закупочная от неё же по ступеням предложения,
        // если не вписана рукой (`Pricing::floorFor`).
        // Без наценки (`$log['markup'] === false`, «Оценить из текста → Закупочные») закупочная — та, что прислали, и когда
        // она не сменилась.
        if (($offer->isDirty('value') || $offer->isDirty('floor_rules')) && ! $offer->isDirty('floor_price') && ($log['markup'] ?? true) !== false
            && ($floor = Pricing::floorFor($offer->floor_price, $was, $offer->value, Pricing::autoRules($offer), $wasRules))) {
            $offer->floor_price = $floor;
        }
        // Оценочная уже стояла, а закупочной нет (12.11.2026, 7703/046/00141/26: оценочная пришла с парковки 02.10, черновик
        // завёл Мигторг 28.10 на ту же машину — оценочная не менялась, и закупочная не считалась): у вендора с оценочной
        // закупочная от неё же при любом сохранении, пока её не вписали. Правка поставщика — нет: цену отдаёт он сам, вписав
        // оценочную; оценочная машины у него — заявленная стоимость парковки, и черновик ушёл бы от него молча (`PartnerTest`).
        elseif (! $offer->floor_price && ! $offer->isDirty('floor_price') && $offer->value && Pricing::valued($offer) && ! $by?->isSupplier()) {
            $offer->floor_price = Pricing::floorFrom((int) $offer->value, Pricing::rulesFor($offer));
        }
        // Сменили вендора, а НДС не прислали (у модератора галки нет) — НДС цен от вендора. Присланный — письмом или
        // галкой админа — не перетирается, даже если совпадает с прежним.
        // НДС поставщика по вендору при смене вендора ставит `Offer::saving` (20.11.2026, грузовым — своя ставка); вписанный
        // человеком, письмом или документом не трогается.
        // Новая закупочная, а подтвердившие уже есть (28.10.2026, владелец: «у тех, кто подтвердил, и в сделке — оставить
        // прежнюю или обновить»): откуда бы ни пришла — руками, из текста, с Мигторга, — сразу не пишется, а встаёт
        // переоценкой на решение админа (`Reprice`, шторка «Переоценка»). Остальные поля правки сохраняются.
        // Оценочная, от которой закупочная посчиталась (Альфа), уходит в переоценку вместе с ней: иначе встала бы новая
        // оценочная при прежней закупочной.
        $reprice = $repriceValue = null;
        if (! $repricing && $offer->exists && $offer->isDirty('floor_price') && $offer->getOriginal('floor_price') && $offer->floor_price
            && Reprice::hasAffected($offer)) {
            $reprice = (int) $offer->floor_price;
            $offer->floor_price = $offer->getOriginal('floor_price');
            if ($offer->isDirty('value')) {
                $repriceValue = $offer->value !== null ? (int) $offer->value : null;
                $offer->value = $offer->getOriginal('value');
            }
        }
        if ($offer->isDirty('value')) {
            $offer->value_at = $offer->value === null ? null : ($asOf ?? now());
        }
        // Новая закупочная у предложения с идущей сделкой — только закупочная поставщика (`UpdateDealCost`): цена
        // менеджера в сделке закреплена с его подтверждения (15.10.2026), сменить её — «Обновить» в переоценке.
        $deal = $offer->isDirty('floor_price') && $offer->floor_price ? $offer->costDeal() : null;
        // Срок обязывающего — только у Совкомбанка (`Binding::applies`): у другого вендора не встаёт и стирается.
        if ($offer->binding_until && ! Binding::applies($offer)) {
            $offer->binding_until = null;
        }
        // Срок обязывающего пуст, а встал вендор или окончание торгов — от «Срока предложения, дней» вендора (`Binding::fromVendor`).
        if (! $offer->binding_until && ! array_key_exists('binding_until', $data) && $offer->isDirty(['vendor_id', 'insurer_deadline_at'])
            && ($at = Binding::fromVendor($offer))) {
            $offer->binding_until = $at;
        }
        // Срок обязывающего предложения (19.10.2026, владелец: «приём подтверждений не должен быть после него»): приём
        // позже — ошибка поля; срок сдвинули раньше идущего приёма — приём встаёт на срок (`Binding`).
        if ($offer->isDirty('bids_close_at') && ($error = Binding::closeError($offer, $offer->bids_close_at))) {
            throw ValidationException::withMessages(['bids_close_at' => $error]);
        }
        $oldBinding = $offer->getOriginal('binding_until');
        if ($offer->isDirty('binding_until') && $offer->bids_close_at?->isFuture()) {
            $offer->bids_close_at = Binding::clampClose($offer, $offer->bids_close_at);
        }
        // Эксклюзив за оценку идёт — правка «Показа» его не снимает (`Exclusive`), пока его не сняли переключателем в той же
        // шторке (20.11.2026, Андрей трижды ставил «Всем» по 2611164131, а оставался только Роман): тогда волны — как выбрали,
        // не трогали — как у вендора (то же, что «Открыть всем сейчас…»).
        $waived = false;
        // Черновик с положенным за оценку (`Exclusive::due`, 23.11.2026): сняли переключателем шторки — не встанет при выходе.
        if ($waive && $by && in_array($offer->state, [OfferState::Draft, OfferState::Gallery], true) && Exclusive::due($offer)->isNotEmpty()) {
            // Зрителей у черновика нет — пересчёт и уведомления не нужны (`$waived` — только у открытого).
            Exclusive::waive($offer, $by);
        }
        if ($offer->state === OfferState::Open && ($running = Exclusive::running($offer))->isNotEmpty()) {
            if ($waive && $by) {
                Exclusive::waive($offer, $by);
                $waived = true;
                $offer->first_look_until = null;
                $offer->first_look_user_id = null;
                if (! array_key_exists('audience_rules', $data) || ! $offer->isDirty('audience_rules')) {
                    $offer->audience_rules = null;
                }
            } elseif ($offer->isDirty('audience_rules')) {
                // Лента получает правила без строк оценщика (`Exclusive::strip`, волна эксклюзива своя) и шлёт их обратно и
                // нетронутыми: те же — правила не трогаем, иначе — вмешиваем эксклюзив заново.
                $was = (array) ($offer->getOriginal('audience_rules') ?? []);
                $same = AudienceRules::normalize((array) ($offer->audience_rules ?? [])) === AudienceRules::normalize(Exclusive::strip($was, $running));
                $offer->audience_rules = $same ? $offer->getOriginal('audience_rules') : Exclusive::rules(AudienceRules::of($offer), $running, $offer);
            }
        }
        // «Уценка» (28.12.2026, `Markdown`): цену снизили — метка по ответу человека, систему спросить некого — ставится; подняли — снимается.
        if (($markdown = Markdown::follow($offer, $by)) !== null) {
            $log['markdown'] = $markdown;
        }
        // Правка пишет и предложение, и его машину (`Cars\Car`): история и «что поменялось» — по обеим.
        $askingWas = (int) $offer->getOriginal('asking_price');
        $diff = Changes::ofLane($offer);
        $changed = [...array_keys($offer->getDirty()), ...$offer->carDirty()];
        // Кто вписал поля машины (`Car::stamp`): стёртое человеком источник не заполняет снова.
        $offer->relationLoaded('car') && $offer->getRelation('car')?->stamp($by, $log);
        $offer->save();
        // Человек поменял поле, о котором говорят источники, — его выбор гасит спор (`Pick::settle`).
        if ($by && $changed) {
            app(Pick::class)->settle($offer, $changed, $by);
        }
        if ($waived || array_intersect(['audience_rules', 'vendor_id'], $changed)) {
            app(SyncViewers::class)($offer);
            app(NotifyViewers::class)($offer, live: true);
        }
        // Цена продажи стала ниже закупочной у машины в продаже (20.12.2026, «железное правило»): закупочную подняли (оценочная из
        // письма, парковка, руками) — с витрины снять и спросить новую цену (`AskNewPrice`). После коммита: правка могла идти
        // внутри переоценки или выставления, их запись — первой.
        if ($offer->state === OfferState::Open && ! $offer->new_price_at && array_intersect(['floor_price', 'asking_price'], $changed)
            && \App\Offers\Margin::below($offer->asking_price, $offer->floor_price)) {
            $id = $offer->id;
            DB::afterCommit(fn () => app(AskNewPrice::class)(Offer::findOrFail($id), $by, AskNewPrice::FLOOR));
        }
        // Вендора поставили руками письму, отправителя которого разбор не знал, — запомнить его адрес у вендора.
        if (in_array('vendor_id', $changed, true) && $offer->vendor_id) {
            app(LearnSenders::class)($offer);
        }
        // Контакт владельца поправил человек, ведущий сделки, — менеджеру, что забирает сам и уже видел контакт, новое (25.11.2026).
        if (! $contactShown && $by?->canEditDeals() && array_intersect(ResendContact::FIELDS, $changed)) {
            app(ResendContact::class)($offer, $by);
        }
        if ($changed) {
            // Было → стало (`Changes`): ключ номера убытка — производная колонка, в истории это тот же «номер убытка».
            $offer->log(OfferEventType::Updated, $by, $diff + $log);
            if ($deal) {
                ($this->dealCost)($deal->setRelation('offer', $offer), (int) $offer->floor_price, $by);
            }
        }
        if ($reprice) {
            DetectReprice::open($offer, $reprice, in_array($log['source'] ?? null, Reprice::SOURCES, true) ? $log['source'] : 'manual', null, $by, $repriceValue);
        }
        // Правка поставщика (partner.xcar.ru): ветки писем и лот по новому VIN не тянутся у него на глазах — их подтянет
        // `Partner\Handover`, когда предложение уйдёт от него.
        if (! $by?->isSupplier()) {
            self::identityChanged($offer, $changed);
        }
        // Гараж запретили — ждущие «В гараж» отклоняются (решение владельца 03.10.2026), принять их уже нельзя.
        if (in_array('garage_allowed', $changed, true) && ! $offer->garage_allowed) {
            // «Себе» в гараж («Взяли под себя») от галки не зависит (08.12.2026).
            $offer->bids()->ofManagers()->where('state', BidState::Active)->where('kind', BidKind::Garage)->get()->each(fn (Bid $bid) => app(DeclineBid::class)($bid, $by));
        }
        if (in_array('share_locked', $changed, true)) {
            StampPhotos::dispatch($offer->carRecord());
        }
        // ПТС и СТС вписали — договор, что ждал документы ТС, собрался: номер, дата, менеджеру «ДКП готов».
        if (array_intersect(['plate', 'pts', 'sts', 'body_no', 'chassis_no'], $changed) && ($contract = $offer->deal()->first()?->contract)) {
            app(SettleContract::class)($contract->fresh(['seller', 'buyer.party', 'deal.offer', 'deal.buyer']));
        }
        // Цена продажи поставлена (своя админа, «Взять», «Из текста») — оценка менеджеров больше не нужна.
        if (in_array('asking_price', $changed, true) && $offer->asking_price) {
            app(CloseEstimates::class)($offer, $by);
        }
        // Цену продажи открытого снизили — менеджерам, кому машина открыта, «Цена снижена» (30.11.2026, владелец).
        if (in_array('asking_price', $changed, true) && $askingWas && (int) $offer->asking_price < $askingWas) {
            DB::afterCommit(fn () => app(NotifyPriceDrop::class)($offer, $askingWas));
        }
        // «С НДС» у машины в сделке — схема за ним сама: с НДС через Р.О.С. (17.11.2026, `SchemeFollowsVat`).
        // НДС поставщика ставкой (20.11.2026) — галка за ней ставится в `Offer::saving`, уже после списка изменений: смотрим и её.
        if (array_intersect(['prices_include_vat', 'supplier_vat'], $changed)) {
            app(SchemeFollowsVat::class)($offer, $by);
            // Счёт за ТС идущей сделки ПРАЙМ — за ставкой, какой бы дверью её ни сменили (21.12.2026, `SupplierVat::followInvoice`).
            \App\Offers\SupplierVat::followInvoice($offer->fresh(), $by);
        }
        if (in_array('insurer_deadline_at', $changed, true)) {
            // Срок от страховой могли вписать после того, как оффер встал на этап.
            Position::where('offer_id', $offer->id)->whereHas('stage', fn ($s) => $s->where('deadline_source', DeadlineSource::InsurerDeadline))
                ->update(['deadline_at' => $offer->insurer_deadline_at?->copy()->endOfDay(), 'reminded_at' => null, 'overdue_at' => null]);
        }
        if (in_array('bids_close_at', $changed, true)) {
            $offer = self::bidsCloseChanged($offer, $by);
        }
        // Срок обязывающего сдвинули — шаг идущей сделки, что ждал его, получает новый (`Binding::stageDeadline`): свой срок
        // шага, если он был раньше прежнего срока обязывающего, остаётся.
        if (in_array('binding_until', $changed, true) && ($deal = $offer->deal()->first())
            && ($pos = Position::where('offer_id', $offer->id)->where('track', Track::Sale)->with('stage')->first())) {
            $own = $pos->deadline_at && ! ($oldBinding && $pos->deadline_at->eq($oldBinding)) ? $pos->deadline_at
                : ($pos->waits_for ? null : $pos->stage?->deadlineFor($offer, $pos->entered_at));
            $new = Binding::stageDeadline($offer, $deal, $pos->waitsFor(), $own, $pos->stage);
            if ($new?->toDateTimeString() !== $pos->deadline_at?->toDateTimeString()) {
                $pos->update(['deadline_at' => $new, 'reminded_at' => null, 'overdue_at' => null]);
            }
        }
        if ($offer->vendor_id) {
            $offer = ($this->startRoute)($offer->load('vendor.workflows'), $by);
        }
        // Вендор, чьи машины вывозим все (Совкомбанк, 17.10.2026): встал вендор — встаёт и задача на вывоз в логистике.
        // Один раз на машину: отменённый вывоз сам не возвращается. Машина из «Таблицы Кати» — сделка вне системы, её вывоз
        // заводят руками («Вывезти» в CRM), а не сам (18.10.2026: 93 такие висели «Без исполнителя»).
        if (in_array('vendor_id', $changed, true) && $offer->vendor?->pickup_on_arrival && $offer->car_id && ! OpenPickup::blocker($offer)
            && ! LegacyClaim::listed($offer)
            && ! Transport::where('car_id', $offer->car_id)->where('origin', 'sale')->exists()) {
            app(OpenPickup::class)($offer, $by);
        }

        return $offer;
    }

    /**
     * Срок приёма поменяли у открытого (17.10.2026, начальник: продлили показ — а машина висит в «Приём закрыт», надо
     * обновлять страницу и жать «Возобновить приём»). Этап «Приём подтверждений» берёт новый срок часами; приём уже
     * закрылся и маршрут ушёл в «Выбор подтверждения» — продление само проходит его выход обратно в приём. Зовёт и
     * `offers:endless-term` (срок записан мимо этой двери).
     */
    public static function bidsCloseChanged(Offer $offer, ?User $by): Offer
    {
        $position = $offer->state === OfferState::Open ? $offer->position(Track::Sale)?->load('stage.exits.to') : null;
        if (! $position?->stage) {
            return $offer;
        }
        if ($position->stage->deadline_source === DeadlineSource::BidsClose) {
            $position->update(['deadline_at' => $offer->bids_close_at, 'reminded_at' => null, 'overdue_at' => null]);

            return $offer;
        }
        $back = $offer->bidsOpen() ? $position->stage->exitsFor(Actor::Staff)->first(fn (Outcome $e) => $e->to?->deadline_source === DeadlineSource::BidsClose) : null;

        return $back ? app(TakeExit::class)($offer, $back, Actor::Staff, $by) : $offer;
    }

    /**
     * Номер убытка или VIN машины поменяли — из CRM или с парковки (`UpdateVehicle`: поле у машины одно): письма о той же
     * ТС, что уже пришли и ни к чему не привязаны, едут к продаже; номер нашёлся среди лотов Мигторга — поля и фото оттуда
     * сразу, не дожидаясь синхронизации.
     */
    public static function identityChanged(Offer $offer, array $changed): void
    {
        if (array_intersect(['claim_ref', 'vin'], $changed)) {
            app(LinkThread::class)->forOffer($offer);
        }
        if (in_array('claim_ref', $changed, true)) {
            // Лоты прежнего номера больше не этого предложения — свободны для своего.
            DB::table('migtorg_lots')->where('offer_id', $offer->id)->where(fn ($q) => $q->whereNull('claim_ref_key')->orWhere('claim_ref_key', '!=', (string) $offer->claim_ref_key))->update(['offer_id' => null]);
            ImportMigtorgLot::auto($offer);
            // Новый номер уже на Мигторге, и лот появился позже оценочной — она неактуальна (`Valuations`).
            Valuations::drop($offer->refresh());
        }
    }
}
