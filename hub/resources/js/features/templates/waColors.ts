/*
 * Los colores de las vistas previas de WhatsApp y de los mensajes de texto (0.84.0), en un solo lugar. Con el panel en modo
 * oscuro llevan los del modo oscuro de WhatsApp: un bloque beige con burbujas blancas en una pantalla negra encandila, y así
 * lo ve quien tiene el celular oscuro. Un correo sí va siempre en blanco: así llega.
 */

/** El fondo del chat, liso. */
export const WA_CHAT = 'igr:bg-[#efeae2] igr:dark:bg-[#0b141a]';

/** El fondo del chat con su dibujo muy suave, como el de la app. */
export const WA_WALLPAPER =
    'igr:bg-[#efeae2] igr:bg-[radial-gradient(circle_at_20%_20%,rgba(0,0,0,0.035)_1.5px,transparent_2px),radial-gradient(circle_at_70%_60%,rgba(0,0,0,0.03)_1.5px,transparent_2px)] igr:bg-[length:26px_26px,34px_34px] igr:dark:bg-[#0b141a] igr:dark:bg-[radial-gradient(circle_at_20%_20%,rgba(255,255,255,0.035)_1.5px,transparent_2px),radial-gradient(circle_at_70%_60%,rgba(255,255,255,0.03)_1.5px,transparent_2px)]';

/** Para desvanecer un texto largo contra el fondo del chat (con `bg-gradient-to-t`). */
export const WA_FADE = 'igr:from-[#efeae2] igr:dark:from-[#0b141a]';

/** La burbuja de quien escribe (el negocio, visto desde el celular del cliente) y los botones debajo. */
export const WA_SURFACE = 'igr:bg-white igr:text-[#111b21] igr:dark:bg-[#202c33] igr:dark:text-[#e9edef]';

/** La burbuja del otro lado: el cliente, visto desde su celular. */
export const WA_OWN = 'igr:bg-[#d9fdd3] igr:text-[#111b21] igr:dark:bg-[#005c4b] igr:dark:text-[#e9edef]';

/** La hora y el pie. */
export const WA_FAINT = 'igr:text-[#667781] igr:dark:text-[#8696a0]';

/** El texto de un botón. */
export const WA_LINK = 'igr:text-[#027eb5] igr:dark:text-[#53bdeb]';

/** La raya entre dos botones. */
export const WA_LINE = 'igr:border-[#e9edef] igr:dark:border-[#2a3942]';

/** La barra de arriba del chat. */
export const WA_BAR = 'igr:bg-[#008069] igr:text-white igr:dark:bg-[#202c33] igr:dark:text-[#e9edef]';

/** La pantalla y la burbuja de los mensajes de texto (SMS). */
export const SMS_SCREEN = 'igr:bg-white igr:dark:bg-slate-950';
export const SMS_SURFACE = 'igr:bg-slate-200 igr:text-slate-900 igr:dark:bg-slate-800 igr:dark:text-slate-100';
