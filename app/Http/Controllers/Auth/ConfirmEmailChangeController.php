<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Support\PendingEmailChange;
use Illuminate\Http\Request;

/**
 * The link sent to the new address of a pending email change
 * (GET /email/change/{id}/{hash}, signed, signed-in owner only).
 */
class ConfirmEmailChangeController extends Controller
{
    public function __invoke(Request $request, string $id, string $hash)
    {
        abort_unless((string) $request->user()->getKey() === $id, 403);

        $error = PendingEmailChange::confirm($request->user(), $hash);

        return redirect()
            ->route('profile.edit')
            ->with($error ? 'email-change-error' : 'email-change-success', $error ?? 'Your email address is now '.$request->user()->fresh()->email.'.');
    }
}
