<?php

/*
 * Las funciones auxiliares de las pruebas son globales: dos archivos con la misma función tumban toda la suite con
 * «Cannot redeclare». Cada una lleva un prefijo propio de su archivo.
 */

it('no repite el nombre de una función auxiliar entre archivos de prueba', function () {
    $seen = [];
    $repeated = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__), FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        preg_match_all('/^function\s+([A-Za-z0-9_]+)\s*\(/m', (string) file_get_contents($file->getPathname()), $m);
        foreach ($m[1] as $name) {
            $key = strtolower($name);
            if (isset($seen[$key]) && $seen[$key] !== $file->getPathname()) {
                $repeated[] = $name.': '.basename($seen[$key]).' y '.$file->getFilename();
            }
            $seen[$key] = $file->getPathname();
        }
    }

    expect($repeated)->toBe([]);
});
