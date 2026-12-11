// Бланк ДКП прямой сделки (схема «ДКП», Т-Страхование) — готовый Word, из него же PDF (11.12.2026, владелец: «пропуски, которые
// удобно заполнять от руки», «по уму, как в Word делают поля, без „_“ и без таблиц»; `DealContract::blank`).
//
// Поля — как в Word делают формы: линия — подчёркнутый знак табуляции до позиции (последняя — на правом поле, все линии кончаются
// вровень; при наборе табуляция сжимается, а не расползается, как «____»). Короткий пропуск внутри фразы («____ шт.») —
// подчёркнутые неразрывные пробелы. Подсказка под линией («фамилия, имя, отчество полностью») — свой абзац 8 pt с интервалом
// «точно» 9 pt и табуляцией по центру своей линии: от длины текста не зависит и следующую строку почти не сдвигает.
// Вёрстка: A4, поля 20/10/20/20 мм, Times New Roman 12, абзац 1,25 см, интервал одинарный, номер страницы внизу посередине.
//
// Пересобрать (Word и PDF из него, LibreOffice из образа приложения):
//   npm i --no-save docx@9 && node scripts/dkp-blank/build.cjs resources/docs/dkp-blank.docx
//   docker run --rm -u $(id -u) -e HOME=/tmp -v $PWD/resources/docs:/w --entrypoint soffice xcar/app:<тег> \
//     --headless --convert-to pdf --outdir /w /w/dkp-blank.docx
const fs = require('fs');
const path = require('path');
const {
    Document, Packer, Paragraph, TextRun, Table, TableRow, TableCell, WidthType, BorderStyle, AlignmentType, TabStopType,
    Footer, PageNumber, VerticalAlign, HeightRule, TableLayoutType, LineRuleType, Tab,
} = require('docx');

const OUT = process.argv[2] || 'dkp-blank.docx';
const text = JSON.parse(fs.readFileSync(path.join(__dirname, 'text.json'), 'utf8'));

const MM = 56.7; // twips в миллиметре
const W = Math.round(180 * MM); // ширина текста: 210 мм минус поля 20 и 10 мм
const mm = (v) => Math.min(Math.round(v * MM), W);
const FONT = 'Times New Roman';
const LANG = { value: 'ru-RU' };
const thin = { style: BorderStyle.SINGLE, size: 4, color: '000000' };
const grid = { top: thin, bottom: thin, left: thin, right: thin, insideHorizontal: thin, insideVertical: thin };

// Ширина текста в мм по метрикам Liberation Serif (метрически = Times New Roman; `metrics.json` выгружен из `resources/fonts/pdf`
// fontTools): нужна, чтобы поставить подсказку по центру линии, которая начинается сразу за подписью поля.
const METRICS = JSON.parse(fs.readFileSync(path.join(__dirname, 'metrics.json'), 'utf8'));
const textMm = (t, bold = false, pt = 12) => [...t].reduce((w, c) => w + (METRICS[bold ? 'bold' : 'regular'][c] ?? 0.5), 0) * pt * 0.3528;

// Ширина неразрывного пробела Times 12, мм.
const NBSP = textMm('\u00a0');

// Неразрывные пробелы: «п. 1.1», «№ 5», «20__ г.», «10 дней».
const nb = (t) => t.replace(/(^|[\s(])(п\.|ст\.|№) /g, '$1$2 ').replace(/ (г\.|шт\.|мин\.|дней)/g, ' $1');
const run = (t, o = {}) => new TextRun({ text: nb(t), font: FONT, language: LANG, ...o });
const u = { type: 'single', color: '000000' };
// Знак табуляции — элементом `<w:tab/>` (Word так его и хранит), подчёркнутый — это и есть линия поля.
const tab = (underline) => new TextRun({ children: [new Tab()], font: FONT, language: LANG, underline: underline ? u : undefined });
// Короткий пропуск внутри фразы: подчёркнутые неразрывные пробелы.
const gap = (n) => new TextRun({ text: ' '.repeat(n), font: FONT, language: LANG, underline: u });

// «**жирный**» и «[[6]]» (пропуск в 6 знаков) внутри строки.
function runs(s, o = {}) {
    return s.split(/(\*\*[^*]+\*\*|\[\[\d+\]\])/).filter(Boolean).map((p) => {
        if (p.startsWith('**')) return run(p.slice(2, -2), { ...o, bold: true });
        if (p.startsWith('[[')) return gap(Number(p.slice(2, -2)));
        return run(p, o);
    });
}

// Место подсказки под полем (строка 8 pt «точно» — прижата к линии, и 3 pt воздуха под ней) и оно же — зазор между строками полей: подсказка встаёт в тот же зазор, и шаг
// строк одинаковый, с подсказкой и без (11.12.2026, владелец: «чтобы между строками были одинаковые отступы»). Абзац сразу после
// подсказки получает отступ сверху на её высоту меньше.
const HINT = 220;
let afterHint = false;
function para(children, o = {}) {
    if (afterHint && o.spacing) o = { ...o, spacing: { ...o.spacing, before: Math.max(0, (o.spacing.before ?? 0) - HINT) } };
    afterHint = false;

    return new Paragraph({ children, ...o });
}

/**
 * Строка полей. Части: строка — подпись («**Продавец**» жирно), `{to}` — линия до позиции в мм (180 — правое поле),
 * `{col}` — пустая табуляция до позиции (линии строк одного блока начинаются вровень).
 */
function fieldLine(parts, o = {}) {
    const kids = [];
    const stops = [];
    // Где сейчас строка (мм от левого поля): чтобы знать длину каждой линии.
    let x = o.indent ? 12.5 : 0;
    for (const part of parts) {
        if (typeof part === 'string') {
            kids.push(...runs(part));
            x += textMm(part.replace(/\*\*/g, ''), part.includes('**'));
        } else if (part.col !== undefined) {
            kids.push(tab(false));
            stops.push({ type: TabStopType.LEFT, position: mm(part.col) });
            x = part.col;
        } else {
            // Начало линии — подчёркнутые неразрывные пробелы примерно на её половину, дальше подчёркнутая табуляция до конца
            // (11.12.2026, владелец: «чтобы можно было в середине строки начать писать»). Word даёт набранному тексту вид знака
            // перед курсором — вписанное ложится на линию, а не висит над ней; табуляция при наборе сжимается.
            kids.push(gap(Math.max(1, Math.floor((part.to - x) / 2 / NBSP))), tab(true));
            stops.push({ type: part.to >= 180 ? TabStopType.RIGHT : TabStopType.LEFT, position: mm(part.to) });
            x = part.to;
        }
    }

    return para(kids, {
        tabStops: stops, alignment: AlignmentType.LEFT, indent: { firstLine: o.indent ? 709 : 0 },
        spacing: { before: o.before ?? HINT, after: 0 }, keepNext: o.keep ?? true, keepLines: true,
    });
}

/** Подсказки под линиями: 8 pt, интервал «точно», каждая — табуляцией по центру своей линии (`at` — середина в мм). */
function hintLine(hints, o = {}) {
    const kids = [];
    for (const h of hints) {
        kids.push(tab(false), run(h.t, { size: 16 }));
    }

    const p = para(kids, {
        tabStops: hints.map((h) => ({ type: TabStopType.CENTER, position: mm(h.at) })), alignment: AlignmentType.LEFT,
        indent: { firstLine: 0 }, spacing: { before: 0, after: HINT - 160, line: 160, lineRule: LineRuleType.EXACT }, keepNext: o.keep ?? true,
    });
    afterHint = true;

    return p;
}

// Стороны: линия — сразу за подписью поля через пробел (11.12.2026, владелец: столбец линий с одной позиции — «зачем такие отступы»).
function party(role) {
    const after = (label, bold = false) => textMm(label + ' ', bold);
    // Обе даты — линии одной длины (11.12.2026, владелец: «и то и то даты»); серия на 4 цифры — 16 мм, номер на 6 — 23 мм.
    const date = (180 - textMm('дата рождения ') - textMm(' паспорт серия ') - textMm(' № ') - textMm(' дата выдачи ') - 16 - 23) / 2;
    const birth = textMm('дата рождения ') + date;
    const series = birth + textMm(' паспорт серия ') + 16;
    const number = series + textMm(' № ') + 23;
    return [
        fieldLine([`**${role}** `, { to: 180 }], { before: 200 }),
        hintLine([{ t: 'фамилия, имя, отчество полностью', at: (after(role, true) + 180) / 2 }]),
        fieldLine(['дата рождения ', { to: birth }, ' паспорт серия ', { to: series }, ' № ', { to: number }, ' дата выдачи ', { to: 180 }]),
        fieldLine(['выдан ', { to: 128 }, ' код подразделения ', { to: 180 }]),
        hintLine([{ t: 'кем выдан', at: (after('выдан') + 128) / 2 }]),
        fieldLine(['адрес регистрации ', { to: 180 }], { keep: false }),
    ];
}

// Подписи: линия подписи и расшифровка между косыми чертами, под ними «подпись» и «фамилия, инициалы». У обеих сторон линии одной
// длины: блок покупателя — копия блока продавца, сдвинутая к правому полю (11.12.2026, владелец: у покупателя расшифровка была
// короче — «как будто фамилия должна быть короче»).
function signs(roles) {
    const two = roles.length > 1;
    const SIGN = 33; // линия подписи, мм
    const NAME = 47; // линия расшифровки, мм
    const mid = textMm(' / ');
    // Расшифровка покупателя кончается на 177 мм: закрывающей «/» остаётся место до правого поля.
    const at = two ? [0, 177 - SIGN - mid - NAME] : [0];
    const out = [fieldLine(at.flatMap((x, i) => [...(x ? [{ col: x }] : []), `**${roles[i]}**`]), { before: 160 })];
    // «____________ / ______________________ /» — подпись и расшифровка между косыми чертами, как принято в договорах.
    out.push(fieldLine(at.flatMap((x) => [...(x ? [{ col: x }] : []), { to: x + SIGN }, ' / ', { to: x + SIGN + mid + NAME }, ' /']), { before: 300 }));
    out.push(hintLine(at.flatMap((x) => [
        { t: 'подпись', at: x + SIGN / 2 }, { t: 'фамилия, инициалы', at: x + SIGN + mid + NAME / 2 },
    ]), { keep: false }));

    return out;
}

function carTable(rows) {
    const cols = [mm(78), W - mm(78)];
    const cell = (children, width) => new TableCell({
        children, width: { size: width, type: WidthType.DXA }, margins: { top: 30, bottom: 30, left: 80, right: 80 }, verticalAlign: VerticalAlign.CENTER,
    });

    return new Table({
        width: { size: W, type: WidthType.DXA }, columnWidths: cols, layout: TableLayoutType.FIXED, borders: grid,
        rows: rows.map((label) => new TableRow({
            height: { value: 425, rule: HeightRule.ATLEAST }, cantSplit: true,
            children: [cell([para([run(label)], { indent: { firstLine: 0 }, alignment: AlignmentType.LEFT })], cols[0]), cell([para([run('')], { indent: { firstLine: 0 } })], cols[1])],
        })),
    });
}

// Акт приёма-передачи — второй секцией: с новой страницы, номера страниц с 1 (11.12.2026, владелец: «акт по уму должен быть
// отдельным документом»; как у шаблона ПРАЙМ, договор и акт одним файлом, менеджер прикладывает один скан).
const parts = [[]];
let children = parts[0];
const sec = (t) => para([run(t, { bold: true })], { alignment: AlignmentType.CENTER, indent: { firstLine: 0 }, spacing: { before: 200, after: 100 }, keepNext: true, keepLines: true });
for (const b of text.blocks) {
    if (b.section) {
        parts.push(children = []);
    } else if (b.appendix) {
        // «Приложение № 1 к договору…» — справа вверху, строками.
        b.appendix.forEach((t, i) => children.push(para(runs(t), {
            alignment: AlignmentType.RIGHT, indent: { firstLine: 0 }, spacing: { after: i === b.appendix.length - 1 ? 240 : 0 },
        })));
    } else if (b.name) {
        // Сторона акта — только ФИО: паспорт и адрес уже в договоре.
        children.push(fieldLine([`**${b.name}** `, { to: 180 }], { before: 200 }));
        children.push(hintLine([{ t: 'фамилия, имя, отчество полностью', at: (textMm(b.name + ' ', true) + 180) / 2 }], { keep: false }));
    } else if (b.title) {
        children.push(para([run(b.title, { bold: true })], { alignment: AlignmentType.CENTER, indent: { firstLine: 0 } }));
        children.push(para([run(b.sub, { bold: true })], { alignment: AlignmentType.CENTER, indent: { firstLine: 0 } }));
        // «г. ______» слева, «____» ______ 20__ г. — у правого поля (правая табуляция).
        children.push(para([run('г. '), gap(Math.floor((60 - textMm('г. ')) / 2 / NBSP)), tab(true), tab(false), ...runs(b.date)], {
            tabStops: [{ type: TabStopType.LEFT, position: mm(60) }, { type: TabStopType.RIGHT, position: W }],
            alignment: AlignmentType.LEFT, indent: { firstLine: 0 }, spacing: { before: 240, after: 0 },
        }));
    } else if (b.party) {
        children.push(...party(b.party));
    } else if (b.sec) {
        children.push(sec(b.sec));
    } else if (b.car) {
        children.push(carTable(b.car));
    } else if (b.lines) {
        for (let i = 0; i < b.lines; i++) children.push(fieldLine([{ to: 180 }], { before: 240, keep: i < b.lines - 1 }));
    } else if (b.fields) {
        children.push(fieldLine(b.fields, { indent: b.indent, before: b.before ?? 60, keep: !!b.hints || b.keep }));
        if (b.hints) children.push(hintLine(b.hints, { keep: false }));
    } else if (b.signs) {
        children.push(...signs(b.signs));
    } else if (b.p) {
        children.push(para(runs(b.p), { keepNext: !!b.keep, keepLines: true, spacing: { before: b.before ?? 0, after: b.after ?? 0 } }));
    }
}

// Номер страницы — внизу посередине на каждом листе (11.12.2026, владелец: «нумерацию в нижнем колонтитуле по центру»; подписей в
// колонтитуле нет — они и так в разделе 9).
const footer = new Footer({ children: [para([new TextRun({ children: [PageNumber.CURRENT], font: FONT, size: 24 })], { alignment: AlignmentType.CENTER, indent: { firstLine: 0 } })] });

const doc = new Document({
    creator: 'XCAR', title: 'Договор купли-продажи транспортного средства и акт приема-передачи', language: 'ru-RU',
    hyphenation: { autoHyphenation: true, doNotHyphenateCaps: true },
    styles: { default: { document: {
        run: { font: FONT, size: 24, language: LANG },
        paragraph: { alignment: AlignmentType.BOTH, indent: { firstLine: 709 }, spacing: { line: 240, before: 0, after: 0 } },
    } } },
    sections: parts.map((children) => ({
        properties: { page: {
            size: { width: 11906, height: 16838 }, margin: { top: 1134, right: 567, bottom: 1134, left: 1134, header: 567, footer: 567 },
            pageNumbers: { start: 1 },
        } },
        footers: { default: footer },
        children,
    })),
});

Packer.toBuffer(doc).then((buf) => { fs.writeFileSync(OUT, buf); console.log('записан', OUT, buf.length); });
