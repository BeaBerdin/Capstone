<?php

namespace App\Support;

use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\VerifyPendingEmail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Throwable;

/**
 * A pending email change (team decisions 2026-11-27 and 2026-11-28): the
 * current email stays active and verified, the new address waits in
 * users.pending_email, a verification link goes to the new address, and the
 * email only switches when that link is opened. The account can never be
 * locked out by an email change.
 */
class PendingEmailChange
{
    public const LINK_MINUTES = 60;

    public const SEND_FAILED_MESSAGE = 'Your email was not changed: we could not send the verification link to the new address right now. Please try again in a few minutes.';

    /**
     * Super Admins always; Administrators and Students once their current
     * email is verified (an unverified account has nothing to be locked out
     * of, and a student still awaiting approval keeps the normal flow).
     * Teachers are not included: a teacher's new email goes to a new
     * teacher review instead.
     */
    public static function appliesTo(User $user): bool
    {
        if ($user->hasRole('super_admin')) {
            return true;
        }

        return ! $user->hasRole('teacher')
            && ($user->hasRole('admin') || $user->hasRole('student'))
            && $user->hasVerifiedEmail();
    }

    /**
     * Save the new address as pending and email it a verification link.
     * Returns false (and logs) when the email could not be sent.
     */
    public static function request(User $user, string $newEmail): bool
    {
        $user->forceFill([
            'pending_email' => $newEmail,
            'pending_email_requested_at' => now(),
        ])->save();

        return self::send($user);
    }

    public static function resend(User $user): bool
    {
        return filled($user->pending_email) && self::send($user);
    }

    public static function cancel(User $user): void
    {
        $user->forceFill([
            'pending_email' => null,
            'pending_email_requested_at' => null,
        ])->save();
    }

    public static function verificationUrl(User $user): string
    {
        return URL::temporarySignedRoute(
            'email-change.verify',
            now()->addMinutes(self::LINK_MINUTES),
            ['id' => $user->getKey(), 'hash' => sha1((string) $user->pending_email)]
        );
    }

    /**
     * Switch to the pending address when the link matches it. Returns null
     * on success, or the message explaining why nothing was changed.
     */
    public static function confirm(User $user, string $hash): ?string
    {
        return DB::transaction(function () use ($user, $hash) {
            $user = User::query()->lockForUpdate()->findOrFail($user->getKey());
            $pending = $user->pending_email;

            if (blank($pending) || ! hash_equals(sha1($pending), $hash)) {
                return 'This link is no longer valid. It may have been cancelled or replaced by a newer email change.';
            }

            if (User::where('email', $pending)->whereKeyNot($user->getKey())->exists()) {
                self::cancel($user);

                return 'Another account now uses '.$pending.', so your email was not changed.';
            }

            $previous = $user->email;

            $user->forceFill([
                'email' => $pending,
                'pending_email' => null,
                'pending_email_requested_at' => null,
            ])->save();

            // The new address was just verified by opening this link. Set
            // separately: User's "a changed email must be verified again"
            // hook clears it in the save that changes the email (for
            // every role except the Super Admin).
            $user->forceFill(['email_verified_at' => now()])->save();

            AuditLog::record(AuditLog::DETAILS_UPDATED, $user, 'Email: '.$previous, 'Email: '.$pending, 'New email verified by its owner');

            return null;
        });
    }

    private static function send(User $user): bool
    {
        try {
            Notification::route('mail', $user->pending_email)
                ->notify(new VerifyPendingEmail(self::verificationUrl($user), $user->name, $user->email));

            return true;
        } catch (Throwable $e) {
            Log::warning('PATHWISE email-change verification link could not be sent.', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }
}
