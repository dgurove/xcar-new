<?php

namespace App\Offers\Actions;

use App\Billing\Party;
use App\Billing\Seller;
use App\Offers\Deal;
use App\Offers\DealScheme;
use App\Offers\OfferEventType;
use App\Users\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Чьи реквизиты отправить поставщику — выбором перед письмом (12.12.2026, владелец по ГАЗ 2824NE: Альфе ушёл паспорт покупателя, а в CRM
 * стоял Р.О.С.; «при нажатии на кнопку отправки реквизитов Альфе — окно с выбором: реквизиты Р.О.С. или покупателя, и что выбрали, то и
 * ставить железно в сделке; Р.О.С. — с НДС автоматически»; «с НДС — не всегда Р.О.С., иногда по счёту Альфе, это норма»).
 * Р.О.С. (ПРАЙМ, если стоит он) — схема с нашим счётом и НДС 22 % рукой; покупатель — «Напрямую», НДС не трогаем. Выбор — метка
 * `deals.scheme_fixed_at`: письма, документы и счёт поставщика схему больше сами не двигают (`SchemeFollowsVat`, `SupplierInvoicePayer`,
 * `SupplierVat::beatsHuman`). Шторка — `x-deal.requisites-choice`, письмо — шаблоном реквизитов (`Deal::requisitesLetterUrl`).
 */
final class ChooseRequisites
{
    public function __construct(private ChangeDealScheme $change) {}

    /** Выбор есть: поставщик выставляет счёт (`pay_before_pickup`), у него и Р.О.С., и «Напрямую», по деньгам не двигались. */
    public static function offers(Deal $deal): bool
    {
        $offer = $deal->offer;
        if (! $offer?->vendor?->pay_before_pickup || ! $deal->isActive() || $deal->isGarage() || $deal->isAuction() || ! $deal->moneyEditable()) {
            return false;
        }
        $cases = DealScheme::casesFor($offer->vendor, $offer);

        return in_array(DealScheme::Ros, $cases, true) && in_array(DealScheme::Insurer, $cases, true);
    }

    /**
     * Варианты строками шторки: `who`, схема, слова, чего не хватает (`gap`), выбран ли сейчас.
     *
     * @return list<array{who: string, scheme: DealScheme, title: string, sub: string, gap: ?string, warn?: ?string, now: bool}>
     */
    public static function options(Deal $deal): array
    {
        $now = $deal->schemeOf();
        $vendor = $deal->offer?->vendor?->name ?? 'поставщику';
        $ours = fn (DealScheme $s, Seller $seller) => ['who' => $s === DealScheme::Ros ? 'ros' : 'prime', 'scheme' => $s, 'title' => $seller->config()['name'] ?? $s->short(),
            'sub' => 'С НДС, покупатель платит '.$s->short(),
            'gap' => Party::seller($seller)->filled() ? null : 'Нет реквизитов '.$s->short(), 'now' => $now === $s];
        $out = [$ours(DealScheme::Ros, Seller::Ros)];
        if ($now === DealScheme::Prime) {
            $out[] = $ours(DealScheme::Prime, Seller::Prime);
        }
        $buyer = $deal->contract?->buyer;
        $party = $buyer?->party;
        $missing = $deal->buyerRequisitesGap();
        // Заполнено не всё, но что-то есть — отправить можно с переспросом (`warn`, как прежде «Заполнены не все данные: …»); нет ничего — нельзя.
        $some = $party && ($party->readyForContract() || $party->getMedia('passport')->isNotEmpty() || filled($party->passport) || filled($party->reg_address)
            || filled($party->inn) || $party->getMedia('card')->isNotEmpty());
        $out[] = ['who' => 'buyer', 'scheme' => DealScheme::Insurer, 'title' => $buyer ? $buyer->name : 'Покупатель',
            'sub' => 'Платит '.$vendor.' сам', 'gap' => $missing && ! $some ? $missing : null,
            'warn' => $missing && $some ? ($party->gapWord() ?? mb_lcfirst($missing)) : null, 'now' => ! $now->paysCar()];

        return $out;
    }

    public function __invoke(Deal $deal, string $who, User $by): Deal
    {
        if (! self::offers($deal)) {
            throw ValidationException::withMessages(['requisites' => 'Схему этой сделки уже не выбрать: по деньгам двигались']);
        }
        $pick = collect(self::options($deal))->firstWhere('who', $who) ?? throw ValidationException::withMessages(['requisites' => 'Нет такого варианта']);
        if ($pick['gap']) {
            throw ValidationException::withMessages(['requisites' => $pick['gap']]);
        }
        // Уже выбрано то же самое — ни смены, ни записи (16.12.2026, сделка 595: окно письма не открывалось, шесть нажатий
        // «Р.О.С.» — шесть одинаковых строк в «Истории»).
        if ($deal->scheme_fixed_at && $deal->schemeOf() === $pick['scheme']) {
            return $deal;
        }
        $vendor = $deal->offer->vendor?->name ?? 'поставщику';
        $ourCar = $pick['scheme']->paysCar();

        // Одним целым: не сменилась схема — нет и метки «железно».
        return DB::transaction(function () use ($deal, $pick, $by, $vendor, $ourCar) {
            $deal = ($this->change)($deal, $pick['scheme'], $by, true, 'реквизиты '.$vendor, vat: $ourCar, fixed: true);
            $offer = $deal->offer;
            // Р.О.С. — с НДС автоматически, рукой: письмо «без НДС» потом не перебьёт (`SupplierVat::beatsHuman` у выбранной сделки молчит).
            if ($ourCar && ($offer->supplier_vat_source !== 'human' || (int) $offer->supplier_vat === 0)) {
                app(UpdateOffer::class)($offer, ['supplier_vat' => (int) $offer->supplier_vat ?: 22, 'supplier_vat_source' => 'human', 'supplier_vat_at' => now()],
                    $by, ['why' => 'Реквизиты '.$pick['title'].' '.$vendor]);
            }
            $offer->log(OfferEventType::Note, $by, ['text' => 'Реквизиты для счёта '.$vendor.': '.($ourCar ? $pick['title'] : 'покупателя '.$pick['title'])]);

            return $deal->fresh(['offer']);
        });
    }
}
