<?php

use App\Models\Quiz;
use Illuminate\Support\Facades\Notification;

/*
| Regression (production, Dec 2026): the Admin / Super Admin quiz form failed
| with "The is published field must be true or false." when "Published" was
| checked, because the checkbox had no value and the browser sent "on".
*/

beforeEach(function () {
    $this->withoutVite();
    Notification::fake();
});

function apcPayload(int $courseId, array $overrides = []): array
{
    return array_replace([
        'course_id' => $courseId,
        'lesson_id' => null,
        'title' => 'Checkbox Quiz',
        'description' => '',
        'passing_score' => 75,
        'time_limit_minutes' => 15,
        'questions_per_page' => 5,
        'max_attempts' => '',
        'grading_method' => 'highest',
        'timeout_behavior' => 'auto_submit',
    ], $overrides);
}

test('the Published checkbox sends 1 and is checked for a new quiz', function () {
    $course = pathwiseCourse(pathwiseApprovedTeacher());

    $this->actingAs(pathwiseUser('super_admin'))->get(route('quizzes.create'))->assertOk()
        ->assertSee('name="is_published" value="1"', false);
});

test('create: checked saves as published, unchecked saves as draft, with and without a time limit', function (mixed $checkbox, bool $expected, ?int $limit) {
    $course = pathwiseCourse(pathwiseApprovedTeacher());
    $payload = apcPayload($course->id, ['time_limit_minutes' => $limit]);
    if ($checkbox !== null) {
        $payload['is_published'] = $checkbox;
    }

    $this->actingAs(pathwiseUser('super_admin'))->post(route('quizzes.store'), $payload)
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('quizzes.index'));

    $quiz = Quiz::where('title', 'Checkbox Quiz')->sole();
    expect((bool) $quiz->is_published)->toBe($expected)
        ->and($quiz->timeLimitMinutes())->toBe($limit);
})->with([
    'checked, browser "on", timed' => ['on', true, 15],
    'checked, browser "on", untimed' => ['on', true, null],
    'checked, value 1, timed' => ['1', true, 15],
    'unchecked (not sent), timed' => [null, false, 15],
    'unchecked (not sent), untimed' => [null, false, null],
]);

test('edit: checking and unchecking Published saves each time (Admin of the department too)', function () {
    $department = App\Models\Department::create(['name' => 'Computing']);
    $course = pathwiseCourse(pathwiseApprovedTeacher(['department_id' => $department->id]));
    $admin = pathwiseUser('admin', ['department_id' => $department->id]);
    $quiz = Quiz::create(['course_id' => $course->id, 'title' => 'Checkbox Quiz', 'passing_score' => 75,
        'questions_per_page' => 5, 'grading_method' => 'highest', 'is_published' => false]);

    $this->actingAs($admin)->put(route('quizzes.update', $quiz), apcPayload($course->id, ['is_published' => 'on']))
        ->assertSessionHasNoErrors()->assertRedirect(route('quizzes.index'));
    expect((bool) $quiz->fresh()->is_published)->toBeTrue();

    $this->actingAs($admin)->put(route('quizzes.update', $quiz), apcPayload($course->id, ['time_limit_minutes' => null]))
        ->assertSessionHasNoErrors()->assertRedirect(route('quizzes.index'));
    expect((bool) $quiz->fresh()->is_published)->toBeFalse();

    $this->actingAs($admin)->put(route('quizzes.update', $quiz), apcPayload($course->id, ['is_published' => '1']))
        ->assertSessionHasNoErrors();
    expect((bool) $quiz->fresh()->is_published)->toBeTrue();
});

test('a value that is not a boolean is still refused', function () {
    $course = pathwiseCourse(pathwiseApprovedTeacher());

    $this->actingAs(pathwiseUser('super_admin'))
        ->post(route('quizzes.store'), apcPayload($course->id, ['is_published' => ['x']]))
        ->assertSessionHasErrors('is_published');
});
