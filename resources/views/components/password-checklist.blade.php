{{--
    Live password rules: each rule shows as met or not met while the user
    types, before the form is submitted. The rules come from
    App\Support\PasswordRequirements (= what the server validates); the
    server still validates everything again on submit.

    - $for: the id of the new-password input.
    - $confirm: optional id of the confirmation input ("Passwords match").
--}}
@props(['for', 'confirm' => null])

@php($items = \App\Support\PasswordRequirements::checklist())

<ul {{ $attributes->merge(['class' => 'mt-2 space-y-1 text-xs']) }}
    data-password-checklist="{{ $for }}"
    @if ($confirm) data-password-confirm="{{ $confirm }}" @endif
    aria-live="polite"
    data-test="password-checklist">
    @foreach ($items as $item)
        <li class="flex items-center gap-2 text-slate-500"
            data-password-rule="{{ $item['rule'] }}"
            data-state="{{ $item['live'] ? 'pending' : 'info' }}">
            <span class="flex h-4 w-4 shrink-0 items-center justify-center rounded-full border border-slate-300 text-[10px] font-bold leading-none"
                  @if ($item['live']) data-password-rule-icon @endif aria-hidden="true">{{ $item['live'] ? '' : 'i' }}</span>
            <span>{{ $item['label'] }}</span>
            @if ($item['live'])
                <span class="sr-only" data-password-rule-status>not met</span>
            @endif
        </li>
    @endforeach
    @if ($confirm)
        <li class="flex items-center gap-2 text-slate-500" data-password-rule="match" data-state="pending">
            <span class="flex h-4 w-4 shrink-0 items-center justify-center rounded-full border border-slate-300 text-[10px] font-bold leading-none" data-password-rule-icon aria-hidden="true"></span>
            <span>Passwords match</span>
            <span class="sr-only" data-password-rule-status>not met</span>
        </li>
    @endif
</ul>

@include('components.partials.password-tools-script')
