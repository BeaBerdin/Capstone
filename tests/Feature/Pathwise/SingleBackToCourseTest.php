<?php

use App\Models\Assignment;
use App\Models\Enrollment;
use App\Models\Lesson;
use App\Models\LessonProgress;
use App\Models\Quiz;
use App\Models\QuizQuestion;
use App\Models\QuizResult;
use Illuminate\Support\Facades\Notification;

/*
| Regression (production, Dec 2026): the quiz lesson page showed "Back to
| course" three times (quiz card, lesson navigation, last-lesson button),
| plus the header button. Every lesson / quiz / activity page must show it
| exactly once: in the header while there is a next item, in the lesson
| navigation (instead of "Next") on the last one.
*/

beforeEach(function () {
    $this->withoutVite();
    Notification::fake();
});

/** Visible text of a page: scripts, styles and tags removed. */
function sbcVisibleText(string $html): string
{
    $html = preg_replace('#<(script|style|template)\b[^>]*>.*?</\1>#si', ' ', $html);

    return html_entity_decode(preg_replace('/\s+/', ' ', strip_tags($html)));
}

function sbcCount(string $html): int
{
    return preg_match_all('/\bback to course\b/i', sbcVisibleText($html));
}

/** A course: text, quiz lesson, activity, text (last), plus a final quiz. All unlocked. */
function sbcCourse(bool $withFinalQuiz = true): array
{
    $teacher = pathwiseApprovedTeacher();
    $student = pathwiseUser('student');
    $course = pathwiseCourse($teacher, ['status' => 'published']);
    Enrollment::create(['course_id' => $course->id, 'student_id' => $student->id, 'status' => 'active',
        'enrolled_at' => now(), 'progress_percentage' => 0]);

    $lesson = fn (string $title, int $order, string $type = 'text') => Lesson::create([
        'course_id' => $course->id, 'title' => $title, 'content' => 'Body of '.$title, 'lesson_type' => $type,
        'lesson_order' => $order, 'is_preview' => false, 'is_published' => true,
    ]);
    $first = $lesson('Lesson 1: Basics', 1);
    $quizLesson = $lesson('Lesson 2: Checkpoint', 2, 'quiz');
    $activityLesson = $lesson('Lesson 3: Practice', 3, 'activity');
    $last = $lesson('Lesson 4: Wrap-up', 4);

    $quiz = Quiz::create(['course_id' => $course->id, 'lesson_id' => $quizLesson->id, 'title' => 'Checkpoint',
        'passing_score' => 50, 'is_published' => true, 'grading_method' => 'highest', 'questions_per_page' => 5]);
    QuizQuestion::create(['quiz_id' => $quiz->id, 'question' => 'Q1?', 'option_a' => 'Right', 'option_b' => 'Wrong', 'correct_answer' => 'A', 'points' => 1]);
    $activity = $activityLesson->assignments()->create([
        'course_id' => $course->id, 'title' => 'Lesson 3: Practice', 'description' => 'Answer.',
        'submission_type' => 'essay', 'answer_format' => 'either', 'max_score' => 100, 'is_activity' => true, 'is_published' => true,
    ]);

    $finalQuiz = null;
    if ($withFinalQuiz) {
        $finalQuiz = Quiz::create(['course_id' => $course->id, 'lesson_id' => null, 'title' => 'Final Exam',
            'passing_score' => 50, 'is_published' => true, 'grading_method' => 'highest', 'questions_per_page' => 5]);
        QuizQuestion::create(['quiz_id' => $finalQuiz->id, 'question' => 'F1?', 'option_a' => 'Right', 'option_b' => 'Wrong', 'correct_answer' => 'A', 'points' => 1]);
    }

    foreach ([$first, $activityLesson, $last] as $done) {
        LessonProgress::create(['student_id' => $student->id, 'lesson_id' => $done->id, 'status' => 'completed', 'completed_at' => now()]);
    }
    QuizResult::create(['student_id' => $student->id, 'quiz_id' => $quiz->id, 'score' => 1, 'total_items' => 1,
        'percentage' => 100, 'remarks' => 'passed', 'attempt_number' => 1, 'completed_at' => now()]);

    return compact('student', 'course', 'first', 'quiz', 'activity', 'last', 'finalQuiz');
}

test('every lesson, quiz and activity page shows "Back to course" exactly once', function (bool $withFinalQuiz) {
    $c = sbcCourse($withFinalQuiz);
    $this->actingAs($c['student']);

    $pages = [
        'first lesson' => route('student.lesson.view', $c['first']),
        'quiz lesson' => route('student.quiz.take', $c['quiz']),
        'activity lesson' => route('student.assignments.show', $c['activity']),
        'last lesson' => route('student.lesson.view', $c['last']),
    ];
    if ($c['finalQuiz']) {
        $pages['final quiz'] = route('student.quiz.take', $c['finalQuiz']);
    }

    foreach ($pages as $name => $page) {
        $html = $this->get($page)->assertOk()->getContent();
        expect(sbcCount($html))->toBe(1, $name.' shows "Back to course" '.sbcCount($html).' times');
    }
})->with(['with a final quiz' => true, 'without a final quiz' => false]);

test('the quiz card has only "Submit Quiz"; the course link lives in the lesson navigation', function () {
    $c = sbcCourse(false);
    // The quiz lesson is followed by the activity: Next, and the header has the course link.
    $html = $this->actingAs($c['student'])->get(route('student.quiz.take', $c['quiz']))->assertOk()->getContent();

    expect($html)->toContain('Submit Quiz')
        ->toContain('data-test="lesson-nav-next"')
        ->toContain('Previous: Lesson 1: Basics')
        ->not->toContain('data-test="lesson-nav-course"')
        ->not->toContain('data-test="lesson-nav-finish"');
});

test('on the last item the navigation has one "Back to course" instead of Next, and the header has none', function () {
    $c = sbcCourse(true);
    $html = $this->actingAs($c['student'])->get(route('student.quiz.take', $c['finalQuiz']))->assertOk()->getContent();

    expect(substr_count($html, 'data-test="lesson-nav-finish"'))->toBe(1)
        ->and($html)->not->toContain('data-test="lesson-nav-next"')
        ->and(sbcCount($html))->toBe(1);
});

test('a standalone assignment shows one "Back to course"', function () {
    $teacher = pathwiseApprovedTeacher();
    $student = pathwiseUser('student');
    $course = pathwiseCourse($teacher, ['status' => 'published']);
    Enrollment::create(['course_id' => $course->id, 'student_id' => $student->id, 'status' => 'active', 'enrolled_at' => now(), 'progress_percentage' => 0]);
    $assignment = Assignment::create(['course_id' => $course->id, 'title' => 'Essay', 'description' => 'Write.',
        'submission_type' => 'essay', 'answer_format' => 'either', 'max_score' => 100, 'is_published' => true]);

    $html = $this->actingAs($student)->get(route('student.assignments.show', $assignment))->assertOk()->getContent();

    expect(sbcCount($html))->toBe(1);
});
