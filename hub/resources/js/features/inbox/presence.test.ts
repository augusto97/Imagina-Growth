import { describe, expect, it } from 'vitest';
import {
    EMPTY_PRESENCE,
    namesLine,
    parseSignal,
    presenceReducer,
    shouldSendTyping,
    TYPING_THROTTLE_MS,
    TYPING_TTL_MS,
    typingIn,
    VIEW_TTL_MS,
    viewersOf,
} from './presence';

const CNV = 'cnv_01JABCDEFGHJKMNPQRSTVWXYZ0';
const OTHER = 'cnv_01JABCDEFGHJKMNPQRSTVWXYZ1';
const ana = { id: 'usr_ana', name: 'Ana Gómez' };
const luis = { id: 'usr_luis', name: 'Luis Pérez' };
const me = { id: 'usr_me', name: 'Yo Mismo' };

function withMembers() {
    return presenceReducer(EMPTY_PRESENCE, { type: 'here', members: [ana, luis, me] });
}

describe('presencia de la bandeja', () => {
    it('cuenta quién ve el chat, sin uno mismo, y quién escribe', () => {
        let s = withMembers();
        s = presenceReducer(s, { type: 'signal', signal: { user: ana.id, conversation: CNV, typing: true, at: 1_000 } });
        s = presenceReducer(s, { type: 'signal', signal: { user: luis.id, conversation: CNV, typing: false, at: 1_000 } });
        s = presenceReducer(s, { type: 'signal', signal: { user: me.id, conversation: CNV, typing: true, at: 1_000 } });
        expect(viewersOf(s, CNV, me.id, 2_000).map((m) => m.id)).toEqual([ana.id, luis.id]);
        expect(typingIn(s, CNV, me.id, 2_000).map((m) => m.id)).toEqual([ana.id]);
        expect(viewersOf(s, OTHER, me.id, 2_000)).toEqual([]);
    });

    it('apaga «escribiendo» a los 5 s y quita a quien no avisa en 45 s', () => {
        let s = withMembers();
        s = presenceReducer(s, { type: 'signal', signal: { user: ana.id, conversation: CNV, typing: true, at: 0 } });
        expect(typingIn(s, CNV, me.id, TYPING_TTL_MS + 1)).toEqual([]);
        s = presenceReducer(s, { type: 'prune', now: TYPING_TTL_MS + 1 });
        expect(s.signals[ana.id]?.typing).toBe(false);
        expect(viewersOf(s, CNV, me.id)).toHaveLength(1);
        s = presenceReducer(s, { type: 'prune', now: VIEW_TTL_MS + 1 });
        expect(viewersOf(s, CNV, me.id)).toEqual([]);
    });

    it('ignora avisos de quien no está en el canal y avisos viejos', () => {
        let s = withMembers();
        const stranger = presenceReducer(s, { type: 'signal', signal: { user: 'usr_x', conversation: CNV, typing: true, at: 1 } });
        expect(stranger).toBe(s);
        s = presenceReducer(s, { type: 'signal', signal: { user: ana.id, conversation: CNV, typing: false, at: 10 } });
        const old = presenceReducer(s, { type: 'signal', signal: { user: ana.id, conversation: OTHER, typing: false, at: 5 } });
        expect(old.signals[ana.id]?.conversation).toBe(CNV);
    });

    it('quien sale deja de contar', () => {
        let s = withMembers();
        s = presenceReducer(s, { type: 'signal', signal: { user: ana.id, conversation: CNV, typing: false, at: 1 } });
        s = presenceReducer(s, { type: 'leaving', member: { id: ana.id } });
        expect(s.members[ana.id]).toBeUndefined();
        expect(viewersOf(s, CNV, me.id)).toEqual([]);
    });

    it('lee solo avisos con la forma esperada y con quien dice Reverb', () => {
        expect(parseSignal({ conversation: CNV, typing: true }, ana.id, 7)).toEqual({ user: ana.id, conversation: CNV, typing: true, at: 7 });
        expect(parseSignal({ user: ana.id, conversation: null }, null, 7)).toEqual({ user: ana.id, conversation: null, typing: false, at: 7 });
        // Otro usuario en el aviso que no es quien lo manda.
        expect(parseSignal({ user: luis.id, conversation: CNV }, ana.id, 7)).toBeNull();
        // Un chat que no es un ID de conversación.
        expect(parseSignal({ conversation: '<script>' }, ana.id, 7)).toBeNull();
        expect(parseSignal('hola', ana.id, 7)).toBeNull();
        // Sin chat no hay «escribiendo».
        expect(parseSignal({ conversation: null, typing: true }, ana.id, 7)?.typing).toBe(false);
    });

    it('avisa «escribiendo» como mucho cada 1,5 s', () => {
        expect(shouldSendTyping(null, 0)).toBe(true);
        expect(shouldSendTyping(1_000, 1_000 + TYPING_THROTTLE_MS - 1)).toBe(false);
        expect(shouldSendTyping(1_000, 1_000 + TYPING_THROTTLE_MS)).toBe(true);
    });

    it('nombra hasta dos personas y el resto en número', () => {
        const list = (n: string[]) => n.join(', ');
        const more = (c: number) => `${c} más`;
        expect(namesLine([ana], list, more)).toBe('Ana');
        expect(namesLine([ana, luis, me, { id: 'u4', name: 'Sol' }], list, more)).toBe('Ana, Luis, 2 más');
    });
});
