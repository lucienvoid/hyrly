import { Form, Head } from '@inertiajs/react';
import { AlertCircle, CheckCircle2 } from 'lucide-react';
import InputError from '@/components/input-error';
import PasskeyVerify from '@/components/passkey-verify';
import PasswordInput from '@/components/password-input';
import TextLink from '@/components/text-link';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { register } from '@/routes';
import { store } from '@/routes/login';
import { request } from '@/routes/password';

type Props = {
    status?: string;
    canResetPassword: boolean;
    canRegister?: boolean;
    canPasskeys?: boolean;
};

export default function Login({
    status,
    canResetPassword,
    canRegister = true,
    canPasskeys = true,
}: Props) {
    return (
        <>
            <Head title="Sign in" />

            {status && (
                <div
                    role="status"
                    className="mb-5 flex items-start gap-2.5 rounded-xl border border-emerald-500/25 bg-emerald-500/10 px-3.5 py-2.5 text-sm text-emerald-700 dark:text-emerald-300"
                >
                    <CheckCircle2
                        className="mt-0.5 size-4 shrink-0"
                        aria-hidden="true"
                    />
                    <span>{status}</span>
                </div>
            )}

            <Form
                {...store.form()}
                resetOnSuccess={['password']}
                className="flex flex-col gap-5"
            >
                {({ processing, errors }) => (
                    <>
                        {errors.identifier && (
                            <div
                                role="alert"
                                className="flex items-start gap-2.5 rounded-xl border border-destructive/30 bg-destructive/10 px-3.5 py-2.5 text-sm text-destructive"
                            >
                                <AlertCircle
                                    className="mt-0.5 size-4 shrink-0"
                                    aria-hidden="true"
                                />
                                <span>{errors.identifier}</span>
                            </div>
                        )}

                        <div className="grid gap-4">
                            <div className="grid gap-2">
                                <Label htmlFor="identifier">
                                    Username or email
                                </Label>
                                <Input
                                    id="identifier"
                                    type="text"
                                    name="identifier"
                                    required
                                    autoFocus
                                    autoComplete="username"
                                    autoCapitalize="none"
                                    spellCheck={false}
                                    placeholder="name@company.com or username"
                                    aria-invalid={Boolean(errors.identifier)}
                                    className="hyrly-glass-recessed h-9.5 text-sm"
                                />
                            </div>

                            <div className="grid gap-2">
                                <div className="flex items-center justify-between">
                                    <Label htmlFor="password">Password</Label>
                                    {canResetPassword && (
                                        <TextLink
                                            href={request()}
                                            className="text-xs font-medium text-primary hover:underline"
                                        >
                                            Forgot password?
                                        </TextLink>
                                    )}
                                </div>
                                <PasswordInput
                                    id="password"
                                    name="password"
                                    required
                                    autoComplete="current-password"
                                    placeholder="Enter your password"
                                    aria-invalid={Boolean(errors.password)}
                                    className="hyrly-glass-recessed h-9.5 text-sm"
                                />
                                <InputError message={errors.password} />
                            </div>

                            <div className="flex items-center gap-2.5 pt-0.5">
                                <Checkbox id="remember" name="remember" />
                                <Label
                                    htmlFor="remember"
                                    className="cursor-pointer text-sm font-normal text-muted-foreground"
                                >
                                    Keep me signed in on this device
                                </Label>
                            </div>

                            <Button
                                type="submit"
                                className="mt-1 h-9.5 w-full bg-primary font-medium text-primary-foreground shadow-sm transition-opacity hover:opacity-92 motion-reduce:transition-none"
                                disabled={processing}
                                data-test="login-button"
                            >
                                {processing && <Spinner />}
                                Sign in
                            </Button>
                        </div>

                        {canPasskeys && (
                            <div className="space-y-3 pt-1">
                                <div className="relative flex items-center">
                                    <div className="w-full border-t border-border/70" />
                                    <span className="shrink-0 px-3 text-[11px] font-medium tracking-wider text-muted-foreground uppercase">
                                        or
                                    </span>
                                    <div className="w-full border-t border-border/70" />
                                </div>
                                <PasskeyVerify showSeparator={false} />
                            </div>
                        )}

                        {canRegister && (
                            <p className="pt-1 text-center text-sm text-muted-foreground">
                                New to HYRLY?{' '}
                                <TextLink
                                    href={register()}
                                    className="font-medium text-primary hover:underline"
                                >
                                    Create an account
                                </TextLink>
                            </p>
                        )}
                    </>
                )}
            </Form>
        </>
    );
}

Login.layout = {
    title: 'Sign in to HYRLY',
    description: 'Use your username or work email to access your workspace.',
};
