<?php

namespace App\Actions\Fortify;

use App\Concerns\PasswordValidationRules;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Security\SessionRevocationService;
use Illuminate\Support\Facades\Validator;
use Laravel\Fortify\Contracts\ResetsUserPasswords;

class ResetUserPassword implements ResetsUserPasswords
{
    use PasswordValidationRules;

    /**
     * Validate and reset the user's forgotten password, revoking every active session.
     *
     * @param  array<string, string>  $input
     */
    public function reset(User $user, array $input): void
    {
        Validator::make($input, [
            'password' => $this->passwordRules(),
        ])->validate();

        $user->forceFill([
            'password' => $input['password'],
        ])->save();

        app(SessionRevocationService::class)->revokeAllForUser($user);

        AuditLog::record(
            action: 'auth.password_reset',
            actor: $user,
            subject: $user,
            request: request(),
        );
    }
}
