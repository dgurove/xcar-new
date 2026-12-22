// Значок файла листком, как `x-ui.file-icon`: тип словом, тон по типу (Word синим, Excel зелёным, PDF красным).
const TONES = { pdf: ['pdf'], sheet: ['xls', 'xlsx', 'csv', 'ods'], doc: ['doc', 'docx', 'rtf', 'odt', 'txt'], zip: ['zip', 'rar', '7z', 'gz', 'tar'] };

export function fileIcon(ext, cls = '') {
    ext = (ext || '').toLowerCase().replace('jpeg', 'jpg');
    const tone = Object.keys(TONES).find((k) => TONES[k].includes(ext));
    const el = Object.assign(document.createElement('span'), { className: ['file-icon', tone && `file-icon-${tone}`, cls].filter(Boolean).join(' ') });
    el.append(Object.assign(document.createElement('span'), { className: 'file-icon-ext', textContent: ext.slice(0, 4) || '?' }));
    return el;
}
