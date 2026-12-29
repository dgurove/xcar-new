---
paths:
  - "app/Billing/**"
  - "app/Http/Billing/**"
  - "resources/views/admin/money/**"
  - "resources/views/admin/bank/**"
  - "resources/views/cabinet/money/**"
  - "resources/views/billing/**"
  - "resources/views/site/pay/**"
  - "resources/views/components/billing/**"
  - "resources/views/components/money/**"
  - "routes/pay.php"
  - "routes/money-shared.php"
---

Правила этого кода лежат в `notes/pravila/`. До правки прочитай файл по теме задачи:

- `notes/pravila/oplaty.md`: «Оплаты» CRM и менеджера, XCAR Pay, страница оплаты, Сбер, ЮKassa
- `notes/pravila/dengi-sdelki.md`: кто платит, «Продажа», поступления, документ об оплате
- `notes/pravila/scheta-nds.md`: счета сделки, единая нумерация, отзыв, НДС
- `notes/pravila/podbor.md`: вознаграждение, оплата подбора
- `notes/pravila/stoyanka-dengi.md`: хранение, счета, акты, ЭДО, правки страховой

О своём классе или компоненте поищи и в соседних: `grep -rln "Имя" notes/pravila`. Новое правило пиши туда же.
