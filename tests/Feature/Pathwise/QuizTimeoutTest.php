<?php

use App\Models\AuditLog;
use App\Models\Enrollment;
use App\Models\Lesson;
use App\Models\LessonProgress;
use App\Models\Quiz;
use App\Models\QuizAttempt;
use App\Models\QuizQuestion;
use App\Models\QuizResult;
use App\Support\CertificateEligibility;
use App\Support\QuizAttempts;
use App\Support\QuizGrading;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\UniqueConstraintViolationException;

/*
| Timer correction: timed attempts stored in the database, autosave, and
| what happens when time runs out (auto_submit = grade the saved answers,
| zero = 0%). A started attempt reserves an attempt slot and becomes exactly
| one result. Untimed quizzes keep the previous flow.
*/

/** A published course, an enrolled student and a timed final quiz with 2 questions. */
function toSetup(array $quizAttributes = []): array
{
    $teacher = pathwiseApprovedTeacher();
    $student = pathwiseUser('student');
    $course = pathwiseCourse($teacher, ['status' => 'published']);

    Enrollment::create([
        'student_id' => $student->id,
        'course_id' => $course->id,
        'status' => 'active',
        'enrolled_at' => now(),
        'progress_percentage' => 0,
    ]);

    $quiz = Quiz::create(array_merge([
        'course_id' => $course->id,
        'title' => 'Timed Final',
        'passing_score' => 50,
        'time_limit_minutes' => 10,
        'is_published' => true,
        'questions_per_page' => 5,
        'grading_method' => 'highest',
    ], $quizAttributes));

    foreach ([1, 2] as $number) {
        QuizQuestion::create([
            'quiz_id' => $quiz->id,
            'question' => 'Question '.$number.'?',
            'option_a' => 'Right '.$number,
            'option_b' => 'Wrong '.$number,
            'correct_answer' => 'A',
            'points' => 1,
        ]);
    }

    return [$student, $quiz->fresh(), $course, $teacher];
}

/** question id => letter, with $correct of the 2 right. */
function toAnswerMap(Quiz $quiz, int $correct): array
{
    return $quiz->questions()->orderBy('id')->get()->values()
        ->mapWithKeys(fn ($question, $index) => [$question->id => $index < $correct ? 'A' : 'B'])
        ->all();
}

function toPosted(Quiz $quiz, int $correct): array
{
    return collect(toAnswerMap($quiz, $correct))->mapWithKeys(fn ($letter, $id) => ['question_'.$id => $letter])->all();
}

function toOpen($test, $student, Quiz $quiz): string
{
    return $test->actingAs($student)->get(route('student.quiz.take', $quiz))->assertOk()->viewData('attemptToken');
}

function toAutosave($test, $student, Quiz $quiz, string $token, array $answers)
{
    return $test->actingAs($student)->postJson(route('student.quiz.autosave', $quiz), [
        'attempt_token' => $token,
        'answers' => $answers,
    ]);
}

function toCompleteLesson($course, $student): void
{
    $lesson = Lesson::create(['course_id' => $course->id, 'title' => 'Intro', 'content' => 'x', 'lesson_type' => 'text',
        'lesson_order' => 1, 'is_preview' => false, 'is_published' => true]);
    LessonProgress::create(['student_id' => $student->id, 'lesson_id' => $lesson->id, 'status' => 'completed', 'completed_at' => now()]);
}

/*
|--------------------------------------------------------------------------
| One attempt, one timer
|--------------------------------------------------------------------------
*/

test('opening a timed quiz starts one database attempt; refreshes and other tabs reuse it', function () {
    [$student, $quiz] = toSetup();

    $first = toOpen($this, $student, $quiz);
    $this->travel(2)->minutes();
    $second = toOpen($this, $student, $quiz);

    $this->actingAs($student)->get(route('student.quiz.take', $quiz))->assertSee('08:00');

    $attempt = QuizAttempt::sole();
    expect($second)->toBe($first)
        ->and($attempt->attempt_token)->toBe($first)
        ->and($attempt->status)->toBe(QuizAttempt::IN_PROGRESS)
        ->and($attempt->time_limit_minutes)->toBe(10)
        ->and($attempt->timeout_behavior)->toBe(Quiz::TIMEOUT_AUTO_SUBMIT)
        ->and(QuizResult::count())->toBe(0);
});

test('clearing cookies or the session does not restart the timer', function () {
    [$student, $quiz] = toSetup();

    $token = toOpen($this, $student, $quiz);
    $this->travel(4)->minutes();

    $this->flushSession();
    $this->app['auth']->forgetGuards();

    $this->actingAs($student)->get(route('student.quiz.take', $quiz))->assertOk()
        ->assertSee('06:00')
        ->assertViewHas('attemptToken', $token);

    expect(QuizAttempt::count())->toBe(1);
});

test('a database constraint allows only one open attempt per student and quiz', function () {
    [$student, $quiz] = toSetup();
    toOpen($this, $student, $quiz);

    expect(fn () => QuizAttempt::create([
        'quiz_id' => $quiz->id, 'student_id' => $student->id, 'attempt_token' => str_repeat('z', 40),
        'open_key' => QuizAttempt::openKey($student->id, $quiz->id), 'status' => QuizAttempt::IN_PROGRESS,
        'started_at' => now(), 'expires_at' => now()->addMinutes(10), 'time_limit_minutes' => 10,
        'timeout_behavior' => Quiz::TIMEOUT_AUTO_SUBMIT,
    ]))->toThrow(UniqueConstraintViolationException::class);
});

test('the attempt keeps the deadline it started with when the time limit is changed', function () {
    [$student, $quiz] = toSetup(['time_limit_minutes' => 10]);

    toOpen($this, $student, $quiz);
    $quiz->update(['time_limit_minutes' => 30]);
    $this->travel(1)->minutes();

    $this->actingAs($student)->get(route('student.quiz.take', $quiz))->assertSee('09:00');
});

/*
|--------------------------------------------------------------------------
| Autosave
|--------------------------------------------------------------------------
*/

test('answers are autosaved and restored when the page is reopened', function () {
    [$student, $quiz] = toSetup();
    $token = toOpen($this, $student, $quiz);
    [$first, $second] = $quiz->questions()->orderBy('id')->pluck('id')->all();

    toAutosave($this, $student, $quiz, $token, [$first => 'A', $second => 'B'])
        ->assertOk()->assertJson(['saved' => true]);

    expect(QuizAttempt::sole()->answers)->toBe([(string) $first => 'A', (string) $second => 'B']);

    $html = $this->actingAs($student)->get(route('student.quiz.take', $quiz))->getContent();
    expect($html)->toMatch('/name="question_'.$first.'"\s+value="A"[^>]*checked/')
        ->toMatch('/name="question_'.$second.'"\s+value="B"[^>]*checked/');
});

test('autosave ignores unknown questions and refuses invalid letters', function () {
    [$student, $quiz] = toSetup();
    $token = toOpen($this, $student, $quiz);
    $first = $quiz->questions()->orderBy('id')->value('id');

    toAutosave($this, $student, $quiz, $token, [$first => 'A', 999999 => 'A'])->assertOk();
    expect(QuizAttempt::sole()->answers)->toBe([(string) $first => 'A']);

    toAutosave($this, $student, $quiz, $token, [$first => 'Z'])->assertUnprocessable();
});

test('autosave refuses another student, an unknown token and anything after the deadline', function () {
    [$student, $quiz] = toSetup();
    $token = toOpen($this, $student, $quiz);
    $first = $quiz->questions()->orderBy('id')->value('id');

    $other = pathwiseUser('student');
    Enrollment::create(['student_id' => $other->id, 'course_id' => $quiz->course_id, 'status' => 'active', 'enrolled_at' => now(), 'progress_percentage' => 0]);
    toAutosave($this, $other, $quiz, $token, [$first => 'A'])->assertNotFound();
    toAutosave($this, $student, $quiz, str_repeat('q', 40), [$first => 'A'])->assertNotFound();

    $this->travel(631)->seconds();
    toAutosave($this, $student, $quiz, $token, [$first => 'A'])->assertStatus(409);

    expect(QuizAttempt::sole()->answers)->toBeNull();
});

/*
|--------------------------------------------------------------------------
| Normal submission and the countdown at 0:00
|--------------------------------------------------------------------------
*/

test('a normal submission is recorded once and closes the attempt', function () {
    [$student, $quiz] = toSetup();
    $token = toOpen($this, $student, $quiz);

    $this->actingAs($student)->post(route('student.quiz.submit', $quiz), toPosted($quiz, 2) + ['attempt_token' => $token])
        ->assertSessionHas('success', fn ($message) => str_starts_with($message, 'Quiz submitted. Your score is 100%.'));
    $this->actingAs($student)->post(route('student.quiz.submit', $quiz), toPosted($quiz, 0) + ['attempt_token' => $token])
        ->assertSessionHas('success', 'This quiz attempt was already submitted.');

    $attempt = QuizAttempt::sole();
    expect(QuizResult::count())->toBe(1)
        ->and($attempt->status)->toBe(QuizAttempt::SUBMITTED)
        ->and($attempt->open_key)->toBeNull()
        ->and($attempt->quiz_result_id)->toBe(QuizResult::sole()->id)
        ->and(QuizResult::sole()->completion_type)->toBe(QuizResult::COMPLETION_SUBMITTED);
});

test('auto-submit: the countdown at 0:00 submits the answers given', function () {
    [$student, $quiz] = toSetup();
    $token = toOpen($this, $student, $quiz);
    $this->travel(10)->minutes();

    $this->actingAs($student)->post(route('student.quiz.submit', $quiz), toPosted($quiz, 1) + ['attempt_token' => $token, 'timed_out' => 1])
        ->assertSessionHas('success', fn ($message) => str_starts_with($message, 'Time ran out, so your saved answers were submitted. Your score is 50%.'));

    expect((float) QuizResult::sole()->percentage)->toBe(50.0)
        ->and(QuizResult::sole()->completion_type)->toBe(QuizResult::COMPLETION_TIMEOUT_AUTO_SUBMIT)
        ->and(QuizAttempt::sole()->status)->toBe(QuizAttempt::TIMED_OUT);
});

test('zero: the countdown at 0:00 records 0% whatever was answered', function () {
    [$student, $quiz] = toSetup(['timeout_behavior' => Quiz::TIMEOUT_ZERO]);
    $token = toOpen($this, $student, $quiz);
    $this->travel(10)->minutes();

    $this->actingAs($student)->post(route('student.quiz.submit', $quiz), toPosted($quiz, 2) + ['attempt_token' => $token, 'timed_out' => 1])
        ->assertSessionHas('success', fn ($message) => str_starts_with($message, 'Time ran out, so this attempt was recorded as 0%.'));

    expect((float) QuizResult::sole()->percentage)->toBe(0.0)
        ->and(QuizResult::sole()->remarks)->toBe('failed')
        ->and(QuizResult::sole()->completion_type)->toBe(QuizResult::COMPLETION_TIMEOUT_ZERO);
});

test('a submission within the 30-second grace is graded normally', function () {
    [$student, $quiz] = toSetup(['timeout_behavior' => Quiz::TIMEOUT_ZERO]);
    $token = toOpen($this, $student, $quiz);
    $this->travel(625)->seconds();

    $this->actingAs($student)->post(route('student.quiz.submit', $quiz), toPosted($quiz, 2) + ['attempt_token' => $token]);

    expect((float) QuizResult::sole()->percentage)->toBe(100.0)
        ->and(QuizResult::sole()->completion_type)->toBe(QuizResult::COMPLETION_SUBMITTED);
});

test('late submission under auto-submit grades only the autosaved answers', function () {
    [$student, $quiz] = toSetup();
    $token = toOpen($this, $student, $quiz);
    toAutosave($this, $student, $quiz, $token, toAnswerMap($quiz, 1))->assertOk();

    $this->travel(15)->minutes();

    // Posts two right answers, but only the saved (one right) answer counts.
    $this->actingAs($student)->post(route('student.quiz.submit', $quiz), toPosted($quiz, 2) + ['attempt_token' => $token]);

    expect((float) QuizResult::sole()->percentage)->toBe(50.0)
        ->and(QuizResult::sole()->completion_type)->toBe(QuizResult::COMPLETION_TIMEOUT_AUTO_SUBMIT);
});

test('late submission under zero records 0% and cannot replace it afterwards', function () {
    [$student, $quiz] = toSetup(['timeout_behavior' => Quiz::TIMEOUT_ZERO]);
    $token = toOpen($this, $student, $quiz);
    toAutosave($this, $student, $quiz, $token, toAnswerMap($quiz, 2))->assertOk();
    $this->travel(15)->minutes();

    $this->actingAs($student)->post(route('student.quiz.submit', $quiz), toPosted($quiz, 2) + ['attempt_token' => $token]);
    $this->actingAs($student)->post(route('student.quiz.submit', $quiz), toPosted($quiz, 2) + ['attempt_token' => $token])
        ->assertSessionHas('success', 'This quiz attempt was already submitted.');

    expect(QuizResult::count())->toBe(1)
        ->and((float) QuizResult::sole()->percentage)->toBe(0.0);
});

/*
|--------------------------------------------------------------------------
| Student never returns
|--------------------------------------------------------------------------
*/

test('an expired attempt is finalized when the student next opens the course page', function () {
    [$student, $quiz, $course] = toSetup();
    $token = toOpen($this, $student, $quiz);
    toAutosave($this, $student, $quiz, $token, toAnswerMap($quiz, 2))->assertOk();

    $this->travel(11)->minutes();
    expect(QuizResult::count())->toBe(0);

    $this->actingAs($student)->get(route('student.learn.course', $course))->assertOk();

    expect((float) QuizResult::sole()->percentage)->toBe(100.0)
        ->and(QuizAttempt::sole()->status)->toBe(QuizAttempt::TIMED_OUT);
});

test('an expired attempt is finalized when the student next opens the quiz, which then starts a fresh attempt', function () {
    [$student, $quiz] = toSetup(['timeout_behavior' => Quiz::TIMEOUT_ZERO]);
    $first = toOpen($this, $student, $quiz);
    $this->travel(11)->minutes();

    $second = toOpen($this, $student, $quiz);

    expect($second)->not->toBe($first)
        ->and(QuizResult::sole()->completion_type)->toBe(QuizResult::COMPLETION_TIMEOUT_ZERO)
        ->and(QuizAttempt::where('status', QuizAttempt::IN_PROGRESS)->count())->toBe(1);
});

test('an attempt inside the grace period is not finalized early', function () {
    [$student, $quiz] = toSetup();
    $token = toOpen($this, $student, $quiz);
    $this->travel(610)->seconds();

    $this->actingAs($student)->get(route('student.quiz.take', $quiz))->assertOk()
        ->assertViewHas('attemptToken', $token)
        ->assertViewHas('secondsRemaining', 0);

    expect(QuizResult::count())->toBe(0);
});

test('the scheduled command finalizes expired attempts once, and is scheduled every minute', function () {
    [$student, $quiz] = toSetup();
    toOpen($this, $student, $quiz);
    [$otherStudent] = toSetup();
    $otherQuiz = Quiz::latest('id')->first();
    toOpen($this, $otherStudent, $otherQuiz);

    $this->travel(11)->minutes();

    $this->artisan('quiz-attempts:finalize-expired')->expectsOutput('2 expired quiz attempts finalized.')->assertSuccessful();
    $this->artisan('quiz-attempts:finalize-expired')->expectsOutput('0 expired quiz attempts finalized.')->assertSuccessful();

    expect(QuizResult::count())->toBe(2);

    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event) => str_contains($event->command ?? '', 'quiz-attempts:finalize-expired'));
    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('* * * * *');
});

/*
|--------------------------------------------------------------------------
| Duplicates and races (sequential here; see tests/Concurrency for MySQL)
|--------------------------------------------------------------------------
*/

test('duplicate timeout finalizations record one result', function () {
    [$student, $quiz] = toSetup();
    toOpen($this, $student, $quiz);
    $this->travel(11)->minutes();
    $attempt = QuizAttempt::sole();

    expect(QuizAttempts::finalizeTimedOut($attempt)[0])->toBe('recorded')
        ->and(QuizAttempts::finalizeTimedOut($attempt)[0])->toBe('duplicate')
        ->and(QuizAttempts::finalizeExpired())->toBe(0)
        ->and(QuizResult::count())->toBe(1);
});

test('a manual submit arriving after the timeout was finalized does not add a result', function () {
    [$student, $quiz, $course] = toSetup();
    $token = toOpen($this, $student, $quiz);
    $this->travel(11)->minutes();

    $this->actingAs($student)->get(route('student.learn.course', $course));
    $this->actingAs($student)->post(route('student.quiz.submit', $quiz), toPosted($quiz, 2) + ['attempt_token' => $token])
        ->assertSessionHas('success', 'This quiz attempt was already submitted.');

    expect(QuizResult::count())->toBe(1);
});

test('a timed quiz cannot be submitted without a started attempt or with a forged token', function () {
    [$student, $quiz] = toSetup();

    $this->actingAs($student)->post(route('student.quiz.submit', $quiz), toPosted($quiz, 2))
        ->assertRedirect(route('student.quiz.take', $quiz))->assertSessionHas('error');
    $this->actingAs($student)->post(route('student.quiz.submit', $quiz), toPosted($quiz, 2) + ['attempt_token' => str_repeat('x', 40)])
        ->assertRedirect(route('student.quiz.take', $quiz))->assertSessionHas('error');

    expect(QuizResult::count())->toBe(0);
});

/*
|--------------------------------------------------------------------------
| Attempt limits, grading and the retake policy
|--------------------------------------------------------------------------
*/

test('starting reserves a slot, so a timeout uses the attempt and waiting it out is no free retry', function () {
    [$student, $quiz] = toSetup(['max_attempts' => 2]);

    foreach ([1, 2] as $attempt) {
        $this->actingAs($student)->get(route('student.quiz.take', $quiz))->assertSee('Attempt '.$attempt.' of 2');
        $this->travel(11)->minutes();
    }

    $this->actingAs($student)->get(route('student.quiz.take', $quiz))->assertOk()
        ->assertSee('data-test="quiz-no-attempts"', false)
        ->assertDontSee('Time remaining');

    expect(QuizResult::count())->toBe(2)
        ->and(QuizResult::pluck('completion_type')->unique()->all())->toBe([QuizResult::COMPLETION_TIMEOUT_AUTO_SUBMIT])
        ->and(QuizAttempt::count())->toBe(2);
});

test('a started attempt keeps its reserved slot if the limit is lowered meanwhile', function () {
    [$student, $quiz] = toSetup(['max_attempts' => 3]);
    QuizResult::create(['student_id' => $student->id, 'quiz_id' => $quiz->id, 'score' => 0, 'total_items' => 2,
        'percentage' => 0, 'remarks' => 'failed', 'attempt_number' => 1, 'completed_at' => now()]);

    $token = toOpen($this, $student, $quiz);
    $quiz->update(['max_attempts' => 1]);

    $this->actingAs($student)->post(route('student.quiz.submit', $quiz), toPosted($quiz, 2) + ['attempt_token' => $token])
        ->assertSessionHas('success');

    expect(QuizResult::count())->toBe(2);
});

test('timeout results use the quiz grading method like any attempt', function (string $method, float $expected) {
    [$student, $quiz] = toSetup(['grading_method' => $method, 'timeout_behavior' => Quiz::TIMEOUT_ZERO]);

    $token = toOpen($this, $student, $quiz);
    $this->actingAs($student)->post(route('student.quiz.submit', $quiz), toPosted($quiz, 2) + ['attempt_token' => $token]);

    if ($method === 'highest') {
        toOpen($this, $student, $quiz);
        $this->travel(11)->minutes();
        QuizAttempts::finalizeExpired();
    }

    expect(QuizGrading::for($quiz, $student->id)->percentage)->toBe($expected);
})->with([
    'highest keeps the 100%' => ['highest', 100.0],
]);

test('average: a timeout zero after a fail can still be averaged up; lowest: it can never pass', function () {
    [$student, $quiz] = toSetup(['grading_method' => 'lowest', 'timeout_behavior' => Quiz::TIMEOUT_ZERO]);

    toOpen($this, $student, $quiz);
    $this->travel(11)->minutes();
    QuizAttempts::finalizeExpired();

    $token = toOpen($this, $student, $quiz);
    $this->actingAs($student)->post(route('student.quiz.submit', $quiz), toPosted($quiz, 2) + ['attempt_token' => $token]);

    expect(QuizGrading::for($quiz, $student->id)->percentage)->toBe(0.0)
        ->and(QuizGrading::passed($quiz, $student->id))->toBeFalse();

    [$student2, $average] = toSetup(['grading_method' => 'average', 'timeout_behavior' => Quiz::TIMEOUT_ZERO, 'passing_score' => 60]);
    toOpen($this, $student2, $average);
    $this->travel(11)->minutes();
    QuizAttempts::finalizeExpired();
    foreach ([1, 2] as $round) {
        $token = toOpen($this, $student2, $average);
        $this->actingAs($student2)->post(route('student.quiz.submit', $average), toPosted($average, 2) + ['attempt_token' => $token]);
    }

    expect(QuizGrading::for($average, $student2->id)->percentage)->toBe(66.67)
        ->and(QuizGrading::passed($average, $student2->id))->toBeTrue();
});

test('average/lowest: once passed, no new timed attempt can start', function (string $method) {
    [$student, $quiz] = toSetup(['grading_method' => $method]);
    $token = toOpen($this, $student, $quiz);
    $this->actingAs($student)->post(route('student.quiz.submit', $quiz), toPosted($quiz, 2) + ['attempt_token' => $token]);

    $this->actingAs($student)->get(route('student.quiz.take', $quiz))->assertOk()
        ->assertSee('data-test="quiz-retake-closed"', false)
        ->assertDontSee('Time remaining');

    expect(QuizAttempt::count())->toBe(1);
})->with(['average', 'lowest']);

test('highest: a passed student may start another timed attempt', function () {
    [$student, $quiz] = toSetup(['grading_method' => 'highest']);
    $token = toOpen($this, $student, $quiz);
    $this->actingAs($student)->post(route('student.quiz.submit', $quiz), toPosted($quiz, 2) + ['attempt_token' => $token]);

    $this->actingAs($student)->get(route('student.quiz.take', $quiz))->assertOk()->assertSee('Time remaining');

    expect(QuizAttempt::where('status', QuizAttempt::IN_PROGRESS)->count())->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Progress and certificates
|--------------------------------------------------------------------------
*/

test('a passing auto-submitted timeout completes the course like a submission', function () {
    [$student, $quiz, $course] = toSetup();
    toCompleteLesson($course, $student);

    $token = toOpen($this, $student, $quiz);
    toAutosave($this, $student, $quiz, $token, toAnswerMap($quiz, 2))->assertOk();
    $this->travel(11)->minutes();

    // Never came back; the scheduler (no signed-in user) finalizes it.
    $this->app['auth']->forgetGuards();
    $this->artisan('quiz-attempts:finalize-expired')->assertSuccessful();

    expect(QuizGrading::passed($quiz, $student->id))->toBeTrue()
        ->and(Enrollment::where('student_id', $student->id)->value('status'))->toBe('completed')
        ->and(CertificateEligibility::lessonsAndQuizComplete($course, $student->id))->toBeTrue();
});

test('a zero timeout on a final quiz keeps the course in progress', function () {
    [$student, $quiz, $course] = toSetup(['timeout_behavior' => Quiz::TIMEOUT_ZERO]);
    toCompleteLesson($course, $student);

    toOpen($this, $student, $quiz);
    $this->travel(11)->minutes();
    $this->actingAs($student)->get(route('student.learn.course', $course))->assertOk()
        ->assertSee('Retake Final Quiz');

    expect(Enrollment::where('student_id', $student->id)->value('status'))->toBe('active')
        ->and(CertificateEligibility::lessonsAndQuizComplete($course, $student->id))->toBeFalse();
});

/*
|--------------------------------------------------------------------------
| Untimed quizzes and existing data
|--------------------------------------------------------------------------
*/

test('untimed quizzes keep the previous flow: no attempt rows, no autosave', function () {
    [$student, $quiz] = toSetup(['time_limit_minutes' => null]);

    $token = toOpen($this, $student, $quiz);
    $this->actingAs($student)->get(route('student.quiz.take', $quiz))->assertDontSee('data-autosave-url', false)->assertDontSee('Time remaining');
    $this->actingAs($student)->post(route('student.quiz.submit', $quiz), toPosted($quiz, 2) + ['attempt_token' => $token])
        ->assertSessionHas('success', fn ($message) => str_starts_with($message, 'Quiz submitted.'));

    expect(QuizAttempt::count())->toBe(0)
        ->and(QuizResult::sole()->completion_type)->toBe(QuizResult::COMPLETION_SUBMITTED);
});

test('the migration gives existing quizzes auto-submit and leaves old results untouched', function () {
    $migration = require database_path('migrations/2026_12_01_120000_create_quiz_attempts_table.php');
    [$student, $quiz] = toSetup();
    QuizResult::create(['student_id' => $student->id, 'quiz_id' => $quiz->id, 'score' => 1, 'total_items' => 2,
        'percentage' => 50, 'remarks' => 'passed', 'attempt_number' => 1, 'completed_at' => now()]);

    $migration->down();
    expect(Schema::hasTable('quiz_attempts'))->toBeFalse()
        ->and(Schema::hasColumn('quizzes', 'timeout_behavior'))->toBeFalse();
    $migration->up();

    expect(DB::table('quizzes')->where('id', $quiz->id)->value('timeout_behavior'))->toBe('auto_submit')
        ->and(DB::table('quiz_results')->value('completion_type'))->toBeNull()
        ->and((float) DB::table('quiz_results')->value('percentage'))->toBe(50.0);
});

test('the quiz page explains what happens when time runs out', function () {
    [$student, $quiz] = toSetup();
    $this->actingAs($student)->get(route('student.quiz.take', $quiz))
        ->assertSee('When time runs out, your saved answers are submitted automatically.');

    [$student2, $zeroQuiz] = toSetup(['timeout_behavior' => Quiz::TIMEOUT_ZERO]);
    $this->actingAs($student2)->get(route('student.quiz.take', $zeroQuiz))
        ->assertSee('When time runs out, this attempt is recorded as 0%.');
});

/*
|--------------------------------------------------------------------------
| Builders
|--------------------------------------------------------------------------
*/

test('both builders offer the timeout behavior and the Lowest warning', function () {
    $teacher = pathwiseApprovedTeacher();
    $course = pathwiseCourse($teacher, ['status' => 'draft']);
    $lesson = Lesson::create(['course_id' => $course->id, 'title' => 'Quiz lesson', 'lesson_type' => 'quiz',
        'lesson_order' => 1, 'is_preview' => false, 'is_published' => true]);

    $pages = [
        $this->actingAs($teacher)->get(route('teacher.quiz.builder', $lesson))->assertOk(),
        $this->actingAs(pathwiseUser('super_admin'))->get(route('quizzes.create'))->assertOk(),
    ];

    foreach ($pages as $page) {
        $page->assertSee('When time runs out')
            ->assertSee('Submit saved answers')
            ->assertSee('Score zero')
            ->assertSee("One failed or timed-out attempt means the quiz can't be passed.")
            ->assertSee('data-test="grading-warning-lowest"', false);

        expect($page->getContent())->toMatch('/name="timeout_behavior" value="auto_submit"[^>]*checked/');
    }
});

test('the admin form saves the timeout behavior and audits the change on a published quiz', function () {
    [, $quiz] = toSetup();
    $superAdmin = pathwiseUser('super_admin');

    $this->actingAs($superAdmin)->put(route('quizzes.update', $quiz), [
        'course_id' => $quiz->course_id, 'title' => $quiz->title, 'passing_score' => 50, 'time_limit_minutes' => 10,
        'is_published' => 1, 'questions_per_page' => 5, 'grading_method' => 'highest', 'timeout_behavior' => 'zero',
    ])->assertSessionHasNoErrors();

    expect($quiz->fresh()->timeout_behavior)->toBe('zero')
        ->and(AuditLog::where('quiz_id', $quiz->id)->sole()->only(['action', 'old_value', 'new_value']))
        ->toBe(['action' => AuditLog::QUIZ_TIMEOUT_BEHAVIOR_CHANGED, 'old_value' => 'auto_submit', 'new_value' => 'zero']);

    $this->actingAs($superAdmin)->put(route('quizzes.update', $quiz), [
        'course_id' => $quiz->course_id, 'title' => $quiz->title, 'passing_score' => 50, 'time_limit_minutes' => 10,
        'is_published' => 1, 'questions_per_page' => 5, 'grading_method' => 'highest', 'timeout_behavior' => 'later',
    ])->assertSessionHasErrors('timeout_behavior');
});

test('the teacher builder saves the timeout behavior', function () {
    $teacher = pathwiseApprovedTeacher();
    $course = pathwiseCourse($teacher, ['status' => 'draft']);
    $lesson = Lesson::create(['course_id' => $course->id, 'title' => 'Quiz lesson', 'lesson_type' => 'quiz',
        'lesson_order' => 1, 'is_preview' => false, 'is_published' => true]);
    $this->actingAs($teacher);
    $revision = $this->get(route('teacher.quiz.builder', $lesson))->viewData('quizRevision');

    $this->post(route('teacher.quiz.save', $lesson), [
        'revision' => $revision, 'title' => 'Timed', 'passing_score' => 60, 'time_limit_minutes' => 15,
        'questions_per_page' => 5, 'grading_method' => 'average', 'timeout_behavior' => 'zero',
    ])->assertSessionHasNoErrors();

    expect(Quiz::where('lesson_id', $lesson->id)->sole()->timeoutBehavior())->toBe(Quiz::TIMEOUT_ZERO);
});
