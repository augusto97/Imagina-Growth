import { Check, CircleAlert, Settings2, Sparkles } from 'lucide-react';
import { lazy, Suspense, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Skeleton } from '@/components/ui/skeleton';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { formatNumber } from '@/lib/format';
import { ChannelIcon } from '@/features/inbox/ChannelIcon';
import { aiSummary, useCommentAi } from './ai';
import type { CommentAccount } from './api';
import type { CommentAiAccount } from './CommentAiDialog';
import { channelOf } from './logic';

const CommentAiDialog = lazy(() => import('./CommentAiDialog'));

/**
 * «La IA en los comentarios» al lado de los comentarios (0.65.0): por cada cuenta, si la IA está encendida, qué hace (en
 * público, por privado y con el spam), lo que hizo en los últimos días y «Configurar». Solo para quien cambia las
 * conexiones (el hub pide `manageWorkspace`).
 */
export function AiCards({ accounts }: { accounts: CommentAccount[] }) {
    const { t } = useTranslation();
    const canManage = useCan('manageWorkspace');
    const [editing, setEditing] = useState<CommentAiAccount | null>(null);
    const active = accounts.filter((a) => a.active);

    return (
        <section aria-labelledby="comments-ai" className="igr:space-y-3">
            <div>
                <h2 id="comments-ai" className="igr:flex igr:items-center igr:gap-1.5 igr:text-section igr:font-semibold">
                    <Sparkles className="igr:size-4 igr:text-primary" aria-hidden />
                    {t('comments.ai.title')}
                </h2>
                <p className="igr:mt-0.5 igr:text-support igr:text-muted-foreground">{t('comments.ai.description')}</p>
            </div>
            {!canManage ? (
                <p className="igr:rounded-xl igr:bg-muted/60 igr:p-3.5 igr:text-support igr:text-muted-foreground">{t('comments.ai.askAdmin')}</p>
            ) : (
                active.map((a) => <AiCard key={a.id} account={a} onEdit={() => setEditing({ id: a.id, name: a.name, network: a.network })} />)
            )}
            {editing ? (
                <Suspense fallback={null}>
                    <CommentAiDialog account={editing} onClose={() => setEditing(null)} />
                </Suspense>
            ) : null}
        </section>
    );
}

function AiCard({ account, onEdit }: { account: CommentAccount; onEdit: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const query = useCommentAi(workspace.id, account.id);
    const data = query.data?.data;
    const lines = data ? aiSummary(data.settings) : [];
    const done = data ? data.stats.public + data.stats.private + data.stats.hidden : 0;

    return (
        <Card className="igr:space-y-3 igr:p-4" data-testid="ai-card">
            <div className="igr:flex igr:items-center igr:gap-2">
                <ChannelIcon channel={channelOf(account.network)} />
                <span className="igr:min-w-0 igr:flex-1 igr:truncate igr:font-medium">{account.name}</span>
                {data ? <Badge variant={data.settings.enabled ? 'success' : 'secondary'}>{t(data.settings.enabled ? 'comments.ai.on' : 'comments.ai.off')}</Badge> : null}
            </div>
            {query.isPending ? (
                <Skeleton className="igr:h-14 igr:rounded-lg" />
            ) : !data ? (
                <p className="igr:text-caption igr:text-muted-foreground">{t('comments.ai.loadFailed')}</p>
            ) : lines.length === 0 ? (
                <p className="igr:rounded-lg igr:bg-muted/60 igr:px-3 igr:py-2.5 igr:text-caption igr:text-muted-foreground">{t('comments.ai.offHint')}</p>
            ) : (
                <ul className="igr:space-y-1.5">
                    {lines.map((key) => (
                        <li key={key} className="igr:flex igr:items-start igr:gap-2 igr:text-support">
                            <Check className="igr:mt-0.5 igr:size-3.5 igr:shrink-0 igr:text-success" aria-hidden />
                            {t(`comments.ai.summary.${key}`)}
                        </li>
                    ))}
                </ul>
            )}
            {data && data.settings.enabled && data.ai_unavailable ? (
                <p className="igr:flex igr:items-start igr:gap-1.5 igr:text-caption igr:text-warning">
                    <CircleAlert className="igr:mt-px igr:size-3.5 igr:shrink-0" aria-hidden />
                    {t(`comments.ai.unavailable.${data.ai_unavailable}`)}
                </p>
            ) : null}
            {data && (done > 0 || data.stats.review > 0) ? (
                <p className="igr:text-caption igr:text-muted-foreground igr:tabular-nums">
                    {done > 0
                        ? t('comments.ai.stats', {
                              days: data.stats.days,
                              public: formatNumber(data.stats.public, workspace.locale),
                              private: formatNumber(data.stats.private, workspace.locale),
                              hidden: formatNumber(data.stats.hidden, workspace.locale),
                          })
                        : null}
                    {data.stats.review > 0 ? (
                        <span className="igr:ml-1 igr:font-medium igr:text-foreground">
                            {done > 0 ? '· ' : ''}
                            {t('comments.ai.waiting', { count: data.stats.review })}
                        </span>
                    ) : null}
                </p>
            ) : null}
            <Button size="sm" variant="soft" onClick={onEdit}>
                <Settings2 />
                {t('comments.ai.configure')}
            </Button>
        </Card>
    );
}
