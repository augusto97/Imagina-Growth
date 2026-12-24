import { Mail } from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge, type BadgeProps } from '@/components/ui/badge';
import { BrandMark } from '@/components/ui/brand-mark';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { IconTile } from '@/components/ui/icon-tile';
import { Checkbox } from '@/components/ui/input';
import { Switch } from '@/components/ui/switch';
import { errorMessage } from '@/features/contacts/errors';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney, tightCurrency } from '@/lib/format';
import { numberFormat } from '@/lib/intlCache';
import { toast } from '@/stores/toast';
import { useCreateCheckTemplate } from '../api';
import { useAudience } from '../audience';
import { countryName } from '../rules';
import type { CheckSetup, OnsiteOptions, WidgetContent } from '../types';
import { Section } from './fields';

/**
 * Comprobar quién es (0.90.0, docs/diseno/conexiones-abiertas.md §6): el interruptor con lo que cambia, por dónde le llega el código al
 * cliente (cada camino con lo que falta y el botón que lo arregla) y qué acciones propias también lo esperan. Apagado de fábrica. Cómo lo
 * ve el cliente está al lado, en la vista previa.
 */
export function IdentityPart({ c, options, update }: { c: WidgetContent; options: OnsiteOptions | undefined; update: (patch: { content: Partial<WidgetContent> }) => void }) {
    const { t } = useTranslation();
    const { store } = useAudience();
    const check = options?.web_chat?.check;
    const on = Boolean(c.verify);
    const who = store ? 'store' : 'services';
    const marked = c.verify_actions ?? [];
    return (
        <>
            <Section>
                <Switch
                    checked={on}
                    onCheckedChange={(verify) => update({ content: { verify } })}
                    label={t('chatVerify.settings.on')}
                    description={
                        <>
                            <span className="igr:block">{t(`chatVerify.settings.changes.${who}`)}</span>
                            <span className="igr:mt-1 igr:block">{t(`chatVerify.settings.same.${who}`)}</span>
                        </>
                    }
                />
                {on && check && !check.email.ready && check.whatsapp.state !== 'ready' ? (
                    <Callout tone="warning" title={t('chatVerify.settings.nowhere.title')}>
                        {t('chatVerify.settings.nowhere.body')}
                    </Callout>
                ) : null}
            </Section>
            {check ? (
                <Section title={t('chatVerify.settings.ways.title')} description={t('chatVerify.settings.ways.help', { minutes: check.minutes, hours: check.hours })}>
                    <ul className="igr:divide-y">
                        <EmailWay check={check} />
                        <WhatsAppWay check={check} />
                    </ul>
                </Section>
            ) : null}
            {on && check && check.actions.length > 0 ? (
                <Section title={t('chatVerify.settings.actions.title')} description={t('chatVerify.settings.actions.help')}>
                    <div className="igr:space-y-3 igr:pointer-coarse:space-y-4">
                        {check.actions.map((a) => (
                            <label key={a.key} className="igr:flex igr:items-start igr:gap-2 igr:text-support">
                                <Checkbox
                                    className="igr:mt-0.5"
                                    checked={a.always || marked.includes(a.key)}
                                    disabled={a.always}
                                    onChange={(e) => update({ content: { verify_actions: e.target.checked ? [...marked, a.key] : marked.filter((k) => k !== a.key) } })}
                                />
                                <span className="igr:min-w-0">
                                    {a.name}
                                    {a.always ? <span className="igr:block igr:text-caption igr:text-muted-foreground">{t('chatVerify.settings.actions.always')}</span> : null}
                                </span>
                            </label>
                        ))}
                    </div>
                </Section>
            ) : null}
        </>
    );
}

/** Un camino por el que le llega el código: cómo va, lo que hace falta y el botón que lo arregla. */
function Way({ mark, name, badge, tone, children, action }: { mark: ReactNode; name: string; badge: string; tone: BadgeProps['variant']; children: ReactNode; action?: ReactNode }) {
    return (
        <li className="igr:flex igr:flex-wrap igr:items-start igr:gap-x-3 igr:gap-y-2.5 igr:py-3.5 igr:first:pt-1 igr:last:pb-0">
            {mark}
            <div className="igr:min-w-0 igr:flex-1 igr:basis-56">
                <p className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-1 igr:text-support igr:font-medium">
                    {name}
                    <Badge variant={tone}>{badge}</Badge>
                </p>
                <div className="igr:mt-0.5 igr:space-y-1 igr:text-support igr:text-pretty igr:wrap-anywhere igr:text-muted-foreground">{children}</div>
            </div>
            {action ? <div className="igr:max-sm:w-full igr:max-sm:pl-10">{action}</div> : null}
        </li>
    );
}

/** El botón que lleva a Conexiones, para quien las administra. */
function Connect({ card, label }: { card: 'email' | 'whatsapp'; label: string }) {
    const { workspace } = useWorkspace();
    return (
        <Button asChild variant="outline" size="sm">
            <Link to={`/w/${workspace.id}/conexiones?tarjeta=${card}`}>{label}</Link>
        </Button>
    );
}

function EmailWay({ check }: { check: CheckSetup }) {
    const { t } = useTranslation();
    const canConnect = useCan('manageWorkspace');
    const { ready, from } = check.email;
    const optional = check.whatsapp.state === 'ready';
    return (
        <Way
            mark={<IconTile icon={Mail} tone="slate" size="sm" />}
            name={t('chatVerify.settings.email.name')}
            badge={t(`chatVerify.settings.badge.${ready ? 'ready' : optional ? 'optional' : 'none'}`)}
            tone={ready ? 'success' : optional ? 'outline' : 'warning'}
            action={!ready && canConnect ? <Connect card="email" label={t('chatVerify.settings.email.connect')} /> : null}
        >
            <p>{ready ? t('chatVerify.settings.email.ready', { from }) : t('chatVerify.settings.email.none')}</p>
            {!ready && !canConnect ? <p>{t('chatVerify.settings.askAdmin')}</p> : null}
        </Way>
    );
}

const WHATSAPP_TONE = { ready: 'success', pending: 'info', rejected: 'destructive', paused: 'destructive', missing: 'warning', none: 'warning' } as const;

function WhatsAppWay({ check }: { check: CheckSetup }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canConnect = useCan('manageWorkspace');
    const create = useCreateCheckTemplate(workspace.id);
    const { state, account, number, reason, cost } = check.whatsapp;
    // Con el correo listo, el WhatsApp es un camino más, no algo por arreglar.
    const optional = check.email.ready && (state === 'none' || state === 'missing');
    const local = cost && cost.local !== null && cost.currency !== 'USD';
    // Un código cuesta menos de un centavo de dólar: con dos decimales se vería como cero.
    const amount = cost ? (local ? formatMoney(cost.local, cost.currency, workspace.locale) : tightCurrency(numberFormat(workspace.locale, { style: 'currency', currency: 'USD', maximumFractionDigits: 4 }).format(cost.usd))) : null;
    const again = state === 'rejected' || state === 'paused';
    return (
        <Way
            mark={<BrandMark brand="whatsapp" size="sm" />}
            name={t('chatVerify.settings.whatsapp.name')}
            badge={t(`chatVerify.settings.badge.${optional ? 'optional' : state}`)}
            tone={optional ? 'outline' : WHATSAPP_TONE[state]}
            action={
                state === 'none' ? (
                    canConnect ? (
                        <Connect card="whatsapp" label={t('chatVerify.settings.whatsapp.connect')} />
                    ) : null
                ) : state === 'missing' || again ? (
                    <Button
                        variant="outline"
                        size="sm"
                        loading={create.isPending}
                        onClick={() => create.mutate(account, { onSuccess: () => toast.success(t('chatVerify.settings.whatsapp.sent')) })}
                    >
                        {t(`chatVerify.settings.whatsapp.${again ? 'again' : 'create'}`)}
                    </Button>
                ) : null
            }
        >
            <p>{t(`chatVerify.settings.whatsapp.${state}`, { number, reason })}</p>
            {cost && amount ? <p>{t('chatVerify.settings.whatsapp.cost', { amount, country: countryName(cost.country, workspace.locale) })}</p> : null}
            {state === 'none' && !canConnect ? <p>{t('chatVerify.settings.askAdmin')}</p> : null}
            {create.isError ? (
                <p role="alert" className="igr:text-destructive">
                    {errorMessage(create.error, t)}
                </p>
            ) : null}
        </Way>
    );
}
