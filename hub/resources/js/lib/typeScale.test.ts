import { describe, expect, it } from 'vitest';

/*
 * Una sola escala de letra (v5, docs/diseno/rediseno-v5.md §7): title, section, heading, body, support, caption, figure y hero. Un
 * tamaño puesto a mano (`text-[13px]`) no cambia con la escala, trae otro alto de línea y no crece si la persona agranda la letra.
 */
const FILES = import.meta.glob<string>(['/resources/js/**/*.{ts,tsx}', '!**/*.test.{ts,tsx}'], { query: '?raw', import: 'default', eager: true });
const LOOSE = /text-\[[\d.]+(?:px|rem)\]/g;

/** Dibujos: imitan un correo, un chat, una tienda o una ventana a escala, y sus letras se achican con ellos. */
const MINIATURES = [
    'features/campaigns/MessageThumb.tsx',
    'features/capture/LandingMiniature.tsx',
    'features/loyalty/ExplainerTab.tsx',
    'features/loyalty/WidgetPreview.tsx',
    'features/onsite/StorePreview.tsx',
    'features/onsite/TemplateThumb.tsx',
    'features/onsite/editors/DesignStyle.tsx',
    'features/onsite/push/PushPreview.tsx',
    'features/recommendations/BannerScene.tsx',
    'features/recommendations/RecommendationsPage.tsx',
    'features/referrals/ReferralPreview.tsx',
    'features/reviews/StorePreview.tsx',
    'features/strategies/showcase/Scenes.tsx',
    'features/strategies/showcase/Showcase.tsx',
    'features/strategies/showcase/kit.tsx',
    'features/templates/editor/MessageMock.tsx',
];

/** Las piezas que definen un paso intermedio: la cifra grande en el celular y las iniciales de un avatar de 20 px. */
const PIECES = ['components/ui/avatar.tsx', 'components/ui/figures.tsx', 'components/ui/hero-card.tsx', 'components/ui/stat-card.tsx'];

const loose = Object.entries(FILES)
    .map(([file, code]) => ({ file: file.replace('/resources/js/', ''), sizes: [...new Set(code.match(LOOSE) ?? [])] }))
    .filter(({ sizes }) => sizes.length > 0);

describe('una sola escala de letra', () => {
    it('ningún archivo del panel pone un tamaño a mano: usa `text-support`, `text-caption`…', () => {
        const known = [...MINIATURES, ...PIECES];
        expect(loose.filter(({ file }) => !known.includes(file)).map(({ file, sizes }) => `${file}: ${sizes.join(', ')}`)).toEqual([]);
    });

    it('las listas no guardan archivos que ya no los usan', () => {
        const still = loose.map(({ file }) => file);
        expect([...MINIATURES, ...PIECES].filter((file) => !still.includes(file))).toEqual([]);
    });
});
