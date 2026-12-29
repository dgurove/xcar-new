---
paths:
  - "app/Offers/**"
  - "app/Http/Admin/Offer*.php"
  - "resources/views/admin/offers/**"
  - "resources/views/components/offer/**"
  - "resources/views/components/audience/**"
---

Правила этого кода лежат в `notes/pravila/`. До правки прочитай файл по теме задачи:

- `notes/pravila/vkladki-predlozheniy.md`: вкладки CRM, окно и страница ТС, редактор, маршрут, галерея, интерес
- `notes/pravila/publikatsiya.md`: выставить в продажу, слоты, сроки, показ и «Кому», номер, шеринг PDF
- `notes/pravila/tseny.md`: закупочная, цена продажи, наценка, оценочная, «Уценка»
- `notes/pravila/podtverzhdeniya.md`: подтверждения, контрпредложение, резерв, приём, параллельная сделка
- `notes/pravila/chernoviki.md`: заведение, данные ТС из источников, «Парсинг»
- `notes/pravila/otsenka.md`: оценка цены менеджером, эксклюзив
- `notes/pravila/pereotsenka.md`: новая закупочная, вопрос менеджеру, переприём
- `notes/pravila/otdat.md`: «Отдать», «Передать», «Вернуть в продажу»

О своём классе или компоненте поищи и в соседних: `grep -rln "Имя" notes/pravila`. Новое правило пиши туда же.
