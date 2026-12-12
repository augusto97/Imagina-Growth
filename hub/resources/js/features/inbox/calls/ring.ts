import { audio } from '../sound';

/*
 * El timbre de una llamada de WhatsApp (0.35.0), con Web Audio y sin archivos, como los sonidos de la bandeja
 * (`sound.ts`): dos pulsos de un acorde suave que se repiten cada 2,5 s hasta que se contesta, se rechaza o deja de sonar.
 * El navegador solo deja sonar después de que la persona tocó la página (`unlockSound`).
 */

const TONES = [523.25, 659.25];
const PULSE = 0.38;
const GAP = 0.16;
export const RING_EVERY_MS = 2500;

function pulse(c: AudioContext, start: number): OscillatorNode[] {
    const gain = c.createGain();
    gain.gain.setValueAtTime(0.0001, start);
    gain.gain.exponentialRampToValueAtTime(0.16, start + 0.02);
    gain.gain.setValueAtTime(0.16, start + PULSE - 0.06);
    gain.gain.exponentialRampToValueAtTime(0.0001, start + PULSE);
    gain.connect(c.destination);
    return TONES.map((frequency) => {
        const osc = c.createOscillator();
        osc.type = 'sine';
        osc.frequency.value = frequency;
        osc.connect(gain);
        osc.start(start);
        osc.stop(start + PULSE + 0.02);
        return osc;
    });
}

/** Empieza a sonar; devuelve cómo pararlo. Sin Web Audio no hace nada. */
export function startRingtone(context: AudioContext | null = audio()): () => void {
    const c = context;
    if (c === null) return () => undefined;
    if (c.state === 'suspended') void c.resume().catch(() => undefined);
    let live: OscillatorNode[] = [];
    const ring = () => {
        const now = c.currentTime + 0.02;
        live = [...pulse(c, now), ...pulse(c, now + PULSE + GAP)];
    };
    ring();
    const timer = window.setInterval(ring, RING_EVERY_MS);
    return () => {
        window.clearInterval(timer);
        for (const osc of live) {
            try {
                osc.stop();
            } catch {
                // Ya había parado.
            }
        }
        live = [];
    };
}
