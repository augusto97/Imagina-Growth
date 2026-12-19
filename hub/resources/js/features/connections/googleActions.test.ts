import { describe, expect, it } from 'vitest';
import texts from '@/locales/es-CO/connections.json';
import { actionsFor, type GoogleAction } from './googleActions';

/* Google Ads (0.69.8): cada evento ofrece solo las acciones de conversión del tipo que acepta la Data Manager API. */

const web: GoogleAction = { id: '1', name: 'Compra', category: 'PURCHASE', type: 'WEBPAGE' };
const upload: GoogleAction = { id: '2', name: 'Cliente ganado', category: 'QUALIFIED_LEAD', type: 'UPLOAD_CLICKS' };
const app: GoogleAction = { id: '3', name: 'Instalación', category: 'DOWNLOAD', type: 'GOOGLE_PLAY_DOWNLOAD' };

describe('acciones de conversión de Google por evento', () => {
    it('las compras, los formularios y los clics usan «Sitio web»; el lead ganado, «Importar clics»', () => {
        expect(actionsFor('purchase', [web, upload, app]).options).toEqual([web]);
        expect(actionsFor('lead', [web, upload, app]).options).toEqual([web]);
        expect(actionsFor('contact', [web, upload, app]).options).toEqual([web]);
        expect(actionsFor('lead_won', [web, upload, app]).options).toEqual([upload]);
    });

    it('sin una del tipo, avisa cuál crear; sin el tipo de Google, no esconde nada', () => {
        expect(actionsFor('lead_won', [web, app])).toEqual({ options: [], missing: true });
        const old = [{ id: '1', name: 'Compra', category: null }];
        expect(actionsFor('lead_won', old)).toEqual({ options: old, missing: false });
        expect(actionsFor('purchase', [])).toEqual({ options: [], missing: false });
    });

    it('el aviso dice el menú exacto de Google Ads', () => {
        expect(texts.connections.pick.google.noWebAction).toContain('«Sitio web»');
        expect(texts.connections.pick.google.noImportAction).toContain('«Importar» → «Clics»');
    });
});
