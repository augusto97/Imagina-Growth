import { useQuery, useQueryClient } from '@tanstack/react-query';
import { Copy, Download, KeyRound, ShieldAlert, ShieldCheck, Smartphone } from 'lucide-react';
import { useState, type SyntheticEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { useNavigate, useSearchParams } from 'react-router';
import { keys, useMe } from '@/api/queries';
import { FullPageSkeleton } from '@/components/layout/guards';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { CopyButton, copyText } from '@/components/ui/copy-field';
import { IconTile } from '@/components/ui/icon-tile';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { AccountFrame } from '@/features/account/AccountFrame';
import { usePasswordConfirm } from '@/hooks/usePasswordConfirm';
import { useStepFocus } from '@/hooks/useStepFocus';
import { api, isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { safeNext } from '@/lib/forms';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { SessionsCard } from './SessionsCard';

type Step = 'intro' | 'setup' | 'codes' | 'enabled';

export function SecurityPage() {
    const { t } = useTranslation();
    const navigate = useNavigate();
    const qc = useQueryClient();
    const [params] = useSearchParams();
    const next = safeNext(params.get('next'));
    const required = params.get('requerido') === '1';
    const { data: me } = useMe();
    const { run, dialog } = usePasswordConfirm();

    const [step, setStep] = useState<Step>(() => (me?.user.two_factor_enabled === true ? 'enabled' : 'intro'));
    const [round, setRound] = useState(0);
    const [codes, setCodes] = useState<string[]>([]);
    const [code, setCode] = useState('');
    const [error, setError] = useState<string | undefined>();
    const [busy, setBusy] = useState(false);
    const [turningOff, setTurningOff] = useState(false);

    // Si la activación quedó a medias (secreto creado sin confirmar), se retoma en el paso del QR.
    const pending = me?.user.two_factor_pending === true;
    const showSetup = step === 'setup' || (step === 'intro' && pending);
    const setup = useQuery({
        queryKey: ['two-factor-setup', round],
        queryFn: async () => {
            const [qrRes, secretRes] = await Promise.all([
                run(() => api.get<{ svg: string; url: string }>('/auth/user/two-factor-qr-code')),
                run(() => api.get<{ secretKey: string }>('/auth/user/two-factor-secret-key')),
            ]);
            return { svg: qrRes.svg, url: qrRes.url, secret: secretRes.secretKey };
        },
        enabled: showSetup,
        staleTime: Infinity,
        gcTime: 0,
        retry: false,
    });
    const view: Step = showSetup ? 'setup' : step;
    const stepBox = useStepFocus(view);
    const on = view === 'enabled' || view === 'codes';
    const qr = setup.data?.svg ?? null;
    const secret = setup.data?.secret ?? null;
    // En el celular se activa con un toque o pegando la clave: el QR no se puede escanear con el mismo teléfono (0.84.0).
    const [qrOpen, setQrOpen] = useState(false);

    const enable = async () => {
        setBusy(true);
        try {
            await run(() => api.post('/auth/user/two-factor-authentication'));
            setRound((r) => r + 1);
            setStep('setup');
        } catch (e) {
            if (!(e instanceof Error && e.message === 'cancelled')) {
                toast.error(t('errors.generic'));
            }
        } finally {
            setBusy(false);
        }
    };

    const confirm = async (event: SyntheticEvent) => {
        event.preventDefault();
        setBusy(true);
        setError(undefined);
        try {
            await run(() => api.post('/auth/user/confirmed-two-factor-authentication', { code: code.replace(/\s/g, '') }));
            const list = await run(() => api.get<string[]>('/auth/user/two-factor-recovery-codes'));
            setCodes(list);
            setStep('codes');
            await qc.invalidateQueries({ queryKey: keys.me });
            toast.success(t('security.enabledToast'));
        } catch (e) {
            setError(isApiError(e, 'validation') ? t('auth.invalidCode') : t('errors.generic'));
        } finally {
            setBusy(false);
        }
    };

    const showCodes = async (regenerate: boolean) => {
        setBusy(true);
        try {
            if (regenerate) {
                await run(() => api.post('/auth/user/two-factor-recovery-codes'));
            }
            setCodes(await run(() => api.get<string[]>('/auth/user/two-factor-recovery-codes')));
            setStep('codes');
        } catch (e) {
            if (!(e instanceof Error && e.message === 'cancelled')) {
                toast.error(t('errors.generic'));
            }
        } finally {
            setBusy(false);
        }
    };

    const disable = async () => {
        setTurningOff(false);
        setBusy(true);
        try {
            await run(() => api.delete('/auth/user/two-factor-authentication'));
            await qc.invalidateQueries({ queryKey: keys.me });
            setStep('intro');
            toast.info(t('security.disabledToast'));
        } catch (e) {
            if (!(e instanceof Error && e.message === 'cancelled')) {
                toast.error(t('errors.generic'));
            }
        } finally {
            setBusy(false);
        }
    };

    const copyCodes = async () => {
        if (await copyText(codes.join('\n'))) toast.success(t('common.copied'));
    };

    const downloadCodes = () => {
        const blob = new Blob([`${t('security.codesFileHeader')}\n\n${codes.join('\n')}\n`], { type: 'text/plain' });
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = 'imagina-growth-codigos-de-recuperacion.txt';
        a.click();
        URL.revokeObjectURL(url);
    };

    if (!me) {
        return <FullPageSkeleton />;
    }

    return (
        <>
            <AccountFrame me={me} title={t('security.pageTitle')} page="/seguridad" next={view !== 'setup' && !required ? next : null}>
                {required && view !== 'codes' ? (
                    <div className="igr:mb-4 igr:flex igr:gap-2 igr:rounded-lg igr:border igr:border-warning-line igr:bg-warning-soft igr:p-3 igr:text-support">
                        <ShieldAlert className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-warning-icon" />
                        <p>{me.user.two_factor_reset ? t('security.resetNotice') : t('security.requiredNotice')}</p>
                    </div>
                ) : null}
                <Card ref={stepBox}>
                    <CardHeader>
                        <div className="igr:flex igr:items-start igr:gap-3">
                            <IconTile icon={on ? ShieldCheck : ShieldAlert} tone={on ? 'emerald' : 'amber'} size="sm" />
                            <div className="igr:min-w-0 igr:flex-1">
                                <div className="igr:flex igr:items-center igr:justify-between igr:gap-2">
                                    <CardTitle className="igr:text-body">{t('security.title')}</CardTitle>
                                    {on ? <Badge variant="success">{t('security.on')}</Badge> : <Badge variant="warning">{t('security.off')}</Badge>}
                                </div>
                                <CardDescription className="igr:mt-1">{t('security.description')}</CardDescription>
                            </div>
                        </div>
                    </CardHeader>
                    <CardContent className="igr:space-y-4">
                        {view === 'intro' ? (
                            <>
                                <ol className="igr:space-y-2.5">
                                    {(['introStep1', 'introStep2', 'introStep3'] as const).map((key, i) => (
                                        <li key={key} className="igr:flex igr:gap-3 igr:text-support">
                                            <span
                                                aria-hidden
                                                className="igr:flex igr:size-6 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-full igr:bg-brand-soft igr:text-caption igr:font-semibold igr:text-brand-soft-foreground"
                                            >
                                                {i + 1}
                                            </span>
                                            <span className="igr:pt-0.5 igr:text-muted-foreground">{t(`security.${key}`)}</span>
                                        </li>
                                    ))}
                                </ol>
                                <Button onClick={() => void enable()} loading={busy}>
                                    <ShieldCheck />
                                    {t('security.enable')}
                                </Button>
                            </>
                        ) : null}

                        {view === 'setup' && blockedByError(setup) ? (
                            <Callout
                                tone="warning"
                                action={
                                    <Button size="sm" variant="outline" onClick={() => void setup.refetch()}>
                                        {t('common.retry')}
                                    </Button>
                                }
                            >
                                {t('security.setupFailed')}
                            </Callout>
                        ) : view === 'setup' ? (
                            <div className="igr:grid igr:gap-5 igr:md:grid-cols-[180px_1fr]">
                                <div id="two-factor-qr" className={cn('igr:max-md:order-2', !qrOpen && 'igr:max-md:hidden')}>
                                    {qr ? (
                                        <div className="igr-qr" role="img" aria-label={t('security.qrLabel')} dangerouslySetInnerHTML={{ __html: qr }} />
                                    ) : (
                                        <Skeleton className="igr:size-44" />
                                    )}
                                </div>
                                <div className="igr:space-y-4">
                                    <div className="igr:space-y-2.5 igr:md:hidden">
                                        <p data-step-title className="igr:text-support">
                                            {t('security.phoneStep')}
                                        </p>
                                        {setup.data ? (
                                            <>
                                                <Button asChild className="igr:w-full" size="lg">
                                                    <a href={setup.data.url}>
                                                        <Smartphone aria-hidden />
                                                        {t('security.openApp')}
                                                    </a>
                                                </Button>
                                                <CopyButton value={setup.data.secret} size="lg" className="igr:w-full">
                                                    {t('security.copyKey')}
                                                </CopyButton>
                                            </>
                                        ) : (
                                            <Skeleton className="igr:h-24 igr:w-full" />
                                        )}
                                        <p className="igr:text-caption igr:text-muted-foreground">{t('security.phoneHelp')}</p>
                                    </div>
                                    <div className="igr:space-y-3 igr:max-md:hidden">
                                        <p data-step-title className="igr:text-support">
                                            {t('security.scan')}
                                        </p>
                                        {secret ? (
                                            <div>
                                                <p className="igr:text-caption igr:text-muted-foreground">{t('security.manualKey')}</p>
                                                <div className="igr:mt-1 igr:flex igr:items-center igr:gap-2">
                                                    <code className="igr:min-w-0 igr:flex-1 igr:rounded-md igr:bg-muted igr:px-2 igr:py-1.5 igr:font-mono igr:text-caption igr:break-all">{secret}</code>
                                                    <CopyButton value={secret} label={t('security.copyKey')} />
                                                </div>
                                            </div>
                                        ) : null}
                                    </div>
                                    <form className="igr:space-y-3" onSubmit={(e) => void confirm(e)}>
                                        <div className="igr:space-y-1.5">
                                            <Label htmlFor="code">{t('security.enterCode')}</Label>
                                            <Input
                                                id="code"
                                                inputMode="numeric"
                                                autoComplete="one-time-code"
                                                className="igr:font-mono igr:tracking-[0.3em]"
                                                maxLength={7}
                                                value={code}
                                                onChange={(e) => setCode(e.target.value)}
                                                aria-invalid={error ? true : undefined}
                                            />
                                            <FieldError message={error} />
                                        </div>
                                        <Button type="submit" loading={busy} disabled={code.replace(/\s/g, '').length < 6} className="igr:max-md:h-10 igr:max-md:w-full">
                                            {t('security.confirm')}
                                        </Button>
                                    </form>
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        className="igr:h-10 igr:w-full igr:md:hidden"
                                        aria-expanded={qrOpen}
                                        aria-controls="two-factor-qr"
                                        onClick={() => setQrOpen((o) => !o)}
                                    >
                                        {t('security.showQr')}
                                    </Button>
                                </div>
                            </div>
                        ) : null}

                        {view === 'codes' ? (
                            <>
                                <div className="igr:flex igr:gap-2 igr:rounded-lg igr:bg-muted igr:p-3 igr:text-support">
                                    <KeyRound className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-muted-foreground" />
                                    <p data-step-title>{t('security.codesHelp')}</p>
                                </div>
                                <ul className="igr:grid igr:grid-cols-2 igr:gap-2 igr:font-mono igr:text-support">
                                    {codes.map((c) => (
                                        <li key={c} className="igr:rounded-md igr:border igr:px-2 igr:py-1.5 igr:text-center">
                                            {c}
                                        </li>
                                    ))}
                                </ul>
                                <div className="igr:flex igr:flex-wrap igr:gap-2">
                                    <Button variant="outline" onClick={() => void copyCodes()}>
                                        <Copy />
                                        {t('common.copy')}
                                    </Button>
                                    <Button variant="outline" onClick={downloadCodes}>
                                        <Download />
                                        {t('security.download')}
                                    </Button>
                                    <Button className="igr:ml-auto" onClick={() => void navigate(next, { replace: true })}>
                                        {t('common.continue')}
                                    </Button>
                                </div>
                            </>
                        ) : null}

                        {view === 'enabled' ? (
                            <>
                                <p className="igr:text-support igr:text-muted-foreground">{t('security.enabledHelp')}</p>
                                <div className="igr:flex igr:flex-wrap igr:gap-2">
                                    <Button variant="outline" onClick={() => void showCodes(false)} loading={busy}>
                                        {t('security.viewCodes')}
                                    </Button>
                                    <Button variant="outline" onClick={() => void showCodes(true)} disabled={busy}>
                                        {t('security.regenerate')}
                                    </Button>
                                    <Button variant="ghost" className="igr:ml-auto igr:text-destructive" onClick={() => setTurningOff(true)} disabled={busy}>
                                        {t('security.disable')}
                                    </Button>
                                </div>
                            </>
                        ) : null}
                    </CardContent>
                </Card>
                {required ? null : <SessionsCard />}
            </AccountFrame>
            <ConfirmDialog
                open={turningOff}
                onOpenChange={setTurningOff}
                tone="danger"
                title={t('security.disableTitle')}
                description={t('security.disableHelp')}
                confirmLabel={t('security.disable')}
                onConfirm={() => void disable()}
            />
            {dialog}
        </>
    );
}
