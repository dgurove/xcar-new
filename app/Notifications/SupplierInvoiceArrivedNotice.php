<?php

namespace App\Notifications;

use App\Offers\Deal;
use App\Telegram\Text;

/**
 * Админам: страховая прислала счёт по идущей сделке (10.11.2026, X6 0790/046/09068/26: Альфа выставила счёт 09.11 — «оплата в
 * течение пяти рабочих дней», — письмо полтора дня лежало в «Разобрать ответ», а покупатель тем временем заплатил по счёту,
 * который ему показали мимо системы). Менеджер счёта не видит, пока админ не покажет (`Offers\SupplierInvoice`), — громко и в
 * Telegram. Остальные ответы страховой — тихо, как прежде.
 */
final class SupplierInvoiceArrivedNotice extends Notice
{
    public function __construct(private Deal $deal, private ?\App\Mail\Message $letter = null) {}

    public function label(): string
    {
        return 'Счёт от страховой';
    }

    public function title(): string
    {
        return 'Счёт от '.($this->deal->offer->vendor?->name ?? 'страховой').', '.$this->deal->offer->titleWithYear();
    }

    public function text(): ?string
    {
        // 16.11.2026, владелец: «пишет, что я должен разобрать ответ, а непонятно, показан ли счёт» — словами, что с ним.
        return ($this->deal->buyer ? 'Менеджер '.$this->deal->buyer->shortName() : 'Менеджер').' его ещё не видит';
    }

    public function href(): string
    {
        return '/work/deals/'.$this->deal->id;
    }

    public function offerNumber(): ?int
    {
        return $this->deal->offer->number;
    }

    public function category(): string
    {
        return 'supplier_mail';
    }

    public function subject(): string
    {
        return '/work/deals/'.$this->deal->id;
    }

    public function critical(): bool
    {
        return true;
    }

    public function important(): bool
    {
        return true;
    }

    public function toTelegram(): ?array
    {
        return ['title' => $this->title(), 'lines' => Text::lines($this->deal->offer, $this->text()), 'button' => 'Открыть сделку'];
    }

    /** «Показать менеджеру» под файлом письма (11.12.2026, `Telegram\LetterShow`). */
    public function telegramFor(\App\Users\User $user): ?array
    {
        return $this->letter ? \App\Telegram\LetterShow::add(parent::telegramFor($user), $user, $this->deal, $this->letter) : parent::telegramFor($user);
    }

    /** Файлы письма — только тем, кому открыта почта CRM (как письма поставщика, `SupplierMailNotice`). @return list<array{path: string, name: string, mime: ?string}> */
    public function telegramDocuments(\App\Users\User $user): array
    {
        return $this->letter && $user->canCrmMail() ? \App\Telegram\LetterShow::documents($this->deal, $this->letter, pdf: true) : [];
    }
}
