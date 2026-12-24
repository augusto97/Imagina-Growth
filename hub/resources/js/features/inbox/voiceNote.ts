import { isOggOpus, webmOpusToOgg } from './oggOpus';
import type { InboxUpload } from './types';

/**
 * Notas de voz (0.37.0): una persona del equipo graba su voz en el editor de la bandeja y sale como nota de voz. Sin IA:
 * se graba el micrófono tal cual. Lógica pura y probada; lo que toca el micrófono está en `VoiceRecorder.tsx`.
 */

/** Lo más largo que se graba (10 minutos; a 32 kbps son unos 2,4 MB, lejos de los 16 MB de WhatsApp). */
export const VOICE_MAX_SECONDS = 600;
/** Lo más corto que se manda: un toque sin querer no sale. */
export const VOICE_MIN_MS = 800;
/** Calidad de la voz (Opus a 32 kbps se oye claro y pesa poco). */
export const VOICE_BITRATE = 32_000;
/** Barras del medidor de volumen mientras se graba. */
export const VOICE_BARS = 28;

export type VoiceContainer = 'ogg' | 'webm' | 'mp4';

/**
 * Lo que puede grabar el navegador, en orden: Ogg con Opus (Firefox) tal cual, WebM con Opus (Chrome, Edge, Safari
 * reciente) se pasa a Ogg en el navegador, y MP4 (Safari de antes) sale como un audio, no como nota de voz.
 */
export const RECORDER_TYPES: readonly { mime: string; container: VoiceContainer }[] = [
    { mime: 'audio/ogg;codecs=opus', container: 'ogg' },
    { mime: 'audio/webm;codecs=opus', container: 'webm' },
    { mime: 'audio/mp4;codecs=mp4a.40.2', container: 'mp4' },
    { mime: 'audio/mp4', container: 'mp4' },
];

export function recorderType(isSupported: ((mime: string) => boolean) | undefined): { mime: string; container: VoiceContainer } | null {
    if (!isSupported) return null;
    return RECORDER_TYPES.find((t) => safely(() => isSupported(t.mime))) ?? null;
}

function safely(fn: () => boolean): boolean {
    try {
        return fn();
    } catch {
        return false;
    }
}

/** Lo mínimo del navegador para grabar: contexto seguro (HTTPS), micrófono y MediaRecorder con un tipo útil. */
export interface VoiceBrowser {
    secure: boolean;
    microphone: boolean;
    recorder: ((mime: string) => boolean) | undefined;
}

export function browserVoice(win: Window | undefined = typeof window === 'undefined' ? undefined : window): VoiceBrowser {
    const recorder = win && 'MediaRecorder' in win ? (win.MediaRecorder as typeof MediaRecorder) : undefined;
    // Sin HTTPS el navegador no trae `mediaDevices`, aunque el tipo diga que siempre está.
    const devices = win?.navigator.mediaDevices;
    return {
        secure: win?.isSecureContext ?? false,
        microphone: typeof devices?.getUserMedia === 'function',
        recorder: recorder && typeof recorder.isTypeSupported === 'function' ? (m: string) => recorder.isTypeSupported(m) : undefined,
    };
}

/**
 * Por qué no se puede grabar ahora (null = sí se puede): `note` en una nota interna (no se ofrece), `window` cuando ya no
 * sale un texto libre (pasaron 24 h: en WhatsApp, solo plantillas), `channel` si el canal no recibe audios (Instagram, el chat de la web, correo),
 * `busy` con un archivo esperando o subiendo, y `browser` si el navegador no deja grabar aquí.
 */
export type VoiceBlocked = 'note' | 'window' | 'channel' | 'busy' | 'browser';

export function voiceBlocked(input: { note: boolean; open: boolean; mediaTypes: readonly InboxUpload['kind'][]; busy: boolean; browser: VoiceBrowser }): VoiceBlocked | null {
    if (input.note) return 'note';
    if (!input.mediaTypes.includes('audio')) return 'channel';
    if (!input.open) return 'window';
    if (!input.browser.secure || !input.browser.microphone || recorderType(input.browser.recorder) === null) return 'browser';
    if (input.busy) return 'busy';
    return null;
}

/** «nota-de-voz-2026-12-13-1530.ogg» con la hora local de quien graba. */
export function voiceFileName(container: VoiceContainer, at: Date): string {
    const pad = (n: number) => String(n).padStart(2, '0');
    const stamp = `${at.getFullYear()}-${pad(at.getMonth() + 1)}-${pad(at.getDate())}-${pad(at.getHours())}${pad(at.getMinutes())}`;
    return `nota-de-voz-${stamp}.${container === 'mp4' ? 'm4a' : 'ogg'}`;
}

/**
 * El archivo listo para subir: Ogg con Opus (`voice` = sale como nota de voz) o, si el navegador solo graba MP4, un
 * audio `audio/mp4`. Lanza `VoiceRemuxError` si el WebM no se puede pasar a Ogg.
 */
export function voiceFile(bytes: Uint8Array, container: VoiceContainer, at: Date): { file: File; voice: boolean } {
    const name = voiceFileName(container, at);
    if (container === 'mp4') return { file: new File([bytes as BlobPart], name, { type: 'audio/mp4' }), voice: false };
    const ogg = container === 'webm' ? webmOpusToOgg(bytes) : bytes;
    return { file: new File([ogg as BlobPart], name, { type: 'audio/ogg' }), voice: isOggOpus(ogg) };
}

/** «0:07», «1:05», «10:00». */
export function voiceClock(ms: number): string {
    const total = Math.max(0, Math.floor(ms / 1000));
    return `${Math.floor(total / 60)}:${String(total % 60).padStart(2, '0')}`;
}

/** El volumen de un instante (0 a 1) con las muestras del analizador (bytes centrados en 128). */
export function voiceLevel(samples: Uint8Array): number {
    if (samples.length === 0) return 0;
    let sum = 0;
    for (const s of samples) {
        const v = (s - 128) / 128;
        sum += v * v;
    }
    // La voz normal queda en ~0,05–0,3 de RMS: se estira para que se vea.
    return Math.min(1, Math.sqrt(sum / samples.length) * 4);
}

/** Las últimas `VOICE_BARS` medidas para dibujar las barras. */
export function pushLevel(levels: readonly number[], level: number): number[] {
    const next = [...levels, Math.max(0, Math.min(1, level))];
    return next.length > VOICE_BARS ? next.slice(next.length - VOICE_BARS) : next;
}

/** El motivo, en una clave de `inbox.voice.errors.*`, de por qué no abrió el micrófono. */
export function micErrorKey(error: unknown): 'denied' | 'missing' | 'busy' | 'failed' {
    const name = typeof error === 'object' && error !== null && 'name' in error ? String(error.name) : '';
    if (name === 'NotAllowedError' || name === 'SecurityError' || name === 'PermissionDeniedError') return 'denied';
    if (name === 'NotFoundError' || name === 'OverconstrainedError' || name === 'DevicesNotFoundError') return 'missing';
    if (name === 'NotReadableError' || name === 'AbortError' || name === 'TrackStartError') return 'busy';
    return 'failed';
}

/**
 * Cómo se manda lo que está listo: un audio no lleva pie en WhatsApp, así que si se escribió algo sale **después**, como
 * un texto aparte (antes se perdía). Una foto, un PDF o un video sí llevan el texto como pie.
 */
export function mediaSendPlan(kind: InboxUpload['kind'], text: string): { caption: string | undefined; after: string | null } {
    const value = text.trim();
    if (value === '') return { caption: undefined, after: null };
    return kind === 'audio' ? { caption: undefined, after: value } : { caption: value, after: null };
}
