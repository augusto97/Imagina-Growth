import { AlertCircle, AudioLines, CheckCircle2, ChevronDown, Eye, Link2, Loader2, ReceiptText, RotateCw } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { QuoteLink } from '@/features/sales-quotes/QuoteLine';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { useConversationActions } from './api';
import { ReceiptConfirmButton } from './ConfirmPaymentDialog';
import { Marked, useHasMark } from './search/Marked';
import type { ChatMessage, SellInfo } from './types';
import { type UnderstandingView, durationLabel, mediaLost, receiptChip, retryTarget, sellStep, sellSteps, transcriptPreview, transcriptView, visionView } from './understanding';

/*
 * Escucha y ve dentro de la burbuja (0.16.0): la transcripción plegable de una nota de voz, «La IA ve: …» de una foto o
 * un PDF con el chip del comprobante (siempre «sin verificar») y, si no se pudo, el motivo con «Transcribir» o «Volver
 * a mirar». La lógica está en `understanding.ts`.
 */
export function MediaUnderstood({ m, conversationId }: { m: ChatMessage; conversationId: string }) {
    const [now] = useState(() => Date.now());
    // Un archivo que no se guardó ya lo dice su burbuja con «Volver a intentar»: aquí no sigue «mirando» (0.23.4).
    const lost = mediaLost(m, now);
    const transcript = settled(transcriptView(m.transcript), lost);
    const vision = settled(visionView(m.vision), lost);
    if (m.direction !== 'in' || (!transcript && !vision)) return null;
    return (
        <div className="igr:mt-1.5 igr:space-y-1.5">
            {transcript ? <TranscriptBlock view={transcript} m={m} conversationId={conversationId} /> : null}
            {vision ? <VisionBlock view={vision} m={m} conversationId={conversationId} /> : null}
        </div>
    );
}

/** Lo pendiente de un archivo que se perdió no se muestra; lo demás, igual. */
function settled(view: UnderstandingView, lost: boolean): UnderstandingView {
    return lost && view?.state === 'pending' ? null : view;
}

function TranscriptBlock({ view, m, conversationId }: { view: NonNullable<UnderstandingView>; m: ChatMessage; conversationId: string }) {
    const { t } = useTranslation();
    const [picked, setOpen] = useState<boolean | null>(null);
    const full = view.state === 'done' ? view.text : '';
    // Si lo que se busca en el chat está en la parte plegada, se abre (0.88.0).
    const inside = useHasMark(full.slice(Math.max(0, transcriptPreview(full).length - 1)));
    const open = picked ?? inside;
    if (view.state === 'pending') return <Working label={t('inbox.understanding.transcribing')} />;
    if (view.state === 'failed') {
        return <Failed label={t('inbox.understanding.notTranscribed', { reason: t(`inbox.understanding.reasons.${view.reason}`) })} retry={view.retry ? t('inbox.understanding.transcribe') : null} m={m} conversationId={conversationId} />;
    }
    const duration = durationLabel(m.transcript?.duration);
    const preview = transcriptPreview(view.text);
    const long = preview !== view.text;
    return (
        <div className="igr:rounded-lg igr:bg-muted/70 igr:px-2.5 igr:py-1.5 igr:text-support igr:dark:bg-white/5">
            <button
                type="button"
                onClick={() => setOpen(!open)}
                aria-expanded={open}
                disabled={!long}
                className="igr:flex igr:w-full igr:items-center igr:gap-1.5 igr:rounded-sm igr:text-left igr:text-caption igr:font-medium igr:text-muted-foreground igr:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring"
            >
                <AudioLines className="igr:size-3.5 igr:shrink-0 igr:text-ai-icon" aria-hidden />
                <span className="igr:flex-1">
                    {t('inbox.understanding.transcript')}
                    {duration ? <span className="igr:font-normal igr:tabular-nums"> · {duration}</span> : null}
                </span>
                {long ? <ChevronDown className={cn('igr:size-3.5 igr:transition-transform', open && 'igr:rotate-180')} aria-hidden /> : null}
            </button>
            <p className="igr:mt-0.5 igr:whitespace-pre-wrap igr:break-words igr:text-foreground">
                <Marked text={open || !long ? view.text : preview} />
            </p>
        </div>
    );
}

function VisionBlock({ view, m, conversationId }: { view: NonNullable<UnderstandingView>; m: ChatMessage; conversationId: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    // El banco y la referencia van en el título del chip; si es lo que se busca, a la vista (0.88.0).
    const detail = [m.vision?.receipt?.bank, m.vision?.receipt?.reference].filter(Boolean).join(' · ');
    const detailed = useHasMark(detail);
    if (view.state === 'pending') return <Working label={t('inbox.understanding.looking')} />;
    if (view.state === 'failed') {
        return <Failed label={t('inbox.understanding.notSeen', { reason: t(`inbox.understanding.reasons.${view.reason}`) })} retry={view.retry ? t('inbox.understanding.lookAgain') : null} m={m} conversationId={conversationId} />;
    }
    const receipt = receiptChip(m.vision, workspace.currency, workspace.locale);
    return (
        <div className="igr:space-y-1">
            {receipt ? (
                <p
                    className="igr:inline-flex igr:max-w-full igr:flex-wrap igr:items-center igr:gap-1 igr:rounded-full igr:border igr:border-warning-line igr:bg-warning-soft igr:px-2 igr:py-0.5 igr:text-caption igr:font-medium igr:text-foreground"
                    title={detail || undefined}
                >
                    <ReceiptText className="igr:size-3.5 igr:text-warning-icon" aria-hidden />
                    {t('inbox.understanding.receipt')}
                    {receipt.amount ? (
                        <span className="igr:tabular-nums">
                            · <Marked text={receipt.amount} />
                        </span>
                    ) : null}
                    {detailed ? (
                        <span className="igr:break-words">
                            · <Marked text={detail} />
                        </span>
                    ) : null}
                    <span className="igr:font-normal igr:text-muted-foreground">· {t('inbox.understanding.unverified')}</span>
                </p>
            ) : null}
            {receipt ? (
                <ReceiptConfirmButton
                    conversationId={conversationId}
                    messageId={m.id}
                    direction={m.direction}
                    label={[receipt.amount, receipt.bank].filter(Boolean).join(' · ') || null}
                />
            ) : null}
            <p className="igr:flex igr:items-start igr:gap-1.5 igr:rounded-lg igr:bg-muted/70 igr:px-2.5 igr:py-1.5 igr:text-support igr:dark:bg-white/5">
                <Eye className="igr:mt-0.5 igr:size-3.5 igr:shrink-0 igr:text-ai-icon" aria-hidden />
                <span className="igr:min-w-0 igr:break-words">
                    <span className="igr:font-medium igr:text-muted-foreground">{t('inbox.understanding.aiSees')} </span>
                    <Marked text={view.text} />
                </span>
            </p>
        </div>
    );
}

function Working({ label }: { label: string }) {
    return (
        <p className="igr:flex igr:items-center igr:gap-1.5 igr:text-caption igr:text-muted-foreground" role="status">
            <Loader2 className="igr:size-3.5 igr:animate-spin igr:motion-reduce:animate-none" aria-hidden />
            {label}
        </p>
    );
}

function Failed({ label, retry, m, conversationId }: { label: string; retry: string | null; m: ChatMessage; conversationId: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const actions = useConversationActions(workspace.id, conversationId);
    const target = retryTarget(m);
    return (
        <p className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-1 igr:text-caption igr:text-muted-foreground">
            <span className="igr:inline-flex igr:items-center igr:gap-1">
                <AlertCircle className="igr:size-3.5 igr:shrink-0" aria-hidden />
                {label}
            </span>
            {retry && target ? (
                <button
                    type="button"
                    disabled={actions.understand.isPending}
                    onClick={() => actions.understand.mutate(target, { onError: (e) => toast.error(errorMessage(e, t)) })}
                    className="igr:inline-flex igr:items-center igr:gap-1 igr:rounded-md igr:px-1.5 igr:py-0.5 igr:font-medium igr:text-primary igr:outline-none igr:hover:bg-primary/10 igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:disabled:opacity-60"
                >
                    <RotateCw className={cn('igr:size-3', actions.understand.isPending && 'igr:animate-spin igr:motion-reduce:animate-none')} aria-hidden />
                    {retry}
                </button>
            ) : null}
        </p>
    );
}

/**
 * Un enlace para comprar o pagar que salió por el chat (0.16.0): qué es y en qué va, enviado → lo abrió → pagado, como
 * tres pasos dentro de la burbuja.
 */
export function SellBadge({ sell }: { sell: SellInfo }) {
    const { t } = useTranslation();
    const step = sellStep(sell);
    const paid = sell.status === 'paid';
    // Una cotización (0.92.0) habla en femenino, tiene un paso más y se abre desde aquí.
    const words = sell.kind === 'quote' ? 'inbox.sell.quoteStatus' : 'inbox.sell.status';
    const canOpen = useCan('useLeads') && sell.quote !== undefined;
    return (
        <div className="igr:mt-1.5 igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-1 igr:rounded-lg igr:bg-black/5 igr:px-2 igr:py-1 igr:text-caption igr:dark:bg-white/10">
            <span className="igr:inline-flex igr:items-center igr:gap-1 igr:font-medium">
                {paid ? <CheckCircle2 className="igr:size-3.5 igr:text-success-icon" aria-hidden /> : <Link2 className="igr:size-3.5" aria-hidden />}
                {canOpen ? (
                    <QuoteLink quote={{ id: sell.quote ?? '' }} label={t('inbox.sell.open')} className="igr:underline igr:underline-offset-2">
                        {t(`inbox.sell.kind.${sell.kind}`)}
                    </QuoteLink>
                ) : (
                    t(`inbox.sell.kind.${sell.kind}`)
                )}
            </span>
            <ol className="igr:flex igr:flex-wrap igr:items-center igr:gap-1" aria-label={t('inbox.sell.progress', { status: t(`${words}.${sell.status}`) })}>
                {sellSteps(sell).map((s, i, all) => (
                    <li key={s} className={cn('igr:inline-flex igr:items-center igr:gap-1', i > step && 'igr:opacity-45')} aria-current={i === step ? 'step' : undefined}>
                        <span className={cn('igr:size-1.5 igr:rounded-full igr:bg-current', i === step && paid && 'igr:bg-success-icon')} aria-hidden />
                        <span className={cn(i === step && 'igr:font-medium')}>{t(`${words}.${s}`)}</span>
                        {/* Va con el de antes: si no caben en una línea, la segunda empieza por un paso y no por una raya. */}
                        {i < all.length - 1 ? <span className="igr:h-px igr:w-2.5 igr:bg-current igr:opacity-40" aria-hidden /> : null}
                    </li>
                ))}
            </ol>
        </div>
    );
}
