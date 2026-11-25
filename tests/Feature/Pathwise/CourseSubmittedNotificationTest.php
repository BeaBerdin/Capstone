<?php

use App\Models\Department;
use App\Models\Lesson;
use App\Models\User;
use App\Notifications\Channels\SafeMailChannel;
use App\Notifications\CourseSubmittedForApproval;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;

/*
| A teacher submits (or resubmits) a course: the Administrator(s) of the
| teacher's department get an in-app notification and one email; with no
| department or no Administrator, the Super Admin (EDP) does instead.
| Mail is faked (Notification::fake) - no real email is sent.
*/

beforeEach(function () {
    $this->computing = Department::create(['name' => 'College of Computer Studies', 'code' => 'CCS']);
    $this->nursing = Department::create(['name' => 'College of Nursing']);

    $this->superAdmin = pathwiseUser('super_admin', ['email' => 'edp@school.edu.ph']);
    $this->dean = pathwiseUser('admin', ['name' => 'Dean Villanueva', 'email' => 'dean@school.edu.ph', 'department_id' => $this->computing->id]);
    $this->otherDean = pathwiseUser('admin', ['email' => 'nursing.dean@school.edu.ph', 'department_id' => $this->nursing->id]);
    $this->teacher = pathwiseApprovedTeacher(['name' => 'Maria Santos', 'department_id' => $this->computing->id]);
});

function submittableCourse(User $teacher, array $attributes = []): App\Models\Course
{
    $course = pathwiseCourse($teacher, array_merge(['title' => 'Web Basics'], $attributes));

    Lesson::create([
        'course_id' => $course->id,
        'title' => 'Lesson 1',
        'content' => 'Lesson content',
        'lesson_type' => 'text',
        'lesson_order' => 1,
        'duration_minutes' => 30,
        'is_preview' => false,
        'is_published' => true,
    ]);

    return $course;
}

function realMailConfigured(): void
{
    config(['mail.default' => 'smtp', 'services.pathwise.edp_notification_email' => null]);
}

test('submitting notifies only the Administrator of the teacher\'s department, in-app and by one email', function () {
    Notification::fake();
    realMailConfigured();
    $course = submittableCourse($this->teacher);

    $this->actingAs($this->teacher)
        ->post(route('teacher.courses.submit', $course))
        ->assertSessionHas('success', 'Course submitted for approval successfully.');

    Notification::assertSentToTimes($this->dean, CourseSubmittedForApproval::class, 1);
    Notification::assertSentTo($this->dean, CourseSubmittedForApproval::class, function ($notification, array $channels) use ($course) {
        return $channels === ['database', SafeMailChannel::class]
            && $notification->courseId === $course->id
            && $notification->toArray($this->dean)['message'] === 'Maria Santos submitted Web Basics for approval.';
    });

    Notification::assertNotSentTo($this->otherDean, CourseSubmittedForApproval::class);
    Notification::assertNotSentTo($this->superAdmin, CourseSubmittedForApproval::class);
    Notification::assertNotSentTo($this->teacher, CourseSubmittedForApproval::class);
    Notification::assertSentOnDemandTimes(CourseSubmittedForApproval::class, 0);
});

test('every Administrator of the department is notified, but not inactive ones', function () {
    Notification::fake();
    $secondDean = pathwiseUser('admin', ['department_id' => $this->computing->id]);
    $inactiveDean = pathwiseUser('admin', ['department_id' => $this->computing->id, 'is_active' => false]);

    $this->actingAs($this->teacher)->post(route('teacher.courses.submit', submittableCourse($this->teacher)));

    Notification::assertSentToTimes($this->dean, CourseSubmittedForApproval::class, 1);
    Notification::assertSentToTimes($secondDean, CourseSubmittedForApproval::class, 1);
    Notification::assertNotSentTo($inactiveDean, CourseSubmittedForApproval::class);
    Notification::assertNotSentTo($this->superAdmin, CourseSubmittedForApproval::class);
});

test('a teacher with no department notifies the Super Admin instead', function () {
    Notification::fake();
    realMailConfigured();
    $teacher = pathwiseApprovedTeacher(['name' => 'Noel Cruz']);

    $this->actingAs($teacher)
        ->post(route('teacher.courses.submit', submittableCourse($teacher)))
        ->assertSessionHas('success')
        ->assertSessionHas('warning');

    Notification::assertSentTo($this->superAdmin, CourseSubmittedForApproval::class, fn ($n, array $channels) => $channels === ['database', SafeMailChannel::class]);
    Notification::assertNotSentTo($this->dean, CourseSubmittedForApproval::class);
    Notification::assertNotSentTo($this->otherDean, CourseSubmittedForApproval::class);
});

test('a department with no Administrator notifies the Super Admin instead', function () {
    Notification::fake();
    $empty = Department::create(['name' => 'College of Education']);
    $teacher = pathwiseApprovedTeacher(['department_id' => $empty->id]);

    $this->actingAs($teacher)->post(route('teacher.courses.submit', submittableCourse($teacher)));

    Notification::assertSentToTimes($this->superAdmin, CourseSubmittedForApproval::class, 1);
    Notification::assertNotSentTo($this->dean, CourseSubmittedForApproval::class);
    Notification::assertNotSentTo($this->otherDean, CourseSubmittedForApproval::class);
});

test('with an EDP mailbox configured, the Super Admin fallback sends one email to the mailbox only', function () {
    Notification::fake();
    config(['mail.default' => 'smtp', 'services.pathwise.edp_notification_email' => 'edp-office@school.edu.ph']);
    $teacher = pathwiseApprovedTeacher();

    $this->actingAs($teacher)->post(route('teacher.courses.submit', submittableCourse($teacher)));

    Notification::assertSentTo($this->superAdmin, CourseSubmittedForApproval::class, fn ($n, array $channels) => $channels === ['database']);
    Notification::assertSentOnDemandTimes(CourseSubmittedForApproval::class, 1);
    Notification::assertSentOnDemand(
        CourseSubmittedForApproval::class,
        fn ($n, array $channels, AnonymousNotifiable $notifiable) => $channels === [SafeMailChannel::class]
            && $notifiable->routes['mail'] === ['edp-office@school.edu.ph']
    );
});

test('no email is attempted when mail is not configured; the in-app notification is still saved', function () {
    Notification::fake();
    config(['mail.default' => 'array']);

    $this->actingAs($this->teacher)->post(route('teacher.courses.submit', submittableCourse($this->teacher)));

    Notification::assertSentTo($this->dean, CourseSubmittedForApproval::class, fn ($n, array $channels) => $channels === ['database']);
});

test('an undeliverable address gets no email', function () {
    Notification::fake();
    realMailConfigured();
    $this->dean->update(['email' => 'dean@pathwise.test']);

    $this->actingAs($this->teacher)->post(route('teacher.courses.submit', submittableCourse($this->teacher)));

    Notification::assertSentTo($this->dean, CourseSubmittedForApproval::class, fn ($n, array $channels) => $channels === ['database']);
});

test('a second submit of the same course sends nothing more', function () {
    Notification::fake();
    $course = submittableCourse($this->teacher);

    $this->actingAs($this->teacher)->post(route('teacher.courses.submit', $course));
    $this->actingAs($this->teacher)
        ->post(route('teacher.courses.submit', $course))
        ->assertSessionHas('error', 'This course cannot be submitted for approval in its current status.');

    Notification::assertSentToTimes($this->dean, CourseSubmittedForApproval::class, 1);
});

test('a refused submission notifies no one', function () {
    Notification::fake();
    $course = pathwiseCourse($this->teacher);

    $this->actingAs($this->teacher)
        ->post(route('teacher.courses.submit', $course))
        ->assertSessionHas('error');

    expect($course->fresh()->status)->toBe('draft');
    Notification::assertNothingSent();
});

test('resubmitting after Return for Revision notifies again with "resubmitted"', function () {
    $course = submittableCourse($this->teacher);

    $this->actingAs($this->teacher)->post(route('teacher.courses.submit', $course));
    $this->actingAs($this->dean)
        ->post(route('courses.reject', $course), ['remarks' => 'Please add learning objectives.'])
        ->assertSessionHas('success');
    expect($course->fresh()->status)->toBe('rejected');

    $this->actingAs($this->teacher)
        ->post(route('teacher.courses.submit', $course))
        ->assertSessionHas('success');

    $messages = $this->dean->fresh()->notifications()
        ->where('type', CourseSubmittedForApproval::class)
        ->get()
        ->sortBy('created_at')
        ->pluck('data.message')
        ->values()
        ->all();

    expect($course->fresh()->status)->toBe('pending')
        ->and($messages)->toHaveCount(2)
        ->and($messages)->toContain('Maria Santos submitted Web Basics for approval.')
        ->and($messages)->toContain('Maria Santos resubmitted Web Basics for approval.');
    expect($this->otherDean->fresh()->notifications()->count())->toBe(0);
});

test('the bell notification is unread until opened, then opens the course\'s review card', function () {
    $course = submittableCourse($this->teacher);
    $this->actingAs($this->teacher)->post(route('teacher.courses.submit', $course));

    $notification = $this->dean->fresh()->unreadNotifications()->first();
    expect($notification)->not->toBeNull()
        ->and($notification->data['type'])->toBe('course_submitted')
        ->and($notification->data['title'])->toBe('Course submitted for approval');

    $this->actingAs($this->dean)
        ->get(route('admin.dashboard'))
        ->assertSee('Maria Santos submitted Web Basics for approval.');

    $this->actingAs($this->dean)
        ->post(route('notifications.read', $notification->id))
        ->assertRedirect(route('courses.index', ['review' => $course->id]).'#course-'.$course->id);

    expect($notification->fresh()->read_at)->not->toBeNull();

    $this->actingAs($this->dean)
        ->get(route('courses.index', ['review' => $course->id]))
        ->assertOk()
        ->assertSee('id="course-'.$course->id.'"', false)
        ->assertSee('data-review-target', false)
        ->assertSee(route('courses.approve', $course), false)
        ->assertSee(route('courses.reject', $course), false);
});

test('the Super Admin\'s bell notification opens the same review card', function () {
    $teacher = pathwiseApprovedTeacher();
    $course = submittableCourse($teacher);
    $this->actingAs($teacher)->post(route('teacher.courses.submit', $course));

    $notification = $this->superAdmin->fresh()->unreadNotifications()->firstOrFail();

    $this->actingAs($this->superAdmin)
        ->post(route('notifications.read', $notification->id))
        ->assertRedirect(route('courses.index', ['review' => $course->id]).'#course-'.$course->id);
});

test('the email has the course title, teacher name and a link to the review page', function () {
    $notification = new CourseSubmittedForApproval(42, 'Web Basics', 'Maria Santos');
    $mail = $notification->toMail($this->dean);
    $html = (string) $mail->render();

    expect($mail->subject)->toBe('PathWise - Course submitted for approval: Web Basics')
        ->and($html)->toContain('Maria Santos submitted Web Basics for approval.')
        ->and($html)->toContain('Course: Web Basics')
        ->and($html)->toContain('Teacher: Maria Santos')
        ->and($html)->toContain(e(route('courses.index', ['review' => 42]).'#course-42'));

    $resubmitted = (new CourseSubmittedForApproval(42, 'Web Basics', 'Maria Santos', resubmission: true))->toMail($this->dean);
    expect($resubmitted->subject)->toBe('PathWise - Course resubmitted for approval: Web Basics');
});

test('approving and returning a course still notify only the teacher', function () {
    $course = submittableCourse($this->teacher);
    $this->actingAs($this->teacher)->post(route('teacher.courses.submit', $course));
    $deanCount = $this->dean->fresh()->notifications()->count();

    $this->actingAs($this->dean)->post(route('courses.approve', $course))->assertSessionHas('success');

    expect($course->fresh()->status)->toBe('published')
        ->and($this->dean->fresh()->notifications()->count())->toBe($deanCount)
        ->and($this->teacher->fresh()->notifications()->where('data->status', 'published')->count())->toBe(1);
});

test('if the bell notification cannot be saved, it is logged and the teacher still sees the normal success message', function () {
    Illuminate\Support\Facades\Log::spy();
    Illuminate\Notifications\DatabaseNotification::creating(function () {
        throw new RuntimeException('notifications table unavailable');
    });
    $course = submittableCourse($this->teacher);

    $this->actingAs($this->teacher)
        ->post(route('teacher.courses.submit', $course))
        ->assertRedirect(route('teacher.my-courses'))
        ->assertSessionHas('success', 'Course submitted for approval successfully.')
        ->assertSessionMissing('error');

    expect($course->fresh()->status)->toBe('pending');
    Illuminate\Support\Facades\Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context) => $message === 'PATHWISE could not notify a reviewer about a submitted course.'
            && $context['course_id'] === $course->id
            && $context['reviewer_id'] === $this->dean->id
            && str_contains($context['error'], 'notifications table unavailable'))
        ->once();
});
