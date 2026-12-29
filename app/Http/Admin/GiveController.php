<?php

namespace App\Http\Admin;

use App\Billing\Vat;
use App\Garage\Actions\GarageToDeal;
use App\Garage\Actions\HandOverGarage;
use App\Mail\LetterPrompt;
use App\Offers\Actions\Give;
use App\Offers\Actions\RefuseDeal;
use App\Offers\Actions\UpdateOffer;
use App\Offers\Bid;
use App\Offers\Deal;
use App\Offers\DealScheme;
use App\Offers\Giving;
use App\Offers\Offer;
use App\Offers\Selling;
use App\Support\Ago;
use App\Support\Money;
use App\Users\User;
use App\Workflow\Actions\SkipLetter;
use App\Workflow\Position;
use App\Workflow\Stage;
use App\Workflow\Track;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Шторка «Отдать» (`x-offer.give-sheet`, 18.10.2026): одна на «Отдать…» из «Действий» и «···», «В гараж» карточки
 * «Без продажной цены», «Принять» и «Отдать» у подтверждения. Ответ один: тост, строка уходит (`OfferController::gone`), окно
 * остаётся на машине — она уже в сделке или гараже (`detail#staying`, 22.11.2026). Этап, на который встала сделка, просит
 * письмо вендору — тогда в шторке две кнопки: «и написать письмо» (редактор над той же машиной, окно не уходит,
 * `detail-hold`) или «без письма» (`SkipLetter`); «Отдать» другому — письма нет: вендору о покупке уже писали.
 */
class GiveController
{
    public function store(Request $request, Offer $offer, Give $give)
    {
        $by = $request->user();
        // До сделки отдаёт и модератор с галкой продажи (29.12.2026, `Selling::gives`), подтверждение пришло — словами, а не 404.
        if (! $by->canManageCrm() && ! self::handsOver($by, $offer)) {
            abort_unless($by->canSell() && $offer->isEditableBy($by), 404);
            Selling::assertGives($by, $offer);
        }

        return $this->give($request, $offer, null, $give);
    }

    public function accept(Request $request, Bid $bid, Give $give)
    {
        self::guard($request->user(), $bid->offer);

        return $this->give($request, $bid->offer, $bid, $give);
    }

    /**
     * Модератор передаёт только идущую сделку или гаражную (08.12.2026, владелец: «передавать сделку другому менеджеру — у модераторов
     * как у админов»); принять подтверждение из продажи — админ.
     */
    public static function guard(User $by, Offer $offer): void
    {
        abort_unless($by->canManageCrm() || self::handsOver($by, $offer), 404);
    }

    public static function handsOver(?User $by, Offer $offer): bool
    {
        return (bool) $by?->canEditDeals() && ($offer->deal()->active()->exists() || $offer->garageCar()->exists());
    }

    /**
     * «Передать…» гаражную машину другому держателю без отмены сделки (19.11.2026, `HandOverGarage`): кому — менеджер,
     * покупатель с гаражом (с его ценой) или «Себе».
     */
    public function holder(Request $request, Offer $offer, HandOverGarage $hand)
    {
        self::guard($request->user(), $offer);
        $car = $offer->garageCar()->firstOrFail();
        $request->merge(['buyer_price' => blank($request->input('buyer_price')) ? null : Money::rubles($request->input('buyer_price'))]);
        $data = $request->validate([
            'whom' => ['required', Rule::in(['manager', 'buyer', 'self'])],
            'manager_id' => [Rule::requiredIf($request->input('whom') !== 'self'), 'nullable', 'integer', 'exists:users,id'],
            'buyer_price' => ['nullable', 'integer', 'min:1'],
            // Вывоз и слово новому (03.12.2026): строки «Где ТС», «Когда», «Везёт», «Сообщение» шторки.
            'pickup' => ['nullable', Rule::in(Giving::PICKUP)],
            'where' => ['nullable', Rule::in(array_keys(Giving::WHERE))],
            'arrived_at' => ['nullable', 'date', 'before_or_equal:now'],
            'note' => ['nullable', 'string', 'max:1000'],
        ], ['manager_id.required' => 'Кому передать', 'arrived_at.before_or_equal' => 'Не позже, чем сейчас']);
        $to = $data['whom'] === 'self' ? null : User::findOrFail($data['manager_id']);
        $same = $to && $to->id === $car->manager_id;
        $carry = isset($data['pickup']) || isset($data['where'])
            ? ['pickup' => $data['pickup'] ?? 'later', 'where' => $data['where'] ?? 'owner', 'at' => isset($data['arrived_at']) ? Carbon::parse($data['arrived_at']) : null]
            : null;
        // Кто платит поставщику — не спрашиваем (03.12.2026): правилом `Offer::garagePayerFor` в `HandOverGarage`.
        $hand($car, $to, $data['buyer_price'] ?? null, $request->user(), $carry, $data['note'] ?? null, $request->boolean('low_ok'));
        if ($same) {
            return back()->with('toast', 'Условия гаража изменены');
        }

        return back()->with('toast', $to ? 'Передана: '.$to->shortName() : 'Взяли под себя');
    }

    private function give(Request $request, Offer $offer, ?Bid $bid, Give $give)
    {
        $request->merge(array_map(fn ($v) => blank($v) ? null : Money::rubles($v), $request->only(['amount', 'commission', 'owner_price', 'buyer_price', 'cost', 'car_price'])));
        $garage = $bid ? $bid->isGarage() : $request->input('to') === 'garage';
        $amount = $bid ? $bid->amount : ($request->integer('amount') ?: null);
        // НДС поставщика не указан — окно спрашивает «С НДС | Без НДС» без отметки (04.12.2026, владелец: «Спрашивать НДС»;
        // прежде схема вставала молча по «без НДС», а «Продажа» писала «без НДС», хотя его никто не выбирал).
        // С 07.12.2026 (владелец: «если определили, всё равно надо, чтоб нажали») — спрашиваем всегда, кроме вписанного руками.
        $vatAsk = ! $garage && $offer->supplier_vat_source !== 'human';
        $data = $request->validate([
            // «Неизвестен» (07.12.2026, владелец: зелёная «не нажималась», пока НДС не выбран) — предложение не трогаем, схема по нему.
            'supplier_vat' => [Rule::requiredIf($vatAsk), 'nullable', Rule::in([...array_map('strval', Vat::RATES), 'unknown'])],
            'to' => ['nullable', Rule::in(['deal', 'garage'])],
            'manager_id' => ['nullable', 'integer', 'exists:users,id'],
            'amount' => ['nullable', 'integer', 'min:1'],
            'commission' => ['nullable', 'integer', 'min:0', 'max:'.max(0, (int) $amount)],
            'scheme' => ['nullable', Rule::enum(DealScheme::class)],
            // По ДКП — что покупатель отдаст страхователю: меньше цены менеджеру, иначе подбору не из чего.
            'owner_price' => ['nullable', 'integer', 'min:1', 'max:'.max(1, (int) $amount)],
            'buyer_price' => ['nullable', 'integer', 'min:1'],
            // Закупочная менеджера в сделке — правит админ при принятии (`Giving::cost`), гаражной её не вписывают.
            'cost' => ['nullable', 'integer', 'min:1'],
            // Счёт за ТС шкалой «в счёт | ссылкой» (`x-deal.invoice-split`, 18.12.2026): только тронутая, проверка — `Deal::carPriceFor`.
            'car_price' => ['nullable', 'integer', 'min:0'],
            'pickup' => ['nullable', Rule::in(Giving::PICKUP)],
            'where' => ['nullable', Rule::in(array_keys(Giving::WHERE))],
            'arrived_at' => ['nullable', 'date', 'before_or_equal:now'],
            // «Не снимать с продажи» (`x-offer.keep-selling`): сколько ещё часов остальные видят машину.
            'keep_hours' => ['nullable', 'required_if_accepted:keep', 'integer', 'min:1', 'max:168'],
            // Подтверждение прежнего менеджера, когда отдают другому (`x-offer.give-previous`, 28.12.2026).
            'previous' => ['nullable', Rule::in(['reserve', 'decline'])],
        ], ['supplier_vat.required' => 'С НДС, без НДС или неизвестен', 'arrived_at.before_or_equal' => 'Не позже, чем сейчас',
            'keep_hours.required_if_accepted' => 'Сколько часов', 'keep_hours.integer' => 'Целое число часов',
            'keep_hours.min' => 'Хотя бы час', 'keep_hours.max' => 'Не больше недели']);
        // Дата — только когда ТС уже не у владельца: «Уже у …» в гараж или «Уже забрал» в сделку.
        $already = ($garage && ($data['where'] ?? null) === 'arrived') || (! $garage && ($data['pickup'] ?? null) === 'taken');
        $arrivedAt = $already && ! empty($data['arrived_at']) ? Carbon::parse($data['arrived_at']) : null;
        // «Кому → Менеджеру» без менеджера — не «взяли под себя» молча (19.10.2026): под себя — только явным «Себе».
        if ($garage && ! $bid && in_array($request->input('whom'), ['manager', 'buyer'], true) && empty($data['manager_id'])) {
            throw ValidationException::withMessages(['manager_id' => 'Кому отдаём']);
        }
        if ($request->input('whom') === 'self') {
            $data['manager_id'] = null;
            $data['pickup'] = 'us';
        }
        // Ответ про НДС пишется в предложение после всех переспросов; схема по умолчанию и «Точно?» — уже от ответа (копией).
        $vat = $vatAsk && is_numeric($data['supplier_vat'] ?? null) ? (int) $data['supplier_vat'] : null;
        // «Неизвестен», а ставка стояла сама (вендор, письмо, собственник) — человек её не подтвердил: сделка без неё, ставка снимается
        // (08.12.2026, ревью: иначе «Неизвестен» уводил на Р.О.С. по угаданным 22 %).
        $forget = $vatAsk && ($data['supplier_vat'] ?? null) === 'unknown' && $offer->supplier_vat !== null;
        $probe = match (true) {
            $vat !== null => (clone $offer)->forceFill(['supplier_vat' => $vat, 'prices_include_vat' => $vat > 0]),
            $forget => (clone $offer)->forceFill(['supplier_vat' => null, 'prices_include_vat' => false]),
            default => $offer,
        };
        $scheme = DealScheme::resolve($probe, DealScheme::tryFrom($data['scheme'] ?? ''));
        // Не та схема, что обычно у поставщика (03.11.2026: Land Cruiser 781R приняли «через ПРАЙМ», а договор напрямую) — переспросить.
        if (! $garage && ! $request->boolean('scheme_ok') && ($ask = DealScheme::unusual($probe, $scheme))) {
            throw ValidationException::withMessages(['scheme' => $ask, 'scheme_check' => '1']);
        }
        if (! $garage && $scheme->paysSelection() && ! isset($data['owner_price']) && ! $offer->owner_price && ! $offer->floor_price) {
            throw ValidationException::withMessages(['owner_price' => $scheme === DealScheme::OwnerDkp ? 'Сколько покупатель отдаёт страхователю по ДКП' : 'Сколько покупатель отдаёт страховой']);
        }
        $money = ['scheme' => $scheme, 'ownerPrice' => $data['owner_price'] ?? null, 'commission' => $data['commission'] ?? null,
            'pickup' => $data['pickup'] ?? null, 'where' => $data['where'] ?? 'owner', 'loss' => $request->boolean('loss'),
            'buyerPrice' => $data['buyer_price'] ?? null, 'arrivedAt' => $arrivedAt, 'carPrice' => $garage ? null : ($data['car_price'] ?? null),
            'cost' => ! $garage && $request->user()->isAdmin() ? ($data['cost'] ?? null) : null,
            // «Отдать… → Поручить параллельно» (07.11.2026): идущая остаётся, этому — параллельная; вывоз не трогаем.
            'parallel' => $bid && $request->boolean('parallel'),
            // Из «Отказ от сделки…» (`refuse[…]`) — отказавшегося в резерв не ставим.
            'keepPrevious' => ($data['previous'] ?? 'reserve') === 'reserve' && ! $request->filled('refuse.why')];
        if ($money['parallel']) {
            $money['pickup'] = null;
        } elseif ($request->boolean('keep')) {
            $money['keepUntil'] = now()->addHours((int) $data['keep_hours']);
        }
        $giving = $bid ? Giving::bid($bid, ...$money)
            : new Giving($offer, isset($data['manager_id']) ? User::find($data['manager_id']) : null, $garage, $amount, ...$money);

        // Тем же путём, что «Цены с НДС» редактора (`OfferRequest`, `fields/vat-check`): рукой, с записью в «Историю», до `Give`.
        if ($vat !== null || $forget) {
            app(UpdateOffer::class)($offer, ['supplier_vat' => $vat, 'supplier_vat_source' => $vat === null ? null : 'human', 'supplier_vat_message_id' => null,
                'supplier_vat_at' => $vat === null ? null : now(), 'supplier_vat_note' => null],
                $request->user(), ['why' => ($bid ? 'При принятии подтверждения' : 'При передаче в сделку').($vat === null ? ': НДС неизвестен' : '')]);
        }
        $handOver = $offer->deal()->exists();
        // Отдают из «Отказ от сделки…» (03.12.2026, `RefuseDeal`): причина едет с формой (`refuse[…]`) — у прежней сделки.
        $refuse = ! $money['parallel'] ? RefuseDeal::input($request) : null;
        $previous = $refuse && RefuseDeal::allows($offer, $request->user()) ? $offer->deal()->first() : null;
        $before = $this->stageId($offer);
        // Машина в гараже — «Передать… → В сделку» (`GarageToDeal`, 19.11.2026): строка гаража снимается, закупочная по
        // умолчанию — гаражной плюс наши расходы.
        $car = ! $garage && ! $bid ? $offer->garageCar()->first() : null;
        if ($car && $giving->cost === null) {
            $giving = new Giving($offer, $giving->manager, false, $amount, ...['cost' => GarageToDeal::cost($car)] + $money);
        }
        $deal = $car ? app(GarageToDeal::class)($giving, $request->user()) : $give($giving, $request->user());
        if ($previous && ($previous = $previous->fresh()) && ! $previous->isActive()) {
            app(RefuseDeal::class)->mark($previous, $request->user(), $refuse);
        }
        if ($deal->isParallel()) {
            return back()->with('toast', 'Поручили параллельно: '.$deal->buyer?->shortName());
        }

        return $this->done($request, $offer, $deal, $handOver ? null : $before, $handOver);
    }

    private function done(Request $request, Offer $offer, Deal $deal, ?int $before, bool $handOver)
    {
        $after = $before ? $this->stageId($offer) : null;
        $letter = $after && $after !== $before ? $offer->fresh()->vendorLetterUrl(Stage::find($after)) : null;
        $who = $deal->buyer?->shortName();
        $toast = match (true) {
            $handOver => 'Отдали: '.$who,
            $deal->isGarage() => $who ? 'В гараж: '.$who : 'В гараж, взяли под себя',
            default => 'В сделку: '.$who.', '.Money::rub($deal->amount),
        };
        if ($request->boolean('keep') && ($fresh = $offer->fresh())->showsDealAsOpen()) {
            $toast .= ', в продаже до '.Ago::at($fresh->deal_show_until, true, words: false);
        }
        // Писать ли поставщику, выбирают кнопкой самой шторки (18.11.2026, владелец: «должен явно указывать — отправить письмо
        // или не отправлять, только тогда оно может в следующую вкладку переехать»; `x-offer.give-foot`).
        // «Без письма» — шаг закрыт как «сообщили сами», дальше обычный ответ: строка ушла, окно — на машине, уже сделкой
        // (`staying`).
        if ($letter && $request->input('letter') === 'skip') {
            try {
                app(SkipLetter::class)($offer->fresh(), $request->user());
            } catch (ValidationException) {
                // Шаг письма уже не ждёт — закрывать нечего.
            }
            $letter = null;
        }
        // С письмом — окно машины стоит на месте (`detail-hold`), пока открыт редактор: прежний ответ «строка ушла, окно — к
        // следующей» закрывал окно машины, а с ним и письмо над ним (в журнале прода `letter-closed` по 4–7 раз в день).
        // Письмо — из очереди человека на сервере (`LetterPrompt`), не из сессии: метку сессии съедал соседний запрос.
        // Без выбора (форма со старой страницы) — прежний вопрос «писать / не отправлять».
        if ($letter) {
            $request->input('letter') === 'write'
                ? LetterPrompt::push($request->user(), $letter.'&then=close')
                : LetterPrompt::ask($request->user(), $offer, $letter.'&then=close');

            return back()->with('toast', $toast)->with('detail-hold', true);
        }

        // Шторки «Отдано: …» со ссылкой больше нет (16.11.2026, владелец: «бесполезная, её не надо открывать»; она же ждала окно
        // письма и вставала вместо редактора) — ссылка тому, кому отдали, строкой «Ссылка» в окне машины (`x-deal.person-link`).
        return back()->with('toast', $toast)->with(OfferController::gone($request, $offer));
    }

    /** Этап продажи предложения — только номер: сравнить до и после. */
    private function stageId(Offer $offer): ?int
    {
        return Position::where('offer_id', $offer->id)->where('track', Track::Sale)->value('stage_id');
    }
}
