import { ArrowRight, FileText, MessageCircle, MousePointerClick, Phone } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { formatNumber } from '@/lib/format';

const COUNTED: { key: 'forms' | 'whatsapp' | 'calls' | 'pages'; icon: LucideIcon }[] = [
    { key: 'forms', icon: FileText },
    { key: 'whatsapp', icon: MessageCircle },
    { key: 'calls', icon: Phone },
    { key: 'pages', icon: MousePointerClick },
];

/** Las filas del ejemplo: qué tocaron, en qué página y cuántas veces (marcadas «Ejemplo», nunca datos reales). */
const SAMPLE: { key: 'contact' | 'whatsapp' | 'call'; page: string; count: number }[] = [
    { key: 'contact', page: '/contacto', count: 14 },
    { key: 'whatsapp', page: '/servicios', count: 9 },
    { key: 'call', page: '/', count: 4 },
];

/**
 * Contactos y formularios sin actividad de la web (0.61.0): qué se cuenta, de dónde sale y cómo se verá, marcado
 * «Ejemplo», en lugar del dibujo genérico. Quien ve los sitios va directo a revisar el seguimiento.
 */
export function WebActivityEmpty() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canViewSites = useCan('viewSites');

    return (
        <Card className="igr:overflow-hidden">
            <div className="igr:grid igr:lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]">
                <div className="igr:p-5 igr:sm:p-6">
                    <h2 className="igr:text-section igr:font-semibold">{t('analytics.services.empty')}</h2>
                    <p className="igr:mt-1 igr:text-support igr:text-muted-foreground">{t('analytics.services.emptyHelp')}</p>
                    <ul className="igr:mt-4 igr:grid igr:gap-2 igr:sm:grid-cols-2">
                        {COUNTED.map(({ key, icon: Icon }) => (
                            <li key={key} className="igr:flex igr:items-start igr:gap-2 igr:text-[13px]">
                                <Icon aria-hidden className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-muted-foreground" />
                                <span>{t(`analytics.services.counted.${key}`)}</span>
                            </li>
                        ))}
                    </ul>
                    {canViewSites ? (
                        <Button asChild variant="outline" size="sm" className="igr:mt-5">
                            <Link to={`/w/${workspace.id}/sitios`}>
                                {t('analytics.services.checkTracking')}
                                <ArrowRight aria-hidden />
                            </Link>
                        </Button>
                    ) : null}
                </div>
                <div className="igr:border-t igr:bg-muted/40 igr:p-5 igr:sm:p-6 igr:lg:border-t-0 igr:lg:border-l" role="group" aria-label={t('analytics.services.exampleLabel')}>
                    <div className="igr:mb-3 igr:flex igr:items-center igr:justify-between igr:gap-2">
                        <p className="igr:text-caption igr:font-semibold igr:tracking-wide igr:text-muted-foreground igr:uppercase">{t('analytics.services.exampleTitle')}</p>
                        <span className="igr:rounded-full igr:bg-card igr:px-2 igr:py-0.5 igr:text-[11px] igr:font-medium igr:text-muted-foreground igr:ring-1 igr:ring-border">{t('analytics.services.example')}</span>
                    </div>
                    <ul className="igr:divide-y igr:rounded-lg igr:border igr:bg-card">
                        {SAMPLE.map((s) => (
                            <li key={s.key} className="igr:flex igr:items-center igr:gap-3 igr:px-3 igr:py-2.5">
                                <div className="igr:min-w-0 igr:flex-1">
                                    <p className="igr:truncate igr:text-[13px] igr:font-medium">{t(`analytics.services.sample.${s.key}`)}</p>
                                    <p className="igr:truncate igr:font-mono igr:text-xs igr:text-muted-foreground">{s.page}</p>
                                </div>
                                <span className="igr:shrink-0 igr:text-[13px] igr:font-semibold igr:tabular-nums">{formatNumber(s.count, workspace.locale)}</span>
                            </li>
                        ))}
                    </ul>
                </div>
            </div>
        </Card>
    );
}
