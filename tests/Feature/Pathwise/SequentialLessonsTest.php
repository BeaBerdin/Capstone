<?php

use App\Models\Assignment;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Lesson;
use App\Models\LessonProgress;
use App\Models\Quiz;
use App\Models\QuizQuestion;
use App\Models\QuizResult;
use App\Models\User;
use App\Support\LessonSequence;
use Illuminate\Support\Facades\Notification;

/*
| Panel revision: sequential lessons. A lesson is locked until the lessons
| before it are completed; the final quiz until ALL lessons are completed.
| Enforced on the server (direct URLs), not only in the page. Progress made
| before the rule existed is kept.
*/

beforeEach(function () {
    $this->withoutVite();
    Notification::fake();
});

/** @return array{0: User, 1: Course, 2: Lesson, 3: Lesson, 4: Assignment, 5: Lesson, 6: Quiz, 7: Quiz} */
function seqCourse(): array
{
    $teacher = pathwiseApprovedTeacher();
    $student = pathwiseUser('student');
    $course = pathwiseCourse($teacher, ['status' => 'published']);
    Enrollment::create(['course_id' => $course->id, 'student_id' => $student->id, 'status' => 'active',
        'enrolled_at' => now(), 'progress_percentage' => 0]);

    $lesson = fn (string $title, int $order, string $type = 'text', array $extra = []) => Lesson::create(array_merge([
        'course_id' => $course->id, 'title' => $title, 'content' => 'Body of '.$title, 'lesson_type' => $type,
        'lesson_order' => $order, 'is_preview' => false, 'is_published' => true,
    ], $extra));

    $first = $lesson('Lesson 1: Basics', 1);
    $second = $lesson('Lesson 2: Files', 2, 'document', ['file_path' => 'lesson-files/seq.pdf']);
    $activityLesson = $lesson('Lesson 3: Activity', 3, 'activity');
    $activity = $activityLesson->assignments()->create([
        'course_id' => $course->id, 'title' => 'Lesson 3: Activity', 'description' => 'Answer.',
        'submission_type' => 'essay', 'answer_format' => 'either', 'max_score' => 100,
        'is_activity' => true, 'is_published' => true,
    ]);
    $quizLesson = $lesson('Lesson 4: Checkpoint', 4, 'quiz');
    $lessonQuiz = Quiz::create(['course_id' => $course->id, 'lesson_id' => $quizLesson->id, 'title' => 'Checkpoint',
        'passing_score' => 50, 'is_published' => true, 'grading_method' => 'highest', 'questions_per_page' => 5]);
    QuizQuestion::create(['quiz_id' => $lessonQuiz->id, 'question' => 'Q1?', 'option_a' => 'Right', 'option_b' => 'Wrong', 'correct_answer' => 'A', 'points' => 1]);
    $finalQuiz = Quiz::create(['course_id' => $course->id, 'lesson_id' => null, 'title' => 'Final Exam',
        'passing_score' => 50, 'is_published' => true, 'grading_method' => 'highest', 'questions_per_page' => 5]);
    QuizQuestion::create(['quiz_id' => $finalQuiz->id, 'question' => 'F1?', 'option_a' => 'Right', 'option_b' => 'Wrong', 'correct_answer' => 'A', 'points' => 1]);

    return [$student, $course, $first, $second, $activity, $quizLesson, $lessonQuiz, $finalQuiz];
}

function seqComplete(User $student, Lesson ...$lessons): void
{
    foreach ($lessons as $lesson) {
        LessonProgress::updateOrCreate(['student_id' => $student->id, 'lesson_id' => $lesson->id], ['status' => 'completed', 'completed_at' => now()]);
    }
}

test('only the first lesson is open at the start; the rest and the final quiz are locked', function () {
    [$student, $course, $first, $second, $activity, $quizLesson, $lessonQuiz, $finalQuiz] = seqCourse();
    $sequence = LessonSequence::for($course, $student->id);

    expect($sequence->isLocked($first))->toBeFalse()
        ->and($sequence->lockReason($second))->toBe('Complete "Lesson 1: Basics" first.')
        ->and($sequence->isLocked($activity->lesson))->toBeTrue()
        ->and($sequence->quizLocked($lessonQuiz))->toBeTrue()
        ->and($sequence->quizLockReason($finalQuiz))->toBe('Complete all lessons first.');
});

test('the course page shows locked lessons without links and the reason', function () {
    [$student, $course, $first, $second, $activity, , $lessonQuiz] = seqCourse();

    $html = $this->actingAs($student)->get(route('student.learn.course', $course))->assertOk()
        ->assertSee('Complete &quot;Lesson 1: Basics&quot; first.', false)
        ->assertSee('data-test="lesson-locked"', false)
        ->getContent();

    expect(substr_count($html, 'data-test="lesson-locked"'))->toBe(3)
        ->and($html)->toContain('href="'.route('student.lesson.view', $first).'"')
        ->and($html)->not->toContain('href="'.route('student.lesson.view', $second).'"')
        ->and($html)->not->toContain('href="'.route('student.assignments.show', $activity).'"')
        ->and($html)->not->toContain('href="'.route('student.quiz.take', $lessonQuiz).'"');
});

test('direct URLs to locked content are blocked on the server', function () {
    [$student, $course, , $second, $activity, $quizLesson, $lessonQuiz, $finalQuiz] = seqCourse();
    $this->actingAs($student);

    $this->get(route('student.lesson.view', $second))
        ->assertRedirect(route('student.learn.course', $course))
        ->assertSessionHas('error', 'This lesson is locked. Complete "Lesson 1: Basics" first.');
    $this->get(route('student.lesson.view', $quizLesson))->assertRedirect(route('student.learn.course', $course));
    $this->get(route('student.assignments.show', $activity))->assertRedirect(route('student.learn.course', $course));
    $this->get(route('student.quiz.take', $lessonQuiz))->assertRedirect(route('student.learn.course', $course));
    $this->get(route('student.quiz.take', $finalQuiz))->assertRedirect(route('student.learn.course', $course))
        ->assertSessionHas('error', 'This quiz is locked. Complete all lessons first.');

    $this->post(route('student.lesson.complete', $second))->assertForbidden();
    $this->post(route('student.assignments.submit', $activity), ['answer_text' => 'Too early'])->assertForbidden();
    $this->post(route('student.quiz.submit', $lessonQuiz), ['question_'.$lessonQuiz->questions()->value('id') => 'A'])->assertForbidden();
    $this->post(route('student.quiz.submit', $finalQuiz), ['question_'.$finalQuiz->questions()->value('id') => 'A'])->assertForbidden();
    $this->postJson(route('student.quiz.autosave', $finalQuiz), ['attempt_token' => str_repeat('a', 40), 'answers' => []])->assertForbidden();
    $this->get(route('files.lesson', $second))->assertForbidden();

    expect(LessonProgress::where('student_id', $student->id)->where('status', 'completed')->count())->toBe(0)
        ->and($activity->submissions()->count())->toBe(0)
        ->and(QuizResult::where('student_id', $student->id)->count())->toBe(0);
});

test('completing lessons in order unlocks each next step, then the final quiz', function () {
    [$student, $course, $first, $second, $activity, $quizLesson, $lessonQuiz, $finalQuiz] = seqCourse();
    $this->actingAs($student);

    $this->get(route('student.lesson.view', $first))->assertOk();
    $this->post(route('student.lesson.complete', $first))->assertRedirect();
    $this->get(route('student.lesson.view', $second))->assertOk();
    $this->post(route('student.lesson.complete', $second))->assertRedirect();

    // Submitting the activity completes its lesson.
    $this->get(route('student.assignments.show', $activity))->assertOk();
    $this->post(route('student.assignments.submit', $activity), ['answer_text' => 'My answer'])->assertRedirect();

    $this->get(route('student.quiz.take', $finalQuiz))->assertRedirect(route('student.learn.course', $course));

    // A failed quiz lesson keeps the final quiz locked; passing it unlocks it.
    $questionId = $lessonQuiz->questions()->value('id');
    $this->get(route('student.quiz.take', $lessonQuiz))->assertOk();
    $this->post(route('student.quiz.submit', $lessonQuiz), ['question_'.$questionId => 'B']);
    $this->get(route('student.quiz.take', $finalQuiz))->assertRedirect(route('student.learn.course', $course));

    $this->get(route('student.quiz.take', $lessonQuiz))->assertOk();
    $this->post(route('student.quiz.submit', $lessonQuiz), ['question_'.$questionId => 'A']);
    expect(LessonSequence::for($course, $student->id)->allCompleted())->toBeTrue();
    $this->get(route('student.quiz.take', $finalQuiz))->assertOk()->assertSee('Final Exam');
});

test('existing progress is kept: completed lessons stay open even when an earlier one is not done', function () {
    [$student, $course, $first, $second, $activity, $quizLesson, $lessonQuiz] = seqCourse();
    // Made before sequencing existed: lesson 2 completed, lesson 1 not; the quiz lesson passed.
    seqComplete($student, $second);
    QuizResult::create(['student_id' => $student->id, 'quiz_id' => $lessonQuiz->id, 'score' => 1, 'total_items' => 1,
        'percentage' => 100, 'remarks' => 'passed', 'attempt_number' => 1, 'completed_at' => now()]);
    $this->actingAs($student);

    $this->get(route('student.lesson.view', $second))->assertOk();
    $this->get(route('student.quiz.take', $lessonQuiz))->assertOk();
    // Not yet completed and after an unfinished lesson: locked.
    $this->get(route('student.assignments.show', $activity))->assertRedirect(route('student.learn.course', $course));

    expect(LessonProgress::where('student_id', $student->id)->where('lesson_id', $second->id)->value('status'))->toBe('completed')
        ->and(QuizResult::where('student_id', $student->id)->count())->toBe(1);

    $this->get(route('student.learn.course', $course))->assertOk()->assertSee('Completed');
});

test('unpublished lessons do not block the sequence', function () {
    [$student, $course, $first, $second] = seqCourse();
    $second->update(['is_published' => false]);
    seqComplete($student, $first);

    $activityLesson = Lesson::where('course_id', $course->id)->where('lesson_order', 3)->first();
    expect(LessonSequence::for($course, $student->id)->isLocked($activityLesson))->toBeFalse();
});
