<?php

use App\Domain\HelpPage\Support\HelpTheme;
use App\Domain\Onsite\Support\ReadableColor;

/* El color del negocio en su página de ayuda (0.91.0): cualquiera se lee, de día y de noche. */

it('los enlaces y los botones se leen con cualquier color del negocio', function (string $accent) {
    $theme = HelpTheme::for($accent);
    expect(ReadableColor::ratio($theme['ink'], HelpTheme::LIGHT))->toBeGreaterThanOrEqual(4.5)
        ->and(ReadableColor::ratio($theme['nightInk'], HelpTheme::DARK))->toBeGreaterThanOrEqual(4.5)
        ->and(ReadableColor::ratio($theme['accentFg'], $theme['accent']))->toBeGreaterThanOrEqual(4.5)
        ->and(ReadableColor::ratio($theme['nightAccentFg'], $theme['nightAccent']))->toBeGreaterThanOrEqual(4.5)
        // De noche el botón se distingue del fondo, aunque el color sea casi negro.
        ->and(ReadableColor::ratio($theme['nightAccent'], HelpTheme::DARK))->toBeGreaterThanOrEqual(3.0);
})->with(['#ffe600', '#000000', '#ffffff', '#7c3aed', '#ff5a36', '#0f766e', '#808080', '#FFD400']);

it('un color que ya se lee se deja como es', function () {
    expect(HelpTheme::for('#1D4ED8'))->toMatchArray(['accent' => '#1d4ed8', 'ink' => '#1d4ed8', 'accentFg' => '#ffffff']);
});
