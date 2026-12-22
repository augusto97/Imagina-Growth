/*
 * Arma `resources/js/features/inbox/emojis.es.json`, el catálogo de emojis del chat, desde los datos de Unicode en español
 * del paquete `emojibase-data` (MIT). No es una dependencia: se baja solo para volver a generarlo cuando salgan nuevos.
 *
 *   npm pack emojibase-data && tar xzf emojibase-data-*.tgz && node scripts/emojis.mjs package
 */
import { readFileSync, writeFileSync } from 'node:fs';
import { resolve } from 'node:path';

const from = resolve(process.argv[2] ?? 'package');
const read = (locale) => JSON.parse(readFileSync(`${from}/${locale}/data.json`, 'utf8'));
const spain = new Map(read('es').map((e) => [e.hexcode, e]));
/** El orden de Unicode; «componentes» (2) son los tonos de piel sueltos. */
const GROUPS = { 0: 'smileys', 1: 'people', 3: 'nature', 4: 'food', 5: 'travel', 6: 'activities', 7: 'objects', 8: 'symbols', 9: 'flags' };
/** Los de la versión siguiente todavía no los dibuja casi ningún celular: la otra persona vería un cuadro vacío. */
const LAST = 17;
const TONES = ['🏻', '🏼', '🏽', '🏾', '🏿'];

/** ¿El tono de piel se pone después del primer carácter? Es lo que hace `withTone`; los demás salen siempre amarillos. */
const toned = (e) => {
    const [first, ...rest] = [...e.emoji];
    const tail = rest[0] === '\uFE0F' ? rest.slice(1) : rest;
    const single = (e.skins ?? []).filter((s) => typeof s.tone === 'number');
    return single.length === 5 && single.every((s) => s.emoji === first + TONES[s.tone - 1] + tail.join(''));
};

const out = {};
let count = 0;
for (const e of read('es-mx').filter((e) => GROUPS[e.group] !== undefined && e.version <= LAST).sort((a, b) => a.order - b.order)) {
    const es = spain.get(e.hexcode);
    const words = [...new Set([...(e.tags ?? []), ...(es?.tags ?? []), es?.label ?? ''])].filter((w) => w !== '' && w !== e.label);
    // emoji | nombre | otras palabras para buscarlo | «t» si admite tono de piel | versión, solo desde la 13 (los equipos viejos no la dibujan)
    (out[GROUPS[e.group]] ??= []).push([e.emoji, e.label, words.join(' '), toned(e) ? 't' : '', e.version >= 13 ? e.version : ''].join('|').replace(/\|+$/, ''));
    count += 1;
}
const file = new URL('../resources/js/features/inbox/emojis.es.json', import.meta.url);
writeFileSync(file, `${JSON.stringify(out, null, 0).replaceAll('","', '",\n"').replaceAll('":["', '":[\n"').replaceAll('"],"', '"\n],\n"')}\n`);
console.log(`${count} emojis`);
