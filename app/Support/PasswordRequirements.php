<?php

namespace App\Support;

use Illuminate\Validation\Rules\Password;

/**
 * The password rules in effect, as a checklist the browser can check live.
 *
 * Read from Password::default() (configured in AppServiceProvider), so the
 * checklist always matches what the server validates: on the live site at
 * least 12 characters with upper and lower case letters, a number and a
 * symbol, and not found in a known data breach; elsewhere at least 8
 * characters. The server-side validation itself is not changed here.
 */
final class PasswordRequirements
{
    /**
     * rule: what the browser checks (min:N, mixed, letters, numbers, symbols).
     * "uncompromised" cannot be checked in the browser, so it is listed with
     * live = false and is checked when the form is submitted.
     *
     * @return list<array{rule: string, label: string, live: bool}>
     */
    public static function checklist(): array
    {
        $applied = Password::default()->appliedRules();
        $min = max(1, (int) ($applied['min'] ?? 8));

        $items = [['rule' => 'min:'.$min, 'label' => "At least {$min} characters", 'live' => true]];

        if ($applied['mixedCase'] ?? false) {
            $items[] = ['rule' => 'mixed', 'label' => 'An uppercase and a lowercase letter', 'live' => true];
        } elseif ($applied['letters'] ?? false) {
            $items[] = ['rule' => 'letters', 'label' => 'At least one letter', 'live' => true];
        }

        if ($applied['numbers'] ?? false) {
            $items[] = ['rule' => 'numbers', 'label' => 'At least one number', 'live' => true];
        }

        if ($applied['symbols'] ?? false) {
            $items[] = ['rule' => 'symbols', 'label' => 'At least one symbol (e.g. ! @ # $)', 'live' => true];
        }

        if ($applied['uncompromised'] ?? false) {
            $items[] = ['rule' => 'uncompromised', 'label' => 'Not found in a known data breach (checked when you submit)', 'live' => false];
        }

        return $items;
    }
}
