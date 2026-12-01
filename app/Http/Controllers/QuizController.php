<?php

namespace App\Http\Controllers;

use App\Support\LessonNavigation;
use App\Support\LessonSequence;
use App\Support\QuizGrade;
use App\Support\QuizGrading;
use App\Support\QuizSettings;
use App\Support\QuizSettingsAudit;
use App\Support\QuizAttempts;
use App\Support\QuizAttemptGrants;
use App\Support\QuizCompletion;
use App\Models\Certificate;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Lesson;
use App\Models\Quiz;
use App\Models\QuizQuestion;
use App\Models\QuizAttempt;
use App\Models\QuizResult;
use App\Services\GeminiQuizService;
use App\Support\AiAvailability;
use App\Exceptions\AiResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class QuizController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | ADMIN - QUIZZES
    |--------------------------------------------------------------------------
    */

    public function index(Request $request)
    {
        $quizzes = Quiz::with([
            'course',
            'lesson',
            'questions',
        ])
            ->manageableBy($request->user())
            ->latest()
            ->get();

        return view(
            'quizzes.index',
            compact('quizzes')
        );
    }


    public function create(Request $request)
    {
        $courses = Course::manageableBy($request->user())->orderBy('title')->get();

        $lessons = Lesson::whereHas('course', fn ($course) => $course->manageableBy($request->user()))
            ->orderBy('title')
            ->get();

        return view(
            'quizzes.create',
            compact(
                'courses',
                'lessons'
            )
        );
    }


    public function store(Request $request)
    {
        // A checkbox sends "on" when it has no value (an older cached form);
        // read it as a boolean so "Published" never fails validation.
        $this->normalizePublishedCheckbox($request);

        $validated = $request->validate([
            'course_id' => [
                'required',
                'integer',
                'exists:courses,id',
            ],

            'lesson_id' => [
                'nullable',
                'integer',
                'exists:lessons,id',
            ],

            'title' => [
                'required',
                'string',
                'max:255',
            ],

            'description' => [
                'nullable',
                'string',
            ],

            'passing_score' => [
                'required',
                'integer',
                'min:1',
                'max:100',
            ],

            'time_limit_minutes' => [
                'nullable',
                'integer',
                'min:1',
            ],

            'is_published' => [
                'nullable',
                'boolean',
            ],
        ] + QuizSettings::rules(), QuizSettings::messages());


        $this->authorizeQuizDestination($request, $validated);

        Quiz::create([
            'course_id' =>
                $validated['course_id'],

            'lesson_id' =>
                $validated['lesson_id'] ?? null,

            'title' =>
                $validated['title'],

            'description' =>
                $validated['description'] ?? null,

            'passing_score' =>
                $validated['passing_score'],

            'time_limit_minutes' =>
                $validated['time_limit_minutes'] ?? null,

            'is_published' =>
                $request->boolean('is_published'),
        ] + QuizSettings::values($validated));


        return redirect()
            ->route('quizzes.index')
            ->with(
                'success',
                'Quiz created successfully.'
            );
    }


    public function edit(Request $request, Quiz $quiz)
    {
        abort_unless(Quiz::manageableBy($request->user())->whereKey($quiz)->exists(), 403);

        $courses =
            Course::manageableBy($request->user())->orderBy('title')->get();

        $lessons = Lesson::whereHas('course', fn ($course) => $course->manageableBy($request->user()))
            ->orderBy('title')
            ->get();

        return view(
            'quizzes.edit',
            compact(
                'quiz',
                'courses',
                'lessons'
            )
        );
    }


    public function update(
        Request $request,
        Quiz $quiz
    ) {
        abort_unless(Quiz::manageableBy($request->user())->whereKey($quiz)->exists(), 403);

        // A checkbox sends "on" when it has no value (an older cached form);
        // read it as a boolean so "Published" never fails validation.
        $this->normalizePublishedCheckbox($request);

        $validated = $request->validate([
            'course_id' => [
                'required',
                'integer',
                'exists:courses,id',
            ],

            'lesson_id' => [
                'nullable',
                'integer',
                'exists:lessons,id',
            ],

            'title' => [
                'required',
                'string',
                'max:255',
            ],

            'description' => [
                'nullable',
                'string',
            ],

            'passing_score' => [
                'required',
                'integer',
                'min:1',
                'max:100',
            ],

            'time_limit_minutes' => [
                'nullable',
                'integer',
                'min:1',
            ],

            'is_published' => [
                'nullable',
                'boolean',
            ],
        ] + QuizSettings::rules(), QuizSettings::messages($quiz));


        $this->authorizeQuizDestination($request, $validated);

        // The update and its audit entries are one transaction: if an audit
        // entry cannot be written, the settings change is rolled back too.
        DB::transaction(function () use ($request, $quiz, $validated) {
            $quiz = Quiz::lockForUpdate()->findOrFail($quiz->id);
            $before = QuizSettingsAudit::snapshot($quiz);

            $quiz->update([
                'course_id' =>
                    $validated['course_id'],

                'lesson_id' =>
                    $validated['lesson_id'] ?? null,

                'title' =>
                    $validated['title'],

                'description' =>
                    $validated['description'] ?? null,

                'passing_score' =>
                    $validated['passing_score'],

                'time_limit_minutes' =>
                    $validated['time_limit_minutes'] ?? null,

                'is_published' =>
                    $request->boolean('is_published'),
            ] + QuizSettings::values($validated));

            QuizSettingsAudit::record($quiz, $before);
        }, 3);


        return redirect()
            ->route('quizzes.index')
            ->with(
                'success',
                'Quiz updated successfully.'
            );
    }


    public function destroy(Request $request, Quiz $quiz)
    {
        abort_unless(Quiz::manageableBy($request->user())->whereKey($quiz)->exists(), 403);

        $quiz->delete();

        return redirect()
            ->route('quizzes.index')
            ->with(
                'success',
                'Quiz deleted successfully.'
            );
    }

    /** Admin quiz form: a checked "Published" box counts as true, whatever its value. */
    private function normalizePublishedCheckbox(Request $request): void
    {
        if ($request->has('is_published') && is_scalar($request->input('is_published'))) {
            $request->merge(['is_published' => $request->boolean('is_published')]);
        }
    }

    private function authorizeQuizDestination(Request $request, array $validated): void
    {
        Course::authorizeManagement($request->user(), $validated['course_id']);

        if (isset($validated['lesson_id'])) {
            abort_unless(
                Lesson::whereKey($validated['lesson_id'])->where('course_id', $validated['course_id'])->exists(),
                422,
                'Selected lesson does not belong to the selected course.'
            );
        }
    }



    /*
    |--------------------------------------------------------------------------
    | TEACHER - COURSE MODIFICATION GUARD
    |--------------------------------------------------------------------------
    */

    private function ensureTeacherCanModifyCourse(
        Course $course
    ): void {
        if (
            (int) $course->teacher_id
            !==
            (int) auth()->id()
        ) {
            abort(
                403,
                'Unauthorized'
            );
        }

        if (
            !in_array(
                strtolower(
                    trim(
                        (string) $course->status
                    )
                ),
                [
                    'draft',
                    'rejected',
                ],
                true
            )
        ) {
            abort(
                403,
                'This quiz cannot be modified while the course is pending approval or published.'
            );
        }
    }

    private function ensureTeacherCanModifyQuiz(Quiz $quiz): void
    {
        abort_unless($quiz->course, 403);

        $this->ensureTeacherCanModifyCourse($quiz->course);

        abort_unless($quiz->hasConsistentLesson(), 403);
    }


    /*
    |--------------------------------------------------------------------------
    | TEACHER - QUIZ BUILDER
    |--------------------------------------------------------------------------
    */

    public function teacherBuilder(
        Lesson $lesson
    ) {
        $lesson->load('course.category');
        abort_unless($lesson->course, 404);


        if (
            (int) $lesson->course->teacher_id
            !==
            (int) auth()->id()
        ) {
            abort(
                403,
                'Unauthorized'
            );
        }


        if (
            $lesson->lesson_type
            !==
            'quiz'
        ) {
            return redirect()
                ->route(
                    'teacher.lessons',
                    $lesson->course
                )
                ->with(
                    'error',
                    'This lesson is not a quiz lesson.'
                );
        }


        $quiz = Quiz::with(['questions' => fn ($questions) => $questions->orderBy('id')])
            ->where(
                'lesson_id',
                $lesson->id
            )
            ->orderBy('id')
            ->first();

        abort_if($quiz && (int) $quiz->course_id !== (int) $lesson->course_id, 403);

        $quizCanBeModified =
            in_array(
                strtolower(
                    trim(
                        (string) $lesson->course->status
                    )
                ),
                [
                    'draft',
                    'rejected',
                ],
                true
            );


        $quizRevision = $this->quizRevision($quiz);

        return view(
            'Teacher.quiz-builder',
            compact(
                'lesson',
                'quiz',
                'quizCanBeModified',
                'quizRevision'
            )
        );
    }



    /*
    |--------------------------------------------------------------------------
    | TEACHER - SAVE QUIZ SETTINGS
    |--------------------------------------------------------------------------
    */

    public function teacherSaveQuiz(Request $request, Lesson $lesson)
    {
        $lesson->load('course');
        abort_unless($lesson->course, 404);
        $this->ensureTeacherCanModifyCourse($lesson->course);
        abort_unless($lesson->lesson_type === 'quiz', 422, 'This lesson is not a quiz lesson.');

        $questionRules = $this->questionRules();
        $questionFields = implode(',', array_keys($questionRules));
        // "Add Question" (below the Add a Question form) saves through this
        // same action, but the new question is required. "Save Changes"
        // still adds the question only when the teacher filled it in.
        $addingQuestion = $request->input('intent') === 'add_question';
        $hasNewQuestion = $addingQuestion || $this->hasNewQuestionInput($request->input('new_question'));

        $rules = [
            'revision' => ['required', 'string', 'size:64'],
            'intent' => ['nullable', 'in:save,publish,unpublish,add_question'],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'passing_score' => ['required', 'integer', 'min:1', 'max:100'],
            'time_limit_minutes' => ['nullable', 'integer', 'min:1', 'max:2147483647'],
            ...QuizSettings::rules(),
            'questions' => ['sometimes', 'array'],
            'questions.*' => ['required', 'array:'.$questionFields],
            'new_question' => $hasNewQuestion ? ['required', 'array:'.$questionFields] : ['exclude'],
        ];

        $attributes = [];
        foreach ($questionRules as $field => $fieldRules) {
            $rules['questions.*.'.$field] = $fieldRules;
            $attributes['questions.*.'.$field] = str_replace('_', ' ', $field);

            if ($hasNewQuestion) {
                $rules['new_question.'.$field] = $fieldRules;
                $attributes['new_question.'.$field] = 'new question '.str_replace('_', ' ', $field);
            }
        }

        $messages = $addingQuestion ? [
            'new_question.required' => 'Complete the question before adding it.',
            'new_question.question.required' => 'Enter the question.',
            'new_question.option_a.required' => 'Enter option A.',
            'new_question.option_b.required' => 'Enter option B.',
            'new_question.correct_answer.required' => 'Choose the correct answer.',
            'new_question.points.required' => 'Enter the points for this question.',
        ] : [];
        $messages += QuizSettings::messages(
            Quiz::where('lesson_id', $lesson->id)->orderBy('id')->first()
        );

        $validated = $request->validate($rules, $messages, $attributes);
        $intent = $validated['intent'] ?? 'save';

        DB::transaction(function () use ($lesson, $validated, $intent) {
            $course = Course::lockForUpdate()->findOrFail($lesson->course_id);
            $this->ensureTeacherCanModifyCourse($course);
            $currentLesson = Lesson::lockForUpdate()->findOrFail($lesson->id);
            abort_unless((int) $currentLesson->course_id === (int) $course->id, 409, 'This lesson moved while you were editing.');
            abort_unless($currentLesson->lesson_type === 'quiz', 422, 'This lesson is no longer a quiz lesson.');

            $quiz = Quiz::where('lesson_id', $currentLesson->id)->orderBy('id')->lockForUpdate()->first();
            abort_if($quiz && (int) $quiz->course_id !== (int) $course->id, 403);

            $quiz?->load(['questions' => fn ($questions) => $questions->orderBy('id')->lockForUpdate()]);
            $this->requireQuizRevision($quiz, $validated['revision']);

            $questions = $validated['questions'] ?? [];
            $existingQuestions = $quiz?->questions ?? collect();
            $expectedIds = $existingQuestions->pluck('id')->map(fn ($id) => (string) $id)->sort()->values()->all();
            $submittedIds = collect(array_keys($questions))->map(fn ($id) => (string) $id)->sort()->values()->all();
            if ($expectedIds !== $submittedIds) {
                throw ValidationException::withMessages(['quiz' => 'The complete question list could not be saved. Reopen the quiz and try again.']);
            }

            foreach ($questions as $id => $question) {
                $this->validateCorrectOption($question, 'questions.'.$id.'.correct_answer');
            }
            if (isset($validated['new_question'])) {
                $this->validateCorrectOption($validated['new_question'], 'new_question.correct_answer');
            }

            $published = match ($intent) {
                'publish' => true,
                'unpublish' => false,
                default => (bool) $quiz?->is_published,
            };
            if ($published && $existingQuestions->isEmpty() && ! isset($validated['new_question'])) {
                throw ValidationException::withMessages(['quiz' => 'Add at least one complete question before publishing the quiz.']);
            }

            $settingsBefore = QuizSettingsAudit::snapshot($quiz);

            $quiz ??= new Quiz();
            $quiz->fill([
                'course_id' => $course->id,
                'lesson_id' => $currentLesson->id,
                'title' => $validated['title'],
                'description' => $validated['description'] ?? null,
                'passing_score' => $validated['passing_score'],
                'time_limit_minutes' => $validated['time_limit_minutes'] ?? null,
                'is_published' => $published,
            ] + QuizSettings::values($validated));
            $quiz->save();
            QuizSettingsAudit::record($quiz, $settingsBefore);

            foreach ($existingQuestions as $question) {
                $question->update($this->questionValues($questions[$question->id]));
            }
            if (isset($validated['new_question'])) {
                $quiz->questions()->create($this->questionValues($validated['new_question']));
            }
        }, 3);

        $request->session()->flash('quiz_saved', true);
        if ($intent === 'add_question') {
            $request->session()->flash('question_added', 'Question added.');
        } elseif ($intent !== 'save') {
            $request->session()->flash('success', $intent === 'publish' ? 'Quiz published.' : 'Quiz returned to draft.');
        }

        if ($request->expectsJson()) {
            return response()->json(['saved' => true]);
        }

        if ($intent === 'add_question') {
            // Land below the question list, next to the success message.
            return redirect()->route('teacher.quiz.builder', $lesson)->withFragment('add-question-actions');
        }

        return redirect()->route('teacher.quiz.builder', $lesson);
    }

    /**
     * "Generate quiz questions" before the quiz was ever saved: save the
     * current quiz settings as a draft first (exactly the Save Changes
     * validation), then generate with the same limits and friendly AI
     * messages as teacherGenerateQuestions().
     */
    public function teacherSaveAndGenerate(Request $request, Lesson $lesson, GeminiQuizService $geminiQuizService)
    {
        // Check the generation choices first, so nothing is saved when they
        // are invalid.
        $request->validate([
            'question_count' => ['required', 'integer', 'min:1', 'max:10'],
            'difficulty' => ['required', 'in:beginner,intermediate,advanced'],
        ]);

        // Saving as a draft: never publish from here.
        $request->merge(['intent' => 'save']);
        $this->teacherSaveQuiz($request, $lesson);

        $quiz = Quiz::where('lesson_id', $lesson->id)->orderBy('id')->firstOrFail();
        $quiz->load(['questions' => fn ($questions) => $questions->orderBy('id')]);

        $request->merge(['revision' => $this->quizRevision($quiz)]);

        return $this->teacherGenerateQuestions($request, $quiz, $geminiQuizService);
    }

    private function hasNewQuestionInput(mixed $input): bool
    {
        if (! is_array($input)) {
            return $input !== null;
        }

        foreach (['question', 'option_a', 'option_b', 'option_c', 'option_d', 'correct_answer'] as $field) {
            if (filled($input[$field] ?? null)) {
                return true;
            }
        }

        return array_key_exists('points', $input) && ! in_array($input['points'], [1, '1'], true);
    }

    private function quizRevision(?Quiz $quiz): string
    {
        return hash('sha256', json_encode([
            $quiz?->getAttributes(),
            $quiz?->questions->map->getAttributes()->all(),
        ], JSON_THROW_ON_ERROR));
    }

    private function requireQuizRevision(?Quiz $quiz, string $revision): void
    {
        if (! hash_equals($this->quizRevision($quiz), $revision)) {
            throw ValidationException::withMessages([
                'quiz' => 'The saved quiz has changed. Copy any edits you want to keep, then reopen the quiz before saving again.',
            ]);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | TEACHER - GENERATE QUESTIONS WITH GEMINI
    |--------------------------------------------------------------------------
    */

    public function teacherGenerateQuestions(
        Request $request,
        Quiz $quiz,
        GeminiQuizService $geminiQuizService
    ) {
        // Gemini can take more than 30 seconds for 5 or 10 questions; the
        // service stops waiting after GeminiQuizService::REQUEST_BUDGET_SECONDS.
        set_time_limit(150);

        $quiz->load([
            'course',
            'lesson',
        ]);


        $this->ensureTeacherCanModifyQuiz($quiz);


        if (
            !$quiz->lesson
            ||
            $quiz->lesson->lesson_type
            !==
            'quiz'
        ) {
            abort(
                422,
                'This quiz is not connected to a valid quiz lesson.'
            );
        }


        $validated = $request->validate([
            'revision' => ['required', 'string', 'size:64'],
            'question_count' => [
                'required',
                'integer',
                'min:1',
                'max:10',
            ],

            'difficulty' => [
                'required',
                'in:beginner,intermediate,advanced',
            ],
        ]);


        $quiz->load(['questions' => fn ($questions) => $questions->orderBy('id')]);
        $this->requireQuizRevision($quiz, $validated['revision']);

        $requestedCount =
            (int) $validated['question_count'];


        $existingCount =
            $quiz
                ->questions()
                ->count();


        if (
            $existingCount
            +
            $requestedCount
            >
            50
        ) {
            return redirect()
                ->route(
                    'teacher.quiz.builder',
                    $quiz->lesson_id
                )
                ->withErrors([
                    'question_count' =>
                        'A quiz can contain up to 50 questions. Reduce the number of questions to generate.',
                ]);
        }


        $hasSourceMaterial =
            $quiz
                ->course
                ->lessons()
                ->where(
                    'lesson_type',
                    'text'
                )
                ->where(
                    'is_published',
                    true
                )
                ->whereNotNull(
                    'content'
                )
                ->where(
                    'content',
                    '!=',
                    ''
                )
                ->exists();


        if (!$hasSourceMaterial) {
            return redirect()
                ->route(
                    'teacher.quiz.builder',
                    $quiz->lesson_id
                )
                ->with(
                    'error',
                    'AI generation needs at least one published Reading lesson with content in this course.'
                );
        }


        /*
         * Project-wide safety limits (config/services.php, .env):
         * - PATHWISE_AI_GENERATIONS_PER_MINUTE requests per minute (default 4);
         * - PATHWISE_AI_GENERATIONS_PER_HOUR successful generations per hour
         *   (default 20). The hour starts at the first counted generation and
         *   resets 60 minutes later.
         *
         * One generation request may create up to 10 questions.
         */
        $minuteKey =
            'pathwise:gemini:quiz:minute';

        $hourlyKey =
            'pathwise:gemini:quiz:hourly';

        $perMinute = max(1, (int) config('services.pathwise.ai_generations_per_minute', 4));
        $perHour = max(1, (int) config('services.pathwise.ai_generations_per_hour', 20));


        if (
            RateLimiter::tooManyAttempts(
                $minuteKey,
                $perMinute
            )
        ) {
            AiAvailability::logUnavailable('quiz generation', null, [
                'limit' => 'PathWise per-minute AI generation limit',
                'retry_after_seconds' => RateLimiter::availableIn($minuteKey),
                'teacher_id' => auth()->id(),
            ]);

            return redirect()
                ->route(
                    'teacher.quiz.builder',
                    $quiz->lesson_id
                )
                ->with(
                    'error',
                    AiAvailability::MESSAGE
                )->withInput($request->except('_token'));
        }


        if (
            RateLimiter::tooManyAttempts(
                $hourlyKey,
                $perHour
            )
        ) {
            AiAvailability::logUnavailable('quiz generation', null, [
                'limit' => 'PathWise hourly AI generation limit',
                'retry_after_seconds' => RateLimiter::availableIn($hourlyKey),
                'teacher_id' => auth()->id(),
            ]);

            return redirect()
                ->route(
                    'teacher.quiz.builder',
                    $quiz->lesson_id
                )
                ->with(
                    'error',
                    AiAvailability::HOURLY_LIMIT_MESSAGE
                )->withInput($request->except('_token'));
        }


        RateLimiter::hit(
            $minuteKey,
            60
        );


        try {
            $candidateCount =
                min(
                    10,
                    $requestedCount + 2
                );


            $generatedQuestions =
                $geminiQuizService
                    ->generateQuestions(
                        $quiz->course,
                        $candidateCount,
                        $validated['difficulty']
                    );


            /*
             * Count only a successful Gemini generation
             * against the PathWise hourly safety limit.
             */
            RateLimiter::hit(
                $hourlyKey,
                3600
            );


            $generatedCount = $this->saveGeneratedQuestions(
                $quiz,
                $generatedQuestions,
                $requestedCount,
                $validated['revision']
            );

            if ($generatedCount === 0) {
                return redirect()->route('teacher.quiz.builder', $quiz->lesson_id)
                    ->with('error', 'Gemini generated questions that already exist in this quiz. No duplicate questions were added.');
            }

            $successMessage =
                $generatedCount
                .
                ' AI-generated '
                .
                (
                    $generatedCount === 1
                        ? 'question was'
                        : 'questions were'
                )
                .
                ' added successfully.';


            if (
                $generatedCount
                <
                $requestedCount
            ) {
                $successMessage .=
                    ' Only new questions within the quiz limit were saved.';
            }


            if ($quiz->is_published) {
                $successMessage .= ' The quiz was returned to draft.';
            }

            $successMessage .= ' The questions are saved. Review and edit them before publishing the quiz.';


            return redirect()
                ->route(
                    'teacher.quiz.builder',
                    $quiz->lesson_id
                )
                ->with('quiz_saved', true)
                ->with('success', $successMessage);
        } catch (ValidationException|HttpExceptionInterface $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            // Gemini unreachable, over quota or rate-limited, or answering
            // with an HTTP error: the friendly message only; the details
            // go to the log.
            if (AiAvailability::isUnavailable($exception)) {
                AiAvailability::logUnavailable('quiz generation', $exception, [
                    'quiz_id' => $quiz->id,
                    'teacher_id' => auth()->id(),
                ]);

                return redirect()
                    ->route(
                        'teacher.quiz.builder',
                        $quiz->lesson_id
                    )
                    ->with(
                        'error',
                        AiAvailability::MESSAGE
                    )->withInput($request->except('_token'));
            }

            // Do not turn programming or persistence failures into AI messages.
            if (! $exception instanceof AiResponseException) throw $exception;
            AiAvailability::logUnavailable('quiz generation', $exception, ['quiz_id' => $quiz->id]);


            return redirect()
                ->route(
                    'teacher.quiz.builder',
                    $quiz->lesson_id
                )
                ->with(
                    'error',
                    'Gemini could not generate questions right now. Your quiz was not changed. Please try again later.'
                )->withInput($request->except('_token'));
        }
    }



    /*
    |--------------------------------------------------------------------------
    | TEACHER - ADD QUESTION
    |--------------------------------------------------------------------------
    */

    public function teacherStoreQuestion(Request $request, Quiz $quiz)
    {
        $this->ensureTeacherCanModifyQuiz($quiz);
        $validated = $request->validate($this->questionRules() + ['revision' => ['required', 'string', 'size:64']]);
        $this->validateCorrectOption($validated);

        DB::transaction(function () use ($quiz, $validated) {
            $current = $this->lockTeacherQuiz($quiz, $validated['revision']);
            unset($validated['revision']);
            $current->questions()->create($this->questionValues($validated));
        }, 3);

        return redirect()->route('teacher.quiz.builder', $quiz->lesson_id)
            ->with('success', 'Question added successfully.');
    }

    public function teacherUpdateQuestion(Request $request, Quiz $quiz, QuizQuestion $question)
    {
        $this->ensureTeacherCanModifyQuiz($quiz);
        abort_unless((int) $question->quiz_id === (int) $quiz->id, 404);
        $validated = $request->validate($this->questionRules() + ['revision' => ['required', 'string', 'size:64']]);
        $this->validateCorrectOption($validated);

        DB::transaction(function () use ($quiz, $question, $validated) {
            $current = $this->lockTeacherQuiz($quiz, $validated['revision']);
            $target = $current->questions->find($question->id);
            abort_unless($target, 404);
            unset($validated['revision']);
            $target->update($this->questionValues($validated));
        }, 3);

        return redirect()->route('teacher.quiz.builder', $quiz->lesson_id)
            ->with('success', 'Question updated.');
    }

    public function teacherDeleteQuestion(Request $request, Quiz $quiz, QuizQuestion $question)
    {
        $this->ensureTeacherCanModifyQuiz($quiz);
        abort_unless((int) $question->quiz_id === (int) $quiz->id, 404);
        $validated = $request->validate(['revision' => ['required', 'string', 'size:64']]);

        DB::transaction(function () use ($quiz, $question, $validated) {
            $current = $this->lockTeacherQuiz($quiz, $validated['revision']);
            $target = $current->questions->find($question->id);
            abort_unless($target, 404);
            if ($current->is_published && $current->questions->count() === 1) {
                throw ValidationException::withMessages([
                    'quiz' => 'Return the quiz to draft or add another question before deleting its last question.',
                ]);
            }
            $target->delete();
        }, 3);

        return redirect()->route('teacher.quiz.builder', $quiz->lesson_id)
            ->with('success', 'Question deleted.');
    }

    private function lockTeacherQuiz(Quiz $quiz, string $revision): Quiz
    {
        $course = Course::lockForUpdate()->findOrFail($quiz->course_id);
        $this->ensureTeacherCanModifyCourse($course);
        $lesson = $quiz->lesson_id ? Lesson::lockForUpdate()->find($quiz->lesson_id) : null;
        abort_unless(
            $lesson && $lesson->lesson_type === 'quiz' && (int) $lesson->course_id === (int) $course->id,
            422,
            'This quiz is no longer linked to a valid quiz lesson.'
        );

        $current = Quiz::lockForUpdate()->findOrFail($quiz->id);
        abort_unless((int) $current->course_id === (int) $course->id
            && (int) $current->lesson_id === (int) $lesson->id, 409, 'This quiz moved while you were editing.');

        $current->load(['questions' => fn ($questions) => $questions->orderBy('id')->lockForUpdate()]);
        $this->requireQuizRevision($current, $revision);

        return $current;
    }

    private function saveGeneratedQuestions(Quiz $quiz, array $generated, int $requestedCount, string $revision): int
    {
        return DB::transaction(function () use ($quiz, $generated, $requestedCount, $revision) {
            $current = $this->lockTeacherQuiz($quiz, $revision);

            $limit = min($requestedCount, 50 - $current->questions->count());
            if ($limit <= 0) {
                throw ValidationException::withMessages(['question_count' => 'This quiz already has 50 or more questions.']);
            }

            $seen = $current->questions->mapWithKeys(fn (QuizQuestion $question) => [
                $this->questionKey($question->question) => true,
            ])->all();

            $saved = 0;
            foreach ($generated as $question) {
                $key = $this->questionKey($question['question']);
                if (isset($seen[$key])) {
                    continue;
                }

                $current->questions()->create($question);
                $seen[$key] = true;
                if (++$saved === $limit) {
                    break;
                }
            }

            // New questions must not become available as a side effect of
            // AI generation. The teacher can publish the reviewed quiz from
            // the builder after generation completes.
            if ($saved > 0 && $current->is_published) {
                $current->is_published = false;
                $current->save();
            }

            return $saved;
        }, 3);
    }

    private function questionKey(string $question): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $question) ?? $question));
    }

    private function questionRules(): array
    {
        return [
            'question' => ['required', 'string'],
            'option_a' => ['required', 'string', 'max:255'],
            'option_b' => ['required', 'string', 'max:255'],
            'option_c' => ['nullable', 'string', 'max:255'],
            'option_d' => ['nullable', 'string', 'max:255'],
            'correct_answer' => ['required', 'in:A,B,C,D'],
            'points' => ['required', 'integer', 'min:1', 'max:100'],
        ];
    }

    private function questionValues(array $question): array
    {
        return $question + ['option_c' => null, 'option_d' => null];
    }

    private function validateCorrectOption(array $validated, string $errorKey = 'correct_answer'): void
    {
        $answer = $validated['correct_answer'];
        $field = 'option_'.strtolower($answer);

        if (blank($validated[$field] ?? null)) {
            throw ValidationException::withMessages([$errorKey => 'Fill in option '.$answer.' for the selected correct answer.']);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | STUDENT - QUIZ ACCESS GUARD
    |--------------------------------------------------------------------------
    */

    private function loadStudentQuiz(Quiz $quiz, array $relations): Quiz
    {
        return DB::transaction(function () use ($quiz, $relations) {
            // Read the current publication state and questions together with
            // the builder's writes serialized on the same quiz row.
            $current = Quiz::sharedLock()->findOrFail($quiz->id);
            $current->load($relations);
            $this->ensureStudentCanAccessQuiz($current);

            return $current;
        }, 3);
    }

    private function ensureStudentCanAccessQuiz(
        Quiz $quiz
    ): void {
        $quiz->loadMissing([
            'course',
            'lesson',
        ]);

        $course = $quiz->course;

        if (!$course) {
            abort(
                404,
                'Course not found.'
            );
        }

        if (
            strtolower(
                trim(
                    (string) $course->status
                )
            )
            !==
            'published'
        ) {
            abort(
                403,
                'This course is not currently available to students.'
            );
        }

        if (!(bool) $quiz->is_published) {
            abort(
                403,
                'This quiz is not currently available to students.'
            );
        }

        /*
         * If this is a lesson-linked quiz, make sure the linked lesson
         * really belongs to the same course and is a quiz lesson.
         */
        if ($quiz->lesson_id) {
            if (
                !$quiz->lesson
                ||
                (int) $quiz->lesson->course_id
                    !==
                (int) $course->id
                ||
                strtolower(
                    trim(
                        (string) $quiz->lesson->lesson_type
                    )
                )
                    !==
                'quiz'
            ) {
                abort(
                    404,
                    'Quiz lesson not found.'
                );
            }
            abort_unless($quiz->lesson->is_published, 403, 'This quiz lesson is not currently available to students.');
        }

        // Cancelled enrollments no longer give access (Enrollment::ACCESS_STATUSES).
        $isEnrolled = Enrollment::where(
                'student_id',
                auth()->id()
            )
            ->where(
                'course_id',
                $course->id
            )
            ->withAccess()
            ->exists();

        if (!$isEnrolled) {
            abort(
                403,
                'You must have an active enrollment in this course to access this quiz.'
            );
        }
    }



    /*
    |--------------------------------------------------------------------------
    | STUDENT - TAKE QUIZ
    |--------------------------------------------------------------------------
    */

    public function take(Quiz $quiz)
    {
        $quiz = $this->loadStudentQuiz($quiz, ['course', 'lesson', 'questions']);
        $studentId = (int) auth()->id();

        // Sequential lessons: a quiz lesson waits for the lessons before it,
        // and the final quiz for every lesson (also when opened by URL).
        if ($locked = LessonSequence::for($quiz->course, $studentId)->quizLockReason($quiz)) {
            return redirect()
                ->route('student.learn.course', $quiz->course)
                ->with('error', 'This quiz is locked. '.$locked);
        }

        // A timed attempt whose time ran out is finalized now (works
        // without the scheduler): saved answers or 0%, per the quiz.
        QuizAttempts::finalizeExpired($studentId, [$quiz->id]);

        // Opening or refreshing the quiz never uses an attempt by itself:
        // an untimed quiz counts on submission, a timed quiz reserves its
        // slot once when the attempt starts (refreshes resume it).
        $grade = QuizGrading::for($quiz, $studentId);
        $attemptsUsed = $grade?->attemptsUsed ?? 0;
        // Includes extra attempts a teacher granted to this student.
        $attemptLimit = QuizAttemptGrants::limitFor($quiz, $studentId);
        $attemptsExhausted = $attemptLimit !== null && $attemptsUsed >= $attemptLimit;
        // Average/Lowest: no retake once the student's grade is a pass.
        $retakeClosed = (bool) $grade?->retakeClosedAfterPass();

        $attempt = QuizAttempts::openAttempt($quiz, $studentId);
        $attemptToken = null;

        if ($attempt) {
            // An attempt already started keeps its reserved slot.
            $attemptsExhausted = false;
            $retakeClosed = false;
        } elseif (! $attemptsExhausted && ! $retakeClosed) {
            if ($quiz->timeLimitMinutes() !== null) {
                [$state, $attempt] = QuizAttempts::startOrResume($quiz, $studentId);

                $attemptsExhausted = $state === 'limit_reached';
                $retakeClosed = $state === 'retake_closed';

                if ($state === 'untimed') {
                    $attemptToken = Str::random(40);
                }
            } else {
                // Untimed: identifies this opened page, so submitting it
                // twice counts once.
                $attemptToken = Str::random(40);
            }
        }

        // Quiz time limit (Manuscript Table 13: time_limit_minutes). The
        // deadline is stored with the attempt, so refreshing, another tab
        // or clearing cookies never resets the timer.
        $secondsRemaining = $attempt?->secondsRemaining();
        $attemptToken = $attempt?->attempt_token ?? $attemptToken;
        $savedAnswers = $attempt?->answers ?? [];
        $timeoutBehavior = $attempt?->timeout_behavior;

        $lessonNav = LessonNavigation::build(
            $quiz->course,
            $studentId,
            $quiz->lesson,
            $quiz->lesson_id ? null : $quiz,
        );

        return view(
            'Student.take-quiz',
            compact(
                'quiz',
                'secondsRemaining',
                'lessonNav',
                'grade',
                'attemptsUsed',
                'attemptLimit',
                'attemptsExhausted',
                'retakeClosed',
                'attemptToken',
                'savedAnswers',
                'timeoutBehavior'
            )
        );
    }

    /*
    |--------------------------------------------------------------------------
    | STUDENT - AUTOSAVE ANSWERS (timed attempts)
    |--------------------------------------------------------------------------
    */

    public function autosave(Request $request, Quiz $quiz)
    {
        $quiz = $this->loadStudentQuiz($quiz, ['questions']);
        $this->ensureQuizUnlocked($quiz);

        // Always answered in JSON (this app renders validation errors as
        // redirects outside api/*), so the page script can read it.
        $validator = Validator::make($request->all(), [
            'attempt_token' => ['required', 'string', 'alpha_num', 'size:40'],
            'answers' => ['present', 'array', 'max:500'],
            'answers.*' => ['nullable', 'string', 'in:A,B,C,D'],
        ]);

        if ($validator->fails()) {
            return response()->json(['saved' => false, 'status' => 'invalid'], 422);
        }

        $validated = $validator->validated();

        $status = QuizAttempts::autosave($quiz, (int) auth()->id(), $validated['attempt_token'], $validated['answers']);

        return response()->json(
            ['saved' => $status === 'saved', 'status' => $status],
            match ($status) {
                'saved' => 200,
                'not_found' => 404,
                default => 409,
            }
        );
    }

    /*
    |--------------------------------------------------------------------------
    | STUDENT - SUBMIT QUIZ
    |--------------------------------------------------------------------------
    */

    public function submit(
        Request $request,
        Quiz $quiz
    ) {
        $quiz = $this->loadStudentQuiz($quiz, ['questions', 'lesson', 'course.category', 'course.lessons']);
        $studentId = (int) auth()->id();
        $this->ensureQuizUnlocked($quiz);

        $request->validate([
            'attempt_token' => ['nullable', 'string', 'alpha_num', 'size:40'],
            'timed_out' => ['nullable', 'boolean'],
        ]);

        $token = $request->input('attempt_token');
        $posted = $quiz->questions
            ->mapWithKeys(fn ($question) => [$question->id => $request->input('question_'.$question->id)])
            ->all();

        $attempt = filled($token)
            ? QuizAttempt::where('attempt_token', $token)
                ->where('student_id', $studentId)
                ->where('quiz_id', $quiz->id)
                ->first()
            : null;

        if ($attempt) {
            // TIMED attempt.
            if (! $attempt->isInProgress()) {
                return $this->alreadySubmitted($quiz);
            }

            if (QuizAttempts::isPastGrace($attempt)) {
                // Too late: handled as a timeout, so the posted answers are
                // ignored (auto_submit grades only the saved answers, zero
                // records 0%).
                [$status, $result] = QuizAttempts::finalizeTimedOut($attempt);

                return $status === 'recorded'
                    ? $this->afterRecorded($quiz, $studentId, $result)
                    : $this->alreadySubmitted($quiz);
            }

            // On time (the countdown at 0:00 sends timed_out=1).
            $timedOut = $request->boolean('timed_out');
            $zero = $timedOut && $attempt->timeout_behavior === Quiz::TIMEOUT_ZERO;

            [$status, $result] = QuizAttempts::finalize(
                $quiz,
                $studentId,
                $zero ? QuizAttempts::zero($quiz) : QuizAttempts::score($quiz, $posted),
                $attempt->attempt_token,
                match (true) {
                    $zero => QuizResult::COMPLETION_TIMEOUT_ZERO,
                    $timedOut => QuizResult::COMPLETION_TIMEOUT_AUTO_SUBMIT,
                    default => QuizResult::COMPLETION_SUBMITTED,
                },
                $attempt->id,
            );
        } elseif ($quiz->timeLimitMinutes() !== null) {
            // A timed quiz needs the attempt started by opening the quiz.
            return redirect()
                ->route('student.quiz.take', $quiz)
                ->with('error', 'Your quiz session was not found or has expired. Please start the quiz again.');
        } else {
            // UNTIMED quiz (unchanged flow).
            [$status, $result] = QuizAttempts::finalize(
                $quiz,
                $studentId,
                QuizAttempts::score($quiz, $posted),
                $token,
                QuizResult::COMPLETION_SUBMITTED,
            );
        }

        if ($status === 'duplicate') {
            return $this->alreadySubmitted($quiz);
        }

        if ($status === 'retake_closed') {
            return redirect()
                ->route('student.quiz.take', $quiz)
                ->with('error', 'You have already passed this quiz. Its grade uses your '.($quiz->gradingMethod() === Quiz::GRADING_AVERAGE ? 'average' : 'lowest').' score, so retakes are closed and this submission was not recorded.');
        }

        if ($status === 'limit_reached') {
            return redirect()
                ->route('student.quiz.take', $quiz)
                ->with('error', 'You have used all '.QuizAttemptGrants::limitFor($quiz, $studentId).' attempts for this quiz, so this submission was not recorded.');
        }

        QuizCompletion::afterAttempt($quiz, $studentId, (float) $result->percentage);

        return $this->afterRecorded($quiz, $studentId, $result);
    }

    /** Sequential lessons: a locked quiz cannot be saved or submitted. */
    private function ensureQuizUnlocked(Quiz $quiz): void
    {
        $quiz->loadMissing('course');

        abort_if(
            LessonSequence::for($quiz->course, (int) auth()->id())->quizLocked($quiz),
            403,
            'This quiz is locked. Complete the previous lessons first.'
        );
    }

    private function alreadySubmitted(Quiz $quiz)
    {
        return redirect()
            ->route('student.learn.course', $quiz->course)
            ->with('success', 'This quiz attempt was already submitted.');
    }

    /** The message after an attempt was recorded (progress already synced). */
    private function afterRecorded(Quiz $quiz, int $studentId, QuizResult $result)
    {
        $percentage = (float) $result->percentage;

        $message = match ($result->completion_type) {
            QuizResult::COMPLETION_TIMEOUT_ZERO => 'Time ran out, so this attempt was recorded as 0%.',
            QuizResult::COMPLETION_TIMEOUT_AUTO_SUBMIT => 'Time ran out, so your saved answers were submitted. Your score is '.$percentage.'%.',
            default => 'Quiz submitted. Your score is '.$percentage.'%.',
        };

        return redirect()
            ->route('student.learn.course', $quiz->course)
            ->with('success', $message.$this->gradeSummary(QuizGrading::for($quiz, $studentId)));
    }

    /**
     * Extra wording after a submission: the effective grade when the quiz
     * is not graded by the latest attempt, and the attempts left when the
     * quiz has a limit. Empty for legacy unlimited quizzes.
     */
    private function gradeSummary(?QuizGrade $grade): string
    {
        if (! $grade) {
            return '';
        }

        $summary = '';

        if ($grade->method !== Quiz::GRADING_LATEST) {
            $summary .= ' Your quiz grade ('.strtolower($grade->scoreLabel).') is '
                .rtrim(rtrim(number_format($grade->percentage, 2, '.', ''), '0'), '.').'%.';
        }

        if ($grade->attemptsLeft() !== null) {
            $summary .= ' Attempts left: '.$grade->attemptsLeft().' of '.$grade->maxAttempts.'.';
        }

        return $summary;
    }
}
