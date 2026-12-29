// Редактор письма: запасное поле, пока Trix не пришёл, и его загрузка заранее.
import { loadTrix } from '../lib/trix';
import { warm } from './stimulus';

// Запасное поле письма (`x-ui.editor`, 04.12.2026): пока Trix не пришёл, пишут в обычный textarea без имени — ввод кладёт текст в
// скрытое поле редактора строками, как Trix (`Template::html`: абзац — `<div>`, строка — `<br>`), сервер не отличает. Начали писать
// (или встали в поле) — `editor-kept`: Trix его уже не подменит. Здесь, в основной сборке: кусок редактора может и не прийти.
export function plainEditor() {
    const esc = (s) => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    const html = (text) => text.trim().split(/\n{2,}/).map((p) => `<div>${p.split('\n').map(esc).join('<br>')}</div>`).join('<div><br></div>');
    const keep = (e) => {
        const area = e.target;
        if (!(area instanceof HTMLTextAreaElement) || !('editorPlain' in area.dataset)) return;
        const box = area.closest('.editor-wait, .editor-kept');
        box?.classList.replace('editor-wait', 'editor-kept');
        if (e.type !== 'input') return;
        const input = box?.querySelector('input[type="hidden"]');
        if (!input) return;
        input.value = html(area.value);
        input.dispatchEvent(new Event('change', { bubbles: true }));
    };
    document.addEventListener('focusin', keep);
    document.addEventListener('input', keep);
    // Trix объявил свои элементы — новые окна письма сразу с ним, без вспышки запасного поля (`.editor-wait` в staff/compose.css).
    customElements.whenDefined('trix-editor').then(() => document.documentElement.classList.add('trix-ready'));
}

// Прогрев редактора там, где пишут письма (CRM, XCAR Mail, парковка; 04.12.2026: кусок редактора пришёл через 16 с после
// «Ответить»): в простое после загрузки — кусок `editor` и Trix, чтобы к нажатию они уже были.
export function warmEditor() {
    if (!document.body.matches('.surface-crm, .surface-park')) return;
    const go = () => { warm('editor'); loadTrix().catch(() => {}); };
    if ('requestIdleCallback' in window) requestIdleCallback(go, { timeout: 4000 }); else setTimeout(go, 1500);
}
