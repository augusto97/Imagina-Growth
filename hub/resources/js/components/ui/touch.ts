/*
 * El dedo pide 40 px (0.84.0). En una pantalla táctil (`pointer-coarse`) los botones, los campos, las pestañas, los chips, las casillas
 * y los interruptores de `components/ui` ya los miden; con mouse nada cambia. Lo que una pantalla arma a mano usa esto.
 */

/** Un enlace o un botón metido en un renglón: el renglón queda igual y lo que se toca crece por encima y por debajo. */
export const TOUCH_LINE = 'igr:pointer-coarse:-my-2.5 igr:pointer-coarse:py-2.5';

/**
 * Lo mismo cuando el renglón de arriba también se toca (el nombre de una fila que se abre entera): crece solo hacia abajo, sobre el
 * aire de la fila, para no quitarle al nombre su mitad de abajo. Mide 24 px con el mouse y 28 con el dedo; el resto es de la fila.
 */
export const TOUCH_BELOW = 'igr:-mb-2 igr:pb-2 igr:pointer-coarse:-mb-3 igr:pointer-coarse:pb-3';

/** Un control con forma propia (una pastilla, un ícono): al menos 40 px de alto. */
export const TOUCH_TALL = 'igr:pointer-coarse:min-h-10';

/** Un ícono que se toca: al menos 40 × 40 px. */
export const TOUCH_ICON = 'igr:pointer-coarse:min-h-10 igr:pointer-coarse:min-w-10';

/** Un ícono suelto de unos 20 px que no puede crecer (la X de un aviso): se toca 10 px a la redonda. */
export const TOUCH_AROUND = 'igr:relative igr:pointer-coarse:after:absolute igr:pointer-coarse:after:-inset-2.5';

/** Una opción dentro de una caja (control segmentado, subnavegación): mide 36 px y se toca hasta el borde de la caja, 40. */
export const TOUCH_SEGMENT =
    'igr:pointer-coarse:relative igr:pointer-coarse:min-h-9 igr:pointer-coarse:after:absolute igr:pointer-coarse:after:inset-x-0 igr:pointer-coarse:after:-inset-y-0.5';
