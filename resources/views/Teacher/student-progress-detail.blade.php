{{-- View Details: one student's progress in one course (teacher). --}}
<x-layouts::app :title="'Student Progress Details'">
@php
    $date = fn ($value, string $format = 'M d, Y') => filled($value) ? \Illuminate\Support\Carbon::parse($value)->format($format) : null;
    $completedLessons = $lessons->filter(fn ($lesson) => $progressByLesson->get($lesson->id)?->status === 'completed')->count();
    $lessonCount = $lessons->count();
    $progress = (int) round((float) ($enrollment->progress_percentage ?? 0));
    $enrollmentStatus = strtolower((string) $enrollment->status);
    $statusTone = match ($enrollmentStatus) {
        'completed' => 'success',
        'active' => 'violet',
        'cancelled', 'dropped' => 'danger',
        default => 'neutral',
    };
@endphp

<x-pw.page>
    <nav aria-label="Breadcrumb" class="text-sm text-slate-500">
        <a href="{{ route('teacher.course.students', $course) }}" class="font-medium text-violet-700 hover:underline">{{ $course->title }} students</a>
        <span aria-hidden="true">/</span>
        <span>{{ $student->name }}</span>
    </nav>

    <x-pw.page-header
        eyebrow="Student Progress"
        :title="$student->name"
        :subtitle="$student->email.' · '.$course->title"
        data-test="student-progress-detail"
    />

    @if (session('success'))
        <div class="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-medium text-emerald-800" role="status" data-test="progress-success">{{ session('success') }}</div>
    @endif
    @if (session('error'))
        <div class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm font-medium text-amber-800" role="alert" data-test="progress-error">{{ session('error') }}</div>
    @endif

    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <x-pw.stat-card label="Course progress" :value="$progress.'%'" />
        <x-pw.stat-card label="Lessons completed" :value="$completedLessons.' / '.$lessonCount" />
        <x-pw.stat-card label="Quiz attempts" :value="$quizResults->count()" />
        <x-pw.stat-card label="Assignment submissions" :value="$submissions->count()" />
    </div>

    <x-pw.card title="Enrollment" flush>
        <div class="overflow-x-auto">
            <table class="w-full min-w-160 text-left text-sm">
                <thead class="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
                    <tr>
                        <th scope="col" class="px-5 py-3">Student</th>
                        <th scope="col" class="px-5 py-3">Course</th>
                        <th scope="col" class="px-5 py-3">Progress</th>
                        <th scope="col" class="px-5 py-3">Status</th>
                        <th scope="col" class="px-5 py-3">Enrolled</th>
                    </tr>
                </thead>
                <tbody>
                    <tr class="border-t border-slate-100">
                        <td class="px-5 py-4">
                            <p class="font-semibold text-slate-900">{{ $student->name }}</p>
                            <p class="text-xs text-slate-500">{{ $student->email }}</p>
                        </td>
                        <td class="px-5 py-4">
                            <p class="font-medium text-slate-900">{{ $course->title }}</p>
                            <p class="text-xs text-slate-500">{{ $enrollment->course?->category?->name }}</p>
                        </td>
                        <td class="px-5 py-4">
                            <div class="flex items-center gap-3">
                                <div class="h-2 w-28 overflow-hidden rounded-full bg-slate-100" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $progress }}" aria-label="Course progress">
                                    <div class="h-full rounded-full bg-violet-600" style="width: {{ max(0, min(100, $progress)) }}%"></div>
                                </div>
                                <span class="font-semibold text-slate-700">{{ $progress }}%</span>
                            </div>
                        </td>
                        <td class="px-5 py-4"><x-pw.badge :tone="$statusTone">{{ ucfirst($enrollmentStatus ?: 'unknown') }}</x-pw.badge></td>
                        <td class="px-5 py-4 text-slate-600">{{ $date($enrollment->enrolled_at) ?? '—' }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </x-pw.card>

    <x-pw.card title="Lessons" :subtitle="$completedLessons.' of '.$lessonCount.' completed'" flush>
        @if ($lessons->isEmpty())
            <x-pw.empty-state title="No lessons yet" message="This course has no lessons." />
        @else
            <ol class="divide-y divide-slate-100" data-test="lesson-progress-list">
                @foreach ($lessons as $lesson)
                    @php
                        $record = $progressByLesson->get($lesson->id);
                        [$label, $tone] = match (true) {
                            $record?->status === 'completed' => ['Completed', 'success'],
                            $record !== null => ['In progress', 'warning'],
                            default => ['Not started', 'neutral'],
                        };
                    @endphp
                    <li class="flex flex-col gap-2 px-5 py-4 sm:flex-row sm:items-center sm:justify-between">
                        <div class="min-w-0">
                            <p class="font-medium text-slate-900">{{ $loop->iteration }}. {{ $lesson->title }}</p>
                            @if ($record?->completed_at)
                                <p class="text-xs text-slate-500">Completed {{ $date($record->completed_at, 'M d, Y g:i A') }}</p>
                            @elseif ($record?->started_at)
                                <p class="text-xs text-slate-500">Started {{ $date($record->started_at, 'M d, Y g:i A') }}</p>
                            @endif
                        </div>
                        <x-pw.badge :tone="$tone">{{ $label }}</x-pw.badge>
                    </li>
                @endforeach
            </ol>
        @endif
    </x-pw.card>

    @if ($quizAttempts->isNotEmpty())
        <x-pw.card title="Quiz attempts" subtitle="Attempts used per quiz. A student who used every attempt can be given one more." flush>
            <div class="overflow-x-auto">
                <table class="w-full min-w-160 text-left text-sm" data-test="quiz-attempts-table">
                    <thead class="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
                        <tr>
                            <th scope="col" class="px-5 py-3">Quiz</th>
                            <th scope="col" class="px-5 py-3">Attempts used</th>
                            <th scope="col" class="px-5 py-3">Grade</th>
                            <th scope="col" class="px-5 py-3"><span class="sr-only">Action</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($quizAttempts as $row)
                            @php
                                $quiz = $row['quiz'];
                                $grade = $row['grade'];
                            @endphp
                            <tr class="border-t border-slate-100" data-test="quiz-attempts-row" data-quiz-id="{{ $quiz->id }}">
                                <td class="px-5 py-3 font-medium text-slate-900">{{ $quiz->title }}</td>
                                <td class="px-5 py-3 text-slate-700">
                                    {{ $grade->attemptsUsed }} of {{ $grade->maxAttempts ?? 'unlimited' }}
                                    @if ($row['extra'] > 0)
                                        <span class="block text-xs text-slate-500" data-test="extra-attempts">Includes {{ $row['extra'] }} extra {{ \Illuminate\Support\Str::plural('attempt', $row['extra']) }} granted</span>
                                    @endif
                                </td>
                                <td class="px-5 py-3">
                                    <x-pw.badge :tone="$grade->passed() ? 'success' : 'danger'">{{ $grade->scoreLabel }}: {{ rtrim(rtrim(number_format($grade->percentage, 2), '0'), '.') }}% · {{ $grade->passed() ? 'Passed' : 'Failed' }}</x-pw.badge>
                                </td>
                                <td class="px-5 py-3 text-right">
                                    @if ($row['blocker'] === null)
                                        <form method="POST" action="{{ route('quiz-attempt-grants.store', [$course, $student, $quiz]) }}" data-test="grant-extra-attempt-form"
                                            onsubmit="
                                                event.preventDefault();
                                                const form = this;
                                                window.pwDialog.prompt({{ \Illuminate\Support\Js::from('Give '.$student->name.' one more attempt on “'.$quiz->title.'”? Only this student’s limit changes; the quiz settings stay the same. Reason (optional):') }}, {
                                                    title: 'Grant 1 extra attempt', confirmText: 'Grant attempt', tone: 'primary',
                                                    multiline: true, optional: true, maxLength: 500,
                                                    placeholder: 'e.g. Connection dropped during the quiz',
                                                }).then((reason) => {
                                                    if (reason === null) { return; }
                                                    form.querySelector('input[name=reason]').value = reason;
                                                    HTMLFormElement.prototype.submit.call(form);
                                                });
                                            ">
                                            @csrf
                                            <input type="hidden" name="reason" value="">
                                            <button type="submit" class="inline-flex items-center rounded-lg bg-violet-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-violet-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-violet-500 focus-visible:ring-offset-2" data-test="grant-extra-attempt">Grant 1 extra attempt</button>
                                        </form>
                                    @elseif ($row['blocker'] === \App\Support\QuizAttemptGrants::RETAKE_CLOSED)
                                        <span class="text-xs text-slate-500" data-test="grant-not-available">Passed; retakes closed ({{ strtolower($grade->scoreLabel) }})</span>
                                    @elseif ($row['blocker'] === \App\Support\QuizAttemptGrants::ATTEMPTS_LEFT)
                                        <span class="text-xs text-slate-500">{{ $grade->attemptsLeft() }} {{ \Illuminate\Support\Str::plural('attempt', (int) $grade->attemptsLeft()) }} left</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-pw.card>
    @endif

    <div class="grid grid-cols-1 gap-6 xl:grid-cols-2">
        <x-pw.card title="Quiz results" flush>
            @if ($quizResults->isEmpty())
                <x-pw.empty-state title="No quiz attempts" message="This student has not taken a quiz in this course yet." />
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm" data-test="quiz-results-table">
                        <thead class="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
                            <tr>
                                <th scope="col" class="px-5 py-3">Quiz</th>
                                <th scope="col" class="px-5 py-3">Attempt</th>
                                <th scope="col" class="px-5 py-3">Score</th>
                                <th scope="col" class="px-5 py-3">Result</th>
                                <th scope="col" class="px-5 py-3">Date</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($quizResults as $result)
                                @php
                                    $percentage = (float) $result->percentage;
                                    $passing = $result->quiz?->passing_score;
                                    $passed = $passing === null ? null : $percentage >= (float) $passing;
                                @endphp
                                <tr class="border-t border-slate-100">
                                    <td class="px-5 py-3 font-medium text-slate-900">{{ $result->quiz?->title ?? 'Quiz' }}</td>
                                    <td class="px-5 py-3 text-slate-600">#{{ $result->attempt_number ?? 1 }}</td>
                                    <td class="px-5 py-3 text-slate-700">{{ $result->score }} / {{ $result->total_items }} ({{ rtrim(rtrim(number_format($percentage, 2), '0'), '.') }}%)</td>
                                    <td class="px-5 py-3">
                                        @if ($passed === null)
                                            <x-pw.badge>—</x-pw.badge>
                                        @else
                                            <x-pw.badge :tone="$passed ? 'success' : 'danger'">{{ $passed ? 'Passed' : 'Failed' }}</x-pw.badge>
                                        @endif
                                        @if ($result->isReset())
                                            {{-- Reset by a teacher: kept here, no longer counts. --}}
                                            <x-pw.badge data-test="attempt-reset">Reset</x-pw.badge>
                                        @endif
                                    </td>
                                    <td class="px-5 py-3 text-slate-600">{{ $date($result->completed_at) ?? '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-pw.card>

        <x-pw.card title="Assignment submissions" flush>
            @if ($submissions->isEmpty())
                <x-pw.empty-state title="No submissions" message="This student has not submitted an assignment in this course yet." />
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm" data-test="submissions-table">
                        <thead class="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
                            <tr>
                                <th scope="col" class="px-5 py-3">Assignment</th>
                                <th scope="col" class="px-5 py-3">Status</th>
                                <th scope="col" class="px-5 py-3">Score</th>
                                <th scope="col" class="px-5 py-3">Submitted</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($submissions as $submission)
                                @php
                                    $submissionStatus = strtolower((string) $submission->status);
                                    $submissionTone = match ($submissionStatus) {
                                        'graded' => 'success',
                                        'returned' => 'warning',
                                        default => 'violet',
                                    };
                                @endphp
                                <tr class="border-t border-slate-100">
                                    <td class="px-5 py-3 font-medium text-slate-900">{{ $submission->assignment?->title ?? 'Assignment' }}</td>
                                    <td class="px-5 py-3"><x-pw.badge :tone="$submissionTone">{{ ucfirst($submissionStatus ?: 'submitted') }}</x-pw.badge></td>
                                    <td class="px-5 py-3 text-slate-700">
                                        {{ $submission->score !== null ? $submission->score.' / '.($submission->assignment?->max_score ?? '—') : 'Not graded' }}
                                    </td>
                                    <td class="px-5 py-3 text-slate-600">{{ $date($submission->submitted_at) ?? '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-pw.card>
    </div>
</x-pw.page>
</x-layouts::app>
