<?php

namespace App\Support;

/**
 * Значок по смыслу — одна дверь всех значков (14.12.2026, владелец: «десятки одинаковых иконок — сюр», «при смене иконки в одном
 * месте она менялась везде»). Место вызова называет смысл (`<x-ui.icon name="logistics"/>`, `Icon::Logistics`, в JS `icon('logistics')`),
 * рисунок задан только здесь, в `glyph()`. С 20.12.2026 — SF Symbols (владелец: «все значки на SF Symbols, прям ВСЕ», как в админке
 * dgurov.com), подобраны по смыслу, как у Apple; прежние поштучные выборы (Telegram, Spark, Remix, Fluent) сняты тем же словом.
 * Исключение — виды транспорта (`cat-*`, `car`): в SF их нет, силуэты свои (`Icons::OWN`), там же пузыри чата и молоток аукциона.
 *
 * Новый значок — новый смысл здесь (а не путь в шаблоне), потом `node scripts/sf-symbols.mjs` (докачает символ и вырежет маски в
 * `resources/icons/sf-symbols.json`) и `php artisan icons:build` (пути в `IconGlyphs`, значки для CSS в `resources/css/base/icons.css`,
 * словарь для JS в `resources/js/lib/icon-map.js`). Что значок идёт мимо двери, ловит `scripts/icons-lint.php` (его зовёт `deploy.sh`).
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
    /** Искры у поля, что можно заполнить само (VIN, «Текст про ТС») */
    case Sparkles = 'sparkles';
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
    /** Написать в чат (кнопка «Чат» у машины и сделки) — тот же символ, что «Чат» */
    case Write = 'write';
    /** Чат — везде одним рисунком (20.12.2026, владелец: «разные иконки чата в разных местах, надо одинаковую»): два круглых пузыря,
     *  как вкладка «Чаты» Telegram (`Icons::OWN` `tg-chats`, в SF такого нет), тот же у вкладки `tab-chats` */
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
    /** Сведения, подсказка: залитый кружок с «i» (метка плашки-сообщения) */
    case Info = 'info';
    /** Задачи на сегодня: список с галками (счётчик задач в шапке CRM, 15.12.2026) */
    case Tasks = 'tasks';
    /** Доступ закрыт (заморозка) */
    case Lock = 'lock';
    /** Состояние */
    case State = 'state';
    /** Метка, задачи */
    case Label = 'label';
    /** Заморозка доступа (снежинка) */
    case Freeze = 'freeze';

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

    /**
     * Рисунок: имя символа SF Symbols (20.12.2026, владелец: «все значки на SF Symbols»; подобраны по смыслу, как у Apple в iOS), свой
     * вес символа — `имя:medium|semibold|bold`; составной — `a+b@dx` (второй символ сдвинут на dx в сетке 32). Виды транспорта — свои
     * силуэты из `Icons::OWN` (в SF их нет, решение владельца).
     */
    public function glyph(): string
    {
        return match ($this) {
            // переходы
            self::Next => 'chevron.right',
            self::Back => 'chevron.left',
            self::Unfold => 'chevron.down',
            self::Up => 'chevron.up',
            self::Down => 'chevron.down',
            // «Скачать» — простой стрелкой: в квадратике её путали с «Поделиться» (27.12.2026, владелец).
            self::Pull, self::Desc, self::Download => 'arrow.down',
            self::More => 'ellipsis',
            self::OpenIn => 'arrow.up.forward.app',
            self::Out, self::Release => 'arrow.up.right',
            self::Fullscreen => 'arrow.up.left.and.arrow.down.right',
            self::Drag => 'line.3.horizontal',
            self::Sort => 'arrow.up.arrow.down',
            self::Asc, self::SendUp => 'arrow.up',
            // действия
            self::Add => 'plus',
            self::Close, self::Remove => 'xmark',
            self::Cancel => 'xmark.circle',
            self::Delete => 'trash',
            self::Undo => 'arrow.uturn.backward',
            self::Edit, self::Compose => 'square.and.pencil',
            self::Done, self::Selected, self::TickSent => 'checkmark',
            self::TickRead => 'checkmark+checkmark@6',
            self::DoneCircle => 'checkmark.circle',
            self::ReadAll => 'envelope.open',
            self::Verify => 'checkmark.seal',
            self::Copy => 'document.on.document',
            self::Share => 'square.and.arrow.up',
            self::HomeScreen => 'plus.app',
            self::Print => 'printer',
            self::Attach => 'paperclip',
            self::Retry => 'arrow.clockwise',
            self::Rotate => 'rotate.right',
            self::Search, self::Inspect => 'magnifyingglass',
            self::Zoom => 'plus.magnifyingglass',
            self::Filter => 'line.3.horizontal.decrease',
            self::Recognize, self::Sparkles => 'sparkles',
            self::Fresh => 'sparkle',
            self::Favorite => 'bookmark',
            self::Show => 'eye',
            self::Hide => 'eye.slash',
            self::Link => 'link',
            self::Relations => 'point.3.filled.connected.trianglepath.dotted',
            self::Qr => 'qrcode',
            self::Archive => 'archivebox',
            self::Unarchive => 'tray.and.arrow.up',
            self::Parcel => 'shippingbox',
            self::Camera => 'camera',
            self::CameraOff => 'video.slash',
            self::CameraSwitch => 'arrow.trianglehead.2.clockwise.rotate.90.camera',
            self::Flashlight => 'flashlight.on.fill',
            self::Scan => 'viewfinder',
            self::MainPhoto => 'star',
            // общение
            self::Write, self::Chat, self::TabChats => 'tg-chats',
            self::Mail => 'envelope',
            self::Send, self::Telegram => 'paperplane.fill',
            self::TickWait => 'clock',
            self::Reply => 'arrowshape.turn.up.left',
            self::Forward => 'arrowshape.turn.up.right',
            self::Phone => 'phone',
            self::Mobile => 'iphone',
            self::Notifications => 'bell',
            self::Bot => 'cpu',
            // люди
            self::Person => 'person',
            self::People => 'person.2',
            self::Company => 'building.2',
            self::SoleTrader => 'storefront',
            self::LoginAs => 'person.badge.key',
            self::Logout => 'rectangle.portrait.and.arrow.right',
            self::Password => 'key',
            self::Passkey => 'faceid',
            // деньги
            self::Deal => 'briefcase',
            self::Wallet => 'wallet.bifold',
            self::Bank => 'building.columns',
            self::Card, self::Sberpay => 'creditcard',
            self::Sbp => 'bolt',
            self::Cash => 'banknote',
            self::Expenses => 'receipt',
            self::Offset => 'arrow.left.arrow.right',
            self::Fee => 'rublesign.circle',
            self::Price => 'tag',
            self::PriceDrop => 'chart.line.downtrend.xyaxis',
            self::Purchase => 'cart',
            self::Sale => 'bag',
            self::Auction => 'gavel',
            self::Interest, self::Approve => 'hand.thumbsup',
            self::Like => 'hand.thumbsup.fill',
            self::Brand, self::Reward, self::Bids => 'medal',
            self::Gallery => 'photo.on.rectangle',
            // машина
            self::Car => 'car-profile',
            self::CatCar => 'car-profile-fill',
            self::CatVan => 'van-fill',
            self::CatTruck => 'truck-fill',
            self::CatLong => 'truck-trailer-fill',
            self::CatTrailer => 'trailer',
            self::CatSpecial => 'bulldozer-fill',
            self::CatMoto => 'motorcycle-fill',
            self::CatUnknown => 'question-mark-bold',
            self::Logistics => 'truck.box',
            self::Park => 'parkingsign.square',
            self::Garage => 'door.garage.closed',
            self::Route => 'point.topleft.down.to.point.bottomright.curvepath',
            self::Place => 'mappin.and.ellipse:medium',
            self::Vin => 'barcode',
            self::Mileage => 'gauge.with.dots.needle.33percent',
            self::Document => 'text.document',
            self::Photo => 'photo',
            self::Intake => 'arrow.down.left',
            // время и состояние
            self::Date => 'calendar',
            self::DateAdded => 'calendar.badge.plus',
            self::Wait => 'clock',
            self::Deadline => 'timer',
            self::Duration => 'hourglass',
            self::Urgent => 'flame',
            self::Alert => 'exclamationmark.triangle',
            self::Blocked => 'nosign',
            self::Attention => 'exclamationmark.circle.fill',
            self::Recommended => 'checkmark.circle.fill',
            self::Info => 'info.circle.fill',
            self::Tasks => 'checklist',
            self::Lock => 'lock',
            self::State => 'square.stack.3d.up',
            self::Label => 'flag',
            self::Freeze => 'snowflake',
            // вид
            self::ViewList => 'list.bullet',
            self::ViewGrid => 'square.grid.2x2',
            self::ViewShelves => 'rectangle.grid.1x2',
            self::ViewBatches => 'rectangle.stack',
            self::ViewTable => 'tablecells',
            self::ViewWide => 'arrow.left.and.right',
            self::ThemeLight => 'sun.max',
            self::ThemeDark => 'moon',
            self::Sound => 'speaker.wave.2',
            self::Settings => 'gearshape',
            self::Help => 'questionmark.circle',
            // таб-бар — залитые, как в iOS; масштаб подогнан по глазу к ровному ряду (20.12.2026, владелец: «как будто разные по
            // размеру»): широкий тяжёлый конверт мельче, квадрат «Задач» мельче, колокол на ступень крупнее
            self::TabOffers => 'rectangle.stack.fill',
            self::TabMail => 'envelope.fill*1.06',
            self::TabMoney => 'wallet.bifold.fill',
            self::TabTasks => 'checkmark.square.fill*0.95',
            self::TabNotifications => 'bell.fill*0.97',
            self::TabProfile => 'person.crop.circle.fill',
        };
    }

    /** Вес по умолчанию: regular — контур, fill — залитый символ, bold — полужирный (обводкой). */
    public function weight(): string
    {
        return match ($this) {
            self::Attention, self::Recommended, self::Info, self::Like, self::Send, self::Telegram, self::Flashlight => 'fill',
            self::CatCar, self::CatVan, self::CatTruck, self::CatLong, self::CatTrailer, self::CatSpecial, self::CatMoto => 'fill',
            self::TabOffers, self::TabMail, self::TabChats, self::TabMoney, self::TabTasks, self::TabNotifications, self::TabProfile => 'fill',
            self::Out, self::Pull, self::Tasks, self::SendUp, self::Intake, self::Release, self::CatUnknown => 'bold',
            default => 'regular',
        };
    }

    /** Веса сверх своего: залитый по `fill` (выбранное, срочное), полужирный по `bold`. Нет здесь — вес у значка не действует. */
    public function weights(): array
    {
        return [$this->weight(), ...match ($this) {
            self::Urgent, self::Mail, self::Favorite, self::Place, self::MainPhoto, self::Wait, self::Photo => ['fill'],
            self::Done, self::Selected, self::Close, self::Remove, self::Next, self::Unfold, self::Desc => ['bold'],
            default => [],
        }];
    }
}
