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
 * A Super Admin's email change (team decision 2026-11-27): the current email
 * stays active and verified, the new address waits in users.pending_email,
 * a verification link goes to the new address, and the email only switches
 * when that link is opened. The Super Admin can never be locked out.
 */
class PendingEmailChange
{
    public const LINK_MINUTES = 60;

    public const SEND_FAILED_MESSAGE = 'Your email was not changed: we could not send the verification link to the new address right now. Please try again in a few minutes.';

    /** Only Super Admin accounts use the pending change (for now). */
    public static function appliesTo(User $user): bool
    {
        return $user->hasRole('super_admin');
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
                'email_verified_at' => now(),
                'pending_email' => null,
                'pending_email_requested_at' => null,
            ])->save();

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
