<?php

namespace App\Notifications;

use App\Offers\TakeApproval;
use App\Support\Surface;
use App\Users\User;

/** Модератору: админ согласовал или нет его «Беру в работу» за менеджера (07.12.2026, `Offers\TakeApprovals`). */
final class TakeApprovalDecidedNotice extends Notice
{
    public function __construct(private TakeApproval $approval) {}

    public function label(): string
    {
        return $this->approved() ? 'Согласовали' : 'Не согласовали';
    }

    public function title(): string
    {
        $a = $this->approval;

        return ($a->decider?->firstName() ?? 'Админ').' '.($this->approved() ? 'согласовал' : 'не согласовал').': «'.$a->label().'» за '
            .($a->deal?->buyer?->name ?? 'менеджера').', '.$a->offer->titleWithYear();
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
        return $this->approval->decider;
    }

    public function category(): string
    {
        return 'deals';
    }

    public function important(): bool
    {
        return true;
    }

    public function tabs(): ?array
    {
        return null;
    }

    public function toTelegram(): ?array
    {
        return ['title' => $this->title(), 'lines' => [], 'button' => 'Открыть сделку'];
    }

    private function approved(): bool
    {
        return $this->approval->decision === TakeApproval::APPROVED;
    }
}
