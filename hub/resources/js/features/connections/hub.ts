import type { Site } from '@/api/types';
import { lineState } from '@/features/any-web/logic';
import { type ChannelAccount, type ChannelKind, isConnected, UNOFFICIAL_PROVIDERS } from '@/features/channels/api';
import type { Destination, Platform } from '@/features/measurement/api';
import { onlySpend } from '@/features/measurement/logic';
import type { Mailbox } from '@/features/mailboxes/api';
import { receivingStatus } from '@/features/mailboxes/model';
import type { SheetsOverview } from '@/features/sheets/api';
import type { Connection, ProviderInfo } from './api';

/*
 * Conexiones, el centro único (docs/diseno/rediseno-v2.md §3): todo lo que se conecta, agrupado y con su estado en
 * palabras. Lógica pura (probada con Vitest): de las respuestas de sitios, canales, conexiones y destinos de Medición sale
 * el estado de cada tarjeta. Los textos viven en `connections.hub.status.<clave>`.
 */

export type CardKey = 'web' | 'capture' | 'shipping' | 'payments' | 'whatsapp' | 'messenger' | 'instagram' | 'email' | 'sms' | 'meta' | 'google' | 'tiktok' | 'linkedin' | 'calendar' | 'sheets';

export type GroupKey = 'web' | 'conversations' | 'payments' | 'email' | 'ads' | 'agenda' | 'sheets';

/** `on`: funcionando; `attention`: conectada pero algo falta o falla; `off`: sin conectar. */
export type CardTone = 'on' | 'attention' | 'off';

export interface CardStatus {
    tone: CardTone;
    /** Clave del texto en `connections.hub.status`. */
    label: string;
    params?: Record<string, string | number>;
    /** Una línea de detalle (el número, el dominio, la cuenta…), ya lista para mostrar. */
    detail?: string | null;
}

/** Las conversaciones van primero (0.34.0, A12): WhatsApp es lo primero que se conecta. */
export const GROUPS: { key: GroupKey; cards: CardKey[] }[] = [
    { key: 'conversations', cards: ['whatsapp', 'messenger', 'instagram'] },
    // Cobros (0.51.0) junto a las conversaciones: el enlace de pago sale del chat.
    { key: 'payments', cards: ['payments'] },
    { key: 'web', cards: ['web', 'capture', 'shipping'] },
    { key: 'email', cards: ['email', 'sms'] },
    // LinkedIn (0.66.0): leads de sus formularios y conversiones; deja lista la página para los comentarios.
    { key: 'ads', cards: ['meta', 'google', 'tiktok', 'linkedin'] },
    { key: 'agenda', cards: ['calendar'] },
    // Google Sheets (0.90.0): una copia de los clientes, las ventas y las citas, al día sola. Solo quien administra el negocio.
    { key: 'sheets', cards: ['sheets'] },
];

export const CARD_KEYS: CardKey[] = GROUPS.flatMap((g) => g.cards);

/** `?tarjeta=` válida (las rutas viejas y los avisos abren la tarjeta así). */
export function cardFromParam(value: string | null | undefined): CardKey | null {
    const aliases: Record<string, CardKey> = {
        correo: 'email',
        sitio: 'web',
        sitios: 'web',
        captura: 'capture',
        agenda: 'calendar',
        calendario: 'calendar',
        meta_whatsapp: 'whatsapp',
        imagina_whats: 'whatsapp',
        envios: 'shipping',
        cobros: 'payments',
        pagos: 'payments',
        mercadopago: 'payments',
        wompi: 'payments',
        hojas: 'sheets',
        google_sheets: 'sheets',
    };
    if (!value) return null;
    if ((CARD_KEYS as string[]).includes(value)) return value as CardKey;
    return aliases[value] ?? null;
}

/**
 * Lo que no se pudo conectar (`?fallo=meta&motivo=…&detalle=…`, 0.81.0), en la hoja de su tarjeta. La app de Meta es la misma
 * para los anuncios, Messenger e Instagram: se ve en las tres.
 */
export function failureFor(card: CardKey | null, params: URLSearchParams): { provider: string; motivo: string | null; detalle: string | null } | null {
    const provider = params.get('fallo');
    const own = cardFromParam(provider);
    if (card === null || provider === null || own === null) return null;
    if (own !== card && !(own === 'meta' && (card === 'messenger' || card === 'instagram'))) return null;
    return { provider, motivo: params.get('motivo'), detalle: params.get('detalle') };
}

/** Conectada a medias, sin que nada falle: ayuda más el paso a paso que la lista de problemas. */
const HALFWAY = ['pickAccounts', 'pending', 'webPending', 'emailDns', 'mailWaiting', 'mailConfirm', 'mailOnly', 'mailStopped', 'paused', 'channelPaused'];

/** Cómo sale la guía de la tarjeta (0.81.0): con lo que suele fallar si algo falla, con los pasos si falta conectar, o plegada. */
export function guideMode(status: CardStatus | undefined, failed: boolean): 'failing' | 'open' | 'closed' {
    if (failed) return 'failing';
    // Lo de otro asistente (0.87.0) trae sus propios pasos en la tarjeta.
    if (status === undefined || status.tone === 'on' || status.label === 'otherAssistant') return 'closed';
    return status.tone === 'attention' && !HALFWAY.includes(status.label) ? 'failing' : 'open';
}

/** `?iw=autorizado`: volvió de autorizar en Imagina Whats y falta elegir el número (WhatsAppSheet). */
export const IW_AUTHORIZED = 'autorizado';

/**
 * La vuelta de autorizar Imagina Whats (0.34.0, A14) no es una conexión terminada: con `estado=ok` no se avisa
 * «conectado», se abre la tarjeta de WhatsApp con el paso de elegir el número.
 */
export const authorizedImaginaWhats = (provider: string | null, status: string | null): boolean => provider === 'imagina_whats' && status === 'ok';

/** De `canales?tab=…` (la pantalla de antes) a la tarjeta que corresponde; la supresión vive en Privacidad. */
export function channelsTabTarget(tab: string | null): { to: 'card'; card: CardKey } | { to: 'suppressions' } | { to: 'hub' } {
    switch (tab) {
        case 'email':
            return { to: 'card', card: 'email' };
        case 'whatsapp':
        case 'messenger':
        case 'instagram':
        case 'sms':
            return { to: 'card', card: tab };
        case 'suppressions':
            return { to: 'suppressions' };
        default:
            return { to: 'hub' };
    }
}

/** Tu web: el semáforo del sitio que peor está (sin datos, con atraso), o si la conexión no terminó o se cayó. */
export function webStatus(sites: readonly Site[] | undefined): CardStatus {
    const list = sites ?? [];
    if (list.length === 0) return { tone: 'off', label: 'webNone' };
    const live = list.filter((s) => s.status === 'connected' || s.status === 'degraded');
    const detail = list.map((s) => s.host).join(', ');
    if (live.length === 0) {
        if (list.some((s) => s.status === 'pending')) return { tone: 'attention', label: 'webPending', detail };
        return { tone: 'attention', label: 'webDisconnected', detail };
    }
    // Con la línea de código (0.95.0) no faltan datos: el código ya no está o su web no lo deja cargar.
    if (live.some((s) => s.install === 'script' && (lineState(s) === 'gone' || lineState(s) === 'blocked'))) return { tone: 'attention', label: 'webCode', detail };
    if (live.some((s) => s.health_status?.state === 'no_data')) return { tone: 'attention', label: 'webNoData', detail };
    if (live.some((s) => s.health_status?.state === 'lagging' || s.status === 'degraded')) return { tone: 'attention', label: 'webLagging', detail };
    return { tone: 'on', label: 'webOk', params: { count: live.length }, detail };
}

/**
 * WhatsApp, Messenger, Instagram o SMS: la cuenta en uso (activa) y, si no, la que tiene un problema. `inUse` es si el
 * canal sigue contando en el espacio (`/api/me` → `connections.channels`: uno de conversación desconectado que ya tiene
 * conversaciones): entonces no está «sin conectar» sino desconectado, con su historial esperando que lo reconectes.
 */
export function channelStatus(accounts: readonly ChannelAccount[] | undefined, kind: Exclude<ChannelKind, 'email'>, inUse = false): CardStatus {
    const list = (accounts ?? []).filter((a) => a.channel === kind && a.status !== 'disconnected');
    const active = list.filter(isConnected);
    // Solo con el número que Meta está reconectando: la tarjeta lo dice en lugar de «Conectado» (0.75.0).
    const moving = active.length > 0 && active.every((a) => a.status === 'reconnecting') ? active[0] : undefined;
    if (moving) return { tone: 'attention', label: 'reconnecting', detail: moving.identity ?? moving.display_name };
    // Conectado, pero no está enviando o Meta le prohibió algo (0.77.0).
    const failing = active.find((a) => a.problem) ?? active.find((a) => a.restriction && (a.restriction.start || a.restriction.reply));
    if (failing) return { tone: 'attention', label: failing.problem ? 'problem' : 'restricted', detail: failing.identity ?? failing.display_name };
    // Otro asistente se quedó con sus chats (0.87.0); quien los reparte a propósito pidió no avisar.
    const elsewhere = active.find((a) => a.other_assistant?.level === 'all' && !a.other_assistant.quiet);
    if (elsewhere) return { tone: 'attention', label: 'otherAssistant', detail: elsewhere.identity ?? elsewhere.display_name };
    if (active.length > 0) {
        const first = active.find((a) => a.is_default) ?? active[0];
        // Por Imagina Whats o Zender está bien conectado (0.79.0): se dice por dónde, no se marca como algo por revisar. Sus
        // límites están en la tarjeta.
        const via = active.every((a) => UNOFFICIAL_PROVIDERS.includes(a.provider)) ? active[0]?.provider : undefined;
        const detail = first?.identity ?? first?.display_name ?? null;
        if (via && active.length === 1) return { tone: 'on', label: via === 'zender' ? 'viaZender' : 'viaImaginaWhats', detail };
        return { tone: 'on', label: 'connected', params: { count: active.length }, detail };
    }
    const problem = list.find((a) => a.status === 'error') ?? list.find((a) => a.status === 'paused') ?? list.find((a) => a.status === 'pending');
    if (problem) return { tone: 'attention', label: problem.status === 'error' ? 'error' : problem.status === 'paused' ? 'channelPaused' : 'pending', detail: problem.identity ?? problem.display_name };
    return inUse ? { tone: 'attention', label: 'disconnected' } : { tone: 'off', label: 'notConnected' };
}

/**
 * Correo: lo que se envía y, desde la 0.96.0, lo que se recibe (`boxes`). Manda lo que falla; con las dos cosas bien, se dicen juntas. Recibir
 * sin tener con qué enviar es quedarse a medias: los correos entran y no se pueden contestar.
 */
export function emailStatus(accounts: readonly ChannelAccount[] | undefined, boxes?: readonly Mailbox[]): CardStatus {
    const sending = sendingStatus(accounts);
    const receiving = receivingStatus(boxes);
    if (receiving === null || sending.label === 'problem') return sending;
    if (receiving.label === 'mailStopped' || receiving.label === 'mailConfirm') return receiving;
    if (sending.tone === 'attention') return sending;
    if (receiving.tone === 'attention') return receiving;
    return sending.tone === 'on' ? { ...sending, label: 'emailBoth' } : { tone: 'attention', label: 'mailOnly', detail: receiving.detail };
}

/** Lo que se envía: el dominio propio por la plataforma (SES, con su DNS), la cuenta del cliente en un proveedor con API (0.58.0: Brevo, Mailgun…) o un servidor SMTP propio. */
function sendingStatus(accounts: readonly ChannelAccount[] | undefined): CardStatus {
    const list = (accounts ?? []).filter((a) => a.channel === 'email' && a.status !== 'disconnected');
    const active = list.find((a) => a.status === 'active' && a.is_default) ?? list.find((a) => a.status === 'active');
    const broken = list.find((a) => a.status === 'active' && a.problem);
    if (broken) return { tone: 'attention', label: 'problem', detail: broken.from_email ?? broken.domain ?? broken.identity };
    if (active) {
        return { tone: 'on', label: active.provider === 'smtp' ? 'emailSmtp' : 'emailDomain', detail: active.from_email ?? active.domain ?? active.identity };
    }
    const pending = list.find((a) => a.status === 'pending');
    if (pending) return { tone: 'attention', label: 'emailDns', detail: pending.domain ?? pending.identity };
    const failing = list.find((a) => a.status === 'error' || a.status === 'paused');
    if (failing) return { tone: 'attention', label: failing.status === 'error' ? 'error' : 'paused', detail: failing.domain ?? failing.identity };
    return { tone: 'off', label: 'notConnected' };
}

/**
 * Anuncios (Meta, Google, TikTok): conectado con un clic y enviando conversiones; conectado pero sin elegir las cuentas;
 * la conexión venció; o enviando con datos pegados a mano.
 */
export function adsStatus(info: ProviderInfo | undefined, destination: Destination | undefined): CardStatus {
    const connection = info?.connections[0] ?? null;
    const sending = destination !== undefined && destination.status === 'active';
    if (connection && (connection.status === 'expired' || connection.status === 'error' || connection.status === 'revoked')) {
        return { tone: 'attention', label: 'reconnect', detail: connection.account_name };
    }
    if (connection && !destination) return { tone: 'attention', label: 'pickAccounts', detail: connection.account_name };
    if (destination && destination.last_error) return { tone: 'attention', label: 'deliveryError', detail: connection?.account_name ?? destination.pixel_id };
    // Una cuenta publicitaria sin píxel (0.77.0): el gasto y las audiencias funcionan, las ventas no se envían.
    if (sending && onlySpend(destination)) return { tone: 'on', label: 'spendOnly', detail: connection?.account_name ?? null };
    if (sending) return { tone: 'on', label: connection ? 'sending' : 'sendingManual', detail: connection?.account_name ?? destination.pixel_id };
    if (destination) return { tone: 'attention', label: 'paused', detail: destination.pixel_id };
    return { tone: 'off', label: 'notConnected' };
}

/**
 * LinkedIn (0.66.0): sin conectar; hay que reconectar (venció o se cayó); falta elegir la cuenta publicitaria; a la app le
 * faltan productos (la conexión sirve para lo demás); hay errores al enviar conversiones; o conectada.
 */
export function linkedinStatus(info: ProviderInfo | undefined, destination: Destination | undefined): CardStatus {
    const connection = info?.connections[0] ?? null;
    if (connection === null) return { tone: 'off', label: 'notConnected' };
    if (connection.status === 'expired' || connection.status === 'error' || connection.status === 'revoked') {
        return { tone: 'attention', label: 'reconnect', detail: connection.account_name };
    }
    const data = connection.linkedin ?? null;
    const account = data?.ad_accounts.find((a) => a.urn === data.ad_account)?.name ?? connection.account_name;
    if (!data?.ad_account) return { tone: 'attention', label: 'pickAccounts', detail: connection.account_name };
    const missing = data.missing_products.length;
    if (missing > 0) return { tone: 'attention', label: 'linkedinMissing', params: { count: missing }, detail: account };
    if (destination?.last_error) return { tone: 'attention', label: 'deliveryError', detail: account };
    return { tone: 'on', label: 'linkedinOn', detail: account };
}

/** Lo que se pidió a LinkedIn y si quedó: Lead Sync (leads), Conversions API (conversiones) y Community Management (comentarios). */
export const LINKEDIN_USES = ['leads', 'conversions', 'comments'] as const;
export type LinkedInUse = (typeof LINKEDIN_USES)[number];

export function linkedinProducts(connection: Pick<Connection, 'uses' | 'linkedin'> | null): { use: LinkedInUse; granted: boolean }[] {
    const missing = new Set((connection?.linkedin?.missing_products ?? []).map((p) => p.use));
    return LINKEDIN_USES.map((use) => ({ use, granted: connection !== null && connection.uses.includes(use) && !missing.has(use) }));
}

/** Agenda: cuántas personas conectaron su Google Calendar (las citas no se cruzan con su calendario). */
export function calendarStatus(count: number | undefined, problems = 0): CardStatus {
    if (problems > 0) return { tone: 'attention', label: 'calendarReconnect', params: { count: problems } };
    return count && count > 0 ? { tone: 'on', label: 'calendarOn', params: { count } } : { tone: 'off', label: 'notConnected' };
}

/** Google Sheets (0.90.0): cuántas hojas se están llenando y si alguna necesita a alguien. */
export function sheetsStatus(overview: SheetsOverview | undefined): CardStatus | undefined {
    if (overview === undefined) return undefined;
    const { status, uses, account: detail } = overview;
    if (status === 'none') return { tone: 'off', label: 'notConnected' };
    if (status === 'expired') return { tone: 'attention', label: 'reconnect', detail };
    if (uses.broken > 0) return { tone: 'attention', label: 'sheetsBroken', params: { count: uses.broken }, detail };
    return uses.exports > 0 ? { tone: 'on', label: 'sheetsOn', params: { count: uses.exports }, detail } : { tone: 'on', label: 'connected', params: { count: 1 }, detail };
}

/** El destino de Medición de cada plataforma (uno por plataforma; si hay varios, el activo). */
export function destinationFor(destinations: readonly Destination[] | undefined, platform: Platform): Destination | undefined {
    const list = (destinations ?? []).filter((d) => d.platform === platform);
    return list.find((d) => d.status === 'active') ?? list[0];
}

/** ¿El destino envía los clics que valen (WhatsApp, llamar, correo) como conversión? Apagado por defecto. */
export function sendsCtaClicks(destination: Pick<Destination, 'events_enabled'> | undefined): boolean {
    return (destination?.events_enabled ?? []).includes('cta.clicked');
}

/** La lista de eventos con los clics que valen prendidos o apagados (el resto queda igual). */
export function toggleCtaClicks(events: readonly string[], on: boolean): string[] {
    const rest = events.filter((e) => e !== 'cta.clicked');
    return on ? [...rest, 'cta.clicked'] : rest;
}

/** Cuántas de las tarjetas que aplican están funcionando, y cuáles faltan (para el resumen de arriba). */
export function summarize(statuses: Partial<Record<CardKey, CardStatus>>, keys: readonly CardKey[]): { on: number; total: number; attention: CardKey[] } {
    let on = 0;
    const attention: CardKey[] = [];
    for (const key of keys) {
        const s = statuses[key];
        if (s?.tone === 'on') on++;
        if (s?.tone === 'attention') attention.push(key);
    }
    return { on, total: keys.length, attention };
}

/* Conexiones con el siguiente paso (0.34.0, revisión de módulos A12). */

export type BusinessType = 'store' | 'services' | 'both' | null | undefined;
export type SiteState = 'connected' | 'disconnected' | 'pending' | 'none' | null | undefined;

/**
 * Lo esencial según el tipo de negocio, **WhatsApp primero** (es el centro del producto, enfoque-v3.md): una tienda
 * necesita su web; un negocio de servicios sin WordPress no (capta con la página de captura y el QR) y puede llegar a
 * completo. La web cuenta si es tienda, si ya empezó a conectarla o si no se sabe el tipo y hay un sitio. Sin permiso
 * para ver los sitios, la web no cuenta.
 */
export function essentialsFor(ctx: { businessType: BusinessType; site: SiteState; canSeeSites: boolean }): CardKey[] {
    const hasSite = ctx.site !== undefined && ctx.site !== null && ctx.site !== 'none';
    const needsWeb = ctx.canSeeSites && (ctx.businessType === 'store' || ctx.businessType === 'both' || hasSite);
    return needsWeb ? ['whatsapp', 'web', 'email', 'meta'] : ['whatsapp', 'email', 'meta'];
}

/**
 * El siguiente paso: primero lo esencial que pide atención (está conectado pero falla) y, si no hay, lo esencial sin
 * conectar, en el orden de `essentialsFor`. `null`: todo lo esencial funciona (o todavía no se sabe el estado).
 */
export function nextStep(statuses: Partial<Record<CardKey, CardStatus>>, essentials: readonly CardKey[]): { card: CardKey; action: 'fix' | 'connect' } | null {
    const broken = essentials.find((k) => statuses[k]?.tone === 'attention');
    if (broken) return { card: broken, action: 'fix' };
    const missing = essentials.find((k) => statuses[k]?.tone === 'off');
    return missing ? { card: missing, action: 'connect' } : null;
}
