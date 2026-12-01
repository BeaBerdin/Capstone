/*
 * PathWise dialogs: our own modal in place of the browser's alert(),
 * confirm() and prompt() boxes (panel revision). Loaded on every page that
 * uses partials/head (resources/js/app.js).
 *
 * Script API (each returns a Promise):
 *   pwDialog.confirm(message, { title, confirmText, cancelText, tone }) -> boolean
 *   pwDialog.alert(message, { title, confirmText, tone })               -> undefined
 *   pwDialog.prompt(message, { title, confirmText, placeholder, value,
 *                              multiline, minLength, minLengthMessage,
 *                              optional (an empty answer is allowed),
 *                              readonly })                              -> string | null
 *   tone: 'primary' (default), 'danger' or 'success'.
 *
 * Markup API (no script needed):
 *   <form data-confirm="Delete this lesson?" data-confirm-tone="danger">
 *   <button data-confirm="..."> / <a data-confirm="...">
 *   Optional: data-confirm-title, data-confirm-button.
 * The action only runs after the user presses the confirm button. It works
 * with plain forms, links and Livewire (wire:click) buttons.
 */

const TONES = {
    primary: { button: 'bg-violet-600 hover:bg-violet-700 focus-visible:ring-violet-500/40', icon: 'bg-violet-100 text-violet-600', glyph: '?' },
    danger: { button: 'bg-rose-600 hover:bg-rose-700 focus-visible:ring-rose-500/40', icon: 'bg-rose-100 text-rose-600', glyph: '!' },
    success: { button: 'bg-emerald-600 hover:bg-emerald-700 focus-visible:ring-emerald-500/40', icon: 'bg-emerald-100 text-emerald-600', glyph: '✓' },
};

let queue = Promise.resolve();

function element(tag, className, text) {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined) node.textContent = text;
    return node;
}

/** Builds and shows one modal; resolves with the result when it closes. */
function open(kind, message, options = {}) {
    const tone = TONES[options.tone] ? options.tone : 'primary';
    const dialog = element('dialog', 'pw-dialog m-auto w-[min(28rem,calc(100vw-2rem))] rounded-2xl border border-slate-200 bg-white p-0 text-left shadow-2xl backdrop:bg-slate-900/40');
    dialog.setAttribute('data-pw-dialog', kind);
    dialog.setAttribute('aria-modal', 'true');

    const form = element('form', 'space-y-4 p-6');
    form.method = 'dialog';
    form.noValidate = true;

    const header = element('div', 'flex items-start gap-3');
    const icon = element('span', 'flex h-9 w-9 shrink-0 items-center justify-center rounded-full text-base font-bold ' + TONES[tone].icon, TONES[tone].glyph);
    icon.setAttribute('aria-hidden', 'true');
    const texts = element('div', 'min-w-0 flex-1');
    const titleId = 'pw-dialog-title-' + Math.random().toString(36).slice(2);
    const title = element('h2', 'text-lg font-bold text-slate-900', options.title || (kind === 'alert' ? 'PathWise' : kind === 'prompt' ? 'Enter a value' : 'Please confirm'));
    title.id = titleId;
    dialog.setAttribute('aria-labelledby', titleId);
    const body = element('div', 'mt-1 whitespace-pre-line text-sm leading-6 text-slate-600');
    if (options.html instanceof Node) body.appendChild(options.html); else body.textContent = message || '';
    body.setAttribute('data-pw-dialog-message', '');
    texts.append(title, body);
    header.append(icon, texts);
    form.appendChild(header);

    let field = null;
    let error = null;
    if (kind === 'prompt') {
        field = options.multiline ? element('textarea', 'block w-full rounded-lg border border-slate-200 px-3 py-2 text-sm text-slate-800 focus:border-violet-500 focus:outline-none focus:ring-2 focus:ring-violet-500/30')
            : element('input', 'block h-10 w-full rounded-lg border border-slate-200 px-3 text-sm text-slate-800 focus:border-violet-500 focus:outline-none focus:ring-2 focus:ring-violet-500/30');
        if (options.multiline) field.rows = 4;
        field.value = options.value || '';
        if (options.placeholder) field.placeholder = options.placeholder;
        if (options.readonly) field.readOnly = true;
        if (options.maxLength) field.maxLength = options.maxLength;
        field.setAttribute('aria-labelledby', titleId);
        field.setAttribute('data-pw-dialog-input', '');
        error = element('p', 'hidden text-xs font-medium text-rose-600');
        error.setAttribute('role', 'alert');
        form.append(field, error);
    }

    const actions = element('div', 'flex justify-end gap-2 pt-2');
    let cancel = null;
    if (kind !== 'alert') {
        cancel = element('button', 'h-10 rounded-lg border border-slate-200 px-4 text-sm font-semibold text-slate-600 hover:bg-slate-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-slate-300', options.cancelText || 'Cancel');
        cancel.type = 'button';
        cancel.setAttribute('data-pw-dialog-cancel', '');
        actions.appendChild(cancel);
    }
    const ok = element('button', 'h-10 rounded-lg px-4 text-sm font-semibold text-white focus:outline-none focus-visible:ring-2 ' + TONES[tone].button,
        options.confirmText || (kind === 'alert' ? 'OK' : kind === 'prompt' ? 'Submit' : 'Confirm'));
    ok.type = 'submit';
    ok.setAttribute('data-pw-dialog-confirm', '');
    actions.appendChild(ok);
    form.appendChild(actions);
    dialog.appendChild(form);

    return new Promise(resolve => {
        let result = kind === 'confirm' ? false : kind === 'prompt' ? null : undefined;

        form.addEventListener('submit', event => {
            if (kind === 'prompt' && !options.readonly) {
                const value = field.value.trim();
                const min = options.minLength || 0;
                if (!(options.optional && value.length === 0) && value.length < Math.max(min, 1)) {
                    event.preventDefault();
                    error.textContent = options.minLengthMessage || (min > 1 ? `Please write at least ${min} characters.` : 'Please enter a value.');
                    error.classList.remove('hidden');
                    field.setAttribute('aria-invalid', 'true');
                    field.focus();
                    return;
                }
                result = value;
            } else if (kind === 'prompt') {
                result = field.value;
            } else if (kind === 'confirm') {
                result = true;
            }
        });
        cancel?.addEventListener('click', () => dialog.close());
        // Esc or the cancel button leaves the default result (false / null).
        dialog.addEventListener('close', () => {
            dialog.remove();
            resolve(result);
        });

        document.body.appendChild(dialog);
        dialog.showModal();
        if (field) {
            field.focus();
            if (options.readonly) field.select();
        } else {
            (tone === 'danger' && cancel ? cancel : ok).focus();
        }
    });
}

/** One modal at a time: later calls wait for the earlier ones to close. */
function enqueue(kind, message, options) {
    const next = queue.then(() => open(kind, message, options));
    queue = next.catch(() => {});
    return next;
}

const pwDialog = {
    confirm: (message, options) => enqueue('confirm', message, options),
    alert: (message, options) => enqueue('alert', message, options),
    prompt: (message, options) => enqueue('prompt', message, options),
};
window.pwDialog = pwDialog;

function optionsFrom(node) {
    return {
        title: node.dataset.confirmTitle,
        confirmText: node.dataset.confirmButton,
        tone: node.dataset.confirmTone,
    };
}

// Forms: <form data-confirm="...">. Capture phase, so it runs before any
// other submit handler; the confirmed re-submit passes straight through.
document.addEventListener('submit', event => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-confirm')) return;
    if (form.dataset.pwConfirmed === '1') {
        delete form.dataset.pwConfirmed;
        return;
    }

    event.preventDefault();
    event.stopImmediatePropagation();
    const submitter = event.submitter;
    pwDialog.confirm(form.dataset.confirm, optionsFrom(form)).then(confirmed => {
        if (!confirmed || !form.isConnected) return;
        form.dataset.pwConfirmed = '1';
        if (submitter && submitter.form === form) form.requestSubmit(submitter); else form.requestSubmit();
    });
}, true);

// Buttons and links: <button data-confirm="..."> / <a data-confirm="...">.
document.addEventListener('click', event => {
    const trigger = event.target.closest?.('[data-confirm]:not(form)');
    if (!trigger) return;
    if (trigger.dataset.pwConfirmed === '1') {
        delete trigger.dataset.pwConfirmed;
        return;
    }

    event.preventDefault();
    event.stopImmediatePropagation();
    pwDialog.confirm(trigger.dataset.confirm, optionsFrom(trigger)).then(confirmed => {
        if (!confirmed || !trigger.isConnected) return;
        trigger.dataset.pwConfirmed = '1';
        trigger.click();
    });
}, true);

export default pwDialog;
