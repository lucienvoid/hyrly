<?php

namespace App\Models;

use App\Enums\OrganizationRole;
use App\Enums\PlatformRole;
use App\Services\Security\SessionRevocationService;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;

/**
 * @property int $id
 * @property string $name
 * @property string $username
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property PlatformRole|null $platform_role
 * @property bool $is_active
 * @property Carbon|null $last_login_at
 * @property string $password
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'username', 'email', 'password'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
class User extends Authenticatable implements MustVerifyEmail, PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    protected static function booted(): void
    {
        static::saved(function (User $user): void {
            if ($user->wasChanged('is_active') && ! $user->is_active) {
                app(SessionRevocationService::class)->revokeAllForUser($user);
            }
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'platform_role' => PlatformRole::class,
            'is_active' => 'boolean',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_confirmed_at' => 'datetime',
        ];
    }

    /**
     * Normalize emails consistently to trimmed lowercase.
     *
     * @return Attribute<string, string>
     */
    protected function email(): Attribute
    {
        return Attribute::make(
            set: fn (string $value): string => Str::lower(trim($value)),
        );
    }

    /**
     * Normalize usernames consistently to trimmed lowercase.
     *
     * @return Attribute<string, string>
     */
    protected function username(): Attribute
    {
        return Attribute::make(
            set: fn (string $value): string => Str::lower(trim($value)),
        );
    }

    /**
     * @return HasMany<OrganizationMembership, $this>
     */
    public function organizationMemberships(): HasMany
    {
        return $this->hasMany(OrganizationMembership::class);
    }

    /**
     * @return BelongsToMany<Organization, $this>
     */
    public function organizations(): BelongsToMany
    {
        return $this->belongsToMany(Organization::class, 'organization_memberships')
            ->withPivot(['role_id', 'status', 'joined_at'])
            ->withTimestamps();
    }

    /**
     * @return HasMany<SupportAccessSession, $this>
     */
    public function supportAccessSessions(): HasMany
    {
        return $this->hasMany(SupportAccessSession::class, 'actor_user_id');
    }

    public function isPlatformSuperAdmin(): bool
    {
        return $this->platform_role === PlatformRole::SuperAdmin && $this->is_active;
    }

    public function isPlatformAdmin(): bool
    {
        return $this->platform_role === PlatformRole::PlatformAdmin && $this->is_active;
    }

    public function hasPlatformAccess(): bool
    {
        return $this->platform_role !== null && $this->is_active;
    }

    public function requiresTwoFactorEnforcement(): bool
    {
        return $this->hasPlatformAccess();
    }

    /**
     * Check whether the user holds any active organization-scoped membership in the given organization.
     */
    public function belongsToOrganization(Organization $organization): bool
    {
        return $this->organizationMemberships()
            ->where('organization_id', $organization->id)
            ->where('status', OrganizationMembership::STATUS_ACTIVE)
            ->whereHas('role', fn ($query) => $query->where('scope', Role::SCOPE_ORGANIZATION))
            ->exists();
    }

    /**
     * Check whether the user holds one of the specified organization-scoped roles.
     *
     * @param  OrganizationRole|string|array<int, OrganizationRole|string>  $roles
     */
    public function hasOrganizationRole(Organization $organization, OrganizationRole|string|array $roles): bool
    {
        $slugs = array_map(
            fn (OrganizationRole|string $role): string => $role instanceof OrganizationRole ? $role->value : $role,
            is_array($roles) ? $roles : [$roles],
        );

        return $this->organizationMemberships()
            ->where('organization_id', $organization->id)
            ->where('status', OrganizationMembership::STATUS_ACTIVE)
            ->whereHas('role', fn ($query) => $query
                ->where('scope', Role::SCOPE_ORGANIZATION)
                ->whereIn('slug', $slugs))
            ->exists();
    }

    /**
     * Use the user's normalized email address for TOTP authenticator QR labels.
     */
    public function twoFactorQrCodeUrl(): string
    {
        return app(TwoFactorAuthenticationProvider::class)->qrCodeUrl(
            config('app.name'),
            $this->email,
            Fortify::currentEncrypter()->decrypt($this->two_factor_secret),
        );
    }

    /**
     * Retrieve an active, unexpired, unrevoked support access session for an organization.
     * Requires confirmed two-factor authentication as a single source of truth.
     */
    public function activeSupportAccessFor(Organization $organization): ?SupportAccessSession
    {
        if (! $this->hasPlatformAccess() || ! $this->hasEnabledTwoFactorAuthentication()) {
            return null;
        }

        /** @var SupportAccessSession|null $session */
        $session = $this->supportAccessSessions()
            ->active()
            ->where('organization_id', $organization->id)
            ->latest('started_at')
            ->first();

        return $session;
    }
}
