import { Controller } from '@hotwired/stimulus';

// Часы. until — обратный отсчёт до срока, since — сколько прошло; human — словами
// («только что», «2 мин. назад»), тогда серверный текст остаётся первым кадром.
// Один такт на все таймеры страницы, поправка на часы сервера (live.js читает
// заголовок Date), при возврате из фона — тик сразу. На нуле шлёт timer:done
// (bubbles) — экран закрывает приём сам, не дожидаясь серверного тика. coarse — без секунд, «21 ч 22 мин»: часы этапа
// в строках списков и в шаге пути не тикают секундами; у until — словами «осталось 15 ч 42 мин», в последнюю минуту
// секунды «0:45». word — слово перед отсчётом: «через», пустое — голое число (слово уже стоит рядом или места нет).
// Первый кадр — с сервера той же строкой (Support\Ago::left), чтобы не мигало пустым.
// Текст пишется только у видимых таймеров и только когда он поменялся: в длинном списке таймеры в каждой строке
// (часть — скрытые копии для другой ширины) иначе каждую секунду перекладывали таблицу. Срок «вышел» проверяется у всех.
const timers = new Set();
let interval = null;
const tickAll = () => timers.forEach((t) => t.tick());
const owners = new WeakMap();
const sight = typeof IntersectionObserver === 'function' ? new IntersectionObserver((entries) => entries.forEach((entry) => {
    const timer = owners.get(entry.target);
    if (!timer) return;
    timer.visible = entry.isIntersecting;
    if (timer.visible) timer.tick();
}), { rootMargin: '200px 0px' }) : null;
document.addEventListener('visibilitychange', () => document.visibilityState === 'visible' && tickAll());

export const serverNow = () => Date.now() + (window.clockOffset || 0);

export default class extends Controller {
    static values = { until: String, since: String, done: { type: String, default: 'закрыт' }, human: Boolean, coarse: Boolean, word: { type: String, default: 'осталось' } };
    static classes = ['last'];

    connect() {
        // Переводчик браузера (Chrome, Яндекс, Safari) принимал «12 д 5 ч» за чужой язык и подменял текст («с 5 по 12, но
        // в»), а таймер каждую секунду писал своё обратно — строки прыгали (07.10.2026). Отсчёт не переводится.
        this.element.translate = false;
        this.element.classList.add('notranslate');
        this.finished = false;
        this.text = this.element.textContent;
        this.visible = true; // до первого ответа наблюдателя — как видимый: первый кадр рисуется сразу
        this.tick();
        timers.add(this);
        owners.set(this.element, this);
        sight?.observe(this.element);
        interval ??= setInterval(tickAll, 1000);
    }

    disconnect() {
        timers.delete(this);
        sight?.unobserve(this.element);
        if (!timers.size) { clearInterval(interval); interval = null; }
    }

    // Пишем, только когда отсчёт поменялся, — сверяем со своим последним текстом, а не с DOM: чужая подмена текста
    // (переводчик) не должна запускать перезапись каждую секунду. Пустой — стёр живой морф строки (сервер первым кадром
    // пишет пусто): пишем снова, иначе «просрочено» стояло без срока до следующей перемены.
    write(text) {
        if (!this.visible || (this.text === text && this.element.textContent !== '')) return;
        this.text = text;
        // Правим текстовый узел на месте: это characterData, а не замена детей — наблюдатели документа (core/start.js, ленты, карточка)
        // ждут childList и раз в секунду на каждый таймер не просыпаются (аудит 20.10.2026).
        const node = this.element.firstChild;
        if (node?.nodeType === Node.TEXT_NODE && !node.nextSibling) node.data = text;
        else this.element.textContent = text;
    }

    tick() {
        if (this.hasUntilValue && this.untilValue) {
            const left = Math.floor((new Date(this.untilValue) - serverNow()) / 1000);
            if (left <= 0) {
                this.write(this.doneValue === '-' ? '−' + (this.coarseValue ? this.rough(-left) : this.format(-left)) : this.doneValue);
                if (this.doneValue !== '-' && !this.finished) {
                    this.finished = true;
                    this.dispatch('done', { bubbles: true });
                }
                return;
            }
            if (this.visible) this.element.classList.toggle('is-last', left < 60);
            this.write(this.coarseValue ? this.remaining(left) : this.format(left));
        } else if (this.hasSinceValue && this.sinceValue) {
            const passed = Math.max(0, Math.floor((serverNow() - new Date(this.sinceValue)) / 1000));
            this.write(this.humanValue ? this.human(passed) : this.coarseValue ? this.rough(passed) : this.format(passed));
        }
    }

    format(total) {
        const d = Math.floor(total / 86400), h = Math.floor((total % 86400) / 3600), m = Math.floor((total % 3600) / 60), s = total % 60;
        return d > 0 ? `${d}д ${h}ч` : h > 0 ? `${h}:${String(m).padStart(2, '0')}:${String(s).padStart(2, '0')}` : `${m}:${String(s).padStart(2, '0')}`;
    }

    // Нулевой хвост не пишем: «3ч», а не «3ч 0мин»; слитно, как `Support\Ago` (10.11.2026).
    rough(total) {
        const d = Math.floor(total / 86400), h = Math.floor((total % 86400) / 3600), m = Math.floor((total % 3600) / 60);
        return d > 0 ? (h ? `${d}д ${h}ч` : `${d}д`) : h > 0 ? (m ? `${h}ч ${m}мин` : `${h}ч`) : `${Math.max(1, m)}мин`;
    }

    // Сколько осталось словами; та же строка у сервера — Support\Ago::left.
    remaining(total) {
        const text = total < 60 ? `0:${String(total).padStart(2, '0')}` : this.rough(total);
        return this.wordValue ? `${this.wordValue} ${text}` : text;
    }

    human(seconds) {
        if (seconds < 45) return 'только что';
        const rtf = new Intl.RelativeTimeFormat('ru', { numeric: 'auto' });
        if (seconds < 3600) return rtf.format(-Math.round(seconds / 60), 'minute');
        if (seconds < 86400) return rtf.format(-Math.round(seconds / 3600), 'hour');
        return rtf.format(-Math.round(seconds / 86400), 'day');
    }
}
