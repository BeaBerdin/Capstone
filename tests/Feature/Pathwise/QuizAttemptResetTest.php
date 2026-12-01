<?php

use App\Models\AuditLog;
use App\Models\Certificate;
use App\Models\Course;
use App\Models\Department;
use App\Models\Enrollment;
use App\Models\Quiz;
use App\Models\QuizAttempt;
use App\Models\QuizAttemptGrant;
use App\Models\QuizAttemptReset;
use App\Models\QuizQuestion;
use App\Models\QuizResult;
use App\Models\User;
use App\Support\QuizAttemptGrants;
use App\Support\QuizAttemptResets;
use App\Support\QuizAttempts;
use App\Support\QuizGrading;
use Illuminate\Support\Facades\Notification;

/*
| Reset quiz attempts (teacher Quiz Results page): one student, or every
| student who has not passed. Results are never deleted: they are marked
| Reset, stay in the history, and no longer count toward the attempt limit
| or the grade. Open timed attempts are finalized first. Certificates and
| completed courses do not change. Every reset is in the Audit Log.
*/

beforeEach(function () {
    $this->withoutVite();
    Notification::fake();
});

/** @return array{0: User, 1: Quiz, 2: Course, 3: User} */
function raSetup(array $quizAttributes = []): array
{
    $teacher = pathwiseApprovedTeacher();
    $student = pathwiseUser('student');
    $course = pathwiseCourse($teacher, ['status' => 'published']);
    raEnroll($student, $course);

    $quiz = Quiz::create(array_merge([
        'course_id' => $course->id, 'title' => 'Final Check', 'passing_score' => 75,
        'questions_per_page' => 5, 'max_attempts' => 2, 'grading_method' => 'highest', 'is_published' => true,
    ], $quizAttributes));

    foreach ([1, 2] as $number) {
        QuizQuestion::create(['quiz_id' => $quiz->id, 'question' => 'Q'.$number.'?', 'option_a' => 'Right',
            'option_b' => 'Wrong', 'correct_answer' => 'A', 'points' => 1]);
    }

    return [$student, $quiz->fresh(), $course, $teacher];
}

function raEnroll(User $student, Course $course, string $status = 'active'): void
{
    Enrollment::create(['student_id' => $student->id, 'course_id' => $course->id, 'status' => $status,
        'enrolled_at' => now(), 'progress_percentage' => 0]);
}

function raSubmit($test, User $student, Quiz $quiz, int $correct)
{
    $token = $test->actingAs($student)->get(route('student.quiz.take', $quiz))->viewData('attemptToken');
    $answers = $quiz->questions()->orderBy('id')->get()->values()
        ->mapWithKeys(fn ($question, $index) => ['question_'.$question->id => $index < $correct ? 'A' : 'B'])
        ->all();

    return $test->actingAs($student)->post(route('student.quiz.submit', $quiz), $answers + ($token ? ['attempt_token' => $token] : []));
}

/** A finished attempt with the given percentage, through the real finalize(). */
function raAttempt(Quiz $quiz, User $student, float $percentage): QuizResult
{
    return QuizAttempts::finalize($quiz, $student->id, [
        'score' => (int) round($percentage / 50), 'total_items' => 2, 'percentage' => $percentage,
        'remarks' => $percentage >= (float) $quiz->passing_score ? 'passed' : 'failed',
    ], str()->random(40), QuizResult::COMPLETION_SUBMITTED)[1];
}

function raResetOne($test, User $actor, Quiz $quiz, User $student, ?string $reason = null)
{
    return $test->actingAs($actor)->from(route('teacher.quiz-results.index'))
        ->post(route('quiz-attempt-resets.student', [$quiz, $student]), ['reason' => $reason]);
}

test('a student reset keeps every result, marks it Reset and gives back the full attempt limit', function () {
    [$student, $quiz, $course, $teacher] = raSetup();
    raSubmit($this, $student, $quiz, 0);
    raSubmit($this, $student, $quiz, 1);
    raSubmit($this, $student, $quiz, 2)->assertSessionHas('error'); // limit reached
    expect(QuizResult::where('student_id', $student->id)->count())->toBe(2);

    raResetOne($this, $teacher, $quiz, $student, 'Server outage during the quiz')
        ->assertRedirect(route('teacher.quiz-results.index'))
        ->assertSessionHas('success', fn ($m) => str_contains($m, 'Reset 2 attempts of '.$student->name));

    // Nothing deleted; both rows marked with who / when / why.
    $results = QuizResult::where('student_id', $student->id)->orderBy('id')->get();
    $reset = QuizAttemptReset::sole();
    expect($results)->toHaveCount(2)
        ->and($results->pluck('reset_id')->unique()->all())->toBe([$reset->id])
        ->and($reset->reset_by)->toBe($teacher->id)
        ->and($reset->reason)->toBe('Server outage during the quiz')
        ->and($reset->scope)->toBe('student')
        ->and(QuizGrading::for($quiz, $student->id))->toBeNull()
        ->and(QuizGrading::attemptsUsed($quiz, $student->id))->toBe(0);

    // Fresh start: attempt 1 of 2 again, and two attempts are allowed.
    $this->actingAs($student)->get(route('student.quiz.take', $quiz))->assertOk()->assertSee('Attempt 1 of 2');
    raSubmit($this, $student, $quiz, 2)->assertSessionHas('success');
    raSubmit($this, $student, $quiz, 0)->assertSessionHas('success');
    raSubmit($this, $student, $quiz, 2)->assertSessionHas('error');

    expect(QuizResult::where('student_id', $student->id)->count())->toBe(4)
        ->and(QuizResult::where('student_id', $student->id)->whereNull('reset_id')->pluck('attempt_number')->sort()->values()->all())->toBe([1, 2])
        ->and(QuizGrading::for($quiz, $student->id)->percentage)->toBe(100.0);
});

test('reset attempts never count toward the grade, for every grading method', function (string $method, float $expected) {
    [$student, $quiz, $course, $teacher] = raSetup(['grading_method' => $method, 'max_attempts' => null]);

    raAttempt($quiz, $student, 0);
    raAttempt($quiz, $student, 100);   // latest / highest pass, then reset
    QuizAttemptResets::resetStudent($quiz, $student, $teacher, null);

    raAttempt($quiz, $student, 50);
    $grade = QuizGrading::for($quiz->fresh(), $student->id);

    expect($grade->percentage)->toBe($expected)
        ->and($grade->passed())->toBeFalse()
        ->and($grade->attemptsUsed)->toBe(1)
        ->and(QuizGrading::forQuizzes([$quiz->fresh()], $student->id)->get($quiz->id)->percentage)->toBe($expected);
})->with([
    'highest' => ['highest', 50.0],
    'average' => ['average', 50.0],
    'lowest' => ['lowest', 50.0],
    'legacy latest' => ['latest', 50.0],
]);

test('reset for all resets only students who have not passed, with the count in the modal', function () {
    [$passed, $quiz, $course, $teacher] = raSetup();
    [$failedTwice, $failedOnce, $noAttempt] = [pathwiseUser('student'), pathwiseUser('student'), pathwiseUser('student')];
    foreach ([$failedTwice, $failedOnce, $noAttempt] as $student) {
        raEnroll($student, $course);
    }

    raAttempt($quiz, $passed, 100);
    raAttempt($quiz, $failedTwice, 0);
    raAttempt($quiz, $failedTwice, 50);
    raAttempt($quiz, $failedOnce, 0);

    $this->actingAs($teacher)->get(route('teacher.quiz-results.index'))->assertOk()
        ->assertSee('data-reset-all-for="'.$quiz->id.'"', false)
        ->assertSee('2 students who have not passed can be reset.')
        ->assertSee('This will reset attempts for 2 students', false);

    $this->actingAs($teacher)->from(route('teacher.quiz-results.index'))
        ->post(route('quiz-attempt-resets.all', $quiz), ['reason' => 'Wrong answer key'])
        ->assertSessionHas('success', fn ($m) => str_contains($m, 'Reset attempts for 2 students') && str_contains($m, '(3 attempts)'));

    expect(QuizResult::where('student_id', $passed->id)->whereNull('reset_id')->count())->toBe(1)
        ->and(QuizResult::where('student_id', $failedTwice->id)->whereNotNull('reset_id')->count())->toBe(2)
        ->and(QuizResult::where('student_id', $failedOnce->id)->whereNotNull('reset_id')->count())->toBe(1)
        ->and(QuizResult::count())->toBe(4);

    $log = AuditLog::where('action', AuditLog::QUIZ_ATTEMPTS_RESET)->sole();
    expect($log->target_user_id)->toBeNull()
        ->and($log->actor_id)->toBe($teacher->id)
        ->and($log->quiz_id)->toBe($quiz->id)
        ->and([$log->old_value, $log->new_value])->toBe(['3', '2'])
        ->and($log->reason)->toBe('Wrong answer key');

    // Again: everyone left has passed, nothing changes and nothing is logged.
    $this->actingAs($teacher)->from(route('teacher.quiz-results.index'))
        ->post(route('quiz-attempt-resets.all', $quiz))->assertSessionHas('error');
    expect(AuditLog::where('action', AuditLog::QUIZ_ATTEMPTS_RESET)->count())->toBe(1)
        ->and(QuizAttemptReset::count())->toBe(1);
});

test('an open timed attempt is finalized with its saved answers, then reset', function () {
    [$student, $quiz, $course, $teacher] = raSetup(['time_limit_minutes' => 10]);
    raAttempt($quiz, $student, 0);

    $this->actingAs($student)->get(route('student.quiz.take', $quiz))->assertOk();
    $open = QuizAttempt::where('student_id', $student->id)->where('status', QuizAttempt::IN_PROGRESS)->sole();
    $first = $quiz->questions()->orderBy('id')->first();
    QuizAttempts::autosave($quiz, $student->id, $open->attempt_token, [$first->id => 'A']);

    [$status, $count] = QuizAttemptResets::resetStudent($quiz, $student, $teacher, null);

    $finalized = QuizResult::where('attempt_token', $open->attempt_token)->sole();
    expect($status)->toBe(QuizAttemptResets::RESET)
        ->and($count)->toBe(2)
        ->and($open->fresh()->status)->not->toBe(QuizAttempt::IN_PROGRESS)
        ->and($open->fresh()->quiz_result_id)->toBe($finalized->id)
        ->and($finalized->completion_type)->toBe(QuizResult::COMPLETION_RESET_FINALIZED)
        ->and((float) $finalized->percentage)->toBe(50.0)
        ->and($finalized->reset_id)->not->toBeNull()
        ->and(QuizGrading::attemptsUsed($quiz, $student->id))->toBe(0);

    // The student can start a new timed attempt right away.
    $this->actingAs($student)->get(route('student.quiz.take', $quiz))->assertOk()->assertSee('Attempt 1 of 2');
});

test('a reset clears extra-attempt grants; grants given after the reset count again', function () {
    [$student, $quiz, $course, $teacher] = raSetup(['max_attempts' => 1]);
    raAttempt($quiz, $student, 0);
    expect(QuizAttemptGrants::grant($quiz, $student, $teacher, 'one more'))->toBe(QuizAttemptGrants::GRANTED)
        ->and(QuizAttemptGrants::limitFor($quiz, $student->id))->toBe(2);
    raAttempt($quiz, $student, 0);

    QuizAttemptResets::resetStudent($quiz, $student, $teacher, null);

    // Back to the quiz's own limit; the grant row is kept, marked reset.
    expect(QuizAttemptGrants::limitFor($quiz, $student->id))->toBe(1)
        ->and(QuizAttemptGrant::sole()->reset_id)->not->toBeNull();

    raAttempt($quiz, $student, 0);
    expect(QuizAttempts::finalize($quiz, $student->id, QuizAttempts::zero($quiz), str()->random(40), QuizResult::COMPLETION_SUBMITTED)[0])->toBe('limit_reached')
        ->and(QuizAttemptGrants::grant($quiz, $student, $teacher, null))->toBe(QuizAttemptGrants::GRANTED)
        ->and(QuizAttemptGrants::limitFor($quiz, $student->id))->toBe(2);
});

test('issued certificates and completed courses do not change', function () {
    [$student, $quiz, $course, $teacher] = raSetup(['max_attempts' => 1]);
    raAttempt($quiz, $student, 100);
    Enrollment::where('student_id', $student->id)->update(['status' => 'completed', 'completed_at' => now()->subDay(), 'progress_percentage' => 100]);
    $certificate = Certificate::create(['student_id' => $student->id, 'course_id' => $course->id,
        'certificate_number' => 'PATH-2026-77777', 'issued_date' => now()->subDay()->toDateString(), 'status' => 'issued']);

    raResetOne($this, $teacher, $quiz, $student)->assertSessionHas('success');
    raSubmit($this, $student, $quiz, 0)->assertSessionHas('success'); // retake, failed

    $enrollment = Enrollment::where('student_id', $student->id)->sole();
    expect($enrollment->status)->toBe('completed')
        ->and($certificate->fresh()->status)->toBe('issued')
        ->and(Certificate::count())->toBe(1);
});

test('only the course teacher, or an Admin / Super Admin managing the course, can reset', function () {
    $department = Department::create(['name' => 'Computing']);
    [$student, $quiz, $course, $teacher] = raSetup();
    $teacher->update(['department_id' => $department->id]);
    raAttempt($quiz, $student, 0);

    raResetOne($this, pathwiseApprovedTeacher(), $quiz, $student)->assertForbidden();
    raResetOne($this, pathwiseUser('admin', ['department_id' => Department::create(['name' => 'Health'])->id]), $quiz, $student)->assertForbidden();
    raResetOne($this, $student, $quiz, $student)->assertForbidden();
    $this->actingAs(pathwiseApprovedTeacher())->post(route('quiz-attempt-resets.all', $quiz))->assertForbidden();
    raResetOne($this, $teacher, $quiz, pathwiseUser('student'))->assertNotFound(); // not enrolled
    expect(QuizAttemptReset::count())->toBe(0);

    $admin = pathwiseUser('admin', ['department_id' => $department->id]);
    raResetOne($this, $admin, $quiz, $student)->assertSessionHas('success');
    raAttempt($quiz, $student, 0);
    $super = pathwiseUser('super_admin');
    raResetOne($this, $super, $quiz, $student)->assertSessionHas('success');

    expect(AuditLog::where('action', AuditLog::QUIZ_ATTEMPTS_RESET)->pluck('actor_id')->all())
        ->toBe([$admin->id, $super->id]);

    // Nothing left to reset.
    raResetOne($this, $teacher, $quiz, $student)->assertSessionHas('error');
});

test('the Quiz Results page marks reset attempts and offers one reset button per student and quiz', function () {
    [$student, $quiz, $course, $teacher] = raSetup(['max_attempts' => null]);
    raAttempt($quiz, $student, 0);
    raAttempt($quiz, $student, 0);
    raResetOne($this, $teacher, $quiz, $student, 'Retake after review');
    raAttempt($quiz, $student, 50);
    raAttempt($quiz, $student, 0);

    $html = $this->actingAs($teacher)->get(route('teacher.quiz-results.index'))->assertOk()->getContent();

    expect(substr_count($html, 'data-test="attempt-reset"'))->toBe(2)
        ->and(substr_count($html, 'data-test="reset-student-attempts"'))->toBe(1)
        ->and($html)->toContain('by '.$teacher->name)
        ->toContain('Retake after review')
        ->toContain(route('quiz-attempt-resets.student', [$quiz, $student]));

    // Admin page too.
    $super = pathwiseUser('super_admin');
    $this->actingAs($super)->get(route('quiz-results.index'))->assertOk()
        ->assertSee('data-test="reset-student-attempts"', false);
});

test('the Audit Log shows who reset which quiz, for whom, how many attempts and why', function () {
    [$student, $quiz, $course, $teacher] = raSetup();
    raAttempt($quiz, $student, 0);
    raAttempt($quiz, $student, 0);
    raResetOne($this, $teacher, $quiz, $student, 'Power outage');

    $log = AuditLog::where('action', AuditLog::QUIZ_ATTEMPTS_RESET)->sole();
    expect($log->target_user_id)->toBe($student->id)
        ->and($log->actor_id)->toBe($teacher->id)
        ->and($log->quiz_id)->toBe($quiz->id)
        ->and([$log->old_value, $log->new_value])->toBe(['2', '1'])
        ->and($log->created_at)->not->toBeNull();

    $this->actingAs(pathwiseUser('super_admin'))->get(route('super-admin.audit-log.index'))->assertOk()
        ->assertSee('Quiz attempts reset')
        ->assertSee('Student: '.$student->name)
        ->assertSee('2 attempts reset')
        ->assertSee('Power outage');
});

test('the student dashboard marks reset attempts as Reset', function () {
    [$student, $quiz, $course, $teacher] = raSetup(['max_attempts' => null]);
    raAttempt($quiz, $student, 0);
    QuizAttemptResets::resetStudent($quiz, $student, $teacher, null);
    raAttempt($quiz, $student, 100);

    $html = $this->actingAs($student)->get(route('student.dashboard'))->assertOk()->getContent();

    expect(substr_count($html, 'data-test="attempt-reset"'))->toBe(1);
});
