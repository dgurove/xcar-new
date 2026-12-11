<?php

namespace App\Telegram;

use App\Mail\Message;
use App\Offers\Deal;
use App\Offers\InsurerReplies;
use App\Offers\LetterFiles;
use App\Offers\ReplyReview;
use App\Users\User;

/**
 * Письмо поставщика по сделке в Telegram — с его файлами и кнопкой «Показать менеджеру» (11.12.2026, владелец по «Счёт от
 * АльфаСтрахование»: «под файлом кнопка „Показать менеджеру“, чтобы не приходилось в CRM лезть»). Одна дверь для уведомлений о
 * письме (`SupplierInvoiceArrivedNotice`, `SupplierContractReadyNotice`, `SupplierMailNotice`): кому кнопка, какие файлы.
 * Нажатие — `UpdateHandler::show`: предпросмотр того, что уйдёт (`DiscloseDraft`), «Отправить / Изменить текст / Отмена».
 */
final class LetterShow
{
    /** Не больше файлов письма за раз: остальное — в CRM. */
    private const FILES = 10;

    /** Кнопка этому человеку: правит сделки, сделка идёт с менеджером, письмо ждёт разбора и не объявление. */
    public static function can(User $user, ?Deal $deal, Message $letter): bool
    {
        return $user->canEditDeals() && $deal?->buyer_id && $deal->isActive() && ! InsurerReplies::announces($letter)
            && ReplyReview::pending()->where('message_id', $letter->id)->exists();
    }

    /** Ряд «Показать менеджеру» над «Открыть сделку» — к сообщению уведомления, если кнопка ему положена. */
    public static function add(?array $message, User $user, ?Deal $deal, Message $letter): ?array
    {
        if ($message === null || ! self::can($user, $deal, $letter)) {
            return $message;
        }

        return ['keyboard' => [[['text' => 'Показать менеджеру', 'callback_data' => 'show:'.$letter->id.':go']], ...($message['keyboard'] ?? [])]] + $message;
    }

    /**
     * Вложения письма файлами (без картинок в тексте), у счёта — только PDF. Только по идущей сделке: прочие письма вендора
     * (галка `letters_to_telegram`) — как были, текстом.
     *
     * @return list<array{path: string, name: string, mime: ?string}>
     */
    public static function documents(?Deal $deal, Message $letter, bool $pdf = false): array
    {
        if (! $deal?->isActive() || InsurerReplies::announces($letter)) {
            return [];
        }
        $out = [];
        foreach (LetterFiles::of($letter->loadMissing('attachments')) as $a) {
            if (count($out) >= self::FILES || ($pdf && ! $a->isPdf())) {
                continue;
            }
            $path = $a->file();
            $path && $out[] = ['path' => $path, 'name' => (string) ($a->filename ?: basename($path)), 'mime' => $a->mime];
        }

        return $out;
    }
}
