<?php

namespace App\Offers\Actions;

use App\Billing\FeeGate;
use App\Garage\Actions\CloseGarageDeal;
use App\Garage\Car as GarageCar;
use App\Logistics\Actions\Cancel;
use App\Logistics\Transport;
use App\Mail\Actions\ReadSettled;
use App\Offers\AudienceRules;
use App\Offers\BidState;
use App\Offers\Binding;
use App\Offers\Deal;
use App\Offers\Estimate;
use App\Offers\Events\OfferPublished;
use App\Offers\Events\OfferStateChanged;
use App\Offers\Exclusive;
use App\Offers\Margin;
use App\Offers\Offer;
use App\Offers\OfferEventType;
use App\Offers\OfferNumber;
use App\Offers\OfferState;
use App\Offers\SaleTerm;
use App\Users\User;
use App\Workflow\Actions\EnterStage;
use App\Workflow\Requirement;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Единственная дверь для смены состояния оффера: проверка перехода, метки
 * времени, сделка, лента, событие. Если оффер идёт по маршруту и с текущего
 * этапа есть наш исход на этап с таким состоянием — маршрут догоняет кнопку.
 * `at` — публикация слотом (часы, `PublishDueSlots`): выход и срок приёма считаются от слота, а не от минуты тика.
 * `batch` — «сейчас» пачкой из «Оцененных»: уведомление, как у слота, — одно на человека тиком часов.
 * `refused` — менеджер отказался от сделки (19.11.2026, начальник; `EnterStage` по выходу `isRetreat`, «Отказываюсь» от новой
 * цены): есть другие живые подтверждения — приём закрыт сразу, без «Новое предложение», машина ждёт админа во вкладке «Менеджер
 * отказался» (`refused_at`); нет — всем сразу: у Т-Страхования (`vendors.refusal_not_actual`) на 24 часа и авто-снятие
 * (`lapse_since`, `LapseRefused`), у остальных (06.12.2026) — обычной продажей на срок поставщика (`SaleTerm`). `hold` — «Отказ от
 * сделки…» админом (`RefuseDeal`, 03.12.2026): приём закрыт сразу и без подтверждений, машина ждёт решения во вкладке.
 */
final class ChangeOfferState
{
    public function __invoke(Offer $offer, OfferState $next, ?User $by, bool $followRoute = true, ?Carbon $at = null, bool $batch = false, bool $auction = false, bool $refused = false, bool $hold = false): Offer
    {
        return DB::transaction(function () use ($offer, $next, $by, $followRoute, $at, $batch, $auction, $refused, $hold) {
            $offer = Offer::whereKey($offer->id)->lockForUpdate()->firstOrFail();
            // Слот могли убрать или перенести в последнюю секунду — тогда часы опоздали, публиковать нечего.
            if ($at && ! $offer->slot_at?->equalTo($at)) {
                return $offer;
            }
            $from = $offer->state;
            // Гаражная кончается гаражом — и когда его просят сразу (`Give` без маршрута).
            $closing = $next === OfferState::Delivered || ($next === OfferState::Garage && $from === OfferState::Sold);
            // Гаражная сделка кончается не выдачей покупателю, а гаражом: конец маршрута («Сделка закрыта») ставит
            // машину менеджеру в гараж. Одна дверь — здесь, маршруты и их конечные этапы о гараже не знают.
            if ($next === OfferState::Delivered && $offer->deal()->first()?->isGarage()) {
                $next = OfferState::Garage;
            }

            if ($from === $next) {
                return $offer;
            }
            // Мимо маршрута (руками, без маршрута) сделку с неоплаченным подбором не закрыть (25.12.2026, `Billing\FeeGate`); по
            // маршруту её раньше ставит на «Оплату подбора» `EnterStage`.
            if ($closing && ! $auction && FeeGate::holds($offer->deal()->first())) {
                throw ValidationException::withMessages(['state' => 'Подбор не оплачен, сделку закрыть нельзя']);
            }
            $refused = $refused && $from === OfferState::Sold && $next === OfferState::Open;
            // Отказ менеджера, а цена продажи ниже закупочной (20.12.2026, VW Tayron 0760/046/16831/26: закупочную подняли переоценкой,
            // менеджер отказался, и машина ушла всем по прежней цене) — на витрину не выходит, шаг «Новая цена продажи» (`AskNewPrice`).
            $newPrice = $refused && Margin::below($offer->asking_price, $offer->floor_price);
            $hold = $hold || $newPrice;
            $publish = true;
            // Продана на аукционе (`SellAtAuction`): черновик, галерея или продажа закрываются сразу, сделкой без менеджера;
            // отмена (`UndoAuctionSale`) — обратно в черновик. Руками «Выдан» так не поставить: нужна идущая сделка аукциона.
            $auction = $auction && (($next === OfferState::Delivered && in_array($from, [OfferState::Draft, OfferState::Gallery, OfferState::Open], true)
                && $offer->deal()->first()?->isAuction()) || ($from === OfferState::Delivered && $next === OfferState::Draft
                && Deal::where('offer_id', $offer->id)->whereNotNull('auction_at')->cancelled()->exists()
                && ! Deal::where('offer_id', $offer->id)->done()->whereNull('auction_at')->exists()));
            if (! $auction && ! $from->allows($next)) {
                throw ValidationException::withMessages(['state' => "Из «{$from->label()}» нельзя в «{$next->label()}»"]);
            }
            // Машину из гаража уводит только «Отдали по ошибке»: иначе строка гаража с расходами осталась бы без хозяина.
            if ($from === OfferState::Garage && GarageCar::where('offer_id', $offer->id)->exists()) {
                throw ValidationException::withMessages(['state' => 'ТС в гараже: сначала «Отдали по ошибке»']);
            }
            // Эксклюзив за оценку (`Exclusive`, 09.11.2026): оценщику — сразу, остальным — после него, как бы ни вписали цену.
            $exclusive = $next === OfferState::Open && in_array($from, [OfferState::Draft, OfferState::Gallery], true) ? Exclusive::due($offer) : collect();
            if ($next === OfferState::Gallery) {
                Exclusive::guard($offer);
            }
            if ($next === OfferState::Open) {
                // Отказ от сделки «Решу позже» (`hold`) на витрину не выходит — цена и фото понадобятся «Вернуть в продажу» (`ResaleRefused`).
                if (! ($refused && $hold)) {
                    self::assertReady($offer);
                }
                // Номер — до даты выхода: `issue` выдаёт его только тому, кто ещё не выходил наружу.
                OfferNumber::issue($offer);
                if ($at) {
                    // Слотом — ровно в 16:00: от этого времени считаются волны показа и срок приёма.
                    $offer->published_at = $at;
                    // «Приём до» вписали перед выставлением («Показ», 19.10.2026) — он и остаётся, если позже выхода; иначе 3 дня с выхода
                    // (`SaleTerm::publishAt`, 21.12.2026: выставление — как обещает «Показ», без срока поставщика).
                    if (! $offer->bids_close_at || $offer->bids_close_at->lte($at)) {
                        $offer->bids_close_at = SaleTerm::publishAt($offer, $at);
                    }
                } elseif ($refused) {
                    $offer->refused_at = now();
                    if ($hold || $offer->bids()->where('state', BidState::Active)->exists()) {
                        // Есть кому отдать или админ оформил отказ сам («Решу позже», `RefuseDeal`) — решает админ (вкладка «Менеджер отказался»): с витрины уходит, никого не зовём.
                        $offer->bids_close_at = now();
                        $offer->lapse_since = null;
                        $publish = false;
                    } else {
                        // Отдать некому — в продаже всем сразу. Т-Страхованию (`refusal_not_actual`) — сутки, никто не подтвердил — в
                        // архив и «не актуально» (`LapseRefused`); остальным (06.12.2026, владелец: «альфе нет, в продажу на
                        // максимальный срок») — без письма, срок поставщика, не меньше недели, на нашей стоянке — 2 недели.
                        $lapses = SaleTerm::refusalLapses($offer);
                        $offer->published_at = now();
                        $offer->audience_rules = AudienceRules::everyone();
                        $offer->bids_close_at = $lapses ? Binding::clampClose($offer, now()->addDay())
                            : SaleTerm::closeAt($offer, now(), max(SaleTerm::REFUSAL_DAYS, (int) $offer->vendor?->sale_days));
                        $offer->lapse_since = $lapses ? now() : null;
                        // Без авто-снятия — обычная продажа, не вкладка «Менеджер отказался» (она — `refused_at` без `lapse_since`).
                        $offer->refused_at = $lapses ? $offer->refused_at : null;
                    }
                } else {
                    // Волны показа — от этого выхода из черновика (13.10.2026): «остальным через 5 дней» считаются заново, а
                    // не от первой публикации, когда всё давно «наступило»; из гаража («Вернуть в продажу») — так же. Из
                    // сделки (сорвалась) — прежние: кому было открыто, тому открыто и сейчас.
                    $offer->published_at = in_array($from, [OfferState::Draft, OfferState::Garage], true) ? now() : ($offer->published_at ?? now());
                    if (! $offer->bids_close_at || $offer->bids_close_at->isPast()) {
                        // Срок приёма по умолчанию — через 3 дня в 17:00 (владелец 04.10.2026), у поставщика — свой (`SaleTerm`).
                        $offer->bids_close_at = SaleTerm::closeAt($offer, now());
                    }
                }
            }
            // «Вышло слотом» — только у публикации слотом; любой другой переход слот снимает, иначе возврат в продажу
            // (менеджер отказался) молча пропустил бы рассылку, а снятый в черновик вышел бы сам.
            if (! $at) {
                $offer->slot_at = null;
                $offer->slot_by = null;
            }
            if ($next === OfferState::Gallery) {
                self::readyForGallery($offer);
                OfferNumber::issue($offer);
                $offer->published_at ??= now();
            }

            // «На аукцион»: ушло из продажи — план снят (`SendToAuction`); черновик ушёл дальше — и с аукциона тоже.
            if ($from === OfferState::Open && $next !== OfferState::Open) {
                $offer->auction_planned_at = null;
                // «Срочно» — на этот выход в продажу (13.10.2026): вернулось потом — волны снова свои, а не всем сразу.
                $offer->urgent_at = null;
                $offer->urgent_by = null;
                // Ушло из продажи — с этой минуты оно в архиве менеджеров, кому было открыто (`Offer::scopeArchivedFor`).
                $offer->sale_ended_at = $at ?? now();
            }
            if ($next === OfferState::Open) {
                $offer->sale_ended_at = null;
            }
            if ($from === OfferState::Draft && $next !== OfferState::Draft) {
                $offer->auction_at = null;
                // «Предложено из заявок на приём»: опубликовали или убрали, не нажав «Принять», — решение принято, плашка
                // не вернётся, когда черновик снова снимут с продажи.
                $offer->proposed_at = null;
            }
            // Отказ менеджера и авто-снятие — до следующей смены состояния: машину отдали, сняли, вернули в черновики.
            if (! $refused) {
                $offer->refused_at = null;
                $offer->lapse_since = null;
            }
            // Шаг «Новая цена продажи» (`AskNewPrice`) — до любой смены состояния: продали, сняли, в архив.
            $offer->new_price_at = null;
            // В архив из «Без подтверждений» — помним, когда кончился приём: письмо поставщика вернёт машину (`ReviveClosed`, 27.12.2026).
            // Любой другой ход метку снимает.
            $offer->unsold_closed_at = $next === OfferState::Archived && ReturnToSale::unsold($offer) ? $offer->intake_closed_at : null;
            // Метка «приём закрыт» в «Оцененных» (`ReturnClosedToRated`) — до следующей публикации.
            if ($next !== OfferState::Draft) {
                $offer->intake_closed_at = null;
            }
            $offer->state = $next;
            // Черновик ушёл дальше (в продажу, сделку, гараж) — окно галереи закрывается сейчас, как «Убрать из
            // галереи» (`ShowInGallery::hide`): из галереи ушло, интерес остался — в «Откликах» CRM и рядом с
            // подтверждениями. Начало окна хранится — по нему «Отклики» находят побывавшие в галерее.
            $galleryClosed = $from === OfferState::Draft && $next !== OfferState::Draft && $offer->gallery_until?->isFuture();
            if ($galleryClosed) {
                $offer->gallery_until = now();
            }
            if ($exclusive->isNotEmpty()) {
                // Из галереи выход сохранял бы прежнюю дату — эксклюзив считается от этого выхода.
                $at || $offer->published_at = now();
                $offer->audience_rules = Exclusive::rules(AudienceRules::of($offer), $exclusive, $offer);
            }
            $offer->save();
            if ($exclusive->isNotEmpty()) {
                // Идущий (снялись и вышли снова) — до прежнего конца, новый — от этого выхода.
                $exclusive->whereNull('exclusive_until')->each(fn (Estimate $e) => $e->update(['exclusive_until' => Exclusive::until($offer, $e)]));
                $offer->log(OfferEventType::Note, $by, ['text' => Exclusive::words($exclusive)]);
            }
            // Ушли из сделки куда угодно (продажа, черновик, архив) — публикация для других менеджеров (`PublishDeal`)
            // стирается: дальше работают обычные волны. «Отдать» другому сделку не трогает — состояние то же.
            if ($from === OfferState::Sold && $next !== OfferState::Sold) {
                PublishDeal::clear($offer);
            }
            // Кто видит — до событий: уведомление о публикации берёт наступившие волны.
            app(SyncViewers::class)($offer);
            // В продажу — кому и до когда, словами «Кому показывать» (07.11.2026): в истории видно, кому было открыто.
            $offer->log(OfferEventType::StateChanged, $by, ['from' => $from->value, 'to' => $next->value] + ($auction ? ['auction' => true] : [])
                + ($next === OfferState::Open ? ['audience' => AudienceRules::summary(AudienceRules::of($offer)), 'until' => $offer->bids_close_at?->toDateTimeString()] : []));
            if ($galleryClosed) {
                $offer->log(OfferEventType::Gallery, $by);
            }
            // Черновик ушёл дальше — просьбы оценить его снимаются (11.10.2026).
            if ($from === OfferState::Draft && $next !== OfferState::Draft) {
                app(CloseEstimates::class)($offer, $by);
            }
            $this->settleDeal($offer, $next, $by, $refused);
            // Машина ушла в архив или отменена — вывозить нечего (13.11.2026, владелец: Geely Monjaro 934000/2025 «снята с продажи»
            // висела в логистике «Без исполнителя»; так — 3 задачи Совкомбанка, чей вывоз заводится с письмом). Ещё не
            // забранную задачу система отменяет; уже забранную везут дальше.
            if (in_array($next, [OfferState::Archived, OfferState::Cancelled], true)
                && ($open = Transport::openFor($offer)) && ! $open->taken()) {
                app(Cancel::class)($open, $by, 'Предложение '.mb_strtolower($next->label()).': вывоз не нужен', system: true);
            }

            OfferStateChanged::dispatch($offer, $by);
            // Ушла дальше продажи — письма её веток до этого момента прочитаны (`ReadSettled`).
            app(ReadSettled::class)->afterState($offer, $from, $next);
            if ($next === OfferState::Open && $publish) {
                OfferPublished::dispatch($offer, $by, $at !== null || $batch);
            }

            if ($newPrice) {
                // После коммита: вошедший сюда `EnterStage` (выход «Отказываюсь») сначала допишет свой шаг, потом — шаг цены.
                $id = $offer->id;
                DB::afterCommit(fn () => app(AskNewPrice::class)(Offer::findOrFail($id), $by, AskNewPrice::REFUSED));
            }

            $stage = $offer->stage();
            if ($followRoute && ($exit = $stage?->exitInto($next, $offer->deal()->first()))) {
                // Сделку отменили (из «Продано» снова в продажу или черновик) — откат шага её не вернёт (`StepBack::undoable`, 21.12.2026);
                // уход в гараж и закрытие сделки — обычные шаги.
                $cancelled = $from === OfferState::Sold && in_array($next, [OfferState::Open, OfferState::Draft], true);
                $offer = app(EnterStage::class)($offer, $exit->to, $by, $cancelled ? ['undo' => false] : [], $exit);
            } elseif ($followRoute && $stage && in_array($from, [OfferState::Sold, OfferState::Archived], true) && in_array($next, [OfferState::Open, OfferState::Draft], true)) {
                // Сделку отменили руками: у этапа сделки выхода в продажу или черновик нет — маршрут встаёт на первый этап
                // этого состояния (черновику — на начало), иначе он висел бы на шаге отменённой сделки. Так же из «Архива»
                // (21.12.2026: Skoda 2610142049 вернули из архива и выставили, а маршрут остался на «Подтверждений не поступило» —
                // у тупика архива выходов нет, приём шёл без шага и срока).
                $stages = $stage->workflow->stages()->with(['exits', 'block'])->get();
                $to = $stages->first(fn ($s) => $s->offer_state === $next) ?? ($next === OfferState::Draft ? $stages->first() : null);
                if ($to && $to->id !== $stage->id) {
                    $offer = app(EnterStage::class)($offer, $to, $by, ['undo' => false]);
                }
            }

            return $offer;
        });
    }

    /** В галерее без цены, но с чем показать: марка, модель, фото. */
    public static function readyForGallery(Offer $offer): void
    {
        $missing = array_keys(array_filter([
            // «Марки нет» (12.11.2026): прицеп или кузов без шильдика — ни марки, ни модели не ждём.
            'марка' => ! $offer->brand_id && ! $offer->no_brand,
            'модель' => ! $offer->model_id && ! $offer->no_brand,
            'фотографии' => $offer->visiblePhotos()->isEmpty(),
        ]));
        if ($missing) {
            throw ValidationException::withMessages(['state' => 'Для галереи не хватает: '.implode(', ', $missing)]);
        }
    }

    /** Готово ли к продаже: марка, цена продажи, фото. Зовёт и постановка в слот — чтобы не выяснять это в 16:00. */
    public static function assertReady(Offer $offer): void
    {
        if (Margin::below($offer->asking_price, $offer->floor_price)) {
            throw ValidationException::withMessages(['state' => Margin::belowText((int) $offer->asking_price, (int) $offer->floor_price).': выставить нельзя']);
        }
        if ($missing = self::missing($offer)) {
            throw ValidationException::withMessages(['state' => 'Чтобы выставить в продажу, не хватает: '.implode(', ', $missing)]);
        }
    }

    /**
     * Чего не хватает для публикации — и для ошибки, и для строки «Оцененных» («нет фото» вместо галочки).
     *
     * @return list<string>
     */
    public static function missing(Offer $offer): array
    {
        return array_keys(array_filter([
            // «Марки нет» (12.11.2026): прицеп или кузов без шильдика — марку не ждём.
            'марка' => ! $offer->brand_id && ! $offer->no_brand,
            // Закупочной нет — продавать не от чего (15.11.2026: оценочная с парковки снята, Альфа ещё не прислала новую).
            'закупочная' => ! $offer->floor_price,
            'цена продажи' => ! $offer->asking_price,
            // Ниже закупочной — никогда (20.12.2026, `Margin::below`).
            self::BELOW => Margin::below($offer->asking_price, $offer->floor_price),
            'фотографии' => $offer->visiblePhotos()->isEmpty(),
        ]));
    }

    /** Причина не выставлять: цена продажи ниже закупочной (`missing`). */
    public const BELOW = 'цена ниже закупочной';

    /**
     * Сделка живёт, пока оффер в сделке: выдан (гаражная — в гараже) — завершена, всё остальное — сорвалась. Резерв (остальные живые
     * подтверждения) ждёт до выдачи или архива и закрывается тихо, без уведомлений: снятие с продажи и черновик
     * его не трогают — к подтвердившим возвращаются, если выбранный передумал.
     */
    private function settleDeal(Offer $offer, OfferState $next, ?User $by = null, bool $refused = false): void
    {
        // Параллельные сделки (07.11.2026) живут, пока машина в сделке или снова в приёме: главную отменили — любую из них
        // можно взять в работу (`TakeParallel`). Ушла дальше (выдана, в гараже, в черновики, архив, отказ) — закрываются.
        if (! in_array($next, [OfferState::Open, OfferState::Sold], true)) {
            // Причина `gone` — её и только её отказ поставщика перепишет в «Поставщик отказал» (`DeclineBySupplier::mark`).
            app(CloseParallels::class)($offer, $by, 'ТС ушло из сделки: '.mb_strtolower($next->label()), 'gone');
        }
        $deal = $offer->deal()->first();
        $garage = $next === OfferState::Garage && $deal?->isGarage();
        if ($garage || in_array($next, [OfferState::Delivered, OfferState::Archived], true)) {
            $offer->bids()->where('state', BidState::Active)->update(['state' => BidState::Declined, 'decided_at' => now(), 'decided_by' => $by?->id]);
        }
        if (! $deal || in_array($next, [OfferState::Sold], true)) {
            return;
        }
        if ($next === OfferState::Delivered || $garage) {
            $deal->finish(now());
            Requirement::closeAll(Requirement::where('deal_id', $deal->id), ['closed_by' => 'deal']);
            if ($garage) {
                app(CloseGarageDeal::class)($deal, $by);
            }
        } else {
            app(CancelDeal::class)($deal, $by, reason: $refused ? 'refused' : null);
        }
        $offer->unsetRelation('deal');
    }
}
