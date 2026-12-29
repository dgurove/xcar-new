// logistics.xcar.ru.
import '@oddbird/popover-polyfill';
import { fallback, register } from '../core/stimulus';
import { start } from '../core/start';
import * as kit from '../packs/kit';
import * as staff from '../packs/staff';

register({ ...kit.eager, ...staff.eager }, { ...kit.later, ...staff.later });
fallback(() => import('../packs/crm'), () => import('../packs/site'), () => import('../packs/park'));
start();
