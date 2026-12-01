<?php

namespace App\Offers;

use App\Mail\Message;
use App\Users\User;
use Illuminate\Support\Carbon;

/**
 * Победитель торгов по письмам машины (01.12.2026, владелец по 770985/2026: «когда передали на аукцион, нас ставят в копию письма —
 * связывайтесь с нашей Екатериной»): Совком пишет площадке «Аукцион завершён, лот готов к передаче», площадка (Мигторг) пересылает
 * письмо победителю, мы в копии; бывает, поставщик пишет ему сам («RE: Аукцион #805712 завершен»). Адресат письма площадки — кроме нас, поставщика и самой площадки — и есть покупатель аукциона:
 * ему пишем за данными покупателя, ему же — счёт и договор.
 */
final class AuctionWinner
{
    /** Домены площадок торгов: их письма несут адрес победителя. */
    public const PLATFORMS = ['migtorg.com', 'carxbid.ru'];

    /** Тема письма об итогах торгов: «Аукцион #820497 завершен», «Торги по лоту 142444 завершены». */
    public const RESULT = '(аукцион|торги).{0,30}заверш';

    private function __construct(public readonly string $email, public readonly Carbon $at, public readonly int $messageId) {}

    public static function of(Offer $offer): ?self
    {
        $letters = Message::query()->whereHas('thread', fn ($t) => $t->where('offer_id', $offer->id))
            ->where('direction', 'in')->where(function ($q) {
                foreach (self::PLATFORMS as $d) {
                    $q->orWhere('from_email', 'ilike', '%@'.$d);
                }
                // Поставщик сам пишет победителю «RE: Аукцион #805712 завершен» (614085/2026, 20.11.2026) — тоже его адрес.
                $q->orWhere('subject', '~*', self::RESULT);
            })
            ->orderByDesc('date_at')->limit(10)->get(['id', 'to_preview', 'date_at', 'from_email']);
        if ($letters->isEmpty()) {
            return null;
        }
        $own = self::ownAddresses($offer);
        $domains = self::vendorDomains($offer, $own);
        foreach ($letters as $letter) {
            preg_match_all('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', (string) $letter->to_preview, $m);
            $email = collect($m[0])->map(fn ($e) => mb_strtolower($e))->first(fn ($e) => ! self::excluded($e, $own, $domains));
            if ($email) {
                return new self($email, $letter->date_at, $letter->id);
            }
        }

        return null;
    }

    /** Наши ящики и сотрудники, адреса вендора — не победитель. @return list<string> */
    private static function ownAddresses(Offer $offer): array
    {
        $offer->loadMissing('vendor.contacts');
        $vendor = collect($offer->vendor?->contacts ?? [])->pluck('email')->filter();

        return collect(\App\Mail\Account::pluck('email'))->merge($vendor)->merge(User::staffContacts()['emails'])->map(fn ($e) => mb_strtolower((string) $e))->filter()->unique()->values()->all();
    }

    /** Наш адрес, сотрудник, площадка или домен поставщика (его контакты и те, кто писал нам по машине не с площадки). */
    private static function excluded(string $email, array $own, array $domains): bool
    {
        $domain = substr((string) strrchr($email, '@'), 1);

        return in_array($email, $own, true) || in_array($domain, $domains, true) || $domain === 'xcar.ru' || str_ends_with($domain, '.xcar.ru');
    }

    /** Домены поставщика: его контакты и отправители писем машины, кроме площадок и обычных почт (mail.ru, gmail…). @return list<string> */
    private static function vendorDomains(Offer $offer, array $own): array
    {
        $public = ['mail.ru', 'inbox.ru', 'bk.ru', 'list.ru', 'gmail.com', 'yandex.ru', 'ya.ru', 'rambler.ru', 'icloud.com', 'outlook.com'];
        $senders = Message::query()->whereHas('thread', fn ($t) => $t->where('offer_id', $offer->id))->where('direction', 'in')->distinct()->pluck('from_email');

        return collect($own)->merge($senders)->map(fn ($e) => mb_strtolower(substr((string) strrchr((string) $e, '@'), 1)))
            ->filter()->reject(fn ($d) => in_array($d, $public, true))->merge(self::PLATFORMS)->unique()->values()->all();
    }
}
