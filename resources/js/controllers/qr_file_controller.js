import { Controller } from '@hotwired/stimulus';

// QR (x-billing.pay-qr, шторка СБП): «Скачать» — файлом, «Отправить» — системный лист с одним файлом. Файл собирается
// из data-URI PNG в `png` (чёрное на белом с полем, `Qr::png`; на экране код — SVG) синхронно: до share() нет ни одного
// await, иначе Safari теряет жест. В share только files — с текстом мессенджеры теряют файл. Листа нет (ПК) — «Отправить»
// прячется.
export default class extends Controller {
    static targets = ['share', 'download'];
    static values = { name: String, main: Boolean, png: String };

    connect() {
        // Листа нет — «Скачать QR» остаётся одна и становится главной, если в шторке нет своей главной.
        if (this.hasShareTarget && !navigator.share) {
            this.shareTarget.hidden = true;
            if (this.mainValue) this.downloadTarget.classList.replace('btn-quiet', 'btn-accent');
        }
    }

    file() {
        const [, data] = this.pngValue.split(',');
        const bytes = Uint8Array.from(atob(data), (c) => c.charCodeAt(0));
        return new File([bytes], this.nameValue, { type: 'image/png' });
    }

    async share() {
        const files = [this.file()];
        if (!navigator.canShare?.({ files })) { this.download(); return; }
        try {
            await navigator.share({ files });
        } catch (e) {
            if (e.name !== 'AbortError') window.toast?.('Лист не открылся, QR можно скачать', 'danger');
        }
    }

    // «Скачать» по устройству: на iPhone в Фото сохраняет только системный лист («Сохранить изображение»), остальным — файлом
    // (Android кладёт его в «Загрузки», галерея его видит; лист «Поделиться» там сохранить в галерею не даёт).
    save() {
        const ios = /iP(hone|ad|od)/.test(navigator.userAgent) || (/Mac/.test(navigator.platform) && navigator.maxTouchPoints > 1);
        if (ios) this.share(); else this.download();
    }

    download() {
        const file = this.file();
        // data-doc="off": иначе ссылку перехватит шторка документов.
        const a = Object.assign(document.createElement('a'), { href: URL.createObjectURL(file), download: file.name });
        a.dataset.doc = 'off';
        document.body.append(a);
        a.click();
        a.remove();
        setTimeout(() => URL.revokeObjectURL(a.href), 10000);
    }
}
