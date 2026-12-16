<?php

namespace App\Offers\Actions;

use App\Notifications\RepriceAskNotice;
use App\Offers\Bid;
use App\Offers\Deal;
use App\Offers\DealContract;
use App\Offers\Offer;
use App\Offers\OfferEventType;
use App\Offers\Reprice;
use App\Offers\RepriceAsk;
use App\Support\Money;
use App\Users\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Применить переоценку (28.10.2026, владелец: «при переоценке спрашивать у тех, кто сейчас подтвердил, и в сделке —
 * оставить прежнюю цену закупа или обновить; это важно технически верно реализовать»). Под замком предложения, одной
 * транзакцией:
 * - закупочная — `UpdateOffer` (`repricing`), с причиной в истории; заодно заявленная и цена продажи из шторки;
 * - по каждому подтвердившему и по сделке админ выбирает сам, в любую сторону (03.11.2026, владелец: «автоматику убрать,
 *   про повышение тоже вручную спрашивать, как и про понижение»): «Оставить» — как было, молча (у старого подтверждения
 *   без своей закупочной она закрепляется прежней; у сделки новая ложится в `supplier_cost`, `UpdateDealCost`);
 *   «Обновить» — новая встаёт молча (`bids.cost`; у сделки `deals.cost`, у ДКП и «страховой напрямую» сумма страховой
 *   тоже, если стояла равной прежней, договор и неоплаченные счета перевыставляются — `SyncDealInvoices`); «Спросить» —
 *   вопрос менеджеру (`RepriceAsk`, только цифрами, ни слова письма), цена встанет после его «Согласен» (`AnswerReprice`);
 *   не видит разницы (заявленная вписана рукой, супер-покупатель) — «Спросить» значит «Обновить».
 *   По счёту сделки уже платили — только «Оставить».
 * Решение обязательно по каждому: без него — ошибка, ничего не меняется.
 */
final class ApplyReprice
{
    public const KEEP = 'keep';

    public const UPDATE = 'update';

    public const ASK = 'ask';

    /** Начало сообщения площадки о новой цене в чате машины (`tellInChat`). */
    public const CHAT_TEXT = 'Привет, новая цена';

    public function __construct(private UpdateOffer $update, private SyncDealInvoices $invoices, private PublishDeal $publish) {}

    /**
     * @param  array<int|string, string>  $bids  id подтверждения → keep | update | ask
     * @param  array{publish_price?: ?int, asking_price?: ?int, min_bid_price?: ?int}  $prices
     * @param  ?array{rules: array, until: CarbonInterface}  $publish  по сделке «Спросить» — пока менеджер думает,
     *                                                                 опубликовать машину для других менеджеров (`PublishDeal`, 04.11.2026): кому и до когда; null — нет
     * @param  ?int  $dealAmount  по сделке «Обновить» — новая сумма сделки, согласованная с менеджером (16.12.2026, Tank 300: «Обновить»
     *                            подняло закупочную выше суммы сделки, и вписать новую было негде); null — прежняя
     */
    public function __invoke(Reprice $reprice, User $by, int $price, array $bids, ?string $deal, array $prices = [], ?array $publish = null, ?int $dealAmount = null): void
    {
        $notify = [];
        $show = null;
        DB::transaction(function () use ($reprice, $by, $price, $bids, $deal, $prices, $publish, $dealAmount, &$notify, &$show) {
            $reprice = Reprice::whereKey($reprice->id)->lockForUpdate()->firstOrFail();
            $offer = Offer::whereKey($reprice->offer_id)->lockForUpdate()->firstOrFail();
            if (! $reprice->isPending()) {
                throw ValidationException::withMessages(['reprice' => 'Эту переоценку уже разобрали']);
            }
            ['bids' => $live, 'deal' => $liveDeal] = Reprice::affected($offer);
            $choices = $this->choices($live->all(), $bids, $liveDeal, $deal, $price, $dealAmount);

            $from = (int) $offer->floor_price;
            // Закупочная каждого — до записи новой: у старых подтверждений без своей (`bids.cost` пуст, до 15.10.2026) она
            // бралась от предложения, и «Оставить» после записи отдало бы им новую.
            $was = $live->mapWithKeys(fn (Bid $bid) => [$bid->id => (int) ($bid->cost ?? $from)]);
            // Оценочная из письма (Альфа) — вместе с закупочной, и когда в шторке выбрали «+5%» или вписали свою: оценочная —
            // факт письма. Закупочную оставили прежней — и оценочную не трогаем, иначе закупочная пересчиталась бы от неё.
            $value = $reprice->value !== null && $price !== $from ? ['value' => $reprice->value] : [];
            $data = ['floor_price' => $price] + $value + array_intersect_key($prices, array_flip(['publish_price', 'asking_price', 'min_bid_price']));
            // Цена продажи до и после — менеджеру в вопросе (было → стало парами, 10.11.2026).
            $asking = ['from' => $offer->asking_price === null ? null : (int) $offer->asking_price];
            ($this->update)($offer, $data, $by, ['why' => $reprice->why()] + ($value && $reprice->message?->date_at ? ['as_of' => $reprice->message->date_at] : []), repricing: true);
            $asking['to'] = ($a = $offer->fresh()->asking_price) === null ? null : (int) $a;

            // Прежние вопросы по этим подтверждениям и сделке гаснут: решается заново по новой переоценке.
            RepriceAsk::open()->where('offer_id', $offer->id)->update(['state' => RepriceAsk::VOID]);
            $people = [];
            foreach ($live as $bid) {
                if ($choices['bids'][$bid->id] !== self::KEEP && $was[$bid->id] !== $price) {
                    if ($choices['bids'][$bid->id] === self::ASK && ($ask = $this->ask($reprice, $offer, $bid, $was[$bid->id], $price, $asking))) {
                        $notify[] = $ask;
                        $people[] = $bid->user->shortName().', спросили '.Money::plain($was[$bid->id], sign: false).' → '.Money::plain($price);
                    } else {
                        $bid->update(['cost' => $price]);
                        $people[] = $bid->user->shortName().', '.Money::plain($was[$bid->id], sign: false).' → '.Money::plain($price);
                    }
                } else {
                    $bid->cost === null && $bid->update(['cost' => $was[$bid->id]]);
                    $people[] = $bid->user->shortName().', оставлена '.Money::plain($was[$bid->id]);
                }
            }
            if ($liveDeal) {
                $liveDeal = $liveDeal->fresh();
                $dealWas = (int) $liveDeal->cost;
                if ($choices['deal'] !== self::KEEP && $dealWas !== $price) {
                    if ($choices['deal'] === self::ASK && ($ask = $this->ask($reprice, $offer, $liveDeal, $dealWas, $price, $asking))) {
                        $notify[] = $ask;
                        $show = $publish ? $offer : null;
                        $people[] = 'сделка '.($liveDeal->buyer?->shortName() ?? '').', спросили '.Money::plain($dealWas, sign: false).' → '.Money::plain($price);
                    } else {
                        $this->updateDeal($liveDeal, $price, $by, $choices['deal'] === self::UPDATE ? $dealAmount : null);
                        $people[] = 'сделка '.($liveDeal->buyer?->shortName() ?? '').', '.Money::plain($dealWas, sign: false).' → '.Money::plain($price);
                    }
                } else {
                    $people[] = 'сделка '.($liveDeal->buyer?->shortName() ?? '').', оставлена '.Money::plain($dealWas);
                }
            }

            // Закупочная сделки до решения — чтобы «Как было» можно было вернуть потом (`SwitchRepriceCost`, 07.12.2026).
            $liveDeal && $choices['deal_was'] = $dealWas;
            $reprice->update(['state' => Reprice::APPLIED, 'to_price' => $price, 'choices' => $choices, 'decided_by' => $by->id, 'decided_at' => now()]);
            $offer->log(OfferEventType::Reprice, $by, ['reprice' => $reprice->id, 'state' => Reprice::APPLIED, 'from' => $from, 'to' => $price, 'people' => $people]);
            app(\App\Mail\Actions\ReadSettled::class)->message($reprice->message_id); // решили — письмо прочитано
        });
        foreach ($notify as $ask) {
            $ask->user->notify(new RepriceAskNotice($ask->load(['offer', 'deal'])));
            $this->tellInChat($ask);
        }
        $show && ($this->publish)($show->fresh(), $publish['rules'], $publish['until'], $by, 'Опубликовано для других, пока менеджер сделки думает');
    }

    /**
     * Подтверждение с открытым вопросом о закупочной приняли (`Give`) — вопрос переезжает на сделку: что менеджер видит,
     * считается заново (`RepriceAsk::shownFor` сделки); не видит — новая встаёт сразу, как при «Обновить» без вопроса.
     */
    public function carryToDeal(Bid $bid, Deal $deal, User $by, bool $costGiven): void
    {
        $ask = RepriceAsk::pending()->where('bid_id', $bid->id)->latest('id')->first();
        if (! $ask) {
            return;
        }
        if ($costGiven || (int) $deal->cost === $ask->to_price) {
            $ask->update(['state' => RepriceAsk::VOID]);

            return;
        }
        $shown = RepriceAsk::shownFor($deal->buyer, $deal, $deal->offer, (int) $deal->cost, $ask->to_price);
        if ($shown === null) {
            $ask->update(['state' => RepriceAsk::VOID]);
            $this->updateDeal($deal, $ask->to_price, $by);

            return;
        }
        $ask->update(['bid_id' => null, 'deal_id' => $deal->id, 'from_price' => (int) $deal->cost, 'shown_from' => $shown[0], 'shown_to' => $shown[1]]);
        $this->tellInChat($ask);
    }

    /**
     * Вопрос по сделке — и в чат машины менеджеру (04.12.2026, владелец: «нажал применить переоценку — в чат не пишет»; весь ход
     * сделки виден в чате): сообщение площадки «Привет, новая цена» и строкой ниже `phrase`, под ним «Ответить» на сделку к
     * карточке новой цены (`x-chat.reprice-keys`, `ask = reprice`). Пуша чата у него нет (`Notify::chat`): о вопросе уже сказал
     * `RepriceAskNotice`. После коммита: вопрос должен быть виден, когда сообщение придёт.
     */
    private function tellInChat(RepriceAsk $ask): void
    {
        if (! $ask->deal_id) {
            return;
        }
        $id = $ask->id;
        DB::afterCommit(function () use ($id) {
            $ask = RepriceAsk::with(['offer', 'user'])->find($id);
            if (! $ask?->isOpen() || ! $ask->offer?->chatOpenFor($ask->user)) {
                return;
            }
            app(\App\Chats\Actions\PlatformMessage::class)(app(\App\Chats\Actions\OpenChat::class)($ask->offer, $ask->user, greet: false),
                self::CHAT_TEXT."\n".$ask->phrase(), ask: 'reprice');
        });
    }

    /**
     * «Спросить» — вопрос тому, кто подтвердил или ведёт сделку, в любую сторону; null — он разницы не видит
     * (`RepriceAsk::shownFor`), цена встаёт сразу.
     */
    /** @param  array{from: ?int, to: ?int}  $asking  цена продажи до и после переоценки */
    private function ask(Reprice $reprice, Offer $offer, Bid|Deal $on, int $from, int $to, array $asking): ?RepriceAsk
    {
        $user = $on instanceof Bid ? $on->user : $on->buyer;
        $shown = RepriceAsk::shownFor($user, $on, $offer, $from, $to);
        if ($shown === null) {
            return null;
        }

        return RepriceAsk::create([
            'reprice_id' => $reprice->id, 'offer_id' => $offer->id, 'user_id' => $user->id,
            'bid_id' => $on instanceof Bid ? $on->id : null, 'deal_id' => $on instanceof Deal ? $on->id : null,
            'from_price' => $from, 'to_price' => $to, 'shown_from' => $shown[0], 'shown_to' => $shown[1],
            'state' => RepriceAsk::PENDING, 'due_at' => RepriceAsk::dueFrom(now()), 'asking_from' => $asking['from'], 'asking_to' => $asking['to'],
        ])->setRelation('user', $user);
    }

    /**
     * Решение по каждому из тех, кто сейчас подтвердил, и по сделке; кто подтвердил, пока шторка была открыта, — тоже должен
     * быть в решении, иначе отказ: админ его не видел.
     *
     * @param  list<Bid>  $live
     * @return array{bids: array<int, string>, deal: ?string}
     */
    private function choices(array $live, array $bids, ?Deal $liveDeal, ?string $deal, int $price, ?int $dealAmount): array
    {
        $out = ['bids' => [], 'deal' => null];
        foreach ($live as $bid) {
            $choice = $bids[$bid->id] ?? $bids[(string) $bid->id] ?? null;
            if (! in_array($choice, [self::KEEP, self::UPDATE, self::ASK], true)) {
                throw ValidationException::withMessages(['reprice' => 'Нужно решение по каждому, кто подтвердил: '.$bid->user->shortName()]);
            }
            $out['bids'][$bid->id] = $choice;
        }
        if ($liveDeal) {
            if (! in_array($deal, [self::KEEP, self::UPDATE, self::ASK], true)) {
                throw ValidationException::withMessages(['reprice' => 'Нужно решение по сделке: оставить прежнюю закупочную, обновить или спросить']);
            }
            if ($deal !== self::KEEP && ! $liveDeal->moneyEditable()) {
                throw ValidationException::withMessages(['reprice' => 'По счёту сделки уже платили, закупочную в ней можно только оставить']);
            }
            // «Обновить» не оставляет сумму сделки ниже новой закупочной (16.12.2026, Tank 300): нужна новая сумма или «Спросить».
            // Вознаграждение в сумме — из неё; сверху — к ней не относится.
            if ($deal === self::UPDATE && $liveDeal->amount !== null && ! $liveDeal->isGarage()) {
                $reward = $liveDeal->rewardOnTop() ? 0 : (int) $liveDeal->commission;
                $sum = $dealAmount ?? $liveDeal->salePrice();
                if ($sum - $reward < $price) {
                    throw ValidationException::withMessages(['deal_amount' => $dealAmount === null
                        ? 'Сумма сделки '.Money::rub((int) $liveDeal->salePrice()).' ниже новой закупочной: впишите новую сумму или «Спросить»'
                        : 'Сумма сделки ниже новой закупочной'.($reward ? ' и вознаграждения' : '').': не меньше '.Money::rub($price + $reward)]);
                }
            }
            $out['deal'] = $deal;
        }

        return $out;
    }

    /**
     * Сделка с новой закупочной: `cost`, сумма страховой у ДКП и «страховой напрямую» (если стояла равной прежней — значит,
     * её никто не вписывал отдельно), договор и счета. `supplier_cost` гаснет — закупочная поставщика и менеджера снова одна.
     */
    /** @param  ?int  $amount  новая цена подтверждения менеджера (ответ на вопрос, 10.11.2026); null — прежняя */
    public function updateDeal(Deal $deal, int $price, User $by, ?int $amount = null): void
    {
        $was = (int) $deal->cost;
        // Цена подтверждения — сумма сделки; вознаграждение сверху (`Deal::rewardOnTop`) остаётся сверху неё.
        $amountWas = $deal->salePrice();
        $deal->forceFill([
            'cost' => $price,
            ...($amount !== null ? ['amount' => Deal::totalFor($amount, $deal->commission, $deal->rewardOnTop())] : []),
            'supplier_cost' => null,
            'owner_price' => $deal->owner_price !== null && (int) $deal->owner_price === $was ? $price : $deal->owner_price,
        ])->save();
        $fresh = $deal->fresh();
        $fresh->contract && $fresh->contract->update(['price' => DealContract::priceFor($fresh)]);
        ($this->invoices)($fresh, $by);
        if ($amount !== null && $amount !== $amountWas) {
            // Подтверждение, по которому сделка, — та же цена: карточка «Сделка» в CRM показывает его сумму (10.11.2026, владелец:
            // «почему всё ещё 5 440 000» — сделке поставили 5 700 000, а подтверждение осталось прежним).
            $fresh->bid_id && Bid::whereKey($fresh->bid_id)->update(['amount' => $amount]);
            $fresh->offer->log(OfferEventType::Note, $by, ['text' => 'Цена подтверждения '.Money::plain((int) $amountWas, sign: false).' → '.Money::plain($amount).', '.($fresh->buyer?->shortName() ?? 'сделка')]);
        }
    }
}
