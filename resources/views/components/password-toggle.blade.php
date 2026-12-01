{{--
    Show/hide button for a plain password <input>. Put the input and this
    component in a "relative" wrapper and give the input right padding
    (pr-12). Flux inputs use their own "viewable" toggle instead.

    - $for: the id of the password input.
--}}
@props(['for'])

<button type="button"
        class="absolute inset-y-0 right-0 flex w-11 items-center justify-center rounded-r-xl text-slate-400 transition hover:text-violet-600 focus:outline-none focus-visible:text-violet-600 focus-visible:ring-2 focus-visible:ring-violet-500/40"
        data-password-toggle="{{ $for }}"
        aria-controls="{{ $for }}"
        aria-pressed="false"
        aria-label="Show password"
        title="Show password">
    <svg data-password-toggle-show class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>
    <svg data-password-toggle-hide class="hidden h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 19c-6.5 0-10-7-10-7a18.5 18.5 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c6.5 0 10 7 10 7a18.5 18.5 0 0 1-2.16 3.19M14.12 14.12a3 3 0 1 1-4.24-4.24"/><path d="M2 2l20 20"/></svg>
</button>

@include('components.partials.password-tools-script')
