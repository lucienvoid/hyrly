<?php

namespace App\Actions\Fortify;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\CreatesNewUsers;

class CreateNewUser implements CreatesNewUsers
{
    use PasswordValidationRules, ProfileValidationRules;

    /**
     * Validate and create a newly registered user.
     *
     * Self-registration never grants platform privileges regardless of email address.
     *
     * @param  array<string, mixed>  $input
     */
    public function create(array $input): User
    {
        $normalized = [
            'name' => is_string($input['name'] ?? null) ? trim($input['name']) : '',
            'username' => is_string($input['username'] ?? null) ? Str::lower(trim($input['username'])) : '',
            'email' => is_string($input['email'] ?? null) ? Str::lower(trim($input['email'])) : '',
            'password' => $input['password'] ?? '',
            'password_confirmation' => $input['password_confirmation'] ?? '',
        ];

        Validator::make($normalized, [
            ...$this->profileRules(),
            'password' => $this->passwordRules(),
        ])->validate();

        return User::create([
            'name' => $normalized['name'],
            'username' => $normalized['username'],
            'email' => $normalized['email'],
            'password' => $normalized['password'],
        ]);
    }
}
