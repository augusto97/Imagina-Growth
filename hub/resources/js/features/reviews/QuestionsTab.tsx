import { ArrowDown, ArrowUp, Eye, EyeOff, MessageCircleQuestion, MessagesSquare, Pencil, Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { EmptyState, ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { blockedByError } from '@/lib/staleQuery';
import { useProductQuestionActions, useProductQuestions } from './api';
import { moveQuestion } from './qa';
import { QuestionDialog, Thumb } from './QuestionDialog';
import { OldPlugin } from './SettingsTab';
import type { ProductQuestion, ProductQuestionGroup, ProductQuestionsResponse } from './types';

/**
 * Reseñas → Preguntas (0.56.0, modulos.md M15): las preguntas frecuentes de cada ficha. Salen del chat («Guardar como
 * pregunta de un producto») o se escriben aquí; las publicadas van a la pestaña «Preguntas frecuentes» del producto en la
 * tienda (plugin 0.1.19) y el agente con IA las usa al hablar del producto.
 */
export function QuestionsTab() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageMarketing');
    const list = useProductQuestions(workspace.id);
    const [creating, setCreating] = useState(false);
    if (blockedByError(list)) return <ErrorState error={list.error} onRetry={() => void list.refetch()} />;
    if (list.isPending) return <Skeleton className="igr:h-80" />;
    const { data, meta } = list.data;

    return (
        <div className="igr:space-y-4">
            <StaleLine query={list} />
            <Notices meta={meta} />
            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-3">
                <p className="igr:max-w-2xl igr:text-support igr:text-muted-foreground">{t('reviews.questions.intro')}</p>
                {canManage ? (
                    <Button size="sm" onClick={() => setCreating(true)}>
                        <Plus aria-hidden />
                        {t('reviews.questions.new')}
                    </Button>
                ) : null}
            </div>
            {data.length === 0 ? (
                <EmptyState
                    icon={MessageCircleQuestion}
                    title={t('reviews.questions.empty.title')}
                    description={t('reviews.questions.empty.description')}
                    steps={[t('reviews.questions.empty.step1'), t('reviews.questions.empty.step2'), t('reviews.questions.empty.step3')]}
                />
            ) : (
                data.map((g) => <ProductCard key={g.product.id} group={g} meta={meta} />)
            )}
            {creating ? <QuestionDialog open={creating} onOpenChange={setCreating} aiAvailable={meta.ai_available} /> : null}
        </div>
    );
}

function Notices({ meta }: { meta: ProductQuestionsResponse['meta'] }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageMarketing');
    return (
        <>
            {!meta.enabled ? (
                <Callout tone="info" title={t('reviews.questions.off.title')}>
                    <p>
                        {t('reviews.questions.off.body')}{' '}
                        {canManage ? (
                            <Link className="igr:font-medium igr:underline" to={`/w/${workspace.id}/resenas?tab=ajustes`}>
                                {t('reviews.questions.off.link')}
                            </Link>
                        ) : null}
                    </p>
                </Callout>
            ) : null}
            <OldPlugin plugin={meta.plugin} body="reviews.questions.pluginBody" />
        </>
    );
}

function ProductCard({ group, meta }: { group: ProductQuestionGroup; meta: ProductQuestionsResponse['meta'] }) {
    const { t } = useTranslation();
    const p = group.product;
    return (
        <Card className="igr:p-4">
            <div className="igr:flex igr:items-center igr:gap-3">
                <Thumb src={p.image} />
                <div className="igr:min-w-0 igr:flex-1">
                    <p className="igr:truncate igr:text-body igr:font-semibold">{p.name}</p>
                    <p className="igr:text-caption igr:text-muted-foreground">
                        {t('reviews.questions.publishedOf', { count: group.published, max: meta.limits.items })}
                        {p.deleted ? ` · ${t('reviews.questions.productGone')}` : null}
                    </p>
                </div>
                {p.url ? (
                    <Button size="sm" variant="ghost" asChild>
                        <a href={p.url} target="_blank" rel="noopener noreferrer">
                            {t('reviews.questions.viewProduct')}
                        </a>
                    </Button>
                ) : null}
            </div>
            <ol className="igr:mt-3 igr:divide-y igr:rounded-lg igr:border">
                {group.questions.map((q, i) => (
                    <QuestionRow key={q.id} q={q} index={i} list={group.questions} productId={p.id} aiAvailable={meta.ai_available} />
                ))}
            </ol>
        </Card>
    );
}

function QuestionRow({ q, index, list, productId, aiAvailable }: { q: ProductQuestion; index: number; list: ProductQuestion[]; productId: string; aiAvailable: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageMarketing');
    const actions = useProductQuestionActions(workspace.id);
    const [editing, setEditing] = useState(false);
    const [deleting, setDeleting] = useState(false);
    const fail = (e: unknown) => toast.error(errorMessage(e, t));
    const move = (delta: -1 | 1) => actions.reorder.mutate({ product_id: productId, ids: moveQuestion(list, index, delta) }, { onError: fail });
    const setStatus = (status: 'published' | 'hidden') =>
        actions.update.mutate({ id: q.id, status }, { onSuccess: () => toast.success(t(`reviews.questions.done.${status}`)), onError: fail });

    return (
        <li className="igr:flex igr:flex-wrap igr:items-start igr:gap-3 igr:p-3">
            <div className="igr:min-w-0 igr:flex-1">
                <p className="igr:text-support igr:font-medium">{q.question}</p>
                {q.answer ? <p className="igr:mt-0.5 igr:text-support igr:whitespace-pre-wrap igr:text-muted-foreground">{q.answer}</p> : <p className="igr:mt-0.5 igr:text-caption igr:italic igr:text-muted-foreground">{t('reviews.questions.noAnswer')}</p>}
                <div className="igr:mt-1.5 igr:flex igr:flex-wrap igr:items-center igr:gap-1.5">
                    <Badge variant={q.status === 'published' ? 'success' : q.status === 'draft' ? 'secondary' : 'outline'}>{t(`reviews.questions.status.${q.status}`)}</Badge>
                    {q.source === 'chat' ? (
                        q.conversation_id ? (
                            <Link className="igr:inline-flex igr:items-center igr:gap-1 igr:text-caption igr:text-muted-foreground igr:hover:underline" to={`/w/${workspace.id}/bandeja/${q.conversation_id}`}>
                                <MessagesSquare className="igr:size-3" aria-hidden />
                                {t('reviews.questions.fromChat')}
                            </Link>
                        ) : (
                            <span className="igr:text-caption igr:text-muted-foreground">{t('reviews.questions.fromChat')}</span>
                        )
                    ) : null}
                </div>
            </div>
            {canManage ? (
                <div className="igr:flex igr:items-center igr:gap-0.5">
                    <Button size="icon" variant="ghost" disabled={index === 0 || actions.reorder.isPending} aria-label={t('reviews.questions.moveUp')} onClick={() => move(-1)}>
                        <ArrowUp aria-hidden />
                    </Button>
                    <Button size="icon" variant="ghost" disabled={index === list.length - 1 || actions.reorder.isPending} aria-label={t('reviews.questions.moveDown')} onClick={() => move(1)}>
                        <ArrowDown aria-hidden />
                    </Button>
                    <Button size="icon" variant="ghost" aria-label={t('reviews.questions.edit')} onClick={() => setEditing(true)}>
                        <Pencil aria-hidden />
                    </Button>
                    {q.status === 'published' ? (
                        <Button size="icon" variant="ghost" aria-label={t('reviews.questions.hide')} title={t('reviews.questions.hide')} onClick={() => setStatus('hidden')}>
                            <EyeOff aria-hidden />
                        </Button>
                    ) : (
                        <Button size="icon" variant="ghost" aria-label={t('reviews.questions.publish')} title={t('reviews.questions.publish')} disabled={!q.answer} onClick={() => setStatus('published')}>
                            <Eye aria-hidden />
                        </Button>
                    )}
                    <Button size="icon" variant="ghost" aria-label={t('reviews.questions.delete')} onClick={() => setDeleting(true)}>
                        <Trash2 aria-hidden />
                    </Button>
                </div>
            ) : null}
            {editing ? <QuestionDialog open={editing} onOpenChange={setEditing} editing={q} aiAvailable={aiAvailable} /> : null}
            <ConfirmDialog
                open={deleting}
                onOpenChange={setDeleting}
                tone="danger"
                title={t('reviews.questions.deleteTitle')}
                description={q.status === 'published' ? t('reviews.questions.deletePublished') : t('reviews.questions.deleteDraft')}
                confirmLabel={t('reviews.questions.delete')}
                loading={actions.remove.isPending}
                onConfirm={() => actions.remove.mutate(q.id, { onSuccess: () => setDeleting(false), onError: fail })}
            />
        </li>
    );
}
