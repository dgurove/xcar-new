// Смена числа как numericText в iOS (15.12.2026 — счётчик задач, 16.12.2026 — и счётчики кнопок шапки ПК): только изменившаяся
// цифра, старая уходит вверх с размытием, новая въезжает снизу (число уменьшилось — наоборот). Слоты — `.tg-ch` с `<i>`, вид и
// анимация — `.tg-ch` в `kit/task.css`. Скрытая вкладка — без анимации: её никто не увидит, а кадры шли бы впустую.

// Цифры справа налево: совпала — остаётся, другая — старая уходит, новая въезжает; лишние слева уходят, новые слева въезжают.
// Уходящие (`is-gone`, `tg-out`) ещё стоят в разметке, пока доигрывают, — их не считаем: два обновления подряд иначе путали места.
// Вернёт, сменилось ли число.
export function rollText(el, text, up) {
  const live = () => [...el.querySelectorAll(':scope > .tg-ch:not(.is-gone)')]
  const old = live().map((s) => s.querySelector('i:not(.tg-out)')?.textContent ?? '').join('') || el.textContent.trim()
  if (old === text) return false
  if (document.hidden) { el.textContent = text; return true }
  el.style.setProperty('--tg-dir', up ? 1 : -1)
  let slots = live()
  if (!slots.length) {
    el.textContent = ''
    for (const ch of old) el.append(slot(ch, false))
    slots = live()
  }
  const n = Math.max(text.length, old.length)
  for (let i = 1; i <= n; i++) {
    const a = old[old.length - i]
    const b = text[text.length - i]
    const s = slots[slots.length - i]
    if (a === b) continue
    if (s && b !== undefined) {
      const gone = s.querySelector('i:not(.tg-out)')
      if (gone) { gone.className = 'tg-out'; setTimeout(() => gone.remove(), 320) }
      s.append(glyph(b, true))
    } else if (b !== undefined) {
      el.prepend(slot(b, true))
    } else if (s) {
      const gone = s.querySelector('i:not(.tg-out)')
      if (gone) gone.className = 'tg-out'
      s.classList.add('is-gone')
      setTimeout(() => s.remove(), 320)
    }
  }
  return true
}

// Бейдж кнопки (`x-ui.badge`: обёртка `data-badge`, внутри `.badge` или пусто) новой разметкой с сервера. В рядах шапки ПК число,
// что было и осталось, катится; появился или пропал бейдж, другие места (таб-бар, пилюли) — разметка как есть.
export function setBadge(wrap, html) {
  const old = wrap.querySelector(':scope > .badge')
  if (old && wrap.closest('.header-row')) {
    const t = document.createElement('template')
    t.innerHTML = html
    const fresh = t.content.querySelector('.badge')
    if (fresh && t.content.childElementCount === 1) {
      const text = fresh.textContent.trim()
      rollText(old, text, num(text) >= num(old.textContent))
      return
    }
  }
  if (wrap.innerHTML !== html) wrap.innerHTML = html
}

const num = (s) => Number(String(s).replace(/\D/g, '')) || 0

function slot(ch, animate) {
  const s = document.createElement('span')
  s.className = 'tg-ch'
  s.append(glyph(ch, animate))
  return s
}

function glyph(ch, animate) {
  const g = document.createElement('i')
  if (animate) g.className = 'tg-in'
  g.textContent = ch
  return g
}
