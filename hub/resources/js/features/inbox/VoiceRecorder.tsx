import { Mic, Send, Square, Trash2 } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';

import { Button } from '@/components/ui/button';

import {
    browserVoice,
    micErrorKey,
    pushLevel,
    recorderType,
    VOICE_BARS,
    VOICE_BITRATE,
    VOICE_MAX_SECONDS,
    VOICE_MIN_MS,
    voiceClock,
    voiceFile,
    voiceLevel,
    type VoiceBlocked,
    type VoiceContainer,
} from './voiceNote';

/**
 * Grabar una nota de voz en el editor de la bandeja (0.37.0). Es la voz de quien atiende, grabada con su micrófono: no
 * hay IA ni voz generada. El micrófono pasa por un `AudioContext` a un solo canal (WhatsApp pide la nota de voz en mono)
 * y con un analizador para las barras de volumen; si el navegador no lo deja, se graba el micrófono tal cual.
 */

export type VoiceThen = 'review' | 'send';
export type VoiceError = 'denied' | 'missing' | 'busy' | 'failed' | 'short' | 'convert' | 'browser' | 'limit';
export type VoiceState = 'idle' | 'starting' | 'recording' | 'preparing';

interface Session {
    stream: MediaStream;
    context: AudioContext | null;
    analyser: AnalyserNode | null;
    recorder: MediaRecorder;
    container: VoiceContainer;
    mime: string;
    chunks: Blob[];
    started: number;
    timer: number;
    then: VoiceThen | 'cancel';
}

function release(s: Session) {
    window.clearInterval(s.timer);
    s.stream.getTracks().forEach((track) => track.stop());
    if (s.context && s.context.state !== 'closed') void s.context.close().catch(() => undefined);
}

export function useVoiceRecorder({ onDone, onError }: { onDone: (r: { file: File; voice: boolean; then: VoiceThen }) => void; onError: (key: VoiceError) => void }) {
    const [state, setState] = useState<VoiceState>('idle');
    const [elapsed, setElapsed] = useState(0);
    const [levels, setLevels] = useState<number[]>([]);
    const session = useRef<Session | null>(null);
    const callbacks = useRef({ onDone, onError });
    useEffect(() => {
        callbacks.current = { onDone, onError };
    });

    const complete = useCallback(async (s: Session) => {
        if (session.current !== s) return;
        session.current = null;
        const ms = performance.now() - s.started;
        release(s);
        setLevels([]);
        setElapsed(0);
        if (s.then === 'cancel') {
            setState('idle');
            return;
        }
        if (ms < VOICE_MIN_MS) {
            setState('idle');
            callbacks.current.onError('short');
            return;
        }
        try {
            const bytes = new Uint8Array(await new Blob(s.chunks, { type: s.mime }).arrayBuffer());
            const { file, voice } = voiceFile(bytes, s.container, new Date());
            setState('idle');
            callbacks.current.onDone({ file, voice, then: s.then });
        } catch {
            setState('idle');
            callbacks.current.onError('convert');
        }
    }, []);

    const finish = useCallback(
        (then: VoiceThen | 'cancel') => {
            const s = session.current;
            if (!s) return;
            s.then = then;
            if (then !== 'cancel') setState('preparing');
            if (s.recorder.state !== 'inactive') s.recorder.stop();
            else void complete(s);
        },
        [complete],
    );

    const start = useCallback(async () => {
        if (session.current || state !== 'idle') return;
        const type = recorderType(browserVoice().recorder);
        if (!type) {
            callbacks.current.onError('browser');
            return;
        }
        setState('starting');
        let stream: MediaStream;
        try {
            stream = await navigator.mediaDevices.getUserMedia({ audio: { channelCount: 1, echoCancellation: true, noiseSuppression: true, autoGainControl: true } });
        } catch (e) {
            setState('idle');
            callbacks.current.onError(micErrorKey(e));
            return;
        }
        // Un solo canal y el medidor de volumen; si el contexto de audio no arranca, se graba el micrófono tal cual.
        let context: AudioContext | null = null;
        let analyser: AnalyserNode | null;
        let source: MediaStream = stream;
        try {
            context = new AudioContext();
            if (context.state === 'suspended') await context.resume();
            if (context.state !== 'running') throw new Error('suspended');
            const input = context.createMediaStreamSource(stream);
            const mono = context.createMediaStreamDestination();
            mono.channelCount = 1;
            mono.channelCountMode = 'explicit';
            mono.channelInterpretation = 'speakers';
            analyser = context.createAnalyser();
            analyser.fftSize = 512;
            input.connect(analyser);
            input.connect(mono);
            source = mono.stream;
        } catch {
            if (context) void context.close().catch(() => undefined);
            context = null;
            analyser = null;
        }
        let recorder: MediaRecorder;
        try {
            recorder = new MediaRecorder(source, { mimeType: type.mime, audioBitsPerSecond: VOICE_BITRATE });
        } catch {
            stream.getTracks().forEach((track) => track.stop());
            if (context) void context.close().catch(() => undefined);
            setState('idle');
            callbacks.current.onError('failed');
            return;
        }
        const s: Session = { stream, context, analyser, recorder, container: type.container, mime: type.mime, chunks: [], started: performance.now(), timer: 0, then: 'review' };
        recorder.ondataavailable = (e) => {
            if (e.data.size > 0) s.chunks.push(e.data);
        };
        recorder.onstop = () => void complete(s);
        const samples = new Uint8Array(analyser?.fftSize ?? 0);
        s.timer = window.setInterval(() => {
            const ms = performance.now() - s.started;
            setElapsed(ms);
            if (s.analyser) {
                s.analyser.getByteTimeDomainData(samples);
                setLevels((prev) => pushLevel(prev, voiceLevel(samples)));
            }
            if (ms >= VOICE_MAX_SECONDS * 1000 && session.current === s) {
                callbacks.current.onError('limit');
                finish('review');
            }
        }, 120);
        session.current = s;
        recorder.start(1000);
        setElapsed(0);
        setLevels([]);
        setState('recording');
    }, [complete, finish, state]);

    // Al salir del chat o cerrar el editor, la grabación se descarta y el micrófono se apaga.
    useEffect(
        () => () => {
            const s = session.current;
            if (!s) return;
            s.then = 'cancel';
            session.current = null;
            if (s.recorder.state !== 'inactive') s.recorder.stop();
            release(s);
        },
        [],
    );

    // Escape descarta la grabación.
    useEffect(() => {
        if (state !== 'recording') return;
        const onKey = (e: KeyboardEvent) => {
            if (e.key === 'Escape') finish('cancel');
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [state, finish]);

    return { state, elapsed, levels, start, review: () => finish('review'), send: () => finish('send'), cancel: () => finish('cancel') };
}

/** El micrófono junto a «Enviar»: graba una nota de voz (o dice por qué no se puede). */
export function VoiceButton({ blocked, starting, onStart }: { blocked: VoiceBlocked | null; starting: boolean; onStart: () => void }) {
    const { t } = useTranslation();
    if (blocked === 'note') return null;
    const help = blocked ? t(`inbox.voice.blocked.${blocked}`) : t('inbox.voice.recordHelp');
    return (
        <Button size="icon" variant="ghost" className="igr:size-8 igr:pointer-coarse:size-10" disabled={blocked !== null} loading={starting} onClick={onStart} aria-label={t('inbox.voice.record')} title={help}>
            <Mic aria-hidden />
        </Button>
    );
}

/** Mientras se graba: descartar, el tiempo, el volumen, «Escuchar antes» y «Enviar». */
export function VoiceRecordingBar({
    elapsed,
    levels,
    preparing,
    onCancel,
    onReview,
    onSend,
}: {
    elapsed: number;
    levels: readonly number[];
    preparing: boolean;
    onCancel: () => void;
    onReview: () => void;
    onSend: () => void;
}) {
    const { t } = useTranslation();
    const bars = [...Array.from({ length: Math.max(0, VOICE_BARS - levels.length) }, () => 0), ...levels];
    return (
        <div className="igr:flex igr:min-h-11 igr:items-center igr:gap-2 igr:px-1.5 igr:py-1.5" role="group" aria-label={t('inbox.voice.recording')}>
            <Button size="icon" variant="ghost" className="igr:size-8 igr:text-muted-foreground igr:pointer-coarse:size-10" onClick={onCancel} disabled={preparing} aria-label={t('inbox.voice.cancel')} title={t('inbox.voice.cancelHelp')}>
                <Trash2 aria-hidden />
            </Button>
            <span className={preparing ? 'igr:size-2.5 igr:rounded-full igr:bg-muted-foreground' : 'igr:size-2.5 igr:animate-pulse igr:rounded-full igr:bg-destructive-icon'} aria-hidden />
            <span className="igr:text-support igr:font-medium igr:tabular-nums" aria-live="off">
                {voiceClock(elapsed)}
            </span>
            <span className="igr:sr-only" aria-live="polite">
                {preparing ? t('inbox.voice.preparing') : t('inbox.voice.recording')}
            </span>
            <div className="igr:flex igr:h-6 igr:min-w-0 igr:flex-1 igr:items-center igr:gap-[2px] igr:overflow-hidden" aria-hidden>
                {bars.map((level, i) => (
                    <span key={i} className="igr:w-[3px] igr:shrink-0 igr:rounded-full igr:bg-primary/70" style={{ height: `${Math.max(12, Math.round(level * 100))}%` }} />
                ))}
            </div>
            <span className="igr:hidden igr:text-caption igr:text-muted-foreground igr:sm:inline">{t('inbox.voice.max', { clock: voiceClock(VOICE_MAX_SECONDS * 1000) })}</span>
            <Button size="sm" variant="outline" className="igr:pointer-coarse:h-10" onClick={onReview} disabled={preparing} title={t('inbox.voice.reviewHelp')}>
                <Square aria-hidden />
                <span className="igr:sr-only igr:sm:not-sr-only">{t('inbox.voice.review')}</span>
            </Button>
            <Button size="sm" className="igr:pointer-coarse:h-10" onClick={onSend} loading={preparing}>
                <Send aria-hidden />
                {t('inbox.voice.send')}
            </Button>
        </div>
    );
}
