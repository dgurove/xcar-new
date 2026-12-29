// xcar.ru вошедшему и гостю с перепиской; чат, оплаты и задачи своими хостами — менеджеру и покупателю.
import '@oddbird/popover-polyfill';
import { fallback, register } from '../core/stimulus';
import { start } from '../core/start';
import * as kit from '../packs/kit';
import * as site from '../packs/site';

// Страницы без входа (оплата по ссылке, анкета) открывает и вошедший.
register(
    { ...kit.eager, ...site.eager, ...import.meta.glob('../controllers/guest/*_controller.js', { eager: true }) },
    { ...kit.later, ...site.later, ...import.meta.glob('../controllers/guest/lazy/*_controller.js') },
);
fallback(() => import('../packs/staff'), () => import('../packs/crm'), () => import('../packs/park'));
start();
