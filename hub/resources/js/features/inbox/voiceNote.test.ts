import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import { isOggOpus, oggCrc, opusPacketSamples, readWebmOpus, VoiceRemuxError, webmOpusToOgg } from './oggOpus';
import {
    browserVoice,
    mediaSendPlan,
    micErrorKey,
    pushLevel,
    recorderType,
    VOICE_BARS,
    voiceBlocked,
    voiceClock,
    voiceFile,
    voiceFileName,
    voiceLevel,
    type VoiceBrowser,
} from './voiceNote';

/* Notas de voz (0.37.0): el WebM con Opus que graba Chrome pasa a Ogg con Opus sin volver a codificar, y la lógica del
 * botón del micrófono. Los archivos de prueba son una grabación real de Chromium (1,5 s) y su paso a Ogg, revisado con
 * ffmpeg (CRC de cada página, mono, 48 kHz, 1,5 s); el hub usa los mismos en `tests/Feature/Inbox/VoiceNoteTest.php`. */

const fixture = (name: string) => new Uint8Array(readFileSync(join(process.cwd(), 'tests/fixtures/voice', name)));
const ascii = (s: string) => Uint8Array.from(s, (ch) => ch.charCodeAt(0));

interface OggPage {
    type: number;
    granule: number;
    serial: number;
    sequence: number;
    crcOk: boolean;
    packets: Uint8Array[];
}

/** Lee las páginas de un Ogg (para revisar lo que arma el remux). */
function oggPages(b: Uint8Array): OggPage[] {
    const pages: OggPage[] = [];
    const view = new DataView(b.buffer, b.byteOffset, b.byteLength);
    let p = 0;
    let carry: number[] = [];
    while (p < b.length) {
        expect(String.fromCharCode(...b.subarray(p, p + 4))).toBe('OggS');
        const count = b[p + 26] ?? 0;
        const lacing = b.subarray(p + 27, p + 27 + count);
        const size = lacing.reduce((n, v) => n + v, 0);
        const page = b.slice(p, p + 27 + count + size);
        const stored = view.getUint32(p + 22, true);
        page.set([0, 0, 0, 0], 22);
        const packets: Uint8Array[] = [];
        let at = p + 27 + count;
        for (const len of lacing) {
            carry.push(...b.subarray(at, at + len));
            at += len;
            if (len < 255) {
                packets.push(Uint8Array.from(carry));
                carry = [];
            }
        }
        pages.push({
            type: b[p + 5] ?? 0,
            granule: view.getUint32(p + 6, true) + view.getUint32(p + 10, true) * 0x100000000,
            serial: view.getUint32(p + 14, true),
            sequence: view.getUint32(p + 18, true),
            crcOk: oggCrc(page) === stored,
            packets,
        });
        p += 27 + count + size;
    }
    return pages;
}

/* Un WebM armado a mano: lo justo para probar lo que no trae la grabación real. */
function vint(n: number, length = 0): number[] {
    const len = length || (n < 0x7f ? 1 : n < 0x3fff ? 2 : n < 0x1fffff ? 3 : 4);
    const out: number[] = [];
    for (let i = len - 1; i >= 0; i--) out.push(Math.floor(n / 256 ** i) & 0xff);
    out[0] = (out[0] ?? 0) | (0x80 >> (len - 1));
    return out;
}
function idBytes(id: number): number[] {
    const out: number[] = [];
    let v = id;
    while (v > 0) {
        out.unshift(v & 0xff);
        v = Math.floor(v / 256);
    }
    return out;
}
function el(id: number, body: number[]): number[] {
    return [...idBytes(id), ...vint(body.length), ...body];
}
/** Un elemento maestro de tamaño desconocido (como los clusters que escribe MediaRecorder). */
function open(id: number): number[] {
    return [...idBytes(id), 0x01, 0xff, 0xff, 0xff, 0xff, 0xff, 0xff, 0xff];
}
function track(opts: { codec?: string; number?: number; head?: number[] | null; channels?: number; delayNs?: number } = {}): number[] {
    const codec = [...ascii(opts.codec ?? 'A_OPUS')];
    const body = [
        ...el(0xd7, [opts.number ?? 1]),
        ...el(0x86, codec),
        ...(opts.head ? el(0x63a2, opts.head) : []),
        ...(opts.delayNs !== undefined ? el(0x56aa, [(opts.delayNs >> 16) & 0xff, (opts.delayNs >> 8) & 0xff, opts.delayNs & 0xff]) : []),
        ...el(0xe1, el(0x9f, [opts.channels ?? 1])),
    ];
    return el(0xae, body);
}
/** Un SimpleBlock de la pista con su paquete; `flags` 0x80 = cuadro clave, 0x02/0x04 = con lacing. */
function block(packet: number[], trackNumber = 1, flags = 0x80): number[] {
    return el(0xa3, [...vint(trackNumber), 0x00, 0x00, flags, ...packet]);
}
function webm(tracks: number[][], blocks: number[][]): Uint8Array {
    const ebmlHeader = el(0x1a45dfa3, el(0x4282, [...ascii('webm')]));
    return Uint8Array.from([...ebmlHeader, ...open(0x18538067), ...el(0x1654ae6b, tracks.flat()), ...open(0x1f43b675), ...el(0xe7, [0]), ...blocks.flat()]);
}
/** Un paquete Opus de 20 ms (TOC: SILK de banda ancha, 20 ms, un cuadro). */
const packet20 = (fill = 1) => [0x48, fill, fill, fill];

describe('el Ogg de la nota de voz', () => {
    it('el CRC es el de Ogg (0x04C11DB7 sin reflejar)', () => {
        expect(oggCrc(ascii('123456789'))).toBe(0x89a1897f);
        expect(oggCrc(new Uint8Array())).toBe(0);
    });

    it('cuenta las muestras de cada paquete con su primer byte', () => {
        expect(opusPacketSamples(Uint8Array.of(0x48))).toBe(960); // SILK, 20 ms
        expect(opusPacketSamples(Uint8Array.of(0xf8))).toBe(960); // CELT FB, 20 ms
        expect(opusPacketSamples(Uint8Array.of(0xe0))).toBe(120); // CELT FB, 2,5 ms
        expect(opusPacketSamples(Uint8Array.of(0x60))).toBe(480); // híbrido, 10 ms
        expect(opusPacketSamples(Uint8Array.of(0x18))).toBe(2880); // SILK, 60 ms
        expect(opusPacketSamples(Uint8Array.of(0xf9))).toBe(1920); // dos cuadros de 20 ms
        expect(opusPacketSamples(Uint8Array.of(0xfb, 0x03))).toBe(2880); // código 3, tres cuadros
        expect(opusPacketSamples(new Uint8Array())).toBe(0);
    });

    it('la grabación de Chrome queda igual al Ogg revisado con ffmpeg', () => {
        const ogg = webmOpusToOgg(fixture('nota.webm'));
        expect(Array.from(ogg)).toEqual(Array.from(fixture('nota.ogg')));
        expect(isOggOpus(ogg)).toBe(true);
    });

    it('las páginas: OpusHead y OpusTags, CRC correcto, la última con fin y la posición en muestras', () => {
        const { packets } = readWebmOpus(fixture('nota.webm'));
        const pages = oggPages(webmOpusToOgg(fixture('nota.webm')));
        expect(pages.every((p) => p.crcOk)).toBe(true);
        expect(pages.map((p) => p.sequence)).toEqual(pages.map((_, i) => i));
        expect(new Set(pages.map((p) => p.serial)).size).toBe(1);

        const [head, tags] = pages;
        expect(head?.type).toBe(0x02);
        expect(String.fromCharCode(...(head?.packets[0]?.subarray(0, 8) ?? []))).toBe('OpusHead');
        expect(head?.packets[0]?.[9]).toBe(1); // mono
        expect(String.fromCharCode(...(tags?.packets[0]?.subarray(0, 8) ?? []))).toBe('OpusTags');

        const audio = pages.slice(2);
        expect(audio.at(-1)?.type).toBe(0x04);
        expect(audio.slice(0, -1).every((p) => p.type === 0)).toBe(true);
        expect(audio.flatMap((p) => p.packets).map((x) => Array.from(x))).toEqual(packets.map((x) => Array.from(x)));
        expect(audio.at(-1)?.granule).toBe(packets.reduce((n, x) => n + opusPacketSamples(x), 0));
        expect(audio.every((p) => p.packets.length <= 50)).toBe(true);
    });

    it('lee clusters de tamaño desconocido y arma OpusHead si el WebM no lo trae', () => {
        const file = webm([track({ head: null, channels: 2, delayNs: 6_500_000 })], Array.from({ length: 120 }, (_, i) => block(packet20(i % 250))));
        const pages = oggPages(webmOpusToOgg(file));
        const head = pages[0]?.packets[0] ?? new Uint8Array();
        expect(String.fromCharCode(...head.subarray(0, 8))).toBe('OpusHead');
        expect(head[9]).toBe(2);
        expect(new DataView(head.buffer).getUint16(10, true)).toBe(312); // 6,5 ms a 48 kHz
        expect(new DataView(head.buffer).getUint32(12, true)).toBe(48000);
        // 120 paquetes de 20 ms: tres páginas de audio (50, 50 y 20) y 2,4 s.
        expect(pages.slice(2).map((p) => p.packets.length)).toEqual([50, 50, 20]);
        expect(pages.at(-1)?.granule).toBe(120 * 960);
        expect(pages.every((p) => p.crcOk)).toBe(true);
    });

    it('un paquete grande se parte en segmentos de 255 sin pasar de 255 por página', () => {
        const big = [0x48, ...Array.from({ length: 600 }, () => 7)];
        const pages = oggPages(webmOpusToOgg(webm([track()], Array.from({ length: 200 }, () => block(big)))));
        const audio = pages.slice(2);
        expect(audio.flatMap((p) => p.packets)).toHaveLength(200);
        expect(audio.every((p) => p.packets.reduce((n, x) => n + Math.floor(x.length / 255) + 1, 0) <= 255)).toBe(true);
        expect(audio.flatMap((p) => p.packets).every((x) => x.length === 601)).toBe(true);
    });

    it('toma solo la pista Opus y deja fuera los bloques de otra pista', () => {
        const file = webm([track({ codec: 'V_VP8', number: 1 }), track({ number: 2 })], [block([9, 9], 1), block(packet20(), 2), block(packet20(), 2)]);
        const { track: t, packets } = readWebmOpus(file);
        expect(t.number).toBe(2);
        expect(packets).toHaveLength(2);
    });

    it('un WebM cortado al final usa lo que llegó completo', () => {
        const file = webm([track()], [block(packet20()), block(packet20())]);
        expect(readWebmOpus(file.subarray(0, file.length - 2)).packets).toHaveLength(1);
    });

    it('dice por qué no se puede: vacío, sin Opus o con lacing', () => {
        const reason = (b: Uint8Array) => {
            try {
                webmOpusToOgg(b);
                return null;
            } catch (e) {
                return e instanceof VoiceRemuxError ? e.reason : 'other';
            }
        };
        expect(reason(new Uint8Array())).toBe('empty');
        expect(reason(webm([track()], []))).toBe('empty');
        expect(reason(webm([track({ codec: 'A_VORBIS' })], [block(packet20())]))).toBe('no_opus');
        expect(reason(webm([track()], [block(packet20(), 1, 0x82)]))).toBe('lacing');
    });

    it('reconoce un Ogg con Opus (y no un Ogg cualquiera ni un MP3)', () => {
        expect(isOggOpus(fixture('nota.ogg'))).toBe(true);
        expect(isOggOpus(fixture('nota.webm'))).toBe(false);
        const vorbis = fixture('nota.ogg').slice();
        vorbis.set(ascii('\x01vorbis\0'), 28);
        expect(isOggOpus(vorbis)).toBe(false);
        expect(isOggOpus(ascii('ID3\x04\0\0\0\0\0\0'))).toBe(false);
    });
});

describe('qué graba el navegador', () => {
    it('prefiere Ogg, después WebM y por último MP4', () => {
        expect(recorderType(() => true)).toEqual({ mime: 'audio/ogg;codecs=opus', container: 'ogg' });
        expect(recorderType((m) => m.startsWith('audio/webm'))).toEqual({ mime: 'audio/webm;codecs=opus', container: 'webm' });
        expect(recorderType((m) => m === 'audio/mp4')).toEqual({ mime: 'audio/mp4', container: 'mp4' });
        expect(recorderType(() => false)).toBeNull();
        expect(recorderType(undefined)).toBeNull();
    });

    it('un navegador que falla al preguntar no rompe el editor', () => {
        expect(
            recorderType((m) => {
                if (m.startsWith('audio/ogg')) throw new Error('no');
                return true;
            }),
        ).toEqual({ mime: 'audio/webm;codecs=opus', container: 'webm' });
    });

    it('sin HTTPS ni micrófono no se ofrece grabar', () => {
        const win = { isSecureContext: false, navigator: {} } as unknown as Window;
        expect(browserVoice(win)).toEqual({ secure: false, microphone: false, recorder: undefined });
        expect(browserVoice(undefined).secure).toBe(false);
        const Recorder = { isTypeSupported: (m: string) => m === 'audio/webm;codecs=opus' };
        const ok = browserVoice({ isSecureContext: true, navigator: { mediaDevices: { getUserMedia: () => Promise.resolve() } }, MediaRecorder: Recorder } as unknown as Window);
        expect(ok.secure && ok.microphone).toBe(true);
        expect(recorderType(ok.recorder)?.container).toBe('webm');
    });
});

describe('cuándo se puede grabar', () => {
    const browser: VoiceBrowser = { secure: true, microphone: true, recorder: (m) => m.startsWith('audio/webm') };
    const base = { note: false, open: true, mediaTypes: ['image', 'audio'] as const, busy: false, browser };

    it('en un chat abierto que recibe audios, sí', () => {
        expect(voiceBlocked(base)).toBeNull();
    });

    it('dice por qué no, en orden', () => {
        expect(voiceBlocked({ ...base, note: true, open: false })).toBe('note');
        expect(voiceBlocked({ ...base, mediaTypes: ['image', 'document'], open: false })).toBe('channel');
        expect(voiceBlocked({ ...base, open: false })).toBe('window');
        expect(voiceBlocked({ ...base, browser: { ...browser, secure: false }, busy: true })).toBe('browser');
        expect(voiceBlocked({ ...base, browser: { ...browser, microphone: false } })).toBe('browser');
        expect(voiceBlocked({ ...base, browser: { ...browser, recorder: () => false } })).toBe('browser');
        expect(voiceBlocked({ ...base, busy: true })).toBe('busy');
    });
});

describe('el archivo de la nota de voz', () => {
    const at = new Date(2026, 11, 13, 9, 5);

    it('se llama con la fecha y la hora de quien graba', () => {
        expect(voiceFileName('webm', at)).toBe('nota-de-voz-2026-12-13-0905.ogg');
        expect(voiceFileName('ogg', at)).toBe('nota-de-voz-2026-12-13-0905.ogg');
        expect(voiceFileName('mp4', at)).toBe('nota-de-voz-2026-12-13-0905.m4a');
    });

    it('lo de Chrome sale como Ogg con Opus y nota de voz', async () => {
        const { file, voice } = voiceFile(fixture('nota.webm'), 'webm', at);
        expect(voice).toBe(true);
        expect(file.type).toBe('audio/ogg');
        expect(file.name).toBe('nota-de-voz-2026-12-13-0905.ogg');
        expect(Array.from(new Uint8Array(await file.arrayBuffer()))).toEqual(Array.from(fixture('nota.ogg')));
    });

    it('lo de Firefox (ya en Ogg) va tal cual', () => {
        const { file, voice } = voiceFile(fixture('nota.ogg'), 'ogg', at);
        expect(voice).toBe(true);
        expect(file.size).toBe(fixture('nota.ogg').length);
    });

    it('lo de Safari de antes (MP4) sale como un audio, no como nota de voz', () => {
        const { file, voice } = voiceFile(ascii('\0\0\0\x18ftypM4A '), 'mp4', at);
        expect(voice).toBe(false);
        expect(file.type).toBe('audio/mp4');
        expect(file.name.endsWith('.m4a')).toBe(true);
    });

    it('un WebM que no se puede pasar avisa', () => {
        expect(() => voiceFile(new Uint8Array([1, 2, 3]), 'webm', at)).toThrow(VoiceRemuxError);
    });
});

describe('mientras se graba', () => {
    it('el reloj', () => {
        expect(voiceClock(0)).toBe('0:00');
        expect(voiceClock(7_900)).toBe('0:07');
        expect(voiceClock(65_000)).toBe('1:05');
        expect(voiceClock(600_000)).toBe('10:00');
        expect(voiceClock(-5)).toBe('0:00');
    });

    it('el volumen: silencio en 0, voz visible y nunca más de 1', () => {
        expect(voiceLevel(new Uint8Array(512).fill(128))).toBe(0);
        expect(voiceLevel(new Uint8Array())).toBe(0);
        const voice = Uint8Array.from({ length: 512 }, (_, i) => 128 + Math.round(20 * Math.sin(i / 4)));
        expect(voiceLevel(voice)).toBeGreaterThan(0.3);
        expect(voiceLevel(voice)).toBeLessThan(1);
        expect(voiceLevel(Uint8Array.from({ length: 512 }, (_, i) => (i % 2 ? 0 : 255)))).toBe(1);
    });

    it('guarda las últimas barras', () => {
        let levels: number[] = [];
        for (let i = 0; i < VOICE_BARS + 5; i++) levels = pushLevel(levels, i / 100);
        expect(levels).toHaveLength(VOICE_BARS);
        expect(levels.at(-1)).toBe((VOICE_BARS + 4) / 100);
        expect(pushLevel([], 3)).toEqual([1]);
        expect(pushLevel([], -1)).toEqual([0]);
    });

    it('el motivo de un micrófono que no abrió', () => {
        expect(micErrorKey(new DOMException('x', 'NotAllowedError'))).toBe('denied');
        expect(micErrorKey({ name: 'SecurityError' })).toBe('denied');
        expect(micErrorKey(new DOMException('x', 'NotFoundError'))).toBe('missing');
        expect(micErrorKey({ name: 'NotReadableError' })).toBe('busy');
        expect(micErrorKey(new Error('x'))).toBe('failed');
        expect(micErrorKey('x')).toBe('failed');
        expect(micErrorKey(null)).toBe('failed');
    });
});

describe('lo escrito con un archivo', () => {
    it('con un audio sale después como texto; con una foto, como pie', () => {
        expect(mediaSendPlan('audio', '  Te explico en el audio  ')).toEqual({ caption: undefined, after: 'Te explico en el audio' });
        expect(mediaSendPlan('image', 'Así quedó')).toEqual({ caption: 'Así quedó', after: null });
        expect(mediaSendPlan('audio', '   ')).toEqual({ caption: undefined, after: null });
        expect(mediaSendPlan('document', '')).toEqual({ caption: undefined, after: null });
    });
});
