import type { UniqueCodeKind, UniqueCodesInput, UniqueCodesSettings } from './types';

/*
 * Código de un solo uso por clic para afiliados (0.56.0, modulos.md M14), lógica pura del formulario: lo que se edita,
 * lo que se envía y por qué no se puede guardar. El servidor valida todo de nuevo (UniqueCodes).
 */

export const UNIQUE_CODE_KINDS: UniqueCodeKind[] = ['percent', 'fixed_cart', 'free_shipping'];
/** Lo más que dura un código (UniqueCodes::MAX_DAYS). */
export const UNIQUE_CODES_MAX_DAYS = 60;

export interface UniqueCodesDraft {
    enabled: boolean;
    kind: UniqueCodeKind;
    amount: string;
    days: string;
}

const num = (v: string): number => {
    const x = Number(v.replace(',', '.'));
    return Number.isFinite(x) ? x : NaN;
};

/** El borrador desde el afiliado (apagado, 10 % y 7 días si es nuevo). */
export function toUniqueCodesDraft(settings: UniqueCodesSettings | undefined): UniqueCodesDraft {
    return {
        enabled: settings?.enabled ?? false,
        kind: settings?.kind ?? 'percent',
        amount: settings && settings.kind !== 'free_shipping' ? String(Number(settings.amount)) : '10',
        days: String(settings?.expires_in_days ?? 7),
    };
}

export type UniqueCodesProblem = 'amount' | 'percent' | 'days' | null;

export function uniqueCodesProblem(d: UniqueCodesDraft): UniqueCodesProblem {
    if (!d.enabled) return null;
    const amount = num(d.amount);
    if (d.kind !== 'free_shipping' && !(amount > 0)) return 'amount';
    if (d.kind === 'percent' && amount > 100) return 'percent';
    const days = num(d.days);
    if (!Number.isInteger(days) || days < 1 || days > UNIQUE_CODES_MAX_DAYS) return 'days';
    return null;
}

/**
 * Lo que se envía: nada si nunca se encendió (así un afiliado nuevo no guarda un ajuste vacío); apagado con los valores
 * de antes si se apaga; y el ajuste completo si está encendido.
 */
export function uniqueCodesPayload(d: UniqueCodesDraft, previous: UniqueCodesSettings | undefined): UniqueCodesInput | undefined {
    if (!d.enabled) {
        if (!previous?.enabled) return undefined;
        return { enabled: false, kind: previous.kind, amount: previous.kind === 'free_shipping' ? null : Number(previous.amount), expires_in_days: previous.expires_in_days };
    }
    return { enabled: true, kind: d.kind, amount: d.kind === 'free_shipping' ? null : num(d.amount), expires_in_days: Math.round(num(d.days)) };
}
