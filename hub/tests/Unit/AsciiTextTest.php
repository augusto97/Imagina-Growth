<?php

use Symfony\Component\Finder\Finder;

/*
 * Quitar las tildes con `Str::ascii` (0.72.0): `iconv(…//TRANSLIT)` depende de la librería del sistema y el PHP de
 * producción convierte «Sí» en «S'i». Un lead que respondía «Sí» en un formulario de anuncios quedaba sin consentimiento.
 */

it('nada en la app usa la transliteración de iconv', function () {
    $found = [];
    foreach (Finder::create()->files()->in(dirname(__DIR__, 2).'/app')->name('*.php')->contains('/\/\/TRANSLIT/') as $file) {
        $found[] = $file->getRelativePathname();
    }
    expect($found)->toBe([]);
});
