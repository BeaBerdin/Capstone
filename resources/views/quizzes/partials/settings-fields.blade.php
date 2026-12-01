{{--
    Quiz Settings: questions per page, maximum attempts and grading method.
    Shared by the teacher Quiz Builder and the Admin/Super Admin quiz form,
    so both show the same labels, options and explanations
    (App\Support\QuizSettings validates them the same way).

    - $quiz: the quiz being edited, or null when creating one.
    - $fieldClass: the builder's own field class (e.g. "sad-field").
    - $disabled: true when the quiz cannot be modified (read-only view).

    The hidden legacy "latest" grading is never offered. A legacy quiz shows
    no selected grading method, so a visible choice is required to save;
    until then it keeps grading by the latest attempt.

    Questions per page works the same way: only 1, 5 or 10 are offered (5 is
    preselected for a new quiz). "All" is a hidden legacy value; a legacy
    quiz shows no selection, so a choice is required to save.
--}}
@php
    $quiz = $quiz ?? null;
    $fieldClass = $fieldClass ?? 'sad-field';
    $disabled = $disabled ?? false;
    $legacyGrading = $quiz?->exists && $quiz->usesLegacyGrading();

    $legacyPerPage = $quiz?->exists && $quiz->usesLegacyQuestionsPerPage();
    $selectedPerPage = (string) old('questions_per_page', $quiz?->exists
        ? ($legacyPerPage ? '' : $quiz->questions_per_page)
        : \App\Support\QuizSettings::DEFAULT_QUESTIONS_PER_PAGE);
    $selectedAttempts = (string) old('max_attempts', $quiz?->max_attempts);
    $selectedGrading = (string) old('grading_method', $legacyGrading ? '' : ($quiz?->grading_method ?? ''));
    // New and older quizzes: submit the saved answers (the default).
    $selectedTimeout = (string) old('timeout_behavior', $quiz?->exists ? $quiz->timeoutBehavior() : \App\Models\Quiz::TIMEOUT_AUTO_SUBMIT);
@endphp

<div class="space-y-5" data-test="quiz-settings-fields">
    <div class="grid grid-cols-1 gap-5 sm:grid-cols-2">
        <div>
            <label for="questions_per_page" class="block text-sm font-semibold text-slate-800">Questions per page</label>
            <select id="questions_per_page" name="questions_per_page" class="{{ $fieldClass }} mt-2.5" @disabled($disabled)>
                @if ($selectedPerPage === '')
                    <option value="" selected disabled>Choose…</option>
                @endif
                @foreach (\App\Support\QuizSettings::QUESTIONS_PER_PAGE as $count)
                    <option value="{{ $count }}" @selected($selectedPerPage === (string) $count)>{{ $count }}</option>
                @endforeach
            </select>
            @error('questions_per_page')
                <p class="mt-1.5 text-xs font-medium text-rose-600" role="alert">{{ $message }}</p>
            @else
                @if ($legacyPerPage)
                    <p class="mt-1.5 text-xs font-medium text-amber-700" data-test="legacy-per-page-note">This quiz currently shows all questions on one page. Choose 1, 5 or 10 to save changes.</p>
                @else
                    <p class="mt-1.5 text-xs text-slate-500">Students see this many questions at a time.</p>
                @endif
            @enderror
        </div>

        <div>
            <label for="max_attempts" class="block text-sm font-semibold text-slate-800">Maximum attempts</label>
            <select id="max_attempts" name="max_attempts" class="{{ $fieldClass }} mt-2.5" @disabled($disabled)>
                <option value="" @selected($selectedAttempts === '')>Unlimited</option>
                @for ($count = 1; $count <= \App\Support\QuizSettings::MAX_ATTEMPTS; $count++)
                    <option value="{{ $count }}" @selected($selectedAttempts === (string) $count)>{{ $count }}</option>
                @endfor
            </select>
            @error('max_attempts')
                <p class="mt-1.5 text-xs font-medium text-rose-600">{{ $message }}</p>
            @else
                <p class="mt-1.5 text-xs text-slate-500">Only submitted attempts count.</p>
            @enderror
        </div>
    </div>

    <fieldset>
        <legend class="block text-sm font-semibold text-slate-800">
            Grading method <span class="text-red-500">*</span>
        </legend>

        @if ($legacyGrading)
            <p class="mt-2 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs leading-5 text-amber-800" data-test="legacy-grading-note">
                This quiz currently uses the student's latest attempt, as it did before grading methods were added.
                Choose Highest, Average or Lowest to save changes; until you save a choice, the latest attempt is still used.
            </p>
        @endif

        <div class="mt-2.5 grid grid-cols-1 gap-3 sm:grid-cols-3">
            @foreach (\App\Support\QuizSettings::GRADING_METHODS as $method => $option)
                <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-slate-200 bg-white px-4 py-3 transition hover:border-violet-200 has-[:checked]:border-violet-400 has-[:checked]:bg-violet-50">
                    <input type="radio" name="grading_method" value="{{ $method }}"
                           class="mt-0.5 border-slate-300 text-violet-600 focus:ring-violet-500"
                           @checked($selectedGrading === $method) @disabled($disabled)>
                    <span>
                        <span class="block text-sm font-semibold text-slate-800">{{ $option['label'] }}</span>
                        <span class="mt-0.5 block text-xs leading-5 text-slate-500">{{ $option['description'] }}</span>
                        @if (! empty($option['warning']))
                            <span class="mt-1 block text-xs font-medium leading-5 text-amber-700" data-test="grading-warning-{{ $method }}">{{ $option['warning'] }}</span>
                        @endif
                    </span>
                </label>
            @endforeach
        </div>

        @error('grading_method')
            <p class="mt-1.5 text-xs font-medium text-rose-600" role="alert">{{ $message }}</p>
        @enderror
    </fieldset>

    <fieldset>
        <legend class="block text-sm font-semibold text-slate-800">When time runs out</legend>
        <p class="mt-1 text-xs text-slate-500">Applies only when the quiz has a time limit. Answers are saved while the student works.</p>

        <div class="mt-2.5 grid grid-cols-1 gap-3 sm:grid-cols-2">
            @foreach (\App\Support\QuizSettings::TIMEOUT_BEHAVIORS as $behavior => $option)
                <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-slate-200 bg-white px-4 py-3 transition hover:border-violet-200 has-[:checked]:border-violet-400 has-[:checked]:bg-violet-50">
                    <input type="radio" name="timeout_behavior" value="{{ $behavior }}"
                           class="mt-0.5 border-slate-300 text-violet-600 focus:ring-violet-500"
                           @checked($selectedTimeout === $behavior) @disabled($disabled)>
                    <span>
                        <span class="block text-sm font-semibold text-slate-800">{{ $option['label'] }}</span>
                        <span class="mt-0.5 block text-xs leading-5 text-slate-500">{{ $option['description'] }}</span>
                    </span>
                </label>
            @endforeach
        </div>

        @error('timeout_behavior')
            <p class="mt-1.5 text-xs font-medium text-rose-600" role="alert">{{ $message }}</p>
        @enderror
    </fieldset>
</div>
