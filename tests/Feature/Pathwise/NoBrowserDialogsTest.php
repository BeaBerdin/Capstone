<?php

use App\Models\Enrollment;
use App\Models\Quiz;
use App\Models\QuizQuestion;
use Illuminate\Support\Facades\File;

/*
| Panel revision: no browser alert(), confirm() or prompt() boxes anywhere.
| Every confirmation uses the PathWise modal (resources/js/dialogs.js).
*/

test('no view or script calls the browser alert, confirm or prompt boxes', function () {
    $files = collect(File::allFiles(resource_path('views')))
        ->merge(File::allFiles(resource_path('js')))
        ->merge(File::allFiles(app_path()))
        ->filter(fn ($file) => preg_match('/\.(php|js|ts)$/', $file->getFilename()))
        ->reject(fn ($file) => $file->getRealPath() === realpath(resource_path('js/dialogs.js')));

    $found = [];
    foreach ($files as $file) {
        foreach (preg_split('/\R/', $file->getContents()) as $number => $line) {
            // A bare or window. call; pwDialog.confirm(...) and Foo::confirm(...) are ours.
            if (preg_match('/(?<![\w.$:>])(?<!function )(?:window\.)?(alert|confirm|prompt)\s*\(/', $line)
                || str_contains($line, 'wire:confirm')) {
                $found[] = $file->getRelativePathname().':'.($number + 1).': '.trim($line);
            }
        }
    }

    expect($found)->toBe([]);
});

test('the PathWise dialog script is loaded on every app page', function () {
    expect(File::get(resource_path('js/app.js')))->toContain("import './dialogs';")
        ->and(File::get(resource_path('views/partials/head.blade.php')))->toContain('resources/js/app.js');
});

test('delete and approval actions use the PathWise confirmation markup', function () {
    $admin = pathwiseUser('super_admin');

    $this->actingAs($admin)->get(route('users.index'))->assertOk()
        ->assertDontSee('return confirm(', false);

    $teacher = pathwiseApprovedTeacher();
    $course = pathwiseCourse($teacher, ['status' => 'draft']);
    $this->actingAs($teacher)->get(route('teacher.my-courses'))->assertOk()
        ->assertSee('data-confirm="Are you sure you want to delete this course? This action cannot be undone."', false)
        ->assertSee('data-confirm-tone="danger"', false);
});

test('submitting a quiz opens the PathWise review modal instead of a browser box', function () {
    $teacher = pathwiseApprovedTeacher();
    $student = pathwiseUser('student');
    $course = pathwiseCourse($teacher, ['status' => 'published']);
    Enrollment::create(['student_id' => $student->id, 'course_id' => $course->id, 'status' => 'active',
        'enrolled_at' => now(), 'progress_percentage' => 0]);
    $quiz = Quiz::create(['course_id' => $course->id, 'title' => 'Review Quiz', 'passing_score' => 50,
        'is_published' => true, 'grading_method' => 'highest', 'questions_per_page' => 5]);
    QuizQuestion::create(['quiz_id' => $quiz->id, 'question' => 'Q?', 'option_a' => 'a', 'option_b' => 'b',
        'correct_answer' => 'A', 'points' => 1]);

    $this->actingAs($student)->get(route('student.quiz.take', $quiz))->assertOk()
        ->assertSee('window.pwDialog.confirm(message', false)
        ->assertSee('Keep answering')
        ->assertDontSee('Submit anyway?');
});
