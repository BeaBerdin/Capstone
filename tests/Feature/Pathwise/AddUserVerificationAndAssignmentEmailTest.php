<?php

use App\Models\Department;
use App\Models\StudentApplication;
use App\Models\User;
use App\Notifications\Channels\SafeMailChannel;
use App\Notifications\DepartmentAdministratorAssigned;
use Illuminate\Support\Facades\Notification;

/*
| A. Accounts the Super Admin creates with Add User: Administrator and Super
|    Admin accounts are email-verified at once. Students verify their own
|    email (link sent on creation, no Study Load; decision 2026-11-27).
|    Teacher accounts stay unverified and go through the teacher review
|    (the approval email carries the verification link).
| B. Assigning an Administrator to a department sends one plain
|    informational email (no buttons or links); teachers get none.
| Mail is faked (Notification::fake) - no real email is sent.
*/

beforeEach(function () {
    $this->edp = pathwiseUser('super_admin', ['email' => 'edp@school.edu.ph']);
    foreach (['admin', 'teacher', 'student'] as $role) {
        App\Models\Role::firstOrCreate(['name' => $role]);
    }
});

function addUserAs(User $edp, string $role, string $email, array $extra = [])
{
    return test()->actingAs($edp)->post(route('users.store'), array_merge([
        'first_name' => 'New',
        'last_name' => 'Account',
        'email' => $email,
        'password' => 'Password123!',
        'password_confirmation' => 'Password123!',
        'role' => $role,
    ], $extra));
}

test('Add User verifies Administrator and Super Admin accounts at once', function (string $role) {
    Notification::fake();

    addUserAs($this->edp, $role, $role.'@school.edu.ph')
        ->assertRedirect(route('users.index'))
        ->assertSessionHasNoErrors();

    $user = User::where('email', $role.'@school.edu.ph')->firstOrFail();

    expect($user->hasRole($role))->toBeTrue()
        ->and($user->hasVerifiedEmail())->toBeTrue()
        ->and($user->is_active)->toBeTrue()
        ->and($user->awaitingApproval())->toBeFalse();
    Notification::assertNotSentTo($user, Illuminate\Auth\Notifications\VerifyEmail::class);
})->with(['admin', 'super_admin']);

test('Add User leaves a student unverified, sends the verification email, and asks for no Study Load', function () {
    Notification::fake();

    addUserAs($this->edp, 'student', 'student@school.edu.ph')
        ->assertRedirect(route('users.index'))
        ->assertSessionHasNoErrors()
        ->assertSessionHas('success', 'Student account for New Account created. A verification email was sent to student@school.edu.ph.');

    $student = User::where('email', 'student@school.edu.ph')->firstOrFail();

    expect($student->hasRole('student'))->toBeTrue()
        ->and($student->hasVerifiedEmail())->toBeFalse()
        ->and($student->awaitingApproval())->toBeFalse()
        ->and(StudentApplication::where('user_id', $student->id)->exists())->toBeFalse();
    Notification::assertSentToTimes($student, Illuminate\Auth\Notifications\VerifyEmail::class, 1);

    // Until verified, the student is sent to the verification page.
    $this->actingAs($student)->get(route('dashboard'))->assertRedirect(route('verification.notice'));
});

test('a student created with Add User can resend the email, verify it, or be marked verified', function () {
    Notification::fake();
    addUserAs($this->edp, 'student', 'student@school.edu.ph');
    $student = User::where('email', 'student@school.edu.ph')->firstOrFail();

    // Resend verification email.
    $this->actingAs($student)
        ->from(route('verification.notice'))
        ->post(route('verification.send'))
        ->assertSessionHas('status', 'verification-link-sent');
    Notification::assertSentToTimes($student, Illuminate\Auth\Notifications\VerifyEmail::class, 2);

    // Mark verified by the Super Admin (Case-030).
    $this->actingAs($this->edp)
        ->patch(route('users.verify-email', $student))
        ->assertSessionHas('success');
    expect($student->fresh()->hasVerifiedEmail())->toBeTrue();
});

test('if the student\'s verification email cannot be sent, the account is still created with a message', function () {
    config(['mail.default' => 'no-such-mailer']);

    addUserAs($this->edp, 'student', 'student@school.edu.ph')
        ->assertRedirect(route('users.index'))
        ->assertSessionHas('success', 'Student account for New Account created.')
        ->assertSessionHas('error');

    expect(User::where('email', 'student@school.edu.ph')->firstOrFail()->hasVerifiedEmail())->toBeFalse();
});

test('Add User keeps teacher accounts unverified and in the teacher application review', function () {
    addUserAs($this->edp, 'teacher', 'teacher@school.edu.ph')
        ->assertRedirect(route('users.index'))
        ->assertSessionHas('success', 'Teacher account created. Review the registration in Applications before the teacher verifies their email.');

    $teacher = User::where('email', 'teacher@school.edu.ph')->firstOrFail();
    $review = StudentApplication::where('user_id', $teacher->id)->latest('id')->firstOrFail();

    expect($teacher->hasVerifiedEmail())->toBeFalse()
        ->and($teacher->awaitingTeacherApproval())->toBeTrue()
        ->and($review->review_origin)->toBe('edp_created')
        ->and($review->status)->toBe(StudentApplication::PENDING);
});

test('self-registration still requires email verification', function (string $role) {
    Notification::fake();
    fakeFileDisks();
    auth()->logout();

    $this->post(route('register.store'), [
        'first_name' => 'Self',
        'last_name' => 'Registered',
        'email' => 'self.'.$role.'@school.edu.ph',
        'password' => 'password',
        'password_confirmation' => 'password',
        'role' => $role,
        ...($role === 'student'
            ? ['study_load' => Illuminate\Http\UploadedFile::fake()->create('study-load.pdf', 200, 'application/pdf')]
            : ['teacher_id' => teacherIdUpload()]),
    ])->assertSessionHasNoErrors();

    $user = User::where('email', 'self.'.$role.'@school.edu.ph')->firstOrFail();

    expect($user->hasVerifiedEmail())->toBeFalse();
})->with(['student', 'teacher']);

test('an unverified account is still sent to the verification notice', function () {
    $unverified = pathwiseUser('admin', ['email_verified_at' => null]);

    $this->actingAs($unverified)->get(route('admin.dashboard'))->assertRedirect(route('verification.notice'));
});

describe('department assignment email', function () {
    beforeEach(function () {
        config(['mail.default' => 'smtp']);
        $this->computing = Department::create(['name' => 'College of Computer Studies', 'code' => 'CCS']);
    });

    test('assigning an Administrator sends one plain email', function () {
        Notification::fake();
        $admin = pathwiseUser('admin', ['email' => 'dean@school.edu.ph']);

        $this->actingAs($this->edp)
            ->post(route('departments.assign.store'), ['user_id' => $admin->id, 'department_id' => $this->computing->id])
            ->assertSessionHas('success', 'Department assigned successfully.');

        Notification::assertSentToTimes($admin, DepartmentAdministratorAssigned::class, 1);
        Notification::assertSentTo($admin, DepartmentAdministratorAssigned::class, function ($n, array $channels) {
            return $channels === [SafeMailChannel::class]
                && $n->message() === 'You have been assigned as the Administrator of College of Computer Studies on PathWise.';
        });
        expect($admin->fresh()->department_id)->toBe($this->computing->id);
    });

    test('the email has the message and no buttons or links', function () {
        $admin = pathwiseUser('admin', ['name' => 'Dean Villanueva']);
        $mail = (new DepartmentAdministratorAssigned('College of Computer Studies'))->toMail($admin);
        $html = (string) $mail->render();

        expect($mail->subject)->toBe('PathWise - Department assignment: College of Computer Studies')
            ->and($html)->toContain('You have been assigned as the Administrator of College of Computer Studies on PathWise.')
            ->and($html)->not->toContain('<a ')
            ->and($html)->not->toContain('href=')
            ->and($mail->actionUrl)->toBeNull();
    });

    test('a refused second assignment sends no second email', function () {
        Notification::fake();
        $nursing = Department::create(['name' => 'College of Nursing']);
        $admin = pathwiseUser('admin', ['email' => 'dean@school.edu.ph']);

        $this->actingAs($this->edp)->post(route('departments.assign.store'), ['user_id' => $admin->id, 'department_id' => $this->computing->id]);
        $this->actingAs($this->edp)->post(route('departments.assign.store'), ['user_id' => $admin->id, 'department_id' => $this->computing->id])
            ->assertSessionHas('error');
        $this->actingAs($this->edp)->post(route('departments.assign.store'), ['user_id' => $admin->id, 'department_id' => $nursing->id])
            ->assertSessionHas('error');

        Notification::assertSentToTimes($admin, DepartmentAdministratorAssigned::class, 1);
    });

    test('removing and assigning again is a new assignment with a new email', function () {
        Notification::fake();
        $nursing = Department::create(['name' => 'College of Nursing']);
        $admin = pathwiseUser('admin', ['email' => 'dean@school.edu.ph']);

        $this->actingAs($this->edp)->post(route('departments.assign.store'), ['user_id' => $admin->id, 'department_id' => $this->computing->id]);
        $this->actingAs($this->edp)->delete(route('departments.users.remove', [$this->computing, $admin]))->assertSessionHas('success');
        $this->actingAs($this->edp)->post(route('departments.assign.store'), ['user_id' => $admin->id, 'department_id' => $nursing->id]);

        Notification::assertSentToTimes($admin, DepartmentAdministratorAssigned::class, 2);
        Notification::assertSentTo($admin, DepartmentAdministratorAssigned::class, fn ($n) => $n->departmentName === 'College of Nursing');
    });

    test('assigning a teacher sends no email', function () {
        Notification::fake();
        $teacher = pathwiseApprovedTeacher(['email' => 'teacher@school.edu.ph']);

        $this->actingAs($this->edp)
            ->post(route('departments.assign.store'), ['user_id' => $teacher->id, 'department_id' => $this->computing->id])
            ->assertSessionHas('success');

        Notification::assertNotSentTo($teacher, DepartmentAdministratorAssigned::class);
    });

    test('no email is attempted when mail is not configured or the address cannot receive mail', function () {
        Notification::fake();
        $notification = new DepartmentAdministratorAssigned('College of Computer Studies');
        $deliverable = pathwiseUser('admin', ['email' => 'dean@school.edu.ph']);
        $undeliverable = pathwiseUser('admin', ['email' => 'dean@pathwise.test']);

        expect($notification->via($deliverable))->toBe([SafeMailChannel::class])
            ->and($notification->via($undeliverable))->toBe([]);

        $this->actingAs($this->edp)->post(route('departments.assign.store'), ['user_id' => $undeliverable->id, 'department_id' => $this->computing->id])
            ->assertSessionHas('success');
        Notification::assertNotSentTo($undeliverable, DepartmentAdministratorAssigned::class);

        config(['mail.default' => 'array']);
        expect($notification->via($deliverable))->toBe([]);
    });

    test('a failed email does not undo the assignment', function () {
        config(['mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1, 'mail.mailers.smtp.timeout' => 1]);
        $admin = pathwiseUser('admin', ['email' => 'dean@school.edu.ph']);

        $this->actingAs($this->edp)
            ->post(route('departments.assign.store'), ['user_id' => $admin->id, 'department_id' => $this->computing->id])
            ->assertSessionHas('success', 'Department assigned successfully.');

        expect($admin->fresh()->department_id)->toBe($this->computing->id);
    });
});

describe('Add User with a department', function () {
    beforeEach(function () {
        config(['mail.default' => 'smtp']);
        $this->computing = Department::create(['name' => 'College of Computer Studies', 'code' => 'CCS']);
    });

    test('an Administrator created with a department gets the assignment email once', function () {
        Notification::fake();

        addUserAs($this->edp, 'admin', 'new.dean@school.edu.ph', ['department_id' => $this->computing->id])
            ->assertRedirect(route('users.index'))
            ->assertSessionHasNoErrors();

        $admin = User::where('email', 'new.dean@school.edu.ph')->firstOrFail();

        expect($admin->department_id)->toBe($this->computing->id);
        Notification::assertSentToTimes($admin, DepartmentAdministratorAssigned::class, 1);
        Notification::assertSentTo($admin, DepartmentAdministratorAssigned::class, fn ($n, array $channels) => $channels === [SafeMailChannel::class]
            && $n->message() === 'You have been assigned as the Administrator of College of Computer Studies on PathWise.');
    });

    test('an Administrator created without a department gets no email', function () {
        Notification::fake();

        addUserAs($this->edp, 'admin', 'new.dean@school.edu.ph')->assertSessionHasNoErrors();

        Notification::assertNotSentTo(User::where('email', 'new.dean@school.edu.ph')->firstOrFail(), DepartmentAdministratorAssigned::class);
    });

    test('a Teacher or Student created with a department gets no assignment email', function (string $role) {
        Notification::fake();

        addUserAs($this->edp, $role, 'new.'.$role.'@school.edu.ph', ['department_id' => $this->computing->id])->assertSessionHasNoErrors();

        Notification::assertNotSentTo(User::where('email', 'new.'.$role.'@school.edu.ph')->firstOrFail(), DepartmentAdministratorAssigned::class);
    })->with(['teacher', 'student']);

    test('a failed email does not stop the account from being created', function () {
        config(['mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1, 'mail.mailers.smtp.timeout' => 1]);

        addUserAs($this->edp, 'admin', 'new.dean@school.edu.ph', ['department_id' => $this->computing->id])
            ->assertRedirect(route('users.index'))
            ->assertSessionHas('success');

        expect(User::where('email', 'new.dean@school.edu.ph')->firstOrFail()->department_id)->toBe($this->computing->id);
    });
});
