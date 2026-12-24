import type { TFunction } from 'i18next';
import { Mail, MessageCircle, type LucideIcon } from 'lucide-react';
import { type ReactNode, useId } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ChoiceCard } from '@/components/ui/choice-card';
import { Field } from '@/components/ui/field';
import { Textarea } from '@/components/ui/input';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { blockedByError } from '@/lib/staleQuery';
import { MAX_TEXT, type Sending } from './sending';
import { TemplateNote } from './TemplateNote';
import type { Blocked, QuoteDetail, SendRoute, SendWay } from './types';

const ICONS: Partial<Record<SendWay['via'], LucideIcon>> = { email: Mail };

/** Por dónde sale: se ve antes de mandarla, con el texto que le va a llegar. */
export function WayPicker({ sending, quote }: { sending: Sending; quote: QuoteDetail }) {
    const { t } = useTranslation();
    const name = useId();
    const { route, ways, way, text, long, changed, error } = sending;
    if (blockedByError(route)) return <ErrorState error={route.error} onRetry={() => void route.refetch()} />;
    if (route.data === undefined) {
        return (
            <div role="status" aria-label={t('common.loading')} className="igr:space-y-3">
                <Skeleton className="igr:h-16 igr:w-full" />
                <Skeleton className="igr:h-24 igr:w-full" />
            </div>
        );
    }
    return (
        <div className="igr:space-y-4">
            {changed ? (
                <Callout tone="warning" title={t('salesQuotes.send.changed')}>
                    {t(way === null ? 'salesQuotes.send.changedNone' : 'salesQuotes.send.changedHelp')}
                </Callout>
            ) : null}
            {ways.length === 0 ? (
                <Missing route={route.data} quote={quote} title={t('salesQuotes.send.noWay')} />
            ) : (
                <>
                    <fieldset className="igr:space-y-2">
                        <legend className="igr:mb-2 igr:text-support igr:font-medium">{t('salesQuotes.send.where')}</legend>
                        {ways.map((w) => (
                            <ChoiceCard
                                key={w.key}
                                name={name}
                                value={w.key}
                                size="sm"
                                icon={ICONS[w.via] ?? MessageCircle}
                                checked={way?.key === w.key}
                                onChange={sending.choose}
                                title={wayTitle(w, t)}
                                description={[w.to, ways.length > 1 && w.account !== null ? t('salesQuotes.send.from', { account: w.account }) : null, w.via === 'template' ? t('salesQuotes.send.templateCost') : null].filter(Boolean).join(' · ') || undefined}
                            />
                        ))}
                    </fieldset>
                    {way === null ? null : way.editable ? (
                        <Field
                            label={t('salesQuotes.send.message')}
                            hint={t(way.button ? 'salesQuotes.send.withButton' : 'salesQuotes.send.withLink')}
                            error={long ? t('salesQuotes.send.long', { max: MAX_TEXT, count: text.length }) : undefined}
                        >
                            {(field) => <Textarea {...field} rows={3} autoCapitalize="sentences" value={text} onChange={(e) => sending.write(e.target.value)} className="igr:field-sizing-content igr:max-h-60 igr:min-h-20" />}
                        </Field>
                    ) : way.text !== null ? (
                        <div>
                            <p className="igr:mb-1.5 igr:text-support igr:font-medium">{t('salesQuotes.send.message')}</p>
                            <p className="igr:rounded-xl igr:bg-muted/60 igr:px-3 igr:py-2.5 igr:text-support igr:whitespace-pre-line">{way.text}</p>
                            <p className="igr:mt-1.5 igr:text-caption igr:text-muted-foreground">{t('salesQuotes.send.templateFixed')}</p>
                        </div>
                    ) : null}
                    {/* Lo que falta para que le llegue por WhatsApp, aunque hoy salga por otro lado. */}
                    {route.data.template !== null && ways.every((w) => w.via === 'email') ? (
                        <Callout tone="neutral" title={t('salesQuotes.send.alsoWhatsapp')}>
                            <TemplateNote template={route.data.template} />
                        </Callout>
                    ) : null}
                </>
            )}
            {error !== null ? (
                <p role="alert" className="igr:text-support igr:text-destructive">
                    {errorMessage(error, t)}
                </p>
            ) : null}
        </div>
    );
}

export function wayTitle(way: SendWay, t: TFunction): string {
    if (way.via === 'email') return t('salesQuotes.send.way.email');
    if (way.via === 'template') return t('salesQuotes.send.way.template');
    return t('salesQuotes.send.way.chat', { channel: t(`salesQuotes.send.channel.${way.channel}`) });
}

/** Por qué no se le puede mandar y dónde se arregla. Copiar el enlace siempre se puede. */
function Missing({ route, quote, title }: { route: SendRoute; quote: QuoteDetail; title: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const base = `/w/${workspace.id}`;
    const fix: Partial<Record<Blocked, ReactNode>> = {
        whatsapp: <Go to={`${base}/conexiones?tarjeta=whatsapp`}>{t('salesQuotes.send.fix.whatsapp')}</Go>,
        email_account: <Go to={`${base}/conexiones?tarjeta=email`}>{t('salesQuotes.send.fix.email')}</Go>,
        channel: <Go to={`${base}/conexiones`}>{t('salesQuotes.send.fix.channel')}</Go>,
        address: quote.contact?.can_open ? <Go to={`${base}/contactos/${quote.contact.id}`}>{t('salesQuotes.send.fix.address')}</Go> : null,
    };
    return (
        <Callout tone="warning" title={title}>
            <ul className="igr:mt-1 igr:space-y-3">
                {route.missing.map(({ what }) => (
                    <li key={what} className="igr:space-y-1.5">
                        {what === 'template' && route.template !== null ? (
                            <TemplateNote template={route.template} />
                        ) : (
                            <>
                                <p>{t(`salesQuotes.send.missing.${what}`)}</p>
                                {fix[what] ?? null}
                            </>
                        )}
                    </li>
                ))}
                <li>{t('salesQuotes.send.orCopy')}</li>
            </ul>
        </Callout>
    );
}

function Go({ to, children }: { to: string; children: ReactNode }) {
    return (
        <Button size="sm" variant="outline" asChild>
            <Link to={to}>{children}</Link>
        </Button>
    );
}
