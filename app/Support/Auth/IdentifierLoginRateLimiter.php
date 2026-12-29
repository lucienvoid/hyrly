<?php

namespace App\Support\Auth;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\LoginRateLimiter;

class IdentifierLoginRateLimiter extends LoginRateLimiter
{
    /**
     * Build a canonical throttle key shared by Fortify's login limiter and
     * `LoginRateLimiter` so alternating username/email shares one bucket.
     */
    public static function keyForRequest(Request $request): string
    {
        $rawIdentifier = $request->input(Fortify::username());
        $identifier = is_string($rawIdentifier) ? Str::lower(trim($rawIdentifier)) : '';
        $user = self::findUserByIdentifier($identifier);

        if ($user !== null) {
            return 'user:'.$user->id.'|'.$request->ip();
        }

        return Str::transliterate($identifier.'|'.$request->ip());
    }

    /**
     * Look up a user by normalized email or username.
     */
    public static function findUserByIdentifier(string $identifier): ?User
    {
        if ($identifier === '') {
            return null;
        }

        $isEmail = filter_var($identifier, FILTER_VALIDATE_EMAIL) !== false;

        /** @var User|null $user */
        $user = User::query()
            ->where($isEmail ? 'email' : 'username', $identifier)
            ->first();

        return $user;
    }

    /**
     * Resolve the user by normalized email or username so Fortify never queries
     * a non-existent `identifier` column and rate limits cannot be bypassed by
     * switching between username and email.
     */
    protected function resolveUser(Request $request): ?Authenticatable
    {
        $rawIdentifier = $request->input(Fortify::username());

        if (! is_string($rawIdentifier)) {
            return null;
        }

        return self::findUserByIdentifier(Str::lower(trim($rawIdentifier)));
    }
}
