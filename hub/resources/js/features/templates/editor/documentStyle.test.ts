import { describe, expect, it } from 'vitest';
import {
    DOC_DEFAULTS,
    type DocSnapshot,
    type DocStyle,
    WIDTH_MAX,
    WIDTH_MIN,
    clampWidth,
    fontKeyOf,
    fontStack,
    hasEdits,
    linkColorOf,
    linkStyle,
    normalizeColor,
    planDocStyle,
    readDocStyle,
    readableOn,
} from './documentStyle';

/** Un correo como los de los bloques: dos secciones blancas, una tarjeta gris, textos oscuros y grises, un aviso rojo y un botón. */
function snapshot(): DocSnapshot {
    return {
        body: { 'background-color': '#f3f4f6', width: '600px' },
        defaults: {
            'mj-all': { 'font-family': 'Inter, Helvetica, Arial, sans-serif' },
            'mj-text': { padding: '8px 0', color: '#111827' },
            'mj-section': { 'background-color': '#ffffff' },
        },
        link: null,
        nodes: [
            { tag: 'mj-section', attrs: { 'background-color': '#ffffff' } },
            { tag: 'mj-column', attrs: {} },
            { tag: 'mj-text', attrs: { color: '#111827', 'font-size': '24px' } },
            { tag: 'mj-text', attrs: { color: '#111827' } },
            { tag: 'mj-text', attrs: { color: '#6B7280' } },
            { tag: 'mj-button', attrs: { 'background-color': '#111827', color: '#ffffff', 'border-radius': '8px' } },
            { tag: 'mj-section', attrs: { 'background-color': '#F9FAFB' } },
            { tag: 'mj-text', attrs: { color: '#dc2626', 'font-family': 'Georgia, serif' } },
            { tag: 'mj-section', attrs: { 'background-color': '#fff' } },
            { tag: 'mj-text', attrs: { color: '#6b7280', 'font-family': 'Inter, Helvetica, Arial, sans-serif' } },
        ],
    };
}

const change = (patch: Partial<DocStyle>) => {
    const doc = snapshot();
    const from = readDocStyle(doc);
    return { doc, from, edits: planDocStyle(doc, from, { ...from, ...patch }) };
};

describe('estilo del correo: leer', () => {
    it('lee el ancho, los fondos, la letra y los colores más usados', () => {
        expect(readDocStyle(snapshot())).toEqual({
            width: 600,
            backdrop: '#f3f4f6',
            paper: '#ffffff',
            font: 'inter',
            text: '#111827',
            muted: '#6b7280',
            link: DOC_DEFAULTS.link,
            button: '#111827',
            radius: 8,
        });
    });

    it('un correo vacío queda con lo de fábrica', () => {
        const style = readDocStyle({ body: {}, defaults: {}, link: null, nodes: [] });
        expect(style).toEqual({ ...DOC_DEFAULTS, backdrop: '#ffffff' });
    });

    it('reconoce las letras por su primera fuente y deja tal cual las que no conoce', () => {
        expect(fontKeyOf("'Open Sans', Arial")).toBe('open-sans');
        expect(fontKeyOf('georgia, serif')).toBe('georgia');
        expect(fontKeyOf('Comic Sans MS, cursive')).toBe('Comic Sans MS, cursive');
        expect(fontKeyOf('')).toBe('inter');
        expect(fontStack('Comic Sans MS, cursive')).toBe('Comic Sans MS, cursive');
    });

    it('los colores se comparan en minúsculas y con seis cifras', () => {
        expect(normalizeColor('#ABC')).toBe('#aabbcc');
        expect(normalizeColor('rgb(17, 24, 39)')).toBe('#111827');
        expect(normalizeColor('rgba(0,0,0,0)')).toBe('transparent');
        expect(normalizeColor(' #FFFFFF ')).toBe('#ffffff');
    });
});

describe('estilo del correo: cambiar', () => {
    it('sin cambios no hay nada que hacer', () => {
        const doc = snapshot();
        const style = readDocStyle(doc);
        expect(hasEdits(planDocStyle(doc, style, { ...style }))).toBe(false);
    });

    it('el ancho y el fondo de afuera van en el cuerpo, con el ancho dentro de sus límites', () => {
        expect(change({ width: 700, backdrop: '#000000' }).edits.body).toEqual({ width: '700px', 'background-color': '#000000' });
        expect(change({ width: 2000 }).edits.body).toEqual({ width: `${WIDTH_MAX}px` });
        expect(clampWidth(100)).toBe(WIDTH_MIN);
        expect(clampWidth(Number.NaN)).toBe(600);
    });

    it('el fondo del correo cambia las secciones blancas y el de fábrica, no la tarjeta gris', () => {
        const { edits } = change({ paper: '#fffbeb' });
        expect(edits.defaults['mj-section']).toEqual({ 'background-color': '#fffbeb' });
        expect(edits.nodes).toEqual([
            { index: 0, attrs: { 'background-color': '#fffbeb' } },
            { index: 8, attrs: { 'background-color': '#fffbeb' } },
        ]);
    });

    it('el color del texto cambia los textos de ese color y el de fábrica, no el aviso rojo ni los grises', () => {
        const { edits } = change({ text: '#1e3a8a' });
        expect(edits.defaults['mj-text']).toEqual({ color: '#1e3a8a' });
        expect(edits.nodes.map((n) => n.index)).toEqual([2, 3]);
        expect(edits.nodes[0]?.attrs).toEqual({ color: '#1e3a8a' });
    });

    it('el texto secundario cambia solo los grises', () => {
        const { edits } = change({ muted: '#475569' });
        expect(edits.defaults).toEqual({});
        expect(edits.nodes).toEqual([
            { index: 4, attrs: { color: '#475569' } },
            { index: 9, attrs: { color: '#475569' } },
        ]);
    });

    it('si el secundario es el mismo color del texto, no se toca nada por él', () => {
        const doc = snapshot();
        const from = { ...readDocStyle(doc), muted: '#111827' };
        expect(planDocStyle(doc, from, { ...from, muted: '#475569' }).nodes).toEqual([]);
    });

    it('la letra va en el valor de fábrica y en los textos que tenían la de antes; una de Google se carga', () => {
        const { edits } = change({ font: 'poppins' });
        expect(edits.defaults['mj-all']).toEqual({ 'font-family': 'Poppins, Helvetica, Arial, sans-serif' });
        expect(edits.nodes).toEqual([{ index: 9, attrs: { 'font-family': 'Poppins, Helvetica, Arial, sans-serif' } }]);
        expect(edits.webFont?.key).toBe('poppins');
        expect(edits.webFont?.href).toMatch(/^https:\/\/fonts\.googleapis\.com\//);
        expect(change({ font: 'arial' }).edits.webFont).toBeNull();
    });

    it('los botones cambian de color con un texto que se lee, y las esquinas en todos', () => {
        const { edits } = change({ button: '#fde047', radius: 24 });
        expect(edits.defaults['mj-button']).toEqual({ 'background-color': '#fde047', color: '#111827', 'border-radius': '24px' });
        expect(edits.nodes).toEqual([{ index: 5, attrs: { 'background-color': '#fde047', color: '#111827', 'border-radius': '24px' } }]);
        expect(change({ button: '#1d4ed8' }).edits.nodes[0]?.attrs.color).toBe('#ffffff');
    });

    it('el botón de contorno sigue el color nuevo en el texto y en el borde', () => {
        const doc = snapshot();
        doc.nodes.push({ tag: 'mj-button', attrs: { 'background-color': '#ffffff', color: '#111827', border: '2px solid #111827' } });
        const from = readDocStyle(doc);
        const edits = planDocStyle(doc, from, { ...from, button: '#1d4ed8' });
        expect(edits.nodes.at(-1)).toEqual({ index: doc.nodes.length - 1, attrs: { color: '#1d4ed8', border: '2px solid #1d4ed8' } });
    });

    it('el color de los enlaces va en una hoja de estilos que se reconoce al volver a abrir', () => {
        const { edits } = change({ link: '#059669' });
        expect(edits.link).toBe('#059669');
        expect(linkStyle('#059669')).toBe('a{color:#059669}');
        expect(linkColorOf(linkStyle('#059669'))).toBe('#059669');
        expect(linkColorOf('a { color: #ABC; }')).toBe('#aabbcc');
        expect(linkColorOf('.x a{color:red}')).toBeNull();
    });
});

describe('estilo del correo: ayudas', () => {
    it('el texto de un botón: blanco sobre oscuro, oscuro sobre claro', () => {
        expect(readableOn('#111827')).toBe('#ffffff');
        expect(readableOn('#ffffff')).toBe('#111827');
        expect(readableOn('no-es-color')).toBe('#ffffff');
    });
});
