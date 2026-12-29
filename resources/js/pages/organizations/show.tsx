import { Head } from '@inertiajs/react';
import { Building2, ShieldAlert } from 'lucide-react';
import { Badge } from '@/components/ui/badge';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';

type Props = {
    organization: {
        name: string;
        slug: string;
        status: string;
    };
    roles: Array<{
        role_slug: string | null;
        role_name: string | null;
    }>;
    supportAccess: {
        uuid: string;
        reason: string;
        mode: 'read_only' | 'read_write';
        expires_at: string;
    } | null;
};

export default function OrganizationShow({
    organization,
    roles,
    supportAccess,
}: Props) {
    return (
        <>
            <Head title={organization.name} />

            <div className="flex flex-col gap-6 p-4 md:p-6">
                {supportAccess && (
                    <div
                        role="status"
                        className="flex items-start gap-3 rounded-xl border border-amber-500/30 bg-amber-500/10 p-4 text-sm text-amber-800 dark:text-amber-200"
                    >
                        <ShieldAlert className="mt-0.5 size-4 shrink-0" />
                        <div className="space-y-0.5">
                            <p className="font-medium">
                                Active Support Access Session
                            </p>
                            <p className="text-xs opacity-90">
                                Reason: {supportAccess.reason} · Expires:{' '}
                                {new Date(
                                    supportAccess.expires_at,
                                ).toLocaleString()}
                            </p>
                        </div>
                    </div>
                )}

                <Card>
                    <CardHeader>
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <div className="flex items-center gap-2.5">
                                <Building2 className="size-5 text-primary" />
                                <CardTitle>{organization.name}</CardTitle>
                            </div>
                            <Badge variant="secondary">
                                {organization.status}
                            </Badge>
                        </div>
                        <CardDescription>
                            Tenant slug: {organization.slug}
                        </CardDescription>
                    </CardHeader>
                    <CardContent>
                        <div className="space-y-2">
                            <p className="text-sm font-medium">
                                Assigned Organization Roles
                            </p>
                            {roles.length === 0 ? (
                                <p className="text-sm text-muted-foreground">
                                    No direct organization membership (accessed
                                    via explicit support session).
                                </p>
                            ) : (
                                <div className="flex flex-wrap gap-2">
                                    {roles.map((role) => (
                                        <Badge
                                            key={role.role_slug}
                                            variant="outline"
                                        >
                                            {role.role_name}
                                        </Badge>
                                    ))}
                                </div>
                            )}
                        </div>
                    </CardContent>
                </Card>
            </div>
        </>
    );
}
