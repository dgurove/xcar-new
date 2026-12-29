---
paths:
  - "app/Mail/**"
  - "app/Http/Mail/**"
  - "app/Http/Admin/Mail*.php"
  - "resources/views/admin/mail/**"
  - "resources/views/components/mail/**"
  - "resources/js/controllers/**/mail*_controller.js"
  - "routes/mail.php"
  - "routes/mail-shared.php"
---

Правила этого кода лежат в `notes/pravila/`. До правки прочитай файл по теме задачи:

- `notes/pravila/pochta.md`: ящики, экран почты, письмо, цепочки, ответ, редактор
- `notes/pravila/pochta-razbor.md`: чтение писем и документов, OCR
- `notes/pravila/pochta-zavedenie.md`: заявки и предложения из писем, раздел «Из писем»
- `notes/pravila/postavshchik-pisma.md`: письма поставщика и ему, что видит менеджер

О своём классе или компоненте поищи и в соседних: `grep -rln "Имя" notes/pravila`. Новое правило пиши туда же.
