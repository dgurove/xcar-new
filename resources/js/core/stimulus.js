// Stimulus: контроллеры из папок сборки, ленивые — по мере надобности, чужие — запасным путём.
import { Application } from '@hotwired/stimulus';
import { csrf } from '../lib/http';
import { reloadForBuild } from '../reload-guard';

export const application = Application.start();
window.Stimulus = application;

// Outlets в проекте нет ни у одного контроллера, а Stimulus на каждое подключение контроллера перебирает все модули
// (их полтораста) и все подключённые контексты — дважды (18.11.2026, профиль «назад» в список плиток: 143 мс на телефоне).
// Пока outlets никто не объявил, наблюдатель за ними не заводится; объявит — работает как в библиотеке. Класса
// наблюдателя Stimulus наружу не отдаёт — прототип берётся у первого подключённого контроллера.
(function quietOutlets() {
    let modules = -1;
    let used = false;
    const anyOutlets = () => {
        const all = application.router.modules;
        if (all.length !== modules) { modules = all.length; used = all.some((m) => (m.definition.controllerConstructor.outlets ?? []).length > 0); }
        return used;
    };
    const patch = () => {
        const proto = Object.getPrototypeOf(application.router.contexts[0]?.outletObserver ?? null);
        if (!proto?.start) return false;
        const { start, refresh } = proto;
        proto.start = function () { if (anyOutlets()) start.call(this); else this.started = true; };
        proto.refresh = function () { if (anyOutlets()) refresh.call(this); };
        return true;
    };
    const tryPatch = () => { if (patch()) document.removeEventListener('turbo:load', tryPatch); };
    document.addEventListener('turbo:load', tryPatch);
})();

// Папка решает, кому уходит контроллер (`controllers/<приложение>`); в `lazy/` — отдельными кусками, грузятся, когда на странице
// появился их data-controller. Сразу, не куском: «Кому показывать» (19.10.2026, шторка открывалась раньше куска и была пустой),
// галерея (22.10.2026, кадр открывался голой картинкой во весь экран без выхода), чат и черновик его поля (21.12.2026, на плохой
// связи кусок не пришёл — скрепка и «Отправить» молчали). Кусок не пришёл — окно берёт новую сборку (reloadForBuild).
const controllerName = (path) => path.match(/\/([\w-]+)_controller\.js$/)[1].replace(/_/g, '-');
const known = new Set();
const lazy = new Map();
const packs = [];

const add = (name, module) => { known.add(name); application.register(name, module.default); };

/** Контроллеры сборки: `eager` — сразу, по имени, `later` — кусками. */
export function register(eager, later = {}) {
    const names = Object.entries(eager).map(([path, module]) => [controllerName(path), module]).sort(([a], [b]) => (a < b ? -1 : 1));
    for (const [name, module] of names) add(name, module);
    for (const [path, load] of Object.entries(later)) { lazy.set(controllerName(path), load); known.add(controllerName(path)); }
    loadLazy(document.documentElement);
    new MutationObserver((records) => {
        for (const r of records) {
            if (r.type === 'attributes') loadLazy(r.target);
            else r.addedNodes.forEach((node) => node.nodeType === 1 && loadLazy(node));
        }
    }).observe(document.documentElement, { childList: true, subtree: true, attributes: true, attributeFilter: ['data-controller'] });
}

/** Контроллер общей обёртки, которому на этих экранах делать нечего: не грузить и не считать потерянным. */
export function idle(...names) { names.forEach((name) => known.add(name)); }

/** Запасной путь: на экране контроллер из чужой папки — догрузить её целиком и сообщить (`/client/failed`), а не молчать. */
export function fallback(...loads) { packs.push(...loads); }

const loadLazy = (root) => {
    for (const [name, load] of lazy) {
        const selector = `[data-controller~="${name}"]`;
        if (!root.matches?.(selector) && !root.querySelector?.(selector)) continue;
        lazy.delete(name);
        // Редактор письма без своего куска не ломается — пишут в запасное поле (`x-ui.editor`); перезагрузка стёрла бы набранное.
        load().then((module) => application.register(name, module.default)).catch(() => {
            lazy.set(name, load);
            if (name !== 'editor' && !reloadForBuild()) chunkLost();
        });
    }
    if (packs.length) later();
};

// Чужие ищем по всей странице одним разом, когда она встала, а не на каждый вставленный узел.
let waiting = 0;
const later = () => { waiting ||= setTimeout(() => { waiting = 0; foreign(); }, 300); };
let asked = false;
const foreign = () => {
    if (asked || !packs.length) return;
    const names = [...document.querySelectorAll('[data-controller]')].flatMap((node) => node.dataset.controller.split(/\s+/));
    const lost = [...new Set(names)].filter((name) => name && !known.has(name));
    if (!lost.length) return;
    asked = true;
    const body = { _token: csrf(), kind: 'bundle', url: location.pathname, frame: lost.join(' ').slice(0, 60) };
    navigator.sendBeacon?.('/client/failed', new Blob([JSON.stringify(body)], { type: 'application/json' }));
    Promise.all(packs.map((load) => load())).then((all) => {
        for (const { eager, later } of all) {
            for (const [path, module] of Object.entries(eager)) if (!known.has(controllerName(path))) add(controllerName(path), module);
            for (const [path, load] of Object.entries(later)) if (!known.has(controllerName(path))) { known.add(controllerName(path)); lazy.set(controllerName(path), load); }
        }
        packs.length = 0;
        loadLazy(document.documentElement);
    }).catch(() => { asked = false; });
};

/** Взять ленивый контроллер заранее (редактор письма — в простое). */
export function warm(name) {
    const load = lazy.get(name);
    if (!load) return;
    lazy.delete(name);
    load().then((module) => application.register(name, module.default)).catch(() => lazy.set(name, load));
}

// Кусок не пришёл, а окно не перезагрузилось (раз в 30 с, петля) — тостом, раз на сеанс: молча мёртвые кнопки хуже.
let warned = false;
const chunkLost = () => {
    if (warned) return;
    warned = true;
    window.toast?.('Не загрузилось, нужно закрыть приложение и открыть снова', 'danger');
};
