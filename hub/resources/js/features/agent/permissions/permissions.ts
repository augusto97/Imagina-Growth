import type { TFunction } from 'i18next';
import { formatMoney } from '@/lib/format';
import type { ActionKind, ActionMode, ActionPermission } from '../actions';
import { chargesLink, skillsLink } from '../origin';
import type { CaseDetail } from './CaseSetup';

/*
 * El permiso de cada cosa que hace el agente (0.90.0, docs/diseno/conexiones-abiertas.md §5): tipos de `agent/permissions` y las
 * palabras de cada fila. Una acción del negocio trae el suyo en `agent/actions` (`mode`); lo que el agente ya sabía hacer, aquí.
 */

/** En el orden en que se eligen: de la más suelta a la más estricta. */
export const MODES = ['alone', 'customer', 'team', 'off'] as const satisfies readonly ActionMode[];

export const OWN_KEYS = ['coupon', 'charge', 'quote', 'open_case', 'cancel_appointment', 'reschedule_appointment'] as const;
export type OwnKey = (typeof OWN_KEYS)[number];

/** Lo que le falta para hacerla: la habilidad, con qué hacerla, publicar, la cuenta para cobrar, que cobre en esa moneda o decir hasta cuánto. */
export type OwnNeed = 'skill' | 'setup' | 'publish' | 'account' | 'currency' | 'limit';

export interface CouponOffer {
    coupon: string;
    offer: string | null;
    min: string | null;
}

export interface OwnThing {
    key: OwnKey;
    name: string;
    permission: ActionPermission;
    /** Lo que hace hoy. */
    mode: ActionMode;
    /** Lo que hará al publicar, si es otra cosa. */
    next: ActionMode | null;
    needs: OwnNeed | null;
    /** Los agentes que la hacen, si no son todos. */
    given_by: string[];
    detail: {
        offers?: CouponOffer[];
        items?: { concept: string; amount: string; kind: string }[];
        more?: number;
        currency?: string | null;
        packages?: string[];
        /** Hasta cuánto cotiza sin que el equipo la vea (0.92.0), en `currency`; null si nadie lo ha dicho. */
        limit?: string | null;
    } & Partial<CaseDetail>;
}

export interface PermissionsResponse {
    items: OwnThing[];
    /** Ya leyó qué significa «La usa sola» en este negocio: el aviso sale una vez. */
    alone_understood: boolean;
    can_manage: boolean;
}

/** Las que se pueden elegir: a una que solo consulta no hay nada que el cliente le confirme (si la tiene, sigue ahí). */
export function modesFor(kind: ActionKind, current: ActionMode | null = null): ActionMode[] {
    return MODES.filter((m) => m !== 'customer' || kind === 'write' || current === 'customer');
}

/** Lo que se ve elegido: si hay algo sin publicar, cómo queda al publicarlo. */
export function shownMode(row: Pick<OwnThing, 'mode' | 'next'>): ActionMode {
    return row.next ?? row.mode;
}

/** ¿Primero le falta algo sin lo que no hay nada que elegir? */
export function blocked(row: Pick<OwnThing, 'needs'>): boolean {
    return row.needs === 'skill' || row.needs === 'setup';
}

/** «A, B y C». */
export function listOf(names: string[], locale: string): string {
    return new Intl.ListFormat(locale, { type: 'conjunction' }).format(names);
}

/** Con qué la hace, en una frase: el cupón y lo que ofrece, lo que puede cobrar, cuál cita. */
export function whatItDoes(t: TFunction, row: OwnThing, locale: string, currency: string): string {
    if (row.key === 'coupon') {
        // Lo que ofrece lo escribió el negocio: con su punto o sin él, la frase lleva uno.
        const offers = (row.detail.offers ?? []).map((o) => ({ ...o, offer: o.offer?.replace(/[.\s]+$/, '') || null }));
        const min = (o: CouponOffer) => (o.min !== null ? formatMoney(o.min, currency, locale) : null);
        const only = offers.length === 1 ? offers[0] : undefined;
        if (only) {
            const words = t(only.offer !== null ? 'actionPermission.own.coupon.one' : 'actionPermission.own.coupon.bare', { coupon: only.coupon, offer: only.offer ?? '' });
            const from = min(only);
            return from !== null ? t('actionPermission.own.coupon.from', { words, min: from }) : t('actionPermission.own.sentence', { words });
        }
        if (offers.length > 1) {
            return t('actionPermission.own.coupon.many', { list: listOf(offers.map((o) => (o.offer !== null ? `${o.coupon} (${o.offer})` : o.coupon)), locale) });
        }
        return t('actionPermission.own.coupon.none');
    }
    if (row.key === 'charge') {
        const money = row.detail.currency ?? currency;
        const items = (row.detail.items ?? []).map((i) => `${i.concept} (${formatMoney(i.amount, money, locale)})`);
        const more = row.detail.more ?? 0;
        const packages = row.detail.packages ?? [];
        const names = more > 0 ? [...items, t('actionPermission.own.charge.more', { count: more })] : items;
        const out: string[] = [];
        if (names.length > 0) out.push(t('actionPermission.own.charge.items', { list: listOf(names, locale) }));
        if (packages.length > 0) out.push(t(names.length > 0 ? 'actionPermission.own.charge.packagesToo' : 'actionPermission.own.charge.packages', { count: packages.length, list: listOf(packages, locale) }));
        return out.length > 0 ? out.join(' ') : t('actionPermission.own.charge.none');
    }
    if (row.key === 'open_case') return t('casesAgent.what');
    return t(`actionPermission.own.${row.key}.what`);
}

/** Lo de «Abrir un caso» (0.93.0); null en las demás. */
export function caseDetail({ key, detail }: Pick<OwnThing, 'key' | 'detail'>): CaseDetail | null {
    const { when, default: usual, custom = false, kinds = [], to = null, complaints_pass = false } = detail;
    return key === 'open_case' && when !== undefined && usual !== undefined ? { when, default: usual, custom, kinds, to, complaints_pass } : null;
}

/** Dónde se arregla lo que le falta. */
export function needLink(row: Pick<OwnThing, 'key' | 'needs'>, ws: string): { to: string; label: string } | null {
    switch (row.needs) {
        case 'skill':
            return { to: skillsLink(ws), label: 'actionPermission.needs.toSkills' };
        case 'setup':
            return row.key === 'charge' ? { to: chargesLink(ws), label: 'actionPermission.needs.toCharges' } : { to: skillsLink(ws), label: 'actionPermission.needs.toCoupon' };
        case 'account':
            return { to: `/w/${ws}/conexiones?tarjeta=payments`, label: 'actionPermission.needs.toAccount' };
        case 'currency':
            return { to: chargesLink(ws), label: 'actionPermission.needs.toCurrency' };
        default:
            return null;
    }
}
