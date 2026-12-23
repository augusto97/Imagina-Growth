import { useTranslation } from 'react-i18next';
import { Card, CardHeading } from '@/components/ui/card';
import { formatMoney } from '@/lib/format';
import type { PlatformReturn } from './api';
import { formatTimes, returnHeadline, returnSources } from './model';

/*
 * «Lo que te devolvió la plataforma» (0.29.0, A2): lo que generó este mes frente a lo que cuesta el plan («Este mes
 * generó $3.899.400; pagas $1.399.000: 2,8 veces»), con el mes anterior y de dónde salió. Las cifras son las de
 * `PlatformReturn` en el hub (el mismo dinero del Inicio y del reporte mensual); aquí solo se presentan.
 */
export function ReturnCard({ data, locale }: { data: PlatformReturn; locale: string }) {
    const { t } = useTranslation();
    const headline = returnHeadline(data);
    const money = (n: number) => formatMoney(n, data.currency, locale);
    const sources = returnSources(data);
    const prev = data.previous;

    return (
        <Card>
            <CardHeading title={t('billing.return.title')} description={t(data.in_progress ? 'billing.return.subtitleInProgress' : 'billing.return.subtitle')} />
            <div className="igr:space-y-5 igr:px-4 igr:pb-4 igr:sm:px-5 igr:sm:pb-5">
                <div className="igr:space-y-1">
                    {headline.kind === 'ratio' && data.current.ratio !== null && data.price !== null ? (
                        <>
                            <p className="igr:text-figure igr:font-semibold igr:tabular-nums igr:text-success">
                                {t('billing.return.times', { times: formatTimes(data.current.ratio, locale) })}
                            </p>
                            <p className="igr:text-body">
                                {t('billing.return.ratio', { generated: money(data.current.generated), price: money(data.price) })}
                            </p>
                        </>
                    ) : headline.kind === 'generated' ? (
                        <p className="igr:text-figure igr:font-semibold igr:tabular-nums">{t('billing.return.generated', { generated: money(data.current.generated) })}</p>
                    ) : (
                        <p className="igr:text-body igr:text-muted-foreground">{t('billing.return.empty')}</p>
                    )}
                    {headline.reason ? <p className="igr:text-support igr:text-muted-foreground">{t(`billing.return.reason.${headline.reason}`)}</p> : null}
                    <p className="igr:text-support igr:text-muted-foreground">
                        {prev.ratio !== null
                            ? t('billing.return.previousRatio', { generated: money(prev.generated), times: formatTimes(prev.ratio, locale) })
                            : t('billing.return.previous', { generated: money(prev.generated) })}
                    </p>
                </div>
                {sources.length > 0 ? (
                    <div>
                        <p className="igr:mb-2 igr:text-caption igr:font-medium igr:text-muted-foreground">{t('billing.return.sourcesTitle')}</p>
                        <ul className="igr:space-y-2">
                            {sources.map((s) => (
                                <li key={s.key} className="igr:space-y-1">
                                    <div className="igr:flex igr:items-baseline igr:justify-between igr:gap-3 igr:text-support">
                                        <span>{t(`billing.return.sources.${s.key}`, { defaultValue: s.key })}</span>
                                        <span className="igr:tabular-nums">
                                            {money(s.revenue)} <span className="igr:text-muted-foreground">· {t('billing.return.orders', { count: s.orders })}</span>
                                        </span>
                                    </div>
                                    {/* Con una sola fuente la barra no compara nada. */}
                                    {sources.length > 1 ? (
                                        <div className="igr:h-1.5 igr:overflow-hidden igr:rounded-full igr:bg-muted" aria-hidden>
                                            <div className="igr:h-full igr:rounded-full igr:bg-primary" style={{ width: `${Math.max(2, s.share)}%` }} />
                                        </div>
                                    ) : null}
                                </li>
                            ))}
                        </ul>
                    </div>
                ) : null}
            </div>
        </Card>
    );
}
