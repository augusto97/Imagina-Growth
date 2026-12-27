/** La versión del script (`package.json`); la pone `scripts/build.mjs`. */
declare const __VERSION__: string;

/**
 * ¿Es el paquete de una web sin nuestro plugin (0.95.0)? En los de WordPress es `false` y lo que va dentro de `if (__WEB__)` no llega al archivo:
 * `connector/assets` sale igual, byte por byte.
 */
declare const __WEB__: boolean;
