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
        <div className="hyrly-auth-backdrop relative flex min-h-svh flex-col items-center justify-center overflow-hidden px-4 py-10 sm:px-6">
            {/* Subtle ambient grid texture */}
            <div
                aria-hidden="true"
                className="pointer-events-none fixed inset-0 opacity-[0.03] dark:opacity-[0.05]"
                style={{
                    backgroundImage:
                        'linear-gradient(to right, currentColor 1px, transparent 1px), linear-gradient(to bottom, currentColor 1px, transparent 1px)',
                    backgroundSize: '48px 48px',
                }}
            />

            {/* Top utility bar */}
            <div className="fixed inset-x-0 top-0 z-10 flex items-center justify-between px-6 py-4">
                <Link
                    href={home()}
                    className="inline-flex items-center gap-2.5 text-sm font-semibold tracking-tight text-foreground transition-opacity hover:opacity-85 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none motion-reduce:transition-none"
                >
                    <span className="flex size-8 items-center justify-center rounded-lg bg-gradient-to-br from-indigo-500 to-sky-500 text-white shadow-sm shadow-indigo-500/25">
                        <AppLogoIcon className="size-4.5" />
                    </span>
                    <span className="tracking-[0.14em] uppercase">HYRLY</span>
                </Link>

                <button
                    type="button"
                    onClick={() => updateAppearance(isDark ? 'light' : 'dark')}
                    className="inline-flex size-9 items-center justify-center rounded-full border border-border/70 bg-white/60 text-foreground/80 shadow-sm backdrop-blur-md transition-colors hover:bg-white/90 hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none motion-reduce:transition-none dark:border-white/10 dark:bg-white/5 dark:hover:bg-white/10"
                    aria-label={
                        isDark
                            ? 'Switch to light theme'
                            : 'Switch to dark theme'
                    }
                >
                    {isDark ? (
                        <Sun className="size-4" aria-hidden="true" />
                    ) : (
                        <Moon className="size-4" aria-hidden="true" />
                    )}
                </button>
            </div>

            <main className="relative z-10 w-full max-w-[420px]">
                <div className="hyrly-glass-panel rounded-2xl p-7 sm:p-8">
                    <div className="mb-7 flex flex-col items-center gap-3 text-center">
                        <div className="flex size-11 items-center justify-center rounded-xl bg-gradient-to-br from-indigo-500 via-violet-500 to-sky-500 text-white shadow-lg shadow-indigo-500/25">
                            <AppLogoIcon className="size-6" />
                        </div>
                        <div className="space-y-1.5">
                            <h1 className="text-xl font-semibold tracking-tight text-foreground">
                                {title}
                            </h1>
                            {description && (
                                <p className="text-sm leading-relaxed text-muted-foreground">
                                    {description}
                                </p>
                            )}
                        </div>
                    </div>

                    {children}
                </div>

                <p className="mt-6 text-center text-xs text-muted-foreground">
                    HYRLY Workforce Platform · Operated by WebspyreTech
                </p>
            </main>
        </div>
    );
}
