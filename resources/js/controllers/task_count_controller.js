// Счётчик задач в шапке CRM (`x-task.capsule`, 15.12.2026). Сервер рисует числа сразу; живое обновление (`/live/badges`) меняет
// только `<data data-task-capsule>` — здесь цифры сменяются как numericText в iOS: только изменившаяся, старая уходит вверх с
// размытием, новая въезжает снизу (число уменьшилось — наоборот); значок группы подпрыгивает. Группы и галочка — классами капсулы.
// Что сейчас на экране — атрибуты самой капсулы (`data-now`, `data-late`), а не память контроллера: живой морф страницы ставит
// серверные числа на месте, не зовя `srcTargetConnected`, и запомненное устарело бы. Скрытая вкладка — без анимации.
import { Controller } from '@hotwired/stimulus'

const fmt = (n) => (n > 99 ? '99+' : String(n))

export default class extends Controller {
  static targets = ['src', 'late', 'today', 'lateGroup', 'todayGroup']

  srcTargetConnected(el) {
    const cap = this.element
    const now = Number(el.value) || 0
    const late = Math.min(Number(el.dataset.late) || 0, now)
    const was = { now: Number(cap.dataset.now) || 0, late: Number(cap.dataset.late) || 0 }
    if (was.now === now && was.late === late) return
    const today = now - late
    const wasToday = was.now - was.late
    cap.dataset.now = now
    cap.dataset.late = late
    cap.classList.toggle('is-late', late > 0)
    cap.classList.toggle('is-clear', now === 0)
    cap.classList.toggle('no-today', now > 0 && today === 0)
    if (late > 0 && late !== was.late) this.roll(this.lateTarget, late, was.late, this.lateGroupTarget)
    if (today > 0 && today !== wasToday) this.roll(this.todayTarget, today, wasToday, this.todayGroupTarget)
    if (el.dataset.label) cap.setAttribute('aria-label', el.dataset.label)
  }

  // Цифры справа налево: совпала — остаётся, другая — старая уходит, новая въезжает; лишние слева уходят, новые слева въезжают.
  // Уходящие (`is-gone`, `tg-out`) ещё стоят в разметке, пока доигрывают, — их не считаем: два обновления подряд иначе путали места.
  roll(el, value, before, group) {
    const text = fmt(value)
    const live = () => [...el.querySelectorAll(':scope > .tg-ch:not(.is-gone)')]
    const old = live().map((s) => s.querySelector('i:not(.tg-out)')?.textContent ?? '').join('') || el.textContent.trim()
    if (old === text) return
    // Вкладка не видна — число сразу, без анимации: её никто не увидит, а кадры шли бы впустую.
    if (document.hidden) { el.textContent = text; return }
    el.style.setProperty('--tg-dir', value >= before ? 1 : -1)
    let slots = live()
    if (!slots.length) {
      el.textContent = ''
      for (const ch of old) el.append(this.slot(ch, false))
      slots = live()
    }
    const n = Math.max(text.length, old.length)
    for (let i = 1; i <= n; i++) {
      const a = old[old.length - i]
      const b = text[text.length - i]
      const slot = slots[slots.length - i]
      if (a === b) continue
      if (slot && b !== undefined) {
        const gone = slot.querySelector('i:not(.tg-out)')
        if (gone) { gone.className = 'tg-out'; setTimeout(() => gone.remove(), 320) }
        slot.append(this.glyph(b, true))
      } else if (b !== undefined) {
        el.prepend(this.slot(b, true))
      } else if (slot) {
        const gone = slot.querySelector('i:not(.tg-out)')
        if (gone) gone.className = 'tg-out'
        slot.classList.add('is-gone')
        setTimeout(() => slot.remove(), 320)
      }
    }
    group.classList.remove('tg-bump')
    void group.offsetWidth
    group.classList.add('tg-bump')
  }

  slot(ch, animate) {
    const s = document.createElement('span')
    s.className = 'tg-ch'
    s.append(this.glyph(ch, animate))
    return s
  }

  glyph(ch, animate) {
    const g = document.createElement('i')
    if (animate) g.className = 'tg-in'
    g.textContent = ch
    return g
  }
}
