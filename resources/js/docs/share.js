// Файл наружу с телефона. «Поделиться» (`shareFile`) — системный лист с одним файлом, без текста и заголовка (вместе с ними
// iOS теряет файл). «Скачать» (`saveFile`) — на Android и компьютере обычное скачивание, на iPhone тот же лист: в нём «Сохранить
// в Файлы», а download в установленном приложении открывает просмотр без выхода.
// Лист открывается только в свежем жесте, а файл ещё надо скачать: просмотрщик отдаёт уже открытый файл сразу (`known`), ссылки
// греют его при касании (`warm`), а не успел — тост «Файл готов» с кнопкой, это новый жест.
// Chrome на Android берёт в лист только свой список типов: Word, Excel, ZIP и HEIC он отклоняет тем же NotAllowedError, что и
// истёкший жест, а canShare отвечает «да» (22.12.2026: «Поделиться» у ДКП в Word не делало ничего). Такой файл — скачиванием.
import { IOS } from '../lib/ios';

const ready = new Map(); // адрес → { file, promise }

const EXT = { 'application/pdf': 'pdf', 'image/jpeg': 'jpg', 'image/png': 'png', 'image/webp': 'webp', 'image/heic': 'heic', 'text/plain': 'txt', 'text/csv': 'csv',
    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet': 'xlsx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document': 'docx' };

// Имя файла: из Content-Disposition, иначе подпись документа с расширением по типу ответа.
export function fileName(res, name = 'Файл') {
    const cd = res.headers.get('Content-Disposition') || '';
    const star = cd.match(/filename\*\s*=\s*(?:UTF-8|utf-8)''([^;]+)/);
    if (star) { try { return decodeURIComponent(star[1].trim()); } catch {} }
    const plain = cd.match(/filename\s*=\s*"?([^";]+)"?/);
    if (plain) return plain[1].trim();
    const type = (res.headers.get('Content-Type') || '').split(';')[0].trim();
    const ext = EXT[type];
    const base = name.replace(/[\\/:*?"<>|]+/g, ' ').trim() || 'Файл';
    return ext && !base.toLowerCase().endsWith(`.${ext}`) ? `${base}.${ext}` : base;
}

// Файл уже в руках (просмотрщик скачал его, чтобы показать).
export function known(url, file) {
    if (file) ready.set(key(url), { file, promise: Promise.resolve(file) });
}

export function warm(url, name) {
    const k = key(url);
    let hit = ready.get(k);
    if (hit) return hit.promise;
    hit = { file: null, promise: null };
    hit.promise = fetch(url, { credentials: 'same-origin' }).then(async (res) => {
        // Страница вместо файла (вход, ошибка) — не файл.
        if (!res.ok || (res.headers.get('Content-Type') || '').startsWith('text/html')) throw Object.assign(new Error('http'), { status: res.status });
        const blob = await res.blob();
        hit.file = new File([blob], fileName(res, name), { type: blob.type || 'application/octet-stream' });
        return hit.file;
    });
    hit.promise.catch(() => ready.delete(k));
    ready.set(k, hit);
    // Память телефона: держим немного последних.
    if (ready.size > 12) ready.delete(ready.keys().next().value);
    return hit.promise;
}

// Списки Chromium (`components/browser_ui/webshare/.../ShareServiceImpl.java`): нужны и расширение, и тип.
const SHARE_EXT = new Set(('avif bmp css csv ehtml flac gif htm html ico jfif jpeg jpg m4a m4v mp3 mp4 mpeg mpg oga ogg ogm ogv opus pdf pjp pjpeg png '
    + 'shtm shtml svg svgz text tif tiff txt wav weba webm webp xbm').split(' '));
const SHARE_MIME = new Set(('audio/flac application/pdf audio/mp3 audio/mpeg audio/ogg audio/wav audio/webm audio/x-m4a image/avif image/bmp image/gif '
    + 'image/jpeg image/png image/svg+xml image/tiff image/webp image/x-icon image/x-ms-bmp image/x-xbitmap text/comma-separated-values text/css '
    + 'text/csv text/html text/plain video/mp4 video/mpeg video/ogg video/webm').split(' '));
const SHARE_BYTES = 50 * 1024 * 1024;

export const canShareFiles = () => typeof navigator.canShare === 'function' && navigator.canShare({ files: [new File([''], 'x.pdf', { type: 'application/pdf' })] });

// Возьмёт ли лист файл с таким расширением — чтобы не показывать «Поделиться», которое не сработает.
export const canShareExt = (ext) => canShareFiles() && (IOS || SHARE_EXT.has(ext));

function shareable(file) {
    if (!canShareFiles() || !navigator.canShare({ files: [file] })) return false;
    const ext = file.name.match(/\.([^.]+)$/)?.[1]?.toLowerCase();
    return IOS || (SHARE_EXT.has(ext) && SHARE_MIME.has(file.type.split(';')[0].trim()) && file.size <= SHARE_BYTES);
}

export async function shareFile(url, name) {
    if (!canShareFiles()) { download(url); return; }
    let file = ready.get(key(url))?.file;
    if (!file) {
        try { file = await warm(url, name); } catch { window.toast?.('Файл не скачался', 'danger'); return; }
    }
    if (shareable(file)) await send(file, url);
    else download(url);
}

async function send(file, url, again = false) {
    try {
        await navigator.share({ files: [file] });
    } catch (e) {
        // Закрыли лист или он ещё открыт — не сбой.
        if (e.name === 'AbortError' || e.name === 'InvalidStateError') return;
        // Пока файл качался, жест истёк — лист откроет новое нажатие; отказ и на нём — уже не про жест.
        if (e.name === 'NotAllowedError' && !again) window.toast?.('Файл готов', { action: { label: 'Поделиться', run: () => send(file, url, true) } });
        else download(url);
    }
}

export function saveFile(url, name) {
    if (IOS) return shareFile(url, name);
    download(url);
}

export function download(url) {
    const a = Object.assign(document.createElement('a'), { href: url, download: '' });
    a.dataset.doc = 'off';
    document.body.append(a);
    a.click();
    a.remove();
}

function key(url) {
    const u = new URL(url, location.href);
    u.searchParams.delete('inline');
    return u.pathname + u.search;
}
