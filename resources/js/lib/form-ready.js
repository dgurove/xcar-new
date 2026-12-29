// Кнопка неактивна, пока форма не готова (21.12.2026, владелец: «пока данные не указали — кнопка не активна вместо
// ошибок»; «фикси все»): одна дверь на все формы. Включается сама у формы со своей проверкой (`formCheck`, `data-check`), где
// есть родное обязательное поле (`required`), и атрибутом `data-ready` — у форм с полями кита (`x-ui.field required` ставит
// `data-rule="filled"`, атрибута `required` у него нет). Кнопки отправки бледнеют (`.is-off`,
// `aria-disabled`), нажатие на бледную ничего не шлёт и ставит курсор в первое неготовое поле — без красного и текста.
// Готовность поля — `fieldReady`: `required` не пустое (радио — выбран вариант), почта — вида адреса, `data-rule` — по
// правилу (`filled` — не пусто, для полей кита без `required`; `word` — фамилия, имя или отчество (буквы, от двух), `person` — два слова, `phone` — 10 цифр, `email`, `day`); `data-required-when="to=other"` — обязательное, только
// когда в форме выбрано `to=other`; `data-pick` — нажатие в поле выбирает этот вариант. Анкета по шагам (`stepper_controller`) берёт ту же `fieldReady` для своего шага.
const RULES = {
    person: (v) => /\S+\s+\S+/u.test(v) && v.trim().length >= 5,
    word: (v) => /^\p{L}[\p{L}\s'’.-]*$/u.test(v.trim()) && v.trim().length >= 2,
    phone: (v) => v.replace(/\D+/g, '').length >= 10,
    email: (v) => /^[^\s@]+@[^\s@]+\.[^\s@]+$/u.test(v.trim()),
    day: (v) => /^\d{4}-\d{2}-\d{2}$/.test(v),
    choice: () => true,
    filled: (v) => v.trim() !== '',
};

function requiredNow(el) {
    const when = el.dataset.requiredWhen;
    if (!when) return el.required || 'rule' in el.dataset;
    const [name, value] = when.split('=');
    return el.form?.querySelector(`input[name="${name}"]:checked`)?.value === value;
}

// Поле, которого человек не видит (скрытая ветка, закрытый блок, чужая закрытая шторка), форму не держит: курсор туда не
// поставить, сервер ответит словами, как раньше. Так же поле, что не нарисовано вовсе (`display: none` стилем): 22.12.2026 в
// форме письма поле ссылки панели Trix (`input[name=href][required]`, скрытое) держало «Отправить» бледной — письма не уходили.
// Своя закрытая шторка формы — не скрытое: её поля проверяются, кнопка бледная заранее.
function unseen(el) {
    if (el.closest('[hidden], details:not([open])')) return true;
    const dialog = el.closest('dialog:not([open])');
    if (dialog) return !dialog.contains(el.form);
    return el.type !== 'hidden' && !el.getClientRects().length;
}

export function fieldReady(el) {
    if (el.disabled || unseen(el)) return true;
    if (el.type === 'checkbox') return !requiredNow(el) || el.checked;
    const rule = el.dataset.rule;
    if (el.type === 'radio') {
        if (!requiredNow(el)) return true;
        return Boolean((el.form ?? el.closest('form'))?.querySelector(`input[name="${el.name}"]:checked`));
    }
    const value = el.value ?? '';
    if (value.trim() === '') return !requiredNow(el);
    if (rule && RULES[rule]) return RULES[rule](value);
    if (el.type === 'email') return RULES.email(value);
    return true;
}

// Поля формы — её `elements`, а не всё, что лежит внутри разметки: отвязанные `form="form-free"` (панель Trix, «+ Новый …»
// шторки людей — `formFree` в `core/forms.js`) форме не принадлежат, а привязанные снаружи `form=` (цены и метки редактора) — её.
// 22.12.2026 дверь брала поля по вложенности и держала «Отправить» письма отвязанным полем ссылки Trix.
const RULED = ['input', 'textarea', 'select'].flatMap((tag) => [`${tag}[required]`, `${tag}[data-rule]`, `${tag}[data-required-when]`]).join(', ');
const NATIVE = 'input[required], textarea[required], select[required]';
const own = (root, selector) => {
    const form = root instanceof HTMLFormElement ? root : root.closest?.('form');
    const pool = root instanceof HTMLFormElement ? [...root.elements] : [...root.querySelectorAll('input, textarea, select')];
    return pool.filter((el) => el.matches?.(selector) && (!form || el.form === form));
};

export const fieldsOf = (root) => own(root, RULED);

// Форма без `data-ready` (дверь включилась сама по `required`) — только то, что проверил бы браузер: родное `required` у поля,
// которое браузер вообще проверяет (`willValidate`: не скрытое `type=hidden`, не выключенное, не только для чтения), пусто или
// почта не того вида. Правила `data-rule` там не в счёт: их снимают и ставят свои контроллеры (карточка реквизитов в «Данных
// покупателя» гасит обязательность полей ИП и организации), а знают об этом только формы с `data-ready`.
const nativeReady = (el) => el.disabled || !el.willValidate || unseen(el) || !(el.validity.valueMissing || el.validity.typeMismatch);

export const firstNotReady = (root, native = false) => native
    ? own(root, NATIVE).find((el) => !nativeReady(el)) ?? null
    : fieldsOf(root).find((el) => !fieldReady(el)) ?? null;

const isReady = (form) => form instanceof HTMLFormElement && ('ready' in form.dataset || ('check' in form.dataset && own(form, NATIVE).length > 0));
const isNative = (form) => !('ready' in form.dataset);

function update(form) {
    if (!isReady(form)) return;
    const ready = !firstNotReady(form, isNative(form));
    form.querySelectorAll('button[type="submit"]:not([formnovalidate])').forEach((b) => {
        b.classList.toggle('is-off', !ready);
        if (ready) b.removeAttribute('aria-disabled');
        else b.setAttribute('aria-disabled', 'true');
    });
}

export function formReady() {
    const all = () => document.querySelectorAll('form').forEach(update);
    document.addEventListener('turbo:load', all);
    document.addEventListener('turbo:morph', all);
    // Поле, нажатие в которое выбирает вариант (`data-pick="to=other"`: «Другой адрес» в шторке почты).
    document.addEventListener('focusin', (e) => {
        const pick = e.target.dataset?.pick;
        if (!pick) return;
        const [name, value] = pick.split('=');
        const radio = e.target.form?.querySelector(`input[name="${name}"][value="${value}"]`);
        if (radio && !radio.checked) { radio.checked = true; update(e.target.form); }
    });
    const touched = (e) => { const form = e.target.form ?? e.target.closest?.('form'); if (form) update(form); };
    document.addEventListener('input', touched);
    // Шторка открылась, видимость полей сменилась — пересчёт при первом касании формы.
    document.addEventListener('focusin', touched);
    document.addEventListener('pointerdown', touched, true);
    document.addEventListener('change', touched);
    // Бледная кнопка: не отправлять, курсор — в первое неготовое поле. Enter в поле — так же.
    const hold = (form, event) => {
        const field = firstNotReady(form, isNative(form));
        if (!field) return false;
        event.preventDefault();
        event.stopImmediatePropagation();
        if (field.type !== 'hidden' && field.getClientRects().length) field.focus({ preventScroll: false });
        return true;
    };
    document.addEventListener('click', (e) => {
        const button = e.target.closest?.('button[type="submit"]:not([formnovalidate])');
        const form = button?.form;
        if (isReady(form)) hold(form, e);
    }, true);
    document.addEventListener('submit', (e) => { if (isReady(e.target)) hold(e.target, e); }, true);
    // Формы, что пришли позже (отложенные шторки, ответы потоком, фреймы), — сразу бледные. Наблюдатель один на документ,
    // как у `formCheck` (он стоит раньше и уже пометил форму `data-check`).
    document.addEventListener('turbo:frame-load', (e) => e.target.querySelectorAll?.('form').forEach(update));
    new MutationObserver((records) => {
        for (const r of records) r.addedNodes.forEach((node) => {
            if (node.nodeType !== 1) return;
            if (node.tagName === 'FORM') update(node);
            else if (node.firstElementChild) node.querySelectorAll('form').forEach(update);
        });
    }).observe(document.documentElement, { childList: true, subtree: true });
    all();
}
