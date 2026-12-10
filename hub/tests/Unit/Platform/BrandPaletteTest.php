<?php

use App\Domain\Platform\Branding\BrandPalette;

/*
 * La marca del panel con AA en claro y en oscuro (docs/diseno/rediseno-v4.md §10). La SPA hace lo mismo en
 * lib/brandPalette.ts; las dos leen tests/fixtures/branding/palettes.json.
 */

function paletteFixture(): array
{
    return json_decode((string) file_get_contents(__DIR__.'/../../fixtures/branding/palettes.json'), true)['cases'];
}

it('da las paletas del archivo compartido con la SPA', function () {
    foreach (paletteFixture() as $case) {
        $got = BrandPalette::derive($case['primary'], $case['accent']);
        foreach (['light', 'dark'] as $theme) {
            foreach (BrandPalette::TOKENS as $token) {
                expect($got[$theme][$token])->toBe($case[$theme][$token], "{$case['primary']} {$theme} {$token}");
            }
        }
        expect($got['adjusted'])->toBe($case['adjusted'])->and($got['swatches'])->toBe($case['swatches']);
    }
});

it('con el color de fábrica queda como app.css (iris #6051D9), sin ajustes', function () {
    $factory = BrandPalette::derive(BrandPalette::FACTORY_PRIMARY);
    expect(BrandPalette::format($factory['light']['primary']))->toBe('oklch(0.53 0.199 282.1)')
        ->and($factory['adjusted']['primary'])->toBeFalse()
        ->and($factory['swatches']['primary'])->toBe('#6051D9');
});

it('cualquier color da AA: texto de botones, la marca sobre cada superficie, el tinte y el foco', function () {
    mt_srand(2026);
    $colors = ['#FFFFFF', '#000000', '#FACC15', '#22C55E', '#06B6D4', '#808080', '#E11D48', '#1E3A8A'];
    for ($i = 0; $i < 40; $i++) {
        $colors[] = sprintf('#%06X', mt_rand(0, 0xFFFFFF));
    }
    foreach ($colors as $hex) {
        $p = BrandPalette::derive($hex, $hex === '#22C55E' ? '#FDE047' : null);
        foreach (['light', 'dark'] as $theme) {
            $t = $p[$theme];
            $fg = $t['primary-foreground'];
            expect(BrandPalette::contrast($fg, $t['primary']))->toBeGreaterThanOrEqual(4.5, "{$hex} {$theme} texto del botón")
                ->and(BrandPalette::contrast($fg, $t['brand-2']))->toBeGreaterThanOrEqual(4.5, "{$hex} {$theme} degradado")
                ->and(BrandPalette::contrast($t['brand-soft-foreground'], $t['brand-soft']))->toBeGreaterThanOrEqual(4.5, "{$hex} {$theme} tinte")
                ->and(BrandPalette::contrast($t['ring'], BrandPalette::CARD[$theme]))->toBeGreaterThanOrEqual(3.0, "{$hex} {$theme} foco");
            foreach ([...BrandPalette::SURFACES[$theme], $t['brand-soft']] as $surface) {
                expect(BrandPalette::contrast($t['primary'], $surface))->toBeGreaterThanOrEqual(4.5, "{$hex} {$theme} marca sobre superficie");
            }
            foreach (BrandPalette::SURFACES[$theme] as $surface) {
                expect(BrandPalette::contrast($t['brand-2'], $surface))->toBeGreaterThanOrEqual(4.5, "{$hex} {$theme} acento");
            }
        }
    }
});

it('arma el CSS: sin color solo las esquinas, y nada si todo es de fábrica', function () {
    expect(BrandPalette::css(null))->toBe('')
        ->and(BrandPalette::css(null, 'round'))->toBe('html:root{--radius:1rem;}');
    $css = BrandPalette::css(BrandPalette::derive('#0EA5E9'), 'sharp');
    expect($css)->toStartWith('html:root{--primary:oklch(')
        ->and($css)->toContain('--radius:0.375rem;}html.dark{--primary:oklch(')
        ->and(substr_count($css, '--brand-soft-foreground:'))->toBe(2);
});
