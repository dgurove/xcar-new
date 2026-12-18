<?php

namespace App\Offers\Actions;

use App\Chats\Actions\OpenChat;
use App\Chats\Needs;
use App\Live\RefreshDeal;
use App\Offers\Deal;
use App\Offers\OfferEventType;
use App\Users\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * «Попросить новый документ об оплате» (18.12.2026, Freelander 0810/046/01208/25: Альфа подтвердила оплату и попросила платёжное
 * поручение с ФИО плательщика, Алина писала менеджеру свободным текстом, а «Не тот файл…» после письма поставщику нельзя). Сотрудник
 * сделок из блока «Поставщику» (`admin.deals.supplier-payment-proof`): менеджеру в чат сделки — просьба площадки с причиной
 * (`Needs::PROOF`), под ней «Приложить» в сделку (`x-chat.proof-keys`), уведомление — как у сообщения чата. Шаг и прежний документ не
 * трогаются. Приложил (`AddPaymentProof`) — просьба закрыта его ответом цитатой.
 */
final class AskPaymentProof
{
    /** Причины чипами шторки — словами, что уйдут менеджеру. */
    public const WHY = [
        'Не видно ФИО плательщика',
        'Нужно платёжное поручение, а не чек',
        'Плохо читается',
        'Не та сумма',
    ];

    public function __construct(private OpenChat $open) {}

    public function __invoke(Deal $deal, string $why, User $by): void
    {
        abort_unless($by->canEditDeals(), 403);
        $why = trim((string) preg_replace('/\s+/u', ' ', $why));
        if (! $deal->paidProof() || ! $deal->buyer) {
            throw ValidationException::withMessages(['why' => 'Документ об оплате сейчас не просят: шаг оплаты ещё не пройден']);
        }
        if (! $deal->offer->chatOpenFor($deal->buyer)) {
            throw ValidationException::withMessages(['why' => 'Чат с менеджером закрыт']);
        }
        $text = 'Нужен новый документ об оплате'.($why !== '' ? '. '.rtrim($why, '.') : '');

        DB::transaction(function () use ($deal, $by, $text) {
            $chat = ($this->open)($deal->offer, $deal->buyer, greet: false);
            // Прежняя открытая просьба того же — закрыта: просим одно, последним словом.
            Needs::done($deal, Needs::PROOF, $by, null);
            DB::afterCommit(fn () => Needs::ask($chat, Needs::PROOF, $text));
            $deal->offer->log(OfferEventType::Note, $by, ['text' => 'Попросили у менеджера новый документ об оплате'.mb_substr($text, mb_strlen('Нужен новый документ об оплате'))]);
        });
        RefreshDeal::of($deal);
    }
}
