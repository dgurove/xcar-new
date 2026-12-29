import { Controller } from '@hotwired/stimulus';
import { loadTrix } from '../../../lib/trix';

// Trix без вложений: файлы к письму идут отдельным списком. Сам Trix — отдельным куском (`lib/trix.js`).
// До него в окне стоит запасное поле `textarea[data-editor-plain]` (`x-ui.editor`, 04.12.2026): Trix встаёт на его место, только
// если в нём ещё не писали (`editor-wait`); начали — оно остаётся до конца письма (`editor-kept`, ставит `core/editor.js` `plainEditor`),
// Trix его под пальцем не подменяет. Кусок не пришёл — тоже остаётся оно: страницу не перезагружаем, набранное не теряется.
export default class extends Controller {
    static targets = ['editor'];
    static values = { focus: Boolean };

    async connect() {
        this.block = (e) => e.preventDefault();
        this.editorTarget.addEventListener('trix-file-accept', this.block);
        try { await loadTrix(); } catch { return; }
        const ready = () => {
            if (this.element.classList.contains('editor-kept')) return;
            this.element.querySelector('[data-editor-plain]')?.remove();
            this.element.classList.remove('editor-wait');
            // Кнопка диалога ссылки берёт то же слово, что подсказка панели, — а кнопка называет исход.
            const b = this.editorTarget.toolbarElement?.querySelector('[data-trix-method="setAttribute"]'); if (b) b.value = 'Готово';
            // Ответ на письмо: курсор сразу в начало, над подписью — пиши ответ, не выбираясь из цитаты.
            if (this.focusValue) { (window.focusField ?? ((el) => el.focus()))(this.editorTarget); this.editorTarget.editor?.setSelectedRange([0, 0]); }
        };
        if (this.editorTarget.editor) ready(); else this.editorTarget.addEventListener('trix-initialize', ready, { once: true });
    }

    disconnect() {
        this.editorTarget.removeEventListener('trix-file-accept', this.block);
    }
}
