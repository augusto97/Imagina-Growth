import { Check, X } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { CopyField } from '@/components/ui/copy-field';
import { Fold } from '@/components/ui/fold';
import { ErrorState } from '@/components/ui/misc';
import { AssistantConnect } from '@/features/assistants/AssistantConnect';
import { errorMessage } from '@/features/contacts/errors';
import { useCan } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDateTime } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { claudeCodeCommand, type IntegrationsOverview, useMcpDrafts, useReviewMcpDraft } from './api';

/**
 * Conectar Claude o ChatGPT (0.84.0): los pasos y qué pedirle los trae `AssistantConnect`, que también sale en el estudio del agente. Aquí
 * van además el camino con token, plegado, y los borradores que propuso un asistente, solo si los hay.
 */
export function McpTab({ ws, overview, highlight, onCreateToken }: { ws: string; overview: IntegrationsOverview; highlight: string | null; onCreateToken: () => void }) {
    const { t } = useTranslation();
    const canReview = useCan('manageMarketing');

    return (
        <div className="igr:space-y-4">
            {canReview ? <McpDrafts ws={ws} highlight={highlight} /> : null}
            <AssistantConnect url={overview.mcp_url} inPlan={overview.plan.mcp}>
                <Fold label={t('integrations.mcp.other')} hint={t('integrations.mcp.otherHint')} className="igr:border-t">
                    <div className="igr:space-y-4 igr:px-4 igr:pt-1 igr:pb-5 igr:text-support igr:sm:px-5">
                        <p className="igr:text-muted-foreground">{t('integrations.mcp.tokenAlt')}</p>
                        <Button variant="outline" size="sm" onClick={onCreateToken} disabled={!overview.plan.mcp}>
                            {t('integrations.tokens.createMcp')}
                        </Button>
                        <CopyField label={t('integrations.mcp.claudeCode')} value={claudeCodeCommand(overview.mcp_url)} mono />
                        <p className="igr:break-words igr:text-caption igr:text-muted-foreground">{t('integrations.mcp.tools')}</p>
                    </div>
                </Fold>
            </AssistantConnect>
        </div>
    );
}

/** Los grupos de clientes que propuso un agente: no existen hasta aprobarlos. Sin ninguno, no sale nada. */
function McpDrafts({ ws, highlight }: { ws: string; highlight: string | null }) {
    const { t } = useTranslation();
    const drafts = useMcpDrafts(ws, true);
    const review = useReviewMcpDraft(ws);
    if (blockedByError(drafts)) return highlight ? <ErrorState error={drafts.error} onRetry={() => void drafts.refetch()} /> : null;
    if (!drafts.data || drafts.data.length === 0) return null;
    const busy = (id: string, action: 'approve' | 'discard') => review.isPending && review.variables.id === id && review.variables.action === action;
    return (
        <Card className="igr:overflow-hidden">
            <CardHeading title={t('integrations.mcp.drafts')} description={t('integrations.mcp.draftsHint')} />
            <StaleLine query={drafts} className="igr:px-4 igr:pb-3 igr:sm:px-5" />
            <ul className={CARD_ROWS}>
                {drafts.data.map((d) => (
                    <li key={d.id} className={cn('igr:flex igr:flex-wrap igr:items-center igr:gap-x-4 igr:gap-y-2 igr:px-4 igr:py-3 igr:text-support igr:sm:px-5', highlight === d.id && 'igr:bg-brand-soft/50')}>
                        <div className="igr:min-w-0 igr:flex-1 igr:basis-56">
                            <p className="igr:text-body igr:font-medium">{d.name}</p>
                            {d.description ? <p className="igr:text-muted-foreground">{d.description}</p> : null}
                            {d.created_at ? <p className="igr:text-caption igr:text-muted-foreground">{formatDateTime(d.created_at)}</p> : null}
                        </div>
                        {d.status === 'draft' ? (
                            <div className="igr:flex igr:gap-1">
                                <Button
                                    variant="outline"
                                    size="sm"
                                    loading={busy(d.id, 'approve')}
                                    onClick={() =>
                                        review.mutate(
                                            { id: d.id, action: 'approve' },
                                            {
                                                onSuccess: () => toast.success(t('integrations.mcp.approved')),
                                                onError: (e) => toast.error(errorMessage(e, t)),
                                            },
                                        )
                                    }
                                >
                                    <Check aria-hidden />
                                    {t('integrations.mcp.approve')}
                                </Button>
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    loading={busy(d.id, 'discard')}
                                    onClick={() => review.mutate({ id: d.id, action: 'discard' }, { onError: (e) => toast.error(errorMessage(e, t)) })}
                                >
                                    <X aria-hidden />
                                    {t('integrations.mcp.discard')}
                                </Button>
                            </div>
                        ) : (
                            <span className="igr:text-muted-foreground">{t(`integrations.mcp.status.${d.status}`)}</span>
                        )}
                    </li>
                ))}
            </ul>
        </Card>
    );
}
