<?php

namespace App\Http\Controllers;

use App\Concerns\PasswordValidationRules;
use App\Concerns\PersonNameRules;
use App\Concerns\ProfileValidationRules;
use App\Models\AuditLog;
use App\Models\Department;
use App\Models\Role;
use App\Models\StudentApplication;
use App\Models\User;
use App\Notifications\DepartmentAdministratorAssigned;
use App\Support\PendingEmailChange;
use App\Support\StudyLoads;
use App\Support\VerificationEmail;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Super Admin (EDP) user management.
 *
 * Manuscript: Functional Requirement (n) "The Super Admin can manage,
 * verify, activate, and deactivate user accounts, as well as assign user
 * roles" and Figure 31 "Manage User Accounts and Roles".
 */
class UserManagementController extends Controller
{
    use PasswordValidationRules, PersonNameRules, ProfileValidationRules;

    public const ONLY_ADMIN_PROMOTION_MESSAGE = 'Only Administrator accounts can be promoted to Super Admin. Create a new Super Admin account with Add User instead.';

    public function index(Request $request)
    {
        $search = mb_substr(trim((string) $request->query('search')), 0, 100);

        $departments = Department::orderBy('name')->get();

        // Department filter: a department id, "none" (no department) or all.
        $departmentFilter = (string) $request->query('department', '');
        if ($departmentFilter !== 'none' && ! $departments->contains('id', (int) $departmentFilter)) {
            $departmentFilter = '';
        }

        $users = User::with(['roles', 'department'])
            ->tap(fn ($query) => $this->applyUserSearch($query, $search))
            ->when($departmentFilter === 'none', fn ($query) => $query->whereNull('department_id'))
            ->when($departmentFilter !== '' && $departmentFilter !== 'none', fn ($query) => $query->where('department_id', (int) $departmentFilter))
            ->latest()
            ->latest('id')
            ->paginate(15)
            ->withQueryString();

        $roles = Role::orderBy('name')->get();

        // Summary cards count every account, not only the current page.
        $roleCounts = Role::withCount('users')->pluck('users_count', 'name');
        $totalUsers = User::count();

        return view('users.index', compact('users', 'roles', 'departments', 'search', 'departmentFilter', 'roleCounts', 'totalUsers'));
    }

    /**
     * User Directory search. Every word must appear in the name or email, so
     * "Esmerelda R. Inghoy", "Esmerelda Inghoy", "Inghoy, Esmerelda" and
     * "inghoy" all match. A one-letter word (a middle initial) must start a
     * word of the name. The whole text also matches an email, and a role name
     * ("Teacher", "Super Admin") lists that role.
     */
    private function applyUserSearch($query, string $search): void
    {
        if ($search === '') {
            return;
        }

        // "!" escapes LIKE wildcards the same way in MySQL and SQLite.
        $like = fn (string $value) => str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
        $words = array_values(array_filter(
            array_map(fn ($word) => trim($word, '.'), preg_split('/[\s,]+/u', mb_strtolower($search), -1, PREG_SPLIT_NO_EMPTY)),
            fn ($word) => $word !== ''
        ));
        $roleNames = ['super admin' => 'super_admin', 'admin' => 'admin', 'administrator' => 'admin', 'teacher' => 'teacher', 'student' => 'student'];
        $role = $roleNames[mb_strtolower(preg_replace('/\s+/u', ' ', $search))] ?? null;

        $query->where(function ($matches) use ($search, $words, $role, $like) {
            $matches->whereRaw("LOWER(email) LIKE ? ESCAPE '!'", ['%'.$like(mb_strtolower($search)).'%']);

            if ($words !== []) {
                $matches->orWhere(function ($names) use ($words, $like) {
                    foreach ($words as $word) {
                        $names->where(function ($one) use ($word, $like) {
                            if (mb_strlen($word) === 1) {
                                $one->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$like($word).'%'])
                                    ->orWhereRaw("LOWER(name) LIKE ? ESCAPE '!'", ['% '.$like($word).'%']);
                            } else {
                                $one->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", ['%'.$like($word).'%'])
                                    ->orWhereRaw("LOWER(email) LIKE ? ESCAPE '!'", ['%'.$like($word).'%']);
                            }
                        });
                    }
                });
            }

            if ($role) {
                $matches->orWhereHas('roles', fn ($roles) => $roles->where('name', $role));
            }
        });
    }

    /**
     * Create Account form (Manuscript Figure 31: "Add User").
     */
    public function create()
    {
        $departments = Department::orderBy('name')->get();

        return view('users.create', compact('departments'));
    }

    /**
     * Create a new account (for example, an Administrator / Department Head).
     *
     * Teachers enter the EDP queue and confirm their email after review.
     * Other EDP-created accounts keep the existing trusted setup.
     */
    public function store(Request $request)
    {
        $request->merge($this->normalizePersonName($request->only(['first_name', 'middle_initial', 'last_name'])));

        $validated = $request->validate([
            ...$this->personNameRules(),
            // RFC format check only (no DNS lookup), so accounts can be
            // created even when the server has no internet access.
            'email' => ['required', 'string', 'email:rfc', 'max:255', Rule::unique(User::class)],
            'password' => $this->passwordRules(),
            'role' => ['required', 'string', Rule::exists('roles', 'name')],
            'department_id' => ['nullable', 'integer', Rule::exists('departments', 'id')],
        ], $this->personNameMessages());

        $nameAttributes = User::nameAttributes($validated['first_name'], $validated['middle_initial'] ?? null, $validated['last_name']);
        $validated['name'] = $nameAttributes['name'];

        $review = DB::transaction(function () use ($validated, $nameAttributes) {
            $user = User::create([
                ...$nameAttributes,
                'email' => $validated['email'],
                'password' => $validated['password'],
                'department_id' => $validated['department_id'] ?? null,
            ]);

            // Administrator and Super Admin accounts are verified at once.
            // Students verify their own email (link sent below); teachers
            // after the teacher review (link in the approval email).
            $user->forceFill([
                'email_verified_at' => in_array($validated['role'], ['teacher', 'student'], true) ? null : now(),
                'is_active' => true,
            ])->save();

            $role = Role::where('name', $validated['role'])->firstOrFail();

            $user->roles()->sync([$role->id]);

            return $role->name === 'teacher'
                ? StudentApplication::submitForTeacher($user, 'edp_created')
                : null;
        });

        // An Administrator created with a department is assigned to it: the
        // same informational email as the Assign page (no teachers).
        if ($validated['role'] === 'admin' && ! empty($validated['department_id'])) {
            User::where('email', $validated['email'])->first()?->notify(new DepartmentAdministratorAssigned(
                Department::findOrFail((int) $validated['department_id'])->name
            ));
        }

        // A student created here verifies their own email (no Study Load).
        if ($validated['role'] === 'student') {
            $student = User::where('email', $validated['email'])->firstOrFail();

            return VerificationEmail::send($student)
                ? redirect()->route('users.index')->with('success', 'Student account for '.$validated['name'].' created. A verification email was sent to '.$student->email.'.')
                : redirect()->route('users.index')
                    ->with('success', 'Student account for '.$validated['name'].' created.')
                    ->with('error', 'The verification email to '.$student->email.' could not be sent. The student can use "Resend verification email" after logging in, or you can mark the email as verified.');
        }

        return redirect()
            ->route('users.index')
            ->with('success', $review
                ? 'Teacher account created. Review the registration in Applications before the teacher verifies their email.'
                : 'Account for ' . $validated['name'] . ' created successfully.');
    }

    /**
     * Change a user's role (Super Admin only: the route is inside
     * `role:super_admin`). Every change needs a short reason and is written
     * to the audit log. Promoting someone to Super Admin also needs the
     * acting Super Admin's own password. Only an Administrator can be
     * promoted to Super Admin: a Student or Teacher never can (a new Super
     * Admin is created with Add User instead). The last active Super Admin
     * cannot be demoted, and nobody can remove their own Super Admin role.
     */
    public function updateRole(Request $request, User $user)
    {
        $promoting = $request->input('role') === 'super_admin' && ! $user->hasRole('super_admin');

        // Checked before the password, so a Student or Teacher is refused
        // with the right reason (and again below, inside the transaction).
        if ($promoting && ! $user->hasRole('admin')) {
            return back()->with('error', self::ONLY_ADMIN_PROMOTION_MESSAGE);
        }

        $validated = $request->validate([
            'role' => ['required', 'string', Rule::exists('roles', 'name')],
            'reason' => ['required', 'string', 'max:500'],
            'current_password' => [
                Rule::requiredIf($promoting),
                'nullable',
                'string',
                'current_password',
            ],
        ], [
            'reason.required' => 'Please give a short reason for this role change.',
            'reason.max' => 'The reason may not be longer than 500 characters.',
            'current_password.required' => 'Please re-enter your password to make this user a Super Admin.',
            'current_password.current_password' => 'The password you entered is incorrect. The role was not changed.',
        ]);

        // Prevent the Super Admin from removing their own Super Admin role
        if (
            $user->id === auth()->id() &&
            $validated['role'] !== 'super_admin'
        ) {
            return back()->with(
                'error',
                'You cannot remove your own Super Admin role.'
            );
        }

        $role = Role::where('name', $validated['role'])->firstOrFail();
        $reason = $validated['reason'];

        $result = DB::transaction(function () use ($user, $role, $reason) {
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            $oldRoles = $user->roles()->pluck('name')->sort()->values();

            if ($oldRoles->all() === [$role->name]) {
                return 'unchanged';
            }

            if (
                $role->name === 'super_admin'
                && ! $oldRoles->contains('super_admin')
                && ! $oldRoles->contains('admin')
            ) {
                return 'not_admin';
            }

            // The last active Super Admin must stay a Super Admin.
            if (
                $oldRoles->contains('super_admin')
                && $role->name !== 'super_admin'
                && ! $this->anotherActiveSuperAdminExists($user)
            ) {
                return 'last_super_admin';
            }

            $enteringTeacherRole = $role->name === 'teacher' && ! $user->hasRole('teacher');
            $user->roles()->sync([$role->id]);

            AuditLog::record(
                $role->name === 'super_admin' ? AuditLog::PROMOTED_SUPER_ADMIN : AuditLog::ROLE_CHANGED,
                $user,
                $oldRoles->implode(', ') ?: 'none',
                $role->name,
                $reason,
            );

            if (! $enteringTeacherRole) {
                return 'changed';
            }

            $user->forceFill(['email_verified_at' => null])->save();

            StudentApplication::submitForTeacher($user, 'role_change');

            return 'teacher_review';
        });

        return match ($result) {
            'last_super_admin' => back()->with('error', 'You cannot change the role of the last active Super Admin.'),
            'not_admin' => back()->with('error', self::ONLY_ADMIN_PROMOTION_MESSAGE),
            'unchanged' => back()->with('success', $user->name.' already has this role.'),
            'teacher_review' => back()->with('success', 'Teacher role assigned. EDP review and email confirmation are required before teacher access.'),
            default => back()->with('success', 'User role updated successfully.'),
        };
    }

    public function queueTeacherReview(User $user)
    {
        $review = DB::transaction(function () use ($user) {
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            abort_unless($user->hasRole('teacher'), 403);

            return $user->currentTeacherApplication()
                ?? StudentApplication::submitForTeacher($user, 'edp_legacy_review');
        });

        return redirect()->route('super-admin.student-applications.show', $review);
    }

    /**
     * Mark a user's email address as verified (Manuscript FR (n): the
     * Super Admin can verify user accounts). The EDP vouches for the address,
     * for example when the user did not receive the verification email.
     */
    public function verifyEmail(User $user)
    {
        return DB::transaction(function () use ($user) {
            $user = User::query()->lockForUpdate()->findOrFail($user->id);

            if ($user->hasRole('teacher')) {
                return back()->with('error', 'Teachers confirm their own email using the link sent after EDP approval.');
            }

            if ($user->hasVerifiedEmail()) {
                return back()->with('success', $user->name.'\'s email is already verified.');
            }

            if ($user->awaitingStudentApproval()) {
                return back()->with('error', $user->name.' has a student application that is still '.$user->applicationStatus().'. Approve it in Student Applications first; the student then verifies their email.');
            }

            $user->forceFill(['email_verified_at' => now()])->save();

            AuditLog::record(AuditLog::EMAIL_VERIFIED, $user, 'not verified', 'verified');

            return back()->with('success', $user->name.'\'s email has been marked as verified.');
        });
    }

    /**
     * Edit a user's name and email. Accounts are never deleted here.
     */
    public function edit(User $user)
    {
        return view('users.edit', compact('user'));
    }

    public function update(Request $request, User $user)
    {
        $request->merge($this->normalizePersonName($request->only(['first_name', 'middle_initial', 'last_name'])));

        // An account from before the name was split (no parts yet) may be
        // saved with the name fields left empty: its current name is kept.
        $keepLegacyName = $user->first_name === null
            && blank($request->input('first_name'))
            && blank($request->input('last_name'))
            && blank($request->input('middle_initial'));

        $validated = $request->validate([
            ...$this->personNameRules(required: ! $keepLegacyName),
            // RFC format check only (no DNS lookup), like account creation.
            'email' => [
                'required',
                'string',
                'email:rfc',
                'max:255',
                Rule::unique(User::class)->ignore($user->id),
            ],
        ], $this->personNameMessages());

        // A Super Admin, or a verified Administrator or Student, keeps the
        // current email until the new one is verified by its owner (no
        // lock-out): the new address is pending. Teachers are unchanged.
        $pendingEmail = PendingEmailChange::appliesTo($user) && $validated['email'] !== $user->email
            ? $validated['email']
            : null;

        $attributes = ['email' => $pendingEmail ? $user->email : $validated['email']];

        if (! $keepLegacyName) {
            $attributes += User::nameAttributes($validated['first_name'], $validated['middle_initial'] ?? null, $validated['last_name']);
        }

        $before = ['Name' => $user->name, 'Email' => $user->email];

        $user->updateAccountIdentity($attributes);

        $after = ['Name' => $user->name, 'Email' => $user->email];
        $changed = array_keys(array_diff_assoc($after, $before));

        if ($changed !== []) {
            AuditLog::record(
                AuditLog::DETAILS_UPDATED,
                $user,
                implode('; ', array_map(fn ($field) => $field.': '.$before[$field], $changed)),
                implode('; ', array_map(fn ($field) => $field.': '.$after[$field], $changed)),
            );
        }

        if ($pendingEmail) {
            if (! PendingEmailChange::request($user, $pendingEmail)) {
                PendingEmailChange::cancel($user);

                return redirect()
                    ->route('users.index')
                    ->with('error', $user->name.'\'s email was not changed: the verification link could not be sent to '.$pendingEmail.'. Please try again later.');
            }

            return redirect()
                ->route('users.index')
                ->with('success', 'A verification link was sent to '.$pendingEmail.'. '.$user->name.'\'s email changes to it after they open the link while signed in; until then it stays '.$user->email.'.');
        }

        return redirect()
            ->route('users.index')
            ->with('success', $user->name.'\'s details have been updated.');
    }

    /**
     * Activate or deactivate an account.
     *
     * A deactivated user cannot use the system: EnsureUserIsActive logs
     * them out on their next request. No data is deleted.
     */
    public function updateStatus(Request $request, User $user)
    {
        $validated = $request->validate([
            'is_active' => ['required', 'boolean'],
        ]);

        $activate = (bool) $validated['is_active'];

        if ($user->id === auth()->id() && ! $activate) {
            return back()->with(
                'error',
                'You cannot deactivate your own account.'
            );
        }

        if (! $activate && $user->hasRole('super_admin') && ! $this->anotherActiveSuperAdminExists($user)) {
            return back()->with('error', 'You cannot deactivate the last active Super Admin.');
        }

        $wasActive = $user->is_active !== false;

        DB::transaction(function () use ($user, $activate, $wasActive) {
            $user->forceFill([
                'is_active' => $activate,
            ])->save();

            if ($wasActive !== $activate) {
                AuditLog::record(
                    $activate ? AuditLog::ACTIVATED : AuditLog::DEACTIVATED,
                    $user,
                    $wasActive ? 'active' : 'deactivated',
                    $activate ? 'active' : 'deactivated',
                );
            }
        });

        return back()->with(
            'success',
            $user->name . ($activate ? ' has been activated.' : ' has been deactivated.')
        );
    }

    /**
     * True when an active Super Admin other than $user exists. A missing
     * is_active value counts as active (see EnsureUserIsActive).
     */
    private function anotherActiveSuperAdminExists(User $user): bool
    {
        return User::query()
            ->whereKeyNot($user->id)
            ->where(fn ($query) => $query->where('is_active', true)->orWhereNull('is_active'))
            ->whereHas('roles', fn ($query) => $query->where('name', 'super_admin'))
            ->exists();
    }
}
