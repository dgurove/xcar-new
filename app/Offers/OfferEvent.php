<?php

namespace App\Offers;

use App\Garage\CarState;
use App\Garage\GaragePayer;
use App\Support\Ago;
use App\Support\Changes;
use App\Support\FastAttributes;
use App\Support\Money;
use App\Support\Plural;
use App\Users\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Строка истории машины (`car_events`, 29.10.2026: одна история от закупки до сделки). Где это было — дорожка: продажа
 * (`offer_id`) или лот закупки (`purchase_car_id`); машина (`car_id`) — у всех, её «История» читает `Cars\Car::events`.
 */
#[Fillable(['car_id', 'offer_id', 'purchase_car_id', 'user_id', 'type', 'payload'])]
class OfferEvent extends Model
{
    use FastAttributes;

    const UPDATED_AT = null;

    protected $table = 'car_events';

    protected static function booted(): void
    {
        // Запись через связь предложения (`$offer->events()->create`) машину не знает — берётся у предложения.
        static::creating(function (self $e) {
            $e->car_id ??= $e->offer_id ? Offer::withoutGlobalScopes()->whereKey($e->offer_id)->value('car_id') : null;
        });
    }

    protected function casts(): array
    {
        return ['type' => OfferEventType::class, 'payload' => 'array'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Строка лота закупки, а не продажи. */
    public function inPurchase(): bool
    {
        return $this->purchase_car_id !== null;
    }

    /**
     * Лот Мигторга, откуда запись (`payload.lot`); у записей до 05.10.2026 номера не было — лот, взятый предложением.
     * Ссылка на объявление стоит в строке истории.
     */
    public function migtorgLot(): ?int
    {
        if (($this->payload['source'] ?? null) !== 'migtorg') {
            return null;
        }

        return ($this->payload['lot'] ?? null) ?: once(fn () => DB::table('migtorg_lots')->where('offer_id', $this->offer_id)->orderByDesc('id')->value('id'));
    }

    /**
     * Запись только для админа (15.10.2026): подтверждения и их цены (модератору подтверждения не видны), сделка, гараж,
     * оценки, ответы и письма поставщику, правки цен продажи и денег сделки — модератор их в «Истории» не видит.
     */
    public function adminOnly(): bool
    {
        return $this->inPurchase() || in_array($this->type, [OfferEventType::BidPlaced, OfferEventType::BidWithdrawn, OfferEventType::BidAccepted, OfferEventType::BidDeclined,
            OfferEventType::Counter, OfferEventType::Garage, OfferEventType::Estimate, OfferEventType::InsurerReplied, OfferEventType::SupplierLetter, OfferEventType::Parallel, OfferEventType::Freeze], true)
            || ($this->type === OfferEventType::Updated && array_intersect(array_keys($this->payload['changes'] ?? []) ?: ($this->payload['fields'] ?? []),
                ['asking_price', 'min_bid_price', 'cost', 'supplier_cost', 'deal_owner_price', 'amount', 'commission', 'share']));
    }

    /** Строка истории на карточке. */
    public function text(): string
    {
        $p = $this->payload ?? [];
        if ($this->inPurchase()) {
            return self::purchaseText($this->type, $p);
        }

        return match ($this->type) {
            OfferEventType::Created => match (true) {
                isset($p['purchase']) => "Создан из закупки № {$p['purchase']}, ДЛ {$p['dl']}",
                isset($p['park']) => 'Выставлен с парковки',
                isset($p['mail']) => 'Заведён из письма',
                isset($p['legacy']) => 'Заведён из таблицы Кати',
                isset($p['migtorg']) => 'Заведён с Мигторга',
                isset($p['valuation']) => 'Заведён из оценки',
                default => 'Создан',
            },
            OfferEventType::Updated => self::updatedText($p),
            // «closed» — состояние, которого больше нет; старые записи ленты остаются читаемыми.
            // Выставили в продажу — кому и до когда (07.11.2026, владелец: Рома просил доказательств, что машины были ему открыты).
            OfferEventType::StateChanged => ! empty($p['auction']) ? ($p['to'] === OfferState::Delivered->value ? 'Продана на аукционе' : 'Продажа на аукционе отменена')
                : self::stateText($p),
            OfferEventType::Wave => 'Открыто: '.($p['who'] ?? 'следующая волна').(! empty($p['after']) ? ', '.$p['after'].' после выхода' : '').(! empty($p['count']) ? ' ('.$p['count'].' '.Plural::of((int) $p['count'], ['человек', 'человека', 'человек']).')' : ''),
            OfferEventType::BidPlaced => ! empty($p['garage']) ? 'Подтверждение в гараж' : 'Подтверждение '.Money::plain($p['amount'] ?? 0),
            OfferEventType::BidAccepted => match (true) {
                isset($p['buyer_price']) => 'В гараж покупателю за '.Money::rub($p['buyer_price']),
                // Цену не назвали (29.12.2026) — её впишут потом.
                ! empty($p['holder_buyer']) => 'В гараж покупателю',
                isset($p['garage']) => 'В гараж, поставщику '.match (true) {
                    GaragePayer::tryFrom($p['garage']) === GaragePayer::Us => 'платим мы',
                    ! empty($p['later']) => 'платит покупатель, его назовут потом',
                    default => 'платит '.mb_strtolower(GaragePayer::tryFrom($p['garage'])?->label() ?? ''),
                },
                // Закупочную менеджера поправили при принятии — было и стало.
                isset($p['cost']) => 'Подтверждение принято, закупочная менеджера '.Money::plain((int) $p['cost'][0], sign: false).' → '.Money::rub((int) $p['cost'][1]),
                // Сумма и чьё (24.11.2026, владелец: «кто решил — видно, что решили — нет»).
                default => 'Подтверждение принято'.(isset($p['amount']) ? ': '.Money::rub((int) $p['amount']) : '')
                    .(($who = self::bidManager($p)) !== '' ? ', '.$who : ''),
            },
            OfferEventType::BidDeclined => match (true) {
                // Отдали другому, прежнее ждёт (`Give`); вернули отклонённое (`RestoreBid`).
                ! empty($p['reserve']) => 'В резерве: '.($p['manager'] ?? '').(isset($p['amount']) ? ', '.Money::rub((int) $p['amount']) : ''),
                ! empty($p['restored']) => 'Подтверждение возвращено: '.($p['manager'] ?? '').(isset($p['amount']) ? ', '.Money::rub((int) $p['amount']) : ''),
                default => 'Подтверждение отклонено',
            },
            OfferEventType::BidWithdrawn => 'Подтверждение отозвано',
            // Контрпредложение (26.10.2026): сделали, менеджер согласился или отказался, отозвали.
            OfferEventType::Counter => match ($p['state'] ?? 'pending') {
                'accepted' => 'Контрпредложение '.Money::plain($p['amount'] ?? 0).' принято '.(($p['for'] ?? null) === 'manager' ? 'за менеджера' : 'менеджером'),
                'declined' => 'От контрпредложения '.Money::plain($p['amount'] ?? 0).' отказались'.(($p['for'] ?? null) === 'manager' ? ' за менеджера' : ''),
                'withdrawn' => 'Контрпредложение '.Money::plain($p['amount'] ?? 0).' отозвано',
                default => 'Контрпредложение '.Money::plain($p['amount'] ?? 0).(isset($p['manager']) ? ', '.$p['manager'] : ''),
            },
            OfferEventType::Interest => ! empty($p['withdrawn']) ? 'Интерес снят' : (! empty($p['placed_by']) ? 'Интерес, внесён за менеджера' : 'Интерес'),
            OfferEventType::StageEntered => (($p['track'] ?? '') === 'service' ? 'Вывоз: ' : 'Этап: ').($p['to'] ?? '').(! empty($p['back']) ? ', шаг отменён' : (! empty($p['exit']) ? ' («'.($p['label'] ?? $p['exit']).'»'.(! empty($p['letter']) ? ' по письму' : '').(($p['for'] ?? null) === 'manager' ? ' за менеджера' : '').')' : ''))
                // Платёжка нашей оплаты поставщику («Поставщику оплачено»): «дата оплаты 19 октября 2026, номер платёжки 512».
                // Что решили выходом (`Workflow\ExitWhat`, 24.11.2026): время подписания, поля сотрудника; платёжка — в нём же.
                .(! empty($p['what']) ? ': '.implode(', ', (array) $p['what'])
                    : (! empty($p['fields']) ? ', '.collect($p['fields'])->map(fn ($v, $k) => mb_strtolower($k).' '.$v)->implode(', ') : '')),
            OfferEventType::Parallel => self::parallelText($p),
            // Заморозка доступа менеджера (01.12.2026, `Offers\Debts`): поставили, сняли, оттаяла сама.
            OfferEventType::Freeze => match ($p['do'] ?? null) {
                'frozen' => 'Доступ заморожен: '.self::managerName((int) ($p['manager'] ?? 0)).(! empty($p['task']) ? ', ждём «'.$p['task'].'»' : ''),
                'admin' => 'Заморозка снята: '.self::managerName((int) ($p['manager'] ?? 0)),
                // Сама — ждём уже не этого: сделал менеджер, прошли за него или шаг сменился; кто — в соседних записях.
                'done' => 'Заморозка снята сама: '.self::managerName((int) ($p['manager'] ?? 0)).(! empty($p['task']) ? ', «'.$p['task'].'» больше не ждём' : ''),
                default => 'Заморозка снята: сделка закрыта',
            },
            OfferEventType::StageOverdue => 'Срок вышел: '.($p['stage'] ?? ''),
            OfferEventType::StageReminded => 'Срок подходит: '.($p['stage'] ?? ''),
            OfferEventType::RouteDropped => 'Вывоз отменён',
            OfferEventType::InsurerReplied => 'Страховая ответила'.(! empty($p['contact']) ? ', есть контакт' : ''),
            OfferEventType::SupplierLetter => 'Письмо поставщику отправлено',
            // Доп. просьба поставщику (17.11.2026, `Offers\ExtraRequest`; 18.11.2026 — «просьба», и её ход, `Offers\ExtraAsk`).
            // Какая просьба — её текстом (24.11.2026): у одной машины их бывает несколько.
            OfferEventType::ExtraRequest => match ($p['state'] ?? null) {
                'wanted' => 'Менеджер просит доп. запрос'.(! empty($p['bid']) ? ' (из подтверждения)' : '').(! empty($p['text']) ? ': '.$p['text'] : '').(! empty($p['comment']) ? ', «'.$p['comment'].'»' : ''),
                'skipped' => 'Доп. запрос менеджера не отправляли'.(! empty($p['answer']) ? ': '.$p['answer'] : ''),
                'credited' => 'Доп. запрос менеджера уже отправлен письмом'.self::askText($p),
                'answered' => 'Поставщик ответил на доп. просьбу'.self::askText($p),
                'phone' => 'Доп. просьба: поставщик ответил не письмом'.self::askText($p).(! empty($p['answer']) ? ', ответ: '.$p['answer'] : ''),
                'reopened' => 'Доп. просьба снова активна: вопрос не решён'.self::askText($p),
                'take' => 'Доп. просьба решена: менеджер берёт в работу'.(! empty($p['for']) ? ' (за него)' : '').self::askText($p),
                'drop' => 'Доп. просьба: менеджер отказался'.(! empty($p['for']) ? ' (за него)' : '').self::askText($p),
                default => 'Доп. просьба поставщику'.(! empty($p['text']) ? ': '.$p['text'] : ''),
            },
            OfferEventType::Estimate => self::estimateText($p),
            // «На аукцион» (13.10.2026): отправили, запланировали по истечении срока, сняли план, вернули в продажу или в черновики.
            OfferEventType::Auction => match (true) {
                // «Отменить аукцион…» (07.12.2026, `UndoAuctionTransfer`).
                ($p['undo'] ?? null) === 'draft' => 'Передача на аукцион отменена: снова к подтверждениям',
                ($p['undo'] ?? null) === 'manager' => 'Передача на аукцион отменена: сделка '.(User::find($p['manager'] ?? 0)?->shortName() ?? 'менеджера'),
                ! empty($p['planned']) => 'На аукцион по истечении срока, если не будет подтверждений',
                ! empty($p['unplanned']) => ($p['why'] ?? null) === 'bids' ? 'Подтверждения есть, на аукцион не отправлено' : 'Отправка на аукцион отменена',
                ! empty($p['off']) => ($p['to'] ?? null) === 'sale' ? 'С аукциона в продажу' : 'С аукциона в черновики',
                default => ($p['why'] ?? null) === 'no_bids' ? 'На аукцион: подтверждений не было' : 'Отправлено на аукцион',
            },
            // «Предложено из заявок на приём» (13.10.2026): ТС парковки выставила сама, админ принял.
            OfferEventType::Proposal => match (true) {
                ! empty($p['accepted']) => 'Принято из заявок на приём',
                // Черновик уже был, пришла заявка на приём (`AutoSale::mark`, 26.11.2026): плашки «Принять / Отклонить» у него нет.
                ! empty($p['existing']) => 'Пришла заявка на приём Park XCAR, ТС в «Заполнить цену продажи»',
                default => 'Предложено из заявок на приём Park XCAR',
            },
            // Поставщик отказал продавать (28.10.2026): сделка закрыта по причине, предложение в архиве.
            // Переоценка закупочной (28.10.2026): пришла на решение, применена с выбором по каждому подтвердившему, отклонена.
            OfferEventType::Reprice => match ($p['state'] ?? 'pending') {
                'applied' => 'Переоценка применена: закупочная '.Money::plain((int) ($p['from'] ?? 0), sign: false).' → '.Money::rub((int) ($p['to'] ?? 0))
                    .(! empty($p['people']) ? '. '.implode(', ', $p['people']) : ''),
                'dismissed' => 'Переоценка '.Money::plain((int) ($p['from'] ?? 0), sign: false).' → '.Money::rub((int) ($p['to'] ?? 0)).' отклонена',
                'superseded' => 'Переоценка '.Money::plain((int) ($p['from'] ?? 0), sign: false).' → '.Money::rub((int) ($p['to'] ?? 0)).' заменена новой',
                // Вопрос менеджеру о выросшей закупочной (28.10.2026, `AnswerReprice`).
                'agreed' => ($p['manager'] ?? 'Менеджер').(isset($p['price']) ? ' согласен, цена '.Money::rub((int) $p['price']).', закупочная ' : ' согласен на закупочную ')
                    .Money::rub((int) ($p['to'] ?? 0)).(($p['for'] ?? null) === 'manager' ? ' (за менеджера)' : ''),
                'refused' => ($p['manager'] ?? 'Менеджер').' отказался от закупочной '.Money::rub((int) ($p['to'] ?? 0)).(! empty($p['deal']) ? ', сделка отменена' : ', подтверждение снято')
                    .(($p['for'] ?? null) === 'manager' ? ' (за менеджера)' : ''),
                // Торг с менеджером сделки (24.11.2026): чья цена и на какой сошлись. У `countered` и `counter_refused` нет `from`/`to`
                // — до 24.11 они падали в «Переоценка на решение: 0 → 0 ₽».
                'offered' => ($p['manager'] ?? 'Менеджер').' предложил '.Money::rub((int) ($p['price'] ?? 0))
                    .(isset($p['to']) ? ', закупочная '.Money::plain((int) ($p['from'] ?? 0), sign: false).' → '.Money::rub((int) $p['to']) : ''),
                'countered' => 'Наше контрпредложение '.Money::rub((int) ($p['counter'] ?? 0)).', '.($p['manager'] ?? 'менеджер').' предлагал '.Money::rub((int) ($p['price'] ?? 0)),
                'counter_refused' => ($p['manager'] ?? 'Менеджер').' отказался от контрпредложения '.Money::rub((int) ($p['counter'] ?? 0))
                    .', остаётся на '.Money::rub((int) ($p['price'] ?? 0)).(($p['for'] ?? null) === 'manager' ? ' (за менеджера)' : ''),
                default => 'Переоценка на решение: '.Money::plain((int) ($p['from'] ?? 0), sign: false).' → '.Money::rub((int) ($p['to'] ?? 0))
                    .(($p['source'] ?? '') === 'letter' ? ' по письму поставщика' : ''),
            },
            OfferEventType::SupplierDeclined => 'Поставщик отказал'.(($p['note'] ?? null) ? ': '.$p['note'] : '').(! empty($p['pickup_cancelled']) ? ', вывоз отменён' : ''),
            // Номер ушёл вендору в ежедневный запрос (15.10.2026) или метку сняли.
            OfferEventType::Requested => ! empty($p['cleared']) ? 'Номер возвращён в «К запросу»' : 'Номер отправлен вендору в запрос',
            // Прежняя запись (до 17.10.2026 вывоз поручали в CRM): «к менеджеру» / «к нам».
            // «Кто вывозит: Иван Заикин, к менеджеру» (07.11.2026: «Вывоз: мы, к нам» читалось как ход вывоза).
            OfferEventType::PickupAssigned => 'Кто вывозит: '.($p['who'] ?? 'мы').match ($p['to'] ?? '') {
                'keeper' => ', к менеджеру', 'ours' => ', к нам', default => ''
            },
            // Слот: поставили («В слот 4 окт, 16:00»), убрали или часы не смогли выпустить (`error` — чего не хватило).
            OfferEventType::Scheduled => isset($p['error']) ? 'Не вышло в слот: '.$p['error'] : (isset($p['at']) ? 'В слот '.Ago::day(Carbon::parse($p['at']), true) : 'Убрано из слота'),
            // Окно галереи: открыли («В галерее до 11 окт, 23:59») или убрали руками.
            OfferEventType::Gallery => isset($p['until']) ? 'В галерее до '.Ago::day(Carbon::parse($p['until']), true) : (($p['letter'] ?? false) ? 'Убрано из галереи: пришло письмо' : 'Убрано из галереи'),
            OfferEventType::Revived => 'Вернулось в «Заполнить цену продажи»: '.(isset($p['intake']) ? 'заявка на приём после показа' : 'письмо поставщика после закрытия приёма'),
            OfferEventType::PlaceChanged => 'Автомобиль: '.(CarPlace::labelOf($p['place'] ?? null) ?? 'место не указано'),
            OfferEventType::Note => (string) ($p['text'] ?? ''),
            OfferEventType::Garage => self::garageText($p),
            OfferEventType::RequirementAnswered => 'Менеджер: «'.($p['label'] ?? $p['exit'] ?? '').'»'.(! empty($p['fields']) ? ', '.implode(', ', $p['fields']) : ''),
            default => $this->type->value,
        };
    }

    /**
     * Правка: «Изменён: закупочная цена 183 840 → 211 200 ₽» (`Changes`, с 14.10.2026; раньше — одни имена полей). Откуда
     * правка — началом строки: Мигторг (поля лота, «ответ до» — тот же конец торгов, что «срок от вендора», или кадры),
     * «Из текста», файл поставщика, своя причина (`why`) — у правок пробником и из других дверей без человека.
     */
    /**
     * Переход состояния — что сделали, а не название состояния (07.11.2026: «Черновик», «Приём подтверждений» в ленте не
     * говорили, сняли с продажи или вернули из архива). В продажу — кому и до когда, если это записано.
     */
    private static function stateText(array $p): string
    {
        $to = OfferState::tryFrom($p['to'] ?? '');
        $from = OfferState::tryFrom($p['from'] ?? '');

        return match (true) {
            $to === OfferState::Open => 'Выставлено в продажу'.(isset($p['audience'])
                ? ': '.preg_replace_callback('/^(Всем|Никому|Остальные)/u', fn ($m) => mb_strtolower($m[1]), $p['audience']) : '')
                .(! empty($p['until']) ? ', приём до '.Ago::at(Carbon::parse($p['until']), true, words: false) : ''),
            $to === OfferState::Draft => match ($from) {
                OfferState::Open, OfferState::Gallery => 'Снято с продажи, в черновики',
                OfferState::Sold => 'Сделка отменена, в черновики',
                OfferState::Garage => 'Из гаража в черновики',
                OfferState::Archived => 'Из архива в черновики',
                default => 'В черновики',
            },
            $to === OfferState::Sold => 'Передано в сделку',
            $to === OfferState::Garage => 'В гараж',
            $to === OfferState::Archived => 'В архив',
            $to === OfferState::Delivered => 'Выдано покупателю',
            ($p['to'] ?? null) === 'closed' => 'Приём закрыт',
            default => $to?->label() ?? (string) ($p['to'] ?? ''),
        };
    }

    private static function updatedText(array $p): string
    {
        $fields = $p['fields'] ?? [];
        $changes = $p['changes'] ?? [];
        // «Уценка» (28.12.2026, `Markdown`): поставили или сняли этой же правкой.
        $what = Changes::text($fields, $changes).(isset($p['markdown']) ? ($p['markdown'] ? ', метка «Уценка»' : ', метка «Уценка» снята') : '');

        return match (true) {
            // Публикация машины в сделке для других менеджеров (`PublishDeal`): опубликовали, поправили, сняли.
            isset($p['show_all']) => $p['show_all'],
            ($p['source'] ?? null) === 'migtorg' => 'С Мигторга: '.match (true) {
                isset($p['photos']) => $p['photos'].' фото',
                $fields !== [] => Changes::text(array_values(array_diff($fields, ['answer_by'])), $changes),
                default => 'подтвердили',
            },
            ($p['source'] ?? null) === 'valuation' && ! $changes => 'Оценка из текста: '.implode(', ', array_filter([
                isset($p['value']) ? 'оценочная '.Money::rub((int) $p['value']) : null,
                isset($p['floor']) ? 'закупочная '.Money::rub((int) $p['floor']) : null,
            ])),
            ($p['source'] ?? null) === 'valuation' => 'Оценка из текста: '.$what,
            ($p['source'] ?? null) === 'file' => 'По файлу'.(! empty($p['file']) ? ' «'.$p['file'].'»' : '').': '.$what,
            ! empty($p['why']) => $p['why'].': '.$what,
            default => 'Изменён: '.$what,
        };
    }

    /**
     * Строка лота закупки (29.10.2026): лот в закупке, цена менеджера (назвал, сменил, отозвал, выбрана, не выбрана), наша
     * цена было → стало. Кто назвал — автором строки; выбор делает админ — чья цена, в тексте.
     */
    /** Имя менеджера строки закупки — один запрос на человека за запрос, а не на строку ленты. */
    private static function managerName(int $id): string
    {
        return once(fn () => User::find($id)?->shortName() ?? '');
    }

    /** Чьё подтверждение приняли: менеджер подтверждения или сделки (`manager` у «Отдать» без подтверждения). */
    private static function bidManager(array $p): string
    {
        $id = isset($p['manager']) ? (int) $p['manager'] : (isset($p['bid_id']) ? (int) once(fn () => DB::table('bids')->where('id', $p['bid_id'])->value('user_id')) : 0);

        return $id ? self::managerName($id) : '';
    }

    /** «: «Пришлите фото VIN»» — текст доп. просьбы строки, коротко. */
    private static function askText(array $p): string
    {
        $text = isset($p['ask']) ? once(fn () => DB::table('extra_asks')->where('id', $p['ask'])->value('text')) : null;

        return $text ? ': «'.Str::limit(trim(preg_replace('/\s+/u', ' ', (string) $text)), 80, '…').'»' : '';
    }

    private static function purchaseText(OfferEventType $type, array $p): string
    {
        $in = 'Закупка № '.($p['purchase'] ?? '').': ';
        $sum = Money::rub((int) ($p['amount'] ?? 0));
        $whose = isset($p['manager']) ? ', '.self::managerName((int) $p['manager']) : '';
        [$was, $now] = $p['changes']['price_final'] ?? [null, null];

        return match ($type) {
            OfferEventType::Created => 'В закупке № '.($p['purchase'] ?? '').(! empty($p['dl']) ? ', ДЛ '.$p['dl'] : ''),
            OfferEventType::BidPlaced => $in.'цена '.(isset($p['was']) ? Money::plain((int) $p['was'], sign: false).' → ' : '').$sum,
            OfferEventType::BidWithdrawn => $in.'цена '.$sum.' отозвана',
            OfferEventType::BidAccepted => $in.'выбрана цена '.$sum.$whose,
            OfferEventType::BidDeclined => $in.'не выбрана цена '.$sum.$whose,
            OfferEventType::Note => ! empty($p['unchosen']) ? $in.'выбор цены '.$sum.' отменён'.$whose : $in.($p['text'] ?? ''),
            OfferEventType::Updated => $in.'админская цена '.($was ? Money::plain((int) $was, sign: false).' → ' : '').($now ? Money::rub((int) $now) : 'снята'),
            default => $in.$type->value,
        };
    }

    /** Параллельная сделка (07.11.2026): кому поручили, её шаг, переключили на неё, закрыли. Только админу. */
    private static function parallelText(array $p): string
    {
        $who = isset($p['manager']) ? self::managerName((int) $p['manager']) : '';

        return match ($p['do'] ?? null) {
            'given' => 'Поручено параллельно: '.$who.(isset($p['amount']) ? ', '.Money::rub((int) $p['amount']) : '').(! empty($p['to']) ? ', шаг «'.$p['to'].'»' : ''),
            'stage' => 'Параллельно, '.$who.': '.($p['to'] ?? '').(! empty($p['label']) ? ' («'.$p['label'].'»)' : ''),
            'taken' => 'В работу: '.$who.(isset($p['from']) ? ', параллельно теперь '.self::managerName((int) $p['from']) : '').(! empty($p['reissue']) ? ', счёт перевыставить' : ''),
            'closed' => 'Параллельная закрыта, '.$who.(! empty($p['why']) ? ': '.$p['why'] : ''),
            default => 'Параллельно',
        };
    }

    /** Оценка менеджером (11.10.2026): кому отдали, кто оценил, что отклонили и взяли. */
    private static function estimateText(array $p): string
    {
        $names = fn (array $ids) => User::whereIn('id', $ids)->get(['id', 'name'])->map(fn (User $u) => $u->shortName())->implode(', ');
        // Кому отдали — у каждого «без заявленной» у его имени, а не вторым списком тех же имён (07.11.2026).
        $hidden = array_map('intval', $p['hidden'] ?? []);
        $asked = fn () => User::whereIn('id', $p['users'] ?? [])->get(['id', 'name'])
            ->map(fn (User $u) => $u->shortName().(in_array($u->id, $hidden, true) ? ' (без заявленной)' : ''))->implode(', ');
        $one = fn () => isset($p['user']) ? $names([(int) $p['user']]) : '';
        $sum = isset($p['amount']) ? Money::rub((int) $p['amount']) : '';

        return match ($p['do'] ?? null) {
            'asked' => (isset($p['base'])
                ? 'На корректировку '.Money::rub((int) $p['base']).': '.$asked()
                : 'Отдано на оценку: '.$asked()),
            'given' => ! empty($p['agreed']) ? 'Согласен с ценой '.$sum : 'Оценка: '.$sum,
            'kept' => 'Оставлена цена '.$sum,
            'declined' => 'Отказ от оценки: '.$one().', хочет '.$sum.(empty($p['reason']) ? '' : ', «'.$p['reason'].'»'),
            'rejected' => 'Оценка отклонена: '.$one().', '.$sum,
            'taken' => 'Оценка взята: '.$one().', '.$sum,
            'closed' => 'Снято с оценки: '.$names($p['users'] ?? []),
            default => 'Оценка',
        };
    }

    /**
     * Строка истории гаража (06.10.2026): этапы подготовки и продажи, расходы, счёт и выплата — то, что раньше жило
     * только в пути машины, теперь и в «Истории» предложения.
     */
    /**
     * Разговор с поставщиком начинался заново после события `$afterId` (19.11.2026, одно правило для `Give::agreedBefore` и
     * `MarkSupplierLetter::already`): отказ поставщика, переоценка, машина уходила из продажи и сделки (состояние не
     * «Продажа» и не «Сделка»), а с `replies` — и ответ поставщика.
     */
    public static function supplierTalkBroken(int $offerId, int $afterId, bool $replies = false): bool
    {
        return self::where('offer_id', $offerId)->where('id', '>', $afterId)
            ->where(fn ($q) => $q->whereIn('type', array_filter([OfferEventType::SupplierDeclined->value, OfferEventType::Reprice->value, $replies ? OfferEventType::InsurerReplied->value : null]))
                ->orWhere(fn ($q) => $q->where('type', OfferEventType::StateChanged->value)->whereNotIn('payload->to', [OfferState::Open->value, OfferState::Sold->value])))
            ->exists();
    }

    private static function garageText(array $p): string
    {
        $sum = fn (string $key) => isset($p[$key]) ? Money::exact((float) $p[$key]) : '';

        return match ($p['do'] ?? null) {
            'stage' => match ($state = CarState::tryFrom($p['state'] ?? '')) {
                // Догадка по выписке (`SellFromStatement`, 18.11.2026, владелец: «в истории помечать, что это догадки»).
                CarState::Sold => 'Продана'.(isset($p['price']) ? ' за '.$sum('price') : '').(isset($p['guess']) ? ' по догадке из выписки, '.$p['guess'] : '')
                    .(isset($p['client']) ? ': '.$p['client'].' оплатил счёт' : ''),
                null => 'Гараж',
                default => ($state->isPrep() ? 'Гараж: ' : 'Продажа: ').mb_lcfirst($state->label()),
            },
            'cost' => 'Расход: '.mb_strtolower($p['title'] ?? '').' '.$sum('amount').(($p['payer'] ?? null) === 'xcar' ? ', платили мы' : ''),
            'cost_edit' => 'Расход изменён: '.mb_strtolower($p['title'] ?? '').' '.$sum('amount').(($p['payer'] ?? null) === 'xcar' ? ', платили мы' : ''),
            'cost_removed' => 'Расход убран: '.mb_strtolower($p['title'] ?? '').' '.$sum('amount'),
            'invoice' => (($p['to'] ?? null) === 'buyer' ? 'Счёт покупателю ' : 'Счёт менеджеру ').$sum('amount'),
            'payout' => 'Выплата менеджеру '.$sum('amount'),
            'void' => 'Аннулирован документ '.$sum('amount'),
            'unsold' => 'Не продана',
            // «Передать… → В сделку» (19.11.2026, `GarageToDeal`).
            'to_deal' => 'Из гаража в сделку: '.($p['to'] ?? ''),
            // «Передать…» (19.11.2026, `HandOverGarage`).
            // Тот же держатель, другие условия (03.12.2026): «Платит поставщику: менеджер»; `later` — покупатель, которого назовут потом.
            'holder' => ! isset($p['to']) && ! isset($p['from']) && (isset($p['payer']) || isset($p['note'])) ? (isset($p['payer']) ? 'Платит поставщику: '.(! empty($p['later']) ? 'покупатель' : ($p['payer'] === 'manager' ? 'менеджер' : 'мы')) : 'Держателю')
                : (isset($p['to']) ? 'Передана в гараж: '.$p['to'].(isset($p['price']) ? ', цена '.$sum('price') : '') : 'Взяли под себя'.(isset($p['from']) ? ', прежний держатель '.$p['from'] : ''))
                .(isset($p['note']) ? ': «'.$p['note'].'»' : ''),
            'buyer_price' => 'Отдаём за: '.(isset($p['was']) ? $sum('was').' → ' : '').$sum('amount'),
            default => 'Гараж',
        };
    }
}
