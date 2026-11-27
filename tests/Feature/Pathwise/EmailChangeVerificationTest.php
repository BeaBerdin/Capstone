<?php

use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\VerifyPendingEmail;
use App\Support\PendingEmailChange;
use App\Support\VerificationEmail;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
| Changing an email address (bug report 2026-11-27):
| - a Super Admin's new email is pending until its link is opened: the
|   current email stays active and verified (no lock-out); the switch is
|   in the Audit Log. Since 2026-11-28 the same holds for a verified
|   Administrator or Student. Teachers go to a new teacher review, and an
|   unverified account keeps the normal flow (verify the new address);
| - a verification email that cannot be sent is logged and shown as a
|   message, never as a 500 page left at the POST-only resend address;
| - a GET on that address goes to the verification page, not "405".
| Mail is faked or pointed at a closed port - no real email is sent.
*/

function brokenMailer(): void
{
    config([
        'mail.default' => 'smtp',
        'mail.mailers.smtp.host' => '127.0.0.1',
        'mail.mailers.smtp.port' => 1,
        'mail.mailers.smtp.timeout' => 1,
    ]);
}

function superAdminForEmailChange(): User
{
    return pathwiseUser('super_admin', ['first_name' => 'Edp', 'last_name' => 'Office', 'email' => 'edp@school.edu.ph', 'email_verified_at' => now()]);
}

function pendingLinkFor(User $user): string
{
    $sent = null;
    Notification::assertSentOnDemand(VerifyPendingEmail::class, function ($notification, array $channels, $notifiable) use ($user, &$sent) {
        $sent = $notification->url;

        return $notifiable->routes['mail'] === $user->fresh()->pending_email;
    });

    return $sent;
}

test('a Super Admin\'s new email is pending: the current email stays active, verified, with full access', function () {
    Notification::fake();
    $edp = superAdminForEmailChange();
    $this->actingAs($edp);

    Livewire::test('pages::settings.profile')
        ->set('email', 'pathwise.edp@gmail.com')
        ->call('updateProfileInformation')
        ->assertHasNoErrors()
        ->assertSet('email', 'edp@school.edu.ph')
        ->assertSee('Email change pending verification')
        ->assertSee('pathwise.edp@gmail.com');

    $edp->refresh();
    expect($edp->email)->toBe('edp@school.edu.ph')
        ->and($edp->pending_email)->toBe('pathwise.edp@gmail.com')
        ->and($edp->hasVerifiedEmail())->toBeTrue();

    Notification::assertSentOnDemandTimes(VerifyPendingEmail::class, 1);
    Notification::assertNotSentTo($edp, VerifyEmail::class);

    $this->get(route('users.index'))->assertOk();
    $this->get(route('super-admin.audit-log.index'))->assertOk();
    $this->get(route('profile.edit'))->assertOk()->assertSee('data-test="pending-email-notice"', false);
});

test('opening the link switches the email, keeps it verified, clears the pending email and is audited', function () {
    Notification::fake();
    $edp = superAdminForEmailChange();
    $this->actingAs($edp);
    Livewire::test('pages::settings.profile')->set('email', 'pathwise.edp@gmail.com')->call('updateProfileInformation');

    $this->get(pendingLinkFor($edp))
        ->assertRedirect(route('profile.edit'))
        ->assertSessionHas('email-change-success', 'Your email address is now pathwise.edp@gmail.com.');

    $edp->refresh();
    expect($edp->email)->toBe('pathwise.edp@gmail.com')
        ->and($edp->pending_email)->toBeNull()
        ->and($edp->hasVerifiedEmail())->toBeTrue();

    $log = AuditLog::where('action', AuditLog::DETAILS_UPDATED)->where('target_user_id', $edp->id)->latest('id')->firstOrFail();
    expect($log->old_value)->toBe('Email: edp@school.edu.ph')
        ->and($log->new_value)->toBe('Email: pathwise.edp@gmail.com')
        ->and($log->actor_id)->toBe($edp->id);
});

test('the link only works signed, for its owner, and for the current pending email', function () {
    Notification::fake();
    $edp = superAdminForEmailChange();
    $this->actingAs($edp);
    Livewire::test('pages::settings.profile')->set('email', 'first.new@gmail.com')->call('updateProfileInformation');
    $firstLink = pendingLinkFor($edp);

    // Unsigned or tampered.
    $this->get(route('email-change.verify', ['id' => $edp->id, 'hash' => sha1('first.new@gmail.com')]))->assertForbidden();

    // Another signed-in user.
    $this->actingAs(pathwiseUser('super_admin'))->get($firstLink)->assertForbidden();

    // Replaced by a newer change: the old link no longer switches anything.
    $this->actingAs($edp);
    Livewire::test('pages::settings.profile')->set('email', 'second.new@gmail.com')->call('updateProfileInformation');
    $this->get($firstLink)->assertSessionHas('email-change-error');
    expect($edp->fresh()->email)->toBe('edp@school.edu.ph');

    // Signed out: login first.
    auth()->logout();
    $this->get($firstLink)->assertRedirect(route('login'));
});

test('Resend sends a new link and Cancel keeps the current email', function () {
    Notification::fake();
    $edp = superAdminForEmailChange();
    $this->actingAs($edp);

    $component = Livewire::test('pages::settings.profile')
        ->set('email', 'pathwise.edp@gmail.com')
        ->call('updateProfileInformation')
        ->call('resendPendingEmail')
        ->assertSee('We sent a new verification link to pathwise.edp@gmail.com.');

    Notification::assertSentOnDemandTimes(VerifyPendingEmail::class, 2);
    $link = pendingLinkFor($edp);

    $component->call('cancelPendingEmail')
        ->assertDontSee('data-test="pending-email-notice"', false)
        ->assertSee('The email change was cancelled. Your email stays edp@school.edu.ph.');

    expect($edp->fresh()->pending_email)->toBeNull();
    $this->get($link)->assertSessionHas('email-change-error');
    expect($edp->fresh()->email)->toBe('edp@school.edu.ph');
});

test('if the link cannot be sent, nothing changes and the Super Admin sees a message', function () {
    brokenMailer();
    $edp = superAdminForEmailChange();
    $this->actingAs($edp);

    Livewire::test('pages::settings.profile')
        ->set('email', 'pathwise.edp@gmail.com')
        ->call('updateProfileInformation')
        ->assertHasNoErrors()
        ->assertSee(PendingEmailChange::SEND_FAILED_MESSAGE);

    $edp->refresh();
    expect($edp->email)->toBe('edp@school.edu.ph')
        ->and($edp->pending_email)->toBeNull()
        ->and($edp->hasVerifiedEmail())->toBeTrue();
    $this->get(route('users.index'))->assertOk();
});

test('a name change by a Super Admin is saved at once, without a pending email', function () {
    Notification::fake();
    $edp = superAdminForEmailChange();
    $this->actingAs($edp);

    Livewire::test('pages::settings.profile')
        ->set('first_name', 'Central')
        ->call('updateProfileInformation')
        ->assertHasNoErrors();

    expect($edp->fresh()->first_name)->toBe('Central')
        ->and($edp->fresh()->pending_email)->toBeNull();
    Notification::assertNothingSent();
});

test('editing a Super Admin\'s email in User Management also makes it pending', function () {
    Notification::fake();
    $edp = superAdminForEmailChange();

    $this->actingAs($edp)
        ->put(route('users.update', $edp), ['first_name' => 'Edp', 'last_name' => 'Office', 'email' => 'edp.office@gmail.com'])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('success');

    $edp->refresh();
    expect($edp->email)->toBe('edp@school.edu.ph')
        ->and($edp->pending_email)->toBe('edp.office@gmail.com')
        ->and($edp->hasVerifiedEmail())->toBeTrue();
    Notification::assertSentOnDemandTimes(VerifyPendingEmail::class, 1);
});

test('the pending-email link email has the confirm button and the current address', function () {
    $mail = (new VerifyPendingEmail('https://pathwise.test/email/change/1/abc', 'Edp Office', 'edp@school.edu.ph'))->toMail(new Illuminate\Notifications\AnonymousNotifiable);
    $html = (string) $mail->render();

    expect($mail->subject)->toBe('PathWise - Confirm your new email address')
        ->and($html)->toContain('Confirm new email')
        ->and($html)->toContain('https://pathwise.test/email/change/1/abc')
        ->and($html)->toContain('edp@school.edu.ph');
});

test('a verified Administrator\'s or Student\'s new email is pending too: the current email stays active and verified', function (string $role) {
    Notification::fake();
    $user = pathwiseUser($role, ['email' => $role.'@school.edu.ph', 'email_verified_at' => now()]);
    $this->actingAs($user);

    Livewire::test('pages::settings.profile')
        ->set('email', 'changed.'.$role.'@gmail.com')
        ->call('updateProfileInformation')
        ->assertHasNoErrors()
        ->assertSet('email', $role.'@school.edu.ph')
        ->assertSee('Email change pending verification');

    $user->refresh();
    expect($user->email)->toBe($role.'@school.edu.ph')
        ->and($user->pending_email)->toBe('changed.'.$role.'@gmail.com')
        ->and($user->hasVerifiedEmail())->toBeTrue();
    Notification::assertSentOnDemandTimes(VerifyPendingEmail::class, 1);
    Notification::assertNotSentTo($user, VerifyEmail::class);

    // Opening the link (signed in as the owner) switches the email.
    $this->get(pendingLinkFor($user))
        ->assertRedirect(route('profile.edit'))
        ->assertSessionHas('email-change-success', 'Your email address is now changed.'.$role.'@gmail.com.');

    $user->refresh();
    expect($user->email)->toBe('changed.'.$role.'@gmail.com')
        ->and($user->pending_email)->toBeNull()
        ->and($user->hasVerifiedEmail())->toBeTrue()
        ->and(AuditLog::where('action', AuditLog::DETAILS_UPDATED)->where('target_user_id', $user->id)->latest('id')->value('new_value'))
        ->toBe('Email: changed.'.$role.'@gmail.com');
})->with(['admin', 'student']);

test('Resend and Cancel also work for a Student\'s pending email', function () {
    Notification::fake();
    $student = pathwiseUser('student', ['email' => 'ana@school.edu.ph', 'email_verified_at' => now()]);
    $this->actingAs($student);

    $profile = Livewire::test('pages::settings.profile')
        ->set('email', 'ana.lopez@gmail.com')
        ->call('updateProfileInformation');
    $profile->call('resendPendingEmail');
    Notification::assertSentOnDemandTimes(VerifyPendingEmail::class, 2);

    $profile->call('cancelPendingEmail');
    expect($student->refresh()->email)->toBe('ana@school.edu.ph')
        ->and($student->pending_email)->toBeNull()
        ->and($student->hasVerifiedEmail())->toBeTrue();
});

test('if the link cannot be sent to a Student\'s new email, nothing changes', function () {
    brokenMailer();
    $student = pathwiseUser('student', ['email' => 'ana@school.edu.ph', 'email_verified_at' => now()]);
    $this->actingAs($student);

    Livewire::test('pages::settings.profile')
        ->set('email', 'ana.lopez@gmail.com')
        ->call('updateProfileInformation')
        ->assertSee(PendingEmailChange::SEND_FAILED_MESSAGE);

    expect($student->refresh()->email)->toBe('ana@school.edu.ph')
        ->and($student->pending_email)->toBeNull()
        ->and($student->hasVerifiedEmail())->toBeTrue();
});

test('an unverified Student or Administrator keeps the normal flow: the email changes and must be verified', function (string $role) {
    Notification::fake();
    $user = pathwiseUser($role, ['email_verified_at' => null]);
    $this->actingAs($user);

    Livewire::test('pages::settings.profile')
        ->set('email', 'fixed.'.$role.'@gmail.com')
        ->call('updateProfileInformation')
        ->assertHasNoErrors();

    expect($user->refresh()->email)->toBe('fixed.'.$role.'@gmail.com')
        ->and($user->pending_email)->toBeNull()
        ->and($user->hasVerifiedEmail())->toBeFalse();
    Notification::assertSentOnDemandTimes(VerifyPendingEmail::class, 0);
})->with(['admin', 'student']);

test('a teacher who changes their email is unverified and sent to a new teacher review', function () {
    $teacher = pathwiseApprovedTeacher();
    $this->actingAs($teacher);

    Livewire::test('pages::settings.profile')
        ->set('email', 'changed.teacher@gmail.com')
        ->call('updateProfileInformation')
        ->assertRedirect(route('student-application.status'));

    expect($teacher->refresh()->hasVerifiedEmail())->toBeFalse()
        ->and($teacher->awaitingTeacherApproval())->toBeTrue();
});

test('when the Super Admin edits a verified Student\'s or Administrator\'s email, it is pending for that user', function (string $role) {
    Notification::fake();
    $edp = pathwiseUser('super_admin');
    $user = pathwiseUser($role, ['first_name' => 'Ana', 'last_name' => 'Lopez', 'email' => 'ana@school.edu.ph', 'email_verified_at' => now()]);

    $this->actingAs($edp)
        ->put(route('users.update', $user), ['first_name' => 'Ana', 'last_name' => 'Lopez', 'email' => 'ana.lopez@gmail.com'])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('success');

    $user->refresh();
    expect($user->email)->toBe('ana@school.edu.ph')
        ->and($user->pending_email)->toBe('ana.lopez@gmail.com')
        ->and($user->hasVerifiedEmail())->toBeTrue();
    Notification::assertSentOnDemandTimes(VerifyPendingEmail::class, 1);

    // Only the account's owner can open the link.
    $link = pendingLinkFor($user);
    $this->actingAs($edp)->get($link)->assertForbidden();
    $this->actingAs($user)->get($link)->assertRedirect(route('profile.edit'));
    expect($user->refresh()->email)->toBe('ana.lopez@gmail.com');
})->with(['admin', 'student']);

test('when the Super Admin edits a Teacher\'s email, the teacher still goes to a new review', function () {
    Notification::fake();
    $edp = pathwiseUser('super_admin');
    $teacher = pathwiseApprovedTeacher();

    $this->actingAs($edp)
        ->put(route('users.update', $teacher), ['first_name' => 'Tina', 'last_name' => 'Santos', 'email' => 'tina.new@gmail.com'])
        ->assertSessionHasNoErrors();

    $teacher->refresh();
    expect($teacher->email)->toBe('tina.new@gmail.com')
        ->and($teacher->pending_email)->toBeNull()
        ->and($teacher->hasVerifiedEmail())->toBeFalse()
        ->and($teacher->awaitingTeacherApproval())->toBeTrue();
    Notification::assertSentOnDemandTimes(VerifyPendingEmail::class, 0);
});

test('a failed resend on the verification page is logged and shown as a message, not a 500', function () {
    brokenMailer();
    Log::spy();
    $admin = pathwiseUser('admin', ['email_verified_at' => null]);

    $this->actingAs($admin)
        ->from(route('verification.notice'))
        ->post(route('verification.send'))
        ->assertRedirect(route('verification.notice'))
        ->assertSessionHas('error', VerificationEmail::FAILED_MESSAGE);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context) => $message === 'PATHWISE verification email could not be sent.' && $context['user_id'] === $admin->id)
        ->once();

    $this->actingAs($admin)
        ->withSession(['error' => VerificationEmail::FAILED_MESSAGE])
        ->get(route('verification.notice'))
        ->assertOk()
        ->assertSee(VerificationEmail::FAILED_MESSAGE);
});

test('a failed resend from the application status page goes back there with the message', function () {
    brokenMailer();
    $teacher = pathwiseApprovedTeacher(['email_verified_at' => null]);

    $this->actingAs($teacher)
        ->from(route('student-application.status'))
        ->post(route('verification.send'))
        ->assertRedirect(route('student-application.status'))
        ->assertSessionHas('error', VerificationEmail::FAILED_MESSAGE);
});

test('a failed resend from Profile settings shows a message instead of an error', function () {
    brokenMailer();
    $admin = pathwiseUser('admin', ['email_verified_at' => null]);
    $this->actingAs($admin);

    Livewire::test('pages::settings.profile')
        ->call('resendVerificationNotification')
        ->assertHasNoErrors()
        ->assertSee(VerificationEmail::FAILED_MESSAGE)
        ->assertDontSee('A new verification link has been sent to your email address.');
});

test('a successful resend still sends the verification email', function () {
    Notification::fake();
    $admin = pathwiseUser('admin', ['email_verified_at' => null]);

    $this->actingAs($admin)
        ->from(route('verification.notice'))
        ->post(route('verification.send'))
        ->assertSessionHas('status', 'verification-link-sent');

    Notification::assertSentToTimes($admin, VerifyEmail::class, 1);
});

test('a GET on the resend address goes to the verification page instead of 405', function () {
    $admin = pathwiseUser('admin', ['email_verified_at' => null]);

    $this->actingAs($admin)
        ->get('/email/verification-notification')
        ->assertRedirect(route('verification.notice'));

    auth()->logout();
    $this->get('/email/verification-notification')->assertRedirect(route('login'));
});
