<?php

namespace App\Workflow;

use App\Billing\ChargeKind;
use App\Billing\Invoice;
use App\Billing\InvoiceState;
use App\Billing\PayOffer;
use App\Logistics\PickupLetters;
use App\Mail\Message;
use App\Mail\Template;
use App\Offers\Actions\SellFromStatement;
use App\Offers\ContactDue;
use App\Offers\Deal;
use App\Offers\DealContract;
use App\Offers\DealDates;
use App\Offers\DealTabs;
use App\Offers\ExtraAsk;
use App\Offers\ExtraWant;
use App\Offers\Offer;
use App\Offers\OfferEventType;
use App\Offers\ParkHanded;
use App\Offers\PaymentCheck;
use App\Offers\LetterTopic;
use App\Offers\ReplyReview;
use App\Offers\Reprice;
use App\Offers\RepriceAsk;
use App\Offers\SovcomPaid;
use App\Offers\SupplierLetterWait;
use App\Support\Ago;
use App\Support\FastAttributes;
use App\Support\Memo;
use App\Support\ShowMemo;
use App\Support\Surface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Где оффер стоит на ветке маршрута. Чей ход — `waitsFor()`: этап задаёт его, позиция может перебить (`waits_for`) —
 * этап оплаты без счёта ждёт нас, а не менеджера (05.10.2026: обе стороны ждали друг друга).
 */
#[Fillable(['offer_id', 'track', 'stage_id', 'waits_for', 'entered_at', 'block_entered_at', 'deadline_at', 'reminded_at', 'overdue_at', 'payload'])]
class Position extends Model
{
    use FastAttributes;

    protected $table = 'offer_positions';

    protected function casts(): array
    {
        return [
            'track' => Track::class,
            'waits_for' => WaitsFor::class,
            'entered_at' => 'datetime',
            'block_entered_at' => 'datetime',
            'deadline_at' => 'datetime',
            'reminded_at' => 'datetime',
            'overdue_at' => 'datetime',
            'payload' => 'array',
        ];
    }

    /** Список уже знает, есть ли у машины переоценка письмом без ответа (`Admin\DealController::todo`): null — спросить базу. */
    public ?bool $letterRepriceKnown = null;

    /** `todo()` ищет дело шага в обход тихого акта вывоза (не атрибут модели). */
    private bool $actAside = false;

    public function offer(): BelongsTo
    {
        return $this->belongsTo(Offer::class);
    }

    public function stage(): BelongsTo
    {
        return $this->belongsTo(Stage::class);
    }

    public function isOverdue(): bool
    {
        // Пока доп. просьба держит сделку, срок этапа стоит (`ExtraAsk`).
        return ($this->deadline_at?->isPast() ?? false) && ! $this->extraAsk();
    }

    /**
     * Доп. просьба поставщику держит ход сделки (18.11.2026, `Offers\ExtraAsk`): этап стоит, дела шага нет — только её шаг (наш
     * «Показать менеджеру») и дела не о шаге (переоценка, ответ на разбор, деньги).
     */
    public function extraAsk(): ?ExtraAsk
    {
        return $this->track === Track::Sale ? ExtraAsk::holding($this->deal) : null;
    }

    /**
     * Сделка через поставщика (`Deal::viaSupplier`, 30.11.2026, владелец: «формально менеджер — это Совком»): ход менеджера в ней —
     * ход поставщика, записанным значением — его читают и SQL вкладок (`NEEDS_US_SQL`, `scopeWaiting`).
     */
    protected static function booted(): void
    {
        static::saving(function (self $p) {
            if ($p->track !== Track::Sale || ! ($p->waits_for === WaitsFor::Manager || ($p->waits_for === null && $p->stage?->waits_for === WaitsFor::Manager))) {
                return;
            }
            // «Себе» для покупателя (08.12.2026, `Deal::ownBuyer`) и гараж «Себе» (13.12.2026, `Deal::noManager`): менеджера нет и
            // поставщик ни при чём — ход наш. Через поставщика — его.
            $deal = Deal::where('offer_id', $p->offer_id)->active()->whereNull('buyer_id')
                ->where(fn ($q) => $q->whereNotNull('via')->orWhereNotNull('garage_payer'))->first(['via', 'garage_payer']);
            if ($deal !== null) {
                $p->waits_for = in_array($deal->via, ['supplier', 'auction'], true) ? WaitsFor::Supplier : WaitsFor::Us;
            }
        });
    }

    /** Чей ход сейчас: свой у позиции, иначе этапа. Читать только так, не `stage->waits_for`. */
    public function waitsFor(): WaitsFor
    {
        return $this->waits_for ?? $this->stage->waits_for;
    }

    /**
     * Письмо поставщику на этапе с письмом (`Stage::isLetterStep`, 11.10.2026: начальник не понимал, ушло письмо или
     * нет): `unsent` — ход наш, письма нет; `sent` — ушло (`payload.letter_at`), ждём ответа, срок от письма;
     * `replied` — поставщик ответил (`payload.reply_at`), ход наш — отметить исход. Не такой этап — null.
     */
    public function letterStatus(): ?string
    {
        if ($this->track !== Track::Sale || ! $this->stage->isLetterStep()) {
            return null;
        }

        // Доставка (18.10.2026): отказ сервера после «ушло» и неуспех с нашей стороны — тоже наш ход.
        return match (true) {
            isset($this->payload['reply_at']) => 'replied',
            isset($this->payload['letter_bounced']) => 'bounced',
            isset($this->payload['letter_at']) => 'sent',
            isset($this->payload['letter_failed']) => 'failed',
            // Письмо о покупке не нужно: с поставщиком уже переписывались до сделки (`InterestLetter::talked`, 07.12.2026):
            // ход наш, дело — спросить менеджера.
            isset($this->payload['letter_skip']) => 'talked',
            $this->waits_for === WaitsFor::Us => 'unsent',
            default => null,
        };
    }

    /**
     * Ответ поставщика разобран — снова ждём его (28.10.2026, владелец про 0385/046/07142/26: «мы им уже несколько раз
     * написали «актуально», надо просто ждать, не понимаю, что разбирать»): наше письмо в ветке после его ответа
     * (`MarkSupplierLetter::sent`, `$letter`) или «Ответ не нужен» в окне писем (`Threads::answered`) снимают
     * `reply_at`; ход — поставщику, срок шага — от нашего письма или от сейчас. Ответит снова — `OnInsurerReply::mark`.
     * false — не было ответа на разбор (или наше письмо старше его).
     */
    public function replyHandled(?Message $letter = null, ?string $note = null): bool
    {
        if ($this->letterStatus() !== 'replied') {
            return false;
        }
        $at = $letter ? ($letter->sent_at ?? $letter->date_at ?? now()) : now();
        if ($letter && $at->lt(Carbon::parse($this->payload['reply_at']))) {
            return false;
        }
        $payload = array_diff_key($this->payload ?? [], array_flip(['reply_at', 'letter_failed', 'letter_bounced']));
        $this->update([
            'waits_for' => null,
            'deadline_at' => $this->stage->deadlineFor($this->offer, $at->copy()),
            'reminded_at' => null,
            'overdue_at' => null,
            'payload' => [...$payload, ...($letter ? ['letter_id' => $letter->id, 'letter_at' => $at->toIso8601String()] : [])],
        ]);
        // «Ответ не нужен» письма не оставляет — отметка в истории (25.11.2026): переприём или откат не вернут разобранный ответ
        // (`MarkSupplierLetter::replyAfter`).
        $letter || $this->offer?->log(OfferEventType::Note, null, ['text' => $note ?? 'Ответ поставщика разобран, ждём его', 'reply_handled' => true]);

        return true;
    }

    /**
     * Нужно ли наше действие (27.10.2026, владелец: «рыжим только если от нас конкретно что-то требуется»): ход наш,
     * письмо поставщику не ушло, не доставлено или он ответил. Чужая просрочка — не наш ход. SQL-зеркало — `scopeNeedsUs`.
     */
    public function needsUs(): bool
    {
        if ($ask = $this->extraAsk()) {
            return in_array($ask->phase(), [ExtraAsk::SHOW, ExtraAsk::WANTED], true) || $this->repricePending() || $this->priceAskLate() !== null || $this->priceOffered() !== null
                || $this->replyPending() !== null || $this->repriceUnanswered() !== null || $this->moneyArrived() !== null || $this->pickupLetter() !== null
                || $this->contactDue() !== null || $this->paymentClaimed() !== null || $this->handedUnpaid() !== null;
        }

        return ($this->waitsFor() === WaitsFor::Us && ! $this->carried()) || in_array($this->letterStatus(), ['unsent', 'failed', 'bounced', 'replied'], true)
            || $this->consentLate() || $this->repricePending() || $this->priceAskLate() !== null || $this->priceOffered() !== null || $this->replyPending() !== null
            || $this->repriceUnanswered() !== null || $this->moneyArrived() !== null || $this->pickupLetter() !== null || $this->contactDue() !== null
            || $this->paymentClaimed() !== null || $this->handedUnpaid() !== null;
    }

    /** ТС выдали с нашей парковки, а оплаты поставщику нет (28.12.2026, `Offers\ParkHanded`): когда выдали. */
    public function handedUnpaid(): ?Carbon
    {
        return $this->track === Track::Sale ? ParkHanded::unpaid()->get($this->offer_id) : null;
    }

    /**
     * Менеджер сообщил об оплате счёта за ТС, проверяем мы (07.12.2026, `Offers\PaymentCheck`: Р.О.С. с документом, наличные): ход
     * наш — «Проверить оплату». Когда сообщил; одним запросом на все сделки списка.
     */
    public function paymentClaimed(): ?Carbon
    {
        return $this->track === Track::Sale ? PaymentCheck::waiting()->get($this->offer_id) : null;
    }

    /**
     * Менеджер забирает сам, а телефона владельца не видел (25.11.2026, `Offers\ContactDue`): ход наш — показать контакт. С какого
     * момента ждёт; одним запросом на все сделки списка.
     */
    public function contactDue(): ?Carbon
    {
        return $this->track === Track::Sale ? ContactDue::waiting()->get($this->offer_id) : null;
    }

    /**
     * Ждёт письмо поставщику о вывозе (23.11.2026, Совкомбанк, `Logistics\PickupLetters`): день вывоза назначили или ТС забрали —
     * дело наше поверх шага. Одним запросом на все сделки списка. @return array{kind: string, since: Carbon}|null
     */
    public function pickupLetter(): ?array
    {
        return $this->track === Track::Sale ? PickupLetters::waiting()->get($this->offer_id) : null;
    }

    /**
     * Деньги по сделке пришли раньше её счёта (12.11.2026: 54 поступления по VIN, у 50 сделок счёта не было — цену продажи,
     * вознаграждение и покупателя держали в WhatsApp): дело наше — дооформить. Когда пришло первое; счёт встал — null.
     */
    public function moneyArrived(): ?Carbon
    {
        $deal = $this->track === Track::Sale ? $this->deal : null;
        // Любой наш счёт менеджеру (у ДКП это подбор, не «продажа») — деньги ложатся на него; «страховой напрямую» за машину
        // нам не платят вовсе (17.11.2026: у обеих висело ложное «Деньги пришли»).
        if (! $deal || ! DealDates::throughUs($deal) || $deal->hasManagerInvoice(sent: false)) {
            return null;
        }
        // Первая оплата по ссылке — одним запросом на все сделки списка (16.11.2026: было по запросу на строку), как
        // `RepriceAsk::dealDue`; в очереди и консоли вне пачки (`Memo::batch`) — запросом.
        $at = Memo::fresh()
            ? (($min = Invoice::where('credit_deal_id', $deal->id)->where('kind', ChargeKind::Service)->where('state', InvoiceState::Paid)->min('created_at')) ? Carbon::parse($min) : null)
            : self::firstCredits()->get($deal->id);
        // Гаражную ещё не продали, а платил сам менеджер — предоплата, не продажа (24.11.2026, владелец: «это предоплата»):
        // нашего дела «Деньги пришли» нет, цену он назовёт, когда продаст.
        // Покупатель сделки у гаражной Совкомбанка — сам менеджер (`buyer_id`), машина — `garageCar` в любом случае.
        $car = $deal->garageCar;
        if ($at && $car && ! $car->isSold() && SellFromStatement::prepaid($deal)) {
            return null;
        }

        return $at;
    }

    /** @return Collection<int, Carbon> сделка → первая оплаченная разовая ссылка, засчитанная в неё */
    private static function firstCredits(): Collection
    {
        return once(fn () => Invoice::whereNotNull('credit_deal_id')->where('kind', ChargeKind::Service)->where('state', InvoiceState::Paid)
            ->selectRaw('credit_deal_id, min(created_at) as at')->groupBy('credit_deal_id')
            ->pluck('at', 'credit_deal_id')->map(fn ($at) => Carbon::parse($at)));
    }

    /**
     * Письмо страховой по сделке ждёт разбора (03.11.2026, `Offers\ReplyReview`): менеджер о нём не знает, пока админ не покажет
     * выбранное — наш ход, что бы ни было на этапе. Когда пришло первое неразобранное.
     */
    public function replyPending(): ?Carbon
    {
        return $this->track === Track::Sale ? ReplyReview::waiting()->get($this->offer_id) : null;
    }

    /**
     * Чей ход — так, как видит менеджер (03.11.2026, владелец: «не говорим даже, что пришёл ответ»): ответ поставщика на письмо
     * шага (и наш недошедший) переводит ход к нам — менеджер видит прежнее «Ждём поставщика». Его страница, строки, разделы.
     */
    public function waitsForManager(): WaitsFor
    {
        return $this->waitsFor() === WaitsFor::Us && in_array($this->letterStatus(), ['replied', 'bounced'], true) ? WaitsFor::Supplier : $this->waitsFor();
    }

    /**
     * Менеджер не ответил про выросшую закупочную к сроку (28.10.2026, `RepriceAsk`) — горит у нас: позвонить или ответить
     * за него. Только сделка: подтверждения в «Сделках» нет.
     */
    public function priceAskLate(): ?Carbon
    {
        $due = $this->track === Track::Sale ? RepriceAsk::dealDue()->get($this->offer_id) : null;

        return $due?->isPast() ? $due : null;
    }

    /** Менеджер сделки назвал новую цену после переоценки (10.11.2026, `RepriceAsk::OFFERED`) — решаем мы. Когда назвал. */
    public function priceOffered(): ?Carbon
    {
        return $this->track === Track::Sale ? RepriceAsk::dealOffered()->get($this->offer_id) : null;
    }

    /** Ждёт решения переоценка закупочной (28.10.2026, `Offers\Reprice`) — наш ход, что бы ни было на этапе. */
    public function repricePending(): bool
    {
        return $this->track === Track::Sale && $this->offer?->pendingReprice !== null;
    }

    /**
     * Переоценку письмом разобрали, покупатель по новой цене есть (менеджер сделки согласен или не спрашивали), а поставщику
     * ещё не ответили (04.11.2026, `RepriceFlow`) — наш ход. Та переоценка — или null.
     */
    public function repriceUnanswered(): ?Reprice
    {
        $deal = $this->track === Track::Sale ? $this->deal : null;
        if (! $deal || ! $deal->isActive() || $this->letterRepriceKnown === false) {
            return null;
        }
        // Т-Страхование до нашего «Письма о покупке»: ответом на их «Цену за Лот» будет оно (`SupplierLetterWait`, 15.11.2026).
        if ($this->offer && SupplierLetterWait::beforeOurLetter($this->offer)) {
            return null;
        }

        return Reprice::where('offer_id', $this->offer_id)->where('state', Reprice::APPLIED)->where('source', 'letter')->whereNull('answered_at')
            ->where('created_at', '>=', $deal->since())
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('reprice_asks')->where('deal_id', $deal->id)->whereIn('state', RepriceAsk::OPEN))
            ->latest('id')->first();
    }

    /**
     * Шаг «Забрать автомобиль», а везёт логистика (`SyncHandover::turn` ставит ход наш, чтобы у менеджера не было
     * часов «Заберите»). В CRM делать нечего — шаг пройдёт сам по «Привёз» (27.10.2026, владелец: Volvo «идёт 8 д» в «Ваш ход»).
     * Ход наш потому, что менеджеру, который забирает сам, не показан контакт (`ContactDue`), — не вывоз: дело «Показать контакты
     * менеджеру», а не «Ждём вывоз» с «Водитель не назначен» (10.12.2026, `ContactDueTest`).
     */
    public function carried(): bool
    {
        return $this->waits_for === WaitsFor::Us && $this->track === Track::Sale && $this->stage->handsStep() && $this->contactDue() === null;
    }

    /** Блок письма об интересе (первое письмо поставщику после «Принять»). */
    public const AGREE_BLOCK = 'Согласование с поставщиком';

    /**
     * Запасное дело — именем шага. Но шаг «Ждём …» с нашим ходом так не называем (18.11.2026, владелец: «в группе „Ждём“ не должно быть
     * ни одной сделки, по которой ход наш»): у такого шага должно быть своё дело в `todo` — пока его нет, «Проверить: …» и запись в журнал.
     */
    private function fallbackTitle(): string
    {
        $name = $this->stage->name;
        if (! str_starts_with(mb_strtolower($name), 'ждём')) {
            return $name;
        }
        Log::warning('deals: наш ход на шаге ожидания без своего дела', ['stage' => $name, 'offer' => $this->offer_id]);

        return 'Проверить: '.mb_lcfirst($name);
    }

    /**
     * Что пишем поставщику на шаге — по шаблону письма шага: [вид, дело словом] (группы вкладки «Написать поставщику»).
     * Шаблона нет — по названию шага.
     *
     * @return array{string, string}
     */
    public static function letterAction(Stage $stage): array
    {
        // Название шаблона — раз на запрос: строк сделок сотни, шаблонов единицы.
        $name = $stage->template_id ? ShowMemo::get('template-name:'.$stage->template_id, fn () => Template::whereKey($stage->template_id)->value('name')) : null;
        // Документы поставщику — по метке вложения, а не названию: название правят в настройках почты.
        if ($stage->template_id && ShowMemo::get('template-attach:'.$stage->template_id, fn () => Template::whereKey($stage->template_id)->value('attach')) === Template::SALE_DOCS) {
            return ['docs', 'Отправить документы'];
        }

        return match ($name) {
            'Поставщику: уведомление о покупке', 'Поставщику: запрос контактов' => ['interest', 'Проявить интерес'],
            'Поставщику: подтверждение покупки' => ['confirm', 'Подтвердить актуальность'],
            'Поставщику: реквизиты для счёта' => ['requisites', 'Отправить реквизиты'],
            'Поставщику: документ об оплате' => ['payment', 'Отправить чек'],
            'Поставщику: запись на подписание' => ['signing', 'Записаться на подписание'],
            default => ['stage', 'Написать поставщику'],
        };
    }

    /**
     * Что сделать нам — для «Ваш ход» в «Сделках» (27.10.2026, владелец: «не видно, что нужно сделать, а что просто
     * просрочено»): группа (`key`, `title` глаголом, `rank` — порядок групп), с какого момента ждёт (`since`) и кнопка
     * строки (`letters` — окно писем, `href` — ссылка, `tel`). Заявка Каркаде — кнопка у группы, одна на вендора.
     * Не наш ход — null. @return array{key: string, title: string, rank: int, since: ?Carbon, button: ?array}|null
     */
    public function todo(): ?array
    {
        if (! $this->needsUs()) {
            return null;
        }
        $offer = $this->offer;
        $ask = $this->extraAsk();
        // С входа в шаг, а не в его блок (22.12.2026, владелец по 2610182309: менеджер только что приложил платёжку, а «Отправить чек» уже
        // «7 дней» красным — блок «Оплата» начался неделю назад).
        $since = $this->entered_at ?? $this->block_entered_at;
        $letter = $this->awaitsInvoice() ? null : $this->letterStatus();
        $todo = fn (string $key, string $title, int $rank, ?Carbon $at = null, ?array $button = null) => ['key' => $key, 'title' => $title, 'rank' => $rank, 'since' => $at ?? $since, 'button' => $button];
        $write = fn (string $label) => ($url = $offer->vendorLetterUrl($this->stage)) ? ['label' => $label, 'letters' => $url] : null;

        // Деньги пришли, а счёта нет — что дооформить, прежними кнопками (12.11.2026): продажа — «Продана» гаража, покупатель —
        // «Заполнить за менеджера» (для договора). «Выставить счёт» и прочее — нет (17.11.2026, владелец: «если деньги уже
        // пришли — значит счёт выставили вне системы, его тут никогда не выставят»): шаг оплаты проходит сам (`MoneyIn`).
        $car = $this->deal?->buyer_id ? null : $this->deal?->garageCar;
        $gap = ($at = $this->moneyArrived()) ? ($car && ! $car->isSold() ? 'price' : $this->deal->invoiceGap()) : null;
        // Гаражная без цены продажи — дела нет (27.11.2026, владелец: «деньги пришли — должны сами вписываться, зачем дополнительное
        // действие»; «цену продажи менеджер вписывает, пока её нет — и счёта нет»): пришедшее уже в оплатах сделки, счёт встанет на
        // остаток, когда назовут цену.
        $garageUnpriced = $gap === 'price' && $this->deal?->garageCar && ! $this->deal->garageCar->isSold();
        // Поставщик по комиссии: деньги пришли — договор подписан, реквизиты покупателя не дело (`SovcomPaid`, 30.11.2026).
        $signed = in_array($gap, ['buyer', 'passport'], true) && SovcomPaid::applies($this->deal);
        if ($at && ! $garageUnpriced && ! $signed && in_array($gap, ['price', 'buyer', 'passport'], true)) {
            // Нет покупателя или его данных — это реквизиты, а не деньги (30.11.2026, владелец: «в „Деньги пришли“ висит „Нужен
            // покупатель“ — это „Нужны реквизиты“»): вкладка «Проверить реквизиты» (`DealTabs::of`), дело — что заполнить.
            [$title, $label, $href] = match ($gap) {
                'price' => ['Оплата пришла: записать продажу', 'Записать', '/offers/'.$offer->number.'?sold=1'],
                'buyer' => ['Указать покупателя', 'Заполнить', '/offers/'.$offer->number.'?buyer=1#invoice-buyer'],
                default => ['Заполнить данные покупателя', 'Заполнить', '/offers/'.$offer->number.'?buyer=1#invoice-buyer'],
            };

            // Ключ — по тому, чего не хватает: группа «Ваш ход» берёт заголовок у ключа, а не у строки.
            return $todo('gap:paid-'.$gap, $title, 1, $at, ['label' => $label, 'href' => $href]);
        }

        if ($due = $this->priceAskLate()) {
            return $todo('price-ask', 'Менеджер не ответил про закупочную', 0, $due,
                ($phone = $this->deal?->buyer?->phone) ? ['label' => 'Телефон менеджера', 'tel' => $phone] : ['label' => 'Открыть', 'href' => '/offers/'.$offer->number]);
        }

        if ($at = $this->priceOffered()) {
            return $todo('price-offer', 'Менеджер назвал новую цену', 0, $at, ['label' => 'Открыть', 'href' => '/offers/'.$offer->number]);
        }

        // Переоценка — раньше «Разобрать ответ» (04.11.2026, владелец: острый вопрос — она, а не письмо).
        if ($this->repricePending()) {
            // Задаче — суммами, строке списка — коротко (27.12.2026: четыре снижения на 1,15 млн ₽ до трёх недель стояли без решения — по «Решить по переоценке» не видно).
            $r = $offer->pendingReprice;
            $task = $r->from_price && $r->to_price
                ? 'Поставщик '.($r->to_price < $r->from_price ? 'снизил' : 'поднял').' цену: '.\App\Support\Money::plain($r->from_price, sign: false).' → '.\App\Support\Money::rub($r->to_price) : null;

            return $todo('reprice', 'Решить по переоценке', 0, $r->created_at, ['label' => 'Открыть', 'href' => '/offers/'.$offer->number]) + ['task' => $task];
        }

        if ($answer = $this->repriceUnanswered()) {
            return $todo('reprice-answer', 'Ответить поставщику про переоценку', 0, $answer->decided_at, ['label' => 'Открыть', 'href' => '/offers/'.$offer->number]);
        }

        // Менеджер сам попросил «Доп. запрос…» (27.11.2026, `Offers\ExtraWant`) — написать поставщику с его галками.
        if ($ask?->phase() === ExtraAsk::WANTED) {
            return $todo('extra-want', 'Написать доп. запрос', 0, $ask->asked_at, ['label' => 'Написать', 'letters' => ExtraWant::letterUrl($ask, $offer)]);
        }

        // Поставщик ответил на доп. просьбу — показать менеджеру (или «Вопрос не решён»): своим делом, а не «Прочитать ответ».
        if ($ask?->phase() === ExtraAsk::SHOW) {
            return $todo('extra-show', 'Показать ответ менеджеру', 0, $ask->answered_at, ['label' => 'Открыть', 'href' => '/offers/'.$offer->number]);
        }

        if ($at = $this->replyPending()) {
            return $this->replyTodo($todo, $at);
        }

        // Выдана с нашей парковки, а поставщику никто не платил (28.12.2026, `ParkHanded`): купил, похоже, другой — проверить и закрыть.
        if ($at = $this->handedUnpaid()) {
            return $todo('handed-unpaid', 'Проверить, кто купил ТС', 1, $at, ['label' => 'Открыть', 'href' => '/offers/'.$offer->number])
                + ['task' => 'ТС выдана '.$at->format('d.m').' без оплаты, проверить, кто купил'];
        }

        // Счёт и покупатель — дело шага: после письма поставщика (22.12.2026, дела по очереди — `Tasks\Kind::turn`).
        // «Под себя» по комиссии (28.11.2026, `Deal::ownSale`): не продана — дела нет, машина в гараже; продали — покупатель
        // за нами («Указать покупателя»), дальше счёт и договор как у ПРАЙМ.
        if (! $ask && $this->awaitsInvoice() && $this->deal?->staffLed() && in_array($own = $this->deal->invoiceGap(), ['price', 'buyer', 'passport', 'unread', 'files'], true)) {
            // Покупатель уже есть (сделка через поставщика заводит его сама) — не хватает его данных.
            $what = $own === 'buyer' ? 'Указать покупателя' : 'Заполнить данные покупателя';

            return $own === 'price' ? null : $todo('gap:own-buyer', $what, 2,
                button: ['label' => $own === 'buyer' ? 'Указать покупателя' : 'Заполнить', 'href' => '/offers/'.$offer->number.'?buyer=1#invoice-buyer']);
        }

        // Счёт у менеджера уже есть (отправлен или по нему платили, `Deal::invoiceGap` = null) — «Выставить счёт» не дело
        // (30.11.2026, JAC 1142118/2025: оплачен по выписке, а висел «Отправить счёт»).
        if (! $ask && ! $garageUnpriced && $this->awaitsInvoice() && $this->deal?->invoiceGap() !== null) {
            $gap = $this->gap();
            $action = self::gapAction($gap, $this->deal);

            // Группа — делом (`button`), а «Данные не распознались» — что случилось, первой и красным (18.11.2026).
            return $gap === 'unread'
                ? $todo('gap:unread', $action['title'], 1, button: ['label' => $action['button'], 'href' => $action['url']])
                : $todo('gap:'.$gap, $action['button'], 2, button: ['label' => $action['button'], 'href' => $action['url']]);
        }

        // Менеджер сообщил об оплате, проверяем мы (07.12.2026, `PaymentCheck`): «Проверить оплату» — вкладка «Проверить оплату»
        // (`DealTabs::of` по ключу этапа проверки), кнопки «Поступила / Не поступила» — в шаге окна.
        if (! $ask && ($at = $this->paymentClaimed())) {
            return $todo('stage:Проверка оплаты', 'Проверить оплату', 1, $at, ['label' => 'Проверить', 'href' => '/offers/'.$offer->number]);
        }

        // Менеджер забирает сам, а контакта не видел — показать (25.11.2026, `ContactDue`): без него он не знает, кому звонить.
        if ($at = $this->contactDue()) {
            return $todo('contact', 'Показать контакты менеджеру', 0, $at, ['label' => 'Показать', 'href' => '/offers/'.$offer->number.'?contact=1']);
        }

        // Письмо поставщику о вывозе (Совкомбанк) — группой «Написать поставщику». Акт вывоза — дело, только когда
        // акт нам прислали (27.12.2026, `PickupLetters::ACT_SQL`); срочное дело шага (договор, счёт) его не ждёт — показывается первым.
        // Дата вывоза — как было: без неё не забрать.
        if (($pickup = $this->pickupLetter()) && ! ($this->actAside && $pickup['kind'] === 'act')) {
            $url = PickupLetters::due($offer)['url'] ?? null;
            $letter = $todo('letter-pickup:'.$pickup['kind'], $pickup['kind'] === 'act' ? 'Отправить поставщику акт вывоза' : 'Сообщить поставщику дату вывоза', 1,
                $pickup['since'], $url ? ['label' => 'Написать', 'letters' => $url] : null);
            if ($pickup['kind'] !== 'act') {
                return $letter;
            }
            $this->actAside = true;
            try {
                $other = $this->todo();
            } finally {
                $this->actAside = false;
            }

            // Заглушка «название шага» при ходе менеджера — не дело, а «ждём»: тогда остаётся акт.
            $real = $other && empty($other['quiet']) && ! (str_starts_with($other['key'], 'stage:') && $this->waitsFor() !== WaitsFor::Us);

            return $real ? $other : $letter;
        }

        // Ход сделки стоит — дел шага нет.
        if ($ask) {
            return null;
        }

        // Шаг ждёт подписанный договор, а наш менеджеру не отправлен (27.11.2026): готов — дело «Отправить договор» по оплате
        // счёта (`Deal::paperTodo`, вкладка «Отправить договор»), не готов — чего не хватает, там же.
        // Менеджера нет (гараж «Себе») — отправлять договор некому.
        if ($this->waitsFor() === WaitsFor::Us && $this->deal?->buyer_id && $this->deal->awaitsOurContract($this->stage)) {
            $contract = DealContract::for($this->deal);

            return $contract->sendable()
                ? $this->deal->paperTodo() ?? $todo('contract:send', 'Отправить договор менеджеру', 2, $since,
                    ['label' => 'Отправить договор', 'post' => '/work/deals/'.$this->deal->id.'/contract/show', 'confirm' => 'Отправить договор менеджеру?'])
                // Глаголом и что вписать (04.12.2026, владелец: Лиза и Алина «тупо не понимают, что делать»): «Заполнить договор: ПТС,
                // прописка продавца», группа — «Заполнить договор»; кнопка открывает шторку с полями и документами (`?contract=1`).
                : $todo('contract:missing', 'Заполнить договор: '.implode(', ', $contract->gapWords()), 2, $since,
                    ['label' => 'Заполнить', 'href' => '/offers/'.$offer->number.'?contract=1']) + ['group' => 'Заполнить договор'];
        }

        return match (true) {
            // Ответ на письмо шага без разбора («Спасибо» и прочее, что `OnInsurerReply::queue` не заводит): прочитать и отметить шаг.
            // Сделку отменили — ответ по ней не дело (11.12.2026: `reply_at` оставался, и машина висела «Прочитать»).
            $letter === 'replied' && $this->deal?->isActive() => $this->stepReplyTodo($todo),
            $letter === 'bounced' => $todo('bounced', 'Письмо поставщику не дошло', 1, button: $write('Написать снова')),
            // Письмо с реквизитами, а реквизитов нет совсем (18.11.2026, владелец: три случая; `Deal::requisitesState`): платит
            // покупатель — «Запросить реквизиты» у менеджера; запросили на этом шаге — ход его («requisites-asked», вкладка «Спросить
            // менеджера», `DealTabs`); платим мы — свои реквизиты «Заполнить». Внесено не всё — письмо можно: дело «Отправить реквизиты».
            in_array($letter, ['unsent', 'failed'], true) && $this->stage->isRequisitesStep() && $this->deal?->requisitesState() === 'none' => $this->requisitesTodo($todo, $since),
            // Письмо об интересе после «Принять» не ушло (17.11.2026, владелец: «для Альфы обязательно нужно письмо, оч плохо, если
            // приняли, а письмо не отправили — заметно, своей подгруппой, красным»; за день 4 таких у Андрея): первый шаг письма
            // согласования с поставщиком — своим делом первым, красным (`status`, группа `x-table.group danger`).
            // Письмо — группой по тому, что пишем (18.11.2026, владелец: «группу „Написать поставщику“ разбить: „Отправить реквизиты“,
            // „Проявить интерес“, „Подтвердить актуальность“, „Отправить чек“…», `letterAction`). Письмо шага согласования — красным.
            in_array($letter, ['unsent', 'failed'], true) && $this->stage->block?->name === self::AGREE_BLOCK => $todo('letter-agree:'.self::letterAction($this->stage)[0], self::letterAction($this->stage)[1], 0, button: $write('Написать')),
            in_array($letter, ['unsent', 'failed'], true) => $todo('letter:'.self::letterAction($this->stage)[0], self::letterAction($this->stage)[1], 1, button: $write('Написать')),
            $this->consentLate() && ! $this->deal?->noManager() => $todo('consent', 'Менеджер не ответил, берёт ли', 3, $this->deadline_at,
                ($phone = $this->deal?->buyer?->phone) ? ['label' => 'Телефон менеджера', 'tel' => $phone] : null),
            // Заявка Каркаде — тихо (18.11.2026, владелец: «по ним пока тишина, пусть лежат, но не кричат»): в «Написать поставщику»,
            // но серым, без счётчика вкладки и бейджа «Предложений» (`quiet`; `DealTabs::map`, `NEEDS_US_SQL`).
            $this->stage->isRequestStep() => [...$todo('request:'.$offer->vendor_id, 'Отправить заявку поставщику', 4), 'quiet' => true],
            // Письмо Т-Страхования пришло — спросить менеджера (18.11.2026, владелец: «как это „Ждём письмо поставщика“ и при этом ход
            // наш — они туда не зайдут»): своим делом и своей вкладкой «Спросить менеджера», кнопка — тот же выход, что в окне.
            // Письмо о покупке не нужно — переписка с поставщиком была до сделки (07.12.2026, Z691/046/18227/25): то же дело.
            // Менеджера нет (гараж «Себе», 13.12.2026): спрашивать некого — дело самого выхода, согласие дальше пройдёт само (`OwnGarage`).
            $this->deal?->noManager() && ($go = $letter === 'talked' ? $this->stage->exitsFor(Actor::Staff, $this->deal)->first(fn ($x) => $x->to?->asksConsent())
                : ($this->stage->name === SupplierLetterWait::STAGE ? SupplierLetterWait::exitOf($this->stage) : null))
                => $todo('stage:'.$this->stage->name, $go->shownLabel($this->deal), 1, button: ['label' => $go->shownLabel($this->deal), 'post' => '/offers/'.$offer->number.'/exit/'.$go->id]),
            $letter === 'talked' && ($ask = $this->stage->exitsFor(Actor::Staff, $this->deal)->first(fn ($x) => $x->to?->asksConsent())) => $todo('ask-consent', 'Берёт ли в работу', 1, button: ['label' => 'Спросить', 'post' => '/offers/'.$offer->number.'/exit/'.$ask->id, 'confirm' => 'Спросить менеджера, берёт ли в работу?']),
            $this->stage->name === SupplierLetterWait::STAGE && ($ask = SupplierLetterWait::exitOf($this->stage)) => $todo('ask-consent', 'Берёт ли в работу', 1, button: ['label' => 'Спросить', 'post' => '/offers/'.$offer->number.'/exit/'.$ask->id, 'confirm' => 'Спросить менеджера, берёт ли в работу?']),
            // Наша оплата поставщику — тихо (27.11.2026, владелец: «бабки на счёте редко есть, Катя сама зайдёт и посмотрит, не надо
            // светить красным»): во вкладке «Оплатить поставщику» серым, без счётчика и бейджа (`NEEDS_US_SQL`).
            $this->stage->paysOut() => [...$todo('stage:'.$this->stage->name, $this->fallbackTitle(), 5), 'quiet' => true],
            // Гаражная без цены на шаге оплаты счёта — ход менеджера (назвать цену), не наш: дела нет (27.11.2026, Scania 169487
            // попала в «Не распределено» с «Оплата счёта», когда сняли «записать продажу»).
            $garageUnpriced && $this->awaitsInvoice() => null,
            // Проверять нечего: гаражная ещё не продана (22.12.2026, `Deal::sellsFromGarage`).
            $this->stage->isOurPayCheck() && $this->deal?->sellsFromGarage($this->stage) => null,
            // Менеджера нет, счёт у покупателя — ждём его деньги: их видит выписка (22.12.2026).
            $this->stage->isPayStep() && $this->deal?->noManager() && $this->deal->hasManagerInvoice() => null,
            // Ход не наш, а своего дела выше не нашлось — его и нет (22.12.2026, 2612145508: гаражная, деньги пришли раньше цены, — «Забрать
            // автомобиль» менеджера стояло задачей Андрея).
            $this->waitsFor() !== WaitsFor::Us => null,
            default => $todo('stage:'.$this->stage->name, $this->fallbackTitle(), 5),
        };
    }

    /**
     * Письма поставщика на разборе — дело по тому, что в главном письме (30.11.2026, владелец: «во вкладке „Поставщик ответил“ всё
     * в одну кучу свалено, она не понимает, что ей делать»; с 27.12.2026 — по теме, `LetterTopic`): отказал — окно машины («Поставщик отказал…» в
     * нём); счёт и что дать менеджеру — страница со шторкой «Что видит менеджер» (`?review=1`); просят или спрашивают — окно писем
     * на этом письме с ответом; прочее — «Прочитано» одним нажатием (то же «Не показывать»). `letter` — письмо для строки.
     */
    private function replyTodo(\Closure $todo, Carbon $at): array
    {
        $number = $this->offer->number;
        $lead = ReplyReview::leads()->get($this->offer_id);
        // Просят реквизиты, а счёт — на нас (Р.О.С., ПРАЙМ): менеджеру показывать нечего, отвечаем сами (09.12.2026, Z691/046/02300/26:
        // письмо показали Корабельникову, Андрей писал Альфе руками).
        $asks = $lead && $lead['topic'] === LetterTopic::Requisites && $this->deal;
        // Чьи реквизиты — ещё не выбрали (12.12.2026, `ChooseRequisites`): «Реквизиты» открывает окно машины, выбор — в шаге.
        $choose = $asks && ! $this->deal->scheme_fixed_at && $this->offer->vendor?->pay_before_pickup
            && \App\Offers\Actions\ChooseRequisites::offers($this->deal) && $this->deal->requisitesSendUrl();
        $requisites = ! $choose && $asks && ($this->deal->schemeOf()->paysCar() || $this->deal->isGarageUs())
            ? $this->deal->requisitesSendUrl() : null;
        $topic = $lead['topic'] ?? LetterTopic::Read;
        $action = $topic->action();
        $button = match (true) {
            (bool) $choose => ['label' => 'Реквизиты', 'row' => true],
            (bool) $requisites => ['label' => 'Реквизиты', 'letters' => $requisites],
            $action === 'declined' || ! $lead => ['label' => 'Открыть', 'row' => true],
            $action === 'answer' => ['label' => 'Ответить', 'letters' => '/offers/'.$number.'/letters?'.http_build_query(['reply' => 1, 'at' => $lead['letter']->id])],
            $action === 'read' && $this->deal => ['label' => 'Прочитано', 'post' => '/work/deals/'.$this->deal->id.'/reviews/done?read=1'.($lead ? '&message='.$lead['letter']->id : '')],
            // Счёт поставщика, а платим мы («Через Р.О.С.», ПРАЙМ): менеджеру показывать нечего — «Счёт получен» (`TakeSupplierInvoice`;
            // до 03.12.2026 — кнопкой плашки письма в ходе сделки, плашку сняли).
            $action === 'invoice' && $this->deal && ! $this->deal->paysSupplierSelf() => ['label' => 'Счёт получен', 'post' => '/work/deals/'.$this->deal->id.'/reviews/invoice'],
            default => ['label' => 'Показать', 'href' => '/offers/'.$number.'?review=1'],
        };

        // Группы — по срочности дела, а не по алфавиту (`rank`).
        return [...$todo('reply:'.$topic->value, $topic->task(), $topic->rank(), $at, $button), 'letter' => $lead['letter'] ?? null, 'letters' => $lead['count'] ?? 0,
            'also' => array_map(fn (LetterTopic $t) => mb_lcfirst($t->short()), $lead['also'] ?? [])];
    }

    /** Ответ на письмо шага без разбора («Спасибо» и прочее, что `queue` не заводит): тема — по последнему письму поставщика. */
    private function stepReplyTodo(\Closure $todo): array
    {
        $letter = \App\Offers\SupplierLetters::stepReply($this->offer);
        $topic = $letter ? LetterTopic::of($letter, $this->offer) : LetterTopic::Read;

        return [...$todo('reply:'.$topic->value, $topic->task(), $topic->rank(), $this->replyAt(), ['label' => 'Открыть', 'letters' => '/offers/'.$this->offer->number.'/letters']), 'letter' => $letter];
    }

    /** Дело шага «Письмо с реквизитами», когда реквизитов нет совсем (`todo`). */
    private function requisitesTodo(\Closure $todo, ?Carbon $since): array
    {
        $deal = $this->deal;
        $number = $this->offer->number;
        if ($deal->schemeOf()->paysCar() || $deal->isGarageUs() || ! $deal->buyer_id) {
            return $todo('requisites', (string) $deal->requisitesGap(), 1, button: ['label' => 'Заполнить', 'href' => $deal->buyer_id && ! $deal->schemeOf()->paysCar() && ! $deal->isGarageUs()
                ? '/offers/'.$number.'?buyer=1#invoice-buyer' : Surface::Park->url('/money/parties')]);
        }
        // Запросили на этом шаге — отметка шага (`AskBuyer::nudge`, `payload.buyer_asked`; новый вход её сбрасывает), 11.12.2026: при входе
        // менеджера просят сами (`OnInsurerReply`) в ту же секунду, и сравнение времён через раз показывало «Запросить реквизиты», хотя уже
        // запросили. Время — для прежних отметок.
        if (isset($this->payload['buyer_asked']) || ($deal->buyer_asked_at && $since && $deal->buyer_asked_at->gt($since))) {
            return $todo('requisites-asked', 'Ждём реквизиты от менеджера', 1, $deal->buyer_asked_at);
        }

        return $todo('requisites', 'Запросить реквизиты', 1, button: ['label' => 'Запросить', 'post' => '/offers/'.$number.'/ask-buyer', 'confirm' => 'Запросить реквизиты у менеджера?']);
    }

    /**
     * Статус шага одной строкой — одна дверь для строк гаража и сделок, «Что сейчас» и телефона (17.11.2026, владелец: «очень
     * непонятные описания», «подготовка, если переоценка», «просрочено 34д 14ч — лучше просто красным»): наше дело — названием
     * из `todo`, тем же, что у групп, зелёным (и под своей группой: «ещё раз написать не повредит»); не наше — кого ждём, серым;
     * просрочено — красным. Длительности в тексте нет — подсказкой (`hint`). Никого не ждём — null. Где машина и кто её
     * везёт — не здесь: это окно и логистика.
     *
     * @return array{text: string, tone: string, hint: ?string}|null
     */
    public function status(): ?array
    {
        $ask = $this->extraAsk();
        $late = $this->isOverdue();
        $hint = $this->deadline_at && ! $ask ? ($late ? Ago::overdue($this->deadline_at) : Ago::left($this->deadline_at)) : null;
        if ($todo = $this->todo()) {
            // Дела не по сроку шага (переоценка, письмо на разбор, деньги) горят своим: срок шага к ним не относится.
            $own = ! preg_match('/^(reprice|reply|price-offer|gap:paid)/', $todo['key']);
            $red = in_array($todo['key'], ['price-ask', 'consent', 'reply:declined'], true) || str_starts_with($todo['key'], 'letter-agree:') || ($own && $late);
            $title = DealTabs::TODO_TITLES[$todo['title']] ?? $todo['title'];

            return ['text' => mb_lcfirst($title), 'tone' => match (true) {
                ! empty($todo['quiet']) => 'text-ink-muted',
                $red => 'text-danger',
                default => 'text-accent-text',
            }, 'hint' => $own && empty($todo['quiet']) ? $hint : null];
        }
        // Доп. просьба держит сделку — чего ждём (18.11.2026): ответа поставщика или решения менеджера.
        if ($ask) {
            return ['text' => $ask->phase() === ExtraAsk::MANAGER ? 'ждём решения менеджера' : 'ждём ответа на доп. просьбу', 'tone' => 'text-ink-muted',
                'hint' => 'просьба ушла '.Ago::at($ask->asked_at, true).': '.$ask->phrase()];
        }
        if ($this->carried()) {
            return ['text' => 'везёт логистика', 'tone' => 'text-ink-muted', 'hint' => null];
        }
        $deal = $this->track === Track::Sale ? $this->deal : null;
        // Гаражная «платит менеджер» до продажи — платить не за что, срока нет (17.11.2026, владелец): её место — «Гараж», и
        // статус — этап гаража («подготовка», «в продаже»), как у машин после сделки; группа там — тот же этап.
        if ($deal?->sellsFromGarage($this->stage)) {
            return ['text' => $deal->garageCar ? mb_lcfirst($deal->garageCar->state->label()) : 'продаёт', 'tone' => 'text-ink-muted', 'hint' => null];
        }
        // Счёта нет, потому что менеджер не дал покупателя или паспорт, — так и сказать, чего ждём (17.11.2026).
        $gap = $deal && $this->waitsFor() === WaitsFor::Manager && $this->stage->isPayStep() ? $deal->invoiceGap() : null;
        $text = match (true) {
            $this->letterStatus() === 'sent' => 'ждём ответа поставщика',
            $this->waitsFor() === WaitsFor::Supplier => 'ждём поставщика',
            $gap === 'buyer' => 'нужен покупатель',
            $gap === 'passport' => 'не хватает данных покупателя',
            $gap === 'unread' => 'данные не распознались',
            // «Под себя» — менеджера нет: ждём покупателя (оплату, подписанный договор).
            $this->waitsFor() === WaitsFor::Manager && $deal?->staffLed() => $this->stage->isPayStep() ? 'ждём оплату покупателя' : 'ждём покупателя',
            $this->waitsFor() === WaitsFor::Manager => 'ждём менеджера',
            default => null,
        };
        if ($text === null) {
            return null;
        }
        if ($this->letterStatus() === 'sent' && ($at = $this->letterAt())) {
            $hint = 'письмо ушло '.Ago::at($at, true).($hint ? ', '.$hint : '');
        }

        return ['text' => $text, 'tone' => $late ? 'text-danger' : 'text-ink-muted', 'hint' => $hint];
    }

    /**
     * Менеджер не дал согласия в срок (27.10.2026, владелец: «горит у нас, решаем сами» — позвонить, отдать резерву, отменить).
     * Ход остаётся его: кнопки «Беру в работу» / «Я передумал» живы, у него — красным «просрочено».
     */
    public function consentLate(): bool
    {
        return $this->overdue_at !== null && $this->waitsFor() === WaitsFor::Manager && $this->stage->asksConsent() && ! $this->extraAsk();
    }

    // `letter_by_hand` — «Без письма — сообщили сами» (`SkipLetter`): печатался в шаге строкой «letter_by_hand: 1» (16.11.2026).
    /** Служебные ключи позиции (письмо поставщику) — не поля этапа: на экране их нет. */
    // `buyer_asked` — реквизиты у менеджера запросили на этом шаге (`AskBuyer::nudge`, 11.12.2026): печатался строкой «buyer_asked: …».
    public const LETTER_KEYS = ['letter_id', 'letter_at', 'reply_at', 'letter_failed', 'letter_bounced', 'letter_by_hand', 'letter_skip', 'buyer_asked', 'letters_from'];

    /** Поля этапа, что вписали люди (адрес, дата вывоза…), — без служебных ключей. */
    public function fields(): array
    {
        return array_diff_key($this->payload ?? [], array_flip(self::LETTER_KEYS));
    }

    public function letterAt(): ?Carbon
    {
        return isset($this->payload['letter_at']) ? Carbon::parse($this->payload['letter_at']) : null;
    }

    public function replyAt(): ?Carbon
    {
        return isset($this->payload['reply_at']) ? Carbon::parse($this->payload['reply_at']) : null;
    }

    /**
     * Этап оплаты, а счёта ещё нет: наш ход — выставить счёт. Менеджер платит поставщику по его счёту (`Deal::paysSupplierOn`)
     * — нашего счёта тут нет вовсе, наш ход — показать счёт поставщика (20.11.2026, владелец по 7925/046/01102/26: «тут должна
     * быть кнопка „Показать счёт“, а не „Вписать услуги подбора“, это же от Альфы счёт»).
     */
    public function awaitsInvoice(): bool
    {
        return $this->waits_for === WaitsFor::Us && $this->stage->isPayStep() && ! $this->deal?->paysSupplierOn($this->stage);
    }

    /**
     * Чего не хватает этапу оплаты, когда ход наш: `share` — гаражной не вписана наша доля, `invoice` — счёт не встал
     * сам (`Deal::invoiceGap`). «Укажите покупателя» у ПРАЙМ — ход менеджера, сюда не попадает.
     */
    public function gap(): ?string
    {
        if (! $this->awaitsInvoice()) {
            return null;
        }
        // Через связь: списки, где часы стоят в каждой строке, грузят её разом (`with('deal')`).
        $gap = $this->deal?->invoiceGap();
        // «Под себя» (`Deal::ownSale`): покупателя называем мы — «Указать покупателя», а не «Выставить счёт» руками.
        if ($this->deal?->staffLed() && in_array($gap, ['buyer', 'passport', 'unread', 'files'], true)) {
            return 'own-buyer';
        }

        return in_array($gap, ['share', 'commission', 'ros_requisites', 'send', 'unread'], true) ? $gap : 'invoice';
    }

    /**
     * Что сделать нам, когда счёт не встал сам: заголовок уведомления, подпись кнопки и куда она ведёт (CRM). Одно место
     * для ленты, Telegram, часов и пути. @return array{title: string, button: string, url: string}
     */
    public static function gapAction(?string $gap, Deal $deal): array
    {
        // Прямо на страницу машины к «Деньгам»: `/work/deals/N` у гаражной уводит на `#garage`, и якорь терялся (19.11.2026).
        $money = Surface::Crm->url('/offers/'.$deal->offer->number.'#money');

        return match ($gap) {
            'own-buyer' => ['title' => 'Указать покупателя', 'button' => 'Указать покупателя', 'url' => Surface::Crm->url('/offers/'.$deal->offer->number.'?buyer=1#invoice-buyer')],
            'share' => ['title' => 'Вписать услуги подбора', 'button' => 'Вписать услуги подбора', 'url' => $money],
            'commission' => ['title' => 'Назначить вознаграждение', 'button' => 'Назначить вознаграждение', 'url' => $money],
            // Паспорт приложен, а нужного счёту в нём не распознали (18.11.2026) — вписать по скану, шторка данных со сканом.
            'unread' => ['title' => 'Данные не распознались', 'button' => 'Внести данные', 'url' => Surface::Crm->url('/offers/'.$deal->offer->number.'?buyer=1#invoice-buyer')],
            // Счёт готов, менеджер его не видит, пока сотрудник не проверит и не отправит (16.11.2026). Что уходит — ссылка на оплату
            // подбора или счёт за ТС (`Billing\PayOffer`, 17.11.2026, владелец: «кажется, что это счёт на машину»).
            'send' => (function () use ($deal, $money) {
                $linked = PayOffer::unsent($deal)->contains(fn ($i) => PayOffer::linked($i));

                if ($deal->staffLed()) {
                    return ['title' => 'Выставить счёт покупателю', 'button' => 'Выставить счёт', 'url' => $money];
                }

                return $linked ? ['title' => 'Отправить менеджеру ссылку на оплату', 'button' => 'Отправить ссылку', 'url' => $money]
                    : ['title' => 'Отправить счёт менеджеру', 'button' => 'Отправить счёт', 'url' => $money];
            })(),
            // Реквизиты продавцов правятся на парковке («Реквизиты»), Р.О.С. — первой строкой «мы».
            'ros_requisites' => ['title' => 'Заполнить реквизиты Р.О.С.', 'button' => 'Заполнить реквизиты Р.О.С.', 'url' => Surface::Park->url('/money/parties')],
            default => ['title' => 'Выставить счёт', 'button' => 'Выставить счёт', 'url' => Surface::Crm->url('/work/invoices/new?offer='.$deal->offer->number)],
        };
    }

    /** Идущая сделка оффера этой позиции. */
    public function deal(): HasOne
    {
        return $this->hasOne(Deal::class, 'offer_id', 'offer_id')->active();
    }

    /** `needsUs()` одним SQL-условием над `offer_positions` — для скоупа, сортировок и подзапросов. */
    // coalesce — пустой payload даёт null, и «не наш ход» (`whereNot`) терял такие позиции. Подписи согласия — `Outcome::TAKES`.
    // Заявка Каркаде (исход «Заявка отправлена») — тихое дело, в бейдж не идёт (18.11.2026, `todo` `quiet`); наша оплата поставщику
    // (поле шага «Дата оплаты», «Номер платёжки» — `Stage::isPayField`) — тоже (27.11.2026).
    // Ход наш на шаге получения под логистикой (`carried`) — не наш: этап с исходом менеджера «Автомобиль забрал» или шаг
    // связи перед ним (`Stage::handsStep`).
    // Метки письма — только на этапе письма (`Stage::isLetterStep`), «менеджер не ответил» — только пока ход его
    // (`consentLate`): без этого число пилюли «Ваш ход» расходилось со строками (27.10.2026). Ждущая переоценка — `repricePending`,
    // письмо на разбор — `replyPending`, ответ поставщику на переоценку — `repriceUnanswered`, письмо о вывозе — `pickupLetter`, контакт менеджеру — `contactDue`.
    public const NEEDS_US_SQL = 'coalesce(((not '.ExtraAsk::HOLDS_SQL.") and ((coalesce(offer_positions.waits_for, (select s.waits_for from workflow_stages s where s.id = offer_positions.stage_id)) = 'us'
            and not exists (select 1 from workflow_exits x where x.stage_id = offer_positions.stage_id and lower(x.label) = 'заявка отправлена')
            and not exists (select 1 from workflow_stages s2, jsonb_array_elements(coalesce(s2.staff_fields::jsonb, '[]'::jsonb)) f
                where s2.id = offer_positions.stage_id and lower(f->>'label') ~ 'оплат|платёж|платеж|перевод')
            and not (coalesce(offer_positions.waits_for, '') = 'us' and exists (select 1 from workflow_exits x where x.stage_id = offer_positions.stage_id
                and x.actor = 'manager' and (lower(x.label) = 'автомобиль забрал' or exists (select 1 from workflow_exits y where y.stage_id = x.to_stage_id
                    and y.actor = 'manager' and lower(y.label) = 'автомобиль забрал')))))
        or (exists (select 1 from workflow_stages s where s.id = offer_positions.stage_id and s.template_id is not null and s.waits_for = 'supplier')
            and (offer_positions.payload ?? 'reply_at' or offer_positions.payload ?? 'letter_bounced'
                or (offer_positions.payload ?? 'letter_failed' and not offer_positions.payload ?? 'letter_at')))
        or (offer_positions.overdue_at is not null
            and coalesce(offer_positions.waits_for, (select s.waits_for from workflow_stages s where s.id = offer_positions.stage_id)) = 'manager'
            and exists (select 1 from workflow_exits x where x.stage_id = offer_positions.stage_id
                and x.actor = 'manager' and lower(x.label) in ('беру в работу', 'покупаю')))))
        or (offer_positions.track = 'sale' and ".ExtraAsk::SHOW_SQL.")
        or (offer_positions.track = 'sale' and exists (select 1 from offer_reprices r where r.offer_id = offer_positions.offer_id and r.state = 'pending'))
        or (offer_positions.track = 'sale' and exists (select 1 from reply_reviews rr join deals d on d.id = rr.deal_id
            where rr.offer_id = offer_positions.offer_id and rr.state = 'pending' and ".Deal::ACTIVE_D."))
        or (offer_positions.track = 'sale' and exists (select 1 from deals d where d.offer_id = offer_positions.offer_id and ".Deal::ACTIVE_D.')
            and '.PickupLetters::DUE_SQL.")
        or (offer_positions.track = 'sale' and ".ContactDue::DUE_SQL.")
        or (offer_positions.track = 'sale' and ".PaymentCheck::DUE_SQL.")
        or (offer_positions.track = 'sale' and ".ParkHanded::DUE_SQL.")
        or (offer_positions.track = 'sale' and exists (select 1 from reprice_asks a join deals d on d.id = a.deal_id
            where a.offer_id = offer_positions.offer_id and a.state in ('pending', 'countered') and a.due_at < now() and ".Deal::ACTIVE_D."))
        or (offer_positions.track = 'sale' and exists (select 1 from reprice_asks a join deals d on d.id = a.deal_id
            where a.offer_id = offer_positions.offer_id and a.state = 'offered' and ".Deal::ACTIVE_D."))
        or (offer_positions.track = 'sale' and exists (select 1 from deals d join billing_invoices ci on ci.credit_deal_id = d.id
            and ci.kind = 'service' and ci.state = 'paid' where d.offer_id = offer_positions.offer_id and ".Deal::ACTIVE_D."
            and not exists (select 1 from billing_invoices si where si.deal_id = d.id and si.kind = 'sale' and si.state <> 'void')))
        or (offer_positions.track = 'sale' and exists (select 1 from offer_reprices r join deals d on d.offer_id = r.offer_id
            where r.offer_id = offer_positions.offer_id and r.state = 'applied' and r.source = 'letter' and r.answered_at is null
                and ".Deal::ACTIVE_D." and r.created_at >= d.created_at
                and not exists (select 1 from reprice_asks a where a.deal_id = d.id and a.state in ('pending', 'offered', 'countered'))
                and not exists (select 1 from workflow_stages ws where ws.id = offer_positions.stage_id
                    and ws.name in ('Ждём письмо поставщика', 'Согласие менеджера', 'Письмо о покупке')
                    and (offer_positions.payload->>'letter_at') is null
                    and exists (select 1 from workflow_stages w2 where w2.workflow_id = ws.workflow_id and w2.name = 'Ждём письмо поставщика')))), false)";

    /** Позиции, где нужно наше действие, — `needsUs()` в SQL. */
    public function scopeNeedsUs($q)
    {
        return $q->whereRaw(self::NEEDS_US_SQL);
    }

    /** Позиции, где ход за этим участником, — тем же правилом, что `waitsFor()`, в SQL. */
    public function scopeWaiting($q, WaitsFor $who)
    {
        return $q->where(fn ($w) => $w->where('offer_positions.waits_for', $who->value)
            ->orWhere(fn ($x) => $x->whereNull('offer_positions.waits_for')->whereHas('stage', fn ($s) => $s->where('waits_for', $who))));
    }
}
