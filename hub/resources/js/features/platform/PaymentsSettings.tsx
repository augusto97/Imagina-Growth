import { PlugZap, Webhook } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import type { GatewayKey } from '@/features/billing/api';
import { GatewayMark } from '@/features/billing/GatewayMark';
import { useWorkspace } from '@/hooks/useWorkspace';
import { GuideHelpButton } from '@/features/guides/GuideHelpButton';
import { isApiError } from '@/lib/api';
import { formatDateTime } from '@/lib/format';
import { toast } from '@/stores/toast';
import { type PaymentsTestResult, type SettingsSection, usePayPalWebhook, usePaymentsTest } from './settings-api';

const PROVIDERS: GatewayKey[] = ['mercadopago', 'paypal'];

/**
 * Plataforma → Ajustes → Cobros en línea (0.74.0): cómo está cada pasarela (llaves, avisos y si está en modo de prueba),
 * el botón que la prueba con lo guardado y, en PayPal, el que crea el webhook.
 */
export function PaymentsPanel({ section, dirty }: { section: SettingsSection; dirty: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const test = usePaymentsTest();
    const webhook = usePayPalWebhook();
    const [results, setResults] = useState<Partial<Record<GatewayKey, PaymentsTestResult>>>({});
    const gateways = section.info.gateways;
    if (!gateways) return null;
    const saved = (key: string) => section.fields.find((f) => f.key === key)?.configured === true;
    const notices: Record<GatewayKey, boolean> = { mercadopago: saved('mercadopago_webhook_secret'), paypal: saved('paypal_webhook_id') };

    const run = (provider: GatewayKey) =>
        test.mutate(provider, {
            onSuccess: (r) => setResults((old) => ({ ...old, [provider]: r })),
            onError: (e) => {
                const body = isApiError(e) && e.body && typeof e.body === 'object' && 'ok' in e.body ? (e.body as PaymentsTestResult) : null;
                setResults((old) => ({ ...old, [provider]: body ?? { ok: false, provider, message: isApiError(e) ? e.message : t('errors.title') } }));
            },
        });

    return (
        <div className="igr:divide-y igr:rounded-md igr:border igr:bg-muted/40">
            {PROVIDERS.map((provider) => {
                const g = gateways[provider];
                const result = results[provider];
                return (
                    <div key={provider} className="igr:space-y-2 igr:p-3">
                        <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                            <GatewayMark provider={provider} size="sm" />
                            <p className="igr:text-support igr:font-medium">{t(`billing.gateway.${provider}`)}</p>
                            <Badge variant={g.configured ? 'success' : 'outline'}>{t(g.configured ? 'platformSettings.payments.on' : 'platformSettings.payments.off')}</Badge>
                            {g.configured && g.test ? <Badge variant="warning">{t('billing.subscribe.test')}</Badge> : null}
                            {g.configured && !notices[provider] ? <Badge variant="warning">{t('platformSettings.payments.noNotices')}</Badge> : null}
                            <div className="igr:ml-auto igr:flex igr:flex-wrap igr:gap-2">
                                {provider === 'paypal' && g.configured ? (
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="outline"
                                        loading={webhook.isPending}
                                        disabled={dirty}
                                        onClick={() =>
                                            webhook.mutate(undefined, {
                                                onSuccess: () => toast.success(t('platformSettings.payments.noticesOn')),
                                                onError: (e) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined),
                                            })
                                        }
                                    >
                                        <Webhook />
                                        {t(notices.paypal ? 'platformSettings.payments.noticesAgain' : 'platformSettings.payments.activateNotices')}
                                    </Button>
                                ) : null}
                                <Button type="button" size="sm" variant="outline" loading={test.isPending && test.variables === provider} disabled={!g.configured || dirty} onClick={() => run(provider)}>
                                    <PlugZap />
                                    {t('platformSettings.payments.test')}
                                </Button>
                            </div>
                        </div>
                        {result ? (
                            <p role="status" className={result.ok ? 'igr:text-caption igr:text-success' : 'igr:text-caption igr:text-destructive'}>
                                {result.ok
                                    ? t(result.name ? 'platformSettings.payments.okAs' : 'platformSettings.payments.ok', { name: result.name ?? '', currency: result.currency ?? '' })
                                    : result.message}
                            </p>
                        ) : null}
                        {result && !result.ok ? <GuideHelpButton problem="key" always /> : null}
                        {g.configured ? (
                            <p className="igr:text-caption igr:text-muted-foreground">
                                {g.last_webhook_at ? t('platformSettings.payments.lastNotice', { at: formatDateTime(g.last_webhook_at, workspace.locale, workspace.timezone) }) : t('platformSettings.payments.neverNotice')}
                            </p>
                        ) : null}
                    </div>
                );
            })}
            {dirty ? <p className="igr:p-3 igr:text-caption igr:text-muted-foreground">{t('platformSettings.payments.saveFirst')}</p> : null}
        </div>
    );
}
