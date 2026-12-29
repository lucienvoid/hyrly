<?php

namespace App\Services\Security;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class SessionRevocationService
{
    /**
     * Revoke every active session for the user and rotate remember_token.
     */
    public function revokeAllForUser(User $user): int
    {
        $user->forceFill(['remember_token' => Str::random(60)])->saveQuietly();

        return $this->deleteDatabaseSessions($user, exceptSessionId: null);
    }

    /**
     * Revoke all active sessions for the user except the current session,
     * and rotate remember_token so stale persistent cookies are invalidated.
     */
    public function revokeOtherSessions(User $user, ?string $currentSessionId): int
    {
        $user->forceFill(['remember_token' => Str::random(60)])->saveQuietly();

        return $this->deleteDatabaseSessions($user, exceptSessionId: $currentSessionId);
    }

    /**
     * Explicitly deactivate an account, revoke all sessions, and log the event.
     */
    public function deactivateUser(User $user, ?User $actor = null, ?Request $request = null, ?string $reason = null): void
    {
        DB::transaction(function () use ($user, $actor, $request, $reason): void {
            $user->forceFill(['is_active' => false])->save();

            $this->revokeAllForUser($user);

            AuditLog::record(
                action: 'user.deactivated',
                actor: $actor,
                subject: $user,
                metadata: array_filter([
                    'target_username' => $user->username,
                    'reason' => $reason,
                ]),
                request: $request,
            );
        });
    }

    private function deleteDatabaseSessions(User $user, ?string $exceptSessionId): int
    {
        $table = (string) config('session.table', 'sessions');
        $connection = config('session.connection');

        $schema = Schema::connection(is_string($connection) ? $connection : null);

        if (! $schema->hasTable($table)) {
            return 0;
        }

        $query = DB::connection(is_string($connection) ? $connection : null)
            ->table($table)
            ->where('user_id', $user->id);

        if ($exceptSessionId !== null && $exceptSessionId !== '') {
            $query->where('id', '!=', $exceptSessionId);
        }

        return $query->delete();
    }
}
