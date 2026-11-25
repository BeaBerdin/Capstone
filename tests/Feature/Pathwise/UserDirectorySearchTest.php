<?php

use App\Models\User;

/*
| User Management > User Directory search (Super Admin). The search runs on
| the server, with pagination, so it also works after wire:navigate.
*/

beforeEach(function () {
    $this->seed(\Database\Seeders\RoleSeeder::class);
    $this->edp = pathwiseUser('super_admin', [
        'name' => 'Directory Admin', 'email' => 'edp@pathwise.test',
    ]);
    $this->esmerelda = pathwiseUser('admin', User::nameAttributes('Esmerelda', 'R', 'Inghoy') + [
        'email' => 'esme.inghoy@pathwise.test',
    ]);
    $this->others = collect([
        pathwiseUser('teacher', User::nameAttributes('Michael', 'D', 'Rebliza') + ['email' => 'mrebliza@pathwise.test']),
        pathwiseUser('student', User::nameAttributes('Jason', null, 'Son') + ['email' => 'jason.son@pathwise.test']),
        pathwiseUser('student', User::nameAttributes('Rina', null, 'Esmer') + ['email' => 'rina@pathwise.test']),
    ]);
});

function directoryNames($test, array $query): array
{
    return $test->actingAs($test->edp)
        ->get(route('users.index', $query))
        ->assertOk()
        ->viewData('users')
        ->getCollection()
        ->pluck('name')
        ->all();
}

test('a full name finds the user with or without the middle initial, in any order and case', function (string $search) {
    expect(directoryNames($this, ['search' => $search]))->toBe(['Esmerelda R. Inghoy']);
})->with([
    'full name' => 'Esmerelda R. Inghoy',
    'without the initial' => 'Esmerelda Inghoy',
    'initial without a period' => 'esmerelda r inghoy',
    'last, first' => 'Inghoy, Esmerelda',
    'last, first M.' => 'Inghoy, Esmerelda R.',
    'last name only' => 'Inghoy',
    'partial, upper case' => 'INGH',
    'extra spaces' => '  Esmerelda    Inghoy  ',
]);

test('a search also matches the email', function () {
    expect(directoryNames($this, ['search' => 'esme.inghoy@pathwise.test']))->toBe(['Esmerelda R. Inghoy'])
        ->and(directoryNames($this, ['search' => 'mrebliza@']))->toBe(['Michael D. Rebliza']);
});

test('a wrong middle initial or unrelated words do not match', function () {
    expect(directoryNames($this, ['search' => 'Esmerelda Q. Inghoy']))->toBe([])
        ->and(directoryNames($this, ['search' => 'Inghoy Rebliza']))->toBe([]);
});

test('a role name lists that role', function () {
    expect(directoryNames($this, ['search' => 'Teacher']))->toBe(['Michael D. Rebliza']);
});

test('LIKE wildcards in the search are treated as text', function () {
    expect(directoryNames($this, ['search' => '%']))->toBe([])
        ->and(directoryNames($this, ['search' => '_']))->toBe([]);
});

test('no match shows No users found', function () {
    $this->actingAs($this->edp)
        ->get(route('users.index', ['search' => 'Nobody Here']))
        ->assertOk()
        ->assertSee('No users found')
        ->assertSee('No users match &ldquo;Nobody Here&rdquo;', false)
        ->assertDontSee('esme.inghoy@pathwise.test');
});

test('the directory is paginated and pages keep the search', function () {
    foreach (range(1, 20) as $n) {
        pathwiseUser('student', User::nameAttributes('Sample', null, 'Learner'.$n) + ['email' => "learner{$n}@pathwise.test"]);
    }

    $first = $this->actingAs($this->edp)->get(route('users.index', ['search' => 'Sample']))->assertOk();
    $page = $first->viewData('users');
    expect($page->total())->toBe(20)
        ->and($page->count())->toBe(15)
        ->and($page->url(2))->toContain('search=Sample');
    $first->assertSee('20 users found for &ldquo;Sample&rdquo;', false);

    $second = $this->get(route('users.index', ['search' => 'Sample', 'page' => 2]))->assertOk()->viewData('users');
    expect($second->count())->toBe(5)
        ->and($second->getCollection()->pluck('name')->every(fn ($name) => str_starts_with($name, 'Sample ')))->toBeTrue();

    // Without a search, every account is listed across pages (25 here).
    expect($this->get(route('users.index'))->viewData('users')->total())->toBe(User::count());
});

test('the summary cards count every account, not only the page or the search', function () {
    $response = $this->actingAs($this->edp)->get(route('users.index', ['search' => 'Inghoy']))->assertOk();

    expect($response->viewData('roleCounts')['student'])->toBe(2)
        ->and($response->viewData('roleCounts')['teacher'])->toBe(1)
        ->and($response->viewData('totalUsers'))->toBe(5);
});

test('the search text is escaped in the results summary', function () {
    $this->actingAs($this->edp)
        ->get(route('users.index', ['search' => '<b>Inghoy</b>']))
        ->assertOk()
        ->assertDontSee('<b>Inghoy</b>', false)
        ->assertSee('&lt;b&gt;Inghoy&lt;/b&gt;', false);
});

test('the search box is a real form field that keeps its value', function () {
    $this->actingAs($this->edp)
        ->get(route('users.index', ['search' => 'Inghoy, Esmerelda']))
        ->assertOk()
        ->assertSee('name="search"', false)
        ->assertSee('value="Inghoy, Esmerelda"', false)
        ->assertSee('data-user-results', false);
});
