import { Route } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { EmptyState, ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { FilterTabs } from '@/components/ui/tabs';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatDateTime } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { useFlowRuns } from '../api';
import { endedText, undoneTexts } from '../runWords';
import type { FlowOptions, GraphNode } from '../types';
import { describeNode } from './describe';

const STATUSES = ['', 'active', 'waiting', 'completed', 'exited', 'failed'] as const;

/**
 * Quién va por la automatización y dónde está: una fila por persona, con cuándo entró a la izquierda y en qué paso va, o por qué
 * salió, a la derecha. Sin nadie todavía no hay nada que filtrar (0.84.0, guía v5).
 */
export function RunsDialog({ flowId, open, onOpenChange, nodes, options }: { flowId: string; open: boolean; onOpenChange: (open: boolean) => void; nodes: GraphNode[]; options: FlowOptions | undefined }) {
    const { t } = useTranslation();
    // El paso con su nombre; si hay varios iguales, lo que hace ese («Espera 4 días»). Uno que ya no está en el borrador no tiene cómo llamarse.
    const stepLabel = (id: string | null) => {
        const node = id === null ? undefined : nodes.find((n) => n.id === id);
        if (node === undefined) {
            return null;
        }
        const info = describeNode(t, node, { options });
        return nodes.filter((n) => n.type === node.type).length > 1 && !info.incomplete ? info.summary : info.title;
    };
    const { workspace } = useWorkspace();
    const [status, setStatus] = useState<(typeof STATUSES)[number]>('');
    const [page, setPage] = useState(1);
    const runs = useFlowRuns(workspace.id, flowId, status, page, open);
    const date = (iso: string) => formatDateTime(iso, workspace.locale, workspace.timezone);
    const rows = runs.data?.data ?? [];

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="igr:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>{t('flows.runs.title')}</DialogTitle>
                    <DialogDescription>{t('flows.runs.description')}</DialogDescription>
                </DialogHeader>
                {status !== '' || rows.length > 0 ? (
                    <FilterTabs
                        label={t('flows.runs.status')}
                        value={status}
                        onChange={(next) => {
                            setStatus(next);
                            setPage(1);
                        }}
                        options={STATUSES.map((value) => ({ value, label: value === '' ? t('flows.runs.all') : t(`flows.runs.statuses.${value}`) }))}
                    />
                ) : null}
                {runs.isPending ? (
                    <Skeleton className="igr:h-48" />
                ) : blockedByError(runs) ? (
                    <ErrorState error={runs.error} onRetry={() => void runs.refetch()} />
                ) : runs.data.data.length === 0 ? (
                    <EmptyState
                        icon={Route}
                        size="compact"
                        bordered={false}
                        title={t(status === '' ? 'flows.runs.empty' : 'flows.runs.emptyStatus')}
                        description={status === '' ? t('flows.runs.emptyHelp') : undefined}
                    />
                ) : (
                    <>
                        <ul className="igr:max-h-[55vh] igr:divide-y igr:overflow-y-auto">
                            {runs.data.data.map((r) => {
                                const going = r.status === 'waiting' || r.status === 'active';
                                const ended = endedText(t, r, workspace);
                                const undone = undoneTexts(t, r, stepLabel, options);
                                const reason = r.exit_reason && r.exit_reason !== 'completed' ? t(`flows.runs.reasons.${r.exit_reason}`, { defaultValue: r.exit_reason }) : null;
                                const step = stepLabel(r.current_node_id);
                                return (
                                    <li key={r.id} className="igr:grid igr:gap-x-6 igr:gap-y-1 igr:py-3 igr:text-support igr:sm:grid-cols-2">
                                        <div className="igr:min-w-0">
                                            <p className="igr:flex igr:min-w-0 igr:items-center igr:gap-1.5 igr:font-medium">
                                                {r.contact ? (
                                                    <Link className="igr:truncate igr:hover:underline" to={`/w/${workspace.id}/contactos/${r.contact.id}`}>
                                                        {r.contact.name}
                                                    </Link>
                                                ) : (
                                                    '—'
                                                )}
                                                {r.is_holdout ? <Badge variant="outline">{t('flows.runs.holdout')}</Badge> : null}
                                            </p>
                                            {/* «Cuando algo no pasa» (0.93.0): por qué entró, antes de cuándo. */}
                                            {r.watch?.why ? <p className="igr:text-caption">{r.watch.why}</p> : null}
                                            <p className="igr:text-caption igr:text-muted-foreground">{t('flows.runs.enteredOn', { date: date(r.started_at) })}</p>
                                            {r.said ? <p className="igr:text-caption igr:text-pretty igr:break-words igr:text-muted-foreground">{t('says.run.said', { quote: r.said })}</p> : null}
                                        </div>
                                        <div className="igr:min-w-0">
                                            <p className="igr:text-pretty">{ended ?? [t(`flows.runs.statuses.${r.status}`), reason].filter(Boolean).join(' · ')}</p>
                                            {step !== null || (going && r.next_run_at) ? (
                                                <p className="igr:text-caption igr:text-pretty igr:text-muted-foreground">
                                                    {[step === null ? null : t('flows.runs.inStep', { step }), going && r.next_run_at ? t('flows.runs.continuesOn', { date: date(r.next_run_at) }) : null].filter(Boolean).join(' · ')}
                                                </p>
                                            ) : null}
                                            {undone.map((text, i) => (
                                                <p key={i} className="igr:text-caption igr:text-pretty igr:text-muted-foreground">
                                                    {text}
                                                </p>
                                            ))}
                                        </div>
                                    </li>
                                );
                            })}
                        </ul>
                        {runs.data.meta.last_page > 1 ? (
                            <div className="igr:flex igr:items-center igr:justify-end igr:gap-2 igr:text-caption igr:text-muted-foreground">
                                <span className="igr:mr-auto igr:tabular-nums">{t('flows.runs.page', { page, pages: runs.data.meta.last_page })}</span>
                                <Button variant="outline" size="sm" disabled={page <= 1} onClick={() => setPage((p) => p - 1)}>
                                    {t('common.previous')}
                                </Button>
                                <Button variant="outline" size="sm" disabled={page >= runs.data.meta.last_page} onClick={() => setPage((p) => p + 1)}>
                                    {t('common.next')}
                                </Button>
                            </div>
                        ) : null}
                    </>
                )}
            </DialogContent>
        </Dialog>
    );
}
