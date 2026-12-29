<?php

namespace App\Offers;

use App\Chats\Chat;
use App\Garage\Actions\HandOverGarage;
use App\Garage\Car as GarageCar;
use App\Garage\CarLine;
use App\Garage\CarState;
use App\Garage\GarageView;
use App\Offers\Actions\DropValuation;
use App\Offers\Actions\MarkContractSigned;
use App\Offers\Actions\MarkSoldDeal;
use App\Offers\Actions\PublishDeal;
use App\Offers\Actions\RefuseDeal;
use App\Offers\Actions\ReopenDeal;
use App\Offers\Actions\RestoreDeclined;
use App\Offers\Actions\ReturnToSale;
use App\Offers\Actions\SellAtAuction;
use App\Offers\Actions\TransferToAuction;
use App\Offers\Actions\UndoAuctionTransfer;
use App\Park\VehicleState;
use App\Support\Money;
use App\Support\OneCar;
use App\Users\Role;
use App\Users\User;
use App\Workflow\StepOffers;
use App\Workflow\Track;
use Illuminate\Support\Collection;

/**
 * Машина в CRM — одно решение на окно и страницу (11.11.2026, владелец: «единый модуль окна, чтобы изменение вносить в одном
 * месте»; было три окна — предложения, сделки, гаража — и редактор, каждый со своей выборкой, своими `@php` и своим меню).
 * Здесь: одна загрузка связей, этап машины, слово и число для шапки, что сейчас (плашки «Цены», «Приём», «что сейчас»),
 * дорожки «Продажа / Вывоз / третья», пункты меню действий, письма, чаты и документы. Окно (`admin/car/window`) и страница
 * (`admin/offers/edit`) берут одни и те же переменные (`vars`) и одни и те же куски; разница — только раскладка и то, что
 * окно короче (без «Истории», карточки «Чаты», «Фотографий»; поля ТС — до сделки).
 */
final class CarView
{
    public readonly bool $admin;

    /** Работает со сделками — админ и модератор (`canEditDeals`, 17.11.2026; решения по сделке — с 24.11.2026): сделка, гараж, ход, чаты; цены и продажа — `$admin`. */
    public readonly bool $deals;

    /** Сделка машины: идущая, иначе последняя состоявшаяся (`lastDeal`) — у админа. */
    public readonly ?Deal $deal;

    /** @var ?array<string, mixed> гараж (`GarageView`), если машина в гараже */
    public readonly ?array $garageView;

    public readonly ?GarageCar $garageCar;

    /** @var Collection<int, Chat> все чаты по машине с последним сообщением — пилюля окна, карточка сделки, «Чаты» страницы */
    public readonly Collection $chats;

    /** @var array<string, mixed> письма (`OfferFiles::letters`): messages, asks, stages, letters, dealLetters */
    public readonly array $letters;

    private array $vars = [];

    /** Окно открыли со строки прошлой сделки (отменённой или не последней) — окно о ней, а не о нынешней (12.11.2026). */
    public readonly bool $pastDeal;

    private function __construct(public readonly Offer $offer, public readonly User $user, public readonly bool $page, ?Deal $deal = null)
    {
        OneCar::mark($offer->id);
        $this->admin = $user->canManageCrm();
        $this->deals = $user->canEditDeals();
        $this->load();
        // Строка «Сделок» открывает окно своей сделки: «Закончены» — отменённая или прошлая, у машины уже другая (12.11.2026:
        // окно показывало нынешнее состояние машины без суммы, менеджера и договора той сделки).
        $this->pastDeal = $this->deals && $deal && ! $deal->isParallel() && $deal->id !== $offer->lastDeal?->id;
        $this->deal = $this->deals ? ($this->pastDeal ? $deal->setRelation('offer', $offer) : $offer->lastDeal) : null;
        $this->garageCar = $this->deals ? GarageCar::forOffer($offer) : null;
        $this->wire();
        $this->garageView = $this->garageCar ? GarageView::for($this->garageCar, $user) : null;
        // Предложение чатов — это же окно: без повторной выборки предложения и всех его файлов (`Chat::withLast` грузит их списку).
        $this->chats = $this->deals ? Chat::withLast()->without(['offer', 'offer.media'])->withCount('messages')->where('offer_id', $offer->id)
            ->orderByDesc('last_message_at')->get()->each(fn (Chat $c) => $c->setRelation('offer', $offer)) : collect();
        // Письма — с почтой CRM (`canCrmMail`): одна проверка на окно и страницу (было три — в виде, в контроллере и никакой).
        $this->letters = $user->canCrmMail() ? OfferFiles::letters($offer, $user) : ['letters' => 0, 'dealLetters' => 0, 'messages' => collect(), 'asks' => collect(), 'stages' => collect()];
        $this->decide();
    }

    public static function for(Offer $offer, User $user, bool $page = false, ?Deal $deal = null): self
    {
        return new self($offer, $user, $page, $deal);
    }

    /** Одна выборка на окно и страницу: модератору — поля, кадры и документы, подтверждений, сделки и маршрута он не видит. */
    private function load(): void
    {
        // Окно открывают и подгружают заранее соседям открытой строки — то, что нужно только странице (история, заявки парковки,
        // сводка показов), грузит только страница (12.11.2026).
        $this->offer->load(['settlement', 'media', 'vendor', ...($this->page ? ['car.events.user.vendor', ...User::withAvatar('car.events.user.media'), 'parkVehicle.requests'] : []), ...($this->deals ? [
            'bids.user', ...User::withAvatar('bids.user.media'), 'interests.user.manager', 'interests.placer', 'purchaseCar.purchase', 'purchaseCar.bids.user',
            'parkVehicle.yard', 'vendor.workflows', 'positions.stage.block', 'positions.stage.exits.to.block.stages',
            'positions.stage.workflow', 'deal.buyer',
            'openEstimates.user', ...User::withAvatar('openEstimates.user.media'), 'declinedEstimates.user', ...User::withAvatar('declinedEstimates.user.media'),
        ] : [])])->loadCount(['activeBids', 'interests', 'activeBids as garage_bids_count' => fn ($b) => $b->where('kind', BidKind::Garage)])
            ->loadMax('activeBids as top_bid', 'amount');
        if ($this->deals) {
            // Последняя сделка обычно и есть идущая — та же запись: не читать её и покупателя второй раз.
            $deal = $this->offer->deal;
            if ($deal && $deal->id === $this->offer->deal_id) {
                $this->offer->setRelation('lastDeal', $deal);
            }
            $this->offer->loadMissing(['lastDeal.buyer', 'lastDeal.bid', 'lastDeal.requirements.media']);
        }
    }

    /**
     * Связи между уже прочитанным — чтобы виды не читали ту же машину, сделку и гараж заново (17.11.2026: окно сделки — 182
     * запроса, из них ~90 повторов: предложение со своей машиной, маркой и моделью перечитывалось через гараж и вывоз,
     * покупатель — через каждую сделку, гараж предложения — четырежды).
     */
    private function wire(): void
    {
        $o = $this->offer;
        if (! $this->deals) {
            return;
        }
        $o->setRelation('garageCar', $this->garageCar);
        $deals = collect([$o->relationLoaded('deal') ? $o->deal : null, $o->relationLoaded('lastDeal') ? $o->lastDeal : null, $this->deal, $this->garageCar?->deal])
            ->filter(fn ($d) => $d && $d->offer_id === $o->id);
        foreach ($deals as $d) {
            $d->setRelation('offer', $o);
            // Гараж сделки — связь по `deal_id`: только когда это он.
            if ($this->garageCar?->deal_id === $d->id) {
                $d->setRelation('garageCar', $this->garageCar);
            }
        }
        if ($this->garageCar) {
            $this->garageCar->setRelation('offer', $o);
        }
        // Вывоз: его предложение и машина — те, что уже на руках.
        $pickup = $o->pickupTask;
        if ($pickup) {
            $pickup->setRelation('offer', $o);
            if ($o->relationLoaded('car') && $pickup->car_id === $o->car_id) {
                $pickup->setRelation('car', $o->getRelation('car'));
            }
        }
        // Счета сделки — одной выборкой со всем, что нужно видам (`Deal::shownInvoices`).
        foreach ($deals->unique('id') as $d) {
            $d->shownInvoices();
        }
    }

    /** Все решения `@php`, что раньше жили по копии в окне предложения и редакторе. */
    private function decide(): void
    {
        $o = $this->offer;
        $admin = $this->admin;
        // Цена продажи, показ, публикация и «Отдать» — админу и модератору с галкой продажи (29.12.2026, `Selling`).
        $sells = Selling::opens($this->user, $o);
        $state = $o->state;
        $garageCar = $this->garageCar;
        $scheduled = $o->isScheduled();
        $auction = $o->onAuction();
        $gallery = $o->isGallery();

        // «Без подтверждений» (06.11.2026): цена, срок, кому и «Вернуть в продажу» / «В архив» — плашкой сверху.
        $unsold = $admin && ReturnToSale::unsold($o);
        // Блок «Оценить» — у черновика без цены продажи; оценённому цену правят в «Ценах».
        $rate = $sells && $state === OfferState::Draft && ! $o->asking_price && ! $scheduled;
        // Оценённый черновик, пока не в слоте, — корректировки менеджеров и «Спросить менеджеров» (11.10.2026).
        $correct = $sells && $state === OfferState::Draft && $o->asking_price && ! $scheduled && ! $auction;
        // Закупочной нет — сначала она (05.10.2026): у всех, и у модератора. У Альфы первой — оценочная.
        $floorFirst = $state === OfferState::Draft && ! $o->asking_price && ! $o->floor_price && ! $scheduled;
        // Рядом с «Оценить» — «Вывоз» (форма на месте полей «Цен»); «В гараж» — вкладкой шторки «Отдать» (12.11.2026).
        $pickupWay = $rate && ($o->pickup()?->isOpen() || $o->vendor?->pickup_on_arrival) && ! $o->pickedUp();
        // «Неразобранное» (14.12.2026): сначала решить, предложение ли это, — плашка «что сейчас» у всех сотрудников, «Цен» пока нет.
        $unsorted = $state === OfferState::Draft && $o->unsorted_at !== null && $this->user->isStaff();
        // Цены черновика — блоком по шагам сверху (19.10.2026); у остального — разделом «Цены» в форме.
        $steps = $state === OfferState::Draft && ! $scheduled && ! $auction && ! $unsold && ! $unsorted;
        // Без марки не выставить (`ChangeOfferState::missing`) — марка и «Марки нет» сверху «Цен», а не в «ТС» внизу (12.11.2026,
        // начальник: прицепы Альфы «нет марки» не уходили в продажу).
        $brandTop = $sells && $steps && ! $o->brand_id && ! $o->no_brand;
        // Слот, аукцион, «Без подтверждений», архив — плашка «что сейчас» (`now-block`) с кнопками; у гаража её нет.
        // Менеджер отказался, а есть кому отдать (19.11.2026) — плашка «Менеджер отказался»: отдать или «Вернуть в продажу…».
        // С 03.12.2026 — и без подтверждений: «Отказ от сделки… → Решу позже» (`RefuseDeal`) ждёт решения здесь же.
        $refusedNow = $admin && ! $garageCar && $state === OfferState::Open && $o->refused_at && ! $o->lapse_since;
        // Модератору с галкой — слот и строка, почему продажа не в его руках (`Selling::waits`); остальное решает админ.
        $waits = $garageCar ? null : Selling::waits($this->user, $o);
        $nowKind = $unsorted ? 'unsorted' : (! ($admin || $sells || $waits) || $garageCar ? null : match (true) {
            $waits !== null => 'waits',
            // Ждёт новую цену продажи (`AskNewPrice`) — шаг «Хода сделки», а не плашка: всё в нём (20.12.2026, владелец).
            $refusedNow => $o->new_price_at ? null : 'refused',
            $scheduled => 'slot',
            $auction => 'auction',
            $unsold => 'unsold',
            in_array($state, [OfferState::Archived, OfferState::Cancelled], true) => 'archive',
            default => null,
        });
        // Открытое — блок «Приём» сверху (`intake-block`): срок и продление кнопками.
        // Без срока (`SaleTerm`, 06.12.2026: Альфа на нашей стоянке) — тоже блок «Приём»: «Приём без срока».
        $intake = $sells && ! $garageCar && $state === OfferState::Open && ! $refusedNow;
        // «Выставить в продажу» у черновика и галереи; без цены продажи публиковать нечего.
        $publishItems = $sells && in_array($state, [OfferState::Draft, OfferState::Gallery], true) && ! $scheduled && $o->asking_price && $o->floor_price && ! $auction && ! $unsold;
        // Оценённый черновик — «Выставить в продажу» кнопкой в «Ценах» (19.10.2026), не пунктом меню.
        $publishButton = $steps && $publishItems;
        // «Отдать…» (`Give`, 18.10.2026): в сделку ценой или в гараж — из черновика, галереи и продажи, и без цены продажи
        // (12.11.2026, начальник: черновик «Без продажной цены» Зайцев сразу продал, а отдать можно было только в гараж). В окне у
        // черновика без цены — кнопкой «Отдать» в «Ценах» (`price-steps`, рядом с «Сохранить и дальше»), тогда в «⋯» его нет.
        // У гаражной «Отдать…» нет (03.12.2026, владелец: «„Отдать“ и „Передать“ объединить, сам хз чем они отличаются»): прежде
        // оно отменяло гаражную и заводило новую, чтобы сменить плательщика, — теперь это «Передать…» в той же сделке.
        $giveMenu = ! $garageCar && Selling::gives($this->user, $o);
        // «Передать…» (19.11.2026, `HandOverGarage`): гаражная другому держателю без отмены сделки, тому же — другие условия, пока ТС
        // едет (`repayable`), или в сделку. Решение, как «Отдать», — админу. Открывает и нажатие на плашку держателя (`admin.car.facts`).
        // С 08.12.2026 и модератору (владелец: «передавать сделку другому менеджеру — у модераторов как у админов»).
        $handGarage = $this->deals && $garageCar && HandOverGarage::blocked($garageCar) === null;
        // Кнопка — только где «Цены» по шагам (`$steps`): у черновика на аукционе или «Без подтверждений» без цены «Цены» — разделом
        // без кнопок, и «Отдать…» остаётся в «⋯».
        $giveButton = $giveMenu && $rate && $steps && ! $this->page;
        // Решения по сделке и гаражу — тому, кто их ведёт (24.11.2026, владелец: «всё по сделке»); «Вернуть в продажу» с новыми
        // ценами — из сделки и из гаража (`ReturnToSale`, 11.10.2026) — админу.
        $dealing = $this->deals && (in_array($state, [OfferState::Sold, OfferState::Garage], true) || $garageCar);
        $resale = $admin && $dealing;
        // Кнопки состояния — только уместные (`stateActions`). Машину из гаража уводит только «Отдали по ошибке» в карточке
        // гаража; «Выставить в продажу» — слотами; у сделки «в черновики» — внутри шторки «Отменить сделку».
        $transitions = $admin && ! $garageCar ? collect($o->stateActions())->mapWithKeys(fn ($label, $s) => [$s => [OfferState::from($s), $label]]) : collect();
        if (! $admin && ! $garageCar && Selling::withdraws($this->user, $o)) {
            $transitions = collect($o->stateActions())->only(OfferState::Draft->value)->mapWithKeys(fn ($label, $s) => [$s => [OfferState::from($s), $label]]);
        }
        if ($state !== OfferState::Sold) {
            $transitions = $transitions->except(OfferState::Open->value);
        }
        if ($resale && $state === OfferState::Sold) {
            $transitions = $transitions->except(OfferState::Draft->value);
        }
        $bids = $admin ? $o->bids->sortBy([fn ($a, $b) => ($a->state === BidState::Active ? 0 : 1) <=> ($b->state === BidState::Active ? 0 : 1), ['amount', 'desc']]) : collect();

        $this->vars = [
            'offer' => $o,
            'n' => $o->number,
            'admin' => $admin,
            'sells' => $sells,
            'waits' => $waits,
            'deals' => $this->deals,
            'car' => $this,
            'deal' => $this->deal,
            'garageView' => $this->garageView,
            'garageCar' => $garageCar,
            'gallery' => $gallery,
            'bids' => $bids,
            'waiting' => $bids->where('state', BidState::Active),
            'transitions' => $transitions,
            'unsold' => $unsold,
            'rate' => $rate,
            'correct' => $correct,
            'floorFirst' => $floorFirst,
            'byValue' => $floorFirst && Pricing::valued($o),
            // «Вывоз» на месте полей «Цен» черновика без цены (`price-steps`); «Отдать» — кнопкой рядом.
            'pickupWay' => $pickupWay,
            'giveButton' => $giveButton,
            'brandTop' => $brandTop,
            'ways' => $pickupWay,
            'way' => session('errors')?->hasAny(['executor', 'executor_id', 'pickup']) ? 'pickup' : 'rate',
            'steps' => $steps,
            'nowKind' => $nowKind,
            'intake' => $intake,
            'publishItems' => $publishItems,
            'publishButton' => $publishButton,
            'giveMenu' => $giveMenu,
            'handGarage' => $handGarage,
            // «Отказ от сделки…» (03.12.2026): идущая сделка менеджера, админ CRM (`RefuseDeal::allows`).
            'refuse' => $dealing && ! $garageCar && RefuseDeal::allows($o, $this->user),
            // «На аукцион…» (24.12.2026, `TransferToAuction`): идущая сделка менеджера у вендора по комиссии, админ и модератор.
            'toAuction' => $dealing && ! $garageCar && TransferToAuction::allows($o, $this->user),
            // «Отменить аукцион…» (07.12.2026, `UndoAuctionTransfer`): идущая сделка аукциона, админ CRM.
            'undoAuction' => $dealing && ! $garageCar && UndoAuctionTransfer::allows($o, $this->user),
            'resale' => $resale,
            'dealing' => $dealing,
            // Отказ поставщика — «Восстановить» вместо «Удалить навсегда» (30.11.2026, владелец: «удаление только после архива,
            // архив — как корзина»).
            'restore' => $restore = $state === OfferState::Cancelled && RestoreDeclined::allows($o, $this->user),
            'purge' => $admin && ! $restore && in_array($state, [OfferState::Archived, OfferState::Cancelled], true),
            // «Отдать на оценку» в «⋯» — всегда, пока отдать можно (28.12.2026, Андрей: «двоим отдал на оценку, третьему после не
            // даёт» — пункт пропадал после первого, оставалась только «Отдать ещё» под оценками). Кто уже думает — отмечен в шторке.
            'askMenu' => $admin && ($correct || $rate),
            'chats' => $this->chats,
            // «Сделать доп. запрос» над письмами (17.11.2026, `ExtraRequest`): сотруднику сделок с почтой (с 24.11.2026 и модератору),
            // у машины есть поставщик, не архив.
            'extraRequest' => $this->deals && $this->user->canCrmMail() && $o->vendor_id && ! in_array($state, [OfferState::Archived, OfferState::Cancelled], true),
            'tags' => $admin ? Tag::orderBy('sort')->get() : collect(),
            // Кому отдать на оценку — у черновика; «+ Интерес», «За менеджера» берут `People::managers`.
            // Тот же список, что у окна «Кому» (`AudienceRules::people`), — один запрос на окно.
            'managers' => $admin && $state === OfferState::Draft && ! $scheduled ? AudienceRules::people() : collect(),
            'showingSummary' => $sells && $this->page ? Showing::summary($o) : collect(),
        ] + $this->letters;
    }

    /** @return array<string, mixed> переменные вида и его кусков (`price-steps`, `now-block`, `intake-block`, `lanes`, `bids`…) */
    public function vars(): array
    {
        return $this->vars;
    }

    /** Машина ещё продаётся (до сделки и гаража): поля ТС и «Цены» — в окне, после — только на странице. */
    public function selling(): bool
    {
        return ! $this->garageCar && ! in_array($this->offer->state, [OfferState::Sold, OfferState::Delivered, OfferState::Garage], true);
    }

    /**
     * Слово этапа — посередине полосы окна (вариант D3, 09.11.2026, как на парковке): после продажи — этап сделки с её
     * сроком (`DealLine`, как в строке таблицы), иначе вкладка (`Offer::crmTab`).
     *
     * @return array{0: string, 1: string} слово и класс тона
     */
    public function status(): array
    {
        if ($this->pastDeal) {
            $line = DealLine::of($this->deal);

            return [$line->word, $line->tone];
        }
        $line = $this->deals && in_array($this->offer->state, [OfferState::Sold, OfferState::Delivered, OfferState::Garage, OfferState::Cancelled], true)
            ? DealLine::forOffer($this->offer) : null;
        // Идёт переоценка — её шаг и в полосе, как во вкладке и в «Ходе сделки» (17.11.2026: у Audi RS 6 полоса писала этап
        // маршрута «В гараж: письмо о покупке», а сделка — в «Переоценке»).
        if ($line && $this->offer->state === OfferState::Sold && RepriceFlow::for($this->offer)) {
            return [$this->deal?->isGarage() ? 'В гараж: переоценка' : 'Переоценка', 'text-accent-text'];
        }

        return $line ? [$line->word, $line->tone] : [$this->offer->crmTab(), $this->offer->state->textTone() ?: 'text-ink-muted'];
    }

    /**
     * Главное число справа от названия: у сделки — её цена, перед ней закупочная третьим (гаражная — «В гараж»), у гаража — `CarLine` с подписью.
     * У продающейся — так же «закупочная → цена продажи» (03.12.2026, владелец по окну черновика: срок обязывающего висел один
     * справа — «всегда отображал бы цену там, даже если ниже блок с вводом: „1 307 999 → Оценить“»). Цены нет у черновика —
     * «Оценить» четвёртым — id пустого поля «Цен» (`fields/money`, `idp` из `price-steps`), нажатие ставит туда курсор.
     * Модератору цены продажи нет: только закупочная.
     *
     * @return ?array{0: string, 1: ?string, 2?: ?string, 3?: ?string}
     */
    public function aside(): ?array
    {
        if ($this->garageCar) {
            $line = CarLine::for($this->garageCar, $this->user, crm: true);

            return $line->caption ? [Money::rub($line->value), $line->caption] : null;
        }
        $deal = $this->deal;
        if ($deal && $this->showsDeal()) {
            if ($deal->isGarage()) {
                return ['В гараж', null];
            }
            // Закупочная перед ценой (03.12.2026, просьба CRM: «цену закупа, сумма → сумма») — тусклым «756 000 →».
            $from = $deal->cost !== null && $deal->amount !== null && $deal->cost !== $deal->amount ? Money::nums($deal->cost) : null;

            return [Money::rub($deal->amount), null, $from];
        }

        return $this->selling() ? $this->priceLine() : null;
    }

    /** «1 307 999 → 1 500 000 ₽», «1 307 999 → Оценить», «Оценить» — строка цен продающейся машины (`aside`). */
    private function priceLine(): ?array
    {
        $o = $this->offer;
        $floor = $o->floor_price ?: null;
        $asking = $this->user->canSell() ? ($o->asking_price ?: null) : null;
        $draft = $o->state === OfferState::Draft;
        // «Неразобранное» — сначала решить, предложение ли это (плашка `now-block`): «Оценить» тут рано.
        if ($draft && $o->unsorted_at && ! $asking && ! $floor) {
            return null;
        }
        $field = fn (string $name) => 'price-'.$o->number.'-'.$name;
        if ($asking) {
            return [Money::rub($asking), null, $floor && $floor !== $asking ? Money::nums($floor) : null];
        }
        if ($floor && ! ($this->vars['sells'] && $draft)) {
            return [Money::rub($floor), null];
        }
        if (! $draft) {
            return null;
        }

        return $floor ? ['Оценить', null, Money::nums($floor), $field('asking')] : ['Оценить', null, null, $field('floor')];
    }

    /**
     * Кто держит машину — одной строкой сведений шапки окна (12.11.2026, владелец: «менеджер несколько раз написан»): менеджер
     * гаража с тем, кто платит поставщику, менеджер сделки, покупатель аукциона. Ниже в окне имя не повторяется — шаг пути
     * говорит «Менеджер», вывоз — «забирает сам», ссылка — пилюлей.
     *
     * @return ?array{user: ?User, name: string, role: string}
     */
    public function holder(): ?array
    {
        if ($this->garageCar) {
            return ['user' => $this->garageCar->manager, 'name' => $this->garageCar->manager?->shortName() ?? 'Взяли под себя',
                'role' => implode(', ', array_filter(['гараж', $this->garageCar->deal?->garagePayerLine()]))];
        }
        $deal = $this->showsDeal() ? $this->deal : null;
        if ($deal?->isAuction()) {
            return $deal->auctionBuyer ? ['user' => null, 'name' => $deal->auctionBuyer->name, 'role' => 'покупатель на аукционе'] : null;
        }

        // Оформляет на себя (13.11.2026) — словом под именем: покупатель по договору он сам.
        return $deal?->buyer ? ['user' => $deal->buyer, 'name' => $deal->buyer->shortName(), 'role' => $deal->selfBuy() ? 'менеджер сделки, на себя' : 'менеджер сделки'] : null;
    }

    /**
     * Что «Деньги» окна не повторяют (12.11.2026, владелец: «закупочная несколько раз»): число шапки (цена сделки или
     * закупочная гаража до продажи) и кто платит поставщику — он в сведениях под менеджером.
     *
     * @return list<string> ключи строк `x-deal.money`: amount, cost, payer
     */
    public function moneySkip(): array
    {
        if ($this->garageCar) {
            return $this->garageCar->isSold() ? ['payer'] : ['payer', 'cost'];
        }

        return $this->deal && $this->showsDeal() && ! $this->deal->isGarage() ? ['amount', 'cost'] : [];
    }

    /** Окно о сделке: машина в сделке или выдана, или открыли со строки прошлой сделки — у шапки её цена и менеджер. */
    public function showsDeal(): bool
    {
        return $this->pastDeal || ($this->deal && in_array($this->offer->state, [OfferState::Sold, OfferState::Delivered], true));
    }

    /**
     * Дорожки (06.10.2026, «как три параллельных маршрута»): «Продажа» — маршрут со страховой, у гаражной дальше её продажа;
     * «Вывоз» — задача логистики (у идущей сделки без вывоза — получение); третья — «Гараж», «Аукцион», «Сделка»,
     * «Подтверждения» или «Интерес».
     *
     * @return array{sale: bool, pickup: bool, third: ?string}
     */
    public function lanes(): array
    {
        $o = $this->offer;
        $deal = $this->deal;
        $third = match (true) {
            (bool) $this->garageView => 'garage',
            (bool) $deal?->isAuction() => 'auction',
            (bool) $deal => 'deal',
            // Машина из закупки — цены менеджеров в закупке стоят в «Подтверждениях» и у черновика (29.10.2026).
            $this->vars['bids']->isNotEmpty() || $o->state === OfferState::Open || ($this->admin && $o->purchaseCar?->hasPrices()) => 'bids',
            // Черновик в галерее: интерес и «+ Интерес» за менеджера (13.10.2026).
            $o->isGallery() || $o->interests->isNotEmpty() => 'interest',
            default => null,
        };
        // Вывоз — идёт или был, или его заводят «Вывезти» — у гаражной, у сделки и у вендора, чьи машины вывозим всегда.
        // ТС у нас на стоянке или едет к нам (13.11.2026) — вывоза нет и не будет: дорожки нет, только идущий (старый) вывоз.
        $pickup = (bool) $o->pickup()?->isOpen() || ($o->pickup() && ! $o->onPark()) || (! $o->onPark()
            && ! in_array($o->state, [OfferState::Delivered, OfferState::Cancelled, OfferState::Archived], true)
            && ($this->garageView || $deal || $o->vendor?->pickup_on_arrival));

        return [
            // «Неразобранное» (14.12.2026): пока не решили, предложение ли это, — дорожки «Продажа» нет, решение в плашке `now-block`.
            'sale' => (($o->position(Track::Sale) && ! $deal?->isAuction()) || (bool) $this->garageView) && ! ($o->unsorted_at && $o->state === OfferState::Draft),
            'pickup' => $pickup,
            'third' => $third,
        ];
    }

    /**
     * «⋯» дорожки «Гараж» окна (12.11.2026): продажа и подготовка, без «Вернуть в продажу» (оно в «⋯» окна), и «Добавить
     * расход», пока расходов нет (раздела тогда нет). Одно решение для заголовка «Гаража» и «⋯» окна.
     *
     * @return list<array>
     */
    public function garageMenu(): array
    {
        if (! $g = $this->garageView) {
            return [];
        }
        $car = $this->garageCar;
        $menu = array_values(array_filter($car->isSold() && ! $car->settledByDeal() ? $g['morePrep'] : [...$g['morePrep'], ...$g['moreSale']], fn ($m) => ($m[1] ?? null) !== 'resale'));
        if ($g['staff'] && $g['canAdd'] && $car->costs->isEmpty()) {
            $menu[] = ['emit', 'cost-new', 'Добавить расход'];
        }

        return $menu;
    }

    /**
     * Окну в «Гараже» показать нечего (12.11.2026, владелец: «много мусора»): подготовка пройдена или машину ещё везут, расходов
     * нет, денег до продажи нет (число шапки), чата с другим менеджером нет — раздела нет, его действия — в «⋯» окна.
     * Те же условия, что рисуют тело `admin.offers.garage-card` в окне.
     */
    public function garageQuiet(): bool
    {
        if (! $g = $this->garageView) {
            return false;
        }
        $car = $this->garageCar;
        $path = $car->state !== CarState::Waiting && in_array($car->state, CarState::prep(), true);
        $money = $g['money'] && ! $car->isSold() && ! $car->priceFor($g['staff']);
        $chat = $car->manager && $this->deal?->buyer_id !== $car->manager_id;
        // «Выдача с парковки» — тоже тело раздела (19.11.2026): без неё в счёте раздел рисовался со своим «⋯», а его пункты
        // стояли и в «⋯» окна. Условие — то же, что у `admin.offers.garage-card`.
        $parked = $car->deal && $car->deal->state !== DealState::Cancelled ? $this->offer->parkVehicle : null;
        $release = $parked && in_array($parked->state, [VehicleState::Stored, VehicleState::Expected], true)
            && ($car->deal->releasable() || $car->deal->passes()->exists());

        return ! $path && ! $money && ! $chat && ! $release && $car->costs->isEmpty();
    }

    /** Чат с менеджером сделки (тот, что карточкой и пилюлей «Чат») — из общей выборки, без своего запроса. */
    public function dealChat(): ?Chat
    {
        $deal = $this->deal;

        return $deal?->buyer ? $this->chats->first(fn (Chat $c) => $c->user_id === $deal->buyer_id && ! $c->manager_id && $c->messages_count > 0) : null;
    }

    /**
     * Сделка, чей менеджер держит машину (`holder`), — её чат плашкой в окне вместо строки менеджера (`admin.car.facts`,
     * 22.11.2026): сделка машины или гаража, где он покупатель.
     */
    public function holderDeal(): ?Deal
    {
        $user = $this->holder()['user'] ?? null;

        return $this->deals && $user ? collect([$this->deal, $this->garageCar?->deal])->first(fn (?Deal $d) => $d?->buyer_id === $user->id) : null;
    }

    /** @return Collection<int, Chat> остальные чаты с перепиской (пустой — заведён и брошен — не строка) */
    public function otherChats(): Collection
    {
        $deal = $this->deal;

        return $this->chats->reject(fn (Chat $c) => ! $c->messages_count || ($deal?->buyer && $c->user_id === $deal->buyer_id && ! $c->manager_id))->values();
    }

    /** Карточки «Продана на аукционе» — шторка продажи на аукционе нужна. */
    public function sellsAtAuction(): bool
    {
        return $this->admin && SellAtAuction::allows($this->offer, $this->user);
    }

    /**
     * Пункты меню действий — одно на окно («⋯» в полосе) и страницу («···» плашки действий): группами, как в iOS;
     * опасное — красным последним. Плашки «что сейчас» (слот, аукцион, архив, «Без подтверждений») и кнопки «Цен» свои
     * действия держат сами — второй раз в меню их нет.
     *
     * @return list<list<array<string, mixed>>> группы пунктов: kind post|emit|view
     */
    public function actions(bool $deletable = false): array
    {
        if (! $this->deals && ! $deletable) {
            return [];
        }
        $o = $this->offer;
        $n = $o->number;
        $v = $this->vars;
        $state = $o->state;
        $nowKind = $v['nowKind'];
        $groups = [];
        $emit = fn (string $event, string $label, string $icon, bool $danger = false) => ['kind' => 'emit', 'event' => $event, 'label' => $label, 'icon' => $icon, 'danger' => $danger];
        $post = fn (string $action, string $label, string $icon, array $fields = [], bool $danger = false, ?string $confirm = null, ?string $text = null, bool $guard = false, ?string $method = null, ?string $confirmLabel = null) => compact('action', 'label', 'icon', 'fields', 'danger', 'confirm', 'text', 'guard', 'method') + ['kind' => 'post', 'confirmLabel' => $confirmLabel];

        // Работа со сделкой — и модератору (17.11.2026): действия «Гаража» и заметка; решения и цены ниже — только админу.
        $work = [];
        if ($this->deals) {
            // «Гараж» окну показать нечего — раздела нет, его действия здесь (12.11.2026).
            if (! $this->page && $this->garageQuiet() && ($garage = $this->garageMenu())) {
                $work[] = array_map(fn ($m) => $m[0] === 'emit'
                    ? $emit($m[1], $m[2], $m[1] === 'cost-new' ? 'add' : 'edit')
                    : $post($m[2], $m[3], 'edit', [], $m[1] === 'DELETE', ($m[4] ?? null) ?: null, method: in_array($m[1], ['POST', 'post'], true) ? null : strtolower($m[1])), $garage);
            }
            // Пустая заметка в окне не рисуется — пунктом «⋯»: нажатие показывает её поле на месте (12.11.2026, владелец: «мусор»).
            // На странице карточка «Заметка» есть всегда — пункт её повторял и ничего не открывал (19.11.2026).
            if (! $this->page && ($noteDeal = $this->garageCar?->deal ?? $this->deal) && blank($noteDeal->notes)) {
                $work[] = [$emit('deal-note-'.$noteDeal->id, 'Заметка', 'edit')];
            }
            // «Задача сотруднику» и дела по машине — только в «⋯» «Хода сделки» (`x-task.menu`; 28.12.2026, владелец: «должна быть не в
            // доп. меню сделки, а в доп. меню хода сделки»; у черновика стояла в обоих). Здесь — передать и отменить уже стоящую, если
            // хода у машины нет (архив, неразобранное). Шторки — `admin.car.task-plate`.
            $taskItems = [];
            foreach ($v['dealing'] || $this->lanes()['sale'] ? [] : \App\Tasks\Task::open()->where('offer_id', $o->id)->where('kind', '!=', \App\Tasks\Kind::Manager->value)->with('users:id')->get() as $task) {
                if ($task->passableBy($this->user)) {
                    $taskItems[] = $emit('task-pass-'.$task->id, 'Передать задачу…', 'people');
                }
                if ($task->cancellableBy($this->user)) {
                    $taskItems[] = $emit('task-cancel-'.$task->id, 'Отменить задачу', 'cancel', true);
                }
            }
            if ($taskItems) {
                $work[] = $taskItems;
            }
        }

        // «Передать…» гаражную (08.12.2026 — и модератору, `handGarage`).
        if ($v['handGarage']) {
            $groups[] = [$emit('garage-holder-'.$n, 'Передать…', 'person')];
        }
        // «Отдать…» идущую сделку менеджера любому менеджеру (10.12.2026, владелец: «у модеров должно быть право отдавать в
        // сделку не только из резерва, а любому менеджеру, как у админа»): та же шторка, что «Другому менеджеру» в «Отказе от
        // сделки…» (`give-{номер}`, `Give` отменяет прежнюю и заводит новую); причина отказа тут не пишется.
        if ($v['refuse']) {
            $groups[] = [$emit('give-'.$n, 'Отдать…', 'deal')];
        }
        if ($this->admin) {
            // Что даёт текущий шаг пути — здесь второй раз не пишем (19.11.2026, владелец: «не должно быть двух плашек действий»).
            $step = StepOffers::of($o, $this->user);
            if ($v['publishItems'] && ! $v['publishButton']) {
                $groups[] = [['kind' => 'view', 'view' => 'admin.car.publish-items'],
                    $emit('publish-day', 'Другой день…', 'date'), $emit('urgent', 'Срочно…', 'urgent') + ['fire' => true]];
            }
            if ($v['giveMenu'] && ! $v['publishButton'] && ! $v['giveButton']) {
                $groups[] = [$emit('give-'.$n, 'Отдать…', 'deal')];
            }
            // Машина в сделке (и гаражной, пока не привезли) — показать остальным менеджерам поверх неё (12.11.2026, владелец:
            // «она в сделке у этого менеджера, но начальник хочет опубликовать её для других»; `PublishDeal`): идёт — та же
            // шторка правит кому и срок, рядом «Снять публикацию».
            // И на странице, в «Сделке» (28.12.2026, владелец: «помимо блока с ценами — ещё в доп. меню сделки»). Идёт публикация —
            // правят и снимают из строки под «Ценами» и факта «у других менеджеров до …» в шапке окна, пунктом не повторяем.
            if (PublishDeal::allows($o) && ! $o->showsDealAsOpen()) {
                $groups[] = [$emit('deal-publish', 'Опубликовать для других', 'people')];
            }
            if (($v['publishItems'] && Exclusive::due($o)->isNotEmpty()) || ($state === OfferState::Open && Exclusive::running($o)->isNotEmpty())) {
                $groups[] = [['kind' => 'view', 'view' => 'admin.car.exclusive-off']];
            }
            // Работа со сделкой — на своём месте среди пунктов админа.
            array_push($groups, ...$work);
            $work = [];
            // Оценочная неактуальна (15.11.2026, владелец: «надо ждать цены от Альфы») — снять её и закупочную от неё, в «Без закупочной».
            if (DropValuation::allows($o) && auth()->user() && $o->isEditableBy(auth()->user())) {
                $groups[] = [$post('/offers/'.$n.'/value-stale', 'Оценочная неактуальна', 'undo', [], confirm: 'Оценочная неактуальна?',
                    text: 'Оценочная и закупочная от неё снимутся, ТС уйдёт в «Без закупочной» до новой оценки', confirmLabel: 'Снять')];
            }
            // Метка «Уценка» (28.12.2026, владелец: «должна быть возможность убирать метку»); поставить — у подешевевшей, где её сняли.
            if ($o->marked_down_at) {
                $groups[] = [$post('/offers/'.$n.'/markdown', 'Снять метку «Уценка»', 'price', method: 'delete')];
            } elseif (Markdown::allows($o)) {
                $groups[] = [$post('/offers/'.$n.'/markdown', 'Поставить метку «Уценка»', 'price')];
            }
            if ($v['askMenu'] && $v['managers']->isNotEmpty()) {
                $groups[] = [$emit('estimate-ask-'.$n, $v['correct'] ? 'Спросить менеджеров' : 'Отдать на оценку', 'people')];
            }
            if ($o->auctionActions() !== [] && $nowKind !== 'auction') {
                $groups[] = [['kind' => 'view', 'view' => 'admin.car.auction-items']];
            }
            // Черновик из таблицы Кати — «Вернуть в черновики»: номер уходит из списка, машина — в свою рабочую вкладку.
            if ($state === OfferState::Draft && ($listed = LegacyClaim::listed($o))) {
                $groups[] = [$post('/offers/legacy/'.$listed->id, 'Вернуть в черновики', 'undo', method: 'delete')];
            }
            // Архив — «Вернуть в черновики» и «Удалить навсегда» кнопками плашки; «В архив» у «Без подтверждений» — тоже.
            $transitions = $nowKind === 'archive' ? collect() : $v['transitions'];
            $calm = $state === OfferState::Sold ? collect() : $transitions->reject(fn ($t) => $t[0] === OfferState::Archived || $t[0]->tone() === 'danger');
            $danger = $transitions->diffKeys($calm);
            if ($v['unsold']) {
                $danger = $danger->except(OfferState::Archived->value);
            }
            $icon = fn (OfferState $s) => match ($s) {
                OfferState::Gallery => 'gallery', OfferState::Draft => $state === OfferState::Archived ? 'undo' : 'hide', OfferState::Archived => 'archive', default => 'label',
            };
            if ($calm->isNotEmpty()) {
                $groups[] = $calm->map(fn ($t) => $post('/offers/'.$n.'/state', $t[1], $icon($t[0]), ['state' => $t[0]->value], guard: true))->values()->all();
            }
            [$sold, $red] = $this->decisions($step, $emit, $post);
            if ($sold) {
                $groups[] = $sold;
            }
            foreach ($danger as [$next, $label]) {
                $red[] = $state === OfferState::Sold
                    ? $post('/offers/'.$n.'/state', $label, $icon($next), ['state' => $next->value], true, 'Отменить сделку?', 'Подтверждение менеджера отклонится, неоплаченные счета сделки аннулируются', true)
                    : $post('/offers/'.$n.'/state', $label, $icon($next), ['state' => $next->value], true, $next->label().'?',
                        $o->parkVehicle && in_array($next, [OfferState::Archived, OfferState::Cancelled], true) ? 'ТС снимется с продажи, на парковке она остаётся с фото и документами' : null, true);
            }
            // Из архива — навсегда, со всем связанным (`PurgeOffer`).
            if ($v['restore'] && $nowKind !== 'archive') {
                $groups[] = [$post('/offers/'.$n.'/restore-declined', 'Восстановить', 'undo', [])];
            }
            if ($v['purge'] && $nowKind !== 'archive') {
                $red[] = $post('/offers/'.$n.'/purge', 'Удалить навсегда', 'delete', [], true, 'Удалить навсегда?', 'Фото, документы, сделки, чаты и счета по нему удалятся без возврата', confirmLabel: 'Удалить') + ['top' => true];
            }
            if ($red) {
                $groups[] = $red;
            }
        }
        // Модератору с галкой продажи (29.12.2026): выставить, отдать, снять с продажи; остальное из меню админа — не его.
        if (! $this->admin && $v['sells']) {
            if ($v['publishItems'] && ! $v['publishButton']) {
                $groups[] = [['kind' => 'view', 'view' => 'admin.car.publish-items'], $emit('publish-day', 'Другой день…', 'date')];
            }
            if ($v['giveMenu'] && ! $v['publishButton'] && ! $v['giveButton']) {
                $groups[] = [$emit('give-'.$n, 'Отдать…', 'deal')];
            }
            foreach ($v['transitions'] as [$next, $label]) {
                $groups[] = [$post('/offers/'.$n.'/state', $label, 'hide', ['state' => $next->value])];
            }
        }
        array_push($groups, ...$work);
        // Модератору решения по сделке — после её работы (у админа они на своих местах выше).
        if ($this->deals && ! $this->admin) {
            array_push($groups, ...array_filter($this->decisions(StepOffers::of($o, $this->user), $emit, $post)));
            // «Восстановить» после «Поставщик отказал» (10.12.2026): отказ модератор оформляет сам — и возвращает (`RestoreDeclined`,
            // `canEditDeals`); плашки архива у него нет, поэтому пунктом меню.
            if ($v['restore']) {
                $groups[] = [$post('/offers/'.$n.'/restore-declined', 'Восстановить', 'undo', [])];
            }
        }
        if ($deletable) {
            $groups[] = [$post('/offers/'.$n, 'Удалить черновик', 'delete', [], true, 'Удалить черновик?', 'Фото и документы удалятся вместе с ним', method: 'delete') + ['top' => true]];
        }

        return $groups;
    }

    /**
     * Решения по сделке — тому, кто её ведёт (24.11.2026, владелец: «всё по сделке»): «Уже продана…» и «Договор уже подписан»
     * (14.11.2026, давно проданная висит на шагах — `MarkSoldDeal`, `MarkContractSigned`), «Вернуть сделку в работу…» (закрыли по
     * ошибке, `ReopenDeal`), «Поставщик отказал…» (сделка закрыта по причине, предложение в архиве) и «Отменить сделку». Отмена
     * админу — шторкой «в продажу или в черновики» (12.10.2026; гараж — «Вернуть в продажу»): цены его; модератору — в черновики.
     * Шаг сам даёт отмену за менеджера («Я передумал», «Не берёт» доп. просьбы) — «Отменить сделку» не повторяем.
     *
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>} пункты «сделка закрыта» и красные
     */
    private function decisions(StepOffers $step, \Closure $emit, \Closure $post): array
    {
        $o = $this->offer;
        $state = $o->state;
        $dealing = $this->vars['dealing'];
        $sold = [];
        if ($dealing && MarkSoldDeal::allows($o->deal)) {
            $sold[] = $emit('deal-sold', 'Уже продана…', 'done');
        }
        if ($dealing && $state === OfferState::Sold && MarkContractSigned::allows($o->deal) && ! $step->signs) {
            $sold[] = $post('/work/deals/'.$o->deal->id.'/contract-signed', 'Договор уже подписан', 'document', [], confirm: 'Договор с покупателем уже подписан?', text: 'Данные покупателя больше не нужны, шаги договора и подписания отметятся', confirmLabel: 'Подписан');
        }
        if (($closed = $o->lastDeal) && ReopenDeal::allows($closed, $this->user)) {
            $sold[] = $emit('reopen', $closed->isActive() ? 'Отменить «Уже продана»…' : 'Вернуть сделку в работу…', 'undo');
        }
        $red = [];
        if ($dealing && $state === OfferState::Sold && $o->deal?->isActive() && ! $step->declines) {
            $red[] = $emit('declined', 'Поставщик отказал…', 'cancel', true);
        }
        $deal = $state === OfferState::Sold && ! $this->garageCar;
        // Сделка менеджера (03.12.2026, `RefuseDeal`): «Отказ от сделки…» — одна шторка с причиной и тем, что с машиной (отдать
        // другому, в продажу, решу позже, письмо отказа поставщику), на любом шаге, только админу (владелец: «только админы»).
        if ($dealing && $this->vars['undoAuction']) {
            $red[] = $emit('undo-auction-'.$o->number, 'Отменить аукцион…', 'undo', true);
        }
        if ($dealing && $this->vars['toAuction']) {
            $red[] = $emit('to-auction-'.$o->number, 'На аукцион…', 'auction', true);
        }
        if ($dealing && $this->vars['refuse']) {
            $red[] = $emit('refuse-'.$o->number, 'Отказ от сделки…', 'cancel', true);
        } elseif ($dealing && ! ($step->withdraws && $deal) && ! ($deal && $o->deal?->buyer_id && ! $o->deal->viaSupplier() && ! $o->deal->isAuction())) {
            if ($this->admin) {
                $red[] = $emit('resale', $deal ? 'Отменить сделку' : 'Вернуть в продажу', 'undo', true);
            } elseif ($deal) {
                $red[] = $post('/offers/'.$o->number.'/state', 'Отменить сделку', 'undo', ['state' => OfferState::Draft->value], true, 'Отменить сделку?',
                    'Подтверждение менеджера отклонится, неоплаченные счета сделки аннулируются, ТС вернётся в черновики', true);
            }
        }

        return [$sold, $red];
    }
}
