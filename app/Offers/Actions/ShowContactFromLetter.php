<?php

namespace App\Offers\Actions;

use App\Billing\Robot;
use App\Mail\Message;
use App\Offers\Deal;
use App\Offers\Disclosure;
use App\Offers\Disclosures;
use App\Offers\OwnerPhones;
use App\Support\VendorNames;
use App\Support\Phone;

/**
 * Контакт, у кого забирать, из письма поставщика по комиссии (Совкомбанк) — менеджеру сам (30.11.2026, владелец: «контакт у кого
 * забирать надо автоматически сразу менеджеру показывать, не ждать, когда кто-то из сотрудников нажмёт „Показать менеджеру“; но
 * это только контакт! остальное через сотрудников»). Из письма — только телефоны, имя и адрес (`Disclose` с `card`: письмо на
 * разборе остаётся сотрудникам — файлы, текст и галку шага показывают они). Те же телефоны уже показаны — второй раз не шлём.
 * Зовут: пришло письмо (`OnInsurerReply::replied`), вход на шаг получения (`OnInsurerReply::entered` — письмо пришло до сделки),
 * разово и раз в час — `deals:sovcom-paid`.
 */
final class ShowContactFromLetter
{
    public const LEAD = 'Контакт для получения ТС';

    public function __construct(private Disclose $disclose) {}

    /** @return bool показали ли */
    public function __invoke(Deal $deal, ?Message $letter = null): bool
    {
        [$letter, $items] = self::pick($deal, $letter);
        if (! $letter) {
            return false;
        }
        ($this->disclose)($deal, Robot::user(), $items, message: $letter, card: true, lead: self::LEAD);

        return true;
    }

    /**
     * Письмо и пункты показа, если показывать есть что (`deals:sovcom-paid --dry` — тем же).
     *
     * @return array{0: ?Message, 1: list<array{kind: string, value: string}>}
     */
    public static function pick(Deal $deal, ?Message $letter = null): array
    {
        $deal->loadMissing('offer.vendor');
        if (! $deal->isActive() || ! $deal->buyer_id || ! $deal->isCommission() || $deal->isAuction() || $deal->offer->pickedUp()) {
            return [null, []];
        }
        $letter ??= Disclosures::contactLetters($deal)->first(fn (Message $m) => self::phones($m) !== []);
        if (! $letter || ! $letter->isFromVendor() || ($phones = self::phones($letter)) === []) {
            return [null, []];
        }
        $seen = Disclosures::shown($deal)->flatMap(fn (Disclosure $d) => $d->values('phone'))
            ->map(fn ($p) => Phone::normalize((string) $p) ?? (string) $p)->all();
        if (array_diff(array_keys($phones), $seen) === []) {
            return [null, []];
        }
        $items = [];
        if ($name = trim((string) $letter->field('insured_name'))) {
            $items[] = ['kind' => 'name', 'value' => $name];
        }
        foreach ($phones as $phone) {
            $items[] = ['kind' => 'phone', 'value' => $phone];
        }
        if ($address = trim((string) VendorNames::strip($letter->field('location')))) {
            $items[] = ['kind' => 'address', 'value' => $address];
        }

        return [$letter, $items];
    }

    /** Телефоны письма: нормализованный → как показать. @return array<string, string> */
    private static function phones(Message $m): array
    {
        $out = [];
        foreach ([...OwnerPhones::for($m), (string) $m->field('insured_phone')] as $raw) {
            $raw = trim($raw);
            // Номер сотрудника поставщика (подпись, реестр) — не контакт (`OwnerPhones::foreign`, 03.12.2026).
            if ($raw === '' || OwnerPhones::foreign($m, $raw)) {
                continue;
            }
            $n = Phone::normalize($raw);
            $out[$n ?? $raw] ??= $n ? Phone::format($n) : $raw;
        }

        return $out;
    }
}
