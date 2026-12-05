# SberPay Web SDK 0.8.2

`@sber-ecom-core/sberpay-widget` из пакета Сбера, файлы `dist/index.js` и `dist/_commonjsHelpers-10dfc225.js` без правок.

- Пакет: https://cdn-app.sberdevices.ru/misc/0.0.0/assets/sberpay/sberpay-widget-0.8.2.tgz
- sha256 пакета: `f8ca1400b8249968edbc48c0e16f81e72c00473a2fb3bdb89b1506e4b13ed842` (сверено 05.12.2026)
- Документация: https://developers.sber.ru/docs/ru/sberpay-sdk/web/integration

`createWidget(env).open({ bankInvoiceId, backUrl })` читает настройки с emoplati.ru и уводит страницу на platiecom.ru
(`window.location.assign`), обратно — на `backUrl` с `state` и `bankInvoiceId`. Грузится только по «Оплатить» с SberPay
(`pay_controller`). Новая версия — тот же путь: скачать, сверить sha256 с документацией Сбера, заменить оба файла.
