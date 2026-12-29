import { Form, Head, Link } from '@inertiajs/react';
import {
    Activity,
    Building2,
    KeyRound,
    ShieldAlert,
    ShieldCheck,
    Users,
} from 'lucide-react';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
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

            <div className="flex flex-col gap-6 p-4 md:p-6">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <div className="flex items-center gap-2">
                            <ShieldCheck
                                className="size-5 text-primary"
                                aria-hidden="true"
                            />
                            <h1 className="text-2xl font-semibold tracking-tight">
                                Platform Console
                            </h1>
                        </div>
                        <p className="mt-1 text-sm text-muted-foreground">
                            WebspyreTech platform-level governance. Separate
                            from customer organization memberships.
                        </p>
                    </div>
                    <Badge
                        variant={
                            health.database_connected
                                ? 'secondary'
                                : 'destructive'
                        }
                    >
                        {health.database_connected
                            ? 'PostgreSQL Healthy'
                            : 'Database Unavailable'}
                    </Badge>
                </div>

                <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <Card>
                        <CardHeader className="pb-2">
                            <CardDescription className="flex items-center gap-1.5">
                                <Building2 className="size-4" />
                                Organizations
                            </CardDescription>
                            <CardTitle className="text-2xl">
                                {stats.organizations_count}
                            </CardTitle>
                        </CardHeader>
                    </Card>
                    <Card>
                        <CardHeader className="pb-2">
                            <CardDescription className="flex items-center gap-1.5">
                                <Users className="size-4" />
                                Accounts
                            </CardDescription>
                            <CardTitle className="text-2xl">
                                {stats.users_count}
                            </CardTitle>
                        </CardHeader>
                    </Card>
                    <Card>
                        <CardHeader className="pb-2">
                            <CardDescription className="flex items-center gap-1.5">
                                <KeyRound className="size-4" />
                                Platform Admins
                            </CardDescription>
                            <CardTitle className="text-2xl">
                                {stats.platform_admins_count}
                            </CardTitle>
                        </CardHeader>
                    </Card>
                    <Card>
                        <CardHeader className="pb-2">
                            <CardDescription className="flex items-center gap-1.5">
                                <Activity className="size-4" />
                                Active Support Sessions
                            </CardDescription>
                            <CardTitle className="text-2xl">
                                {stats.active_support_sessions_count}
                            </CardTitle>
                        </CardHeader>
                    </Card>
                </div>

                <div className="grid gap-6 lg:grid-cols-2">
                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">
                                Initiate Audited Support Access
                            </CardTitle>
                            <CardDescription>
                                Cross-tenant access requires explicit selection,
                                a mandatory reason, and time expiry. Every
                                action is audit-logged.
                            </CardDescription>
                        </CardHeader>
                        <CardContent>
                            {canInitiateSupportAccess &&
                            organizations.length > 0 ? (
                                <Form
                                    {...storeSupportAccess.form()}
                                    className="space-y-4"
                                >
                                    {({ processing, errors }) => (
                                        <>
                                            <div className="grid gap-2">
                                                <Label htmlFor="organization_id">
                                                    Target organization
                                                </Label>
                                                <select
                                                    id="organization_id"
                                                    name="organization_id"
                                                    required
                                                    className="h-10 rounded-md border border-input bg-background px-3 text-sm"
                                                >
                                                    {organizations.map(
                                                        (org) => (
                                                            <option
                                                                key={org.id}
                                                                value={org.id}
                                                            >
                                                                {org.name} (
                                                                {org.slug})
                                                            </option>
                                                        ),
                                                    )}
                                                </select>
                                                <InputError
                                                    message={
                                                        errors.organization_id
                                                    }
                                                />
                                            </div>

                                            <div className="grid gap-2">
                                                <Label htmlFor="reason">
                                                    Reason for access
                                                </Label>
                                                <Input
                                                    id="reason"
                                                    name="reason"
                                                    required
                                                    minLength={10}
                                                    placeholder="Ticket reference and reason for accessing this tenant"
                                                />
                                                <InputError
                                                    message={errors.reason}
                                                />
                                            </div>

                                            <div className="grid gap-2">
                                                <Label htmlFor="duration_minutes">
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
                                                />
                                                <InputError
                                                    message={
                                                        errors.duration_minutes
                                                    }
                                                />
                                            </div>

                                            <Button
                                                type="submit"
                                                disabled={processing}
                                            >
                                                Start Support Session
                                            </Button>
                                        </>
                                    )}
                                </Form>
                            ) : (
                                <p className="text-sm text-muted-foreground">
                                    {canInitiateSupportAccess
                                        ? 'No customer organizations exist yet.'
                                        : 'Only Platform Super Admins may initiate support access.'}
                                </p>
                            )}
                        </CardContent>
                    </Card>

                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">
                                Active Support Sessions
                            </CardTitle>
                            <CardDescription>
                                Time-limited sessions currently authorized for
                                cross-tenant inspection.
                            </CardDescription>
                        </CardHeader>
                        <CardContent className="space-y-3">
                            {activeSupportSessions.length === 0 ? (
                                <p className="text-sm text-muted-foreground">
                                    No active support access sessions.
                                </p>
                            ) : (
                                activeSupportSessions.map((session) => (
                                    <div
                                        key={session.uuid}
                                        className="flex flex-wrap items-start justify-between gap-3 rounded-lg border p-3 text-sm"
                                    >
                                        <div className="space-y-1">
                                            <div className="flex items-center gap-2 font-medium">
                                                <ShieldAlert className="size-4 text-amber-500" />
                                                <span>
                                                    {session.organization?.name}
                                                </span>
                                            </div>
                                            <p className="text-xs text-muted-foreground">
                                                Reason: {session.reason}
                                            </p>
                                            <p className="text-xs text-muted-foreground">
                                                Expires:{' '}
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
                                ))
                            )}
                        </CardContent>
                    </Card>
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle className="text-base">
                            Recent Audit Events
                        </CardTitle>
                        <CardDescription>
                            Queue driver: {health.queue_driver} · Environment:{' '}
                            {health.environment}
                        </CardDescription>
                    </CardHeader>
                    <CardContent>
                        {recentAuditLogs.length === 0 ? (
                            <p className="text-sm text-muted-foreground">
                                No audit events recorded yet.
                            </p>
                        ) : (
                            <ul className="divide-y text-sm">
                                {recentAuditLogs.map((log) => (
                                    <li
                                        key={log.id}
                                        className="flex flex-wrap items-center justify-between gap-2 py-2.5"
                                    >
                                        <div>
                                            <span className="font-mono text-xs font-medium">
                                                {log.action}
                                            </span>
                                            {log.actor_username && (
                                                <span className="ml-2 text-muted-foreground">
                                                    by {log.actor_username}
                                                </span>
                                            )}
                                            {log.organization_name && (
                                                <span className="ml-2 text-muted-foreground">
                                                    · {log.organization_name}
                                                </span>
                                            )}
                                        </div>
                                        <span className="text-xs text-muted-foreground">
                                            {new Date(
                                                log.created_at,
                                            ).toLocaleString()}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </CardContent>
                </Card>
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
