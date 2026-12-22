// Место, где показан документ: просмотр документов (`docs_controller`) и документ рядом с полями (`doc_pane_controller`).
// Держит один открытый вид: новый снимает прежний, опоздавший ответ прежнего не рисуется, поворот помнится у документа.
// Рисует viewer.js — отдельным куском, по первому открытию.
import { store } from '../lib/store';

const EXT = /.\.(?=[a-z0-9]*[a-z])([a-z0-9]{1,5})$/i;
export const extOf = (name) => (name || '').match(EXT)?.[1]?.toLowerCase() || '';

// Документ из ссылки `a[data-doc]` (`x-ui.doc`, `x-ui.file`). ext — без точки; у названия вместо имени файла — `data-doc-ext`.
export function docItem(a, key) {
    let photos = null;
    try { photos = a.dataset.docPhotos ? JSON.parse(a.dataset.docPhotos) : null; } catch {}
    return {
        key, url: a.href, type: a.dataset.doc || '', photos, link: a,
        name: a.dataset.docName || a.title || a.textContent.trim() || 'Файл', file: a.title || '',
        ext: a.dataset.docExt || extOf(a.title) || extOf(a.dataset.docName),
        src: a.dataset.docSrc || null, thread: a.dataset.docThread || null,
    };
}

const turnKey = (item) => `docs:rot:${item.key}`;
export const resetTurn = (item) => store.set(turnKey(item), '0');

export class Stage {
    constructor(host) {
        this.host = host;
        this.token = 0;
        this.view = null;
    }

    // hooks: info и count зовутся, только пока документ открыт; file(File) — всегда: скачанное пригодится «Поделиться».
    async show(item, { info = () => {}, count = () => {}, file = () => {} } = {}) {
        this.clear();
        const token = this.token;
        const mine = (fn) => (...args) => { if (token === this.token) fn(...args); };
        const box = document.createElement('div');
        box.className = 'docs-view';
        this.host.replaceChildren(box);
        const { render } = await import('./viewer.js');
        if (token !== this.token) return;
        const view = await render(box, item, {
            info: mine(info), count: mine(count), file,
            retry: mine(() => this.show(item, { info, count, file })),
            rotation: Number(store.get(turnKey(item))) || 0,
            rotated: (deg) => store.set(turnKey(item), String(deg)),
        });
        if (token !== this.token) { view?.destroy(); return; }
        this.view = view;
    }

    clear() {
        this.token++;
        this.view?.destroy();
        this.view = null;
    }

    rotate() { this.view?.rotate?.(); }

    print() { this.view?.print?.(); }
}
