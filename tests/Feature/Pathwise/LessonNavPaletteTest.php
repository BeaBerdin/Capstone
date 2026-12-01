<?php

use App\Models\Enrollment;
use App\Models\Lesson;
use App\Models\Quiz;
use App\Models\QuizQuestion;
use Illuminate\Support\Facades\Notification;

/*
| Team UI fix: lesson navigation buttons use only the PathWise palette
| (purple primary / white outlined secondary, never green), and the quiz
| card puts "Submit Quiz" on the right.
*/

beforeEach(function () {
    $this->withoutVite();
    Notification::fake();
});

/** The <nav data-test="lesson-nav"> markup of a page. */
function lnpNav(string $html): string
{
    preg_match('#<nav[^>]*data-test="lesson-nav".*?</nav>#s', $html, $m);

    return $m[0] ?? '';
}

/** class attribute of the element carrying data-test="$test". */
function lnpClass(string $html, string $test): string
{
    preg_match('#<[a-z]+\b(?=[^>]*data-test="'.$test.'")[^>]*class="([^"]*)"#s', $html, $m);

    return $m[1] ?? '';
}

function lnpCourse(): array
{
    $teacher = pathwiseApprovedTeacher();
    $student = pathwiseUser('student');
    $course = pathwiseCourse($teacher, ['status' => 'published']);
    Enrollment::create(['course_id' => $course->id, 'student_id' => $student->id, 'status' => 'active', 'enrolled_at' => now(), 'progress_percentage' => 0]);
    $only = Lesson::create(['course_id' => $course->id, 'title' => 'Only lesson', 'content' => 'Body', 'lesson_type' => 'quiz',
        'lesson_order' => 1, 'is_preview' => false, 'is_published' => true]);
    $quiz = Quiz::create(['course_id' => $course->id, 'lesson_id' => $only->id, 'title' => 'Only quiz',
        'passing_score' => 50, 'is_published' => true, 'grading_method' => 'highest', 'questions_per_page' => 5]);
    QuizQuestion::create(['quiz_id' => $quiz->id, 'question' => 'Q?', 'option_a' => 'A', 'option_b' => 'B', 'correct_answer' => 'A', 'points' => 1]);

    return [$student, $quiz];
}

test('the last item\'s "Back to course" is the purple primary button, never green', function () {
    [$student, $quiz] = lnpCourse();
    $html = $this->actingAs($student)->get(route('student.quiz.take', $quiz))->assertOk()->getContent();

    expect(lnpClass($html, 'lesson-nav-finish'))->toContain('bg-violet-600')
        ->and(lnpNav($html))->not->toBe('')
        ->and(lnpNav($html))->not->toMatch('/\b(bg|text|border)-(emerald|green)-/');
});

test('the lesson navigation uses no off-palette colours', function () {
    $nav = file_get_contents(resource_path('views/Student/partials/lesson-nav.blade.php'));

    expect($nav)->not->toMatch('/\b(bg|text|border)-(emerald|green|orange|amber|blue|red|rose)-/');
});

test('"Submit Quiz" is the last (right-hand) button of the quiz card', function () {
    [$student, $quiz] = lnpCourse();
    $html = $this->actingAs($student)->get(route('student.quiz.take', $quiz))->assertOk()->getContent();

    preg_match('#<div[^>]*data-test="quiz-submit-bar"[^>]*>(.*?)</div>#s', $html, $bar);
    expect($bar)->not->toBeEmpty()
        ->and($bar[0])->toContain('sm:justify-end')
        ->and(trim(strip_tags(substr($bar[1], strrpos($bar[1], '<button')))))->toBe('Submit Quiz');
});
