<?php

use App\Concerns\PersonNameRules;
use App\Concerns\ProfileValidationRules;
use App\Models\User;
use App\Support\PendingEmailChange;
use App\Support\VerificationEmail;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;

new #[Title('Profile settings')] class extends Component {

    use PersonNameRules, ProfileValidationRules, WithFileUploads;

    public string $first_name = '';
    public string $middle_initial = '';
    public string $last_name = '';
    public string $email = '';

    public $photo = null;


    public function mount(): void
    {
        $user = Auth::user();

        // Accounts created before the separate name fields existed have
        // empty parts: start from their full name instead.
        $parts = filled($user->first_name)
            ? ['first_name' => $user->first_name, 'middle_initial' => (string) $user->middle_initial, 'last_name' => (string) $user->last_name]
            : User::splitLegacyName((string) $user->name);

        $this->first_name = $parts['first_name'];
        $this->middle_initial = $parts['middle_initial'];
        $this->last_name = $parts['last_name'];
        $this->email = $user->email;
    }


    public function updateProfileInformation(): void
    {
        $user = Auth::user();

        // Same name rules and storage as Registration and Create Account.
        foreach ($this->normalizePersonName([
            'first_name' => $this->first_name,
            'middle_initial' => $this->middle_initial,
            'last_name' => $this->last_name,
        ]) as $field => $value) {
            $this->{$field} = $value;
        }

        $validated = $this->validate(
            $this->personNameRules() + ['email' => $this->emailRules($user->id)],
            $this->personNameMessages()
        );

        $previousEmail = $user->email;
        $nameAttributes = User::nameAttributes($validated['first_name'], $validated['middle_initial'] ?? null, $validated['last_name']);

        // Super Admin, or a verified Administrator or Student: the current
        // email stays active; the new one waits as pending until its
        // verification link is opened (no lock-out). Teachers are unchanged.
        if (PendingEmailChange::appliesTo($user) && $validated['email'] !== $previousEmail) {
            $user->updateAccountIdentity($nameAttributes);
            $this->email = $previousEmail;

            if (PendingEmailChange::request($user, $validated['email'])) {
                Session::flash('email-change-success', 'We sent a verification link to '.$validated['email'].'. Your email changes after you open it; until then you keep using '.$previousEmail.'.');
            } else {
                PendingEmailChange::cancel($user);
                Session::flash('email-change-error', PendingEmailChange::SEND_FAILED_MESSAGE);
            }

            return;
        }

        $user->updateAccountIdentity($nameAttributes + ['email' => $validated['email']]);

        if ($previousEmail !== $user->email && $user->hasRole('teacher')) {
            $this->redirect(route('student-application.status'));

            return;
        }

        Flux::toast(
            variant: 'success',
            text: __('Profile updated.')
        );
    }


    /*
    |--------------------------------------------------------------------------
    | PROFILE PHOTO
    | Selecting a file automatically saves it.
    |--------------------------------------------------------------------------
    */

    public function updatedPhoto(): void
    {
        $this->resetValidation('photo');

        $this->validateOnly('photo', [
            'photo' => [
                'required',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'max:2048',
            ],
        ]);

        $this->saveProfilePhoto();
    }


    private function saveProfilePhoto(): void
    {
        if (! $this->photo) {
            return;
        }

        $user = Auth::user();

        // Store the new photo first.
        $newPhotoPath = $this->photo->store(
            'profile-photos',
            'public'
        );

        $oldPhotoPath = $user->profile_photo_path;

        // Save new photo path.
        $user->profile_photo_path = $newPhotoPath;
        $user->save();

        // Delete old photo only after the new one is saved successfully.
        if (
            $oldPhotoPath
            && $oldPhotoPath !== $newPhotoPath
            && Storage::disk('public')->exists($oldPhotoPath)
        ) {
            Storage::disk('public')->delete($oldPhotoPath);
        }

        $this->reset('photo');
        $this->resetValidation('photo');

        Auth::setUser($user->fresh());

        Session::flash(
            'profile-photo-success',
            __('Profile photo updated.')
        );

        // Full refresh so the shared topbar immediately gets the new avatar.
        $this->redirect(
            route('profile.edit'),
            navigate: false
        );
    }


    public function removeProfilePhoto(): void
    {
        $user = Auth::user();

        $oldPhotoPath = $user->profile_photo_path;

        if (! $oldPhotoPath) {
            return;
        }

        $user->profile_photo_path = null;
        $user->save();

        if (Storage::disk('public')->exists($oldPhotoPath)) {
            Storage::disk('public')->delete($oldPhotoPath);
        }

        $this->reset('photo');
        $this->resetValidation('photo');

        Auth::setUser($user->fresh());

        Session::flash(
            'profile-photo-success',
            __('Profile photo removed.')
        );

        $this->redirect(
            route('profile.edit'),
            navigate: false
        );
    }


    public function resendVerificationNotification(): void
    {
        $user = Auth::user();

        if ($user->awaitingApproval()) {
            $this->redirect(route('student-application.status'));

            return;
        }

        if ($user->hasRole('teacher') && ! $user->hasVerifiedEmail()) {
            $this->redirect(route('verification.notice'));

            return;
        }

        if ($user->hasVerifiedEmail()) {
            $this->redirectIntended(
                default: route('dashboard', absolute: false)
            );

            return;
        }

        // A mail failure (wrong SMTP settings, server down) is logged and
        // shown as a message, never as a server error.
        if (! VerificationEmail::send($user)) {
            Session::flash('status', 'verification-link-failed');

            return;
        }

        Session::flash(
            'status',
            'verification-link-sent'
        );
    }


    public function resendPendingEmail(): void
    {
        $user = Auth::user();

        if (blank($user->pending_email)) {
            return;
        }

        PendingEmailChange::resend($user)
            ? Session::flash('email-change-success', 'We sent a new verification link to '.$user->pending_email.'.')
            : Session::flash('email-change-error', 'We could not send the verification link right now. Please try again in a few minutes.');
    }


    public function cancelPendingEmail(): void
    {
        $user = Auth::user();

        if (blank($user->pending_email)) {
            return;
        }

        PendingEmailChange::cancel($user);
        Session::flash('email-change-success', 'The email change was cancelled. Your email stays '.$user->email.'.');
    }


    #[Computed]
    public function hasUnverifiedEmail(): bool
    {
        return Auth::user() instanceof MustVerifyEmail
            && ! Auth::user()->hasVerifiedEmail();
    }


    #[Computed]
    public function showDeleteUser(): bool
    {
        return ! Auth::user() instanceof MustVerifyEmail
            || (
                Auth::user() instanceof MustVerifyEmail
                && Auth::user()->hasVerifiedEmail()
            );
    }

}; ?>


<section
    class="min-h-screen w-full
           bg-[#f7f8fc]
           px-6 py-7
           text-zinc-900
           transition-colors


           lg:px-8"
>

    @include('partials.settings-heading')

    <flux:heading class="sr-only">
        {{ __('Profile settings') }}
    </flux:heading>


    <x-pages::settings.layout
        :heading="__('Profile')"
        :subheading="__('Manage your personal information and account profile')"
    >

        @if(session('profile-photo-success'))

            <div
                class="mb-5 rounded-xl
                       border border-emerald-200
                       bg-emerald-50
                       px-4 py-3
                       text-sm font-medium
                       text-emerald-700


"
            >
                {{ session('profile-photo-success') }}
            </div>

        @endif


        {{-- =====================================================
             PROFILE PHOTO
        ====================================================== --}}

        <div
            class="mb-6 rounded-2xl
                   border border-zinc-200
                   bg-white
                   p-5
                   shadow-sm

"
        >

            <div class="mb-5">

                <h3 class="text-sm font-semibold text-zinc-900">
                    Profile photo
                </h3>

                <p class="mt-1 text-sm leading-6 text-zinc-500">
                    Choose a new photo and PathWise will save it automatically.
                </p>

            </div>


            <div class="flex flex-col gap-5 sm:flex-row sm:items-center">

                {{-- PHOTO --}}
                <div
                    class="relative h-24 w-24 shrink-0
                           overflow-hidden rounded-full
                           border-4 border-white
                           bg-violet-100 shadow-sm
                           ring-1 ring-zinc-200


"
                >

                    @if($photo)

                        <img
                            src="{{ $photo->temporaryUrl() }}"
                            alt="New profile photo preview"
                            class="h-full w-full object-cover"
                        >

                    @elseif(auth()->user()->profile_photo_path)

                        <img
                            src="{{ asset('storage/' . auth()->user()->profile_photo_path) }}?v={{ auth()->user()->updated_at?->timestamp }}"
                            alt="{{ auth()->user()->name }}"
                            class="h-full w-full object-cover"
                        >

                    @else

                        <div
                            class="flex h-full w-full items-center justify-center
                                   text-2xl font-bold text-violet-700
"
                        >
                            {{ auth()->user()->initials() }}
                        </div>

                    @endif

                </div>


                {{-- CONTROLS --}}
                <div class="min-w-0 flex-1">

                    <label
                        class="block text-sm font-semibold
                               text-zinc-800"
                    >
                        Choose profile picture
                    </label>

                    <p class="mt-1 text-xs text-zinc-500">
                        JPG, JPEG, PNG or WEBP. Maximum file size: 2 MB.
                    </p>


                    <input
                        id="profile_photo"
                        type="file"
                        wire:model="photo"
                        accept="image/jpeg,image/png,image/webp"
                        class="hidden"
                    >


                    <div class="mt-4 flex flex-wrap items-center gap-3">

                        <label
                            for="profile_photo"
                            class="inline-flex cursor-pointer items-center gap-2
                                   rounded-xl border border-zinc-200
                                   bg-white px-4 py-2.5
                                   text-sm font-semibold text-zinc-700
                                   shadow-sm transition
                                   hover:border-violet-300
                                   hover:bg-violet-50
                                   hover:text-violet-700





"
                        >

                            <svg
                                class="h-4 w-4"
                                viewBox="0 0 24 24"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="1.8"
                            >
                                <path
                                    stroke-linecap="round"
                                    stroke-linejoin="round"
                                    d="M12 16V4m0 0-4 4m4-4 4 4M5 14v5a1 1 0 001 1h12a1 1 0 001-1v-5"
                                />
                            </svg>

                            {{ auth()->user()->profile_photo_path ? 'Change photo' : 'Choose photo' }}

                        </label>


                        @if(auth()->user()->profile_photo_path)

                            <button
                                type="button"
                                wire:click="removeProfilePhoto"
                                data-confirm="Remove your current profile photo?" data-confirm-tone="danger" data-confirm-button="Remove"
                                class="text-sm font-semibold
                                       text-red-600 transition
                                       hover:text-red-700

"
                            >
                                Remove photo
                            </button>

                        @endif

                    </div>


                    <div
                        wire:loading
                        wire:target="photo"
                        class="mt-3 text-xs font-medium text-violet-600"
                    >
                        Uploading and saving your new profile photo...
                    </div>


                    @error('photo')

                        <p class="mt-3 text-xs font-medium text-red-600">
                            {{ $message }}
                        </p>

                    @enderror

                </div>

            </div>

        </div>



        {{-- =====================================================
             PROFILE INFORMATION
        ====================================================== --}}

        <form
            wire:submit.prevent="updateProfileInformation"
            class="space-y-6"
        >

            <div
                class="rounded-2xl border border-zinc-200
                       bg-white p-5 shadow-sm

"
            >

                <div class="mb-5">

                    <h3 class="text-sm font-semibold text-zinc-900">
                        Personal information
                    </h3>

                    <p class="mt-1 text-sm leading-6 text-zinc-500">
                        Update the name and email address associated with your account.
                    </p>

                </div>


                <div class="space-y-5">

                    <flux:input
                        wire:model="first_name"
                        :label="__('First Name')"
                        type="text"
                        required
                        maxlength="100"
                        autofocus
                        autocomplete="given-name"
                    />

                    <div class="grid gap-5 sm:grid-cols-[9rem_1fr]">
                        <flux:input
                            wire:model="middle_initial"
                            :label="__('Middle Initial (optional)')"
                            type="text"
                            maxlength="2"
                            autocomplete="additional-name"
                        />

                        <flux:input
                            wire:model="last_name"
                            :label="__('Last Name')"
                            type="text"
                            required
                            maxlength="100"
                            autocomplete="family-name"
                        />
                    </div>


                    <div>

                        <flux:input
                            wire:model="email"
                            :label="__('Email address')"
                            type="email"
                            required
                            autocomplete="email"
                        />

                        @if (session('email-change-success'))
                            <p class="mt-3 rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2 text-sm font-medium text-emerald-700" role="status" data-test="email-change-success">
                                {{ session('email-change-success') }}
                            </p>
                        @endif

                        @if (session('email-change-error'))
                            <p class="mt-3 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm font-medium text-red-700" role="alert" data-test="email-change-error">
                                {{ session('email-change-error') }}
                            </p>
                        @endif

                        @if (filled(auth()->user()->pending_email))
                            <div class="mt-4 rounded-xl border border-amber-200 bg-amber-50 p-4" data-test="pending-email-notice">
                                <p class="text-sm font-semibold text-amber-900">{{ __('Email change pending verification') }}</p>
                                <p class="mt-1 text-sm text-amber-800">
                                    New email: <span class="font-medium">{{ auth()->user()->pending_email }}</span>.
                                    Open the link we sent there to finish the change. Until then you keep using {{ auth()->user()->email }}.
                                </p>
                                <div class="mt-3 flex flex-wrap gap-3">
                                    <button type="button" wire:click="resendPendingEmail" class="text-sm font-semibold text-violet-700 hover:text-violet-800 hover:underline" data-test="pending-email-resend">
                                        {{ __('Resend') }}
                                    </button>
                                    <button type="button" wire:click="cancelPendingEmail" data-confirm="Cancel the email change? Your email stays {{ auth()->user()->email }}." data-confirm-button="Cancel change" data-confirm-tone="danger" class="text-sm font-semibold text-red-700 hover:text-red-800 hover:underline" data-test="pending-email-cancel">
                                        {{ __('Cancel') }}
                                    </button>
                                </div>
                            </div>
                        @endif


                        @if ($this->hasUnverifiedEmail)

                            <div
                                class="mt-4 rounded-xl
                                       border border-amber-200
                                       bg-amber-50 p-4

"
                            >

                                <p class="text-sm text-amber-800">
                                    {{ __('Your email address is unverified.') }}
                                </p>


                                <button
                                    type="button"
                                    wire:click.prevent="resendVerificationNotification"
                                    class="mt-2 text-sm font-semibold
                                           text-violet-700 hover:text-violet-800 hover:underline
"
                                >
                                    {{ __('Click here to re-send the verification email.') }}
                                </button>


                                @if(session('status') === 'verification-link-sent')

                                    <p class="mt-3 text-sm font-medium text-green-600">
                                        {{ __('A new verification link has been sent to your email address.') }}
                                    </p>

                                @elseif(session('status') === 'verification-link-failed')

                                    <p class="mt-3 text-sm font-medium text-red-700" role="alert" data-test="verification-send-failed">
                                        {{ \App\Support\VerificationEmail::FAILED_MESSAGE }}
                                    </p>

                                @endif

                            </div>

                        @endif

                    </div>

                </div>

            </div>


            <div class="flex justify-end">

                <flux:button
                    variant="primary"
                    type="submit"
                    data-test="update-profile-button"
                >
                    <span
                        wire:loading.remove
                        wire:target="updateProfileInformation"
                    >
                        {{ __('Save changes') }}
                    </span>

                    <span
                        wire:loading
                        wire:target="updateProfileInformation"
                    >
                        {{ __('Saving...') }}
                    </span>
                </flux:button>

            </div>

        </form>



        {{-- =====================================================
             DELETE ACCOUNT
        ====================================================== --}}

        @if ($this->showDeleteUser)

            <div
                class="mt-10 border-t border-zinc-200 pt-8
"
            >

                <div class="mb-5">

                    <h3 class="text-base font-semibold text-zinc-900">
                        Danger zone
                    </h3>

                    <p class="mt-1 text-sm text-zinc-500">
                        Actions in this section may permanently affect your account.
                    </p>

                </div>

                <livewire:pages::settings.delete-user-form />

            </div>

        @endif


    </x-pages::settings.layout>

</section>
