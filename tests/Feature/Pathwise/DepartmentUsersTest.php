<?php

use App\Models\AuditLog;
use App\Models\Course;
use App\Models\Department;
use App\Models\Enrollment;
use App\Models\User;
use Illuminate\Support\Facades\Notification;

/*
| Departments (Super Admin): View users, Remove from a department, one
| department per user, delete refused while users remain (Case-053), and the
| Department column / filter in the User Directory.
*/

beforeEach(function () {
    $this->withoutVite();
    Notification::fake();
    $this->seed(\Database\Seeders\RoleSeeder::class);
    $this->edp = pathwiseUser('super_admin');
    $this->computing = Department::create(['name' => 'College of Computer Studies', 'code' => 'CCS']);
    $this->nursing = Department::create(['name' => 'College of Nursing']);
});

test('the users label and View users list a department\'s users with name, email, role and status', function () {
    $head = pathwiseUser('admin', User::nameAttributes('Esmerelda', 'R', 'Inghoy') + [
        'email' => 'esme@pathwise.test', 'department_id' => $this->computing->id,
    ]);
    $teacher = pathwiseApprovedTeacher(['name' => 'Michael D. Rebliza', 'email' => 'mike@pathwise.test',
        'department_id' => $this->computing->id, 'is_active' => false]);
    $outsider = pathwiseUser('admin', ['email' => 'nurse-head@pathwise.test', 'department_id' => $this->nursing->id]);

    $this->actingAs($this->edp)->get(route('departments.index'))->assertOk()
        ->assertSee(route('departments.users', $this->computing), false)
        ->assertSee('View users');

    $this->get(route('departments.users', $this->computing))->assertOk()
        ->assertSeeInOrder(['Esmerelda R. Inghoy', 'esme@pathwise.test', 'Administrator', 'Active'])
        ->assertSeeInOrder(['Michael D. Rebliza', 'mike@pathwise.test', 'Teacher', 'Inactive'])
        ->assertSee(route('departments.users.remove', [$this->computing, $head]), false)
        ->assertDontSee($outsider->email)
        ->assertSee('Remove Esmerelda R. Inghoy from College of Computer Studies?', false);
});

test('Remove clears only the department, keeps the user\'s data and records it in the Audit Log', function () {
    $teacher = pathwiseApprovedTeacher(['department_id' => $this->computing->id]);
    $course = pathwiseCourse($teacher, ['title' => 'Kept course', 'status' => 'published']);
    $student = pathwiseUser('student', ['department_id' => $this->computing->id]);
    $enrollment = Enrollment::create(['course_id' => $course->id, 'student_id' => $student->id,
        'status' => 'active', 'enrolled_at' => now(), 'progress_percentage' => 40]);
    $before = $teacher->fresh()->only(['name', 'email', 'is_active', 'email_verified_at']);

    foreach ([$teacher, $student] as $user) {
        $this->actingAs($this->edp)
            ->delete(route('departments.users.remove', [$this->computing, $user]))
            ->assertRedirect(route('departments.users', $this->computing))
            ->assertSessionHas('success', $user->name.' was removed from College of Computer Studies. They are now listed under Unassigned Users.')
            ->assertSessionMissing('warning');
        expect($user->fresh()->department_id)->toBeNull();
    }

    expect($teacher->fresh()->only(array_keys($before)))->toEqual($before)
        ->and($teacher->fresh()->hasRole('teacher'))->toBeTrue()
        ->and(Course::find($course->id)?->teacher_id)->toBe($teacher->id)
        ->and($enrollment->fresh()->progress_percentage)->toEqual(40)
        ->and($this->computing->users()->count())->toBe(0);

    $log = AuditLog::where('action', AuditLog::DEPARTMENT_REMOVED)->where('target_user_id', $teacher->id)->sole();
    expect($log->actor_id)->toBe($this->edp->id)
        ->and($log->old_value)->toBe('College of Computer Studies')
        ->and($log->new_value)->toBe('No department')
        ->and($log->actionLabel())->toBe('Removed from department');

    // Unassigned users can be assigned elsewhere.
    $this->post(route('departments.assign.store'), ['user_id' => $teacher->id, 'department_id' => $this->nursing->id])
        ->assertSessionHasNoErrors()->assertSessionHas('success', 'Department assigned successfully.');
    expect((int) $teacher->fresh()->department_id)->toBe($this->nursing->id);
});

test('removing the only Administrator warns before and after', function () {
    $head = pathwiseUser('admin', ['name' => 'Only Head', 'department_id' => $this->computing->id]);

    $this->actingAs($this->edp)->get(route('departments.users', $this->computing))->assertOk()
        ->assertSee('Only Administrator')
        ->assertSee('Only Head is the only Administrator of College of Computer Studies', false);

    $this->delete(route('departments.users.remove', [$this->computing, $head]))
        ->assertSessionHas('warning', 'College of Computer Studies now has no Administrator, so no one can review its courses until another Administrator is assigned.');
    expect($head->fresh()->department_id)->toBeNull();
});

test('no only-Administrator warning when another Administrator remains', function () {
    $first = pathwiseUser('admin', ['department_id' => $this->computing->id]);
    pathwiseUser('admin', ['department_id' => $this->computing->id]);

    $this->actingAs($this->edp)->get(route('departments.users', $this->computing))->assertOk()
        ->assertDontSee('Only Administrator');
    $this->delete(route('departments.users.remove', [$this->computing, $first]))
        ->assertSessionHas('success')->assertSessionMissing('warning');
});

test('a user who is not in that department is not removed from another one', function () {
    $nurseHead = pathwiseUser('admin', ['department_id' => $this->nursing->id]);

    $this->actingAs($this->edp)
        ->delete(route('departments.users.remove', [$this->computing, $nurseHead]))
        ->assertSessionHas('error');

    expect((int) $nurseHead->fresh()->department_id)->toBe($this->nursing->id)
        ->and(AuditLog::where('action', AuditLog::DEPARTMENT_REMOVED)->count())->toBe(0);
});

test('Assign shows users already in a department as disabled and the server refuses a second department', function () {
    $assigned = pathwiseUser('admin', ['name' => 'Assigned Head', 'email' => 'assigned@pathwise.test',
        'department_id' => $this->computing->id]);
    $free = pathwiseUser('teacher', ['email' => 'free@pathwise.test']);

    $page = $this->actingAs($this->edp)->get(route('departments.assign'))->assertOk();
    $document = new DOMDocument();
    $document->loadHTML($page->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
    $option = fn (User $user) => (new DOMXPath($document))->query('//select[@name="user_id"]/option[@value="'.$user->id.'"]')->item(0);
    expect($option($assigned)->hasAttribute('disabled'))->toBeTrue()
        ->and($option($assigned)->textContent)->toContain('(Already assigned to College of Computer Studies)')
        ->and($option($free)->hasAttribute('disabled'))->toBeFalse();

    foreach ([$this->nursing, $this->computing] as $target) {
        $this->from(route('departments.assign'))
            ->post(route('departments.assign.store'), ['user_id' => $assigned->id, 'department_id' => $target->id])
            ->assertRedirect(route('departments.assign'))
            ->assertSessionHas('error', 'Already assigned to College of Computer Studies. To move Assigned Head, remove them from that department first using View users.');
    }
    expect((int) $assigned->fresh()->department_id)->toBe($this->computing->id);
});

test('Case-044 and Case-045 still hold: only administrators and teachers are listed, and a student is refused', function () {
    $student = pathwiseUser('student', ['email' => 'learner@pathwise.test']);
    pathwiseUser('admin', ['email' => 'head@pathwise.test']);

    $this->actingAs($this->edp)->get(route('departments.assign'))->assertOk()
        ->assertSee('head@pathwise.test')->assertDontSee('learner@pathwise.test');
    $this->post(route('departments.assign.store'), ['user_id' => $student->id, 'department_id' => $this->computing->id])
        ->assertSessionHas('error', 'Only admins and teachers can be assigned to a department.');
    expect($student->fresh()->department_id)->toBeNull();
});

test('Case-053: a department with users is kept with the count; after removing them, Case-052 deletes it', function () {
    $head = pathwiseUser('admin', ['department_id' => $this->computing->id]);
    $teacher = pathwiseApprovedTeacher(['department_id' => $this->computing->id]);

    $this->actingAs($this->edp)->delete(route('departments.destroy', $this->computing))
        ->assertRedirect(route('departments.index'))
        ->assertSessionHas('error', 'Cannot delete this department because 2 user(s) are assigned to it. Remove them first using View users.');
    expect(Department::find($this->computing->id))->not->toBeNull()
        ->and((int) $head->fresh()->department_id)->toBe($this->computing->id);

    foreach ([$head, $teacher] as $user) {
        $this->delete(route('departments.users.remove', [$this->computing, $user]));
    }
    $this->delete(route('departments.destroy', $this->computing))
        ->assertSessionHas('success', 'Department deleted successfully.');
    expect(Department::find($this->computing->id))->toBeNull()
        ->and(User::whereKey([$head->id, $teacher->id])->count())->toBe(2);
});

test('Case-054: only the Super Admin can view or remove department users', function (string $role) {
    $member = pathwiseUser('teacher', ['department_id' => $this->computing->id]);
    $actor = pathwiseRoleBoundaryUser($role, ['department_id' => $this->computing->id]);

    $this->actingAs($actor)->get(route('departments.users', $this->computing))->assertForbidden();
    $this->delete(route('departments.users.remove', [$this->computing, $member]))->assertForbidden();

    expect((int) $member->fresh()->department_id)->toBe($this->computing->id);
})->with(['admin', 'teacher', 'student']);

test('the User Directory shows the department and filters by it together with search and pagination', function () {
    $ccsHead = pathwiseUser('admin', ['name' => 'Sample Head', 'department_id' => $this->computing->id]);
    $nurse = pathwiseUser('teacher', ['name' => 'Sample Nurse', 'department_id' => $this->nursing->id]);
    foreach (range(1, 16) as $n) {
        pathwiseUser('teacher', ['name' => "Sample Teacher {$n}", 'department_id' => $this->computing->id]);
    }
    $this->actingAs($this->edp);
    $names = fn (array $query) => $this->get(route('users.index', $query))->assertOk()->viewData('users');

    $this->get(route('users.index', ['search' => 'Sample Head']))->assertOk()
        ->assertSee('Department')->assertSee('CCS');

    $ccs = $names(['department' => $this->computing->id]);
    expect($ccs->total())->toBe(17)
        ->and($ccs->count())->toBe(15)
        ->and($ccs->url(2))->toContain('department='.$this->computing->id)
        ->and($ccs->getCollection()->pluck('department_id')->unique()->all())->toBe([$this->computing->id]);

    expect($names(['department' => $this->computing->id, 'search' => 'Sample Head'])->getCollection()->pluck('id')->all())->toBe([$ccsHead->id])
        ->and($names(['department' => $this->nursing->id, 'search' => 'Sample'])->getCollection()->pluck('id')->all())->toBe([$nurse->id])
        ->and($names(['department' => $this->nursing->id, 'search' => 'Sample Head'])->total())->toBe(0)
        ->and($names(['department' => 'none'])->getCollection()->pluck('department_id')->unique()->all())->toBe([null])
        ->and($names(['department' => 'not-a-department'])->total())->toBe(User::count());

    $this->get(route('users.index', ['department' => $this->nursing->id, 'search' => 'Sample Head']))
        ->assertSee('No users found');
});
