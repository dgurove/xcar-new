<?php

namespace App\Notifications;

use App\Support\Surface;
use App\Users\User;

/**
 * «Пуши на телефоне отключились» (30.11.2026, владелец про Макарова: подписка истекла 13.11, и две недели пуши молча не
 * шли): служба браузера выбросила последнюю живую подписку (`WebPushChannel::flush`). Сказать там, где человек точно
 * увидит, — Telegram и лента, без пуша (его и нет). Кнопка открывает окно «Уведомления отключились» (`?push=1`,
 * `push_offer_controller`) на том приложении, где подписка была. Не чаще раза в неделю (`notification_settings.push_lost_at`).
 */
final class PushLostNotice extends Notice
{
    public function __construct(private ?string $host = null) {}

    public function via(User $user): array
    {
        return ['database', ...($user->wantsTelegram() ? [TelegramChannel::class] : [])];
    }

    public function label(): string
    {
        return 'Пуши отключились';
    }

    public function title(): string
    {
        return 'Пуши на телефоне отключились';
    }

    public function text(): ?string
    {
        return 'Браузер перестал их присылать. Откройте XCAR и включите снова';
    }

    public function href(): string
    {
        return ($this->host ? Surface::fromHost($this->host) : Surface::Site)->url('/account/notifications/settings?push=1');
    }

    public function critical(): bool
    {
        return true;
    }

    public function toTelegram(): ?array
    {
        return ['title' => $this->title(), 'lines' => [$this->text()], 'button' => 'Включить'];
    }
}
