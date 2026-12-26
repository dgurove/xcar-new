<?php

namespace App\Workflow\Presets;

use App\Billing\FeeGate;
use App\Billing\FeeTakers;
use App\Offers\Originals;
use App\Workflow\Outcome;
use App\Workflow\Stage;

/**
 * Описание маршрута данными: блоки, этапы по ключам, письма поставщику.
 *
 * Это и настройка, и приёмка модели: если процесс, рассказанный владельцем,
 * не выражается здесь данными, чинить надо модель, а не описывать частный
 * случай в коде. Ключи — только здесь, чтобы сцепить исходы; в базу они не
 * попадают.
 *
 * До подтверждения поставщику все продажи совпадают, дальше расходятся:
 * Т-Страхование присылает контакты владельца автомобиля, Альфа — счёт на оплату
 * и развилку «Москва или нет». Совкомбанк поставщика не спрашивает: счёт сразу
 * после принятия.
 *
 * Строка этапа: name, block, waits_for, limit_minutes, deadline_source,
 * offer_state, car_place, ask_title, ask_text, asks, fields, staff_fields,
 * letter, exits — [[label, actor, to, branch?], …]. Ветка исхода (`Outcome::fits`): garage — только гаражной
 * сделке, где поставщику платим мы, buyer — всем остальным.
 */
abstract class Route
{
    protected const DAY = 1440;

    /**
     * Поставщик сам написал, что оплату получил, — шаг оплаты пройден без платёжки и без письма с ней (18.11.2026, владелец по
     * 2610142050: Альфа «Денежные средства на счету компании…», а сделка просила приложить платёжку). Кнопкой и само по письму
     * (`OnInsurerReply`).
     */
    public const SUPPLIER_PAID = 'Поставщик подтвердил оплату';

    /** @return array<string, array{name: string, text: string}> */
    abstract public function blocks(): array;

    /** @return array<string, array<string, mixed>> */
    abstract public function stages(): array;

    /**
     * Письма поставщику по ключу: этап зовёт их полем `letter`. Собирает
     * этап, а отправляет человек — кнопкой на карточке.
     *
     * @return array<string, array{name: string, subject: string, body: string}>
     */
    public function letters(): array
    {
        return [
            'claimed' => [
                'name' => 'Поставщику: уведомление о покупке',
                // 08.10.2026 владелец: в теме только номер убытка, цена — закупочная с наценкой к оценочной.
                'subject' => '{{ claim_ref }}',
                'body' => "Здравствуйте!\n\nВыражаем интерес в покупке {{ car }}, VIN {{ vin }} ({{ claim_ref }}) за {{ floor }}",
            ],
            'confirmed' => [
                'name' => 'Поставщику: подтверждение покупки',
                // 27.10.2026, владелец: после согласия менеджера отвечаем поставщику «актуально» — тем же видом, что «интерес».
                'subject' => '{{ claim_ref }}',
                'body' => "Здравствуйте!\n\nПодтверждаем актуальность: покупаем {{ car }}, VIN {{ vin }} ({{ claim_ref }}) за {{ floor }}",
            ],
            'requisites' => [
                // 03.11.2026, Альфа: «Просьба прислать реквизиты для выставления счёта» — ответом на это письмо. {{ buyer }} —
                // покупатель по договору, а где платим мы (Р.О.С., ПРАЙМ, гараж) — наши реквизиты; скан паспорта — вложением.
                'name' => 'Поставщику: реквизиты для счёта',
                'subject' => '{{ claim_ref }}',
                'body' => "Здравствуйте!\n\nРеквизиты для счёта на {{ car }}, VIN {{ vin }} ({{ claim_ref }}):\n\n{{ buyer }}",
            ],
            'payment' => [
                'name' => 'Поставщику: документ об оплате',
                'subject' => 'Оплата {{ car }}, {{ claim_ref }}',
                'body' => "Здравствуйте!\n\nСчёт за {{ car }}, {{ claim_ref }}, оплачен на сумму {{ price }}.\nДокумент об оплате во вложении.{{ signing_note }} Просим подтвердить поступление средств.",
            ],
        ];
    }

    /**
     * Блоки продажи — то, что видит менеджер. Их шесть-восемь против
     * пятнадцати этапов: «согласуем с поставщиком» — одно положение дела, а
     * сколько писем мы внутри него написали, менеджера не касается.
     *
     * @return array<string, array{name: string, text: string}>
     */
    protected function saleBlocks(): array
    {
        return [
            'sale' => ['name' => 'Приём подтверждений', 'text' => 'Автомобиль размещён в каталоге, идёт приём подтверждений'],
            'agreement' => ['name' => 'Согласование с поставщиком', 'text' => 'Согласовываем покупку с поставщиком, обычно до суток'],
            'pickup' => ['name' => 'Получение автомобиля', 'text' => 'Поставщик передал контакты владельца, можно забирать ТС и оформлять договор купли-продажи'],
            'payment' => ['name' => 'Оплата', 'text' => 'Счёт выставлен, оплатить можно по ссылке или по реквизитам. После оплаты перейдём к документам'],
            'signing' => ['name' => 'Оформление документов', 'text' => 'Осталось подписать документы и передать их поставщику'],
            'won' => ['name' => 'Сделка закрыта', 'text' => 'Документы получены, сделка закрыта. Благодарим за сотрудничество'],
            'declined' => ['name' => 'Отказ поставщика', 'text' => 'Поставщик снял автомобиль с продажи. Сделка не состоится'],
            'nobody' => ['name' => 'Подтверждений не поступило', 'text' => 'Срок приёма подтверждений истёк, подтверждений не поступило'],
        ];
    }

    /**
     * Общее начало: письмо, приём, выбор, «берём», подтверждение менеджера.
     *
     * Таймер закрытия приёма ведёт не в архив, а на выбор: при живых, ещё не
     * принятых подтверждениях он сжёг бы их. В архив (или к покупателю от
     * страховой) — кнопкой с выбора.
     *
     * @param  string  $nobody  куда уводит «подтверждений нет»
     * @param  list<array>|null  $confirm  кнопки подтверждения менеджера, если не две обычные
     * @param  list<array>  $draftExits  что ещё уводит с черновика
     */
    /**
     * @param  ?array  $agreed  выходы «Поставщик согласовал» сразу дальше, без «Согласия менеджера»
     * @param  ?array  $accepted  куда ведёт «Подтверждение принято», если согласовывать с поставщиком нечего (Совкомбанк:
     *                            вывезти обязаны мы, покупка решена принятием) — без «Уведомили поставщика» и согласия
     */
    protected function head(string $nobody = 'no_bids', ?array $confirm = null, array $draftExits = [], string $draftDeadline = 'own', ?array $agreed = null, bool $garage = false, ?array $accepted = null): array
    {
        $head = [
            'draft' => [
                'name' => 'Черновик', 'block' => 'sale', 'waits_for' => 'us', 'deadline_source' => $draftDeadline, 'offer_state' => 'draft',
                'exits' => [['Выставить в продажу', 'staff', 'bidding'], ...$draftExits],
            ],
            'bidding' => [
                // Срок не свой: часы идут по bids_close_at, тому же, что видит покупатель.
                'name' => 'Приём подтверждений', 'block' => 'sale', 'waits_for' => 'manager', 'limit_minutes' => 3 * self::DAY, 'deadline_source' => 'bids_close', 'offer_state' => 'open',
                'exits' => [['Подтверждение принято', 'staff', 'claimed'], ['Срок приёма истёк', 'timer', 'choosing']],
            ],
            'choosing' => [
                'name' => 'Выбор подтверждения', 'block' => 'sale', 'waits_for' => 'us', 'limit_minutes' => self::DAY,
                'exits' => [['Подтверждение принято', 'staff', 'claimed'], ['Подтверждений нет', 'staff', $nobody], ['Возобновить приём', 'staff', 'bidding']],
            ],
            // Менеджер отказался по новой закупочной или цена продажи стала ниже закупочной (20.12.2026, `AskNewPrice`): машина снята
            // с витрины, решает админ — новая цена продажи (`SetNewPrice`) или отказ поставщику «не актуально» (`RefuseDeal::drop`).
            'new_price' => [
                'name' => Stage::NEW_PRICE, 'block' => 'sale', 'waits_for' => 'us', 'limit_minutes' => 2 * 60,
                'exits' => [['Подтверждение принято', 'staff', 'claimed'], ['Новая цена назначена', 'staff', 'bidding'], ['Отказаться', 'staff', 'no_bids']],
            ],
            'claimed' => [
                'name' => 'Письмо о покупке', 'block' => 'agreement', 'waits_for' => 'supplier', 'limit_minutes' => self::DAY, 'offer_state' => 'sold', 'letter' => 'claimed',
                'exits' => [['Поставщик согласовал', 'staff', 'manager_confirm'], ['Поставщик отказал', 'staff', 'supplier_declined']],
            ],
            'manager_confirm' => [
                // «Согласие», а не «подтверждение»: подтверждением менеджер уже назвал цену.
                // Сегодня и завтра до 17:00 (27.10.2026, владелец; было 4 часа): после «Беру» поставщику «актуально», и отказаться нельзя.
                'name' => 'Согласие менеджера', 'block' => 'agreement', 'waits_for' => 'manager', 'deadline_source' => 'next_day_17',
                'ask_title' => 'Взять в работу', 'ask_text' => 'Поставщик согласовал продажу ТС по цене подтверждения, сделку можно брать в работу',
                // Отказ — обычный исход в приём: вход туда отменяет сделку и отклоняет подтверждение.
                // Гаражная сделка «платим мы» вместо «Беру в работу» видит «Забираю в гараж» — дальше её ветка.
                'exits' => $confirm ?? ($garage
                    ? [['Беру в работу', 'manager', 'confirmed', 'buyer'], ['Забираю в гараж', 'manager', 'garage_confirmed', 'garage'], ['Отказываюсь', 'manager', 'bidding']]
                    : [['Беру в работу', 'manager', 'confirmed'], ['Отказываюсь', 'manager', 'bidding']]),
            ],
        ];
        if ($agreed) {
            $head['claimed']['exits'] = [...$agreed, ['Поставщик отказал', 'staff', 'supplier_declined']];
            unset($head['manager_confirm']);
        }
        if ($accepted) {
            $accept = array_map(fn (array $to) => ['Подтверждение принято', 'staff', ...$to], $accepted);
            $head['bidding']['exits'] = [...$accept, ['Срок приёма истёк', 'timer', 'choosing']];
            $head['choosing']['exits'] = [...$accept, ...array_slice($head['choosing']['exits'], 1)];
            $head['new_price']['exits'] = [...$accept, ...array_slice($head['new_price']['exits'], 1)];
            unset($head['claimed'], $head['manager_confirm']);
        }

        return $head;
    }

    /**
     * Блоки с гаражной веткой перед «Сделка закрыта»: лестница не ведёт к блоку, что стоит раньше текущего, и
     * гаражные в хвосте оборвали бы её до конца сделки.
     */
    protected static function withGarageBlocks(array $blocks): array
    {
        $at = array_search('won', array_keys($blocks), true);
        $at = $at === false ? count($blocks) : $at;

        return array_slice($blocks, 0, $at, true) + self::garageBlocks() + array_slice($blocks, $at, null, true);
    }

    /**
     * Блок «Оплата подбора» прямо перед «Сделка закрыта» (25.12.2026) — у маршрутов, где подбор не свой шаг пути: на него ставит дверь
     * закрытия, пока подбор не оплачен (`Billing\FeeGate`); оплатили раньше — его нет вовсе.
     */
    protected static function withFeeBlock(array $blocks): array
    {
        $at = array_search('won', array_keys($blocks), true);

        return array_slice($blocks, 0, $at, true) + ['fee' => FeeGate::BLOCK] + array_slice($blocks, $at, null, true);
    }

    /** Блоки гаражной ветки: имена свои — лестница сравнивает блоки по имени. */
    public static function garageBlocks(): array
    {
        return [
            'agreement_garage' => ['name' => 'Оформляем на нас', 'text' => 'ТС уходит в гараж: подтверждаем покупку поставщику, оплачиваем и оформляем документы на нас'],
        ];
    }

    /**
     * Гаражная ветка «платим мы» (03.10.2026): подтвердили поставщику, оплатили, получили документы на нас — конец
     * маршрута, сделка закрыта (`ChangeOfferState` → «В гараже»). Забрать машину — не шаг продажи, а вывоз к менеджеру
     * (06.10.2026: этап «Выдача автомобиля — в гараж» снят). $confirm — со своим письмом поставщику (у Каркаде писем нет).
     */
    public static function garageSegment(bool $confirm = true): array
    {
        $rows = [
            'garage_confirmed' => [
                'name' => 'Подтверждение покупки', 'block' => 'agreement_garage', 'waits_for' => 'supplier', 'limit_minutes' => self::DAY, 'letter' => 'confirmed',
                'exits' => [['Ответ поставщика получен', 'staff', 'garage_payment']],
            ],
            'garage_payment' => [
                'name' => 'Оплата поставщику', 'block' => 'agreement_garage', 'waits_for' => 'us', 'limit_minutes' => 2 * self::DAY,
                'staff_fields' => [['label' => 'Дата оплаты'], ['label' => 'Номер платёжки']],
                'exits' => [['Поставщику оплачено', 'staff', 'garage_papers']],
            ],
            'garage_papers' => [
                'name' => 'Документы на нас', 'block' => 'agreement_garage', 'waits_for' => 'supplier', 'limit_minutes' => 5 * self::DAY,
                'exits' => [['Документы получены', 'staff', 'closed_won']],
            ],
        ];
        if (! $confirm) {
            unset($rows['garage_confirmed']);
        }
        // Имена этапов в маршруте уникальны: у гаражной ветки — пометка.
        foreach ($rows as &$row) {
            $row['name'] .= ', в гараж';
        }

        return $rows;
    }

    /**
     * Подтвердили поставщику — этап ветки, а не общего начала. $picks — куда, если автомобиль
     * забирает сам менеджер сделки (`Outcome::BUYER_PICKS`): дальше передача, и у неё два этапа.
     */
    protected function confirmed(string $after, string $suffix = '', ?string $picks = null): array
    {
        return [
            'name' => 'Подтверждение покупки', 'block' => 'agreement'.$suffix, 'waits_for' => 'supplier', 'limit_minutes' => self::DAY, 'letter' => 'confirmed',
            // Менеджеру — что поставщик уже согласовал: текст блока «Согласовываем» тут был бы неправдой.
            'ask_text' => 'Поставщик согласовал продажу, оформляем покупку',
            'exits' => self::forked('Ответ поставщика получен', 'staff', $after, $picks),
        ];
    }

    /**
     * Исход, раздвоенный по тому, кто забирает автомобиль: без $picks — один, как раньше. С $picks — ещё и гаражной
     * сделке (`Outcome::KEEPS`): машину не передаём, сделка закрыта — её везёт вывоз (06.10.2026).
     */
    protected static function forked(string $label, string $actor, string $to, ?string $picks): array
    {
        return $picks
            ? [[$label, $actor, $to, Outcome::WE_HAND], [$label, $actor, $picks, Outcome::BUYER_PICKS], [$label, $actor, 'closed_won', Outcome::KEEPS]]
            : [[$label, $actor, $to]];
    }

    /** Чем маршрут кончается: этапы без исходов. Что вышло — по состоянию оффера. */
    protected function tail(): array
    {
        return [
            'closed_won' => ['name' => 'Сделка закрыта', 'block' => 'won', 'waits_for' => 'nobody', 'offer_state' => 'delivered'],
            'supplier_declined' => ['name' => 'Отказ поставщика', 'block' => 'declined', 'waits_for' => 'nobody', 'offer_state' => 'cancelled'],
            'no_bids' => ['name' => 'Подтверждений не поступило', 'block' => 'nobody', 'waits_for' => 'nobody', 'offer_state' => 'archived'],
        ];
    }

    /** Счёт менеджеру (сам счёт — `/work/invoices/new`, полная оплата двигает этап сама) и проверка оплаты. */
    protected function invoiceSegment(string $next, string $suffix = ''): array
    {
        return [
            'invoice'.$suffix => [
                'name' => 'Оплата счёта', 'block' => 'payment'.$suffix, 'waits_for' => 'manager', 'limit_minutes' => 14 * self::DAY, 'asks' => 'document',
                'ask_title' => 'Оплатить счёт', 'ask_text' => 'Оплатить можно по ссылке под счётом по СБП или банковской картой, оплата отметится сама. Или по реквизитам из счёта, тогда нужно приложить документ об оплате',
                'exits' => [['Оплатил, документ приложен', 'manager', 'payment_check'.$suffix], [self::SUPPLIER_PAID, 'staff', $next]],
            ],
            'payment_check'.$suffix => [
                'name' => 'Подтверждение оплаты', 'block' => 'payment'.$suffix, 'waits_for' => 'supplier', 'limit_minutes' => 2 * self::DAY, 'letter' => 'payment',
                'exits' => [['Оплата получена', 'staff', $next], ['Оплата не поступила', 'staff', 'invoice'.$suffix]],
            ],
        ];
    }

    /**
     * Оплата подбора по ДКП (05.10.2026, Т-Страхование): счёт «Подбор ТС» выставлен ещё при принятии, со ссылкой на
     * оплату; после ДКП сделка ждёт его оплату. Проверяем сами, поставщику писать не о чем. Оплатили раньше — оба шага
     * проходят сразу (`AdvanceOnPayment::entered`).
     */
    /**
     * Шаг «Оригиналы» (26.11.2026, `Offers\Originals`): ждём документы сделки, всё на месте — сделка закрыта. У Совкома — всегда,
     * у Альфы и Т — веткой `ros` (договор на Р.О.С. или ПРАЙМ).
     */
    protected static function originalsStage(string $block): array
    {
        return ['originals' => [
            'name' => Originals::STAGE, 'block' => $block, 'waits_for' => 'us', 'limit_minutes' => 14 * self::DAY,
            'ask_text' => 'Собираем сканы и оригиналы документов',
            'exits' => [[Originals::DONE, 'staff', 'closed_won']],
        ]];
    }

    /** $originals — у оплаты подбора развилка: договор на Р.О.С. или ПРАЙМ (`ros`) — в «Оригиналы», остальным — в $next. */
    protected function selectionSegment(string $next, ?string $originals = null, string $block = 'payment'): array
    {
        $paid = $originals
            ? [['Оплата получена', 'staff', $originals, Outcome::ROS], ['Оплата получена', 'staff', $next, Outcome::NOT_ROS]]
            : [['Оплата получена', 'staff', $next]];

        return [
            'selection_pay' => [
                'name' => FeeGate::PAY_STAGE, 'block' => $block, 'waits_for' => 'manager', 'limit_minutes' => 14 * self::DAY, 'asks' => 'document',
                'ask_title' => 'Оплатить подбор', 'ask_text' => 'Оплатить можно по ссылке под счётом по СБП или банковской картой, оплата отметится сама. Или по реквизитам из счёта, тогда нужно приложить документ об оплате',
                'exits' => [['Оплатил, документ приложен', 'manager', 'selection_check']],
            ],
            'selection_check' => [
                'name' => FeeTakers::CHECK_STAGE, 'block' => $block, 'waits_for' => 'us', 'limit_minutes' => self::DAY,
                'exits' => [...$paid, ['Оплата не поступила', 'staff', 'selection_pay']],
            ],
        ];
    }

    /** Где подписывает покупатель: в Москве — приём, иначе оригиналы СДЭКом. $picks — как у `confirmed()`. */
    protected function signingSegment(string $next, string $suffix = '', string $intro = '', ?string $picks = null): array
    {
        return [
            'signing_place'.$suffix => [
                'name' => 'Место подписания документов', 'block' => 'signing'.$suffix, 'waits_for' => 'manager', 'limit_minutes' => self::DAY,
                'ask_title' => 'Указать место подписания', 'ask_text' => $intro.'Где покупатель подпишет документы: в Москве запишем его на приём, в другой город направим оригиналы курьерской службой',
                'exits' => [['В Москве', 'manager', 'appointment'.$suffix], ['В другом городе', 'manager', 'sdek_address'.$suffix]],
            ],
            'appointment'.$suffix => [
                'name' => 'Запись на приём', 'block' => 'signing'.$suffix, 'waits_for' => 'us', 'limit_minutes' => self::DAY,
                'exits' => [['Приём назначен', 'staff', 'signing'.$suffix]],
            ],
            'sdek_address'.$suffix => [
                'name' => 'Адрес для отправки оригиналов', 'block' => 'signing'.$suffix, 'waits_for' => 'manager', 'limit_minutes' => self::DAY, 'asks' => 'fields',
                'ask_title' => 'Указать адрес для отправки оригиналов', 'ask_text' => 'Нужны адрес и получатель, направим оригиналы документов курьерской службой СДЭК',
                'fields' => [['label' => 'Адрес и получатель', 'type' => 'textarea']],
                'exits' => [['Адрес получен', 'manager', 'sending'.$suffix]],
            ],
            'sending'.$suffix => [
                'name' => 'Отправка оригиналов', 'block' => 'signing'.$suffix, 'waits_for' => 'us', 'limit_minutes' => 2 * self::DAY,
                'exits' => [['Отправлено', 'staff', 'signing'.$suffix]],
            ],
            'signing'.$suffix => [
                'name' => 'Подписание документов', 'block' => 'signing'.$suffix, 'waits_for' => 'manager', 'limit_minutes' => 5 * self::DAY, 'asks' => 'document',
                'ask_title' => 'Подписать и передать документы', 'ask_text' => 'Покупателю нужно подписать документы и передать их поставщику, после этого приложить подписанный договор',
                // Одно поле на обе дороги: пустое не показывается, менеджер видит либо приём, либо трек.
                'staff_fields' => [['label' => 'Дата приёма'], ['label' => 'Адрес приёма', 'type' => 'textarea'], ['label' => 'Трек-номер отправления']],
                'exits' => self::forked('Документы переданы', 'manager', $next, $picks),
            ],
        ];
    }

    /**
     * Автомобиль у страхователя, забирает его сам менеджер сделки (04.10.2026): где и с кем — карточка «Получение
     * автомобиля» на странице сделки (`Offers\Handover`), «Автомобиль забрал» жмёт он, «Автомобиль передан» — мы за
     * него. Вывоз догоняет сам (`SyncHandover`).
     */
    protected function pickupSegment(string $next, string $suffix = ''): array
    {
        return [
            'buyer_pickup'.$suffix => [
                'name' => 'Забрать автомобиль', 'block' => 'handover'.$suffix, 'waits_for' => 'manager', 'limit_minutes' => 3 * self::DAY,
                'ask_title' => 'Забрать ТС', 'ask_text' => 'Связаться с владельцем, договориться о времени и забрать ТС',
                'exits' => [['Автомобиль забрал', 'manager', $next], ['Автомобиль передан', 'staff', $next]],
            ],
        ];
    }

    /** Передача автомобиля: он стоит у нас, и отдаёт его кто-то из нас. */
    protected function releaseSegment(string $next, string $suffix = ''): array
    {
        return [
            'release'.$suffix => [
                'name' => 'Передача автомобиля покупателю', 'block' => 'handover'.$suffix, 'waits_for' => 'us', 'limit_minutes' => 3 * self::DAY,
                'staff_fields' => [['label' => 'Кто получил автомобиль'], ['label' => 'Дата передачи']],
                'exits' => [['Автомобиль передан', 'staff', $next]],
            ],
        ];
    }
}
