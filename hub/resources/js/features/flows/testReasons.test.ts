import { readdirSync, readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import campaigns from '@/locales/es-CO/campaigns.json';
import waiting from '@/locales/es-CO/flows-waiting.json';
import flows from '@/locales/es-CO/flows.json';

/* «Probar» dice el motivo en palabras (0.84.0, revisión M17): se recorren los códigos del motor y de la política de envío. */

const handlers = 'app/Domain/Flows/Engine/Handlers';
const engine = readdirSync(handlers).flatMap((f) => [...readFileSync(`${handlers}/${f}`, 'utf8').matchAll(/'reason' => '([a-z_]+)'/g)].map((m) => m[1] ?? ''));
const policy = [...readFileSync('app/Domain/Consent/Policy/PolicyDecision.php', 'utf8').matchAll(/public const [A-Z_0-9]+ = '([a-z_0-9]+)';/g)].map((m) => m[1] ?? '');
const chat = [...readFileSync('app/Domain/Flows/Support/StepChat.php', 'utf8').matchAll(/=> '([a-z_]+)'[,;]|\['reason' => '([a-z_]+)'\]/g)].map((m) => m[1] ?? m[2] ?? '');
const own = { ...flows.flows.test.reasons, ...waiting.flows.test.reasons } as Record<string, string>;
const shared = campaigns.campaigns.reasons as Record<string, string>;

describe('motivos de la prueba de una automatización', () => {
    it('todos tienen palabras', () => {
        expect(engine.length).toBeGreaterThan(20);
        expect(chat).toEqual(expect.arrayContaining(['blocked', 'closed', 'review', 'client_waiting']));
        const missing = [...chat, ...engine.map((r) => (r === 'form_' ? 'form' : r)), 'template_error', ...policy.filter((r) => !['allow', 'defer', 'deny'].includes(r))].filter((r) => !(r in own) && !(r in shared));
        expect([...new Set(missing)]).toEqual([]);
    });

    it('todo lo que puede pasar con un paso tiene nombre', () => {
        expect(['continue', 'sent', 'skipped', 'skipped_holdout', 'denied', 'failed', 'exit', 'wait', 'wait_event', 'deferred'].filter((o) => !(o in flows.flows.test.outcomes))).toEqual([]);
    });
});
