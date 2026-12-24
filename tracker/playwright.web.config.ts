/*
 * El código de una línea en una web de verdad, en otro dominio (0.95.0): `npm run e2e:web`. No necesita WordPress ni red: las webs y el hub los sirve la
 * misma prueba (`e2e-web/webs.ts`) y el navegador busca todos los nombres en esta máquina.
 */
import { defineConfig } from '@playwright/test';

const executablePath = process.env['IGR_E2E_CHROMIUM'];

export default defineConfig({
    testDir: './e2e-web',
    fullyParallel: false,
    workers: 1,
    retries: 0,
    timeout: 45_000,
    expect: { timeout: 8_000 },
    reporter: [['list']],
    use: {
        locale: 'es-CO',
        trace: 'off',
        launchOptions: { args: ['--host-resolver-rules=MAP *.test 127.0.0.1', '--no-proxy-server'], ...(executablePath ? { executablePath } : {}) },
    },
});
