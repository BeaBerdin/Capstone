<?php

use App\Models\AuditLog;
use App\Models\Course;
use App\Models\Department;
use App\Models\Enrollment;
use App\Models\Quiz;
use App\Models\QuizAttempt;
use App\Models\QuizAttemptGrant;
use App\Models\QuizQuestion;
use App\Models\QuizResult;
use App\Models\User;
use App\Support\QuizAttemptGrants;
use App\Support\QuizGrading;
use Illuminate\Support\Facades\Notification;

/*
| "Grant 1 extra attempt": a teacher unblocks one student who used every
| attempt on a quiz. Only that student's limit changes (+1 per grant); the
| quiz settings and other students do not. Average/Lowest quizzes stay
| closed after a pass. Every grant is in the Audit Log.
*/

beforeEach(function () {
    $this->withoutVite();
    Notification::fake();
});

/** @return array{0: User, 1: Quiz, 2: Course, 3: User} */
function xaSetup(array $quizAttributes = []): array
{
    $teacher = pathwiseApprovedTeacher();
    $student = pathwiseUser('student');
    $course = pathwiseCourse($teacher, ['status' => 'published']);
    Enrollment::create(['student_id' => $student->id, 'course_id' => $course->id, 'status' => 'active',
        'enrolled_at' => now(), 'progress_percentage' => 0]);

    $quiz = Quiz::create(array_merge([
        'course_id' => $course->id, 'title' => 'Final Check', 'passing_score' => 75,
        'questions_per_page' => 5, 'max_attempts' => 1, 'grading_method' => 'highest', 'is_published' => true,
    ], $quizAttributes));

    foreach ([1, 2] as $number) {
        QuizQuestion::create(['quiz_id' => $quiz->id, 'question' => 'Q'.$number.'?', 'option_a' => 'Right',
            'option_b' => 'Wrong', 'correct_answer' => 'A', 'points' => 1]);
    }

    return [$student, $quiz->fresh(), $course, $teacher];
}

function xaAnswers(Quiz $quiz, int $correct): array
{
    return $quiz->questions()->orderBy('id')->get()->values()
        ->mapWithKeys(fn ($question, $index) => ['question_'.$question->id => $index < $correct ? 'A' : 'B'])
        ->all();
}

function xaSubmit($test, User $student, Quiz $quiz, int $correct)
{
    $token = $test->actingAs($student)->get(route('student.quiz.take', $quiz))->viewData('attemptToken');

    return $test->actingAs($student)->post(route('student.quiz.submit', $quiz),
        xaAnswers($quiz, $correct) + ($token ? ['attempt_token' => $token] : []));
}

function xaGrant($test, User $actor, $course, User $student, Quiz $quiz, ?string $reason = null)
{
    return $test->actingAs($actor)
        ->from(route('teacher.student.progress', [$course, $student]))
        ->post(route('quiz-attempt-grants.store', [$course, $student, $quiz]), ['reason' => $reason]);
}

test('the progress page shows the grant button only when the student has no attempts left', function () {
    [$student, $quiz, $course, $teacher] = xaSetup(['max_attempts' => 2]);
    $page = fn () => $this->actingAs($teacher)->get(route('teacher.student.progress', [$course, $student]))->assertOk();

    xaSubmit($this, $student, $quiz, 0);
    $page()->assertSee('1 of 2')->assertSee('1 attempt left')->assertDontSee('data-test="grant-extra-attempt"', false);

    xaSubmit($this, $student, $quiz, 0);
    $page()->assertSee('2 of 2')
        ->assertSee('data-test="grant-extra-attempt"', false)
        ->assertSee('Grant 1 extra attempt')
        ->assertSee('window.pwDialog.prompt', false);
});

test('a grant gives this one student one more attempt; quiz settings and other students are unchanged', function () {
    [$student, $quiz, $course, $teacher] = xaSetup();
    $other = pathwiseUser('student');
    Enrollment::create(['student_id' => $other->id, 'course_id' => $course->id, 'status' => 'active', 'enrolled_at' => now(), 'progress_percentage' => 0]);

    xaSubmit($this, $student, $quiz, 0);
    xaSubmit($this, $other, $quiz, 0);
    xaSubmit($this, $student, $quiz, 2)->assertSessionHas('error');
    expect(QuizResult::where('student_id', $student->id)->count())->toBe(1);

    xaGrant($this, $teacher, $course, $student, $quiz, 'Power outage during the quiz')
        ->assertRedirect(route('teacher.student.progress', [$course, $student]))
        ->assertSessionHas('success', 'Granted 1 extra attempt on "Final Check" to '.$student->name.'. Attempts used: 1 of 2.');

    $this->actingAs($student)->get(route('student.quiz.take', $quiz))->assertOk()->assertSee('Attempt 2 of 2');
    xaSubmit($this, $student, $quiz, 2)->assertSessionHas('success');

    $fresh = $quiz->fresh();
    expect(QuizResult::where('student_id', $student->id)->count())->toBe(2)
        ->and(QuizGrading::passed($fresh, $student->id))->toBeTrue()
        ->and((int) $fresh->max_attempts)->toBe(1)
        ->and($fresh->grading_method)->toBe('highest')
        ->and(QuizGrading::for($fresh, $other->id)->hasAttemptsLeft())->toBeFalse();

    // The other student is still blocked.
    xaSubmit($this, $other, $quiz, 2)->assertSessionHas('error');
    expect(QuizResult::where('student_id', $other->id)->count())->toBe(1);

    // The extra attempt is used up again: no third attempt.
    xaSubmit($this, $student, $quiz, 2);
    expect(QuizResult::where('student_id', $student->id)->count())->toBe(2);
});

test('each grant is recorded in the Audit Log with who, student, quiz, reason and limits', function () {
    [$student, $quiz, $course, $teacher] = xaSetup();
    xaSubmit($this, $student, $quiz, 0);
    xaGrant($this, $teacher, $course, $student, $quiz, 'Power outage');
    xaSubmit($this, $student, $quiz, 0);
    xaGrant($this, $teacher, $course, $student, $quiz);

    $entries = AuditLog::where('action', AuditLog::QUIZ_EXTRA_ATTEMPT_GRANTED)->orderBy('id')->get();

    expect($entries)->toHaveCount(2)
        ->and($entries[0]->actor_id)->toBe($teacher->id)
        ->and($entries[0]->target_user_id)->toBe($student->id)
        ->and($entries[0]->quiz_id)->toBe($quiz->id)
        ->and($entries[0]->reason)->toBe('Power outage')
        ->and([$entries[0]->old_value, $entries[0]->new_value])->toBe(['1', '2'])
        ->and([$entries[1]->old_value, $entries[1]->new_value])->toBe(['2', '3'])
        ->and($entries[1]->reason)->toBeNull()
        ->and($entries[0]->created_at)->not->toBeNull()
        ->and(QuizAttemptGrant::where('student_id', $student->id)->count())->toBe(2);

    $super = pathwiseUser('super_admin');
    $this->actingAs($super)->get(route('super-admin.audit-log.index'))->assertOk()
        ->assertSee('Extra quiz attempt granted')->assertSee('Power outage');
});

test('no grant while attempts are left, for unlimited quizzes, or after a pass on Average/Lowest', function () {
    [$student, $quiz, $course, $teacher] = xaSetup(['max_attempts' => 2]);
    xaSubmit($this, $student, $quiz, 0);
    xaGrant($this, $teacher, $course, $student, $quiz)->assertSessionHas('error', $student->name.' still has attempts left on "Final Check", so no extra attempt was granted.');

    [$student2, $unlimited, $course2, $teacher2] = xaSetup(['max_attempts' => null]);
    xaSubmit($this, $student2, $unlimited, 0);
    xaGrant($this, $teacher2, $course2, $student2, $unlimited)->assertSessionHas('error', '"Final Check" has no attempt limit, so no extra attempt is needed.');

    foreach (['average', 'lowest'] as $method) {
        [$s, $q, $c, $t] = xaSetup(['grading_method' => $method]);
        xaSubmit($this, $s, $q, 2);
        $this->actingAs($t)->get(route('teacher.student.progress', [$c, $s]))->assertOk()
            ->assertDontSee('data-test="grant-extra-attempt"', false)
            ->assertSee('Passed; retakes closed');
        xaGrant($this, $t, $c, $s, $q)->assertSessionHas('error');
        expect(QuizAttemptGrant::where('quiz_id', $q->id)->count())->toBe(0);
    }

    // Highest: a passed student who used every attempt may still get one.
    [$s, $q, $c, $t] = xaSetup(['grading_method' => 'highest']);
    xaSubmit($this, $s, $q, 2);
    xaGrant($this, $t, $c, $s, $q)->assertSessionHas('success');

    expect(QuizAttemptGrant::count())->toBe(1)
        ->and(AuditLog::where('action', AuditLog::QUIZ_EXTRA_ATTEMPT_GRANTED)->count())->toBe(1);
});

test('only the course teacher, or an Admin / Super Admin managing the course, can grant; only to enrolled students', function () {
    $department = Department::create(['name' => 'Computing']);
    [$student, $quiz, $course, $teacher] = xaSetup();
    $teacher->update(['department_id' => $department->id]);
    xaSubmit($this, $student, $quiz, 0);

    // Another teacher, an Admin of another department, and the student: refused.
    xaGrant($this, pathwiseApprovedTeacher(), $course, $student, $quiz)->assertForbidden();
    xaGrant($this, pathwiseUser('admin', ['department_id' => Department::create(['name' => 'Health'])->id]), $course, $student, $quiz)->assertForbidden();
    xaGrant($this, $student, $course, $student, $quiz)->assertForbidden();

    // A student not enrolled in the course, or a quiz of another course: not found.
    $outsider = pathwiseUser('student');
    xaGrant($this, $teacher, $course, $outsider, $quiz)->assertNotFound();
    [, $foreignQuiz] = xaSetup();
    xaGrant($this, $teacher, $course, $student, $foreignQuiz)->assertNotFound();
    expect(QuizAttemptGrant::count())->toBe(0);

    // The department Admin can.
    $admin = pathwiseUser('admin', ['department_id' => $department->id]);
    xaGrant($this, $admin, $course, $student, $quiz)->assertSessionHas('success');
    expect(AuditLog::where('action', AuditLog::QUIZ_EXTRA_ATTEMPT_GRANTED)->value('actor_id'))->toBe($admin->id);

    // The Super Admin can (after the extra attempt is used).
    xaSubmit($this, $student, $quiz, 0);
    xaGrant($this, pathwiseUser('super_admin'), $course, $student, $quiz)->assertSessionHas('success');
    expect(QuizAttemptGrants::limitFor($quiz->fresh(), $student->id))->toBe(3);
});

test('timed quizzes: the extra attempt reserves a new slot and the timer runs as usual', function () {
    [$student, $quiz, $course, $teacher] = xaSetup(['time_limit_minutes' => 10, 'timeout_behavior' => 'auto_submit']);

    // First attempt times out with no answers saved.
    $this->actingAs($student)->get(route('student.quiz.take', $quiz))->assertOk();
    $this->travel(11)->minutes();
    $this->actingAs($student)->get(route('student.quiz.take', $quiz))->assertOk()->assertSee('You have used all 1 attempt');
    expect(QuizResult::where('student_id', $student->id)->value('completion_type'))->toBe(QuizResult::COMPLETION_TIMEOUT_AUTO_SUBMIT)
        ->and(QuizAttempt::where('student_id', $student->id)->where('status', QuizAttempt::IN_PROGRESS)->exists())->toBeFalse();

    xaGrant($this, $teacher, $course, $student, $quiz)->assertSessionHas('success');

    // Opening starts a new timed attempt in the new slot; a refresh resumes it.
    $token = $this->actingAs($student)->get(route('student.quiz.take', $quiz))->assertOk()->viewData('attemptToken');
    expect($this->actingAs($student)->get(route('student.quiz.take', $quiz))->viewData('attemptToken'))->toBe($token)
        ->and(QuizAttempt::where('student_id', $student->id)->count())->toBe(2);

    // While that attempt is open the student still has a slot: no second grant.
    xaGrant($this, $teacher, $course, $student, $quiz)->assertSessionHas('error');

    $this->actingAs($student)->post(route('student.quiz.submit', $quiz), xaAnswers($quiz, 2) + ['attempt_token' => $token])
        ->assertSessionHas('success');
    expect(QuizResult::where('student_id', $student->id)->count())->toBe(2)
        ->and(QuizGrading::passed($quiz->fresh(), $student->id))->toBeTrue();
});

test('the grant modal accepts an empty reason', function () {
    $js = file_get_contents(resource_path('js/dialogs.js'));

    expect($js)->toContain('options.optional && value.length === 0');
});
