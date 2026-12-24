import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import { usePrivateChannel } from '@/lib/realtime';
import { inboxKeys, refreshLive } from './api';
import type { PersonStatus } from './teamStatus';
import type { ConversationDetail, Intent } from './types';

/*
 * Equipos y reparto de chats (0.39.0, modulos.md M11). Lógica pura y consultas; la pantalla está en `Routing.tsx`.
 * La regla del hub es `Inbox\Support\InboxRouting`: gana la primera regla que cumple **todas** sus condiciones.
 */

export type RuleChannel = 'whatsapp' | 'messenger' | 'instagram' | 'web' | 'email';
export type RoutingMethod = 'round_robin' | 'least_busy';

export interface RuleWhen {
    channel?: RuleChannel;
    /** Un número o una página (`cha_…`). */
    account?: string;
    intent?: Intent;
    label?: string;
    from_ad?: boolean;
    hours?: 'in' | 'out';
    /** «Si el cliente dice…» (0.93.0): la idea que reconoce la IA. */
    says?: string;
}

export type RuleTarget = { user: string } | { team: string };

export interface RoutingRule {
    when: RuleWhen;
    to: RuleTarget;
}

export interface RoutingOptions {
    method: RoutingMethod;
    max_open: number | null;
    sticky: boolean;
    reopen_offline: boolean;
}

export interface RoutingLimits {
    rules: number;
    label: number;
    max_open: number;
    sticky_days: number;
}

export interface RoutingAccount {
    id: string;
    name: string;
    channel: RuleChannel;
}

export interface TeamMember extends PersonStatus {
    id: string;
    name: string;
    open: number;
}

export interface InboxTeam {
    id: string;
    name: string;
    method: RoutingMethod;
    /** Soy de este equipo. */
    mine: boolean;
    /** Chats sin dueño que esperan en la cola del equipo. */
    waiting: number;
    members: TeamMember[];
}

/** Un equipo en la lista de chats (`teams` de la lista y `team` de cada chat). */
export interface TeamRef {
    id: string;
    name: string;
    mine?: boolean;
}

export const RULE_CHANNELS: RuleChannel[] = ['whatsapp', 'messenger', 'instagram', 'web', 'email'];
export const RULE_INTENTS: Intent[] = ['purchase', 'support', 'complaint', 'other'];
export const ROUTING_METHODS: RoutingMethod[] = ['round_robin', 'least_busy'];
export const DEFAULT_ROUTING: RoutingOptions = { method: 'round_robin', max_open: null, sticky: false, reopen_offline: false };

/** Las condiciones que se pueden agregar a una regla, en el orden en que se ofrecen. */
export const CONDITION_KEYS = ['channel', 'account', 'intent', 'says', 'label', 'from_ad', 'hours'] as const;
export type ConditionKey = (typeof CONDITION_KEYS)[number];

/** Una regla nueva: los chats de WhatsApp a la primera persona o equipo. */
export function newRule(target: RuleTarget): RoutingRule {
    return { when: { channel: 'whatsapp' }, to: target };
}

/** Las condiciones puestas (sin las vacías), en orden. */
export function usedConditions(when: RuleWhen): ConditionKey[] {
    return CONDITION_KEYS.filter((k) => {
        const v = when[k];
        return k === 'from_ad' ? v === true : v !== undefined && v !== '';
    });
}

/** Las que se ven en la regla: también las recién agregadas que todavía no tienen nada escrito (la etiqueta y lo que dice el cliente). */
export function shownConditions(when: RuleWhen): ConditionKey[] {
    return CONDITION_KEYS.filter((k) => (k === 'from_ad' ? when.from_ad === true : when[k] !== undefined));
}

/** La primera condición que todavía no tiene la regla, para «Agregar condición». */
export function nextCondition(when: RuleWhen): ConditionKey | null {
    const used = new Set(shownConditions(when));
    return CONDITION_KEYS.find((k) => !used.has(k)) ?? null;
}

/** El valor con que nace una condición al agregarla. */
export function conditionDefault(key: ConditionKey, accounts: RoutingAccount[]): RuleWhen {
    switch (key) {
        case 'channel':
            return { channel: 'whatsapp' };
        case 'account':
            return accounts[0] ? { account: accounts[0].id } : {};
        case 'intent':
            return { intent: 'purchase' };
        case 'label':
            return { label: '' };
        case 'says':
            return { says: '' };
        case 'from_ad':
            return { from_ad: true };
        case 'hours':
            return { hours: 'out' };
    }
}

export function withoutCondition(when: RuleWhen, key: ConditionKey): RuleWhen {
    return Object.fromEntries(Object.entries(when).filter(([k]) => k !== key));
}

/** La regla como se guarda: sin condiciones vacías y con lo escrito sin espacios de más. */
export function cleanRule(rule: RoutingRule): RoutingRule {
    const when: RuleWhen = {};
    for (const k of usedConditions(rule.when)) {
        if (k === 'label' || k === 'says') {
            const text = (rule.when[k] ?? '').trim();
            if (text !== '') when[k] = text;
        } else {
            Object.assign(when, { [k]: rule.when[k] });
        }
    }
    return { when, to: rule.to };
}

export type RuleProblem = 'no_condition' | 'no_phrase' | 'no_target';

/** Lo que le falta a una regla para guardarse (el hub dice lo mismo con 422). */
export function ruleProblem(rule: RoutingRule): RuleProblem | null {
    if (rule.when.says !== undefined && rule.when.says.trim() === '') return 'no_phrase';
    if (usedConditions(cleanRule(rule).when).length === 0) return 'no_condition';
    const target = 'team' in rule.to ? rule.to.team : rule.to.user;
    return target ? null : 'no_target';
}

/** Mueve una regla arriba o abajo: el orden manda. */
export function moveRule(rules: RoutingRule[], index: number, delta: -1 | 1): RoutingRule[] {
    const to = index + delta;
    if (to < 0 || to >= rules.length) return rules;
    const next = [...rules];
    const moved = next[index];
    const other = next[to];
    if (moved === undefined || other === undefined) return rules;
    next[index] = other;
    next[to] = moved;
    return next;
}

/** El destino de un `<select>` (`user:usr_…` o `team:itm_…`) y al revés. */
export function targetValue(to: RuleTarget): string {
    return 'team' in to ? `team:${to.team}` : `user:${to.user}`;
}

export function parseTarget(value: string): RuleTarget {
    return value.startsWith('team:') ? { team: value.slice(5) } : { user: value.replace(/^user:/, '') };
}

/** El tope de chats abiertos escrito: vacío = sin tope; fuera del rango, null (no se puede guardar). */
export function parseMaxOpen(text: string, max: number): number | null | 'invalid' {
    const v = text.trim();
    if (v === '') return null;
    if (!/^\d+$/.test(v)) return 'invalid';
    const n = Number(v);
    return n >= 1 && n <= max ? n : 'invalid';
}

export interface RoutingDraft {
    auto_assign: boolean;
    rules: RoutingRule[];
    routing: RoutingOptions;
}

export function routingBody(d: RoutingDraft): RoutingDraft {
    return { auto_assign: d.auto_assign, rules: d.rules.map(cleanRule), routing: d.routing };
}

/** Lo que dice la historia del chat cuando alguien lo recibe por el reparto (`assigned` con `via`). */
export type AssignedVia = 'rule' | 'team' | 'sticky' | 'turns' | 'least_busy' | 'late' | 'shared';

/** Las personas disponibles de un equipo y cuántas son. */
export function teamAvailability(team: InboxTeam): { online: number; total: number } {
    return { online: team.members.filter((m) => m.online).length, total: team.members.length };
}

export interface TeamDraft {
    name: string;
    members: string[];
    method: RoutingMethod;
}

export function teamDraft(team?: InboxTeam): TeamDraft {
    return team ? { name: team.name, members: team.members.map((m) => m.id), method: team.method } : { name: '', members: [], method: 'round_robin' };
}

export function toggleMember(members: string[], id: string): string[] {
    return members.includes(id) ? members.filter((m) => m !== id) : [...members, id];
}

export function teamProblem(d: TeamDraft, others: InboxTeam[], editingId?: string): 'name' | 'taken' | null {
    const name = d.name.trim();
    if (name === '') return 'name';
    return others.some((t) => t.id !== editingId && t.name.trim().toLocaleLowerCase() === name.toLocaleLowerCase()) ? 'taken' : null;
}

// --- Consultas -------------------------------------------------------------------------------------------------------

export const teamKeys = {
    list: (ws: string) => ['ws', ws, 'inbox', 'teams'] as const,
};

export function useInboxTeams(ws: string, enabled = true) {
    const qc = useQueryClient();
    // Cuántos hay disponibles cambia con el estado de cada quien (0.88.0).
    usePrivateChannel(`workspace.${ws}.inbox`, 'inbox.people', () => void refreshLive(qc, teamKeys.list(ws)));
    return useQuery({
        queryKey: teamKeys.list(ws),
        queryFn: ({ signal }) => api.get<{ data: InboxTeam[]; max: number }>(`${wsPath(ws)}/inbox/teams`, signal),
        enabled,
        placeholderData: keepPreviousData,
        staleTime: 30_000,
    });
}

export function useSaveTeam(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ id, body }: { id?: string; body: TeamDraft }) =>
            id ? api.put<{ id: string }>(`${wsPath(ws)}/inbox/teams/${id}`, body) : api.post<{ id: string }>(`${wsPath(ws)}/inbox/teams`, body),
        onSuccess: () => void qc.invalidateQueries({ queryKey: teamKeys.list(ws) }),
    });
}

export function useDeleteTeam(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (id: string) => api.delete<{ ok: boolean }>(`${wsPath(ws)}/inbox/teams/${id}`),
        onSuccess: () => {
            void qc.invalidateQueries({ queryKey: teamKeys.list(ws) });
            // Las reglas que usaban el equipo se quitaron.
            void qc.invalidateQueries({ queryKey: inboxKeys.settings(ws) });
        },
    });
}

type PassResult = ConversationDetail | { id: string; gone: true };

/** POST inbox/conversations/{id}/team: pasa el chat a un equipo (o lo saca con null). `gone`: ya no lo ves. */
export function usePassToTeam(ws: string, conversationId: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (teamId: string | null) => api.post<PassResult>(`${wsPath(ws)}/inbox/conversations/${conversationId}/team`, { team_id: teamId }),
        onSuccess: (data) => {
            if (isGone(data)) qc.removeQueries({ queryKey: inboxKeys.detail(ws, conversationId) });
            else qc.setQueryData(inboxKeys.detail(ws, conversationId), data);
            void qc.invalidateQueries({ queryKey: inboxKeys.lists(ws) });
            void qc.invalidateQueries({ queryKey: teamKeys.list(ws) });
        },
    });
}

export function isGone(r: PassResult): r is { id: string; gone: true } {
    return 'gone' in r;
}
