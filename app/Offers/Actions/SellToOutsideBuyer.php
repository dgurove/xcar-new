<?php

namespace App\Offers\Actions;

use App\Billing\Actions\SaveBuyerData;
use App\Billing\Party;
use App\Billing\PartyKind;
use App\Logistics\Actions\Cancel;
use App\Logistics\Transport;
use App\Logistics\TransportState;
use App\Offers\Deal;
use App\Offers\DealContract;
use App\Offers\DealScheme;
use App\Offers\Offer;
use App\Offers\OfferEventType;
use App\Offers\OfferState;
use App\Support\Money;
use App\Support\Phone;
use App\Users\Actions\AddPerson;
use App\Users\Actions\IssueInvite;
use App\Users\User;
use App\Workflow\Actions\EnterStage;
use App\Workflow\Track;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Сделка с покупателем поставщика или аукциона (30.11.2026, владелец по 5303/2026: «даже если поставщик назвал своего покупателя,
 * даже если отдали на аукцион — всё через нас, как в сделке: счёт выставляем мы, оплата через ПРАЙМ»; «формально менеджер — это
 * Совком, они по почте пишут нам реквизиты»): сделка без менеджера (`deals.via` — `supplier` | `auction`, `Deal::viaSupplier`),
 * схема ПРАЙМ, сумма — договора комиссии (закупочная), без вознаграждения и подбора, покупатель по договору — заведённый сотрудником, как «под себя»; дальше обычный путь сделки вендора с получения
 * (`Workflow::dealEntry`): шаги менеджера ждут поставщика и проводит их сотрудник по его письмам, счёт и ДКП встают сами
 * (`SyncDealInvoices`) и уходят поставщику письмом. Машину забирает покупатель: наш вывоз, что ещё не везут, снимается.
 */
final class SellToOutsideBuyer
{
    public function __construct(private EnterStage $enter, private ChangeOfferState $state, private Cancel $cancel) {}

    /** Можно ли: вендор по комиссии, сделки и гаража у машины нет, машина ещё не выдана. */
    public static function allows(Offer $offer, ?User $by = null): bool
    {
        return ($by === null || $by->canEditDeals())
            && (bool) $offer->vendor?->isCommission()
            && in_array($offer->state, [OfferState::Draft, OfferState::Gallery, OfferState::Open, OfferState::Sold], true)
            && ! $offer->deal()->exists() && ! $offer->garageCar()->exists();
    }

    public static function rules(): array
    {
        return [
            'buyer_kind' => ['required', Rule::in(['person', 'company'])],
            'buyer_name' => ['required', 'string', 'max:200'],
            'buyer_phone' => ['nullable', 'string', 'max:40'],
            'buyer_inn' => ['nullable', 'regex:/^\s*(\d\s*){10}(\d\s*\d\s*)?$/'],
        ];
    }

    public static function messages(): array
    {
        return ['buyer_name.required' => 'Кто покупатель', 'buyer_inn.regex' => '10 или 12 цифр'];
    }

    /** @param  'supplier'|'auction'  $via */
    public function __invoke(Offer $offer, User $by, array $data, string $via): Deal
    {
        // Счёт — на сумму договора комиссии (30.11.2026, владелец: «абсолютно такой же процесс, только сумма счёта равна сумме
        // договора комиссии, никакого вознаграждения и услуг подбора»): цена сделки — закупочная, подбора нет (`Deal::selectionBase` = 0).
        $price = $offer->floor_price ? (int) $offer->floor_price : null;
        if (! $price) {
            throw ValidationException::withMessages(['offer' => 'Сначала закупочная — сумма договора комиссии']);
        }
        if (filled($data['buyer_phone'] ?? null) && ! Phone::normalize($data['buyer_phone'])) {
            throw ValidationException::withMessages(['buyer_phone' => 'Телефон в формате +7']);
        }

        return DB::transaction(function () use ($offer, $by, $data, $via, $price) {
            $offer = Offer::whereKey($offer->id)->lockForUpdate()->firstOrFail();
            if (! self::allows($offer, $by)) {
                throw ValidationException::withMessages(['offer' => 'Оформить сделку с покупателем сейчас нельзя']);
            }
            $buyer = $this->buyer($data, $by);
            $deal = new Deal(['offer_id' => $offer->id, 'buyer_id' => null, 'amount' => $price, 'cost' => $price, 'share' => 0, 'commission' => 0,
                'scheme' => DealScheme::Prime, 'via' => $via, 'buyer_party_id' => $buyer->party_id]);
            $deal->setRelation('offer', $offer)->save();
            DealContract::for($deal)->update(['buyer_user_id' => $buyer->id]);

            // Забирает покупатель — наш вывоз, что ещё не везут, не нужен.
            if (($t = Transport::openFor($offer)) && $t->isPickup() && in_array($t->state, [TransportState::New, TransportState::Assigned, TransportState::Agreed, TransportState::Logist], true)) {
                ($this->cancel)($t, $by, $via === 'auction' ? 'Забирает покупатель аукциона' : 'Забирает покупатель поставщика');
            }
            $offer->log(OfferEventType::Note, $by, ['text' => Deal::VIA[$via].': '.$buyer->name.', '.Money::rub($price)]);
            if ($offer->state !== OfferState::Sold) {
                $offer = ($this->state)($offer->fresh(), OfferState::Sold, $by, followRoute: false);
            }
            // Путь сделки вендора — с того шага, куда ведёт принятое подтверждение (получение).
            $entry = $offer->vendor?->workflow(Track::Sale)?->dealEntry($deal->fresh());
            if ($entry) {
                ($this->enter)($offer->fresh(), $entry, $by);
            }

            return $deal->fresh();
        });
    }

    /** Покупатель по договору — заведённый сотрудником, как «под себя» (`SaveDealContract::fromDraft`): с контрагентом формы. */
    private function buyer(array $data, User $by): User
    {
        $company = ($data['buyer_kind'] ?? 'person') === 'company';
        $name = trim(preg_replace('/\s+/u', ' ', (string) $data['buyer_name']));
        $inn = preg_replace('/\D+/', '', (string) ($data['buyer_inn'] ?? '')) ?: null;
        $phone = Phone::normalize($data['buyer_phone'] ?? null);
        $party = Party::create(['kind' => $company ? PartyKind::Company : PartyKind::Person, 'name' => $name, 'inn' => $inn, 'phone' => $phone]);
        [$first, $last] = $company ? [$name, ''] : (SaveBuyerData::nameParts($name) ?? [$name, '']);
        // Входа на сайт ему не нужно: телефон — у контрагента (у человека он мог бы быть занят другим аккаунтом).
        [$user] = app(AddPerson::class)(fn () => app(IssueInvite::class)->buyer($by),
            ['first_name' => mb_substr($first, 0, 60), 'last_name' => mb_substr($last, 0, 60)], contact: true);
        $user->update(['party_id' => $party->id]);

        return $user;
    }
}
