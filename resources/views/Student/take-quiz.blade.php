<x-layouts::app :title="$quiz->title">
@include('partials.soft3d')

{{--
    Student - Take Quiz
    Controller: QuizController@take (shows the quiz) and @submit (grades it).

    Time limit (Manuscript Table 13: time_limit_minutes):
    - A timed attempt is stored in the database (App\Support\QuizAttempts):
      $secondsRemaining comes from its fixed deadline, so refreshing, another
      tab or clearing cookies does not reset the timer.
    - Answers are autosaved while the student works and restored on refresh.
    - When the countdown reaches zero the answers are submitted automatically
      (timed_out=1). If the student never comes back, the attempt is
      finalized on their next quiz or course page load (or by the scheduler):
      the saved answers are graded, or 0% is recorded, per the quiz setting.
--}}

@php
    $secondsRemaining = $secondsRemaining ?? null;
    $hasTimeLimit = $secondsRemaining !== null;
    $questionCount = $quiz->questions->count();

    // Attempts (QuizController@take). Opening this page never uses one.
    $grade = $grade ?? null;
    $attemptsUsed = $attemptsUsed ?? 0;
    $attemptLimit = $attemptLimit ?? null;
    $attemptsExhausted = $attemptsExhausted ?? false;
    // Average/Lowest: retakes close once the grade is a pass (QuizGrade).
    $retakeClosed = ($retakeClosed ?? false) && ! $attemptsExhausted;
    $attemptToken = $attemptToken ?? null;
    // Timed attempts: answers saved so far, and what happens at 0:00.
    $savedAnswers = $savedAnswers ?? [];
    $timeoutBehavior = $timeoutBehavior ?? null;

    // Questions per page: null = all on one page (unchanged for existing
    // quizzes). chunk() keeps each question's position for its number.
    $perPage = (int) $quiz->questions_per_page;
    $questionPages = $perPage > 0
        ? $quiz->questions->values()->chunk($perPage)
        : collect([$quiz->questions->values()]);
    $pageCount = $questionPages->count();

    $gradingNote = match ($quiz->gradingMethod()) {
        \App\Models\Quiz::GRADING_HIGHEST => 'Your grade is your highest score across your submitted attempts.',
        \App\Models\Quiz::GRADING_AVERAGE => 'Your grade is the average of your scores across your submitted attempts.',
        \App\Models\Quiz::GRADING_LOWEST => 'Your grade is your lowest score across your submitted attempts.',
        default => null,
    };
@endphp

<div class="sad-page min-h-screen">
<main class="px-4 py-6 sm:px-6 lg:px-8 lg:py-8">
<div class="mx-auto w-full max-w-3xl space-y-6">

    {{-- HEADER --}}
    <x-pw.form-header
        :crumbs="[$quiz->course->title => route('student.learn.course', $quiz->course), $quiz->title => null]"
        :title="$quiz->title"
        :subtitle="$quiz->course->title"
        :back-url="\App\Support\LessonNavigation::showsCourseLink($lessonNav ?? null) ? null : route('student.learn.course', $quiz->course)"
        back-label="Back to course"
        :required="false"
    />

    @if($quiz->description)
        <p class="whitespace-pre-line text-sm text-slate-600">{{ $quiz->description }}</p>
    @endif

    {{-- MESSAGES --}}
    @if(session('error'))
        <div class="rounded-2xl border border-rose-200 bg-rose-50 px-5 py-4 text-sm font-medium text-rose-700" role="alert">
            {{ session('error') }}
        </div>
    @endif

    @if(session('success'))
        <div class="rounded-2xl border border-emerald-200 bg-emerald-50 px-5 py-4 text-sm font-medium text-emerald-700" role="status">
            {{ session('success') }}
        </div>
    @endif

    {{-- QUIZ DETAILS --}}
    <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
        <div class="sad-card p-4">
            <p class="text-xs font-semibold text-slate-500">Passing score</p>
            <p class="mt-1 text-xl font-bold text-slate-900">{{ $quiz->passing_score }}%</p>
        </div>

        <div class="sad-card p-4">
            <p class="text-xs font-semibold text-slate-500">Questions</p>
            <p class="mt-1 text-xl font-bold text-slate-900">{{ $questionCount }}</p>
        </div>

        <div class="sad-card p-4">
            <p class="text-xs font-semibold text-slate-500">Time limit</p>
            <p class="mt-1 text-xl font-bold text-slate-900">
                {{ $quiz->time_limit_minutes ? $quiz->time_limit_minutes . ' min' : 'None' }}
            </p>
        </div>
    </div>

    {{-- ATTEMPTS (only for a quiz with a limit) and GRADING METHOD --}}
    @if($attemptLimit !== null || $gradingNote)
        <div class="sad-card space-y-1.5 p-4" data-test="quiz-attempts">
            @if($attemptLimit !== null)
                @if($attemptsExhausted || $retakeClosed)
                    <p class="text-sm font-semibold text-slate-900">
                        Attempts used: {{ $attemptsUsed }} of {{ $attemptLimit }}
                    </p>
                @else
                    <p class="text-sm font-semibold text-slate-900">
                        Attempt {{ $attemptsUsed + 1 }} of {{ $attemptLimit }}
                    </p>
                    <p class="text-xs text-slate-500">
                        {{ $attemptsUsed }} used, {{ $attemptLimit - $attemptsUsed }} remaining including this one.
                        Opening or refreshing this page does not use an attempt; submitting does.
                    </p>
                @endif
            @endif

            @if($gradingNote)
                <p class="text-xs text-slate-500">{{ $gradingNote }}</p>
            @endif
        </div>
    @endif

    {{-- COUNTDOWN (stays visible while scrolling) --}}
    @if($hasTimeLimit)
        <div
            id="quizTimer"
            class="sticky top-2 z-20 flex items-center justify-between gap-3 rounded-2xl border border-violet-200 bg-violet-50/95 px-4 py-3 shadow-sm backdrop-blur"
            aria-live="polite"
        >
            <span class="text-sm font-semibold text-violet-800">
                Time remaining
            </span>

            <span id="quizTimerValue" class="font-mono text-lg font-bold text-violet-800">
                {{ sprintf('%02d:%02d', intdiv($secondsRemaining, 60), $secondsRemaining % 60) }}
            </span>
        </div>

        <p class="-mt-3 flex flex-wrap items-center justify-between gap-2 px-1 text-xs text-slate-500" data-test="timeout-notice">
            <span>
                @if($timeoutBehavior === \App\Models\Quiz::TIMEOUT_ZERO)
                    When time runs out, this attempt is recorded as 0%. Submit before the timer ends.
                @else
                    When time runs out, your saved answers are submitted automatically.
                @endif
                Refreshing or closing this page does not stop the timer.
            </span>
            <span id="quizAutosaveStatus" class="font-medium text-slate-500" aria-live="polite">Answers are saved as you go.</span>
        </p>
    @endif

    {{-- QUESTIONS --}}
    @if($retakeClosed)

        {{-- Passed an Average/Lowest quiz: no form, no timer. --}}
        <div class="sad-card space-y-2 p-6" role="status" data-test="quiz-retake-closed">
            <p class="text-base font-bold text-slate-900">You passed this quiz</p>
            <p class="text-sm text-slate-600">
                This quiz is graded by your {{ $quiz->gradingMethod() === \App\Models\Quiz::GRADING_AVERAGE ? 'average' : 'lowest' }} score,
                so it closes to retakes once you pass. Your passing grade is kept.
            </p>
            @if($grade)
                <p class="text-sm text-slate-600">
                    Your quiz grade ({{ strtolower($grade->scoreLabel) }}):
                    <span class="font-semibold text-emerald-700">{{ number_format($grade->percentage, 1) }}% — Passed</span>
                </p>
            @endif
        </div>

    @elseif($attemptsExhausted)

        {{-- No attempts left: no form, no timer. --}}
        <div class="sad-card space-y-2 p-6" role="status" data-test="quiz-no-attempts">
            <p class="text-base font-bold text-slate-900">No attempts left</p>
            <p class="text-sm text-slate-600">
                You have used all {{ $attemptLimit }} {{ \Illuminate\Support\Str::plural('attempt', $attemptLimit) }} for this quiz, so you cannot take it again.
            </p>
            @if($grade)
                <p class="text-sm text-slate-600">
                    Your quiz grade ({{ strtolower($grade->scoreLabel) }}):
                    <span class="font-semibold {{ $grade->passed() ? 'text-emerald-700' : 'text-rose-700' }}">
                        {{ number_format($grade->percentage, 1) }}% — {{ $grade->passed() ? 'Passed' : 'Not passed' }}
                    </span>
                </p>
            @endif
            <p class="text-xs text-slate-500">Contact your teacher if you think you need another attempt.</p>
        </div>

    @elseif($questionCount === 0)

        <div class="sad-card p-6 text-center text-sm text-slate-500">
            This quiz has no questions yet.
        </div>

    @else

        <form
            id="quizForm"
            action="{{ route('student.quiz.submit', $quiz) }}"
            method="POST"
            class="space-y-4"
            @if($hasTimeLimit) data-autosave-url="{{ route('student.quiz.autosave', $quiz) }}" @endif
        >
            @csrf
            @if($attemptToken)
                <input type="hidden" name="attempt_token" value="{{ $attemptToken }}">
            @endif
            @if($hasTimeLimit)
                {{-- Set to 1 by the countdown at 0:00. --}}
                <input type="hidden" name="timed_out" value="0" id="quizTimedOut">
            @endif

            {{--
                One form for every page: moving between pages only shows and
                hides groups, so answers on other pages stay in the form and
                are all submitted (including by the timer). Without
                JavaScript every page stays visible.
            --}}
            @foreach($questionPages as $pageQuestions)
            <div class="space-y-4" data-quiz-page="{{ $loop->iteration }}">
            @foreach($pageQuestions as $questionIndex => $question)

                <fieldset class="sad-card p-5 sm:p-6">

                    <legend class="sr-only">Question {{ $questionIndex + 1 }}</legend>

                    <p class="flex gap-3 font-semibold text-slate-900">
                        <span class="sad-section-icon shrink-0 text-xs" aria-hidden="true">{{ $questionIndex + 1 }}</span>
                        <span class="pt-1">{{ $question->question }}</span>
                    </p>

                    <div class="mt-4 space-y-2">

                        @foreach(['A' => $question->option_a, 'B' => $question->option_b, 'C' => $question->option_c, 'D' => $question->option_d] as $letter => $optionText)

                            {{-- Options C and D are optional in the database, so empty ones are hidden. --}}
                            @if(filled($optionText))

                                <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-slate-200 px-4 py-3 text-sm text-slate-700 transition hover:border-violet-200 hover:bg-violet-50/40 has-[:checked]:border-violet-400 has-[:checked]:bg-violet-50">
                                    <input
                                        type="radio"
                                        name="question_{{ $question->id }}"
                                        value="{{ $letter }}"
                                        class="mt-0.5 border-slate-300 text-violet-600 focus:ring-violet-500"
                                        @checked(old('question_' . $question->id, $savedAnswers[$question->id] ?? null) === $letter)
                                    >
                                    <span>
                                        <span class="font-semibold">{{ $letter }}.</span>
                                        {{ $optionText }}
                                    </span>
                                </label>

                            @endif

                        @endforeach

                    </div>

                </fieldset>

            @endforeach
            </div>
            @endforeach

            @if($pageCount > 1)
                {{-- Shown by the script below; hidden without JavaScript. --}}
                <div class="sad-card flex items-center justify-between gap-3 px-5 py-4 sm:px-6" data-quiz-pager hidden>
                    <button type="button" class="sad-btn sad-btn-light border border-slate-200 disabled:cursor-not-allowed disabled:opacity-50" data-quiz-prev>
                        Previous
                    </button>

                    <span class="text-sm font-semibold text-slate-600" data-quiz-page-indicator aria-live="polite">
                        Page 1 of {{ $pageCount }}
                    </span>

                    <button type="button" class="sad-btn sad-btn-primary disabled:cursor-not-allowed disabled:opacity-50" data-quiz-next>
                        Next
                    </button>
                </div>
            @endif

            {{-- "Submit Quiz" on the right; "Back to course" (only when there is no
                 lesson navigation below) on the left. Phones: Submit on top. --}}
            <div class="sad-card flex flex-col-reverse gap-3 px-5 py-4 sm:flex-row sm:items-center sm:px-6 {{ empty($lessonNav) ? 'sm:justify-between' : 'sm:justify-end' }}" data-test="quiz-submit-bar">
                @empty($lessonNav)
                    <a
                        href="{{ route('student.learn.course', $quiz->course) }}"
                        class="sad-btn sad-btn-light border border-slate-200"
                    >
                        Back to course
                    </a>
                @endempty

                <button
                    id="quizSubmitButton"
                    type="submit"
                    class="sad-btn sad-btn-primary disabled:cursor-not-allowed disabled:opacity-60"
                >
                    Submit Quiz
                </button>
            </div>
        </form>

    @endif

    {{-- Previous / next lesson --}}
    @isset($lessonNav)
        @include('Student.partials.lesson-nav', ['nav' => $lessonNav])
    @endisset

</div>
</main>
</div>

<script>
    (function () {
        const form = document.getElementById('quizForm');
        const button = document.getElementById('quizSubmitButton');

        if (!form) {
            return;
        }

        // Questions per page: show one page at a time. Every page stays in
        // the same form, so answers are kept and all of them are submitted.
        const pages = Array.from(form.querySelectorAll('[data-quiz-page]'));
        const pager = form.querySelector('[data-quiz-pager]');

        if (pager && pages.length > 1) {
            const prev = pager.querySelector('[data-quiz-prev]');
            const next = pager.querySelector('[data-quiz-next]');
            const indicator = pager.querySelector('[data-quiz-page-indicator]');
            let current = 0;

            function showPage(index, scroll) {
                current = Math.max(0, Math.min(pages.length - 1, index));

                pages.forEach(function (page, position) {
                    page.hidden = position !== current;
                });

                indicator.textContent = 'Page ' + (current + 1) + ' of ' + pages.length;
                prev.disabled = current === 0;
                next.disabled = current === pages.length - 1;

                if (scroll) {
                    form.scrollIntoView({ behavior: 'smooth', block: 'start' });
                }
            }

            prev.addEventListener('click', function () { showPage(current - 1, true); });
            next.addEventListener('click', function () { showPage(current + 1, true); });

            pager.hidden = false;
            showPage(0, false);
        }

        let submitting = false;

        // Timed attempts: save the answers while the student works, so time
        // running out (or a closed page) keeps them.
        const autosaveUrl = form.dataset.autosaveUrl;
        const autosaveStatus = document.getElementById('quizAutosaveStatus');
        const tokenInput = form.querySelector('input[name="attempt_token"]');
        const csrfInput = form.querySelector('input[name="_token"]');
        let saveTimer = null;
        let saving = false;
        let saveAgain = false;

        function collectAnswers() {
            const answers = {};

            form.querySelectorAll('input[type=radio]:checked').forEach(function (input) {
                answers[input.name.replace('question_', '')] = input.value;
            });

            return answers;
        }

        function setSaveStatus(text) {
            if (autosaveStatus) {
                autosaveStatus.textContent = text;
            }
        }

        function saveAnswers() {
            if (!autosaveUrl || !tokenInput || submitting) {
                return;
            }

            if (saving) {
                saveAgain = true;
                return;
            }

            saving = true;
            setSaveStatus('Saving...');

            fetch(autosaveUrl, {
                method: 'POST',
                credentials: 'same-origin',
                keepalive: true,
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfInput ? csrfInput.value : '',
                },
                body: JSON.stringify({ attempt_token: tokenInput.value, answers: collectAnswers() }),
            })
                .then(function (response) {
                    setSaveStatus(response.ok ? 'Answers saved.' : 'Answers could not be saved.');
                })
                .catch(function () {
                    setSaveStatus('Answers could not be saved. Check your connection.');
                })
                .finally(function () {
                    saving = false;

                    if (saveAgain) {
                        saveAgain = false;
                        saveAnswers();
                    }
                });
        }

        if (autosaveUrl) {
            form.addEventListener('change', function (event) {
                if (event.target.matches('input[type=radio]')) {
                    clearTimeout(saveTimer);
                    saveTimer = setTimeout(saveAnswers, 400);
                }
            });
        }

        function lockForm() {
            submitting = true;

            if (button) {
                button.disabled = true;
                button.textContent = 'Submitting...';
            }
        }

        // Manual submit: a PathWise review modal (answered / unanswered
        // questions) confirms the submission; prevents double submit.
        let reviewing = false;

        form.addEventListener('submit', function (event) {
            event.preventDefault();

            if (submitting || reviewing) {
                return;
            }

            // Question order = page order, so position + 1 is the number shown.
            const names = Array.from(new Set(
                Array.from(form.querySelectorAll('input[type=radio]')).map(function (input) {
                    return input.name;
                })
            ));

            const unanswered = [];

            names.forEach(function (name, index) {
                if (!form.querySelector('input[name="' + name + '"]:checked')) {
                    unanswered.push(index + 1);
                }
            });

            const answered = names.length - unanswered.length;
            let message = 'You answered ' + answered + ' of ' + names.length + ' question' + (names.length === 1 ? '' : 's') + '.';

            if (unanswered.length > 0) {
                message += '\n\nNot answered: question' + (unanswered.length === 1 ? ' ' : 's ') + unanswered.join(', ')
                    + '.\nUnanswered questions score zero.';
            }

            message += '\n\nOnce submitted, your answers cannot be changed.';

            reviewing = true;
            window.pwDialog.confirm(message, {
                title: unanswered.length > 0 ? 'Submit with unanswered questions?' : 'Submit your quiz?',
                confirmText: 'Submit quiz',
                cancelText: 'Keep answering',
                tone: unanswered.length > 0 ? 'danger' : 'primary',
            }).then(function (confirmed) {
                reviewing = false;

                if (!confirmed || submitting) {
                    return;
                }

                lockForm();
                HTMLFormElement.prototype.submit.call(form);
            });
        });

        // Countdown and automatic submission.
        const secondsRemaining = @json($secondsRemaining);
        const timerValue = document.getElementById('quizTimerValue');
        const timerBox = document.getElementById('quizTimer');

        if (secondsRemaining === null || !timerValue) {
            return;
        }

        const endTime = Date.now() + secondsRemaining * 1000;

        function pad(number) {
            return String(number).padStart(2, '0');
        }

        function tick() {
            const left = Math.max(0, Math.round((endTime - Date.now()) / 1000));

            timerValue.textContent = pad(Math.floor(left / 60)) + ':' + pad(left % 60);

            if (left <= 60 && timerBox) {
                timerBox.classList.add('border-red-300', 'bg-red-50/95');
                timerValue.classList.add('text-red-700');
            }

            if (left <= 0) {
                clearInterval(timer);

                if (!submitting) {
                    const timedOut = document.getElementById('quizTimedOut');

                    if (timedOut) {
                        timedOut.value = '1';
                    }

                    lockForm();
                    form.submit(); // skips the "unanswered" confirmation
                }
            }
        }

        const timer = setInterval(tick, 1000);

        tick();
    })();
</script>

</x-layouts::app>
