import { Link } from '@inertiajs/react';
import { Moon, Sun } from 'lucide-react';
import AppLogoIcon from '@/components/app-logo-icon';
import { useAppearance } from '@/hooks/use-appearance';
import { home } from '@/routes';
import type { AuthLayoutProps } from '@/types';

export default function AuthSimpleLayout({
    children,
    title,
    description,
}: AuthLayoutProps) {
    const { resolvedAppearance, updateAppearance } = useAppearance();
    const isDark = resolvedAppearance === 'dark';

    return (
        <div className="hyrly-auth-backdrop relative flex min-h-svh flex-col items-center justify-center px-4 py-10 sm:px-6">
            <div
                aria-hidden="true"
                className="hyrly-grid-subtle pointer-events-none fixed inset-0 text-slate-900 opacity-[0.025] dark:text-slate-100 dark:opacity-[0.04]"
            />

            <header className="fixed inset-x-0 top-0 z-20 flex items-center justify-between px-6 py-4">
                <Link
                    href={home()}
                    className="inline-flex items-center gap-2.5 text-xs font-semibold tracking-[0.18em] text-foreground uppercase transition-opacity hover:opacity-80 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none motion-reduce:transition-none"
                >
                    <span className="hyrly-glass-recessed flex size-8 items-center justify-center rounded-lg text-foreground">
                        <AppLogoIcon className="size-4" />
                    </span>
                    <span>HYRLY</span>
                </Link>

                <button
                    type="button"
                    onClick={() => updateAppearance(isDark ? 'light' : 'dark')}
                    className="hyrly-glass-floating inline-flex size-8 items-center justify-center rounded-lg text-foreground/80 transition-colors hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none motion-reduce:transition-none"
                    aria-label={
                        isDark
                            ? 'Switch to light theme'
                            : 'Switch to dark theme'
                    }
                >
                    {isDark ? (
                        <Sun className="size-3.5" aria-hidden="true" />
                    ) : (
                        <Moon className="size-3.5" aria-hidden="true" />
                    )}
                </button>
            </header>

            <main className="relative z-10 w-full max-w-[408px]">
                <div className="hyrly-glass-elevated rounded-2xl p-7 sm:p-8">
                    <div className="mb-6 flex flex-col gap-3 border-b border-border/60 pb-5">
                        <div className="hyrly-glass-recessed flex size-9 items-center justify-center rounded-lg text-foreground">
                            <AppLogoIcon className="size-4.5" />
                        </div>
                        <div className="space-y-1">
                            <h1 className="text-[19px] font-semibold tracking-tight text-foreground">
                                {title}
                            </h1>
                            {description && (
                                <p className="text-[13px] leading-relaxed text-muted-foreground">
                                    {description}
                                </p>
                            )}
                        </div>
                    </div>

                    {children}
                </div>

                <p className="mt-5 text-center text-[11px] tracking-wide text-muted-foreground">
                    HYRLY Workforce Platform · WebspyreTech
                </p>
            </main>
        </div>
    );
}
