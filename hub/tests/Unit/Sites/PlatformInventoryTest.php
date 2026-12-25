<?php

use Symfony\Component\Finder\Finder;

/*
 * Nadie decide por su cuenta con qué está hecha una web ni cómo se conectó (0.95.0, docs/diseno/en-cualquier-web.md §5): qué puede cada una lo dice
 * `SiteCapabilities` (`$site->can()`, `Site::whereCan()`, `SiteCapabilities::only()` y `sells()`; en el panel, `site.can`), y si le falta una versión del
 * plugin lo dice `PluginRelease::behind($site)`, que nunca le pide el plugin a una web que no lo usa. Una comparación nueva se cambia por esas reglas o,
 * si de verdad habla de la plataforma, entra a la lista de abajo con su motivo.
 */

/** Los que sí pueden, y por qué. */
const PLATFORM_ALLOWED = [
    // La regla y el modelo que la usa.
    'app/Domain/Sites/Support/SiteCapabilities.php' => 'es la regla',
    'app/Domain/Sites/Support/PluginRelease.php' => 'es la regla de las versiones del plugin',
    'app/Domain/Sites/Models/Site.php' => 'storeFirst, answers y scopeAnswering: el orden y a quién se le contesta',
    // Escriben lo que cada web dice de sí misma.
    'app/Domain/Sites/Actions/ExchangeConnectCode.php' => 'guarda lo que dice el plugin al conectarse',
    'app/Domain/Sites/Projectors/SiteHealthProjector.php' => 'guarda lo que dice el plugin: con o sin WooCommerce',
    'app/Domain/Sites/Queries/ConnectOptions.php' => 'los pasos para conectar cambian con cada plataforma',
    // Solo existen para la línea de código.
    'app/Domain/Sites/Web/' => 'conectar, reconocer y revisar una web con la línea, y las guías de cada plataforma',
    'app/Domain/Sites/Models/WebInstall.php' => 'cómo se pegó la línea cambia con cada plataforma',
    'app/Domain/Sites/Http/InstallPageController.php' => 'la página con los pasos para quien administra la web',
    'app/Domain/Sites/Http/WebSiteController.php' => 'solo responde por las webs con la línea',
    'app/Domain/Sites/Http/SitePresenter.php' => 'el estado de la línea o el del plugin, según cómo se conectó',
    'app/Domain/Sites/Http/Public/WebLineController.php' => 'el archivo de la línea; con el plugin va vacío',
    'app/Domain/Consent/Support/OwnBanner.php' => 'nuestro aviso de cookies es de la línea: con el plugin lo pone él',
    'app/Domain/Consent/Support/CookieBanner.php' => 'dónde se prende el aviso cambia con cada plataforma',
    'app/Domain/Consent/Queries/CookieBanners.php' => 'qué aviso tiene cada web',
    'app/Domain/Consent/Http/CookieBannersController.php' => 'nuestro aviso solo se guarda en una web con la línea',
    'app/Domain/Commerce/Feed/Support/FeedProblemText.php' => 'dónde está el archivo de productos cambia con cada plataforma',
    'app/Domain/Commerce/Feed/Http/ProductFeedView.php' => 'en Shopify se propone el enlace de su lista',
    // Hablan de la versión del plugin de una web que ya se sabe que lo tiene.
    'app/Domain/Reviews/Support/ProductQa.php' => 'compara la versión de antes con la de ahora: el plugin se actualizó',
    'app/Domain/Sites/Health/SiteHealth.php' => 'los datos que el plugin no pudo mandar',
    'app/Http/Controllers/Spa/SiteController.php' => 'pedirle al plugin que los vuelva a mandar',
    // Datos de ejemplo.
    'app/Console/Commands/SeedDemoCommand.php' => 'crea la tienda de ejemplo',
];

/** Lo mismo en el panel. */
const PLATFORM_ALLOWED_PANEL = [
    'resources/js/features/sites/' => 'la marca y los pasos de cada plataforma (conectar y salud de la web)',
    'resources/js/features/connect/' => 'los pasos para conectar cambian con cada plataforma',
    'resources/js/features/any-web/' => 'conectar una web con la línea: la guía y la marca de cada plataforma',
    'resources/js/features/product-feed/SourceForm.tsx' => 'dónde está el enlace de los productos cambia con cada plataforma',
    'resources/js/features/connections/hub.ts' => 'la tarjeta «Tu web» dice si la línea dejó de verse',
    'resources/js/features/connections/Sheets.tsx' => 'la ficha de una web: con la línea o con el plugin',
    'resources/js/features/onboarding/steps/ConnectStep.tsx' => 'la primera vez: qué sigue después de conectarla',
];

/** @return list<string> «archivo:línea: código» de lo que compara por su cuenta */
function platformOffenders(string $dir, array $names, array $rules, array $allowed): array
{
    $found = [];
    foreach ((new Finder)->files()->in(base_path($dir))->name($names)->notName(['*.test.ts', '*.test.tsx', '*.fixtures.ts']) as $file) {
        $path = $dir.'/'.$file->getRelativePathname();
        foreach (array_keys($allowed) as $ok) {
            if (str_starts_with($path, $ok)) {
                continue 2;
            }
        }
        foreach (explode("\n", $file->getContents()) as $n => $line) {
            foreach ($rules as $rule) {
                if (preg_match($rule, $line) === 1) {
                    $found[] = $path.':'.($n + 1).': '.trim($line);
                    break;
                }
            }
        }
    }

    return $found;
}

const WEB_NAMES = '(?:woocommerce|wordpress|shopify|tiendanube|wix|webflow|squarespace)';

it('en el hub nadie compara la plataforma, cómo se conectó ni la versión del plugin sin pasar por la regla', function () {
    $offenders = platformOffenders('app', ['*.php'], [
        // $site->platform === 'woocommerce', "platform = 'wordpress'" en una consulta escrita a mano
        "/platform(?:'\\])?\s*(?:===|!==|==|!=|=|<>)\s*'".WEB_NAMES."'/",
        "/'".WEB_NAMES."'\s*(?:===|!==|==|!=)\s*\S*platform/i",
        // where('platform', 'woocommerce'), whereIn('sites.platform', ['shopify', …]), contains('platform', …), firstWhere(…)
        "/\(\s*['\"][\w.]*\bplatform['\"]\s*,\s*(?:'[=!<>]+'\s*,\s*)?\[?\s*'".WEB_NAMES."'/",
        // $sites['woocommerce'], in_array($site->platform, [...]), match ($site->platform)
        "/\\$\w+\[\s*'".WEB_NAMES."'\s*\]/",
        "/(?:in_array\(\s*|match\s*\(\s*)\(?(?:string\)\s*)?\\$(?:site|web|store|model)->platform/i",
        // Cómo se conectó.
        "/->install\s*(?:===|!==|==|!=)/",
        "/(?:where\w*|contains)\(\s*['\"][\w.]*\binstall['\"]\s*,/i",
        // La versión del plugin de una web, sin saber si tiene plugin.
        '/PluginRelease::older\(/',
    ], PLATFORM_ALLOWED);

    expect($offenders)->toBe([]);
});

it('en el panel nadie compara la plataforma ni cómo se conectó una web', function () {
    $offenders = platformOffenders('resources/js', ['*.ts', '*.tsx'], [
        "/\.?platform\s*(?:===|!==)\s*'".WEB_NAMES."'/",
        "/\.install\s*(?:===|!==)\s*'/",
    ], PLATFORM_ALLOWED_PANEL);

    expect($offenders)->toBe([]);
});

it('la lista de excepciones no nombra archivos que ya no existen', function () {
    foreach ([...array_keys(PLATFORM_ALLOWED), ...array_keys(PLATFORM_ALLOWED_PANEL)] as $path) {
        expect(file_exists(base_path($path)))->toBeTrue($path);
    }
});
