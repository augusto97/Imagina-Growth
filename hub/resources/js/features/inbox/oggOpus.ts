/**
 * Notas de voz (0.37.0): WhatsApp muestra como nota de voz solo un audio Ogg con Opus. Chrome, Edge y Safari graban
 * Opus dentro de WebM, así que aquí se pasan los mismos paquetes de audio a un Ogg sin volver a codificarlos: sin
 * pérdida, sin librerías y en el navegador (el hub no necesita ffmpeg). Firefox ya graba en Ogg y no pasa por aquí.
 *
 * Solo lee lo que hace falta del WebM (las pistas y los bloques de los clusters, también los de tamaño desconocido que
 * escribe MediaRecorder) y arma el Ogg de RFC 7845: la cabecera `OpusHead`, `OpusTags` y las páginas de audio con la
 * posición en muestras de 48 kHz contada con la cabecera de cada paquete (RFC 6716 §3.1).
 */

/** El WebM no tiene una pista Opus que se pueda pasar (o vino vacío o cortado). */
export class VoiceRemuxError extends Error {
    constructor(public readonly reason: 'empty' | 'no_opus' | 'lacing' | 'broken') {
        super(`voice_remux_${reason}`);
        this.name = 'VoiceRemuxError';
    }
}

const ID = {
    TrackEntry: 0xae,
    TrackNumber: 0xd7,
    CodecID: 0x86,
    CodecPrivate: 0x63a2,
    Channels: 0x9f,
    CodecDelay: 0x56aa,
    SimpleBlock: 0xa3,
    Block: 0xa1,
} as const;

/** Elementos en los que se entra (sus hijos siguen en orden); el resto se salta por su tamaño. */
const MASTERS = new Set([
    0x18538067, // Segment
    0x1654ae6b, // Tracks
    ID.TrackEntry,
    0xe1, // Audio
    0x1f43b675, // Cluster
    0xa0, // BlockGroup
]);

interface Track {
    number: number;
    codec: string;
    head: Uint8Array | null;
    channels: number;
    delayNs: number;
}

interface Vint {
    value: number;
    length: number;
    unknown: boolean;
}

/** Un ID de EBML (1 a 4 bytes, con el bit marcador incluido). */
function readId(b: Uint8Array, p: number): Vint | null {
    const first = b[p];
    if (first === undefined || first === 0) return null;
    const length = Math.clz32(first) - 23;
    if (length > 4 || p + length > b.length) return null;
    let value = 0;
    for (let i = 0; i < length; i++) value = value * 256 + (b[p + i] ?? 0);
    return { value, length, unknown: false };
}

/** Un tamaño o número de EBML (1 a 8 bytes, sin el bit marcador; todos los bits en 1 = tamaño desconocido). */
function readVint(b: Uint8Array, p: number): Vint | null {
    const first = b[p];
    if (first === undefined || first === 0) return null;
    const length = Math.clz32(first) - 23;
    if (p + length > b.length) return null;
    let value = first & (0xff >> length);
    let ones = value === 0xff >> length;
    for (let i = 1; i < length; i++) {
        const byte = b[p + i] ?? 0;
        value = value * 256 + byte;
        ones = ones && byte === 0xff;
    }
    return { value, length, unknown: ones };
}

function readUint(b: Uint8Array, p: number, size: number): number {
    let value = 0;
    for (let i = 0; i < size; i++) value = value * 256 + (b[p + i] ?? 0);
    return value;
}

/** Muestras (a 48 kHz) de un paquete Opus según su primer byte (TOC, RFC 6716 §3.1). */
export function opusPacketSamples(packet: Uint8Array): number {
    const toc = packet[0];
    if (toc === undefined) return 0;
    const config = toc >> 3;
    const frame = config < 12 ? [480, 960, 1920, 2880][config & 3] : config < 16 ? [480, 960][config & 1] : [120, 240, 480, 960][config & 3];
    const code = toc & 3;
    const count = code === 0 ? 1 : code < 3 ? 2 : (packet[1] ?? 0) & 0x3f;
    return (frame ?? 0) * count;
}

const CRC_TABLE = (() => {
    const table = new Uint32Array(256);
    for (let i = 0; i < 256; i++) {
        let r = i << 24;
        for (let j = 0; j < 8; j++) r = r & 0x80000000 ? (r << 1) ^ 0x04c11db7 : r << 1;
        table[i] = r >>> 0;
    }
    return table;
})();

/** El CRC de una página Ogg (polinomio 0x04C11DB7, sin reflejar, inicio y final en 0). */
export function oggCrc(bytes: Uint8Array): number {
    let crc = 0;
    for (const byte of bytes) crc = ((crc << 8) ^ (CRC_TABLE[((crc >>> 24) ^ byte) & 0xff] ?? 0)) >>> 0;
    return crc;
}

const BOS = 0x02;
const EOS = 0x04;

function oggPage(type: number, granule: number, serial: number, sequence: number, packets: Uint8Array[]): Uint8Array {
    const lacing: number[] = [];
    let bodySize = 0;
    for (const packet of packets) {
        let n = packet.length;
        while (n >= 255) {
            lacing.push(255);
            n -= 255;
        }
        lacing.push(n);
        bodySize += packet.length;
    }
    const page = new Uint8Array(27 + lacing.length + bodySize);
    const view = new DataView(page.buffer);
    page.set([0x4f, 0x67, 0x67, 0x53], 0); // «OggS»
    page[4] = 0;
    page[5] = type;
    view.setUint32(6, granule % 0x100000000, true);
    view.setUint32(10, Math.floor(granule / 0x100000000), true);
    view.setUint32(14, serial, true);
    view.setUint32(18, sequence, true);
    page[26] = lacing.length;
    page.set(lacing, 27);
    let at = 27 + lacing.length;
    for (const packet of packets) {
        page.set(packet, at);
        at += packet.length;
    }
    view.setUint32(22, oggCrc(page), true);
    return page;
}

const ascii = (s: string) => Uint8Array.from(s, (ch) => ch.charCodeAt(0));

/** La cabecera `OpusHead` de la pista (la de Chrome tal cual; si falta, una con sus canales y su retardo). */
function opusHead(track: Track): Uint8Array {
    const head = track.head;
    if (head && head.length >= 19 && String.fromCharCode(...head.subarray(0, 8)) === 'OpusHead') return head;
    const out = new Uint8Array(19);
    const view = new DataView(out.buffer);
    out.set(ascii('OpusHead'), 0);
    out[8] = 1;
    out[9] = Math.min(Math.max(track.channels, 1), 2);
    view.setUint16(10, Math.round((track.delayNs * 48000) / 1e9), true);
    view.setUint32(12, 48000, true);
    return out;
}

function opusTags(): Uint8Array {
    const vendor = ascii('igr');
    const out = new Uint8Array(8 + 4 + vendor.length + 4);
    const view = new DataView(out.buffer);
    out.set(ascii('OpusTags'), 0);
    view.setUint32(8, vendor.length, true);
    out.set(vendor, 12);
    view.setUint32(12 + vendor.length, 0, true);
    return out;
}

/** Los paquetes de audio en orden y la pista Opus de un WebM. */
export function readWebmOpus(b: Uint8Array): { track: Track; packets: Uint8Array[] } {
    const tracks: Track[] = [];
    const blocks: { track: number; data: Uint8Array }[] = [];
    let p = 0;
    while (p < b.length) {
        const id = readId(b, p);
        if (!id) break;
        const size = readVint(b, p + id.length);
        if (!size) break;
        const start = p + id.length + size.length;
        if (MASTERS.has(id.value)) {
            if (id.value === ID.TrackEntry) tracks.push({ number: 0, codec: '', head: null, channels: 1, delayNs: 0 });
            p = start;
            continue;
        }
        if (size.unknown) throw new VoiceRemuxError('broken');
        const end = start + size.value;
        if (end > b.length) break; // el último elemento quedó cortado: se usa lo que llegó completo
        const track = tracks[tracks.length - 1];
        switch (id.value) {
            case ID.TrackNumber:
                if (track) track.number = readUint(b, start, size.value);
                break;
            case ID.CodecID:
                if (track) track.codec = String.fromCharCode(...b.subarray(start, end));
                break;
            case ID.CodecPrivate:
                if (track) track.head = b.slice(start, end);
                break;
            case ID.Channels:
                if (track) track.channels = readUint(b, start, size.value);
                break;
            case ID.CodecDelay:
                if (track) track.delayNs = readUint(b, start, size.value);
                break;
            case ID.SimpleBlock:
            case ID.Block: {
                const number = readVint(b, start);
                if (!number) throw new VoiceRemuxError('broken');
                const flags = b[start + number.length + 2] ?? 0;
                if ((flags & 0x06) !== 0) throw new VoiceRemuxError('lacing');
                blocks.push({ track: number.value, data: b.slice(start + number.length + 3, end) });
                break;
            }
        }
        p = end;
    }
    const track = tracks.find((t) => t.codec === 'A_OPUS');
    if (!track) throw new VoiceRemuxError(tracks.length === 0 && blocks.length === 0 ? 'empty' : 'no_opus');
    const packets = blocks.filter((x) => x.track === track.number && x.data.length > 0).map((x) => x.data);
    if (packets.length === 0) throw new VoiceRemuxError('empty');
    return { track, packets };
}

/** Paquetes por página: unos 50 (un segundo con paquetes de 20 ms) y nunca más de 255 segmentos. */
const PACKETS_PER_PAGE = 50;

/**
 * El mismo audio de un WebM con Opus, en un Ogg con Opus (`audio/ogg; codecs=opus`). Lanza `VoiceRemuxError` si el
 * WebM no trae una pista Opus con audio.
 */
export function webmOpusToOgg(webm: Uint8Array, serial = 0x69677200): Uint8Array {
    const { track, packets } = readWebmOpus(webm);
    const pages: Uint8Array[] = [oggPage(BOS, 0, serial, 0, [opusHead(track)]), oggPage(0, 0, serial, 1, [opusTags()])];
    let granule = 0;
    let group: Uint8Array[] = [];
    let segments = 0;
    const flush = (last: boolean) => {
        pages.push(oggPage(last ? EOS : 0, granule, serial, pages.length, group));
        group = [];
        segments = 0;
    };
    packets.forEach((packet, i) => {
        const need = Math.floor(packet.length / 255) + 1;
        if (group.length > 0 && (group.length >= PACKETS_PER_PAGE || segments + need > 255)) flush(false);
        group.push(packet);
        segments += need;
        granule += opusPacketSamples(packet);
        if (i === packets.length - 1) flush(true);
    });
    const out = new Uint8Array(pages.reduce((n, page) => n + page.length, 0));
    let at = 0;
    for (const page of pages) {
        out.set(page, at);
        at += page.length;
    }
    return out;
}

/** ¿Es un Ogg con Opus? (la primera página trae `OpusHead`). */
export function isOggOpus(bytes: Uint8Array): boolean {
    return bytes.length > 36 && String.fromCharCode(...bytes.subarray(0, 4)) === 'OggS' && String.fromCharCode(...bytes.subarray(28, 36)) === 'OpusHead';
}
