/*
 * Quién está viendo o escribiendo en cada chat (0.19.0, competencia-experiencia.md §3 #23). Lógica pura: el canal de
 * presencia de la bandeja (`workspace.{ws}.inbox.presence`) dice quién está en la bandeja; cada navegador avisa con un
 * `whisper` qué chat tiene abierto y si está escribiendo. Los avisos solo llevan el ID del chat: el nombre del cliente y
 * los mensajes siguen pasando por la API, con los permisos de cada rol.
 */

export interface PresenceMember {
    id: string;
    name: string;
}

/** Lo que avisa un navegador: el chat que tiene abierto (o ninguno) y si está escribiendo en él. */
export interface PresenceSignal {
    user: string;
    conversation: string | null;
    typing: boolean;
    at: number;
}

export interface PresenceState {
    members: Record<string, PresenceMember>;
    signals: Record<string, PresenceSignal>;
}

/** El evento del `whisper` (Reverb le antepone `client-`). */
export const PRESENCE_EVENT = 'presence';
/** Cada cuánto se repite lo que uno está viendo, por si alguien entró y no lo oyó. */
export const HEARTBEAT_MS = 20_000;
/** Sin un aviso nuevo en este tiempo, ya no se cuenta como «viendo». */
export const VIEW_TTL_MS = 45_000;
/** «Escribiendo…» se apaga si no llega otro aviso en este tiempo. */
export const TYPING_TTL_MS = 5_000;
/** Un aviso de «escribiendo» como mucho cada tanto (no uno por tecla). */
export const TYPING_THROTTLE_MS = 1_500;

export const EMPTY_PRESENCE: PresenceState = { members: {}, signals: {} };

export type PresenceAction =
    | { type: 'here'; members: readonly PresenceMember[] }
    | { type: 'joining'; member: PresenceMember }
    | { type: 'leaving'; member: Pick<PresenceMember, 'id'> }
    | { type: 'signal'; signal: PresenceSignal }
    | { type: 'prune'; now: number }
    | { type: 'reset' };

export function presenceReducer(state: PresenceState, action: PresenceAction): PresenceState {
    switch (action.type) {
        case 'here': {
            const members: Record<string, PresenceMember> = {};
            for (const m of action.members) members[m.id] = m;
            // Al reconectar se conservan los avisos de quienes siguen.
            const signals: Record<string, PresenceSignal> = {};
            for (const [id, s] of Object.entries(state.signals)) if (members[id]) signals[id] = s;
            return { members, signals };
        }
        case 'joining':
            return { ...state, members: { ...state.members, [action.member.id]: action.member } };
        case 'leaving': {
            if (!state.members[action.member.id] && !state.signals[action.member.id]) return state;
            const gone = action.member.id;
            return {
                members: Object.fromEntries(Object.entries(state.members).filter(([id]) => id !== gone)),
                signals: Object.fromEntries(Object.entries(state.signals).filter(([id]) => id !== gone)),
            };
        }
        case 'signal': {
            // Solo se cree a quien está en el canal (Reverb lo autorizó): un aviso de alguien que no está, se ignora.
            if (!state.members[action.signal.user]) return state;
            const before = state.signals[action.signal.user];
            if (before && before.at > action.signal.at) return state;
            return { ...state, signals: { ...state.signals, [action.signal.user]: action.signal } };
        }
        case 'prune': {
            let changed = false;
            const signals: Record<string, PresenceSignal> = {};
            for (const [id, s] of Object.entries(state.signals)) {
                if (action.now - s.at > VIEW_TTL_MS) {
                    changed = true;
                    continue;
                }
                if (s.typing && action.now - s.at > TYPING_TTL_MS) {
                    changed = true;
                    signals[id] = { ...s, typing: false };
                    continue;
                }
                signals[id] = s;
            }
            return changed ? { ...state, signals } : state;
        }
        case 'reset':
            return EMPTY_PRESENCE;
    }
}

/** Lee un `whisper`: solo la forma esperada y con el usuario que dice Reverb (si lo dice, manda sobre el del aviso). */
export function parseSignal(payload: unknown, sender: string | null, now: number): PresenceSignal | null {
    if (typeof payload !== 'object' || payload === null) return null;
    const p = payload as Record<string, unknown>;
    const user = sender ?? (typeof p.user === 'string' ? p.user : null);
    if (!user || (sender !== null && typeof p.user === 'string' && p.user !== sender)) return null;
    const conversation = typeof p.conversation === 'string' && /^cnv_[0-9A-Z]{26}$/.test(p.conversation) ? p.conversation : null;
    if (p.conversation !== null && p.conversation !== undefined && conversation === null) return null;
    // La hora es la de quien recibe: los relojes de dos computadores no coinciden.
    return { user, conversation, typing: conversation !== null && p.typing === true, at: now };
}

/*
 * Sin `now`, se confía en que el estado ya se podó (`prune` cada segundo en la pantalla); con `now`, se revisan los
 * tiempos aquí mismo.
 */
function others(state: PresenceState, conversation: string, me: string | null | undefined, typing: boolean, now?: number): PresenceMember[] {
    const out: PresenceMember[] = [];
    for (const s of Object.values(state.signals)) {
        if (s.user === me || s.conversation !== conversation) continue;
        if (now !== undefined && now - s.at > VIEW_TTL_MS) continue;
        if (typing && (!s.typing || (now !== undefined && now - s.at > TYPING_TTL_MS))) continue;
        const member = state.members[s.user];
        if (member) out.push(member);
    }
    return out.sort((a, b) => a.name.localeCompare(b.name));
}

/** Quiénes más tienen abierto este chat (sin uno mismo). */
export function viewersOf(state: PresenceState, conversation: string, me: string | null | undefined, now?: number): PresenceMember[] {
    return others(state, conversation, me, false, now);
}

/** Quiénes más están escribiendo en este chat ahora. */
export function typingIn(state: PresenceState, conversation: string, me: string | null | undefined, now?: number): PresenceMember[] {
    return others(state, conversation, me, true, now);
}

/** ¿Toca avisar «escribiendo» otra vez? */
export function shouldSendTyping(lastSentAt: number | null, now: number): boolean {
    return lastSentAt === null || now - lastSentAt >= TYPING_THROTTLE_MS;
}

/** Los nombres para «Ana y Luis están escribiendo»: hasta dos y «y N más». */
export function namesLine(members: readonly PresenceMember[], list: (names: string[]) => string, more: (count: number) => string): string {
    const first = members.slice(0, 2).map((m) => m.name.split(' ')[0] || m.name);
    if (members.length > 2) first.push(more(members.length - 2));
    return list(first);
}
