<?php

namespace App\Offers\Actions;

use App\Offers\Offer;
use App\Offers\OfferEventType;
use App\Offers\OfferState;
use App\Users\User;
use App\Workflow\Actions\EnterStage;
use App\Workflow\Stage;
use Illuminate\Support\Facades\DB;

/**
 * Шаг «Новая цена продажи» (20.12.2026, владелец по VW Tayron 0760/046/16831/26: закупочную подняли переоценкой до 2 166 402,
 * менеджер ответил «Не беру по новой цене», и машина ушла всем по прежней цене продажи 1 990 000; «перед публикацией надо было
 * спросить у Андрея, какую новую цену продажи поставить», Андрей: «я ИЛИ назначаю новую цену продажи, ИЛИ пишу страховой отказ»).
 * Одна дверь входа: машина в продаже (`Open`) снимается с витрины целиком — приём закрыт, волн показа нет (`SyncViewers` при
 * `new_price_at`), анонсы, карточки бота и пост в группе WhatsApp убраны (`RetractOfferNotices`); маршрут — на этап
 * `Stage::NEW_PRICE`. Ждёт во вкладке «Отказ от сделки» (`refused_at`), задача «Новая цена продажи» — срочная (`Kind::NewPrice`).
 * Выход — плашкой окна: «Новая цена…» (`SetNewPrice`) или «Отказаться…» (`RefuseDeal::drop`, письмо «не актуально» по выбору).
 *
 * Зовут: отказ менеджера по новой закупочной (`AnswerReprice::decline`, всегда), любой другой отказ менеджера, если цена продажи ниже
 * закупочной (`ChangeOfferState` `refused`), и подъём закупочной выше цены продажи у машины в продаже (`UpdateOffer`).
 */
final class AskNewPrice
{
    /** Менеджер отказался по новой закупочной. */
    public const REPRICE = 'reprice';

    /** Менеджер отказался от сделки, а цена продажи ниже закупочной. */
    public const REFUSED = 'refused';

    /** Закупочная поднялась выше цены продажи у машины в продаже. */
    public const FLOOR = 'floor';

    private const WHY = [
        self::REPRICE => 'Менеджер отказался по новой закупочной',
        self::REFUSED => 'Менеджер отказался, цена продажи ниже закупочной',
        self::FLOOR => 'Закупочная выше цены продажи',
    ];

    /**
     * Пройденный подпункт шага в «Ходе сделки» (`Workflow\Substeps`): как пришли — событием, а не именем этапа; кто отказался — второй
     * строкой серым (`what`, без склонения). 20.12.2026, владелец по снимку дорожки: «Владислав Митрофанов отказался по новой цене»
     * одной фразой рядом с датой шло в четыре строки.
     */
    private const SAID = [
        self::REPRICE => 'Отказ по новой цене',
        self::REFUSED => 'Отказ от сделки',
        self::FLOOR => 'Закупочная выше цены продажи',
    ];

    public function __construct(private SyncViewers $viewers, private EnterStage $enter) {}

    /**
     * @param  ?string  $said  подпись подпункта, если не по `$why` («Цена 1 950 000 ₽ не принята» — админ отказал по названной цене)
     * @param  bool  $forManager  ответил сотрудник за менеджера — «за менеджера» у подпункта
     */
    public function __invoke(Offer $offer, ?User $by, string $why, ?string $said = null, bool $forManager = false): Offer
    {
        return DB::transaction(function () use ($offer, $by, $why, $said, $forManager) {
            $offer = Offer::whereKey($offer->id)->lockForUpdate()->firstOrFail();
            if ($offer->state !== OfferState::Open || $offer->new_price_at) {
                return $offer;
            }
            $offer->forceFill([
                'new_price_at' => now(),
                // Вкладка «Отказ от сделки» и «Отказаться…» (`RefuseDeal::dropError`) — по `refused_at` без авто-снятия.
                'refused_at' => $offer->refused_at ?? now(),
                'lapse_since' => null,
                'bids_close_at' => $offer->bids_close_at?->isFuture() || ! $offer->bids_close_at ? now() : $offer->bids_close_at,
                'auction_planned_at' => null,
            ])->save();
            ($this->viewers)($offer);
            if (($stage = self::stage($offer)) && $offer->stage()?->id !== $stage->id) {
                $offer = ($this->enter)($offer, $stage, $by, ['label' => $said ?? (self::SAID[$why] ?? self::SAID[self::FLOOR]), 'what' => self::who($offer, $why, $said), 'undo' => false]
                    + ($forManager ? ['for' => 'manager'] : []));
            }
            $offer->log(OfferEventType::Note, $by, ['text' => (self::WHY[$why] ?? self::WHY[self::FLOOR]).': машина снята с витрины до новой цены продажи']);

            return $offer;
        });
    }

    /** Кто отказался — второй строкой подпункта: менеджер отменённой отказом сделки (`RefuseDeal::lastRefused`); своя подпись или
     *  закупочная поднялась — без имени. */
    private static function who(Offer $offer, string $why, ?string $said): array
    {
        $name = $said === null && $why !== self::FLOOR ? RefuseDeal::lastRefused($offer)?->buyer?->name : null;

        return $name ? [$name] : [];
    }

    /** Этап «Новая цена продажи» маршрута продажи машины; маршрута или этапа нет — null (плашка и задача работают и без него). */
    public static function stage(Offer $offer): ?Stage
    {
        $workflowId = $offer->stage()?->workflow_id;

        return $workflowId ? Stage::where('workflow_id', $workflowId)->where('name', Stage::NEW_PRICE)->first() : null;
    }
}
