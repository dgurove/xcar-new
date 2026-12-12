<?php

namespace App\Notifications;

use App\Notifications\Jobs\DeliverNotice;
use Illuminate\Notifications\ChannelManager;

/**
 * Менеджер каналов уведомлений: наше уведомление из веб-запроса — одним заданием `DeliverNotice` (кому и куда решает воркер),
 * остальное и `sendNow` — как у Laravel. Привязан вместо `ChannelManager` в `AppServiceProvider`.
 */
final class NoticeChannels extends ChannelManager
{
    public function send($notifiables, $notification)
    {
        if ($notification instanceof Notice && ($model = DeliverNotice::defers($notifiables))) {
            $list = $notifiables instanceof \Illuminate\Support\Collection ? $notifiables->all() : (is_array($notifiables) ? $notifiables : [$notifiables]);
            DeliverNotice::dispatch($model, array_values(array_map(fn ($n) => $n->getKey(), $list)), $notification);

            return;
        }
        parent::send($notifiables, $notification);
    }

    /** Из задания `DeliverNotice`: как у Laravel, без повторной отсрочки (синхронная очередь иначе зациклилась бы). */
    public function deliver($notifiables, $notification): void
    {
        parent::send($notifiables, $notification);
    }
}
