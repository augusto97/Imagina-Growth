import { Plus } from 'lucide-react';
import { type SyntheticEvent, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { CopyButton } from '@/components/ui/copy-field';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { ErrorState, FieldError } from '@/components/ui/misc';
import { SegmentedControl } from '@/components/ui/segmented';
import { Skeleton } from '@/components/ui/skeleton';
import { Allows, SheetSection } from '@/features/connections/Sheets';
import { GuideHelpButton } from '@/features/guides/GuideHelpButton';
import { GuideLinks } from '@/features/guides/GuideParts';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { formatDateTime, formatMoney } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { type PaymentAccount, type PaymentProvider, type PaymentsData, useConnectPayments, useDefaultPayments, useDisconnectPayments, usePayments } from './api';
import { ProviderMark } from './ProviderMark';

/**
 * La hoja «Cobros» de Conexiones (0.51.0): conectar Mercado Pago (solo el Access Token) o Wompi (tres llaves y pegar la
 * URL de eventos en su panel), lo cobrado en 30 días, con qué pasarela salen los cobros y desconectar. Los pasos son los
 * del panel de cada pasarela, cortos y en orden.
 */
export function PaymentsSheet() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageWorkspace');
    const canSeeCharges = useCan('useInbox');
    const query = usePayments(workspace.id);
    const [adding, setAdding] = useState<PaymentProvider | null>(null);

    if (blockedByError(query)) return <ErrorState error={query.error} onRetry={() => void query.refetch()} />;
    if (!query.data) return <Skeleton className="igr:h-40 igr:w-full" />;
    const data = query.data;
    const connected = new Set(data.accounts.map((a) => a.provider));
    // Solo las que cobran en la moneda del negocio (0.81.0).
    const missing = data.providers.filter((p) => !connected.has(p));
    const none = data.providers.length === 0;
    const provider = adding ?? missing[0] ?? null;
    // 0.67.0: volver a conectar una pasarela ya conectada cambia sus llaves (p. ej. para pegar la clave secreta de webhooks).
    const changing = provider !== null && connected.has(provider);

    return (
        <>
            {none ? (
                <Callout tone="warning" title={t('payments.sheet.noneTitle', { currency: data.currency })}>
                    {t(data.accounts.length > 0 ? 'payments.sheet.noneKept' : 'payments.sheet.none', { currency: data.currency })}
                </Callout>
            ) : (
                <SheetSection title={t('connections.hub.sheet.allows')}>
                    <Allows card="payments" />
                </SheetSection>
            )}
            {data.accounts.length > 0 ? (
                <SheetSection title={t('payments.sheet.accounts')}>
                    <ul className="igr:space-y-2">
                        {data.accounts.map((a) => (
                            <AccountRow key={a.id} account={a} many={data.accounts.length > 1} canManage={canManage} onChangeKeys={() => setAdding(a.provider)} />
                        ))}
                    </ul>
                    {data.stats !== null ? <PaymentStats stats={data.stats} currency={data.currency} locale={workspace.locale} /> : null}
                    {canSeeCharges ? (
                        <Link className="igr:text-support igr:font-medium igr:text-primary igr:hover:underline" to={`/w/${workspace.id}/cobros`}>
                            {t('payments.sheet.all')}
                        </Link>
                    ) : null}
                </SheetSection>
            ) : null}
            {canSeeCharges ? (
                <SheetSection title={t('bankNotices.charges.ask')}>
                    <p className="igr:text-support igr:text-muted-foreground">{t('bankNotices.charges.body')}</p>
                    <Link className="igr:text-support igr:font-medium igr:text-primary igr:hover:underline" to={`/w/${workspace.id}/cobros/banco`}>
                        {t('bankNotices.charges.open')}
                    </Link>
                </SheetSection>
            ) : null}
            {canManage && provider !== null ? (
                <SheetSection
                    title={
                        changing
                            ? t('payments.sheet.changeKeysTitle', { provider: t(`payments.providers.${provider}`) })
                            : data.accounts.length > 0
                              ? t('connections.hub.sheet.another')
                              : t('connections.hub.sheet.connect')
                    }
                >
                    {!changing && missing.length > 1 ? (
                        <SegmentedControl<PaymentProvider>
                            label={t('payments.sheet.provider')}
                            value={provider}
                            options={missing.map((p) => ({ value: p, label: t(`payments.providers.${p}`) }))}
                            onChange={setAdding}
                        />
                    ) : changing ? null : (
                        <p className="igr:flex igr:items-center igr:gap-2.5 igr:text-body igr:font-medium">
                            <ProviderMark provider={provider} />
                            {t(`payments.providers.${provider}`)}
                        </p>
                    )}
                    <ConnectForm key={provider} provider={provider} currency={data.currency} onDone={() => setAdding(null)} />
                </SheetSection>
            ) : null}
            {!canManage && !none && data.accounts.length === 0 ? <p className="igr:text-support igr:text-muted-foreground">{t('payments.sheet.askOwner', { providers: data.providers.map((p) => t(`payments.providers.${p}`)).join(` ${t('payments.sheet.or')} `) })}</p> : null}
        </>
    );
}

function AccountRow({ account, many, canManage, onChangeKeys }: { account: PaymentAccount; many: boolean; canManage: boolean; onChangeKeys: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const setDefault = useDefaultPayments(workspace.id);
    const disconnect = useDisconnectPayments(workspace.id);
    const [confirming, setConfirming] = useState(false);
    return (
        <li className="igr:space-y-3 igr:rounded-lg igr:border igr:p-3 igr:text-support" data-testid={`payments-account-${account.provider}`}>
            <div className="igr:flex igr:items-center igr:gap-3">
                <ProviderMark provider={account.provider} />
                <div className="igr:min-w-0 igr:flex-1">
                    <p className="igr:font-medium">{account.provider_label}</p>
                    {account.name ? <p className="igr:truncate igr:text-caption igr:text-muted-foreground">{account.name}</p> : null}
                </div>
                {account.mode === 'test' ? <Badge variant="warning">{t('payments.sheet.test')}</Badge> : null}
                {account.status === 'error' ? <Badge variant="destructive">{t('payments.sheet.error')}</Badge> : null}
                {many && account.is_default ? <Badge variant="secondary">{t('payments.sheet.default')}</Badge> : null}
            </div>
            {account.status === 'error' ? (
                <>
                    {account.last_error ? <p className="igr:text-caption igr:text-destructive">{account.last_error}</p> : null}
                    <GuideHelpButton problem={account.provider} always />
                </>
            ) : null}
            {account.mode === 'test' ? <p className="igr:text-caption igr:text-muted-foreground">{t('payments.sheet.testHint')}</p> : null}
            {account.provider === 'mercadopago' ? (
                <p className="igr:text-caption igr:text-muted-foreground" data-testid="payments-mp-signed">
                    {account.signed_notices ? t('payments.sheet.mercadopago.signed') : t('payments.sheet.mercadopago.unsigned')}
                </p>
            ) : null}
            {account.webhook_url ? (
                <div className="igr:space-y-1">
                    <p className="igr:text-caption igr:text-muted-foreground">{t('payments.sheet.wompi.eventsUrl')}</p>
                    <div className="igr:flex igr:items-center igr:gap-1 igr:rounded-md igr:bg-muted/60 igr:p-2">
                        <code className="igr:min-w-0 igr:flex-1 igr:text-caption igr:break-all" data-testid="payments-webhook-url">
                            {account.webhook_url}
                        </code>
                        <CopyButton value={account.webhook_url} />
                    </div>
                    <p className="igr:text-caption igr:text-muted-foreground">
                        {account.last_event_at ? t('payments.sheet.wompi.lastEvent', { at: formatDateTime(account.last_event_at, workspace.locale, workspace.timezone) }) : t('payments.sheet.wompi.noEvents')}
                    </p>
                </div>
            ) : null}
            {canManage ? (
                <div className="igr:flex igr:flex-wrap igr:gap-2">
                    {many && !account.is_default ? (
                        <Button size="sm" variant="outline" loading={setDefault.isPending} onClick={() => setDefault.mutate(account.id, { onError: () => toast.error(t('payments.sheet.saveError')) })}>
                            {t('payments.sheet.makeDefault')}
                        </Button>
                    ) : null}
                    <Button size="sm" variant="outline" onClick={onChangeKeys}>
                        {t('payments.sheet.changeKeys')}
                    </Button>
                    <Button size="sm" variant="ghost" className="igr:text-destructive" onClick={() => setConfirming(true)}>
                        {t('payments.sheet.disconnect')}
                    </Button>
                </div>
            ) : null}
            <ConfirmDialog
                open={confirming}
                onOpenChange={setConfirming}
                title={t('payments.sheet.disconnectTitle', { provider: account.provider_label })}
                description={t('payments.sheet.disconnectBody')}
                confirmLabel={t('payments.sheet.disconnect')}
                tone="danger"
                loading={disconnect.isPending}
                onConfirm={() =>
                    disconnect.mutate(account.id, {
                        onSuccess: () => {
                            setConfirming(false);
                            toast.success(t('payments.sheet.disconnected', { provider: account.provider_label }));
                        },
                        onError: () => toast.error(t('payments.sheet.saveError')),
                    })
                }
            />
        </li>
    );
}

/** El formulario de llaves con los pasos del panel de la pasarela. Las llaves se revisan con la pasarela al guardar. */
function ConnectForm({ provider, currency, onDone }: { provider: PaymentProvider; currency: string; onDone: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const connect = useConnectPayments(workspace.id);
    const [form, setForm] = useState({ access_token: '', webhook_secret: '', public_key: '', private_key: '', events_secret: '' });
    const field = (name: string) => (isApiError(connect.error) ? connect.error.fieldErrors[name] : undefined);
    const general = isApiError(connect.error) && Object.keys(connect.error.fieldErrors).length === 0 ? connect.error.message : field('provider');
    const steps = t(`payments.sheet.${provider}.steps`, { returnObjects: true });

    const submit = (e: SyntheticEvent<HTMLFormElement>) => {
        e.preventDefault();
        const body =
            provider === 'mercadopago'
                ? { provider, access_token: form.access_token.trim(), ...(form.webhook_secret.trim() !== '' ? { webhook_secret: form.webhook_secret.trim() } : {}) }
                : { provider, public_key: form.public_key.trim(), private_key: form.private_key.trim(), events_secret: form.events_secret.trim() };
        connect.mutate(body, {
            onSuccess: () => {
                toast.success(t('payments.sheet.connected', { provider: t(`payments.providers.${provider}`) }));
                onDone();
            },
        });
    };

    return (
        <form onSubmit={submit} className="igr:space-y-4" data-testid={`payments-connect-${provider}`}>
            <ol className="igr:list-decimal igr:space-y-1 igr:pl-5 igr:text-support igr:text-muted-foreground">
                {(Array.isArray(steps) ? (steps as string[]) : []).map((s) => (
                    <li key={s}>{s}</li>
                ))}
            </ol>
            <GuideLinks links={[provider === 'mercadopago' ? 'mercadopagoApps' : 'wompiAccount']} />
            {provider === 'mercadopago' ? (
                <>
                    <Field label={t('payments.sheet.mercadopago.token')} error={field('access_token')}>
                        {(input) => <Input {...input} type="password" autoComplete="off" required placeholder="APP_USR-…" value={form.access_token} onChange={(e) => setForm({ ...form, access_token: e.target.value })} />}
                    </Field>
                    <Field label={t('payments.sheet.mercadopago.secret')} optional hint={t('payments.sheet.mercadopago.secretHint')} error={field('webhook_secret')}>
                        {(input) => <Input {...input} type="password" autoComplete="off" value={form.webhook_secret} onChange={(e) => setForm({ ...form, webhook_secret: e.target.value })} />}
                    </Field>
                </>
            ) : (
                <>
                    <Field label={t('payments.sheet.wompi.publicKey')} error={field('public_key')}>
                        {(input) => <Input {...input} autoComplete="off" required placeholder="pub_prod_…" value={form.public_key} onChange={(e) => setForm({ ...form, public_key: e.target.value })} />}
                    </Field>
                    <Field label={t('payments.sheet.wompi.privateKey')} error={field('private_key')}>
                        {(input) => <Input {...input} type="password" autoComplete="off" required placeholder="prv_prod_…" value={form.private_key} onChange={(e) => setForm({ ...form, private_key: e.target.value })} />}
                    </Field>
                    <Field label={t('payments.sheet.wompi.eventsSecret')} error={field('events_secret')}>
                        {(input) => <Input {...input} type="password" autoComplete="off" required placeholder="prod_events_…" value={form.events_secret} onChange={(e) => setForm({ ...form, events_secret: e.target.value })} />}
                    </Field>
                    <Callout tone="info">{t('payments.sheet.wompi.pluginWarning')}</Callout>
                </>
            )}
            <p className="igr:text-caption igr:text-muted-foreground">{t('payments.sheet.currency', { currency })}</p>
            {general ? <FieldError message={general} /> : null}
            {connect.isError ? <GuideHelpButton problem={provider} always /> : null}
            <Button type="submit" loading={connect.isPending}>
                <Plus aria-hidden />
                {t('payments.sheet.connect', { provider: t(`payments.providers.${provider}`) })}
            </Button>
        </form>
    );
}

function PaymentStats({ stats, currency, locale }: { stats: NonNullable<PaymentsData['stats']>; currency: string; locale: string }) {
    const { t } = useTranslation();

    return (
        <p className="igr:text-caption igr:text-muted-foreground" data-testid="payments-stats">
            {stats.paid > 0
                ? t('payments.sheet.stats', { days: stats.days, count: stats.paid, total: formatMoney(stats.paid_total, currency, locale) })
                : t('payments.sheet.statsNone', { days: stats.days })}
            {stats.pending > 0 ? ` ${t('payments.sheet.pending', { count: stats.pending })}` : ''}
        </p>
    );
}
