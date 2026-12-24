import { dateTimeFormat } from '@/lib/intlCache';
import { parseApiDate } from '@/lib/format';
import type { ChatEvent, ChatIdentity } from './types';

/*
 * «Comprobar quién es» en la bandeja (0.90.0, docs/diseno/conexiones-abiertas.md §6): lógica pura de la línea de la cabecera y de las
 * líneas de la conversación. Qué correo o qué número, siempre tapado: así lo manda el hub.
 */

export interface IdentityLine {
    tone: 'proven' | 'asked' | 'problem';
    key: string;
    /** Lo mismo en dos palabras, para la cabecera del celular. */
    short?: string;
    help: string;
    values: Record<string, string>;
    /** Con otra hora: hasta cuándo vale. */
    helpValues: Record<string, string>;
}

/** Lo que dice la cabecera: «Comprobó su correo a las 10:42», que falta que termine o por qué no le llegó el código. */
export function identityLine(identity: ChatIdentity, locale: string, timeZone: string, now: Date = new Date()): IdentityLine {
    const day = (d: Date) => dateTimeFormat('en-CA', { timeZone, year: 'numeric', month: '2-digit', day: '2-digit' }).format(d);
    const time = (iso: string) => dateTimeFormat(locale, { timeZone, hour: 'numeric', minute: '2-digit' }).format(parseApiDate(iso));
    const today = (iso: string) => day(parseApiDate(iso)) === day(now);
    const to = identity.to ?? '';
    const whatsapp = identity.channel === 'whatsapp';
    if (identity.state === 'proven') {
        const until = identity.until ?? identity.at;
        return {
            tone: 'proven',
            key: `chatVerify.line.${whatsapp ? 'whatsapp' : 'email'}${today(identity.at) ? '' : 'Yesterday'}`,
            short: 'chatVerify.line.short',
            values: { time: time(identity.at) },
            help: `chatVerify.line.provenHelp${today(until) ? 'Today' : 'Tomorrow'}`,
            helpValues: { to, time: time(until) },
        };
    }
    const line = (tone: IdentityLine['tone'], key: string, help: string): IdentityLine => ({ tone, key: `chatVerify.line.${key}`, values: {}, help: `chatVerify.line.${help}`, helpValues: { to } });
    if (identity.problem === 'nobody') return line('problem', whatsapp ? 'nobodyWhatsapp' : 'nobodyEmail', 'nobodyHelp');
    if (identity.problem === 'failed') return line('problem', 'failed', whatsapp ? 'failedHelpWhatsapp' : 'failedHelpEmail');
    return line('asked', 'asked', identity.channel === null ? 'askedHelp' : 'sentHelp');
}

/** Ya se sabe quién es: esta línea no se pliega con los demás eventos del sistema, porque dice que se le pueden dar sus datos. */
export const identityKnown = (e: ChatEvent): boolean => e.kind === 'identity_check' && (e.data.state === 'verified' || e.data.state === 'moved');

/** La línea de cada paso en la conversación; null: nada que decir (un estado que esta versión no conoce). */
export function identityEventLine(e: ChatEvent): { key: string; values: Record<string, string> } | null {
    const { state, to = '', name = '', channel, reason } = e.data;
    const line = (key: string, values: Record<string, string> = {}) => ({ key: `chatVerify.timeline.${key}`, values });
    const of = (key: string, values: Record<string, string> = {}) => (name === '' ? line(key, values) : line(`${key}Of`, { ...values, name }));
    switch (state) {
        case 'asked':
            return e.actor.kind === 'user' && e.actor.name ? line('askedBy', { name: e.actor.name }) : line('asked');
        case 'verified':
            return of(channel === 'whatsapp' ? 'whatsapp' : 'email', { to });
        case 'moved':
        case 'account':
            return of(state);
        case 'unsent':
            return line(reason === 'nobody' ? 'nobody' : 'failed', { to });
        case 'shared':
            return line('shared', { to });
        case 'declined':
        case 'left':
            return line(state);
        default:
            return null;
    }
}
