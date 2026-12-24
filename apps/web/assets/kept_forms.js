const KEY = 'gm-kept-forms';
const SIGNED_OUT = 'gm-signed-out-at';
const MAX_AGE = 15 * 60 * 1000;
const BUTTONS = ['submit', 'button', 'reset', 'image'];
const SECRETS = ['password', 'file'];

/**
 * Keeps what the user entered into the forms of the page in the session storage of the tab, while the page signs in
 * again; restoreForms() puts it back. It keeps no password, no file, no hidden field without data-keep="true", such as
 * the CSRF token, and nothing under data-keep="false". Without an entered value it changes nothing.
 *
 * @param {string} user The principal id of the signed-in user.
 */
export function keepForms(user) {
    const entered = [...document.forms].filter((form) => 'post' === form.getAttribute('method')?.toLowerCase() && isEntered(form));
    if (0 === entered.length) {
        return;
    }
    const forms = entered.map((form) => ({ ...identityOf(form), fields: controlsOf(form).filter(isKept).map(stateOf) }));
    const complete = entered.every((form) => controlsOf(form).filter(isShown).every((control) => isKept(control) || !isEnteredControl(control, form)));
    write({ user, page: currentPage(), keptAt: Date.now(), complete, forms: forms.filter(({ fields }) => fields.length > 0) });
}

/**
 * Puts the kept values back into the forms of the page they were entered on, once and for the same user only, and
 * submits nothing. Says 'restored', 'incomplete' when a value is missing, or null when nothing was kept for the page.
 *
 * @param {string}  user        The principal id of the signed-in user.
 * @param {boolean} isErrorPage Whether an error stands in place of the page, whose forms may show at the next try.
 */
export function restoreForms(user, isErrorPage) {
    const kept = read();
    if (null === kept) {
        return null;
    }
    const here = kept.user === user && kept.page === currentPage();
    if (kept.user === user && (isErrorPage || (!here && !isOld(kept)))) {
        return null;
    }
    forgetForms();
    if (!here) {
        return null;
    }
    if (isOld(kept)) {
        return 'incomplete';
    }

    return kept.forms.map(restoreForm).every(Boolean) && kept.complete ? 'restored' : 'incomplete';
}

/**
 * Drops the values that are too old, on a page that cannot restore them, but not that there were some.
 */
export function dropOldValues() {
    const kept = read();
    if (null !== kept && isOld(kept)) {
        write({ ...kept, forms: [] });
    }
}

export function forgetForms() {
    try {
        sessionStorage.removeItem(KEY);
    } catch {
        // Without a storage nothing was kept.
    }
}

/**
 * Forgets the values kept in this tab, and has every other tab of the browser ignore and delete its own.
 */
export function forgetFormsOfEveryTab() {
    forgetForms();
    try {
        localStorage.setItem(SIGNED_OUT, String(Date.now()));
    } catch {
        // As in forgetForms().
    }
}

function read() {
    try {
        const kept = JSON.parse(sessionStorage.getItem(KEY));
        if (null !== kept && kept.keptAt <= Number(localStorage.getItem(SIGNED_OUT))) {
            forgetForms();

            return null;
        }

        return kept;
    } catch {
        forgetForms();

        return null;
    }
}

function write(kept) {
    try {
        sessionStorage.setItem(KEY, JSON.stringify(kept));
    } catch {
        // A full or disabled storage loses the values, as without this module.
        forgetForms();
    }
}

function isOld(kept) {
    const age = Date.now() - kept.keptAt;

    return !(age >= 0 && age < MAX_AGE);
}

function currentPage() {
    return window.location.pathname + window.location.search;
}

function identityOf(form) {
    return { name: form.getAttribute('name') ?? '', action: new URL(form.getAttribute('action') || window.location.href, window.location.href).pathname };
}

function controlsOf(form) {
    return [...form.elements].filter((control) => control.matches('input, select, textarea') && '' !== control.name && !BUTTONS.includes(control.type));
}

function isShown(control) {
    return 'hidden' !== control.type && !control.disabled;
}

function isKept(control) {
    if (control.disabled || SECRETS.includes(control.type) || null !== control.closest('[data-keep="false"]')) {
        return false;
    }

    return 'hidden' !== control.type || 'true' === control.dataset.keep;
}

function isEntered(form) {
    return controlsOf(form).filter(isShown).some((control) => isEnteredControl(control, form));
}

/**
 * Whether the value may be one of the user: it differs from the rendered one, or web rendered what the user submitted.
 */
function isEnteredControl(control, form) {
    if (SECRETS.includes(control.type)) {
        return '' !== control.value;
    }

    return form.hasAttribute('data-keep-submitted') || isChanged(control);
}

function isChanged(control) {
    if (isCheckable(control)) {
        return control.checked !== control.defaultChecked;
    }
    if (control instanceof HTMLSelectElement) {
        const options = [...control.options];
        const rendered = options.filter((option) => option.defaultSelected);
        // Without a selected option in the markup, a select of one line shows its first enabled one.
        const initial = 0 === rendered.length && !control.multiple ? options.filter((option) => !option.disabled).slice(0, 1) : rendered;

        return options.some((option) => option.selected !== initial.includes(option));
    }

    return control.value !== control.defaultValue;
}

function isCheckable(control) {
    return ['checkbox', 'radio'].includes(control.type);
}

function stateOf(control) {
    if (isCheckable(control)) {
        return { name: control.name, value: control.value, checked: control.checked };
    }
    if (control instanceof HTMLSelectElement) {
        return { name: control.name, selected: [...control.selectedOptions].map((option) => option.value) };
    }

    return { name: control.name, value: control.value };
}

function restoreForm({ name, action, fields }) {
    const form = [...document.forms].find((candidate) => {
        const identity = identityOf(candidate);

        return identity.name === name && identity.action === action;
    });

    if (undefined === form) {
        return false;
    }
    const controls = controlsOf(form).filter(isKept);

    return fields.map((field) => restoreField(controls, field)).every(Boolean);
}

/**
 * Restores the first of the controls that takes the field, and removes it from them: several may share a name.
 */
function restoreField(controls, field) {
    const control = controls.find((candidate) => candidate.name === field.name && ('checked' in field ? isCheckable(candidate) && candidate.value === field.value : !isCheckable(candidate)));
    if (undefined === control || 'selected' in field !== control instanceof HTMLSelectElement) {
        return false;
    }
    controls.splice(controls.indexOf(control), 1);
    if ('checked' in field) {
        control.checked = field.checked;

        return true;
    }
    if ('selected' in field) {
        const options = [...control.options];
        if (!field.selected.every((value) => options.some((option) => option.value === value && !option.disabled))) {
            return false;
        }
        for (const option of options) {
            option.selected = field.selected.includes(option.value);
        }

        return true;
    }
    control.value = field.value;

    return control.value === field.value;
}
