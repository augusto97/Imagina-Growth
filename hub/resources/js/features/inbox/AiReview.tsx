import { Pencil, RefreshCw, Send, ShieldAlert, ShieldCheck, X } from 'lucide-react';
import { type ReactNode, useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Chip } from '@/components/ui/chip';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { AI_REVIEW_ID, dueLabel, reviewText, topicLabel } from './aiReview';
import { useAiReviewActions } from './aiReviewApi';
import { sendReviewToComposer, useReviewText } from './chatBus';
import { WithFiles } from './LibraryFiles';
import { SendsIn } from './SendsIn';
import { sendPlan } from './textParts';
import type { AiReview, ConversationDetail, ConversationSummary } from './types';
import { restOf } from './unsent';

/*
 * Aprobar las respuestas en temas delicados (0.22.0, docs/diseno/acciones-revisor.md §2): la tarjeta arriba del editor,
 * lo que el editor hace al editarla, la marca de la lista y el filtro. Módulo aparte (como `ChatPremium.tsx`, 0.19.0)
 * para que `ChatPane`, `Composer` y la lista no crezcan.
 */

/** La hora de ahora, que avanza sola cada `ms` (para «vence en N min»). */
function useNow(ms: number): Date {
    const [now, setNow] = useState(() => new Date());
    useEffect(() => {
        const id = window.setInterval(() => setNow(new Date()), ms);
        return () => window.clearInterval(id);
    }, [ms]);
    return now;
}

/** El tema en palabras: los de fábrica por su texto y los propios por su título. */
function useTopic(review: Pick<AiReview, 'topic' | 'topic_title'>): string {
    const { t } = useTranslation();
    const label = topicLabel(review);
    return t(label.key, { name: label.name });
}

/** «La IA preparó esta respuesta · Reembolso · vence en 12 min», con aprobar, editar, descartar y, si quedó vieja, pedir otra. */
export function AiReviewCard({ c }: { c: ConversationDetail }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const actions = useAiReviewActions(workspace.id, c.id);
    const now = useNow(30_000);
    const review = c.ai_review ?? null;
    const topic = useTopic(review ?? { topic: '', topic_title: null });
    if (!review) return null;
    const text = reviewText(c);
    const plan = sendPlan(text ?? '', c.account);
    const due = dueLabel(review.due_at, now);
    const busy = actions.approve.isPending || actions.discard.isPending || actions.regenerate.isPending;
    const fail = (e: unknown) => toast.error(errorMessage(e, t));

    const approve = () =>
        actions.approve.mutate(undefined, {
            onSuccess: (r) => (r?.stale ? toast.info(t('inbox.review.staleAfterApprove')) : toast.success(t('inbox.review.approved'))),
            onError: fail,
        });
    const discard = () => actions.discard.mutate(undefined, { onSuccess: () => toast.success(t('inbox.review.discarded')), onError: fail });
    const regenerate = () => actions.regenerate.mutate(undefined, { onSuccess: () => toast.info(t('inbox.review.regenerating')), onError: fail });
    const edit = () => {
        if (text !== null && !sendReviewToComposer(c.id, text)) toast.error(t('inbox.review.noComposer'));
    };

    return (
        <section id={AI_REVIEW_ID} tabIndex={-1} aria-label={t('inbox.review.regionLabel')} className="igr:border-t igr:bg-card igr:px-3 igr:pt-3 igr:outline-none igr:md:px-4">
            <div className="igr:rounded-xl igr:border igr:border-warning-line igr:bg-warning-soft igr:p-3">
                <p className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-1.5 igr:gap-y-0.5 igr:text-caption igr:font-medium igr:text-foreground">
                    <ShieldCheck className="igr:size-3.5 igr:shrink-0 igr:text-warning-icon" aria-hidden />
                    <span>{t('inbox.review.title')}</span>
                    <span aria-hidden>·</span>
                    <span>{topic}</span>
                    {due.key !== 'noDue' ? (
                        <>
                            <span aria-hidden>·</span>
                            <span className={cn('igr:tabular-nums', due.key !== 'due' && 'igr:text-warning')}>{t(`inbox.review.${due.key}`, { count: due.count })}</span>
                        </>
                    ) : null}
                </p>
                {text !== null ? (
                    <p className="igr:mt-1.5 igr:max-h-40 igr:overflow-y-auto igr:text-support igr:break-words igr:whitespace-pre-wrap igr:text-foreground">{text}</p>
                ) : (
                    <p className="igr:mt-1.5 igr:text-caption igr:text-muted-foreground">{t('inbox.review.noText')}</p>
                )}
                <WithFiles files={review.files} className="igr:mt-2" />
                <SendsIn plan={plan} className="igr:mt-1.5 igr:block" />
                {review.stale ? (
                    <p role="status" className="igr:mt-2 igr:flex igr:items-start igr:gap-1.5 igr:rounded-lg igr:bg-card/80 igr:px-2.5 igr:py-1.5 igr:text-support igr:text-foreground">
                        <ShieldAlert className="igr:mt-0.5 igr:size-3.5 igr:shrink-0 igr:text-warning-icon" aria-hidden />
                        <span>
                            <span className="igr:font-medium">{t('inbox.review.staleTitle')}</span> {t('inbox.review.staleBody')}
                        </span>
                    </p>
                ) : null}
                <div className="igr:mt-2 igr:flex igr:flex-wrap igr:gap-1.5">
                    {review.stale ? (
                        <Button size="sm" className="igr:pointer-coarse:h-10" loading={actions.regenerate.isPending} disabled={busy} onClick={regenerate}>
                            <RefreshCw aria-hidden />
                            {t('inbox.review.regenerate')}
                        </Button>
                    ) : null}
                    <Button size="sm" className="igr:pointer-coarse:h-10" variant={review.stale ? 'outline' : 'default'} loading={actions.approve.isPending} disabled={busy || text === null || plan.over > 0} onClick={approve}>
                        <Send aria-hidden />
                        {t('inbox.review.approve')}
                    </Button>
                    <Button size="sm" className="igr:pointer-coarse:h-10" variant="outline" disabled={busy || text === null} onClick={edit}>
                        <Pencil aria-hidden />
                        {t('inbox.review.edit')}
                    </Button>
                    <Button size="sm" className="igr:pointer-coarse:h-10" variant="ghost" loading={actions.discard.isPending} disabled={busy} onClick={discard}>
                        <X aria-hidden />
                        {t('inbox.review.discard')}
                    </Button>
                </div>
            </div>
        </section>
    );
}

/**
 * Lo que hace el editor con una respuesta que espera aprobación: «Editar» la pone en el editor y, al enviarla, se aprueba
 * con ese texto (cuenta como aprobada con cambios). `submit` devuelve true si se encargó del envío.
 */
export function useComposerReview(c: ConversationDetail, editor: { setText: (text: string) => void; focus: () => void }): { banner: ReactNode; submit: (text: string, done: () => void) => boolean } {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const actions = useAiReviewActions(workspace.id, c.id);
    const turn = c.ai_review?.turn ?? null;
    const [editing, setEditing] = useState<string | null>(null);
    useReviewText(c.id, (text) => {
        if (turn === null) return;
        editor.setText(text);
        editor.focus();
        setEditing(turn);
    });
    // Si la revisión se resolvió (o cambió de turno), el editor vuelve a ser el de siempre.
    const active = editing !== null && editing === turn;

    const submit = (text: string, done: () => void): boolean => {
        if (!active) return false;
        actions.approve.mutate(text, {
            onSuccess: (r) => {
                setEditing(null);
                done();
                if (r?.stale) toast.info(t('inbox.review.staleAfterApprove'));
                else toast.success(t('inbox.review.approvedEdited'));
            },
            onError: (e) => {
                // Alcanzó a salir una parte (0.85.0): en la caja queda lo que faltó.
                const rest = restOf(e);
                if (rest !== null) editor.setText(rest);
                toast.error(errorMessage(e, t));
            },
        });
        return true;
    };

    const banner = active ? (
        <div role="status" className="igr:mb-2 igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-1 igr:rounded-lg igr:bg-warning-soft igr:px-3 igr:py-2 igr:text-support igr:text-foreground">
            <Pencil className="igr:size-3.5 igr:shrink-0 igr:text-warning-icon" aria-hidden />
            <span className="igr:min-w-0 igr:flex-1">
                <span className="igr:font-medium">{t('inbox.review.editingTitle')}</span> {t('inbox.review.editingBody')}
            </span>
            <Button
                size="sm"
                variant="ghost"
                className="igr:h-7 igr:pointer-coarse:h-10"
                onClick={() => {
                    // El texto se queda en el editor y sale como un mensaje aparte; la tarjeta sigue esperando.
                    setEditing(null);
                    editor.focus();
                }}
            >
                {t('inbox.review.editingCancel')}
            </Button>
        </div>
    ) : null;

    return { banner, submit };
}

/** La marca de la lista: el chat tiene una respuesta esperando tu aprobación. */
export function ReviewRowMarker({ c }: { c: Pick<ConversationSummary, 'ai_review'> }) {
    const { t } = useTranslation();
    if (!c.ai_review) return null;
    return <ShieldAlert className="igr:size-3.5 igr:shrink-0 igr:text-warning-icon" role="img" aria-label={t('inbox.review.rowMarker')} />;
}

/** El filtro «Esperan tu aprobación»: se ve si hay alguna esperando (o si ya está puesto). */
export function ReviewFilterChip({ active, count, onChange }: { active: boolean; count: number; onChange: (active: boolean) => void }) {
    const { t } = useTranslation();
    if (!active && count === 0) return null;
    return (
        <div>
            <Chip pressed={active} icon={ShieldAlert} count={count > 0 ? count : undefined} onClick={() => onChange(!active)} className={cn(!active && 'igr:border-warning-line')}>
                {t('inbox.review.filter')}
            </Chip>
        </div>
    );
}
