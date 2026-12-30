import { Form, Head, Link } from '@inertiajs/react';
import { ShieldAlert, ShieldCheck } from 'lucide-react';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    destroy as revokeSupportAccess,
    store as storeSupportAccess,
} from '@/routes/platform/support-access';

type Props = {
    stats: {
        organizations_count: number;
        users_count: number;
        platform_admins_count: number;
        active_support_sessions_count: number;
    };
    health: {
        database_connected: boolean;
        queue_driver: string;
        environment: string;
    };
    supportAccessBounds: {
        default_minutes: number;
        min_minutes: number;
        max_minutes: number;
    };
    canInitiateSupportAccess: boolean;
    organizations: Array<{
        id: number;
        name: string;
        slug: string;
        status: string;
        created_at: string | null;
    }>;
    activeSupportSessions: Array<{
        uuid: string;
        reason: string;
        mode: 'read_only' | 'read_write';
        actor: { name: string; username: string } | null;
        organization: { name: string; slug: string } | null;
        started_at: string;
        expires_at: string;
    }>;
    recentAuditLogs: Array<{
        id: number;
        action: string;
        actor_username: string | null;
        organization_name: string | null;
        created_at: string;
    }>;
};

export default function PlatformOverview({
    stats,
    health,
    supportAccessBounds,
    canInitiateSupportAccess,
    organizations,
    activeSupportSessions,
    recentAuditLogs,
}: Props) {
    return (
        <>
            <Head title="Platform Console" />

            <div className="flex min-w-0 flex-col gap-5 p-4 sm:p-5 md:p-6">
                <div className="flex flex-wrap items-center justify-between gap-3 border-b border-border/60 pb-4">
                    <div className="flex items-center gap-2.5">
                        <span className="hyrly-glass-recessed flex size-8 items-center justify-center rounded-lg text-foreground">
                            <ShieldCheck
                                className="size-4"
                                aria-hidden="true"
                            />
                        </span>
                        <div>
                            <h1 className="text-[20px] font-semibold tracking-tight">
                                Platform Console
                            </h1>
                            <p className="text-[12.5px] text-muted-foreground">
                                WebspyreTech governance layer · Isolated from
                                customer organization memberships.
                            </p>
                        </div>
                    </div>
                    <Badge
                        variant={
                            health.database_connected
                                ? 'secondary'
                                : 'destructive'
                        }
                        className="hyrly-glass-recessed font-normal"
                    >
                        {health.database_connected
                            ? 'PostgreSQL healthy'
                            : 'Database unavailable'}
                    </Badge>
                </div>

                {/* Single hairline-divided telemetry strip (avoids repetitive KPI card grids) */}
                <div className="hyrly-glass-content grid grid-cols-2 rounded-xl xl:grid-cols-4">
                    <div className="border-r border-b border-border/60 px-4 py-3.5 sm:px-5 xl:border-b-0">
                        <p className="text-[11.5px] text-muted-foreground">
                            Organizations
                        </p>
                        <p className="mt-1 text-lg font-semibold tabular-nums">
                            {stats.organizations_count}
                        </p>
                    </div>
                    <div className="border-b border-border/60 px-4 py-3.5 sm:px-5 xl:border-r xl:border-b-0">
                        <p className="text-[11.5px] text-muted-foreground">
                            Accounts
                        </p>
                        <p className="mt-1 text-lg font-semibold tabular-nums">
                            {stats.users_count}
                        </p>
                    </div>
                    <div className="border-r border-border/60 px-4 py-3.5 sm:px-5">
                        <p className="text-[11.5px] text-muted-foreground">
                            Platform admins
                        </p>
                        <p className="mt-1 text-lg font-semibold tabular-nums">
                            {stats.platform_admins_count}
                        </p>
                    </div>
                    <div className="px-4 py-3.5 sm:px-5">
                        <p className="text-[11.5px] text-muted-foreground">
                            Active support sessions
                        </p>
                        <p className="mt-1 text-lg font-semibold tabular-nums">
                            {stats.active_support_sessions_count}
                        </p>
                    </div>
                </div>

                <div className="grid min-w-0 gap-5 lg:grid-cols-12">
                    <section className="hyrly-glass-content min-w-0 rounded-xl p-4 sm:p-5 lg:col-span-5">
                        <header className="mb-4 border-b border-border/50 pb-3">
                            <h2 className="text-[13.5px] font-semibold">
                                Initiate Support Access
                            </h2>
                            <p className="mt-0.5 text-[12px] text-muted-foreground">
                                Requires target organization, explicit reason,
                                and bounded expiry. Defaults to read-only.
                            </p>
                        </header>

                        {canInitiateSupportAccess &&
                        organizations.length > 0 ? (
                            <Form
                                {...storeSupportAccess.form()}
                                className="space-y-3.5"
                            >
                                {({ processing, errors }) => (
                                    <>
                                        <div className="grid min-w-0 gap-1.5">
                                            <Label
                                                htmlFor="organization_id"
                                                className="text-xs"
                                            >
                                                Target organization
                                            </Label>
                                            <select
                                                id="organization_id"
                                                name="organization_id"
                                                required
                                                className="hyrly-glass-recessed h-9 w-full min-w-0 truncate rounded-md px-3 text-sm text-foreground"
                                            >
                                                {organizations.map((org) => (
                                                    <option
                                                        key={org.id}
                                                        value={org.id}
                                                    >
                                                        {org.name} ({org.slug})
                                                    </option>
                                                ))}
                                            </select>
                                            <InputError
                                                message={errors.organization_id}
                                            />
                                        </div>

                                        <div className="grid gap-1.5">
                                            <Label
                                                htmlFor="reason"
                                                className="text-xs"
                                            >
                                                Reason for access
                                            </Label>
                                            <Input
                                                id="reason"
                                                name="reason"
                                                required
                                                minLength={10}
                                                placeholder="Ticket reference and reason"
                                                className="hyrly-glass-recessed h-9 text-sm"
                                            />
                                            <InputError
                                                message={errors.reason}
                                            />
                                        </div>

                                        <div className="grid gap-1.5">
                                            <Label
                                                htmlFor="duration_minutes"
                                                className="text-xs"
                                            >
                                                Duration (minutes,{' '}
                                                {
                                                    supportAccessBounds.min_minutes
                                                }
                                                –
                                                {
                                                    supportAccessBounds.max_minutes
                                                }
                                                )
                                            </Label>
                                            <Input
                                                id="duration_minutes"
                                                name="duration_minutes"
                                                type="number"
                                                required
                                                min={
                                                    supportAccessBounds.min_minutes
                                                }
                                                max={
                                                    supportAccessBounds.max_minutes
                                                }
                                                defaultValue={
                                                    supportAccessBounds.default_minutes
                                                }
                                                className="hyrly-glass-recessed h-9 text-sm tabular-nums"
                                            />
                                            <InputError
                                                message={
                                                    errors.duration_minutes
                                                }
                                            />
                                        </div>

                                        <div className="grid gap-1.5">
                                            <Label
                                                htmlFor="totp_code"
                                                className="text-xs"
                                            >
                                                Authenticator code (6 digits)
                                            </Label>
                                            <Input
                                                id="totp_code"
                                                name="totp_code"
                                                type="text"
                                                inputMode="numeric"
                                                autoComplete="one-time-code"
                                                pattern="\d{6}"
                                                maxLength={6}
                                                required
                                                placeholder="000000"
                                                className="hyrly-glass-recessed h-9 font-mono text-sm tracking-[0.2em] tabular-nums"
                                            />
                                            <InputError
                                                message={errors.totp_code}
                                            />
                                        </div>

                                        <Button
                                            type="submit"
                                            size="sm"
                                            disabled={processing}
                                            className="mt-1"
                                        >
                                            Start session
                                        </Button>
                                    </>
                                )}
                            </Form>
                        ) : (
                            <p className="text-[13px] text-muted-foreground">
                                {canInitiateSupportAccess
                                    ? 'No customer organizations exist yet.'
                                    : 'Only Platform Super Admins may initiate support access.'}
                            </p>
                        )}
                    </section>

                    <section className="hyrly-glass-content min-w-0 rounded-xl p-4 sm:p-5 lg:col-span-7">
                        <header className="mb-4 border-b border-border/50 pb-3">
                            <h2 className="text-[13.5px] font-semibold">
                                Active Support Sessions
                            </h2>
                            <p className="mt-0.5 text-[12px] text-muted-foreground">
                                Currently authorized cross-tenant inspection
                                windows.
                            </p>
                        </header>

                        {activeSupportSessions.length === 0 ? (
                            <p className="text-[13px] text-muted-foreground">
                                No active support access sessions.
                            </p>
                        ) : (
                            <div className="divide-y divide-border/50">
                                {activeSupportSessions.map((session) => (
                                    <div
                                        key={session.uuid}
                                        className="flex min-w-0 flex-wrap items-start justify-between gap-3 py-3 text-sm"
                                    >
                                        <div className="min-w-0 space-y-0.5">
                                            <div className="flex items-center gap-2 font-medium">
                                                <ShieldAlert className="size-3.5 text-amber-600 dark:text-amber-400" />
                                                <span>
                                                    {session.organization?.name}
                                                </span>
                                                <Badge
                                                    variant="outline"
                                                    className="text-[10.5px] font-normal"
                                                >
                                                    {session.mode}
                                                </Badge>
                                            </div>
                                            <p className="text-xs text-muted-foreground">
                                                {session.reason}
                                            </p>
                                            <p className="text-[11px] text-muted-foreground tabular-nums">
                                                Expires{' '}
                                                {new Date(
                                                    session.expires_at,
                                                ).toLocaleString()}
                                            </p>
                                        </div>
                                        <div className="flex items-center gap-2">
                                            {session.organization && (
                                                <Button
                                                    variant="outline"
                                                    size="sm"
                                                    asChild
                                                >
                                                    <Link
                                                        href={`/organizations/${session.organization.slug}`}
                                                    >
                                                        Open
                                                    </Link>
                                                </Button>
                                            )}
                                            {canInitiateSupportAccess && (
                                                <Form
                                                    {...revokeSupportAccess.form(
                                                        session.uuid,
                                                    )}
                                                >
                                                    {({ processing }) => (
                                                        <Button
                                                            type="submit"
                                                            variant="destructive"
                                                            size="sm"
                                                            disabled={
                                                                processing
                                                            }
                                                        >
                                                            Revoke
                                                        </Button>
                                                    )}
                                                </Form>
                                            )}
                                        </div>
                                    </div>
                                ))}
                            </div>
                        )}
                    </section>
                </div>

                <section className="hyrly-glass-recessed rounded-xl p-5">
                    <div className="mb-3 flex flex-wrap items-baseline justify-between gap-2 border-b border-border/50 pb-2.5">
                        <h2 className="text-[13px] font-semibold">
                            Recent Audit Ledger
                        </h2>
                        <span className="text-[11.5px] text-muted-foreground">
                            Queue: {health.queue_driver} · Env:{' '}
                            {health.environment}
                        </span>
                    </div>

                    {recentAuditLogs.length === 0 ? (
                        <p className="text-[13px] text-muted-foreground">
                            No audit events recorded yet.
                        </p>
                    ) : (
                        <ul className="divide-y divide-border/45 text-[12.5px]">
                            {recentAuditLogs.map((log) => (
                                <li
                                    key={log.id}
                                    className="flex flex-wrap items-center justify-between gap-2 py-2"
                                >
                                    <div className="flex flex-wrap items-center gap-2">
                                        <span className="font-mono text-[11.5px] font-medium text-foreground">
                                            {log.action}
                                        </span>
                                        {log.actor_username && (
                                            <span className="text-muted-foreground">
                                                by {log.actor_username}
                                            </span>
                                        )}
                                        {log.organization_name && (
                                            <span className="text-muted-foreground">
                                                · {log.organization_name}
                                            </span>
                                        )}
                                    </div>
                                    <span className="text-[11px] text-muted-foreground tabular-nums">
                                        {new Date(
                                            log.created_at,
                                        ).toLocaleString()}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
            </div>
        </>
    );
}

PlatformOverview.layout = {
    breadcrumbs: [
        {
            title: 'Platform Console',
            href: '/platform',
        },
    ],
};
