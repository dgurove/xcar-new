// Файлы из буфера при вставке (⌘V) — одна дверь для чата и письма (05.12.2026, владелец: «скопировал фотку, жму Ctrl+V —
// ничего не происходит»). Safari на Mac кладёт скопированную картинку (снимок экрана, «Фото», «Скопировать изображение»)
// только в `items` (kind file), а `files` пуст — берём оттуда. Безымянной картинке (`image.png`) — имя со временем, чтобы во
// вложениях было понятно. Файл, скопированный в Finder, браузеры не отдают (только имя и значок) — его прикладывают скрепкой.

const pad = (n) => String(n).padStart(2, '0');

function named(file) {
    if (!/^image\.\w+$/i.test(file.name || '') && file.name) return file;
    const now = new Date();
    const ext = (file.type.split('/')[1] || 'png').replace('jpeg', 'jpg');
    const name = `Снимок ${pad(now.getDate())}.${pad(now.getMonth() + 1)} ${pad(now.getHours())}-${pad(now.getMinutes())}.${ext}`;
    try { return new File([file], name, { type: file.type, lastModified: file.lastModified }); } catch { return file; }
}

export function clipboardFiles(event) {
    const data = event.clipboardData;
    if (!data) return [];
    let files = [...(data.files || [])];
    if (!files.length) files = [...(data.items || [])].filter((i) => i.kind === 'file').map((i) => i.getAsFile()).filter(Boolean);
    const seen = new Set();
    return files.filter((f) => { const k = `${f.name}|${f.size}|${f.type}`; if (seen.has(k)) return false; seen.add(k); return true; }).map(named);
}

// В буфере простой текст — вставка текстом (кусок страницы с картинкой — человеку нужен текст).
export function clipboardHasText(event) {
    return [...(event.clipboardData?.types || [])].includes('text/plain');
}
