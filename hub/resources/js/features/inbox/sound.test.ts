import { afterEach, beforeEach, expect, it, vi } from 'vitest';

/* El sonido de un aviso con la app en varias pestañas (0.84.0, auditoría C30): suena en una. */
let notes: string[] = [];

/** Una pestaña: su propio módulo y su propio audio; el turno (`navigator.locks`) es de todo el navegador. */
async function tab(name: string, state: AudioContextState = 'running') {
    vi.resetModules();
    class Audio {
        currentTime = 0;
        destination = {};
        state = state;
        resume = () => (state === 'suspended' ? new Promise<void>(() => undefined) : Promise.resolve());
        createOscillator = () => ({ frequency: {}, connect: (to: unknown) => to, start: () => notes.push(name), stop: () => undefined });
        createGain = () => ({ gain: { setValueAtTime: () => undefined, exponentialRampToValueAtTime: () => undefined }, connect: () => undefined });
    }
    vi.stubGlobal('AudioContext', Audio);
    const { chimeOnce } = await import('./sound');
    // El contexto se crea con el primer sonido: aquí, con el de esta pestaña.
    (await import('./sound')).audio();
    return chimeOnce;
}

const held = new Set<string>();
const locks = {
    request: async (name: string, _: unknown, run: (lock: object | null) => Promise<void>) => {
        if (held.has(name)) return run(null);
        held.add(name);
        try {
            await run({});
        } finally {
            held.delete(name);
        }
    },
};

beforeEach(() => {
    vi.useFakeTimers();
    notes = [];
    held.clear();
    Object.defineProperty(navigator, 'locks', { configurable: true, value: locks });
});
afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
    Reflect.deleteProperty(navigator, 'locks');
});

it('con tres pestañas suena en una, y vuelve a sonar con el siguiente mensaje', async () => {
    const [a, b, c] = [await tab('a'), await tab('b'), await tab('c')];
    void Promise.all([a('message', 'ws_1'), b('message', 'ws_1'), c('message', 'ws_1')]);
    await vi.advanceTimersByTimeAsync(100);
    expect(notes).toEqual(['a', 'a']); // dos notas
    await vi.advanceTimersByTimeAsync(2_000);
    void b('message', 'ws_1');
    await vi.advanceTimersByTimeAsync(100);
    expect(notes).toEqual(['a', 'a', 'b', 'b']);
});

it('un chat que la IA pasa suena aunque acabe de sonar un mensaje, y otro negocio también', async () => {
    const [a, b] = [await tab('a'), await tab('b')];
    void a('message', 'ws_1');
    void a('handoff', 'ws_1');
    void b('message', 'ws_2');
    await vi.advanceTimersByTimeAsync(100);
    expect(notes).toEqual(['a', 'a', 'a', 'a', 'a', 'b', 'b']);
});

it('una pestaña que nadie ha tocado no puede sonar: no le quita el turno a la que sí', async () => {
    const [quiet, used] = [await tab('quiet', 'suspended'), await tab('used')];
    void quiet('message', 'ws_1');
    await vi.advanceTimersByTimeAsync(50);
    void used('message', 'ws_1');
    await vi.advanceTimersByTimeAsync(1_000);
    expect(notes).toEqual(['used', 'used']);
});

it('sin tiempo real cada pestaña se entera hasta 30 segundos después: tampoco repite', async () => {
    const [a, b] = [await tab('a'), await tab('b')];
    void a('message', 'ws_1', true);
    await vi.advanceTimersByTimeAsync(20_000);
    void b('message', 'ws_1', true);
    await vi.advanceTimersByTimeAsync(100);
    expect(notes).toEqual(['a', 'a']);
});

it('en un navegador sin turnos suena, como antes', async () => {
    Reflect.deleteProperty(navigator, 'locks');
    const a = await tab('a');
    void a('message', 'ws_1');
    await vi.advanceTimersByTimeAsync(100);
    expect(notes).toEqual(['a', 'a']);
});
