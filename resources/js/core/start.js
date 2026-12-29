// Запуск приложения вошедшего: оболочка (Turbo делает из серверных страниц приложение) и общие сторожа. Гостю — `entries/guest.js`.
import * as Turbo from '@hotwired/turbo';
import { touchPrefetch } from '../touch-prefetch';
import { confirmSheet } from '../confirm';
import { deferredSheets } from '../lib/deferred-sheets';
import { netGuards } from '../net';
import { netProbe } from '../lib/net-probe';
import { shareWatch } from '../lib/share-watch';
import { priceGuard, schemeGuard, vatGuard } from '../price-guard';
import { live, refreshPage } from '../live';
import '../flip';
import { longPressMenu } from '../longpress';
import { telSheet } from '../tel';
import { keyboardInset } from '../keyboard';
import { actionRoom } from '../lib/action-room';
import { watchTopTone } from '../lib/top-tone';
import { loadLine } from '../lib/load-line';
import { keepPosition, quietHover } from '../lib/scroller';
import { keepPush } from '../push-sync';
import { formReady } from '../lib/form-ready';
import avatarFallback from '../lib/avatar-fallback';
import photoFallback from '../lib/photo-fallback';
import { perf, watchDetailLayout } from '../lib/perf';
import { sections } from '../lib/sections';
import { visitGuard } from '../lib/visit-guard';
import { shape } from '../lib/shape';
import { updating } from '../lib/updating';
import { focusRing } from '../lib/focus-ring';
import './streams';
import './morph';
import { calmLongPress, haptics, pressFeedback } from './press';
import { enterNext, focusInvalid, formCheck, formFree } from './forms';
import { plainEditor, warmEditor } from './editor';
import { cleanLaunchAddress, freshness, keepSideScroll, lazyInSnapshot, relaunchScroll, stalePage } from './fresh';
import { activePillIntoView, headerState, imageFade, inPageAnchors, neighbourDirection, noZoom, quietTransitions, systemTheme, transitionsWhenAnimated } from './look';
import { noticeSeen, offerRead, timerDone } from './seen';

export function start() {
    // Полоса — только у долгих визитов: с префетчем на touchstart быстрые укладываются в 400 мс.
    Turbo.config.drive.progressBarDelay = 400;
    // Сама полоса — линией по нижнему краю капсулы таб-бара, на ПК — текущей капсулы раздела (`lib/load-line.js`).
    loadLine();
    // data-turbo-confirm — своей шторкой, не системным диалогом.
    // Пустой data-turbo-confirm у кнопки — «без подтверждения», даже если оно стоит на форме (сохранить поля ТС в форме шага).
    Turbo.config.forms.confirm = (message, form, submitter) => (message === '' ? Promise.resolve(true) : confirmSheet(message, { form, submitter }));

    // Порядок важен: сторожа переходов — раньше тех, кто по ним рисует.
    touchPrefetch();
    perf();
    watchDetailLayout();
    visitGuard();
    sections({ onStale: () => refreshPage() });
    cleanLaunchAddress();
    shape();
    pressFeedback();
    calmLongPress();
    inPageAnchors();
    netGuards();
    netProbe();
    shareWatch();
    priceGuard();
    vatGuard();
    schemeGuard();
    live();
    updating();
    focusRing();
    imageFade();
    freshness();
    keepSideScroll();
    lazyInSnapshot();
    keepPush();
    focusInvalid();
    formCheck();
    // Кнопка неактивна, пока форма не готова (`form[data-ready]`, 21.12.2026).
    formReady();
    formFree();
    plainEditor();
    warmEditor();
    enterNext();
    relaunchScroll();
    keepPosition();
    quietHover();
    stalePage();
    keyboardInset();
    avatarFallback();
    photoFallback();
    actionRoom();
    deferredSheets();
    watchTopTone();
    // Экран приложения (`x-ui.shell`) — классом у `<html>` (`has-shell`, ставит и сервер в `x-ui.layout`): `:has()` у корня пересчитывал бы
    // стили страницы на каждую вставку узла. Turbo меняет только `<body>` — класс переставляется до отрисовки нового.
    document.addEventListener('turbo:before-render', (e) => document.documentElement.classList.toggle('has-shell', e.detail.newBody.classList.contains('app-shell')));
    systemTheme();
    headerState();
    activePillIntoView();
    haptics();
    neighbourDirection();
    noticeSeen();
    offerRead();
    longPressMenu();
    // Номер телефона — окошко «Скопировать / Позвонить» вместо звонка сразу (11.11.2026, `tel.js`).
    telSheet();
    timerDone();
    transitionsWhenAnimated();
    noZoom();
    quietTransitions();
}
