import { RefreshCw } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROW, CARD_ROWS } from '@/components/ui/card';
import { Fold } from '@/components/ui/fold';
import { cn } from '@/lib/cn';
import { PERF_BUDGET_MS, type PerfSummary, perfSummaries } from './perf';

/**
 * «Qué tan rápida se siente la bandeja» en este dispositivo (0.19.0, competencia-experiencia.md §3 #30): abrir un chat,
 * cambiar de chat y ver un mensaje enviado, medidos en esta pestaña contra los 100 ms. No sale del navegador. Plegado
 * (0.84.0): es para cuando alguien la siente lenta, no una cifra del negocio.
 */
export function PerfPanel() {
    const { t } = useTranslation();
    const [rows, setRows] = useState<PerfSummary[]>(() => perfSummaries());
    const ms = (v: number | null) => (v === null ? '—' : t('inbox.perf.ms', { value: Math.round(v) }));
    return (
        <Card className="igr:overflow-hidden">
            <Fold label={t('inbox.perf.title')} onOpen={() => setRows(perfSummaries())}>
                <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2 igr:px-4 igr:pb-3 igr:sm:px-5">
                    <p className="igr:min-w-0 igr:text-support igr:text-muted-foreground">{t('inbox.perf.help', { budget: PERF_BUDGET_MS })}</p>
                    <Button size="sm" variant="ghost" onClick={() => setRows(perfSummaries())}>
                        <RefreshCw aria-hidden />
                        {t('inbox.perf.refresh')}
                    </Button>
                </div>
                <div className={CARD_ROWS}>
                    {rows.map((r) => (
                        <div key={r.kind} className={cn(CARD_ROW, 'igr:flex-wrap igr:gap-y-1 igr:text-support')}>
                            <span className="igr:min-w-40 igr:flex-1 igr:font-medium">{t(`inbox.perf.kinds.${r.kind}`)}</span>
                            {r.count === 0 ? (
                                <span className="igr:text-muted-foreground">{t('inbox.perf.none')}</span>
                            ) : (
                                <>
                                    <span className="igr:tabular-nums">
                                        <span className="igr:text-muted-foreground">{t('inbox.perf.p50')}</span> {ms(r.p50)}
                                    </span>
                                    <span className="igr:tabular-nums">
                                        <span className="igr:text-muted-foreground">{t('inbox.perf.p95')}</span> {ms(r.p95)}
                                    </span>
                                    <span className="igr:text-caption igr:text-muted-foreground">{t('inbox.perf.samples', { count: r.count })}</span>
                                    {r.ok ? null : <Badge variant="warning">{t('inbox.perf.over', { count: r.over })}</Badge>}
                                </>
                            )}
                        </div>
                    ))}
                </div>
            </Fold>
        </Card>
    );
}
