# Спорное: что в правилах расходится с кодом

Собрано 29.12.2026 при разделении `CLAUDE.md` на файлы. Сами правила перенесены дословно, здесь только список мест, которые стоит решить.
Решили пункт: поправь правило на месте и убери строку отсюда.

## Имена, которых в коде уже нет, а правило говорит о них как о живых

Правило при этом может действовать, устарело имя двери. Дата и коммит: когда файл удалён.

- `x-billing.registry-car-row` (214450952 06.11.2026): `stoyanka-dengi.md`
- `x-deal.price-money` (8c73ab3e6 04.12.2026): `dengi-sdelki.md`, `scheta-nds.md`
- `x-deal.wait-row` (38421bf61 16.11.2026): `sdelka-etapy.md`
- `x-deal.work-tabs` (38421bf61 16.11.2026): `sdelka-etapy.md`
- `x-mail.message` (c75db2d5d 17.11.2026): `pochta.md`
- `x-mail.photo-strip` (ceed7f481 23.11.2026): `pochta.md`
- `x-mail.reply-button` (f4c801414 16.12.2026): `pochta.md`, `postavshchik-pisma.md`, `stoyanka-vydacha.md`
- `x-mail.scan-button` (267874117 07.11.2026): `pochta-razbor.md`
- `x-mail.scan-window` (267874117 07.11.2026): `pochta-razbor.md`
- `x-mail.thread-row` (87a16ec7c 02.10.2026): `pochta.md`
- `x-offer.pickup-form` (1ae8f9cf0 17.10.2026): `garazh.md`
- `x-park.doc-differences` (267874117 07.11.2026): `chernoviki.md`, `pochta-razbor.md`, `pochta-zavedenie.md`, `stoyanka-zayavki.md`
- `x-park.photos` (ceed7f481 23.11.2026): `stoyanka-zayavki.md`
- `x-ui.docs-chips` (ceed7f481 23.11.2026): `okna.md`
- `x-ui.peek` (4f442d5d5 04.10.2026): `pochta-razbor.md`
- `x-ui.photos-expand` (416edcb42 23.11.2026): `okna.md`
- `AdvanceOnReply` (4256cf3ae 03.11.2026): `alfa-insayt.md`, `pochta.md`, `postavshchik-pisma.md`, `sdelka-etapy.md`, `soglasie.md`, `sovkombank-carcade.md`
- `InsurerReplyNotice` (4256cf3ae 03.11.2026): `postavshchik-pisma.md`
- `BuyerOffersNotice` (b2b6ee97f 19.11.2026): `lyudi.md`
- `CandidateCard` (c9d84cdbf 23.09.2026): `pochta.md`
- `DealWork` (7e9ccb0d8 17.11.2026): `sdelka-etapy.md`
- `ExtractCandidate` (d041d2179 02.10.2026): `pochta-zavedenie.md`, `pochta.md`
- `FillFromDocs` (267874117 07.11.2026): `chernoviki.md`, `pochta-razbor.md`, `pochta-zavedenie.md`, `stoyanka-zayavki.md`
- `StagesDigest` (6ec55991b 13.12.2026): `dengi-sdelki.md`, `sdelka-etapy.md`, `zadachi.md`
- `HotStagesNotice` (6ec55991b 13.12.2026): `sdelka-etapy.md`
- `ParkSold` (329feee0e 09.10.2026): `stoyanka-delo.md`
- `SelectionController` (21ef44e9d 11.12.2026): `oplaty.md`, `podbor.md`
- `StartSelectionDue` (ba794119e 16.11.2026): `scheta-nds.md`
- `UnreadOffersTest` (6cd59b1b3 21.10.2026): `sayt.md`
- `migtorg_island_controller` (f500fe91e 07.11.2026): `chernoviki.md` (теперь `lots_island_controller`)

## Команды, которых нет

- `mail:reextract`, `mail:relink`, `park:guess-categories`, `park:mirror-offers`, `deals:scrub-reply-notices`: разовые прогоны, в коде их нет
- `park:digest`: сводки нет, имя осталось в тексте

## Текст, который сам говорит, что описывает прежнее

- `pochta-razbor.md`, пункт «С 07.11.2026 окна «✨ Из документов»…»: дальше до конца раздела описано «как было»
- `pochta.md`, «Все делами»: пилюли и правила описаны «как было до 17.11.2026»
- `oplaty.md`, «Кабинет менеджера `/account/money`»: «здесь как было до того», действует экран «Оплат»
- `postavshchik-pisma.md`, «Письмо поставщика в ходе сделки»: после «До того» идёт снятое решение 03.12.2026
- `sdelka-vkladki.md`, «Колонка `deals.state` живёт одну выкладку»: колонка снята 04.12.2026 (миграция `drop_deals_state`), пункт можно убрать
- `stoyanka-vydacha.md`, «Анкеты и QR»: выключено у обеих Альф 21.12.2026, правила оставлены на случай возврата

## Отсылки на названия, которых нет

- `stoyanka-vydacha.md`, «Выданы»: «Закрытие месяца» теперь «Счета и акты» в `stoyanka-dengi.md`
- `pochta-zavedenie.md`, «Стоянка приведена к факту»: «Почта — рабочий список дел» теперь «Все делами» в `pochta.md`

## Даты из будущего

Сегодня 29.12.2026, в правилах стоит 19.01.2027, похоже на описку:

- `sdelka-etapy.md`, «Таймеры этапов»: 19.01.2027
- `uvedomleniya.md`, «Пачкой и без тишины»: 19.01.2027
- `vid-kit.md`, «Приложение, а не сайт»: 19.01.2027
