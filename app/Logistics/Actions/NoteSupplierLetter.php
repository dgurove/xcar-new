<?php

namespace App\Logistics\Actions;

use App\Logistics\Events\SupplierWrote;
use App\Logistics\Transport;
use App\Logistics\TransportEvent;
use App\Logistics\TransportNotice;
use App\Mail\Message;
use App\Offers\InsurerReplies;
use App\Offers\OfferTabs;
use App\Users\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Отметить письмо поставщика о вывозе у задачи (`Logistics\PickupMail`) и снять отметку: «Прочитано» в окне вывоза (`done`),
 * наш ответ в ту же ветку (`answered`). Одно письмо — одна отметка: повторный разбор того же письма ничего не шлёт.
 */
final class NoteSupplierLetter
{
    public function __invoke(Transport $t, Message $message, bool $quiet = false): void
    {
        if ($t->supplier_wrote_message_id === $message->id) {
            return;
        }
        DB::transaction(function () use ($t, $message) {
            $t->update(['supplier_wrote_at' => $message->date_at ?? now(), 'supplier_wrote_message_id' => $message->id]);
            TransportEvent::record($t, 'supplier_wrote', null, ['message' => $message->id, 'words' => InsurerReplies::words($message) ?: null]);
            OfferTabs::forget();
            SupplierWrote::dispatch($t, true);
        });
        // Ведущим логистику — сразу, пушем и в Telegram: поставщик ждёт ответа. Разбор прошлых писем — без пуша.
        $quiet || DB::afterCommit(fn () => Notification::send(User::logisticsLeads()->get(), TransportNotice::supplierWrote($t->fresh(), InsurerReplies::words($message))));
    }

    /** Письмо разобрано: `done` — «Прочитано», `answered` — ответили в ветку. */
    public function settle(Transport $t, ?User $by, string $why = 'done'): void
    {
        if (! $t->supplier_wrote_at) {
            return;
        }
        DB::transaction(function () use ($t, $by, $why) {
            $t->update(['supplier_wrote_at' => null]);
            TransportEvent::record($t, 'supplier_settled', $by, ['why' => $why, 'message' => $t->supplier_wrote_message_id]);
            OfferTabs::forget();
            SupplierWrote::dispatch($t, false, $by);
        });
    }
}
