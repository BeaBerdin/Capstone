<?php

use App\Models\Enrollment;
use App\Models\Lesson;
use App\Models\LessonProgress;
use App\Models\Quiz;
use App\Models\QuizAttempt;
use App\Models\QuizQuestion;
use App\Models\QuizResult;
use App\Support\CertificateEligibility;
use App\Support\QuizGrading;
use App\Support\QuizSettings;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Http;

/*
| Oral defense (Nov 28, 2026) correction, step 2: Quiz Builder settings.
| Questions per page (All, 1, 5, 10), maximum attempts (Unlimited, 1-10) and
| grading method (Highest, Average, Lowest) in both builders. Existing
| quizzes keep their exact behavior: all questions on one page, unlimited
| attempts and grading by the latest attempt (hidden "latest" mode).
*/

/** A published course with an enrolled student and a published final quiz. */
function qsSetup(array $quizAttributes = [], int $questions = 2): array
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
        'title' => 'Final Quiz',
        'passing_score' => 50,
        'is_published' => true,
    ], $quizAttributes));

    foreach (range(1, $questions) as $number) {
        QuizQuestion::create([
            'quiz_id' => $quiz->id,
            'question' => 'Question number '.$number.'?',
            'option_a' => 'Right '.$number,
            'option_b' => 'Wrong '.$number,
            'correct_answer' => 'A',
            'points' => 1,
        ]);
    }

    return [$student, $quiz->fresh(), $course, $teacher];
}

/** Answers for every question: $correct of them right, the rest wrong. */
function qsAnswers(Quiz $quiz, int $correct): array
{
    return $quiz->questions()->orderBy('id')->get()->values()
        ->mapWithKeys(fn ($question, $index) => ['question_'.$question->id => $index < $correct ? 'A' : 'B'])
        ->all();
}

/** A saved attempt, as if the student had submitted it. */
function qsAttempt(Quiz $quiz, $student, float $percentage, ?string $remarks = null, ?string $completedAt = null): QuizResult
{
    return QuizResult::create([
        'student_id' => $student->id,
        'quiz_id' => $quiz->id,
        'score' => 0,
        'total_items' => 1,
        'percentage' => $percentage,
        'remarks' => $remarks ?? ($percentage >= $quiz->passing_score ? 'passed' : 'failed'),
        'attempt_number' => QuizResult::where('quiz_id', $quiz->id)->where('student_id', $student->id)->count() + 1,
        'completed_at' => $completedAt ?? now(),
    ]);
}

function qsQuizLesson($teacher, string $status = 'draft'): Lesson
{
    $course = pathwiseCourse($teacher, ['status' => $status]);

    return Lesson::create([
        'course_id' => $course->id,
        'title' => 'Settings Quiz',
        'lesson_type' => 'quiz',
        'lesson_order' => 1,
        'is_preview' => false,
        'is_published' => true,
    ]);
}

function qsTeacherPayload($test, Lesson $lesson, array $overrides = []): array
{
    $revision = $test->get(route('teacher.quiz.builder', $lesson))->assertOk()->viewData('quizRevision');

    return array_replace([
        'revision' => $revision,
        'title' => 'Settings Quiz',
        'passing_score' => 70,
        'questions_per_page' => '5',
        'max_attempts' => '',
        'grading_method' => 'highest',
    ], $overrides);
}

function qsAdminPayload(int $courseId, array $overrides = []): array
{
    return array_replace([
        'course_id' => $courseId,
        'title' => 'Admin Quiz',
        'passing_score' => 75,
        'is_published' => 1,
        'questions_per_page' => '5',
        'max_attempts' => '',
        'grading_method' => 'highest',
    ], $overrides);
}

function qsDom(string $html): DOMXPath
{
    $document = new DOMDocument;
    $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);

    return new DOMXPath($document);
}

/*
|--------------------------------------------------------------------------
| Migration and defaults
|--------------------------------------------------------------------------
*/

test('the migration gives quizzes that already existed the backward-compatible settings', function () {
    $migration = require database_path('migrations/2026_12_01_100000_add_attempt_and_grading_settings_to_quizzes.php');
    [$student, $quiz] = qsSetup();

    // Back to the schema before this correction, with an existing quiz in it.
    $migration->down();
    expect(Schema::hasColumn('quizzes', 'grading_method'))->toBeFalse()
        ->and(Schema::hasColumn('quiz_results', 'attempt_token'))->toBeFalse();

    $migration->up();

    $row = DB::table('quizzes')->where('id', $quiz->id)->first();

    expect($row->questions_per_page)->toBeNull()
        ->and($row->max_attempts)->toBeNull()
        ->and($row->grading_method)->toBe('latest')
        ->and(Schema::hasColumn('quiz_results', 'attempt_token'))->toBeTrue();
});

test('a quiz created without settings is a legacy quiz: all on one page, unlimited, latest attempt', function () {
    [, $quiz] = qsSetup();

    expect($quiz->questions_per_page)->toBeNull()
        ->and($quiz->max_attempts)->toBeNull()
        ->and($quiz->grading_method)->toBe(Quiz::GRADING_LATEST)
        ->and($quiz->usesLegacyGrading())->toBeTrue()
        ->and($quiz->attemptLimit())->toBeNull();
});

test('a legacy quiz is still graded by the latest attempt, exactly as before', function () {
    [$student, $quiz, $course] = qsSetup();

    // Passed, then failed: the latest (failed) attempt decides.
    $this->actingAs($student)->post(route('student.quiz.submit', $quiz), qsAnswers($quiz, 2));
    $this->actingAs($student)->post(route('student.quiz.submit', $quiz), qsAnswers($quiz, 0))
        ->assertSessionHas('success', 'Quiz submitted. Your score is 0%.');

    expect(QuizGrading::passed($quiz, $student->id))->toBeFalse()
        ->and(CertificateEligibility::lessonsAndQuizComplete($course, $student->id))->toBeFalse()
        ->and(QuizResult::where('quiz_id', $quiz->id)->pluck('attempt_number')->all())->toBe([1, 2]);

    // Failed, then passed: the latest (passed) attempt decides.
    $this->actingAs($student)->post(route('student.quiz.submit', $quiz), qsAnswers($quiz, 2))
        ->assertSessionHas('success', 'Quiz submitted. Your score is 100%.');

    expect(QuizGrading::passed($quiz, $student->id))->toBeTrue();
});

test('a legacy quiz page is unchanged: every question on one page, no pager, no attempt limit', function () {
    [$student, $quiz] = qsSetup([], 12);

    $response = $this->actingAs($student)->get(route('student.quiz.take', $quiz))->assertOk()
        ->assertDontSee('data-test="quiz-attempts"', false);

    $dom = qsDom($response->getContent());
    expect($dom->query('//*[@data-quiz-pager]')->length)->toBe(0)
        ->and($dom->query('//*[@data-quiz-page]')->length)->toBe(1)
        ->and($dom->query('//*[@data-quiz-page="1"]//fieldset')->length)->toBe(12);
});

/*
|--------------------------------------------------------------------------
| Shared grading implementation
|--------------------------------------------------------------------------
*/

test('the grading methods use the highest, average, lowest or latest attempt', function (string $method, float $expected, string $remarks) {
    [$student, $quiz] = qsSetup(['passing_score' => 60, 'grading_method' => $method]);

    qsAttempt($quiz, $student, 80, null, '2026-12-01 08:00:00');
    qsAttempt($quiz, $student, 40, null, '2026-12-01 09:00:00');
    qsAttempt($quiz, $student, 55, null, '2026-12-01 10:00:00');

    $grade = QuizGrading::for($quiz, $student->id);

    expect($grade->percentage)->toBe($expected)
        ->and($grade->remarks)->toBe($remarks)
        ->and($grade->attemptsUsed)->toBe(3);
})->with([
    'highest' => ['highest', 80.0, 'passed'],
    'average' => ['average', 58.33, 'failed'],
    'lowest' => ['lowest', 40.0, 'failed'],
    'latest (legacy)' => ['latest', 55.0, 'failed'],
]);

test('latest grading keeps the stored remark of the most recent attempt, ordered by completion then id', function () {
    [$student, $quiz] = qsSetup(['passing_score' => 50]);

    qsAttempt($quiz, $student, 90, 'passed', '2026-12-01 10:00:00');
    qsAttempt($quiz, $student, 30, 'failed', '2026-12-01 09:00:00');

    expect(QuizGrading::for($quiz, $student->id)->remarks)->toBe('passed');

    // Same completion time: the later id wins.
    qsAttempt($quiz, $student, 20, 'failed', '2026-12-01 10:00:00');

    expect(QuizGrading::for($quiz, $student->id)->remarks)->toBe('failed')
        ->and(QuizGrading::for($quiz, $student->id)->percentage)->toBe(20.0);
});

test('no attempts means no grade and not passed', function () {
    [$student, $quiz] = qsSetup(['grading_method' => 'highest']);

    expect(QuizGrading::for($quiz, $student->id))->toBeNull()
        ->and(QuizGrading::passed($quiz, $student->id))->toBeFalse();
});

test('highest grading keeps a passed final quiz passed after a failed retake, for progress and certificates', function () {
    [$student, $quiz, $course] = qsSetup(['grading_method' => 'highest']);
    $lesson = Lesson::create(['course_id' => $course->id, 'title' => 'Intro', 'content' => 'x', 'lesson_type' => 'text',
        'lesson_order' => 1, 'is_preview' => false, 'is_published' => true]);
    LessonProgress::create(['student_id' => $student->id, 'lesson_id' => $lesson->id, 'status' => 'completed', 'completed_at' => now()]);

    $this->actingAs($student)->post(route('student.quiz.submit', $quiz), qsAnswers($quiz, 2));
    $this->actingAs($student)->post(route('student.quiz.submit', $quiz), qsAnswers($quiz, 0))
        ->assertSessionHas('success', 'Quiz submitted. Your score is 0%. Your quiz grade (highest score) is 100%.');

    expect(QuizGrading::passed($quiz, $student->id))->toBeTrue()
        ->and(CertificateEligibility::lessonsAndQuizComplete($course, $student->id))->toBeTrue()
        ->and(Enrollment::where('student_id', $student->id)->value('status'))->toBe('completed');

    $this->actingAs($student)->get(route('student.learn.course', $course))->assertOk()
        ->assertSee('Highest Result')
        ->assertDontSee('Retake Final Quiz');
});

test('lowest grading fails the final quiz after one failed attempt, even when another passed', function () {
    [$student, $quiz, $course] = qsSetup(['grading_method' => 'lowest']);
    $lesson = Lesson::create(['course_id' => $course->id, 'title' => 'Intro', 'content' => 'x', 'lesson_type' => 'text',
        'lesson_order' => 1, 'is_preview' => false, 'is_published' => true]);
    LessonProgress::create(['student_id' => $student->id, 'lesson_id' => $lesson->id, 'status' => 'completed', 'completed_at' => now()]);

    $this->actingAs($student)->post(route('student.quiz.submit', $quiz), qsAnswers($quiz, 0));
    $this->actingAs($student)->post(route('student.quiz.submit', $quiz), qsAnswers($quiz, 2));

    expect(QuizGrading::passed($quiz, $student->id))->toBeFalse()
        ->and(CertificateEligibility::lessonsAndQuizComplete($course, $student->id))->toBeFalse()
        ->and(Enrollment::where('student_id', $student->id)->value('status'))->toBe('active');
});

test('average grading decides a quiz lesson: completion, lesson page and learning page', function () {
    [$student, , $course, $teacher] = qsSetup();
    $lesson = Lesson::create(['course_id' => $course->id, 'title' => 'Checkpoint', 'lesson_type' => 'quiz',
        'lesson_order' => 1, 'is_preview' => false, 'is_published' => true]);
    $lessonQuiz = Quiz::create(['course_id' => $course->id, 'lesson_id' => $lesson->id, 'title' => 'Checkpoint',
        'passing_score' => 50, 'is_published' => true, 'grading_method' => 'average']);
    foreach (['A', 'A'] as $index => $answer) {
        QuizQuestion::create(['quiz_id' => $lessonQuiz->id, 'question' => 'Q'.$index, 'option_a' => 'a', 'option_b' => 'b',
            'correct_answer' => $answer, 'points' => 1]);
    }

    // 0% then 100% = 50% average: passed.
    $this->actingAs($student)->post(route('student.quiz.submit', $lessonQuiz), qsAnswers($lessonQuiz, 0));
    expect(LessonProgress::where('lesson_id', $lesson->id)->where('student_id', $student->id)->exists())->toBeFalse();

    $this->actingAs($student)->post(route('student.quiz.submit', $lessonQuiz), qsAnswers($lessonQuiz, 2));

    expect(QuizGrading::for($lessonQuiz, $student->id)->percentage)->toBe(50.0)
        ->and(LessonProgress::where('lesson_id', $lesson->id)->where('student_id', $student->id)->value('status'))->toBe('completed');

    // Quiz lessons open the quiz page, which explains the grading method.
    $this->actingAs($student)->get(route('student.quiz.take', $lessonQuiz))->assertOk()
        ->assertSee('Your grade is the average of your scores across your submitted attempts.');

    $this->actingAs($student)->get(route('student.learn.course', $course))->assertOk()
        ->assertSee('Average score:')
        ->assertSee('50.0%');
});

test('every submitted attempt stays in the attempt history', function () {
    [$student, $quiz] = qsSetup(['grading_method' => 'highest']);

    foreach ([2, 0, 1] as $correct) {
        $this->actingAs($student)->post(route('student.quiz.submit', $quiz), qsAnswers($quiz, $correct));
    }

    expect(QuizResult::where('quiz_id', $quiz->id)->orderBy('id')->pluck('percentage')->map(fn ($p) => (float) $p)->all())
        ->toBe([100.0, 0.0, 50.0]);

    $this->actingAs(pathwiseUser('super_admin'))->get(route('quiz-results.index'))->assertOk()
        ->assertSee('100')
        ->assertSee('50');
});

/*
|--------------------------------------------------------------------------
| Builders: shared settings and validation
|--------------------------------------------------------------------------
*/

test('the teacher Quiz Builder saves valid settings', function () {
    $teacher = pathwiseApprovedTeacher();
    $lesson = qsQuizLesson($teacher);
    $this->actingAs($teacher);

    $this->post(route('teacher.quiz.save', $lesson), qsTeacherPayload($this, $lesson, [
        'questions_per_page' => '5', 'max_attempts' => '3', 'grading_method' => 'average',
    ]))->assertSessionHasNoErrors();

    $quiz = Quiz::where('lesson_id', $lesson->id)->sole();

    expect($quiz->questions_per_page)->toBe(5)
        ->and($quiz->max_attempts)->toBe(3)
        ->and($quiz->grading_method)->toBe('average');

    // "Unlimited" is stored as null.
    $this->post(route('teacher.quiz.save', $lesson), qsTeacherPayload($this, $lesson, [
        'questions_per_page' => '10', 'max_attempts' => '', 'grading_method' => 'lowest',
    ]))->assertSessionHasNoErrors();

    expect($quiz->fresh()->questions_per_page)->toBe(10)
        ->and($quiz->fresh()->max_attempts)->toBeNull()
        ->and($quiz->fresh()->grading_method)->toBe('lowest');
});

test('the admin quiz form saves valid settings', function () {
    $course = pathwiseCourse(pathwiseApprovedTeacher(), ['status' => 'draft']);
    $admin = pathwiseUser('super_admin');

    $this->actingAs($admin)->post(route('quizzes.store'), qsAdminPayload($course->id, [
        'questions_per_page' => '10', 'max_attempts' => '1', 'grading_method' => 'lowest',
    ]))->assertSessionHasNoErrors()->assertRedirect(route('quizzes.index'));

    $quiz = Quiz::where('course_id', $course->id)->sole();

    expect($quiz->questions_per_page)->toBe(10)
        ->and($quiz->max_attempts)->toBe(1)
        ->and($quiz->grading_method)->toBe('lowest');

    $this->actingAs($admin)->put(route('quizzes.update', $quiz), qsAdminPayload($course->id, [
        'questions_per_page' => '1', 'max_attempts' => '10', 'grading_method' => 'highest',
    ]))->assertSessionHasNoErrors();

    expect($quiz->fresh()->only(['questions_per_page', 'max_attempts', 'grading_method']))
        ->toBe(['questions_per_page' => 1, 'max_attempts' => 10, 'grading_method' => 'highest']);
});

test('both builders reject invalid settings, including the hidden latest mode', function (string $field, mixed $value) {
    $teacher = pathwiseApprovedTeacher();
    $lesson = qsQuizLesson($teacher);
    $this->actingAs($teacher);

    $this->post(route('teacher.quiz.save', $lesson), qsTeacherPayload($this, $lesson, [$field => $value]))
        ->assertSessionHasErrors($field);
    expect(Quiz::where('lesson_id', $lesson->id)->exists())->toBeFalse();

    $course = pathwiseCourse($teacher, ['status' => 'draft']);
    $this->actingAs(pathwiseUser('super_admin'))
        ->post(route('quizzes.store'), qsAdminPayload($course->id, [$field => $value]))
        ->assertSessionHasErrors($field);
    expect(Quiz::where('course_id', $course->id)->exists())->toBeFalse();
})->with([
    'questions per page 2' => ['questions_per_page', '2'],
    'questions per page 0' => ['questions_per_page', '0'],
    'questions per page 20' => ['questions_per_page', '20'],
    'questions per page text' => ['questions_per_page', 'many'],
    'questions per page All (hidden legacy)' => ['questions_per_page', ''],
    'attempts 0' => ['max_attempts', '0'],
    'attempts 11' => ['max_attempts', '11'],
    'attempts negative' => ['max_attempts', '-1'],
    'attempts text' => ['max_attempts', 'lots'],
    'grading latest' => ['grading_method', 'latest'],
    'grading unknown' => ['grading_method', 'best'],
    'grading missing' => ['grading_method', ''],
]);

test('both builders show the same three grading options with their explanations, never latest', function () {
    $teacher = pathwiseApprovedTeacher();
    $lesson = qsQuizLesson($teacher);

    $teacherPage = $this->actingAs($teacher)->get(route('teacher.quiz.builder', $lesson))->assertOk();
    $adminPage = $this->actingAs(pathwiseUser('super_admin'))->get(route('quizzes.create'))->assertOk();

    foreach ([$teacherPage, $adminPage] as $page) {
        $page->assertSee('Quiz Settings')
            ->assertSee('Questions per page')
            ->assertSee('Maximum attempts')
            ->assertSee('Unlimited');

        foreach (QuizSettings::GRADING_METHODS as $method => $option) {
            $page->assertSee('value="'.$method.'"', false)->assertSee($option['description']);
        }

        $dom = qsDom($page->getContent());
        expect($dom->query('//input[@name="grading_method" and @value="latest"]')->length)->toBe(0)
            ->and($dom->query('//input[@name="grading_method" and @checked]')->length)->toBe(0)
            ->and(collect(iterator_to_array($dom->query('//select[@name="questions_per_page"]/option')))->map(fn ($o) => $o->getAttribute('value'))->all())->toBe(['1', '5', '10'])
            ->and($dom->query('//select[@name="questions_per_page"]/option[@selected]')->item(0)->getAttribute('value'))->toBe('5')
            ->and($dom->query('//select[@name="max_attempts"]/option')->length)->toBe(11);
    }
});

test('editing a legacy quiz in the teacher builder requires a visible grading choice; until then it stays latest', function () {
    $teacher = pathwiseApprovedTeacher();
    $lesson = qsQuizLesson($teacher);
    $quiz = Quiz::create(['course_id' => $lesson->course_id, 'lesson_id' => $lesson->id, 'title' => 'Old quiz',
        'passing_score' => 60, 'is_published' => false]);
    $this->actingAs($teacher);

    $page = $this->get(route('teacher.quiz.builder', $lesson))->assertOk()
        ->assertSee('data-test="legacy-grading-note"', false);
    expect(qsDom($page->getContent())->query('//input[@name="grading_method" and @checked]')->length)->toBe(0);

    $this->post(route('teacher.quiz.save', $lesson), qsTeacherPayload($this, $lesson, ['grading_method' => '', 'title' => 'Renamed']))
        ->assertSessionHasErrors(['grading_method' => 'Choose Highest, Average or Lowest for this quiz. Until a choice is saved, it keeps grading by the latest attempt.']);

    expect($quiz->fresh()->grading_method)->toBe('latest')
        ->and($quiz->fresh()->title)->toBe('Old quiz');

    $this->post(route('teacher.quiz.save', $lesson), qsTeacherPayload($this, $lesson, ['grading_method' => 'average']))
        ->assertSessionHasNoErrors();

    expect($quiz->fresh()->grading_method)->toBe('average');
});

test('editing a legacy quiz in the admin form requires a visible grading choice; until then it stays latest', function () {
    $course = pathwiseCourse(pathwiseApprovedTeacher(), ['status' => 'draft']);
    $quiz = Quiz::create(['course_id' => $course->id, 'title' => 'Old quiz', 'passing_score' => 60, 'is_published' => true]);
    $admin = pathwiseUser('super_admin');

    $page = $this->actingAs($admin)->get(route('quizzes.edit', $quiz))->assertOk()
        ->assertSee('data-test="legacy-grading-note"', false);
    expect(qsDom($page->getContent())->query('//input[@name="grading_method" and @checked]')->length)->toBe(0);

    $this->actingAs($admin)->put(route('quizzes.update', $quiz), qsAdminPayload($course->id, ['grading_method' => '', 'title' => 'Renamed']))
        ->assertSessionHasErrors('grading_method');

    expect($quiz->fresh()->grading_method)->toBe('latest')
        ->and($quiz->fresh()->title)->toBe('Old quiz');

    $this->actingAs($admin)->put(route('quizzes.update', $quiz), qsAdminPayload($course->id, ['grading_method' => 'highest']))
        ->assertSessionHasNoErrors();

    expect($quiz->fresh()->grading_method)->toBe('highest');
});

test('editing a legacy All quiz requires choosing 1, 5 or 10 in both builders; until then it keeps All', function () {
    $teacher = pathwiseApprovedTeacher();
    $lesson = qsQuizLesson($teacher);
    $quiz = Quiz::create(['course_id' => $lesson->course_id, 'lesson_id' => $lesson->id, 'title' => 'Old quiz',
        'passing_score' => 60, 'is_published' => false, 'grading_method' => 'highest']);
    $this->actingAs($teacher);

    $page = $this->get(route('teacher.quiz.builder', $lesson))->assertOk()
        ->assertSee('data-test="legacy-per-page-note"', false)
        ->assertDontSee('>All<', false);
    $dom = qsDom($page->getContent());
    expect($dom->query('//select[@name="questions_per_page"]/option[@selected]')->item(0)->getAttribute('value'))->toBe('')
        ->and($dom->query('//select[@name="questions_per_page"]/option[@value="" and @disabled]')->length)->toBe(1);

    $this->post(route('teacher.quiz.save', $lesson), qsTeacherPayload($this, $lesson, ['questions_per_page' => '', 'title' => 'Renamed']))
        ->assertSessionHasErrors(['questions_per_page' => 'Choose 1, 5 or 10 questions per page. Until a choice is saved, this quiz keeps showing all questions on one page.']);
    expect($quiz->fresh()->questions_per_page)->toBeNull()
        ->and($quiz->fresh()->title)->toBe('Old quiz');

    $this->post(route('teacher.quiz.save', $lesson), qsTeacherPayload($this, $lesson, ['questions_per_page' => '1']))
        ->assertSessionHasNoErrors();
    expect($quiz->fresh()->questions_per_page)->toBe(1);

    $course = pathwiseCourse($teacher, ['status' => 'draft']);
    $adminQuiz = Quiz::create(['course_id' => $course->id, 'title' => 'Old admin quiz', 'passing_score' => 60,
        'is_published' => true, 'grading_method' => 'highest']);
    $admin = pathwiseUser('super_admin');
    $this->actingAs($admin)->get(route('quizzes.edit', $adminQuiz))->assertOk()
        ->assertSee('data-test="legacy-per-page-note"', false);
    $this->actingAs($admin)->put(route('quizzes.update', $adminQuiz), qsAdminPayload($course->id, ['questions_per_page' => '']))
        ->assertSessionHasErrors('questions_per_page');
    expect($adminQuiz->fresh()->questions_per_page)->toBeNull();
    $this->actingAs($admin)->put(route('quizzes.update', $adminQuiz), qsAdminPayload($course->id, ['questions_per_page' => '10']))
        ->assertSessionHasNoErrors();
    expect($adminQuiz->fresh()->questions_per_page)->toBe(10);
});

test('an edited quiz shows its saved settings selected in the builder', function () {
    $teacher = pathwiseApprovedTeacher();
    $lesson = qsQuizLesson($teacher);
    Quiz::create(['course_id' => $lesson->course_id, 'lesson_id' => $lesson->id, 'title' => 'Set quiz', 'passing_score' => 60,
        'is_published' => false, 'questions_per_page' => 5, 'max_attempts' => 4, 'grading_method' => 'lowest']);

    $dom = qsDom($this->actingAs($teacher)->get(route('teacher.quiz.builder', $lesson))->assertOk()->getContent());

    expect($dom->query('//select[@name="questions_per_page"]/option[@selected]')->item(0)->getAttribute('value'))->toBe('5')
        ->and($dom->query('//select[@name="max_attempts"]/option[@selected]')->item(0)->getAttribute('value'))->toBe('4')
        ->and($dom->query('//input[@name="grading_method" and @checked]')->item(0)->getAttribute('value'))->toBe('lowest');
});

test('AI first-save generation uses the same settings validation and saves the settings', function () {
    $teacher = pathwiseApprovedTeacher();
    $lesson = qsQuizLesson($teacher);
    Http::fake(['*' => Http::response(['error' => ['code' => 429, 'status' => 'RESOURCE_EXHAUSTED']], 429)]);
    $this->actingAs($teacher);

    $generate = ['question_count' => 2, 'difficulty' => 'beginner'];

    $this->post(route('teacher.quiz.save-and-generate', $lesson), qsTeacherPayload($this, $lesson, ['grading_method' => 'latest'] + $generate))
        ->assertSessionHasErrors('grading_method');
    expect(Quiz::where('lesson_id', $lesson->id)->exists())->toBeFalse();
    Http::assertNothingSent();

    $this->post(route('teacher.quiz.save-and-generate', $lesson), qsTeacherPayload($this, $lesson, [
        'questions_per_page' => '1', 'max_attempts' => '2', 'grading_method' => 'average',
    ] + $generate));

    expect(Quiz::where('lesson_id', $lesson->id)->sole()->only(['questions_per_page', 'max_attempts', 'grading_method']))
        ->toBe(['questions_per_page' => 1, 'max_attempts' => 2, 'grading_method' => 'average']);
});

/*
|--------------------------------------------------------------------------
| Questions per page
|--------------------------------------------------------------------------
*/

test('questions per page splits the quiz into pages inside one form', function (int $perPage, int $pages, int $lastPage) {
    [$student, $quiz] = qsSetup(['questions_per_page' => $perPage, 'grading_method' => 'highest'], 12);

    $response = $this->actingAs($student)->get(route('student.quiz.take', $quiz))->assertOk()
        ->assertSee('data-quiz-pager hidden', false)
        ->assertSee('Page 1 of '.$pages);

    $dom = qsDom($response->getContent());

    expect($dom->query('//form[@id="quizForm"]//*[@data-quiz-page]')->length)->toBe($pages)
        ->and($dom->query('//*[@data-quiz-page="1"]//fieldset')->length)->toBe(min($perPage, 12))
        ->and($dom->query('//*[@data-quiz-page="'.$pages.'"]//fieldset')->length)->toBe($lastPage)
        // Every answer is in the same form, so nothing is lost between pages.
        ->and($dom->query('//form[@id="quizForm"]//input[@type="radio"]')->length)->toBe(24)
        ->and($dom->query('//input[@type="radio"][not(ancestor::form[@id="quizForm"])]')->length)->toBe(0)
        // Question numbers continue across pages.
        ->and(trim($dom->query('//*[@data-quiz-page="'.$pages.'"]//fieldset/legend')->item($lastPage - 1)->textContent))->toBe('Question 12');
})->with([
    '1 per page' => [1, 12, 1],
    '5 per page' => [5, 3, 2],
    '10 per page' => [10, 2, 2],
]);

test('a legacy All quiz still shows every question on one page', function () {
    [$student, $quiz] = qsSetup(['questions_per_page' => null, 'grading_method' => 'highest'], 12);

    $dom = qsDom($this->actingAs($student)->get(route('student.quiz.take', $quiz))->assertOk()->getContent());

    expect($dom->query('//*[@data-quiz-pager]')->length)->toBe(0)
        ->and($dom->query('//*[@data-quiz-page]')->length)->toBe(1)
        ->and($dom->query('//fieldset')->length)->toBe(12);
});

test('a paginated submission is graded on every page\'s answers, not just the last page', function () {
    [$student, $quiz] = qsSetup(['questions_per_page' => 5, 'grading_method' => 'highest'], 12);

    $this->actingAs($student)->get(route('student.quiz.take', $quiz));
    $this->actingAs($student)->post(route('student.quiz.submit', $quiz), qsAnswers($quiz, 12));

    $result = QuizResult::where('quiz_id', $quiz->id)->sole();

    expect($result->score)->toBe(12)
        ->and($result->total_items)->toBe(12)
        ->and((float) $result->percentage)->toBe(100.0);
});

test('a paginated timed quiz keeps the countdown and the automatic submission form', function () {
    [$student, $quiz] = qsSetup(['questions_per_page' => 1, 'time_limit_minutes' => 10, 'grading_method' => 'highest'], 3);

    $response = $this->actingAs($student)->get(route('student.quiz.take', $quiz))->assertOk()
        ->assertSee('Time remaining')
        ->assertSee('10:00')
        ->assertSee('form.submit()', false);

    expect(QuizAttempt::where('quiz_id', $quiz->id)->sole()->status)->toBe(QuizAttempt::IN_PROGRESS)
        ->and(qsDom($response->getContent())->query('//form[@id="quizForm"]//*[@data-quiz-page]')->length)->toBe(3);

    $this->actingAs($student)->post(route('student.quiz.submit', $quiz), qsAnswers($quiz, 3) + ['attempt_token' => $response->viewData('attemptToken')]);
    expect(QuizResult::where('quiz_id', $quiz->id)->count())->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Attempt limits
|--------------------------------------------------------------------------
*/

test('an unlimited quiz can be submitted any number of times', function () {
    [$student, $quiz] = qsSetup(['grading_method' => 'highest']);

    foreach (range(1, 12) as $attempt) {
        $this->actingAs($student)->post(route('student.quiz.submit', $quiz), qsAnswers($quiz, $attempt % 3));
    }

    expect(QuizResult::where('quiz_id', $quiz->id)->count())->toBe(12);
    $this->actingAs($student)->get(route('student.quiz.take', $quiz))->assertOk()->assertSee('id="quizForm"', false);
});

test('opening or refreshing a quiz never uses an attempt', function () {
    [$student, $quiz] = qsSetup(['max_attempts' => 2, 'grading_method' => 'highest']);

    foreach (range(1, 5) as $visit) {
        $this->actingAs($student)->get(route('student.quiz.take', $quiz))->assertOk()
            ->assertSee('Attempt 1 of 2')
            ->assertSee('0 used, 2 remaining including this one.');
    }

    expect(QuizResult::where('quiz_id', $quiz->id)->count())->toBe(0);
});

test('a finite limit blocks starting and submitting after the last attempt', function () {
    [$student, $quiz, $course] = qsSetup(['max_attempts' => 2, 'grading_method' => 'highest', 'time_limit_minutes' => 10]);
    // The learning page offers the final quiz once the lessons are done.
    $lesson = Lesson::create(['course_id' => $course->id, 'title' => 'Intro', 'content' => 'x', 'lesson_type' => 'text',
        'lesson_order' => 1, 'is_preview' => false, 'is_published' => true]);
    LessonProgress::create(['student_id' => $student->id, 'lesson_id' => $lesson->id, 'status' => 'completed', 'completed_at' => now()]);

    $token = null;
    foreach ([1, 2] as $attempt) {
        $token = $this->actingAs($student)->get(route('student.quiz.take', $quiz))->assertSee('Attempt '.$attempt.' of 2')->viewData('attemptToken');
        $this->actingAs($student)->post(route('student.quiz.submit', $quiz), qsAnswers($quiz, 0) + ['attempt_token' => $token])
            ->assertSessionHas('success', fn ($message) => str_contains($message, 'Attempts left: '.(2 - $attempt).' of 2.'));
    }

    // Cannot start: no form, no timer, a clear explanation.
    $this->actingAs($student)->get(route('student.quiz.take', $quiz))->assertOk()
        ->assertSee('data-test="quiz-no-attempts"', false)
        ->assertSee('You have used all 2 attempts for this quiz')
        ->assertSee('Attempts used: 2 of 2')
        ->assertDontSee('id="quizForm"', false)
        ->assertDontSee('Time remaining');
    expect(QuizAttempt::where('quiz_id', $quiz->id)->where('status', QuizAttempt::IN_PROGRESS)->exists())->toBeFalse();

    // Cannot submit, even with a forged or replayed request.
    $this->actingAs($student)->post(route('student.quiz.submit', $quiz), qsAnswers($quiz, 2) + ['attempt_token' => str_repeat('f', 40)])
        ->assertRedirect(route('student.quiz.take', $quiz))
        ->assertSessionHas('error');
    $this->actingAs($student)->post(route('student.quiz.submit', $quiz), qsAnswers($quiz, 2) + ['attempt_token' => $token])
        ->assertSessionHas('success', 'This quiz attempt was already submitted.');

    expect(QuizResult::where('quiz_id', $quiz->id)->count())->toBe(2);

    $this->actingAs($student)->get(route('student.learn.course', $quiz->course))->assertSee('No Attempts Left');
});

test('a submitted attempt counts once even when it is submitted twice', function () {
    [$student, $quiz] = qsSetup(['max_attempts' => 3, 'grading_method' => 'highest']);

    $token = $this->actingAs($student)->get(route('student.quiz.take', $quiz))->viewData('attemptToken');
    expect($token)->toBeString()->toHaveLength(40);

    $this->actingAs($student)->post(route('student.quiz.submit', $quiz), qsAnswers($quiz, 2) + ['attempt_token' => $token])
        ->assertSessionHas('success', fn ($message) => str_starts_with($message, 'Quiz submitted.'));
    $this->actingAs($student)->post(route('student.quiz.submit', $quiz), qsAnswers($quiz, 0) + ['attempt_token' => $token])
        ->assertSessionHas('success', 'This quiz attempt was already submitted.');

    $results = QuizResult::where('quiz_id', $quiz->id)->get();

    expect($results)->toHaveCount(1)
        ->and((float) $results->first()->percentage)->toBe(100.0)
        ->and($results->first()->attempt_token)->toBe($token);
});

test('two tabs opened with one attempt left cannot both be recorded', function () {
    [$student, $quiz] = qsSetup(['max_attempts' => 1, 'grading_method' => 'highest']);

    $firstTab = $this->actingAs($student)->get(route('student.quiz.take', $quiz))->viewData('attemptToken');
    $secondTab = $this->actingAs($student)->get(route('student.quiz.take', $quiz))->viewData('attemptToken');
    expect($firstTab)->not->toBe($secondTab);

    $this->actingAs($student)->post(route('student.quiz.submit', $quiz), qsAnswers($quiz, 2) + ['attempt_token' => $firstTab]);
    $this->actingAs($student)->post(route('student.quiz.submit', $quiz), qsAnswers($quiz, 1) + ['attempt_token' => $secondTab])
        ->assertSessionHas('error');

    expect(QuizResult::where('quiz_id', $quiz->id)->count())->toBe(1);
});

test('the database refuses a second result for the same attempt token', function () {
    [$student, $quiz] = qsSetup();
    $row = ['student_id' => $student->id, 'quiz_id' => $quiz->id, 'score' => 1, 'total_items' => 1, 'percentage' => 100,
        'remarks' => 'passed', 'attempt_number' => 1, 'attempt_token' => str_repeat('a', 40), 'completed_at' => now()];

    QuizResult::create($row);

    expect(fn () => QuizResult::create(['attempt_number' => 2] + $row))->toThrow(UniqueConstraintViolationException::class);

    // Old results without a token are unaffected.
    QuizResult::create(['attempt_token' => null, 'attempt_number' => 2] + $row);
    QuizResult::create(['attempt_token' => null, 'attempt_number' => 3] + $row);
    expect(QuizResult::where('quiz_id', $quiz->id)->count())->toBe(3);
});

test('an over-time submission now counts as one timed-out attempt (the timer correction)', function () {
    [$student, $quiz] = qsSetup(['max_attempts' => 1, 'time_limit_minutes' => 1, 'grading_method' => 'highest']);

    $token = $this->actingAs($student)->get(route('student.quiz.take', $quiz))->viewData('attemptToken');
    $this->travel(5)->minutes();

    $this->actingAs($student)->post(route('student.quiz.submit', $quiz), qsAnswers($quiz, 2) + ['attempt_token' => $token])
        ->assertSessionHas('success', fn ($message) => str_starts_with($message, 'Time ran out'));

    expect(QuizResult::where('quiz_id', $quiz->id)->sole()->completion_type)->toBe(QuizResult::COMPLETION_TIMEOUT_AUTO_SUBMIT);

    // The one allowed attempt is used: waiting out the timer is no free retry.
    $this->actingAs($student)->get(route('student.quiz.take', $quiz))->assertOk()
        ->assertSee('data-test="quiz-no-attempts"', false)
        ->assertDontSee('id="quizForm"', false);
});

test('the attempt limit is enforced against saved attempts made before the limit was set', function () {
    [$student, $quiz] = qsSetup(['grading_method' => 'highest']);

    qsAttempt($quiz, $student, 40);
    qsAttempt($quiz, $student, 45);
    $quiz->update(['max_attempts' => 2]);

    $this->actingAs($student)->post(route('student.quiz.submit', $quiz), qsAnswers($quiz, 2))
        ->assertSessionHas('error');

    expect(QuizResult::where('quiz_id', $quiz->id)->count())->toBe(2);
});
