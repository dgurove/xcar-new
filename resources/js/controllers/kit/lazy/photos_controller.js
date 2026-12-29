import { Controller } from '@hotwired/stimulus';
import * as Turbo from '@hotwired/turbo';
import { confirmSheet } from '../../../confirm';
import { csrf, post, request } from '../../../lib/http';
import { shrink } from '../../../lib/image';
import { pool, sha as digest } from '../../../lib/upload';
import { refreshCsrf } from '../../../net';
import { loadSortable } from '../../../lib/sortable';
import { openLightbox } from '../../../lightbox';
import { icon as iconOf } from '../../../lib/icon';
import { photoMenu } from '../../../lib/photo-menu';
import { visible } from '../../../lib/visible';
import { clipboardFiles, clipboardHasText } from '../../../lib/clipboard-files';

// Фотографии: загрузка по одному файлу с прогрессом (выбор или drop на карточку), перестановка перетаскиванием,
// действия глаз, поворот, корзина на плитке и в просмотрщике.
// Сервер на каждое действие возвращает turbo-stream с новой полосой; свою полосу контроллер морфит сам (не через
// Turbo): плитки и картинки остаются теми же узлами, лента не прыгает. Глаз и поворот — сразу на экране, сервер
// догоняет в фоне (hide, rotate, queue). readonly — только смотреть (кадры из письма рядом с приёмом): без
// перестановки, без действий на плитке и в просмотрщике. any — зона принимает любой файл (предложение CRM): документ
// и архив сервер разложит сам, картинку из буфера кладёт ⌘V в любом месте страницы.
// Открытый просмотр — один на страницу; действие в нём делает карточка, чей кадр на экране (группа карточек ТС),
// а показывает — тот, кто его открыл.
let shown = null;

export default class extends Controller {
    static targets = ['input', 'progress', 'grid', 'all', 'count', 'cover', 'failed', 'camera'];
    static values = { url: String, collection: { type: String, default: 'photos' }, stage: String, readonly: Boolean, reload: Boolean, group: String, any: Boolean, other: String, viewers: String, pasteFiles: Boolean };

    connect() {
        // Кадр, у которого идёт или только что прошёл свой запрос (глаз, поворот), морф не трогает (17.12.2026: «нажал — закрылась»).
        // Страница или ряд, собранные до записи нажатия (живое событие другого человека, ответ по соседнему кадру), вернули бы
        // ему прежнее состояние, пока сервер ещё не знает о нажатии. Через 5 с после ответа сервер уже знает.
        this.element.addEventListener('turbo:before-morph-element', this.keep = (e) => {
            const id = e.target.matches?.('.photo-cell[data-id]') && e.target.dataset.id;
            const f = id && this.flights?.get(id);
            if (f && !f.own && (f.ops > 0 || Date.now() - (f.settled ?? 0) < 5000)) e.preventDefault();
        });
        // Морф (живое обновление страницы, фрейма карточки, строки) возвращает кнопке «Скрыть все» и счёту пачки
        // серверные hidden и подпись, а ставит их только контроллер (01.11.2026: в окошке пропадали после первого же
        // обновления). Событие идёт с каждого узла — пересчёт один на морф.
        this.element.addEventListener('turbo:morph-element', this.onMorph = () => {
            if (this.morphing) return;
            this.morphing = true;
            queueMicrotask(() => { this.morphing = false; this.syncAll(); });
        });
        if (this.readonlyValue) return;
        // Редактор письма (форма с вложениями): пока файлы грузятся или один не загрузился, письмо не уходит (29.10.2026:
        // Альфа — «Письмо пришло без вложения», «Отправить» жали, пока файлы ещё шли). Сервер письмо без файла не заводит.
        if (this.element.tagName === 'FORM') {
            this.element.addEventListener('submit', this.guard = (e) => {
                const failed = this.hasFailedTarget ? this.failedTarget.children.length : 0;
                const busy = this.uploading || this.later?.length;
                if (busy || failed) {
                    e.preventDefault();
                    e.stopImmediatePropagation();
                    window.toast?.(busy ? 'Файлы ещё загружаются' : 'Файл не загрузился: повторить или убрать', 'danger');
                }
            }, true);
        }
        // Файлы можно бросить на всю карточку — не целясь в плитку.
        this.element.addEventListener('dragover', this.over = (e) => { if (hasFiles(e)) { e.preventDefault(); this.element.classList.add('is-dropping'); } });
        this.element.addEventListener('dragleave', this.leave = (e) => { if (!this.element.contains(e.relatedTarget)) this.element.classList.remove('is-dropping'); });
        this.element.addEventListener('drop', this.drop = (e) => {
            if (!hasFiles(e)) return;
            e.preventDefault();
            this.element.classList.remove('is-dropping');
            this.uploadFiles([...e.dataTransfer.files]);
        });
        this.pressMenu();
        // Письмо (05.12.2026, владелец: «скопировал фотку, жму Ctrl+V — ничего»): ⌘V в любом месте формы, и в тексте тоже, — файлы
        // во вложения, как скрепкой. Ловим раньше редактора (фаза захвата): Trix картинок не принимает (`editor_controller`).
        // Простой текст в буфере — вставка текстом, как была.
        if (this.pasteFilesValue) {
            this.element.addEventListener('paste', this.pasteIn = (e) => {
                const files = clipboardFiles(e);
                if (!files.length || clipboardHasText(e)) return;
                e.preventDefault();
                e.stopPropagation();
                this.uploadFiles(files);
            }, true);
        }
        // Скриншот или кадр, скопированный с портала страховой или из мессенджера: ⌘V — и он в фото. В поле ввода
        // вставка своя: кусок страницы портала несёт и текст, и картинку — человеку нужен текст. Скрытое карточка
        // (закрытая карточка строки) кадры не ловит.
        if (this.anyValue) {
            document.addEventListener('paste', this.paste = (e) => {
                const files = clipboardFiles(e).filter(isImage);
                const typing = e.target.closest?.('input, textarea, select, [contenteditable]');
                if (!files.length || typing || !visible(this.element)) return;
                e.preventDefault();
                this.uploadFiles(files);
            });
        }
    }

    async gridTargetConnected(grid) {
        this.syncAll();
        if (this.readonlyValue) return;
        const Sortable = await loadSortable();
        if (!grid.isConnected) return;
        this.dropSortable();
        this.sortable = Sortable.create(grid, {
            animation: 150,
            delay: 150,
            delayOnTouchOnly: true,
            // Лента — вбок; сетка (пачка в шторке, дело на стоянке) — по клеткам, направление Sortable находит сам.
            ...(grid.classList.contains('photo-strip') ? { direction: 'horizontal' } : {}),
            filter: '.photo-actions',
            preventOnFilter: false,
            // Подержал и отпустил на месте (меню кадра) — порядок не трогался, запроса нет.
            onEnd: (e) => { if (e.oldIndex !== e.newIndex) this.reorder(); },
        });
    }

    disconnect() {
        this.element.removeEventListener('turbo:morph-element', this.onMorph);
        this.element.removeEventListener('turbo:before-morph-element', this.keep);
        // Нажатый глаз не теряется, если ушли со страницы раньше пачки.
        this.flushEye();
        this.element.removeEventListener('dragover', this.over);
        this.element.removeEventListener('dragleave', this.leave);
        this.element.removeEventListener('drop', this.drop);
        this.unpress?.();
        if (this.guard) this.element.removeEventListener('submit', this.guard, true);
        if (this.paste) document.removeEventListener('paste', this.paste);
        if (this.pasteIn) this.element.removeEventListener('paste', this.pasteIn, true);
        this.dropSortable();
        // Просмотр не гасим: ответ на действие из него подменяет карточку вместе с этим контроллером.
    }

    // Перетаскивание кадров — один раз: морф страницы отключает контроллер (`disconnect`) и снова подключает сетку, а Sortable,
    // уничтоженный дважды, падает («null is not an object (evaluating 'e[F]=null')», 03.12.2026, после «Отказ от сделки»).
    dropSortable() {
        const sortable = this.sortable;
        this.sortable = null;
        if (sortable?.el) sortable.destroy();
    }

    pick() { this.inputTarget.click(); }

    // Чек с камеры (10.11.2026, шаг оплаты): своё поле с capture — сразу камера телефона, файл уходит тем же путём.
    camera() { (this.hasCameraTarget ? this.cameraTarget : this.inputTarget).click(); }

    uploadCamera() {
        const files = [...this.cameraTarget.files];
        this.cameraTarget.value = '';
        return this.uploadFiles(files);
    }

    // «Показать все» / «Скрыть все» (владелец, 04.10.2026): хоть один кадр скрыт — показать все, иначе скрыть все.
    // Кадры с глазом этого ряда; меньше двух — кнопки нет.
    eyeCells() { return [...this.element.querySelectorAll('.photo-cell[data-id]')].filter((c) => c.querySelector('[data-act="hide"]')); }

    allTargetConnected() { this.syncAll(); }

    syncAll() {
        this.syncCount();
        if (!this.hasAllTarget) return;
        const cells = this.eyeCells();
        const any = cells.some((c) => c.dataset.hidden === '1');
        this.allTargets.forEach((b) => { b.hidden = cells.length < 2; b.textContent = any ? 'Отображать все' : 'Скрыть все'; });
    }

    // Пачка обложкой (`x-ui.photo-pack`): глаз и «N из M» под обложкой и в шторке, обложка тусклая, когда открытых нет. Глаз
    // ставится на экране сразу — счёт за ним, не дожидаясь сервера. Без глаза — просто «N фото».
    syncCount() {
        if (!this.hasCountTarget && !this.hasCoverTarget) return;
        const cells = [...this.element.querySelectorAll('.photo-cell[data-id]')];
        const open = cells.filter((c) => c.dataset.hidden !== '1').length;
        const eye = this.eyeCells().length > 0;
        // При глазе — значок открытого глаза и «14 из 28» (как рисует x-ui.photo-pack), без глаза — «28 фото».
        const words = !cells.length ? 'Нет фото' : eye ? `${open} из ${cells.length}` : `${cells.length} фото`;
        const icon = eye && cells.length ? `${iconOf('show', 'size-3.5')}` : '';
        this.countTargets.forEach((el) => {
            if (el.textContent === words && !!el.querySelector('svg') === !!icon) return;
            el.innerHTML = icon;
            el.append(words);
        });
        this.coverTargets.forEach((el) => el.classList.toggle('is-hidden', eye && cells.length > 0 && !open));
        // Лента одной пачки — притушенные кадры как в плитке.
        cells.forEach((c) => this.element.querySelector(`.pack-strip-item[data-id="${c.dataset.id}"]`)?.classList.toggle('is-hidden', c.dataset.hidden === '1'));
    }

    async all() {
        const cells = this.eyeCells();
        if (!cells.length || this.busy) return;
        const hide = !cells.some((c) => c.dataset.hidden === '1');
        // Одно нажатие стирает разметку глазом по каждому кадру — сначала спросить.
        const n = cells.filter((c) => (c.dataset.hidden === '1') !== hide).length;
        if (!(await confirmSheet(hide ? `Скрыть все фото (${n})?` : `Отображать все фото (${n})?`, { danger: hide }))) return;
        const paint = (to) => cells.forEach((c) => {
            c.dataset.hidden = to ? '1' : '0';
            c.classList.toggle('is-hidden', to);
            c.querySelector('[data-act="hide"]')?.setAttribute('aria-label', to ? 'Показать' : 'Скрыть');
        });
        paint(hide);
        this.syncAll();
        // Пока идёт запрос — кнопка бледная (aria-busy), а не молча глотает нажатия; ответа нет 20 с или нет связи —
        // разметка возвращается и тост, кнопка снова живая (08.10.2026: висящий запрос держал busy навсегда).
        this.busy = true;
        this.allTargets.forEach((b) => b.setAttribute('aria-busy', 'true'));
        const stop = new AbortController(), timer = setTimeout(() => stop.abort(), 20000);
        try {
            const body = `hidden=${hide ? 1 : 0}` + (this.stageValue ? `&stage=${encodeURIComponent(this.stageValue)}` : '');
            const r = await this.post(`${this.urlValue}/visibility`, body, 'application/x-www-form-urlencoded', stop.signal);
            if (!r) {
                // Обрыв и ошибку сервера post назвал тостом сам; 20 с без ответа — отмена, её называем здесь.
                paint(!hide);
                this.syncAll();
                if (stop.signal.aborted) window.toast?.('Нет связи', 'danger');
                return;
            }
            // Карточку только для просмотра ответ не перерисовывает: он вернул бы ей плитку «добавить».
            const html = await r.text();
            if (!this.readonlyValue && html.trim()) this.apply(html);
            this.placeMain(r.headers.get('X-Main-Photo'));
        } finally {
            clearTimeout(timer);
            this.busy = false;
            this.allTargets.forEach((b) => b.removeAttribute('aria-busy'));
        }
    }

    upload() {
        const files = [...this.inputTarget.files];
        this.inputTarget.value = '';
        return this.uploadFiles(files);
    }

    // Превью выбранных кадров встают в ленту сразу, с кольцом прогресса; кадр
    // ужимается до 1600 px ещё в телефоне (4 МБ → ~300 КБ), отпечаток исходника
    // считается здесь же, чтобы дубли из писем и архивов по-прежнему отсекались.
    // Экран не гаснет, пока идёт очередь; неудавшийся кадр — повтор тапом.
    // Кадры идут по три сразу: ответы приходят вразнобой, и ряд из ответа, где кадров меньше уже показанного, устарел —
    // его пропускаем (последний сохранённый кадр приносит полный ряд). Документы и архивы зоны any — полосой следом.
    // Кадры, выбранные, пока идёт прошлая пачка, встают в очередь (раньше молча пропадали).
    async uploadFiles(files) {
        if (!files.length) return;
        // Брошены на обложку пачки или вставлены из буфера — шторка пачки открывается: кадры с кольцом загрузки видны.
        const pack = this.element.querySelector(':scope > dialog.photo-pack-sheet');
        if (pack && !pack.open) this.application.getControllerForElementAndIdentifier(this.element, 'sheet')?.open();
        if (this.uploading) { (this.later ??= []).push(...files); return; }
        try { await this.runUpload(files); } finally { this.uploading = false; }
        const later = this.later;
        this.later = null;
        if (later?.length) await this.uploadFiles(later);
    }

    // Не `run`: так зовётся действие над кадром ниже — второй метод с тем же именем перекрывал этот, и с 16.10.2026 загрузка
    // слала файл в адрес действия («/files/[object File]/undefined», 405).
    async runUpload(files) {
        // `other` — куда класть не-кадры при `any` (окно приёма и выдачи парковки: в документы ТС); без него — туда же.
        const any = this.anyValue && this.collectionValue === 'photos';
        const rest = any ? files.filter((f) => !isImage(f)).map((f) => (this.otherValue ? Object.assign(f, { collection: this.otherValue }) : f)) : [];
        if (any) files = files.filter(isImage);
        if (!this.hasGridTarget || this.collectionValue !== 'photos') return this.uploadWithBar([...files, ...rest]);
        if (!files.length) return this.uploadWithBar(rest);
        this.uploading = true;
        this.pendingCells ??= new Map();
        this.shown = this.gridTarget.querySelectorAll('.photo-cell[data-id]').length;
        this.cellPool ??= pool(async (job) => {
            try {
                const html = await this.send(await this.prepare(job.file), (p) => job.cell.style.setProperty('--p', p), () => job.cell.classList.add('is-processing'));
                this.pendingCells.delete(job.cell);
                job.cell.remove();
                if (this.fresher(html)) {
                    this.apply(html);
                    this.restorePending();
                }
            } catch (e) {
                job.cell.classList.replace('is-processing', 'is-failed') || job.cell.classList.add('is-failed');
                job.cell.title = e.message || 'Не загрузилось';
            }
        });
        await this.cellPool.push(...files.map((file) => ({ file, cell: this.pendingCell(file) })));
        this.uploading = false;
        window.dispatchEvent(new CustomEvent('photos:uploaded'));
        if (rest.length) await this.uploadWithBar(rest);
    }

    fresher(html) {
        const doc = new DOMParser().parseFromString(html, 'text/html');
        // Считаем только поток, что меняет этот блок: в ответе бывает и копия для просмотра (вывоз: шторка «Забрал» и
        // карточка), и её кадры удваивали бы счёт — устаревший ответ проходил бы как свежий.
        const streams = [...doc.querySelectorAll('turbo-stream')];
        const mine = streams.filter((s) => { const id = s.getAttribute('target'); return id && this.element.closest(`#${CSS.escape(id)}`); });
        const n = (mine.length ? mine : streams).reduce((sum, s) => sum + (s.querySelector('template')?.content.querySelectorAll('.photo-cell[data-id]').length ?? 0), 0);
        if (n < this.shown) return false;
        this.shown = n;
        return true;
    }

    // Документы и файлы без ленты кадров — полоса «n из N», как раньше.
    async uploadWithBar(files) {
        this.uploading = true;
        let n = 0;
        for (const file of files) {
            n++;
            this.showProgress(`${n} из ${files.length}`, 0);
            try {
                this.apply(await this.send(await this.prepare(file), (p) => this.showProgress(`${n} из ${files.length}`, p)));
                if (/\.(zip|7z|rar)$/i.test(file.name)) window.toast?.('Архив разбирается, кадры появятся сами');
            } catch (e) {
                window.toast?.(e.message || 'Файл не загрузился', 'danger');
                this.failedRow(file, e.message);
            }
        }
        this.hideProgress();
        this.uploading = false;
        // Загрузка из шторки «⋯» (документ к делу): списка на странице ещё нет — перечитать страницу.
        if (this.reloadValue) Turbo.visit(location.href, { action: 'replace' });
    }

    // Не загрузившийся файл письма — строкой красным с «Повторить» и «Убрать», а не только тостом: пока она есть, письмо
    // не уходит (`guard`).
    failedRow(file, message) {
        if (!this.hasFailedTarget) return;
        const row = document.createElement('div');
        row.className = 'compose-file-failed';
        const name = Object.assign(document.createElement('span'), { className: 'min-w-0 flex-1 truncate', textContent: `${file.name} — ${message || 'не загрузился'}` });
        const again = Object.assign(document.createElement('button'), { type: 'button', className: 'btn btn-s btn-quiet', textContent: 'Повторить' });
        const drop = Object.assign(document.createElement('button'), { type: 'button', className: 'btn btn-s btn-ghost', textContent: 'Убрать' });
        again.addEventListener('click', () => { row.remove(); this.uploadFiles([file]); });
        drop.addEventListener('click', () => row.remove());
        row.append(name, again, drop);
        this.failedTarget.append(row);
    }

    pendingCell(file) {
        const cell = document.createElement('div');
        cell.className = 'photo-cell is-uploading';
        const img = document.createElement('img');
        img.src = URL.createObjectURL(file);
        img.alt = '';
        img.onload = () => URL.revokeObjectURL(img.src);
        cell.append(img);
        cell.addEventListener('click', () => { if (cell.classList.contains('is-failed')) { cell.remove(); this.pendingCells.delete(cell); this.uploadFiles([file]); } });
        this.pendingCells.set(cell, file);
        this.gridTarget.append(cell);
        return cell;
    }

    // Ответ сервера подменяет ряд целиком — ещё не отправленные превью возвращаются.
    restorePending() {
        for (const cell of this.pendingCells.keys()) this.gridTarget.append(cell);
    }

    async prepare(file) {
        const sha = await digest(file);
        const collection = file.collection ?? this.collectionValue;
        return { file: collection === 'photos' ? await shrink(file) : file, sha, collection };
    }

    // onSent — файл ушёл целиком, дальше сервер пережимает кадр и снимает чужой знак (секунда-две на кадр).
    // XHR, а не fetch: нужен прогресс отправки. Токен устарел (419) — обновить и отправить ещё раз; 30 с без движения
    // отправки или минута без ответа после неё — «Нет связи», кадр можно повторить тапом (раньше ждал вечно).
    async send(job, onProgress, onSent) {
        try {
            return await this.xhr(job, onProgress, onSent);
        } catch (e) {
            if (e.status !== 419 || !(await refreshCsrf())) throw e;
            return this.xhr(job, onProgress, onSent);
        }
    }

    xhr({ file, sha, collection }, onProgress, onSent) {
        return new Promise((resolve, reject) => {
            const xhr = new XMLHttpRequest();
            const form = new FormData();
            form.append('file', file);
            if (sha) form.append('sha', sha);
            form.append('collection', collection ?? this.collectionValue);
            // Стадия карточки: кадр ложится туда, откуда его добавили. Слоты приёма шлют свою через extra.
            if (this.stageValue) form.append('stage', this.stageValue);
            // Карточка «Фото, файл» (`other`): ответ рисует её такой же.
            if (this.otherValue) form.append('files', '1');
            for (const [k, v] of Object.entries(this.extra || {})) if (v) form.append(k, v);
            form.append('_token', csrf());
            xhr.open('POST', this.urlValue);
            xhr.setRequestHeader('Accept', 'text/vnd.turbo-stream.html');
            xhr.setRequestHeader('X-Turbo-Request-Id', ownRequest());
            if (this.rowId) xhr.setRequestHeader('X-Photos-Target', this.rowId);
            let stall;
            const watch = (ms) => { clearTimeout(stall); stall = setTimeout(() => xhr.abort(), ms); };
            xhr.upload.onprogress = (e) => { watch(30_000); if (e.lengthComputable) onProgress(e.loaded / e.total); };
            xhr.upload.onload = () => { watch(60_000); onSent?.(); };
            xhr.onload = () => {
                clearTimeout(stall);
                if (xhr.status < 300) return resolve(xhr.responseText);
                let message = 'Файл не загрузился';
                try { message = JSON.parse(xhr.responseText).message || message; } catch {}
                reject(Object.assign(new Error(message), { status: xhr.status }));
            };
            xhr.onerror = xhr.onabort = () => { clearTimeout(stall); reject(new Error('Нет связи')); };
            watch(30_000);
            xhr.send(form);
        });
    }

    // main — звезда: кадр, вставший первым в ряду, становится главным во всей машине (блоки по стадиям, PhotoBlocks).
    async reorder(main = false) {
        const order = this.cells().map((el) => el.dataset.id);
        const r = await this.post(this.urlValue + '/order', JSON.stringify({ order, main }), 'application/json');
        if (r) this.apply(await r.text());
    }

    // Главное фото (23.11.2026, владелец выбрал из макетов: «Главное» в просмотре и меню долгим нажатием; прежде — лаймовая звезда
    // на плитке открывала выбор контурными звёздами, его не находили). Звезда на плитке — метка: переезжает на этот кадр во
    // всех пачках машины, кадр встаёт первым в своей сетке, порядок уходит с main — тот же запрос, что после перетаскивания.
    // Главного нет (стоянка) или кадр скрыт — нельзя.
    canMain(id) {
        const cell = this.hasGridTarget ? this.cell(id) : null;
        return !!cell && !this.readonlyValue && !!this.gridTarget.closest('[data-main]') && cell.dataset.hidden !== '1';
    }

    isMain(id) { return !!(this.hasGridTarget && this.cell(id)?.querySelector('.photo-star--main')); }

    makeMain(id) {
        if (!this.canMain(id) || this.isMain(id)) return false;
        const cell = this.cell(id), scope = this.element.closest('.photo-packs') ?? this.element;
        const star = scope.querySelector('.photo-star--main') ?? Object.assign(document.createElement('span'), {
            className: 'photo-star photo-star--main',
            innerHTML: iconOf('main-photo', 'size-[18px]', 'fill'),
        });
        star.setAttribute('aria-label', 'Главное');
        cell.querySelector('img')?.after(star);
        this.gridTarget.prepend(cell);
        this.syncCover();
        this.reorder(true);
        return true;
    }

    // Обложка пачки — главный кадр, если он здесь (как рисует сервер): сменили главное — обложка сразу его.
    // Главного в пачке нет — первый видимый её кадр, иначе первый (как `x-ui.photo-pack`).
    syncCover() {
        document.querySelectorAll('[data-controller~="photos"]').forEach((el) => {
            const c = this.application.getControllerForElementAndIdentifier(el, 'photos');
            if (!c?.hasCoverTarget || !c.hasGridTarget) return;
            const cells = [...c.gridTarget.querySelectorAll('.photo-cell[data-id]')];
            const pick = c.gridTarget.querySelector('.photo-star--main')?.closest('.photo-cell') ?? cells.find((x) => x.dataset.hidden !== '1') ?? cells[0];
            const main = pick?.querySelector('img');
            const img = c.coverTarget.querySelector('img');
            if (main && img && img.getAttribute('src') !== main.getAttribute('src')) img.src = main.getAttribute('src');
        });
    }

    // Долгое нажатие по кадру (касание 480 мс без сдвига, как карточки витрины — `longpress.js`) и правая кнопка мыши — меню
    // кадра (`lib/photo-menu`). Перетаскивание (Sortable, задержка 150 мс) не мешает: сдвинул палец — меню нет; всплыло —
    // Sortable выключен, пока меню открыто. Отпускание после меню — не просмотр.
    pressMenu() {
        let timer = null, start = null;
        const cancel = () => { clearTimeout(timer); timer = null; };
        const cellOf = (t) => t instanceof Element ? t.closest('.photo-cell[data-id]') : null;
        const fire = (cell, at) => {
            this.pressed = Date.now();
            this.sortable?.option('disabled', true);
            this.menu(cell.dataset.id, at);
        };
        const onStart = (e) => {
            const cell = cellOf(e.target);
            if (!cell || e.touches.length !== 1 || e.target.closest('.photo-actions')) return;
            const t = e.touches[0];
            start = { x: t.clientX, y: t.clientY };
            timer = setTimeout(() => { timer = null; fire(cell, start); }, 480);
        };
        const onMove = (e) => {
            if (!timer) return;
            const t = e.touches[0];
            if (Math.hypot(t.clientX - start.x, t.clientY - start.y) > 8) cancel();
        };
        // Клик сразу после меню (палец отпустили) — не открывать просмотр.
        const onClick = (e) => {
            if (this.pressed && Date.now() - this.pressed < 900 && cellOf(e.target)) { e.preventDefault(); e.stopImmediatePropagation(); }
        };
        const onContext = (e) => {
            const cell = cellOf(e.target);
            if (!cell) return;
            e.preventDefault();
            cancel();
            if (this.pressed && Date.now() - this.pressed < 900) return;
            fire(cell, { x: e.clientX, y: e.clientY });
        };
        const el = this.element;
        el.addEventListener('touchstart', onStart, { passive: true });
        el.addEventListener('touchmove', onMove, { passive: true });
        el.addEventListener('touchend', cancel, { passive: true });
        el.addEventListener('touchcancel', cancel, { passive: true });
        el.addEventListener('click', onClick, true);
        el.addEventListener('contextmenu', onContext);
        this.unpress = () => {
            cancel();
            el.removeEventListener('touchstart', onStart);
            el.removeEventListener('touchmove', onMove);
            el.removeEventListener('touchend', cancel);
            el.removeEventListener('touchcancel', cancel);
            el.removeEventListener('click', onClick, true);
            el.removeEventListener('contextmenu', onContext);
        };
    }

    // Пункты — по тем же правам, что кнопки кадра (есть ли на плитке глаз, поворот, корзина) и просмотр.
    menu(id, at) {
        const cell = this.cell(id);
        if (!cell) return;
        const has = (act) => !!cell.querySelector(`[data-act="${act}"]`);
        const hidden = cell.dataset.hidden === '1';
        const items = [
            this.canMain(id) && !this.isMain(id) && { label: 'Сделать главным', icon: 'main-photo', run: () => this.makeMain(id) },
            has('hide') && { label: hidden ? 'Показать' : 'Скрыть', icon: hidden ? 'show' : 'hide', run: () => this.perform(id, 'hide') },
            has('rotate') && { label: 'Повернуть', icon: 'rotate', run: () => this.perform(id, 'rotate') },
            has('delete') && { label: 'Удалить', icon: 'delete', danger: true, run: () => this.perform(id, 'delete', 'Удалить фото?') },
        ].filter(Boolean);
        const back = () => this.sortable?.option('disabled', false);
        if (!items.length) { back(); return; }
        photoMenu(items, at, back);
    }

    // Кнопка на плитке: hide / rotate / delete.
    act(event) {
        const button = event.currentTarget;
        this.perform(button.closest('.photo-cell').dataset.id, button.dataset.act, button.dataset.confirm);
    }

    // Глаз и поворот — сразу на экране, запрос в фоне, у каждого кадра своя очередь: второй глаз или три поворота
    // подряд не теряются за общим замком. Удаление ждёт ответа: ряд без кадра рисует сервер.
    async perform(id, act, confirm) {
        if (act === 'hide') return this.hide(id);
        if (act === 'rotate') return this.rotate(id);
        if (this.busy) return false;
        if (confirm && !(await confirmSheet(confirm, { danger: act === 'delete' }))) return false;
        this.busy = true;
        try { return await this.run(id, act); } finally { this.busy = false; }
    }

    async run(id, act) {
        const url = `${this.urlValue}/${id}${act === 'delete' ? '' : '/' + act}`;
        const r = await this.post(url, act === 'delete' ? '_method=delete' : '', 'application/x-www-form-urlencoded');
        if (!r) return false;
        this.apply(await r.text());
        return true;
    }

    // Кадр в полёте: ops — запросов ещё идёт, pending — четверти нажаты, но не отправлены, sent — отправлены, но
    // повёрнутого файла на экране ещё нет. На экране всегда pending + sent.
    flight(id) {
        this.flights ??= new Map();
        if (!this.flights.has(id)) this.flights.set(id, { ops: 0, pending: 0, sent: 0, waiting: false, chain: Promise.resolve() });
        return this.flights.get(id);
    }

    hide(id) {
        const cell = this.cell(id);
        if (!cell) return false;
        const flip = () => {
            const hidden = cell.dataset.hidden !== '1';
            cell.dataset.hidden = hidden ? '1' : '0';
            cell.classList.toggle('is-hidden', hidden);
            cell.querySelector('[data-act="hide"]')?.setAttribute('aria-label', hidden ? 'Показать' : 'Скрыть');
        };
        flip();
        this.syncAll();
        shown?.lb.redraw();
        if (BATCH_EYE.test(this.urlValue)) return this.wantEye(id, cell.dataset.hidden === '1');
        this.queue(id, () => this.post(`${this.urlValue}/${id}/hide`, '', 'application/x-www-form-urlencoded'), () => { flip(); this.syncAll(); shown?.lb.redraw(); });
        return true;
    }

    // Глаз пачкой и состоянием (17.12.2026, сотрудники: «нажал раскрыть, перелистнул — та не открылась, вернулся, нажал — закрылась»):
    // нажатия за EYE_WAIT копятся и уходят одним запросом — каким должен стать каждый кадр (`photos[id] = 0|1`, сервер —
    // `Hidden::apply`). Переключатель на сервере при ответах не по порядку и повторе давал обратное, а каждое нажатие стоило
    // коммита на диске прода и живого события всем, у кого открыта машина. Кадр в полёте морф не трогает (`keep`, `flights`).
    wantEye(id, hidden) {
        this.eyeWant ??= new Map();
        if (!this.eyeWant.has(id)) this.flight(id).ops++;
        this.eyeWant.set(id, hidden);
        clearTimeout(this.eyeTimer);
        this.eyeTimer = setTimeout(() => this.flushEye(), EYE_WAIT);
        return true;
    }

    flushEye() {
        clearTimeout(this.eyeTimer);
        const want = this.eyeWant;
        this.eyeWant = null;
        if (!want?.size) return this.eyeChain;
        this.eyeChain = (this.eyeChain ?? Promise.resolve()).then(async () => {
            const body = [...want].map(([id, h]) => `photos[${encodeURIComponent(id)}]=${h ? 1 : 0}`).join('&');
            const r = await this.post(`${this.urlValue}/visibility`, body, 'application/x-www-form-urlencoded');
            for (const id of want.keys()) {
                const f = this.flight(id);
                f.ops = Math.max(0, f.ops - 1);
                f.settled = Date.now();
            }
            if (!r) {
                // Сбой post назвал тостом сам. Вернуть кадры, которые с тех пор не нажимали снова.
                for (const [id, h] of want) {
                    const cell = this.cell(id);
                    if (!cell || this.eyeWant?.has(id) || (cell.dataset.hidden === '1') !== h) continue;
                    cell.dataset.hidden = h ? '0' : '1';
                    cell.classList.toggle('is-hidden', !h);
                    cell.querySelector('[data-act="hide"]')?.setAttribute('aria-label', h ? 'Скрыть' : 'Показать');
                }
                this.syncAll();
                shown?.lb.redraw();
                return;
            }
            this.placeMain(r.headers.get('X-Main-Photo'));
        });
        return this.eyeChain;
    }

    // Сменился главный кадр после глаза (`Hidden::reply`, заголовок `X-Main-Photo`): звезда — на него во всех пачках машины, обложки
    // заново. Ряд сервер больше не присылает: его морф стоил ~440 узлов на нажатие. 0 — главного нет (все скрыты).
    placeMain(id) {
        if (id === null || id === undefined) return;
        const scope = this.element.closest('.photo-packs') ?? this.element;
        const star = scope.querySelector('.photo-star--main');
        const cell = id !== '0' && scope.querySelector(`.photo-cell[data-id="${CSS.escape(id)}"]`);
        if (!cell) {
            star?.remove();
        } else if (!cell.querySelector('.photo-star--main')) {
            const mark = star ?? Object.assign(document.createElement('span'), { className: 'photo-star photo-star--main', innerHTML: iconOf('main-photo', 'size-[18px]', 'fill') });
            mark.setAttribute('aria-label', 'Главное');
            cell.querySelector('img')?.after(mark);
        }
        this.syncCover();
        shown?.lb.redraw();
    }

    rotate(id) {
        const f = this.flight(id);
        f.pending++;
        this.spin(id, f.pending + f.sent);
        // Нажатия, пока запрос в пути, копятся и уходят одним следующим запросом: один проход перекодирования.
        if (f.waiting) return true;
        f.waiting = true;
        this.queue(id, () => {
            const turns = f.pending;
            f.waiting = false;
            f.pending = 0;
            f.sent += turns;
            return this.post(`${this.urlValue}/${id}/rotate`, `turns=${turns % 4}`, 'application/x-www-form-urlencoded');
        }, () => { f.pending = f.sent = 0; this.spin(id, 0); });
        return true;
    }

    // Запрос кадра встаёт за предыдущими; ответ применяется, только когда за ним в очереди пусто, — иначе ряд из
    // ответа откатил бы то, что человек уже нажал после. undo — вернуть экран при ошибке.
    queue(id, send, undo) {
        const f = this.flight(id);
        f.ops++;
        f.chain = f.chain.then(async () => {
            // Сбой post назвал тостом сам — здесь только вернуть экран.
            const r = await send();
            f.ops--;
            if (!r) {
                undo?.();
                return;
            }
            const html = await r.text();
            if (f.ops > 0) return;
            const turned = f.sent > 0;
            f.settled = Date.now();
            // Глаз отвечает пусто (кадр уже перевёрнут на экране, `OfferPhotoController::afterEye`): применять нечего.
            if (!html.trim()) return;
            // Свой ответ кадр принимает (повёрнутый файл), чужие морфы — нет (`keep`).
            f.own = true;
            try { await this.apply(html, true); } finally { f.own = false; f.settled = Date.now(); }
            // Повёрнутый файл на экране: морф снял поворот CSS, остаются только нажатия, сделанные за время ответа.
            f.sent = 0;
            if (f.pending) this.spin(id, f.pending);
            if (turned && shown) shown.lb.reload(shown.items());
        });
        return f.chain;
    }

    // Поворот на экране, пока сервер крутит файл: плитка и открытый просмотр. turns — четверти сверх того, что уже
    // в файле; 0 — снять (повёрнутый файл пришёл).
    spin(id, turns) {
        const cell = this.cell(id), img = cell?.querySelector('img');
        if (img) {
            const odd = turns % 2 === 1, w = img.offsetWidth, h = img.offsetHeight;
            cell.classList.toggle('is-turning', turns !== 0);
            cell.style.setProperty('--turn', turns);
            cell.style.setProperty('--fit', odd && w && h ? Math.min(w, h) / Math.max(w, h) : 1);
        }
        shown?.lb.spin(id, turns);
    }

    // Ответ — стрим ряда или null (сбой уже назван тостом).
    post(url, body, type, signal) {
        return request(url, {
            method: 'POST',
            body,
            signal,
            accept: 'text/vnd.turbo-stream.html',
            headers: { 'Content-Type': type, 'X-Turbo-Request-Id': ownRequest(), ...(this.rowId ? { 'X-Photos-Target': this.rowId } : {}) },
        });
    }

    // Какой ряд кадров перерисовать ответом: у редактора и у карточки они разные (id у ряда свой).
    get rowId() {
        return this.element.querySelector('.photo-row[id], .photo-grid[id]')?.id ?? '';
    }

    // Применить turbo-stream прямо сейчас (replace / append / prepend / update). replace — морфом: те же плитки и
    // картинки остаются на месте, лента не прыгает в начало, Sortable и просмотр не пересобираются. quiet — ответ на
    // глаз или поворот: сначала догрузить новые адреса кадров, потом подменить разом, чтобы плитка не мигнула пустой.
    async apply(html, quiet = false) {
        const doc = new DOMParser().parseFromString(html, 'text/html');
        const streams = [...doc.querySelectorAll('turbo-stream')];
        if (quiet) {
            const fresh = new Set(streams.flatMap((s) => [...(s.querySelector('template')?.content.querySelectorAll('.photo-cell img') ?? [])].map((i) => i.getAttribute('src'))));
            document.querySelectorAll('.photo-cell img').forEach((i) => fresh.delete(i.getAttribute('src')));
            await Promise.all([...fresh].map((src) => withTimeout(preload(src), 4000)));
        }
        // Блок сначала в своём фрейме: окно приёма и выдачи (`act-frame`) стоит поверх дела с теми же id блоков.
        const frame = this.element.closest('turbo-frame');
        streams.forEach((stream) => {
            const id = stream.getAttribute('target') ?? '';
            const target = (id && frame?.querySelector(`#${CSS.escape(id)}`)) || document.getElementById(id);
            const content = stream.querySelector('template')?.content.cloneNode(true);
            if (!target || !content) return;
            switch (stream.getAttribute('action')) {
                case 'append': target.append(content); break;
                case 'prepend': target.prepend(content); break;
                case 'update': target.replaceChildren(content); break;
                default: {
                    // Морф, если контроллеры внутри остались теми же (карточки стадий парковки: та же камера, то же «только
                    // чтение»); сменились значения — подменить целиком, чтобы контроллер переподключился с новыми.
                    const next = content.firstElementChild;
                    if (next && content.childElementCount === 1 && next.id === target.id && controllers(target) === controllers(next)) Turbo.morphElements(target, next);
                    else target.replaceWith(content);
                }
            }
        });
        if (this.pendingCells?.size) this.restorePending();
        // Морф берёт ряд с сервера как есть: подпись «Скрыть все» и счёт пачки ставит только контроллер. Ответ подменяет и
        // соседние пачки той же машины (PhotoBlocks) — синхронизируются все контроллеры кадров на странице.
        document.querySelectorAll('[data-controller~="photos"]').forEach((el) => {
            this.application.getControllerForElementAndIdentifier(el, 'photos')?.syncAll();
        });
        if (quiet) shown?.lb.redraw();
    }

    // После поворота у файла тот же адрес: добавить метку времени, чтобы браузер не показал старый кадр.
    bust(id) {
        const img = this.hasGridTarget ? this.cell(id)?.querySelector('img') : null;
        if (!img) return;
        const stamp = (u) => u + (u.includes('?') ? '&' : '?') + 't=' + Date.now();
        img.src = stamp(img.src);
        img.dataset.full = stamp(img.dataset.full);
    }

    // Только кадры с номером: заглушки качающихся (лот Мигторга) и плитки в загрузке в порядок не идут.
    cells() { return [...this.gridTarget.querySelectorAll('.photo-cell[data-id]')]; }

    cell(id) { return this.gridTarget.querySelector(`.photo-cell[data-id="${id}"]`); }

    // ---- просмотрщик (lightbox.js): глаз, поворот, корзина и «Скачать» прямо в нём. group — карточки одной ТС
    // листаются одним просмотром (от страховой, приём, выдача); действие делает карточка, чей кадр на экране.

    open(event) {
        const img = event.currentTarget.closest('.photo-cell')?.querySelector('img') ?? event.currentTarget;
        const items = this.items();
        return this.show(Math.max(0, items.findIndex((it) => it.el === img)), items);
    }

    // Кадр ленты одной пачки (`x-ui.photo-pack strip`) — просмотр с него: у картинок ленты нет data-full, кадр ищется по id
    // среди кадров плитки шторки.
    openId(event) {
        const id = event.currentTarget.dataset.id;
        const items = this.items();
        return this.show(Math.max(0, items.findIndex((it) => it.id === id)), items);
    }

    // Карточки группы — по стадиям (data-photos-order), не по месту на странице; из двух карточек одной стадии
    // первой та, где кадры можно править.
    owners() {
        if (!this.groupValue) return [this];
        const ro = (el) => (el.dataset.photosReadonlyValue === 'true' ? 1 : 0);
        return [...document.querySelectorAll(`[data-photos-group-value="${CSS.escape(this.groupValue)}"]`)]
            .sort((a, b) => (a.dataset.photosOrder ?? 9) - (b.dataset.photosOrder ?? 9) || ro(a) - ro(b))
            .map((el) => this.application.getControllerForElementAndIdentifier(el, 'photos')).filter(Boolean);
    }

    // Кадры по порядку карточек, каждый один раз (кадр стадии бывает и в шаге, и карточкой справа); превью
    // в очереди загрузки (без data-full) не смотрятся.
    items() {
        const seen = new Set();
        return this.owners().flatMap((owner) => [...owner.element.querySelectorAll('img[data-full]')].map((img) => ({
            src: img.dataset.full, mid: img.dataset.mid, el: img, thumb: img.src, download: img.dataset.download,
            owner, id: img.dataset.id ?? img.closest('[data-id]')?.dataset.id, group: owner.element.dataset.photosOrder ?? '',
        }))).filter((it) => !it.id || (!seen.has(it.id) && seen.add(it.id)));
    }

    async show(index, items) {
        const can = (i, act) => {
            const it = (this.viewer?.items ?? items)[i];
            if (!it?.id) return false;
            // Карточка только для просмотра (дело ТС парковки) — один глаз: показ в продаже.
            if (it.owner.readonlyValue) return act === 'hide' && !!it.owner.element.querySelector(`.photo-cell[data-id="${it.id}"] [data-act="hide"]`);
            return act !== 'hide' || !!it.owner.element.querySelector(`.photo-cell[data-id="${it.id}"] [data-act="hide"]`);
        };
        const act = (act, confirm) => async (i) => {
            const it = this.viewer.items[i];
            if (!can(i, act) || !(await it.owner.perform(it.id, act, confirm))) return;
            // Глаз и поворот просмотр показывает сам (redraw, spin), пересобирать его — только после удаления.
            if (act !== 'delete') return;
            const next = this.items();
            const at = act === 'delete' ? Math.min(i, next.length - 1) : next.findIndex((n) => n.id === it.id);
            this.viewer.refresh(next, at);
        };
        const hidden = (i) => (this.viewer?.items ?? items)[i]?.el.closest('.photo-cell')?.dataset.hidden === '1';
        const lightbox = await openLightbox({
            items, index, download: true,
            actions: [
                // Главное — первым в нижней полосе: у главного звезда залита лаймом, у открытого кадра — контуром (нажать — сделать
                // главным); у скрытого и где главного нет — кнопки нет.
                {
                    name: 'main', icon: 'main-photo', title: 'Сделать главным', bottom: true,
                    iconFor: (i) => { const it = (this.viewer?.items ?? items)[i]; return it?.id && it.owner.isMain(it.id) ? 'main-photo--fill' : 'main-photo'; },
                    shown: (i) => { const it = (this.viewer?.items ?? items)[i]; return !!it?.id && it.owner.canMain(it.id); },
                    activeFor: (i) => { const it = (this.viewer?.items ?? items)[i]; return !!it?.id && it.owner.isMain(it.id); },
                    titleFor: (i) => { const it = (this.viewer?.items ?? items)[i]; return it?.id && it.owner.isMain(it.id) ? 'Главное' : 'Сделать главным'; },
                    run: (i) => {
                        const it = this.viewer.items[i];
                        if (!it.owner.makeMain(it.id)) return;
                        // Кадр встал первым — просмотр пересобирается на нём же.
                        const next = this.items();
                        this.viewer.refresh(next, Math.max(0, next.findIndex((n) => n.id === it.id)));
                    },
                },
                // Глаз показывает состояние: открыт — фото видно, перечёркнут — скрыто.
                { name: 'eye', icon: 'show', title: 'Скрыть', bottom: true, iconFor: (i) => (hidden(i) ? 'hide' : 'show'), titleFor: (i) => (hidden(i) ? 'Показать' : 'Скрыть'), shown: (i) => can(i, 'hide'), run: act('hide') },
                { name: 'rotate', icon: 'rotate', title: 'Повернуть', bottom: true, shown: (i) => can(i, 'rotate'), run: act('rotate') },
                { name: 'trash', icon: 'delete', title: 'Удалить', shown: (i) => can(i, 'delete'), run: act('delete', 'Удалить фото?') },
                // Кадр — на самом деле документ (ПТС снят на столе): в документы машины, его прочтут сами (07.11.2026).
                { name: 'paper', icon: 'document', title: 'Это документ', shown: (i) => !!this.paperUrl((this.viewer?.items ?? items)[i]), run: (i) => this.toPapers(this.viewer.items[i]) },
            ],
            onClose: () => { this.viewer = null; shown = null; },
        });
        if (lightbox) {
            this.viewer = lightbox;
            shown = { lb: lightbox, items: () => this.items() };
        }
    }

    // Адрес «Это документ» у кадра машины: фото продажи (/offers/N/media) и ТС (/cars/N/media), не документы.
    paperUrl(it) {
        const owner = it?.owner;
        if (!it?.id || !owner || owner.collectionValue !== 'photos') return null;
        const m = owner.urlValue.match(/^(\/(?:offers|cars)\/[^/]+)\/media$/);
        return m ? `${m[1]}/as-document` : null;
    }

    // Есть кому показывать (менеджер сделки, держатель гаража — `Offer::fileViewers`) — сразу и спросить (25.11.2026, владелец):
    // «видит» ставит только отметку файла, тихо, без сообщения и уведомления, как переключатель в «Документах».
    async toPapers(it) {
        const url = this.paperUrl(it);
        if (!url) return;
        const viewers = it.owner.viewersValue;
        const answer = viewers
            ? await confirmSheet('Перенести кадр в документы?', { label: `В документы, видит ${viewers}`, alt: { label: 'В документы, скрыто' } })
            : await confirmSheet('Перенести кадр в документы?', { label: 'В документы' });
        if (!answer) return;
        const r = await post(url, { file: `m${it.id}`, ...(viewers && answer === 'ok' ? { managers: '1' } : {}) });
        const data = await r?.json().catch(() => null);
        if (!data?.ok) return;
        window.toast?.(data.toast);
        this.viewer?.close();
        Turbo.visit(location.href, { action: 'replace' });
    }

    showProgress(label, ratio) {
        if (!this.hasProgressTarget) return;
        this.progressTarget.hidden = false;
        this.progressTarget.querySelector('[data-label]').textContent = label;
        this.progressTarget.querySelector('[data-bar]').style.width = `${Math.round(ratio * 100)}%`;
    }

    hideProgress() { if (this.hasProgressTarget) this.progressTarget.hidden = true; }
}

// Глаз пачкой (`wantEye`): адреса кадров машины, у которых есть `…/media/visibility` (предложение, лот закупки, ТС парковки).
const BATCH_EYE = /^\/(offers|cars|purchases\/cars)\/[^/]+\/media$/;
const EYE_WAIT = 300;

const hasFiles = (e) => [...(e.dataTransfer?.types || [])].includes('Files');

// Свой запрос — с меткой, как у запросов Turbo (17.12.2026): живое событие, что он вызвал (`refresh` страницы машины), Turbo у
// автора пропускает (`session.recentRequests`). Иначе каждое нажатие глаза перечитывало и морфило всю страницу CRM у самого
// нажавшего — под просмотром листание дёргалось, а сетка получала состояние сервера посреди нажатий.
function ownRequest() {
    const id = crypto.randomUUID?.() ?? `${Date.now()}-${Math.random().toString(16).slice(2)}`;
    Turbo.session.recentRequests?.add(id);
    return id;
}

// Кадр — картинка или HEIC (у HEIC на Windows и Android тип бывает пустым).
const isImage = (f) => f.type.startsWith('image/') || /\.(heic|heif)$/i.test(f.name);

// Кадр в кэше браузера: по load, decode — только ускорение (в фоновой вкладке он не завершается вовсе).
function preload(src) {
    return new Promise((resolve) => {
        const img = new Image();
        img.onload = () => withTimeout(img.decode().catch(() => {}), 300).then(resolve);
        img.onerror = resolve;
        img.src = src;
    });
}

// Контроллеры узла и его потомков с их значениями — одной строкой для сравнения.
function controllers(root) {
    return [root, ...root.querySelectorAll('[data-controller]')].filter((el) => el.dataset.controller)
        .map((el) => [...el.attributes].filter((a) => a.name === 'data-controller' || a.name.endsWith('-value')).map((a) => `${a.name}=${a.value}`).sort().join(' '))
        .join('|');
}

function withTimeout(promise, ms) {
    return Promise.race([promise, new Promise((r) => setTimeout(r, ms))]);
}

// Звезда главного (`components/ui/star.blade.php`) — для метки, что переезжает на кадр, у которого её не было.
