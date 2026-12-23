/*
 * El sonido de la bandeja (0.9.0), generado con Web Audio (sin archivos): dos notas suaves para un mensaje nuevo y tres,
 * más insistentes, para un chat que la IA pasa a una persona. El navegador solo deja sonar después de que la persona
 * tocó la página: `unlockSound` se llama con el primer clic o tecla. Con la app en varias pestañas suena una (`chimeOnce`).
 */

let context: AudioContext | null = null;

/** El contexto de audio de la bandeja (uno por pestaña); también lo usa el timbre de las llamadas (`calls/ring.ts`). */
export function audio(): AudioContext | null {
    if (typeof window === 'undefined') return null;
    const Ctor: typeof AudioContext | undefined = 'AudioContext' in window ? window.AudioContext : (window as unknown as { webkitAudioContext?: typeof AudioContext }).webkitAudioContext;
    if (Ctor === undefined) return null;
    context ??= new Ctor();
    return context;
}

export function unlockSound(): void {
    const c = audio();
    if (c && c.state === 'suspended') void c.resume().catch(() => undefined);
}

const NOTES = { message: [880, 1318.5], handoff: [784, 987.8, 1174.7] } as const;

/** Cuánto guarda el turno la pestaña que sonó: a las demás el aviso les llega casi a la vez; si solo consultan, cada 30 s. */
const TURN_MS = 2_000;
const POLLING_TURN_MS = 25_000;

const running = (c: AudioContext) => c.state === 'running';

/**
 * El sonido de un aviso, en una sola pestaña (0.84.0; antes sonaba en cada una a la vez). La primera que puede sonar toma el turno del
 * negocio y las demás lo encuentran tomado. Una que nadie ha tocado no puede sonar, así que no lo toma. En un navegador sin
 * `navigator.locks` suena en todas, como antes.
 */
export async function chimeOnce(kind: 'message' | 'handoff', workspace: string, polling = false): Promise<void> {
    const c = audio();
    if (!c) return;
    if (!running(c)) {
        // Si el navegador no la deja sonar, `resume` queda esperando: no se le espera.
        await Promise.race([c.resume().catch(() => undefined), new Promise((done) => setTimeout(done, 200))]);
        if (!running(c)) return;
    }
    if (!('locks' in navigator)) {
        playChime(kind);
        return;
    }
    await navigator.locks
        .request(`igr-chime:${workspace}:${kind}`, { ifAvailable: true }, async (turn) => {
            if (turn === null) return;
            playChime(kind);
            await new Promise((done) => setTimeout(done, polling ? POLLING_TURN_MS : TURN_MS));
        })
        .catch(() => undefined);
}

export function playChime(kind: 'message' | 'handoff'): void {
    const c = audio();
    if (!c) return;
    if (c.state === 'suspended') void c.resume().catch(() => undefined);
    NOTES[kind].forEach((frequency, i) => {
        const start = c.currentTime + i * 0.13;
        const osc = c.createOscillator();
        const gain = c.createGain();
        osc.type = 'sine';
        osc.frequency.value = frequency;
        gain.gain.setValueAtTime(0.0001, start);
        gain.gain.exponentialRampToValueAtTime(kind === 'handoff' ? 0.22 : 0.16, start + 0.015);
        gain.gain.exponentialRampToValueAtTime(0.0001, start + 0.38);
        osc.connect(gain).connect(c.destination);
        osc.start(start);
        osc.stop(start + 0.4);
    });
}
