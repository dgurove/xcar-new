import { Controller } from '@hotwired/stimulus';
import { onMorphAttribute } from '../../lib/morph-guard';

// «Ход сделки ›» (01.12.2026, владелец: «шаги сделки отображал бы только предыдущий, текущий и следующий, остальные скрывал; заголовок
// „Ход сделки“ кликабельным со стрелочкой — раскрывать и скрывать остальные; и в редакторе сделки, и в окошке, и в парковке, и в
// логистике»). Карточка с путём (`x-ui.card fold`): у шагов `.steps` дальше соседей текущего — `data-far` (CSS их прячет, пока карточка
// не `is-open`), у последнего видимого перед скрытыми — `data-end` (линия вниз не тянется); ничего не идёт — видны три последних.
// Без карточки (логистика, парковка) — обёртка `x-ui.steps-fold` с заголовком «Ход вывоза ›», «Ход дела ›».
// «6 из 9» — где сейчас, у заголовка. Живой морф раскрытое не сворачивает, а разметку шагов он приносит заново — после морфа считаем снова.
const NOW = '.step--current, .step--ask, .step--open';

export default class extends Controller {
    static targets = ['button', 'count', 'menu'];

    connect() {
        this.mark = this.mark.bind(this);
        this.mark();
        addEventListener('turbo:morph', this.mark);
        this.off = onMorphAttribute((e) => {
            const t = e.target;
            const name = e.detail?.attributeName;
            if (t === this.element && name === 'class' && this.open) e.preventDefault();
            else if (this.hasButtonTarget && t === this.buttonTarget && name === 'aria-expanded') e.preventDefault();
            else if ((name === 'data-far' || name === 'data-end') && this.element.contains(t)) e.preventDefault();
        });
    }

    disconnect() {
        removeEventListener('turbo:morph', this.mark);
        this.off?.();
    }

    get open() {
        return this.element.classList.contains('is-open');
    }

    mark() {
        const list = this.element.querySelector('.steps');
        const steps = list ? [...list.children].filter((el) => el.classList.contains('step')) : [];
        // Видны шаги «сейчас» (текущий, вопрос, висящее дело) и их соседи; ничего не идёт — три последних.
        const keep = new Set();
        steps.forEach((s, i) => { if (s.matches(NOW)) [i - 1, i, i + 1].forEach((k) => keep.add(k)); });
        if (!keep.size) for (let i = Math.max(0, steps.length - 3); i < steps.length; i++) keep.add(i);
        let hidden = 0;
        steps.forEach((s, i) => {
            const far = !keep.has(i);
            s.toggleAttribute('data-far', far);
            s.toggleAttribute('data-end', !far && i < steps.length - 1 && !keep.has(i + 1));
            if (far) hidden++;
        });
        const now = steps.findIndex((s) => s.matches(NOW));
        this.element.classList.toggle('steps-fold--whole', hidden === 0);
        if (this.hasCountTarget) this.countTarget.textContent = now >= 0 && hidden ? `${now + 1} из ${steps.length}` : '';
        this.lift(now >= 0 ? steps[now] : null);
    }

    // «⋯» текущего шага — в шапку карточки, в правый угол (01.12.2026, владелец: вместо «4 из 7», а счёт — к заголовку). Разметка
    // шага приходит с сервера с «⋯» внутри; после морфа шапка снова пустая — переносим ещё раз.
    lift(step) {
        if (!this.hasMenuTarget) return;
        const pill = step?.querySelector(':scope .step-head .more-pill');
        const menu = pill?.parentElement;
        if (menu && menu.parentElement !== this.menuTarget) this.menuTarget.replaceChildren(menu);
        else if (!menu && !this.menuTarget.contains(document.activeElement)) this.menuTarget.replaceChildren();
    }

    toggle() {
        if (this.element.classList.contains('steps-fold--whole')) return;
        const open = !this.open;
        this.element.classList.toggle('is-open', open);
        this.buttonTarget.setAttribute('aria-expanded', String(open));
    }
}
