import { useQueryClient } from '@tanstack/react-query';
import { Building2, KeyRound, LogOut, Mail, ShieldAlert, UserRound, type LucideIcon } from 'lucide-react';
import { useState, type ReactNode, type SyntheticEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { keys, useMe } from '@/api/queries';
import type { Me, Workspace } from '@/api/types';
import { FullPageSkeleton } from '@/components/layout/guards';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { IconTile } from '@/components/ui/icon-tile';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { PASSWORD_MIN } from '@/features/auth/password';
import { isApiError } from '@/lib/api';
import { safeNext } from '@/lib/forms';
import { formatDateTime } from '@/lib/format';
import { toast } from '@/stores/toast';
import { AccountFrame } from './AccountFrame';
import { cancelEmailChange, changePassword, leaveWorkspace, updateProfile } from './api';

/*
 * «Mi cuenta» (0.81.0, modulos.md M01): el nombre, el correo y la contraseña de la persona, y salir de un negocio. El
 * correo nuevo no reemplaza al de siempre hasta que se confirma con el enlace que le llega. Dentro de la cuenta de otra
 * persona (soporte) solo se mira: el hub también lo rechaza.
 */
export function AccountPage() {
    const { t } = useTranslation();
    const [params] = useSearchParams();
    const { data: me } = useMe();
    if (!me) {
        return <FullPageSkeleton />;
    }
    return (
        <AccountFrame me={me} title={t('nav.account')} page="/cuenta" next={safeNext(params.get('next'))}>
            {me.impersonation ? (
                <Callout tone="warning" icon={ShieldAlert} title={t('account.impersonation.title')}>
                    {t('account.impersonation.body')}
                </Callout>
            ) : (
                <div className="igr:space-y-4">
                    <NameCard me={me} />
                    <EmailCard me={me} />
                    <PasswordCard />
                    <BusinessesCard workspaces={me.workspaces.filter((w) => !w.support)} />
                </div>
            )}
        </AccountFrame>
    );
}

function Section({ icon, title, description, children }: { icon: LucideIcon; title: string; description: string; children: ReactNode }) {
    return (
        <Card>
            <CardHeader>
                <div className="igr:flex igr:items-start igr:gap-3">
                    <IconTile icon={icon} tone="slate" size="sm" />
                    <div className="igr:min-w-0 igr:flex-1">
                        <CardTitle className="igr:text-body">{title}</CardTitle>
                        <CardDescription className="igr:mt-1">{description}</CardDescription>
                    </div>
                </div>
            </CardHeader>
            <CardContent>{children}</CardContent>
        </Card>
    );
}

type Errors = Record<string, string | undefined>;

/** Envía un formulario corto: los errores van a su campo; lo que no es de un campo, a un aviso. */
function useSubmit(fields: readonly string[]) {
    const { t } = useTranslation();
    const [errors, setErrors] = useState<Errors>({});
    const [busy, setBusy] = useState(false);
    const run = async (action: () => Promise<void>) => {
        setBusy(true);
        setErrors({});
        try {
            await action();
        } catch (e) {
            const own = isApiError(e) ? Object.fromEntries(Object.entries(e.fieldErrors).filter(([field]) => fields.includes(field))) : {};
            if (Object.keys(own).length > 0) {
                setErrors(own);
            } else {
                toast.error(t('errors.title'), isApiError(e, 'rate_limited') ? t('auth.tooManyAttempts') : isApiError(e) && e.message !== '' ? e.message : t('errors.generic'));
            }
        } finally {
            setBusy(false);
        }
    };
    return { errors, setErrors, busy, run };
}

function Field({ id, label, error, ...input }: { id: string; label: string; error?: string | undefined } & Omit<React.ComponentProps<typeof Input>, 'id'>) {
    return (
        <div className="igr:space-y-1.5">
            <Label htmlFor={id}>{label}</Label>
            <Input id={id} aria-invalid={error ? true : undefined} {...input} />
            <FieldError message={error} />
        </div>
    );
}

function NameCard({ me }: { me: Me }) {
    const { t } = useTranslation();
    const qc = useQueryClient();
    const [name, setName] = useState(me.user.name);
    const { errors, busy, run } = useSubmit(['name']);
    const submit = (e: SyntheticEvent) => {
        e.preventDefault();
        void run(async () => {
            await updateProfile({ name: name.trim(), email: me.user.email });
            await qc.invalidateQueries({ queryKey: keys.me });
            toast.success(t('account.name.saved'));
        });
    };
    return (
        <Section icon={UserRound} title={t('account.name.title')} description={t('account.name.help')}>
            <form className="igr:space-y-3" onSubmit={submit} noValidate>
                <Field id="account-name" label={t('account.name.label')} autoComplete="name" maxLength={255} value={name} onChange={(e) => setName(e.target.value)} error={errors.name} />
                <Button type="submit" loading={busy} disabled={name.trim() === '' || name.trim() === me.user.name}>
                    {t('account.name.submit')}
                </Button>
            </form>
        </Section>
    );
}

function EmailCard({ me }: { me: Me }) {
    const { t, i18n } = useTranslation();
    const qc = useQueryClient();
    const [email, setEmail] = useState('');
    const [password, setPassword] = useState('');
    const { errors, busy, run } = useSubmit(['email', 'current_password']);
    const pending = me.user.pending_email ?? null;
    const submit = (e: SyntheticEvent) => {
        e.preventDefault();
        void run(async () => {
            await updateProfile({ name: me.user.name, email: email.trim(), current_password: password });
            setEmail('');
            setPassword('');
            await qc.invalidateQueries({ queryKey: keys.me });
        });
    };
    const cancel = () =>
        void run(async () => {
            await cancelEmailChange();
            await qc.invalidateQueries({ queryKey: keys.me });
            toast.info(t('account.email.cancelled'));
        });
    return (
        <Section icon={Mail} title={t('account.email.title')} description={t('account.email.help', { email: me.user.email })}>
            {pending ? (
                <Callout
                    className="igr:mb-4"
                    title={t('account.email.pendingTitle', { email: pending.email })}
                    action={
                        <Button size="sm" variant="outline" onClick={cancel} disabled={busy}>
                            {t('account.email.cancel')}
                        </Button>
                    }
                >
                    {t('account.email.pendingBody', { current: me.user.email, until: formatDateTime(pending.expires_at, i18n.language) })}
                </Callout>
            ) : null}
            <form className="igr:space-y-3" onSubmit={submit} noValidate>
                <Field id="account-email" type="email" label={t('account.email.label')} autoComplete="email" maxLength={255} value={email} onChange={(e) => setEmail(e.target.value)} error={errors.email} />
                <Field
                    id="account-email-password"
                    type="password"
                    label={t('account.currentPassword')}
                    autoComplete="current-password"
                    value={password}
                    onChange={(e) => setPassword(e.target.value)}
                    error={errors.current_password}
                />
                <Button type="submit" loading={busy} disabled={email.trim() === '' || email.trim().toLowerCase() === me.user.email.toLowerCase() || password === ''}>
                    {t('account.email.submit')}
                </Button>
            </form>
        </Section>
    );
}

function PasswordCard() {
    const { t } = useTranslation();
    const qc = useQueryClient();
    const [current, setCurrent] = useState('');
    const [password, setPassword] = useState('');
    const [again, setAgain] = useState('');
    const { errors, setErrors, busy, run } = useSubmit(['current_password', 'password']);
    const submit = (e: SyntheticEvent) => {
        e.preventDefault();
        if (password !== again) {
            setErrors({ again: t('validation.passwordMatch') });
            return;
        }
        void run(async () => {
            await changePassword({ current_password: current, password, password_confirmation: again });
            setCurrent('');
            setPassword('');
            setAgain('');
            // La persona y sus sesiones: las demás se cerraron y un cambio de correo sin confirmar se canceló.
            await qc.invalidateQueries({ queryKey: keys.me });
            toast.success(t('account.password.saved'), t('account.password.savedBody'));
        });
    };
    return (
        <Section icon={KeyRound} title={t('account.password.title')} description={t('account.password.help')}>
            <form className="igr:space-y-3" onSubmit={submit} noValidate>
                <Field
                    id="account-current"
                    type="password"
                    label={t('account.currentPassword')}
                    autoComplete="current-password"
                    value={current}
                    onChange={(e) => setCurrent(e.target.value)}
                    error={errors.current_password}
                />
                <Field
                    id="account-new"
                    type="password"
                    label={t('account.password.new', { count: PASSWORD_MIN })}
                    autoComplete="new-password"
                    value={password}
                    onChange={(e) => setPassword(e.target.value)}
                    error={errors.password}
                />
                <Field id="account-again" type="password" label={t('account.password.again')} autoComplete="new-password" value={again} onChange={(e) => setAgain(e.target.value)} error={errors.again} />
                <Button type="submit" loading={busy} disabled={current === '' || password === '' || again === ''}>
                    {t('account.password.submit')}
                </Button>
            </form>
        </Section>
    );
}

function BusinessesCard({ workspaces }: { workspaces: Workspace[] }) {
    const { t } = useTranslation();
    const qc = useQueryClient();
    const [leaving, setLeaving] = useState<Workspace | null>(null);
    const { busy, run } = useSubmit([]);
    if (workspaces.length === 0) {
        return null;
    }
    const leave = () =>
        void run(async () => {
            if (leaving === null) {
                return;
            }
            const { id, name } = leaving;
            await leaveWorkspace(id);
            setLeaving(null);
            await qc.invalidateQueries({ queryKey: keys.me });
            qc.removeQueries({ queryKey: keys.workspace(id) });
            toast.success(t('account.businesses.left', { name }));
        });
    return (
        <Section icon={Building2} title={t('account.businesses.title')} description={t('account.businesses.help')}>
            <ul className="igr:divide-y igr:rounded-lg igr:border">
                {workspaces.map((w) => (
                    <li key={w.id} className="igr:flex igr:items-center igr:gap-3 igr:px-3 igr:py-2.5">
                        <div className="igr:min-w-0 igr:flex-1">
                            <p className="igr:truncate igr:text-support igr:font-medium">{w.name}</p>
                            <p className="igr:text-caption igr:text-muted-foreground">{t(`roles.${w.role}`)}</p>
                        </div>
                        <Button variant="ghost" size="sm" onClick={() => setLeaving(w)} aria-label={t('account.businesses.leaveLabel', { name: w.name })}>
                            <LogOut />
                            {t('account.businesses.leave')}
                        </Button>
                    </li>
                ))}
            </ul>
            <ConfirmDialog
                open={leaving !== null}
                onOpenChange={(open) => (open ? null : setLeaving(null))}
                tone="danger"
                loading={busy}
                title={t('account.businesses.confirmTitle', { name: leaving?.name ?? '' })}
                description={t('account.businesses.confirmBody')}
                confirmLabel={t('account.businesses.confirm')}
                onConfirm={leave}
            />
        </Section>
    );
}
