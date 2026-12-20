<?php

namespace App\Offers\Actions;

use App\Offers\AudienceRules;
use App\Offers\Binding;
use App\Offers\Events\OfferPublished;
use App\Offers\Margin;
use App\Offers\Offer;
use App\Offers\OfferEventType;
use App\Offers\OfferState;
use App\Offers\SaleTerm;
use App\Support\Ago;
use App\Support\Money;
use App\Users\User;
use App\Workflow\Actions\EnterStage;
use App\Workflow\Stage;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * «Новая цена…» на шаге «Новая цена продажи» (`AskNewPrice`, 20.12.2026): админ назначил цену продажи — не ниже закупочной — и машина
 * снова в продаже, как после выхода из черновика: приём на выбранный срок (иначе срок поставщика, `SaleTerm`), волны показа заново от
 * этой минуты, «Новое предложение» тем, чья волна наступила. Маршрут — выходом «Новая цена назначена» в приём.
 */
final class SetNewPrice
{
    public function __construct(private UpdateOffer $update, private SyncViewers $viewers, private EnterStage $enter) {}

    public function __invoke(Offer $offer, User $by, int $price, ?CarbonInterface $closeAt = null, ?array $audience = null): Offer
    {
        $offer = DB::transaction(function () use ($offer, $by, $price, $closeAt, $audience) {
            $offer = Offer::whereKey($offer->id)->lockForUpdate()->firstOrFail();
            if ($offer->state !== OfferState::Open || ! $offer->new_price_at) {
                throw ValidationException::withMessages(['asking_price' => 'Новая цена продажи уже не нужна']);
            }
            if (Margin::below($price, (int) $offer->floor_price)) {
                throw ValidationException::withMessages(['asking_price' => Margin::belowText($price, (int) $offer->floor_price)]);
            }
            if ($closeAt && ($error = Binding::closeError($offer, $closeAt))) {
                throw ValidationException::withMessages(['bids_close_at' => $error]);
            }
            $was = (int) $offer->asking_price;
            $data = ['asking_price' => $price] + ($audience !== null ? ['audience_rules' => AudienceRules::own($audience, $offer->vendor)] : []);
            ($this->update)($offer, $data, $by, ['why' => 'Новая цена продажи']);
            $now = now();
            $offer->refresh()->forceFill([
                'new_price_at' => null, 'refused_at' => null, 'lapse_since' => null, 'published_at' => $now,
                'bids_close_at' => $closeAt?->isFuture() ? $closeAt : SaleTerm::closeAt($offer, $now, max(SaleTerm::REFUSAL_DAYS, (int) $offer->vendor?->sale_days)),
            ])->save();
            ($this->viewers)($offer);
            $stage = $offer->stage();
            $exit = $stage?->name === Stage::NEW_PRICE ? $stage->exits()->with('to')->get()->first(fn ($x) => $x->to?->offer_state === OfferState::Open) : null;
            if ($exit) {
                $offer = ($this->enter)($offer, $exit->to, $by, ['undo' => false], $exit);
            }
            $offer->log(OfferEventType::Note, $by, ['text' => 'Новая цена продажи '.Money::plain($was, sign: false).' → '.Money::plain($price)
                .', '.($offer->bids_close_at ? 'в продаже до '.Ago::at($offer->bids_close_at, true, words: false) : 'в продаже без срока')]);

            return $offer;
        });
        OfferPublished::dispatch($offer, $by, false);

        return $offer;
    }
}
