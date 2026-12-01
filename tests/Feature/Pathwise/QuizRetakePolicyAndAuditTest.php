<?php

use App\Models\AuditLog;
use App\Models\Department;
use App\Models\Enrollment;
use App\Models\Lesson;
use App\Models\LessonProgress;
use App\Models\Quiz;
use App\Models\QuizAttempt;
use App\Models\QuizQuestion;
use App\Models\QuizResult;
use App\Support\CertificateEligibility;
use App\Support\QuizGrading;
use Illuminate\Support\Carbon;

/*
| Commit after the Quiz Builder settings: (A) retake policy after a pass —
| Highest stays open, Average and Lowest close, legacy "latest" unchanged;
| (B) every settings change on a published quiz is written to the existing
| audit log and shown on the Super Admin Audit Log page.
*/

/** A published course, an enrolled student and a published final quiz (2 questions). */
function rpSetup(array $quizAttributes = []): array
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
        'title' => 'Policy Quiz',
        'passing_score' => 50,
        'questions_per_page' => 5,
        'is_published' => true,
    ], $quizAttributes));

    foreach ([1, 2] as $number) {
        QuizQuestion::create([
            'quiz_id' => $quiz->id,
            'question' => 'Question '.$number.'?',
            'option_a' => 'Right',
            'option_b' => 'Wrong',
            'correct_answer' => 'A',
            'points' => 1,
        ]);
    }

    return [$student, $quiz->fresh(), $course, $teacher];
}

/** Answers with $correct of the 2 questions right (0 = 0%, 1 = 50%, 2 = 100%). */
function rpAnswers(Quiz $quiz, int $correct): array
{
    return $quiz->questions()->orderBy('id')->get()->values()
        ->mapWithKeys(fn ($question, $index) => ['question_'.$question->id => $index < $correct ? 'A' : 'B'])
        ->all();
}

function rpSubmit($test, $student, Quiz $quiz, int $correct, ?string $token = null)
{
    return $test->actingAs($student)->post(
        route('student.quiz.submit', $quiz),
        rpAnswers($quiz, $correct) + ($token ? ['attempt_token' => $token] : [])
    );
}

function rpAdminPayload(Quiz $quiz, array $overrides = []): array
{
    return array_replace([
        'course_id' => $quiz->course_id,
        'lesson_id' => $quiz->lesson_id,
        'title' => $quiz->title,
        'description' => $quiz->description,
        'passing_score' => $quiz->passing_score,
        'time_limit_minutes' => $quiz->time_limit_minutes,
        'is_published' => $quiz->is_published ? 1 : 0,
        'questions_per_page' => (string) $quiz->questions_per_page,
        'max_attempts' => (string) $quiz->max_attempts,
        'grading_method' => $quiz->usesLegacyGrading() ? 'highest' : $quiz->grading_method,
    ], $overrides);
}

/** A department Administrator who manages the course's teacher's department. */
function rpDepartmentAdmin($teacher)
{
    $department = Department::create(['name' => 'Computing '.$teacher->id]);
    $teacher->update(['department_id' => $department->id]);

    return pathwiseUser('admin', ['department_id' => $department->id]);
}

function rpQuizEntries(Quiz $quiz)
{
    return AuditLog::where('quiz_id', $quiz->id)->orderBy('id')->get();
}

/*
|--------------------------------------------------------------------------
| A. Retake policy after a pass
|--------------------------------------------------------------------------
*/

test('highest: passing does not block another attempt', function () {
    [$student, $quiz] = rpSetup(['grading_method' => 'highest']);

    rpSubmit($this, $student, $quiz, 2);

    $this->actingAs($student)->get(route('student.quiz.take', $quiz))->assertOk()
        ->assertSee('id="quizForm"', false)
        ->assertDontSee('data-test="quiz-retake-closed"', false);

    rpSubmit($this, $student, $quiz, 0)->assertSessionHas('success');

    expect(QuizResult::where('quiz_id', $quiz->id)->count())->toBe(2)
        ->and(QuizGrading::for($quiz, $student->id)->percentage)->toBe(100.0);
});

test('average and lowest: passing closes the quiz to further attempts', function (string $method) {
    [$student, $quiz] = rpSetup(['grading_method' => $method, 'time_limit_minutes' => 10]);

    $token = $this->actingAs($student)->get(route('student.quiz.take', $quiz))->viewData('attemptToken');
    rpSubmit($this, $student, $quiz, 2, $token)->assertSessionHas('success');

    // Cannot start: no form, no timer, no token, a clear explanation.
    $response = $this->actingAs($student)->get(route('student.quiz.take', $quiz))->assertOk()
        ->assertSee('data-test="quiz-retake-closed"', false)
        ->assertSee('You passed this quiz')
        ->assertSee('graded by your '.$method.' score')
        ->assertDontSee('id="quizForm"', false)
        ->assertDontSee('Time remaining');
    expect($response->viewData('attemptToken'))->toBeNull()
        ->and(QuizAttempt::where('quiz_id', $quiz->id)->count())->toBe(1);

    // Cannot submit through a direct request either. A timed quiz needs a
    // started attempt and none can start; on the untimed path the policy
    // is checked where the attempt is recorded.
    rpSubmit($this, $student, $quiz, 0, str_repeat('f', 40))->assertSessionHas('error');
    $quiz->update(['time_limit_minutes' => null]);
    rpSubmit($this, $student, $quiz, 0)
        ->assertRedirect(route('student.quiz.take', $quiz))
        ->assertSessionHas('error', fn ($message) => str_contains($message, 'retakes are closed and this submission was not recorded'));

    expect(QuizResult::where('quiz_id', $quiz->id)->count())->toBe(1)
        ->and(QuizGrading::passed($quiz, $student->id))->toBeTrue();
})->with(['average', 'lowest']);

test('average and lowest: a failed grade does not close the quiz', function (string $method) {
    [$student, $quiz] = rpSetup(['grading_method' => $method]);

    rpSubmit($this, $student, $quiz, 0);

    $this->actingAs($student)->get(route('student.quiz.take', $quiz))->assertOk()
        ->assertSee('id="quizForm"', false)
        ->assertDontSee('data-test="quiz-retake-closed"', false);

    rpSubmit($this, $student, $quiz, 2)->assertSessionHas('success');

    expect(QuizResult::where('quiz_id', $quiz->id)->count())->toBe(2);
})->with(['average', 'lowest']);

test('average: the quiz closes as soon as the average reaches a pass, not at the first passing attempt', function () {
    [$student, $quiz] = rpSetup(['grading_method' => 'average', 'passing_score' => 60]);

    // 0% then 100% = 50% average: still failed, so still open.
    rpSubmit($this, $student, $quiz, 0);
    rpSubmit($this, $student, $quiz, 2);
    expect(QuizGrading::for($quiz, $student->id)->passed())->toBeFalse();
    $this->actingAs($student)->get(route('student.quiz.take', $quiz))->assertSee('id="quizForm"', false);

    // + 100% = 66.67% average: passed, so closed.
    rpSubmit($this, $student, $quiz, 2);
    expect(QuizGrading::for($quiz, $student->id)->percentage)->toBe(66.67);

    rpSubmit($this, $student, $quiz, 0)->assertSessionHas('error');
    expect(QuizResult::where('quiz_id', $quiz->id)->count())->toBe(3);
});

test('lowest: one failed attempt keeps the grade failed, so the quiz stays open', function () {
    [$student, $quiz] = rpSetup(['grading_method' => 'lowest']);

    rpSubmit($this, $student, $quiz, 0);
    rpSubmit($this, $student, $quiz, 2);

    expect(QuizGrading::passed($quiz, $student->id))->toBeFalse();
    $this->actingAs($student)->get(route('student.quiz.take', $quiz))->assertSee('id="quizForm"', false);
});

test('legacy latest: retaking after a pass works exactly as before', function () {
    [$student, $quiz] = rpSetup();
    expect($quiz->usesLegacyGrading())->toBeTrue();

    rpSubmit($this, $student, $quiz, 2);

    $this->actingAs($student)->get(route('student.quiz.take', $quiz))->assertOk()
        ->assertSee('id="quizForm"', false)
        ->assertDontSee('data-test="quiz-retake-closed"', false);

    rpSubmit($this, $student, $quiz, 0)->assertSessionHas('success', 'Quiz submitted. Your score is 0%.');

    expect(QuizResult::where('quiz_id', $quiz->id)->count())->toBe(2)
        ->and(QuizGrading::passed($quiz, $student->id))->toBeFalse();
});

test('tabs opened before the pass cannot record another attempt, and a resend counts once', function (string $method) {
    [$student, $quiz] = rpSetup(['grading_method' => $method]);

    $firstTab = $this->actingAs($student)->get(route('student.quiz.take', $quiz))->viewData('attemptToken');
    $secondTab = $this->actingAs($student)->get(route('student.quiz.take', $quiz))->viewData('attemptToken');

    rpSubmit($this, $student, $quiz, 2, $firstTab)->assertSessionHas('success');

    // Resending the passing attempt is reported as already submitted.
    rpSubmit($this, $student, $quiz, 2, $firstTab)->assertSessionHas('success', 'This quiz attempt was already submitted.');

    // The other tab is refused.
    rpSubmit($this, $student, $quiz, 0, $secondTab)->assertSessionHas('error');

    expect(QuizResult::where('quiz_id', $quiz->id)->count())->toBe(1);
})->with(['average', 'lowest']);

test('the attempt limit still applies under every grading method', function (string $method) {
    [$student, $quiz] = rpSetup(['grading_method' => $method, 'max_attempts' => 2]);

    rpSubmit($this, $student, $quiz, 0);
    rpSubmit($this, $student, $quiz, 0);
    rpSubmit($this, $student, $quiz, 2)
        ->assertSessionHas('error', 'You have used all 2 attempts for this quiz, so this submission was not recorded.');

    expect(QuizResult::where('quiz_id', $quiz->id)->count())->toBe(2);
    $this->actingAs($student)->get(route('student.quiz.take', $quiz))->assertSee('data-test="quiz-no-attempts"', false);
})->with(['highest', 'average', 'lowest']);

test('highest: retakes after a pass stop at the attempt limit', function () {
    [$student, $quiz] = rpSetup(['grading_method' => 'highest', 'max_attempts' => 2]);

    rpSubmit($this, $student, $quiz, 2);
    rpSubmit($this, $student, $quiz, 0)->assertSessionHas('success');
    rpSubmit($this, $student, $quiz, 2)->assertSessionHas('error');

    expect(QuizResult::where('quiz_id', $quiz->id)->count())->toBe(2);
});

test('the closed quiz keeps the attempt history, progress and certificate eligibility', function () {
    [$student, $quiz, $course] = rpSetup(['grading_method' => 'lowest']);
    $lesson = Lesson::create(['course_id' => $course->id, 'title' => 'Intro', 'content' => 'x', 'lesson_type' => 'text',
        'lesson_order' => 1, 'is_preview' => false, 'is_published' => true]);
    LessonProgress::create(['student_id' => $student->id, 'lesson_id' => $lesson->id, 'status' => 'completed', 'completed_at' => now()]);

    rpSubmit($this, $student, $quiz, 2);
    rpSubmit($this, $student, $quiz, 0);

    expect(QuizResult::where('quiz_id', $quiz->id)->pluck('percentage')->map(fn ($p) => (float) $p)->all())->toBe([100.0])
        ->and(QuizGrading::passed($quiz, $student->id))->toBeTrue()
        ->and(CertificateEligibility::lessonsAndQuizComplete($course, $student->id))->toBeTrue()
        ->and(Enrollment::where('student_id', $student->id)->value('status'))->toBe('completed');

    $this->actingAs($student)->get(route('student.learn.course', $course))->assertOk()
        ->assertSee('Final Quiz Passed');
});

test('a passed average quiz lesson shows as passed and its lesson link opens the closed quiz', function () {
    [$student, , $course] = rpSetup();
    $lesson = Lesson::create(['course_id' => $course->id, 'title' => 'Checkpoint', 'lesson_type' => 'quiz',
        'lesson_order' => 1, 'is_preview' => false, 'is_published' => true]);
    $lessonQuiz = Quiz::create(['course_id' => $course->id, 'lesson_id' => $lesson->id, 'title' => 'Checkpoint',
        'passing_score' => 50, 'is_published' => true, 'grading_method' => 'average']);
    QuizQuestion::create(['quiz_id' => $lessonQuiz->id, 'question' => 'Q?', 'option_a' => 'a', 'option_b' => 'b',
        'correct_answer' => 'A', 'points' => 1]);

    $this->actingAs($student)->post(route('student.quiz.submit', $lessonQuiz), rpAnswers($lessonQuiz, 1));

    $this->actingAs($student)->get(route('student.learn.course', $course))->assertOk()
        ->assertSee('Quiz Passed');

    // Quiz lessons open the quiz itself, which is now closed to retakes.
    $this->actingAs($student)->get(route('student.lesson.view', $lesson))
        ->assertRedirect(route('student.quiz.take', $lessonQuiz));
    $this->actingAs($student)->get(route('student.quiz.take', $lessonQuiz))->assertOk()
        ->assertSee('data-test="quiz-retake-closed"', false);
});

/*
|--------------------------------------------------------------------------
| B. Published quiz settings audit trail
|--------------------------------------------------------------------------
*/

test('an admin or super admin change to a published quiz setting is audited', function (string $role) {
    [, $quiz, , $teacher] = rpSetup(['grading_method' => 'highest', 'max_attempts' => 3]);
    $actor = $role === 'admin' ? rpDepartmentAdmin($teacher) : pathwiseUser('super_admin');
    Carbon::setTestNow('2026-12-01 09:30:00');

    $this->actingAs($actor)->put(route('quizzes.update', $quiz), rpAdminPayload($quiz, ['grading_method' => 'average']))
        ->assertSessionHasNoErrors();

    $entries = rpQuizEntries($quiz);
    expect($entries)->toHaveCount(1);

    $entry = $entries->first();
    expect($entry->actor_id)->toBe($actor->id)
        ->and($entry->quiz_id)->toBe($quiz->id)
        ->and($entry->action)->toBe(AuditLog::QUIZ_GRADING_METHOD_CHANGED)
        ->and($entry->old_value)->toBe('highest')
        ->and($entry->new_value)->toBe('average')
        ->and($entry->target_user_id)->toBeNull()
        ->and($entry->created_at->toDateTimeString())->toBe('2026-12-01 09:30:00')
        ->and($quiz->fresh()->grading_method)->toBe('average');
})->with(['admin', 'super_admin']);

test('several changed settings each get their own entry, with exact old and new values', function () {
    [, $quiz] = rpSetup(['grading_method' => 'lowest', 'max_attempts' => null, 'questions_per_page' => 5,
        'passing_score' => 50, 'time_limit_minutes' => null]);

    $this->actingAs(pathwiseUser('super_admin'))->put(route('quizzes.update', $quiz), rpAdminPayload($quiz, [
        'grading_method' => 'highest',
        'max_attempts' => '4',
        'questions_per_page' => '1',
        'passing_score' => 75,
        'time_limit_minutes' => 20,
    ]))->assertSessionHasNoErrors();

    expect(rpQuizEntries($quiz)->map(fn ($entry) => [$entry->action, $entry->old_value, $entry->new_value])->all())->toBe([
        [AuditLog::QUIZ_GRADING_METHOD_CHANGED, 'lowest', 'highest'],
        [AuditLog::QUIZ_MAX_ATTEMPTS_CHANGED, 'unlimited', '4'],
        [AuditLog::QUIZ_QUESTIONS_PER_PAGE_CHANGED, '5', '1'],
        [AuditLog::QUIZ_PASSING_SCORE_CHANGED, '50', '75'],
        [AuditLog::QUIZ_TIME_LIMIT_CHANGED, 'none', '20'],
    ]);
});

test('saving a published quiz without changing a setting writes no entry', function () {
    [, $quiz] = rpSetup(['grading_method' => 'average', 'max_attempts' => 2, 'questions_per_page' => 1]);

    $this->actingAs(pathwiseUser('super_admin'))
        ->put(route('quizzes.update', $quiz), rpAdminPayload($quiz, ['title' => 'Only the title changed']))
        ->assertSessionHasNoErrors();

    expect(rpQuizEntries($quiz))->toHaveCount(0)
        ->and($quiz->fresh()->title)->toBe('Only the title changed');
});

test('choosing a grading method for a published legacy quiz is audited from latest', function () {
    [, $quiz] = rpSetup();

    $this->actingAs(pathwiseUser('super_admin'))
        ->put(route('quizzes.update', $quiz), rpAdminPayload($quiz, ['grading_method' => 'highest']))
        ->assertSessionHasNoErrors();

    expect(rpQuizEntries($quiz)->map->only(['action', 'old_value', 'new_value'])->all())->toBe([
        ['action' => AuditLog::QUIZ_GRADING_METHOD_CHANGED, 'old_value' => 'latest', 'new_value' => 'highest'],
    ]);
});

test('a draft quiz change writes no published-settings entry', function () {
    [, $quiz] = rpSetup(['is_published' => false, 'grading_method' => 'highest']);

    $this->actingAs(pathwiseUser('super_admin'))->put(route('quizzes.update', $quiz), rpAdminPayload($quiz, [
        'grading_method' => 'lowest', 'max_attempts' => '2', 'is_published' => 1,
    ]))->assertSessionHasNoErrors();

    // Documented rule: only a quiz that was already published is audited;
    // the save that first publishes it is a draft change.
    expect(rpQuizEntries($quiz))->toHaveCount(0)
        ->and((bool) $quiz->fresh()->is_published)->toBeTrue()
        ->and($quiz->fresh()->grading_method)->toBe('lowest');
});

test('if the audit entry cannot be written, the settings change is rolled back', function () {
    [, $quiz] = rpSetup(['grading_method' => 'highest', 'max_attempts' => 3, 'passing_score' => 50]);
    AuditLog::creating(fn () => throw new RuntimeException('audit storage unavailable'));

    $this->withoutExceptionHandling();

    expect(fn () => $this->actingAs(pathwiseUser('super_admin'))->put(route('quizzes.update', $quiz),
        rpAdminPayload($quiz, ['grading_method' => 'lowest', 'max_attempts' => '1', 'title' => 'Changed'])))
        ->toThrow(RuntimeException::class, 'audit storage unavailable');

    expect($quiz->fresh()->only(['grading_method', 'max_attempts', 'title']))
        ->toBe(['grading_method' => 'highest', 'max_attempts' => 3, 'title' => 'Policy Quiz'])
        ->and(AuditLog::count())->toBe(0);
});

test('teachers and students cannot change a published quiz through the admin form or write entries', function (string $role) {
    [$student, $quiz, , $teacher] = rpSetup(['grading_method' => 'highest']);
    $user = match ($role) {
        'student' => $student,
        'teacher' => $teacher,
    };

    $this->actingAs($user)->put(route('quizzes.update', $quiz), rpAdminPayload($quiz, ['grading_method' => 'lowest']))
        ->assertForbidden();

    expect($quiz->fresh()->grading_method)->toBe('highest')
        ->and(AuditLog::count())->toBe(0);
})->with(['teacher', 'student']);

test('the teacher builder cannot change a quiz in a published course, so it writes nothing', function () {
    [, $quiz, $course, $teacher] = rpSetup(['grading_method' => 'highest']);
    $lesson = Lesson::create(['course_id' => $course->id, 'title' => 'Quiz lesson', 'lesson_type' => 'quiz',
        'lesson_order' => 1, 'is_preview' => false, 'is_published' => true]);
    $quiz->update(['lesson_id' => $lesson->id]);

    $this->actingAs($teacher)->post(route('teacher.quiz.save', $lesson), [
        'revision' => str_repeat('a', 64), 'title' => 'x', 'passing_score' => 50, 'grading_method' => 'lowest',
    ]);

    expect($quiz->fresh()->grading_method)->toBe('highest')
        ->and(AuditLog::count())->toBe(0);
});

test('a teacher changing a published quiz in a draft course is audited too', function () {
    $teacher = pathwiseApprovedTeacher();
    $course = pathwiseCourse($teacher, ['status' => 'draft']);
    $lesson = Lesson::create(['course_id' => $course->id, 'title' => 'Quiz lesson', 'lesson_type' => 'quiz',
        'lesson_order' => 1, 'is_preview' => false, 'is_published' => true]);
    $quiz = Quiz::create(['course_id' => $course->id, 'lesson_id' => $lesson->id, 'title' => 'Published quiz',
        'passing_score' => 60, 'is_published' => true, 'grading_method' => 'highest', 'questions_per_page' => 5]);
    QuizQuestion::create(['quiz_id' => $quiz->id, 'question' => 'Q?', 'option_a' => 'a', 'option_b' => 'b',
        'correct_answer' => 'A', 'points' => 1]);
    $question = $quiz->questions()->first();
    $this->actingAs($teacher);
    $revision = $this->get(route('teacher.quiz.builder', $lesson))->assertOk()->viewData('quizRevision');

    $this->post(route('teacher.quiz.save', $lesson), [
        'revision' => $revision, 'title' => 'Published quiz', 'passing_score' => 60,
        'questions_per_page' => '5', 'max_attempts' => '', 'grading_method' => 'average',
        'questions' => [$question->id => ['question' => 'Q?', 'option_a' => 'a', 'option_b' => 'b',
            'option_c' => null, 'option_d' => null, 'correct_answer' => 'A', 'points' => 1]],
    ])->assertSessionHasNoErrors();

    expect(rpQuizEntries($quiz)->map->only(['actor_id', 'action', 'old_value', 'new_value'])->all())->toBe([
        ['actor_id' => $teacher->id, 'action' => AuditLog::QUIZ_GRADING_METHOD_CHANGED, 'old_value' => 'highest', 'new_value' => 'average'],
    ]);
});

test('no route lets anyone edit or delete audit entries, and only the super admin reads them', function () {
    [, $quiz] = rpSetup(['grading_method' => 'highest']);
    $superAdmin = pathwiseUser('super_admin');
    $this->actingAs($superAdmin)->put(route('quizzes.update', $quiz), rpAdminPayload($quiz, ['max_attempts' => '5']));
    $entry = rpQuizEntries($quiz)->sole();

    $auditRoutes = collect(app('router')->getRoutes()->getRoutes())
        ->filter(fn ($route) => str_contains($route->uri(), 'audit'));
    expect($auditRoutes->flatMap->methods()->unique()->values()->all())->toEqualCanonicalizing(['GET', 'HEAD']);

    foreach (['admin', 'teacher', 'student'] as $role) {
        $page = $this->actingAs(pathwiseUser($role))->get(route('super-admin.audit-log.index'));
        expect($page->status())->toBeIn([302, 403]);
        $page->assertDontSee('Quiz maximum attempts changed');
    }

    expect(fn () => $entry->update(['new_value' => '9']))->toThrow(LogicException::class)
        ->and(fn () => $entry->delete())->toThrow(LogicException::class);
});

test('a settings change does not touch quiz results or attempt history', function () {
    [$student, $quiz] = rpSetup(['grading_method' => 'highest']);
    rpSubmit($this, $student, $quiz, 2);
    rpSubmit($this, $student, $quiz, 0);
    $before = QuizResult::where('quiz_id', $quiz->id)->orderBy('id')->get()->map->only(['id', 'percentage', 'remarks', 'attempt_number'])->all();

    $this->actingAs(pathwiseUser('super_admin'))
        ->put(route('quizzes.update', $quiz), rpAdminPayload($quiz, ['grading_method' => 'lowest', 'max_attempts' => '2']));

    expect(QuizResult::where('quiz_id', $quiz->id)->orderBy('id')->get()->map->only(['id', 'percentage', 'remarks', 'attempt_number'])->all())
        ->toBe($before)
        ->and(QuizGrading::passed($quiz->fresh(), $student->id))->toBeFalse();
});

test('the Super Admin Audit Log page shows who, which quiz, which setting, old to new, and when', function () {
    [, $quiz, $course, $teacher] = rpSetup(['grading_method' => 'latest', 'max_attempts' => null, 'questions_per_page' => null]);
    $admin = rpDepartmentAdmin($teacher);
    Carbon::setTestNow(Carbon::parse('2026-12-01 01:30:00', 'UTC'));

    $this->actingAs($admin)->put(route('quizzes.update', $quiz), rpAdminPayload($quiz, [
        'grading_method' => 'average', 'max_attempts' => '3', 'questions_per_page' => '10',
    ]))->assertSessionHasNoErrors();

    $page = $this->actingAs(pathwiseUser('super_admin'))->get(route('super-admin.audit-log.index'))->assertOk();

    $page->assertSee('Quiz grading method changed')
        ->assertSee('Quiz maximum attempts changed')
        ->assertSee('Quiz questions per page changed')
        ->assertSee($admin->name)
        ->assertSee('Policy Quiz')
        ->assertSee('Quiz #'.$quiz->id)
        ->assertSee($course->title)
        ->assertSeeInOrder(['Latest attempt (legacy)', '→', 'Average'], false)
        ->assertSeeInOrder(['Unlimited', '→', '3'], false)
        ->assertSeeInOrder(['All', '→', '10'], false)
        ->assertSee('Dec 01, 2026 9:30 AM');

    // The page filters work for the new entries.
    $this->get(route('super-admin.audit-log.index', ['action' => AuditLog::QUIZ_MAX_ATTEMPTS_CHANGED]))->assertOk()
        ->assertSee('Quiz maximum attempts changed')
        ->assertDontSee('Quiz grading method changed</span>', false);
    $this->get(route('super-admin.audit-log.index', ['user' => 'Policy Quiz']))->assertOk()
        ->assertSee('Quiz #'.$quiz->id);
});

test('an entry keeps the quiz id after the quiz is deleted', function () {
    [, $quiz] = rpSetup(['grading_method' => 'highest']);
    $superAdmin = pathwiseUser('super_admin');
    $this->actingAs($superAdmin)->put(route('quizzes.update', $quiz), rpAdminPayload($quiz, ['grading_method' => 'lowest']));
    $quizId = $quiz->id;
    $quiz->delete();

    expect(AuditLog::where('quiz_id', $quizId)->count())->toBe(1);
    $this->actingAs($superAdmin)->get(route('super-admin.audit-log.index'))->assertOk()
        ->assertSee('Quiz #'.$quizId.' (deleted)');
});
