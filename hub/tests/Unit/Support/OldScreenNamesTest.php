<?php

/*
 * Ningún texto manda a una pantalla con el nombre de antes (0.84.0, revisión M26): «Canales» hoy es «Conexiones». Mira los textos del
 * hub (`__()`, `trans_choice()`) y del panel; los comentarios del código no cuentan.
 */

it('los textos dicen «Conexiones», no «Canales»', function () {
    $found = [];
    $files = new RegexIterator(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 3).'/app', FilesystemIterator::SKIP_DOTS)), '/\.php$/');
    foreach ($files as $file) {
        foreach (file((string) $file) ?: [] as $n => $line) {
            if (preg_match('/^\s*(\*|\/\/|\/\*)/', $line) !== 1 && preg_match('/(en|→|desde) Canales\b/u', $line) === 1) {
                $found[] = basename((string) $file).':'.($n + 1);
            }
        }
    }
    foreach (glob(dirname(__DIR__, 3).'/resources/js/locales/*/*.json') ?: [] as $file) {
        if (preg_match('/(en|→|desde) Canales\b/u', (string) file_get_contents($file)) === 1) {
            $found[] = basename(dirname($file)).'/'.basename($file);
        }
    }
    expect($found)->toBe([]);
});
