{{--
    Previous / next navigation for students (App\Support\LessonNavigation).
    $nav: previous, next, courseUrl, isLast, certificate.
    Stacked full-width buttons on phones; titles are truncated, never wrapped.

    Buttons use only the PathWise palette: purple primary for the main
    action (Next, or "Back to course" on the last item), white outlined
    secondary otherwise (Previous, certificate, standalone assignment).

    Each action appears once: "Previous: …" on the left; on the right
    "Next: …" when there is a next item, otherwise ONE "Back to course".
    Pages hide their own "Back to course" when this nav shows it
    (App\Support\LessonNavigation::showsCourseLink()).
--}}
@php
    $btnBase = 'inline-flex min-h-12 w-full items-center gap-2 rounded-xl px-4 py-2.5 text-sm font-semibold transition sm:w-auto sm:max-w-xs';
    // Only the PathWise palette: purple primary for the main action, white outlined secondary otherwise.
    $btnPrimary = 'sad-btn-primary bg-violet-600 text-white hover:bg-violet-700';
    $btnSecondary = 'border border-slate-200 bg-white text-slate-600 hover:border-violet-200 hover:text-violet-700';
@endphp

<nav aria-label="Lesson navigation" class="mt-6 flex flex-col gap-3 border-t border-slate-100 pt-5 sm:flex-row sm:items-center sm:justify-between" data-test="lesson-nav">

    <div class="flex flex-col gap-3 sm:flex-row sm:items-center">
        @if ($nav['previous'])
            <a href="{{ $nav['previous']['url'] }}" title="{{ $nav['previous']['title'] }}" data-test="lesson-nav-previous"
               class="{{ $btnBase }} {{ $btnSecondary }} justify-start">
                <span aria-hidden="true" class="shrink-0">←</span>
                <span class="min-w-0 truncate">Previous: {{ $nav['previous']['title'] }}</span>
            </a>
        @endif
    </div>

    <div class="flex flex-col gap-3 sm:flex-row sm:items-center">
        @if ($nav['next'] && $nav['next']['locked'])
            <span aria-disabled="true" title="{{ $nav['next']['reason'] }}" data-test="lesson-nav-next-locked"
                  class="{{ $btnBase }} cursor-not-allowed justify-between border border-slate-200 bg-slate-50 text-slate-400">
                <span class="min-w-0">
                    <span class="block truncate">Next: {{ $nav['next']['title'] }}</span>
                    <span class="block truncate text-xs font-medium">{{ $nav['next']['reason'] }}</span>
                </span>
                <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="5" y="11" width="14" height="10" rx="2"></rect><path d="M8 11V7a4 4 0 0 1 8 0v4"></path></svg>
            </span>
        @elseif ($nav['next'])
            <a href="{{ $nav['next']['url'] }}" title="{{ $nav['next']['title'] }}" data-test="lesson-nav-next" data-next-lesson
               class="{{ $btnBase }} {{ $btnPrimary }} justify-between">
                <span class="min-w-0 truncate">Next: {{ $nav['next']['title'] }}</span>
                <span aria-hidden="true" class="shrink-0">→</span>
            </a>
        @else
            @if ($nav['certificate'])
                <a href="{{ $nav['certificate']['url'] }}" data-test="lesson-nav-certificate"
                   class="{{ $btnBase }} {{ $btnSecondary }} justify-center">
                    <span class="truncate">{{ $nav['certificate']['label'] }}</span>
                </a>
            @endif
            <a href="{{ $nav['courseUrl'] }}" data-test="lesson-nav-finish"
               class="{{ $btnBase }} justify-center {{ $nav['isLast'] ? $btnPrimary : $btnSecondary }}">
                <span class="truncate">Back to course</span>
            </a>
        @endif
    </div>

</nav>
