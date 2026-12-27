// Compila el tracker y sus paquetes bajo demanda en connector/assets (tracker/CLAUDE.md), y en hub/resources/web-bundles los de una web
// sin nuestro plugin (0.95.0).
import { build } from 'esbuild';
import { mkdirSync, readFileSync } from 'node:fs';

const pkg = JSON.parse(readFileSync(new URL('../package.json', import.meta.url), 'utf8'));
const out = new URL('../../connector/assets/', import.meta.url).pathname;
const common = {
    bundle: true,
    minify: true,
    format: 'iife',
    target: 'es2018',
    legalComments: 'none',
    charset: 'utf8',
    // `__WEB__` (0.95.0): lo que solo hace falta sin el plugin de WordPress. En estos paquetes es `false` y no deja ni un byte.
    define: { __VERSION__: JSON.stringify(pkg.version), __WEB__: 'false' },
    logLevel: 'warning',
};

await build({ ...common, entryPoints: ['src/index.ts'], outfile: out + 'tracker.min.js' });
await build({ ...common, entryPoints: ['src/pixels.ts'], outfile: out + 'igr-pixels.js' });
await build({ ...common, entryPoints: ['widgets/runtime.ts'], outfile: out + 'igr-widgets.js' });
// Paquetes de widgets que el runtime descarga solo cuando hacen falta (api-connector.md §8.3).
for (const name of ['capture', 'wheel', 'quiz', 'wa', 'commerce', 'reviews', 'loyalty', 'survey', 'quote', 'chat', 'verify', 'store', 'notice']) {
    await build({ ...common, entryPoints: ['widgets/' + name + '.ts'], outfile: out + 'igr-w-' + name + '.js' });
}
await build({ ...common, entryPoints: ['widgets/wallet.ts'], outfile: out + 'igr-wallet.js' });
// Código único de afiliado (0.56.0, plugin 0.1.19): lo encola el plugin aparte, no lo carga el runtime de widgets.
await build({ ...common, entryPoints: ['widgets/aff.ts'], outfile: out + 'igr-aff.js' });
// Avisos del navegador (0.57.0, plugin 0.1.20): la tarjeta del carrito y `window.igrPush`, encolados aparte por el plugin.
await build({ ...common, entryPoints: ['widgets/push.ts'], outfile: out + 'igr-push.js' });
// El service worker que sirve el plugin en `/?igr_sw=1` (después de la línea `self.IGR={h,k};`): un script clásico (el
// registro no usa `type: 'module'`), sin `window` ni DOM; `platform: 'neutral'` no supone ninguno de los dos y
// `check.mjs` revisa que no los nombre.
await build({ ...common, platform: 'neutral', entryPoints: ['widgets/push-sw.ts'], outfile: out + 'igr-push-sw.js' });
await build({ ...common, entryPoints: ['src/banner.ts'], outfile: out + 'igr-banner.js' });
console.log('Compilado en ' + out);

/*
 * Una web sin nuestro plugin (0.95.0, docs/diseno/en-cualquier-web.md): las mismas fuentes con `__WEB__` en `true`. `igr-web.js` es el tracker
 * que además reconoce la página, sigue a la web que cambia sin recargar y lee el permiso de cookies de cada plataforma. Los sirve el hub
 * (`Sites\Web\WebBundles`, en `/p/js/{versión}/`), no el plugin: por eso no van en `connector/assets`, que viaja entero en el zip de WordPress. Solo están las
 * familias que ahí funcionan (`SiteCapabilities`). `igr-line.js` es la plantilla de `web.js`, lo que carga la línea que se pega: el hub le pone la
 * configuración de cada web.
 */
const web = new URL('../../hub/resources/web-bundles/', import.meta.url).pathname;
const only = { ...common, define: { ...common.define, __WEB__: 'true' } };
mkdirSync(web, { recursive: true });
await build({ ...only, entryPoints: ['src/line.ts'], outfile: web + 'igr-line.js' });
await build({ ...only, entryPoints: ['src/index.ts'], outfile: web + 'igr-web.js' });
await build({ ...only, entryPoints: ['src/pixels.ts'], outfile: web + 'igr-pixels.js' });
await build({ ...only, entryPoints: ['src/banner.ts'], outfile: web + 'igr-banner.js' });
await build({ ...only, entryPoints: ['widgets/runtime.ts'], outfile: web + 'igr-widgets.js' });
for (const name of ['capture', 'wheel', 'quiz', 'wa', 'quote', 'chat', 'verify']) {
    await build({ ...only, entryPoints: ['widgets/' + name + '.ts'], outfile: web + 'igr-w-' + name + '.js' });
}
console.log('Compilado en ' + web);
