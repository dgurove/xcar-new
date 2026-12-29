// crm.xcar.ru и mail.xcar.ru; чат, оплаты и задачи своими хостами — сотруднику.
import '@oddbird/popover-polyfill';
import { fallback, register } from '../core/stimulus';
import { start } from '../core/start';
import * as kit from '../packs/kit';
import * as staff from '../packs/staff';
import * as crm from '../packs/crm';

register({ ...kit.eager, ...staff.eager, ...crm.eager }, { ...kit.later, ...staff.later, ...crm.later });
fallback(() => import('../packs/site'), () => import('../packs/park'));
start();
