import { CheckCircle2, Link2, Megaphone, Plus } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { IconTile } from '@/components/ui/icon-tile';
import { exampleKind } from '@/features/analytics/results';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney } from '@/lib/format';
import type { Platform } from './api';
import { PlatformMark, PlatformName } from './bits';

const PLATFORMS: readonly Platform[] = ['meta', 'google', 'tiktok', 'linkedin'];

/** Los envíos del ejemplo: qué pasó en la tienda o el negocio, a qué plataforma fue y con qué nombre llegó. */
const SAMPLE: Record<ReturnType<typeof exampleKind>, { what: string; amount?: number; platform: Platform; event: string }[]> = {
    store: [
        { what: 'purchase', amount: 245000, platform: 'meta', event: 'Purchase' },
        { what: 'lead', platform: 'google', event: 'Lead' },
        { what: 'whatsapp', platform: 'tiktok', event: 'Contact' },
    ],
    services: [
        { what: 'won', amount: 1800000, platform: 'meta', event: 'Purchase' },
        { what: 'lead', platform: 'google', event: 'Lead' },
        { what: 'booking', platform: 'meta', event: 'Schedule' },
    ],
    byChat: [
        { what: 'won', amount: 245000, platform: 'meta', event: 'Purchase' },
        { what: 'lead', platform: 'google', event: 'Lead' },
        { what: 'whatsapp', platform: 'tiktok', event: 'Contact' },
    ],
};

/**
 * Anuncios y conversiones sin plataformas (0.61.0): en lugar del dibujo y «Cómo funciona», qué se le cuenta a cada
 * plataforma, el botón para conectar y cómo se verá la lista de envíos (marcada «Ejemplo»).
 */
export function MeasurementEmpty({ canManage, onManual }: { canManage: boolean; onManual: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const kind = exampleKind(workspace);
    const currency = workspace.currency;

    return (
        <Card className="igr:overflow-hidden">
            <div className="igr:grid igr:lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]">
                <div className="igr:flex igr:flex-col igr:p-5 igr:sm:p-7">
                    <IconTile icon={Megaphone} tone="brand" />
                    <h2 className="igr:mt-4 igr:text-section igr:font-semibold">{t('measurement.empty.title')}</h2>
                    <p className="igr:mt-2 igr:text-body igr:text-muted-foreground">{t(`measurement.empty.lead.${kind}`)}</p>
                    <ul className="igr:mt-5 igr:divide-y igr:rounded-lg igr:border">
                        {PLATFORMS.map((p) => (
                            <li key={p} className="igr:flex igr:items-center igr:gap-3 igr:px-3 igr:py-2.5">
                                <PlatformMark platform={p} />
                                <div className="igr:min-w-0 igr:flex-1">
                                    <p className="igr:text-support igr:font-medium">
                                        <PlatformName platform={p} />
                                    </p>
                                    <p className="igr:text-caption igr:text-muted-foreground">{t(`measurement.empty.sends.${kind}.${p}`)}</p>
                                </div>
                                <span className="igr:shrink-0 igr:text-caption igr:text-muted-foreground">{t('measurement.empty.notConnected')}</span>
                            </li>
                        ))}
                    </ul>
                    {canManage ? (
                        <div className="igr:mt-5 igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                            <Button asChild>
                                <Link to={`/w/${workspace.id}/conexiones`}>
                                    <Link2 aria-hidden />
                                    {t('measurement.empty.connect')}
                                </Link>
                            </Button>
                            <Button variant="outline" onClick={onManual}>
                                <Plus aria-hidden />
                                {t('measurement.empty.manual')}
                            </Button>
                        </div>
                    ) : (
                        <p className="igr:mt-5 igr:text-support igr:text-muted-foreground">{t('measurement.empty.askAdmin')}</p>
                    )}
                </div>
                <div className="igr:border-t igr:bg-muted/40 igr:p-5 igr:sm:p-7 igr:lg:border-t-0 igr:lg:border-l" role="group" aria-label={t('measurement.empty.exampleLabel')}>
                    <div className="igr:mb-3 igr:flex igr:items-center igr:justify-between igr:gap-2">
                        <p className="igr:text-caption igr:font-medium igr:text-muted-foreground">{t('measurement.empty.exampleTitle')}</p>
                        <span className="igr:rounded-full igr:bg-card igr:px-2 igr:py-0.5 igr:text-caption igr:font-medium igr:text-muted-foreground igr:ring-1 igr:ring-border">
                            {t('measurement.empty.example')}
                        </span>
                    </div>
                    <div className="igr:grid igr:grid-cols-3 igr:gap-2">
                        {(['sent', 'arrived', 'match'] as const).map((k) => (
                            <div key={k} className="igr:rounded-lg igr:border igr:bg-card igr:p-3">
                                <p className="igr:text-caption igr:text-muted-foreground">{t(`measurement.empty.tiles.${k}.label`)}</p>
                                <p className="igr:mt-1 igr:text-section igr:font-semibold igr:tabular-nums">{t(`measurement.empty.tiles.${k}.value`)}</p>
                            </div>
                        ))}
                    </div>
                    <ul className="igr:mt-3 igr:divide-y igr:rounded-lg igr:border igr:bg-card">
                        {SAMPLE[kind].map((s) => (
                            <li key={`${s.what}-${s.platform}`} className="igr:flex igr:items-center igr:gap-3 igr:px-3 igr:py-2.5">
                                <PlatformMark platform={s.platform} />
                                <div className="igr:min-w-0 igr:flex-1">
                                    <p className="igr:truncate igr:text-support igr:font-medium">
                                        {t(`measurement.empty.sample.${s.what}`)}
                                        {s.amount !== undefined ? <span className="igr:text-muted-foreground"> · {formatMoney(s.amount, currency, workspace.locale)}</span> : null}
                                    </p>
                                    <p className="igr:truncate igr:text-caption igr:text-muted-foreground">
                                        <PlatformName platform={s.platform} /> · {s.event}
                                    </p>
                                </div>
                                <span className="igr:inline-flex igr:shrink-0 igr:items-center igr:gap-1 igr:text-caption igr:font-medium igr:text-emerald-700 igr:dark:text-emerald-400">
                                    <CheckCircle2 aria-hidden className="igr:size-3.5" />
                                    {t('measurement.empty.arrived')}
                                </span>
                            </li>
                        ))}
                    </ul>
                    <ol className="igr:mt-4 igr:space-y-1.5 igr:text-support igr:text-muted-foreground">
                        {(['step1', 'step2', 'step3'] as const).map((k, i) => (
                            <li key={k} className="igr:flex igr:gap-2">
                                <span className="igr:inline-flex igr:size-5 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-full igr:bg-card igr:text-caption igr:font-semibold igr:text-foreground igr:ring-1 igr:ring-border">
                                    {i + 1}
                                </span>
                                <span>{t(`measurement.empty.${k}`)}</span>
                            </li>
                        ))}
                    </ol>
                </div>
            </div>
        </Card>
    );
}
