{{--
    One shared script for <x-password-toggle> and <x-password-checklist>.
    It uses event delegation on the document, so it also works on Livewire
    pages and after wire:navigate; the window flag keeps it from being
    registered twice.
--}}
@once
<script>
(function () {
    if (window.__pathwisePasswordTools) { return; }
    window.__pathwisePasswordTools = true;

    var tests = {
        mixed: function (v) { return /\p{Ll}/u.test(v) && /\p{Lu}/u.test(v); },
        letters: function (v) { return /\p{L}/u.test(v); },
        numbers: function (v) { return /\p{N}/u.test(v); },
        symbols: function (v) { return /[\p{Z}\p{S}\p{P}]/u.test(v); }
    };

    function setState(item, state) {
        item.setAttribute('data-state', state);
        var icon = item.querySelector('[data-password-rule-icon]');
        var status = item.querySelector('[data-password-rule-status]');
        item.classList.remove('text-slate-500', 'text-emerald-700', 'text-rose-600');
        if (icon) { icon.classList.remove('border-slate-300', 'border-emerald-500', 'bg-emerald-500', 'text-white', 'border-rose-400', 'text-rose-500'); }

        if (state === 'passed') {
            item.classList.add('text-emerald-700');
            if (icon) { icon.classList.add('border-emerald-500', 'bg-emerald-500', 'text-white'); icon.textContent = '✓'; }
            if (status) { status.textContent = 'met'; }
        } else if (state === 'failed') {
            item.classList.add('text-rose-600');
            if (icon) { icon.classList.add('border-rose-400', 'text-rose-500'); icon.textContent = '✕'; }
            if (status) { status.textContent = 'not met'; }
        } else {
            item.classList.add('text-slate-500');
            if (icon) { icon.classList.add('border-slate-300'); icon.textContent = ''; }
            if (status) { status.textContent = 'not met'; }
        }
    }

    function evaluate(list) {
        var input = document.getElementById(list.getAttribute('data-password-checklist'));
        if (!input) { return; }
        var value = input.value || '';
        var confirmId = list.getAttribute('data-password-confirm');
        var confirm = confirmId ? document.getElementById(confirmId) : null;

        list.querySelectorAll('[data-password-rule]').forEach(function (item) {
            var rule = item.getAttribute('data-password-rule');
            if (rule === 'uncompromised') { return; }

            var passed;
            if (rule === 'match') {
                var other = confirm ? (confirm.value || '') : '';
                if (other === '') { setState(item, 'pending'); return; }
                passed = value !== '' && other === value;
            } else if (rule.indexOf('min:') === 0) {
                passed = Array.from(value).length >= parseInt(rule.slice(4), 10);
            } else {
                passed = tests[rule] ? tests[rule](value) : false;
            }

            setState(item, passed ? 'passed' : (value === '' ? 'pending' : 'failed'));
        });
    }

    function evaluateFor(id) {
        document.querySelectorAll('[data-password-checklist]').forEach(function (list) {
            if (list.getAttribute('data-password-checklist') === id || list.getAttribute('data-password-confirm') === id) {
                evaluate(list);
            }
        });
    }

    document.addEventListener('input', function (event) {
        if (event.target && event.target.id) { evaluateFor(event.target.id); }
    });

    document.addEventListener('click', function (event) {
        var button = event.target.closest ? event.target.closest('[data-password-toggle]') : null;
        if (!button) { return; }
        var input = document.getElementById(button.getAttribute('data-password-toggle'));
        if (!input) { return; }

        var show = input.type === 'password';
        input.type = show ? 'text' : 'password';
        button.setAttribute('aria-pressed', show ? 'true' : 'false');
        button.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
        button.setAttribute('title', show ? 'Hide password' : 'Show password');
        button.querySelector('[data-password-toggle-show]').classList.toggle('hidden', show);
        button.querySelector('[data-password-toggle-hide]').classList.toggle('hidden', !show);
    });

    function evaluateAll() {
        document.querySelectorAll('[data-password-checklist]').forEach(evaluate);
    }
    document.addEventListener('DOMContentLoaded', evaluateAll);
    document.addEventListener('livewire:navigated', evaluateAll);
    // Values restored by the browser (back button, autofill) are checked too.
    window.addEventListener('pageshow', evaluateAll);
})();
</script>
@endonce
