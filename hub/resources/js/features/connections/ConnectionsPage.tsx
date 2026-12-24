import { ArrowRight, CalendarDays, Check, ChevronRight, CreditCard, Globe, Mail, QrCode, Smartphone, Sparkles, Truck, type LucideIcon } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { useSites } from '@/api/queries';
import { StaleLine } from '@/components/StaleLine';
import { StatusDot } from '@/components/ui/badge';
import { BrandMark, type Brand } from '@/components/ui/brand-mark';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card } from '@/components/ui/card';
import { IconTile, type IconTone } from '@/components/ui/icon-tile';
import { ErrorState, PageHeader } from '@/components/ui/misc';
import { Progress } from '@/components/ui/progress';
import { ServiceMark } from '@/components/ui/service-mark';
import { Sheet, SheetBody, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Skeleton } from '@/components/ui/skeleton';
import { itemVisible, navContext } from '@/components/layout/nav';
import { offersUnofficialWhatsApp, useChannels } from '@/features/channels/api';
import { useMailboxes } from '@/features/mailboxes/api';
import { EmailCard } from '@/features/mailboxes/EmailCard';
import { receivingNeedsYou } from '@/features/mailboxes/model';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { ConnectionGuide } from '@/features/guides/ConnectionGuide';
import { GuideHelpContext, useGuideHelp } from '@/features/guides/help';
import { useShipping } from '@/features/shipping/api';
import { shippingStatus } from '@/features/shipping/shipping';
import { ShippingSheet } from '@/features/shipping/ShippingSheet';
import { usePayments } from '@/features/payments/api';
import { paymentsStatus } from '@/features/payments/status';
import { PaymentsSheet } from '@/features/payments/PaymentsSheet';
import { sheetMessage, useConnectSheets, useSheets } from '@/features/sheets/api';
import { SheetsPanel } from '@/features/sheets/SheetsPanel';
import { blockedByError } from '@/lib/staleQuery';
import { ResumeAction } from './ResumeAction';
import { returnReason } from './returnReason';
import { ConnectFailure } from './ConnectFailure';
import { ConnectionAlertsNotice } from './AlertsNotice';
import { EcosystemBand } from './EcosystemBand';
import { type Connection, type RedirectProvider, useAdDestinations, useConnections, useStartConnection } from './api';
import {
    adsStatus,
    authorizedImaginaWhats,
    calendarStatus,
    type CardKey,
    type CardStatus,
    cardFromParam,
    channelStatus,
    destinationFor,
    emailStatus,
    essentialsFor,
    failureFor,
    GROUPS,
    guideMode,
    IW_AUTHORIZED,
    linkedinStatus,
    nextStep,
    sheetsStatus,
    summarize,
    webStatus,
} from './hub';
import { LinkedInSheet } from './LinkedInSheet';
import { AssetsDialog } from './Pickers';
import { AdsSheet, CalendarSheet, CaptureSheet, SmsSheet, SocialSheet, WebSheet, WhatsAppSheet } from './Sheets';

const BRANDS: Partial<Record<CardKey, Brand>> = {
    whatsapp: 'whatsapp',
    messenger: 'messenger',
    instagram: 'instagram',
    meta: 'meta',
    google: 'google',
    tiktok: 'tiktok',
    linkedin: 'linkedin',
};

const ICONS: Partial<Record<CardKey, { icon: LucideIcon; tone: IconTone }>> = {
    web: { icon: Globe, tone: 'indigo' },
    capture: { icon: QrCode, tone: 'violet' },
    shipping: { icon: Truck, tone: 'amber' },
    payments: { icon: CreditCard, tone: 'emerald' },
    email: { icon: Mail, tone: 'indigo' },
    sms: { icon: Smartphone, tone: 'slate' },
    calendar: { icon: CalendarDays, tone: 'teal' },
};
const ADS: Exclude<RedirectProvider, 'linkedin'>[] = ['meta', 'google', 'tiktok'];
const isRedirect = (provider: string): boolean => (['meta', 'google', 'tiktok', 'linkedin'] satisfies RedirectProvider[] as string[]).includes(provider);

/**
 * Configuración → Conexiones, el centro único (docs/diseno/rediseno-v2.md §3; absorbe Sitios y Canales): todo lo que se
 * conecta, agrupado (tu web, conversaciones, correo, anuncios, agenda y hojas de cálculo), con el estado de cada cosa en palabras, lo que
 * permite y el botón para conectarla; el detalle se abre en la hoja lateral (`?tarjeta=`). Las rutas de antes
 * (`sitios`, `canales`, `conexiones/:tarjeta`) llegan aquí con su tarjeta abierta.
 */
export function ConnectionsPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canSeeSites = useCan('viewSites');
    const canSeeDestinations = useCan('viewDashboards');
    const canManageApi = useCan('manageApi');
    const sites = useSites(workspace.id, canSeeSites);
    const channels = useChannels(workspace.id);
    const list = useConnections(workspace.id);
    const destinations = useAdDestinations(workspace.id, canSeeDestinations);
    // Envíos (0.49.0): solo tiendas (o negocios con las dos cosas) y quien ve los ajustes del negocio.
    const canSeeShipping = useCan('viewWorkspace');
    const showShipping = workspace.business_type !== 'services' && canSeeShipping;
    const shipping = useShipping(workspace.id, showShipping);
    // Cobros (0.51.0): Mercado Pago o Wompi, para tiendas y servicios; lo ve quien ve los ajustes del negocio.
    const showPayments = canSeeShipping;
    const payments = usePayments(workspace.id, showPayments);
    const [params, setParams] = useSearchParams();
    // Google Sheets (0.90.0): la hoja lleva a todos los clientes, así que es solo de quien administra el negocio.
    const canManage = useCan('manageWorkspace');
    const sheets = useSheets(workspace.id, canManage);
    const connectSheets = useConnectSheets(workspace.id);
    // Los correos que entran a la bandeja (0.96.0).
    const mailboxes = useMailboxes(workspace.id);
    const receives = mailboxes.data !== undefined && (mailboxes.data.ready || mailboxes.data.data.length > 0);
    const wanted = cardFromParam(params.get('tarjeta'));
    const card = wanted === 'sheets' && !canManage ? null : wanted;
    const [chosen, setChosen] = useState<Connection | null>(null);
    const services = itemVisible({ audience: 'services' }, navContext({ ...workspace, abilities: [] }));
    const start = useStartConnection(workspace.id);
    // 0.81.0: por qué no se pudo conectar se queda en la hoja de la tarjeta (`?fallo=`) hasta cerrarlo o conectar.
    const failure = failureFor(card, params);
    const guide = useGuideHelp(card === null ? null : `guides.connections.${card}`);
    // `?ayuda=<problema>`: «Ver cómo se arregla» desde otra pantalla (Medición, Leads de anuncios); vacío, la lista completa.
    const asked = params.get('ayuda');
    const focus = useMemo(() => guide.focus ?? (asked === null ? null : { problem: asked === '' ? null : asked, at: 0 }), [guide.focus, asked]);

    const setCard = (next: CardKey | null) =>
        setParams(
            (p) => {
                p.delete('ayuda');
                if (next === null) {
                    p.delete('tarjeta');
                    p.delete('conectar');
                    p.delete('hoja');
                    p.delete('correo');
                } else p.set('tarjeta', next);
                return p;
            },
            { replace: next === null },
        );

    // Vuelta del consentimiento: ?conexion=google&estado=ok&id=oac_… (o cancelado / error con motivo). Con «ok» la
    // URL queda con ?elegir=oac_… para abrir la elección de cuentas de la conexión recién hecha; con error, con ?fallo=…
    // y el motivo, que la hoja explica con sus pasos (0.81.0).
    const status = params.get('estado');
    useEffect(() => {
        const provider = params.get('conexion');
        if (status === null || provider === null) return;
        const name = t(`connections.provider.${provider}.name`, { defaultValue: provider });
        const id = params.get('id');
        // Imagina Whats autorizado todavía no está conectado: falta elegir el número en su tarjeta (`?iw=autorizado`).
        const iwAuthorized = authorizedImaginaWhats(provider, status);
        if (status === 'ok' && !iwAuthorized) {
            toast.success(t('connections.toast.connected', { provider: name }));
        } else if (status === 'cancelado') {
            toast.info(t('connections.toast.cancelled', { provider: name }));
        } else if (status !== 'ok' && cardFromParam(provider) === null) {
            toast.error(t('connections.toast.error', { provider: name }), returnReason(t, params.get('motivo'), params.get('detalle'), provider));
        }
        setParams(
            (p) => {
                const failed = status !== 'ok' && status !== 'cancelado' && cardFromParam(provider) !== null;
                ['conexion', 'estado', 'id', 'fallo', ...(failed ? [] : ['motivo', 'detalle'])].forEach((k) => p.delete(k));
                if (failed) p.set('fallo', provider);
                // En Google Sheets no hay cuentas que elegir: su tarjeta sigue con lo que se estaba guardando (0.90.0).
                if (status === 'ok' && id !== null && provider !== 'sheets') p.set('elegir', id);
                if (iwAuthorized) p.set('iw', IW_AUTHORIZED);
                if (!p.has('tarjeta') && cardFromParam(provider) !== null) p.set('tarjeta', cardFromParam(provider) ?? '');
                return p;
            },
            { replace: true },
        );
    }, [status, params, setParams, t]);

    const clearFailure = () =>
        setParams(
            (p) => {
                ['fallo', 'motivo', 'detalle'].forEach((k) => p.delete(k));
                return p;
            },
            { replace: true },
        );
    const retry = (key: RedirectProvider) =>
        start.mutate({ provider: key, returnTo: 'conexiones' }, { onError: (e) => toast.error(t('connections.toast.startError'), isApiError(e) ? e.message : undefined) });

    const retrySheets = () => connectSheets.mutate(undefined, { onError: (e) => toast.error(t('connections.toast.startError'), sheetMessage(e)) });

    const providers = list.data?.providers;
    const provider = (key: string) => providers?.find((p) => p.key === key);
    const pickId = params.get('elegir');
    const fromUrl = pickId !== null ? (providers?.flatMap((p) => p.connections).find((c) => c.id === pickId && c.provider !== 'meta_whatsapp') ?? null) : null;
    const picking = chosen ?? fromUrl;
    const closePicker = () => {
        setChosen(null);
        if (pickId !== null) {
            setParams(
                (p) => {
                    p.delete('elegir');
                    return p;
                },
                { replace: true },
            );
        }
    };

    const accounts = channels.data?.data;
    const inUse = workspace.connections?.channels ?? [];
    const dest = destinations.data?.destinations;
    const statuses: Partial<Record<CardKey, CardStatus>> = {
        web: canSeeSites ? (sites.data ? webStatus(sites.data) : undefined) : undefined,
        capture: { tone: 'off', label: 'captureAlways' },
        shipping: showShipping ? shippingStatus(shipping.data) : undefined,
        payments: showPayments ? paymentsStatus(payments.data) : undefined,
        whatsapp: accounts ? channelStatus(accounts, 'whatsapp', inUse.includes('whatsapp')) : undefined,
        messenger: accounts ? channelStatus(accounts, 'messenger', inUse.includes('messenger')) : undefined,
        instagram: accounts ? channelStatus(accounts, 'instagram', inUse.includes('instagram')) : undefined,
        email: accounts ? emailStatus(accounts, mailboxes.data?.data) : undefined,
        sms: accounts ? channelStatus(accounts, 'sms') : undefined,
        calendar: list.data ? calendarStatus(list.data.calendar_connections, list.data.calendar_problems) : undefined,
        sheets: sheetsStatus(sheets.data),
    };
    for (const key of ADS) {
        statuses[key] = providers && (destinations.data || !canSeeDestinations) ? adsStatus(provider(key), destinationFor(dest, key)) : undefined;
    }
    statuses.linkedin = providers && (destinations.data || !canSeeDestinations) ? linkedinStatus(provider('linkedin'), destinationFor(dest, 'linkedin')) : undefined;
    const groups = GROUPS.filter((g) => g.key !== 'agenda' || services).map((g) => ({ ...g, cards: g.cards.filter((c) => (c !== 'web' || canSeeSites) && (c !== 'shipping' || showShipping) && (c !== 'payments' || showPayments) && (c !== 'sheets' || canManage)) })).filter((g) => g.cards.length > 0);
    // El resumen cuenta lo esencial según el tipo de negocio, WhatsApp primero (0.34.0, A12): un negocio de servicios
    // sin WordPress no necesita la web para llegar a completo. Lo demás es opcional.
    const essentials = essentialsFor({ businessType: workspace.business_type, site: workspace.connections?.site, canSeeSites });
    const summary = summarize(statuses, essentials);
    const loading = channels.isPending || list.isPending;
    // Google Sheets se conecta con un botón, y lo que falla lo dice cada hoja con el suyo: su guía sale plegada (0.90.0).
    const mode = guideMode(card === null || card === 'sheets' ? undefined : statuses[card], failure !== null || asked !== null);
    const next = loading ? null : nextStep(statuses, essentials);
    // La tarjeta del correo se abre donde falta algo: en «Recibir» si es ahí (0.96.0).
    const emailPart = params.get('correo') === 'recibir' || (params.get('correo') === null && asked === null && receivingNeedsYou(statuses.email)) ? 'receive' : 'send';
    const guideFor = (key: CardKey) => (
        <ConnectionGuide key={key} card={key} defaultOpen={mode === 'open'} failing={mode === 'failing'} focus={focus} unofficial={offersUnofficialWhatsApp(channels.data?.meta)} />
    );

    return (
        <div>
            <PageHeader title={t('connections.title')} description={t('connections.hub.description')} />
            <ConnectionAlertsNotice className="igr:mb-4" />
            <ResumeAction className="igr:mb-4" />
            {/* 0.81.0: el enlace de la empresa venció, ya se usó o se abrió con otra sesión: no se sabe de cuál era. */}
            {params.get('conexion') === 'invalida' ? (
                <Callout
                    tone="danger"
                    title={t('connections.failure.invalidTitle')}
                    className="igr:mb-4"
                    onDismiss={() =>
                        setParams(
                            (p) => {
                                p.delete('conexion');
                                return p;
                            },
                            { replace: true },
                        )
                    }
                >
                    {t('connections.failure.invalid')}
                </Callout>
            ) : null}
            <StaleLine query={list} />
            <StaleLine query={channels} />
            {blockedByError(channels) || blockedByError(list) ? (
                <ErrorState
                    error={channels.error ?? list.error}
                    onRetry={() => {
                        void channels.refetch();
                        void list.refetch();
                    }}
                />
            ) : null}
            {/* 0.61.0: lo esencial como mosaicos con su estado (se abren con un clic) y, en la misma tarjeta, el paso siguiente. */}
            <EssentialsCard essentials={essentials} statuses={statuses} summary={summary} loading={loading} next={next} services={services} onOpen={setCard} />
            {canManageApi ? <EcosystemBand className="igr:mb-8" /> : null}
            {/* Cada grupo como en los ajustes de Linear o Vercel: el nombre y para qué sirve a la izquierda, y las conexiones
                en filas (nombre, estado completo y la acción) a la derecha; en pantallas angostas, uno debajo del otro. */}
            <div className="igr:space-y-6 igr:xl:space-y-8">
                {groups.map((group) => (
                    <section key={group.key} aria-labelledby={`grupo-${group.key}`} className="igr:grid igr:gap-3 igr:xl:grid-cols-[15rem_minmax(0,1fr)] igr:xl:items-start igr:xl:gap-8">
                        <div className="igr:min-w-0 igr:xl:pt-3">
                            <h2 id={`grupo-${group.key}`} className="igr:text-body igr:font-semibold igr:tracking-tight">
                                {t(`connections.hub.groups.${group.key}.title`)}
                            </h2>
                            <p className="igr:mt-0.5 igr:text-caption igr:text-muted-foreground igr:text-pretty">
                                {t(`connections.hub.groups.${group.key}.description${group.key === 'web' && services ? 'Services' : ''}`, { defaultValue: t(`connections.hub.groups.${group.key}.description`) })}
                            </p>
                        </div>
                        <Card className="igr:overflow-hidden igr:p-0">
                            <ul className="igr:divide-y igr:divide-border/70">
                                {group.cards.map((key) => (
                                    <ConnectionRow key={key} cardKey={key} status={statuses[key]} services={services} both={key === 'email' && receives} onOpen={() => setCard(key)} />
                                ))}
                            </ul>
                        </Card>
                    </section>
                ))}
            </div>
            <Sheet open={card !== null} onOpenChange={(o) => !o && setCard(null)}>
                <SheetContent className="igr:sm:max-w-lg">
                    {card !== null ? (
                        <>
                            <SheetHeader>
                                <div className="igr:flex igr:items-center igr:gap-3">
                                    <CardMark cardKey={card} />
                                    <div className="igr:min-w-0">
                                        <SheetTitle>{t(`connections.hub.cards.${card}.name`)}</SheetTitle>
                                        {statuses[card] ? <StatusLine status={statuses[card]} /> : null}
                                    </div>
                                </div>
                                <SheetDescription className="igr:mt-2">{t(card === 'email' && receives ? 'connections.hub.cards.email.allowsBoth' : `connections.hub.cards.${card}.allows`)}</SheetDescription>
                            </SheetHeader>
                            <SheetBody>
                                <GuideHelpContext.Provider value={guide.help}>
                                    {failure ? (
                                        <ConnectFailure
                                            key={`${failure.provider}.${failure.motivo ?? ''}.${failure.detalle ?? ''}`}
                                            failure={failure}
                                            name={t(`connections.provider.${failure.provider}.name`, { defaultValue: failure.provider })}
                                            onRetry={!canManage ? undefined : failure.provider === 'sheets' ? retrySheets : isRedirect(failure.provider) ? () => retry(failure.provider as RedirectProvider) : undefined}
                                            retrying={start.isPending || connectSheets.isPending}
                                            onDismiss={clearFailure}
                                            className="igr:mb-4"
                                        />
                                    ) : null}
                                    {card === 'email' ? null : guideFor(card)}
                                    {card === 'web' ? (
                                        <WebSheet
                                            sites={sites.data}
                                            connectOpen={params.get('conectar') === '1'}
                                            onConnectOpen={(o) =>
                                                setParams(
                                                    (p) => {
                                                        if (o) p.set('conectar', '1');
                                                        else p.delete('conectar');
                                                        return p;
                                                    },
                                                    { replace: true },
                                                )
                                            }
                                            onCapture={() => setCard('capture')}
                                        />
                                    ) : null}
                                    {card === 'capture' ? <CaptureSheet /> : null}
                                    {card === 'shipping' ? <ShippingSheet /> : null}
                                    {card === 'payments' ? <PaymentsSheet /> : null}
                                    {card === 'whatsapp' ? <WhatsAppSheet accounts={accounts ?? []} meta={channels.data?.meta} signup={provider('meta_whatsapp')} /> : null}
                                    {card === 'messenger' || card === 'instagram' ? <SocialSheet kind={card} accounts={accounts ?? []} meta={provider('meta')} onPick={setChosen} /> : null}
                                    {card === 'email' ? (
                                        <EmailCard
                                            accounts={accounts ?? []}
                                            meta={channels.data?.meta}
                                            boxes={mailboxes.data}
                                            part={emailPart}
                                            onPart={(part) =>
                                                setParams(
                                                    (p) => {
                                                        p.set('correo', part === 'receive' ? 'recibir' : 'enviar');
                                                        return p;
                                                    },
                                                    { replace: true },
                                                )
                                            }
                                            guide={guideFor('email')}
                                        />
                                    ) : null}
                                    {card === 'sms' ? <SmsSheet accounts={accounts ?? []} /> : null}
                                    {card === 'meta' || card === 'google' || card === 'tiktok' ? (
                                        <AdsSheet provider={card} info={provider(card)} destination={destinationFor(dest, card)} canSeeDestinations={canSeeDestinations} onPick={setChosen} />
                                    ) : null}
                                    {card === 'linkedin' ? (
                                        <LinkedInSheet info={provider('linkedin')} destination={destinationFor(dest, 'linkedin')} canSeeDestinations={canSeeDestinations} onPick={setChosen} />
                                    ) : null}
                                    {card === 'calendar' ? <CalendarSheet count={list.data?.calendar_connections ?? 0} problems={list.data?.calendar_problems ?? 0} /> : null}
                                    {card === 'sheets' ? <SheetsPanel google={provider('google')} highlight={params.get('hoja')} /> : null}
                                </GuideHelpContext.Provider>
                            </SheetBody>
                        </>
                    ) : null}
                </SheetContent>
            </Sheet>
            <AssetsDialog connection={picking} onClose={closePicker} />
        </div>
    );
}

/** El mosaico de la tarjeta: el logo de la plataforma o, si no es de ninguna, el ícono de su categoría. */
function CardMark({ cardKey }: { cardKey: CardKey }) {
    const brand = BRANDS[cardKey];
    if (brand) return <BrandMark brand={brand} />;
    // La web se conecta con el plugin de WordPress: su logo lo dice antes que el texto.
    if (cardKey === 'web') return <ServiceMark service="wordpress" />;
    if (cardKey === 'sheets') return <ServiceMark service="google_sheets" />;
    const icon = ICONS[cardKey];
    return icon ? <IconTile icon={icon.icon} tone={icon.tone} /> : null;
}

/**
 * El estado en palabras, con un punto de color (nunca el color solo) y, si hay, el dato que lo identifica (el número, el
 * dominio). `wrap` (las filas, 0.61.0): el estado completo en hasta dos líneas y el dato debajo, sin cortar la frase.
 */
function StatusLine({ status, detail, wrap = false, compact = false }: { status: CardStatus | undefined; detail?: string | null; wrap?: boolean; compact?: boolean }) {
    const { t } = useTranslation();
    if (!status) return <Skeleton className="igr:mt-1 igr:h-3.5 igr:w-28" />;
    const tone = status.tone === 'on' ? 'success' : status.tone === 'attention' ? 'warning' : 'muted';
    const color = status.tone === 'on' ? 'igr:text-success' : status.tone === 'attention' ? 'igr:text-warning' : 'igr:text-muted-foreground';
    const text = t(`connections.hub.status.${status.label}`, status.params ?? {});
    if (wrap) {
        return (
            <div className="igr:min-w-0 igr:text-caption">
                <p className="igr:flex igr:min-w-0 igr:items-start igr:gap-1.5">
                    <span className="igr:mt-[5px] igr:flex">
                        <StatusDot tone={tone} />
                    </span>
                    <span className={cn('igr:line-clamp-2 igr:font-medium', color)}>{text}</span>
                </p>
                {detail ? (
                    <p className="igr:truncate igr:pl-3 igr:text-muted-foreground" title={detail}>
                        {detail}
                    </p>
                ) : null}
            </div>
        );
    }
    return (
        <p className={cn('igr:mt-0.5 igr:flex igr:min-w-0 igr:items-center igr:gap-1.5', compact ? 'igr:text-caption' : 'igr:text-xs')}>
            <StatusDot tone={tone} />
            <span className={cn(compact ? 'igr:line-clamp-2' : 'igr:truncate', 'igr:font-medium', color)} title={text}>
                {text}
            </span>
            {detail ? (
                <span className="igr:min-w-0 igr:flex-1 igr:truncate igr:text-muted-foreground" title={detail}>
                    · {detail}
                </span>
            ) : null}
        </p>
    );
}

/** Lo esencial (según el tipo de negocio): cuántas funcionan, un mosaico por conexión con su estado y el paso siguiente. */
function EssentialsCard({
    essentials,
    statuses,
    summary,
    loading,
    next,
    services,
    onOpen,
}: {
    essentials: CardKey[];
    statuses: Partial<Record<CardKey, CardStatus>>;
    summary: { on: number; total: number };
    loading: boolean;
    next: ReturnType<typeof nextStep>;
    services: boolean;
    onOpen: (card: CardKey) => void;
}) {
    const { t } = useTranslation();
    const done = summary.on === summary.total;
    return (
        <Card className="igr:mb-6 igr:overflow-hidden igr:p-0">
            <div className="igr:flex igr:items-center igr:gap-4 igr:px-4 igr:pt-4 igr:pb-3 igr:sm:px-5">
                <div className="igr:min-w-0 igr:flex-1">
                    <p className="igr:text-caption igr:font-medium igr:text-muted-foreground">{t('connections.hub.summary.kicker')}</p>
                    {loading ? (
                        <Skeleton className="igr:mt-1 igr:h-5 igr:w-full igr:max-w-72" />
                    ) : (
                        <p className="igr:mt-0.5 igr:text-body igr:font-semibold">{done ? t('connections.hub.summary.allSet') : t('connections.hub.summary.progress', { on: summary.on, total: summary.total })}</p>
                    )}
                </div>
                <div className="igr:hidden igr:w-44 igr:shrink-0 igr:sm:block">
                    <div className="igr:mb-1 igr:flex igr:justify-between igr:text-caption igr:text-muted-foreground igr:tabular-nums">
                        <span>{t('connections.hub.summary.working')}</span>
                        <span className="igr:font-medium igr:text-foreground">
                            {loading ? '–' : summary.on}/{summary.total}
                        </span>
                    </div>
                    <Progress value={loading ? 0 : summary.on / Math.max(1, summary.total)} tone={done ? 'success' : 'brand'} label={t('connections.hub.summary.label')} />
                </div>
            </div>
            <ul className={cn('igr:grid igr:gap-px igr:border-t igr:bg-border/70 igr:sm:grid-cols-2', essentials.length >= 4 ? 'igr:xl:grid-cols-4' : 'igr:xl:grid-cols-3')}>
                {essentials.map((key) => {
                    const status = statuses[key];
                    const on = status?.tone === 'on';
                    return (
                        <li key={key} className="igr:bg-card">
                            <button
                                type="button"
                                onClick={() => onOpen(key)}
                                className="igr:group igr:flex igr:h-full igr:w-full igr:items-center igr:gap-3 igr:px-4 igr:py-3 igr:text-left igr:transition-colors igr:hover:bg-accent/50 igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring/40 igr:focus-visible:ring-inset igr:sm:px-5"
                            >
                                <span className="igr:relative igr:shrink-0">
                                    <CardMark cardKey={key} />
                                    {on ? (
                                        <span className="igr:absolute igr:-right-1 igr:-bottom-1 igr:grid igr:size-4 igr:place-items-center igr:rounded-full igr:bg-success igr:text-white igr:ring-2 igr:ring-card">
                                            <Check className="igr:size-2.5" strokeWidth={3.5} aria-hidden />
                                        </span>
                                    ) : null}
                                </span>
                                <span className="igr:min-w-0 igr:flex-1">
                                    <span className="igr:line-clamp-2 igr:text-support igr:font-medium igr:text-foreground">{t(`connections.hub.cards.${key}.tile`, { defaultValue: t(`connections.hub.cards.${key}.name`) })}</span>
                                    <StatusLine status={status} compact />
                                </span>
                                <ChevronRight className="igr:size-4 igr:shrink-0 igr:text-muted-foreground/60 igr:transition-transform igr:group-hover:translate-x-0.5" aria-hidden />
                            </button>
                        </li>
                    );
                })}
            </ul>
            {next ? (
                <div className="igr:flex igr:items-center igr:gap-3 igr:border-t igr:bg-muted/40 igr:px-4 igr:py-3 igr:sm:px-5">
                    <Sparkles className="igr:size-4 igr:shrink-0 igr:text-primary igr:max-sm:hidden" aria-hidden />
                    <p className="igr:min-w-0 igr:flex-1 igr:text-support">
                        <span className="igr:font-semibold">{t('connections.hub.next.title', { what: t(`connections.hub.next.${next.action}.${next.card}`) })}</span>
                        <span className="igr:text-muted-foreground igr:max-sm:block">
                            <span className="igr:max-sm:hidden"> · </span>
                            {t(`connections.hub.next.why.${next.card}${services ? 'Services' : ''}`, { defaultValue: t(`connections.hub.next.why.${next.card}`) })}
                        </span>
                    </p>
                    <Button size="sm" className="igr:shrink-0" onClick={() => onOpen(next.card)}>
                        {t(`connections.hub.next.button.${next.action}`)}
                        <ArrowRight />
                    </Button>
                </div>
            ) : null}
        </Card>
    );
}

/**
 * Una conexión en su fila (0.61.0): el nombre con para qué sirve en una frase corta, el estado completo (sin cortarlo) con el
 * dato que la identifica (el número, el dominio) y el botón con la acción exacta. Cuáles son esenciales ya lo dice la tarjeta de
 * arriba. En el celular, el estado y el botón bajan.
 */
function ConnectionRow({ cardKey, status, services, both, onOpen }: { cardKey: CardKey; status: CardStatus | undefined; services: boolean; both: boolean; onOpen: () => void }) {
    const { t } = useTranslation();
    const action = !status ? 'manage' : status.tone === 'off' ? 'connect' : status.tone === 'attention' ? 'fix' : 'manage';
    const label = t(`connections.hub.actions.${action === 'connect' && cardKey === 'capture' ? 'capture' : action}`);
    const name = t(`connections.hub.cards.${cardKey}.name`);
    const purpose = t(both ? 'connections.hub.cards.email.rowBoth' : `connections.hub.cards.${cardKey}.row`);
    return (
        <li
            className={cn(
                'igr:flex igr:flex-col igr:gap-2.5 igr:px-4 igr:py-3.5 igr:transition-colors igr:hover:bg-accent/30 igr:sm:flex-row igr:sm:items-center igr:sm:gap-4 igr:sm:px-5',
                status?.tone === 'attention' && 'igr:bg-warning-soft',
            )}
        >
            <div className="igr:flex igr:min-w-0 igr:flex-1 igr:items-center igr:gap-3">
                <CardMark cardKey={cardKey} />
                <div className="igr:min-w-0">
                    <h3 className="igr:text-support igr:font-semibold igr:tracking-tight">{name}</h3>
                    <p className="igr:text-caption igr:text-muted-foreground igr:text-pretty">{services ? t(`connections.hub.cards.${cardKey}.rowServices`, { defaultValue: purpose }) : purpose}</p>
                </div>
            </div>
            <div className="igr:flex igr:items-center igr:gap-3 igr:max-sm:pl-12 igr:sm:contents">
                <div className="igr:min-w-0 igr:flex-1 igr:sm:w-44 igr:sm:flex-none igr:xl:w-52">{cardKey === 'capture' ? null : <StatusLine status={status} detail={status?.detail} wrap />}</div>
                <Button size="sm" className="igr:shrink-0 igr:sm:w-32" variant="outline" onClick={onOpen} aria-label={`${label}: ${name}`}>
                    {label}
                </Button>
            </div>
        </li>
    );
}
