import { defineConfig } from 'vitest/config';

export default defineConfig({
    // Vitest los deja como variables globales: las pruebas de una web sin plugin ponen `__WEB__` en true (0.95.0, test/web/helpers.ts).
    define: { __VERSION__: JSON.stringify('0.1.0'), __WEB__: 'false' },
    test: {
        environment: 'happy-dom',
        globals: true,
        include: ['test/**/*.test.ts'],
        environmentOptions: { happyDOM: { url: 'https://tienda.co/' } },
    },
});
