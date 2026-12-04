# Дубли интерфейса, 05.12.2026

Владелец 05.12.2026: «для одних и тех же иконок и элементов интерфейса уже тысячи одинаковых дубликатов». Это первый шаг:
только перечень, код не правился. Править после выбора владельца, перед выкладкой снимки 375 и 1440.

Ниже по каждой группе: какие виды есть (файл:строка), чем отличаются на экране, что оставить и как свести.
Вопросы владельцу собраны в конце.

## 1. Значок в начале строки

### Что есть

**А. `x-ui.row-icon`**: круг 36 (`size="s"` 32), тона plain, accent, soft, open, urgent, danger, muted.
98 вызовов в 50 файлах, плюс 7 раз классом руками для плиток Telegram и WhatsApp
(`offers-feed/rows.blade.php:17,38,49,83`, `offers-feed/sheet.blade.php:57`, `telegram/row.blade.php:7,41`).
CSS: `app.css:2227-2232`. Комментарий в `ui/row-icon.blade.php:1-3` устарел: пишет «без него 44», в CSS 36 с 03.12.

**Б. `.step-task-icon`**: круг 36 серый, тот же цвет, что `row-icon-plain`, но значок 16 вместо 20.
Умеет аватар, логотип поставщика и точку срочности.
`route/task-row.blade.php:9` (все строки дел в шаге), `deal/freeze.blade.php:20` (классом руками). CSS `app.css:3811-3814`.

**В. `.bill-link-icon`**: квадрат 36 со скруглением 8, серый, значок ссылки. Это та же плитка, что у файла, без букв.
`admin/deals/money-bill.blade.php:14`, `admin/deals/money-pair.blade.php:50`, `ui/share-link.blade.php:25`. CSS `app.css:2304`.

**Г. `.file-icon`**: квадрат 36 с расширением и весом, цвет по типу. Своё место, оставить.

**Д. Голый серый значок без кружка в начале строки**:
- `cabinet/deals/invoice-row.blade.php:6` (счёт значком «file», а не значком файла);
- `cabinet/deals/receipt-card.blade.php:251` (ссылка на оплату);
- `logistics/transports/detail.blade.php:204` (ссылка исполнителю);
- `offer/showing-row.blade.php:32`, `offer/showing-line.blade.php:21` (показ);
- `ui/step-back.blade.php:16` (шаг назад).
В поле ввода (`audience/field.blade.php:30`, `ui/file-field.blade.php:8`) голый значок уместен: это поле, а не строка.

**Е. Самодельные кружки и плитки**:
- лаймовый «+» 32 утилитами, копия `row-icon accent s`: `admin/b2b/show.blade.php:285`, `admin/b2b/index.blade.php:12`, `admin/vendors/index.blade.php:14`;
- серый круг 40 утилитами: `cabinet/showings/form.blade.php:48`;
- `.step-who-icon` круг 32 на фоне `surface-2` (на тон светлее): `route/reprice-step.blade.php:129`, CSS `app.css:3817`;
- `.case-head-icon` круг 36 на `surface-2`: `mail/case-head.blade.php:63`, CSS `app.css:7457`;
- `.island-icon` лаймовый круг 32: `migtorg/island.blade.php`, CSS `app.css:4955`;
- `.letter-photos-icon` плитка 36 на белом: `mail/letter-files.blade.php`, CSS `app.css:7539`;
- `.banner-icon` и `.notice-icon`: два класса слово в слово (`app.css:4995`, `5042`).

**Ж. Файл кружком вместо значка файла** (против правила «файл строкой x-ui.file»):
- зелёный круг «Скан паспорта, PDF»: `deal/buyer.blade.php:165`, `:195`, `deal/invoice-gaps.blade.php:45`;
- рыжий круг «Карточка организации»: `deal/buyer.blade.php:203`.

**З. Размер перебит руками**: `offer/refuse-rows.blade.php:51,62,75,85,93` ставят `size="s"` и тут же `!size-9`,
то есть обычный размер; в `:93` ещё `!text-danger` поверх тона.

**И. Лайм не у действия** (правило: лайм только у «+»):
- `tone="soft"` (бледный лайм): `offer/valuation-sheet.blade.php:20,25,31`, `deal/pickup-ask-sheet.blade.php:8-10`,
  `admin/offers/estimates.blade.php:106`, `park/sale.blade.php:39`;
- `tone="accent"` у состояния, а не действия: `chat/card-body.blade.php:12` (непрочитанный чат), `chat/staff-line.blade.php:15`,
  `cabinet/buyers/show.blade.php:35` (ключ).

### Чем отличаются на экране
Круги 32, 36 и 40; значок внутри 16, 18 или 20; фон `surface-3` или светлее `surface-2`; ссылка то кругом, то плиткой,
то голым значком. Линия между строками списка начинается от текста только у строк с `.row-icon` (`app.css:2400-2401`);
у строк с плиткой файла или ссылки и у `.step-task-icon` она идёт от края.

### Что оставить и как свести
Два вида и одна дверь:
- **круг** `x-ui.row-icon`: раздел, человек, действие «+»;
- **плитка**: файл (`x-ui.file-icon`) и ссылка. Плитку ссылки сделать вариантом того же компонента
  (`x-ui.row-icon name="link" tile`, класс `.row-icon-tile`), `.bill-link-icon` удалить.

Сведение:
- `x-route.task-row` рисует `x-ui.row-icon` (аватар, логотип и точку оставить внутри), `.step-task-icon` удалить;
  `freeze.blade.php:20` на `x-route.task-row static`;
- Е: все самодельные кружки на `x-ui.row-icon`; `.step-who-icon`, `.case-head-icon`, `.island-icon` удалить;
  `.banner-icon` и `.notice-icon` одним классом;
- Д: в строках списка `x-ui.row-icon` (ссылка плиткой); голый значок только в поле ввода и в меню;
- Ж: скан и карточку строкой файла (`x-ui.file` или `x-ui.file-icon` в строке);
- З: убрать `size="s"` и `!size-9`, красный через `tone="danger"`;
- И: `soft` и `accent` у не-действий на `plain` (если владелец согласен, см. вопросы);
- линию списка считать от текста и у строк с плиткой.

## 2. Строка файла и документа

### Что есть

**А. `x-ui.file`** (`.file-row`): плитка файла, имя с приглушённым расширением, подпись строкой под ним, действия справа.
Между значком и именем 8 px, строка плотная (`py-0.5`). 30 вызовов в 26 файлах. Обёртки над ним:
- `x-deal.slip-row` (3 вызова): «⋯» с «Приложить ещё» и «Убрать»;
- `x-route.manager-file` (4): «⋯» с «Не тот файл…»;
- `x-deal.own-file` (2): «⋯» с «Убрать».
Обёртки нормальные (своя логика), но меню «⋯ → Убрать с „Вы уверены?“» написано дважды: `slip-row.blade.php:15-20` и `own-file.blade.php:13-21`.

**Б. `x-deal.doc-row`** (`.row`): та же плитка, но «Название от 16.11» одной строкой (дата серым внутри),
под ним слот подписи, справа всегда «Скачать». Между значком и именем 12 px, строка высотой обычной строки списка.
Расширение не приглушается: показывается название, а не имя файла. 10 вызовов:
`supplier-contract-row:8`, `supplier-rows:22,27`, `supplier-payment-proof:13`, `money-bill:33`, `contract-fill-sheet:17`,
`signed-contract:37`, `contract-doc:35`, `send-task:93,103`.

**В. Копии руками**:
- `billing/pdf-button.blade.php:7-11`: построчная копия `x-deal.doc-row`;
- `deal/dkp-file.blade.php:11-17`: копия `x-ui.file` со своим меню скачивания;
- `logistics/trip/show.blade.php:88-91`: копия `x-ui.file` без подписи;
- `park/money/closing-side.blade.php:35`: своя строка `.doc-file-row` (`app.css:3577-3582`) с маленькой плиткой.

**Г. Документ со стрелкой «›» вместо «Скачать»** (владелец 16.11: у счетов и договоров «Скачать», а не «›»):
- `deal/supplier-payment.blade.php:105-109`: «Счёт поставщика от …» со стрелкой, а в `supplier-rows.blade.php:22`
  тот же счёт через `x-deal.doc-row` со «Скачать»;
- `billing/pay-sheet.blade.php:86-91`: «Счёт …» со стрелкой;
- `admin/deals/money-pair.blade.php:41-46`: «Счёт за ТС» с суммой справа.
Кнопки, которые открывают шторку (`invoice-gaps.blade.php:32`, `receipt-card.blade.php:118`), со стрелкой по делу.

**Д. Маленькая плитка в чипах**: `reply-review-sheet.blade.php:77`, `supplier-invoice-sheet.blade.php:23`. Своё место (выбор из нескольких).

**Е. Плашки вложений как в Gmail и чате**: `mail/letter-files.blade.php:21` (`.letter-doc`), `chat/message.blade.php:51`
и `admin/telegram/message.blade.php:31` (`.msg-file`), `.compose-files` в письме. Это решение по почте, оставить.

### Чем отличаются на экране
`x-ui.file` плотнее: 8 px до имени, дата второй строкой. `x-deal.doc-row` просторнее: 12 px, дата в той же строке
серым. Один и тот же «Счёт поставщика» в двух блоках сделки выглядит по-разному («Скачать» и «›»).

### Что оставить и как свести
Одна строка `x-ui.file`. `x-deal.doc-row` сделать тонкой обёрткой над ней: название и дата в имя, слот в подпись,
`download` как есть. Копии из В заменить вызовом `x-ui.file` (или `x-deal.doc-row`). Строки Г на «Скачать».
Меню «⋯ Убрать» вынести в один кусок для `slip-row` и `own-file`. `.doc-file-row` удалить.
Нужен выбор владельца: дата «от 16.11» в строке имени (как в doc-row) или второй строкой (как в x-ui.file), и отступ 8 или 12.

## 3. Строка ссылки

### Что есть

**А. `x-ui.share-link variant="row"`**: плитка ссылки, название, под ним адрес, справа кружок «Скопировать» и пилюля «Отправить».
`money-bill:19,44`, `deal/person-link:15`, `deal/send-task:47`, `admin/users/index:52`, `users/reach:47`.

**Б. Тот же компонент со слотом `lead`**, где левая часть своя:
- `billing/pay-status.blade.php:39-46`: без значка вообще;
- `billing/pay-status.blade.php:53-63` и `:66` (без кнопок): рыжий или красный круг с QR.
Слот появился для «своей кнопки, что открывает шторку», а на деле даёт ссылке два других вида.

**В. Строки ссылки руками**:
- `admin/deals/money-bill.blade.php:12-16`: «не выставлена» с плиткой и «Выставить» (вид тот же, разметка своя);
- `admin/deals/money-pair.blade.php:48-70`: плитка, нажатие копирует, кнопок нет, сумма справа;
- `billing/link-row.blade.php` + `share-link variant="buttons"` (`deal/money.blade.php:511`): строка как в банке, без значка;
- `cabinet/deals/receipt-card.blade.php:249-253`: голый значок ссылки и «Оплатить»;
- `logistics/transports/detail.blade.php:203-205`: голый значок и «›»;
- `cabinet/buyers/list.blade.php:24`, `cabinet/buyers/show.blade.php:88`: ссылка кругом `x-ui.row-icon`.

**Г. Кнопки «скопировать ссылку» вне строки**:
- `table/group.blade.php:11` (`.table-group-copy`, круг 28, `app.css:2630`) в заголовке группы таблицы;
- `deal/person-link.blade.php:9` пилюля «Ссылка менеджеру».
Это кнопки, не строки; круг 28 своим классом повторяет `btn btn-quiet btn-round !size-8` из `ui/share-link-buttons.blade.php:3`.

### Чем отличаются на экране
Значок ссылки: плитка, круг, рыжий круг с QR, голый значок или ничего. Справа: «Скопировать» + «Отправить»,
«Выставить», «Оплатить», сумма, «›».

### Что оставить и как свести
Одна строка `x-ui.share-link variant="row"` с плиткой. Слот `lead` убрать: `pay-status` передаёт `label` и `sub`
(цвет подписи пропом `tone`). Строки из В, где ссылка ещё не выставлена или уже оплачена, тот же вид без кнопок
(`variant="row"` без `url`, справа слот). `link-row` (банковская строка в «Оплатах») оставить для списков оплат.
`.table-group-copy` на `btn btn-ghost btn-round` того же размера.

## 4. Кнопка «Приложить…»

Механизм один: `x-ui.photo-pdf` (выбор файлов, шторка, один PDF), обёртки `x-deal.slip-attach`, `x-deal.attach-signed`,
`x-deal.payment-proof-sheet` тонкие, их оставить. Разные только виды кнопки:

1. **Строка с лаймовым кругом «+» и словами лаймом** (`.step-check-link`): `route/path.blade.php:418`, `route/contract-checks.blade.php:46`.
   Круг нарисован в CSS картинкой (`app.css:3799`), а не `x-ui.row-icon accent`.
2. **Серая кнопка со скрепкой** (`btn btn-s btn-quiet`): `slip-attach` по умолчанию, `money-bill:55`, `money-pair:90`,
   `path:444`, `path:572`, `path:589`, `claim-acts:28`, `originals:113,115`, `chat/doc-pick:24`, `receipt-card:139,183` (выключенная).
3. **Лаймовая кнопка** (`btn-accent`): `contract-doc:85`, `receipt-card:147,190,217,227` (лаймовая или серая по состоянию),
   `cabinet/deals/attach.blade.php:27`.
4. **Строка «Название ... Приложить» лаймом справа, скрепка на месте «›»** (`.signed-add.sale-row`):
   `signed-contract:22,48-53`, `supplier-payment-proof:7-10`, `supplier-contract-row:14-18`.
   Последняя без `photo-pdf`: обычный выбор файла с автоотправкой, без шторки и без «одним PDF».
5. **Строка «скрепка Приложить»**: `signed-contract.blade.php:54-55`.
6. **Круглая кнопка с подписью** (`.act`): `admin/money/detail.blade.php:49`.
7. **Поле ввода со скрепкой** `x-ui.file-field`: `pay-form:34`, `pay-sheet:97`, `supplier-invoice-sheet:36`, `park/vendors/overview:49`;
   копия этого поля руками: `deal/contract-fill-sheet.blade.php:28-32`.
8. **Свои кнопки**: `billing/card-files.blade.php:43-46` (серая во всю ширину, обычный выбор), `park/report-form.blade.php:77`
   («Файл» рядом с «Из фото»), `cabinet/deals/attach.blade.php:27` («Приложить ещё» текстовой ссылкой `retreat-link`).

Отдельно: «Документ об оплате» у менеджера приходит двумя путями: шторкой оплаты с полем файла (`pay-sheet:97`)
и кнопкой `photo-pdf` (`receipt-card:146`).

### Что оставить и как свести
Предлагаю два вида:
- **документа ещё нет**: строка действия `x-ui.row-icon` «+» лаймом и слова лаймом (вид 1, но через row-icon,
  картинку в CSS удалить). Виды 4, 5, 6 на неё;
- **документ есть, «Приложить ещё»**: пункт «⋯» строки файла, как у `slip-row`. Серая кнопка под строкой (вид 2) уходит.
Лаймовая кнопка (вид 3) остаётся только там, где это главное действие экрана менеджера (шаг, где ждём документ).
Поле `x-ui.file-field` остаётся в формах; `contract-fill-sheet` на него. `supplier-contract-row` и `card-files` на `photo-pdf`.

## 5. Одинаковый CSS под разными классами

По смыслу одно и то же:
- `.step-task-icon` (`3811`) = `.row-icon` + `.row-icon-plain` (`2227-2230`);
- `.step-check-link::before` (`3799`) = `.row-icon-accent` с «+» картинкой; `.step-check-link--doc::before` (`3803`) = серый круг
  со значком файла картинкой (второй экземпляр значков мимо спрайта);
- `.bill-link-icon` (`2304`) = `.file-icon` (`3557`) без текста; `.letter-photos-icon` (`7539`) та же плитка на белом;
- `.step-who-icon` (`3817`), `.case-head-icon` (`7457`): круг на `surface-2` вместо `surface-3`;
- `.island-icon` (`4955`) = `.row-icon-accent` 32;
- `.photo-pdf-ext` и `--word` (`4111-4112`): цвета `.file-icon-pdf` и `.file-icon-doc`, синий Word вписан руками `#2b6cd8` мимо токена `--word`;
- `.doc-file-row` (`3577-3580`) рядом с `.file-row` (`3532`).

Слово в слово:
- `.banner-icon` (`4995`) и `.notice-icon` (`5042`);
- спрятанный input на всю плитку пять раз: `.choice input` (`850`), `.card-check input` (`1112`), `.slot-pick input` (`4862`),
  `.time-chip input` (`4883`), `.haptic` (`7102`);
- `.row-alert-menu` (`1384`) и `.car-links-menu` (`1387`); `.row-alert` (`1378`) и `.car-links` (`1370`);
- `.docs-edge` (`5646`) и `.doc-pane-edge` (`4289`);
- полоса загрузки: `.report-shot.is-uploading::after` (`4145`) и `.report-file.is-uploading::after` (`4152`);
- `.cell-title > .title-plate` трижды (`2696`, `2725`, `2940`), `.cell-sub--wrap` дважды (`2740`, `2937`).

Как свести: смысловые дубли уходят вместе с группами 1-4; дубли слово в слово склеить перечнем селекторов в одном правиле
(вид не меняется, снимки только для проверки).

## Вопросы владельцу

1. Значок ссылки и файла плиткой, всё остальное кругом. Так?
2. Значок внутри круга один размер везде: 20 (как в списках) или 16 (как в строках дел шага)?
3. Бледно-лаймовые круги (оценка, вывоз, продажа на стоянке) и лаймовый круг непрочитанного чата сделать серыми?
4. Строка файла: дата «от 16.11» в строке с названием (как у счетов) или второй строкой (как у файлов менеджера)?
5. «Приложить», когда документа нет: строка с лаймовым «+» (как в шаге) или строка «Название ... Приложить» справа (как в «Продаже»)?
6. «Приложить ещё»: только в «⋯» у файла или оставить серую кнопку под ним?
