<?php

namespace App\Notifications;

use App\Offers\Deal;
use App\Telegram\Text;
use App\Offers\Signing;

/**
 * Админам: поставщик пишет, что договор готов (11.11.2026, Альфа по BMW X6 № 2610041185 — письмо лежало в «Разобрать ответ»
 * молча, о нём сказал владелец). Наш ход — сразу письмо «запишите на …» со временем, что менеджер назвал заранее (`{{ signing_when }}`).
 */
final class SupplierContractReadyNotice extends Notice
{
    public function __construct(private Deal $deal, private ?\App\Mail\Message $letter = null) {}

    public function label(): string
    {
        return 'Договор готов';
    }

    public function title(): string
    {
        // Без двоеточия (11.12.2026, «Уведомления без двоеточий»): машина своей строкой (`Text::tidy`).
        return 'Договор от '.($this->deal->offer->vendor?->name ?? 'поставщика').' готов, '.$this->deal->offer->titleWithYear();
    }

    public function text(): ?string
    {
        $wish = Signing::wishLine($this->deal);

        return $wish ? 'Покупатель может '.$wish.', нужно написать поставщику о записи' : 'Менеджер ещё не назвал день подписания';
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
        return $this->letter && $user->canCrmMail() ? \App\Telegram\LetterShow::documents($this->deal, $this->letter, pdf: false) : [];
    }
}
