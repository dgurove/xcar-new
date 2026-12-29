// park.xcar.ru.
import '@oddbird/popover-polyfill';
import { fallback, register } from '../core/stimulus';
import { start } from '../core/start';
import * as kit from '../packs/kit';
import * as staff from '../packs/staff';
import * as park from '../packs/park';

register({ ...kit.eager, ...staff.eager, ...park.eager }, { ...kit.later, ...staff.later, ...park.later });
fallback(() => import('../packs/crm'), () => import('../packs/site'));
start();
