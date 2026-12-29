---
paths:
  - "app/Offers/Deal*.php"
  - "app/Offers/Dkp/**"
  - "app/Workflow/**"
  - "app/Http/Admin/Deal*.php"
  - "resources/views/admin/deals/**"
  - "resources/views/cabinet/deals/**"
  - "resources/views/components/deal/**"
  - "resources/views/components/route/**"
---

Правила этого кода лежат в `notes/pravila/`. До правки прочитай файл по теме задачи:

- `notes/pravila/sdelka-etapy.md`: ход сделки, чей ход, отмена шага, обязывающий срок, таймеры
- `notes/pravila/sdelka-vkladki.md`: состояние сделки, вкладки, возвраты, выписка в «Продано»
- `notes/pravila/sdelka-stranitsa.md`: сделка глазами менеджера, покупатель, скан паспорта, реквизиты
- `notes/pravila/soglasie.md`: «Беру в работу», доп. запросы, отказ, письмо о покупке
- `notes/pravila/dogovor.md`: договор и ДКП, подписание, Word и PDF, оригиналы, СДЭК
- `notes/pravila/postavshchik-pisma.md`: письма поставщика и ему, что видит менеджер
- `notes/pravila/alfa-insayt.md`: Альфа, ИНСАЙТ, реквизиты для счёта, схемы сделки
- `notes/pravila/sovkombank-carcade.md`: Совкомбанк, Каркаде, закупки
- `notes/pravila/auktsion.md`: аукцион
- `notes/pravila/dengi-sdelki.md`: кто платит, «Продажа», поступления, документ об оплате
- `notes/pravila/scheta-nds.md`: счета сделки, единая нумерация, отзыв, НДС
- `notes/pravila/podbor.md`: вознаграждение, оплата подбора

О своём классе или компоненте поищи и в соседних: `grep -rln "Имя" notes/pravila`. Новое правило пиши туда же.
