<?php

namespace App\Tasks;

/**
 * Вид задачи (13.12.2026) — единица раскладки «Кто что делает»: подпись, норма срока, срочное ли, тихое ли. Кто делает — строки
 * `task_owners` (`Owners`), по умолчанию — миграцией `tasks` по «Ответственным» 08.12 и разметке владельца 05.11.
 *
 * Норма: `letter` — письмо поставщику до 21:00, после 18:00 — до 12:00 (`Stage::letterDeadline`); `h2`/`h4` — часы в рабочем
 * окне 9–20 по Москве (вечером — с утра: 2 ч — до 11:00); `d1` — рабочий день; `m30` — полчаса; `step` — срок шага маршрута;
 * пусто — без срока.
 */
enum Kind: string
{
    case Letter = 'letter';
    // «Отправить документы» поставщику (27.12.2026): бумаги ведёт не тот, кто пишет письма, — своя строка в «Кто что делает».
    case Docs = 'docs';
    case Reply = 'reply';
    // Письма поставщика по теме (27.12.2026, `Offers\LetterTopic`): решение (отказ, цена) — Андрей, про вывоз — Лиза, остальные — `Reply`, Алина.
    case LetterDecide = 'letter_decide';
    case LetterPickup = 'letter_pickup';
    case Extra = 'extra';
    case Contract = 'contract';
    case Request = 'request';
    case AskConsent = 'ask_consent';
    case Requisites = 'requisites';
    case Bill = 'bill';
    case MoneyIn = 'money_in';
    case PayCheck = 'pay_check';
    case LinkFailed = 'link_failed';
    case GarageAfter = 'garage_after';
    case Contact = 'contact';
    case PickupLetter = 'pickup_letter';
    case PickupMail = 'pickup_mail';
    case Cdek = 'cdek';
    case Originals = 'originals';
    case PickupAssign = 'pickup_assign';
    case Payout = 'payout';
    case ManagerPayout = 'manager_payout';
    case Reprice = 'reprice';
    case Reward = 'reward';
    case FeeCheck = 'fee_check';
    case TakeApprove = 'take_approve';
    case Step = 'step';
    // «Неразобранное» (14.12.2026): черновик из писем без уверенности — каждому сотруднику (`Sources\Unsorted`).
    case Unsorted = 'unsorted';
    // «Новая цена продажи» (20.12.2026): машина снята с витрины после отказа менеджера по новой закупочной — срочно назначить цену или
    // отказаться (`Sources\NewPrice`, `Offers\Actions\AskNewPrice`).
    case NewPrice = 'new_price';
    // «Принять по нашей цене» (24.12.2026): менеджер согласился на контрпредложение, сделку открывает человек (`Sources\AgreedBids`).
    case AcceptAgreed = 'accept_agreed';
    // «Ответить по цене» (28.12.2026, `Offers\PriceTalk`): менеджер сделки назвал цену или согласился на нашу (`Sources\PriceTalks`).
    case PriceTalk = 'price_talk';
    // Пачки — одно дело над многими машинами одной задачей с числом (`BATCHES`, `Sources\Batches`).
    case BatchUnpriced = 'batch_unpriced';
    case BatchEstimates = 'batch_estimates';
    case BatchPriced = 'batch_priced';
    case BatchBids = 'batch_bids';
    case BatchRefused = 'batch_refused';
    case BatchDone = 'batch_done';
    case BatchGallery = 'batch_gallery';
    case BatchPurchase = 'batch_purchase';
    case BatchStatement = 'batch_statement';
    case BatchAuction = 'batch_auction';
    // Не из раскладки: дело менеджера по его сделке и поручение руками.
    case Manager = 'manager';
    case Manual = 'manual';

    /** Дело дорожки «Вывоз» (исполнитель вывоза, СДЭК, письмо про вывоз): исполнитель — у шага вывоза, а не хода сделки. */
    public function lane(): bool
    {
        return in_array($this, [self::PickupAssign, self::Cdek, self::PickupMail], true);
    }

    /** Дело не шага «Хода сделки»: своя очередь и своё место — дорожка вывоза, цена сделки в «Продаже» и в чате (28.12.2026). */
    public function aside(): bool
    {
        return $this === self::PriceTalk || ($this->lane() && $this !== self::PickupMail);
    }

    /**
     * Очередь дел одной машины (22.12.2026, владелец: «делать задачи по очереди, чтобы не было такого, что кликаешь по задаче, а в ходе
     * сделки другое»): меньше — раньше. Решение и отказ держат всё остальное, дальше письмо поставщика (ждёт ответа), потом дело шага и
     * деньги; тихое — последним. Дорожка вывоза — своей очередью (`lane`), кроме письма о вывозе: оно — письмо поставщика.
     */
    public function turn(): int
    {
        return match ($this) {
            self::TakeApprove, self::NewPrice, self::AcceptAgreed, self::Unsorted => 0,
            self::Reprice => 1,
            self::Reply, self::LetterDecide, self::LetterPickup => 2,
            self::PickupMail => 3,
            self::PickupAssign => 4,
            default => $this->quiet() ? 9 : 5,
        };
    }

    /** Строка «Кто что делает» без вида: всё, у чего исполнителя нет. */
    public const FALLBACK = 'fallback';

    public function label(): string
    {
        return match ($this) {
            self::Letter => 'Письма поставщику',
            self::Docs => 'Документы поставщику',
            self::Reply => 'Письма поставщика: документы, оплата, прочее',
            self::LetterDecide => 'Письма поставщика: отказ и цена',
            self::LetterPickup => 'Письма поставщика: вывоз',
            self::Extra => 'Доп. просьба',
            self::Contract => 'Договор: заполнить и отправить',
            self::Request => 'Заявка Каркаде',
            self::AskConsent => 'Спросить менеджера, берёт ли',
            self::Requisites => 'Реквизиты покупателя',
            self::Bill => 'Счёт менеджеру',
            self::MoneyIn => 'Оплата пришла',
            self::PayCheck => 'Проверить оплату',
            self::LinkFailed => 'Оплата по ссылке не прошла',
            self::GarageAfter => 'Гараж после продажи',
            self::Contact => 'Показать контакты менеджеру',
            self::PickupLetter => 'Письмо поставщику о вывозе',
            self::PickupMail => 'Письма про вывоз до сделки',
            self::Cdek => 'Документы СДЭКом',
            self::Originals => 'Оригиналы',
            self::PickupAssign => 'Назначить исполнителя вывоза',
            self::Payout => 'Оплатить поставщику',
            self::ManagerPayout => 'Выплаты менеджерам',
            self::Reprice => 'Переоценка',
            self::Reward => 'Назначить вознаграждение',
            self::FeeCheck => 'Проверить оплату подбора',
            self::TakeApprove => 'Согласовать «Беру в работу»',
            self::Step => 'Прочее по сделкам',
            self::Unsorted => 'Разобрать письма',
            self::NewPrice => 'Новая цена продажи',
            self::AcceptAgreed => 'Принять по нашей цене',
            self::PriceTalk => 'Ответить по цене',
            self::BatchUnpriced => 'Оценить предложения',
            self::BatchEstimates => 'Проверить оценки',
            self::BatchPriced => 'Опубликовать предложения',
            self::BatchBids => 'Выбрать подтверждения',
            self::BatchRefused => 'Решить по отказам',
            self::BatchDone => 'Без подтверждений',
            self::BatchGallery => 'Отклики галереи',
            self::BatchPurchase => 'Закупка: выбрать цены',
            self::BatchStatement => 'Разнести поступления',
            self::BatchAuction => 'На аукцион',
            self::Manager => 'Задача менеджера',
            self::Manual => 'Задача от коллеги',
        };
    }

    /** Норма срока по умолчанию (`Due`). */
    public function norm(): ?string
    {
        return match ($this) {
            self::Letter, self::Docs => 'letter',
            self::Reply, self::LetterDecide, self::LetterPickup, self::Unsorted, self::NewPrice, self::PriceTalk, self::Contact, self::AskConsent, self::Reprice, self::Extra, self::PickupMail, self::PickupAssign, self::LinkFailed => 'h2',
            self::Requisites, self::Bill, self::MoneyIn, self::PickupLetter => 'h4',
            self::Contract, self::Cdek, self::Reward, self::GarageAfter => 'd1',
            self::TakeApprove => 'm30',
            self::PayCheck, self::FeeCheck, self::Originals, self::Step => 'step',
            self::BatchBids, self::BatchRefused, self::BatchPurchase, self::BatchStatement => 'd1',
            default => null,
        };
    }

    /** Подпись стопки на экране задач — глаголом, коротко (вариант А макетов, 14.12.2026). */
    public function stack(): string
    {
        return match ($this) {
            self::Letter => 'Написать поставщику',
            self::Docs => 'Отправить документы',
            self::Reply => 'Письма поставщиков',
            self::LetterDecide => 'Решить по письму',
            self::LetterPickup => 'Ответить про вывоз',
            // И отправить, и проверить подписанный (22.12.2026) — что именно, говорит строка машины.
            self::Contract => 'Договор',
            self::AskConsent => 'Спросить менеджера',
            self::Requisites => 'Проверить реквизиты',
            self::Bill => 'Отправить счёт',
            self::PickupAssign => 'Назначить вывоз',
            self::PickupLetter => 'Письмо о вывозе',
            self::PickupMail => 'Вывоз: письма до сделки',
            self::GarageAfter => 'Счёт за гараж',
            self::Payout => 'Оплатить поставщику',
            self::Request => 'Заявки Каркаде',
            self::ManagerPayout => 'Оплатить вывоз',
            self::BatchUnpriced => 'Оценить',
            self::BatchPriced => 'Опубликовать',
            self::Manual => 'Задачи от коллег',
            default => $this->label(),
        };
    }

    /** Значок стопки (`Support\Icons`, серым в сером круге). */
    public function icon(): string
    {
        return match ($this) {
            self::Letter, self::Unsorted => 'mail',
            self::Reply, self::LetterPickup => 'reply',
            self::LetterDecide => 'approve',
            self::Contract, self::Originals, self::Docs => 'document',
            self::PayCheck, self::FeeCheck => 'wallet',
            self::PickupAssign => 'logistics',
            self::PickupLetter => 'forward',
            self::PickupMail => 'mail',
            self::Step => 'route',
            self::Cdek => 'parcel',
            self::BatchDone => 'archive',
            self::Reprice => 'price-drop',
            self::Requisites, self::Manager => 'person',
            self::Bill => 'card',
            self::AskConsent => 'chat',
            self::Contact => 'phone',
            self::GarageAfter => 'garage',
            self::MoneyIn => 'cash',
            self::LinkFailed => 'alert',
            self::Reward => 'reward',
            self::BatchBids => 'bids',
            self::TakeApprove, self::AcceptAgreed => 'approve',
            self::Extra => 'attach',
            self::Payout, self::BatchStatement => 'bank',
            self::Request, self::BatchPurchase => 'purchase',
            self::ManagerPayout => 'fee',
            self::BatchUnpriced, self::NewPrice, self::PriceTalk => 'price',
            self::BatchEstimates => 'verify',
            self::BatchPriced => 'share',
            self::BatchRefused => 'blocked',
            self::BatchGallery => 'gallery',
            self::BatchAuction => 'auction',
            self::Manual => 'done-circle',
        };
    }

    /**
     * Больше не задачи (27.12.2026, владелец по «Оплатить поставщику»: «надо оплатить когда-то, но это не срочно, я бы вообще это задачей
     * не делал, чтобы не засорять; когда захотим что-то оплатить — отфильтруем по неоплаченным»): дело есть, но оно не срочное и найдётся
     * в своей вкладке. Источники таких не заводят, открытые закрываются «неактуально» (`Sync`); сами значения живут ради истории.
     */
    public const DROPPED = [self::Payout, self::ManagerPayout, self::Request, self::BatchUnpriced, self::BatchEstimates, self::BatchPriced,
        self::BatchDone, self::BatchGallery, self::BatchAuction];

    /** Тихая: без срока, внизу «Без срока», в число не входит (владелец: «бабки на счёте редко есть», «акты долго доставать»). */
    public function quiet(): bool
    {
        return in_array($this, [self::Request, self::Payout, self::ManagerPayout, self::BatchAuction], true);
    }

    /** Срочная по виду: пуш сразу (каждая задача ещё может быть срочной сама — письмо интереса, отказ поставщика). */
    public function urgent(): bool
    {
        return in_array($this, [self::TakeApprove, self::NewPrice, self::AcceptAgreed, self::PriceTalk], true);
    }

    /**
     * Пачки (16.12.2026, владелец: «как одна задача „Заполнить N закупочных цен“ — по задаче на каждую машину будет сюр»): одно дело
     * над многими машинами — одна задача с числом, её машины раскрываются на экране задач (`Sources\Batches::members`), а не ссылкой
     * во вкладку. «Назначить вознаграждение» — тоже пачка: вся вкладка, а не главное дело одной сделки (владелец: «у Андрея 1, а во
     * вкладке 53»). Закупка — не пачка: своя задача на закупку, строка открывает её страницу.
     */
    public const BATCHES = [self::BatchBids, self::BatchRefused, self::BatchStatement, self::Reward];

    public function batch(): bool
    {
        return in_array($this, self::BATCHES, true);
    }

    /**
     * Вкладка колеса «Предложений», где эта работа видна, когда задача не по делу сделки (`Counts::byTab`): вывоз, гараж, пачки.
     * Дела сделок — вкладка их машины в раскладке (`offer_tab_index`).
     */
    public function tab(): ?string
    {
        return match ($this) {
            self::PickupAssign => 'pickup_assign',
            self::Cdek => 'pickup_docs',
            self::PickupMail => 'pickup_mail',
            self::GarageAfter => 'garage',
            self::BatchBids => 'bids',
            self::BatchRefused => 'refused',
            self::BatchPurchase => 'purchases',
            self::Reward => 'reward',
            self::Unsorted => 'unsorted',
            self::NewPrice => 'refused',
            self::AcceptAgreed => 'bids',
            default => null,
        };
    }

    /** Виды в «Кто что делает» — группами по ходу работы; дела по Каркаде — у того, кто на «Закупка: выбрать цены» (`Owners::for`). @return array<string, list<self>> */
    public static function groups(): array
    {
        return [
            'До сделки' => [self::Unsorted, self::BatchBids, self::NewPrice, self::BatchRefused, self::BatchPurchase],
            'Сделка' => [self::Letter, self::LetterDecide, self::LetterPickup, self::Reply, self::Docs, self::AskConsent, self::TakeApprove, self::Reprice, self::PriceTalk, self::Extra, self::Requisites, self::Contract, self::Reward, self::Step],
            'Оплата' => [self::Bill, self::MoneyIn, self::PayCheck, self::FeeCheck, self::LinkFailed, self::BatchStatement, self::GarageAfter],
            'Вывоз и документы' => [self::Contact, self::PickupAssign, self::PickupMail, self::PickupLetter, self::Cdek, self::Originals],
        ];
    }

    /** Подпись нормы срока словами — для «Кто что делает». */
    public static function normLabel(?string $norm): string
    {
        return match ($norm) {
            'letter' => 'до 21:00, вечером до 12:00',
            'h2' => '2 часа',
            'h4' => '4 часа',
            'd1' => '1 рабочий день',
            'm30' => '30 минут',
            'step' => 'срок шага',
            default => 'без срока',
        };
    }

    public const NORMS = ['m30', 'h2', 'h4', 'letter', 'd1', 'step', 'none'];
}
