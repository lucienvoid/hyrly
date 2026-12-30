import { Head } from '@inertiajs/react';
import { dashboard } from '@/routes';

export default function Dashboard() {
    return (
        <>
            <Head title="Workspace" />
            <div className="flex flex-1 flex-col gap-5 p-5 md:p-6">
                <div className="flex items-baseline justify-between border-b border-border/60 pb-4">
                    <div>
                        <h1 className="text-[20px] font-semibold tracking-tight text-foreground">
                            Workspace
                        </h1>
                        <p className="mt-0.5 text-[13px] text-muted-foreground">
                            Authenticated foundation ready for organization and
                            HRMS modules.
                        </p>
                    </div>
                </div>

                <div className="grid gap-5 lg:grid-cols-12">
                    <section className="hyrly-glass-content rounded-xl p-5 lg:col-span-8">
                        <h2 className="text-[13px] font-medium text-foreground">
                            Active Modules
                        </h2>
                        <p className="mt-2 text-[13px] leading-relaxed text-muted-foreground">
                            Core identity, multi-tenant authorization,
                            two-factor enforcement, and audit logging are
                            active. Business modules (HRMS, ATS, attendance,
                            payroll) will mount into this workspace in upcoming
                            milestones.
                        </p>
                    </section>

                    <aside className="hyrly-glass-recessed rounded-xl p-5 lg:col-span-4">
                        <h2 className="text-[13px] font-medium text-foreground">
                            Security Baseline
                        </h2>
                        <dl className="mt-3 divide-y divide-border/50 text-[12px]">
                            <div className="flex items-center justify-between py-2">
                                <dt className="text-muted-foreground">
                                    Session Guard
                                </dt>
                                <dd className="font-medium text-foreground">
                                    Database-backed
                                </dd>
                            </div>
                            <div className="flex items-center justify-between py-2">
                                <dt className="text-muted-foreground">
                                    Tenant Isolation
                                </dt>
                                <dd className="font-medium text-foreground">
                                    Server-enforced
                                </dd>
                            </div>
                            <div className="flex items-center justify-between py-2">
                                <dt className="text-muted-foreground">
                                    Audit Trail
                                </dt>
                                <dd className="font-medium text-foreground">
                                    Append-only PG
                                </dd>
                            </div>
                        </dl>
                    </aside>
                </div>
            </div>
        </>
    );
}

Dashboard.layout = {
    breadcrumbs: [
        {
            title: 'Dashboard',
            href: dashboard(),
        },
    ],
};
