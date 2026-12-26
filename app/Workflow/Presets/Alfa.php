<?php

namespace App\Workflow\Presets;

use App\Workflow\Outcome;
use App\Workflow\Stage;

/**
 * Поставщик выставляет счёт, после оплаты — передача договора (как именно — в чате). «Забираю в гараж» — гаражная ветка.
 *
 * Забирать — только после оплаты (10.10.2026, владелец: «альфастрахование — только с предварительной оплатой»,
 * `vendors.pay_before_pickup`, `Deal::mayPickUp`). С НДС покупатель платит ООО «Р.О.С.» (`DealScheme::Ros`), бывает и
 * ПРАЙМ: деньги пришли нам — сначала переводим их Альфе (наш шаг, ветка `ros` — «за ТС платят нам»), и только потом Альфа
 * подтверждает оплату.
 */
final class Alfa extends Route
{
    // «Реквизиты для счёта», а не «Счёт от поставщика» (04.11.2026, владелец: «звучит, будто ждём счёт от Альфы, а это мы им
    // должны отправить реквизиты»); шаг, где их ещё нет у менеджера, — «Нет реквизитов».
    public const REQUISITES_BLOCK = ['name' => 'Реквизиты для счёта', 'text' => 'Поставщик выставит счёт по данным покупателя, которые мы ему отправим'];

    public function blocks(): array
    {
        $blocks = $this->saleBlocks();
        $blocks['signing']['text'] = self::SIGNING_TEXT;
        // Счёт выставляет Альфа — по реквизитам, что мы ей пришлём (03.11.2026): между согласованием и оплатой.
        $at = array_search('payment', array_keys($blocks), true);
        $blocks = array_slice($blocks, 0, $at, true) + ['requisites' => self::REQUISITES_BLOCK] + array_slice($blocks, $at, null, true);

        return self::withFeeBlock(self::withGarageBlocks($blocks));
    }

    public function stages(): array
    {
        $payment = $this->invoiceSegment('contract');
        $payment['invoice']['exits'] = [
            ['Оплатил, документ приложен', 'manager', 'ros_transfer', 'ros'],
            ['Оплатил, документ приложен', 'manager', 'payment_check', 'not_ros'],
            // Альфа подтвердила оплату — только когда покупатель платил ей; при Р.О.С. и ПРАЙМ проверяем мы (07.12.2026, 7806/046/03674/26).
            [self::SUPPLIER_PAID, 'staff', 'contract', 'not_ros'],
            // Покупатель сменился после счёта (13.12.2026): кнопкой не рисуется, проходит смена покупателя (`BuyerChangedForSupplier`).
            [\App\Offers\Actions\BuyerChangedForSupplier::EXIT, 'staff', 'reissue', Outcome::REISSUE],
        ];
        // Перевод с Р.О.С. — между оплатой и проверкой Альфой: порядок в блоке — порядок пути.
        $payment = ['invoice' => $payment['invoice'], 'reissue' => [
            'name' => Stage::REISSUE, 'block' => 'payment', 'waits_for' => 'supplier', 'limit_minutes' => 2 * self::DAY, 'letter' => 'reissue',
            'ask_text' => 'Покупатель сменился, поставщик перевыставляет счёт',
            'exits' => [[\App\Offers\Actions\BuyerChangedForSupplier::NEW_INVOICE, 'staff', 'invoice']],
        ], 'ros_transfer' => null, 'payment_check' => $payment['payment_check']];
        $payment['ros_transfer'] = [
            'name' => 'Перевод поставщику', 'block' => 'payment', 'waits_for' => 'us', 'limit_minutes' => self::DAY,
            'staff_fields' => [['label' => 'Дата перевода'], ['label' => 'Номер платёжки']],
            'exits' => [['Переведено поставщику', 'staff', 'payment_check']],
        ];

        // Альфа на письмо о покупке отвечает когда как и не на deal@ (18.10.2026, владелец: «убрать срок шага») — 50 сделок
        // горели просроченными. Ждём её без часов.
        $head = $this->head(garage: true);
        $head['claimed']['limit_minutes'] = null;

        // «Подтвердили покупку» — Альфа в ответ просит реквизиты для счёта (03.11.2026, владелец: «Ответ поставщика получен»
        // непонятно к чему ведёт, а реквизиты брать неоткуда): покупатель платит ей сам — сначала его данные (у менеджера и у
        // админа), платим мы (Р.О.С., ПРАЙМ) — наши реквизиты сразу. Письмо с реквизитами админ отправляет сам.
        $confirmed = $this->confirmed('invoice');
        // С 18.11.2026 — сразу «Письмо с реквизитами» при любой схеме (владелец: покупателя менеджер заполняет после «Беру в
        // работу», шаг «Нет реквизитов» между ними — остаток старой системы): покупатель — в самом шаге.
        $confirmed['exits'] = [
            [self::ASKS_REQUISITES, 'staff', 'requisites'],
            ['Поставщик сразу выставил счёт', 'staff', 'invoice'],
        ];

        $garage = self::garageSegment();
        $garage['garage_confirmed']['exits'] = [
            [self::ASKS_REQUISITES, 'staff', 'garage_requisites'],
            ['Поставщик сразу выставил счёт', 'staff', 'garage_payment'],
        ];
        $garage = ['garage_confirmed' => $garage['garage_confirmed'], 'garage_requisites' => [
            'name' => 'Письмо с реквизитами, в гараж', 'block' => 'agreement_garage', 'waits_for' => 'supplier', 'limit_minutes' => 2 * self::DAY, 'letter' => 'requisites',
            'exits' => [['Счёт от поставщика получен', 'staff', 'garage_payment']],
        ]] + $garage;

        return $head
            + ['confirmed' => $confirmed]
            + self::requisites()
            + $payment
            // После оплаты Альфа несколько дней готовит договор, потом запись на подписание (11.11.2026, BMW X6 № 2610041185;
            // начальник: «филиал ответит, что договор готов, письмом; спросить свободные слоты и согласовать с покупателем»).
            + self::signing()
            + $garage
            + $this->selectionSegment('closed_won', block: 'fee')
            + $this->tail();
    }

    public const ASKS_REQUISITES = 'Поставщик просит реквизиты';

    public const SIGNING_TEXT = 'Поставщик готовит договор, затем запись на подписание';

    /**
     * Подготовка договора (ждём Альфу без срока; менеджер заранее называет дату и время — `SaveSigningWish`, чатом с
     * кнопками) → «Договор готов» → «Время подписания» (менеджер; названное заранее проходит само — `ApplySigningWish`) →
     * письмо «запишите на …» → «Запись подтверждена» или «Поставщик предложил другое время» (шторкой слоты — снова выбор) →
     * подписание: подписывает по-разному, поэтому кнопка и за менеджера, и за нас. Вид — `x-deal.signing-when`,
     * `x-deal.appointment`. 11.11.2026, Альфа: «напишите желаемую дату и время; свободно — запишем, нет — предложим другое».
     */
    public static function signing(): array
    {
        return [
            'contract' => [
                'name' => 'Подготовка договора', 'block' => 'signing', 'waits_for' => 'supplier',
                'ask_text' => 'Оплата получена, поставщик готовит договор',
                'exits' => [['Договор готов', 'staff', 'signing_time']],
            ],
            'signing_time' => [
                'name' => 'Время подписания', 'block' => 'signing', 'waits_for' => 'manager', 'limit_minutes' => self::DAY,
                'ask_title' => 'В какой день покупатель сможет подписать договор?', 'ask_text' => 'Договор готов. Нужен день подписания, время спросим у поставщика',
                'exits' => [['Время согласовано', 'manager', 'appointment']],
            ],
            'appointment' => [
                'name' => 'Запись на подписание', 'block' => 'signing', 'waits_for' => 'supplier', 'limit_minutes' => self::DAY, 'letter' => 'appointment',
                'ask_text' => 'Записываем на подписание',
                'exits' => [['Запись подтверждена', 'staff', 'signing'], ['Поставщик предложил другое время', 'staff', 'signing_time']],
            ],
            'signing' => [
                'name' => 'Подписание', 'block' => 'signing', 'waits_for' => 'manager',
                'ask_title' => 'Подписание договора {{ signing }}', 'ask_text' => 'Покупатель подписывает договор у поставщика',
                // Договор на Р.О.С. или ПРАЙМ (`ros`) — дальше «Оригиналы»: сканы и оригиналы ДКП, актов и счёт-фактуры (26.11.2026).
                'exits' => [
                    ['Договор подписан', 'manager', 'originals', Outcome::ROS], ['Договор подписан', 'manager', 'closed_won', Outcome::NOT_ROS],
                    ['Договор подписан за менеджера', 'staff', 'originals', Outcome::ROS], ['Договор подписан за менеджера', 'staff', 'closed_won', Outcome::NOT_ROS],
                ],
            ],
        ] + self::originalsStage('signing');
    }

    public function letters(): array
    {
        return parent::letters() + [
            'appointment' => [
                'name' => 'Поставщику: запись на подписание',
                'subject' => '{{ claim_ref }}',
                'body' => "Здравствуйте!\n\nПросим записать покупателя на подписание договора купли-продажи {{ car }}, VIN {{ vin }} ({{ claim_ref }}) {{ signing_when }}.",
            ],
            // Тот же шаблон, что заводит `Template::reissue`: шаг «Новые реквизиты» (13.12.2026).
            'reissue' => [
                'name' => 'Поставщику: перевыставить счёт',
                'subject' => '{{ claim_ref }}',
                'body' => "Здравствуйте!\n\nПросим перевыставить счёт на {{ car }}, VIN {{ vin }} ({{ claim_ref }}) на новые реквизиты:\n\n{{ buyer }}\n\nПрежний счёт, если уже выставлен, просим аннулировать.",
            ],
        ];
    }

    /**
     * Данные покупателя (его ход, админ может за него) → письмо с реквизитами (наш ход до отправки) → счёт поставщика.
     * Осмотр и ПТС перед оплатой — доп. просьбой поставщику (`Offers\ExtraAsk`, 18.11.2026): до «Беру в работу» и после — один
     * модуль (владелец), прежнего этапа «Осмотр перед оплатой» (17.11.2026) нет.
     */
    public static function requisites(): array
    {
        return [
            'buyer_data' => [
                'name' => 'Нет реквизитов', 'block' => 'requisites', 'waits_for' => 'manager', 'limit_minutes' => self::DAY, 'asks' => 'buyer',
                'ask_title' => 'Нужны реквизиты', 'ask_text' => 'Поставщик выставит счёт на покупателя: нужны паспорт со сканом или реквизиты организации',
                'exits' => [['Данные покупателя заполнены', 'manager', 'requisites']],
            ],
            'requisites' => [
                'name' => 'Письмо с реквизитами', 'block' => 'requisites', 'waits_for' => 'supplier', 'limit_minutes' => 2 * self::DAY, 'letter' => 'requisites',
                'ask_text' => 'Данные отправили поставщику, ждём счёт',
                'exits' => [['Счёт от поставщика получен', 'staff', 'invoice']],
            ],
        ];
    }
}
