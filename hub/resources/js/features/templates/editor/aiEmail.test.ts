import { describe, expect, it } from 'vitest';
import i18n from '@/lib/i18n';
import { BLANK_EMAIL_MJML } from '../content';
import { type AiEmailSection, AI_LINKS, aiBriefBody, aiCategory, aiEmailBody, aiSectionMjml, aiSubjectLine, aiText, withBodyContent } from './aiEmail';
import type { BlockContext } from './blocks';

/*
 * «Crear con IA» del editor de correo (modulos.md M08, 0.63.0): el hub solo escribe los textos; aquí se arma el MJML con
 * las piezas de los bloques. Se revisa el MJML (mjml-browser no corre en Node): que nada de la IA llegue como HTML o
 * Liquid, que los botones vayan solo a la tienda, a WhatsApp o a agendar, y que el pie sea el que corresponde.
 */

const t = (key: string, opts?: Record<string, unknown>): string => (opts ? i18n.t(key, opts) : i18n.t(key));
const ctx: BlockContext = { brand: '#4f46e5', onBrand: '#ffffff', origin: 'https://growth.test', t };
const NAME = '{{ contacto.nombre }}';
const IF = '{% if contacto.nombre != "" %}';
const END = '{% endif %}';

describe('aiText', () => {
    it('escapa el HTML y quita las llaves de lo que escribió la IA', () => {
        expect(aiText('<b>Hola</b> & {{ tienda.url }} {% raw %}')).toBe('&lt;b&gt;Hola&lt;/b&gt; &amp;  tienda.url  % raw %');
    });

    it('pone el nombre solo si la persona lo tiene', () => {
        expect(aiText(`Hola ${NAME}, llegó lo nuevo`)).toBe(`Hola${IF} ${NAME}${END}, llegó lo nuevo`);
        expect(aiText(`Hola, ${NAME}.`)).toBe(`Hola${IF}, ${NAME}${END}.`);
        expect(aiText(`${NAME}, mira esto`)).toBe(`${IF}${NAME}, ${END}mira esto`);
        expect(aiText(`¡${NAME}, volvió!`)).toBe(`¡${IF}${NAME}, ${END}volvió!`);
        // Con otros espacios dentro de las llaves también.
        expect(aiText('Hola {{contacto.nombre}}')).toBe(`Hola${IF} ${NAME}${END}`);
    });

    it('vuelve los párrafos saltos de línea del correo', () => {
        expect(aiText('Uno\n\nDos\nTres')).toBe('Uno<br><br>Dos<br>Tres');
        // Un párrafo que empieza con el nombre no deja «Gracias., te esperamos».
        expect(aiText(`Gracias.\n\n${NAME}, te esperamos`)).toBe(`Gracias.<br><br>${IF}${NAME}, ${END}te esperamos`);
    });

    it('en el asunto no escapa ni deja saltos de línea', () => {
        expect(aiText(`Hola ${NAME}: 20 % & más\nhoy`, true)).toBe(`Hola${IF} ${NAME}${END}: 20 % & más hoy`);
        expect(aiSubjectLine({ subject: ` ${NAME}, llegó tu pedido `, preheader: 'Mira {{ tienda.url }}' })).toEqual({
            subject: `${IF}${NAME}, ${END}llegó tu pedido`,
            preheader: 'Mira  tienda.url',
        });
    });
});

describe('el pedido', () => {
    it('pide el objetivo y manda vacíos como null', () => {
        expect(aiBriefBody({ goal: ' a ', offer: '', audience: '', kind: 'promo' }, 'marketing')).toBeNull();
        expect(aiBriefBody({ goal: ' Vender la colección ', offer: ' 20 % ', audience: '  ', kind: 'news' }, 'marketing')).toEqual({
            goal: 'Vender la colección',
            offer: '20 %',
            audience: null,
            kind: 'news',
            category: 'marketing',
        });
    });

    it('un correo transaccional o de utilidad solo informa', () => {
        expect(aiCategory('marketing')).toBe('marketing');
        expect(aiCategory('utility')).toBe('utility');
        expect(aiCategory('transactional')).toBe('utility');
    });
});

describe('el correo armado', () => {
    const sections: AiEmailSection[] = [
        { type: 'hero', title: 'Llegó el invierno', text: `Hola ${NAME}, mira lo nuevo`, button: { label: 'Ver la colección', link: 'store' } },
        { type: 'text', title: null, text: 'Uno\n\nDos' },
        { type: 'features', title: 'Por qué', items: [{ title: 'Envío', text: 'A todo el país' }, { title: '', text: 'Pago contra entrega' }] },
        { type: 'image_text', title: 'Abrigos', text: 'Para el frío', button: { label: 'Escríbenos', link: 'whatsapp' } },
        { type: 'faq', title: null, items: [{ q: '¿Cuándo llega?', a: 'En 3 días' }] },
        { type: 'products', title: '', source: 'para_ti' },
        { type: 'products', title: 'En oferta <hoy>', source: 'en_oferta' },
        { type: 'coupon', title: 'Tu regalo', text: 'Úsalo esta semana' },
        { type: 'book', title: 'Agenda', text: 'Elige tu hora', button: { label: 'Reservar', link: 'store' } },
        { type: 'whatsapp', text: '¿Dudas?', label: 'Escríbenos' },
        { type: 'button', button: { label: '<a href="https://malo.test">x</a>', link: 'store' } },
        { type: 'signature', text: 'Un abrazo,\nEl equipo' },
    ];
    const marketing = aiEmailBody(sections, ctx, 'marketing');

    it('lleva el logo arriba y el pie legal con la baja en marketing', () => {
        expect(marketing.startsWith('<mj-section')).toBe(true);
        expect(marketing).toContain('{{ tienda.logo }}');
        expect(marketing).toContain('{{ enlaces.baja }}');
        expect(marketing).toContain('{{ enlaces.preferencias }}');
    });

    it('un correo que solo informa no lleva la baja, pero sí el negocio', () => {
        const info = aiEmailBody([{ type: 'text', title: null, text: 'Tu cita es el martes' }], ctx, 'utility');
        expect(info).not.toContain('enlaces.baja');
        expect(info).toContain('{{ tienda.nombre }}');
        expect(info).toContain('{{ tienda.direccion }}');
    });

    it('los botones van solo a la tienda, a WhatsApp o a agendar', () => {
        const hrefs = [...marketing.matchAll(/<mj-button href="([^"]*)"/g)].map((m) => m[1]);
        expect(hrefs.length).toBeGreaterThan(0);
        for (const href of hrefs) expect([...Object.values(AI_LINKS)], href).toContain(href);
        expect(marketing).not.toContain('<a href="https://malo.test"');
        expect(marketing).toContain('&lt;a href="https://malo.test"&gt;x&lt;/a&gt;');
    });

    it('agendar siempre lleva a agendar, aunque la IA diga otra cosa', () => {
        const book = aiSectionMjml({ type: 'book', title: 'Agenda', text: '', button: { label: 'Reservar', link: 'store' } }, ctx);
        expect(book).toContain(`href="${AI_LINKS.book}"`);
        expect(book).toContain('>Reservar</mj-button>');
        const plain = aiSectionMjml({ type: 'book', title: 'Agenda', text: '', button: null }, ctx);
        expect(plain).toContain(`>${t('templates.blockCopy.bookCta')}</mj-button>`);
    });

    it('los productos salen de la lista que eligió la IA', () => {
        expect(marketing).toContain('{% for p in recomendaciones.para_ti limit: 3 %}');
        expect(marketing).toContain(t('templates.blockCopy.carouselTitle.para_ti'));
        expect(marketing).toContain('{% for p in catalogo.en_oferta limit: 3 %}');
        expect(marketing).toContain('En oferta &lt;hoy&gt;');
    });

    it('el cupón muestra el código de la persona', () => {
        expect(marketing).toContain('{{ cupon.codigo }}');
        expect(marketing).toContain('Tu regalo');
    });

    it('WhatsApp es un botón de verdad, con su verde', () => {
        const wa = aiSectionMjml({ type: 'whatsapp', text: '¿Dudas?', label: 'Escríbenos' }, ctx);
        expect(wa).toContain(`<mj-button href="${AI_LINKS.whatsapp}"`);
        expect(wa).toContain('background-color="#25D366"');
    });

    it('usa el color de la marca y el estilo del correo', () => {
        expect(marketing).toContain('background-color="#4f46e5"');
        const dark = aiSectionMjml({ type: 'text', title: 'Hola', text: 'Texto' }, { ...ctx, theme: { paper: '#111111', ink: '#fafafa', muted: '#a1a1aa', line: '#27272a', soft: '#18181b', radius: 0 } });
        expect(dark).toContain('background-color="#111111"');
        expect(dark).toContain('color="#fafafa"');
    });

    it('sin título ni texto no deja piezas vacías', () => {
        const hero = aiSectionMjml({ type: 'hero', title: '', text: '', button: null }, ctx);
        expect(hero).not.toContain('<mj-text');
        expect(hero).not.toContain('<mj-button');
    });
});

describe('withBodyContent', () => {
    const doc = `<mjml><mj-head><mj-attributes><mj-all font-family="Georgia" /></mj-attributes></mj-head><mj-body background-color="#000000" width="640px"><mj-section><mj-column><mj-text>Viejo</mj-text></mj-column></mj-section></mj-body></mjml>`;

    it('cambia solo el contenido y deja la cabecera y el fondo', () => {
        const out = withBodyContent(doc, '<mj-section>Nuevo $& $1</mj-section>');
        expect(out).toContain('<mj-all font-family="Georgia" />');
        expect(out).toContain('<mj-body background-color="#000000" width="640px"><mj-section>Nuevo $& $1</mj-section></mj-body></mjml>');
        expect(out).not.toContain('Viejo');
    });

    it('sin cuerpo usa el del correo en blanco', () => {
        const out = withBodyContent('', '<mj-section>Nuevo</mj-section>');
        expect(out).toContain('<mj-head>');
        expect(out).toContain('<mj-section>Nuevo</mj-section></mj-body>');
        expect(out).not.toContain('Escribe aquí tu mensaje');
        expect(withBodyContent(BLANK_EMAIL_MJML, 'X')).toContain('width="600px">X</mj-body>');
    });
});
