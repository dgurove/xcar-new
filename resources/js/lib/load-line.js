// Полоса загрузки — в капсуле таб-бара (16.12.2026, владелец: «зелёная полоска проходит непонятно на что опираясь»; выбрал
// «как Safari в iOS 26»): шапка стала прозрачной, и полоса Turbo под ней висела посреди содержимого. Теперь линия бежит по
// нижнему краю парящей капсулы и обрезается её скруглением; на ПК таб-бара нет — по нижнему краю текущей капсулы раздела
// в шапке (белым по лайму). Нет ни того, ни другого (Chat, Mail, Pay, окно во фрейме) — линии нет: там силуэты и «Сохраняем…».
// Под силуэтом раздела линия тоже бежит: силуэт неподвижный, ход загрузки — только здесь.
// Ход и показ считает сам Turbo (`progressBarDelay`, подтягивание) — у его полосы подменены только show / setValue / hide,
// родная скрыта в kit/status.css.
import * as Turbo from '@hotwired/turbo';

export function loadLine() {
    const bar = Turbo.session?.adapter?.progressBar;
    if (!bar) return;
    let line = null;

    const host = () => {
        const tabbar = document.getElementById('tabbar');
        if (tabbar && tabbar.offsetParent !== null && getComputedStyle(tabbar).visibility !== 'hidden') return tabbar;
        return document.querySelector('.header .header-btn[aria-current="page"]');
    };
    const place = () => {
        const into = host();
        if (!into) { line?.remove(); return null; }
        if (!line) {
            line = document.createElement('i');
            line.className = 'load-line';
            line.setAttribute('aria-hidden', 'true');
        }
        if (line.parentElement !== into) into.append(line);
        return line;
    };

    const { show, setValue, hide } = bar;
    bar.show = function () {
        show.call(this);
        const node = place();
        if (!node) return;
        node.style.setProperty('--progress', (0.1 + this.value * 0.9).toFixed(3));
        requestAnimationFrame(() => node.classList.add('is-on'));
    };
    bar.setValue = function (value) {
        setValue.call(this, value);
        line?.style.setProperty('--progress', (0.1 + value * 0.9).toFixed(3));
    };
    bar.hide = function () {
        hide.call(this);
        if (!line) return;
        line.style.setProperty('--progress', '1');
        line.classList.remove('is-on');
    };
}
