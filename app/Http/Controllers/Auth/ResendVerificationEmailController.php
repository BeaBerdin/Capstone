<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Support\VerificationEmail;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Fortify\Contracts\EmailVerificationNotificationSentResponse;
use Laravel\Fortify\Http\Responses\RedirectAsIntended;

/**
 * "Resend verification email" (POST /email/verification-notification).
 *
 * Same as Fortify's EmailVerificationNotificationController, except that a
 * mail failure is logged and the user goes back to the page they came from
 * with a clear message, instead of a 500 error page left at this POST-only
 * address (reloading that page made a GET and showed "405 Method Not
 * Allowed").
 */
class ResendVerificationEmailController extends Controller
{
    public function store(Request $request)
    {
        if ($request->user()->hasVerifiedEmail()) {
            return $request->wantsJson()
                ? new JsonResponse('', 204)
                : app(RedirectAsIntended::class, ['name' => 'email-verification']);
        }

        if (! VerificationEmail::send($request->user())) {
            return $request->wantsJson()
                ? new JsonResponse(['message' => VerificationEmail::FAILED_MESSAGE], 503)
                : back()->with('error', VerificationEmail::FAILED_MESSAGE);
        }

        return app(EmailVerificationNotificationSentResponse::class);
    }

    /**
     * A GET (a reload, Back/Forward or a bookmark) goes to the verification
     * page instead of "405 Method Not Allowed".
     */
    public function show()
    {
        return redirect()->route('verification.notice');
    }
}
