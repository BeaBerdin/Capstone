<?php

use App\Support\PasswordRequirements;
use Illuminate\Support\Facades\Password as PasswordBroker;
use Illuminate\Validation\Rules\Password;

/*
| Panel revision: password rules are checked live while typing, and every
| password field has a show/hide toggle. Server validation is unchanged.
*/

function pfDom(string $html): DOMXPath
{
    $dom = new DOMDocument();
    libxml_use_internal_errors(true);
    $dom->loadHTML($html);
    libxml_clear_errors();

    return new DOMXPath($dom);
}

function pfRules(string $html, string $for): array
{
    $items = pfDom($html)->query('//ul[@data-password-checklist="'.$for.'"]/li/@data-password-rule');

    return collect(iterator_to_array($items))->map(fn ($attr) => $attr->value)->all();
}

afterEach(function () {
    Password::defaults(null);
});

test('the checklist mirrors the server rules outside production: at least 8 characters', function () {
    expect(PasswordRequirements::checklist())->toBe([
        ['rule' => 'min:8', 'label' => 'At least 8 characters', 'live' => true],
    ]);
});

test('the checklist mirrors the live-site rules: 12 characters, mixed case, number, symbol, breach check', function () {
    Password::defaults(fn () => Password::min(12)->mixedCase()->letters()->numbers()->symbols()->uncompromised());

    expect(collect(PasswordRequirements::checklist())->pluck('rule')->all())
        ->toBe(['min:12', 'mixed', 'numbers', 'symbols', 'uncompromised'])
        ->and(collect(PasswordRequirements::checklist())->firstWhere('rule', 'uncompromised')['live'])->toBeFalse();

    $html = $this->get(route('register'))->assertOk()->getContent();
    expect(pfRules($html, 'password'))->toBe(['min:12', 'mixed', 'numbers', 'symbols', 'uncompromised', 'match']);
});

test('register shows the live checklist and a show/hide toggle on both password fields', function () {
    $html = $this->get(route('register'))->assertOk()->getContent();
    $dom = pfDom($html);

    expect(pfRules($html, 'password'))->toBe(['min:8', 'match'])
        ->and($dom->query('//ul[@data-password-checklist="password" and @data-password-confirm="password_confirmation"]')->length)->toBe(1)
        ->and($dom->query('//button[@data-password-toggle="password"]')->length)->toBe(1)
        ->and($dom->query('//button[@data-password-toggle="password_confirmation"]')->length)->toBe(1)
        ->and(substr_count($html, 'window.__pathwisePasswordTools = true'))->toBe(1);
});

test('login has a show/hide toggle', function () {
    $dom = pfDom($this->get(route('login'))->assertOk()->getContent());

    expect($dom->query('//button[@data-password-toggle="password" and @aria-label="Show password"]')->length)->toBe(1);
});

test('reset password shows the live checklist next to the viewable password fields', function () {
    $html = $this->get(route('password.reset', ['token' => 'token', 'email' => 'a@example.com']))->assertOk()->getContent();
    $dom = pfDom($html);

    expect(pfRules($html, 'password'))->toBe(['min:8', 'match'])
        ->and($dom->query('//input[@id="password" and @type="password"]')->length)->toBe(1)
        ->and($dom->query('//input[@id="password_confirmation" and @type="password"]')->length)->toBe(1);
});

test('change password shows the live checklist', function () {
    $user = pathwiseUser('student');

    $html = $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('security.edit'))->assertOk()->getContent();
    $dom = pfDom($html);

    expect(pfRules($html, 'new_password'))->toBe(['min:8', 'match'])
        ->and($dom->query('//input[@id="new_password"]')->length)->toBe(1)
        ->and($dom->query('//input[@id="new_password_confirmation"]')->length)->toBe(1);
});

test('Add User shows the live checklist and toggles; the Super Admin role confirmation has a toggle', function () {
    $admin = pathwiseUser('super_admin');

    $create = $this->actingAs($admin)->get(route('users.create'))->assertOk()->getContent();
    $dom = pfDom($create);
    expect(pfRules($create, 'password'))->toBe(['min:8', 'match'])
        ->and($dom->query('//button[@data-password-toggle="password"]')->length)->toBe(1)
        ->and($dom->query('//button[@data-password-toggle="password_confirmation"]')->length)->toBe(1);

    $index = pfDom($this->actingAs($admin)->get(route('users.index'))->assertOk()->getContent());
    expect($index->query('//button[@data-password-toggle="role-dialog-password"]')->length)->toBe(1);
});

test('every password input in the app has a toggle (plain inputs) or is a Flux viewable input', function () {
    $files = collect(\Illuminate\Support\Facades\File::allFiles(resource_path('views')))
        ->filter(fn ($file) => str_ends_with($file->getFilename(), '.blade.php'));

    $missing = [];
    foreach ($files as $file) {
        $source = $file->getContents();

        // Plain <input type="password" id="..."> must have a matching toggle.
        preg_match_all('/<input\b[^>]*type="password"[^>]*>/s', $source, $inputs);
        foreach ($inputs[0] as $input) {
            preg_match('/\bid="([^"]+)"/', $input, $id);
            if (! $id || ! str_contains($source, '<x-password-toggle for="'.$id[1].'"')) {
                $missing[] = $file->getRelativePathname().': '.trim(preg_replace('/\s+/', ' ', $input));
            }
        }

        // Flux password inputs must be viewable.
        preg_match_all('/<flux:input\b[^>]*type="password"[^>]*\/>/s', $source, $flux);
        foreach ($flux[0] as $input) {
            if (! preg_match('/\bviewable\b/', $input)) {
                $missing[] = $file->getRelativePathname().': '.trim(preg_replace('/\s+/', ' ', $input));
            }
        }
    }

    expect($missing)->toBe([]);
});

test('server-side password validation is unchanged: a short password is still rejected', function () {
    $this->post(route('register.store'), [
        'first_name' => 'Short', 'last_name' => 'Password', 'email' => 'short@example.com',
        'role' => 'teacher', 'password' => 'abc', 'password_confirmation' => 'abc',
    ])->assertSessionHasErrors('password');
});
