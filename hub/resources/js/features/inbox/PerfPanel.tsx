import { Gauge, RefreshCw } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { PERF_BUDGET_MS, type PerfSummary, perfSummaries } from './perf';

/**
 * «Qué tan rápida se siente la bandeja» en este dispositivo (0.19.0, competencia-experiencia.md §3 #30): abrir un chat,
 * cambiar de chat y ver un mensaje enviado, medidos en esta pestaña contra los 100 ms. No sale del navegador.
 */
export function PerfPanel() {
    const { t } = useTranslation();
    const [rows, setRows] = useState<PerfSummary[]>(() => perfSummaries());
    const ms = (v: number | null) => (v === null ? '—' : t('inbox.perf.ms', { value: Math.round(v) }));
    return (
        <section className="igr:space-y-3">
            <div className="igr:flex igr:flex-wrap igr:items-end igr:justify-between igr:gap-2">
                <div>
                    <h3 className="igr:flex igr:items-center igr:gap-1.5 igr:text-body igr:font-semibold">
                        <Gauge className="igr:size-4 igr:text-muted-foreground" aria-hidden />
                        {t('inbox.perf.title')}
                    </h3>
                    <p className="igr:text-support igr:text-muted-foreground">{t('inbox.perf.help', { budget: PERF_BUDGET_MS })}</p>
                </div>
                <Button size="sm" variant="outline" onClick={() => setRows(perfSummaries())}>
                    <RefreshCw aria-hidden />
                    {t('inbox.perf.refresh')}
                </Button>
            </div>
            <Card className="igr:divide-y">
                {rows.map((r) => (
                    <div key={r.kind} className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-4 igr:gap-y-1 igr:px-4 igr:py-3">
                        <span className="igr:min-w-40 igr:flex-1 igr:text-support igr:font-medium">{t(`inbox.perf.kinds.${r.kind}`)}</span>
                        {r.count === 0 ? (
                            <span className="igr:text-support igr:text-muted-foreground">{t('inbox.perf.none')}</span>
                        ) : (
                            <>
                                <span className="igr:text-support igr:tabular-nums">
                                    {t('inbox.perf.p50')} <strong>{ms(r.p50)}</strong>
                                </span>
                                <span className="igr:text-support igr:tabular-nums">
                                    {t('inbox.perf.p95')} <strong>{ms(r.p95)}</strong>
                                </span>
                                <span className="igr:text-caption igr:text-muted-foreground">{t('inbox.perf.samples', { count: r.count })}</span>
                                <Badge variant={r.ok ? 'success' : 'warning'}>{r.ok ? t('inbox.perf.ok') : t('inbox.perf.over', { count: r.over })}</Badge>
                            </>
                        )}
                    </div>
                ))}
            </Card>
        </section>
    );
}
