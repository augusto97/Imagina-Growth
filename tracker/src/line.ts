/**
 * `web.js`, lo que carga la línea que se pega en una web sin nuestro plugin (0.95.0, docs/diseno/en-cualquier-web.md §2). El hub (`Sites\Web\WebLineFile`)
 * cambia `__IGR_LINE__` por lo de esa web: sus direcciones, dónde está `igr-web.js` y la configuración que en WordPress imprime el plugin.
 *
 * Pegada dos veces, o ejecutada otra vez en cada página (Wix deja elegirlo), funciona una sola vez. Si en la página también está el plugin, manda el
 * plugin: por eso espera a que el HTML termine de llegar. En una dirección que no es de esa web no hace nada.
 */
import type { Config } from './types';

declare const __IGR_LINE__: { d: string[]; s: string; c: Config };

const W = window as unknown as { __igrLine?: 1; igrConfig?: Config; igr?: { __igr?: boolean } };
const D = document;

if (!W.__igrLine) {
    W.__igrLine = 1;
    const line = __IGR_LINE__;
    const go = (): void => {
        if (W.igrConfig || (W.igr && W.igr.__igr) || line.d.indexOf(location.hostname) < 0) return;
        W.igrConfig = line.c;
        const s = D.createElement('script');
        s.async = true;
        s.src = line.s;
        D.head.appendChild(s);
    };
    if (D.readyState === 'loading') D.addEventListener('DOMContentLoaded', go);
    else go();
}
