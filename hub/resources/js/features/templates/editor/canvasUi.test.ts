import { describe, expect, it } from 'vitest';
import { EDITOR_TABS, EMAIL_DEVICES, canvasStart, deviceCommand, deviceFromName, droppedRecently, tabOnSelect, withBodyWidth, withHead } from './canvasUi';
import { STYLE_LABELS, TRAIT_LABELS, withEditorSpanish } from './grapesEs';

describe('tamaños del lienzo del correo', () => {
    it('el escritorio va a lo ancho y el celular a 375 px, por debajo del corte de columnas del MJML', () => {
        const [desktop, mobile] = EMAIL_DEVICES;
        expect(desktop.width).toBe('');
        expect(mobile.width).toBe('375px');
        expect(parseInt(mobile.width, 10)).toBeLessThan(480);
    });

    it('usa los nombres de los comandos del plugin de MJML', () => {
        expect(EMAIL_DEVICES.map((d) => d.name)).toEqual(['Desktop', 'Mobile portrait']);
        expect(deviceCommand('desktop')).toBe('set-device-desktop');
        expect(deviceCommand('mobile')).toBe('set-device-mobile');
    });

    it('lee el tamaño desde el nombre o el id del dispositivo', () => {
        expect(deviceFromName('Mobile portrait')).toBe('mobile');
        expect(deviceFromName('mobilePortrait')).toBe('mobile');
        expect(deviceFromName('Desktop')).toBe('desktop');
        expect(deviceFromName(undefined)).toBe('desktop');
        expect(deviceFromName('Tablet')).toBe('desktop');
    });
});

describe('pestañas del panel', () => {
    it('son bloques, estilo, ajustes y capas, en ese orden', () => {
        expect(EDITOR_TABS).toEqual(['blocks', 'style', 'settings', 'layers']);
    });

    it('al hacer clic en un bloque desde «Bloques» pasa a «Estilo»', () => {
        expect(tabOnSelect('blocks', { justDropped: false })).toBe('style');
    });

    it('al soltar un bloque se queda en «Bloques» para seguir armando', () => {
        expect(tabOnSelect('blocks', { justDropped: true })).toBe('blocks');
    });

    it('en «Ajustes», «Capas» o «Estilo» no cambia', () => {
        expect(tabOnSelect('settings', { justDropped: false })).toBe('settings');
        expect(tabOnSelect('layers', { justDropped: false })).toBe('layers');
        expect(tabOnSelect('style', { justDropped: false })).toBe('style');
    });

    it('cuenta como recién soltado hasta medio segundo después', () => {
        expect(droppedRecently(null, 1000)).toBe(false);
        expect(droppedRecently(1000, 1200)).toBe(true);
        expect(droppedRecently(1000, 1500)).toBe(true);
        expect(droppedRecently(1000, 1501)).toBe(false);
        expect(droppedRecently(2000, 1000)).toBe(false);
    });
});

describe('cabecera del correo en el lienzo', () => {
    const head = '<mj-attributes><mj-section background-color="#ffffff"></mj-section></mj-attributes>';

    it('se la pone al MJML de un bloque', () => {
        expect(withHead('<mjml><mj-body><mj-section></mj-section></mj-body></mjml>', head)).toBe(
            `<mjml><mj-head>${head}</mj-head><mj-body><mj-section></mj-section></mj-body></mjml>`,
        );
        expect(withHead('\n<mjml lang="es"><mj-body></mj-body></mjml>', head)).toBe(`\n<mjml lang="es"><mj-head>${head}</mj-head><mj-body></mj-body></mjml>`);
    });

    it('deja igual el correo que ya trae su cabecera, lo que no es MJML y una cabecera vacía', () => {
        const full = '<mjml><mj-head><mj-title>Hola</mj-title></mj-head><mj-body></mj-body></mjml>';
        expect(withHead(full, head)).toBe(full);
        expect(withHead('<mjml><mj-head/><mj-body></mj-body></mjml>', head)).toBe('<mjml><mj-head/><mj-body></mj-body></mjml>');
        expect(withHead('<div>hola</div>', head)).toBe('<div>hola</div>');
        expect(withHead('<mjml><mj-body></mj-body></mjml>', '  ')).toBe('<mjml><mj-body></mj-body></mjml>');
    });
});

describe('ancho del correo en el lienzo', () => {
    it('se lo pone al cuerpo sin ancho de una columna o un texto', () => {
        expect(withBodyWidth('<mjml><mj-body><mj-column></mj-column></mj-body></mjml>', '700px')).toBe('<mjml><mj-body width="700px"><mj-column></mj-column></mj-body></mjml>');
        expect(withBodyWidth('<mjml><mj-body background-color="#fff"></mj-body></mjml>', '560px')).toBe('<mjml><mj-body width="560px" background-color="#fff"></mj-body></mjml>');
    });

    it('respeta el ancho que ya trae y no toca lo que no es un ancho válido', () => {
        const own = '<mjml><mj-body width="640px"></mj-body></mjml>';
        expect(withBodyWidth(own, '700px')).toBe(own);
        expect(withBodyWidth('<mjml><mj-body></mj-body></mjml>', '100%')).toBe('<mjml><mj-body></mj-body></mjml>');
        expect(withBodyWidth('<div>hola</div>', '600px')).toBe('<div>hola</div>');
    });
});

describe('el editor en español', () => {
    it('agrega lo que GrapesJS y grapesjs-mjml dejan en inglés sin perder lo que ya estaba traducido', () => {
        const es = { styleManager: { sectors: { decorations: 'Decoraciones' }, properties: { display: 'Vista', 'background-url': 'Background url' } }, traitManager: { empty: 'Elige', traits: { labels: { href: 'Vínculo' } } } };
        const merged = withEditorSpanish(es) as { styleManager: { sectors: object; properties: Record<string, string> }; traitManager: { empty: string; traits: { labels: Record<string, string> } } };
        expect(merged.styleManager.sectors).toEqual({ decorations: 'Decoraciones' });
        expect(merged.styleManager.properties.display).toBe('Vista');
        expect(merged.styleManager.properties['background-url']).toBe('Imagen de fondo (enlace)');
        expect(merged.styleManager.properties['padding-top-sub']).toBe('Arriba');
        expect(merged.traitManager.empty).toBe('Elige');
        expect(merged.traitManager.traits.labels.href).toBe('Enlace');
        expect(merged.traitManager.traits.labels['full-width']).toBe('Ocupar todo el ancho');
        expect(es.styleManager.properties['background-url']).toBe('Background url');
    });

    it('ninguna etiqueta queda en inglés ni vacía', () => {
        for (const label of [...Object.values(STYLE_LABELS), ...Object.values(TRAIT_LABELS)]) {
            expect(label.trim()).not.toBe('');
            expect(label).not.toMatch(/\b(Top|Left|Right|Bottom|Width|Style|size|url|align)\b/);
        }
    });
});

describe('con qué abre el lienzo (0.67.0, E1)', () => {
    it('abre con el MJML guardado y, sin MJML, con el correo en blanco; nunca con el proyecto guardado', () => {
        expect(canvasStart('<mjml><mj-body></mj-body></mjml>', 'BLANCO')).toBe('<mjml><mj-body></mj-body></mjml>');
        expect(canvasStart('', 'BLANCO')).toBe('BLANCO');
        expect(canvasStart('   ', 'BLANCO')).toBe('BLANCO');
        expect(canvasStart(null, 'BLANCO')).toBe('BLANCO');
        // La firma no recibe el proyecto: un `editor_state` con `iframe srcdoc` u `onerror` no tiene por dónde entrar.
        expect(canvasStart.length).toBe(2);
    });
});
