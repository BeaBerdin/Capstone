<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends a user's email verification link. A mail failure (wrong SMTP
 * settings, mail server down) is logged and reported as false, so the
 * page can show FAILED_MESSAGE instead of a server error.
 */
class VerificationEmail
{
    public const FAILED_MESSAGE = 'We could not send the verification email right now. Please try again in a few minutes. If it keeps failing, contact the EDP office.';

    public static function send(User $user): bool
    {
        try {
            $user->sendEmailVerificationNotification();

            return true;
        } catch (Throwable $e) {
            Log::warning('PATHWISE verification email could not be sent.', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }
}
