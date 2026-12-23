import type { TFunction } from 'i18next';
import { formatDate } from '@/lib/format';
import { money } from './model';
import type { ContactRule, DepositType, Service, ServiceForContact, ServiceInput } from './types';

/*
 * Las reglas de un servicio (0.79.0): lo que edita «Para quién es y si se paga», lo que se guarda y cómo se dice en
 * palabras. Quién puede agendar lo decide el servidor (`BookingRules`); aquí no se decide nada.
 */

export const HOLD_OPTIONS = [15, 30, 60, 180, 1440] as const;
export const MAX_OPTIONS = [1, 2, 3, 5] as const;
export const MAX_DAYS = [30, 90, 365] as const;
/** Etiquetas y grupos por regla: el mismo tope del servidor. */
export const RULE_MAX = 10;
const REFUND_HOURS = 24;
export const DEPOSIT_TYPES: DepositType[] = ['full', 'percent', 'fixed'];
/** Los topes del porcentaje: los mismos del servidor. */
export const DEPOSIT_PERCENT = [10, 90] as const;

export type Audience = 'anyone' | 'some' | 'team';

export interface RulesForm {
    audience: Audience;
    access_rule: ContactRule;
    on_page: boolean;
    on_chat: boolean;
    offer_when: string;
    max_per_contact: number | null;
    /** null: en total. */
    max_per_contact_days: number | null;
    paid: boolean;
    hold_minutes: number;
    payment_account_id: string | null;
    /** Cuánto paga para reservar (0.82.0). Cada valor aparte: un 30 % no se vuelve $30 al cambiar de opción. */
    deposit_type: DepositType;
    deposit_percent: string;
    deposit_fixed: string;
    free_rule: ContactRule;
    refund: boolean;
    refund_hours: number;
}

const rule = (r: ContactRule | null | undefined): ContactRule => ({ tags: r?.tags ?? [], segments: r?.segments ?? [] });
const isEmpty = (r: ContactRule) => r.tags.length === 0 && r.segments.length === 0;

/** Quién lo puede agendar. Sin página ni chat, un servicio abierto solo lo agenda el equipo. */
export function audienceOf(s: Pick<Service, 'access' | 'on_page' | 'on_chat'>): Audience {
    if (s.access === 'restricted') return 'some';
    return s.on_page === false && s.on_chat === false ? 'team' : 'anyone';
}

export function initialRules(service: Service | null): RulesForm {
    return {
        audience: service === null ? 'anyone' : audienceOf(service),
        access_rule: rule(service?.access_rule),
        on_page: service?.on_page ?? true,
        on_chat: service?.on_chat ?? true,
        offer_when: service?.offer_when ?? '',
        max_per_contact: service?.max_per_contact ?? null,
        max_per_contact_days: service?.max_per_contact_days ?? null,
        paid: service?.payment_mode === 'before',
        hold_minutes: service?.hold_minutes ?? 30,
        payment_account_id: service?.payment_account_id ?? null,
        deposit_type: service?.deposit?.type ?? 'full',
        deposit_percent: service?.deposit?.type === 'percent' ? (service.deposit.value ?? '') : '',
        deposit_fixed: service?.deposit?.type === 'fixed' ? (service.deposit.value ?? '') : '',
        free_rule: rule(service?.free_rule),
        refund: service?.refund_hours !== null,
        refund_hours: service?.refund_hours ?? REFUND_HOURS,
    };
}

/** Cambia para quién es: al dejar de ser «Solo tu equipo» vuelve a ofrecerse, para que no quede escondido sin querer. */
export function withAudience(form: RulesForm, audience: Audience): RulesForm {
    const hidden = !form.on_page && !form.on_chat;
    return { ...form, audience, ...(audience !== 'team' && hidden ? { on_page: true, on_chat: true } : {}) };
}

/** Lo escrito en «Cuánto paga para reservar», sin espacios; vacío con «Todo». */
const depositValue = (form: RulesForm): string => (form.deposit_type === 'percent' ? form.deposit_percent : form.deposit_type === 'fixed' ? form.deposit_fixed : '').trim();

/** Las monedas que se cobran sin decimales, como `DepositAmount` en el servidor. */
const WHOLE = ['COP', 'CLP'];

/**
 * La cuenta mientras se escribe (0.82.0): cuánto paga al reservar y cuánto queda. Solo es la vista previa del formulario; lo
 * que vale es lo que responde el servidor al guardar (`deposit`). null si falta un dato o no es un anticipo.
 */
export function depositPreview(form: RulesForm, price: string, currency: string): { amount: number; balance: number } | null {
    const value = Number(depositValue(form));
    const cents = Math.round(Number(price) * 100);
    if (form.deposit_type === 'full' || !Number.isFinite(value) || !(cents > 0) || value <= 0) return null;
    if (form.deposit_type === 'percent' && (!Number.isInteger(value) || value < DEPOSIT_PERCENT[0] || value > DEPOSIT_PERCENT[1])) return null;
    const unit = WHOLE.includes(currency) ? 100 : 1;
    // En centavos enteros: 80.000 × 30 / 100, hacia arriba a la unidad de la moneda.
    const part = form.deposit_type === 'percent' ? Math.ceil((cents * value) / 100 / unit) * unit : Math.ceil(Math.round(value * 100) / unit) * unit;
    return part >= cents ? null : { amount: part / 100, balance: (cents - part) / 100 };
}

/** Un valor fijo que no es menor que el precio: el servicio cobraría todo. */
export function depositTooHigh(form: RulesForm, price: string): boolean {
    return form.deposit_type === 'fixed' && Number(price) > 0 && Number(form.deposit_fixed) >= Number(price);
}

/** El anticipo solo se manda si se cobra antes y cambió algo: un servicio que cobra todo se guarda como siempre. */
function depositPayload(form: RulesForm, service: Service | null): ServiceInput {
    const before = service?.deposit?.type ?? 'full';
    if (!form.paid || (form.deposit_type === 'full' && before === 'full')) return {};
    return { deposit_type: form.deposit_type, deposit_value: depositValue(form) || null };
}

/** Lo que se guarda. La cuenta de cobros solo va si cambió: una que se desconectó no impide guardar otra cosa. */
export function rulesPayload(form: RulesForm, service: Service | null): ServiceInput {
    const team = form.audience === 'team';
    return {
        access: form.audience === 'some' ? 'restricted' : 'public',
        access_rule: form.audience === 'some' && !isEmpty(form.access_rule) ? form.access_rule : null,
        on_page: !team && form.on_page,
        on_chat: !team && form.on_chat,
        offer_when: form.offer_when.trim() || null,
        max_per_contact: form.max_per_contact,
        max_per_contact_days: form.max_per_contact === null ? null : form.max_per_contact_days,
        payment_mode: form.paid ? 'before' : 'none',
        hold_minutes: form.hold_minutes,
        free_rule: form.paid && !isEmpty(form.free_rule) ? form.free_rule : null,
        refund_hours: form.refund ? form.refund_hours : null,
        ...(form.payment_account_id !== (service?.payment_account_id ?? null) ? { payment_account_id: form.payment_account_id } : {}),
        ...depositPayload(form, service),
    };
}

/** «30 minutos», «1 hora», «24 horas». */
export function holdLabel(minutes: number, t: TFunction): string {
    return minutes % 60 === 0 ? t('agenda.rules.pay.hours', { count: minutes / 60 }) : t('agenda.rules.pay.minutes', { n: minutes });
}

/** El resumen que se escribe solo al final de la sección. */
export function rulesSummary(form: RulesForm, price: string, ws: { currency: string; locale: string }, t: TFunction): string {
    const where = form.on_page && form.on_chat ? 'both' : form.on_page ? 'page' : form.on_chat ? 'chat' : 'team';
    const out = [
        form.audience === 'team' || (form.audience === 'anyone' && where === 'team')
            ? t('agenda.rules.summary.team')
            : form.audience === 'some'
              ? t(form.on_chat ? 'agenda.rules.summary.some' : 'agenda.rules.summary.someLink')
              : t(`agenda.rules.summary.anyone.${where}`),
    ];
    if (form.max_per_contact !== null) {
        out.push(
            form.max_per_contact_days === null
                ? t('agenda.rules.summary.maxTotal', { count: form.max_per_contact })
                : t('agenda.rules.summary.maxDays', { count: form.max_per_contact, days: form.max_per_contact_days }),
        );
    }
    const deposit = form.paid ? depositPreview(form, price, ws.currency) : null;
    if (form.paid) {
        const time = holdLabel(form.hold_minutes, t);
        if (deposit !== null) {
            const amount = money(deposit.amount, ws.currency, ws.locale);
            out.push(
                form.deposit_type === 'percent' ? t('agenda.rules.summary.depositPercent', { amount, percent: form.deposit_percent.trim(), time }) : t('agenda.rules.summary.deposit', { amount, time }),
                t('agenda.rules.summary.rest', { amount: money(deposit.balance, ws.currency, ws.locale) }),
            );
        } else if (form.deposit_type !== 'full' && !depositTooHigh(form, price)) {
            // Falta el precio o el valor: todavía no hay cuenta que decir.
            out.push(t('agenda.rules.summary.depositNoPrice', { time }));
        } else if (Number(price) > 0) {
            out.push(t('agenda.rules.summary.paid', { amount: money(price, ws.currency, ws.locale), time }));
        } else {
            out.push(t('agenda.rules.summary.paidNoPrice', { time }));
        }
        if (!isEmpty(form.free_rule)) out.push(t('agenda.rules.summary.free'));
        // Con un anticipo se devuelve lo que haya pagado hasta ese momento, no el precio.
        const back = deposit !== null ? 'agenda.rules.summary.refundPaid' : 'agenda.rules.summary.refund';
        out.push(!form.refund ? t('agenda.rules.summary.noRefund') : form.refund_hours === 0 ? t(`${back}Always`) : t(back, { count: form.refund_hours }));
    }
    return out.join(' ');
}

/** Lo que paga para reservar un servicio con anticipo, según el servidor; null si cobra todo. */
export function serviceDeposit(s: Pick<Service, 'payment_mode' | 'deposit'>): { amount: string; balance: string } | null {
    const d = s.deposit;
    return s.payment_mode === 'before' && d !== undefined && d.type !== 'full' && d.amount !== null && Number(d.balance) > 0 ? { amount: d.amount, balance: d.balance ?? '0.00' } : null;
}

/** Las reglas de un servicio en etiquetas cortas, para la lista. Uno de siempre (abierto y gratis) no lleva ninguna. */
export function ruleBadges(s: Service, ws: { currency: string; locale: string }, t: TFunction): string[] {
    const out: string[] = [];
    const audience = audienceOf(s);
    if (audience === 'team') out.push(t('agenda.rules.badge.team'));
    if (audience === 'some') {
        const { tags, segments } = rule(s.access_rule);
        out.push(tags.length === 1 && segments.length === 0 ? t('agenda.rules.badge.tag', { tag: tags[0] }) : t('agenda.rules.badge.some'));
    }
    if (audience === 'anyone' && s.on_page === false) out.push(t('agenda.rules.badge.chat'));
    if (audience === 'anyone' && s.on_chat === false) out.push(t('agenda.rules.badge.page'));
    const deposit = serviceDeposit(s);
    if (s.payment_mode === 'before') out.push(deposit !== null ? t('agenda.rules.badge.deposit', { amount: money(deposit.amount, ws.currency, ws.locale) }) : t('agenda.rules.badge.paid'));
    if (typeof s.max_per_contact === 'number') out.push(t('agenda.rules.badge.max', { count: s.max_per_contact }));
    return out;
}

/** Si tiene su propia dirección en la página pública: solo entonces se puede copiar y abrir. */
export function onPublicPage(s: Service): boolean {
    return s.active && audienceOf(s) === 'anyone' && s.on_page !== false && s.issue !== 'payment_off';
}

/** ¿La página de reservas abre? Sin un servicio que ofrecer responde «no existe» (`BookingPageController`, 0.81.0). */
export function pageOpens(services: Service[]): boolean {
    return services.some(onPublicPage) || usesPersonalLinks(services);
}

/** Hay algo que solo abre un enlace personal: la página ofrece «Pide tu enlace» (como `BookingRules::usesLinks`). */
export function usesPersonalLinks(services: Service[]): boolean {
    return services.some((s) => s.active && (s.access === 'restricted' || (s.payment_mode === 'before' && s.on_page !== false && !isEmpty(rule(s.free_rule)))));
}

/** Qué le pasa a una persona con un servicio, en palabras: «Gratis: Plan de soporte», «No: ya lo usó el 12 dic 2026». */
export function decisionText({ decision: d, last_at }: ServiceForContact, ws: { timezone: string; locale: string }, t: TFunction): string {
    if (d.allowed) {
        if (d.payment === 'before') {
            const [amount, balance] = [money(d.amount, d.currency ?? 'COP', ws.locale), money(d.balance ?? null, d.currency ?? 'COP', ws.locale)];
            return Number(d.balance ?? 0) > 0 ? t('agenda.rules.try.paysPart', { amount, balance }) : t('agenda.rules.try.pays', { amount });
        }
        if (d.payment === 'free') return t('agenda.rules.try.free', { because: d.because ?? '' });
        if (d.payment === 'package') return t('agenda.rules.try.package', { name: d.package?.name ?? '' });
        return d.because === null ? t('agenda.rules.try.yes') : t('agenda.rules.try.yesBecause', { because: d.because });
    }
    if (d.reason === 'max_reached' && last_at) return t('agenda.rules.try.no.usedOn', { date: formatDate(last_at, ws.locale, ws.timezone) });
    return t(`agenda.rules.try.no.${d.reason ?? 'restricted'}`);
}
