/*
 * Lo que decide la interfaz propia del editor de correo (0.61.0): los tamaños del lienzo, las pestañas del panel de la
 * derecha y a cuál se pasa al elegir un bloque. Sin GrapesJS ni React, para probarlo solo.
 */

export type EmailDevice = 'desktop' | 'mobile';

/** Pestañas del panel de la derecha: los bloques para arrastrar, el estilo y los ajustes del bloque elegido y las capas. */
export type EditorTab = 'blocks' | 'style' | 'settings' | 'layers';

export const EDITOR_TABS: readonly EditorTab[] = ['blocks', 'style', 'settings', 'layers'];

/**
 * Los tamaños del lienzo. El escritorio va a lo ancho: el correo se ve con sus 600 px al centro sobre su propio fondo,
 * como en una bandeja de entrada. El celular, a 375 px dentro de un marco de teléfono; con menos de 480 px de ancho el
 * MJML apila las columnas, como en un celular de verdad. Los nombres son los que usan los comandos del plugin de MJML
 * (`set-device-desktop` y `set-device-mobile`).
 */
export const EMAIL_DEVICES = [
    { id: 'desktop', name: 'Desktop', width: '' },
    { id: 'mobilePortrait', name: 'Mobile portrait', width: '375px', widthMedia: '480px' },
] as const;

/** El comando del plugin de MJML que pone el lienzo en ese tamaño. */
export function deviceCommand(device: EmailDevice): string {
    return device === 'mobile' ? 'set-device-mobile' : 'set-device-desktop';
}

/** El tamaño que muestra el lienzo según el nombre (o el id) del dispositivo de GrapesJS. */
export function deviceFromName(name: unknown): EmailDevice {
    return name === 'Mobile portrait' || name === 'mobilePortrait' ? 'mobile' : 'desktop';
}

/**
 * La pestaña al elegir un bloque del correo: desde «Bloques» se pasa a «Estilo», que es lo que se busca al hacer clic en
 * un bloque. Si el bloque se acaba de soltar (GrapesJS lo elige solo) se queda en «Bloques», para seguir armando el
 * correo; en «Ajustes» o «Capas» tampoco cambia.
 */
export function tabOnSelect(current: EditorTab, { justDropped }: { justDropped: boolean }): EditorTab {
    if (justDropped) return current;
    return current === 'blocks' ? 'style' : current;
}

/** ¿Lo elegido viene de soltar un bloque? GrapesJS lo elige justo al soltarlo: se cuenta así hasta medio segundo después. */
export function droppedRecently(droppedAt: number | null, now: number, windowMs = 500): boolean {
    return droppedAt !== null && now - droppedAt >= 0 && now - droppedAt <= windowMs;
}

/**
 * El lienzo pinta cada bloque compilando su MJML por separado, sin el `<mj-head>` del correo: los valores por defecto
 * de `<mj-attributes>` (el fondo blanco de las secciones, la letra, los márgenes del texto) no se aplicaban y el
 * lienzo se veía distinto del correo que se envía. Esto le pone esa cabecera al MJML de cada bloque. Un MJML que ya
 * trae la suya (el correo completo al guardar o enviar) queda igual.
 */
export function withHead(mjml: string, head: string): string {
    if (head.trim() === '' || /<mj-head[\s>/]/i.test(mjml)) return mjml;
    const open = /^\s*<mjml(?:\s[^>]*)?>/i.exec(mjml);
    if (!open) return mjml;
    return `${open[0]}<mj-head>${head}</mj-head>${mjml.slice(open[0].length)}`;
}

/**
 * El MJML de una columna o de un texto suelto trae un `<mj-body>` sin atributos, que MJML compila a 600 px: con un
 * correo más ancho o más angosto («Estilo del correo»), las imágenes y las columnas se medían mal en el lienzo. Le
 * pone el ancho del correo; un `<mj-body>` que ya trae el suyo queda igual.
 */
export function withBodyWidth(mjml: string, width: string): string {
    if (!/^\d{3}px$/.test(width)) return mjml;
    const body = /<mj-body(\s[^>]*)?>/i.exec(mjml);
    if (!body || /\swidth\s*=/i.test(body[1] ?? '')) return mjml;
    return `${mjml.slice(0, body.index)}<mj-body width="${width}"${body[1] ?? ''}>${mjml.slice(body.index + body[0].length)}`;
}

/**
 * Con qué abre el lienzo (0.67.0, seguridad E1): siempre con el MJML que se envía y, sin él, con el correo en blanco.
 * Nunca con el proyecto guardado de GrapesJS (`editor_state`): ese proyecto ponía sus atributos y su contenido tal cual
 * dentro del lienzo, que es del mismo origen que el panel, y así un `onerror` o un `iframe srcdoc` corría con la sesión
 * de quien abría la plantilla.
 */
export function canvasStart(mjml: string | null | undefined, blank: string): string {
    return mjml && mjml.trim() !== '' ? mjml : blank;
}
