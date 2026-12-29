import { Controller } from '@hotwired/stimulus';
import * as Turbo from '@hotwired/turbo';

// Фрейм, который перечитывается по живому событию (карточка чата на странице сделки — по `live:chat`): адрес с меткой
// времени, иначе тот же src Turbo не перезагрузит. key/match — перечитывать только своё: сотрудникам приходят сообщения
// всех чатов, и карточка чата сделки в CRM ждёт свою машину (`detail.offer`). every — перечитывать сам раз в столько мс:
// только где события нет и быть не может (QR Сбера на `/pay`: о СБП-оплате Сбер не сообщает, статус спрашивает сервер).
// Не фрейм — перечитывается вся страница морфом: ушло состояние с контроллером (оплачено) — опрос кончился сам.
export default class extends Controller {
    static values = { url: String, key: String, match: String, every: Number };

    connect() {
        if (!this.everyValue) return;
        this.timer = setInterval(() => document.hidden || this.load(), this.everyValue);
        // Вернулись из приложения банка — сразу, не дожидаясь такта.
        this.onVisible = () => document.visibilityState === 'visible' && this.load();
        document.addEventListener('visibilitychange', this.onVisible);
    }

    disconnect() {
        clearInterval(this.timer);
        if (this.onVisible) document.removeEventListener('visibilitychange', this.onVisible);
    }

    load(event) {
        // key/match — только у события; такт `every` (без события) перечитывает без проверки.
        if (this.keyValue && event && String(event.detail?.[this.keyValue] ?? '') !== this.matchValue) return;
        if (this.element.tagName !== 'TURBO-FRAME') return Turbo.visit(this.urlValue, { action: 'replace' });
        this.element.src = this.urlValue + (this.urlValue.includes('?') ? '&' : '?') + 't=' + Date.now();
    }
}
