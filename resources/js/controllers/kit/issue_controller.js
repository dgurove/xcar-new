// «Отправить ссылку» на подбор (до 08.12.2026 — «Выставить») (18.11.2026, владелец: «отправляется в чат менеджеру, отображается в сделке и копируется в буфер обмена»).
// Ссылка появляется только после ответа сервера, а писать в буфер можно только на самом нажатии: в буфер кладём обещание
// (ClipboardItem с Promise — Safari и Chrome), оно разрешится ответом. Не вышло — writeText после ответа. Потом — та же страница.
import { Controller } from '@hotwired/stimulus';
import { request } from '../../lib/http';
import { confirmSheet } from '../../confirm';

export default class extends Controller {
    static values = { url: String, title: String, ask: String };

    async issue(event) {
        event.preventDefault();
        if (this.element.disabled) return;
        // О новой цене сделки ещё говорят (`PriceTalk::sendWarning`, 28.12.2026) — переспросить, на какую сумму уходит.
        if (this.askValue && !(await confirmSheet(this.titleValue, { text: this.askValue, label: 'Отправить' }))) return;
        this.element.disabled = true;
        // 422 — отказ словами (поставщик ещё не согласовал, `DealContractController::issueInvoice`).
        const reply = request(this.urlValue, { method: 'POST', statuses: [422] })
            .then((r) => (r ? r.json().then((d) => (r.status === 422 ? { error: d.message } : d)) : null));
        const copied = (async () => {
            try {
                // Нечего класть (отказ, нет связи) — буфер не трогаем: обещание падает, а не пишет пустую строку.
                const blob = reply.then((d) => { if (!d?.copy) throw new Error('nothing'); return new Blob([d.copy], { type: 'text/plain' }); });
                await navigator.clipboard.write([new ClipboardItem({ 'text/plain': blob })]);
                return true;
            } catch {
                const d = await reply;
                try { if (d?.copy) { await navigator.clipboard.writeText(d.copy); return true; } } catch { /* буфер недоступен */ }
                return false;
            }
        })();
        const data = await reply;
        if (!data || data.error) {
            if (data?.error) window.toast?.(data.error, 'danger');
            this.element.disabled = false;
            return;
        }
        const ok = await copied;
        const say = ok ? data.toast : data.toast.replace(' и в буфере', '');
        document.addEventListener('turbo:load', () => window.toast?.(say), { once: true });
        window.Turbo?.visit(location.href, { action: 'replace' });
    }
}
