import { Check, X } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { StaleLine } from '@/components/StaleLine';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { CopyField } from '@/components/ui/copy-field';
import { Fold } from '@/components/ui/fold';
import { ErrorState } from '@/components/ui/misc';
import { ServiceMark } from '@/components/ui/service-mark';
import { errorMessage } from '@/features/contacts/errors';
import { GuideBullets, GuideLinks, GuideProblems } from '@/features/guides/GuideParts';
import { CONNECTION_LINKS, problemList, textList } from '@/features/guides/model';
import { useCan } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDateTime } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { claudeCodeCommand, type IntegrationsOverview, useMcpDrafts, useReviewMcpDraft } from './api';

const GUIDE = 'guides.connections.mcp';

/**
 * Conectar Claude (0.84.0): los pasos con la dirección para copiar y el enlace a sus conectores; al lado, qué preguntarle. Lo que
 * suele fallar y el camino con token van plegados, y los borradores que propuso un agente solo salen si los hay.
 */
export function McpTab({ ws, overview, highlight, onCreateToken }: { ws: string; overview: IntegrationsOverview; highlight: string | null; onCreateToken: () => void }) {
    const { t } = useTranslation();
    const canReview = useCan('manageMarketing');
    const list = (key: string) => textList(t(key, { returnObjects: true }));
    const problems = problemList(t(`${GUIDE}.problems`, { returnObjects: true }));

    return (
        <div className="igr:space-y-4">
            {canReview ? <McpDrafts ws={ws} highlight={highlight} /> : null}
            <div className="igr:grid igr:items-start igr:gap-4 igr:lg:grid-cols-[minmax(0,1fr)_minmax(0,21rem)]">
                <Card className="igr:overflow-hidden">
                    <div className="igr:flex igr:gap-3 igr:p-4 igr:sm:p-5">
                        <ServiceMark service="claude" size="md" />
                        <div className="igr:min-w-0 igr:flex-1">
                            <h2 className="igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:text-body igr:font-semibold">
                                {t('integrations.mcp.title')}
                                {!overview.plan.mcp && <Badge variant="warning">{t('integrations.notInPlan')}</Badge>}
                            </h2>
                            <p className="igr:text-support igr:text-muted-foreground">{t('integrations.mcp.description')}</p>
                        </div>
                    </div>
                    <div className="igr:space-y-4 igr:border-t igr:p-4 igr:text-support igr:sm:p-5">
                        <CopyField label={t('integrations.mcp.url')} value={overview.mcp_url} mono />
                        <ol className="igr:list-decimal igr:space-y-1.5 igr:pl-5 igr:marker:font-semibold igr:marker:text-muted-foreground">
                            {list(`${GUIDE}.steps`).map((s) => (
                                <li key={s}>{s}</li>
                            ))}
                        </ol>
                        <GuideLinks links={CONNECTION_LINKS.mcp ?? []} />
                    </div>
                    <Fold label={t('guides.ui.connection.problems')} className="igr:border-t">
                        <div className="igr:space-y-4 igr:px-4 igr:pt-1 igr:pb-5 igr:sm:px-5">
                            <GuideBullets items={[...list(`${GUIDE}.need`), ...list(`${GUIDE}.notes`)]} />
                            {/* El enlace a los conectores ya está arriba: aquí solo se dice qué hacer. */}
                            <GuideProblems problems={problems.map((p) => ({ ...p, links: [] }))} />
                        </div>
                    </Fold>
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
                </Card>
                <Card>
                    <CardHeading title={t('integrations.mcp.askTitle')} description={t('integrations.mcp.askHint')} />
                    <ul className="igr:space-y-2.5 igr:px-4 igr:pb-4 igr:text-support igr:sm:px-5 igr:sm:pb-5">
                        {list('integrations.mcp.asks').map((q) => (
                            <li key={q} className="igr:rounded-lg igr:bg-muted/60 igr:px-3 igr:py-2">
                                {q}
                            </li>
                        ))}
                    </ul>
                </Card>
            </div>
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
