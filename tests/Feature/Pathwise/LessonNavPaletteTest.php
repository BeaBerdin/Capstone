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

/*
| Off-palette buttons on the other student pages (course page, course
| details, marketplace, learning paths, certificate links): purple primary
| or white outlined. Red stays only for the destructive "Delete my review".
*/

/** Every <a>/<button> in the student views whose classes use a non-PathWise colour. */
function lnpOffPaletteButtons(): array
{
    $found = [];
    $files = array_merge(glob(resource_path('views/Student/*.blade.php')), glob(resource_path('views/Student/*/*.blade.php')));
    foreach ($files as $file) {
        $source = file_get_contents($file);
        preg_match_all('#<(a|button)\b([^>]*)>(.{0,400})#s', $source, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($matches as $m) {
            if (! preg_match('/\b(bg|border|text)-(emerald|green|red|rose|amber|yellow|blue|sky|orange|indigo|teal|cyan|lime|pink|fuchsia)-\d/', $m[2][0])) {
                continue;
            }
            $label = trim(preg_replace('/\s+/', ' ', strip_tags(explode('</', $m[3][0])[0])));
            $found[] = str_replace(resource_path('views/'), '', $file).':'.(substr_count(substr($source, 0, $m[0][1]), "\n") + 1).' '.$label;
        }
    }

    return $found;
}

test('student pages have no off-palette buttons except the red "Delete my review"', function () {
    $offPalette = lnpOffPaletteButtons();

    expect($offPalette)->toHaveCount(1)
        ->and($offPalette[0])->toContain('course-reviews.blade.php')->toContain('Delete my review');
});

test('the named buttons use the purple primary or white outlined style', function () {
    $view = fn (string $path) => file_get_contents(resource_path('views/Student/'.$path));

    // Final quiz: Retake is the purple primary link; No Attempts Left is grey and not a link.
    expect($view('learn-course.blade.php'))->toMatch('#data-test="final-quiz-no-attempts"#')
        ->not->toContain("'bg-red-600 hover:bg-red-700'");
    expect($view('course-show.blade.php'))->toMatch('#bg-violet-600[^"]*"\s*>\s*View Transaction#s');
    expect($view('marketplace.blade.php'))
        ->toMatch('#class="sad-btn-primary[^"]*bg-violet-600[^"]*" data-test="continue-payment"#')
        ->toMatch('#class="[^"]*border-slate-200 bg-white[^"]*" data-test="check-payment-status"#');
    expect($view('learning-paths/show.blade.php'))->toMatch('#border-slate-200 bg-white[^"]*"\s*>\s*Review Course#s');
    expect($view('partials/certificate-status.blade.php'))->toMatch('#bg-violet-600[^"]*"\s*data-certificate-link#s');
});

test('a failed final quiz with attempts left shows a purple Retake link; with none, a grey label that is not a link', function (int $maxAttempts) {
    $teacher = pathwiseApprovedTeacher();
    $student = pathwiseUser('student');
    $course = pathwiseCourse($teacher, ['status' => 'published']);
    Enrollment::create(['course_id' => $course->id, 'student_id' => $student->id, 'status' => 'active', 'enrolled_at' => now(), 'progress_percentage' => 0]);
    $lesson = Lesson::create(['course_id' => $course->id, 'title' => 'Intro', 'content' => 'x', 'lesson_type' => 'text',
        'lesson_order' => 1, 'is_preview' => false, 'is_published' => true]);
    \App\Models\LessonProgress::create(['student_id' => $student->id, 'lesson_id' => $lesson->id, 'status' => 'completed', 'completed_at' => now()]);
    $final = Quiz::create(['course_id' => $course->id, 'lesson_id' => null, 'title' => 'Final', 'passing_score' => 75,
        'is_published' => true, 'grading_method' => 'highest', 'questions_per_page' => 5, 'max_attempts' => $maxAttempts]);
    QuizQuestion::create(['quiz_id' => $final->id, 'question' => 'Q?', 'option_a' => 'A', 'option_b' => 'B', 'correct_answer' => 'A', 'points' => 1]);
    \App\Models\QuizResult::create(['student_id' => $student->id, 'quiz_id' => $final->id, 'score' => 0, 'total_items' => 1,
        'percentage' => 0, 'remarks' => 'failed', 'attempt_number' => 1, 'completed_at' => now()]);

    $html = $this->actingAs($student)->get(route('student.learn.course', $course))->assertOk()->getContent();

    if ($maxAttempts > 1) {
        expect(lnpClass($html, 'final-quiz-button'))->toContain('bg-violet-600')->not->toContain('red')
            ->and($html)->toContain('Retake Final Quiz')
            ->not->toContain('data-test="final-quiz-no-attempts"');
    } else {
        expect(lnpClass($html, 'final-quiz-no-attempts'))->toContain('bg-slate-100')->toContain('cursor-not-allowed')
            ->and($html)->toMatch('#<span[^>]*data-test="final-quiz-no-attempts"#')
            ->not->toContain('data-test="final-quiz-button"');
    }
})->with(['attempts left' => 3, 'no attempts left' => 1]);

test('a quiz lesson with no attempts left shows the grey "No Attempts Left" label on the course page, not a link', function (int $maxAttempts) {
    $teacher = pathwiseApprovedTeacher();
    $student = pathwiseUser('student');
    $course = pathwiseCourse($teacher, ['status' => 'published']);
    Enrollment::create(['course_id' => $course->id, 'student_id' => $student->id, 'status' => 'active', 'enrolled_at' => now(), 'progress_percentage' => 0]);
    $lesson = Lesson::create(['course_id' => $course->id, 'title' => 'Checkpoint', 'content' => 'x', 'lesson_type' => 'quiz',
        'lesson_order' => 1, 'is_preview' => false, 'is_published' => true]);
    $quiz = Quiz::create(['course_id' => $course->id, 'lesson_id' => $lesson->id, 'title' => 'Checkpoint', 'passing_score' => 75,
        'is_published' => true, 'grading_method' => 'highest', 'questions_per_page' => 5, 'max_attempts' => $maxAttempts]);
    QuizQuestion::create(['quiz_id' => $quiz->id, 'question' => 'Q?', 'option_a' => 'A', 'option_b' => 'B', 'correct_answer' => 'A', 'points' => 1]);
    \App\Models\QuizResult::create(['student_id' => $student->id, 'quiz_id' => $quiz->id, 'score' => 0, 'total_items' => 1,
        'percentage' => 0, 'remarks' => 'failed', 'attempt_number' => 1, 'completed_at' => now()]);

    $html = $this->actingAs($student)->get(route('student.learn.course', $course))->assertOk()->getContent();

    if ($maxAttempts > 1) {
        expect($html)->toContain('Retake Quiz')->not->toContain('data-test="lesson-quiz-no-attempts"');
    } else {
        expect(lnpClass($html, 'lesson-quiz-no-attempts'))->toContain('bg-slate-100')->toContain('cursor-not-allowed')
            ->and($html)->toMatch('#<span[^>]*data-test="lesson-quiz-no-attempts"#')
            ->not->toMatch('#<a\b[^>]*>\s*No Attempts Left#');
    }
})->with(['attempts left' => 3, 'no attempts left' => 1]);
