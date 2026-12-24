import type { CardStatus } from '@/features/connections/hub';
import type { Mailbox, MailProvider, MailSeen, MailTarget } from './api';

/* La lógica de «Recibir correos aquí» (0.96.0), sin pantalla. Los textos están en `email-in.json`. */

export const PROVIDERS: readonly MailProvider[] = ['gmail', 'workspace', 'outlook', 'm365', 'other'];

/** Los dos de Google piden confirmar la dirección antes de reenviar nada. */
export const asksToConfirm = (provider: MailProvider | null): boolean => provider === 'gmail' || provider === 'workspace';

/** Con el dominio del negocio, alguien administra el correo y puede tener que dar permiso. */
export const hasAdmin = (provider: MailProvider | null): provider is 'workspace' | 'm365' => provider === 'workspace' || provider === 'm365';

/** Qué se reenvía: todo el buzón o una parte. De los demás proveedores no sabemos cómo se hace una regla. */
export type MailPart = 'all' | 'some';
export const canPickPart = (provider: MailProvider | null): boolean => provider !== null && provider !== 'other';

/** Los pasos de cada uno: Gmail con su dominio se reenvía igual que el gratuito. */
export const stepsKey = (provider: MailProvider | null, part: MailPart): string => {
    const of = provider === 'workspace' ? 'gmail' : (provider ?? 'other');
    return `${of}.${of === 'other' ? 'all' : part}`;
};

/** El filtro de Gmail, ya escrito. */
export const gmailFilter = (email: string): string => `to:${email}`;

const plain = (text: string): string => text.normalize('NFD').replace(/[^a-z]/gi, '').toLowerCase();

/** «ventas@…» → «Ventas»: el nombre con que lo ve el equipo, para no escribirlo. `known` traduce los de siempre. */
export function suggestName(email: string, known: (key: string) => string): string {
    const local = email.trim().split('@')[0] ?? '';
    if (local === '') return '';
    const usual = known(plain(local));
    if (usual !== '') return usual;
    return local
        .split(/[._+-]+/)
        .filter((word) => word !== '')
        .map((word) => word.charAt(0).toUpperCase() + word.slice(1))
        .join(' ');
}

/** ¿Está completa? Para mirar dónde está apenas se termina de escribir, sin preguntar por cada letra. */
export const looksLikeEmail = (text: string): boolean => /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(text.trim());

/** El destino en una lista desplegable (`team:itm_…`, `user:usr_…`, o vacío para las reglas de la bandeja) y al revés. */
export const targetValue = (to: MailTarget | null): string => (to === null ? '' : 'team' in to ? `team:${to.team}` : `user:${to.user}`);
export const parseTarget = (value: string): MailTarget | null => (value === '' ? null : value.startsWith('team:') ? { team: value.slice(5) } : { user: value.replace(/^user:/, '') });

/** Cómo va una dirección. `waiting`: todavía no ha llegado nada. */
export type MailboxState = 'stopped' | 'confirm' | 'waiting' | 'on';

export function mailboxState(box: Pick<Mailbox, 'problem' | 'confirmation' | 'last_received_at'>): MailboxState {
    if (box.problem) return 'stopped';
    if (box.confirmation) return 'confirm';
    return box.last_received_at === null ? 'waiting' : 'on';
}

/**
 * Qué dice el correo de prueba. `works`: se abrió el chat. `own`: el reenvío sirve, pero lo escribió el negocio. `direct`: lo mandaron a la
 * dirección para reenviar, y así no se sabe si el reenvío sirve. `rewritten`: el correo del negocio lo mandó como si lo hubiera escrito él.
 */
export type MailOutcome = 'reading' | 'works' | 'own' | 'direct' | 'rewritten' | 'machine' | 'spam';

export function mailOutcome(last: MailSeen, publicAddress: string | null): MailOutcome {
    if (last.state === 'received') return 'reading';
    if (last.direct) return 'direct';
    if (last.state !== 'other') return 'works';
    if (last.reason === 'spam' || last.reason === 'virus') return 'spam';
    if (last.reason === 'forwarded' && last.from !== null && last.from.email === publicAddress) return 'rewritten';
    return last.reason === 'own' || last.reason === 'forwarded' || last.reason === 'duplicate' ? 'own' : 'machine';
}

/** El reenvío quedó probado. */
export const outcomeWorks = (outcome: MailOutcome): boolean => outcome === 'works' || outcome === 'own';

/** Ya se sabe: no hace falta seguir preguntando. */
export const settled = (last: MailSeen | null): boolean => last !== null && (last.state === 'chat' || last.state === 'taken') && !last.direct;

/** Por qué no llega, de lo más común a lo menos, según dónde está el correo y qué se reenvía. */
export function lateCauses(provider: MailProvider | null, part: MailPart): string[] {
    switch (provider) {
        case 'gmail':
            return ['confirm', part === 'some' ? 'filter' : 'copy', 'gmailSpam'];
        case 'workspace':
            return ['adminOff', 'confirm', part === 'some' ? 'filter' : 'copy'];
        case 'outlook':
            return [part === 'some' ? 'rule' : 'outlookSave', 'address', 'notThere'];
        case 'm365':
            return ['blocked', part === 'some' ? 'rule' : 'outlookSave', 'address'];
        default:
            return ['address', 'save', 'provider'];
    }
}

/** Lo que la tarjeta del correo dice de lo que se recibe; null si no se recibe nada. */
export function receivingStatus(boxes: readonly Mailbox[] | undefined): CardStatus | null {
    if (boxes === undefined || boxes.length === 0) return null;
    const first = (state: MailboxState) => boxes.find((b) => mailboxState(b) === state);
    const stopped = first('stopped');
    if (stopped) return { tone: 'attention', label: 'mailStopped', detail: stopped.public_address };
    const confirm = first('confirm');
    if (confirm) return { tone: 'attention', label: 'mailConfirm', detail: confirm.public_address };
    const on = first('on');
    if (on) return { tone: 'on', label: 'mailOn', detail: on.public_address };
    return { tone: 'attention', label: 'mailWaiting', detail: boxes[0]?.public_address ?? null };
}

/** Lo que hay que arreglar está en «Recibir»: la tarjeta se abre ahí. */
export const receivingNeedsYou = (status: CardStatus | undefined): boolean => status !== undefined && ['mailStopped', 'mailConfirm', 'mailWaiting'].includes(status.label);
