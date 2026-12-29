// Гость: вход, приглашение, оплата по ссылке, анкеты и QR, контакты, документы. Кода CRM и кабинета здесь нет: из общего —
// только названное (сторож — `scripts/bundle-lint.mjs`), остальное приходит со сборкой своего приложения после входа.
import '@oddbird/popover-polyfill';
import * as Turbo from '@hotwired/turbo';
import { fallback, idle, register } from '../core/stimulus';
import { confirmSheet } from '../confirm';
import { netGuards } from '../net';
import { telSheet } from '../tel';
import { keyboardInset } from '../keyboard';
import { loadLine } from '../lib/load-line';
import { formReady } from '../lib/form-ready';
import avatarFallback from '../lib/avatar-fallback';
import photoFallback from '../lib/photo-fallback';
import { keepPosition } from '../lib/scroller';
import { watchTopTone } from '../lib/top-tone';
import { visitGuard } from '../lib/visit-guard';
import { focusRing } from '../lib/focus-ring';
import '../core/morph';
import { haptics, pressFeedback } from '../core/press';
import { enterNext, focusInvalid, formCheck } from '../core/forms';
import { cleanLaunchAddress, stalePage } from '../core/fresh';
import { headerState, inPageAnchors, noZoom, quietTransitions, systemTheme, transitionsWhenAnimated } from '../core/look';

register(
    import.meta.glob(['../controllers/guest/*_controller.js', '../controllers/kit/{banner,copy,day_input,digits,field_clear,file,phones,pwa,qr_file,reload,sheet,telegram,theme,timer,toast}_controller.js'], { eager: true }),
    import.meta.glob(['../controllers/guest/lazy/*_controller.js', '../controllers/kit/lazy/{date,passkey}_controller.js']),
);
// Нижняя панель гостю — простые ссылки: памяти разделов, силуэтов и предзагрузки у него нет.
idle('tabbar');
fallback(() => import('../packs/kit'), () => import('../packs/site'));

Turbo.config.drive.progressBarDelay = 400;
Turbo.config.forms.confirm = (message, form, submitter) => (message === '' ? Promise.resolve(true) : confirmSheet(message, { form, submitter }));
loadLine();
visitGuard();
cleanLaunchAddress();
pressFeedback();
inPageAnchors();
netGuards();
focusRing();
focusInvalid();
formCheck();
formReady();
enterNext();
keepPosition();
stalePage();
keyboardInset();
avatarFallback();
photoFallback();
watchTopTone();
document.addEventListener('turbo:before-render', (e) => document.documentElement.classList.toggle('has-shell', e.detail.newBody.classList.contains('app-shell')));
systemTheme();
headerState();
haptics();
telSheet();
transitionsWhenAnimated();
noZoom();
quietTransitions();
// «Слишком много попыток»: срок вышел — страница перечитывается.
document.addEventListener('timer:done', () => setTimeout(() => Turbo.visit(location.href, { action: 'replace' }), 3000));
