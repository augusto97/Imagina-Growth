// Compila el tracker y sus paquetes bajo demanda en connector/assets (tracker/CLAUDE.md).
import { build } from 'esbuild';
import { readFileSync } from 'node:fs';

const pkg = JSON.parse(readFileSync(new URL('../package.json', import.meta.url), 'utf8'));
const out = new URL('../../connector/assets/', import.meta.url).pathname;
const common = {
    bundle: true,
    minify: true,
    format: 'iife',
    target: 'es2018',
    legalComments: 'none',
    charset: 'utf8',
    define: { __VERSION__: JSON.stringify(pkg.version) },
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
