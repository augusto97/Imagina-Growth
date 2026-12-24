<?php

use App\Domain\SalesQuotes\Page\QuotePalette;

/* Con cualquier color de marca, lo que se lee en la página de una cotización se lee bien: 4,5 a 1 en todos los fondos donde va (0.92.0). */

function sqpaContrast(string $a, string $b): float
{
    $light = function (string $c): float {
        [$r, $g, $b] = array_map(function (string $x): float {
            $x = hexdec($x) / 255;

            return $x <= .03928 ? $x / 12.92 : (($x + .055) / 1.055) ** 2.4;
        }, str_split(substr($c, 1), 2));

        return .2126 * $r + .7152 * $g + .0722 * $b;
    };
    [$x, $y] = [$light($a), $light($b)];

    return (max($x, $y) + .05) / (min($x, $y) + .05);
}

it('los enlaces y lo elegido se leen en claro y en oscuro', function (string $brand) {
    $c = QuotePalette::for($brand);
    foreach (['#ffffff', '#f4f5f7', $c['soft']] as $under) {
        expect(sqpaContrast($c['ink'], $under))->toBeGreaterThanOrEqual(4.5, "{$c['ink']} sobre {$under}");
    }
    foreach (['#161c27', '#0d1117', $c['dark_soft']] as $under) {
        expect(sqpaContrast($c['dark_ink'], $under))->toBeGreaterThanOrEqual(4.5, "{$c['dark_ink']} sobre {$under}");
    }
    expect(sqpaContrast($c['on'], $c['accent']))->toBeGreaterThanOrEqual(3.0); // el texto de un botón, en negrita
})->with(['azul' => '#2563eb', 'verde' => '#16a34a', 'amarillo' => '#facc15', 'negro' => '#000000', 'blanco' => '#ffffff', 'rojo' => '#dc2626', 'vino' => '#7f1d1d', 'gris' => '#808080']);
