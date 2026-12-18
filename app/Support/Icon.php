<?php

namespace App\Support;

/**
 * Значок по смыслу — одна дверь всех значков (14.12.2026, владелец: «десятки одинаковых иконок — сюр», «при смене иконки в одном
 * месте она менялась везде»). Место вызова называет смысл (`<x-ui.icon name="logistics"/>`, `Icon::Logistics`, в JS `icon('logistics')`),
 * рисунок задан только здесь, в `glyph()`. Стиль — Phosphor (MIT), выбран владельцем из трёх 14.12.2026; свои рисунки, что владелец
 * выбирал раньше поштучно (отправить, ответить, переслать, лайк, «Ещё», таб-бар), — в `Icons::OWN`.
 *
 * Новый значок — новый смысл здесь (а не путь в шаблоне), потом `php artisan icons:build`: он кладёт пути Phosphor в
 * `IconGlyphs`, значки для CSS в `resources/css/icons.css`, словарь для JS в `resources/js/lib/icon-map.js`. Что значок
 * идёт мимо двери, ловит `scripts/icons-lint.php` (его зовёт `deploy.sh`).
 */
enum Icon: string
{
    // Переходы
    /** Дальше, открыть строку, следующее */
    case Next = 'next';
    /** Назад, предыдущее */
    case Back = 'back';
    /** Раскрыть, выбрать из списка */
    case Unfold = 'unfold';
    /** К предыдущей строке списка (окно машины) */
    case Up = 'up';
    /** К следующей строке списка (окно машины) */
    case Down = 'down';
    /** Потянуть, чтобы обновить */
    case Pull = 'pull';
    /** Ещё (крупные точки, 12.11.2026) */
    case More = 'more';
    /** Открыть в другом разделе или приложении */
    case OpenIn = 'open-in';
    /** Кнопка уводит из чата (оплата, сделка, выбор дня) — стрелка в углу */
    case Out = 'out';
    /** На весь экран, развернуть */
    case Fullscreen = 'fullscreen';
    /** Перетащить */
    case Drag = 'drag';
    /** Сортировка */
    case Sort = 'sort';
    /** По возрастанию */
    case Asc = 'asc';
    /** По убыванию */
    case Desc = 'desc';

    // Действия
    /** Добавить, новое */
    case Add = 'add';
    /** Закрыть окно, шторку */
    case Close = 'close';
    /** Убрать из списка или поля */
    case Remove = 'remove';
    /** Отменить, отклонить, не нужно */
    case Cancel = 'cancel';
    /** Удалить */
    case Delete = 'delete';
    /** Вернуть, отозвать */
    case Undo = 'undo';
    /** Изменить, переименовать — тем же квадратом с карандашом, что «Написать» (18.12.2026, владелец: «от карандашика избавляемся») */
    case Edit = 'edit';
    /** Готово, сделано */
    case Done = 'done';
    /** Выбрано */
    case Selected = 'selected';
    /** Выполнено */
    case DoneCircle = 'done-circle';
    /** Всё прочитано */
    case ReadAll = 'read-all';
    /** Скопировать */
    case Copy = 'copy';
    /** Поделиться */
    case Share = 'share';
    /** «На экран „Домой“» в меню «Поделиться» Safari: квадрат с плюсом, как у Apple (окно пушей на iPhone, 18.12.2026) */
    case HomeScreen = 'home-screen';
    /** Скачать */
    case Download = 'download';
    /** Печать */
    case Print = 'print';
    /** Приложить файл */
    case Attach = 'attach';
    /** Повторить, обновить */
    case Retry = 'retry';
    /** Повернуть */
    case Rotate = 'rotate';
    /** Поиск */
    case Search = 'search';
    /** Увеличить фото */
    case Zoom = 'zoom';
    /** Фильтр */
    case Filter = 'filter';
    /** Распознать, разобрать */
    case Recognize = 'recognize';
    /** Избранное */
    case Favorite = 'favorite';
    /** Видно, показать */
    case Show = 'show';
    /** Скрыто */
    case Hide = 'hide';
    /** Ссылка */
    case Link = 'link';
    /** Где ещё это ТС */
    case Relations = 'relations';
    /** QR-код */
    case Qr = 'qr';
    /** В архив */
    case Archive = 'archive';
    /** Вернуть из архива */
    case Unarchive = 'unarchive';
    /** Посылка (документы СДЭКом) */
    case Parcel = 'parcel';
    /** Проверить (оценки, данные) */
    case Verify = 'verify';
    /** Снять, добавить фото */
    case Camera = 'camera';
    /** Камера недоступна */
    case CameraOff = 'camera-off';
    /** Другая камера */
    case CameraSwitch = 'camera-switch';
    /** Фонарик */
    case Flashlight = 'flashlight';
    /** Сканировать снова */
    case Scan = 'scan';
    /** Главное фото */
    case MainPhoto = 'main-photo';

    // Общение
    /** Написать */
    case Write = 'write';
    /** Чат */
    case Chat = 'chat';
    /** Написать: новое письмо, ответ на письмо, новое сообщение в «Чатах» — квадрат с карандашом, как «Написать» в Mail iOS (16.12.2026, владелец: «у „Ответить“ — иконку „написать“, как в iOS»; 18.12.2026 — Fluent `compose`, «Написать» в чатах был `edit` по ошибке смысла) */
    case Compose = 'compose';
    /** Письмо, почта */
    case Mail = 'mail';
    /** Отправить (Telegram Web A, 05.12.2026) */
    case Send = 'send';
    /** Отправить из строки ввода чата — стрелка вверх в лаймовом кружке, как в Сообщениях iOS 26 (16.12.2026, владелец выбрал по макету) */
    case SendUp = 'send-up';
    /** Сообщение ушло (одна тонкая галочка, как в Telegram, 12.12.2026) */
    case TickSent = 'tick-sent';
    /** Сообщение прочитано (две галочки внахлёст) */
    case TickRead = 'tick-read';
    /** Сообщение ещё не ушло (часики) */
    case TickWait = 'tick-wait';
    /** Ответить (как в Spark, 17.11.2026) */
    case Reply = 'reply';
    /** Переслать (как в Spark, 17.11.2026) */
    case Forward = 'forward';
    /** Телефон */
    case Phone = 'phone';
    /** Мобильный, приложение */
    case Mobile = 'mobile';
    /** Уведомления */
    case Notifications = 'notifications';
    /** Бот */
    case Bot = 'bot';
    /** Бот Telegram */
    case Telegram = 'telegram';

    // Люди
    /** Человек, менеджер, покупатель */
    case Person = 'person';
    /** Люди, кому видно */
    case People = 'people';
    /** Организация, вендор, юрлицо */
    case Company = 'company';
    /** ИП */
    case SoleTrader = 'sole-trader';
    /** Войти */
    case LoginAs = 'login-as';
    /** Выйти */
    case Logout = 'logout';
    /** Пароль */
    case Password = 'password';
    /** Вход по лицу */
    case Passkey = 'passkey';

    // Деньги
    /** Сделка */
    case Deal = 'deal';
    /** Оплаты, счёт */
    case Wallet = 'wallet';
    /** Банк, выписка */
    case Bank = 'bank';
    /** Карта */
    case Card = 'card';
    /** СБП (в строке денег — знаком бренда, `x-ui.row-icon`) */
    case Sbp = 'sbp';
    /** SberPay (в строке денег — знаком бренда, `x-ui.row-icon`) */
    case Sberpay = 'sberpay';
    /** Наличные */
    case Cash = 'cash';
    /** Расходы */
    case Expenses = 'expenses';
    /** Взаимозачёт */
    case Offset = 'offset';
    /** Подбор, вознаграждение */
    case Fee = 'fee';
    /** Цена */
    case Price = 'price';
    /** Переоценка, в минус */
    case PriceDrop = 'price-drop';
    /** Закупка */
    case Purchase = 'purchase';
    /** В продажу */
    case Sale = 'sale';
    /** Аукцион */
    case Auction = 'auction';
    /** Подтверждения менеджеров, выбрать из них */
    case Bids = 'bids';
    /** Галерея */
    case Gallery = 'gallery';
    /** Интерес (раздел) */
    case Interest = 'interest';
    /** Лайк интереса (Remix, 05.12.2026) */
    case Like = 'like';
    /** Рекомендуем, одобрить */
    case Approve = 'approve';
    /** Марка */
    case Brand = 'brand';
    /** Вознаграждение, ставки */
    case Reward = 'reward';

    // Машина
    /** Машина, модель (контуром тот же силуэт, что у типа «Легковая») */
    case Car = 'car';
    /** Вывоз, логистика */
    case Logistics = 'logistics';
    /** Парковка, стоянка */
    case Park = 'park';
    /** Гараж */
    case Garage = 'garage';
    /** Ход сделки, этап */
    case Route = 'route';
    /** Адрес, регион */
    case Place = 'place';
    /** VIN */
    case Vin = 'vin';
    /** Пробег */
    case Mileage = 'mileage';
    /** Документ */
    case Document = 'document';
    /** Фото */
    case Photo = 'photo';
    /** Приём на парковку */
    case Intake = 'intake';
    /** Выдача с парковки */
    case Release = 'release';
    /** Осмотр */
    case Inspect = 'inspect';
    /** Тип ТС не указан */
    case CatUnknown = 'cat-unknown';
    /** Легковая */
    case CatCar = 'cat-car';
    /** Фургон */
    case CatVan = 'cat-van';
    /** Грузовая */
    case CatTruck = 'cat-truck';
    /** Тягач */
    case CatLong = 'cat-long';
    /** Прицеп */
    case CatTrailer = 'cat-trailer';
    /** Спецтехника */
    case CatSpecial = 'cat-special';
    /** Мото */
    case CatMoto = 'cat-moto';

    // Время и состояние
    /** Дата */
    case Date = 'date';
    /** Заведено */
    case DateAdded = 'date-added';
    /** Ждём */
    case Wait = 'wait';
    /** Срок */
    case Deadline = 'deadline';
    /** Сколько дней */
    case Duration = 'duration';
    /** Срочно, горит */
    case Urgent = 'urgent';
    /** Новые */
    case Fresh = 'fresh';
    /** Что-то не так */
    case Alert = 'alert';
    /** Нет, запрещено */
    case Blocked = 'blocked';
    /** Внимание: залитый кружок с «!» (ход за нами, не собрала подтверждений) */
    case Attention = 'attention';
    /** Рекомендуем: залитый кружок с галкой */
    case Recommended = 'recommended';
    /** Задачи на сегодня: список с галками (счётчик задач в шапке CRM, 15.12.2026) */
    case Tasks = 'tasks';
    /** Доступ закрыт (заморозка) */
    case Lock = 'lock';
    /** Состояние */
    case State = 'state';
    /** Метка, задачи */
    case Label = 'label';

    // Вид
    /** Списком */
    case ViewList = 'view-list';
    /** Плитками */
    case ViewGrid = 'view-grid';
    /** Лентами */
    case ViewShelves = 'view-shelves';
    /** Пачками */
    case ViewBatches = 'view-batches';
    /** Таблицей */
    case ViewTable = 'view-table';
    /** Развернуть таблицу вбок */
    case ViewWide = 'view-wide';
    /** Светлая тема */
    case ThemeLight = 'theme-light';
    /** Тёмная тема */
    case ThemeDark = 'theme-dark';
    /** Звук */
    case Sound = 'sound';
    /** Настройки */
    case Settings = 'settings';
    /** Как работать */
    case Help = 'help';

    // Разделы таб-бара (Fluent filled, выбраны владельцем 16.11 и 13.12.2026)
    /** Предложения */
    case TabOffers = 'tab-offers';
    /** Почта */
    case TabMail = 'tab-mail';
    /** Чаты */
    case TabChats = 'tab-chats';
    /** Оплаты */
    case TabMoney = 'tab-money';
    /** Задачи */
    case TabTasks = 'tab-tasks';
    /** Уведомления */
    case TabNotifications = 'tab-notifications';
    /** Кабинет без фото — залитый кружок с человеком, как в таб-баре Telegram (16.12.2026, владелец: «если аватарки нет — не ДМ») */
    case TabProfile = 'tab-profile';

    /** Рисунок: имя Phosphor (`node_modules/@phosphor-icons/core`) или свой из `Icons::OWN`. */
    public function glyph(): string
    {
        return match ($this) {
            self::Up => 'caret-up',
            self::Down, self::Unfold => 'caret-down',
            self::Pull, self::Desc => 'arrow-down',
            self::Out, self::Release => 'arrow-up-right',
            self::Zoom => 'magnifying-glass-plus',
            self::CameraOff => 'camera-slash',
            self::CameraSwitch => 'camera-rotate',
            self::Flashlight => 'flashlight',
            self::Scan => 'scan',
            self::MainPhoto => 'star',
            self::TickSent => 'tick-sent',
            self::TickRead => 'tick-read',
            self::TickWait => 'tick-wait',
            self::Attention => 'warning-circle',
            self::Tasks => 'list-checks',
            self::Recommended, self::DoneCircle => 'check-circle',
            self::Lock => 'lock',
            self::Next => 'caret-right',
            self::Back => 'caret-left',
            self::More => 'dots-big',
            self::OpenIn => 'arrow-square-out',
            self::Fullscreen => 'corners-out',
            self::Drag => 'dots-six-vertical',
            self::Sort => 'arrows-down-up',
            self::Asc, self::SendUp => 'arrow-up',
            self::Add => 'plus',
            self::Close, self::Remove => 'x',
            self::Cancel => 'x-circle',
            self::Delete => 'trash',
            self::Undo => 'arrow-u-up-left',
            self::Edit => 'fluent-compose',
            self::Compose => 'fluent-compose',
            self::Done, self::Selected => 'check',
            self::ReadAll, self::Verify => 'checks',
            self::Copy => 'copy',
            self::Share => 'export',
            self::HomeScreen => 'plus-square',
            self::Download => 'download-simple',
            self::Print => 'printer',
            self::Attach => 'paperclip',
            self::Retry => 'arrow-clockwise',
            self::Rotate => 'arrow-arc-right',
            self::Search, self::Inspect => 'magnifying-glass',
            self::Filter => 'funnel-simple',
            self::Recognize, self::Fresh => 'sparkle',
            self::Favorite => 'bookmark-simple',
            self::Show => 'eye',
            self::Hide => 'eye-slash',
            self::Link => 'link',
            self::Relations => 'share-network',
            self::Qr => 'qr-code',
            self::Archive => 'archive',
            self::Unarchive => 'box-arrow-up',
            self::Parcel => 'package',
            self::Camera => 'camera',
            self::Write, self::Chat => 'chat-teardrop',
            self::Mail => 'envelope-simple',
            self::Send, self::Telegram => 'tg-send',
            self::Reply => 'spark-reply',
            self::Forward => 'spark-forward',
            self::Phone => 'phone',
            self::Mobile => 'device-mobile',
            self::Notifications => 'bell',
            self::Bot => 'robot',
            self::Person => 'user',
            self::People => 'users',
            self::Company => 'buildings',
            self::SoleTrader => 'storefront',
            self::LoginAs => 'sign-in',
            self::Logout => 'sign-out',
            self::Password => 'key',
            self::Passkey => 'scan-smiley',
            self::Deal => 'handshake',
            self::Wallet => 'wallet',
            self::Bank => 'bank',
            self::Card, self::Sberpay => 'credit-card',
            self::Sbp => 'lightning',
            self::Cash => 'money',
            self::Expenses => 'receipt',
            self::Offset => 'arrows-left-right',
            self::Fee => 'hand-coins',
            self::Price => 'tag',
            self::PriceDrop => 'trend-down',
            self::Purchase => 'shopping-cart',
            self::Sale => 'shopping-bag-open',
            self::Auction => 'gavel',
            self::Interest, self::Approve => 'thumbs-up',
            self::Like => 'remix-like',
            self::Brand, self::Reward, self::Bids => 'medal',
            self::Car, self::CatCar => 'car-profile',
            self::Logistics, self::CatTruck => 'truck',
            self::Park => 'warehouse',
            self::Garage => 'garage',
            self::Route => 'path',
            self::Place => 'map-pin',
            self::Vin => 'barcode',
            self::Mileage => 'gauge',
            self::Document => 'file-text',
            self::Photo => 'image',
            self::Intake => 'arrow-down-left',
            self::CatUnknown => 'question-mark',
            self::CatVan => 'van',
            self::CatLong => 'truck-trailer',
            self::CatTrailer => 'trailer',
            self::CatSpecial => 'bulldozer',
            self::CatMoto => 'motorcycle',
            self::Date => 'calendar-blank',
            self::DateAdded => 'calendar-plus',
            self::Wait => 'clock',
            self::Deadline => 'timer',
            self::Duration => 'hourglass',
            self::Urgent => 'fire',
            self::Alert => 'warning',
            self::Blocked => 'prohibit',
            self::State, self::ViewBatches => 'stack',
            self::Label => 'flag',
            self::ViewList, self::Help => 'list',
            self::ViewGrid, self::Gallery => 'squares-four',
            self::ViewShelves => 'rows',
            self::ViewTable => 'table',
            self::ViewWide => 'arrows-out-line-horizontal',
            self::ThemeLight => 'sun',
            self::ThemeDark => 'moon',
            self::Sound => 'speaker-high',
            self::Settings => 'gear-six',
            self::TabOffers => 'tab-feed',
            self::TabMail => 'tab-mail',
            self::TabChats => 'tab-chats',
            self::TabMoney => 'tab-wallet',
            self::TabTasks => 'tab-tasks',
            self::TabNotifications => 'tab-bell',
            self::TabProfile => 'tab-profile',
        };
    }

    /** Вес по умолчанию: regular — контур Phosphor, fill — залитый, bold — жирный. */
    public function weight(): string
    {
        return match ($this) {
            self::Attention, self::Recommended => 'fill',
            self::Out, self::Pull, self::Tasks, self::SendUp => 'bold',
            self::More, self::Send, self::Reply, self::Telegram, self::Like, self::CatCar, self::CatVan, self::CatTruck, self::CatLong, self::CatTrailer, self::CatSpecial, self::CatMoto, self::TabOffers, self::TabMail, self::TabChats, self::TabMoney, self::TabTasks, self::TabNotifications, self::TabProfile => 'fill',
            self::Intake, self::Release, self::Inspect, self::CatUnknown => 'bold',
            default => 'regular',
        };
    }

    /** Веса сверх своего: залитый по `fill` (выбранное, срочное). Нет здесь — `fill` у значка не действует. */
    public function weights(): array
    {
        return [$this->weight(), ...match ($this) {
            self::Urgent, self::Mail, self::Favorite, self::Place, self::MainPhoto, self::Wait, self::Photo => ['fill'],
            self::Done, self::Selected, self::Close, self::Remove, self::Next, self::Unfold, self::Desc => ['bold'],
            default => [],
        }];
    }
}
