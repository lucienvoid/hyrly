import { Head, setLayoutProps } from '@inertiajs/react';
import { Building2, ShieldAlert } from 'lucide-react';
import { useEffect } from 'react';
import { Badge } from '@/components/ui/badge';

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
    useEffect(() => {
        setLayoutProps({
            breadcrumbs: [
                {
                    title: organization.name,
                    href: `/organizations/${organization.slug}`,
                },
            ],
        });
    }, [organization.name, organization.slug]);

    return (
        <>
            <Head title={organization.name} />

            <div className="flex flex-col gap-5 p-5 md:p-6">
                {supportAccess && (
                    <div
                        role="status"
                        className="hyrly-glass-recessed flex items-start gap-3 rounded-xl border-amber-500/35! px-4 py-3 text-sm text-amber-800 dark:text-amber-200"
                    >
                        <ShieldAlert className="mt-0.5 size-4 shrink-0" />
                        <div className="space-y-0.5">
                            <p className="text-[13px] font-medium">
                                Active support access session (
                                {supportAccess.mode})
                            </p>
                            <p className="text-[12px] tabular-nums opacity-90">
                                {supportAccess.reason} · Expires{' '}
                                {new Date(
                                    supportAccess.expires_at,
                                ).toLocaleString()}
                            </p>
                        </div>
                    </div>
                )}

                <section className="hyrly-glass-content rounded-xl p-5">
                    <div className="flex flex-wrap items-center justify-between gap-3 border-b border-border/50 pb-4">
                        <div className="flex items-center gap-2.5">
                            <span className="hyrly-glass-recessed flex size-8 items-center justify-center rounded-lg text-foreground">
                                <Building2 className="size-4" />
                            </span>
                            <div>
                                <h1 className="text-[19px] font-semibold tracking-tight">
                                    {organization.name}
                                </h1>
                                <p className="text-[12px] text-muted-foreground">
                                    Tenant slug: {organization.slug}
                                </p>
                            </div>
                        </div>
                        <Badge
                            variant="outline"
                            className="hyrly-glass-recessed font-normal"
                        >
                            {organization.status}
                        </Badge>
                    </div>

                    <div className="mt-4 space-y-2">
                        <h2 className="text-[12.5px] font-medium text-muted-foreground">
                            Assigned organization roles
                        </h2>
                        {roles.length === 0 ? (
                            <p className="text-[13px] text-muted-foreground">
                                No direct organization membership (accessed via
                                explicit support session).
                            </p>
                        ) : (
                            <div className="flex flex-wrap gap-2">
                                {roles.map((role) => (
                                    <Badge
                                        key={role.role_slug}
                                        variant="secondary"
                                        className="font-normal"
                                    >
                                        {role.role_name}
                                    </Badge>
                                ))}
                            </div>
                        )}
                    </div>
                </section>
            </div>
        </>
    );
}
