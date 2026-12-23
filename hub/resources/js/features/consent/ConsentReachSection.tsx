import { ArrowRight, Lightbulb, Mail, MessageCircle, MessageSquareText } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { ErrorState } from '@/components/ui/misc';
import { Progress } from '@/components/ui/progress';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatDate, formatNumber } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { type ConsentReach, type ConsentReachChannel, REACH_TIP_PATHS, useConsentReach, visibleReachChannels, weekBars } from './api';

const ICONS = { whatsapp: MessageCircle, email: Mail, sms: MessageSquareText } as const;

/**
 * «Cuántos te dejan escribirles» (0.34.0, revisión de módulos M11), arriba de la pestaña Consentimiento: por canal, las
 * personas que dieron permiso para promociones (número y % de los contactos), cuántas tienen el dato y nunca se les
 * pidió, cómo cambia (altas y bajas de 30 días y ocho semanas), de dónde llegan y qué hacer para subirlo. Solo cifras.
 */
export function ConsentReachSection() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const reach = useConsentReach(workspace.id);

    return (
        <section aria-labelledby="consent-reach" className="igr:space-y-4">
            <div>
                <h2 id="consent-reach" className="igr:text-section igr:font-semibold igr:tracking-tight">
                    {t('consent.reach.title')}
                </h2>
                <p className="igr:text-support igr:text-muted-foreground">{t('consent.reach.description')}</p>
            </div>
            <StaleLine query={reach} />
            {blockedByError(reach) ? (
                <ErrorState error={reach.error} onRetry={() => void reach.refetch()} />
            ) : reach.isPending ? (
                <div className="igr:grid igr:gap-4 igr:md:grid-cols-2" aria-busy="true">
                    <Skeleton className="igr:h-48" />
                    <Skeleton className="igr:h-48" />
                </div>
            ) : (
                <ReachBody data={reach.data} />
            )}
        </section>
    );
}

function ReachBody({ data }: { data: ConsentReach }) {
    const { t } = useTranslation();
    const channels = visibleReachChannels(data.channels);

    return (
        <div className="igr:space-y-4">
            <div className={channels.length > 2 ? 'igr:grid igr:gap-4 igr:md:grid-cols-3' : 'igr:grid igr:gap-4 igr:md:grid-cols-2'}>
                {channels.map((c) => (
                    // Lo que ya dice «Cómo subirlo» no se repite en la tarjeta (0.84.0, guía v5: cada dato una vez).
                    <ChannelCard key={c.channel} channel={c} total={data.total} asked={c.channel === 'whatsapp' && data.tips.some((tip) => tip.key === 'ask_in_chat')} />
                ))}
            </div>
            {data.tips.length > 0 ? <TipsCard tips={data.tips} /> : null}
            {data.total === 0 ? <p className="igr:text-support igr:text-muted-foreground">{t('consent.reach.noContacts')}</p> : null}
        </div>
    );
}

function ChannelCard({ channel: c, total, asked }: { channel: ConsentReachChannel; total: number; asked: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const locale = workspace.locale;
    const Icon = ICONS[c.channel];
    const name = t(`contacts.consentChannels.${c.channel}`);
    const pct = new Intl.NumberFormat(locale, { maximumFractionDigits: 1 }).format(c.pct);
    const bars = weekBars(c.weeks);
    const moved = c.weeks.some((w) => w.granted > 0 || w.revoked > 0);
    const left = c.weeks.some((w) => w.revoked > 0);
    const added = t('consent.reach.change.added', { count: c.granted_30d, n: formatNumber(c.granted_30d, locale) });
    const removed = t('consent.reach.change.removed', { count: c.revoked_30d, n: formatNumber(c.revoked_30d, locale) });
    const source = (key: string) => t(`consent.reach.sources.${key}`, { defaultValue: t('consent.reach.sources.other') });

    return (
        <Card data-testid={`reach-${c.channel}`} className="igr:flex igr:flex-col">
            <CardHeader className="igr:pb-2">
                <CardTitle className="igr:flex igr:items-center igr:gap-2 igr:text-body">
                    <Icon className="igr:size-4 igr:text-muted-foreground" aria-hidden />
                    {name}
                    {!c.connected ? <span className="igr:text-caption igr:font-normal igr:text-muted-foreground">· {t('consent.reach.notConnected')}</span> : null}
                </CardTitle>
                <CardDescription>
                    <span className="igr:text-figure igr:font-semibold igr:tabular-nums igr:text-foreground">{formatNumber(c.granted, locale)}</span>{' '}
                    {t('consent.reach.ofTotal', { pct, total: formatNumber(total, locale), count: total })}
                </CardDescription>
                <Progress value={c.pct / 100} tone="success" className="igr:mt-2" label={name} />
            </CardHeader>
            <CardContent className="igr:flex-1 igr:space-y-3 igr:text-support">
                <p data-testid="reach-change">
                    {c.granted_30d === 0 && c.revoked_30d === 0
                        ? t('consent.reach.change.none')
                        : c.revoked_30d === 0
                          ? t('consent.reach.change.onlyAdded', { added })
                          : c.granted_30d === 0
                            ? t('consent.reach.change.onlyRemoved', { removed })
                            : t('consent.reach.change.line', { added, removed })}
                </p>
                {moved ? (
                    <div className="igr:flex igr:h-10 igr:items-end igr:gap-1" role="img" aria-label={t('consent.reach.weeksLabel')}>
                        {bars.map((b, i) => (
                            <div
                                key={b.from}
                                className="igr:flex igr:h-full igr:flex-1 igr:items-end igr:gap-px"
                                title={t('consent.reach.weekTitle', {
                                    date: formatDate(b.from, locale),
                                    added: c.weeks[i]?.granted ?? 0,
                                    removed: c.weeks[i]?.revoked ?? 0,
                                })}
                            >
                                {/* Una semana sin bajas no pinta una raya roja (0.61.0): solo lo que pasó tiene barra. */}
                                <span className="igr:flex-1 igr:rounded-t-sm igr:bg-success-icon" style={{ height: `${b.granted > 0 ? Math.max(b.granted, 6) : 0}%` }} />
                                {left ? <span className="igr:flex-1 igr:rounded-t-sm igr:bg-destructive-icon" style={{ height: `${b.revoked > 0 ? Math.max(b.revoked, 6) : 0}%` }} /> : null}
                            </div>
                        ))}
                    </div>
                ) : null}
                {moved ? (
                    <p aria-hidden className="igr:-mt-1 igr:flex igr:gap-3 igr:text-caption igr:text-muted-foreground">
                        <span className="igr:inline-flex igr:items-center igr:gap-1.5">
                            <span className="igr:size-2 igr:rounded-sm igr:bg-success-icon" />
                            {t('consent.reach.legendAdded')}
                        </span>
                        {left ? (
                            <span className="igr:inline-flex igr:items-center igr:gap-1.5">
                                <span className="igr:size-2 igr:rounded-sm igr:bg-destructive-icon" />
                                {t('consent.reach.legendRemoved')}
                            </span>
                        ) : null}
                        <span className="igr:ml-auto">{t('consent.reach.legendWeeks')}</span>
                    </p>
                ) : null}
                {c.missing > 0 && !asked ? (
                    <p className="igr:text-muted-foreground">
                        {t(c.channel === 'email' ? 'consent.reach.missingEmail' : 'consent.reach.missingPhone', {
                            count: c.missing,
                            n: formatNumber(c.missing, locale),
                        })}
                    </p>
                ) : null}
                {c.pending > 0 ? (
                    <p className="igr:text-muted-foreground">{t('consent.reach.pending', { count: c.pending, n: formatNumber(c.pending, locale) })}</p>
                ) : null}
                {c.sources.length === 1 ? (
                    <p className="igr:text-muted-foreground">{t('consent.reach.sourcesOne', { source: source(c.sources[0]?.source ?? 'other') })}</p>
                ) : c.sources.length > 1 ? (
                    <div>
                        <p className="igr:text-caption igr:font-medium igr:text-muted-foreground">{t('consent.reach.sourcesTitle')}</p>
                        <ul className="igr:mt-1 igr:space-y-0.5">
                            {c.sources.map((s) => (
                                <li key={s.source} className="igr:flex igr:justify-between igr:gap-2">
                                    <span>{source(s.source)}</span>
                                    <span className="igr:tabular-nums igr:text-muted-foreground">{formatNumber(s.n, locale)}</span>
                                </li>
                            ))}
                        </ul>
                    </div>
                ) : null}
            </CardContent>
        </Card>
    );
}

function TipsCard({ tips }: { tips: ConsentReach['tips'] }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();

    return (
        <Card>
            <CardHeader className="igr:pb-2">
                <CardTitle className="igr:flex igr:items-center igr:gap-2 igr:text-body">
                    <Lightbulb className="igr:size-4 igr:text-warning-icon" aria-hidden />
                    {t('consent.reach.tipsTitle')}
                </CardTitle>
            </CardHeader>
            <CardContent>
                <ul className="igr:divide-y igr:divide-border">
                    {tips.map((tip) => (
                        <li key={tip.key} data-testid={`tip-${tip.key}`} className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2 igr:py-2.5 igr:first:pt-0">
                            <p className="igr:max-w-prose igr:text-support">
                                {t(`consent.reach.tips.${tip.key}.text`, { count: tip.n ?? 0, n: formatNumber(tip.n ?? 0, workspace.locale) })}
                            </p>
                            <Button asChild size="sm" variant="outline">
                                <Link to={`/w/${workspace.id}/${REACH_TIP_PATHS[tip.key]}`}>
                                    {t(`consent.reach.tips.${tip.key}.action`)}
                                    <ArrowRight className="igr:size-3.5" aria-hidden />
                                </Link>
                            </Button>
                        </li>
                    ))}
                </ul>
            </CardContent>
        </Card>
    );
}
