// Панель документа справа на ПК (`.side-pane`): просмотр документов и документ рядом с полями — одна ширина на двоих (`docs:w`),
// тянут за левый край. Пределы у каждой свои — их держит `set`.
import { store } from './store';

export const paneWidth = () => Number(store.get('docs:w')) || innerWidth * .44;

// Нажатие на край: set(ширина) на каждом шаге возвращает принятую ширину, done — отпустили.
export function dragEdge(e, from, set, done = () => {}) {
    if (e.button !== 0) return;
    e.preventDefault();
    const edge = e.currentTarget, x0 = e.clientX, root = document.documentElement;
    let width = from;
    // Захват: указатель над рамкой документа иначе ушёл бы в неё.
    edge.setPointerCapture?.(e.pointerId);
    root.classList.add('pane-resizing');
    const move = (m) => { width = set(from + x0 - m.clientX); };
    const up = () => {
        edge.removeEventListener('pointermove', move);
        edge.removeEventListener('pointerup', up);
        edge.removeEventListener('pointercancel', up);
        root.classList.remove('pane-resizing');
        store.set('docs:w', String(width));
        done();
    };
    edge.addEventListener('pointermove', move);
    edge.addEventListener('pointerup', up);
    edge.addEventListener('pointercancel', up);
}
