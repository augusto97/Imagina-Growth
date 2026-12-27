import type { TFunction } from 'i18next';
import type { MailExample, MailMode, MailRules } from './types';

/*
 * Cómo atiende la IA los correos (0.96.0, docs/diseno/correo-que-entra.md §4.3): la forma y los topes son los de `AgentMail` del hub. Nace sin
 * contestar y va aparte de los chats. Lógica pura con pruebas (mail.test.tsx).
 */

export const MAIL_MODES: readonly MailMode[] = ['off', 'assist', 'auto'];
export const MAIL_LENGTHS = ['short', 'normal', 'detailed'] as const;
export const MAIL_EMOJIS = ['none', 'few', 'some'] as const;
export const MAIL_LIMITS = { tone: 400, line: 120, examples: 6, exampleMail: 800, exampleReply: 1500, letter: 6000 } as const;

const isRec = (v: unknown): v is Record<string, unknown> => typeof v === 'object' && v !== null && !Array.isArray(v);
const oneOf = <T extends string>(all: readonly T[], v: unknown, otherwise: T): T => all.find((x) => x === v) ?? otherwise;
const words = (v: unknown): string | null => (typeof v === 'string' && v !== '' ? v : null);

/** Lo que manda el hub (o nada) → ajustes completos; los textos tal cual, que se están escribiendo. */
export function normalizeMail(raw: unknown): MailRules {
    const m = isRec(raw) ? raw : {};
    const addresses = isRec(m.addresses) ? Object.entries(m.addresses).filter((e): e is [string, MailMode] => MAIL_MODES.some((mode) => mode === e[1])) : [];
    return {
        mode: oneOf(MAIL_MODES, m.mode, 'off'),
        addresses: Object.fromEntries(addresses),
        tone: words(m.tone),
        length: oneOf(MAIL_LENGTHS, m.length, 'short'),
        emojis: oneOf(MAIL_EMOJIS, m.emojis, 'none'),
        greeting: words(m.greeting),
        closing: words(m.closing),
        examples: (Array.isArray(m.examples) ? m.examples : []).filter(isRec).map((e, n) => ({ id: words(e.id) ?? `x${String(n)}`, mail: words(e.mail) ?? '', reply: words(e.reply) ?? '' })),
    };
}

/** Cómo escribe, sin quién contesta: es lo que se prueba antes de guardar. */
export function mailVoice(m: MailRules): Omit<MailRules, 'mode' | 'addresses'> {
    return {
        tone: m.tone?.trim() || null,
        length: m.length,
        emojis: m.emojis,
        greeting: m.greeting?.trim() || null,
        closing: m.closing?.trim() || null,
        examples: m.examples.filter((e) => e.mail.trim() !== '' && e.reply.trim() !== '').map((e) => ({ id: e.id, mail: e.mail.trim(), reply: e.reply.trim() })),
    };
}

/** Lo que se guarda: con los textos limpios, sin ejemplos a medias y sin repetir en una dirección lo de todas. */
export function mailPayload(m: MailRules): MailRules {
    return { mode: m.mode, addresses: Object.fromEntries(Object.entries(m.addresses).filter(([, mode]) => mode !== m.mode)), ...mailVoice(m) };
}

/** ¿La IA hace algo con los correos de alguna dirección? */
export const mailIsOn = (m: MailRules): boolean => m.mode !== 'off' || Object.values(m.addresses).some((mode) => mode !== 'off');

/** La forma propia de una dirección, o `null` si hace lo de todas. */
export function withAddress(m: MailRules, id: string, mode: MailMode | null): MailRules {
    const addresses = Object.fromEntries(Object.entries(m.addresses).filter(([key]) => key !== id));
    return { ...m, addresses: mode === null ? addresses : { ...addresses, [id]: mode } };
}

export const newMailExample = (): MailExample => ({ id: Math.random().toString(36).slice(2, 10).padEnd(8, '0'), mail: '', reply: '' });

/** Una opción en «Ver cambios»: su nombre en la pantalla y cómo queda. */
export function mailChangeLine(t: TFunction, key: string, value: unknown): [string, string] {
    const empty = t('agent.publish.empty');
    const said = typeof value === 'string' && value !== '' ? value : empty;
    if (key === 'mode') return [t('inboxEmail.agent.modeTitle'), t(`inboxEmail.agent.modes.${oneOf(MAIL_MODES, value, 'off')}.title`)];
    if (key === 'addresses') {
        const own = isRec(value) ? Object.values(value) : [];
        const lines = MAIL_MODES.flatMap((mode) => {
            const count = own.filter((v) => v === mode).length;
            return count > 0 ? [t('inboxEmail.agent.addressCount', { count, mode: t(`inboxEmail.agent.modes.${mode}.title`) })] : [];
        });
        return [t('inboxEmail.agent.addresses'), lines.length > 0 ? lines.join(', ') : t('inboxEmail.agent.sameAll')];
    }
    if (key === 'length') return [t('inboxEmail.agent.length'), t(`inboxEmail.agent.lengths.${oneOf(MAIL_LENGTHS, value, 'short')}`)];
    if (key === 'emojis') return [t('inboxEmail.agent.emojis'), t(`inboxEmail.agent.emojiLevels.${oneOf(MAIL_EMOJIS, value, 'none')}`)];
    if (key === 'examples') {
        const list = normalizeMail({ examples: value }).examples;
        return [t('inboxEmail.agent.examples'), list.length > 0 ? list.map((e) => `«${e.mail}» → «${e.reply}»`).join('\n') : empty];
    }
    return [t(key === 'greeting' ? 'inboxEmail.agent.greeting' : key === 'closing' ? 'inboxEmail.agent.closing' : 'inboxEmail.agent.tone'), said];
}
