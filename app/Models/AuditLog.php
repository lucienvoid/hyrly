<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Append-only security & governance audit log.
 *
 * @property int $id
 * @property int|null $actor_user_id
 * @property int|null $organization_id
 * @property int|null $support_access_session_id
 * @property string $action
 * @property string|null $subject_type
 * @property string|null $subject_id
 * @property array<string, mixed>|null $metadata
 * @property string|null $ip_address
 * @property string|null $user_agent
 * @property Carbon $created_at
 */
#[Fillable([
    'actor_user_id',
    'organization_id',
    'support_access_session_id',
    'action',
    'subject_type',
    'subject_id',
    'metadata',
    'ip_address',
    'user_agent',
    'created_at',
])]
class AuditLog extends Model
{
    public $timestamps = false;

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new \LogicException('Audit logs are immutable and cannot be modified.');
        });

        static::deleting(function (): void {
            throw new \LogicException('Audit logs are immutable and cannot be deleted.');
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /**
     * Record an immutable audit log entry.
     *
     * @param  array<string, mixed>  $metadata
     */
    public static function record(
        string $action,
        ?User $actor = null,
        ?Organization $organization = null,
        ?SupportAccessSession $supportAccessSession = null,
        ?Model $subject = null,
        array $metadata = [],
        ?Request $request = null,
    ): self {
        return self::query()->create([
            'actor_user_id' => $actor?->id,
            'organization_id' => $organization?->id,
            'support_access_session_id' => $supportAccessSession?->id,
            'action' => $action,
            'subject_type' => $subject ? $subject->getMorphClass() : null,
            'subject_id' => $subject ? (string) $subject->getKey() : null,
            'metadata' => $metadata ?: null,
            'ip_address' => $request?->ip(),
            'user_agent' => $request?->userAgent(),
            'created_at' => now(),
        ]);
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
     * @return BelongsTo<SupportAccessSession, $this>
     */
    public function supportAccessSession(): BelongsTo
    {
        return $this->belongsTo(SupportAccessSession::class);
    }
}
