import { AlertCircle, AudioLines, CheckCircle2, ChevronDown, Eye, Link2, Loader2, MicOff, ReceiptText, RotateCw } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { useConversationActions } from './api';
import type { ChatMessage, SellInfo } from './types';
import { type UnderstandingView, durationLabel, receiptChip, retryTarget, sellStep, transcriptPreview, transcriptView, visionView, voiceReplyView } from './understanding';

/*
 * Escucha y ve dentro de la burbuja (0.16.0): la transcripción plegable de una nota de voz, «La IA ve: …» de una foto o
 * un PDF con el chip del comprobante (siempre «sin verificar») y, si no se pudo, el motivo con «Transcribir» o «Volver
 * a mirar». Desde la 0.24.0, la respuesta de la IA en nota de voz («La IA respondió con voz» y lo que dijo, plegable) o
 * la línea de que salió por escrito. La lógica está en `understanding.ts`.
 */
export function MediaUnderstood({ m, conversationId }: { m: ChatMessage; conversationId: string }) {
    const transcript = transcriptView(m.transcript);
    const vision = visionView(m.vision);
    if (m.direction !== 'in' || (!transcript && !vision)) return null;
    return (
        <div className="igr:mt-1.5 igr:space-y-1.5">
            {transcript ? <TranscriptBlock view={transcript} m={m} conversationId={conversationId} /> : null}
            {vision ? <VisionBlock view={vision} m={m} conversationId={conversationId} /> : null}
        </div>
    );
}

function TranscriptBlock({ view, m, conversationId }: { view: NonNullable<UnderstandingView>; m: ChatMessage; conversationId: string }) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);
    if (view.state === 'pending') return <Working label={t('inbox.understanding.transcribing')} />;
    if (view.state === 'failed') {
        return <Failed label={t('inbox.understanding.notTranscribed', { reason: t(`inbox.understanding.reasons.${view.reason}`) })} retry={view.retry ? t('inbox.understanding.transcribe') : null} m={m} conversationId={conversationId} />;
    }
    const duration = durationLabel(m.transcript?.duration);
    const preview = transcriptPreview(view.text);
    const long = preview !== view.text;
    return (
        <div className="igr:rounded-lg igr:bg-muted/70 igr:px-2.5 igr:py-1.5 igr:text-[12.5px] igr:leading-5 igr:dark:bg-white/5">
            <button
                type="button"
                onClick={() => setOpen((v) => !v)}
                aria-expanded={open}
                disabled={!long}
                className="igr:flex igr:w-full igr:items-center igr:gap-1.5 igr:rounded-sm igr:text-left igr:text-[11px] igr:font-medium igr:text-muted-foreground igr:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring"
            >
                <AudioLines className="igr:size-3.5 igr:shrink-0 igr:text-primary" aria-hidden />
                <span className="igr:flex-1">
                    {t('inbox.understanding.transcript')}
                    {duration ? <span className="igr:font-normal igr:tabular-nums"> · {duration}</span> : null}
                </span>
                {long ? <ChevronDown className={cn('igr:size-3.5 igr:transition-transform', open && 'igr:rotate-180')} aria-hidden /> : null}
            </button>
            <p className="igr:mt-0.5 igr:whitespace-pre-wrap igr:break-words igr:text-foreground">{open || !long ? view.text : preview}</p>
        </div>
    );
}

function VisionBlock({ view, m, conversationId }: { view: NonNullable<UnderstandingView>; m: ChatMessage; conversationId: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    if (view.state === 'pending') return <Working label={t('inbox.understanding.looking')} />;
    if (view.state === 'failed') {
        return <Failed label={t('inbox.understanding.notSeen', { reason: t(`inbox.understanding.reasons.${view.reason}`) })} retry={view.retry ? t('inbox.understanding.lookAgain') : null} m={m} conversationId={conversationId} />;
    }
    const receipt = receiptChip(m.vision, workspace.currency, workspace.locale);
    return (
        <div className="igr:space-y-1">
            {receipt ? (
                <p
                    className="igr:inline-flex igr:max-w-full igr:flex-wrap igr:items-center igr:gap-1 igr:rounded-full igr:border igr:border-warning/40 igr:bg-warning/10 igr:px-2 igr:py-0.5 igr:text-[11.5px] igr:font-medium igr:text-foreground"
                    title={[receipt.bank, receipt.reference].filter(Boolean).join(' · ') || undefined}
                >
                    <ReceiptText className="igr:size-3.5 igr:text-warning" aria-hidden />
                    {t('inbox.understanding.receipt')}
                    {receipt.amount ? <span className="igr:tabular-nums">· {receipt.amount}</span> : null}
                    <span className="igr:font-normal igr:text-muted-foreground">· {t('inbox.understanding.unverified')}</span>
                </p>
            ) : null}
            <p className="igr:flex igr:items-start igr:gap-1.5 igr:rounded-lg igr:bg-muted/70 igr:px-2.5 igr:py-1.5 igr:text-[12.5px] igr:leading-5 igr:dark:bg-white/5">
                <Eye className="igr:mt-0.5 igr:size-3.5 igr:shrink-0 igr:text-primary" aria-hidden />
                <span className="igr:min-w-0 igr:break-words">
                    <span className="igr:font-medium igr:text-muted-foreground">{t('inbox.understanding.aiSees')} </span>
                    {view.text}
                </span>
            </p>
        </div>
    );
}

function Working({ label }: { label: string }) {
    return (
        <p className="igr:flex igr:items-center igr:gap-1.5 igr:text-[11.5px] igr:text-muted-foreground" role="status">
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
        <p className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-1 igr:text-[11.5px] igr:text-muted-foreground">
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
    return (
        <div className="igr:mt-1.5 igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-1 igr:rounded-lg igr:bg-black/5 igr:px-2 igr:py-1 igr:text-[11px] igr:dark:bg-white/10">
            <span className="igr:inline-flex igr:items-center igr:gap-1 igr:font-medium">
                {paid ? <CheckCircle2 className="igr:size-3.5 igr:text-success" aria-hidden /> : <Link2 className="igr:size-3.5" aria-hidden />}
                {t(`inbox.sell.kind.${sell.kind}`)}
            </span>
            <ol className="igr:flex igr:items-center igr:gap-1" aria-label={t('inbox.sell.progress', { status: t(`inbox.sell.status.${sell.status}`) })}>
                {(['sent', 'opened', 'paid'] as const).map((s, i) => (
                    <li key={s} className={cn('igr:inline-flex igr:items-center igr:gap-1', i > step && 'igr:opacity-45')} aria-current={i === step ? 'step' : undefined}>
                        {i > 0 ? <span className="igr:h-px igr:w-2.5 igr:bg-current igr:opacity-40" aria-hidden /> : null}
                        <span className={cn('igr:size-1.5 igr:rounded-full igr:bg-current', i === step && paid && 'igr:bg-success')} aria-hidden />
                        <span className={cn(i === step && 'igr:font-medium')}>{t(`inbox.sell.status.${s}`)}</span>
                    </li>
                ))}
            </ol>
        </div>
    );
}

/**
 * La respuesta de la IA en nota de voz (0.24.0, docs/diseno/voz.md §2): el reproductor es el adjunto de la burbuja; aquí
 * va «La IA respondió con voz» con su duración y lo que dijo, plegable. Si la voz falló, una línea dice que se envió por
 * escrito y por qué.
 */
export function VoiceReplyNote({ m }: { m: ChatMessage }) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);
    const view = voiceReplyView(m);
    if (!view) return null;
    if (view.kind === 'failed') {
        return (
            <p className="igr:mt-1 igr:flex igr:items-start igr:gap-1 igr:text-[11.5px] igr:opacity-75" data-testid="voice-failed">
                <MicOff className="igr:mt-0.5 igr:size-3.5 igr:shrink-0" aria-hidden />
                <span>
                    {t('inbox.understanding.voice.failed')}
                    <span className="igr:opacity-80"> · {t(`inbox.understanding.voice.reasons.${view.reason}`)}</span>
                </span>
            </p>
        );
    }
    return (
        <div className="igr:mt-1.5 igr:rounded-lg igr:bg-white/60 igr:px-2.5 igr:py-1.5 igr:text-[12.5px] igr:leading-5 igr:dark:bg-white/5" data-testid="voice-reply">
            <button
                type="button"
                onClick={() => setOpen((v) => !v)}
                aria-expanded={open}
                disabled={!view.long}
                className="igr:flex igr:w-full igr:items-center igr:gap-1.5 igr:rounded-sm igr:text-left igr:text-[11px] igr:font-medium igr:text-violet-700 igr:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:dark:text-violet-200"
            >
                <AudioLines className="igr:size-3.5 igr:shrink-0" aria-hidden />
                <span className="igr:min-w-0 igr:flex-1">
                    {t('inbox.understanding.voice.replied')}
                    {view.duration ? <span className="igr:font-normal igr:tabular-nums"> · {view.duration}</span> : null}
                </span>
                {view.long ? <ChevronDown className={cn('igr:size-3.5 igr:transition-transform', open && 'igr:rotate-180')} aria-hidden /> : null}
            </button>
            {view.spoken !== '' ? (
                <p className="igr:mt-0.5 igr:whitespace-pre-wrap igr:break-words igr:text-foreground">
                    <span className="igr:sr-only">{t('inbox.understanding.voice.said')} </span>
                    {open || !view.long ? view.spoken : view.preview}
                </p>
            ) : null}
        </div>
    );
}
