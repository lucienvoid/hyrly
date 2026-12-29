import { Form, Head } from '@inertiajs/react';
import InputError from '@/components/input-error';
import PasswordInput from '@/components/password-input';
import TextLink from '@/components/text-link';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { login } from '@/routes';
import { store } from '@/routes/register';

type Props = {
    passwordRules: string;
};

export default function Register({ passwordRules }: Props) {
    return (
        <>
            <Head title="Create account" />
            <Form
                {...store.form()}
                resetOnSuccess={['password', 'password_confirmation']}
                disableWhileProcessing
                className="flex flex-col gap-5"
            >
                {({ processing, errors }) => (
                    <>
                        <div className="grid gap-4">
                            <div className="grid gap-2">
                                <Label htmlFor="name">Full name</Label>
                                <Input
                                    id="name"
                                    type="text"
                                    required
                                    autoFocus
                                    autoComplete="name"
                                    name="name"
                                    placeholder="Alex Rivera"
                                    className="h-10 border-border/80 bg-white/70 backdrop-blur-sm dark:border-white/12 dark:bg-slate-950/45"
                                />
                                <InputError message={errors.name} />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="username">Username</Label>
                                <Input
                                    id="username"
                                    type="text"
                                    required
                                    autoComplete="username"
                                    autoCapitalize="none"
                                    spellCheck={false}
                                    name="username"
                                    placeholder="alex.rivera"
                                    className="h-10 border-border/80 bg-white/70 backdrop-blur-sm dark:border-white/12 dark:bg-slate-950/45"
                                />
                                <p className="text-xs text-muted-foreground">
                                    3–50 characters: lowercase letters, numbers,
                                    dots, underscores, or hyphens.
                                </p>
                                <InputError message={errors.username} />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="email">Work email</Label>
                                <Input
                                    id="email"
                                    type="email"
                                    required
                                    autoComplete="email"
                                    name="email"
                                    placeholder="alex@company.com"
                                    className="h-10 border-border/80 bg-white/70 backdrop-blur-sm dark:border-white/12 dark:bg-slate-950/45"
                                />
                                <InputError message={errors.email} />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="password">Password</Label>
                                <PasswordInput
                                    id="password"
                                    required
                                    autoComplete="new-password"
                                    name="password"
                                    placeholder="Create a strong password"
                                    passwordrules={passwordRules}
                                    className="h-10 border-border/80 bg-white/70 backdrop-blur-sm dark:border-white/12 dark:bg-slate-950/45"
                                />
                                <InputError message={errors.password} />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="password_confirmation">
                                    Confirm password
                                </Label>
                                <PasswordInput
                                    id="password_confirmation"
                                    required
                                    autoComplete="new-password"
                                    name="password_confirmation"
                                    placeholder="Repeat your password"
                                    passwordrules={passwordRules}
                                    className="h-10 border-border/80 bg-white/70 backdrop-blur-sm dark:border-white/12 dark:bg-slate-950/45"
                                />
                                <InputError
                                    message={errors.password_confirmation}
                                />
                            </div>

                            <Button
                                type="submit"
                                className="mt-1 h-10 w-full bg-gradient-to-r from-indigo-600 to-violet-600 font-medium text-white shadow-md shadow-indigo-500/20 hover:from-indigo-500 hover:to-violet-500"
                                data-test="register-user-button"
                            >
                                {processing && <Spinner />}
                                Create account
                            </Button>
                        </div>

                        <p className="text-center text-sm text-muted-foreground">
                            Already have an account?{' '}
                            <TextLink
                                href={login()}
                                className="font-medium text-primary hover:underline"
                            >
                                Sign in
                            </TextLink>
                        </p>
                    </>
                )}
            </Form>
        </>
    );
}

Register.layout = {
    title: 'Create your HYRLY account',
    description: 'Set up your credentials to get started.',
};
