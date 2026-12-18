<?php

namespace App\Users;

use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

/**
 * Password rules of the application (milestone 1 stored only a hash and defined no rules; they are
 * introduced in milestone 8) and the generator of temporary passwords.
 */
class PasswordPolicy
{
    public static function rule(): Password
    {
        return Password::min((int) config('contexico.users.password_min_length'))->letters()->numbers();
    }

    /**
     * A random temporary password that satisfies the rule; it is shown once and never stored readable.
     */
    public static function temporary(): string
    {
        return Str::password((int) config('contexico.users.temp_password_length'), letters: true, numbers: true, symbols: false);
    }
}
