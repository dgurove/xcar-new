<?php

namespace App\Http\Admin;

use App\Offers\Actions\AnswerReprice;
use App\Offers\Actions\ApplyReprice;
use App\Offers\Actions\DismissReprice;
use App\Offers\Actions\PublishDeal;
use App\Offers\Actions\UpdateDealMoney;
use App\Offers\Actions\UpdateOffer;
use App\Offers\AudienceRules;
use App\Offers\Binding;
use App\Offers\Offer;
use App\Offers\SaleCity;
use App\Offers\OfferEventType;
use App\Offers\OfferState;
use App\Offers\PriceGuard;
use App\Offers\Reprice;
use App\Offers\RepriceAsk;
use App\Offers\Slots;
use App\Support\Ago;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Плашка и шторка «Переоценка» (`x-offer.reprice`, 28.10.2026): применить с решением по каждому подтвердившему или отклонить. */
class RepriceController
{
    public function apply(Request $request, Offer $offer, Reprice $reprice, ApplyReprice $apply)
    {
        abort_unless($reprice->offer_id === $offer->id, 404);
        $request->merge(array_map(fn ($v) => blank($v) ? null : Money::rubles($v), $request->only(['price', 'publish_price', 'asking_price', 'min_bid_price', 'commission', 'deal_amount'])));
        $data = $request->validate([
            'price' => ['required', 'integer', 'min:1'],
            'publish_price' => ['nullable', 'integer', 'min:1'],
            'asking_price' => ['nullable', 'integer', 'min:1'],
            'min_bid_price' => ['nullable', 'integer', 'min:1'],
            'commission' => ['nullable', 'integer', 'min:0'],
            'deal_amount' => ['nullable', 'integer', 'min:1'],
            'bids' => ['array'],
            'bids.*' => [Rule::in([ApplyReprice::KEEP, ApplyReprice::UPDATE, ApplyReprice::ASK])],
            'deal' => ['nullable', Rule::in([ApplyReprice::KEEP, ApplyReprice::UPDATE, ApplyReprice::ASK])],
            'show_all' => ['boolean'],
            'show_until' => ['nullable', 'date', 'after:now'],
            'audience_rules' => ['nullable', 'json'],
        ], ['price.required' => 'Новая закупочная', 'show_until.after' => 'Срок публикации уже прошёл']);
        // Цена продажи — в любом состоянии (04.11.2026, владелец: «старая цена продажи ниже новой закупочной»): в сделке по
        // ней машину увидят все, если показывать, пока менеджер думает.
        $prices = array_filter(array_intersect_key($data, array_flip(['asking_price'])));
        // Минимальная — как в «Ценах»: стёрли — снова по доле. Выше цены продажи — подтверждение по цене продажи не примется.
        if ($request->has('min_bid_price')) {
            $prices['min_bid_price'] = $data['min_bid_price'] ?? null;
            $asking = $prices['asking_price'] ?? $offer->asking_price;
            if ($prices['min_bid_price'] && $asking && $prices['min_bid_price'] > $asking) {
                throw ValidationException::withMessages(['min_bid_price' => 'Минимальная выше цены продажи']);
            }
        }
        // Открытое: новая закупочная против цены продажи — «Точно?» (`PriceGuard`), её правят тут же в шторке.
        if ($offer->state === OfferState::Open) {
            PriceGuard::assertPrices($prices['asking_price'] ?? $offer->asking_price, $data['price'], $request->boolean('price_ok'));
        }
        // Пока менеджер сделки думает — опубликовать для других (`PublishDeal`): тот же срок и «Кому», что в шторке публикации.
        $publish = null;
        if (($data['deal'] ?? null) === ApplyReprice::ASK && $request->boolean('show_all')) {
            // Другим — по цене продажи, а она не ниже новой закупочной (20.12.2026, «железное правило»).
            $askingNow = (int) ($prices['asking_price'] ?? $offer->asking_price);
            if (\App\Offers\Margin::below($askingNow, (int) $data['price'])) {
                throw ValidationException::withMessages(['asking_price' => \App\Offers\Margin::belowText($askingNow, (int) $data['price'])]);
            }
            $until = filled($data['show_until'] ?? null) ? Carbon::parse($data['show_until']) : Binding::clampClose($offer, Slots::closeFor(now(), 7));
            if ($error = Binding::closeError($offer, $until)) {
                throw ValidationException::withMessages(['show_until' => $error]);
            }
            $publish = ['rules' => json_decode((string) ($data['audience_rules'] ?? ''), true) ?: [], 'until' => $until];
            // До переоценки, а не после: публикация идёт вслед за ней, и «никому» не должно оставить переоценку применённой наполовину.
            if (AudienceRules::nobody($publish['rules'] ?: AudienceRules::everyone())) {
                throw ValidationException::withMessages(['audience_rules' => 'Нужно выбрать, кому показывать']);
            }
        }
        // Вознаграждение сделки — поле шторки (13.11.2026): поменяли — `UpdateDealMoney` вслед за переоценкой, одной транзакцией.
        $deal = $request->has('commission') ? $offer->costDeal() : null;
        $commission = isset($data['commission']) ? (int) $data['commission'] : null;
        $reward = $deal && $deal->moneyEditable() && $commission !== $deal->commission;
        // Потолок — сумма сделки, и только у вознаграждения в сумме: сверху оно к ней прибавляется (`Deal::rewardOnTop`).
        if ($reward && $commission !== null && $deal->amount !== null && ! $deal->rewardOnTop() && $commission > $deal->salePrice()) {
            throw ValidationException::withMessages(['commission' => 'Не больше суммы сделки '.Money::rub($deal->salePrice())]);
        }
        DB::transaction(function () use ($apply, $reprice, $request, $data, $prices, $publish, $reward, $deal, $commission) {
            $apply($reprice, $request->user(), $data['price'], $data['bids'] ?? [], $data['deal'] ?? null, $prices, $publish,
                ($data['deal'] ?? null) === ApplyReprice::UPDATE ? ($data['deal_amount'] ?? null) : null);
            if ($reward && ($deal = $deal->fresh()) && $deal->isActive()) {
                app(UpdateDealMoney::class)($deal, $request->user(), $commission);
            }
        });

        return back(fallback: "/offers/{$offer->number}")->with('toast', 'Переоценка применена');
    }

    /** «Закупочная менеджера» после переоценки: «Как было» | «По переоценке» (`x-offer.reprice-cost`, 07.12.2026). */
    public function dealCost(Request $request, \App\Offers\Deal $deal, \App\Offers\Actions\SwitchRepriceCost $switch)
    {
        $choice = $request->validate(['choice' => ['required', Rule::in([\App\Offers\Actions\SwitchRepriceCost::KEEP, \App\Offers\Actions\SwitchRepriceCost::UPDATE])]])['choice'];
        $switch($deal, $choice, $request->user());

        return back(fallback: '/offers/'.$deal->offer->number)->with('toast', 'Сохранено');
    }

    /**
     * Новая цена после переоценки (10.11.2026): за менеджера (он сказал устно) — цена, «согласен» / «отказался» на наше
     * контрпредложение, отказ; наше решение по названной им цене — принять, контрпредложение, отказать.
     */
    public function answer(Request $request, Offer $offer, RepriceAsk $ask, AnswerReprice $answer)
    {
        abort_unless($ask->offer_id === $offer->id, 404);
        $by = $request->user();
        $do = $request->input('do', $request->has('agree') && ! $request->boolean('agree') ? 'decline' : 'price');
        $rub = fn (string $key) => Money::rubles($request->validate([$key => 'required'])[$key]);
        $offered = $ask->isOffered();
        if ($do === 'accept') {
            $answer->accept($ask, $by);
            $toast = 'Цена принята';
        } elseif ($do === 'counter') {
            $answer->counter($ask, $rub('counter_price'), $by);
            $toast = 'Контрпредложение отправлено';
        } elseif ($do === 'agree_cost') {
            $answer->agreeCost($ask, $by);
            $toast = 'За менеджера: согласен на новую закупочную';
        } elseif ($do === 'agree') {
            $answer->agree($ask, $by);
            $toast = 'За менеджера: согласен';
        } elseif ($do === 'refuse') {
            $answer->refuseCounter($ask, $by);
            $toast = 'За менеджера: не согласен с контрпредложением';
        } elseif ($do === 'decline') {
            $answer->decline($ask, $by);
            $toast = $offered ? 'Отказали менеджеру' : 'За менеджера: отказался';
        } else {
            $answer->offer($ask, $price = $rub('reprice_price'), $by);
            $toast = 'За менеджера: цена '.Money::rub($price);
        }

        return back(fallback: "/offers/{$offer->number}")->with('toast', $toast);
    }

    /**
     * «Опубликовать для других менеджеров» из «⋯» идущей сделки и гаражной (12.11.2026, владелец: машина в сделке у менеджера,
     * а начальник хочет показать её остальным; потом — «всем, кроме»): кому — правила «кто → когда», как волны предложения,
     * и срок приёма, не позже обязывающего, сверху — заявленная и цена продажи предложения. Идёт — та же шторка правит всё это
     * (`PublishDeal`).
     */
    public function publish(Request $request, Offer $offer, PublishDeal $publish, UpdateOffer $update)
    {
        $request->merge(array_map(fn ($v) => blank($v) ? null : Money::rubles($v), $request->only(['publish_price', 'asking_price', 'min_bid_price'])));
        $request->has('min_bid_share') && $request->merge(['min_bid_share' => blank($request->input('min_bid_share')) ? null : str_replace(',', '.', trim((string) $request->input('min_bid_share')))]);
        $data = $request->validate(['until' => ['required', 'date', 'after:now'], 'audience_rules' => ['nullable', 'json'],
            'publish_price' => ['nullable', 'integer', 'min:1'], 'asking_price' => ['required', 'integer', 'min:1'],
            'min_bid_price' => ['nullable', 'integer', 'min:1'], 'min_bid_share' => ['nullable', 'numeric', 'between:0,1']],
            ['until.required' => 'До когда', 'until.after' => 'Срок уже прошёл', 'asking_price.required' => 'Нужна цена продажи']);
        $until = Carbon::parse($data['until']);
        $offer->loadMissing('deal');
        if (! PublishDeal::allows($offer)) {
            throw ValidationException::withMessages(['until' => 'Опубликовать для других можно только ТС в идущей сделке']);
        }
        if ($error = Binding::closeError($offer, $until)) {
            throw ValidationException::withMessages(['until' => $error]);
        }
        $running = $offer->showsDealAsOpen();
        // Новая публикация — «Кому» обязательно (16.11.2026, владелец: «Всем» не выбирается само, сначала вопрос «Кому?»).
        if (! $running && blank($data['audience_rules'] ?? null)) {
            throw ValidationException::withMessages(['audience_rules' => 'Нужно выбрать, кому показывать']);
        }
        // Цены — предложения, не сделки (12.11.2026, начальник): их видят те, кому публикуем; сделку держат `deals.amount` и
        // `deals.cost`. Закупочная не правится — значит, и переоценки нет. Под вопросом против закупочной — «Точно?»: при
        // публикации и когда цену продажи поменяли, а не при каждой правке «Кому» (шторка — `data-price-guard-changed`).
        if (! $running || $data['asking_price'] !== $offer->asking_price) {
            PriceGuard::assertPrices($data['asking_price'], $offer->floor_price, $request->boolean('price_ok'));
        }
        // Заявленная стоит в поле числом (серая подсказка читалась как выключенное поле): не трогали расчёт от закупочной — пусто,
        // заявленная и дальше идёт за закупочной.
        $declared = $data['publish_price'] ?? null;
        if ($offer->publish_price === null && $declared === Offer::declaredFrom($offer->floor_price)) {
            $declared = null;
        }
        // Город продажи (`x-offer.sale-city`, 14.11.2026) — тоже предложения: его видят те, кому публикуем.
        // Минимальная и доля (16.11.2026) — тоже предложения: пусто — по доле между заявленной и продажной.
        $mins = array_intersect_key($data, array_flip(['min_bid_price', 'min_bid_share']));
        isset($mins['min_bid_share']) && $mins['min_bid_share'] = (float) $mins['min_bid_share'];
        $prices = array_filter(['publish_price' => $declared, 'asking_price' => $data['asking_price']] + $mins,
            fn ($v, $k) => $v != $offer->{$k} || ($v === null) !== ($offer->{$k} === null), ARRAY_FILTER_USE_BOTH) + (SaleCity::input($request, $offer) ?? []);
        // Одной транзакцией: «Выберите, кому показывать» откатывает и цены.
        DB::transaction(function () use ($offer, $prices, $update, $publish, $data, $until, $request) {
            if ($prices) {
                $update($offer, $prices, $request->user(), ['why' => 'Публикация для других менеджеров']);
            }
            $publish($offer, json_decode((string) ($data['audience_rules'] ?? ''), true) ?: [], $until, $request->user());
        });

        return back(fallback: "/offers/{$offer->number}")->with('toast', $running ? 'Публикация изменена' : 'Опубликовано для других менеджеров до '.Ago::at($until, true, words: false));
    }

    public function unpublish(Request $request, Offer $offer, PublishDeal $publish)
    {
        $publish->stop($offer, $request->user());

        return back(fallback: "/offers/{$offer->number}")->with('toast', 'Публикация для других менеджеров снята');
    }

    /** «Ответили не письмом» (шаг «Переоценка», 04.11.2026): поставщику ответили по телефону или из своей почты. */
    public function answered(Request $request, Offer $offer, Reprice $reprice)
    {
        abort_unless($reprice->offer_id === $offer->id, 404);
        if (! $reprice->answered_at) {
            $reprice->update(['answered_at' => now(), 'answered_by' => $request->user()->id]);
            $offer->log(OfferEventType::Note, $request->user(), ['text' => 'Поставщику ответили про переоценку не письмом']);
        }

        return back(fallback: "/offers/{$offer->number}")->with('toast', 'Отмечено: поставщику ответили');
    }

    public function dismiss(Request $request, Offer $offer, Reprice $reprice, DismissReprice $dismiss)
    {
        abort_unless($reprice->offer_id === $offer->id, 404);
        $dismiss($reprice->setRelation('offer', $offer), $request->user());

        return back(fallback: "/offers/{$offer->number}")->with('toast', 'Переоценка отклонена');
    }
}
