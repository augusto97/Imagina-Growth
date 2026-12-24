import { ArrowRight, CalendarCheck, CheckCircle2, MessagesSquare, Megaphone, Send, ShoppingBag, SlidersHorizontal, Users, type LucideIcon } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { IconTile, type IconTone } from '@/components/ui/icon-tile';
import { resultsAudience } from '@/features/analytics/results';
import { useWorkspace } from '@/hooks/useWorkspace';
import { websCan } from '@/lib/webs';
import type { InsightCategory } from './api';
import { SeverityBadge } from './severity';
import { watchedCategories } from './watch';

/*
 * Recomendaciones sin nada abierto (0.61.0): en lugar del dibujo genérico y una fila de ceros, qué revisamos cada noche
 * en este negocio (por tema, con un ejemplo de cada uno) y cómo se ve una recomendación cuando aparece, marcada
 * «Ejemplo», con el enlace a los ajustes para elegir qué revisar.
 */

const CATEGORY_ICON: Record<InsightCategory, [LucideIcon, IconTone]> = {
    conversations: [MessagesSquare, 'indigo'],
    sales: [ShoppingBag, 'emerald'],
    customers: [Users, 'violet'],
    messaging: [Send, 'sky'],
    measurement: [Megaphone, 'orange'],
    services: [CalendarCheck, 'teal'],
};

export function InsightsEmpty({ base }: { base: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const audience = resultsAudience(workspace);
    const categories = watchedCategories(audience, websCan(workspace, 'orders'));
    const kind = audience.store ? 'store' : 'services';
    return (
        <Card className="igr:overflow-hidden">
            <div className="igr:grid igr:lg:grid-cols-[minmax(0,1.25fr)_minmax(0,1fr)]">
                <div className="igr:p-5 igr:sm:p-7">
                    <div className="igr:flex igr:items-center igr:gap-2.5">
                        <span className="igr:inline-flex igr:size-8 igr:items-center igr:justify-center igr:rounded-full igr:bg-success-soft igr:text-success">
                            <CheckCircle2 className="igr:size-4.5" aria-hidden />
                        </span>
                        <h2 className="igr:text-section igr:font-semibold">{t('insights.empty.open')}</h2>
                    </div>
                    <p className="igr:mt-2 igr:max-w-xl igr:text-body igr:text-muted-foreground">{t('insights.emptyHelp')}</p>
                    <p className="igr:mt-6 igr:text-caption igr:font-medium igr:text-muted-foreground">{t('insights.watch.title')}</p>
                    <ul className="igr:mt-3 igr:grid igr:gap-3 igr:sm:grid-cols-2">
                        {categories.map((c) => {
                            const [icon, tone] = CATEGORY_ICON[c];
                            return (
                                <li key={c} className="igr:flex igr:gap-3">
                                    <IconTile icon={icon} tone={tone} size="sm" />
                                    <div className="igr:min-w-0">
                                        <p className="igr:text-support igr:font-medium">{t(`insights.category.${c}`)}</p>
                                        <p className="igr:text-caption igr:text-muted-foreground">{t(`insights.watch.${c}`)}</p>
                                    </div>
                                </li>
                            );
                        })}
                    </ul>
                    <Button asChild variant="outline" size="sm" className="igr:mt-6">
                        <Link to={`${base}/hallazgos/ajustes`}>
                            <SlidersHorizontal aria-hidden />
                            {t('insights.watch.settings')}
                        </Link>
                    </Button>
                </div>
                <div className="igr:border-t igr:bg-muted/40 igr:p-5 igr:sm:p-7 igr:lg:border-t-0 igr:lg:border-l">
                    <p className="igr:text-caption igr:font-medium igr:text-muted-foreground">{t('insights.watch.exampleTitle')}</p>
                    <div className="igr:relative igr:mt-3 igr:rounded-xl igr:border igr:bg-card igr:p-4 igr:shadow-sm" aria-label={t('insights.watch.exampleLabel')} role="group">
                        <span className="igr:absolute igr:top-3 igr:right-3 igr:rounded-full igr:bg-muted igr:px-2 igr:py-0.5 igr:text-caption igr:font-medium igr:text-muted-foreground">
                            {t('insights.watch.example')}
                        </span>
                        <div className="igr:flex igr:items-center igr:gap-2 igr:text-caption igr:text-muted-foreground">
                            <SeverityBadge severity="opportunity" />
                            <span>{t(`insights.category.${kind === 'store' ? 'customers' : 'services'}`)}</span>
                        </div>
                        <p className="igr:mt-2 igr:text-body igr:leading-6 igr:font-semibold">{t(`insights.watch.sample.${kind}.title`)}</p>
                        <p className="igr:mt-1 igr:text-support igr:text-muted-foreground">
                            <span className="igr:font-medium igr:text-foreground/80">{t('insights.why')}</span> {t(`insights.watch.sample.${kind}.why`)}
                        </p>
                        <div className="igr:mt-3 igr:flex igr:items-end igr:justify-between igr:gap-3 igr:border-t igr:pt-3">
                            <span className="igr:inline-flex igr:items-center igr:gap-1 igr:rounded-md igr:bg-primary igr:px-2.5 igr:py-1.5 igr:text-caption igr:font-medium igr:text-primary-foreground" aria-hidden>
                                {t(`insights.watch.sample.${kind}.action`)}
                                <ArrowRight className="igr:size-3.5" />
                            </span>
                            <span className="igr:text-right">
                                <span className="igr:block igr:text-caption igr:text-muted-foreground">{t('insights.impactShort')}</span>
                                <span className="igr:text-section igr:font-semibold igr:tabular-nums">{t(`insights.watch.sample.${kind}.impact`)}</span>
                            </span>
                        </div>
                    </div>
                    <ol className="igr:mt-5 igr:space-y-2 igr:text-support igr:text-muted-foreground">
                        {(['step1', 'step2', 'step3'] as const).map((s, i) => (
                            <li key={s} className="igr:flex igr:gap-2.5">
                                <span className="igr:inline-flex igr:size-5 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-full igr:bg-primary/10 igr:text-caption igr:font-semibold igr:text-brand-soft-foreground">
                                    {i + 1}
                                </span>
                                {t(`insights.how.${s}`)}
                            </li>
                        ))}
                    </ol>
                </div>
            </div>
        </Card>
    );
}
