import { Controller } from '@hotwired/stimulus';
import { saveFile, warm } from '../../docs/share';
import { IOS } from '../../lib/ios';

// «Скачать» (docs/share.js `saveFile`): на iPhone — лист «Поделиться» с самим файлом, в установленном приложении download
// открывает Quick Look без выхода; на Android и компьютере — обычное скачивание (лист Android не берёт Word и Excel).
// Вешается на ссылку или на GET-форму (галки + кнопка формата). Ссылка на iPhone греет файл при касании — лист открывается
// в том же жесте; форма собирает файл по галкам, её файл качается по нажатию.
export default class extends Controller {
    connect() {
        const link = this.element.tagName === 'A';
        // Ссылка вне iPhone скачивает сама — своим download с именем файла.
        if (!matchMedia('(pointer: coarse)').matches || (link && !IOS)) { this.element.removeAttribute('data-action'); return; }
        if (link) {
            this.onDown = () => warm(this.element.href, this.name()).catch(() => {});
            this.element.addEventListener('pointerdown', this.onDown, { passive: true });
        }
    }

    disconnect() {
        if (this.onDown) this.element.removeEventListener('pointerdown', this.onDown);
    }

    share(event) {
        event.preventDefault();
        const url = this.url(event.submitter);
        if (url) saveFile(url, this.name());
    }

    // Подпись файла, если сервер не назвал его сам.
    name() {
        const el = this.element;
        return el.dataset.fileName || el.dataset.docName || el.title || (el.tagName === 'A' ? el.textContent.trim() : '') || 'Файл';
    }

    // Ссылка — её href; форма — action с полями и нажатой кнопкой.
    url(submitter) {
        const el = this.element;
        if (el.tagName !== 'FORM') return el.href;
        const data = new FormData(el);
        if (submitter?.name) data.append(submitter.name, submitter.value);
        // Кнопке с data-file-any галки не нужны (упрощённая выгрузка — ДЛ и наша цена).
        if (!submitter?.hasAttribute('data-file-any') && el.querySelector('input[type=checkbox]') && !el.querySelector('input[type=checkbox]:checked')) {
            window.toast?.('Не выбрано, что выгружать', 'danger');
            return null;
        }
        // У кнопки может быть свой formaction (акт сверки и Excel из одной формы).
        return (submitter?.hasAttribute('formaction') ? submitter.formAction : el.action).split('?')[0] + '?' + new URLSearchParams(data);
    }
}
