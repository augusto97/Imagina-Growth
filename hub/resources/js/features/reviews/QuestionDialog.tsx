import { Package, Search, Sparkles } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { useDebounced } from '@/hooks/useDebounced';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { useProductQuestionActions, useQaProducts } from './api';
import { QA_LIMITS, qaProblems } from './qa';
import type { ProductQuestion, QaProduct } from './types';

/**
 * Crear o editar una pregunta de la ficha (0.56.0). Lo usan Reseñas → Preguntas y «Guardar como pregunta de un producto»
 * en la bandeja (con `origin`: el chat y el mensaje del cliente). Guardar como borrador lo puede hacer quien atiende el
 * chat; publicar es de quien maneja marketing. «Pulir con IA» la deja lista para la ficha sin datos de la persona.
 */
export function QuestionDialog({
    open,
    onOpenChange,
    product: initialProduct = null,
    question: initialQuestion = '',
    answer: initialAnswer = '',
    editing,
    origin,
    aiAvailable = true,
    onSaved,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    product?: QaProduct | null;
    question?: string;
    answer?: string;
    /** La pregunta que se edita (el producto no cambia). */
    editing?: ProductQuestion;
    /** De qué chat sale (la bandeja). */
    origin?: { conversationId: string; messageId: string };
    /** «Pulir con IA»: lo usa quien atiende el chat o maneja marketing (como la ayuda para redactar de la bandeja). */
    aiAvailable?: boolean;
    onSaved?: (q: ProductQuestion) => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canPublish = useCan('manageMarketing');
    const actions = useProductQuestionActions(workspace.id);
    const [product, setProduct] = useState<QaProduct | null>(initialProduct);
    const [question, setQuestion] = useState(editing?.question ?? initialQuestion);
    const [answer, setAnswer] = useState(editing?.answer ?? initialAnswer);
    const [shown, setShown] = useState<'draft' | 'published' | null>(null);
    const productId = editing?.product_id ?? product?.id ?? null;
    const busy = actions.create.isPending || actions.update.isPending;

    // Editar una publicada la deja publicada: también pide la respuesta.
    const publishing = (status: 'draft' | 'published' | null) => status === 'published' || editing?.status === 'published';
    const save = (status: 'draft' | 'published') => {
        if (qaProblems({ productId, question, answer }, publishing(status)).length > 0) {
            setShown(status);
            return;
        }
        const done = {
            onSuccess: (q: ProductQuestion) => {
                toast.success(t(status === 'published' ? 'reviews.questions.dialog.published' : 'reviews.questions.dialog.saved'));
                onSaved?.(q);
                onOpenChange(false);
            },
            onError: (e: unknown) => toast.error(errorMessage(e, t)),
        };
        const answerText = answer.trim() === '' ? null : answer.trim();
        if (editing) {
            actions.update.mutate({ id: editing.id, question: question.trim(), answer: answerText, ...(status === 'published' ? { status } : {}) }, done);
            return;
        }
        if (!productId) return;
        actions.create.mutate(
            {
                product_id: productId,
                question: question.trim(),
                answer: answerText,
                status,
                ...(origin ? { conversation_id: origin.conversationId, message_id: origin.messageId } : {}),
            },
            done,
        );
    };
    const polish = () =>
        actions.polish.mutate(
            { question, answer, product_id: productId },
            {
                onSuccess: (r) => {
                    setQuestion(r.question.slice(0, QA_LIMITS.question));
                    setAnswer(r.answer.slice(0, QA_LIMITS.answer));
                    toast.success(t('reviews.questions.dialog.polished'));
                },
                onError: (e) => toast.error(errorMessage(e, t)),
            },
        );
    const problems = shown ? qaProblems({ productId, question, answer }, publishing(shown)) : [];
    const problem = (keys: string[]) => {
        const found = problems.find((p) => keys.includes(p));
        return found ? t(`reviews.questions.problems.${found}`, { max: found === 'questionLong' ? QA_LIMITS.question : QA_LIMITS.answer }) : undefined;
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="igr:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{t(editing ? 'reviews.questions.dialog.editTitle' : 'reviews.questions.dialog.title')}</DialogTitle>
                    <DialogDescription>{t(origin ? 'reviews.questions.dialog.fromChat' : 'reviews.questions.dialog.description')}</DialogDescription>
                </DialogHeader>
                <div className="igr:space-y-4">
                    {editing ? null : <ProductPicker value={product} onChange={setProduct} open={open} error={problem(['product'])} />}
                    <div>
                        <Label htmlFor="qa-question">{t('reviews.questions.dialog.question')}</Label>
                        <Textarea id="qa-question" className="igr:mt-1.5" rows={2} value={question} onChange={(e) => setQuestion(e.target.value)} placeholder={t('reviews.questions.dialog.questionPlaceholder')} />
                        <Counter value={question} max={QA_LIMITS.question} />
                        <FieldError message={problem(['question', 'questionLong'])} />
                    </div>
                    <div>
                        <Label htmlFor="qa-answer">{t('reviews.questions.dialog.answer')}</Label>
                        <Textarea id="qa-answer" className="igr:mt-1.5" rows={4} value={answer} onChange={(e) => setAnswer(e.target.value)} placeholder={t('reviews.questions.dialog.answerPlaceholder')} />
                        <Counter value={answer} max={QA_LIMITS.answer} />
                        <FieldError message={problem(['answerLong', 'answerMissing'])} />
                    </div>
                    <p className="igr:text-caption igr:text-muted-foreground">{t('reviews.questions.dialog.privacy')}</p>
                </div>
                <DialogFooter>
                    {aiAvailable ? (
                        <Button variant="outline" className="igr:sm:mr-auto" onClick={polish} loading={actions.polish.isPending} disabled={question.trim() === ''}>
                            <Sparkles aria-hidden />
                            {t('reviews.questions.dialog.polish')}
                        </Button>
                    ) : null}
                    <Button variant={canPublish ? 'outline' : 'default'} onClick={() => save('draft')} disabled={busy}>
                        {editing ? t('common.save') : t('reviews.questions.dialog.saveDraft')}
                    </Button>
                    {canPublish && editing?.status !== 'published' ? (
                        <Button onClick={() => save('published')} loading={busy}>
                            {t('reviews.questions.dialog.publish')}
                        </Button>
                    ) : null}
                </DialogFooter>
                {!canPublish ? <p className="igr:text-caption igr:text-muted-foreground">{t('reviews.questions.dialog.draftOnly')}</p> : null}
            </DialogContent>
        </Dialog>
    );
}

function Counter({ value, max }: { value: string; max: number }) {
    const n = value.trim().length;
    return <p className={cn('igr:mt-1 igr:text-right igr:text-caption igr:tabular-nums', n > max ? 'igr:text-destructive' : 'igr:text-muted-foreground')}>{`${n}/${max}`}</p>;
}

/** Buscar y elegir el producto (los publicados de la tienda, como «Productos» en el chat). */
function ProductPicker({ value, onChange, open, error }: { value: QaProduct | null; onChange: (p: QaProduct | null) => void; open: boolean; error?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [search, setSearch] = useState('');
    const q = useDebounced(search, 300);
    const products = useQaProducts(workspace.id, q, open && value === null);
    if (value) {
        return (
            <div>
                <p className="igr:text-support igr:font-medium">{t('reviews.questions.dialog.product')}</p>
                <div className="igr:mt-1.5 igr:flex igr:items-center igr:gap-2.5 igr:rounded-xl igr:bg-muted/50 igr:p-2">
                    <Thumb src={value.image} />
                    <span className="igr:min-w-0 igr:flex-1 igr:truncate igr:text-support igr:font-medium">{value.name}</span>
                    <Button size="sm" variant="ghost" onClick={() => onChange(null)}>
                        {t('reviews.questions.dialog.changeProduct')}
                    </Button>
                </div>
            </div>
        );
    }
    const rows = products.data?.data ?? [];
    return (
        <div>
            <Label htmlFor="qa-product">{t('reviews.questions.dialog.product')}</Label>
            <div className="igr:relative igr:mt-1.5">
                <Search className="igr:pointer-events-none igr:absolute igr:top-1/2 igr:left-2.5 igr:size-4 igr:-translate-y-1/2 igr:text-muted-foreground" aria-hidden />
                <Input id="qa-product" type="search" className="igr:pl-8" placeholder={t('reviews.questions.dialog.search')} value={search} onChange={(e) => setSearch(e.target.value)} />
            </div>
            <ul className="igr:mt-2 igr:max-h-56 igr:space-y-1 igr:overflow-y-auto" aria-label={t('reviews.questions.dialog.results')}>
                {rows.map((p) => (
                    <li key={p.id}>
                        <button type="button" className="igr:flex igr:w-full igr:items-center igr:gap-2.5 igr:rounded-xl igr:p-2 igr:text-left igr:hover:bg-muted/60" onClick={() => onChange(p)}>
                            <Thumb src={p.image} />
                            <span className="igr:min-w-0 igr:flex-1">
                                <span className="igr:block igr:truncate igr:text-support igr:font-medium">{p.name}</span>
                                <span className="igr:block igr:text-caption igr:text-muted-foreground">{t('reviews.questions.dialog.publishedCount', { count: p.published ?? 0 })}</span>
                            </span>
                        </button>
                    </li>
                ))}
                {products.isSuccess && rows.length === 0 ? <li className="igr:p-2 igr:text-support igr:text-muted-foreground">{t('reviews.questions.dialog.noProducts')}</li> : null}
            </ul>
            <FieldError message={error} />
        </div>
    );
}

export function Thumb({ src }: { src: string | null | undefined }) {
    const [failed, setFailed] = useState<string | null>(null);
    if (!src || failed === src) {
        return (
            <span className="igr:flex igr:size-10 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-lg igr:bg-card igr:text-muted-foreground" aria-hidden>
                <Package className="igr:size-4.5" />
            </span>
        );
    }
    return <img src={src} alt="" className="igr:size-10 igr:shrink-0 igr:rounded-lg igr:bg-card igr:object-cover" loading="lazy" referrerPolicy="no-referrer" onError={() => setFailed(src)} />;
}
