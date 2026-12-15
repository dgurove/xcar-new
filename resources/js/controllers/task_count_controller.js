// Счётчик задач в шапке CRM (`x-task.capsule`, 15.12.2026). Сервер рисует числа сразу; живое обновление (`/live/badges`) меняет
// только `<data data-task-capsule>` — здесь цифры сменяются как numericText в iOS: только изменившаяся, старая уходит вверх с
// размытием, новая въезжает снизу (число уменьшилось — наоборот); значок группы подпрыгивает. Группы и галочка — классами капсулы.
// Что сейчас на экране — атрибуты самой капсулы (`data-now`, `data-late`), а не память контроллера: живой морф страницы ставит
// серверные числа на месте, не зовя `srcTargetConnected`, и запомненное устарело бы. Смена цифр — `lib/numeric-text.js`.
import { Controller } from '@hotwired/stimulus'
import { rollText } from '../lib/numeric-text.js'

const fmt = (n) => (n > 99 ? '99+' : String(n))

export default class extends Controller {
  static targets = ['src', 'late', 'today', 'lateGroup', 'todayGroup', 'link']

  srcTargetConnected(el) {
    const cap = this.element
    const now = Number(el.value) || 0
    const late = Math.min(Number(el.dataset.late) || 0, now)
    const was = { now: Number(cap.dataset.now) || 0, late: Number(cap.dataset.late) || 0 }
    if (was.now === now && was.late === late) return
    // На ПК (`.task-split`) верхняя пилюля — все задачи, на телефоне — сегодняшние без просроченных.
    const split = cap.classList.contains('task-split')
    const today = split ? now : now - late
    const wasToday = split ? was.now : was.now - was.late
    cap.dataset.now = now
    cap.dataset.late = late
    cap.classList.toggle('is-late', late > 0)
    cap.classList.toggle('is-clear', now === 0)
    if (!split) cap.classList.toggle('no-today', now > 0 && today === 0)
    if (late > 0 && late !== was.late) this.roll(this.lateTarget, late, was.late, this.lateGroupTarget)
    if (today > 0 && today !== wasToday) this.roll(this.todayTarget, today, wasToday, this.todayGroupTarget)
    if (el.dataset.label) (this.hasLinkTarget ? this.linkTarget : cap).setAttribute('aria-label', el.dataset.label)
  }

  roll(el, value, before, group) {
    if (!rollText(el, fmt(value), value >= before)) return
    if (document.hidden) return
    group.classList.remove('tg-bump')
    void group.offsetWidth
    group.classList.add('tg-bump')
  }
}
