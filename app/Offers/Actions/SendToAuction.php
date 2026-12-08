<?php

namespace App\Offers\Actions;

use App\Offers\BidState;
use App\Offers\Binding;
use App\Offers\Offer;
use App\Offers\OfferEventType;
use App\Offers\OfferState;
use App\Users\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * «На аукцион» (13.10.2026). «Отправить на аукцион» — опубликованное снимается с продажи и сразу встаёт во вкладку
 * «На аукцион» (черновик — просто встаёт туда); «По истечению срока на аукцион» — план: часы (`due`, шаг `offers:tick`)
 * отправят его, когда приём закончится без единого подтверждения, а будут подтверждения — план снимут. Пока план стоит,
 * у предложения в CRM метка «На аукцион». Снять — «Отменить отправку на аукцион» / «Вернуть в черновики» (`cancel`); «Вернуть в продажу…» — `ReturnToSale`.
 * Передали — поставщику со сроком обязывающего письмо «прошу передать на аукцион» (`TellSupplierAuction`, 27.11.2026); горящим
 * машина на аукционе больше не считается (`Binding::live`). С 01.12.2026 передача у вендора с шагом «Запрос покупателя у
 * поставщика» сразу заводит сделку без покупателя (`SellToOutsideBuyer::open`): она в «Сделках» и во вкладке «На аукцион».
 */
final class SendToAuction
{
    public function __construct(private ChangeOfferState $change) {}

    /** `letter` — письмо «прошу передать на аукцион» само (план, `due`); кнопка передаёт `false` и открывает редактор (08.12.2026). */
    public function now(Offer $offer, ?User $by, ?string $why = null, bool $letter = true): Offer
    {
        if (! in_array($offer->state, [OfferState::Open, OfferState::Draft, OfferState::Gallery], true) || $offer->onAuction()) {
            throw ValidationException::withMessages(['auction' => 'Это предложение на аукцион не отправить']);
        }
        if ($offer->state !== OfferState::Draft) {
            $offer = ($this->change)($offer, OfferState::Draft, $by);
        }
        $offer->forceFill(['auction_at' => now(), 'auction_planned_at' => null, 'auction_by' => $by?->id ?? $offer->auction_by])->save();
        $offer->log(OfferEventType::Auction, $by, array_filter(['to' => true, 'why' => $why]));
        // Поставщику «прошу передать на аукцион» (27.11.2026) — у вендоров со сроком обязывающего (Совкомбанк: аукцион — его),
        // после записи; не ушло — не роняет передачу, `TellSupplierAuction` сам пишет в «Историю» и админам.
        if ($letter && Binding::applies($offer)) {
            $id = $offer->id;
            DB::afterCommit(fn () => rescue(fn () => app(TellSupplierAuction::class)(Offer::findOrFail($id), $by)));
        }
        // Аукцион — свойство сделки (01.12.2026, владелец: «та же самая сделка, просто менеджером выступает Совком»): сделка
        // через поставщика заводится сразу, шаг «Запрос покупателя у поставщика» (`SellToOutsideBuyer::open`).
        if (app(SellToOutsideBuyer::class)->open($offer, $by)) {
            return $offer->fresh();
        }

        return $offer;
    }

    public function plan(Offer $offer, User $by): Offer
    {
        if ($offer->state !== OfferState::Open || ! $offer->bidsOpen() || ! $offer->bids_close_at) {
            throw ValidationException::withMessages(['auction' => 'Приём подтверждений уже закончился']);
        }
        $offer->forceFill(['auction_planned_at' => now(), 'auction_by' => $by->id])->save();
        $offer->log(OfferEventType::Auction, $by, ['planned' => true]);

        return $offer;
    }

    public function cancel(Offer $offer, ?User $by, ?string $why = null): Offer
    {
        if ($offer->auction_planned_at) {
            $offer->forceFill(['auction_planned_at' => null])->save();
            $offer->log(OfferEventType::Auction, $by, array_filter(['unplanned' => true, 'why' => $why]));
        } elseif ($offer->auction_at) {
            $offer->forceFill(['auction_at' => null])->save();
            $offer->log(OfferEventType::Auction, $by, ['off' => true]);
        }

        return $offer;
    }

    /** Часы: приём закончился — без подтверждений на аукцион, с ними план снимается. */
    public function due(): int
    {
        $n = 0;
        $offers = Offer::where('state', OfferState::Open)->whereNotNull('auction_planned_at')
            ->whereNotNull('bids_close_at')->where('bids_close_at', '<=', now())->get();
        foreach ($offers as $offer) {
            $bids = $offer->bids()->where('state', BidState::Active)->exists();
            $bids ? $this->cancel($offer, null, 'bids') : $this->now($offer, null, 'no_bids');
            $n++;
        }

        return $n;
    }
}
