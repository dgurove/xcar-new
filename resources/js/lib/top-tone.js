// Цвет строки состояния под открытым окном (15.12.2026). У иконок, поставленных с 15.12 по 23.12.2026, строка состояния прозрачная (black-translucent), а подложка
// `<dialog>` на iOS под часы не заходит — над затемнением светлела бы полоса. Пока открыто модальное окно, на `<html>` класс
// `top-tone`, а цвет его подложки — в `--top-tone` у слоя стекла `.top-glass` (не у `<html>`: наследуемая переменная на корне пересчитывала бы
// стили всей страницы на каждое открытие). Цвет — переменная `--backdrop` окна (её же цвет у `::backdrop` в app.css): стиль самого
// `::backdrop` из скрипта WebKit может не отдать. Нет переменной (прозрачная подложка) — полоса остаётся стеклом. Одна дверь на все
// окна: обёртка `showModal` и событие `close`. Класс, а не `:has()` у `<html>` (правило «Стили без пересчёта всей страницы»).
const root = document.documentElement

function sync() {
    const open = [...document.querySelectorAll('dialog')].filter((d) => d.matches(':modal'))
    const top = open[open.length - 1]
    const tone = top ? getComputedStyle(top).getPropertyValue('--backdrop').trim() : ''
    if (!tone) { root.classList.remove('top-tone'); return }
    document.querySelector('.top-glass')?.style.setProperty('--top-tone', tone)
    root.classList.add('top-tone')
}

export function watchTopTone() {
    const show = HTMLDialogElement.prototype.showModal
    if (show.topTone) return
    const wrapped = function (...args) {
        const result = show.apply(this, args)
        sync()
        return result
    }
    wrapped.topTone = true
    HTMLDialogElement.prototype.showModal = wrapped
    // `close` не всплывает — ловим на погружении. Окно, которое сняла перерисовка страницы, — на `turbo:load`.
    document.addEventListener('close', () => requestAnimationFrame(sync), true)
    document.addEventListener('turbo:load', sync)
}
