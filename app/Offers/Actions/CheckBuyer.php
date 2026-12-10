<?php

namespace App\Offers\Actions;

use App\Billing\Invoice;
use App\Mail\Template;
use App\Offers\Deal;
use App\Offers\DealContract;
use App\Offers\Offer;
use App\Offers\OfferEventType;
use App\Support\Nav;
use App\Users\User;
use Illuminate\Validation\ValidationException;

/**
 * Реквизиты покупателя проверены (26.11.2026, владелец: «распознавание часто кривое, менеджеры отправляют как есть — надо, чтобы
 * Алина проверяла реквизиты»; «по сути там сразу и проверка и отправка должна быть, „Всё верно“ может любой сотрудник, это её
 * ответственность, а не привилегия»). Проверка — отпечаток данных (`DealContract::buyerSum`): данные поменялись — нужна снова.
 * Сотрудник вписал или поправил сам — проверено (`mark` из `DealContractController`). Без проверки «Отправить менеджеру» счёта за
 * ТС и договора не проходит (`gate`); письмо с реквизитами — из шторки проверки (`x-deal.buyer-check`).
 */
final class CheckBuyer
{
    public static function mark(Deal $deal, User $by): void
    {
        $contract = DealContract::where('deal_id', $deal->id)->first();
        $sum = $contract?->buyerSum();
        // Скан ещё читается — то, что увидел сотрудник, распознавание вот-вот перепишет (`Party::reading`): не проверено.
        if (! $sum || $contract->buyer_checked_sum === $sum || ! $by->canEditDeals() || $contract->buyerParty()?->reading()) {
            return;
        }
        $contract->forceFill(['buyer_checked_at' => now(), 'buyer_checked_by' => $by->id, 'buyer_checked_sum' => $sum])->save();
        $deal->offer?->log(OfferEventType::Note, $by, ['text' => 'Реквизиты покупателя проверены']);
        Nav::forgetStaffCounts();
    }

    /** «Всё верно» шторки проверки, пока скан или карточка распознаются, — рано: ошибкой словами под полями. */
    public static function ready(Deal $deal): void
    {
        if (DealContract::where('deal_id', $deal->id)->first()?->buyerParty()?->reading()) {
            throw ValidationException::withMessages(['buyer' => 'Скан ещё распознаётся, это около минуты']);
        }
    }

    /** Отправить менеджеру то, где реквизиты покупателя, — только проверенными. */
    public static function gate(Deal $deal): void
    {
        if (DealContract::where('deal_id', $deal->id)->first()?->needsBuyerCheck()) {
            throw ValidationException::withMessages(['buyer' => 'Сначала нужно проверить реквизиты покупателя']);
        }
    }

    /**
     * Письмо шаблоном с реквизитами покупателя (`{{ buyer }}`) по сделке, где они не проверены (`DealContract::needsBuyerCheck`).
     * Не запрет, а вопрос (01.12.2026, владелец: «пусть лучше спрашивает, уверен ли я перед отправкой, чем запрет»): окно письма
     * спрашивает «Вы уверены?», отправка с согласием засчитывает проверку тому, кто отправил (`MailController::send`).
     */
    public static function letterNeedsCheck(?Offer $offer, mixed $template): ?Deal
    {
        if (! $offer || ! ctype_digit((string) $template) || ! ($deal = $offer->deal) || $deal->schemeOf()->paysCar() || $deal->isGarageUs()) {
            return null;
        }
        $body = (string) Template::whereKey((int) $template)->value('body');

        return preg_match('/\{\{ ?buyer ?\}\}/', $body) === 1 && $deal->contract?->needsBuyerCheck() ? $deal : null;
    }

    /** Счёт выставлен на покупателя — в нём его реквизиты. */
    public static function onInvoice(Deal $deal, Invoice $invoice): bool
    {
        $party = DealContract::where('deal_id', $deal->id)->first()?->buyerParty();

        return $party !== null && $invoice->party_id === $party->id;
    }
}
