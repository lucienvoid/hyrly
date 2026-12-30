<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $uuid
 * @property int $actor_user_id
 * @property int $organization_id
 * @property string $reason
 * @property string $mode
 * @property Carbon|null $two_factor_verified_at
 * @property string|null $verification_method
 * @property Carbon $started_at
 * @property Carbon $expires_at
 * @property Carbon|null $ended_at
 * @property int|null $ended_by_user_id
 * @property string|null $ip_address
 * @property string|null $user_agent
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'actor_user_id',
    'organization_id',
    'reason',
    'mode',
    'started_at',
    'expires_at',
    'ended_at',
    'ended_by_user_id',
    'ip_address',
    'user_agent',
])]
class SupportAccessSession extends Model
{
    public const MODE_READ_ONLY = 'read_only';

    public const MODE_READ_WRITE = 'read_write';

    public const VERIFICATION_METHOD_TOTP = 'totp';

    /**
     * @var array<int, string>
     */
    public const ACCEPTED_VERIFICATION_METHODS = [
        self::VERIFICATION_METHOD_TOTP,
    ];

    protected static function booted(): void
    {
        static::creating(function (SupportAccessSession $session): void {
            if (! $session->uuid) {
                $session->uuid = (string) Str::uuid();
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'two_factor_verified_at' => 'datetime',
            'started_at' => 'datetime',
            'expires_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query
            ->whereNull('ended_at')
            ->where('expires_at', '>', now());
    }

    public function isActive(): bool
    {
        return $this->ended_at === null && $this->expires_at->isFuture();
    }

    public function isReadOnly(): bool
    {
        return $this->mode !== self::MODE_READ_WRITE;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function endedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ended_by_user_id');
    }
}
