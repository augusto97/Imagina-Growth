import { useTranslation } from 'react-i18next';
import type { SiteDetail, SiteShowResponse } from '@/api/types';
import { Badge } from '@/components/ui/badge';
import { Card, CARD_ROW, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { FigureItem, FigureStrip } from '@/components/ui/figures';
import { formatDate, formatNumber, formatRelative } from '@/lib/format';
import { SiteAddressList } from './SiteAddresses';
import { eventLabel } from './SiteHealth';

/**
 * El resumen de un sitio (0.84.0): cómo va el envío, lo que llegó hoy por tipo y, solo si los hay, los datos que no se pudieron
 * leer. Las versiones y las claves van en «Ajustes técnicos».
 */
export function SiteOverview({
    workspaceId,
    site,
    events,
    rejections,
    canManage,
    locale,
    timezone,
}: {
    workspaceId: string;
    site: SiteDetail;
    events: SiteShowResponse['events_24h'];
    rejections: SiteShowResponse['rejections'];
    canManage: boolean;
    locale: string;
    timezone: string;
}) {
    const { t } = useTranslation();
    const { heartbeat_at: heartbeat, outbox_pending: pending = 0, outbox_dead: dead = 0 } = site.health;
    // Solo lo que ya se sabe: un sitio que no ha enviado nada no muestra una fila de rayas.
    const known = [
        site.last_event_at ? { label: t('sites.fields.lastEvent'), value: formatRelative(site.last_event_at, locale) } : null,
        heartbeat !== undefined
            ? {
                  label: t('sites.fields.outbox'),
                  value: formatNumber(pending, locale),
                  hint: dead > 0 ? t('sites.detail.dead', { count: dead, n: formatNumber(dead, locale) }) : undefined,
                  tone: dead > 0 ? ('warning' as const) : undefined,
              }
            : null,
        site.plugin_version ? { label: t('sites.detail.plugin'), value: site.plugin_version } : null,
        site.connected_at ? { label: t('sites.detail.since'), value: formatDate(site.connected_at, locale, timezone) } : null,
    ].filter((figure) => figure !== null);
    return (
        <>
            {known.length > 1 ? (
                <Card className="igr:overflow-hidden">
                    <FigureStrip bleed label={t('sites.detail.figures')} className="igr:border-t-0">
                        {known.map((figure) => (
                            <FigureItem key={figure.label} {...figure} />
                        ))}
                    </FigureStrip>
                </Card>
            ) : null}

            <Card className="igr:overflow-hidden">
                <CardHeading className="igr:grid-cols-1" title={t('sites.events.title')} description={events.length === 0 ? t('sites.events.empty') : undefined} />
                {events.length > 0 ? (
                    <ul className={CARD_ROWS} aria-label={t('sites.events.title')}>
                        {events.map((e) => (
                            <li key={e.event} className={`${CARD_ROW} igr:py-2.5 igr:text-support`}>
                                <span className="igr:min-w-0 igr:flex-1 igr:break-words">{eventLabel(t, e.event)}</span>
                                <span className="igr:font-medium igr:tabular-nums">{formatNumber(e.c, locale)}</span>
                            </li>
                        ))}
                    </ul>
                ) : null}
            </Card>

            {rejections.length > 0 ? (
                <Card className="igr:overflow-hidden">
                    <CardHeading className="igr:grid-cols-1" title={t('sites.rejections.title')} description={t('sites.rejections.description')} />
                    <ul className={CARD_ROWS} aria-label={t('sites.rejections.title')}>
                        {rejections.map((r, i) => (
                            <li key={`${r.event_id ?? ''}-${i}`} className="igr:px-4 igr:py-3 igr:text-support igr:sm:px-5">
                                <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-1">
                                    <span className="igr:min-w-0 igr:font-medium">{r.event ? eventLabel(t, r.event) : t('sites.rejections.unnamed')}</span>
                                    <Badge variant="destructive">{t(`sites.rejections.reasons.${r.reason}`, { defaultValue: r.reason })}</Badge>
                                    <span className="igr:ml-auto igr:text-caption igr:text-muted-foreground">{formatRelative(r.created_at, locale)}</span>
                                </div>
                                {r.detail ? <p className="igr:mt-1 igr:font-mono igr:text-caption igr:break-words igr:text-muted-foreground">{r.detail}</p> : null}
                            </li>
                        ))}
                    </ul>
                </Card>
            ) : null}

            <SiteAddressList workspaceId={workspaceId} site={site} canManage={canManage} locale={locale} />
        </>
    );
}
