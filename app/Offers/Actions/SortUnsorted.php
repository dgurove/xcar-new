<?php

namespace App\Offers\Actions;

use App\Offers\Offer;
use App\Offers\OfferEventType;
use App\Offers\OfferState;
use App\Users\User;
use Illuminate\Support\Facades\DB;

/**
 * «Неразобранное» разобрано (14.12.2026): любой сотрудник (задача на всех, `Tasks\Sources\Unsorted`) решает, что это. «Это
 * предложение» — метка снята, черновик встаёт в свою вкладку по ценам с этой минуты (`tab_at`). «В архив» — старая сделка вне
 * системы или не предложение вовсе: архивом, как в «Без подтверждений» (`ChangeOfferState`, метку снимает `Offer::saving`);
 * следующие письма о той же машине ложатся к нему, новой цепочкой в «Из писем» не встают (`OpenDraft`).
 */
final class SortUnsorted
{
    public function __construct(private ChangeOfferState $change) {}

    public function __invoke(Offer $offer, User $by, bool $archive): Offer
    {
        return DB::transaction(function () use ($offer, $by, $archive) {
            $offer = Offer::whereKey($offer->id)->lockForUpdate()->firstOrFail();
            if ($offer->state !== OfferState::Draft || ! $offer->unsorted_at) {
                return $offer;
            }
            if ($archive) {
                $offer->log(OfferEventType::Note, $by, ['text' => 'Письма разобрали, не предложение']);

                return ($this->change)($offer, OfferState::Archived, $by);
            }
            $offer->forceFill(['unsorted_at' => null, 'unsorted_why' => null, 'tab_at' => now()])->save();
            $offer->log(OfferEventType::Note, $by, ['text' => 'Письма разобрали, это предложение']);

            return $offer;
        });
    }
}
