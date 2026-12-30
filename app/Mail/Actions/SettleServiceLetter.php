<?php

namespace App\Mail\Actions;

use App\Mail\Direction;
use App\Mail\Extraction\Intent;
use App\Mail\Message;
use App\Mail\MessageStep;
use App\Mail\Scope;
use App\Mail\Unhandled;
use App\Offers\Listeners\MarkSupplierLetter;
use App\Telegram\Jobs\NotifyOwner;
use App\Telegram\Messages\MailServiceNotice;
use Illuminate\Support\Str;

/**
 * Служебное письмо ящика предложений без дела — сразу в архив (04.11.2026, владелец: «технические письма от mail ru
 * daemon — придумать, что с ними делать»): рассылки и вход в аккаунт почты (`Intent::Auto`), отказ сервера на письмо,
 * которого в ящике нет — уведомление системы человеку (13.10.2026 Яндекс отбил «XCAR: ответ на …» как спам). Отказ на
 * наше письмо поставщику — как раньше: шаг сделки краснеет (`MarkSupplierLetter`), ветка ждёт ответа. Что нужно знать
 * владельцу — недоставка и «Подтвердите пересылку» с кодом — ему в Telegram. Ящик парковки — только рассылки в архив. С 30.12.2026
 * в архив — только письма самой почты без номеров и вложений.
 */
final class SettleServiceLetter
{
    public function __construct(private ArchiveThread $archive) {}

    public function __invoke(Message $message): void
    {
        $thread = $message->thread;
        if (! $thread || $message->direction !== Direction::In || ! $message->account
            || $thread->offer_id || $thread->vehicle_id || $thread->candidate_id || ! Intent::silent($message->intent)) {
            return;
        }
        // Сам в архив уходит только голос самой почты; автоответ или рассылка с номером, вложением или от чужого адреса остаётся и
        // кричит владельцу (30.12.2026, `Mail\Unhandled`: «письмо не должно тихо прятаться»).
        $own = Unhandled::ofMailService($message);
        // Парковка (storage@, 23.11.2026: дайджесты VK WorkSpace, реклама висели непрочитанными) — рассылка сразу в архив,
        // отказ сервера остаётся в почте: владельцу о нём пишут только письма предложений.
        if ($message->account->scope !== Scope::Offers) {
            if ($message->intent === Intent::Auto->value && $own) {
                ($this->archive)($thread);
            }

            return;
        }
        $text = $message->text_body ?: strip_tags((string) $message->html_body);
        if ($message->intent === Intent::Bounce->value) {
            if (MarkSupplierLetter::bouncedLetter($message)) {
                return;
            }
            $to = Intent::bounceRecipient($text);
            // Владельцу — раз на письмо (`MessageStep`): дообработка письма после обрыва не шлёт второй раз.
            MessageStep::once($message, 'service-owner', fn () => NotifyOwner::dispatch(new MailServiceNotice('Письмо не дошло', [
                'Кому: '.($to ?? 'адрес не понятен'),
                self::reason($text),
                'Письмо системы с уведомлением человеку, в почте его нет',
            ], $thread->id)));
        } elseif (preg_match('/подтвердите\s+пересылку/iu', (string) $message->subject.' '.$text)) {
            preg_match('/https:\/\/e\.mail\.ru\/confirm\/forward\S+/u', html_entity_decode($text), $link);
            MessageStep::once($message, 'service-owner', fn () => NotifyOwner::dispatch(new MailServiceNotice('Почта просит подтвердить пересылку на '.$message->account->email, [
                Str::limit(trim((string) preg_replace('/\s+/u', ' ', $text)), 200),
                $link[0] ?? null,
            ], $thread->id)));
        }
        if ($own) {
            ($this->archive)($thread);
        }
    }

    /** Причина отказа словами сервера: строка с кодом 5xx или «rejected». */
    private static function reason(string $text): string
    {
        return preg_match('/^.*(?:\b5\d\d\b|rejected|не\s+существует|does\s+not\s+exist).*$/imu', $text, $m) ? Str::limit(trim($m[0]), 160) : 'Причину сервер не назвал';
    }
}
