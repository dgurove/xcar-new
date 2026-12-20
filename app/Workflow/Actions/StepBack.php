<?php

namespace App\Workflow\Actions;

use App\Offers\Actions\AdvanceOnBuyerData;
use App\Offers\Actions\OwnGarage;
use App\Offers\Actions\SellToOutsideBuyer;
use App\Offers\Deal;
use App\Offers\Offer;
use App\Users\User;
use App\Workflow\Asks;
use App\Workflow\Path;
use App\Workflow\Position;
use App\Workflow\Stage;
use App\Workflow\Track;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * «Отменить шаг»: вернуть предложение ровно туда, откуда его увёл последний шаг по журналу пути, — нажали «Ответ
 * поставщика получен», а ответа не было. Цепочкой: откат сматывает журнал, и следующим отменяется предыдущий шаг.
 * Не отменяется: первый этап, конечный («Сделка закрыта»), и шаг, возврат с которого сменил бы состояние
 * предложения (назад в приём из проданного) — принятие подтверждения отменяют «Отдать» или отменой сделки.
 * Не отменяется и вход, у которого есть след помимо этапа (21.12.2026, владелец: «Отменить «Отказ по новой цене»» возвращал на
 * выбор, а машина оставалась скрытой, — «поищи ещё подобные нелогичности»): помеченный `undo: false` (`EnterStage`: «Новая цена
 * продажи», отказ менеджера и от сделки, отмена сделки, передача другому, смена покупателя, «Уже продана», покупатель поставщика,
 * отмена аукциона), «Новая цена продажи» с любой стороны (записи до метки), шаг сделки без живой сделки, тот же этап и шаг, который
 * тут же пройдёт сам (гараж «Себе», данные покупателя готовы) — откат был бы пустым кругом в «Истории».
 * Деньги откат не трогает: подтверждённую оплату отменяют на странице счёта.
 */
final class StepBack
{
    public function __construct(private EnterStage $enter) {}

    public function __invoke(Offer $offer, Track $track, User $by): Offer
    {
        return DB::transaction(function () use ($offer, $track, $by) {
            $offer = Offer::whereKey($offer->id)->lockForUpdate()->firstOrFail();
            $undo = self::undoable($offer, $track);
            if (! $undo) {
                throw ValidationException::withMessages(['stage' => 'Этот шаг не отменить']);
            }

            return ($this->enter)($offer, $undo['to'], $by, back: true);
        });
    }

    /**
     * Что отменит «Отменить шаг» сейчас: каким выходом пришли, когда, куда вернётся. Одно место на вид и действие.
     *
     * @return ?array{label: ?string, at: Carbon, to: Stage} label — выход, которым пришли; нет — переставили руками
     */
    public static function undoable(Offer $offer, Track $track): ?array
    {
        // На показ — уже загруженная позиция предложения (`Offer::position` помнит её на GET); в действии — из базы.
        $position = ! app()->runningInConsole() && request()->isMethodSafe() ? $offer->position($track)
            : Position::where('offer_id', $offer->id)->where('track', $track)->with('stage.exits')->first();
        $last = $position ? Path::journal($offer, $track)->last() : null;
        if (! $last || $position->stage->exits->isEmpty()) {
            return null;
        }
        $here = $last['stage_id'] ? $last['stage_id'] === $position->stage_id : $last['stage'] === $position->stage->name;
        if (! $here || (! $last['from_id'] && ! $last['from'])) {
            return null;
        }
        if (! ($last['undo'] ?? true) || $position->stage->name === Stage::NEW_PRICE) {
            return null;
        }
        $in = Stage::where('workflow_id', $position->stage->workflow_id);
        $to = $last['from_id'] ? $in->whereKey($last['from_id'])->first() : $in->where('name', $last['from'])->first();
        if (! $to || $to->id === $position->stage_id || $to->name === Stage::NEW_PRICE
            || ($to->offer_state && $to->offer_state !== $offer->state) || Stage::dealLocked($offer, $to)) {
            return null;
        }
        if ($track === Track::Sale) {
            $deal = $offer->deal;
            if (! $deal && $to->needsDeal()) {
                return null;
            }
            // Назад на «Запрос покупателя у поставщика» при сделке — снова «Указать покупателя», а он уже назван (`SellToOutsideBuyer`).
            if ($deal && SellToOutsideBuyer::isAskStage($to->loadMissing('exits'))) {
                return null;
            }
            if ($deal && self::passesItself($to, $deal->setRelation('offer', $offer))) {
                return null;
            }
        }

        return ['label' => $last['exit'], 'at' => $last['at'], 'to' => $to];
    }

    /** Шаг, который на входе проходит сам: гараж «Себе» (`OwnGarage`), данные покупателя уже готовы (`AdvanceOnBuyerData`). */
    private static function passesItself(Stage $to, Deal $deal): bool
    {
        return (OwnGarage::applies($deal) && OwnGarage::exitOf($to, $deal)?->to !== null)
            || ($to->asks === Asks::Buyer && AdvanceOnBuyerData::ready($deal));
    }
}
