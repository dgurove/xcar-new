<?php

return [
    // Хосты. CRM, стоянка и логистика — поддомены того же приложения; сайт — хост app.url (гараж — его раздел /garage).
    'crm_host' => env('CRM_HOST', 'crm.localhost'),
    'park_host' => env('PARK_HOST', 'park.localhost'),
    'logistics_host' => env('LOGISTICS_HOST', 'logistics.localhost'),
    // B2B (07.11.2026, до 01.12.2026 — partner.xcar.ru) — поставщики: сотрудники страховых заводят черновики и вписывают цены.
    'partner_host' => env('PARTNER_HOST', 'partner.localhost'),
    // Прежние имена B2B у хоста сайта (`partner.` → b2b.xcar.ru, 01.12.2026) — 301 тем же путём (`RedirectLegacyPaths`): ссылки
    // в ушедших письмах (`Mail\Signoff`) и закладки. В `SITE_ADDRESSES` прода остаются ради сертификата.
    'partner_aliases' => array_filter(explode(',', (string) env('PARTNER_ALIASES', 'partner'))),
    // XCAR Chat (20.11.2026) — чаты сайта и CRM отдельным приложением: сотрудникам — чаты площадки, менеджерам — свои.
    'chat_host' => env('CHAT_HOST', 'chat.localhost'),
    // XCAR Mail (20.11.2026) — почта CRM отдельным приложением: админам и модераторам с галкой «Почта».
    'mail_host' => env('MAIL_APP_HOST', 'mail.localhost'),
    // XCAR Pay (22.11.2026) — «Оплаты» отдельным приложением: сотрудникам — оплаты менеджеров, менеджерам — свои.
    'pay_host' => env('PAY_HOST', 'pay.localhost'),
    // XCAR Tasks (29.11.2026) — уведомления отдельным приложением (потом — список задач): сотрудникам и менеджерам.
    'tasks_host' => env('TASKS_HOST', 'tasks.localhost'),
    // Короткие имена логистики (`log.`, `l.`, `go.` у хоста сайта) — 301 на неё (`RedirectLegacyPaths`); в `SITE_ADDRESSES`
    // прода они есть только ради сертификата.
    'logistics_aliases' => array_filter(explode(',', (string) env('LOGISTICS_ALIASES', 'log,l,go'))),
    // LibreOffice без интерфейса (`Support\Soffice`): договор в Word и исправленный Word в PDF. В образе — `soffice`.
    'soffice' => env('SOFFICE_BIN', 'soffice'),

    // ООО «ПРАЙМ» (`Seller::Prime`): счета сделок и гаража, страница «О компании» — по карточке предприятия.
    'company' => [
        'name' => 'ООО «ПРАЙМ»', 'full_name' => 'Общество с ограниченной ответственностью «ПРАЙМ»',
        'inn' => '5007110932', 'kpp' => '500701001', 'ogrn' => '1205000074949',
        'address' => 'Московская область, г. Дмитров, мкр. Владимира Махалина, д. 20, офис 228',
        'phone' => '+7 495 669-11-11',
        // Почта на публичных страницах (/company, /terms, /privacy, /consent) — 13.11.2026 вместо 6691111@mail.ru: личный ящик
        // Андрея Кузнецова индексировали поисковики, и дилеры писали туда «можно зарегистрироваться?».
        'email' => 'hello@xcar.ru',
        'bank' => 'ПАО Сбербанк', 'bik' => '044525225', 'account' => '40702810340000004750', 'corr_account' => '30101810400000000225',
        'director' => 'Кузнецов А. В.', 'director_full' => 'Кузнецов Андрей Викторович',
        // ДКП (19.10.2026): «в лице …» готовым родительным падежом и префикс номера договора «ПР-15/2026».
        'signed_by' => 'Генерального директора Кузнецова Андрея Викторовича',
        // УСН «доходы минус расходы» с НДС 5 % (ст. 164 п. 8 НК): одна ставка на все продажи ПРАЙМ — сделки и гараж.
        // Межценовой разницы при 5 % нет: НДС внутри всей суммы счёта (по умолчанию — «в сумме», сверху — галкой у контрагента).
        'vat_rate' => (int) env('XCAR_VAT_RATE', 5),
    ],

    // ИП Кузнецов (`Seller::Park`): счета, акты хранения, акты приёма и выдачи, договоры парковки.
    // Ключи те же, что у ПРАЙМ; ogrn — ОГРНИП. Реквизиты — из прежних счетов и актов страховым (архив «СТОЯНКА», 05.11.2026);
    // живут в строке `billing_parties` с seller = park («Реквизиты»), конфиг — только для первой строки.
    'park_company' => [
        'name' => 'ИП Кузнецов Андрей Викторович', 'full_name' => 'Индивидуальный предприниматель Кузнецов Андрей Викторович',
        'inn' => '770501722811', 'ogrn' => '319774600285121', 'address' => '109240, г. Москва, Котельническая наб., д. 1/15, корп. Б, кв. 144',
        'phone' => '+7 (495) 111-71-11', 'email' => '6691111@mail.ru',
        'bank' => 'ПАО Сбербанк', 'bik' => '044525225', 'account' => '40802810838000143175', 'corr_account' => '30101810400000000225',
        'director' => 'Кузнецов А. В.', 'director_full' => 'Кузнецов Андрей Викторович',
        // Без НДС (владелец 05.11.2026: как в прежних счетах — «НДС не облагается»; решение 30.09.2026 о 5 % снято).
        'vat_rate' => (int) env('XCAR_PARK_VAT_RATE', 0),
    ],

    // ООО «Р.О.С.» (`Seller::Ros`, 10.10.2026): только сделки АльфаСтрахования с НДС — покупатель платит ему, оно
    // переводит Альфе. Реквизиты — из шаблона ДКП владельца (19.10.2026); живут в строке `billing_parties` с seller = ros
    // («Реквизиты»), конфиг — только для первой строки и пустых полей.
    'ros_company' => [
        'name' => env('ROS_NAME', 'ООО «Р.О.С.»'), 'full_name' => env('ROS_FULL_NAME', 'Общество с ограниченной ответственностью «Р.О.С.»'),
        'short' => 'Р.О.С.',
        'inn' => env('ROS_INN', '9704056013'), 'kpp' => env('ROS_KPP', '770401001'), 'ogrn' => env('ROS_OGRN', '1217700139568'),
        'address' => env('ROS_ADDRESS', '121099, г. Москва, вн. тер. г. муниципальный округ Арбат, ул. Новый Арбат, д. 27, помещ. 7Б/П'),
        'phone' => env('ROS_PHONE'), 'email' => env('ROS_EMAIL'),
        'bank' => env('ROS_BANK', 'АО «АЛЬФА-БАНК»'), 'bik' => env('ROS_BIK', '044525593'), 'account' => env('ROS_ACCOUNT', '40702810701810001836'), 'corr_account' => env('ROS_CORR_ACCOUNT', '30101810200000000593'),
        'director' => env('ROS_DIRECTOR', 'Кузнецова Е. А.'), 'director_full' => env('ROS_DIRECTOR_FULL', 'Кузнецова Екатерина Андреевна'),
        'signed_by' => 'Генерального директора Кузнецовой Екатерины Андреевны',
        // Альфа продаёт с НДС — и Р.О.С. перепродаёт с НДС: 22 % (владелец 11.10.2026).
        'vat_rate' => (int) env('ROS_VAT_RATE', 22),
    ],

    // Стоянка: после скольких дней хранения без движения ТС попадает в «стоят долго».
    'system_account' => env('XCAR_SYSTEM_ACCOUNT', 'deal'), // slug ящика для «Забыл пароль»
    // Номера «К запросу» письмом (06.11.2026, Андрей: «2 раза в день список номеров убытка по Т-Страхованию»): вендоры,
    // кому (id пользователя — почта из профиля) и когда по Москве. Письмо помечает номера отправленными, как кнопка.
    // Номера «К запросу» Т-Страхованию письмом «Согласование реализации» с ящика CRM (14.11.2026, владелец; было — Андрею на
    // пересылку): подпись — имя `user`, скрытая копия — ему.
    'claim_digest' => ['vendors' => [1], 'user' => 4, 'at' => ['09:00', '18:00'], 'account' => 'deal@xcar.ru',
        'to' => ['yu.sedova@tinsurance.ru', 'e.martynov@tinsurance.ru', 'm.lukasheva@tbank.ru'], 'bcc' => ['6691111@mail.ru'],
        'subject' => 'Согласование реализации'],
    'park_docs_days' => 3,           // бумаги вендору не отправлены столько дней после приёма — дело дня
    // «✨ Распознать»: скрипт deploy/bin/ocr (в образе — /usr/local/bin/ocr), локально — путь к обёртке над venv.
    'ocr' => env('XCAR_OCR', 'ocr'),
    // Чужой водяной знак с фото предложения (Мигторг): deploy/bin/unmark, реестр знаков — resources/watermarks.
    'unmark' => env('XCAR_UNMARK', 'unmark'),

    // Хаб живых обновлений (Mercure внутри Caddy). Пусто — публикация молча пропускается.
    'mercure' => [
        'hub' => env('MERCURE_HUB_URL'),
        'publisher_key' => env('MERCURE_PUBLISHER_KEY'),
        'subscriber_key' => env('MERCURE_SUBSCRIBER_KEY'),
    ],

    // Ключи Web Push (VAPID): php artisan push:keys.
    'vapid' => [
        'subject' => env('VAPID_SUBJECT', 'mailto:proverka@xcar.ru'),
        'public' => env('VAPID_PUBLIC_KEY'),
        'private' => env('VAPID_PRIVATE_KEY'),
    ],

    // Бот xcar: владельцу и привязанным админам — сообщения с кнопками решения, менеджерам — сделки и вход.
    // chat_id владельца бот подсказывает сам — напишите ему; имя бота без настройки берётся у Telegram (getMe).
    'telegram' => [
        'token' => env('TELEGRAM_BOT_TOKEN'),
        'owner_chat_id' => env('TELEGRAM_OWNER_CHAT_ID'),
        'username' => env('TELEGRAM_BOT_USERNAME'),
        // Пути до api.telegram.org через запятую, по порядку (`Bot::routes`, `Support\Routes`): на проде
        // `zurich:9443,zurich:9445,direct` — туннель Цюриха, туннель прода, напрямую; не соединилось — следующий. Пусто — напрямую.
        'via' => env('TELEGRAM_VIA'),
        // Кнопки уведомлений на сайт — входом через Telegram (`login_url`, 21.10.2026); включать после /setdomain xcar.ru
        // у основного бота в BotFather: без него Telegram отклоняет всё сообщение с кнопкой.
        'login' => (bool) env('TELEGRAM_LOGIN', false),
        // Бот предложений менеджерам (@xcar_offers_bot, 03.10.2026): свой токен, постоянный сервис `offers-bot`.
        // lanes — сколько чатов разбираются параллельно (пачка карточек); login — кнопки «Открыть в XCAR» входом через Telegram
        // (включать после /setdomain xcar.ru в BotFather: без него Telegram отклоняет всё сообщение с кнопкой).
        'offers' => [
            'token' => env('TELEGRAM_OFFERS_BOT_TOKEN'),
            'username' => env('TELEGRAM_OFFERS_BOT_USERNAME'),
            'lanes' => (int) env('TELEGRAM_OFFERS_LANES', 3),
            'login' => (bool) env('TELEGRAM_OFFERS_LOGIN', false),
        ],
    ],

    // WhatsApp с номера владельца (03.11.2026, `App\WhatsApp\Sender`): открытое всем — в группу, не всем и просьбы оценить —
    // в личные. Шлёт служба в Цюрихе (`zurich/whatsapp`), до неё — туннель (`zurich:9444`). via пусто — WhatsApp нет; since
    // пусто — сами не уходят (только `whatsapp:test`) и менеджерам подключить не предлагается, задать — с какого момента слать.
    // daily — потолок в сутки на всё вместе. number — номер владельца: на него пишут код привязки (`LinkCode`). managers —
    // предлагать ли менеджерам подключить WhatsApp (03.11.2026: пока рассылка идёт в «XCAR admin», ссылку-приглашение в неё
    // менеджерам не показываем; включить, когда будет группа «XCAR | Предложения»).
    'whatsapp' => [
        // Пути до службы через запятую (`Gateway::routes`): на проде `http://zurich:9444,http://zurich:9446` — туннель
        // Цюриха и туннель прода.
        'via' => env('WHATSAPP_VIA'),
        'token' => env('WHATSAPP_TOKEN'),
        'since' => env('WHATSAPP_SINCE'),
        'managers' => (bool) env('WHATSAPP_MANAGERS', false),
        'daily' => (int) env('WHATSAPP_DAILY', 100),
        'number' => env('WHATSAPP_NUMBER', '79126617100'),
    ],

    // Доступ менеджеров (07.10.2026, владелец: «менеджерам видны закупочные цены, это очень опасно»): одно устройство,
    // вход только через Telegram, окно в `minutes` минут, потом экран замерзает до кода или кнопки в боте. Admin-роль и
    // «Войти как» не касается. `LOCK_MANAGERS=false` — выключить разом, не выкладывая код.
    'lock' => [
        'enabled' => (bool) env('LOCK_MANAGERS', true),
        'minutes' => (int) env('LOCK_MINUTES', 15),
    ],

    // Оплата по ссылке — ЮKassa, подключённая в СберБизнесе. С 04.12.2026 «Чеки от ЮKassa» не пробиваются (у магазина фискализация
    // выключена), чек по её оплатам — касса Эвотор (`Fiscalize`); `receipt` включает прежний чек ЮKassa (`YooKassa::receipt`).
    'yookassa' => [
        'url' => env('YOOKASSA_URL', 'https://api.yookassa.ru/v3'),
        'shop_id' => env('YOOKASSA_SHOP_ID'),
        'secret' => env('YOOKASSA_SECRET_KEY'),
        'receipt' => (bool) env('YOOKASSA_RECEIPT', false),
        // ИНН НКО «ЮМани»: её перечисления на расчётный счёт — уже учтённые оплаты по ссылкам, выписка их не привязывает.
        'payout_inn' => env('YOOKASSA_PAYOUT_INN', '7750005725'),
        // Сколько можно заплатить одной ссылкой: СБП и SberPay — 700 000 ₽ за платёж (карта — 350 000).
        'max_amount' => (int) env('YOOKASSA_MAX_AMOUNT', 700000),
        // Надбавка к оплате картой, % (01.12.2026, владелец: «ЮKassa вторым вариантом, сумма больше на 3,4 % — на уплату комиссии»;
        // с 11.12.2026 — 3,5 %, владелец):
        // в счёт ложится сумма без неё, сама она — `surcharge` попытки и второй позицией чека. СБП по наклейке — без надбавки.
        // Включается вместе с СБП по наклейке (`SBP_LINK`): без дешёвой СБП рядом карта остаётся без надбавки.
        'surcharge' => (float) env('YOOKASSA_SURCHARGE', env('SBP_LINK', false) ? 3.5 : 0),
    ],

    // Sber API (СберБизнес): выписка по расчётному счёту — оплаты по счетам отмечаются сами.
    // Вход — OAuth через СберБизнес ID под директором, запросы — с сертификатом клиента (mTLS).
    'sber' => [
        'auth_url' => env('SBER_AUTH_URL', 'https://sbi.sberbank.ru:9443/ic/sso/api/v2/oauth/authorize'),
        'api_url' => env('SBER_API_URL', 'https://fintech.sberbank.ru:9443'), // песочница — https://fintech-test.sberbank.ru:9443
        'client_id' => env('SBER_CLIENT_ID'),
        'client_secret' => env('SBER_CLIENT_SECRET'), // живёт 40 дней; `bank:secret` меняет на бессрочный и хранит в базе
        'scope' => env('SBER_SCOPE', 'openid GET_STATEMENT_ACCOUNT'),
        'cert' => env('SBER_CERT'),                  // p12 или pem клиента
        'cert_password' => env('SBER_CERT_PASSWORD'),
        'ca' => env('SBER_CA'),                      // корневой «Russian Trusted Root CA»; пусто — системный набор
    ],

    // «Плати QR» Сбера (QR.API v3, 01.12.2026): СБП напрямую на счёт ПРАЙМа под каждый счёт — дешевле СБП через ЮKassa
    // (`Acquiring\SberQr`). Не выписка СберБизнеса: свои MemberID, ClientID и сертификат приложения api.developer.sber.ru.
    // tid — ID СБП торговой точки (на наклейке QR). Чек бьёт касса Эвотор (`evotor`).
    'sber_qr' => [
        'url' => env('SBER_QR_URL', 'https://mc.api.sberbank.ru:443/prod'),
        'client_id' => env('SBER_QR_CLIENT_ID'),
        'client_secret' => env('SBER_QR_CLIENT_SECRET'),
        'member_id' => env('SBER_QR_MEMBER_ID'),
        'tid' => env('SBER_QR_TID'),
        'sbp_member_id' => env('SBER_QR_SBP_MEMBER_ID', '100000000111'), // Сбер в СБП
        'cert' => env('SBER_QR_CERT'),                // p12 или pem приложения
        'cert_password' => env('SBER_QR_CERT_PASSWORD'),
        'ca' => env('SBER_QR_CA', env('SBER_CA')),
        'ttl' => (int) env('SBER_QR_TTL', 20),        // минут живёт QR до нового «Оплатить»
        // Комиссия Сбера, %: в статусе заказа её нет, а сверка перечислений (`ReconcilePayout`) ищет сумму «дошло». 0 — платит целиком.
        'fee' => (float) env('SBER_QR_FEE', 0),
        // ИНН Сбера: его зачисления по операциям СБП — уже учтённые оплаты по ссылкам (`MatchTransaction::isPayout`).
        'payout_inn' => env('SBER_QR_PAYOUT_INN', '7707083893'),
    ],

    // СБП по QR-наклейке ПРАЙМа (01.12.2026, владелец: «ЮKassa — слишком дохрена», «Плати QR» Сбер не подключил): плательщика
    // с `/pay` ведём по статической ссылке НСПК, сумма — параметром `sum` (подставляют ли её банки — `prefill`). Оплату находит
    // выписка Sber API: строка с признаком `match` и той же суммой, что у ровно одной ждущей попытки (`Acquiring\SbpLink`).
    // Шлюз интернет-эквайринга Сбера (`Billing\Acquiring\SberEcom`): СБП динамическим QR (02.12.2026), карта любого банка и
    // SberPay (05.12.2026, вместо ЮKassa). Спит, пока нет логина и пароля шлюза; включён — способы из `ways` на `/pay` идут через него.
    // Тестовый контур: SBER_ECOM_URL=https://ecomtest.sberbank.ru/ecomm/gw/partner/api/v1, SBER_ECOM_SDK=SANDBOX.
    'sber_ecom' => [
        'url' => env('SBER_ECOM_URL', 'https://epay.sberbank.ru/ecomm/gw/partner/api/v1'),
        'login' => env('SBER_ECOM_LOGIN'),
        'password' => env('SBER_ECOM_PASSWORD'),
        'ca' => env('SBER_ECOM_CA', resource_path('certs/russian-trusted-ca.pem')), // epay.sberbank.ru — на корне Минцифры
        'ttl' => (int) env('SBER_ECOM_TTL', 20),       // минут живёт QR и страница карты до нового «Оплатить»
        // Какие способы `/pay` ведёт шлюз (`SberEcom::offers`): `sbp`, `card`, `sberpay` — включать по одному, откат без выкладки.
        'ways' => array_values(array_filter(array_map('trim', explode(',', (string) env('SBER_ECOM_WAYS', 'sbp,card,sberpay'))))),
        // Надбавка к карте и SberPay, % (05.12.2026, владелец: «карта и SberPay +2,9 %» — покрывает 2,81 %), СБП — без неё.
        'surcharge' => (float) env('SBER_ECOM_SURCHARGE', 2.9),
        // SberPay SDK на `/pay`: `PRODUCTION` или `SANDBOX` (тестовый контур).
        'sdk' => env('SBER_ECOM_SDK', 'PRODUCTION'),
        // Комиссия Сбера, %: если шлюз не отдаст `feeAmount`, «дошло» для сверки перечислений (`ReconcilePayout`) — по ней.
        // СБП — 0,7 %, карта и SberPay — 2,81 % (с НДС).
        'fee' => (float) env('SBER_ECOM_FEE', 0.7),
        'fee_card' => (float) env('SBER_ECOM_FEE_CARD', 2.81),
        // Номер мерчанта шлюза в назначении зачисления Сбера; пусто — зачисление эквайринга Сбера не от наклейки.
        'merchant' => env('SBER_ECOM_MERCHANT'),
    ],

    'sbp_link' => [
        'enabled' => (bool) env('SBP_LINK', false),
        'url' => env('SBP_LINK_URL', 'https://qr.nspk.ru/BS2A0013NALKU1LG8MU92EE38B8OLIP5'), // ID СБП 47010878
        'bank' => env('SBP_LINK_BANK', '100000000111'),   // Сбер в СБП: банк получателя для `bank=`
        'prefill' => (bool) env('SBP_LINK_PREFILL', true),
        'days' => 3,                                        // сколько ждём оплату по попытке
        // Строка выписки — оплата по наклейке (01.12.2026, первая оплата 10 ₽ пришла через минуту отдельной строкой): от Сбера
        // «Зачисление средств по операциям эквайринга. Мерчант №781005372050. Комиссия 0.07» — за вычетом комиссии 0,7 %.
        // Номеров два: …050 — СБП, …051 — та же наклейка, оплаченная из СберБанк Онлайн (SberPay, комиссия 0,3 % + НДС; 03.12.2026
        // Мирошников оплатил подбор 105 238 ₽, строка восемь дней лежала «без счёта»). Через запятую.
        'merchant' => env('SBP_LINK_MERCHANT', '781005372050,781005372051'),
    ],

    // Реестр платежей и возвратов по ссылкам за вчера бухгалтеру (02.12.2026, бухгалтер: «как ЮKassa, каждый день»):
    // `billing:registry` в 07:00 с ящика CRM, xlsx вложением (`Billing\Registry`). Пустой день — без письма.
    'registry' => [
        'enabled' => (bool) env('REGISTRY', false),
        'account' => env('REGISTRY_ACCOUNT', 'deal@xcar.ru'),
        'to' => env('REGISTRY_TO', '6691111@mail.ru,info@regfile.ru'),
    ],

    // Бухгалтер (Паун Александр, 04.12.2026): документ месяца парковки после сверки уходит ему на УПД (счёт-фактура, счёт и
    // акт), его УПД — страховой. «Отправить → Бухгалтеру» в «Счетах и актах» (`MailController::compose` `accountant=1`).
    'accountant' => env('ACCOUNTANT_TO', 'info@regfile.ru'),

    // Цифровая касса Эвотор (01.12.2026, оплачена на год): чеки 54-ФЗ по оплатам через Сбер — он их не бьёт (`Receipts\Evotor`).
    // Логин, пароль и группа касс — из настроек интеграции в личном кабинете Эвотора; sno — система налогообложения ПРАЙМа
    // (osn | usn_income | usn_income_outcome), без неё касса не подключена.
    'evotor' => [
        'url' => env('EVOTOR_URL', 'https://fiscalization.evotor.ru/possystem/v5'), // тест — https://fiscalizationtest.evotor.ru/possystem/v5
        'login' => env('EVOTOR_LOGIN'),
        'password' => env('EVOTOR_PASSWORD'),
        'group' => env('EVOTOR_GROUP'),
        'sno' => env('EVOTOR_SNO'),
        'email' => env('EVOTOR_EMAIL'),               // почта отправителя чека; пусто — почта ПРАЙМа
        'payment_address' => env('EVOTOR_PAYMENT_ADDRESS', 'xcar.ru'),
    ],

    // Выписка СберБизнеса: уведомление «Поступление без счёта» и дайджест владельцу. Выключены, пока связь не настроена.
    'bank' => [
        'notify' => (bool) env('BANK_NOTIFY', false),
        // Кому мы платим за машину поставщика (14.11.2026, `StampDealMoney`): ИНН получателя → «Оплачено» сделки. Сверх ИНН
        // самих вендоров (`vendors.party`): у Совкомбанка его в карточке нет, Альфе платим через Р.О.С.
        'supplier_inns' => ['7812016906' => 'Совкомбанк Страхование', '9704056013' => 'Р.О.С.'],
    ],

    // Исходящий прокси для carcade.com: адрес прода у них в бане.
    'carcade_proxy' => env('CARCADE_PROXY'),

    // migtorg.com: открытый список лотов и вход за полным набором фото совпавшего (`Offers\Migtorg`).
    'migtorg_email' => env('MIGTORG_EMAIL'),
    'migtorg_password' => env('MIGTORG_PASSWORD'),
    'migtorg_proxy' => env('MIGTORG_PROXY'),

    // Слот публикации — каждый день в 16:00 МСК; приём подтверждений — через 3 дня после выхода, до 17:00
    // (владелец 03.10.2026, `Offers\Slots`). Напоминание перед сроком этапа.
    'slot_hour' => 16,
    'bids_window_days' => 3,
    'bids_close_hour' => 17,
    // Грузовое (`Offer::isHeavy`) в шторке «Отдать на оценку» — этот менеджер отмечен сразу (Роман Корабельников; 02.11.2026,
    // Андрей: отдаёт админ руками, может и не ему).
    'heavy_estimator' => (int) env('XCAR_HEAVY_ESTIMATOR', 17),
    // Черновик вендора с `to_gallery` висит в галерее столько дней, до 23:59 последнего (владелец 08.10.2026).
    'gallery_days' => 3,
    'remind_before_minutes' => 60,
    // Замер связи с телефонов (22.12.2026, `lib/net-probe.js`): какие пути до нас проходят у МегаФона и Ловитела, где режут
    // приветствие TLS. `NET_PROBES` — «имя=адрес» через пробел; пусто — замера нет. Сводка — `deploy/tcp-watch.py --probes`.
    'net_probes' => collect(preg_split('/\s+/', trim((string) env('NET_PROBES', '')), -1, PREG_SPLIT_NO_EMPTY))
        ->mapWithKeys(fn ($pair) => [explode('=', $pair, 2)[0] => explode('=', $pair, 2)[1] ?? ''])
        ->filter(fn ($url, $name) => preg_match('/^[a-z0-9-]{1,20}$/', $name) && str_starts_with($url, 'https://'))
        ->all(),
    // Шторки страницы и окна машины — фоном (`App\Offers\DeferredSheets`, 20.12.2026); false — рисовать сразу, как было.
    'deferred_sheets' => (bool) env('XCAR_DEFERRED_SHEETS', true),
];
