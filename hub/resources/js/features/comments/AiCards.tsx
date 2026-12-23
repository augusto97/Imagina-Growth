import { Check, CircleAlert } from 'lucide-react';
import { lazy, Suspense, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { Skeleton } from '@/components/ui/skeleton';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { formatNumber } from '@/lib/format';
import { aiSummary, type CommentAiData, useCommentAis } from './ai';
import type { CommentAccount } from './api';
import type { CommentAiAccount } from './CommentAiDialog';
import { NetworkIcon } from './NetworkIcon';

const CommentAiDialog = lazy(() => import('./CommentAiDialog'));

/**
 * «La IA en los comentarios» al lado de los comentarios (0.65.0): una fila por cuenta con lo que hace la IA (en público, por
 * privado y con el spam), lo que hizo en los últimos días y «Configurar». Solo para quien cambia las conexiones (el hub pide
 * `manageWorkspace`). Si la IA no está disponible se dice una vez arriba: es la misma para todas las cuentas (0.84.0).
 */
export function AiCards({ accounts }: { accounts: CommentAccount[] }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageWorkspace');
    const [editing, setEditing] = useState<CommentAiAccount | null>(null);
    const active = accounts.filter((a) => a.active);
    const queries = useCommentAis(
        workspace.id,
        active.map((a) => a.id),
        canManage,
    );
    const unavailable = queries.map((q) => q.data?.data).find((d) => d?.settings.enabled && d.ai_unavailable)?.ai_unavailable ?? null;
    if (active.length === 0) return null;

    return (
        <Card id="comments-ai" className="igr:scroll-mt-4 igr:overflow-hidden">
            <CardHeading title={t('comments.ai.title')} description={t(canManage ? 'comments.ai.description' : 'comments.ai.askAdmin')} />
            {canManage ? (
                <>
                    {unavailable ? (
                        <p className="igr:-mt-2 igr:flex igr:items-start igr:gap-1.5 igr:px-4 igr:pb-4 igr:text-caption igr:text-warning igr:sm:px-5">
                            <CircleAlert className="igr:mt-px igr:size-3.5 igr:shrink-0" aria-hidden />
                            {t(`comments.ai.unavailable.${unavailable}`)}
                        </p>
                    ) : null}
                    <ul className={CARD_ROWS}>
                        {active.map((a, i) => (
                            <AiRow key={a.id} account={a} data={queries[i]?.data?.data} loading={queries[i]?.isPending ?? false} onEdit={() => setEditing({ id: a.id, name: a.name, network: a.network })} />
                        ))}
                    </ul>
                </>
            ) : null}
            {editing ? (
                <Suspense fallback={null}>
                    <CommentAiDialog account={editing} onClose={() => setEditing(null)} />
                </Suspense>
            ) : null}
        </Card>
    );
}

function AiRow({ account, data, loading, onEdit }: { account: CommentAccount; data: CommentAiData | undefined; loading: boolean; onEdit: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const lines = data ? aiSummary(data.settings) : [];
    const done = data ? data.stats.public + data.stats.private + data.stats.hidden : 0;
    const waiting = data?.stats.review ?? 0;

    return (
        <li className="igr:space-y-2 igr:px-4 igr:py-3 igr:sm:px-5" data-testid="ai-card">
            <div className="igr:flex igr:items-center igr:gap-2">
                <NetworkIcon network={account.network} />
                <span className="igr:min-w-0 igr:flex-1 igr:truncate igr:text-support igr:font-medium">{account.name}</span>
                {loading ? <Skeleton className="igr:h-4 igr:w-14" /> : null}
                {data?.settings.enabled ? <Badge variant="success">{t('comments.ai.on')}</Badge> : null}
                {data && !data.settings.enabled ? <span className="igr:text-caption igr:text-muted-foreground">{t('comments.ai.off')}</span> : null}
                <Button size="sm" variant="ghost" className="igr:-mr-2 igr:text-primary" onClick={onEdit} aria-label={t('comments.ai.configureOf', { name: account.name })}>
                    {t('comments.ai.configure')}
                </Button>
            </div>
            {!loading && !data ? <p className="igr:text-caption igr:text-muted-foreground">{t('comments.ai.loadFailed')}</p> : null}
            {lines.length > 0 ? (
                <ul className="igr:space-y-1">
                    {lines.map((key) => (
                        <li key={key} className="igr:flex igr:items-start igr:gap-1.5 igr:text-caption igr:text-muted-foreground">
                            <Check className="igr:mt-px igr:size-3.5 igr:shrink-0 igr:text-success-icon" aria-hidden />
                            {t(`comments.ai.summary.${key}`)}
                        </li>
                    ))}
                </ul>
            ) : null}
            {data && (done > 0 || waiting > 0) ? (
                <p className="igr:text-caption igr:text-muted-foreground igr:tabular-nums">
                    {done > 0
                        ? t('comments.ai.stats', {
                              days: data.stats.days,
                              public: formatNumber(data.stats.public, workspace.locale),
                              private: formatNumber(data.stats.private, workspace.locale),
                              hidden: formatNumber(data.stats.hidden, workspace.locale),
                          })
                        : null}
                    {done > 0 && waiting > 0 ? ' · ' : null}
                    {waiting > 0 ? <span className="igr:font-medium igr:text-foreground">{t('comments.ai.waiting', { count: waiting })}</span> : null}
                </p>
            ) : null}
        </li>
    );
}
