import { ArrowRight, CircleDollarSign } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Skeleton } from '@/components/ui/skeleton';
import { moneyPartRows } from '@/features/home/api';
import { formatPercent } from '@/lib/format';
import type { AttributedRevenue } from '../api';

/**
 * «Todo módulo muestra el dinero que generó» (CLAUDE.md §3.7): lo generado en el periodo, con la misma regla que el reporte
 * mensual de la agencia y en las mismas partes y palabras que el Inicio y Resultados (0.84.0, M3): por tus chats —con quién
 * cerró—, automatizaciones, campañas y lo demás.
 */
export function MoneyGeneratedCard({ data, money, base, filtered = false }: { data: AttributedRevenue | undefined; money: (v: number) => string; base: string; filtered?: boolean }) {
    const { t, i18n } = useTranslation();

    return (
        <Card>
            <CardHeader>
                <CardTitle className="igr:flex igr:items-center igr:gap-1.5">
                    <CircleDollarSign className="igr:size-4 igr:text-muted-foreground" aria-hidden />
                    {t('home.attributedTitle')}
                </CardTitle>
            </CardHeader>
            <CardContent>
                {!data ? (
                    <Skeleton className="igr:h-16" />
                ) : (
                    <>
                        <p className="igr:text-figure igr:font-semibold igr:tabular-nums">{money(data.revenue)}</p>
                        {/* El dinero generado no se parte por canal, ciudad, dispositivo ni tienda: se dice, para que no parezca que no cuadra. */}
                        {filtered ? <p className="igr:mt-1 igr:text-support igr:font-medium">{t('home.attributedUnfiltered')}</p> : null}
                        {data.orders > 0 ? (
                            <>
                                <p className="igr:mt-1 igr:text-support igr:text-muted-foreground">
                                    {t('home.attributedSummary', { count: data.orders, share: formatPercent(data.share_pct / 100, i18n.language, 1) })}
                                </p>
                                <ul className="igr:mt-3 igr:space-y-2 igr:text-support">
                                    {moneyPartRows(data.parts).map((row) => (
                                        <li key={row.label}>
                                            <span className="igr:flex igr:justify-between igr:gap-2">
                                                <span className="igr:text-foreground">{t(row.label)}</span>
                                                <span className="igr:font-medium igr:tabular-nums">{money(Number(row.revenue))}</span>
                                            </span>
                                            {row.sub.length > 0 ? (
                                                <span className="igr:block igr:text-caption igr:text-muted-foreground igr:tabular-nums">
                                                    {row.sub.map((s) => `${t(s.label)} ${money(Number(s.revenue))}`).join(' · ')}
                                                </span>
                                            ) : null}
                                        </li>
                                    ))}
                                </ul>
                            </>
                        ) : (
                            <>
                                <p className="igr:mt-1 igr:text-support igr:text-muted-foreground">{t('home.attributedEmpty')}</p>
                                <Button asChild size="sm" variant="outline" className="igr:mt-3">
                                    <Link to={`${base}/flujos`}>
                                        {t('home.attributedStart')}
                                        <ArrowRight className="igr:size-3.5" />
                                    </Link>
                                </Button>
                            </>
                        )}
                    </>
                )}
            </CardContent>
        </Card>
    );
}
