<?php

namespace App\Offers\Actions;

use App\Offers\Deal;
use App\Offers\DealScheme;
use App\Offers\Offer;
use App\Offers\SupplierInvoicePayer;
use App\Notifications\DealEventNotice;
use App\Notifications\Notify;
use App\Users\User;

/**
 * Схема сделки идёт за НДС предложения сама (17.11.2026, владелец: «мы договаривались, что если машина от Альфы с НДС, то
 * платёж будет не от покупателя, а от ООО «Р.О.С.»; я вообще не понял, как это указать в CRM, остальные тем более»). Поставили
 * «С НДС» у машины в сделке — «Через Р.О.С.» (покупатель платит Р.О.С., Р.О.С. — поставщику), сняли — схема по умолчанию
 * (`DealScheme::forOffer`: у Альфы «Напрямую», у остальных ПРАЙМ). Только пока по сделке не платили (`moneyEditable`), только
 * между «Напрямую», ПРАЙМ и Р.О.С. — ДКП собственника не трогаем. Вручную по-прежнему админ строкой «Покупатель платит»
 * (`ChangeDealScheme`, «Точно?» — `DealScheme::unusual`).
 */
final class SchemeFollowsVat
{
    private const FOLLOWING = [DealScheme::Insurer, DealScheme::Prime, DealScheme::Ros];

    public function __construct(private ChangeDealScheme $change) {}

    /** @return DealScheme|null новая схема, если сменилась */
    public function __invoke(Offer $offer, ?User $by): ?DealScheme
    {
        $deal = Deal::where('offer_id', $offer->id)->active()->latest('id')->first();
        if (! $deal || ! $by || $deal->isGarage() || $deal->isAuction()) {
            return null;
        }
        $deal->setRelation('offer', $offer);
        $now = $deal->schemeOf();
        $want = self::want($offer, $now);
        if (! $want || $want === $now || ! in_array($now, self::FOLLOWING, true) || ! in_array($want, DealScheme::casesFor($offer->vendor, $offer), true)) {
            return null;
        }
        // Ставку поставило письмо или документ поставщика — в «Истории» так и сказано: правит система, а не тот, чьё имя стоит.
        $why = match ($offer->supplier_vat_source) { 'letter' => 'по письму поставщика', 'document' => 'по документу поставщика', default => null };
        // Счёт поставщика уже выставлен на покупателя (или на нас) — схема за ним, ставка поперёк не двигает (12.12.2026: напрямую Альфе
        // с НДС — норма, а счёт с НДС на покупателя тянул бы сделку на Р.О.С.).
        if (($payer = SupplierInvoicePayer::latest($deal)) && ($payer['ours'] !== null) !== $want->paysCar()) {
            return null;
        }
        if (! self::canFollow($deal)) {
            // Р.О.С. без НДС, а по деньгам уже двигались — сами не меняем, но и не молчим (12.12.2026, ГАЗ 2824NE). Наоборот (с НДС, а
            // сделка напрямую) — норма, тревоги нет.
            $who = $offer->vendor?->name ?? 'Поставщик';
            $said = match ($offer->supplier_vat_source) { 'letter' => $who.' пишет, что без НДС', 'document' => 'В документе '.$who.' без НДС', default => 'Машина без НДС' };
            $want->paysCar() || self::alert($deal, $said.', а сделка через '.$now->short());

            return null;
        }
        ($this->change)($deal, $want, $by, why: $why);

        return $want;
    }

    /**
     * Схему можно сменить само: по нашим счетам не платили (`moneyEditable`) и поставщику ещё не платили (12.12.2026: Mazda CX-5
     * 0183/046/01391/26 покупатель оплатил Альфе 30.11, а 08.12 документ перевёл сделку на Р.О.С.).
     */
    public static function canFollow(Deal $deal): bool
    {
        return $deal->moneyEditable() && ! $deal->prepaid_at && ! $deal->supplier_paid_at;
    }

    /**
     * Схема расходится со словом поставщика, а сама смениться не может — красной строкой у «Кому» в «Деньгах» (`deals.scheme_alert`,
     * `x-deal.scheme`) и громко сотрудникам сделок. Снимает смена схемы (`ChangeDealScheme`) или «Оставить как есть».
     */
    /** «Оставить как есть»: тревога снята, в «Историю» — что оставили (тот же текст `alert` больше не будит). */
    public static function dismiss(Deal $deal, User $by): void
    {
        if (! $deal->scheme_alert) {
            return;
        }
        $deal->offer->log(\App\Offers\OfferEventType::Note, $by, ['text' => 'Схему оставили: '.$deal->scheme_alert]);
        $deal->forceFill(['scheme_alert' => null])->save();
    }

    public static function alert(Deal $deal, string $text): void
    {
        // Уже сказано или уже «Оставить как есть» с тем же текстом (`DealController::schemeAlert`) — второй раз не будим.
        if ($deal->scheme_alert === $text || $deal->offer->events()->where('type', \App\Offers\OfferEventType::Note->value)
            ->where('payload->text', 'Схему оставили: '.$text)->where('created_at', '>=', $deal->created_at)->exists()) {
            return;
        }
        $deal->forceFill(['scheme_alert' => $text])->saveQuietly();
        Notify::toDeals(DealEventNotice::supplierVat($deal, $text, true));
    }

    /** С НДС — Р.О.С. (кроме опта); без НДС — схема по умолчанию, но только если сейчас Р.О.С. (выбор «Напрямую» или ПРАЙМ без НДС не трогаем). */
    public static function want(Offer $offer, DealScheme $now): ?DealScheme
    {
        // С НДС — Р.О.С., где это умолчание поставщика (опт Каркаде «с НДС» всегда — там ПРАЙМ, его не трогаем).
        if ($offer->prices_include_vat) {
            return DealScheme::forOffer($offer) === DealScheme::Ros ? DealScheme::Ros : null;
        }

        return $now === DealScheme::Ros ? DealScheme::forOffer($offer) : null;
    }
}
