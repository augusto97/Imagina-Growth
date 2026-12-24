import { describe, expect, it } from 'vitest';
import { CHAT_SECTIONS, chatOfflineText, chatVars, clamp, deviceChoice, devicesFor, headerVars, hex, iconPath, LAUNCHER_ICONS, launcherOldSites, launcherSettings, readableText, SECTION_STATE, usesNewLauncher } from './launcher';
import type { OnsiteOptions, WidgetContent, WidgetDesign } from './types';

const design = (d: Partial<WidgetDesign> = {}): WidgetDesign => ({ theme: {} as WidgetDesign['theme'], ...d });

describe('launcherSettings', () => {
    it('sin las llaves nuevas da lo de siempre de cada tipo', () => {
        const chat = launcherSettings('web_chat', design());
        expect(chat).toMatchObject({ shape: 'icon', size: 60, shadow: 'medium', icon: 'chat', badge: true, width: 384, height: 640, radius: 20, font: 'site', header: 'gradient', appear: 'load', autoOpen: 'off', autoOpenAfter: 10 });
        const wa = launcherSettings('wa_widget', design());
        expect(wa).toMatchObject({ shape: 'label', size: 56, offsetBottom: 20, offsetSide: 20, appear: 'load' });
    });

    it('ajusta los números a su rango y descarta lo desconocido', () => {
        const s = launcherSettings('web_chat', design({ launcher_size: 200, panel_width: 100, panel_radius: -4, launcher: 'star' as never, launcher_icon: 'nope', font: 'comic', launcher_image_url: 'http://x.co/a.png', appear: 'scroll', appear_after: 500 }));
        expect(s).toMatchObject({ size: 76, width: 320, radius: 0, shape: 'icon', icon: 'chat', font: 'site', image: null, appear: 'scroll', appearAfter: 100 });
        expect(clamp('', { min: 1, max: 9 }, 5)).toBe(5);
        expect(clamp('7.6', { min: 1, max: 9 }, 5)).toBe(8);
        expect(hex('#0d9488')).toBe('#0D9488');
        expect(hex('red')).toBeNull();
    });
});

describe('chatVars', () => {
    it('lo de fábrica no publica nada (el chat se ve igual)', () => {
        expect(chatVars(launcherSettings('web_chat', design()), '#4F46E5')).toEqual({});
    });

    it('como el hub: tamaño, radio, colores legibles, ventana, fuente, cabecera y burbujas', () => {
        const s = launcherSettings('web_chat', design({ launcher: 'rounded', launcher_size: 50, launcher_bg: '#FDE047', launcher_shadow: 'strong', panel_width: 420, panel_height: 600, panel_radius: 8, font: 'serif', header: 'solid', header_color: '#111827', visitor_bubble: '#FDE047', agent_bubble: '#1F2937', mobile_offset_bottom: 90 }));
        const v = chatVars(s, '#4F46E5');
        expect(v['--bs']).toBe('50px');
        expect(v['--br']).toBe('15px');
        expect(v['--lb']).toBe('#FDE047');
        expect(v['--lf']).toBe('#111827');
        expect(v['--sh']).toContain('rgba(0,0,0,.32)');
        expect(v['--obm']).toBe('90px');
        expect([v['--pw'], v['--ph'], v['--pr']]).toEqual(['420px', '600px', '8px']);
        expect(v['--ff']).toContain('Georgia');
        expect([v['--hb'], v['--hf']]).toEqual(['#111827', '#FFFFFF']);
        expect([v['--vb'], v['--vf']]).toEqual(['#FDE047', '#111827']);
        expect([v['--ab'], v['--af']]).toEqual(['#1F2937', '#FFFFFF']);
    });

    it('la cabecera: degradado con el segundo tono, color plano o la del panel', () => {
        expect(headerVars({ header: 'gradient', headerColor: '#1E40AF', headerColor2: null }, '#4F46E5')['--hb']).toBe('linear-gradient(150deg,#1E40AF,#173083)');
        // Un color claro lleva texto oscuro y el segundo tono hacia el blanco.
        expect(headerVars({ header: 'gradient', headerColor: '#0D9488', headerColor2: null }, '#4F46E5')).toEqual({ '--hb': 'linear-gradient(150deg,#0D9488,#4AAFA6)', '--hf': '#111827' });
        expect(headerVars({ header: 'solid', headerColor: null, headerColor2: null }, '#4F46E5')).toEqual({ '--hb': '#4F46E5', '--hf': '#FFFFFF' });
        expect(headerVars({ header: 'plain', headerColor: null, headerColor2: null }, '#4F46E5')).toEqual({ '--hb': 'var(--bg)', '--hf': 'var(--tx)' });
    });

    it('el texto legible prefiere el pedido y cae al gris oscuro o al blanco', () => {
        expect(readableText('#4F46E5', '#FFFFFF')).toBe('#FFFFFF');
        expect(readableText('#FFFFFF', '#FFFFFF')).toBe('#111827');
        expect(readableText('#111827', '#111827')).toBe('#FFFFFF');
    });
});

describe('usesNewLauncher', () => {
    it('solo avisa si se usa algo que pinta el plugin nuevo', () => {
        expect(usesNewLauncher('web_chat', design({ launcher: 'label', offset_bottom: 40 }), {} as WidgetContent)).toBe(false);
        expect(usesNewLauncher('web_chat', design({ launcher_icon: 'help' }))).toBe(true);
        expect(usesNewLauncher('web_chat', design(), { agent_name: 'Sofía' } as WidgetContent)).toBe(true);
        expect(usesNewLauncher('web_chat', design(), { status_hours: true } as WidgetContent)).toBe(true);
        expect(usesNewLauncher('wa_widget', design())).toBe(false);
        expect(usesNewLauncher('wa_widget', design({ offset_bottom: 90 }))).toBe(true);
        expect(usesNewLauncher('wa_widget', design({ launcher: 'icon' }))).toBe(true);
    });

    it('los sitios con el plugin anterior, del widget o todos', () => {
        const options = { web_chat: { old_style_sites: [{ id: 's1', name: 'A', plugin_version: '0.1.20' }] }, wa_button: { old_style_sites: [] } } as unknown as OnsiteOptions;
        expect(launcherOldSites('web_chat', options, null)).toHaveLength(1);
        expect(launcherOldSites('web_chat', options, 's2')).toHaveLength(0);
        expect(launcherOldSites('wa_widget', options, null)).toHaveLength(0);
    });
});

describe('ayudas del editor', () => {
    it('el trazo del ícono viene del hub o de aquí', () => {
        expect(iconPath('help', undefined)).toBe(LAUNCHER_ICONS.help);
        expect(iconPath('help', { web_chat: { icon_paths: { help: 'M0 0' } } } as unknown as OnsiteOptions)).toBe('M0 0');
    });

    it('fuera de horario: el mensaje escrito o el de siempre, con cuándo vuelven', () => {
        expect(chatOfflineText({}, 'mañana a las 8:00')).toBe('Te respondemos mañana a las 8:00');
        expect(chatOfflineText({ offline_text: 'Volvemos {cuando} 👋' }, 'el lunes a las 9:00')).toBe('Volvemos el lunes a las 9:00 👋');
    });

    it('cada parte del editor muestra su momento en la vista previa', () => {
        expect(CHAT_SECTIONS.map((s) => SECTION_STATE[s])).toEqual(['chat_home', 'chat_closed', 'chat_conversation', 'chat_home', 'chat_closed', 'chat_check']);
    });

    it('los dispositivos: los dos, solo computador (con tableta) o solo celular', () => {
        expect(deviceChoice([])).toBe('all');
        expect(deviceChoice(['mobile', 'desktop'])).toBe('all');
        expect(deviceChoice(['desktop', 'tablet'])).toBe('desktop');
        expect(deviceChoice(['mobile'])).toBe('mobile');
        expect(devicesFor('desktop')).toEqual(['desktop', 'tablet']);
        expect(devicesFor('all')).toEqual([]);
    });
});
