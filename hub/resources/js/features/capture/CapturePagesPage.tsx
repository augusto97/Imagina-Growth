import { ArrowUpRight, Eye, Plus, QrCode, Send } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { CopyButton } from '@/components/ui/copy-field';
import { ErrorState } from '@/components/ui/misc';
import { PageHeader } from '@/components/ui/page-header';
import { Skeleton } from '@/components/ui/skeleton';
import { StatCard, StatCardSkeleton, StatGrid } from '@/components/ui/stat-card';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { ScaleToFit } from '@/features/onsite/ScaleToFit';
import { formatNumber, formatPercent } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { useLandingPages } from './api';
import { LandingMiniature, MINIATURE_WIDTH } from './LandingMiniature';
import { conversion, pageLook } from './model';
import { GOAL_ICON, GOAL_TEMPLATE, GOALS, NewPageWizard } from './NewPageWizard';
import { PageStatusBadge } from './shared';
import type { LandingGoal, LandingPage } from './types';

/**
 * Páginas de captura (modulos.md M12 «Páginas de captura y QR»): la lista con lo que trajo cada una en 30 días y el
 * alta. Sirven sin web conectada: para el negocio sin buena web, para las redes o para el QR del local.
 */
export function CapturePagesPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageMarketing');
    const pages = useLandingPages(workspace.id);
    const [creating, setCreating] = useState<{ goal?: LandingGoal } | null>(null);
    const rows = pages.data?.data ?? [];

    return (
        <>
            <PageHeader
                title={t('capture.pages.title')}
                description={t('capture.pages.description')}
                actions={
                    canManage && rows.length > 0 ? (
                        <Button onClick={() => setCreating({})}>
                            <Plus aria-hidden />
                            {t('capture.pages.new')}
                        </Button>
                    ) : null
                }
            />
            <StaleLine query={pages} />
            {blockedByError(pages) ? (
                <ErrorState error={pages.error} onRetry={() => void pages.refetch()} />
            ) : pages.isPending ? (
                <>
                    <StatGrid className="igr:mb-6">
                        {[0, 1, 2, 3].map((i) => (
                            <StatCardSkeleton key={i} />
                        ))}
                    </StatGrid>
                    <div className="igr:grid igr:gap-4 igr:md:grid-cols-2 igr:xl:grid-cols-3">
                        {[0, 1, 2].map((i) => (
                            <Skeleton key={i} className="igr:h-52 igr:rounded-xl" />
                        ))}
                    </div>
                </>
            ) : rows.length === 0 ? (
                <GoalGallery canManage={canManage} onPick={(goal) => setCreating({ goal })} />
            ) : (
                <>
                    <Totals pages={rows} />
                    <div className="igr:grid igr:gap-4 igr:md:grid-cols-2 igr:xl:grid-cols-3">
                        {rows.map((page) => (
                            <PageCard key={page.id} page={page} />
                        ))}
                    </div>
                </>
            )}
            {creating ? <NewPageWizard initialGoal={creating.goal} onClose={() => setCreating(null)} /> : null}
        </>
    );
}

function Totals({ pages }: { pages: LandingPage[] }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const sum = pages.reduce(
        (acc, p) => ({ views: acc.views + (p.stats?.views ?? 0), submissions: acc.submissions + (p.stats?.submissions ?? 0), qr: acc.qr + (p.stats?.qr_views ?? 0) }),
        {
            views: 0,
            submissions: 0,
            qr: 0,
        },
    );
    const rate = conversion(sum.submissions, sum.views);
    const published = pages.filter((p) => p.status === 'published').length;
    if (sum.views === 0 && sum.submissions === 0) {
        // Sin visitas todavía: una sola explicación en lugar de cuatro ceros (0.61.0).
        return (
            <p className="igr:mb-6 igr:flex igr:items-start igr:gap-3 igr:rounded-xl igr:bg-muted/60 igr:px-4 igr:py-3 igr:text-support igr:text-muted-foreground">
                <Eye className="igr:mt-0.5 igr:size-4 igr:shrink-0" aria-hidden />
                {published > 0 ? t('capture.pages.totals.noViews') : t('capture.pages.totals.noneLive')}
            </p>
        );
    }
    return (
        <StatGrid className="igr:mb-6">
            <StatCard label={t('capture.pages.totals.views')} value={formatNumber(sum.views, workspace.locale)} hint={t('capture.pages.totals.window')} icon={Eye} />
            <StatCard
                label={t('capture.pages.totals.submissions')}
                value={formatNumber(sum.submissions, workspace.locale)}
                hint={t('capture.pages.totals.window')}
                icon={Send}
            />
            <StatCard
                label={t('capture.pages.totals.conversion')}
                value={rate === null ? '—' : formatPercent(rate, workspace.locale, 1)}
                help={t('capture.pages.totals.conversionHelp')}
                hint={t('capture.pages.totals.window')}
                icon={ArrowUpRight}
            />
            <StatCard
                label={t('capture.pages.totals.qr')}
                value={formatNumber(sum.qr, workspace.locale)}
                help={t('capture.pages.totals.qrHelp')}
                hint={t('capture.pages.totals.published', { count: published })}
                icon={QrCode}
            />
        </StatGrid>
    );
}

function PageCard({ page }: { page: LandingPage }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const to = `/w/${workspace.id}/paginas-de-captura/${page.id}`;
    const s = page.stats;
    const rate = s ? conversion(s.submissions, s.views) : null;
    const fmt = (n: number | undefined) => formatNumber(n ?? 0, workspace.locale);
    return (
        <Card className="igr:group igr:flex igr:min-w-0 igr:flex-col igr:overflow-hidden igr:transition-[box-shadow,border-color] igr:hover:border-primary/25 igr:hover:shadow-md">
            <Link to={to} tabIndex={-1} aria-hidden className="igr:block igr:border-b igr:bg-muted/50 igr:px-4 igr:pt-4">
                <span className="igr:block igr:overflow-hidden igr:rounded-t-lg igr:border igr:border-b-0 igr:shadow-xs igr:transition-transform igr:duration-200 igr:group-hover:-translate-y-0.5">
                    <ScaleToFit virtualWidth={MINIATURE_WIDTH} height={150} label={t('capture.pages.card.thumb', { name: page.name })}>
                        <LandingMiniature look={pageLook(page, workspace.brand_kit?.color)} business={workspace.name} />
                    </ScaleToFit>
                </span>
            </Link>
            <div className="igr:flex igr:items-start igr:gap-3 igr:p-5 igr:pb-3">
                <div className="igr:min-w-0 igr:flex-1">
                    <Link to={to} className="igr:block igr:truncate igr:text-heading igr:font-semibold igr:hover:underline igr:focus-visible:underline">
                        {page.name}
                    </Link>
                    <p className="igr:mt-0.5 igr:truncate igr:text-caption igr:text-muted-foreground" title={page.url}>
                        {page.url.replace(/^https?:\/\//, '')}
                    </p>
                </div>
                <PageStatusBadge status={page.status} />
            </div>
            <dl className="igr:grid igr:grid-cols-3 igr:gap-2 igr:px-5 igr:pb-4">
                <Metric label={t('capture.pages.card.views')} value={fmt(s?.views)} />
                <Metric label={t('capture.pages.card.submissions')} value={fmt(s?.submissions)} />
                <Metric label={t('capture.pages.card.conversion')} value={rate === null ? '—' : formatPercent(rate, workspace.locale, 1)} />
            </dl>
            <div className="igr:mt-auto igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:border-t igr:px-5 igr:py-3">
                <Button asChild size="sm" variant={page.status === 'published' ? 'outline' : 'default'}>
                    <Link to={to}>{page.status === 'published' ? t('capture.pages.card.open') : t('capture.pages.card.finish')}</Link>
                </Button>
                {page.status === 'published' ? (
                    <>
                        <Button asChild size="sm" variant="ghost">
                            <Link to={`${to}?compartir=1`}>
                                <QrCode aria-hidden />
                                {t('capture.pages.card.share')}
                            </Link>
                        </Button>
                        <CopyButton value={page.url} size="sm" variant="ghost" label={t('capture.pages.card.copy', { name: page.name })} className="igr:ml-auto" />
                    </>
                ) : (
                    <span className="igr:ml-auto igr:text-caption igr:text-muted-foreground">{t('capture.pages.card.draftHint')}</span>
                )}
            </div>
        </Card>
    );
}

function Metric({ label, value }: { label: string; value: string }) {
    return (
        <div className="igr:min-w-0 igr:rounded-lg igr:bg-muted/50 igr:px-3 igr:py-2">
            <dt className="igr:truncate igr:text-caption igr:text-muted-foreground">{label}</dt>
            <dd className="igr:text-heading igr:font-semibold igr:tabular-nums">{value}</dd>
        </div>
    );
}

/**
 * Sin páginas (0.61.0): un objetivo por tarjeta, cada uno con la miniatura de la página que arma (su diseño, su
 * etiqueta, su título y su botón con el color de la marca). Al elegir uno, el asistente salta a los textos.
 */
function GoalGallery({ canManage, onPick }: { canManage: boolean; onPick: (goal: LandingGoal) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const brand = workspace.brand_kit?.color;
    return (
        <section className="igr:space-y-5" aria-labelledby="capture-goals">
            <div className="igr:min-w-0">
                <h2 id="capture-goals" className="igr:text-section igr:font-semibold">
                    {t('capture.pages.gallery.title')}
                </h2>
                <p className="igr:text-support igr:text-muted-foreground">{t('capture.pages.gallery.description')}</p>
            </div>
            <ul className="igr:grid igr:gap-4 igr:sm:grid-cols-2 igr:xl:grid-cols-3">
                {GOALS.map((goal) => {
                    const Icon = GOAL_ICON[goal];
                    const k = `capture.wizard.goals.${goal}`;
                    const look = pageLook({ title: t(`${k}.title`), look: { template: GOAL_TEMPLATE[goal], color: null, eyebrow: t(`${k}.eyebrow`), button: t(`${k}.button`), image_src: null } }, brand);
                    return (
                        <li key={goal} className="igr:group igr:flex igr:flex-col igr:overflow-hidden igr:rounded-xl igr:border igr:bg-card igr:shadow-xs igr:transition-[box-shadow,border-color] igr:hover:border-primary/25 igr:hover:shadow-md">
                            <div className="igr:border-b igr:bg-muted/50 igr:px-4 igr:pt-4">
                                <div className="igr:overflow-hidden igr:rounded-t-lg igr:border igr:border-b-0 igr:shadow-xs">
                                    <ScaleToFit virtualWidth={MINIATURE_WIDTH} height={170} label={t('capture.pages.gallery.thumb', { name: t(`${k}.name`) })}>
                                        <LandingMiniature look={{ ...look, benefits: t(`${k}.benefits`, { returnObjects: true }) as string[] }} business={workspace.name} />
                                    </ScaleToFit>
                                </div>
                            </div>
                            <div className="igr:flex igr:flex-1 igr:items-start igr:gap-3 igr:p-4">
                                <span className="igr:grid igr:size-9 igr:shrink-0 igr:place-items-center igr:rounded-lg igr:bg-brand-soft igr:text-brand-soft-foreground">
                                    <Icon className="igr:size-4.5" aria-hidden />
                                </span>
                                <span className="igr:min-w-0 igr:flex-1">
                                    <span className="igr:block igr:text-body igr:font-semibold">{t(`${k}.name`)}</span>
                                    <span className="igr:block igr:text-support igr:text-muted-foreground">{t(`${k}.help`)}</span>
                                </span>
                            </div>
                            {canManage ? (
                                <div className="igr:px-4 igr:pb-4">
                                    <Button variant="soft" className="igr:w-full" onClick={() => onPick(goal)} aria-label={t('capture.pages.gallery.useNamed', { name: t(`${k}.name`) })}>
                                        {t('capture.pages.gallery.use')}
                                    </Button>
                                </div>
                            ) : null}
                        </li>
                    );
                })}
                <li className="igr:flex igr:flex-col igr:justify-center igr:gap-4 igr:rounded-xl igr:bg-muted/60 igr:p-5">
                    <p className="igr:text-body igr:font-semibold">{t('capture.pages.empty.title')}</p>
                    <ol className="igr:space-y-3">
                        {[1, 2, 3].map((n) => (
                            <li key={n} className="igr:flex igr:gap-3 igr:text-support">
                                <span className="igr:grid igr:size-6 igr:shrink-0 igr:place-items-center igr:rounded-full igr:bg-card igr:text-caption igr:font-semibold igr:shadow-xs">{n}</span>
                                <span className="igr:text-muted-foreground">{t(`capture.pages.empty.step${n}`)}</span>
                            </li>
                        ))}
                    </ol>
                </li>
            </ul>
        </section>
    );
}

