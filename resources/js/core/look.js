// Мелочи вида: тема, шапка при прокрутке, кадры плавно, пилюля на виду.
import { setTheme, paintBar, chosenTheme } from '../theme';
import { scrollBehavior } from '../lib/motion';
import { onScroll as onPageScroll, scrollTop } from '../lib/scroller';

// Якорь на той же странице: плавно и без записи в историю («Смотреть предложения»).
export function inPageAnchors() {
    document.addEventListener('click', (event) => {
        const link = event.target.closest('a[href^="#"]');
        const target = link && link.hash.length > 1 && document.getElementById(decodeURIComponent(link.hash.slice(1)));
        if (!target) return;
        event.preventDefault();
        target.scrollIntoView({ behavior: scrollBehavior(), block: 'start' });
    });
}

// Кадры появляются плавно: незагруженным img — is-loading до load, из кэша — сразу.
export function imageFade() {
    const mark = () => document.querySelectorAll('.card-media img, .photo-cell img, [data-gallery-target="strip"] img').forEach((img) => {
        if (!img.complete) img.classList.add('is-loading');
    });
    document.addEventListener('turbo:load', mark);
    document.addEventListener('turbo:render', mark);
    const done = (event) => event.target.classList?.remove('is-loading');
    document.addEventListener('load', done, true);
    document.addEventListener('error', done, true);
}

// Turbo оборачивает в view transition каждый визит, хотя едут только соседи по списку (data-nav-dir). Перетекание фото
// плитки в кадр галереи (hero) снято 18.11.2026: пара не складывалась никогда (`data-offer-page` стоял не на body), а
// кадр плитки с именем включал переход вида на каждом «плитка → страница» — снимок всего экрана впустую и принудительная
// раскладка на клике (`offsetLeft`). Снимок без анимации не нужен, а в установленном приложении iOS 26–27 вредит: viewport там
// короче экрана на верхний вырез, и снимок таб-бара встаёт по другой высоте — бар подпрыгивает на каждом
// переходе. Turbo спрашивает мету текущей страницы до рендера; новая страница приносит её обратно.
export function transitionsWhenAnimated() {
    document.addEventListener('turbo:visit', () => {
        const animated = 'navDir' in document.documentElement.dataset;
        document.querySelector('meta[name="view-transition"]')?.setAttribute('content', animated ? 'same-origin' : 'none');
    });
}

// Зума в интерфейсе нет (15.10.2026, владелец: «в приложениях не бывает зума»): viewport его запрещает, а touch-action —
// щипок и двойное касание (base/reset.css), но вкладка Safari viewport-запрет не слушает. Жест WebKit отменяется у всей страницы;
// просмотр фото (PhotoSwipe) и документа (docs/zoom.js) масштабируют своё по касаниям, жест им не нужен. Ключ прежней
// плашки замера ?vp=1 стирается: она висела у тех, кто её однажды включил.
export function noZoom() {
    for (const type of ['gesturestart', 'gesturechange', 'gestureend']) document.addEventListener(type, (e) => e.preventDefault(), { passive: false });
    try { localStorage.removeItem('vp'); } catch {}
}

// Пока тема не выбрана руками (cookie нет) — следуем за системой, в том числе на лету; после переходов Turbo сверяем
// цвет строки состояния с классом на <html>.
export function systemTheme() {
    // Выбор, сделанный до cookie, жил в localStorage: переносим его в cookie один раз.
    let saved = null;
    try { saved = localStorage.getItem('theme'); localStorage.removeItem('theme'); } catch {}
    // Экран мог прийти из кэша воркера с прежней темой — cookie важнее.
    const chosen = chosenTheme();
    if (chosen) setTheme(chosen === 'dark', false);
    else if (saved === 'dark' || saved === 'light') setTheme(saved === 'dark');
    else paintBar();
    matchMedia('(prefers-color-scheme: dark)').addEventListener('change', (e) => { if (!chosenTheme()) setTheme(e.matches, false); });
    // Turbo подменяет мету ответом сервера — без cookie там светлая; render идёт и у визита, и у морфа.
    document.addEventListener('turbo:render', paintBar);
}

// Шапка знает, что под ней: is-scrolled — страница сдвинута (волосяная линия). Заголовка экрана в шапке нет — там всегда
// логотип (22.10.2026, владелец).
export function headerState() {
    // Та же метка у стекла под часами: в покое оно не размывает (классом, а не `:has()` по соседу).
    const onScroll = () => {
        const scrolled = scrollTop() > 4;
        document.getElementById('header')?.classList.toggle('is-scrolled', scrolled);
    };
    onPageScroll(onScroll);
    // После отрисовки — следующим кадром: чтение прокрутки прямо в обработчике заставляло браузер разложить новую
    // страницу раньше времени (и ещё раз после остальных обработчиков).
    let frame = 0;
    const later = () => { if (!frame) frame = requestAnimationFrame(() => { frame = 0; onScroll(); }); };
    document.addEventListener('turbo:load', later);
    document.addEventListener('turbo:render', later);
}

// Активная пилюля ленты — в кадре, а не за краем экрана.
export function activePillIntoView() {
    const show = () => document.querySelectorAll('.pills [aria-current], .segment-row [aria-current]').forEach((el) => {
        const row = el.closest('.pills, .segment-row');
        if (!row || row.scrollWidth <= row.clientWidth) return;
        // Уже целиком в кадре (с полем ленты) — не трогаем: иначе первая пилюля прилипает к краю экрана.
        const pad = parseFloat(getComputedStyle(row).paddingLeft) || 0;
        const left = el.offsetLeft - row.offsetLeft, right = left + el.offsetWidth;
        if (left - pad >= row.scrollLeft && right + pad <= row.scrollLeft + row.clientWidth) return;
        row.scrollLeft = left - (row.clientWidth - el.offsetWidth) / 2;
    });
    // Следующим кадром: замер ширины ленты прямо в обработчике загрузки заставлял браузер разложить новую страницу
    // раньше времени (18.11.2026); в кадре раскладка всё равно считается, и пилюля встаёт до отрисовки.
    document.addEventListener('turbo:load', () => requestAnimationFrame(show));
}

// Соседи по списку: «предыдущее» уезжает вправо (как назад), «следующее» — влево;
// data-nav-dir читает CSS переходов, снимается после рендера.
export function neighbourDirection() {
    document.addEventListener('turbo:click', (event) => {
        const rel = event.target.closest('a[rel="prev"], a[rel="next"]')?.rel;
        if (rel) document.documentElement.dataset.navDir = rel;
    });
    document.addEventListener('turbo:load', () => delete document.documentElement.dataset.navDir);
}

// View Transitions роняют промис, когда вкладка скрыта или переход перебит
// следующим: страница при этом в порядке, в консоли этому не место.
export function quietTransitions() {
    window.addEventListener('unhandledrejection', (event) => {
        if (['InvalidStateError', 'AbortError'].includes(event.reason?.name) && /transition/i.test(event.reason?.message || '')) {
            event.preventDefault();
        }
    });
}
