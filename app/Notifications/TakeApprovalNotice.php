<?php

namespace App\Notifications;

use App\Offers\TakeApproval;
use App\Offers\TakeApprovals;
use App\Support\Surface;
use App\Telegram\Text;
use App\Users\User;

/**
 * Админу: модератор просит согласовать «Беру в работу» за менеджера (07.12.2026, `Offers\TakeApprovals`, владелец: «как-то надо
 * сделать, чтобы Андрей как можно скорее ответил»). Громко — пуш ждёт нажатия; в Telegram — кнопки «Согласовать» / «Не согласовать»
 * одним нажатием (`UpdateHandler::approve`). Повтор каждые 15 минут шлёт его заново (`TakeApprovals::sweep`), старое сообщение
 * снимается по предмету (`telegramSubject`).
 */
final class TakeApprovalNotice extends Notice
{
    public function __construct(private TakeApproval $approval) {}

    /** Решили раньше, чем очередь дошла, — не шлём. */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        return TakeApproval::whereKey($this->approval->id)->whereNull('decided_at')->exists() && parent::shouldSend($notifiable, $channel);
    }

    public function label(): string
    {
        return 'Согласовать';
    }

    public function title(): string
    {
        return $this->lead().$this->approval->phrase().', № '.$this->approval->offer->number;
    }

    public function text(): ?string
    {
        return $this->approval->note;
    }

    public function href(): string
    {
        return Surface::Crm->url('/offers/'.$this->approval->offer->number);
    }

    public function offerNumber(): ?int
    {
        return $this->approval->offer->number;
    }

    public function actor(): ?User
    {
        return $this->approval->asker;
    }

    public function category(): string
    {
        return 'deals';
    }

    public function critical(): bool
    {
        return true;
    }

    public function important(): bool
    {
        return true;
    }

    /** Лично тем, у кого спрашиваем: «Ответственные» по вкладкам его не глушат. */
    public function tabs(): ?array
    {
        return null;
    }

    public function telegramSubject(): ?string
    {
        return TakeApprovals::subject($this->approval);
    }

    public function toTelegram(): ?array
    {
        $a = $this->approval;

        return ['title' => $this->lead().$a->phrase(), 'lines' => self::lines($a), 'button' => 'Открыть сделку', 'keyboard' => self::buttons($a)];
    }

    /** Строки сообщения: машина, менеджер, комментарий модератора, VIN и номер. */
    public static function lines(TakeApproval $a): array
    {
        return Text::lines($a->offer, $a->offer->titleWithYear(), 'Менеджер '.($a->deal?->buyer?->name ?? ''), $a->note ? '«'.$a->note.'»' : null);
    }

    /** @return list<list<array{text: string, callback_data: string}>> */
    public static function buttons(TakeApproval $a): array
    {
        return [[['text' => 'Согласовать', 'callback_data' => "approve:{$a->id}:ok"], ['text' => 'Не согласовать', 'callback_data' => "approve:{$a->id}:no"]]];
    }

    /** Повтор — сколько уже ждёт: «Ждёт 15 мин.». */
    private function lead(): string
    {
        $mins = $this->approval->pings > 1 ? (int) $this->approval->created_at?->diffInMinutes(now()) : 0;

        return $mins > 0 ? 'Ждёт '.($mins >= 60 ? intdiv($mins, 60).' ч '.($mins % 60 ? ($mins % 60).' мин' : '') : $mins.' мин').'. ' : '';
    }
}
