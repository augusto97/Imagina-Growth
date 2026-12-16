import { describe, expect, it } from 'vitest';
import esCO from '@/locales/es-CO/segments.json';
import { groupIdeas } from './ideas';

describe('ideas para empezar un grupo (0.61.0)', () => {
    it('en una tienda son de compras y de chats; en servicios, de procesos y citas; nunca más de cuatro', () => {
        const store = groupIdeas(true, false).map((i) => i.key);
        const services = groupIdeas(false, true).map((i) => i.key);
        expect(store).toEqual(['oneOrder', 'lapsed', 'askedNoPurchase', 'whatsapp']);
        expect(services).toContain('wroteNoLead');
        expect(services.some((k) => k === 'oneOrder' || k === 'lapsed')).toBe(false);
        // Con los dos, primero lo de la tienda.
        expect(groupIdeas(true, true).map((i) => i.key)).toEqual(store);
        for (const ideas of [groupIdeas(true, false), groupIdeas(false, true), groupIdeas(false, false)]) {
            expect(ideas.length).toBeLessThanOrEqual(4);
        }
    });

    it('cada idea es un grupo «todas» con condiciones completas y tiene su nombre y su explicación', () => {
        const texts = (esCO as unknown as { segments: { ideas: Record<string, { name: string; help: string }> } }).segments.ideas;
        for (const idea of [...groupIdeas(true, false), ...groupIdeas(false, true)]) {
            expect(idea.definition.op).toBe('and');
            expect(idea.definition.conditions.length).toBeGreaterThan(0);
            expect(texts[idea.key]?.name).toBeTruthy();
            expect(texts[idea.key]?.help).toBeTruthy();
        }
    });
});
