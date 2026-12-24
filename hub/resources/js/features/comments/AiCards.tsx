import { Check, ChevronRight, CircleAlert } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROW, CARD_ROW_LINK, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { Skeleton } from '@/components/ui/skeleton';
import { TOUCH_LINE } from '@/components/ui/touch';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatNumber } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { aiSummary } from './ai';
import { type PageAccount, useCommentAiPage, voiceLine } from './aiPage';
import { NetworkIcon } from './NetworkIcon';

/**
 * «La IA en los comentarios» en resumen (0.65.0): una fila por cuenta con lo que hace (en público, por privado y con el spam) y lo que
 * hizo en los últimos días, y al final cómo habla en redes. Se cambia en su página (`comentarios/ia`). Va al lado de los comentarios y,
 * desde la 0.86.0, en «Agente con IA» → «Cómo atiende» → «Comentarios en redes» (`inAgent`), donde la gente la busca: ahí dice por qué
 * no habla como en el chat y, sin redes conectadas, invita a conectarlas. La ve quien usa la bandeja: es su trabajo saber qué sale solo.
 * Si la IA no está disponible y alguna cuenta la espera, se dice una vez arriba (0.84.0).
 */
export function AiCards({ inAgent = false }: { inAgent?: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageWorkspace');
    const query = useCommentAiPage(workspace.id);
    const data = query.data?.data;
    const page = `/w/${workspace.id}/comentarios/ia`;
    const none = data?.accounts.length === 0;
    if (none && !inAgent) return null;

    return (
        <Card id="comments-ai" className="igr:scroll-mt-4 igr:overflow-hidden">
            {inAgent ? (
                <CardHeading
                    as="h3"
                    title={t('comments.ai.agent.title')}
                    description={t('comments.ai.agent.description')}
                    action={
                        <Button asChild variant="outline">
                            <Link to={page}>{t(canManage ? 'comments.ai.configure' : 'comments.ai.view')}</Link>
                        </Button>
                    }
                />
            ) : (
                <CardHeading title={t('comments.ai.title')} description={t('comments.ai.description')} />
            )}
            {data?.ai_unavailable && data.accounts.some((a) => a.settings.enabled) ? (
                <p className="igr:-mt-2 igr:flex igr:items-start igr:gap-1.5 igr:px-4 igr:pb-4 igr:text-caption igr:text-warning igr:sm:px-5">
                    <CircleAlert className="igr:mt-px igr:size-3.5 igr:shrink-0" aria-hidden />
                    {t(`comments.ai.unavailable.${data.ai_unavailable}`)}
                </p>
            ) : null}
            {none ? (
                <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-3 igr:border-t igr:px-4 igr:py-4 igr:sm:px-5">
                    <p className="igr:min-w-0 igr:flex-1 igr:basis-64 igr:text-support igr:text-muted-foreground">{t('comments.ai.agent.connect')}</p>
                    <Button asChild>
                        <Link to={`/w/${workspace.id}/conexiones?tarjeta=meta`}>{t('comments.ai.page.connect')}</Link>
                    </Button>
                </div>
            ) : data ? (
                <ul className={CARD_ROWS}>
                    {data.accounts.map((a) => (
                        <AiRow key={a.id} account={a} href={`${page}?cuenta=${a.id}`} />
                    ))}
                    <li>
                        <Link to={page} className={cn(CARD_ROW, CARD_ROW_LINK)}>
                            <span className="igr:min-w-0 igr:flex-1">
                                <span className="igr:block igr:text-support igr:font-medium">{t('comments.ai.how')}</span>
                                <span className="igr:block igr:text-caption igr:text-muted-foreground">{voiceLine(t, data.style)}</span>
                            </span>
                            <ChevronRight className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                        </Link>
                    </li>
                </ul>
            ) : blockedByError(query) ? (
                <p className="igr:px-4 igr:pb-4 igr:text-support igr:text-muted-foreground igr:sm:px-5">{t('comments.ai.loadFailed')}</p>
            ) : (
                <div className="igr:space-y-2 igr:px-4 igr:pb-4 igr:sm:px-5" aria-busy>
                    <Skeleton className="igr:h-4 igr:w-40" />
                    <Skeleton className="igr:h-4 igr:w-56" />
                </div>
            )}
        </Card>
    );
}

function AiRow({ account, href }: { account: PageAccount; href: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageWorkspace');
    const { settings, stats, name } = account;
    const lines = aiSummary(settings);
    const done = stats.public + stats.private + stats.hidden;

    return (
        <li className="igr:space-y-2 igr:px-4 igr:py-3 igr:sm:px-5" data-testid="ai-card">
            <div className="igr:flex igr:items-center igr:gap-2">
                <NetworkIcon network={account.network} />
                <span className="igr:min-w-0 igr:flex-1 igr:truncate igr:text-support igr:font-medium">{name}</span>
                {settings.enabled ? <Badge variant="success">{t('comments.ai.on')}</Badge> : <span className="igr:text-caption igr:text-muted-foreground">{t('comments.ai.off')}</span>}
                <Button asChild size="sm" variant="ghost" className="igr:-mr-2 igr:text-primary">
                    <Link to={href} aria-label={t(canManage ? 'comments.ai.configureOf' : 'comments.ai.viewOf', { name })}>
                        {t(canManage ? 'comments.ai.configure' : 'comments.ai.view')}
                    </Link>
                </Button>
            </div>
            {account.active ? null : <p className="igr:text-caption igr:text-warning">{t('comments.ai.account.broken')}</p>}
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
            {done > 0 || stats.review > 0 ? (
                <p className="igr:text-caption igr:text-muted-foreground igr:tabular-nums">
                    {done > 0
                        ? t('comments.ai.stats', {
                              days: stats.days,
                              public: formatNumber(stats.public, workspace.locale),
                              private: formatNumber(stats.private, workspace.locale),
                              hidden: formatNumber(stats.hidden, workspace.locale),
                          })
                        : null}
                    {done > 0 && stats.review > 0 ? ' · ' : null}
                    {stats.review > 0 ? (
                        <Link to={`/w/${workspace.id}/comentarios?estado=review&cuenta=${account.id}`} className={cn('igr:font-medium igr:text-primary igr:hover:underline', TOUCH_LINE)}>
                            {t('comments.ai.waiting', { count: stats.review })}
                        </Link>
                    ) : null}
                </p>
            ) : null}
        </li>
    );
}
