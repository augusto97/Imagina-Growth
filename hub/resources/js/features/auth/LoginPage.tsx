import { zodResolver } from '@hookform/resolvers/zod';
import { useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { useForm } from 'react-hook-form';
import { useTranslation } from 'react-i18next';
import { Link, Navigate, useNavigate, useSearchParams } from 'react-router';
import { z } from 'zod';
import { startSession, useMe } from '@/api/queries';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { TOUCH_AROUND } from '@/components/ui/touch';
import { api, ensureCsrf, isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { safeNext } from '@/lib/forms';
import { registrationOpen } from '@/lib/runtime';
import { runningInstalled } from '@/lib/systemBars';
import { AuthLayout } from './AuthLayout';

export function LoginPage() {
    const { t } = useTranslation();
    const navigate = useNavigate();
    const qc = useQueryClient();
    const [params] = useSearchParams();
    const next = safeNext(params.get('next'));
    const [formError, setFormError] = useState<string | null>(null);
    const { data: me } = useMe();

    const schema = z.object({
        email: z.string().trim().pipe(z.email(t('validation.email'))),
        password: z.string().min(1, t('validation.required')),
        remember: z.boolean(),
    });
    type Values = z.infer<typeof schema>;
    const form = useForm<Values>({ resolver: zodResolver(schema), defaultValues: { email: params.get('email') ?? '', password: '', remember: rememberByDefault() } });

    const onSubmit = form.handleSubmit(async (values) => {
        setFormError(null);
        try {
            await ensureCsrf(true);
            const res = await api.post<{ two_factor?: boolean }>('/auth/login', { email: values.email, password: values.password, remember: values.remember });
            if (res.two_factor === true) {
                await navigate(`/verificacion?next=${encodeURIComponent(next)}`);
                return;
            }
            if ((await startSession(qc)) === null) {
                setFormError(t('auth.sessionNotSaved'));
                return;
            }
            await navigate(next, { replace: true });
        } catch (error) {
            if (isApiError(error, 'validation')) {
                setFormError(t('auth.invalidCredentials'));
            } else if (isApiError(error, 'rate_limited')) {
                setFormError(t('auth.tooManyAttempts'));
            } else {
                setFormError(t('errors.generic'));
            }
        }
    });

    // Ya hay sesión (otra pestaña, «Mantener la sesión iniciada» o la app que volvió): sin formulario.
    if (me) {
        return <Navigate to={next} replace />;
    }

    return (
        <AuthLayout
            title={t('auth.loginTitle')}
            description={t('auth.loginDescription')}
            footer={
                registrationOpen() || next.startsWith('/invitacion') ? (
                    <>
                        {t('auth.noAccount')}{' '}
                        <Link className="igr:font-medium igr:text-foreground igr:underline-offset-4 igr:hover:underline" to={`/registro?next=${encodeURIComponent(next)}`}>
                            {t('auth.createAccount')}
                        </Link>
                    </>
                ) : (
                    t('auth.inviteOnly')
                )
            }
        >
            <form className="igr:space-y-4" onSubmit={(e) => void onSubmit(e)} noValidate>
                <div className="igr:space-y-1.5">
                    <Label htmlFor="email">{t('auth.email')}</Label>
                    <Input id="email" type="email" autoComplete="email" autoFocus aria-invalid={form.formState.errors.email ? true : undefined} {...form.register('email')} />
                    <FieldError message={form.formState.errors.email?.message} />
                </div>
                {/* «¿La olvidaste?» se ve arriba, junto a la etiqueta, pero el teclado pasa antes por la contraseña (0.84.0). */}
                <div className="igr:grid igr:grid-cols-[1fr_auto] igr:items-center igr:gap-y-1.5">
                    <Label htmlFor="password">{t('auth.password')}</Label>
                    <Input
                        id="password"
                        type="password"
                        autoComplete="current-password"
                        aria-invalid={form.formState.errors.password ? true : undefined}
                        className="igr:col-span-2 igr:row-start-2"
                        {...form.register('password')}
                    />
                    <FieldError className="igr:col-span-2 igr:row-start-3" message={form.formState.errors.password?.message} />
                    <Link to="/recuperar" className={cn('igr:col-start-2 igr:row-start-1 igr:text-caption igr:text-muted-foreground igr:hover:text-foreground', TOUCH_AROUND)}>
                        {t('auth.forgot')}
                    </Link>
                </div>
                {/* 0.67.0 (A2): la sesión larga es una decisión de la persona, no algo que pasa siempre. */}
                <label className="igr:flex igr:items-start igr:gap-2 igr:text-support">
                    <input type="checkbox" className="igr:mt-0.5" {...form.register('remember')} />
                    <span>
                        {t('auth.remember')}
                        <span className="igr:block igr:text-caption igr:text-muted-foreground">{t('auth.rememberHelp')}</span>
                    </span>
                </label>
                {formError ? (
                    <p role="alert" className="igr:rounded-md igr:bg-destructive-soft igr:px-3 igr:py-2 igr:text-support igr:text-destructive">
                        {formError}
                    </p>
                ) : null}
                <Button type="submit" className="igr:w-full" loading={form.formState.isSubmitting}>
                    {t('auth.login')}
                </Button>
            </form>
        </AuthLayout>
    );
}

/*
 * «Mantener la sesión iniciada» viene marcada en la app instalada (0.69.6): es el celular o el computador de la persona,
 * y sin ella la sesión vence a las 2 horas sin usarla y pide otra vez la contraseña y el código. En el navegador sigue
 * sin marcar (0.67.0): puede ser un equipo compartido. En los dos casos se puede cambiar.
 */
export function rememberByDefault(): boolean {
    return runningInstalled();
}
